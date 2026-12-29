<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Plugin;

use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use KramKit\UrlRewriteRepair\Model\ProductOwnership;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

class ImportedRewrites
{
    public function __construct(
        private readonly CatalogWriteGuard $writes,
        private readonly ProductOwnership $ownership
    ) {
    }

    /**
     * Relinquish undo before the native upsert, even if the worker crashes immediately after it.
     *
     * @param UrlPersistInterface $subject
     * @param UrlRewrite[] $urls
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeReplace(UrlPersistInterface $subject, array $urls): void
    {
        // Even an ordinary product save can republish exactly the same row. During
        // imports also verify that the independent coordination session is still alive.
        $this->writes->isImporting();
        $products = [];
        foreach ($urls as $url) {
            if ($url->getEntityType() === 'product') {
                $products[(int) $url->getStoreId()][(int) $url->getEntityId()] = true;
            }
        }
        foreach ($products as $storeId => $ids) {
            $this->ownership->relinquish(array_keys($ids), $storeId);
        }
    }

    /**
     * The delete phase of native delete and replace clears product routes across stores.
     *
     * @param UrlPersistInterface $subject
     * @param array $data
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeDeleteByData(UrlPersistInterface $subject, array $data): void
    {
        if (($data['entity_type'] ?? null) !== 'product' || empty($data['entity_id'])) {
            return;
        }
        $this->writes->isImporting();
        $ids = array_map('intval', (array) $data['entity_id']);
        if (!isset($data['store_id'])) {
            $this->ownership->relinquish($ids);
            return;
        }
        foreach ((array) $data['store_id'] as $storeId) {
            $this->ownership->relinquish($ids, (int) $storeId);
        }
    }
}
