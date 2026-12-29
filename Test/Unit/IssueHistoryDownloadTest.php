<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Download;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Index;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class IssueHistoryDownloadTest extends TestCase
{
    public function testReaderPermissionAllowsDownloadWithoutManagePermission(): void
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->expects(self::exactly(2))->method('isAllowed')->with(Index::ADMIN_RESOURCE)->willReturn(true, false);
        $action = new class ($auth) extends Download {
            public function __construct(AuthorizationInterface $auth)
            {
                $this->_authorization = $auth;
            }

            public function canDownload(): bool
            {
                return $this->_isAllowed();
            }
        };
        self::assertTrue($action->canDownload());
        self::assertFalse($action->canDownload());
    }

    public function testAttachmentUsesPinnedRunAndPageWithoutCaching(): void
    {
        $query = [
            'store_code' => 'main', 'run_id' => '52', 'page' => '3', 'filter' => 'changes',
            'sku' => 'CAM-%', 'product_id' => '123', 'path' => 'café/pouch.html',
        ];
        $search = ['sku' => 'CAM-%', 'product_id' => 123, 'path' => 'café/pouch.html'];
        $evidence = ['run_id' => 52, 'page' => 3, 'items' => [['path' => 'café/pouch.html']]];
        $history = $this->createMock(History::class);
        $history->expects(self::once())->method('evidence')->with('main', 'changes', 52, 3, $search)
            ->willReturn($evidence);

        $headers = [];
        $response = $this->createMock(HttpInterface::class);
        $response->expects(self::exactly(4))->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use (&$headers, $response): HttpInterface {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $response;
            }
        );
        $response->expects(self::once())->method('setBody')->willReturnCallback(
            static function (string $body) use ($evidence, $response): HttpInterface {
                self::assertSame($evidence, json_decode($body, true, 512, JSON_THROW_ON_ERROR));
                return $response;
            }
        );
        $this->controller($history, $query)->execute()->renderResult($response);
        self::assertSame('private, no-store', $headers['Cache-Control']);
        self::assertSame('application/json; charset=UTF-8', $headers['Content-Type']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('attachment; filename="url-rewrite-issues-run-52-page-3.json"', $headers['Content-Disposition']);
    }

    public function testOmittingRunCannotDownloadLatestEvidenceImplicitly(): void
    {
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('evidence');
        $response = $this->createMock(HttpInterface::class);
        $response->expects(self::once())->method('setHttpResponseCode')->with(400);
        $response->expects(self::once())->method('setBody')->with('{"error":"Select a valid completed run."}');
        $this->controller($history, ['store_code' => 'main'])->execute()->renderResult($response);
    }

    private function controller(History $history, array $query): Download
    {
        $request = $this->createStub(Http::class);
        $request->method('getQueryValue')->willReturnCallback(
            static fn(string $field, mixed $default = null): mixed => $query[$field] ?? $default
        );
        $results = $this->createStub(ResultFactory::class);
        $results->method('create')->willReturn(new Raw());
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($results);
        return new Download($context, $history, new NullLogger());
    }
}
