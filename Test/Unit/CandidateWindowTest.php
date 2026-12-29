<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\CandidateWindow;
use KramKit\AutomaticRelatedProducts\Model\CategoryRange;
use KramKit\AutomaticRelatedProducts\Model\PriceRange;
use PHPUnit\Framework\TestCase;

class CandidateWindowTest extends TestCase
{
    public function testPriceProbeAcceptsOnlyFullFilteredResultsInOrder(): void
    {
        $prices = $this->createMock(PriceRange::class);
        $bounds = ['max_indexed_price' => '5.5000000000'];
        $prices->expects(self::exactly(3))->method('prefix')->with(4, true, 8, $bounds)
            ->willReturn([1], [1, 3, 5], [1, 3, 5, 7]);
        $window = new CandidateWindow($this->createStub(CategoryRange::class), $prices);
        $calls = 0;
        $load = static function (array $ids, int $size) use (&$calls): array {
            ++$calls;
            return array_slice(array_intersect($ids, [3, 7]), 0, $size);
        };
        self::assertNull($window->firstPriced(4, 'oldest', 2, $load, $bounds));
        self::assertNull($window->firstPriced(4, 'oldest', 2, $load, $bounds));
        self::assertSame([3, 7], $window->firstPriced(4, 'oldest', 2, $load, $bounds));
        self::assertSame(2, $calls);
    }

