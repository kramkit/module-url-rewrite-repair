<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Block\Adminhtml;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Apply;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Index;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Undo;
use KramKit\UrlRewriteRepair\Model\BatchSelection;
use KramKit\UrlRewriteRepair\Model\Storefront\Selection;
use KramKit\UrlRewriteRepair\Model\Storefront\StoreUrl;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class BulkRestore extends Template
{
    public const MAX_INPUT_LENGTH = 4096;
    public const MAX_SKU_INPUT_LENGTH = 25800;
    public const MAX_SERIES_INPUT_LENGTH = 16384;
    public const MAX_SERIES_IDS = BatchSelection::LIMIT * BatchSelection::SERIES_BATCH_LIMIT;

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
    public function getEntityTypes(): array
    {
        return [
            'product' => __('Products'),
            'category' => __('Categories'),
            'cms' => __('CMS pages'),
        ];
    }

    public function getHistoryUrl(): string
    {
        return $this->getUrl('kramkit_rewrite/bulk/index');
    }

    /**
     * Generate only inert command text. Admin requests never initiate a storefront fetch.
     *
     * @return string[]
     */
    public function getVerificationCommands(array $batch): array
    {
        $code = $batch['store'];
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $code)) {
            return [];
        }
        $store = $this->storeManager->getStore($batch['store_id']);
        if ($store->getCode() !== $code || !$store->getIsActive()) {
            return [];
        }
        try {
            $url = new StoreUrl($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
        } catch (\InvalidArgumentException) {
            return [];
        }
        $ids = [];
        foreach ($batch['items'] as $item) {
            if (in_array($item['status'], Selection::CHECKABLE, true)) {
                $ids[] = (int) $item['id'];
            }
        }
        $commands = [];
        foreach (array_chunk($ids, Selection::LIMIT) as $group) {
            $commands[] = sprintf(
                'bin/magento kramkit:rewrite:verify --store=%s --batch=%d --base-url=%s --ids=%s',
                $code,
                $batch['batch_id'],
                $url->base,
                implode(',', $group)
            );
        }
        return $commands;
    }

    public function getBatchUrl(string $store, int $batchId, string $seriesBatches = ''): string
    {
        $query = ['store_code' => $store, 'batch_id' => $batchId];
        if ($seriesBatches !== '') {
            $query['series_batches'] = $seriesBatches;
        }
        return $this->getUrl('kramkit_rewrite/bulk/index', ['_query' => $query]);
    }

    public function getPreviewUrl(): string
    {
        return $this->getUrl('kramkit_rewrite/bulk/preview');
    }

    public function getApplyUrl(): string
    {
        return $this->getUrl('kramkit_rewrite/bulk/apply');
    }

    public function getUndoUrl(): string
    {
        return $this->getUrl('kramkit_rewrite/bulk/undo');
    }

    public function canApply(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(Apply::ADMIN_RESOURCE);
    }

    public function canUndo(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(Undo::ADMIN_RESOURCE);
    }

    public function isExpired(string $expiry): bool
    {
        return strcmp($expiry, gmdate('Y-m-d H:i:s')) <= 0;
    }

    public function getStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'preview' => __('Preview'),
            'expired' => __('Expired'),
            'ready' => __('Ready'),
            'present' => __('Already present'),
            'blocked' => __('Blocked'),
            'excluded' => __('Excluded'),
            'inserted' => __('Restored'),
            'applied' => __('Applied'),
            'reverted' => __('Undone'),
            default => __('Unknown'),
        };
    }

    public function getItemReason(string $status, string $message): Phrase|string
    {
        if ($message !== '') {
            return $message;
        }
        return match ($status) {
            'ready' => __('The expected path is available in this store view.'),
            'excluded' => __('Excluded when the preview was created.'),
            'inserted' => __('Restored by this batch.'),
            'reverted' => __('Removed by undoing this batch.'),
            default => '',
        };
    }
}
