<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Block\Adminhtml;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Index as BulkIndex;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Index as IssuesIndex;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Suppress;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Issues extends Template
{
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** @return array<string, string> */
    public function getActiveStores(): array
    {
        $options = [];
        foreach ($this->storeManager->getStores() as $store) {
            if ($store->getIsActive()) {
                $options[$store->getCode()] = $store->getName();
            }
        }

        return $options;
    }

    /** @return array<string, Phrase> */
    public static function getFilters(): array
    {
        return [
            'open' => __('Open'),
            'new' => __('New'),
            'ongoing' => __('Ongoing'),
            'resolved' => __('Resolved'),
            'suppressed' => __('Suppressed'),
            'changes' => __('Changes (new and resolved)'),
        ];
    }

    public function getStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'scanning' => __('Scanning'),
            'resolving' => __('Checking for resolved issues'),
            'complete' => __('Complete'),
            'superseded' => __('Superseded'),
            'failed' => __('Failed'),
            'new' => __('New'),
            'ongoing' => __('Ongoing'),
            'resolved' => __('Resolved'),
            default => __('Unknown'),
        };
    }

    public function getHistoryUrl(
        string $storeCode = '',
        string $filter = 'open',
        int $runId = 0,
        int $page = 1,
        array $search = []
    ): string {
        if ($storeCode === '') {
            return $this->getUrl('kramkit_rewrite/issues/index');
        }

        return $this->getUrl('kramkit_rewrite/issues/index', [
            '_query' => $this->getReportQuery($storeCode, $filter, $runId, $page, $search),
        ]);
    }

    public function getEvidenceUrl(string $storeCode, string $filter, int $runId, int $page, array $search): string
    {
        return $this->getUrl('kramkit_rewrite/issues/download', [
            '_query' => $this->getReportQuery($storeCode, $filter, $runId, $page, $search),
        ]);
    }

    private function getReportQuery(string $storeCode, string $filter, int $runId, int $page, array $search): array
    {
        $query = ['store_code' => $storeCode, 'filter' => $filter];
        if ($runId > 0) {
            $query['run_id'] = $runId;
        }
        if ($page > 1) {
            $query['page'] = $page;
        }

        return $query + $search;
    }

    public function needsDashboardLink(): bool
    {
        return $this->_authorization->isAllowed(IssuesIndex::ADMIN_RESOURCE)
            && (!$this->_authorization->isAllowed('Magento_Backend::marketing')
                || !$this->_authorization->isAllowed('Magento_Backend::marketing_seo'));
    }

    public function getSuppressUrl(): string
    {
        return $this->getUrl('kramkit_rewrite/issues/suppress');
    }

    public function canManageSuppressions(): bool
    {
        return $this->_authorization->isAllowed(IssuesIndex::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(Suppress::ADMIN_RESOURCE);
    }

    public function canPreviewRepair(): bool
    {
        return $this->_authorization->isAllowed(IssuesIndex::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(BulkIndex::ADMIN_RESOURCE);
    }

    public function getBulkReviewUrl(string $storeCode, int $productId): string
    {
        return $this->getUrl('kramkit_rewrite/bulk/index', [
            '_query' => ['store_code' => $storeCode, 'type' => 'product', 'ids' => $productId],
        ]);
    }
}
