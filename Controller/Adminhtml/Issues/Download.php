<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Download extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Context $context,
        private readonly History $history,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW)
            ->setHeader('Content-Type', 'application/json; charset=UTF-8', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true);
        try {
            $request = $this->getRequest();
            $storeCode = $request->getQueryValue('store_code');
            if (!is_string($storeCode)) {
                throw new InvalidArgumentException((string) __('Select an active store view.'));
            }
            $runId = Query::run($request->getQueryValue('run_id'), true);
            $page = Query::page($request->getQueryValue('page', 1));
            $filter = Query::filter($request->getQueryValue('filter', 'open'));
            $search = Query::search(
                $request->getQueryValue('sku', ''),
                $request->getQueryValue('product_id', ''),
                $request->getQueryValue('path', '')
            );
            $evidence = $this->history->evidence($storeCode, $filter, $runId, $page, $search);
            $contents = json_encode(
                $evidence,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE
            );
            return $result->setHeader(
                'Content-Disposition',
                'attachment; filename="url-rewrite-issues-run-' . $runId . '-page-' . $page . '.json"',
                true
            )->setContents($contents . "\n");
        } catch (InvalidArgumentException | DomainException $error) {
            return $result->setHttpResponseCode(400)->setContents(
                json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
            );
        } catch (Throwable $error) {
            $this->logger->error('Could not download URL rewrite issue evidence.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setContents(
                json_encode(['error' => (string) __('Issue evidence is unavailable. Refresh the page and try again.')])
            );
        }
    }
}
