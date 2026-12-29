<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Checks;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Storefront\CheckHistory;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Delete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::checks_delete';

    public function __construct(
        Context $context,
        private readonly CheckHistory $history,
        private readonly StoreScope $scope,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    public function execute(): Redirect
    {
        $query = [];
        try {
            $request = $this->getRequest();
            $key = $request->getPostValue('form_key');
            $code = $request->getPostValue('store_code');
            $id = $request->getPostValue('check_id');
            if (!is_string($key) || $key !== $request->getParam('form_key') || !$this->_formKeyValidator->validate($request)
                || !is_string($code) || !is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id)
                || (int) $id > 4294967295 || $request->getPostValue('confirm') !== $id
            ) {
                throw new InvalidArgumentException((string) __('Refresh the report and confirm deletion.'));
            }
            $store = $this->scope->resolve($code);
            $query['store_code'] = $code;
            if (!$this->history->delete((int) $store->getId(), (int) $id)) {
                throw new InvalidArgumentException((string) __('This saved check is no longer available.'));
            }
            $this->messageManager->addSuccessMessage(__('Deleted saved check #%1.', $id));
        } catch (InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not remove a saved check.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Could not delete this check. Try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kramkit_rewrite/checks/index', ['_query' => $query]);
    }
}
