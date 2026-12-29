<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Closure;
use Magento\Cms\Helper\Page;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Route\ConfigInterface as RouteConfig;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreIsInactiveException;
use Magento\UrlRewrite\Model\CompositeUrlFinder;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

class RouteSafety
{
    private const RESERVED_SEGMENTS = [
        'admin', 'api', 'graphql', 'media', 'pub', 'rest', 'static',
        'favicon.ico', 'health_check.php', 'index.php', 'robots.txt', 'sitemap.xml'
    ];

    public function __construct(
        private readonly CatalogAudit $audit,
        private readonly CompositeUrlFinder $finder,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly RouteConfig $routes,
        private readonly DeploymentConfig $deployment,
        private readonly StoreRepositoryInterface $stores
    ) {
    }

    /**
     * Preview can share a read of exact paths. Never carry these rows into a write.
     * Apply only groups absence checks under repeatable-read InnoDB range locks.
     * A possible alias, slash variant or changed path falls back to individual inspection.
     *
     * @return Closure(UrlRewrite): void
     */
    public function productCheck(int $storeId, array $values, string $suffix, bool $lock): Closure
    {
        $clear = $exact = [];
        $db = $this->resource->getConnection();
        $grouped = !$lock;
        if ($lock && count($values) > 1 && $db->getTransactionLevel() === 1) {
            $isolation = $db->fetchRow("SHOW SESSION VARIABLES LIKE 'transaction_isolation'");
            $grouped = ($isolation['Value'] ?? '') === 'REPEATABLE-READ';
        }
        if ($grouped && count($values) > 1) {
            if (!$lock) {
                $paths = array_map(static fn(array $item): string => (string) $item['url_key'] . $suffix, $values);
                $exact = $this->audit->byPath($storeId, array_values($paths));
                foreach ($paths as $id => $path) {
                    if (isset($exact[$path])) {
                        unset($values[$id]);
                    }
                }
            }
            foreach (array_chunk($values, 20, true) as $group) {
                $clear += $this->emptyRoutes($storeId, $group, $suffix, $lock);
            }
        }
        return function (UrlRewrite $route) use ($storeId, $lock, $clear, $exact): void {
            $id = (int) $route->getEntityId();
            if ($route->getEntityType() === 'product' && (int) $route->getStoreId() === $storeId
                && $route->getTargetPath() === 'catalog/product/view/id/' . $id
            ) {
                $path = $route->getRequestPath();
                if (($clear[$id] ?? null) === $path) {
                    $this->checkFinder($route);
                    return;
                }
                if (isset($exact[$path])) {
                    $this->requireMissing($route, $exact[$path], false);
                }
            }
            $this->assertAvailable($route, $lock);
        };
    }

    private function emptyRoutes(int $storeId, array $group, string $suffix, bool $lock): array
    {
        $paths = $targets = $requests = [];
        foreach ($group as $id => $values) {
            $path = (string) $values['url_key'] . $suffix;
            $target = 'catalog/product/view/id/' . $id;
            $paths[$id] = $path;
            array_push($requests, $path, $path . '/', $target, $target . '/');
            array_push($targets, $target, $target . '/', '/' . $target, '/' . $target . '/');
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('url_rewrite'), ['url_rewrite_id'])
            ->where('store_id = ?', $storeId)->limit(1)->forUpdate($lock);
        if ($db->fetchOne((clone $query)->where('request_path IN (?)', $requests))) {
            return [];
        }
        $query->where('redirect_type = 0');
        // A category-context row with an unrelated target cannot be a direct route.
        // Keep the independent target lookup across all owners, including custom rewrites.
        $direct = (clone $query)->where('entity_type = ?', 'product')
            ->where('entity_id IN (?)', array_keys($paths))
            ->where('metadata IS NULL OR target_path IN (?)', $targets);
        if ($db->fetchOne($direct) || $db->fetchOne($query->where('target_path IN (?)', $targets))) {
            return [];
        }
        return $paths;
    }

