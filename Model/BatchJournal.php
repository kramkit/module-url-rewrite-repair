<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use DomainException;
use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\Data\StoreInterface;
use RuntimeException;

class BatchJournal
{
    private const TABLE = 'kramkit_url_rewrite_batch';
    private const ID_VERSION = 1;
    private const SKU_VERSION = 2;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly RouteClaims $claims
    ) {
    }

    public function create(
        StoreInterface $store,
        string $type,
        bool $allowSuffixless,
        array $items,
        string $actor
    ): array {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $now = time();
        $db->insert($table, [
            'store_id' => (int) $store->getId(),
            'store_code' => $store->getCode(),
            'website_id' => (int) $store->getWebsiteId(),
            'group_id' => (int) $store->getStoreGroupId(),
            'type' => $type,
            // Earlier workers must reject plans that require a locked SKU check.
            'input_version' => isset($items[0]['sku']) ? self::SKU_VERSION : self::ID_VERSION,
            'state' => 'preview',
            'allow_suffixless' => (int) $allowSuffixless,
            'items' => $this->snapshot($this->catalog->rootCategoryId($store), $items),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + 1800),
            'created_by' => $this->actor($actor)
        ]);
        return $this->load($store, (int) $db->lastInsertId($table));
    }

    public function history(StoreInterface $store): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::TABLE), [
                'batch_id', 'store_code', 'type', 'state', 'allow_suffixless', 'created_by', 'created_at',
                'expires_at', 'applied_by', 'applied_at', 'reverted_by', 'reverted_at'
            ])->where('store_id = ?', (int) $store->getId())->order('batch_id DESC')->limit(100)
        );
        return array_map($this->summary(...), $rows);
    }

    public function load(StoreInterface $store, int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $record = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::TABLE))
                ->where('batch_id = ?', $id)
                ->where('store_id = ?', (int) $store->getId())->forUpdate($lock)
        );
        if (!$record) {
            throw new DomainException((string) __('Batch #%1 was not found in this store view.', $id));
        }
        $version = (int) $record['input_version'];
        if (!in_array($version, [self::ID_VERSION, self::SKU_VERSION], true)) {
            throw new DomainException((string) __('This batch uses a different plan format.'));
        }
        $snapshot = json_decode($record['items'], true, 32, JSON_THROW_ON_ERROR);
        if ($version === self::SKU_VERSION && ($record['type'] !== 'product'
            || count(array_column($snapshot['items'], 'sku')) !== count($snapshot['items']))
        ) {
            throw new DomainException((string) __('The saved SKU selection is incomplete. Review a new batch.'));
        }
        if ($lock) {
            $this->claims->assertScope($store, true);
            if ($record['store_code'] !== $store->getCode()
                || (int) $record['website_id'] !== (int) $store->getWebsiteId()
                || (int) $record['group_id'] !== (int) $store->getStoreGroupId()
                || $snapshot['root_category_id'] !== $this->catalog->rootCategoryId($store)
            ) {
                throw new DomainException((string) __('The store scope changed after review.'));
            }
        }
        $batch = $this->summary($record);
        $batch['root_category_id'] = $snapshot['root_category_id'];
        $batch['items'] = $snapshot['items'];
        $batch['confirm'] = hash('sha256', json_encode($batch, JSON_THROW_ON_ERROR));
        return $batch;
    }

    public function complete(array $batch, array $items, string $actor): void
    {
        $state = $batch['state'] === 'preview' ? 'applied' : 'reverted';
        $updated = $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            [
                'state' => $state,
                'items' => $this->snapshot($batch['root_category_id'], $items),
                $state . '_by' => $this->actor($actor),
                $state . '_at' => gmdate('Y-m-d H:i:s')
            ],
            ['batch_id = ?' => $batch['batch_id'], 'state = ?' => $batch['state']]
        );
        if ($updated !== 1) {
            throw new RuntimeException('The batch journal could not be updated.');
        }
    }

    private function snapshot(int $rootCategoryId, array $items): string
    {
        return json_encode(['root_category_id' => $rootCategoryId, 'items' => $items], JSON_THROW_ON_ERROR);
    }

    private function summary(array $record): array
    {
        $record['store'] = $record['store_code'];
        unset($record['store_code']);
        foreach (['batch_id', 'store_id', 'website_id', 'group_id', 'input_version'] as $field) {
            if (isset($record[$field])) {
                $record[$field] = (int) $record[$field];
            }
        }
        $record['allow_suffixless'] = (bool) $record['allow_suffixless'];
        return $record;
    }

    private function actor(string $actor): string
    {
        if (!preg_match('/^(?:admin:[1-9][0-9]*|cli(?::[0-9]+)?)$/D', $actor) || strlen($actor) > 100) {
            throw new InvalidArgumentException((string) __('A valid operator identity is required.'));
        }
        return $actor;
    }
}
