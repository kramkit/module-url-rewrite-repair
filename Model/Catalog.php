<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\Collection as Categories;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection as Products;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductFactory;
use Magento\CatalogUrlRewrite\Model\Category\CanonicalUrlRewriteGenerator as CategoryGenerator;
use Magento\CatalogUrlRewrite\Model\Product\CanonicalUrlRewriteGenerator as ProductGenerator;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\GroupRepositoryInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

class Catalog
{
    public function __construct(
        private readonly ProductFactory $products,
        private readonly CategoryFactory $categories,
        private readonly GroupRepositoryInterface $groups,
        private readonly Visibility $visibility,
        private readonly ProductGenerator $productGenerator,
        private readonly CategoryGenerator $categoryGenerator
    ) {
    }

    public function products(StoreInterface $store): Products
    {
        return $this->products->create()
            ->setStoreId((int) $store->getId())
            ->addWebsiteFilter([(int) $store->getWebsiteId()])
            ->addAttributeToSelect(['url_key', 'url_path']);
    }

    public function visibleProducts(StoreInterface $store): Products
    {
        return $this->products($store)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => $this->visibility->getVisibleInSiteIds()]);
    }

    public function categories(StoreInterface $store): Categories
    {
        return $this->categories->create()
            ->setStoreId((int) $store->getId())
            ->addAttributeToSelect(['url_key', 'url_path'])
            ->addFieldToFilter('path', ['like' => '1/' . $this->rootCategoryId($store) . '/%']);
    }

    public function rootCategoryId(StoreInterface $store): int
    {
        return (int) $this->groups->get((int) $store->getStoreGroupId())->getRootCategoryId();
    }

    public function expected(Product|Category $entity, int $storeId): ?UrlRewrite
    {
        if (trim((string) $entity->getUrlKey()) === '') {
            return null;
        }
        $generator = $entity instanceof Product ? $this->productGenerator : $this->categoryGenerator;
        $rewrites = $generator->generate($storeId, $entity);
        if (count($rewrites) !== 1) {
            return null;
        }
        $rewrite = reset($rewrites);
        $path = (string) $rewrite->getRequestPath();
        if ($path === '' || mb_strlen($path) > 255 || preg_match('~[\p{C}\p{Z}?#:%+\\\\]|^/|//|(?:^|/)\.{1,2}(?:/|$)~u', $path) !== 0) {
            return null;
        }
        return $rewrite;
    }
}
