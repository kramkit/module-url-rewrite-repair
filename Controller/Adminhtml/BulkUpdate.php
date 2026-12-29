<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Index;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\SeriesNavigation;
use Magento\Framework\Controller\Result\Redirect;
use Throwable;

abstract class BulkUpdate extends BulkPost
{
    public function execute(): Redirect
    {
        $query = [];
        try {
            $this->validateFormKey();
            $storeCode = $this->storeCode();
            $query['store_code'] = $storeCode;
            $id = $this->postString('batch_id', strlen((string) PHP_INT_MAX));
            if (!preg_match('/\A[1-9][0-9]*\z/', $id) || filter_var($id, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException((string) __('Select a valid batch.'));
            }
            $query['batch_id'] = (int) $id;
            $series = SeriesNavigation::forBatch($this->getRequest()->getPostValue('series_batches', ''), (int) $id);
            if ($series !== '') {
                $query['series_batches'] = $series;
            }
            $confirm = $this->postString('confirm', 64);
            if ($this->postString('reviewed', 1) !== '1' || !preg_match('/\A[a-f0-9]{64}\z/', $confirm)) {
                throw new InvalidArgumentException((string) __('Review the batch and confirm this action.'));
            }
            $this->updateBatch($storeCode, (int) $id, $confirm, $this->actor());
        } catch (DomainException | InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->reportFailure($error);
        }
        return $this->redirectToIndex($query);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    abstract protected function updateBatch(string $storeCode, int $batchId, string $confirm, string $actor): void;
}
