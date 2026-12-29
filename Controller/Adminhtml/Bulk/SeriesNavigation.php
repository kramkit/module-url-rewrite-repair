<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\BatchSelection;

class SeriesNavigation
{
    /**
     * Validate the optional, ordered list of saved batch IDs for the current page.
     *
     * @param mixed $value
     * @param int $batchId
     * @return string
     */
    public static function forBatch(mixed $value, int $batchId): string
    {
        if ($value === '') {
            return '';
        }
        if (is_string($value) && strlen($value) <= 11 * BatchSelection::SERIES_BATCH_LIMIT - 1
            && preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $value)
        ) {
            $ids = explode(',', $value);
            if (count($ids) <= BatchSelection::SERIES_BATCH_LIMIT && count(array_unique($ids)) === count($ids)
                && max($ids) <= 4294967295 && in_array((string) $batchId, $ids, true)
            ) {
                return $value;
            }
        }
        throw new InvalidArgumentException((string) __('Invalid series links. Open the batch from history.'));
    }
}
