<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Console\MonitorCommand;
use KramKit\UrlRewriteRepair\Model\Audit;
use KramKit\UrlRewriteRepair\Model\Catalog;
use KramKit\UrlRewriteRepair\Model\CatalogAudit;
use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use KramKit\UrlRewriteRepair\Model\Monitoring\Snapshot;
use KramKit\UrlRewriteRepair\Model\Monitoring\Worker;
use Magento\Catalog\Model\ResourceModel\Product\Collection as Products;
use Magento\CatalogUrlRewrite\Model\ProductUrlPathGenerator;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use Symfony\Component\Console\Tester\CommandTester;

function checkMonitor(bool $pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Supply MAGENTO_ROOT --disposable for an isolated Magento test installation.');
}
$root = realpath($argv[1]);
checkMonitor($root !== false && is_file($root . '/app/etc/env.php'), 'Supply a Magento root.');
$config = require $root . '/app/etc/env.php';
foreach ($config['db']['connection'] as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    checkMonitor(in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
        && ($config['MAGE_MODE'] ?? '') !== 'production', 'Use a local nonproduction database.');
}
unset($config, $connection);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$stores = $objects->get(StoreManagerInterface::class);
$default = $stores->getStore('default');
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName('store');
$code = 'audit_' . bin2hex(random_bytes(6));
$db->insert($table, [
    'code' => $code, 'website_id' => $default->getWebsiteId(), 'group_id' => $default->getStoreGroupId(),
    'name' => 'Temporary monitoring store', 'is_active' => 1
]);
$id = (int) $db->lastInsertId($table);

