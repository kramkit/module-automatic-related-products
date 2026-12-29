<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Catalog;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class PageCacheTest extends TestCase
{
    public function testSingleSourceKeepsPinsGuardsAndRankingOffThePriceProbe(): void
    {
        $page = new PageCache(shareWindows: false);
        $step = [
            'selection_only' => true, 'source_indexed_price' => '10', 'order' => 'oldest',
            'guards' => [], 'ranked_ids' => [], 'pins' => [], 'attribute' => 'finish'
        ];
        $cases = [
            [['pins' => ['P']], 2, 2],
            [['guards' => [3]], 2, 10],
            [['ranked_ids' => [4]], 2, 10],
            [['order' => 'price_asc'], 2, 10],
            [['attribute' => ''], 2, 2],
            [[], 5, 5]
        ];
        $pick = static fn (array $pool): array => $pool;
        foreach ($cases as [$override, $slots, $expected]) {
            $catalog = $this->createMock(Catalog::class);
            $catalog->expects(self::once())->method('candidates')
                ->with(1, $override + $step, [8], ['X'], $expected)->willReturn([]);
            self::assertSame([], $page->candidates($catalog, 1, $override + $step, [8], ['X'], 10, $pick, $slots));
        }
    }

    public function testShortPriceReadIsReusedOnlyForTheSameFullSelection(): void
    {
        $page = new PageCache();
        $step = ['selection_only' => true, 'source_indexed_price' => '10', 'order' => 'newest',
            'guards' => [], 'ranked_ids' => []];
        $first = $this->item(5);
        $next = $this->item(6);
        $last = $this->item(7);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(3))->method('candidates')->willReturnMap([
            [1, $step, [], [], 2, [$first, $next]],
            [1, $step, [5], [], 10, [$next, $last]],
            [1, $step, [], [], 10, [$first, $next, $last]]
        ]);
        $pick = static fn (array $pool): array => array_slice($pool, 0, 2);
        $skip = static fn (array $pool): array => array_values(array_filter(
            $pool,
            static fn (Product $item): bool => $item !== $first
        ));
        self::assertSame([$first, $next], $page->candidates($catalog, 1, $step, [9], [], 10, $pick, 2));
        self::assertSame([$next, $last], $page->candidates($catalog, 1, $step, [5], [], 10, $skip, 2));
        self::assertSame([$first, $next], $page->candidates($catalog, 1, $step, [8], [], 10, $pick, 2));
        self::assertSame([$first, $next, $last], $page->candidates($catalog, 1, $step, [], [], 10));
    }

    public function testUnavailablePricePrefixGetsTheOriginalLookahead(): void
    {
        $page = new PageCache();
        $step = ['selection_only' => true, 'source_indexed_price' => '10', 'order' => 'oldest',
            'guards' => [], 'ranked_ids' => []];
        $first = $this->item(5);
        $next = $this->item(6);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(2))->method('candidates')->willReturnMap([
            [1, $step, [], [], 1, [$first]],
            [1, $step, [], [], 9, [$first, $next]]
        ]);
        $pick = static fn (array $pool): array => array_slice($pool, 1);
        self::assertSame([$next], $page->candidates($catalog, 1, $step, [9], [], 9, $pick, 1));
    }

    public function testSourceSpecificPickerOnlyRefillsAnInconclusiveWindow(): void
    {
        $page = new PageCache();
        $first = $this->item(5);
        $next = $this->item(6);
        $last = $this->item(7);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(4))->method('candidates')->willReturnMap([
            [1, [], [], [], 2, [$first, $next]],
            [1, [], [5], [], 2, [$next, $last]],
            [1, [], [], [], 3, [$first, $next]],
            [1, [], [5], [], 3, [$next, $last]]
        ]);
        $pick = static fn (array $pool): array => array_values(array_filter(
            $pool,
            static fn (Product $item): bool => $item !== $first
        ));
        self::assertSame([$next], $page->candidates($catalog, 1, [], [5], [], 2, $pick, 1));
        self::assertSame([$next, $last], $page->candidates($catalog, 1, [], [5], [], 2, $pick, 2));
        self::assertSame([$next, $last], $page->candidates($catalog, 1, [], [5], [], 3, $pick, 2));
        self::assertSame([$first, $next], $page->candidates($catalog, 1, [], [9], [], 2));
    }

    public function testSelectionIsReusedOnlyForIndependentWindowsInThisBatch(): void
    {
        $page = new PageCache();
        $late = $this->item(9);
        $first = $this->item(5);
        $refill = $this->item(6);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(3))->method('candidates')->willReturnMap([
            [1, [], [], [], 9, [$first, $late]],
            [1, [], [9], [], 9, [$first, $refill]],
            [1, [], [5], [], 9, [$refill, $late]]
        ]);
        $calls = 0;
        $pick = static function (array $items) use (&$calls): array {
            $calls++;
            return [$items[0]];
        };
        foreach ([10, 11, 12, 13, 14, 15, 16, 17] as $id) {
            self::assertSame([$first], $page->candidates($catalog, 1, [], [$id], [], 9, $pick));
        }
        self::assertSame(1, $calls);
        self::assertSame([$first], $page->candidates($catalog, 1, [], [9], [], 9, $pick));
        self::assertSame([$refill], $page->candidates($catalog, 1, [], [5], [], 9, $pick));
        self::assertSame([$first], $page->candidates($catalog, 1, [], [18], [], 9, $pick));
        self::assertSame(3, $calls);
        self::assertSame([$first, $late], $page->candidates($catalog, 1, [], [], [], 9));
    }

    public function testSelectionsIncludePriceRankingGuardsAndLimitsAndCacheEmptyLists(): void
    {
        $page = new PageCache();
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(6))->method('candidates')->willReturn([]);
        $calls = 0;
        $pick = static function (array $items) use (&$calls): array {
            $calls++;
            return $items;
        };
        foreach ([[], ['source_indexed_price' => '50'], ['ranked_ids' => [2]], ['guards' => [3]]] as $step) {
            foreach ([1, 2] as $source) {
                self::assertSame([], $page->candidates($catalog, 1, $step, [$source], [], 10, $pick));
            }
        }
        $page->candidates($catalog, 1, [], [], ['BLOCK'], 10, $pick);
        $page->candidates($catalog, 1, [], [], [], 9, $pick);
        self::assertSame(6, $calls);
    }

    public function testOmittedNativeOrSourceIdsForceRefillWithoutChangingTheSharedWindow(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $page = new PageCache();
        $first = $this->item(5);
        $second = $this->item(6);
        $third = $this->item(7);
        $catalog->expects(self::exactly(2))->method('candidates')->willReturnMap([
            [1, [], [], ['BLOCK'], 2, [$first, $second]],
            [1, [], [10, 5], ['BLOCK'], 2, [$second, $third]]
        ]);
        self::assertSame([$first, $second], $page->candidates($catalog, 1, [], [9], ['BLOCK'], 2));
        self::assertSame([$second, $third], $page->candidates($catalog, 1, [], [10, 5], ['BLOCK'], 2));
        self::assertSame([$first, $second], $page->candidates($catalog, 1, [], [11], ['BLOCK'], 2));
    }

    public function testKeysIncludeRankingScopeLimitsAndExclusionsEvenWhenNothingMatches(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(6))->method('candidates')->willReturn([]);
        $page = new PageCache();
        $step = ['option_id' => 3, 'ranked_ids' => [4, 5]];
        foreach ([1, 9] as $source) {
            $page->candidates($catalog, 1, $step, [$source], [], 12);
        }
        $page->candidates($catalog, 1, $step, [], ['BLOCK'], 12);
        $page->candidates($catalog, 1, $step, [], [], 10);
        $page->candidates($catalog, 2, $step, [], [], 12);
        $page->candidates($catalog, 1, ['ranked_ids' => [5, 4]] + $step, [], [], 12);
        $page->candidates($catalog, 1, ['option_id' => 4] + $step, [], [], 12);
    }

    public function testSalabilityReadsOnlyNewSkusAndMissingResultsFailClosedForThisPage(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(4))->method('salable')->willReturnMap([
            [1, ['A', 'B'], ['A' => true]],
            [1, ['C'], ['C' => false]],
            [2, ['A'], ['A' => false]],
            [1, ['A'], ['A' => false]]
        ]);
        $page = new PageCache();
        self::assertSame(['A' => true, 'B' => false], $page->salable($catalog, 1, ['A', 'B']));
        $checks = $page->salable($catalog, 1, ['B', 'C']);
        self::assertFalse($checks['C']);
        self::assertTrue($page->salable($catalog, 1, ['A'])['A']);
        self::assertFalse($page->salable($catalog, 2, ['A'])['A']);
        self::assertFalse((new PageCache())->salable($catalog, 1, ['A'])['A']);
    }

    private function item(int $id): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        return $product;
    }
}
