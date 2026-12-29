<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Model\Audit;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\Repair;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ProductFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Api\GroupRepositoryInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Run with MAGENTO_ROOT --disposable on an isolated local test installation.');
}
$root = realpath($argv[1]);
$config = require $root . '/app/etc/env.php';
foreach ($config['db']['connection'] as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    if (!in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || ($config['MAGE_MODE'] ?? '') === 'production') {
        throw new RuntimeException('Use a local nonproduction test database.');
    }
}
unset($config, $connection);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$objects->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_CONFIG);
$store = $objects->get(StoreRepositoryInterface::class)->getActiveStoreByCode('default');
$storeId = (int) $store->getId();
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName('url_rewrite');
$journal = $resource->getTableName('kramkit_url_rewrite_repair');
$repair = $objects->get(Repair::class);
$audit = $objects->get(Audit::class);
$products = $objects->get(ProductRepositoryInterface::class);
$key = 'travel-' . bin2hex(random_bytes(8));
$fixture = $objects->get(ProductFactory::class)->create();
$fixture->setStoreId(0)->setTypeId('simple')->setAttributeSetId(4)->setName('Travel kit')
    ->setSku($key)->setUrlKey($key)->setStatus(1)->setVisibility(4)->setPrice(19)
    ->setWebsiteIds([(int) $store->getWebsiteId()]);

