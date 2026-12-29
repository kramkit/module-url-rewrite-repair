<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Model\Audit;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\BatchSeries;
use KramKit\UrlRewriteRepair\Model\ReviewContext;
use KramKit\UrlRewriteRepair\Model\SeriesPaths;
use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use KramKit\UrlRewriteRepair\Model\IntegrityAudit;
use KramKit\UrlRewriteRepair\Model\ProductOwnership;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Api\GroupRepositoryInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewriteFactory;

function checkOwnership(bool $pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

function expectOwnershipBlocked(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('An unsafe batch change was accepted.');
}

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Run with MAGENTO_ROOT --disposable on an isolated local test installation.');
}
$root = realpath($argv[1]);
checkOwnership($root !== false && is_file($root . '/app/etc/env.php'), 'Supply a Magento installation root.');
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
$websiteId = (int) $store->getWebsiteId();
$rootId = (int) $objects->get(GroupRepositoryInterface::class)->get($store->getStoreGroupId())->getRootCategoryId();
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$rewrites = $resource->getTableName('url_rewrite');
$batches = $resource->getTableName('kramkit_url_rewrite_batch');
$batch = $objects->get(Batch::class);
$products = $objects->get(ProductRepositoryInterface::class);
$categories = $objects->get(CategoryRepositoryInterface::class);
$pages = $objects->get(PageRepositoryInterface::class);
$productFactory = $objects->get(ProductFactory::class);
$attributes = $objects->get(ProductResource::class);
$prefix = 'batch-ownership-' . bin2hex(random_bytes(8));
$cleanup = [];

$rewrite = fn(string $path) => $db->fetchRow(
    $db->select()->from($rewrites)->where('store_id = ?', $storeId)->where('request_path = ?', $path)
);
$removeRoutes = function (string $type, int $id) use ($db, $rewrites, $storeId): void {
    $db->delete($rewrites, ['store_id = ?' => $storeId, 'entity_type = ?' => $type, 'entity_id = ?' => $id]);
};
$createProduct = function (string $key, bool $missing) use (
    $products,
    $productFactory,
    $websiteId,
    $rewrite,
    $removeRoutes,
    &$cleanup
): int {
    $product = $products->save(
        $productFactory->create()->setStoreId(0)->setTypeId('simple')->setAttributeSetId(4)->setName('Travel kit')
            ->setSku($key)->setUrlKey($key)->setStatus(Status::STATUS_ENABLED)
            ->setVisibility(Visibility::VISIBILITY_BOTH)->setPrice(19)->setWebsiteIds([$websiteId])
    );
    $id = (int) $product->getId();
    $cleanup[] = fn() => $products->delete($product);
    $path = $key . '.html';
    $native = $rewrite($path);
    checkOwnership($native && $native['entity_type'] === 'product' && (int) $native['entity_id'] === $id,
        'The test requires the standard .html suffix and native product URL generation.');
    if ($missing) {
        $removeRoutes('product', $id);
    }
    return $id;
};

// Write scoped values without Magento's save observers regenerating the missing rewrites.
$setAttribute = function (int $id, string $code, int $scope, int|string|null $value) use ($attributes, $db): void {
    $attribute = $attributes->getAttribute($code);
    $db->insertOnDuplicate($attribute->getBackend()->getTable(), [
        'attribute_id' => (int) $attribute->getId(), 'store_id' => $scope, 'entity_id' => $id, 'value' => $value
    ], ['value']);
};
$preview = function (array $ids, array $statuses) use ($batch, $db, $batches, $storeId, &$cleanup): array {
    $plan = $batch->preview('default', 'product', implode(',', $ids), '', false, 'cli');
    $batchId = $plan['batch_id'];
    $cleanup[] = fn() => $db->delete($batches, ['batch_id = ?' => $batchId, 'store_id = ?' => $storeId]);
    sort($ids, SORT_NUMERIC);
    checkOwnership(array_column($plan['items'], 'id') === $ids, 'The preview changed the sorted selection.');
    checkOwnership(array_column($plan['items'], 'status') === $statuses,
        'Unexpected product preview: ' . json_encode($plan['items'], JSON_THROW_ON_ERROR));
    return $plan;
};

