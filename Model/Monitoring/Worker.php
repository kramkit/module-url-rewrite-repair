<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Monitoring;

use KramKit\UrlRewriteRepair\Model\Audit;
use KramKit\UrlRewriteRepair\Model\Catalog;
use KramKit\UrlRewriteRepair\Model\CatalogAudit;
use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\CatalogUrlRewrite\Model\ProductUrlPathGenerator;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use RuntimeException;
use Throwable;

class Worker
{
    /** @var array<int, array{run: int, cursor: int, dense: bool}> Read sizing only, never catalog evidence. */
    private array $nextWindow = [];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Queue $queue,
        private readonly Snapshot $snapshot,
        private readonly StoreScope $scope,
        private readonly Catalog $catalog,
        private readonly ScopeConfigInterface $config,
        private readonly CatalogWriteGuard $guard,
        private readonly Audit $audit
    ) {
    }

    public function step(string $code): string
    {
        return $this->advance($code, false);
    }

    public function backgroundStep(string $code): string
    {
        return $this->advance($code, true);
    }

    /**
     * Scan outside the write transaction. Recheck the run and checkpoint under the queue row lock.
     */
    private function advance(string $code, bool $background): string
    {
        $store = $this->scope->resolve($code);
        $id = (int) $store->getId();
        if (!$this->queue->enabled($id) || $this->queue->paused($id)) {
            return 'paused';
        }
        $watch = $this->preview($id);
        if (empty($watch['pending']) && empty($watch['active_id'])) {
            return 'idle';
        }
        $hash = hash('sha256', json_encode([
            $code, (int) $store->getWebsiteId(), (int) $store->getStoreGroupId(), $this->catalog->rootCategoryId($store),
            $this->config->getValue(ProductUrlPathGenerator::XML_PATH_PRODUCT_URL_SUFFIX, ScopeInterface::SCOPE_STORE, $id)
        ], JSON_THROW_ON_ERROR));
        $run = $watch['active_id'] ? $watch : [];
        if ($run && !in_array($run['status'], ['scanning', 'resolving'], true)) {
            return 'busy';
        }
        if ($watch['pending'] || !$run || $run['scope_hash'] !== $hash) {
            $run = $this->start($id, $hash);
            if (!$run) {
                return 'busy';
            }
        }
        try {
            $page = null;
            if ($run['status'] === 'scanning') {
                $cursor = (int) $run['cursor_id'];
                $page = $background && !$this->isDense($run)
                    ? $this->audit->monitorProducts($store, $cursor)
                    : $this->audit->scan($code, 'product', $cursor, CatalogAudit::MAX_FINDINGS);
            }
            $status = $this->checkpoint($run, $page, false, $background);
            unset($this->nextWindow[$id]);
            if ($background && $status === 'scanning' && $page !== null) {
                // A cluster of broken paths can start well into a healthy catalog.
                $this->nextWindow[$id] = [
                    'run' => (int) $run['run_id'],
                    'cursor' => (int) $page['next_after'],
                    'dense' => count($page['findings']) * CatalogAudit::MONITOR_WINDOW
                        > $page['checked'] * CatalogAudit::MAX_FINDINGS
                ];
            }
            return $status;
        } catch (Throwable $error) {
            unset($this->nextWindow[$id]);
            $this->checkpoint($run, null, true);
            throw $error;
        }
    }

    /**
     * Fetch one consistent, non-locking preview. Never reuse it for start or checkpoint decisions.
     */
    private function preview(int $storeId): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from(['w' => $this->resource->getTableName(Queue::WATCH)], ['pending', 'active_id'])
                ->joinLeft(
                    ['r' => $this->resource->getTableName(Queue::RUN)],
                    'r.run_id = w.active_id AND r.store_id = w.store_id',
                    [
                        'run_id', 'store_id', 'status', 'scope_hash', 'cursor_id', 'checked',
                        'new_count', 'ongoing_count', 'resolved_count'
                    ]
                )->where('w.store_id = ?', $storeId)
        ) ?: [];
        if (!empty($row['active_id']) && empty($row['run_id'])) {
            throw new RuntimeException('The active product audit checkpoint is missing.');
        }
        return $row;
    }

    private function isDense(array $run): bool
    {
        $hint = $this->nextWindow[(int) $run['store_id']] ?? null;
        if ($hint && $hint['run'] === (int) $run['run_id'] && $hint['cursor'] === (int) $run['cursor_id']) {
            return $hint['dense'];
        }
        // A fresh process or another worker can always resume from the durable totals.
        $found = (int) $run['new_count'] + (int) $run['ongoing_count'];
        return $found * CatalogAudit::MONITOR_WINDOW > (int) $run['checked'] * CatalogAudit::MAX_FINDINGS;
    }

    private function start(int $id, string $hash): array
    {
        return $this->transaction(function () use ($id, $hash): array {
            // Consume the pending flag only after all shared importer locks have gone away.
            if (!$this->guard->tryLock()) {
                return [];
            }
            $watch = $this->queue->watch($id, true);
            $old = $this->load((int) $watch['active_id'], $id);
            if (!$watch['pending'] && $old && $old['scope_hash'] === $hash) {
                return $old;
            }
            if (!$watch['pending'] && !$old) {
                return [];
            }
            $db = $this->resource->getConnection();
            $runs = $this->resource->getTableName(Queue::RUN);
            $now = gmdate('Y-m-d H:i:s');
            if ($old) {
                $db->update($runs, ['status' => 'superseded', 'finished_at' => $now], ['run_id = ?' => $old['run_id']]);
            }
            $db->insert($runs, [
                'store_id' => $id, 'status' => 'scanning', 'started_at' => $now, 'scope_hash' => $hash
            ]);
            $runId = (int) $db->lastInsertId($runs);
            $this->updateWatch($id, ['active_id' => $runId, 'pending' => 0, 'failures' => 0]);
            return $this->load($runId, $id);
        });
    }

    private function checkpoint(array $run, ?array $page, bool $failed, bool $background = false): string
    {
        return $this->transaction(function () use ($run, $page, $failed, $background): string {
            $id = (int) $run['store_id'];
            // An importer can acquire its shared guard before it flags the queue. Never
            // publish across that interval. Take locks in the same order as start().
            if (!$failed && ($page['next_after'] ?? null) === null && !$this->guard->tryLock()) {
                return 'busy';
            }
            $watch = $this->queue->watch($id, true);
            if (!$watch || $watch['pending'] || (int) $watch['active_id'] !== (int) $run['run_id']) {
                return 'superseded';
            }
            $active = $this->load((int) $watch['active_id'], $id);
            if ($active['status'] !== $run['status'] || $active['cursor_id'] !== $run['cursor_id']) {
                return 'busy';
            }
            $previous = (int) $watch['current_id'];
            $queueChanges = ['failures' => 0];
            if ($failed) {
                $failures = (int) $watch['failures'] + 1;
                if ($failures < 3) {
                    $this->updateWatch($id, ['failures' => $failures]);
                    return 'retry';
                }
                $changes = ['status' => 'failed'];
            } elseif ($page !== null) {
                $changes = $this->snapshot->findings($active, $previous, $page);
                if ($background && $previous && $page['next_after'] === null) {
                    // The final page holds both the import guard and the store queue lock.
                    $baseline = $this->load($previous, $id);
                    if ($baseline['status'] !== 'complete') {
                        throw new RuntimeException('The previous product audit is incomplete.');
                    }
                    // Each ongoing finding matched a distinct active product and fingerprint.
                    // If they cover the entire baseline, no previous finding can have resolved.
                    $priorActive = (int) $baseline['new_count'] + (int) $baseline['ongoing_count'];
                    if ($changes['ongoing_count'] === $priorActive) {
                        $changes['status'] = 'complete';
                    }
                }
            } else {
                $changes = $this->snapshot->resolve($active, $previous, $background);
            }
            $status = $changes['status'] ?? $run['status'];
            if ($status === 'complete' || $status === 'failed') {
                $changes['finished_at'] = gmdate('Y-m-d H:i:s');
                $queueChanges['active_id'] = 0;
                if ($status === 'complete') {
                    $queueChanges['current_id'] = $run['run_id'];
                }
            }
            $this->resource->getConnection()->update(
                $this->resource->getTableName(Queue::RUN),
                $changes,
                ['run_id = ?' => $run['run_id']]
            );
            $this->updateWatch($id, $queueChanges);
            return $status;
        });
    }

    private function load(int $runId, int $storeId): array
    {
        if (!$runId) {
            return [];
        }
        $db = $this->resource->getConnection();
        $run = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(Queue::RUN))
                ->where('run_id = ?', $runId)->where('store_id = ?', $storeId)
        );
        if (!$run) {
            throw new RuntimeException('The active product audit checkpoint is missing.');
        }
        return $run;
    }

    private function updateWatch(int $storeId, array $changes): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName(Queue::WATCH),
            $changes + ['touched_at' => gmdate('Y-m-d H:i:s')],
            ['store_id = ?' => $storeId]
        );
    }

    private function transaction(callable $work): mixed
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() !== 0) {
            throw new RuntimeException('Run URL monitoring outside catalog transactions.');
        }
        $db->beginTransaction();
        try {
            $result = $work();
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $error;
        }
    }
}
