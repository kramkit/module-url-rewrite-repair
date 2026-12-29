<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use InvalidArgumentException;

class BatchSelection
{
    public const LIMIT = 100;
    public const SERIES_BATCH_LIMIT = 10;

    /** @return array<int, bool> Sorted entity IDs mapped to their inclusion decision. */
    public function parse(string $ids, string $exclude): array
    {
        return $this->parseSelection($ids, $exclude, self::LIMIT, 4096);
    }

    /** @return array<int, bool> Sorted entity IDs mapped to their inclusion decision. */
    public function parseSeries(string $ids, string $exclude): array
    {
        return $this->parseSelection($ids, $exclude, self::LIMIT * self::SERIES_BATCH_LIMIT, 16384);
    }

    private function parseSelection(string $ids, string $exclude, int $limit, int $maxLength): array
    {
        $selected = $this->expand($ids, $limit, $maxLength);
        if (trim($exclude) !== '') {
            foreach ($this->expand($exclude, $limit, $maxLength) as $id => $unused) {
                if (!isset($selected[$id])) {
                    throw new InvalidArgumentException((string) __('Excluded ID %1 is outside the selection.', $id));
                }
                $selected[$id] = false;
            }
        }
        ksort($selected, SORT_NUMERIC);
        return $selected;
    }

    private function expand(string $input, int $limit, int $maxLength): array
    {
        if (strlen($input) > $maxLength) {
            throw new InvalidArgumentException((string) __('The ID list is too long.'));
        }
        $result = [];
        foreach (explode(',', $input) as $part) {
            if (!preg_match('/^([1-9][0-9]{0,9})(?:\s*-\s*([1-9][0-9]{0,9}))?$/D', trim($part), $matches)) {
                throw new InvalidArgumentException((string) __('Use positive IDs or inclusive ranges separated by commas.'));
            }
            $first = (int) $matches[1];
            $last = (int) ($matches[2] ?? $first);
            if ($last < $first || $last > 4294967295 || $last - $first >= $limit) {
                throw new InvalidArgumentException((string) __('Use ascending ranges with up to %1 IDs.', $limit));
            }
            for ($id = $first; $id <= $last; ++$id) {
                $result[$id] = true;
            }
            if (count($result) > $limit) {
                throw new InvalidArgumentException((string) ($limit === self::LIMIT
                    ? __('Select up to %1 distinct IDs per batch.', $limit)
                    : __('Select up to %1 distinct IDs per series.', $limit)));
            }
        }
        return $result;
    }
}
