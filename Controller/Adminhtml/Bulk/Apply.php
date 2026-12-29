<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\BulkUpdate;

class Apply extends BulkUpdate
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::bulk_apply';

    protected function updateBatch(string $storeCode, int $batchId, string $confirm, string $actor): void
    {
        $result = $this->batch->apply($storeCode, $batchId, $confirm, $actor);
        if ($result['state'] === 'applied') {
            $this->messageManager->addSuccessMessage(__('URL rewrite batch #%1 was applied.', $batchId));
        }
        if (!empty($result['warning'])) {
            $this->messageManager->addWarningMessage($result['warning']);
        }
    }
}
