<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\UrlRewriteRepair\Block\Adminhtml\Issues;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IssueHistoryViewTest extends TestCase
{
    #[DataProvider('reports')]
    public function testFilterAndActionsFollowTheDisplayedReport(
        int $current,
        bool $manage,
        bool $preview,
        bool $suppressed,
        int $forms,
        int $links
    ): void {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(static fn(string $resource): bool => match ($resource) {
            'KramKit_UrlRewriteRepair::issues' => true,
            'KramKit_UrlRewriteRepair::issues_manage' => $manage,
            'KramKit_UrlRewriteRepair::bulk_preview' => $preview,
            default => false
        });
        $block = new class ($auth) extends Issues {
            public function __construct(AuthorizationInterface $authorization)
            {
                $this->_authorization = $authorization;
            }

            public function getUrl($route = '', $params = []): string
            {
                return '/' . $route . '?' . http_build_query($params['_query'] ?? []);
            }

            public function getFormKey(): string
            {
                return 'test-form';
            }
        };
        $block->setData([
            'stores' => ['default' => 'Main'], 'store_code' => 'default', 'page_number' => 1,
            'filter' => 'ongoing',
            'search' => ['sku' => '"<bad>&', 'product_id' => 17, 'path' => 'café/%25_"><img>.html'],
            'report' => [
                'selected_id' => 7, 'current_id' => $current, 'enabled' => true, 'paused' => false, 'queued' => true,
                'runs' => [], 'has_more' => true, 'items' => [[
                    'issue_id' => 51, 'product_id' => 17, 'state' => 'ongoing', 'path' => 'item.html',
                    'code' => 'missing', 'message' => 'Missing route.', 'token' => 'revision',
                    'first_seen' => '2026-01-01', 'last_seen' => '2026-01-02',
                    'suppressed_until' => $suppressed ? '2026-01-03' : null, 'current_sku' => $current === 7 ? '"<img>&' : null
                ]]
            ]
        ]);
        $escaper = $this->createStub(Escaper::class);
        foreach (['escapeHtml', 'escapeHtmlAttr', 'escapeUrl'] as $method) {
            $escaper->method($method)->willReturnCallback(
                static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8')
            );
        }
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/issues.phtml';
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $document = new DOMDocument();
        $document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $searchForm = '//form[.//select[@name="filter"]]';
        self::assertSame('7', $xpath->evaluate('string(' . $searchForm . '//input[@name="run_id"]/@value)'));
        self::assertSame('"<bad>&', $xpath->evaluate('string(' . $searchForm . '//input[@name="sku"]/@value)'));
        self::assertSame('17', $xpath->evaluate('string(' . $searchForm . '//input[@name="product_id"]/@value)'));
        self::assertSame('café/%25_"><img>.html', $xpath->evaluate('string(' . $searchForm . '//input[@name="path"]/@value)'));
        self::assertSame(0, $xpath->query('//img | //bad')->length);
        self::assertStringContainsString(
            $current === 7 ? 'Current SKU "<img>&' : 'Product no longer in the catalog',
            $xpath->evaluate('string(//tbody/tr/th)')
        );
        self::assertSame(0, $xpath->query('//form[.//select[@name="store_code"]]//input[@name="run_id"]')->length);
        $download = $xpath->evaluate('string(//a[contains(@href, "/issues/download")]/@href)');
        parse_str(parse_url($download, PHP_URL_QUERY), $downloadQuery);
        parse_str(parse_url($xpath->evaluate('string(//nav/a/@href)'), PHP_URL_QUERY), $nextQuery);
        self::assertSame([
            'store_code' => 'default', 'filter' => 'ongoing', 'run_id' => '7',
            'sku' => '"<bad>&', 'product_id' => '17', 'path' => 'café/%25_"><img>.html',
        ], $downloadQuery);
        self::assertEquals($downloadQuery + ['page' => '2'], $nextQuery);
        self::assertSame(0, $xpath->query('//form[.//select[@name="store_code"]]//input[@name="sku"]')->length);
        self::assertSame($forms, $xpath->query('//form[@method="post"]//input[@name="token"]')->length);
        self::assertSame($forms, $xpath->query('//form[@method="post"]//input[@name="path"]')->length);
        self::assertSame($links, $xpath->query('//a[contains(@href, "/bulk/index")]')->length);
    }

    public static function reports(): array
    {
        return [
            'reader' => [7, false, false, false, 0, 0],
            'reviewer' => [7, false, true, false, 0, 1],
            'manager' => [7, true, false, false, 1, 0],
            'combined role' => [7, true, true, false, 1, 1],
            'suppressed item' => [7, true, true, true, 2, 0],
            'newer report published' => [8, true, true, false, 0, 0],
        ];
    }
}
