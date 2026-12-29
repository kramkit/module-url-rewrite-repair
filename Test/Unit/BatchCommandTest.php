<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use KramKit\UrlRewriteRepair\Console\BatchCommand;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\ReviewContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class BatchCommandTest extends TestCase
{
    public function testNonInteractiveReviewCannotCreateOrApplyABatch(): void
    {
        $batch = $this->createMock(Batch::class);
        $batch->expects(self::never())->method('preview');
        $batch->expects(self::never())->method('apply');
        $context = $this->createMock(ReviewContext::class);
        $context->expects(self::never())->method('snapshot');
        $command = new CommandTester(new BatchCommand($batch, $context));

        self::assertSame(Command::INVALID, $command->execute([
            'action' => 'review', '--store' => 'default', '--type' => 'product', '--ids' => '1-20'
        ], ['interactive' => false]));
        self::assertSame('blocked', json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR)['status']);
    }

    public function testShowAndPreviewKeepTheirOriginalExitCodes(): void
    {
        $plan = ['state' => 'preview', 'items' => [['status' => 'ready'], ['status' => 'blocked']]];
        $batch = $this->createMock(Batch::class);
        $batch->expects(self::once())->method('preview')->willReturn($plan);
        $batch->expects(self::once())->method('get')->with('default', 7)->willReturn($plan);
        $batch->expects(self::never())->method('apply');
        $context = $this->createMock(ReviewContext::class);
        $context->expects(self::never())->method('snapshot');
        $command = new CommandTester(new BatchCommand($batch, $context));

        self::assertSame(3, $command->execute([
            'action' => 'preview', '--store' => 'default', '--type' => 'product', '--ids' => '1,2'
        ]));
        $preview = json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['ready' => 1, 'blocked' => 1], $preview['counts']);
        self::assertSame(Command::SUCCESS, $command->execute([
            'action' => 'show', '--store' => 'default', '--batch' => '7'
        ]));
        self::assertSame($preview, json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR));
    }
}
