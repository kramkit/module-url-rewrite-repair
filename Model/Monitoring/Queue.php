<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Monitoring;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Queue
{
    public const WATCH = 'kramkit_url_rewrite_watch';
    public const RUN = 'kramkit_url_rewrite_scan';
    public const ISSUE = 'kramkit_url_rewrite_issue';
    public const MUTE = 'kramkit_url_rewrite_mute';
    private const CONFIG = 'kramkit_url_rewrite_repair/monitoring/';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->isSetFlag(self::CONFIG . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function paused(int $storeId): bool
    {
        return $this->config->isSetFlag(self::CONFIG . 'paused', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function requestImport(): void
    {
        // A global attribute change or deletion can affect any store. Coalesce overlapping imports by store.
        $rows = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int) $store->getId();
            if ($id && $store->getIsActive() && $this->enabled($id)) {
                $rows[$id] = ['store_id' => $id, 'pending' => 1];
            } elseif ($id) {
                // Never resume an old partial scan across an import, even after re-enabling a store.
                $this->refreshTrackedStore($id);
            }
        }
        if ($rows) {
            ksort($rows);
            $this->resource->getConnection()->insertOnDuplicate(
                $this->resource->getTableName(self::WATCH),
                array_values($rows),
                ['pending']
            );
        }
    }

    public function request(int $storeId): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::WATCH),
            ['store_id' => $storeId, 'pending' => 1],
            ['pending']
        );
    }

    public function refreshTrackedStore(int $storeId): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::WATCH),
            ['pending' => 1],
            ['store_id = ?' => $storeId, 'pending = ?' => 0]
        );
    }

    public function watch(int $storeId, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::WATCH))
                ->where('store_id = ?', $storeId)->forUpdate($lock)
        ) ?: [];
    }
}
