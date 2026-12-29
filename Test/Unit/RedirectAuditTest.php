<?php

declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\RedirectAudit;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RedirectAuditTest extends TestCase
{
    public function testFollowsRedirectsBeyondThePageAndReturnsTheLastScannedId(): void
    {
        $audit = $this->audit([
            [$this->page(7, 10, 2), [
                $this->row(11, 'old-a.html', '/café.html?token=secret#ignored'),
                $this->row(15, 'old-b.html', 'café.html'),
                $this->row(90, 'café.html', 'current.html'),
            ]],
            [$this->lookup(7, ['café.html']), [$this->row(90, 'café.html', 'current.html')]],
            [$this->lookup(7, ['current.html']), [$this->row(91, 'current.html', 'catalog/product/view/id/2', 0)]],
        ]);

        $result = $audit->scan(7, 10, 2);
        self::assertSame(2, $result['checked']);
        self::assertSame(15, $result['next_after']);
        self::assertSame([11, 15], array_column($result['findings'], 'id'));
        self::assertSame(['redirect_chain', 'redirect_chain'], array_column($result['findings'], 'code'));
        self::assertSame(['old-a.html', 'café.html', 'current.html'], $result['findings'][0]['trace']);
    }

    public function testRecognizesStoredCyclesAndSelfTargetsSeparately(): void
    {
        $audit = $this->audit([
            [$this->page(3, 0, 5), [
                $this->row(1, 'first', 'second'),
                $this->row(2, 'second', 'first'),
                $this->row(3, 'self', 'self?private=sensitive'),
                $this->row(5, '', '/'),
            ]],
        ]);

        $result = $audit->scan(3, 0, 5);
        self::assertNull($result['next_after']);
        self::assertSame([
            'redirect_cycle', 'redirect_cycle', 'redirect_self_target', 'redirect_self_target',
        ], array_column($result['findings'], 'code'));
        self::assertSame([
            ['first', 'second', 'first'], ['second', 'first', 'second'], ['self', 'self'], ['/', '/'],
        ], array_column($result['findings'], 'trace'));
    }

    public function testKeepsAbsoluteUrlsAndAmbiguousPathsOutOfLocalLookupsAndRedactsSensitiveParts(): void
    {
        $audit = $this->audit([
            [$this->page(2, 0, 10), [
                $this->row(1, 'old-router', 'custom/route?private=sensitive'),
                $this->row(2, 'outbound', 'https://secret-user:secret-password@example.invalid/destination?t=secret'),
                $this->row(3, 'network', '//secret-user:secret-password@example.invalid/destination'),
                $this->row(4, 'ambiguous', '../secret'),
                $this->row(5, 'current', 'current-page'),
                $this->row(6, 'old-case', 'LOWER'),
                $this->row(7, 'old?private=sensitive', 'destination'),
                $this->row(8, 'encoded', 'x%2fsecret'),
            ]],
            [$this->lookup(2, ['custom/route', 'current-page', 'LOWER']), [
                $this->row(20, 'current-page', 'cms/page/view/page_id/2', 0),
                $this->row(21, 'lower', 'another', 0),
            ]],
        ]);

        $result = $audit->scan(2, 0, 10);
        self::assertSame(8, $result['checked']);
        self::assertSame([1, 2, 3, 4, 6, 7, 8], array_column($result['findings'], 'id'));
        self::assertSame([
            'redirect_target_unmatched',
            'redirect_external_target',
            'redirect_external_target',
            'redirect_target_unresolved',
            'redirect_target_unmatched',
            'redirect_source_unresolved',
            'redirect_target_unresolved',
        ], array_column($result['findings'], 'code'));
        self::assertSame([
            ['old-router', 'custom/route'],
            ['outbound', '[absolute destination]'],
            ['network', '[absolute destination]'],
            ['ambiguous', '[unresolved destination]'],
            ['old-case', 'LOWER'],
            ['[unresolved request path]'],
            ['encoded', '[unresolved destination]'],
        ], array_column($result['findings'], 'trace'));
        $encodedResult = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret', $encodedResult);
        self::assertStringNotContainsString('sensitive', $encodedResult);
    }

    public function testStopsAtTheTraversalLimit(): void
    {
        $queries = [[$this->page(1, 0, 2), [$this->row(100, 'page-0', 'page-1')]]];
        for ($index = 1; $index <= 20; ++$index) {
            $queries[] = [
                $this->lookup(1, ['page-' . $index]),
                [$this->row(100 + $index, 'page-' . $index, 'page-' . ($index + 1))],
            ];
        }

        $result = $this->audit($queries)->scan(1, 0, 2);
        self::assertSame('redirect_depth_limit', $result['findings'][0]['code']);
        self::assertCount(21, $result['findings'][0]['trace']);
    }

    public function testReturnsAnEmptyPage(): void
    {
        $audit = $this->audit([[$this->page(1, 80, 1), []]]);
        self::assertSame(['checked' => 0, 'next_after' => null, 'findings' => []], $audit->scan(1, 80, 1));
    }

    #[DataProvider('invalidScanArguments')]
    public function testRejectsInvalidArgumentsBeforeQuerying(int $storeId, int $after, int $limit): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $this->expectException(InvalidArgumentException::class);
        (new RedirectAudit($resource))->scan($storeId, $after, $limit);
    }

    public static function invalidScanArguments(): array
    {
        return [[0, 0, 1], [1, -1, 1], [1, 0, 0], [1, 0, RedirectAudit::MAX_PAGE_SIZE + 1]];
    }

    private function audit(array $queries): RedirectAudit
    {
        $connection = $this->createMock(AdapterInterface::class);
        $selects = array_column($queries, 0);
        $connection->expects(self::exactly(count($selects)))->method('select')->willReturn(...$selects);

        $queryIndex = 0;
        $connection->expects(self::exactly(count($queries)))->method('fetchAll')->willReturnCallback(
            static function (Select $select) use ($queries, &$queryIndex): array {
                [$expectedSelect, $rows] = $queries[$queryIndex++];
                self::assertSame($expectedSelect, $select);
                return $rows;
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::once())->method('getConnection')->willReturn($connection);
        $resource->expects(self::once())->method('getTableName')->with('url_rewrite')->willReturn('prefix_url_rewrite');

        return new RedirectAudit($resource);
    }

    private function page(int $storeId, int $after, int $limit): Select
    {
        $select = $this->select(['store_id = ?' => $storeId, 'url_rewrite_id > ?' => $after, 'redirect_type > ?' => 0]);
        $select->expects(self::once())->method('order')->with('url_rewrite_id ASC')->willReturnSelf();
        $select->expects(self::once())->method('limit')->with($limit + 1)->willReturnSelf();
        return $select;
    }

    private function lookup(int $storeId, array $paths): Select
    {
        $select = $this->select(['store_id = ?' => $storeId, 'request_path IN (?)' => $paths]);
        $select->expects(self::never())->method('order');
        $select->expects(self::never())->method('limit');
        return $select;
    }

    private function select(array $conditions): Select
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with('prefix_url_rewrite')->willReturnSelf();
        $select->expects(self::exactly(count($conditions)))->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use ($conditions, $select): Select {
                self::assertArrayHasKey($condition, $conditions);
                self::assertSame($conditions[$condition], $value);
                return $select;
            }
        );
        $select->expects(self::never())->method('forUpdate');
        return $select;
    }

    private function row(int $id, string $source, string $target, int $type = 301): array
    {
        return [
            'url_rewrite_id' => (string) $id,
            'request_path' => $source,
            'target_path' => $target,
            'redirect_type' => (string) $type,
        ];
    }
}
