<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\BatchSelection;

class Selection
{
    public const LIMIT = 20;
    public const CHECKABLE = ['ready', 'inserted', 'reverted', 'present'];

    public function __construct(private readonly BatchSelection $ids)
    {
    }

    public function routes(StoreUrl $store, array $batch, ?string $ids, array $sources, array $via): array
    {
        $selected = $ids === null ? null : $this->ids->parse($ids, '');
        $routes = [];
        foreach ($batch['items'] as $item) {
            $id = (int) $item['id'];
            if (!in_array($item['status'], self::CHECKABLE, true) || ($selected !== null && !isset($selected[$id]))) {
                continue;
            }
            $path = $item['request_path'];
            $store->url($path);
            $routes[$id] = [
                'id' => $id,
                'identity' => $batch['type'] . ':' . $batch['store_id'] . ':' . $id,
                'expected' => $path,
                'source' => $path,
                'approved' => [$path]
            ];
        }
        if (!$routes || count($routes) > self::LIMIT || ($selected !== null && array_diff_key($selected, $routes))) {
            throw new InvalidArgumentException('Select 1 to 20 eligible batch items using --ids. Omit blocked and excluded IDs.');
        }
        foreach ([$sources, $via] as $index => $entries) {
            foreach ($entries as $entry) {
                if (!preg_match('/^([1-9][0-9]{0,9})=(.+)$/D', $entry, $parts) || !isset($routes[$parts[1]])) {
                    throw new InvalidArgumentException('Use ID=relative-path with an eligible selected ID.');
                }
                $id = (int) $parts[1];
                $path = $parts[2];
                $store->url($path);
                $count = count($routes[$id]['approved']);
                if (($index === 0 && $count !== 1) || ($index === 1 && $count === 1) || $count >= 4
                    || in_array($path, $routes[$id]['approved'], true)
                ) {
                    throw new InvalidArgumentException('Allow one source and up to two distinct intermediate paths per ID.');
                }
                if ($index === 0) {
                    $routes[$id]['source'] = $path;
                }
                $routes[$id]['approved'][] = $path;
            }
        }
        return $routes;
    }
}
