<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use KramKit\UrlRewriteRepair\Model\Monitoring\Retention;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

function checkRetention(bool $pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Supply MAGENTO_ROOT --disposable for an isolated Magento test installation.');
}
$root = realpath($argv[1]);
checkRetention($root !== false && is_file($root . '/app/etc/env.php'), 'Supply a Magento root.');
$config = require $root . '/app/etc/env.php';
foreach ($config['db']['connection'] as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    checkRetention(in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
        && ($config['MAGE_MODE'] ?? '') !== 'production', 'Use a local nonproduction database.');
}
unset($config, $connection);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$default = $objects->get(StoreManagerInterface::class)->getStore('default');
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$stores = $resource->getTableName('store');
$runs = $resource->getTableName(Queue::RUN);
$issues = $resource->getTableName(Queue::ISSUE);
$watch = $resource->getTableName(Queue::WATCH);
$retention = $objects->get(Retention::class);
$now = gmdate('Y-m-d H:i:s');
$prefix = 'retention_' . bin2hex(random_bytes(6));

$addRun = function (int $storeId, string $status) use ($db, $runs, $prefix, $now): int {
    $db->insert($runs, [
        'store_id' => $storeId,
        'status' => $status,
        'scope_hash' => hash('sha256', $prefix . $storeId),
        'started_at' => $now,
        'finished_at' => $status === 'scanning' ? null : $now
    ]);
    return (int) $db->lastInsertId($runs);
};
$addFindings = function (int $runId, int $count) use ($db, $issues, $now): void {
    $findings = [];
    for ($id = 1; $id <= $count; ++$id) {
        $findings[] = [
            'run_id' => $runId, 'product_id' => $id, 'fingerprint' => hash('sha256', (string) $id),
            'code' => 'missing', 'path' => 'item-' . $id . '.html', 'message' => 'Missing product URL.',
            'state' => 'new', 'first_seen' => $now, 'last_seen' => $now
        ];
    }
    $db->insertMultiple($issues, $findings);
};
$countFindings = fn(array $ids): int => (int) $db->fetchOne(
    $db->select()->from($issues, ['COUNT(*)'])->where('run_id IN (?)', $ids)
);

// Roll back the fixture and any rows touched by the global retention operation.
$db->beginTransaction();
try {
    $storeIds = [];
    foreach (['first', 'second'] as $name) {
        $db->insert($stores, [
            'code' => $prefix . '_' . $name, 'website_id' => $default->getWebsiteId(),
            'group_id' => $default->getStoreGroupId(), 'name' => 'Temporary retention store', 'is_active' => 1
        ]);
        $storeIds[] = (int) $db->lastInsertId($stores);
    }
    [$first, $second] = $storeIds;
    $baseline = $addRun($first, 'complete');
    $active = $addRun($first, 'scanning');
    $stale = [];
    for ($index = 0; $index < 12; ++$index) {
        $stale[] = $addRun($first, 'failed');
        $stale[] = $addRun($second, $index === 0 ? 'purging' : 'superseded');
    }
    $recent = [$first => [], $second => []];
    for ($index = 0; $index < 20; ++$index) {
        $recent[$first][] = $addRun($first, 'failed');
        $recent[$second][] = $addRun($second, $index === 19 ? 'complete' : 'failed');
    }
    $latest = end($recent[$second]);
    $db->insertMultiple($watch, [
        ['store_id' => $first, 'current_id' => $baseline, 'active_id' => $active],
        ['store_id' => $second, 'current_id' => $latest, 'active_id' => 0]
    ]);
    $addFindings($stale[0], 2);
    $addFindings($stale[1], 501);
    $protected = [$baseline, $active, $latest];
    foreach ($protected as $id) {
        $addFindings($id, 1);
    }

    $remainingStale = fn(): array => array_map('intval', $db->fetchCol(
        $db->select()->from($runs, ['run_id'])->where('run_id IN (?)', $stale)->order('run_id ASC')
    ));
    $retention->prune();
    $remaining = $remainingStale();
    checkRetention(!array_intersect(array_slice($stale, 0, 2), $remaining),
        'One cleanup invocation must make progress in both stores and resume interrupted cleanup.');
    checkRetention(count($remaining) >= count($stale) - 19,
        'Cleanup exceeded its shared limit of 20 batches across the stores.');
    checkRetention($countFindings(array_slice($stale, 0, 2)) === 0, 'Deleted runs left findings behind.');

    for ($attempt = 0; $attempt < count($stale) && $remaining; ++$attempt) {
        $retention->prune();
        $remaining = $remainingStale();
    }
    checkRetention(!$remaining, 'Cleanup fell behind eligible old runs.');
    $recent[$first] = [$baseline, $active, ...$recent[$first]];
    foreach ($recent as $storeId => $expected) {
        $retained = array_map('intval', $db->fetchCol($db->select()->from($runs, ['run_id'])
            ->where('store_id = ?', $storeId)->order('run_id ASC')));
        checkRetention($retained === $expected, 'Cleanup did not preserve recent runs and protected checkpoints.');
    }
    checkRetention($countFindings($protected) === count($protected), 'Cleanup changed protected findings.');
    fwrite(STDOUT, "Retention checks passed.\n");
} finally {
    $db->rollBack();
}
