<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Block\Adminhtml;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\Checks\Delete;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Checks\Index;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;

class Checks extends Template
{
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getActiveStores(): array
    {
        $options = [];
        foreach ($this->stores->getStores() as $store) {
            if ($store->getIsActive()) {
                $options[$store->getCode()] = $store->getName();
            }
        }
        return $options;
    }

    public function canDeleteCheck(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(Delete::ADMIN_RESOURCE);
    }

    public function needsDashboardLink(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && (!$this->_authorization->isAllowed('Magento_Backend::marketing')
                || !$this->_authorization->isAllowed('Magento_Backend::marketing_seo'));
    }

    public function getChecksUrl(string $code = '', int $before = 0): string
    {
        $query = $code !== '' ? ['store_code' => $code] : [];
        if ($before) {
            $query['before'] = $before;
        }
        return $this->getUrl('kramkit_rewrite/checks/index', ['_query' => $query]);
    }

    public function getSignalLabel(string $value): \Magento\Framework\Phrase
    {
        return match ($value) {
            'match' => __('Match'),
            'mismatch' => __('Mismatch'),
            'absent' => __('Absent'),
            'ambiguous' => __('Ambiguous'),
            default => __('Unchecked')
        };
    }

    public function getOutcomeLabel(string $status): \Magento\Framework\Phrase
    {
        return match ($status) {
            'verified' => __('Verified'),
            'http_error' => __('HTTP error'),
            'wrong_destination' => __('Unexpected path'),
            'wrong_entity' => __('Wrong entity'),
            'unconfirmed' => __('Identity unconfirmed'),
            'canonical_missing' => __('Missing canonical'),
            'canonical_conflict' => __('Conflicting canonical'),
            'redirect_blocked' => __('Redirect blocked'),
            'redirect_loop' => __('Redirect loop'),
            'hop_limit' => __('Redirect limit reached'),
            'response_limit' => __('Response too large'),
            'time_limit' => __('Time limit reached'),
            'transport_error' => __('Connection failed'),
            default => __('Unknown result')
        };
    }
}
