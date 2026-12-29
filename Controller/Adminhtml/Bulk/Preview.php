<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\BulkRestore;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\BulkPost;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\BatchSeries;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Preview extends BulkPost
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::bulk_preview';

    public function __construct(
        Context $context,
        Batch $batch,
        LoggerInterface $logger,
        private readonly BatchSeries $series,
        private readonly StoreScope $scope
    ) {
        parent::__construct($context, $batch, $logger);
    }

    public function execute(): Redirect
    {
        $query = [];
        try {
            $this->validateFormKey();
            $storeCode = $this->storeCode();
            $query['store_code'] = $storeCode;
            $type = $this->postString('type', 8);
            if (!in_array($type, ['product', 'category', 'cms'], true)) {
                throw new InvalidArgumentException((string) __('Select an entity type.'));
            }
            $series = $this->postString('preview_series', 1, '0');
            if (!in_array($series, ['0', '1'], true)) {
                throw new InvalidArgumentException((string) __('Choose a preview type.'));
            }
            $maxLength = $series === '1' ? BulkRestore::MAX_SERIES_INPUT_LENGTH : BulkRestore::MAX_INPUT_LENGTH;
            $ids = $this->postString('ids', $maxLength);
            $lines = rtrim($this->postString('skus', BulkRestore::MAX_SKU_INPUT_LENGTH), "\r\n");
            $exclude = $this->postString('exclude', $maxLength);
            $approval = $this->postString('allow_suffixless', 1, '0');
            if (!in_array($approval, ['0', '1'], true)) {
                throw new InvalidArgumentException((string) __('Check the suffix-free path approval.'));
            }
            if ($series === '1') {
                if ($lines !== '') {
                    throw new InvalidArgumentException((string) __('Use entity IDs and ranges for a preview series.'));
                }
                $this->scope->resolve($storeCode);
                $preview = $this->series->preview($storeCode, $type, $ids, $exclude, $approval === '1', $this->actor());
                if ($preview['batch_ids'] !== []) {
                    $query['batch_id'] = $preview['batch_ids'][0];
                    $query['series_batches'] = implode(',', $preview['batch_ids']);
                }
                if ($preview['status'] === 'interrupted') {
                    $this->messageManager->addWarningMessage($preview['message']);
                }
                return $this->redirectToIndex($query);
            }
            $preview = $this->batch->preview(
                $storeCode,
                $type,
                $ids,
                $exclude,
                $approval === '1',
                $this->actor(),
                $lines === '' ? [] : preg_split('/\r\n|\r|\n/', $lines)
            );
            $query['batch_id'] = $preview['batch_id'];
            if (!empty($preview['warning'])) {
                $this->messageManager->addWarningMessage($preview['warning']);
            }
        } catch (DomainException | InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->reportFailure($error);
        }
        return $this->redirectToIndex($query);
    }
}