try {
    $firstKey = $prefix . '-first';
    $lastKey = $prefix . '-last';
    $competitorKey = $prefix . '-competitor';
    $firstPath = $firstKey . '.html';
    $lastPath = $lastKey . '.html';
    $first = $createProduct($firstKey, true);
    $last = $createProduct($lastKey, true);
    $rights = $resource->getTableName(ProductOwnership::TABLE);
    $owned = ['store_id = ?' => $storeId, 'product_id IN (?)' => [$first, $last]];
    $cleanup[] = fn() => $db->delete($rights, $owned);
    $ownedIds = fn() => array_map('intval', $db->fetchCol(
        $db->select()->from($rights, ['product_id'])->where('store_id = ?', $storeId)
            ->where('product_id IN (?)', [$first, $last])->order('product_id')
    ));
    $competitor = $createProduct($competitorKey, true);
    $unrelatedPath = $prefix . '-unrelated.html';
    $createProduct($prefix . '-unrelated', false);
    $unrelatedRow = $rewrite($unrelatedPath);

    // Inspect paginated owner and relation evidence without modifying either table.
    $integrity = $objects->get(IntegrityAudit::class);
    $db->beginTransaction();
    try {
        $cursor = (int) $db->fetchOne($db->select()->from($rewrites, [new Zend_Db_Expr('MAX(url_rewrite_id)')]));
        $metadata = json_encode(['category_id' => (string) $rootId], JSON_THROW_ON_ERROR);
        $testRows = [];
        foreach ([
            ['product', $first, 0, $metadata],
            ['product', $last, 301, $metadata],
            ['cms-page', 0, 301, null],
            ['product', $first, 0, $metadata]
        ] as $index => [$kind, $owner, $redirect, $context]) {
            $db->insert($rewrites, [
                'store_id' => $storeId, 'entity_type' => $kind, 'entity_id' => $owner,
                'request_path' => $prefix . '-context-' . $index, 'target_path' => $firstPath,
                'redirect_type' => $redirect, 'metadata' => $context, 'is_autogenerated' => 1
            ]);
            $testRows[] = (int) $db->lastInsertId($rewrites);
        }
        $relations = $resource->getTableName('catalog_url_rewrite_product_category');
        $db->insert($relations, ['product_id' => $last, 'category_id' => $rootId, 'url_rewrite_id' => $testRows[3]]);
        $snapshot = fn() => [
            $db->fetchAll($db->select()->from($rewrites)->where('url_rewrite_id IN (?)', $testRows)->order('url_rewrite_id')),
            $db->fetchAll($db->select()->from($relations)->where('url_rewrite_id IN (?)', $testRows))
        ];
        $initial = $snapshot();
        $page = $integrity->scan('default', $cursor, 2);
        checkOwnership($page['next_after'] === $testRows[1]
            && array_column($page['findings'], 'code', 'id') === [$testRows[0] => 'relation_missing'],
            'Integrity review skipped a missing relation or flagged a historical redirect.');
        $page = $integrity->scan('default', $page['next_after'], 2);
        checkOwnership($page['next_after'] === null && array_column($page['findings'], 'code', 'id') === [
            $testRows[2] => 'missing_owner', $testRows[3] => 'relation_product_mismatch'
        ], 'Integrity review missed the absent owner or mismatched relation.');
        checkOwnership($snapshot() === $initial, 'The integrity audit modified route evidence.');
    } finally {
        $db->rollBack();
    }

    $setAttribute($competitor, 'url_key', 0, $firstKey);
    $duplicate = $preview([$competitor, $first], ['blocked', 'blocked']);
    checkOwnership(array_column($duplicate['items'], 'request_path') === [$firstPath, $firstPath],
        'Both active owners must resolve to the same missing path.');
    expectOwnershipBlocked(fn() => $batch->apply('default', $duplicate['batch_id'], $duplicate['confirm'], 'cli'));
    checkOwnership(!$rewrite($firstPath), 'The duplicate claim left a rewrite.');

    // Match the DB collation, including on stores where letter case matters.
    $setAttribute($competitor, 'url_key', 0, strtoupper($firstKey));
    $urlKeyAttribute = $attributes->getAttribute('url_key');
    $sameKey = $db->fetchOne(
        $db->select()->from($urlKeyAttribute->getBackend()->getTable(), ['entity_id'])
            ->where('entity_id = ?', $competitor)->where('attribute_id = ?', (int) $urlKeyAttribute->getId())
            ->where('store_id = 0')->where('value = ?', $firstKey)
    );
    $preview([$first], [$sameKey ? 'blocked' : 'ready']);
    $preview([$first, $last], [$sameKey ? 'blocked' : 'ready', 'ready']);
    $setAttribute($competitor, 'url_key', 0, $firstKey);
    $setAttribute($competitor, 'url_key', $storeId, null);
    $preview([$first], ['ready']);
    $preview([$first, $last], ['ready', 'ready']);
    $setAttribute($competitor, 'url_key', $storeId, $competitorKey);
    $scoped = $preview([$first, $competitor], ['ready', 'ready']);
    checkOwnership(array_column($scoped['items'], 'request_path') === [$firstPath, $competitorKey . '.html'],
        'The store URL key must override the default key.');
    $setAttribute($competitor, 'url_path', $storeId, $firstKey);
    $preview([$first], ['blocked']);
    $preview([$first, $last], ['blocked', 'ready']);
    $setAttribute($competitor, 'url_path', $storeId, $competitorKey);

    $setAttribute($competitor, 'url_key', $storeId, $firstKey);
    $setAttribute($competitor, 'url_path', $storeId, $firstKey);
    $setAttribute($competitor, 'status', $storeId, Status::STATUS_DISABLED);
    $disabled = $preview([$first, $competitor], ['blocked', 'blocked']);
    checkOwnership(array_column($disabled['items'], 'request_path') === [$firstPath, ''],
        'A disabled product must retain its claim and be ineligible for repair.');
    $setAttribute($competitor, 'url_key', $storeId, $competitorKey);
    $setAttribute($competitor, 'url_path', $storeId, $competitorKey);
    $setAttribute($competitor, 'status', $storeId, Status::STATUS_ENABLED);

    $category = $categories->save($objects->get(CategoryFactory::class)->create()->setStoreId(0)
        ->setName('Travel accessories')->setUrlKey($firstKey)->setParentId($rootId)->setIsActive(true));
    try {
        $removeRoutes('category', (int) $category->getId());
        checkOwnership(!$rewrite($firstPath), 'The category fixture must claim the path without a rewrite.');
        $preview([$first], ['blocked']);
        $preview([$first, $last], ['blocked', 'ready']);
        // Incomplete imports can leave either category attribute only at store scope.
        $categoryResource = $objects->get(CategoryResource::class);
        $db->beginTransaction();
        try {
            $scoped = [];
            foreach (['url_key', 'url_path'] as $code) {
                $attribute = $categoryResource->getAttribute($code);
                $table = $attribute->getBackend()->getTable();
                $where = [
                    'entity_id = ?' => (int) $category->getId(),
                    'attribute_id = ?' => (int) $attribute->getId()
                ];
                $db->delete($table, $where);
                $scoped[$code] = [
                    'entity_id' => (int) $category->getId(),
                    'attribute_id' => (int) $attribute->getId(),
                    'store_id' => $storeId,
                    'value' => $firstKey
                ];
            }
            $preview([$first], ['ready']);
            $preview([$first, $last], ['ready', 'ready']);
            foreach ($scoped as $code => $row) {
                $table = $categoryResource->getAttribute($code)->getBackend()->getTable();
                $db->insert($table, $row);
                $preview([$first], ['blocked']);
                $preview([$first, $last], ['blocked', 'ready']);
                $db->delete($table, [
                    'entity_id = ?' => $row['entity_id'], 'attribute_id = ?' => $row['attribute_id']
                ]);
            }
        } finally {
            $db->rollBack();
        }
    } finally {
        $categories->delete($category);
    }

    $page = $pages->save($objects->get(PageFactory::class)->create()->setTitle('Travel guide')
        ->setIdentifier($firstPath)->setContent('Travel guide')->setIsActive(true)->setStores([$storeId]));
    try {
        $removeRoutes('cms-page', (int) $page->getId());
        checkOwnership(!$rewrite($firstPath), 'The CMS fixture must claim the path without a rewrite.');
        $preview([$first], ['blocked']);
        $preview([$first, $last], ['blocked', 'ready']);
    } finally {
        $pages->delete($page);
    }

    $alternatePath = $prefix . '-alternate.html';
    $db->insert($rewrites, [
        'entity_type' => 'product', 'entity_id' => $first, 'store_id' => $storeId, 'request_path' => $alternatePath,
        'target_path' => 'catalog/product/view/id/' . $first, 'redirect_type' => 0
    ]);
    $alternate = $rewrite($alternatePath);
    $alternateWhere = ['store_id = ?' => $storeId, 'request_path = ?' => $alternatePath];
    $cleanup[] = fn() => $db->delete($rewrites, $alternateWhere);
    $preview([$first, $last], ['blocked', 'ready']);
    checkOwnership($rewrite($alternatePath) === $alternate, 'Preview changed the same-owner alternate rewrite.');
    $audit = $objects->get(Audit::class);
    $gap = fn() => $audit->scan('default', 'product', $first - 1, 1)['findings'][0]['code'] ?? null;
    checkOwnership($gap() === 'alternate_path', 'The bounded scan missed an alternate rewrite.');
    $db->delete($rewrites, $alternateWhere);
    checkOwnership($gap() === 'missing', 'The bounded scan missed a missing rewrite.');

    foreach ([
        ['', [$firstKey, $firstKey]],
        ['', [strtoupper($firstKey)]],
        ['', [$lastKey . ' ']],
        ['', [$firstKey, $prefix . '-absent']],
        [(string) $first, [$firstKey]]
    ] as [$ids, $skus]) {
        try {
            $invalid = $batch->preview('default', 'product', $ids, '', false, 'cli', $skus);
            $cleanup[] = fn() => $db->delete($batches, ['batch_id = ?' => $invalid['batch_id'], 'store_id = ?' => $storeId]);
            throw new RuntimeException('Invalid or mixed SKU selection produced a preview.');
        } catch (InvalidArgumentException $error) {
            checkOwnership($error->getMessage() !== '', 'The SKU validation error needs an explanation.');
        }
    }
    $bySku = $batch->preview('default', 'product', '', '', false, 'cli', [$lastKey, $firstKey]);
    $cleanup[] = fn() => $db->delete($batches, ['batch_id = ?' => $bySku['batch_id'], 'store_id = ?' => $storeId]);
    checkOwnership($bySku['input_version'] === 2, 'Earlier workers could process the SKU review as an ID selection.');
    checkOwnership(array_column($bySku['items'], 'sku', 'id') === [$first => $firstKey, $last => $lastKey],
        'The review lost an exact SKU or changed its product assignment.');
    $productTable = $resource->getTableName('catalog_product_entity');
    try {
        $db->update($productTable, ['sku' => $prefix . '-vacant'], ['entity_id = ?' => $last]);
        $db->update($productTable, ['sku' => $lastKey], ['entity_id = ?' => $competitor]);
        expectOwnershipBlocked(fn() => $batch->apply('default', $bySku['batch_id'], $bySku['confirm'], 'cli'));
        checkOwnership(!$rewrite($firstPath) && !$rewrite($lastPath), 'A reassigned SKU left an inserted route.');
    } finally {
        $db->update($productTable, ['sku' => $competitorKey], ['entity_id = ?' => $competitor]);
        $db->update($productTable, ['sku' => $lastKey], ['entity_id = ?' => $last]);
    }

    $plan = $preview([$last, $first], ['ready', 'ready']);
    checkOwnership($plan['input_version'] === 1, 'The legacy ID preview format changed.');
    $apply = fn() => $batch->apply('default', $plan['batch_id'], $plan['confirm'], 'cli');
    // Independent sessions must share the import lock and exclude a third session's recovery.
    $reader = $objects->create(CatalogWriteGuard::class);
    $another = $objects->create(CatalogWriteGuard::class);
    $reader->import(function () use ($another, $apply): void {
        $another->import(fn() => expectOwnershipBlocked($apply));
        expectOwnershipBlocked($apply);
    });
    checkOwnership($batch->get('default', $plan['batch_id']) === $plan, 'A busy writer advanced the journal.');
    checkOwnership(!$rewrite($firstPath) && !$rewrite($lastPath) && !$ownedIds(), 'A busy writer changed routes.');
    $setAttribute($last, 'url_key', $storeId, $lastKey . '-moved');
    expectOwnershipBlocked($apply);
    checkOwnership(!$rewrite($firstPath) && !$rewrite($lastPath), 'A changed selected URL left a partial repair.');
    $setAttribute($last, 'url_key', $storeId, $lastKey);
    $setAttribute($competitor, 'url_key', $storeId, $lastKey);
    expectOwnershipBlocked($apply);
    checkOwnership(!$rewrite($firstPath) && !$rewrite($lastPath), 'The last product claim left a partial repair.');
    checkOwnership($batch->get('default', $plan['batch_id']) === $plan, 'The failed apply advanced the journal.');
    checkOwnership(!$ownedIds(), 'The failed apply kept an undo right.');
    checkOwnership($rewrite($unrelatedPath) === $unrelatedRow, 'The failed apply modified an unrelated rewrite.');

    $setAttribute($competitor, 'url_key', $storeId, $competitorKey);
    // Reject the actor only at journal completion, after all physical inserts and undo rights.
    try {
        $batch->apply('default', $plan['batch_id'], $plan['confirm'], 'invalid');
        throw new RuntimeException('An invalid operator completed the journal.');
    } catch (InvalidArgumentException $error) {
        checkOwnership(!$rewrite($firstPath) && !$rewrite($lastPath) && !$ownedIds(),
            'A journal failure left partial routes or undo rights.');
        checkOwnership($batch->get('default', $plan['batch_id']) === $plan, 'The failed journal advanced.');
    }
    $applied = $apply();
    checkOwnership($applied['state'] === 'applied' && array_column($applied['items'], 'status') === ['inserted', 'inserted'],
        'Removing the competing claim did not allow the two reviewed insertions.');
    $preview([$first, $last], ['present', 'present']);
    $lastRewrite = $rewrite($lastPath);
    checkOwnership(array_column($applied['items'], 'rewrite_id') === [
        (int) $rewrite($firstPath)['url_rewrite_id'], (int) $lastRewrite['url_rewrite_id']
    ], 'The journal did not preserve the physical rewrite IDs.');
    $editedWhere = ['url_rewrite_id = ?' => $applied['items'][0]['rewrite_id']];
    $db->update($rewrites, ['description' => 'Merchant edit'], $editedWhere);
    $edited = $rewrite($firstPath);
    checkOwnership($edited && $edited['description'] === 'Merchant edit' && $lastRewrite,
        'Both planned routes and the merchant edit must exist before undo.');
    $undo = fn() => $batch->undo('default', $applied['batch_id'], $applied['confirm'], 'cli');
    expectOwnershipBlocked($undo);
    checkOwnership($rewrite($firstPath) === $edited && $rewrite($lastPath) === $lastRewrite,
        'The rejected undo changed an inserted rewrite or lost the merchant edit.');
    checkOwnership($rewrite($unrelatedPath) === $unrelatedRow, 'The rejected undo modified an unrelated rewrite.');
    $db->update($rewrites, ['description' => null], $editedWhere);
    $reverted = $undo();
    checkOwnership(array_column($reverted['items'], 'status') === ['reverted', 'reverted'], 'Unexpected undo statuses.');
    checkOwnership(!$rewrite($firstPath) && !$rewrite($lastPath), 'Undo left an inserted rewrite.');
    checkOwnership(!$ownedIds(), 'Successful undo left a product undo right.');
    checkOwnership($rewrite($unrelatedPath) === $unrelatedRow, 'Apply or undo modified an unrelated rewrite.');

    // A terminal can stay open across a configuration save. Never reuse its cached suffix.
    $context = $objects->get(ReviewContext::class);
    $settings = $context->snapshot();
    $db->beginTransaction();
    try {
        $db->insertOnDuplicate($resource->getTableName('core_config_data'), [
            'scope' => 'stores', 'scope_id' => $storeId,
            'path' => 'catalog/seo/product_url_suffix', 'value' => '.different'
        ], ['value']);
        checkOwnership($settings !== $context->snapshot(), 'A changed URL suffix was invisible during review.');
    } finally {
        $db->rollBack();
    }
    checkOwnership($settings === $context->snapshot(), 'The routing settings changed after rollback.');

    $paths = $objects->get(SeriesPaths::class);
    $db->beginTransaction();
    try {
        $db->insert($rewrites, [
            'entity_type' => 'custom', 'entity_id' => 0, 'store_id' => $storeId,
            'request_path' => $firstPath, 'target_path' => 'help', 'redirect_type' => 302, 'is_autogenerated' => 0
        ]);
        $equivalent = (bool) $rewrite(strtoupper($firstPath));
        checkOwnership($paths->conflict([$firstPath => 1, strtoupper($firstPath) => 2])
            === ($equivalent ? [1, 2] : null), 'Series preflight disagrees with the request path collation.');
    } finally {
        $db->rollBack();
    }
    checkOwnership($paths->conflict([$firstPath => 1, $lastPath => 2]) === null,
        'Distinct request paths must pass the series preflight.');
    $series = $objects->get(BatchSeries::class);
    $one = $preview([$first], ['ready']);
    $two = $preview([$last], ['ready']);
    $ids = $one['batch_id'] . ',' . $two['batch_id'];
    $review = $series->show('default', $ids);
    $approve = fn() => $series->change('default', $ids, $review['confirm']['apply'], 'cli', false);
    $setAttribute($competitor, 'url_key', $storeId, $lastKey);
    try {
        $stopped = $approve();
        checkOwnership($stopped['status'] === 'interrupted'
            && $stopped['committed_batch_ids'] === [$one['batch_id']]
            && $stopped['uncertain_batch_ids'] === [$two['batch_id']]
            && $ownedIds() === [$first] && !$rewrite($lastPath), 'The series crossed a changed ownership boundary.');
        expectOwnershipBlocked($approve);
        checkOwnership($batch->get('default', $two['batch_id']) === $two, 'The conflicting batch advanced.');
    } finally {
        $setAttribute($competitor, 'url_key', $storeId, $competitorKey);
    }
    $firstOnly = (string) $one['batch_id'];
    $undoDigest = $series->show('default', $firstOnly)['confirm']['undo'];
    $restored = $series->change('default', $firstOnly, $undoDigest, 'cli', true);
    checkOwnership($restored['status'] === 'reverted' && !$ownedIds() && !$rewrite($firstPath),
        'Guarded recovery of the committed part of a series failed.');

    $saved = $batch->apply('default', $bySku['batch_id'], $bySku['confirm'], 'cli');
    $before = [$rewrite($firstPath), $rewrite($lastPath)];
    $canonical = $objects->get(UrlRewriteFactory::class)->create()
        ->setEntityType('product')->setEntityId($first)->setStoreId($storeId)
        ->setRequestPath($firstPath)->setTargetPath($before[0]['target_path']);
    $persist = $objects->get(UrlPersistInterface::class);
    $objects->get(CatalogWriteGuard::class)->import(fn() => $persist->replace([$canonical]));
    checkOwnership($ownedIds() === [$last], 'Import did not relinquish exactly one product.');
    expectOwnershipBlocked(fn() => $batch->undo('default', $saved['batch_id'], $saved['confirm'], 'cli'));
    checkOwnership([$rewrite($firstPath), $rewrite($lastPath)] === $before, 'Import or blocked undo changed rows.');
    checkOwnership($ownedIds() === [$last], 'Blocked undo did not restore the other product undo right.');
    checkOwnership($batch->get('default', $saved['batch_id']) === $saved, 'Blocked undo changed the batch.');
    // A regular Magento save can publish the identical row outside the import adapter.
    $lastCanonical = (clone $canonical)->setEntityId($last)->setRequestPath($lastPath)
        ->setTargetPath($before[1]['target_path']);
    $persist->replace([$lastCanonical]);
    checkOwnership(!$ownedIds(), 'An ordinary product upsert kept the right to undo.');
    checkOwnership($rewrite($lastPath) === $before[1], 'The upsert fixture changed the physical rewrite.');
    checkOwnership($db->getTransactionLevel() === 0, 'The batch left a transaction open.');
} finally {
    $errors = [];
    foreach (array_reverse($cleanup) as $remove) {
        try {
            $remove();
        } catch (Throwable $error) {
            $errors[] = $error->getMessage();
        }
    }
    checkOwnership(!$errors, 'Fixture cleanup failed: ' . implode(' | ', $errors));
}
fwrite(STDOUT, "Product ownership, import locks, review context, interrupted series and guarded undo passed.\n");
