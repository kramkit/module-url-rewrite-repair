<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Controller\Adminhtml\Audit;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\AuditReport;
use KramKit\UrlRewriteRepair\Model\Audit;
use KramKit\UrlRewriteRepair\Model\IntegrityAudit;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_UrlRewriteRepair::audit';

    public function __construct(
        Context $context,
        private readonly Audit $audit,
        private readonly IntegrityAudit $integrity
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('URL Rewrite Diagnostics'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        $request = $this->getRequest();
        $storeCode = $request->getParam('store_code');
        if ($storeCode === null) {
            return $page;
        }

        $block = $page->getLayout()->getBlock('kramkit.rewrite.audit');
        if (!$block instanceof AuditReport) {
            return $page;
        }

        $type = $request->getParam('type', 'product');
        $after = $this->getIntegerParam('after', 0, 0, PHP_INT_MAX);
        $limit = $this->getIntegerParam('limit', AuditReport::DEFAULT_LIMIT, 1, AuditReport::MAX_LIMIT);

        if (!is_string($storeCode) || !array_key_exists($storeCode, $block->getActiveStores())) {
            $block->setData('error', __('Select an active store view.'));
            return $page;
        }

        $block->setData('store_code', $storeCode);
        if (!is_string($type) || !array_key_exists($type, $block->getAuditTypes())) {
            $block->setData('error', __('Select a report type.'));
            return $page;
        }

        $block->setData('audit_type', $type);
        if ($after === null || $limit === null) {
            $block->setData('error', __('Enter a non-negative cursor and a page size from 1 to 100.'));
            return $page;
        }
        $block->setData('after', $after);
        $block->setData('limit', $limit);

        try {
            $report = $type === 'integrity'
                ? $this->integrity->scan($storeCode, $after, $limit)
                : $this->audit->scan($storeCode, $type, $after, $limit);
            $block->setData('report', $report);
        } catch (InvalidArgumentException) {
            $block->setData('error', __('Check the store view, report type, cursor and page size.'));
        }

        return $page;
    }

    private function getIntegerParam(string $name, int $default, int $minimum, int $maximum): ?int
    {
        $value = $this->getRequest()->getParam($name, $default);
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
            return null;
        }
        if (is_string($value)) {
            $value = ltrim($value, '0') ?: '0';
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum],
        ]);
        return $integer === false ? null : $integer;
    }
}
