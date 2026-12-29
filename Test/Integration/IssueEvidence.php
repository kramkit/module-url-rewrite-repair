<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Query;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

function checkIssueEvidence(bool $pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

function rejectsIssueEvidence(callable $read, string $message): void
{
    try {
        $read();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($message);
}

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Supply MAGENTO_ROOT --disposable for an isolated Magento test installation.');
}
$root = realpath($argv[1]);
checkIssueEvidence($root !== false && is_file($root . '/app/etc/env.php'), 'Supply a Magento root.');
$config = require $root . '/app/etc/env.php';
checkIssueEvidence(!empty($config['db']['connection']), 'Configure the disposable database connection.');
foreach ($config['db']['connection'] as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    checkIssueEvidence(
        in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
        && ($config['MAGE_MODE'] ?? '') !== 'production' && getenv('MAGE_MODE') !== 'production',
        'Use a local nonproduction database.'
    );
}
unset($connection, $config);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$stores = $objects->get(StoreManagerInterface::class);
$default = $stores->getStore('default');
$history = $objects->get(History::class);
$storeTable = $resource->getTableName('store');
$products = $resource->getTableName('catalog_product_entity');
$attributeSet = (int) $db->fetchOne(
    $db->select()->from($resource->getTableName('eav_entity_type'), ['default_attribute_set_id'])
        ->where('entity_type_code = ?', 'catalog_product')
);
checkIssueEvidence($attributeSet > 0, 'Install Magento catalog schema before running the test.');
$runs = $resource->getTableName(Queue::RUN);
$issues = $resource->getTableName(Queue::ISSUE);
$prefix = 'history_' . bin2hex(random_bytes(5));
$codes = [$prefix, $prefix . '_other'];
$now = gmdate('Y-m-d H:i:s');
$skus = [];
$runIds = [];

$db->beginTransaction();
try {
    $storeIds = [];
    foreach ($codes as $code) {
        $db->insert($storeTable, [
            'code' => $code, 'website_id' => $default->getWebsiteId(), 'group_id' => $default->getStoreGroupId(),
            'name' => 'Temporary issue evidence store', 'is_active' => 1
        ]);
        $storeIds[] = (int) $db->lastInsertId($storeTable);
    }
    $stores->reinitStores();
    [$main, $other] = $storeIds;
    [$code, $otherCode] = $codes;

    $productIds = [];
    for ($n = 0; $n < 26; ++$n) {
        $sku = $prefix . ($n === 0 ? '-ÉTÉ-青%_' : '-' . $n);
        $db->insert($products, ['attribute_set_id' => $attributeSet, 'type_id' => 'simple', 'sku' => $sku]);
        $skus[] = $sku;
        $productIds[] = (int) $db->lastInsertId($products);
    }
    $insertRun = static function (int $storeId, string $status, int $count) use ($db, $runs, $now, $prefix): int {
        $db->insert($runs, [
            'store_id' => $storeId, 'status' => $status, 'scope_hash' => hash('sha256', $prefix),
            'checked' => $count, 'new_count' => $count, 'started_at' => $now,
            'finished_at' => $status === 'complete' ? $now : null
        ]);
        return (int) $db->lastInsertId($runs);
    };
    $runIds[] = $earlier = $insertRun($main, 'complete', 1);
    $runIds[] = $latest = $insertRun($main, 'complete', count($productIds));
    $runIds[] = $scanning = $insertRun($main, 'scanning', 1);
    $runIds[] = $foreign = $insertRun($other, 'complete', 1);
    $db->insertMultiple($resource->getTableName(Queue::WATCH), [
        ['store_id' => $main, 'current_id' => $latest, 'active_id' => $scanning],
        ['store_id' => $other, 'current_id' => $foreign, 'active_id' => 0]
    ]);

    $insertIssue = static function (int $run, int $id, string $path) use ($db, $issues, $now): void {
        $db->insert($issues, [
            'run_id' => $run, 'product_id' => $id, 'fingerprint' => hash('sha256', $id . '/' . $path),
            'path' => $path, 'code' => 'missing', 'message' => 'Missing product URL.', 'state' => 'new',
            'first_seen' => $now, 'last_seen' => $now
        ]);
    };
    $paths = ['café/青%_Item.html', 'café/青XYItem.html', 'café/青%_item.html', 'cafe/青%_Item.html'];
    foreach ($productIds as $n => $id) {
        $insertIssue($latest, $id, $paths[$n] ?? 'pouches/item-' . $n . '.html');
    }
    $insertIssue($earlier, $productIds[0], 'café/old-item.html');
    $insertIssue($scanning, $productIds[0], $paths[0]);
    $insertIssue($foreign, $productIds[0], $paths[0]);

    $search = Query::search($skus[0], (string) $productIds[0], $paths[0]);
    $report = $history->adminReport($code, 'open', $latest, 1, $search);
    checkIssueEvidence(
        count($report['items']) === 1 && $report['items'][0]['current_sku'] === $skus[0]
        && $report['items'][0]['path'] === $paths[0] && !$report['has_more'],
        'Combined exact Unicode search lost the matching finding.'
    );
    foreach ($paths as $n => $path) {
        $matching = $history->adminReport($code, 'open', $latest, 1, ['path' => $path])['items'];
        checkIssueEvidence(
            count($matching) === 1 && (int) $matching[0]['product_id'] === $productIds[$n],
            'Reported path search treated a wildcard, case or accent variant as equivalent.'
        );
    }
    checkIssueEvidence(
        $history->adminReport($code, 'open', $latest, 1, ['sku' => mb_strtolower($skus[0])])['items'] === [],
        'SKU search accepted a case variant.'
    );
    checkIssueEvidence(
        $history->adminReport($code, 'open', $latest, 1, ['product_id' => $productIds[1]] + $search)['items'] === [],
        'SKU, product ID and path were combined as alternatives.'
    );

    $firstPage = $history->evidence($code, 'open', $latest, 1, []);
    $secondPage = $history->evidence($code, 'open', $latest, 2, []);
    $pagedIds = array_map('intval', array_column([...$firstPage['items'], ...$secondPage['items']], 'product_id'));
    checkIssueEvidence(
        $firstPage['page_size'] === 25 && count($firstPage['items']) === 25 && $firstPage['has_more']
        && count($secondPage['items']) === 1 && !$secondPage['has_more'] && $pagedIds === array_reverse($productIds),
        'Evidence pagination exceeded its page bound or duplicated, skipped or reordered findings.'
    );
    $historical = $history->evidence($code, 'open', $earlier, 1, ['product_id' => $productIds[0]]);
    checkIssueEvidence(
        $historical['run_id'] === $earlier && !$historical['suppression_status_available']
        && array_column($historical['items'], 'path') === ['café/old-item.html'],
        'The evidence request did not remain pinned to the earlier completed run.'
    );
    rejectsIssueEvidence(
        fn() => $history->evidence($code, 'open', $scanning, 1, $search),
        'The evidence service exposed a partially completed run.'
    );
    rejectsIssueEvidence(
        fn() => $history->evidence($code, 'open', $foreign, 1, $search),
        'The evidence service exposed a completed run from another store view.'
    );
    $otherReport = $history->evidence($otherCode, 'open', $foreign, 1, $search);
    checkIssueEvidence(count($otherReport['items']) === 1, 'The other store could not access its own completed run.');

    $last = $productIds[25];
    $db->delete($products, ['entity_id = ?' => $last]);
    $deleted = $history->evidence($code, 'open', $latest, 1, ['product_id' => $last, 'path' => 'pouches/item-25.html']);
    checkIssueEvidence(
        count($deleted['items']) === 1 && array_key_exists('current_sku', $deleted['items'][0])
        && $deleted['items'][0]['current_sku'] === null,
        'A deleted product lost its historical finding.'
    );

    $reason = 'Private fixture decision ' . $prefix;
    $issue = $report['items'][0];
    $history->suppress($code, (int) $issue['issue_id'], $reason, 1, 'admin:1', $issue['token']);
    $muted = $history->adminReport($code, 'suppressed', $latest, 1, $search)['items'][0];
    $download = $history->evidence($code, 'suppressed', $latest, 1, $search);
    $contents = json_encode($download, JSON_THROW_ON_ERROR);
    $allowed = [
        'issue_id', 'product_id', 'code', 'path', 'message', 'state', 'first_seen', 'last_seen',
        'suppressed_until', 'current_sku'
    ];
    checkIssueEvidence(
        $muted['reason'] === $reason && count($download['items']) === 1
        && !array_diff(array_keys($download['items'][0]), $allowed)
        && $download['items'][0]['suppressed_until'] === $muted['suppressed_until']
        && !str_contains($contents, $reason) && !str_contains($contents, $muted['token']),
        'The evidence export exposed suppression decision data or omitted the permitted suppression status.'
    );
    checkIssueEvidence(
        $history->evidence($code, 'open', $latest, 1, $search)['items'] === [],
        'Open evidence included a suppressed finding.'
    );

    $skus[] = $renamedSku = $prefix . '-RÉVISÉ';
    $db->update($products, ['sku' => $renamedSku], ['entity_id = ?' => $productIds[0]]);
    $renamed = $history->evidence($code, 'open', $earlier, 1, ['product_id' => $productIds[0]]);
    checkIssueEvidence(
        count($renamed['items']) === 1 && $renamed['items'][0]['current_sku'] === $renamedSku
        && $history->evidence($code, 'open', $earlier, 1, ['sku' => $skus[0]])['items'] === [],
        'Earlier findings did not reflect the product’s current SKU after a rename.'
    );
} finally {
    $db->rollBack();
    $stores->reinitStores();
}

checkIssueEvidence(
    !$db->fetchOne($db->select()->from($storeTable, ['store_id'])->where('code IN (?)', $codes))
    && !$db->fetchOne($db->select()->from($products, ['entity_id'])->where('sku IN (?)', $skus))
    && !$db->fetchOne($db->select()->from($runs, ['run_id'])->where('run_id IN (?)', $runIds)),
    'Temporary store, product or run data was not removed.'
);
fwrite(STDOUT, "Scoped issue search, completed run selection, bounded evidence and private suppression fields passed. Fixture data rolled back.\n");
