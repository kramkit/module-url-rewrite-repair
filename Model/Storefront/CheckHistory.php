<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;

/**
 * Keep a bounded summary of actual observations. Never persist HTTP or comparison input.
 */
class CheckHistory
{
    private const TABLE = 'kramkit_url_rewrite_check';
    private const PAGE = 10;
    private const RETENTION = 30 * 86400;
    private const OUTCOMES = [
        'verified', 'http_error', 'wrong_destination', 'wrong_entity', 'unconfirmed', 'canonical_missing',
        'canonical_conflict', 'redirect_blocked', 'redirect_loop', 'hop_limit', 'response_limit',
        'time_limit', 'transport_error'
    ];
    private const SIGNALS = ['match', 'absent', 'mismatch', 'ambiguous', 'unchecked'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function save(array $report, bool $local): int
    {
        $context = $report['context'];
        $results = $report['results'];
        if (!$results || count($results) > Selection::LIMIT
            || !in_array($context['type'], ['product', 'category', 'cms'], true)
            || !in_array($report['state'], ['preview', 'applied', 'reverted'], true)
        ) {
            throw new InvalidArgumentException('Invalid verification summary.');
        }
        $observations = [];
        foreach ($results as $row) {
            $codes = array_column($row['hops'], 'http');
            if (!in_array($row['status'], self::OUTCOMES, true)
                || !in_array($row['identity'], self::SIGNALS, true)
                || !in_array($row['canonical'], self::SIGNALS, true)
                || count($codes) > 4
            ) {
                throw new InvalidArgumentException('Invalid verification result.');
            }
            $observations[] = [
                'id' => (int) $row['id'], 'status' => $row['status'],
                'http' => array_map('intval', $codes), 'identity' => $row['identity'], 'canonical' => $row['canonical']
            ];
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $db->insert($table, [
            'store_id' => (int) $context['store_id'], 'batch_id' => (int) $context['batch'],
            'entity_type' => $context['type'], 'batch_state' => $report['state'],
            'is_local' => (int) $local, 'canonical_required' => (int) $context['require_canonical'],
            'checked_at' => gmdate('Y-m-d H:i:s'),
            'results' => json_encode($observations, JSON_THROW_ON_ERROR)
        ]);
        return (int) $db->lastInsertId($table);
    }

    public function recent(int $storeId, int $before = 0): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE))
            ->where('store_id = ?', $storeId)->where('checked_at > ?', $this->cutoff())
            ->order('check_id DESC')->limit(self::PAGE + 1);
        if ($before) {
            $query->where('check_id < ?', $before);
        }
        $rows = $db->fetchAll($query);
        $more = count($rows) > self::PAGE;
        if ($more) {
            array_pop($rows);
        }
        foreach ($rows as $i => $row) {
            $rows[$i]['results'] = json_decode($row['results'], true, 5, JSON_THROW_ON_ERROR);
        }
        return ['checks' => $rows, 'next' => $more ? (int) end($rows)['check_id'] : 0];
    }

    public function delete(int $storeId, int $id): bool
    {
        return $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['check_id = ?' => $id, 'store_id = ?' => $storeId]
        ) === 1;
    }

    public function prune(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $cutoff = $this->cutoff();
        $ids = $db->fetchCol(
            $db->select()->from($table, ['check_id'])->where('checked_at <= ?', $cutoff)
                ->order('checked_at ASC')->limit(500)
        );
        if ($ids) {
            $db->delete($table, ['check_id IN (?)' => $ids, 'checked_at <= ?' => $cutoff]);
        }
    }

    private function cutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::RETENTION);
    }
}
