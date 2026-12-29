<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use Magento\Framework\App\ResourceConnection;
use RuntimeException;
use Throwable;

class Repair
{
    private const HISTORY = 'kramkit_url_rewrite_repair';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreScope $scope,
        private readonly ProductPlan $products,
        private readonly Catalog $catalog,
        private readonly RouteClaims $claims,
        private readonly RewriteStorage $storage,
        private readonly CatalogWriteGuard $writes,
        private readonly Queue $queue
    ) {
    }

    public function history(string $storeCode): array
    {
        $store = $this->scope->resolve($storeCode);
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::HISTORY))
                ->where('store_id = ?', (int) $store->getId())->order('repair_id DESC')->limit(100)
        );
        return array_map($this->normalizeIds(...), $rows);
    }

    public function run(string $storeCode, string $action, int $id, ?string $confirm = null): array
    {
        if ($id < 1 || $id > 4294967295 || !in_array($action, ['insert', 'undo'], true)) {
            throw new InvalidArgumentException('Choose one product ID to restore or one repair ID to undo.');
        }
        $store = $this->scope->resolve($storeCode);
        $storeId = (int) $store->getId();
        $db = $this->resource->getConnection();
        $apply = $confirm !== null;
        if ($apply) {
            if ($db->getTransactionLevel() !== 0) {
                throw new DomainException('Start this repair outside any existing database transaction.');
            }
            $db->beginTransaction();
        }
        try {
            if ($apply) {
                $this->writes->lockRecovery();
            }
            if ($action === 'undo') {
                $this->claims->assertScope($store, $apply);
            }
            $plan = $action === 'insert'
                ? $this->products->build($store, $id, $apply)
                : $this->undoPlan($storeId, $id, $apply);
            $preview = ['action' => $action, 'store' => $storeCode] + $plan;
            // Bind a preview to the last operation so an undo cannot reactivate an old insert token.
            $lastId = (int) $db->fetchOne(
                $db->select()->from($this->resource->getTableName(self::HISTORY), ['repair_id'])
                    ->where('store_id = ?', $storeId)->where('product_id = ?', $plan['product_id'])
                    ->order('repair_id DESC')->limit(1)
            );
            $revision = $db->fetchOne(
                $db->select()->from($this->resource->getTableName(CatalogWriteGuard::TABLE), ['product_revision'])
                    ->where('guard_id = ?', 1)
            );
            $now = time();
            $expires = $now + 1800;
            if ($apply) {
                if (!preg_match('/^([1-9][0-9]{9})\.[a-f0-9]{64}$/D', $confirm, $parts)
                    || (int) $parts[1] <= $now || (int) $parts[1] > $expires
                ) {
                    throw new DomainException('The confirmation is invalid or expired. Preview the operation again.');
                }
                $expires = (int) $parts[1];
            }
            $scope = [
                (int) $store->getWebsiteId(), (int) $store->getStoreGroupId(), $this->catalog->rootCategoryId($store)
            ];
            $token = $expires . '.' . hash('sha256', json_encode(
                [$preview, $scope, $lastId, (int) $revision, $expires],
                JSON_THROW_ON_ERROR
            ));
            if (!$apply) {
                return ['status' => 'preview', 'confirm' => $token, 'expires_at' => gmdate('c', $expires)] + $preview;
            }
            if (!hash_equals($token, $confirm)) {
                throw new DomainException('The confirmation does not match the current plan. Preview it again.');
            }
            $result = $action === 'insert' ? $this->insert($plan) : $this->undo($plan);
            $this->queue->refreshTrackedStore($storeId);
            $db->commit();
        } catch (Throwable $error) {
            if ($apply && $db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $error;
        }

        $warning = $this->storage->invalidate('product', [$plan['product_id']]);
        if ($warning !== null) {
            $result['warning'] = $warning;
        }
        return $result + $preview;
    }

    private function insert(array $plan): array
    {
        $db = $this->resource->getConnection();
        $plan['rewrite_id'] = $this->storage->insert($this->productRow($plan));
        $history = $this->resource->getTableName(self::HISTORY);
        $db->insert($history, $plan);
        return [
            'status' => 'inserted',
            'repair_id' => (int) $db->lastInsertId($history),
            'rewrite_id' => $plan['rewrite_id']
        ];
    }

    private function undoPlan(int $storeId, int $id, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $plan = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::HISTORY), [
                'repair_id', 'store_id', 'product_id', 'rewrite_id', 'request_path', 'target_path'
            ])->where('store_id = ?', $storeId)->where('repair_id = ?', $id)
                ->where('reverted_at IS NULL')->forUpdate($lock)
        );
        if (!$plan) {
            throw new DomainException('No open repair with this ID exists in the selected store.');
        }
        $plan = $this->normalizeIds($plan);
        if (!$lock) {
            $this->storage->verify($this->productRow($plan), $plan['rewrite_id'], false);
        }
        return $plan;
    }

    private function normalizeIds(array $record): array
    {
        foreach (['repair_id', 'store_id', 'product_id', 'rewrite_id'] as $field) {
            $record[$field] = (int) $record[$field];
        }
        return $record;
    }

    private function undo(array $plan): array
    {
        $db = $this->resource->getConnection();
        $this->storage->remove($this->productRow($plan), $plan['rewrite_id']);
        $updated = $db->update(
            $this->resource->getTableName(self::HISTORY),
            ['reverted_at' => gmdate('Y-m-d H:i:s')],
            ['repair_id = ?' => $plan['repair_id'], 'reverted_at IS NULL']
        );
        if ($updated !== 1) {
            throw new RuntimeException('Undo could not update the expected records.');
        }
        return ['status' => 'reverted'];
    }

    private function productRow(array $plan): array
    {
        return $this->storage->row('product', $plan['store_id'], $plan['product_id'], $plan);
    }
}
