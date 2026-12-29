<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use KramKit\UrlRewriteRepair\Console\VerifyCommand;
use KramKit\UrlRewriteRepair\Model\Storefront\CheckHistory;
use KramKit\UrlRewriteRepair\Model\Storefront\MigrationList;
use KramKit\UrlRewriteRepair\Model\Storefront\Verification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class CheckHistoryTest extends TestCase
{
    #[DataProvider('requests')]
    public function testExplicitSaveOnlyAndPreserveVerificationExitCode(
        bool $save,
        bool $local,
        bool $verified,
        int $status
    ): void {
        $result = $verified ? 'verified' : 'wrong_entity';
        $report = ['results' => [['id' => 42, 'status' => $result]], 'counts' => [$result => 1]];
        $verification = $this->createMock(Verification::class);
        $verification->expects(self::once())->method('run')->willReturn($report);
        $history = $this->createMock(CheckHistory::class);
        $history->expects($save ? self::once() : self::never())->method('save')->with($report, $local)->willReturn(37);
        $tester = new CommandTester(new VerifyCommand($verification, new MigrationList(), $history));
        $input = ['--batch' => '7', '--store' => 'default', '--base-url' => 'https://example.org/'];
        if ($local) {
            $input['--local'] = true;
        }
        if ($save) {
            $input['--save'] = true;
            $report['check_id'] = 37;
        }
        self::assertSame($status, $tester->execute($input));
        self::assertSame($report, json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR));
    }

    public static function requests(): array
    {
        return [
            'default' => [false, false, true, 0],
            'save success' => [true, false, true, 0],
            'save mismatch' => [true, true, false, 3],
            'unsaved mismatch' => [false, false, false, 3]
        ];
    }

    public function testBlockedVerificationCannotCreateAnObservation(): void
    {
        $verification = $this->createMock(Verification::class);
        $verification->expects(self::once())->method('run')->willThrowException(new \DomainException('Blocked.'));
        $history = $this->createMock(CheckHistory::class);
        $history->expects(self::never())->method('save');
        $tester = new CommandTester(new VerifyCommand($verification, new MigrationList(), $history));
        self::assertSame(2, $tester->execute(['--batch' => '7', '--save' => true]));
        self::assertSame('blocked', json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR)['status']);
    }
}
