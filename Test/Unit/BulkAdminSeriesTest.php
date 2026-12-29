<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Block\Adminhtml\BulkRestore;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Apply;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Index;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Preview;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\SeriesNavigation;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Undo;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\BatchSeries;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Store\Api\Data\StoreInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class BulkAdminSeriesTest extends TestCase
{
    #[DataProvider('previewResults')]
    public function testSeriesPreviewRedirectsToKnownBatches(array $ids, bool $interrupted, array $query): void
    {
        $batch = $this->createMock(Batch::class);
        $batch->expects(self::never())->method('preview');
        $series = $this->createMock(BatchSeries::class);
        $series->expects(self::once())->method('preview')->with('main', 'product', '1-250', '2,101', true, 'admin:7')
            ->willReturn([
                'batch_ids' => $ids,
                'status' => $interrupted ? 'interrupted' : 'preview',
                'message' => 'Check batch history.',
                'confirm' => ['apply' => str_repeat('a', 64)],
            ]);
        $scope = $this->createMock(StoreScope::class);
        $scope->expects(self::once())->method('resolve')->with('main')
            ->willReturn($this->createStub(StoreInterface::class));
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($interrupted ? self::once() : self::never())->method('addWarningMessage')
            ->with('Check batch history.');
        $context = $this->postContext([
            'store_code' => 'main', 'type' => 'product', 'ids' => '1-250', 'exclude' => '2,101',
            'allow_suffixless' => '1', 'preview_series' => '1',
        ], $query + ['store_code' => 'main'], $messages);
        (new Preview($context, $batch, new NullLogger(), $series, $scope))->execute();
    }

    public static function previewResults(): array
    {
        return [
            'complete' => [[18, 20, 21], false, ['batch_id' => 18, 'series_batches' => '18,20,21']],
            'partial' => [[18, 20], true, ['batch_id' => 18, 'series_batches' => '18,20']],
            'without known batches' => [[], true, []],
        ];
    }

    public function testOrdinarySkuPreviewAndSeriesSkuRejection(): void
    {
        $batch = $this->createMock(Batch::class);
        $batch->expects(self::once())->method('preview')->with('main', 'product', '', '', false, 'admin:7', ['A', 'B'])
            ->willReturn(['batch_id' => 18]);
        $series = $this->createMock(BatchSeries::class);
        $series->expects(self::never())->method('preview');
        $scope = $this->createMock(StoreScope::class);
        $scope->expects(self::never())->method('resolve');
        $post = ['store_code' => 'main', 'type' => 'product', 'skus' => "A\r\nB"];
        $context = $this->postContext($post, ['store_code' => 'main', 'batch_id' => 18]);
        (new Preview($context, $batch, new NullLogger(), $series, $scope))->execute();

        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage')
            ->with('Use entity IDs and ranges for a preview series.');
        $context = $this->postContext($post + ['preview_series' => '1'], ['store_code' => 'main'], $messages);
        (new Preview($context, $batch, new NullLogger(), $series, $scope))->execute();
    }

    #[DataProvider('operations')]
    public function testSeriesUpdateRedirectsWithoutBypassingBatchConfirmation(
        string $action,
        string $reviewed,
        bool $validFormKey,
        bool $changesBatch,
        array $query
    ): void {
        $confirm = str_repeat('b', 64);
        $batch = $this->createMock(Batch::class);
        $operation = $batch->expects($changesBatch ? self::once() : self::never())->method($action);
        $operation->with('main', 20, $confirm, 'admin:7')->willReturn([
            'state' => $action === 'apply' ? 'applied' : 'reverted',
        ]);
        $batch->expects(self::never())->method($action === 'apply' ? 'undo' : 'apply');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($changesBatch ? self::never() : self::once())->method('addErrorMessage');
        $post = ['store_code' => 'main', 'batch_id' => '20', 'series_batches' => '18,20,21'];
        $context = $this->postContext($post + compact('confirm', 'reviewed'), $query, $messages, $validFormKey);
        $controller = $action === 'apply' ? new Apply($context, $batch, new NullLogger())
            : new Undo($context, $batch, new NullLogger());
        $controller->execute();
    }

    public static function operations(): array
    {
        $query = ['store_code' => 'main', 'batch_id' => 20, 'series_batches' => '18,20,21'];
        return [
            'apply current batch' => ['apply', '1', true, true, $query],
            'undo current batch' => ['undo', '1', true, true, $query],
            'missing review approval' => ['apply', '', true, false, $query],
            'invalid form key' => ['undo', '1', false, false, []],
        ];
    }

    public function testReviewUsesOrderedStatesAndOnlyIndividualBatchConfirmation(): void
    {
        $current = ['batch_id' => 20, 'type' => 'product', 'items' => [], 'confirm' => str_repeat('b', 64)];
        $batch = $this->createMock(Batch::class);
        $batch->expects(self::once())->method('get')->with('main', 20)->willReturn($current);
        $batch->expects(self::never())->method('apply');
        $batch->expects(self::never())->method('undo');
        $series = $this->createMock(BatchSeries::class);
        $series->expects(self::never())->method('change');
        $states = [
            ['batch_id' => 18, 'state' => 'applied', 'expires_at' => '2100-01-01 00:00:00'],
            ['batch_id' => 20, 'state' => 'preview', 'expires_at' => '2100-01-01 00:00:00'],
        ];
        $series->expects(self::once())->method('show')->with('main', '18,20')->willReturn([
            'batch_ids' => [18, 20],
            'batches' => array_map(static fn (array $state): array => $state + $current, $states),
            'confirm' => ['apply' => str_repeat('a', 64)],
        ]);
        $block = $this->getMockBuilder(BulkRestore::class)->disableOriginalConstructor()
            ->onlyMethods(['getActiveStores'])->getMock();
        $block->expects(self::once())->method('getActiveStores')->willReturn(['main' => 'Main']);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn($block);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $request = $this->createStub(Http::class);
        $query = ['store_code' => 'main', 'batch_id' => '20', 'series_batches' => '18,20'];
        $request->method('getQueryValue')->willReturnCallback(
            static fn (string $field, mixed $default = null): mixed => $query[$field] ?? $default
        );
        $factory = $this->createStub(ResultFactory::class);
        $factory->method('create')->willReturn($page);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($factory);

        (new Index($context, $batch, new NullLogger(), $series))->execute();

        self::assertNull($block->getData('error'));
        self::assertSame($current, $block->getData('plan'));
        self::assertSame($states, $block->getData('series_navigation'));
        self::assertSame(2, $block->getData('series_position'));
        self::assertSame('18,20', $block->getData('series_batches'));
    }

    #[DataProvider('invalidNavigation')]
    public function testInvalidSeriesLinksAreRejected(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        SeriesNavigation::forBatch($value, 20);
    }

    public static function invalidNavigation(): array
    {
        return [
            'missing current batch' => ['18,19'],
            'duplicate batch' => ['18,20,20'],
            'outside unsigned ID range' => ['20,4294967296'],
            'too many batches' => [implode(',', range(20, 30))],
            'array input' => [['18', '20']],
            'extra characters' => ['18,20,21a'],
        ];
    }

    private function postContext(
        array $post,
        array $query,
        ?ManagerInterface $messages = null,
        bool $validFormKey = true
    ): Context {
        $post += ['form_key' => 'form-key'];
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(
            static fn (string $field, mixed $default = null): mixed => $post[$field] ?? $default
        );
        $request->method('getParam')->willReturn($post['form_key']);
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willReturn($validFormKey);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($user);
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('kramkit_rewrite/bulk/index', ['_query' => $query])
            ->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getFormKeyValidator')->willReturn($validator);
        $context->method('getAuth')->willReturn($auth);
        $context->method('getResultRedirectFactory')->willReturn($factory);
        $context->method('getMessageManager')->willReturn($messages ?? $this->createStub(ManagerInterface::class));
        return $context;
    }
}