try {
    $stores->reinitStores();
    $history = $objects->get(History::class);
    $queue = $objects->get(Queue::class);
    $guard = $objects->get(CatalogWriteGuard::class);
    $audit = new class extends Audit {
        public bool $present = false;
        public bool $fail = false;
        public int $windows = 0;
        public ?Closure $duringRead = null;

        public function __construct()
        {
        }

        public function monitorProducts(StoreInterface $store, int $after): array
        {
            ++$this->windows;
            if ($this->duringRead) {
                ($this->duringRead)();
            }
            return $this->scan((string) $store->getCode(), 'product', $after, 100);
        }

        public function scan(string $storeCode, string $type, int $after, int $limit): array
        {
            if ($this->fail) {
                throw new RuntimeException('Injected scan failure.');
            }
            if ($after === 0) {
                return ['checked' => 0, 'next_after' => 200, 'findings' => []];
            }
            checkMonitor($after === 200 && $type === 'product' && $limit === 100, 'Lost the saved cursor.');
            return ['checked' => 1, 'next_after' => null, 'findings' => $this->present ? [] : [[
                'id' => 201, 'path' => 'accessoires/café.html', 'code' => 'missing', 'message' => 'Missing product URL.'
            ]]];
        }
    };
    $step = fn() => $objects->create(Worker::class, ['audit' => $audit])->step($code);
    $cronStep = fn() => $objects->create(Worker::class, ['audit' => $audit])->backgroundStep($code);
    $queue->request($id);
    $guard->import(fn() => checkMonitor($step() === 'busy', 'An active import allowed a scan to start.'));
    checkMonitor($step() === 'scanning' && !$history->report($code)['items'], 'Published a partial first scan.');
    $guard->import(fn() => checkMonitor($cronStep() === 'busy', 'Published a first scan during an import.'));
    checkMonitor(!$history->report($code)['current_id'], 'Exposed a blocked first report.');
    checkMonitor($cronStep() === 'complete' && $audit->windows === 2, 'A fresh worker did not resume the scan.');
    $report = $history->report($code);
    $item = $report['items'][0];
    checkMonitor($item['state'] === 'new' && count($report['items']) === 1, 'Missing new issue.');
    $history->suppress($code, (int) $item['issue_id'], 'Planned migration', 1, 'admin:1', $item['token']);
    $muted = $history->report($code, 'suppressed')['items'][0];
    checkMonitor(!$history->report($code)['items'] && $muted['reason'] === 'Planned migration', 'Suppression failed.');
    $history->suppress($code, (int) $muted['issue_id'], '', 0, 'admin:1', $muted['token']);
    try {
        $history->suppress($code, (int) $item['issue_id'], 'Stale form', 2, 'admin:2', $item['token']);
        throw new RuntimeException('Accepted an old form after a suppression was added and removed.');
    } catch (DomainException $expected) {
        checkMonitor(count($history->report($code)['items']) === 1, 'An old form changed a suppression.');
    }

    $queue->request($id);
    checkMonitor($step() === 'scanning' && $step() === 'resolving' && $step() === 'complete', 'Repeat scan failed.');
    $again = $history->report($code);
    checkMonitor($again['items'][0]['state'] === 'ongoing' && !$history->report($code, 'changes')['items'],
        'An unchanged product created another incident.');
    // A fresh import can arrive after the worker reads the queue but before it checkpoints.
    $queue->request($id);
    $audit->duringRead = fn() => $queue->request($id);
    checkMonitor($cronStep() === 'superseded' && $queue->watch($id)['pending']
        && $history->report($code)['current_id'] === $again['current_id'], 'Published stale import evidence.');
    $audit->duringRead = null;

    // A dangling or foreign active checkpoint cannot be treated as a new run.
    $watchTable = $resource->getTableName(Queue::WATCH);
    $activeId = $queue->watch($id)['active_id'];
    $db->update($watchTable, ['active_id' => 4294967295], ['store_id = ?' => $id]);
    try {
        $cronStep();
        throw new RuntimeException('Accepted a missing active checkpoint.');
    } catch (RuntimeException $error) {
        checkMonitor($error->getMessage() === 'The active product audit checkpoint is missing.'
            && $queue->watch($id)['pending'], 'Lost a pending scan while checking the active run.');
    } finally {
        $db->update($watchTable, ['active_id' => $activeId], ['store_id = ?' => $id]);
    }
    $audit->present = true;
    $queue->request($id);
    checkMonitor($step() === 'scanning' && $step() === 'resolving', 'Expected a staged resolution.');
    checkMonitor($history->report($code)['current_id'] === $again['current_id'], 'Published a partial resolution.');
    $guard->import(fn() => checkMonitor($cronStep() === 'busy', 'Resolved issues while an importer held the guard.'));
    checkMonitor($history->report($code)['current_id'] === $again['current_id']
        && !(int) $queue->watch($id)['failures'], 'A blocked resolution changed the report or consumed a retry.');
    $queue->request($id);
    $audit->fail = true;
    for ($attempt = 1; $attempt <= 3; ++$attempt) {
        try {
            $step();
            throw new RuntimeException('Expected a scan failure.');
        } catch (RuntimeException $error) {
            checkMonitor($error->getMessage() === 'Injected scan failure.', 'Unexpected worker error.');
        }
    }
    $failed = $history->report($code);
    checkMonitor($failed['runs'][0]['status'] === 'failed' && $failed['runs'][1]['status'] === 'superseded'
        && $failed['current_id'] === $again['current_id'], 'An interrupted scan displaced the last known result.');
    $audit->fail = false;
    $queue->request($id);
    checkMonitor($step() === 'scanning' && $step() === 'resolving' && $step() === 'complete', 'Retry did not finish.');
    checkMonitor(!$history->report($code)['items'] && count($history->report($code, 'resolved')['items']) === 1,
        'A completed scan did not resolve the issue.');
    checkMonitor(count($history->report($code, 'open', $again['current_id'])['items']) === 1, 'Lost earlier evidence.');

    // A resolved-only baseline has no active issues. New issues do not invalidate a full set of matches.
    $repeat = new class extends Audit {
        public array $paths = [];
        public ?Closure $duringRead = null;

        public function __construct()
        {
        }

        public function monitorProducts(StoreInterface $store, int $after): array
        {
            if ($this->duringRead) {
                ($this->duringRead)();
            }
            $rows = [];
            foreach ($this->paths as $productId => $path) {
                $rows[] = ['id' => $productId, 'path' => $path, 'code' => 'missing', 'message' => 'Missing.'];
            }
            return ['checked' => 3, 'next_after' => null, 'findings' => $rows];
        }
    };
    $background = $objects->create(Worker::class, ['audit' => $repeat]);
    $advance = fn() => $background->backgroundStep($code);
    $queue->request($id);
    checkMonitor($advance() === 'complete', 'A resolved-only report required an extra checkpoint.');
    $repeat->paths = [301 => 'bag.html'];
    $queue->request($id);
    checkMonitor($advance() === 'complete', 'An empty baseline required an extra checkpoint.');
    $priorId = $queue->watch($id)['current_id'];
    $repeat->paths[302] = 'cup.html';
    $queue->request($id);
    $repeat->duringRead = fn() => $queue->request($id);
    checkMonitor(
        $advance() === 'superseded' && $queue->watch($id)['current_id'] === $priorId,
        'An import during the last page allowed early publication.'
    );
    $repeat->duringRead = null;
    checkMonitor($advance() === 'complete', 'New findings forced a comparison of an entirely retained baseline.');
    $retained = $history->report($code)['runs'][0];
    checkMonitor(
        (int) $retained['ongoing_count'] === 1 && (int) $retained['new_count'] === 1
            && (int) $retained['resolved_count'] === 0,
        'An added finding changed the classification of a retained finding.'
    );
    $repeat->paths[301] = 'case.html';
    $queue->request($id);
    checkMonitor($advance() === 'resolving', 'Equal totals concealed a changed fingerprint.');
    $guard->import(fn() => checkMonitor($advance() === 'busy', 'Published a mixed report during an import.'));
    checkMonitor($advance() === 'complete', 'Mixed comparison did not resume.');
    $mixed = $history->report($code)['runs'][0];
    checkMonitor(
        (int) $mixed['new_count'] === 1 && (int) $mixed['ongoing_count'] === 1 && (int) $mixed['resolved_count'] === 1,
        'Mixed comparison lost a changed path.'
    );
    $repeat->paths = [301 => 'new-case.html', 302 => 'mug.html'];
    $queue->request($id);
    checkMonitor($advance() === 'resolving' && $advance() === 'complete', 'All-replaced comparison failed.');
    $replaced = $history->report($code)['runs'][0];
    checkMonitor(
        (int) $replaced['new_count'] === 2 && (int) $replaced['ongoing_count'] === 0
            && (int) $replaced['resolved_count'] === 2,
        'A new issue for the same product masked its previous issue.'
    );

    // Reject an invalid baseline even when its counters would otherwise allow immediate publication.
    $runs = $resource->getTableName(Queue::RUN);
    $selector = ['store_id = ?' => $id, 'run_id = ?' => $replaced['run_id']];
    $queue->request($id);
    $db->update($runs, ['status' => 'failed'], $selector);
    try {
        $advance();
        throw new RuntimeException('Published against an incomplete baseline.');
    } catch (RuntimeException $error) {
        $blocked = $queue->watch($id);
        checkMonitor(
            $error->getMessage() === 'The previous product audit is incomplete.'
                && (int) $blocked['current_id'] === (int) $replaced['run_id'] && (int) $blocked['failures'] === 1,
            'An invalid baseline displaced the current report.'
        );
    } finally {
        $db->update($runs, ['status' => 'complete'], $selector);
    }
    $guard->import(fn() => checkMonitor($advance() === 'busy', 'Published retained findings during an import.'));
    checkMonitor(
        (int) $queue->watch($id)['failures'] === 1 && $advance() === 'complete',
        'A retry lost its final checkpoint or wrote duplicate findings.'
    );

    $cluster = new class extends Audit {
        public array $limits = [];

        public function __construct()
        {
        }

        public function monitorProducts(StoreInterface $store, int $after): array
        {
            return $this->scan((string) $store->getCode(), 'product', $after, 500);
        }

        public function scan(string $storeCode, string $type, int $after, int $limit): array
        {
            $this->limits[] = $limit;
            $issues = [];
            if ($after === 500) {
                for ($n = 501; $n <= 600; ++$n) {
                    $issues[] = ['id' => $n, 'path' => "item-$n.html", 'code' => 'missing', 'message' => 'Missing.'];
                }
            }
            $count = $issues ? count($issues) : $limit;
            return ['checked' => $count, 'next_after' => $after + $count, 'findings' => $issues];
        }
    };
    $worker = $objects->create(Worker::class, ['audit' => $cluster]);
    $queue->request($id);
    for ($page = 0; $page < 4; ++$page) {
        checkMonitor($worker->backgroundStep($code) === 'scanning', 'Failed to checkpoint a local cluster.');
    }
    checkMonitor($cluster->limits === [500, 500, 100, 500], 'Window did not shrink and recover with issue density.');
    $queue->request($id);
    checkMonitor($worker->backgroundStep($code) === 'scanning' && end($cluster->limits) === 500,
        'A superseded run influenced the new scan.');

    // Exercise real website, EAV and rewrite reads. Roll back all synthetic products and snapshots together.
    $db->beginTransaction();
    try {
        $schedule = $resource->getTableName('cron_schedule');
        foreach (['success', 'error', 'missed'] as $status) {
            $db->insert($schedule, [
                'job_code' => 'kramkit_url_rewrite_monitor', 'status' => $status,
                'scheduled_at' => '2035-01-01 00:00:00', 'messages' => 'Private diagnostic detail'
            ]);
        }
        $db->insert($schedule, [
            'job_code' => 'another_job', 'status' => 'error', 'scheduled_at' => '2035-01-02 00:00:00'
        ]);
        $command = new CommandTester($objects->create(MonitorCommand::class));
        $before = $queue->watch($id);
        $options = ['--store' => $code, '--cron' => true];
        checkMonitor($command->execute(['action' => 'status'] + $options) === 0, 'Cannot read monitor status.');
        $summary = json_decode($command->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        foreach (['success', 'error', 'missed'] as $status) {
            $entry = $summary['shared_cron'][$status];
            checkMonitor(
                $entry['scheduled_at'] === '2035-01-01 00:00:00'
                    && array_keys($entry) === ['scheduled_at', 'executed_at', 'finished_at'],
                'The monitor exposed unrelated cron data.'
            );
        }
        unset($summary['shared_cron'], $summary['status'], $summary['store']);
        $expected = $history->report($code);
        unset($expected['items'], $expected['has_more'], $expected['selected_id']);
        checkMonitor($summary === $expected, 'CLI progress differs from the store summary.');
        foreach (['queue', 'work'] as $action) {
            checkMonitor($command->execute(['action' => $action] + $options) === 2, 'Cron inspection accepted a write.');
        }
        checkMonitor($before === $queue->watch($id), 'Status polling changed the queue.');

        $products = $resource->getTableName('catalog_product_entity');
        $attrs = $db->fetchPairs(
            $db->select()->from($resource->getTableName('eav_attribute'), ['attribute_code', 'attribute_id'])
                ->where('entity_type_id = ?', 4)
                ->where('attribute_code IN (?)', ['status', 'visibility', 'url_key', 'url_path'])
        );
        $rows = [];
        for ($n = 0; $n < 707; ++$n) {
            $rows[] = ['attribute_set_id' => 4, 'type_id' => 'simple', 'sku' => $code . '-' . $n];
        }
        $db->insertMultiple($products, $rows);
        $ids = array_map('intval', $db->fetchCol($db->select()->from($products, ['entity_id'])
            ->where('sku IN (?)', array_column($rows, 'sku'))->order('entity_id ASC')));
        checkMonitor(count($ids) === 707, 'Missing fixture products.');
        $links = $ints = $keys = [];
        $prefix = str_replace('_', '-', $code);
        $suffix = (string) $objects->get(ScopeConfigInterface::class)->getValue(
            ProductUrlPathGenerator::XML_PATH_PRODUCT_URL_SUFFIX,
            ScopeInterface::SCOPE_STORE,
            $id
        );
        foreach ($ids as $n => $productId) {
            $links[] = ['product_id' => $productId, 'website_id' => $default->getWebsiteId()];
            $base = ['entity_id' => $productId, 'store_id' => 0];
            $ints[] = $base + ['attribute_id' => $attrs['status'], 'value' => 1];
            $ints[] = $base + ['attribute_id' => $attrs['visibility'], 'value' => $n < 500 ? 1 : 4];
            $keys[] = $base + ['attribute_id' => $attrs['url_key'], 'value' => $prefix . '-' . $n];
        }
        $keys[] = ['entity_id' => $ids[502], 'store_id' => $id, 'attribute_id' => $attrs['url_key'], 'value' => 'café'];
        $db->insertMultiple($resource->getTableName('catalog_product_website'), $links);
        $db->insertMultiple($resource->getTableName('catalog_product_entity_int'), $ints);
        $db->insertMultiple($resource->getTableName('catalog_product_entity_varchar'), $keys);
        foreach ([500, 501, 503, 504] as $n) {
            $target = 'catalog/product/view/id/' . $ids[$n];
            $db->insert($resource->getTableName('url_rewrite'), [
                'entity_type' => 'product', 'entity_id' => $ids[$n], 'store_id' => $id,
                'request_path' => ($n < 502 ? 'bags/' : '') . $prefix . '-' . $n . $suffix . ($n === 503 ? '/' : ''),
                'target_path' => $target . ($n === 500 ? '/category/3' : ''),
                'metadata' => $n < 502 ? '{"category_id":"3"}' : null, 'redirect_type' => 0
            ]);
        }
        // Include an ordinary alternate, multiple candidates, a slash collision and a context-only match.
        foreach ([540, 541, 541, 580, 640] as $k => $n) {
            $db->insert($resource->getTableName('url_rewrite'), [
                'entity_type' => 'product', 'entity_id' => $ids[$n], 'store_id' => $id,
                'request_path' => "legacy-$k.html",
                'target_path' => 'catalog/product/view/id/' . $ids[$n === 640 ? 641 : $n],
                'metadata' => $n === 640 ? '{"category_id":"5"}' : null, 'redirect_type' => 0
            ]);
        }
        $db->insert($resource->getTableName('url_rewrite'), [
            'entity_type' => 'custom', 'entity_id' => 0, 'store_id' => $id,
            'request_path' => $prefix . '-580' . $suffix . '/', 'target_path' => 'help', 'redirect_type' => 301
        ]);
        $real = $objects->get(Audit::class);
        $view = $stores->getStore($code);
        $empty = $real->monitorProducts($view, $ids[0] - 1);
        checkMonitor($empty['checked'] === 0 && $empty['next_after'] === $ids[499], 'Lost a hidden window.');
        $found = [];
        $cursor = $empty['next_after'];
        foreach ([101, 100, 6] as $size) {
            $page = $real->monitorProducts($view, $cursor);
            checkMonitor($page['checked'] === $size && count($page['findings']) <= 100, 'Wrong checkpoint size.');
            $found = array_merge($found, $page['findings']);
            $cursor = $page['next_after'];
        }
        $codes = array_column($found, 'code', 'id');
        checkMonitor($cursor === null && count($codes) === 206 && $codes[$ids[500]] === 'missing'
            && $codes[$ids[501]] === 'alternate_path' && $found[2]['path'] === 'cafe' . $suffix
            && $codes[$ids[503]] === 'occupied' && !isset($codes[$ids[504]]), 'Wrong scoped URL classification.');
        $catalog = $objects->get(Catalog::class);
        $inspector = $objects->get(CatalogAudit::class);
        $byId = array_column($found, null, 'id');
        $samples = array_map(static fn(int $n): int => $ids[$n], [500, 501, 502, 503, 504, 540, 541, 580, 640]);
        $entities = $catalog->visibleProducts($view)->addIdFilter($samples)->getItems();
        checkMonitor(count($entities) === count($samples), 'Incomplete comparison set.');
        foreach ($entities as $productId => $entity) {
            $expected = $inspector->inspect($catalog->expected($entity, $id));
            checkMonitor(($byId[$productId] ?? null) === $expected, 'Grouped evidence differs from individual inspection.');
        }
        checkMonitor($codes[$ids[540]] === 'alternate_path' && $codes[$ids[580]] === 'occupied'
            && $codes[$ids[640]] === 'missing', 'An unrelated claim changed the audit decision.');
        try {
            $real->scan($code, 'product', 0, 101);
            throw new RuntimeException('The interactive audit accepted an oversized page.');
        } catch (InvalidArgumentException $expected) {
            checkMonitor($expected->getMessage() !== '', 'Missing input error.');
        }
        $runs = $resource->getTableName(Queue::RUN);
        $snapshot = $objects->get(Snapshot::class);
        $run = ['store_id' => $id, 'status' => 'scanning', 'started_at' => gmdate('Y-m-d H:i:s'),
            'scope_hash' => str_repeat('0', 64)];
        $db->insert($runs, $run);
        $previous = (int) $db->lastInsertId($runs);
        $prior = ['run_id' => $previous, 'checked' => 0, 'ongoing_count' => 0, 'new_count' => 0];
        foreach (array_chunk($found, 100) as $chunk) {
            $prior = $snapshot->findings($prior, 0, [
                'findings' => $chunk, 'checked' => count($chunk), 'next_after' => null
            ]) + $prior;
        }
        $db->insert($runs, $run);
        $current = ['run_id' => (int) $db->lastInsertId($runs), 'cursor_id' => 0, 'resolved_count' => 0];
        foreach ([100, 200, 206] as $total) {
            $current = $snapshot->resolve($current, $previous, true) + $current;
            checkMonitor($current['resolved_count'] === $total
                && $current['status'] === ($total === 206 ? 'complete' : 'resolving'), 'Lost resolved findings.');
        }

        // Compare the scan with Magento's ordinary attribute loader, including absent and scoped-only keys.
        $values = $resource->getTableName('catalog_product_entity_varchar');
        $db->delete($values, ['entity_id IN (?)' => [$ids[700], $ids[701]], 'attribute_id = ?' => $attrs['url_key']]);
        $overrides = [
            [699, $id, 'url_key', ''],
            [701, $id, 'url_key', 'café-bag'],
            [702, 0, 'url_path', 'global-path'],
            [702, $id, 'url_path', 'local-path'],
            [703, 0, 'url_path', 'inherited-path']
        ];
        foreach ($overrides as [$n, $scope, $attribute, $value]) {
            $db->insert($values, [
                'entity_id' => $ids[$n], 'attribute_id' => $attrs[$attribute], 'store_id' => $scope, 'value' => $value
            ]);
        }
        foreach ([697 => 'status', 698 => 'visibility'] as $n => $attribute) {
            $db->insert($resource->getTableName('catalog_product_entity_int'), [
                'entity_id' => $ids[$n], 'attribute_id' => $attrs[$attribute], 'store_id' => $id,
                'value' => $attribute === 'status' ? 2 : 1
            ]);
        }
        foreach ([false, true] as $sparse) {
            if ($sparse) {
                $db->delete($resource->getTableName('catalog_product_website'), [
                    'product_id IN (?)' => [$ids[10], $ids[704]], 'website_id = ?' => $default->getWebsiteId()
                ]);
                $first = $real->monitorProducts($view, $ids[0] - 1);
                checkMonitor(
                    $first['checked'] === 1 && $first['next_after'] === $ids[500],
                    'A gap in website assignments moved the checkpoint.'
                );
            }
            $tail = $real->monitorProducts($view, $ids[695]);
            $control = $catalog->visibleProducts($view)->addIdFilter(array_slice($ids, 696))->getItems();
            $issues = array_column($tail['findings'], null, 'id');
            checkMonitor(
                $tail['next_after'] === null && $tail['checked'] === ($sparse ? 8 : 9)
                    && $tail['checked'] === count($control) && count($issues) === count($control),
                'The audit lost a visible product or included an out-of-scope product.'
            );
            foreach ($control as $productId => $entity) {
                $route = $catalog->expected($entity, $id);
                checkMonitor(
                    $route === null
                        ? ($issues[$productId]['code'] ?? '') === 'invalid_path'
                        : ($issues[$productId] ?? null) === $inspector->inspect($route),
                    'The audit changed the store-specific request path or diagnosis.'
                );
            }
        }

        // Reassign visible products between the website read and the scoped collection load.
        $website = $resource->getTableName('catalog_product_website');
        foreach ([1, 64, 65] as $gapCount) {
            $removed = array_slice($ids, 510, $gapCount);
            $db->delete($website, ['product_id IN (?)' => $removed, 'website_id = ?' => $default->getWebsiteId()]);
            $start = $ids[50] - 1;
            $reference = $real->monitorProducts($view, $start);
            $restore = function () use ($db, $website, $removed, $default): void {
                $db->insertMultiple($website, array_map(
                    static fn(int $productId): array => [
                        'product_id' => $productId, 'website_id' => $default->getWebsiteId()
                    ],
                    $removed
                ));
            };
            $changing = new class ($catalog, $restore) extends Catalog {
                public function __construct(private Catalog $source, private Closure $restore)
                {
                }

                public function visibleProducts(StoreInterface $store): Products
                {
                    ($this->restore)();
                    return $this->source->visibleProducts($store);
                }

                public function expected($entity, int $storeId): ?UrlRewrite
                {
                    return $this->source->expected($entity, $storeId);
                }
            };
            $observed = (new CatalogAudit($changing, $resource))->scan($view, 'product', $start, 500);
            checkMonitor(
                $observed === $reference && $observed['checked'] === 50
                    && $observed['next_after'] === $ids[549 + $gapCount],
                'A late website assignment changed the selected page or cursor.'
            );
        }
    } finally {
        $db->rollBack();
    }
} finally {
    $db->delete($table, ['store_id = ?' => $id, 'code = ?' => $code]);
    $stores->reinitStores();
    checkMonitor(!$db->fetchOne($db->select()->from($resource->getTableName(Queue::RUN), ['run_id'])
        ->where('store_id = ?', $id)), 'Temporary audit rows were not removed.');
}
fwrite(STDOUT, "Monitoring checkpoints, import exclusion, history, suppressions and recovery passed.\n");
