<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Suppress extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::issues_manage';

    public function __construct(
        Context $context,
        private readonly History $history,
        private readonly StoreScope $storeScope,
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
            $formKey = $request->getPostValue('form_key');
            if (!is_string($formKey) || $formKey !== $request->getParam('form_key')
                || !$this->_formKeyValidator->validate($request)
            ) {
                throw new InvalidArgumentException((string) __('Your form expired. Refresh the page and try again.'));
            }

            $storeCode = $request->getPostValue('store_code');
            if (!is_string($storeCode)) {
                throw new InvalidArgumentException((string) __('Select an active store view.'));
            }
            $this->storeScope->resolve($storeCode);
            $query['store_code'] = $storeCode;

            $query['filter'] = Query::filter($request->getPostValue('filter', 'open'));
            $page = Query::page($request->getPostValue('page', '1'));
            if ($page > 1) {
                $query['page'] = $page;
            }
            $query += Query::search(
                $request->getPostValue('sku', ''),
                $request->getPostValue('product_id', ''),
                $request->getPostValue('path', '')
            );

            $issueId = $this->getIntegerField('issue_id', 1, PHP_INT_MAX);
            $days = $this->getIntegerField('days', 0, 90);
            $reason = $request->getPostValue('reason', '');
            $token = $request->getPostValue('token');
            if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token) || !is_string($reason)) {
                throw new InvalidArgumentException((string) __('Check the issue and suppression fields and try again.'));
            }

            $userId = (int) $this->_auth->getUser()?->getId();
            if ($userId < 1) {
                throw new InvalidArgumentException((string) __('Sign in to Admin and try again.'));
            }

            $this->history->suppress($storeCode, $issueId, $reason, $days, 'admin:' . $userId, $token);
            $this->messageManager->addSuccessMessage($days === 0 ? __('Suppression removed.') : __('Suppression saved.'));
        } catch (DomainException | InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not update URL rewrite suppression.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The suppression could not be updated. Refresh the page and try again.'));
        }

        return $this->resultRedirectFactory->create()->setPath('kramkit_rewrite/issues/index', ['_query' => $query]);
    }

    private function getIntegerField(string $name, int $minimum, int $maximum): int
    {
        $value = $this->getRequest()->getPostValue($name);
        if (!is_string($value) || !ctype_digit($value)) {
            throw new InvalidArgumentException((string) __('Enter a valid issue ID and a duration from 0 to 90 days.'));
        }

        $integer = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum],
        ]);
        if ($integer === false) {
            throw new InvalidArgumentException((string) __('Enter a valid issue ID and a duration from 0 to 90 days.'));
        }

        return $integer;
    }
}
