<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Model\Storefront\CheckHistory;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

function checkHistory(bool $pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Supply MAGENTO_ROOT --disposable for an isolated Magento test installation.');
}
$root = realpath($argv[1]);
checkHistory($root !== false && is_file($root . '/app/etc/env.php'), 'Supply a Magento root.');
$config = require $root . '/app/etc/env.php';
foreach ($config['db']['connection'] as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    checkHistory(in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
        && ($config['MAGE_MODE'] ?? '') !== 'production', 'Use a local nonproduction database.');
}
unset($config, $connection);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$default = $objects->get(StoreManagerInterface::class)->getStore('default');
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$history = $objects->get(CheckHistory::class);
$table = $resource->getTableName('kramkit_url_rewrite_check');
$storeId = (int) $default->getId();
$private = 'do-not-save.example';
$row = [
    'id' => 42, 'source' => $private, 'expected' => $private, 'status' => 'http_error',
    'identity' => 'unchecked', 'canonical' => 'unchecked',
    'hops' => [['path' => $private, 'http' => 301], ['path' => $private, 'http' => 404]],
    'next_step' => $private, 'change' => $private
];
$report = [
    'context' => [
        'batch' => 777, 'type' => 'product', 'store_id' => $storeId, 'base_url' => $private,
        'selection' => $private, 'require_canonical' => true
    ],
    'state' => 'preview', 'results' => [$row]
];
$db->beginTransaction();
try {
    $ids = [];
    for ($i = 0; $i < 12; ++$i) {
        $ids[] = $history->save($report, true);
    }
    $page = $history->recent($storeId);
    $items = $page['checks'];
    checkHistory(count($items) === 10 && $page['next'] === $ids[2], 'Unexpected first page.');
    checkHistory(!str_contains(json_encode($items, JSON_THROW_ON_ERROR), $private), 'Stored private details.');
    checkHistory($items[0]['results'][0]['http'] === [301, 404], 'Lost HTTP observations.');
    checkHistory(!$history->delete(0, $ids[11]), 'Another store removed a check.');
    checkHistory($history->delete($storeId, $ids[11]) && !$history->delete($storeId, $ids[11]), 'Delete failed.');
    $db->update($table, ['checked_at' => gmdate('Y-m-d H:i:s', time() - 31 * 86400)], ['check_id = ?' => $ids[0]]);
    $older = $history->recent($storeId, $page['next']);
    checkHistory((int) $older['checks'][0]['check_id'] === $ids[1], 'Incorrect cursor.');
    checkHistory(!in_array($ids[0], array_map('intval', array_column($older['checks'], 'check_id')), true),
        'An expired check is visible.');
    $history->prune();
    $count = $db->fetchOne($db->select()->from($table, ['COUNT(*)'])->where('check_id IN (?)', $ids));
    checkHistory((int) $count === 10, 'Unexpected retention result.');
    try {
        $report['results'][0]['status'] = $private;
        $history->save($report, true);
        throw new RuntimeException('Accepted an unrecognized status.');
    } catch (InvalidArgumentException $expected) {
        checkHistory(!str_contains($expected->getMessage(), $private), 'Leaked private data.');
    }
} finally {
    $db->rollBack();
}
fwrite(STDOUT, "Saved checks passed privacy, pagination, deletion and expiry checks.\n");
