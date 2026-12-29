<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Plugin;

use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use Magento\CatalogImportExport\Model\Import\Product;

class ProductImport
{
    public function __construct(
        private readonly CatalogWriteGuard $writes,
        private readonly Queue $queue
    ) {
    }

    /**
     * Coordinate append, replace and delete before the first catalog write.
     *
     * @param Product $subject
     * @param callable $proceed
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundImportData(Product $subject, callable $proceed): mixed
    {
        return $this->writes->import(function () use ($proceed) {
            // Persist the request before the first commit. Cron cannot start it until all imports finish.
            $this->queue->requestImport();
            return $proceed();
        });
    }
}
