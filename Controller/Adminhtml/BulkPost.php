<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Batch;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

abstract class BulkPost extends Action implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        protected readonly Batch $batch,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function validateFormKey(): void
    {
        $request = $this->getRequest();
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || $formKey !== $request->getParam('form_key')
            || !$this->_formKeyValidator->validate($request)
        ) {
            throw new InvalidArgumentException((string) __('Your form expired. Refresh the page and try again.'));
        }
    }

    protected function postString(string $name, int $maxLength, string $default = ''): string
    {
        $value = $this->getRequest()->getPostValue($name, $default);
        if (!is_string($value) || strlen($value) > $maxLength) {
            throw new InvalidArgumentException((string) __('Check the submitted fields and try again.'));
        }
        return $value;
    }

    protected function storeCode(): string
    {
        $code = $this->postString('store_code', 32);
        if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*\z/', $code)) {
            throw new InvalidArgumentException((string) __('Select an active store view.'));
        }
        return $code;
    }

    protected function actor(): string
    {
        $userId = (int) $this->_auth->getUser()?->getId();
        if ($userId < 1) {
            throw new InvalidArgumentException((string) __('Sign in to Admin and try again.'));
        }
        return 'admin:' . $userId;
    }

    /** @param array<string, string|int> $query */
    protected function redirectToIndex(array $query): Redirect
    {
        return $this->resultRedirectFactory->create()->setPath(
            'kramkit_rewrite/bulk/index',
            ['_query' => $query]
        );
    }

    protected function reportFailure(Throwable $error): void
    {
        $this->logger->error('URL rewrite bulk restoration failed.', ['exception' => $error]);
        $this->messageManager->addErrorMessage(
            __('The operation could not be completed. Review batch history before trying again.')
        );
    }
}
