<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Closure;
use Magento\Catalog\Model\ResourceModel\Category;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\CatalogUrlRewrite\Model\CategoryUrlPathGenerator;
use Magento\CatalogUrlRewrite\Model\ProductUrlPathGenerator;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

class RouteClaims
{
    public const KEY_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N}\p{M}._-]*$/uD';
    public const SUFFIX_PATTERN = '/^\.[a-zA-Z0-9]{1,12}$/D';
    private const CANDIDATE_LIMIT = 256;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly CmsScope $cms,
        private readonly Category $categoryResource,
        private readonly Product $productResource,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function assertScope(StoreInterface $store, bool $lock): void
    {
        if ($this->productResource->getLinkField() !== 'entity_id'
            || $this->categoryResource->getLinkField() !== 'entity_id'
        ) {
            throw new RouteConflict(__('Staged catalogs require a separate ownership review.'));
        }
        $this->cms->assertUnstaged();

        if (!$lock) {
            return;
        }
        $db = $this->resource->getConnection();
        $current = $db->fetchRow(
            $db->select()->from($this->resource->getTableName('store'), ['code', 'website_id', 'group_id', 'is_active'])
                ->where('store_id = ?', (int) $store->getId())->forUpdate()
        );
        if (!$current || $current['code'] !== $store->getCode() || (int) $current['is_active'] !== 1
            || (int) $current['website_id'] !== (int) $store->getWebsiteId()
            || (int) $current['group_id'] !== (int) $store->getStoreGroupId()
        ) {
            throw new RouteConflict(__('The selected store scope changed. Review the active store and preview again.'));
        }
        $root = $db->fetchOne(
            $db->select()->from($this->resource->getTableName('store_group'), ['root_category_id'])
                ->where('group_id = ?', (int) $store->getStoreGroupId())->forUpdate()
        );
        if ((int) $root < 1 || (int) $root !== $this->catalog->rootCategoryId($store)) {
            throw new RouteConflict(__('The store category root changed. Review the store setup and preview again.'));
        }
    }

    /**
     * Prove absence only for exact, direct product paths within this plan. An ambiguous
     * group repeats the full store-specific checks. Never share the result across calls.
     *
     * @return Closure(UrlRewrite): void
     */
    public function productCheck(StoreInterface $store, array $values, string $suffix, bool $lock): Closure
    {
        $storeId = (int) $store->getId();
        $groups = $positions = $clear = [];
        if (count($values) > 1 && count($values) <= BatchSelection::LIMIT && $this->canGroup($lock)) {
            foreach (array_chunk($values, 20, true) as $group => $items) {
                foreach ($items as $id => $item) {
                    $key = (string) $item['url_key'];
                    if (preg_match(self::KEY_PATTERN, $key) && mb_strlen($key . $suffix) <= 255) {
                        $groups[$group][$id] = $key;
                        $positions[$id] = $group;
                    }
                }
            }
        }
        return function (UrlRewrite $route) use ($store, $storeId, $groups, $positions, $suffix, $lock, &$clear): void {
            $id = (int) $route->getEntityId();
            $group = $positions[$id] ?? null;
            if ($group !== null && (int) $route->getStoreId() === $storeId && $route->getEntityType() === 'product'
                && $route->getRequestPath() === $groups[$group][$id] . $suffix
            ) {
                // Defer this work until a path in the group needs repair. Healthy pages need no owner queries.
                $clear[$group] ??= $this->noCompetingOwners($store, $groups[$group], $suffix, $lock);
                if ($clear[$group]) {
                    // Magento and extensions may supply a CMS owner beyond the stored rows.
                    if ($this->cms->nativePageId($route->getRequestPath(), $storeId)) {
                        throw new RouteConflict(
                            __('An active CMS page uses this identifier.'),
                            $route->getRequestPath(),
                            $route->getTargetPath()
                        );
                    }
                    return;
                }
            }
            $this->assertUnclaimed($store, $route, $lock);
        };
    }

    private function canGroup(bool $lock): bool
    {
        if (!$lock) {
            return true;
        }
        $db = $this->resource->getConnection();
        return $db->getTransactionLevel() === 1
            && ($db->fetchRow("SHOW SESSION VARIABLES LIKE 'transaction_isolation'")['Value'] ?? '') === 'REPEATABLE-READ';
    }

    private function noCompetingOwners(StoreInterface $store, array $keys, string $suffix, bool $lock): bool
    {
        $paths = array_map(static fn(string $key): string => $key . $suffix, $keys);
        if ($this->cms->hasCandidate($paths, $lock)
            || $this->candidateIds($this->productResource, $store, $keys, $lock, true) !== []
        ) {
            return false;
        }
        $categorySuffix = $this->suffix(CategoryUrlPathGenerator::XML_PATH_CATEGORY_URL_SUFFIX, (int) $store->getId());
        $bases = [];
        foreach ($paths as $path) {
            if (str_ends_with($path, $categorySuffix)) {
                $bases[] = substr($path, 0, strlen($path) - strlen($categorySuffix));
            }
        }
        return !$bases || $this->candidateIds($this->categoryResource, $store, $bases, $lock) === [];
    }

    public function assertUnclaimed(StoreInterface $store, UrlRewrite $route, bool $lock): void
    {
        $type = $route->getEntityType();
        $id = (int) $route->getEntityId();
        $path = $route->getRequestPath();
        $target = $route->getTargetPath();
        $storeId = (int) $store->getId();

        if ($type !== 'cms-page' && ($this->cms->claims($path, $storeId, $lock)
            || $this->cms->nativePageId($path, $storeId))
        ) {
            throw new RouteConflict(__('An active CMS page uses this identifier.'), $path, $target);
        }

        $productSuffix = $this->suffix(ProductUrlPathGenerator::XML_PATH_PRODUCT_URL_SUFFIX, $storeId);
        if (str_ends_with($path, $productSuffix)) {
            $base = substr($path, 0, strlen($path) - strlen($productSuffix));
            if ($this->productClaims($store, $base, $type === 'product' ? $id : null, $lock)) {
                throw new RouteConflict(__('Another product on this website claims the URL key or path.'), $path, $target);
            }
        }

        $categorySuffix = $this->suffix(CategoryUrlPathGenerator::XML_PATH_CATEGORY_URL_SUFFIX, $storeId);
        if (str_ends_with($path, $categorySuffix)) {
            $base = substr($path, 0, strlen($path) - strlen($categorySuffix));
            $categoryIds = $this->categoryClaims($store, $base, $lock);
            if ($type === 'category') {
                $categoryIds = array_diff($categoryIds, [$id]);
            }
            if ($categoryIds) {
                throw new RouteConflict(__('A category in the store tree claims this key or path.'), $path, $target);
            }
        }
    }

    private function suffix(string $setting, int $storeId): string
    {
        return (string) $this->config->getValue($setting, ScopeInterface::SCOPE_STORE, $storeId);
    }

    private function productClaims(StoreInterface $store, string $base, ?int $exclude, bool $lock): bool
    {
        if ($this->matchingProduct($store, $base, $lock, $exclude)) {
            return true;
        }

        $separator = strrpos($base, '/');
        if ($separator === false) {
            return false;
        }
        $categories = $this->categoryClaims($store, substr($base, 0, $separator), $lock);
        if (!$categories) {
            return false;
        }

        return $this->matchingProduct($store, substr($base, $separator + 1), $lock, null, $categories);
    }

    private function matchingProduct(
        StoreInterface $store,
        string $key,
        bool $lock,
        ?int $exclude,
        array $categories = []
    ): bool {
        $ids = $this->candidateIds($this->productResource, $store, [$key], $lock);
        if ($ids !== null && $exclude !== null) {
            unset($ids[$exclude]);
        }
        if ($ids === []) {
            return false;
        }
        // Keep Magento's scoped value fallback and website membership, including disabled products.
        $products = $this->catalog->products($store)->addAttributeToFilter([
            ['attribute' => 'url_key', 'eq' => $key],
            ['attribute' => 'url_path', 'eq' => $key]
        ], null, 'left');
        if ($ids !== null) {
            $products->addIdFilter(array_keys($ids));
        } elseif ($exclude !== null) {
            $products->addAttributeToFilter('entity_id', ['neq' => $exclude]);
        }
        if ($categories) {
            $products->getSelect()->join(
                ['url_category_product' => $this->resource->getTableName('catalog_category_product')],
                $this->resource->getConnection()->quoteInto(
                    'url_category_product.product_id = e.entity_id AND url_category_product.category_id IN (?)',
                    $categories
                ),
                []
            );
        }
        $products->getSelect()->limit(1)->forUpdate($lock);
        return (bool) $products->getItems();
    }

    private function categoryClaims(StoreInterface $store, string $base, bool $lock): array
    {
        if ($base === '') {
            return [];
        }
        $parts = explode('/', $base);
        $ids = $this->candidateIds($this->categoryResource, $store, array_unique([$base, ...$parts]), $lock);
        if ($ids === []) {
            return [];
        }
        $stored = $this->catalog->categories($store)->addAttributeToFilter('url_path', ['eq' => $base], 'left');
        if ($ids !== null) {
            $stored->addIdFilter(array_keys($ids));
        }
        $stored->getSelect()->forUpdate($lock);
        $parents = [$this->catalog->rootCategoryId($store)];
        foreach ($parts as $part) {
            $children = $this->catalog->categories($store)
                ->addAttributeToFilter('parent_id', ['in' => $parents])
                ->addAttributeToFilter('url_key', ['eq' => $part], 'left');
            if ($ids !== null) {
                $children->addIdFilter(array_keys($ids));
            }
            $children->getSelect()->forUpdate($lock);
            $parents = array_keys($children->getItems());
            if (!$parents) {
                break;
            }
        }
        return array_unique(array_merge(array_keys($stored->getItems()), $parents));
    }

    /**
     * Every effective key must occur in a default or scoped row. Compare with the column's
     * own collation. Lock both ranges on apply, even when no owner currently matches.
     * Null requests the full Magento ownership check for unusual or high-fanout data.
     *
     * @return array<int, true>|null
     */
    private function candidateIds(
        Product|Category $resource,
        StoreInterface $store,
        array $values,
        bool $lock,
        bool $excludeOwnKeys = false
    ): ?array {
        $attributes = [];
        foreach (['url_key', 'url_path'] as $code) {
            $attribute = $resource->getAttribute($code);
            if (!$attribute || !$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
                return null;
            }
            $attributes[$attribute->getBackend()->getTable()][] = (int) $attribute->getId();
        }
        $db = $this->resource->getConnection();
        $ids = [];
        foreach ($attributes as $table => $attributeIds) {
            $query = $db->select()->from($table, ['entity_id'])
                ->where('attribute_id IN (?)', $attributeIds)
                ->where('store_id IN (?)', [0, (int) $store->getId()])
                ->where('value IN (?)', array_values($values));
            if ($excludeOwnKeys) {
                // Exclude one ID per key in SQL, never the whole selection. Two selected
                // products can claim collating keys or each other's default URL paths.
                $other = [];
                foreach ($values as $owner => $key) {
                    $other[] = '(' . $db->quoteInto('value = ?', $key)
                        . ' AND ' . $db->quoteInto('entity_id <> ?', (int) $owner) . ')';
                }
                $query->where(implode(' OR ', $other));
            }
            $matches = $db->fetchCol($query->limit(self::CANDIDATE_LIMIT + 1)->forUpdate($lock));
            if (count($matches) > self::CANDIDATE_LIMIT) {
                return null;
            }
            foreach ($matches as $id) {
                $ids[(int) $id] = true;
            }
        }
        return $ids;
    }
}
