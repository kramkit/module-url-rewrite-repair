<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use DomainException;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\BatchSelection;
use RuntimeException;

class SeriesBatchDouble extends Batch
{
    public array $records = [];
    public array $events = [];
    public ?int $failAfterCommit = null;
    public ?int $warnAfterCommit = null;

    public function __construct()
    {
    }

    public function preview(
        string $storeCode,
        string $type,
        string $ids,
        string $exclude,
        bool $allowSuffixless,
        string $actor,
        array $skus = []
    ): array {
        $id = count($this->records) + 1;
        $items = [];
        foreach ((new BatchSelection())->parse($ids, $exclude) as $entity => $included) {
            $items[] = [
                'id' => $entity,
                'status' => $included ? 'ready' : 'excluded',
                'request_path' => $included ? 'product-' . $entity . '.html' : '',
                'target_path' => $included ? 'catalog/product/view/id/' . $entity : ''
            ];
        }
        $this->records[$id] = [
            'batch_id' => $id,
            'store' => $storeCode,
            'store_id' => 1,
            'website_id' => 1,
            'group_id' => 1,
            'root_category_id' => 2,
            'state' => 'preview',
            'type' => $type,
            'allow_suffixless' => $allowSuffixless,
            'expires_at' => '2100-01-01 00:00:00',
            'items' => $items
        ];
        return $this->snapshot($id);
    }

    public function get(string $storeCode, int $batchId): array
    {
        $this->events[] = 'get:' . $batchId;
        if (($this->records[$batchId]['store'] ?? null) !== $storeCode) {
            throw new DomainException('private store details');
        }
        return $this->snapshot($batchId);
    }

    public function apply(string $storeCode, int $batchId, string $confirm, string $actor): array
    {
        $this->events[] = 'apply:' . $batchId;
        return $this->persist($batchId, $confirm, 'applied', 'ready', 'inserted');
    }

    public function undo(string $storeCode, int $batchId, string $confirm, string $actor): array
    {
        $this->events[] = 'undo:' . $batchId;
        return $this->persist($batchId, $confirm, 'reverted', 'inserted', 'reverted');
    }

    private function persist(int $batchId, string $confirm, string $state, string $from, string $to): array
    {
        if ($confirm !== $this->snapshot($batchId)['confirm']) {
            throw new DomainException('The batch digest differed from the snapshot.');
        }
        $this->records[$batchId]['state'] = $state;
        foreach ($this->records[$batchId]['items'] as &$item) {
            if ($item['status'] === $from) {
                $item['status'] = $to;
            }
        }
        unset($item);
        if ($batchId === $this->failAfterCommit) {
            throw new RuntimeException('private failure details');
        }
        $result = $this->snapshot($batchId);
        if ($batchId === $this->warnAfterCommit) {
            $result['warning'] = 'private warning details';
        }
        return $result;
    }

    private function snapshot(int $batchId): array
    {
        $record = $this->records[$batchId];
        return $record + ['confirm' => hash('sha256', json_encode($record, JSON_THROW_ON_ERROR))];
    }
}
