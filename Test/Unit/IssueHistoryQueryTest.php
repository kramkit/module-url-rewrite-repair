<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Query;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IssueHistoryQueryTest extends TestCase
{
    public function testSearchPreservesExactUnicodeAndLiteralWildcards(): void
    {
        self::assertSame(
            ['sku' => ' ÉTÉ-青 ', 'product_id' => 42, 'path' => 'Café_青/%25+bag.HTML/ '],
            Query::search(' ÉTÉ-青 ', '00042', 'Café_青/%25+bag.HTML/ ')
        );
        self::assertSame([], Query::search('', '', ''));
        self::assertSame(['sku' => '0', 'path' => '0'], Query::search('0', '', '0'));
    }

    #[DataProvider('invalidSearches')]
    public function testInvalidSearchCanNeverBecomeAnUnfilteredReport(mixed $sku, mixed $id, mixed $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        Query::search($sku, $id, $path);
    }

    public static function invalidSearches(): array
    {
        return [
            'SKU list' => [['one', 'two'], '', ''],
            'SKU overflow' => [str_repeat('青', 65), '', ''],
            'invalid UTF-8' => ["\xFF", '', ''],
            'product list' => ['', ['42'], ''],
            'fractional ID' => ['', '42.0', ''],
            'non-positive ID' => ['', '0', ''],
            'out-of-range ID' => ['', '4294967296', ''],
            'path list' => ['', '', ['item.html']],
            'path overflow' => ['', '', str_repeat('é', 256)],
            'path control character' => ['', '', "bag\nitem.html"],
        ];
    }

    public function testViewCanUseLatestByDefaultButDownloadMustPinARun(): void
    {
        self::assertSame(0, Query::run('0'));
        self::assertSame(7, Query::run('007', true));
        self::assertSame(History::MAX_PAGE, Query::page((string) History::MAX_PAGE));
        $this->expectException(InvalidArgumentException::class);
        Query::run('0', true);
    }

    public function testPageBoundIsEnforcedBeforeQueryingHistory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Query::page((string) (History::MAX_PAGE + 1));
    }
}