function checkRecovery(bool $pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

function expectBlocked(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('An unsafe operation was accepted.');
}

$product = $products->save($fixture);
$id = (int) $product->getId();
$aliasId = null;
$second = null;
$batchId = null;
$batches = $resource->getTableName('kramkit_url_rewrite_batch');
try {
    $path = $key . '.html';
    $lookup = $db->select()->from($table)->where('request_path = ?', $path)->where('store_id = ?', $storeId);
    $native = $db->fetchRow($lookup);
    checkRecovery($native && (int) $native['entity_id'] === $id && $native['entity_type'] === 'product',
        'The test requires the standard .html suffix and native product URL generation.');
    $db->delete($table, ['url_rewrite_id = ?' => $native['url_rewrite_id']]);
    $db->insert($table, [
        'entity_type' => 'custom', 'entity_id' => 0, 'store_id' => $storeId,
        'request_path' => 'previous-' . $path, 'target_path' => $path, 'redirect_type' => 301
    ]);
    $aliasId = (int) $db->lastInsertId($table);
    $alias = $db->select()->from($table)->where('url_rewrite_id = ?', $aliasId);
    $original = $db->fetchRow($alias);
    $report = $audit->scan('default', 'product', $id - 1, 1);
    checkRecovery(($report['findings'][0]['code'] ?? '') === 'missing', 'Missing product went undetected.');
    $preview = $repair->run('default', 'insert', $id);
    checkRecovery(!$db->fetchRow($lookup), 'Preview created a rewrite.');
    expectBlocked(fn() => $repair->run('default', 'insert', $id, 'obsolete'));
    $db->update($table, ['request_path' => $path . '/'], ['url_rewrite_id = ?' => $aliasId]);
    expectBlocked(fn() => $repair->run('default', 'insert', $id, $preview['confirm']));
    $db->update($table, ['request_path' => 'previous-' . $path], ['url_rewrite_id = ?' => $aliasId]);

    $inserted = $repair->run('default', 'insert', $id, $preview['confirm']);
    $restored = $db->fetchRow($lookup);
    checkRecovery((int) $restored['url_rewrite_id'] === $inserted['rewrite_id'], 'Wrong rewrite ID.');
    unset($native['url_rewrite_id'], $restored['url_rewrite_id']);
    checkRecovery($native === $restored, 'The restored row differs from the native route.');
    checkRecovery(!$audit->scan('default', 'product', $id - 1, 1)['findings'], 'Recheck failed.');
    expectBlocked(fn() => $repair->run('default', 'insert', $id, $preview['confirm']));

    $repairId = $inserted['repair_id'];
    checkRecovery($repair->history('default')[0]['repair_id'] === $repairId, 'History did not match the repair ID.');
    $undo = $repair->run('default', 'undo', $repairId);
    $where = ['url_rewrite_id = ?' => $inserted['rewrite_id']];
    $db->update($table, ['description' => 'Merchant edit'], $where);
    expectBlocked(fn() => $repair->run('default', 'undo', $repairId, $undo['confirm']));
    checkRecovery($db->fetchRow($lookup)['description'] === 'Merchant edit', 'A newer edit was lost.');
    $db->update($table, ['description' => null], $where);
    $repair->run('default', 'undo', $repairId, $undo['confirm']);
    checkRecovery(!$db->fetchRow($lookup), 'Undo left the inserted rewrite.');
    checkRecovery($db->fetchRow($alias) === $original, 'The custom redirect changed.');
    expectBlocked(fn() => $repair->run('default', 'insert', $id, $preview['confirm']));
    expectBlocked(fn() => $repair->run('default', 'undo', $repairId, $undo['confirm']));
    $second = $products->save(
        $objects->get(ProductFactory::class)->create()
            ->setStoreId(0)->setTypeId('simple')->setAttributeSetId(4)->setName('Second travel kit')
            ->setSku($key . '-b')->setUrlKey($key . '-b')->setStatus(1)->setVisibility(4)->setPrice(21)
            ->setWebsiteIds([(int) $store->getWebsiteId()])
    );
    $secondId = (int) $second->getId();
    $otherPath = $key . '-b.html';
    $secondLookup = $db->select()->from($table)->where('store_id = ?', $storeId)
        ->where('request_path = ?', $otherPath);
    $other = $db->fetchRow($secondLookup);
    checkRecovery($other && (int) $other['entity_id'] === $secondId && $other['entity_type'] === 'product',
        'The second native route was not found.');
    $db->delete($table, ['url_rewrite_id = ?' => $other['url_rewrite_id']]);
    $service = $objects->get(Batch::class);
    $single = $repair->run('default', 'insert', $id);
    checkRecovery(strtotime($single['expires_at']) > time(), 'Missing preview expiry.');
    $expired = (time() - 1) . substr($single['confirm'], 10);
    expectBlocked(fn() => $repair->run('default', 'insert', $id, $expired));
    $preview = $service->preview('default', 'product', "$secondId,$id,$id,4294967295", '4294967295', false, 'cli');
    $batchId = $preview['batch_id'];
    checkRecovery(array_column($preview['items'], 'status') === ['ready', 'ready', 'excluded'],
        'Unexpected batch selection.');
    checkRecovery(!$db->fetchRow($lookup) && !$db->fetchRow($secondLookup), 'Batch preview mutated routes.');
    $launch = static function (array $args, int $exit) use ($root): array {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/rewrite-repair', ...$args], $root);
        $process->setTimeout(120);
        checkRecovery($process->run() === $exit, 'Unexpected exit from the repair launcher.');
        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    };
    $shown = $launch(['batch', 'show', '--store=default', "--batch=$batchId"], 0);
    checkRecovery($shown['confirm'] === $preview['confirm'] && $shown['items'] === $preview['items'],
        'The CLI and service disagree about the saved preview.');
    $refused = $launch(['batch', 'review', '--no-interaction', '--store=default', '--type=product', "--ids=$id"], 2);
    checkRecovery($refused['status'] === 'blocked', 'The launcher accepted a noninteractive review.');
    $refused = $launch(['batch', 'apply', '--store=default', "--batch=$batchId", '--confirm=' . str_repeat('0', 64)], 2);
    checkRecovery($refused['status'] === 'blocked' && !$db->fetchRow($lookup) && !$db->fetchRow($secondLookup),
        'The launcher accepted the wrong confirmation.');
    expectBlocked(fn() => $service->apply('default', $batchId, 'wrong', 'cli'));
    $db->update($table, ['request_path' => $otherPath], ['url_rewrite_id = ?' => $aliasId]);
    expectBlocked(fn() => $service->apply('default', $batchId, $preview['confirm'], 'cli'));
    checkRecovery(!$db->fetchRow($lookup), 'The first insertion survived a later conflict.');
    checkRecovery($service->get('default', $batchId) === $preview, 'Failure advanced the batch.');
    $db->update($table, ['request_path' => 'previous-' . $path], ['url_rewrite_id = ?' => $aliasId]);
    $applied = $launch(['batch', 'apply', '--store=default', "--batch=$batchId", '--confirm=' . $preview['confirm']], 0);
    checkRecovery($service->get('default', $batchId)['confirm'] === $applied['confirm'],
        'The service could not verify the newly applied CLI batch.');
    checkRecovery($applied['state'] === 'applied' && $applied['confirm'] !== $preview['confirm'],
        'Expected a new confirmation for undo.');
    expectBlocked(fn() => $service->apply('default', $batchId, $preview['confirm'], 'cli'));
    expectBlocked(fn() => $service->undo('default', $batchId, $preview['confirm'], 'cli'));
    $where = ['url_rewrite_id = ?' => $applied['items'][0]['rewrite_id']];
    $db->update($table, ['description' => 'Merchant edit'], $where);
    expectBlocked(fn() => $service->undo('default', $batchId, $applied['confirm'], 'cli'));
    checkRecovery($db->fetchRow($lookup)['description'] === 'Merchant edit' && (bool) $db->fetchRow($secondLookup),
        'Partial undo or lost merchant change.');
    $db->update($table, ['description' => null], $where);
    $reverted = $service->undo('default', $batchId, $applied['confirm'], 'cli');
    checkRecovery(array_column($reverted['items'], 'status') === ['reverted', 'reverted', 'excluded'],
        'Unexpected undo status.');
    checkRecovery(!$db->fetchRow($lookup) && !$db->fetchRow($secondLookup), 'Batch undo left a route.');
    checkRecovery($db->fetchRow($alias) === $original, 'The batch changed an existing redirect.');
    expectBlocked(fn() => $repair->run('default', 'insert', $id, $single['confirm']));
    checkRecovery(!$db->fetchRow($lookup), 'An old single-product approval survived a batch round trip.');
    expectBlocked(fn() => $service->undo('default', $batchId, $applied['confirm'], 'cli'));
    checkRecovery($db->getTransactionLevel() === 0, 'An operation left a transaction open.');
} finally {
    if ($batchId) {
        $db->delete($batches, ['batch_id = ?' => $batchId, 'store_id = ?' => $storeId]);
    }
    if ($aliasId) {
        $db->delete($table, ['url_rewrite_id = ?' => $aliasId, 'entity_type = ?' => 'custom']);
    }
    $db->delete($journal, ['product_id = ?' => $id, 'store_id = ?' => $storeId]);
    if ($second) {
        $products->delete($second);
    }
    $products->delete($product);
}
$rootId = $objects->get(GroupRepositoryInterface::class)->get($store->getStoreGroupId())->getRootCategoryId();
foreach (['category', 'cms'] as $type) {
    $entities = [];
    $nativeRows = [];
    $batchIds = [];
    $repository = $objects->get($type === 'category' ? CategoryRepositoryInterface::class : PageRepositoryInterface::class);
    $entityType = $type === 'category' ? 'category' : 'cms-page';
    try {
        foreach (['one', 'two'] as $suffix) {
            $slug = $key . '-' . $type . '-' . $suffix;
            $entity = $type === 'category'
                ? $objects->get(CategoryFactory::class)->create()->setStoreId(0)->setName($slug)
                    ->setUrlKey($slug)->setParentId($rootId)->setIsActive(true)
                : $objects->get(PageFactory::class)->create()->setTitle($slug)->setIdentifier($slug)
                    ->setContent('Test page')->setIsActive(true)->setStores([$storeId]);
            $saved = $repository->save($entity);
            $entityId = (int) $saved->getId();
            $entities[$entityId] = $saved;
            $row = $db->fetchRow(
                $db->select()->from($table)->where('store_id = ?', $storeId)->where('entity_type = ?', $entityType)
                    ->where('entity_id = ?', $entityId)->where('redirect_type = 0')->where('metadata IS NULL')
            );
            checkRecovery($row && str_starts_with($row['request_path'], $slug), 'Missing native ' . $type . ' route.');
            $nativeRows[$entityId] = $row;
        }
        $ids = implode(',', array_keys($entities));
        $existing = $service->preview('default', $type, $ids, '', false, 'cli');
        $batchIds[] = $existing['batch_id'];
        checkRecovery(array_column($existing['items'], 'status') === ['present', 'present'], 'Existing route status.');
        expectBlocked(fn() => $service->apply('default', $existing['batch_id'], $existing['confirm'], 'cli'));
        $db->delete($table, ['url_rewrite_id IN (?)' => array_column($nativeRows, 'url_rewrite_id')]);
        $plan = $service->preview('default', $type, $ids, '', false, 'cli');
        $batchIds[] = $plan['batch_id'];
        checkRecovery(array_column($plan['items'], 'status') === ['ready', 'ready'], 'Expected missing ' . $type . ' paths.');
        $applied = $service->apply('default', $plan['batch_id'], $plan['confirm'], 'cli');
        foreach ($applied['items'] as $item) {
            $actual = $db->fetchRow(
                $db->select()->from($table)->where('url_rewrite_id = ?', $item['rewrite_id'])
            );
            $expected = $nativeRows[$item['id']];
            unset($expected['url_rewrite_id'], $actual['url_rewrite_id']);
            checkRecovery($actual === $expected, 'Restored fields differ from native ' . $type . ' fields.');
        }
        $service->undo('default', $plan['batch_id'], $applied['confirm'], 'cli');
        $remaining = $db->fetchOne(
            $db->select()->from($table, ['url_rewrite_id'])->where('store_id = ?', $storeId)
                ->where('request_path IN (?)', array_column($nativeRows, 'request_path'))
        );
        checkRecovery($remaining === false, 'Undo left a ' . $type . ' route.');
    } finally {
        if ($batchIds) {
            $db->delete($batches, ['batch_id IN (?)' => $batchIds, 'store_id = ?' => $storeId]);
        }
        foreach ($entities as $entity) {
            $repository->delete($entity);
        }
    }
}
fwrite(STDOUT, "Product, category and CMS recovery, conflict rollback, guarded undo and fixture cleanup passed.\n");
