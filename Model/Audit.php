<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use InvalidArgumentException;
use Magento\Store\Api\Data\StoreInterface;

class Audit
{
    public function __construct(
        private readonly StoreScope $scope,
        private readonly CatalogAudit $catalog,
        private readonly RedirectAudit $redirects
    ) {
    }

    /** One internal cron window. Interactive callers keep the smaller page limit. */
    public function monitorProducts(StoreInterface $store, int $after): array
    {
        return $this->catalog->scan($store, 'product', $after, CatalogAudit::MONITOR_WINDOW);
    }

    public function scan(string $storeCode, string $type, int $after, int $limit): array
    {
        if ($after < 0 || $after > 4294967295 || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException((string) __('Use a valid cursor and a page size from 1 to 100.'));
        }
        $store = $this->scope->resolve($storeCode);
        return match ($type) {
            'product', 'category' => $this->catalog->scan($store, $type, $after, $limit),
            'redirect' => $this->redirects->scan((int) $store->getId(), $after, $limit),
            default => throw new InvalidArgumentException((string) __('Choose product, category or redirect.'))
        };
    }
}
