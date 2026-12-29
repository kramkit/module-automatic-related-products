<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Audit\PriceWindows;
use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\PriceBand;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class PriceWindowsTest extends TestCase
{
    private const STEP = [
        'category_ids' => [4],
        'order' => 'newest',
        'source_indexed_price' => '100',
        'min_price_percent' => '50',
        'max_price_percent' => '125',
        'min_indexed_price' => '50.0000000000',
        'max_indexed_price' => '125.0000000000'
    ];

    public function testOnePrefixHonorsIndependentPricesAndSourceExclusions(): void
    {
        $high = $this->item(9, '125.000001');
        $upper = $this->item(8, '125.000000');
        $lower = $this->item(7, '50.000000');
        $low = $this->item(6, '49.999999');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('candidates')
            ->with(1, self::callback(static fn (array $base): bool =>
                !isset($base['max_indexed_price']) && $base['min_indexed_price'] === '0'
                && $base['category_ids'] === [4]), [], ['BLOCK'], 128)
            ->willReturn([$high, $upper, $lower, $low]);
        $page = new PageCache(new PriceWindows());
        $half = ['source_indexed_price' => '50', 'min_indexed_price' => '25', 'max_indexed_price' => '62.5'];
        self::assertSame([$upper, $lower], $page->candidates($catalog, 1, self::STEP, [], ['BLOCK'], 2));
        self::assertSame([$low], $page->candidates($catalog, 1, $half + self::STEP, [7], ['BLOCK'], 2));
    }

    public function testTruncatedPrefixRequiresExactRefillForEachInsufficientRange(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $outside = $this->item(3, '0');
        $inside = $this->item(2, '100');
        $catalog->expects(self::exactly(2))->method('candidates')
            ->willReturnCallback(static function ($store, $step, $omit, $excluded, $size) use ($outside, $inside) {
                if ($size === 128) {
                    return array_fill(0, 128, $outside);
                }
                self::assertSame(self::STEP, $step);
                return [$inside];
            });
        $page = new PageCache(new PriceWindows());
        self::assertSame([$inside], $page->candidates($catalog, 1, self::STEP, [], [], 2));
    }

    public function testUntrustedPricesAndUnsupportedOrdersUseExactSelection(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('candidates')->willReturn([$this->item(1, '1e2')]);
        $prices = new PriceWindows();
        foreach ([['ranked_ids' => [9]], ['order' => 'price_asc'], []] as $extra) {
            self::assertNull($prices->read($catalog, 1, $extra + self::STEP, [], [], 2));
        }
    }

    public function testPrefixesAreBoundedAndSeparateStoresPinsAndCategories(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(6))->method('candidates')->willReturn([]);
        $prices = new PriceWindows();
        foreach ([1, 2] as $store) {
            foreach ([[], ['pins' => ['A']], ['category_ids' => [9]]] as $extra) {
                self::assertSame([], $prices->read($catalog, $store, $extra + self::STEP, [], [], 2));
            }
        }
        self::assertNull($prices->read($catalog, 1, self::STEP, [], ['X'], 2));
    }

    public function testBatchPromotesOnlyRepeatedShapesAndAppliesIndividualPrices(): void
    {
        $cheap = $this->item(5, '30.000000');
        $high = $this->item(6, '90.000000');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(3))->method('candidates')
            ->willReturnCallback(static function ($store, $step, $omit, $excluded, $size) use ($cheap, $high) {
                if ($size === 64) {
                    self::assertSame('0', $step['min_indexed_price']);
                    self::assertArrayNotHasKey('max_indexed_price', $step);
                    return [$cheap, $high];
                }
                self::assertSame(2, $size);
                return [$high];
            });
        $page = new PageCache(new PriceWindows());
        $pick = static fn (array $items): array => $items;
        foreach ([100, 100, 120, 50, 80, 50] as $price) {
            $step = [
                'source_indexed_price' => (string) $price,
                'min_indexed_price' => (string) ($price / 2),
                'max_indexed_price' => (string) ($price * 1.25)
            ] + self::STEP;
            $actual = $page->candidates($catalog, 1, $step, [], [], 2, $pick, 2);
            self::assertSame([$price === 50 ? $cheap : $high], $actual);
        }
    }

    public function testBatchNeverCertifiesAnIncompletePricePrefix(): void
    {
        $prices = new PriceWindows();
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('candidates')->willReturn(array_fill(0, 64, $this->item(3, '0')));
        foreach (['100', '110', '120', '130'] as $price) {
            $step = ['source_indexed_price' => $price] + self::STEP;
            $pick = static fn (array $items): array => $items;
            self::assertNull($prices->read($catalog, 1, $step, [], [], 3, $pick, 1));
        }
    }

    public function testTruncatedPrefixOnlySuppliesAFullShelfForItsOwnExclusions(): void
    {
        $one = $this->item(1, '95');
        $two = $this->item(2, '100');
        $other = $this->item(3, '999');
        $prefix = array_merge([$one, $two], array_fill(0, 62, $other));
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('hasPriceSpread')->willReturn(true);
        $catalog->expects(self::once())->method('candidates')->willReturn($prefix);
        $prices = new PriceWindows([$one, $two]);
        $pick = static fn (array $items): array => array_slice($items, 0, 1);
        self::assertSame([$one], $prices->read($catalog, 1, self::STEP, [], [], 12, $pick, 1));
        self::assertSame([$two], $prices->read($catalog, 1, self::STEP, [1], [], 12, $pick, 1));
        self::assertNull($prices->read($catalog, 1, self::STEP, [], [], 12, $pick, 2));
        self::assertNull($prices->read($catalog, 1, self::STEP, [1, 2], [], 12, $pick, 1));
    }

    public function testNarrowBandsUseDirectIndexSeeksWithoutLoadedSourcePrices(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('candidates');
        $prices = new PriceWindows();
        $pick = static fn (array $items): array => $items;
        $step = ['min_price_percent' => '95', 'max_price_percent' => '105'] + self::STEP;
        for ($i = 1; $i <= 8; $i++) {
            self::assertNull($prices->read($catalog, 1, $step, [$i], [], 12, $pick, 4));
        }
    }

    public function testNarrowBandRequiresPriceSpreadAndRefillsWhenAnOmissionLeavesTooFewItems(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('hasPriceSpread')->willReturn(true);
        $first = $this->item(8, '95.000000');
        $second = $this->item(7, '105.000000');
        $outside = $this->item(6, '105.000001');
        $prefix = array_merge([$first, $second], array_fill(0, 158, $outside));
        $catalog->expects(self::once())->method('candidates')->with(1, self::isArray(), [], [], 160)
            ->willReturn($prefix);
        $prices = new PriceWindows(array_fill(0, 4, $first));
        $step = [
            'min_price_percent' => '95', 'max_price_percent' => '105',
            'min_indexed_price' => '95', 'max_indexed_price' => '105'
        ] + self::STEP;
        $pick = static fn (array $items): array => $items;
        self::assertSame([$first, $second], $prices->read($catalog, 1, $step, [], [], 12, $pick, 2));
        self::assertNull($prices->read($catalog, 1, $step, [8], [], 12, $pick, 2));
    }

    public function testShortShelvesNeedAllFourEligibleItemsBeforeSkippingAnExactRead(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('hasPriceSpread')->willReturn(true);
        $inside = array_map(fn (int $id): Product => $this->item($id, '95'), [9, 8, 7, 6]);
        $prefix = array_merge($inside, array_fill(0, 76, $this->item(1, '105.000001')));
        $catalog->expects(self::once())->method('candidates')->with(1, self::isArray(), [], [], 80)
            ->willReturn($prefix);
        $prices = new PriceWindows($inside);
        $step = [
            'min_price_percent' => '95', 'max_price_percent' => '105',
            'min_indexed_price' => '95', 'max_indexed_price' => '105',
            'selection_only' => true, 'guards' => []
        ] + self::STEP;
        $pick = static fn (array $items): array => $items;
        $short = static fn (array $items): array => array_slice($items, 1);
        self::assertSame($inside, $prices->read($catalog, 1, $step, [], [], 12, $pick, 4));
        self::assertNull($prices->read($catalog, 1, $step, [8], [], 12, $pick, 4));
        self::assertNull($prices->read($catalog, 1, $step, [], [], 12, $short, 4));
    }

    public function testUnrelatedSourcesAndVeryTightRangesDoNotCreateNarrowPools(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('hasPriceSpread')->willReturn(false);
        $catalog->expects(self::never())->method('candidates');
        $prices = new PriceWindows(array_fill(0, 8, $this->item(1, '100')));
        $pick = static fn (array $items): array => $items;
        foreach (['95', '99', '100'] as $min) {
            $step = ['min_price_percent' => $min, 'max_price_percent' => '100'] + self::STEP;
            self::assertNull($prices->read($catalog, 1, $step, [], [], 12, $pick, 4));
        }
    }

    public function testNearbyVariantPricesShareOneBoundedPoolWithIndependentInclusiveBands(): void
    {
        $sources = array_map(fn (string $price): Product => $this->source($price), [
            '100.000000', '101.000000', '102.000000', '103.000000'
        ]);
        $amounts = [
            '94.999999', '95.000000', '96.000000', '97.000000', '97.850000',
            '105.000000', '105.000001', '106.050000', '107.100000', '108.150000', '108.150001'
        ];
        $pool = [];
        foreach ($amounts as $index => $amount) {
            $pool[$index] = $this->item(100 - $index, $amount);
        }
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('hasPriceSpread')->willReturn(true);
        $catalog->expects(self::never())->method('candidates');
        $catalog->expects(self::once())->method('pricedPool')
            ->with(
                1,
                self::callback(static fn (array $base): bool => $base['attribute'] === 'color'),
                ['BLOCK'],
                [
                    'min_indexed_price' => '95.0000000000',
                    'max_indexed_price' => '108.1500000000'
                ]
            )
            ->willReturn($pool);
        $prices = new PriceWindows($sources);
        $band = new PriceBand();
        $seen = [];
        $pick = static function (array $items) use (&$seen): array {
            $seen = array_map(static fn (Product $item): int => (int) $item->getId(), $items);
            return array_slice($items, 0, 4);
        };
        foreach (['100', '101', '102', '103'] as $price) {
            $step = [
                'attribute' => 'color', 'option_id' => 12, 'selection_only' => true, 'guards' => [],
                'min_price_percent' => '95', 'max_price_percent' => '105',
                'source_indexed_price' => $price,
                'min_indexed_price' => $band->amount($price, '95'),
                'max_indexed_price' => $band->amount($price, '105')
            ] + self::STEP;
            self::assertCount(4, $prices->read($catalog, 1, $step, [], ['BLOCK'], 12, $pick, 4));
            if ($price === '100') {
                self::assertSame([99, 98, 97, 96, 95], $seen);
            } elseif ($price === '103') {
                self::assertSame([96, 95, 94, 93, 92, 91], $seen);
            }
        }
        foreach (['min_indexed_price' => '94.9999999999', 'max_indexed_price' => '108.1500000001'] as $key => $value) {
            $wider = [$key => $value] + $step;
            self::assertNull($prices->read($catalog, 1, $wider, [], ['BLOCK'], 12, $pick, 4));
        }
    }

    public function testPartialPoolCannotCertifyAnUnderfilledShelfAfterOmissionsOrStock(): void
    {
        $sources = array_map(fn (string $price): Product => $this->source($price), ['100', '101', '102', '103']);
        $first = $this->item(9, '95.000000');
        $second = $this->item(8, '100.000000');
        $third = $this->item(7, '105.000000');
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('hasPriceSpread')->willReturn(true);
        $catalog->expects(self::once())->method('pricedPool')->willReturn([$first, $second, $third]);
        $prices = new PriceWindows($sources);
        $step = [
            'attribute' => 'color', 'option_id' => 12, 'selection_only' => true, 'guards' => [],
            'ranked_ids' => [], 'pins' => [],
            'min_price_percent' => '95', 'max_price_percent' => '105',
            'min_indexed_price' => '95', 'max_indexed_price' => '105'
        ] + self::STEP;
        // ID 9 is source-specific, and ID 8 is unavailable in this source's stock check.
        $pick = static fn (array $items): array => array_values(array_filter(
            $items,
            static fn (Product $item): bool => $item->getId() !== 8
        ));
        self::assertNull($prices->read($catalog, 1, $step, [9], [], 12, $pick, 2));
        self::assertSame([$third], $prices->read($catalog, 1, $step, [9], [], 12, $pick, 1));
        $catalog->expects(self::once())->method('candidates')->with(1, $step, [], [], 2)
            ->willReturn([$third]);
        $sourcePick = static fn (array $items): array => array_values(array_filter(
            $items,
            static fn (Product $item): bool => !in_array($item->getId(), [8, 9], true)
        ));
        self::assertSame([$third], (new PageCache($prices))->candidates(
            $catalog,
            1,
            $step,
            [9],
            [],
            12,
            $sourcePick,
            2
        ));
    }

    public function testWideSourcePricesOrPinsKeepTheExistingPool(): void
    {
        $step = [
            'attribute' => 'color', 'option_id' => 12, 'selection_only' => true, 'guards' => [],
            'min_price_percent' => '95', 'max_price_percent' => '105',
            'min_indexed_price' => '95', 'max_indexed_price' => '105'
        ] + self::STEP;
        foreach ([
            [['100', '101', '102', '121'], []],
            [['100', '101', '102', '103'], ['pins' => ['PIN']]]
        ] as [$amounts, $extra]) {
            $sources = array_map(fn (string $price): Product => $this->source($price), $amounts);
            $catalog = $this->createMock(Catalog::class);
            $catalog->method('hasPriceSpread')->willReturn(true);
            $catalog->expects(self::never())->method('pricedPool');
            $catalog->expects(self::once())->method('candidates')->with(1, self::isArray(), [], [], 80)
                ->willReturn([]);
            $prices = new PriceWindows($sources);
            self::assertSame([], $prices->read(
                $catalog,
                1,
                $extra + $step,
                [],
                [],
                12,
                static fn (array $items): array => $items,
                4
            ));
        }
    }

    private function source(string $price): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getData')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'color' => 12,
            Catalog::SOURCE_PRICE => $price,
            default => null
        });
        return $product;
    }

    private function item(int $id, string $price): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getData')->willReturn($price);
        return $product;
    }
}
