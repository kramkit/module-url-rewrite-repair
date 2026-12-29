<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Monitoring;

use Magento\Framework\App\ResourceConnection;

class Retention
{
    private const KEEP = 20;
    private const BATCH_SIZE = 500;
    private const MAX_BATCHES = 20;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function prune(): void
    {
        $db = $this->resource->getConnection();
        $muted = $this->resource->getTableName(Queue::MUTE);
        $runs = $this->resource->getTableName(Queue::RUN);
        $issues = $this->resource->getTableName(Queue::ISSUE);
        $expired = $db->fetchCol(
            $db->select()->from($muted, ['mute_id'])->where('expires_at <= ?', gmdate('Y-m-d H:i:s'))->limit(500)
        );
        if ($expired) {
            $db->delete($muted, ['mute_id IN (?)' => $expired, 'expires_at <= ?' => gmdate('Y-m-d H:i:s')]);
        }

        // A store's last complete snapshot remains the baseline even after many interrupted imports.
        $recent = $db->select()->from(['later' => $runs], ['run_id'])
            ->where('later.store_id = old.store_id')->where('later.run_id > old.run_id')
            ->order('later.run_id DESC')->limit(1, self::KEEP - 1);
        $candidates = $db->fetchCol(
            $db->select()->from(['old' => $runs], ['run_id'])
                ->join(['w' => $this->resource->getTableName(Queue::WATCH)], 'old.store_id = w.store_id', [])
                ->where('old.run_id != w.current_id')->where('old.run_id != w.active_id')
                ->where('old.status IN (?)', ['complete', 'failed', 'superseded', 'purging'])
                ->where('EXISTS (' . $recent . ')')->order('old.run_id ASC')->limit(self::MAX_BATCHES)
        );
        // Share the work limit across stores so several small snapshots can be removed per invocation.
        $deadline = hrtime(true) + 500000000;
        $remaining = self::MAX_BATCHES;
        foreach ($candidates as $id) {
            if (!$remaining || hrtime(true) >= $deadline) {
                break;
            }
            // Hide the full snapshot before deleting findings. A later invocation can resume it.
            $db->update($runs, ['status' => 'purging'], ['run_id = ?' => $id]);
            do {
                --$remaining;
                $ids = $db->fetchCol($db->select()->from($issues, ['issue_id'])
                    ->where('run_id = ?', $id)->limit(self::BATCH_SIZE));
                if ($ids) {
                    $db->delete($issues, ['issue_id IN (?)' => $ids, 'run_id = ?' => $id]);
                }
                if (count($ids) < self::BATCH_SIZE) {
                    $db->delete($runs, ['run_id = ?' => $id, 'status = ?' => 'purging']);
                    break;
                }
            } while ($remaining && hrtime(true) < $deadline);
        }
    }
}
