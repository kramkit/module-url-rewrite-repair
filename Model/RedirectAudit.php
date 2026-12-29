<?php

declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class RedirectAudit
{
    public const MAX_PAGE_SIZE = 500;

    private const MAX_HOPS = 20;
    private const COLUMNS = ['url_rewrite_id', 'request_path', 'target_path', 'redirect_type'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @return array{checked: int, next_after: ?int, findings: list<array{
     *     id: int, path: string, code: string, message: string, trace: list<string>
     * }>}
     */
    public function scan(int $storeId, int $after, int $limit): array
    {
        if ($storeId < 1 || $after < 0 || $limit < 1 || $limit > self::MAX_PAGE_SIZE) {
            throw new InvalidArgumentException((string) __(
                'Use a positive store ID, a nonnegative cursor and a page size between 1 and %1.',
                self::MAX_PAGE_SIZE
            ));
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('url_rewrite');
        $page = $connection->fetchAll(
            $connection->select()
                ->from($table, self::COLUMNS)
                ->where('store_id = ?', $storeId)
                ->where('url_rewrite_id > ?', $after)
                ->where('redirect_type > ?', 0)
                ->order('url_rewrite_id ASC')
                ->limit($limit + 1)
        );
        $nextAfter = null;
        if (count($page) > $limit) {
            array_pop($page);
            $nextAfter = (int) $page[array_key_last($page)]['url_rewrite_id'];
        }

        return [
            'checked' => count($page),
            'next_after' => $nextAfter,
            'findings' => $this->auditPage($connection, $table, $storeId, $page),
        ];
    }

    private function auditPage(AdapterInterface $connection, string $table, int $storeId, array $page): array
    {
        $findings = [];
        $active = [];
        $known = [];
        foreach ($page as $row) {
            $id = (int) $row['url_rewrite_id'];
            $path = $row['request_path'];
            if (
                $path !== ''
                && ($path === null || strpbrk($path, '?#') !== false || $this->localPath($path) !== $path)
            ) {
                $label = '[unresolved request path]';
                $findings[$id] = $this->finding($id, $label, 'redirect_source_unresolved', [$label]);
                continue;
            }

            $known[$path] = $row;
            $label = $path === '' ? '/' : $path;
            $active[$id] = [
                'path' => $label,
                'current' => $row,
                'trace' => [$label],
                'visited' => [$id => true],
            ];
        }

        for ($hop = 1; $active !== [] && $hop <= self::MAX_HOPS; ++$hop) {
            $targets = [];
            $pending = [];
            foreach ($active as $id => $branch) {
                $target = (string) $branch['current']['target_path'];
                $destination = $this->classifyTarget($target);
                $targets[$id] = $destination;
                $path = $destination['path'];
                if ($path !== null && !array_key_exists($path, $known)) {
                    $pending[$path] = $path;
                }
            }

            if ($pending !== []) {
                $known += $this->loadTargets($connection, $table, $storeId, $pending);
            }

            foreach ($active as $id => $branch) {
                $destination = $targets[$id];
                $branch['trace'][] = $destination['label'];
                $targetRow = $destination['path'] === null ? null : $known[$destination['path']];
                $code = $destination['code'] ?? $this->evaluateStep($branch, $targetRow, $hop);
                if ($code !== null) {
                    $findings[$id] = $this->finding($id, $branch['path'], $code, $branch['trace']);
                } elseif ($targetRow !== null && (int) $targetRow['redirect_type'] > 0) {
                    $branch['current'] = $targetRow;
                    $branch['visited'][(int) $targetRow['url_rewrite_id']] = true;
                    $active[$id] = $branch;
                    continue;
                }
                unset($active[$id]);
            }
        }

        ksort($findings, SORT_NUMERIC);
        return array_values($findings);
    }

    private function loadTargets(AdapterInterface $connection, string $table, int $storeId, array $pending): array
    {
        $targets = array_fill_keys(array_keys($pending), null);
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, self::COLUMNS)
                ->where('store_id = ?', $storeId)
                ->where('request_path IN (?)', array_values($pending))
        );
        foreach ($rows as $row) {
            $path = $row['request_path'];
            // Database collation may return another spelling. Only exact paths form graph edges.
            if (array_key_exists($path, $targets)) {
                $targets[$path] = $row;
            }
        }

        return $targets;
    }

    private function classifyTarget(string $target): array
    {
        if (preg_match('~^(?:https?://|//)~i', $target) === 1) {
            return ['path' => null, 'label' => '[absolute destination]', 'code' => 'redirect_external_target'];
        }

        $path = $this->localPath($target);
        if ($path === null) {
            return ['path' => null, 'label' => '[unresolved destination]', 'code' => 'redirect_target_unresolved'];
        }

        return ['path' => $path, 'label' => $path === '' ? '/' : $path, 'code' => null];
    }

    private function localPath(string $value): ?string
    {
        $path = substr($value, 0, strcspn($value, '?#'));
        if ($path === '' || preg_match('~[\p{C}\p{Z}:%+<>\\\\]|//|(?:^|/)\.{1,2}(?:/|$)~u', $path) !== 0) {
            return null;
        }

        return ltrim($path, '/');
    }

    private function evaluateStep(array $branch, ?array $target, int $hop): ?string
    {
        if ($target === null) {
            return 'redirect_target_unmatched';
        }

        if ((int) $target['redirect_type'] === 0) {
            return $hop > 1 ? 'redirect_chain' : null;
        }

        $targetId = (int) $target['url_rewrite_id'];
        if ($targetId === (int) $branch['current']['url_rewrite_id']) {
            return 'redirect_self_target';
        }

        if (isset($branch['visited'][$targetId])) {
            return 'redirect_cycle';
        }

        return $hop === self::MAX_HOPS ? 'redirect_depth_limit' : null;
    }

    private function finding(int $id, string $path, string $code, array $trace): array
    {
        $message = match ($code) {
            'redirect_source_unresolved' => __('The stored source path cannot be analyzed as a local route.'),
            'redirect_external_target' => __('The destination URL needs a separate store and reachability check.'),
            'redirect_target_unresolved' => __('The destination cannot be analyzed as an exact local rewrite path.'),
            'redirect_target_unmatched' => __('No exact rewrite in this store. A route may serve the destination.'),
            'redirect_chain' => __('Multiple redirects lead to a non-redirect rewrite.'),
            'redirect_self_target' => __('A rewrite points to its own request path. Review it in the storefront.'),
            'redirect_cycle' => __('The stored redirects return to an earlier request path.'),
            'redirect_depth_limit' => __('The chain exceeds the %1-hop audit limit.', self::MAX_HOPS),
        };

        return ['id' => $id, 'path' => $path, 'code' => $code, 'message' => (string) $message, 'trace' => $trace];
    }
}
