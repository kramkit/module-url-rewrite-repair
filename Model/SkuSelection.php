<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\Data\StoreInterface;

class SkuSelection
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Use one indexed lookup and require exact matches even under a case-insensitive database collation.
     *
     * @return array<int, string> Product ID to reviewed SKU
     */
    public function resolve(StoreInterface $store, array $skus, bool $lock): array
    {
        if (!$skus || count($skus) > BatchSelection::LIMIT) {
            throw new InvalidArgumentException((string) __('Select between 1 and 100 product SKUs.'));
        }
        $positions = [];
        foreach (array_values($skus) as $index => $sku) {
            if (!is_string($sku) || trim($sku) !== $sku || !preg_match('/^[^\p{C}]{1,64}$/uD', $sku)
                || isset($positions[$sku])
            ) {
                throw new InvalidArgumentException((string) __('Check the product SKU at position %1.', $index + 1));
            }
            $positions[$sku] = $index + 1;
        }

        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from(['product' => $this->resource->getTableName('catalog_product_entity')], [
                'entity_id', 'sku'
            ])->join(
                ['site' => $this->resource->getTableName('catalog_product_website')],
                'site.product_id = product.entity_id',
                []
            )->where('site.website_id = ?', (int) $store->getWebsiteId())
                ->where('product.sku IN (?)', array_values($skus))
                ->order('product.entity_id ASC')->forUpdate($lock)
        );
        $result = [];
        foreach ($rows as $row) {
            $sku = (string) $row['sku'];
            if (!isset($positions[$sku])) {
                throw new InvalidArgumentException((string) __('Check SKU spelling, case and uniqueness.'));
            }
            unset($positions[$sku]);
            $result[(int) $row['entity_id']] = $sku;
        }
        if ($positions) {
            throw new InvalidArgumentException((string) __(
                'No exact product match on this website for SKU position %1.',
                reset($positions)
            ));
        }
        return $result;
    }
}
