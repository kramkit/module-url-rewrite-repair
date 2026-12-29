<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Console\VerifyCommand;
use KramKit\UrlRewriteRepair\Model\Storefront\CheckHistory;
use KramKit\UrlRewriteRepair\Model\Storefront\MigrationList;
use KramKit\UrlRewriteRepair\Model\Storefront\Verification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class MigrationListTest extends TestCase
{
    public function testReadsOrderedPathsAndOptionalFields(): void
    {
        $stream = fopen('php://memory', 'r+');
        try {
            fwrite($stream, "id,source,via1,via2\r\n17,ancien/café,step-one,step-two\r\n42,,,\r\n23,old,,\r\n");
            rewind($stream);
            self::assertSame([
                'ids' => '17,42,23', 'source' => ['17=ancien/café', '23=old'],
                'via' => ['17=step-one', '17=step-two']
            ], (new MigrationList())->read($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testAcceptsQuotedFieldsAndMaximumRows(): void
    {
        $rows = array_map(static fn(int $id): string => '"' . $id . '","old-' . $id . '",,', range(1, 20));
        $result = (new MigrationList())->parse("id,source,via1,via2\n" . implode("\n", $rows));
        self::assertCount(20, $result['source']);
        self::assertSame(implode(',', range(1, 20)), $result['ids']);
    }

    #[DataProvider('invalidLists')]
    public function testRejectsInvalidInputWithoutDisclosingPaths(string $raw): void
    {
        try {
            (new MigrationList())->parse($raw);
            self::fail('Invalid migration list accepted.');
        } catch (InvalidArgumentException $error) {
            self::assertStringNotContainsString('secret', $error->getMessage());
            self::assertStringNotContainsString('example.net', $error->getMessage());
        }
    }

    public static function invalidLists(): array
    {
        $header = "id,source,via1,via2\n";
        return [
            [''], ["\xEF\xBB\xBF" . $header . '1,,,'], [$header], [$header . "1,,,\n\n"],
            [$header . '1,,,\n2,,,'], [$header . "1,,,\n1,,,"], [$header . '0,,,'],
            [$header . '4294967296,,,'], [$header . '01,,,'], [$header . '1,old,,step'],
            [$header . '1,,step,'], [$header . '1,old,old,'], [$header . '1,old,step,step'],
            [$header . '1,https://example.net/secret,,'], [$header . '1,/secret/file,,'],
            [$header . '1,../secret,,'], [$header . '1,old?secret,,'], [$header . '1,old#secret,,'],
            [$header . '1,old%2fsecret,,'], [$header . '1,old//secret,,'], [$header . '1,old\\secret,,'],
            [$header . '1,"secret,,'], [$header . '1,"secret"x,,'], [$header . '1,old,,,'],
            [$header . "1,\xFF,,"], [$header . '1,' . str_repeat('a', 256) . ',,'],
            [$header . str_repeat('a', MigrationList::MAX_BYTES)],
            [$header . implode("\n", array_map(static fn(int $id): string => $id . ',,,', range(1, 21)))]
        ];
    }

    #[DataProvider('mixedOptions')]
    public function testRejectsMixedOptionsBeforeReadingInput(array $extra): void
    {
        $verification = $this->createMock(Verification::class);
        $verification->expects(self::never())->method('run');
        $list = $this->createMock(MigrationList::class);
        $list->expects(self::never())->method('read');
        $tester = new CommandTester(new VerifyCommand($verification, $list, $this->createStub(CheckHistory::class)));
        self::assertSame(VerifyCommand::INVALID, $tester->execute([
            '--batch' => '1', '--migration-list' => true, ...$extra
        ]));
        self::assertStringContainsString('blocked', $tester->getDisplay());
    }

    public static function mixedOptions(): array
    {
        return [[['--ids' => '1']], [['--source' => ['1=old']]], [['--via' => ['1=step']]], [['--compare' => true]]];
    }

    public function testCommandPassesParsedSelectionToVerification(): void
    {
        $selection = ['ids' => '17', 'source' => ['17=old'], 'via' => ['17=step']];
        $list = $this->createMock(MigrationList::class);
        $list->expects(self::once())->method('read')->willReturn($selection);
        $verification = $this->createMock(Verification::class);
        $verification->expects(self::once())->method('run')->willReturnCallback(
            static function ($store, $batch, $base, $options, $previous) use ($selection): array {
                self::assertSame('default', $store);
                self::assertSame(1, $batch);
                self::assertSame('https://shop.example.org/', $base);
                self::assertSame($selection, array_intersect_key($options, $selection));
                self::assertNull($previous);
                return ['counts' => ['verified' => 1], 'results' => [['id' => 17]]];
            }
        );
        $tester = new CommandTester(new VerifyCommand($verification, $list, $this->createStub(CheckHistory::class)));
        self::assertSame(VerifyCommand::SUCCESS, $tester->execute([
            '--store' => 'default', '--batch' => '1', '--base-url' => 'https://shop.example.org/',
            '--migration-list' => true
        ]));
    }
}
