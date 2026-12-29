<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Monitoring;

use KramKit\UrlRewriteRepair\Model\CatalogAudit;
use Magento\Framework\App\ResourceConnection;

/**
 * Build an unpublished snapshot. Only the last completed run supplies comparison evidence.
 */
class Snapshot
{
    /** @var array<int, array{run: int, cursor: int}> Window hint only. Always reload both snapshots. */
    private array $denseResolution = [];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function findings(array $run, int $previousId, array $page): array
    {
        $findings = $page['findings'];
        $previous = $this->active($previousId, array_column($findings, 'id'));
        $changes = [
            'checked' => (int) $run['checked'] + $page['checked'],
            'cursor_id' => $page['next_after'] ?? 0,
            'new_count' => (int) $run['new_count'],
            'ongoing_count' => (int) $run['ongoing_count']
        ];
        $rows = [];
        $now = gmdate('Y-m-d H:i:s');
        foreach ($findings as $finding) {
            $id = $finding['id'];
            $fingerprint = hash('sha256', json_encode(
                [$id, $finding['code'], $finding['path']],
                JSON_THROW_ON_ERROR
            ));
            $same = ($previous[$id]['fingerprint'] ?? null) === $fingerprint;
            $state = $same ? 'ongoing' : 'new';
            ++$changes[$state . '_count'];
            $rows[] = [
                'run_id' => $run['run_id'], 'product_id' => $id, 'fingerprint' => $fingerprint,
                'code' => $finding['code'], 'path' => $finding['path'], 'message' => $finding['message'],
                'state' => $state, 'first_seen' => $same ? $previous[$id]['first_seen'] : $now, 'last_seen' => $now
            ];
        }
        $this->append($rows);
        if ($page['next_after'] === null) {
            $changes['status'] = $previousId ? 'resolving' : 'complete';
        }
        return $changes;
    }

    public function resolve(array $run, int $previousId, bool $background = false): array
    {
        $db = $this->resource->getConnection();
        $storeId = (int) ($run['store_id'] ?? 0);
        $hint = $this->denseResolution[$storeId] ?? null;
        $dense = $hint && $hint['run'] === (int) $run['run_id'] && $hint['cursor'] === (int) $run['cursor_id'];
        // Only a fingerprint match can create an ongoing issue. With none, every old issue resolves,
        // even if the same product now has a new issue. Keep the original comparison for manual work.
        $allResolved = $background && in_array($run['ongoing_count'] ?? null, [0, '0'], true);
        $limit = $background && !$dense && !$allResolved ? CatalogAudit::MONITOR_WINDOW : CatalogAudit::MAX_FINDINGS;
        $previous = $db->fetchAll(
            $db->select()->from($this->resource->getTableName(Queue::ISSUE))
                ->where('run_id = ?', $previousId)->where('product_id > ?', (int) $run['cursor_id'])
                ->where('state != ?', 'resolved')->order('product_id ASC')->limit($limit + 1)
        );
        $more = count($previous) > $limit;
        if ($more) {
            array_pop($previous);
        }
        $current = $allResolved ? [] : $this->active((int) $run['run_id'], array_column($previous, 'product_id'));
        $rows = [];
        $cursor = 0;
        foreach ($previous as $issue) {
            if (count($rows) === CatalogAudit::MAX_FINDINGS) {
                $more = true;
                break;
            }
            $cursor = (int) $issue['product_id'];
            if (($current[$issue['product_id']]['fingerprint'] ?? null) !== $issue['fingerprint']) {
                unset($issue['issue_id']);
                $issue['run_id'] = $run['run_id'];
                $issue['state'] = 'resolved';
                $rows[] = $issue;
            }
        }
        $this->append($rows);
        // A fully resolved range otherwise rereads up to 400 unused rows at each checkpoint.
        unset($this->denseResolution[$storeId]);
        if ($background && !$allResolved && $more && count($rows) === CatalogAudit::MAX_FINDINGS
            && $cursor === (int) $previous[CatalogAudit::MAX_FINDINGS - 1]['product_id']
        ) {
            $this->denseResolution[$storeId] = ['run' => (int) $run['run_id'], 'cursor' => $cursor];
        }
        return [
            'resolved_count' => (int) $run['resolved_count'] + count($rows),
            'cursor_id' => $more ? $cursor : 0,
            'status' => $more ? 'resolving' : 'complete'
        ];
    }

    private function active(int $runId, array $ids): array
    {
        if (!$runId || !$ids) {
            return [];
        }
        $db = $this->resource->getConnection();
        return array_column($db->fetchAll(
            $db->select()->from($this->resource->getTableName(Queue::ISSUE), [
                'product_id', 'fingerprint', 'first_seen'
            ])->where('run_id = ?', $runId)->where('product_id IN (?)', $ids)->where('state != ?', 'resolved')
        ), null, 'product_id');
    }

    private function append(array $rows): void
    {
        if ($rows) {
            $this->resource->getConnection()->insertMultiple($this->resource->getTableName(Queue::ISSUE), $rows);
        }
    }
}
