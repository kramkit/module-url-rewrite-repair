<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\BulkUpdate;

class Undo extends BulkUpdate
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::bulk_undo';

    protected function updateBatch(string $storeCode, int $batchId, string $confirm, string $actor): void
    {
        $result = $this->batch->undo($storeCode, $batchId, $confirm, $actor);
        if ($result['state'] === 'reverted') {
            $this->messageManager->addSuccessMessage(__('URL rewrite batch #%1 was undone.', $batchId));
        }
        if (!empty($result['warning'])) {
            $this->messageManager->addWarningMessage($result['warning']);
        }
    }
}