    public function testTruncatedIdOrderedPricePrefixFallsBackToCategoryOrdering(): void
    {
        $bounds = ['max_indexed_price' => '9.9900000000'];
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::once())->method('read')->with(1, true, 24, $bounds, true)->willReturn(range(1, 24));
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::once())->method('read')->willReturn([8, 25, 30]);
        $load = static fn (array $ids): array => array_values(array_intersect($ids, [8, 25]));
        $window = new CandidateWindow($ranges, $prices);
        self::assertSame([8, 25], $window->collect(1, [4], 'oldest', [], 2, $load, null, $bounds));
    }

    public function testPartiallyFilledPricePrefixExpandsWithDistantPinsAndReplacesFirstResult(): void
    {
        $bounds = ['min_indexed_price' => '10'];
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::exactly(2))->method('read')->willReturnMap([
            [2, false, 60, $bounds, true, range(200, 141)],
            [2, false, 120, $bounds, true, range(200, 81)]
        ]);
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::never())->method('read');
        $window = new CandidateWindow($ranges, $prices);
        $load = static function (array $ids): array {
            self::assertSame(1, end($ids));
            return array_values(array_intersect([1, 199, 196, 190, 155, 132, 119, 100, 99, 87], $ids));
        };
        self::assertSame(
            [1, 199, 196, 190, 155, 132, 119, 100, 99, 87],
            $window->collect(2, [4], 'newest', [1], 10, $load, null, $bounds)
        );
    }

    public function testCompleteSmallPriceBandAvoidsAFullCatalogFallback(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::once())->method('read')->willReturn(range(1, 513));
        $bounds = ['min_indexed_price' => '40', 'max_indexed_price' => '42'];
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::once())->method('read')->with(3, false, 32, $bounds)->willReturn([8]);
        $window = new CandidateWindow($ranges, $prices);
        $load = static function (array $ids, int $size): array {
            self::assertSame([8, 23], $ids);
            self::assertSame(2, $size);
            return [8];
        };
        self::assertSame([8], $window->collect(3, [5], 'price_desc', [23], 2, $load, null, $bounds));
    }

    public function testSkipsIdRangesForPriceAndLargeCategorySets(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::never())->method('read');
        $window = new CandidateWindow($ranges, $this->createStub(PriceRange::class));
        $unreachable = static fn () => self::fail('Unexpected catalog load');
        self::assertNull($window->collect(1, [1, 2], 'price_desc', [], 12, $unreachable));
        self::assertNull($window->collect(1, [1, 2], 'price_asc', [], 12, $unreachable));
        self::assertNull($window->collect(1, range(1, 65), 'oldest', [], 12, $unreachable));
        self::assertSame([], $window->collect(1, [], 'newest', [], 12, $unreachable));
    }

    public function testPrioritiesAreCheckedOnceAndRemainingSlotsUseTheNextDistinctRange(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::exactly(2))->method('read')->willReturnCallback(
            static function (array $categories, bool $ascending, ?int $cursor, int $size): array {
                self::assertSame([4, 5], $categories);
                self::assertFalse($ascending);
                if ($cursor === null) {
                    self::assertSame(65, $size);
                    return range(100, 36);
                }
                self::assertSame(36, $cursor);
                return range(35, 1);
            }
        );
        $loads = 0;
        $actual = (new CandidateWindow($ranges, $this->createStub(PriceRange::class)))->collect(
            1,
            [4, 5],
            'newest',
            [2, 1, 100],
            4,
            static function (array $ids, int $remaining) use (&$loads): array {
                if (++$loads === 1) {
                    self::assertSame(4, $remaining);
                    self::assertSame([...range(100, 36), 2, 1], $ids);
                    // The loader rejected priority 1. The last ID of the first page is eligible.
                    return [2, 100, 36];
                }
                self::assertSame(1, $remaining);
                self::assertSame(range(35, 3), $ids);
                return [35];
            }
        );
        self::assertSame([2, 100, 36, 35], $actual);
    }

    public function testSparseAscendingScanFallsBackInsteadOfReturningAnIncompletePrefix(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::exactly(4))->method('read')->willReturnCallback(
            static function (array $categories, bool $ascending, ?int $cursor, int $size): array {
                self::assertTrue($ascending);
                return range(($cursor ?? 0) + 1, ($cursor ?? 0) + $size);
            }
        );
        self::assertNull((new CandidateWindow($ranges, $this->createStub(PriceRange::class)))->collect(
            1,
            [8, 9],
            'oldest',
            [],
            12,
            static fn (array $ids): array => [$ids[0]]
        ));
    }

    public function testEndOfCategoryDoesNotRepeatFilteredCollection(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::once())->method('read')->willReturn([1, 2]);
        self::assertSame([2], (new CandidateWindow($ranges, $this->createStub(PriceRange::class)))->collect(
            1,
            [5],
            'oldest',
            [],
            4,
            static fn (): array => [2]
        ));
    }

    public function testSparseSingleCategoryDoesNotKeepProbingEmptyWindows(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::once())->method('read')->willReturn(range(1000, 904));
        $window = new CandidateWindow($ranges, $this->createStub(PriceRange::class));
        self::assertNull($window->collect(1, [8], 'newest', [], 12, static fn (): array => [990]));
    }

    public function testPriceRangeIncludesPinsAndFallsBackWhenTheFilteredSliceIsTooShort(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::exactly(2))->method('read')->willReturn(range(1, 513));
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::exactly(3))->method('read')->willReturnMap([
            [1, true, 32, [], false, [2, 3, 4]],
            [2, false, 32, [], false, [7, 8]],
            [2, false, 384, [], false, [7, 8, 10]]
        ]);
        $window = new CandidateWindow($ranges, $prices);
        self::assertSame([9, 3], $window->collect(
            1,
            [8],
            'price_asc',
            [9, 3],
            2,
            static function (array $ids, int $size): array {
                self::assertSame([2, 3, 4, 9], $ids);
                self::assertSame(2, $size);
                return [9, 3];
            }
        ));
        self::assertNull($window->collect(2, [3], 'price_desc', [], 2, static fn (): array => [7]));
    }

    public function testMergesMoreThanEightCategoriesBeforeApplyingTheLimit(): void
    {
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::exactly(4))->method('read')->willReturnMap([
            [range(1, 8), false, null, 65, range(90, 26)],
            [[9], false, null, 65, [110, 90, 88, 65]],
            [range(1, 8), true, null, 65, [3, 6, 7]],
            [[9], true, null, 65, [2, 3, 4]]
        ]);
        $window = new CandidateWindow($ranges, $this->createStub(PriceRange::class));
        $load = static fn (array $ids, int $n): array => array_slice($ids, 0, $n);
        self::assertSame([110, 90, 89, 88], $window->collect(1, range(1, 9), 'newest', [], 4, $load));
        self::assertSame([2, 3, 4, 6], $window->collect(1, range(1, 9), 'oldest', [], 4, $load));
    }

    public function testPriceSortCanUseACompleteRareOptionWithoutTruncatingItToAnIdPrefix(): void
    {
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::never())->method('read');
        $window = new CandidateWindow($this->createStub(CategoryRange::class), $prices);
        $load = static function (array $ids): array {
            self::assertSame([5, 3, 1], $ids);
            return [1, 3];
        };
        self::assertSame([1, 3], $window->collect(1, [4], 'price_asc', [9, 1], 2, $load, [5, 3, 1]));
        self::assertSame([], $window->collect(1, [4], 'price_desc', [9], 2, $load, []));
    }

    public function testPriceProbeUsesEntireSmallCategoryEvenWhenFewerThanTheLimitQualify(): void
    {
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::never())->method('read');
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::once())->method('read')->willReturn([2, 8, 19]);
        $window = new CandidateWindow($ranges, $prices);
        $load = static fn (array $ids): array => $ids === [2, 8, 19] ? [19, 8] : [8];
        self::assertSame([19, 8], $window->collect(1, [5], 'price_desc', [], 3, $load));
    }

    public function testExpandedPriceProbeReplacesFirstResultAndIncludesDistantPriorityIds(): void
    {
        $prices = $this->createMock(PriceRange::class);
        $prices->expects(self::exactly(2))->method('read')->willReturn([12], [12, 13, 14, 15]);
        $ranges = $this->createMock(CategoryRange::class);
        $ranges->expects(self::once())->method('read')->willReturn(range(1, 513));
        $window = new CandidateWindow($ranges, $prices);
        $load = static fn (array $ids): array => $ids === [12, 13, 14, 15, 90] ? [90, 15] : [90];
        self::assertSame([90, 15], $window->collect(1, [5], 'price_asc', [90], 2, $load));
    }
}
