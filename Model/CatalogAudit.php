<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\Data\StoreInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use Zend_Db_Expr;

class CatalogAudit
{
    public const MONITOR_WINDOW = 500;
    public const MAX_FINDINGS = 100;
    private const MAX_EXCLUDED_IDS = 64;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly ResourceConnection $resource
    ) {
    }

    public function scan(StoreInterface $store, string $type, int $after, int $limit): array
    {
        $next = null;
        if ($type === 'product') {
            // Bound the EAV joins before Magento evaluates scoped status and visibility.
            $window = $limit > self::MAX_FINDINGS ? $limit : max(128, 2 * $limit);
            $db = $this->resource->getConnection();
            $ids = $db->fetchCol(
                $db->select()->from($this->resource->getTableName('catalog_product_website'), ['product_id'])
                    ->where('website_id = ?', (int) $store->getWebsiteId())
                    ->where('product_id > ?', $after)->order('product_id ASC')->limit($window + 1)
            );
            if (!$ids) {
                return ['checked' => 0, 'next_after' => null, 'findings' => []];
            }
            if (count($ids) > $window) {
                array_pop($ids);
                // Even a window made entirely of hidden products must advance the cursor.
                $next = (int) end($ids);
            }
            $entities = $this->catalog->visibleProducts($store);
            // The ordered assignments are unique. Bound the span before expanding a range in memory.
            $first = (int) $ids[0];
            $last = (int) end($ids);
            $gaps = $last - $first + 1 - count($ids);
            $compact = $limit === self::MONITOR_WINDOW && count($ids) >= 2 * self::MAX_EXCLUDED_IDS
                && $gaps > 0 && $gaps <= self::MAX_EXCLUDED_IDS;
            if ($gaps === 0 || $compact) {
                $entities->getSelect()->where('e.entity_id >= ?', $first)->where('e.entity_id <= ?', $last);
                if ($compact) {
                    // An assignment added after the first query must stay outside this page.
                    $entities->addIdFilter(array_diff(range($first, $last), $ids), true);
                }
            } else {
                $entities->addIdFilter($ids);
            }
            // Load scoped values with the visible rows. A missing key must still produce a finding.
            foreach (['url_key', 'url_path'] as $code) {
                $attribute = $entities->getAttribute($code);
                if ($attribute && !$attribute->isScopeGlobal()) {
                    $entities->addAttributeToSelect($code, 'left');
                }
            }
        } else {
            $entities = $this->catalog->categories($store)->addAttributeToFilter('is_active', 1);
        }
        $entities->getSelect()->where('e.entity_id > ?', $after)->order('e.entity_id ASC')->limit($limit + 1);
        $page = $entities->getItems();
        if (count($page) > $limit) {
            array_pop($page);
            $next = (int) array_key_last($page);
        }

        $storeId = (int) $store->getId();
        $expected = [];
        $paths = [];
        foreach ($page as $id => $entity) {
            $expected[$id] = $this->catalog->expected($entity, $storeId);
            if ($expected[$id]) {
                $paths[] = $expected[$id]->getRequestPath();
            }
        }
        $rows = $this->byPath($storeId, $paths);
        $unmatched = $this->classifyUnmatched($storeId, $type, $expected, $rows);
        $findings = [];
        $checked = 0;
        $lastChecked = $after;
        foreach ($expected as $id => $route) {
            // Limit the next write transaction, even when every product is broken.
            if (count($findings) === self::MAX_FINDINGS) {
                $next = $lastChecked;
                break;
            }
            ++$checked;
            $lastChecked = (int) $id;
            if (!$route) {
                $findings[] = [
                    'id' => (int) $id, 'path' => '', 'code' => 'invalid_path',
                    'message' => (string) __('Check the URL key and the generated request path.'),
                    'trace' => []
                ];
                continue;
            }
            $finding = isset($unmatched[$id])
                ? $this->unmatched($route, $unmatched[$id])
                : $this->inspect($route, $rows[$route->getRequestPath()] ?? null);
            if ($finding !== null) {
                $findings[] = $finding;
            }
        }
        return ['checked' => $checked, 'next_after' => $next, 'findings' => $findings];
    }

    /** Fetch exact case-sensitive keys for read-only inspection. Variants still need an individual lookup. */
    public function byPath(int $storeId, array $paths): array
    {
        if (!$paths) {
            return [];
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName('url_rewrite'), [
                'url_rewrite_id', 'request_path', 'entity_type', 'entity_id', 'redirect_type', 'target_path', 'metadata'
            ])
                ->where('store_id = ?', $storeId)
                ->where('request_path IN (?)', $paths)
        );
        return array_column($rows, null, 'request_path');
    }

    /**
     * Batch only unambiguous read-only results. A reserved path takes precedence over another
     * direct rewrite. Keep collation, slash variants and ambiguous ownership in the SQL checks.
     *
     * @return array<int, int> Entity ID to sole direct rewrite ID, or zero for a missing route.
     */
    private function classifyUnmatched(int $storeId, string $type, array $expected, array $rows): array
    {
        $unknown = [];
        $targets = [];
        foreach ($expected as $id => $route) {
            if ($route && !isset($rows[$route->getRequestPath()])
                && $route->getEntityType() === $type && (int) $route->getEntityId() === $id
                && (int) $route->getStoreId() === $storeId
            ) {
                $unknown[$id] = rtrim($route->getRequestPath(), '/');
                $targets[] = $route->getTargetPath();
            }
        }
        if (!$unknown) {
            return [];
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('url_rewrite');
        $direct = $db->fetchAssoc(
            $db->select()->from($table, [
                'entity_id',
                'candidate_count' => new Zend_Db_Expr('COUNT(*)'),
                'context_count' => new Zend_Db_Expr('COUNT(metadata)'),
                'rewrite_id' => new Zend_Db_Expr('MIN(url_rewrite_id)')
            ])
                ->where('store_id = ?', $storeId)->where('entity_type = ?', $type)
                ->where('entity_id IN (?)', array_keys($unknown))->where('redirect_type = 0')
                // A category-context route cannot be a direct claim unless its target matches.
                // A match to any candidate still defers to inspect() for the exact owner.
                ->where('metadata IS NULL OR target_path IN (?)', $targets)
                ->group('entity_id')
        );
        $classified = [];
        // A clear page needs just one test. On a collision preserve the database's collation
        // and check small groups before falling back to individual physical ownership checks.
        $reserved = static function (array $group) use ($db, $table, $storeId): bool {
            $paths = array_values($group);
            foreach ($group as $base) {
                $paths[] = $base . '/';
            }
            return (bool) $db->fetchOne(
                $db->select()->from($table, ['url_rewrite_id'])
                    ->where('store_id = ?', $storeId)->where('request_path IN (?)', $paths)->limit(1)
            );
        };
        $pageIsClear = count($unknown) > 20 && !$reserved($unknown);
        foreach ($pageIsClear ? [$unknown] : array_chunk($unknown, 20, true) as $group) {
            if (!$pageIsClear && $reserved($group)) {
                continue;
            }
            foreach ($group as $id => $base) {
                $claim = $direct[$id] ?? null;
                if (!$claim) {
                    $classified[$id] = 0;
                } elseif ((int) $claim['candidate_count'] === 1 && !(int) $claim['context_count']) {
                    // Only a single ordinary direct row can supply the same evidence as inspect().
                    $classified[$id] = (int) $claim['rewrite_id'];
                }
            }
        }
        return $classified;
    }

    private function unmatched(UrlRewrite $route, int $other): array
    {
        return [
            'id' => (int) $route->getEntityId(), 'path' => $route->getRequestPath(),
            'code' => $other ? 'alternate_path' : 'missing',
            'message' => $other
                ? (string) __('This entity has another direct rewrite (#%1). Review its path before making changes.', $other)
                : (string) __('The expected direct rewrite is missing. Check ownership before restoring it.'),
            'trace' => [$route->getRequestPath(), (string) $route->getTargetPath()]
        ];
    }

    /**
     * Check exact physical ownership first. A collation or slash match still reserves the path.
     */
    public function inspect(UrlRewrite $route, ?array $row = null, bool $lock = false): ?array
    {
        $path = $route->getRequestPath();
        $id = (int) $route->getEntityId();
        if ($row === null) {
            $storeId = (int) $route->getStoreId();
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('url_rewrite');
            $base = rtrim($path, '/');
            $matches = $db->fetchAll(
                $db->select()->from($table)
                    ->where('store_id = ?', $storeId)
                    ->where('request_path IN (?)', [$base, $base . '/'])
                    ->forUpdate($lock)
            );
            $row = array_column($matches, null, 'request_path')[$path] ?? $matches[0] ?? null;
        }
        if ($row !== null) {
            if ($row['request_path'] !== $path || $row['entity_type'] !== $route->getEntityType()
                || (int) $row['entity_id'] !== $id || (int) $row['redirect_type'] !== 0
            ) {
                $code = 'occupied';
                $message = __('Rewrite #%1 already uses this path or a variant (%2 #%3, redirect %4).',
                    $row['url_rewrite_id'], $row['entity_type'], $row['entity_id'], $row['redirect_type']);
            } elseif ($row['target_path'] !== $route->getTargetPath() || $row['metadata'] !== null) {
                $code = 'target_mismatch';
                $message = __('Rewrite #%1 has a different target or route context.', $row['url_rewrite_id']);
            } else {
                return null;
            }
        } else {
            $other = $db->fetchOne(
                $db->select()->from($table, ['url_rewrite_id'])
                    ->where('store_id = ?', $storeId)
                    ->where('entity_type = ?', $route->getEntityType())
                    ->where('entity_id = ?', $id)
                    ->where('redirect_type = 0')
                    ->where('metadata IS NULL OR target_path = ?', $route->getTargetPath())
                    ->limit(1)->forUpdate($lock)
            );
            return $this->unmatched($route, (int) $other);
        }
        return [
            'id' => $id, 'path' => $path, 'code' => $code, 'message' => (string) $message,
            'trace' => [$path, (string) $route->getTargetPath()]
        ];
    }
}
