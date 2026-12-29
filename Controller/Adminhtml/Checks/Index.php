<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Checks;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\Checks;
use KramKit\UrlRewriteRepair\Model\Storefront\CheckHistory;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::checks';

    public function __construct(
        Context $context,
        private readonly CheckHistory $history,
        private readonly StoreScope $scope,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Saved Storefront Checks'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $block = $page->getLayout()->getBlock('kramkit.rewrite.checks');
        if (!$block instanceof Checks) {
            return $page;
        }
        $stores = $block->getActiveStores();
        $block->setData('stores', $stores);
        if (!$stores) {
            return $page;
        }
        $store = $this->getRequest()->getQueryValue('store_code', array_key_first($stores));
        $before = $this->getRequest()->getQueryValue('before', '0');
        try {
            if (!is_string($store) || !isset($stores[$store]) || !is_string($before)
                || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $before) || (int) $before > 4294967295
            ) {
                throw new InvalidArgumentException((string) __('Choose a valid store view and page.'));
            }
            $block->setData('store_code', $store);
            $storeId = (int) $this->scope->resolve($store)->getId();
            $block->setData('report', $this->history->recent($storeId, (int) $before));
            $block->setData('before', (int) $before);
        } catch (InvalidArgumentException $error) {
            $block->setData('error', $error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not load storefront checks.', ['exception' => $error]);
            $block->setData('error', __('Could not load saved checks. Try again.'));
        }
        return $page;
    }
}
