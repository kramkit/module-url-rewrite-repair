<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use InvalidArgumentException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;

class StoreScope
{
    public function __construct(private readonly StoreRepositoryInterface $stores)
    {
    }

    public function resolve(string $code): StoreInterface
    {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $code)) {
            try {
                $store = $this->stores->get($code);
                if ((int) $store->getId() > 0 && $store->getCode() === $code && $store->getIsActive()) {
                    return $store;
                }
            } catch (NoSuchEntityException) {
                // Invalid and inactive codes share the same operator guidance.
            }
        }
        throw new InvalidArgumentException((string) __('Choose an active storefront store view code.'));
    }
}