    private function requireMissing(UrlRewrite $route, ?array $row, bool $lock): void
    {
        $finding = $this->audit->inspect($route, $row, $lock);
        if ($finding === null) {
            throw new RouteConflict(
                __('The expected rewrite is already present.'),
                $route->getRequestPath(),
                $route->getTargetPath(),
                alreadyPresent: true
            );
        }
        if ($finding['code'] !== 'missing') {
            throw new RouteConflict($finding['message'], $route->getRequestPath(), $route->getTargetPath());
        }
    }

    public function assertAvailable(UrlRewrite $route, bool $lock): void
    {
        $path = $route->getRequestPath();
        $target = $route->getTargetPath();
        $storeId = (int) $route->getStoreId();
        $this->requireMissing($route, null, $lock);
        $this->checkFinder($route);
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('url_rewrite');
        $canonical = $db->fetchOne(
            $db->select()->from($table, ['url_rewrite_id'])
                ->where('store_id = ?', $storeId)
                ->where('request_path IN (?)', [$target, $target . '/'])->limit(1)->forUpdate($lock)
        );
        if ($canonical) {
            throw new RouteConflict(__('A rewrite intercepts the canonical target. Review the target route.'), $path, $target);
        }

        $alias = $db->fetchOne(
            $db->select()->from($table, ['url_rewrite_id'])
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->where('target_path IN (?)', [$target, $target . '/', '/' . $target, '/' . $target . '/'])
                ->limit(1)->forUpdate($lock)
        );
        if ($alias) {
            throw new RouteConflict(__('Rewrite #%1 already points directly to the canonical target.', $alias), $path, $target);
        }
    }

    private function checkFinder(UrlRewrite $route): void
    {
        $path = $route->getRequestPath();
        $target = $route->getTargetPath();
        $storeId = (int) $route->getStoreId();
        if ($this->finder->findOneByData(['store_id' => $storeId, 'request_path' => $path])) {
            throw new RouteConflict(__('Magento already resolves this path. Review the existing route.'), $path, $target);
        }
        if ($this->finder->findOneByData(['store_id' => $storeId, 'request_path' => $target])) {
            throw new RouteConflict(__('A rewrite intercepts the canonical target. Review the target route.'), $path, $target);
        }
    }

    public function assertUnreserved(UrlRewrite $route): void
    {
        $path = $route->getRequestPath();
        $target = $route->getTargetPath();
        $storeId = (int) $route->getStoreId();
        $first = explode('/', $path, 2)[0];
        $lower = strtolower($first);
        if (in_array($lower, self::RESERVED_SEGMENTS, true)
            || $lower === strtolower((string) $this->deployment->get('backend/frontName'))
            || $this->routes->getRouteByFrontName($first, Area::AREA_FRONTEND) !== false
            || ($lower !== $first && $this->routes->getRouteByFrontName($lower, Area::AREA_FRONTEND) !== false)
        ) {
            throw new RouteConflict(__('This path uses a reserved storefront route. Choose another URL key.'), $path, $target);
        }

        if ($this->config->isSetFlag(Store::XML_PATH_STORE_IN_URL) && $this->isStoreCode($first)) {
            throw new RouteConflict(__('This path begins with an active store code. Choose another URL key.'), $path, $target);
        }

        foreach ([Page::XML_PATH_HOME_PAGE, Page::XML_PATH_NO_ROUTE_PAGE, Page::XML_PATH_NO_COOKIES_PAGE] as $setting) {
            $identifier = (string) $this->config->getValue($setting, ScopeInterface::SCOPE_STORE, $storeId);
            if (strcasecmp(trim($identifier, '/'), $path) === 0) {
                throw new RouteConflict(__('This URL belongs to a configured storefront utility page.'), $path, $target);
            }
        }
    }

    private function isStoreCode(string $segment): bool
    {
        try {
            $this->stores->getActiveStoreByCode($segment);
            return true;
        } catch (NoSuchEntityException | StoreIsInactiveException) {
            return false;
        }
    }
}
