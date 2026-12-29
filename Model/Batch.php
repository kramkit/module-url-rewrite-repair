<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Closure;
use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\Data\StoreInterface;
use Throwable;

class Batch
{
    public function __construct(
        private readonly StoreScope $scope,
        private readonly BatchSelection $selection,
        private readonly SkuSelection $skus,
        private readonly BatchJournal $journal,
        private readonly ProductPlan $products,
        private readonly CategoryPlan $categories,
        private readonly CmsPlan $pages,
        private readonly ResourceConnection $resource,
        private readonly RewriteStorage $storage,
        private readonly CatalogWriteGuard $writes,
        private readonly Queue $queue
    ) {
    }

    public function preview(
        string $storeCode,
        string $type,
        string $ids,
        string $exclude,
        bool $allowSuffixless,
        string $actor,
        array $skus = []
    ): array {
        $store = $this->scope->resolve($storeCode);
        $skuMap = [];
        if ($skus) {
            if ($type !== 'product' || trim($ids) !== '') {
                throw new InvalidArgumentException((string) __('Use either product SKUs or entity IDs.'));
            }
            $skuMap = $this->skus->resolve($store, $skus, false);
            $ids = implode(',', array_keys($skuMap));
        }
        $selection = $this->selection->parse($ids, $exclude);
        $plan = $this->planner($store, $type, array_keys(array_filter($selection)), false, $allowSuffixless);
        $items = [];
        foreach ($selection as $id => $included) {
            $item = [
                'id' => $id, 'status' => 'excluded', 'request_path' => '', 'target_path' => '', 'message' => ''
            ];
            if ($skuMap) {
                $item['sku'] = $skuMap[$id];
            }
            if ($included) {
                try {
                    $paths = $plan($id);
                    $item['status'] = 'ready';
                    $item['request_path'] = $paths['request_path'];
                    $item['target_path'] = $paths['target_path'];
                } catch (DomainException $error) {
                    $item['status'] = 'blocked';
                    $item['message'] = $error->getMessage();
                    if ($error instanceof RouteConflict) {
                        if ($error->alreadyPresent) {
                            $item['status'] = 'present';
                        }
                        $item['request_path'] = $error->requestPath;
                        $item['target_path'] = $error->targetPath;
                    }
                }
            }
            $items[] = $item;
        }
        return $this->journal->create($store, $type, $allowSuffixless, $items, $actor);
    }

    public function history(string $storeCode): array
    {
        return $this->journal->history($this->scope->resolve($storeCode));
    }

    public function get(string $storeCode, int $batchId): array
    {
        return $this->journal->load($this->scope->resolve($storeCode), $batchId);
    }

    public function apply(string $storeCode, int $batchId, string $confirm, string $actor): array
    {
        return $this->change($storeCode, $batchId, $confirm, $actor, false);
    }

    public function undo(string $storeCode, int $batchId, string $confirm, string $actor): array
    {
        return $this->change($storeCode, $batchId, $confirm, $actor, true);
    }

