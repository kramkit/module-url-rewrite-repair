<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Magento\CatalogUrlRewrite\Model\CategoryUrlPathGenerator;
use Magento\CatalogUrlRewrite\Model\ProductUrlPathGenerator;
use Magento\Cms\Helper\Page;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\Store;

/**
 * Store objects and URL generators can cache settings while a terminal waits for approval.
 * Read the routing inputs directly on each side of the prompt without clearing shared caches.
 */
class ReviewContext
{
    private const PATHS = [
        ProductUrlPathGenerator::XML_PATH_PRODUCT_URL_SUFFIX,
        CategoryUrlPathGenerator::XML_PATH_CATEGORY_URL_SUFFIX,
        Store::XML_PATH_STORE_IN_URL,
        Page::XML_PATH_HOME_PAGE,
        Page::XML_PATH_NO_ROUTE_PAGE,
        Page::XML_PATH_NO_COOKIES_PAGE,
        'catalog/seo/generate_category_product_rewrites',
        'catalog/seo/product_use_categories',
        'catalog/seo/product_rewrite_context'
    ];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function snapshot(): array
    {
        $db = $this->resource->getConnection();
        return [
            $db->fetchAll(
                $db->select()->from($this->resource->getTableName('core_config_data'), [
                    'scope', 'scope_id', 'path', 'value'
                ])->where('path IN (?)', self::PATHS)->order('config_id')
            ),
            $db->fetchAll(
                $db->select()->from($this->resource->getTableName('store'), [
                    'store_id', 'code', 'website_id', 'group_id', 'is_active'
                ])->order('store_id')
            )
        ];
    }
}
