<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\BatchSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BatchSelectionTest extends TestCase
{
    public function testNormalizesRangesAndPreservesExclusions(): void
    {
        $selection = new BatchSelection();
        self::assertSame(
            [1 => true, 3 => false, 4 => false, 5 => true, 10 => true],
            $selection->parse('10, 3 - 5,4, 1, 1', '4,3-4')
        );
        self::assertCount(100, $selection->parse('2-101,99-101', ''));
        self::assertSame([4294967295 => true], $selection->parse('4294967295', ''));
    }

    #[DataProvider('invalidSelections')]
    public function testRejectsMalformedOrUnboundedSelections(string $ids, string $exclude): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new BatchSelection())->parse($ids, $exclude);
    }

    public static function invalidSelections(): array
    {
        return [
            ['', ''], ['0', ''], ['-4', ''], ['01', ''], ['2,', ''], ['1.2', ''], ['2e5', ''],
            ['1-101', ''], ['1-100,200', ''], ['4294967296', ''], ['1-4294967295', ''], ['5-2', ''],
            ['1-5', '6'], ['1-5', '1,0'], [str_repeat('1,', 2048) . '2', '']
        ];
    }
}