    private function change(string $storeCode, int $id, string $confirm, string $actor, bool $undo): array
    {
        $store = $this->scope->resolve($storeCode);
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() !== 0) {
            throw new DomainException((string) __('Run the batch outside any other transaction.'));
        }
        $db->beginTransaction();
        try {
            $this->writes->lockRecovery();
            $batch = $this->journal->load($store, $id, true);
            $this->checkApproval($batch, $confirm, $undo);
            $items = $batch['items'];
            $eligible = array_filter(
                $items,
                static fn(array $item): bool => $item['status'] === ($undo ? 'inserted' : 'ready')
            );
            if (!$eligible) {
                throw new DomainException((string) __('This batch contains no eligible changes.'));
            }
            $affected = array_column($eligible, 'id');
            $reviewed = array_column($eligible, 'sku', 'id');
            if (!$undo && $reviewed && (count($reviewed) !== count($affected)
                || $this->skus->resolve($store, array_values($reviewed), true) !== $reviewed)
            ) {
                throw new DomainException((string) __('Product SKU assignments changed. Create a new preview.'));
            }
            $plan = $undo ? null : $this->planner($store, $batch['type'], $affected, true, $batch['allow_suffixless']);
            if ($batch['type'] === 'product' && count($eligible) > 1) {
                $items = $this->changeProducts((int) $store->getId(), $items, $eligible, $plan);
            } else {
                foreach ($undo ? array_reverse($eligible, true) : $eligible as $index => $item) {
                    $items[$index] = $this->changeItem($store, $batch['type'], $item, $plan);
                }
            }
            $this->journal->complete($batch, $items, $actor);
            if ($batch['type'] === 'product') {
                // A batch apply followed by an undo must not reactivate an old single-product preview.
                $db->update(
                    $this->resource->getTableName(CatalogWriteGuard::TABLE),
                    ['product_revision' => new \Zend_Db_Expr('product_revision + 1')],
                    ['guard_id = ?' => 1]
                );
                $this->queue->refreshTrackedStore((int) $store->getId());
            }
            $result = $this->journal->load($store, $id);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $error;
        }
        $warning = $this->storage->invalidate($batch['type'], $affected);
        if ($warning !== null) {
            $result['warning'] = $warning;
        }
        return $result;
    }

    private function checkApproval(array $batch, string $confirm, bool $undo): void
    {
        if ($batch['state'] !== ($undo ? 'applied' : 'preview') || !hash_equals($batch['confirm'], $confirm)) {
            throw new DomainException((string) __('The batch or its confirmation changed. Review its current state.'));
        }
        if (!$undo && $batch['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            throw new DomainException((string) __('The approval window expired. Create a new preview.'));
        }
    }

    private function changeProducts(int $storeId, array $items, array $eligible, ?Closure $plan): array
    {
        $rows = [];
        foreach ($eligible as $index => $item) {
            if ($plan !== null) {
                $this->checkItem($item, $plan);
            }
            $rows[$index] = $this->storage->row('product', $storeId, $item['id'], $item);
        }
        if ($plan === null) {
            $this->storage->removeProducts($storeId, array_reverse($rows, true), $eligible);
        } else {
            $ids = $this->storage->insertProducts($storeId, $rows);
        }
        foreach ($eligible as $index => $item) {
            if ($plan !== null) {
                $items[$index]['rewrite_id'] = $ids[$index];
            }
            $items[$index]['status'] = $plan === null ? 'reverted' : 'inserted';
        }
        return $items;
    }

    private function changeItem(StoreInterface $store, string $type, array $item, ?Closure $plan): array
    {
        $id = $item['id'];
        $row = $this->storage->row($type, (int) $store->getId(), $id, $item);
        if ($plan === null) {
            $this->storage->remove($row, $item['rewrite_id']);
            $item['status'] = 'reverted';
            return $item;
        }

        $this->checkItem($item, $plan);
        $item['rewrite_id'] = $this->storage->insert($row);
        $item['status'] = 'inserted';
        return $item;
    }

    private function checkItem(array $item, Closure $plan): void
    {
        $id = $item['id'];
        try {
            $current = $plan($id);
        } catch (DomainException $error) {
            throw new DomainException((string) __('Review ID %1 again. %2', $id, $error->getMessage()), 0, $error);
        }
        if ($current['request_path'] !== $item['request_path'] || $current['target_path'] !== $item['target_path']) {
            throw new DomainException((string) __('The route for ID %1 changed. Create a new preview.', $id));
        }
    }

    private function planner(
        StoreInterface $store,
        string $type,
        array $ids,
        bool $lock,
        bool $allowSuffixless
    ): Closure {
        $planner = match ($type) {
            'product' => $this->products,
            'category' => $this->categories,
            'cms' => $this->pages,
            default => throw new InvalidArgumentException((string) __('Choose product, category or cms.'))
        };
        if ($type === 'product' && $ids) {
            try {
                return $this->products->prepare($store, $ids, $lock, $allowSuffixless);
            } catch (DomainException $error) {
                // Preserve a blocked outcome for each requested item on a scope-wide conflict.
                return static fn(int $id): array => throw $error;
            }
        }
        return static fn(int $id): array => $planner->build($store, $id, $lock, $allowSuffixless);
    }
}
