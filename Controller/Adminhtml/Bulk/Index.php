<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\BulkRestore;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\BatchSeries;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::bulk_preview';

    public function __construct(
        Context $context,
        private readonly Batch $batch,
        private readonly LoggerInterface $logger,
        private readonly BatchSeries $series
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Bulk URL Rewrite Restoration'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        $block = $page->getLayout()->getBlock('kramkit.rewrite.bulk');
        if (!$block instanceof BulkRestore) {
            return $page;
        }

        $request = $this->getRequest();
        $store = $request->getQueryValue('store_code', '');
        $type = $request->getQueryValue('type', 'product');
        $ids = $request->getQueryValue('ids', '');
        $batchId = $request->getQueryValue('batch_id');
        $seriesBatches = $request->getQueryValue('series_batches', '');

        try {
            if (!is_string($store) || ($store !== '' && !array_key_exists($store, $block->getActiveStores()))) {
                throw new InvalidArgumentException((string) __('Select an active store view.'));
            }
            $block->setData('store_code', $store);
            if (!is_string($type) || !array_key_exists($type, $block->getEntityTypes())) {
                throw new InvalidArgumentException((string) __('Select an entity type.'));
            }
            if (!is_string($ids) || ($ids !== '' && (
                $store === '' || strlen($ids) > BulkRestore::MAX_INPUT_LENGTH || !preg_match('/\A[0-9, -]+\z/', $ids)
            ))) {
                throw new InvalidArgumentException((string) __('Check the list of entity IDs.'));
            }
            $block->setData('entity_type', $type);
            $block->setData('ids', $ids);
            if ($store !== '') {
                $block->setData('history', $this->batch->history($store));
            }
            if ($batchId !== null && $batchId !== '') {
                if ($store === '' || !is_string($batchId) || !preg_match('/\A[1-9][0-9]*\z/', $batchId)
                    || filter_var($batchId, FILTER_VALIDATE_INT) === false
                ) {
                    throw new InvalidArgumentException((string) __('Select a valid batch and store view.'));
                }
                $plan = $this->batch->get($store, (int) $batchId);
                $block->setData('plan', $plan);
                $block->setData('entity_type', $plan['type']);
                $skus = array_column($plan['items'], 'sku');
                $block->setData('skus', implode("\n", $skus));
                $block->setData('ids', $skus ? '' : implode(',', array_column($plan['items'], 'id')));
                $excluded = array_filter($plan['items'], static fn (array $item): bool => $item['status'] === 'excluded');
                $block->setData('exclude', implode(',', array_column($excluded, 'id')));
                if ($seriesBatches !== '') {
                    $this->loadSeries($block, $store, $seriesBatches, $plan);
                }
            } elseif ($seriesBatches !== '') {
                throw new InvalidArgumentException((string) __('Select a valid batch and store view.'));
            }
        } catch (DomainException | InvalidArgumentException $error) {
            $block->setData('error', $error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not load URL rewrite batch review.', ['exception' => $error]);
            $block->setData('error', __('Batch information is unavailable. Refresh the page and try again.'));
        }
        return $page;
    }

    private function loadSeries(BulkRestore $block, string $store, mixed $seriesBatches, array $plan): void
    {
        $ids = SeriesNavigation::forBatch($seriesBatches, $plan['batch_id']);
        $series = $this->series->show($store, $ids);
        $navigation = [];
        foreach ($series['batches'] as $batch) {
            if ($batch['type'] !== $plan['type'] || isset($batch['items'][0]['sku'])) {
                throw new DomainException((string) __('Series links must use ID batches of the same entity type.'));
            }
            $navigation[] = [
                'batch_id' => $batch['batch_id'],
                'state' => $batch['state'],
                'expires_at' => $batch['expires_at'],
            ];
        }
        $block->setData('series_batches', $ids);
        $block->setData('series_navigation', $navigation);
        $block->setData('series_position', array_search($plan['batch_id'], $series['batch_ids'], true) + 1);
    }
}
