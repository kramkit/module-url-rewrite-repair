<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Console\SeriesCommand;
use KramKit\UrlRewriteRepair\Model\BatchSelection;
use KramKit\UrlRewriteRepair\Model\BatchSeries;
use KramKit\UrlRewriteRepair\Model\SeriesPaths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class BatchSeriesTest extends TestCase
{
    public function testPreviewSplitsOneThousandIdsAndPreservesExclusions(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $result = $series->preview('default', 'product', '1-1000,100', '2,100-101,1000', true, 'cli');

        self::assertSame(range(1, 10), $result['batch_ids']);
        self::assertSame(['ready' => 996, 'excluded' => 4], $result['counts']);
        self::assertCount(100, $result['batches'][0]['items']);
        self::assertSame(100, $result['batches'][0]['items'][99]['id']);
        self::assertSame(101, $result['batches'][1]['items'][0]['id']);
        self::assertSame('excluded', $result['batches'][1]['items'][0]['status']);
        self::assertTrue($result['batches'][9]['allow_suffixless']);
        self::assertSame($result['confirm'], $series->show('default', implode(',', $result['batch_ids']))['confirm']);
    }

    public function testSelectionLimitsAndExplicitLargeIdList(): void
    {
        $selection = new BatchSelection();
        $ids = range(4000000001, 4000001000);
        self::assertSame($ids, array_keys($selection->parseSeries(implode(',', $ids), '')));

        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, $selection, $this->createStub(SeriesPaths::class));
        $this->expectException(InvalidArgumentException::class);
        try {
            $series->preview('default', 'product', '1-1000,1002', '', false, 'cli');
        } finally {
            self::assertSame([], $batch->records);
        }
    }

    public function testPreflightRejectsTamperingAndNeverMutatesOnBadBatchLists(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $preview = $series->preview('default', 'product', '1-201', '', false, 'cli');
        $confirm = $preview['confirm']['apply'];
        foreach (['2,1,3', '1,3', '1,2,3,1', '1,2,0', '1,2,4', implode(',', range(1, 11))] as $ids) {
            try {
                $series->change('default', $ids, $confirm, 'cli', false);
                self::fail('An altered batch list was accepted.');
            } catch (InvalidArgumentException|DomainException) {
                self::assertSame(['preview', 'preview', 'preview'], array_column($batch->records, 'state'));
            }
        }

        $batch->records[3]['items'][0]['target_path'] = 'changed/target';
        $this->expectExceptionMessage('The series or its confirmation changed.');
        $series->change('default', '1,2,3', $confirm, 'cli', false);
    }

    public function testScopeAndExpiryAreCheckedBeforeAnyMutation(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $preview = $series->preview('default', 'product', '1-101', '', false, 'cli');
        $confirm = $preview['confirm']['apply'];
        foreach (['store' => 'other', 'root_category_id' => 99, 'expires_at' => '2000-01-01 00:00:00'] as $field => $value) {
            $original = $batch->records[2][$field];
            $batch->records[2][$field] = $value;
            try {
                $series->change('default', '1,2', $confirm, 'cli', false);
                self::fail('A batch with a changed scope or expired approval passed preflight.');
            } catch (DomainException) {
                self::assertSame(['preview', 'preview'], array_column($batch->records, 'state'));
            } finally {
                $batch->records[2][$field] = $original;
            }
        }
    }

    public function testApplyPreflightsAllBatchesAndUndoReversesOrder(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $preview = $series->preview('default', 'product', '1-201', '101-200', false, 'cli');
        $confirm = $preview['confirm']['apply'];
        $batch->events = [];
        $applied = $series->change('default', '1,2,3', $confirm, 'cli', false);

        self::assertSame(['get:1', 'get:2', 'get:3', 'apply:1', 'apply:3'], $batch->events);
        self::assertSame([1, 3], $applied['committed_batch_ids']);
        self::assertSame([2], $applied['skipped_batch_ids']);
        self::assertSame(['inserted' => 101, 'excluded' => 100], $applied['counts']);
        self::assertNull($applied['confirm']['apply']);
        try {
            $series->change('default', '1,2,3', $confirm, 'cli', true);
            self::fail('An apply digest was accepted for undo.');
        } catch (DomainException) {
            self::assertSame(['applied', 'preview', 'applied'], array_column($batch->records, 'state'));
        }

        $batch->events = [];
        $reverted = $series->change('default', '1,2,3', $applied['confirm']['undo'], 'cli', true);
        self::assertSame(['get:1', 'get:2', 'get:3', 'undo:3', 'undo:1'], $batch->events);
        self::assertSame([3, 1], $reverted['committed_batch_ids']);
        self::assertSame([2], $reverted['skipped_batch_ids']);
        self::assertSame(['reverted' => 101, 'excluded' => 100], $reverted['counts']);

        $this->expectException(DomainException::class);
        $series->change('default', '1,2,3', $confirm, 'cli', false);
    }

    public function testAllExcludedSeriesHasNoAvailableApproval(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $preview = $series->preview('default', 'product', '1-101', '1-101', false, 'cli');
        self::assertSame(['apply' => null, 'undo' => null], $preview['confirm']);
        self::assertSame(['excluded' => 101], $preview['counts']);
    }

    public function testConflictingReadyPathsAcrossBatchesPreventApproval(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $preview = $series->preview('default', 'product', '1-101', '', false, 'cli');
        $batch->records[2]['items'][0]['request_path'] = $batch->records[1]['items'][0]['request_path'];

        $review = $series->show('default', '1,2');
        self::assertNull($review['confirm']['apply']);
        self::assertStringContainsString('conflicting changes', $review['approval_blockers']['apply']);
        $this->expectExceptionMessage('conflicting changes');
        $series->change('default', '1,2', $preview['confirm']['apply'], 'cli', false);
    }

    public function testDatabaseConflictOrUnavailableComparisonPreventsAnyWrite(): void
    {
        foreach ([true, false] as $available) {
            $batch = new SeriesBatchDouble();
            $paths = $this->createStub(SeriesPaths::class);
            if ($available) {
                $paths->method('conflict')->willReturn([1, 2]);
            } else {
                $paths->method('conflict')->willThrowException(new DomainException());
            }
            $series = new BatchSeries($batch, new BatchSelection(), $paths);
            $preview = $series->preview('default', 'product', '1-101', '', false, 'cli');
            self::assertNull($preview['confirm']['apply']);
            try {
                $series->change('default', '1,2', str_repeat('a', 64), 'cli', false);
                self::fail('The unavailable series was approved.');
            } catch (DomainException $error) {
                self::assertSame($preview['approval_blockers']['apply'], $error->getMessage());
                self::assertSame(['preview', 'preview'], array_column($batch->records, 'state'));
            }
        }
    }

    public function testFailureReportsUncertainCommitAndRequiresFreshReviewToResume(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $preview = $series->preview('default', 'product', '1-201', '', false, 'cli');
        $batch->failAfterCommit = 2;
        $result = $series->change('default', '1,2,3', $preview['confirm']['apply'], 'cli', false);

        self::assertSame('interrupted', $result['status']);
        self::assertSame([1], $result['committed_batch_ids']);
        self::assertSame([2], $result['uncertain_batch_ids']);
        self::assertSame([3], $result['remaining_batch_ids']);
        self::assertSame(['apply' => null, 'undo' => null], $result['confirm']);
        self::assertStringContainsString('kramkit:rewrite:batch show', $result['recovery']);
        self::assertStringNotContainsString('private failure details', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('applied', $batch->get('default', 2)['state']);
        self::assertSame('preview', $batch->get('default', 3)['state']);

        $batch->failAfterCommit = null;
        $finish = $series->show('default', '3');
        self::assertSame([3], $series->change('default', '3', $finish['confirm']['apply'], 'cli', false)['committed_batch_ids']);
        $undo = $series->show('default', '1,2,3');
        self::assertSame([3, 2, 1], $series->change('default', '1,2,3', $undo['confirm']['undo'], 'cli', true)['committed_batch_ids']);
    }

    public function testCommandProducesJsonAndStopsAfterACommittedWarning(): void
    {
        $batch = new SeriesBatchDouble();
        $series = new BatchSeries($batch, new BatchSelection(), $this->createStub(SeriesPaths::class));
        $command = new CommandTester(new SeriesCommand($series));
        self::assertSame(0, $command->execute(['action' => 'preview', '--store' => 'default', '--type' => 'product', '--ids' => '1-101']));
        $preview = json_decode($command->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $apply = ['action' => 'apply', '--store' => 'default', '--batches' => '1,2'];
        self::assertSame(2, $command->execute($apply));

        $batch->warnAfterCommit = 1;
        self::assertSame(1, $command->execute($apply + ['--confirm' => $preview['confirm']['apply']]));
        $report = json_decode($command->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([1], $report['committed_batch_ids']);
        self::assertSame([2], $report['remaining_batch_ids']);
        self::assertSame([], $report['uncertain_batch_ids']);
        self::assertSame('preview', $batch->get('default', 2)['state']);
        self::assertStringNotContainsString('private warning details', $command->getDisplay());
    }
}
