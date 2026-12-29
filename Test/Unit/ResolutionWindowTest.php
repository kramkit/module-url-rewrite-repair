<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use KramKit\UrlRewriteRepair\Model\Monitoring\Snapshot;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResolutionWindowTest extends TestCase
{
    #[DataProvider('checkpoints')]
    public function testOnlyConsecutiveFullyResolvedRangesUseNarrowerReads(
        bool $mixed,
        array $override,
        bool $background,
        int $nextLimit
    ): void {
        $previous = [];
        for ($i = 1; $i <= 501; ++$i) {
            $previous[] = ['product_id' => 2 * $i, 'fingerprint' => (string) $i, 'state' => 'ongoing'];
        }
        $limits = $resolved = [];
        $snapshot = $this->snapshot([$previous, $mixed ? [$previous[0]] : [], []], 1, $limits, $resolved);
        $run = ['run_id' => 2, 'store_id' => 1, 'cursor_id' => 0, 'resolved_count' => 0];
        $changes = $snapshot->resolve($run, 1, true);
        self::assertSame(range($mixed ? 4 : 2, $mixed ? 202 : 200, 2), $resolved);
        self::assertSame($mixed ? 202 : 200, $changes['cursor_id']);
        self::assertSame('resolving', $changes['status']);
        $snapshot->resolve($override + $changes + $run, 1, $background);
        self::assertSame([501, $nextLimit], $limits);
    }

    public function testOngoingIssuesRestoreTheWideReadWithoutLosingTheLookahead(): void
    {
        $issues = [];
        for ($id = 1; $id <= 302; ++$id) {
            $issues[] = ['product_id' => $id, 'fingerprint' => (string) $id, 'state' => 'ongoing'];
        }
        $limits = $resolved = [];
        $snapshot = $this->snapshot([
            $issues,
            [],
            array_slice($issues, 100, 101),
            array_slice($issues, 100, 100),
            array_slice($issues, 200),
            array_slice($issues, 201, 101)
        ], 2, $limits, $resolved);
        $run = ['run_id' => 2, 'store_id' => 1, 'cursor_id' => 0, 'resolved_count' => 0];
        foreach ([100, 200, 0] as $cursor) {
            $run = $snapshot->resolve($run, 1, true) + $run;
            self::assertSame($cursor, $run['cursor_id']);
        }
        self::assertSame('complete', $run['status']);
        self::assertSame(101, $run['resolved_count']);
        self::assertSame([501, 101, 501], $limits);
        self::assertSame([...range(1, 100), 201], $resolved);
    }

    public static function checkpoints(): array
    {
        return [
            'fully resolved' => [false, [], true, 101],
            'mixed' => [true, [], true, 501],
            'different run' => [false, ['run_id' => 3], true, 501],
            'different store' => [false, ['store_id' => 2], true, 501],
            'checkpoint moved' => [false, ['cursor_id' => 220], true, 501],
            'manual limit' => [true, [], false, 101]
        ];
    }

    public function testNoMatchesUseOnlyOneBoundedReadPerBackgroundCheckpoint(): void
    {
        $old = [];
        foreach (range(1, 101) as $id) {
            $old[] = ['product_id' => $id, 'fingerprint' => (string) $id, 'state' => 'new'];
        }
        $limits = $resolved = [];
        $snapshot = $this->snapshot([$old, [$old[100]]], 2, $limits, $resolved);
        $run = ['run_id' => 2, 'store_id' => 1, 'cursor_id' => 0, 'ongoing_count' => '0', 'resolved_count' => 0];
        $run = $snapshot->resolve($run, 1, true) + $run;
        self::assertSame(100, $run['cursor_id']);
        self::assertSame('resolving', $run['status']);
        self::assertSame(range(1, 100), $resolved);
        $run = $snapshot->resolve($run, 1, true) + $run;
        self::assertSame('complete', $run['status']);
        self::assertSame(101, $run['resolved_count']);
        self::assertSame([101, 101], $limits);
        self::assertSame(range(1, 101), $resolved);
    }

    public function testManualComparisonStillReadsBothSnapshots(): void
    {
        $issue = ['product_id' => 1, 'fingerprint' => 'a', 'state' => 'ongoing'];
        $limits = $resolved = [];
        $snapshot = $this->snapshot([[$issue], [$issue]], 0, $limits, $resolved);
        $run = ['run_id' => 2, 'store_id' => 1, 'cursor_id' => 0, 'ongoing_count' => 0, 'resolved_count' => 0];
        $result = $snapshot->resolve($run, 1);
        self::assertSame([101], $limits);
        self::assertSame(0, $result['resolved_count']);
    }

    private function snapshot(array $reads, int $writes, array &$limits, array &$resolved): Snapshot
    {
        $query = $this->createStub(Select::class);
        foreach (['from', 'where', 'order'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $query->method('limit')->willReturnCallback(
            static function (int $limit) use (&$limits, $query): Select {
                $limits[] = $limit;
                return $query;
            }
        );
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($query);
        $db->expects(self::exactly(count($reads)))->method('fetchAll')->willReturn(...$reads);
        $db->expects(self::exactly($writes))->method('insertMultiple')->willReturnCallback(
            static function (string $table, array $rows) use (&$resolved): int {
                self::assertSame('issues', $table);
                self::assertSame(['resolved'], array_unique(array_column($rows, 'state')));
                $resolved = array_merge($resolved, array_column($rows, 'product_id'));
                return count($rows);
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('issues');
        return new Snapshot($resource);
    }
}
