<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * An import can replace a rewrite without changing its ID or any of its fields.
 */
class ProductOwnership
{
    public const TABLE = 'kramkit_url_rewrite_ownership';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function record(int $rewriteId, int $storeId, int $productId): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), [
            'rewrite_id' => $rewriteId,
            'store_id' => $storeId,
            'product_id' => $productId
        ]);
    }

    public function forget(int $rewriteId): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['rewrite_id = ?' => $rewriteId]
        );
    }

    public function relinquish(array $productIds, ?int $storeId = null): void
    {
        foreach (array_chunk($productIds, 500) as $chunk) {
            $where = ['product_id IN (?)' => $chunk];
            if ($storeId !== null) {
                $where['store_id = ?'] = $storeId;
            }
            $this->resource->getConnection()->delete($this->resource->getTableName(self::TABLE), $where);
        }
    }
}
