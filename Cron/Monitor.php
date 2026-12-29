<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Cron;

use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use KramKit\UrlRewriteRepair\Model\Monitoring\Retention;
use KramKit\UrlRewriteRepair\Model\Monitoring\Worker;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Throwable;

class Monitor
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Queue $queue,
        private readonly Worker $worker,
        private readonly Retention $retention,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $deadline = hrtime(true) + 15000000000;
        $db = $this->resource->getConnection();
        $candidates = $db->fetchPairs(
            $db->select()->from(['w' => $this->resource->getTableName(Queue::WATCH)], ['store_id'])
                ->join(['s' => $this->resource->getTableName('store')], 's.store_id = w.store_id', ['code'])
                ->where('s.is_active = 1')->where('w.pending = 1 OR w.active_id > 0')
                ->order(['w.touched_at ASC', 'w.store_id ASC'])
        );
        $stores = [];
        foreach ($candidates as $id => $code) {
            if ($this->queue->enabled((int) $id) && !$this->queue->paused((int) $id)) {
                $stores[] = $code;
            }
        }
        $remaining = 1000;
        while ($stores && $remaining-- > 0 && hrtime(true) < $deadline) {
            $code = array_shift($stores);
            try {
                $status = $this->worker->backgroundStep($code);
                if (in_array($status, ['scanning', 'resolving'], true)) {
                    $stores[] = $code;
                }
            } catch (Throwable $error) {
                $this->logger->error('Product URL audit failed for store {store}.', [
                    'store' => $code, 'exception' => $error
                ]);
            }
        }
        $this->retention->prune();
    }
}
