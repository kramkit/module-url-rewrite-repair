<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\Issues;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;

class Query
{
    public static function filter(mixed $value): string
    {
        if (!is_string($value) || !array_key_exists($value, Issues::getFilters())) {
            throw new InvalidArgumentException((string) __('Select an issue filter.'));
        }
        return $value;
    }

    public static function run(mixed $value, bool $required = false): int
    {
        return self::integer($value, $required ? 1 : 0, 4294967295)
            ?? throw new InvalidArgumentException((string) __('Select a valid completed run.'));
    }

    public static function page(mixed $value): int
    {
        return self::integer($value, 1, History::MAX_PAGE)
            ?? throw new InvalidArgumentException((string) __('Select a valid issue page.'));
    }

    /** @return array{sku?: string, product_id?: int, path?: string} */
    public static function search(mixed $sku, mixed $productId, mixed $path): array
    {
        $search = [];
        if ($sku !== '') {
            if (!is_string($sku) || !preg_match('/\A[^\p{Cc}]{1,64}\z/u', $sku)) {
                throw new InvalidArgumentException((string) __('Enter an exact SKU of up to 64 characters.'));
            }
            $search['sku'] = $sku;
        }
        if ($productId !== '') {
            $search['product_id'] = self::integer($productId, 1, 4294967295)
                ?? throw new InvalidArgumentException((string) __('Enter a valid product ID.'));
        }
        if ($path !== '') {
            if (!is_string($path) || !preg_match('/\A[^\p{Cc}]{1,255}\z/u', $path)) {
                throw new InvalidArgumentException((string) __('Enter an exact reported path of up to 255 characters.'));
            }
            $search['path'] = $path;
        }
        return $search;
    }

    private static function integer(mixed $value, int $minimum, int $maximum): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = ltrim($value, '0') ?: '0';
        } elseif (!is_int($value)) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum],
        ]);
        return $integer === false ? null : $integer;
    }
}
