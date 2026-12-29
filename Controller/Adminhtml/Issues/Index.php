<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\Issues;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::issues';

    public function __construct(
        Context $context,
        private readonly History $history,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('URL Rewrite Issue History'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        $block = $page->getLayout()->getBlock('kramkit.rewrite.issues');
        if (!$block instanceof Issues) {
            return $page;
        }

        $stores = $block->getActiveStores();
        $block->setData('stores', $stores);
        if ($stores === []) {
            return $page;
        }

        $request = $this->getRequest();
        $storeCode = $request->getQueryValue('store_code', array_key_first($stores));
        try {
            if (!is_string($storeCode) || !array_key_exists($storeCode, $stores)) {
                throw new InvalidArgumentException((string) __('Select an active store view.'));
            }
            $block->setData('store_code', $storeCode);
            $filter = Query::filter($request->getQueryValue('filter', 'open'));
            $runId = Query::run($request->getQueryValue('run_id', 0));
            $pageNumber = Query::page($request->getQueryValue('page', 1));
            $search = Query::search(
                $request->getQueryValue('sku', ''),
                $request->getQueryValue('product_id', ''),
                $request->getQueryValue('path', '')
            );
            $block->setData('filter', $filter);
            $block->setData('page_number', $pageNumber);
            $block->setData('search', $search);
            $block->setData('report', $this->history->adminReport($storeCode, $filter, $runId, $pageNumber, $search));
        } catch (DomainException | InvalidArgumentException $error) {
            $block->setData('error', $error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not load URL rewrite issue history.', ['exception' => $error]);
            $block->setData('error', __('Issue history is unavailable. Refresh the page and try again.'));
        }

        return $page;
    }
}
