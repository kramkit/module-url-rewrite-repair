<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Monitoring;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Cron\Model\Schedule;
use Magento\Framework\App\ResourceConnection;
use Throwable;

class History
{
    public const MAX_PAGE = 10000000;
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreScope $scope,
        private readonly Queue $queue,
        private readonly CollectionFactory $products
    ) {
    }

    public function report(string $storeCode, string $filter = 'open', int $runId = 0, int $page = 1): array
    {
        return $this->getReport($storeCode, $filter, $runId, $page, null, false);
    }

    /** CLI polling never needs product paths, suppression details or the cron message column. */
    public function progress(string $storeCode, bool $includeCron = false): array
    {
        $storeId = (int) $this->scope->resolve($storeCode)->getId();
        $report = $this->summary($storeId, 0, false);
        unset($report['selected_id']);
        if ($includeCron) {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('cron_schedule');
            // This is a shared job. Its success alone cannot establish publication for any one store.
            $statuses = [Schedule::STATUS_SUCCESS, Schedule::STATUS_ERROR, Schedule::STATUS_MISSED];
            foreach ($statuses as $status) {
                $report['shared_cron'][$status] = $db->fetchRow(
                    $db->select()->from($table, ['scheduled_at', 'executed_at', 'finished_at'])
                        ->where('job_code = ?', 'kramkit_url_rewrite_monitor')
                        ->where('status = ?', $status)
                        ->order('scheduled_at DESC')->limit(1)
                ) ?: null;
            }
        }
        return $report;
    }

    /** @param array{sku?: string, product_id?: int, path?: string} $search */
    public function adminReport(string $storeCode, string $filter, int $runId, int $page, array $search): array
    {
        return $this->getReport($storeCode, $filter, $runId, $page, $search, false);
    }

    /** @param array{sku?: string, product_id?: int, path?: string} $search */
    public function evidence(string $storeCode, string $filter, int $runId, int $page, array $search): array
    {
        if ($runId < 1) {
            throw new InvalidArgumentException((string) __('Select a valid completed run.'));
        }
        $report = $this->getReport($storeCode, $filter, $runId, $page, $search, true);
        $latest = $runId === $report['current_id'];
        if ($filter === 'suppressed' && !$latest) {
            throw new DomainException((string) __('Suppression status is available on the latest completed run.'));
        }

        return [
            'store_code' => $storeCode,
            'run_id' => $runId,
            'filter' => $filter,
            'search' => (object) $search,
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'has_more' => $report['has_more'],
            'suppression_status_available' => $latest,
            'items' => $report['items'],
        ];
    }

    private function getReport(
        string $storeCode,
        string $filter,
        int $runId,
        int $page,
        ?array $search,
        bool $evidence
    ): array {
        $filters = ['open', 'new', 'ongoing', 'resolved', 'suppressed', 'changes'];
        if (!in_array($filter, $filters, true) || $page < 1 || $page > self::MAX_PAGE || $runId < 0) {
            throw new InvalidArgumentException((string) __('Choose a valid issue filter and page.'));
        }
        $storeId = (int) $this->scope->resolve($storeCode)->getId();
        $report = $this->summary($storeId, $runId, $evidence);
        $selected = $report['selected_id'];
        $latest = $selected === $report['current_id'];
        $items = [];
        if ($selected && ($filter !== 'suppressed' || $latest)) {
            $items = $this->items($storeId, $selected, $filter, $page, $latest, $search, $evidence);
        }
        return $report + [
            'items' => array_slice($items, 0, self::PAGE_SIZE),
            'has_more' => count($items) > self::PAGE_SIZE
        ];
    }

    private function summary(int $storeId, int $runId, bool $evidence): array
    {
        $db = $this->resource->getConnection();
        $watch = $this->queue->watch($storeId);
        $current = (int) ($watch['current_id'] ?? 0);
        $selected = $runId ?: $current;
        $runs = $this->resource->getTableName(Queue::RUN);
        if ($selected && !$db->fetchOne(
            $db->select()->from($runs, ['run_id'])->where('store_id = ?', $storeId)
                ->where('run_id = ?', $selected)->where('status = ?', 'complete')
        )) {
            throw new DomainException((string) __('Choose a completed audit for this store view.'));
        }
        $recent = $evidence ? [] : $db->fetchAll(
            $db->select()->from($runs, [
                'run_id', 'status', 'started_at', 'finished_at', 'checked', 'new_count', 'ongoing_count', 'resolved_count'
            ])->where('store_id = ?', $storeId)->where('status != ?', 'purging')->order('run_id DESC')->limit(20)
        );
        return [
            'enabled' => !$evidence && $this->queue->enabled($storeId),
            'paused' => !$evidence && $this->queue->paused($storeId),
            'queued' => !empty($watch['pending']), 'current_id' => $current, 'selected_id' => $selected,
            'runs' => $recent
        ];
    }

    private function items(
        int $storeId,
        int $runId,
        string $filter,
        int $page,
        bool $latest,
        ?array $search,
        bool $evidence
    ): array {
        $db = $this->resource->getConnection();
        $columns = $evidence ? [
            'issue_id', 'product_id', 'code', 'path', 'message', 'state', 'first_seen', 'last_seen'
        ] : '*';
        $query = $db->select()->from(['i' => $this->resource->getTableName(Queue::ISSUE)], $columns)
            ->join(
                ['r' => $this->resource->getTableName(Queue::RUN)],
                'i.run_id = r.run_id',
                []
            )->where('r.store_id = ?', $storeId)->where('r.status = ?', 'complete')->where('i.run_id = ?', $runId)
            ->order('i.issue_id DESC')->limit(self::PAGE_SIZE + 1, self::PAGE_SIZE * ($page - 1));
        if ($latest) {
            $query->joinLeft(
                ['m' => $this->resource->getTableName(Queue::MUTE)],
                'm.store_id = r.store_id AND m.fingerprint = i.fingerprint AND i.state != ' . $db->quote('resolved')
                . ' AND m.expires_at > ' . $db->quote(gmdate('Y-m-d H:i:s')),
                $evidence ? ['suppressed_until' => 'expires_at'] : ['suppressed_until' => 'expires_at', 'reason', 'revision']
            );
        }
        if ($filter === 'open' || $filter === 'suppressed') {
            $query->where('i.state != ?', 'resolved');
            if ($latest) {
                $query->where($filter === 'open' ? 'm.mute_id IS NULL' : 'm.mute_id IS NOT NULL');
            }
        } elseif ($filter === 'changes') {
            $query->where('i.state IN (?)', ['new', 'resolved']);
        } else {
            $query->where('i.state = ?', $filter);
        }
        if (isset($search['product_id'])) {
            $query->where('i.product_id = ?', $search['product_id']);
        }
        if (isset($search['path'])) {
            $query->where('CAST(i.path AS BINARY) = CAST(? AS BINARY)', $search['path']);
        }
        $skus = null;
        if (isset($search['sku'])) {
            $products = $this->products->create()->addAttributeToFilter('sku', ['eq' => $search['sku']]);
            $skus = [];
            foreach ($products as $product) {
                if ($product->getSku() === $search['sku']) {
                    $skus[(int) $product->getId()] = $search['sku'];
                }
            }
            if ($skus === []) {
                return [];
            }
            $query->where('i.product_id IN (?)', array_keys($skus));
        }

        $rows = $db->fetchAll($query);
        if ($search !== null && $rows !== [] && $skus === null) {
            $products = $this->products->create()->addIdFilter(array_unique(array_column($rows, 'product_id')));
            $skus = [];
            foreach ($products as $product) {
                $skus[(int) $product->getId()] = $product->getSku();
            }
        }
        foreach ($rows as &$row) {
            $row += ['suppressed_until' => null];
            if ($search !== null) {
                $row['current_sku'] = $skus[(int) $row['product_id']] ?? null;
            }
            if (!$evidence) {
                $row['token'] = $this->token($row, $row['revision'] ?? '');
                $row += ['reason' => null];
                unset($row['revision'], $row['fingerprint']);
            }
        }
        unset($row);
        return $rows;
    }

    public function suppress(
        string $storeCode,
        int $issueId,
        string $reason,
        int $days,
        string $actor,
        string $expectedToken
    ): void {
        $storeId = (int) $this->scope->resolve($storeCode)->getId();
        $reason = trim($reason);
        if ($days < 0 || $days > 90 || ($days && !preg_match('/^[^\p{C}]{1,255}$/uD', $reason))
            || !preg_match('/^admin:[1-9][0-9]{0,9}$/D', $actor) || $issueId < 1
        ) {
            throw new InvalidArgumentException((string) __('Give a short reason and choose 1 to 90 days, or clear the suppression.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Queue::MUTE);
        $db->beginTransaction();
        try {
            $watch = $this->queue->watch($storeId, true);
            $issue = $db->fetchRow(
                $db->select()->from($this->resource->getTableName(Queue::ISSUE))
                    ->where('run_id = ?', (int) ($watch['current_id'] ?? 0))->where('issue_id = ?', $issueId)
                    ->where('state != ?', 'resolved')->forUpdate()
            );
            if (!$issue) {
                throw new DomainException((string) __('Review an active issue from the latest completed audit.'));
            }
            $key = ['store_id' => $storeId, 'fingerprint' => $issue['fingerprint']];
            $active = $db->fetchRow(
                $db->select()->from($table)->where('store_id = ?', $storeId)
                    ->where('fingerprint = ?', $issue['fingerprint'])->where('expires_at > ?', gmdate('Y-m-d H:i:s'))
                    ->forUpdate()
            );
            if (!hash_equals($this->token($issue, $active['revision'] ?? ''), $expectedToken)) {
                throw new DomainException((string) __('The suppression changed. Reload the latest audit.'));
            }
            if (!$days && $active) {
                $db->delete($table, ['mute_id = ?' => $active['mute_id']]);
            } elseif ($days) {
                $db->insertOnDuplicate($table, $key + [
                    'actor' => $actor, 'reason' => $reason, 'revision' => bin2hex(random_bytes(16)),
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + $days * 86400)
                ], ['actor', 'reason', 'revision', 'expires_at']);
            }
            // Removing a suppression must not make an older unmuted form valid again.
            $db->update(
                $this->resource->getTableName(Queue::ISSUE),
                ['decision_version' => (int) $issue['decision_version'] + 1],
                ['issue_id = ?' => $issueId]
            );
            $db->commit();
        } catch (Throwable $error) {
            if ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    private function token(array $issue, string $revision): string
    {
        return hash('sha256', implode('|', [
            $issue['run_id'], $issue['issue_id'], $issue['fingerprint'], $issue['decision_version'], $revision
        ]));
    }
}
