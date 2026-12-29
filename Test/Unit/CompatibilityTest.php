<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\RulePlanner;
use KramKit\AutomaticRelatedProducts\Model\Signals\Ranking;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class CompatibilityTest extends TestCase
{
    private const STORE_ID = 4;

    /**
     * Verify a generic fallback reserves targets for every applicable mandatory rule.
     *
     * @return void
     */
    public function testGuardsReserveApplicableCategoriesEvenWhenSourceOptionsAreUnavailable(): void
    {
        $planner = new RulePlanner();
        $rules = [
            ['source' => '*', 'target' => '43', 'attribute' => ''],
            ['source' => '12', 'target' => '41', 'attribute' => 'filter_fit'],
            ['source' => '12', 'target' => '42', 'attribute' => 'thread_size'],
            ['source' => '*', 'target' => '44', 'attribute' => 'unknown_option'],
            ['source' => '97', 'target' => '45', 'attribute' => 'connector'],
        ];

        $steps = $planner->plan($rules, [12, 97], [12, 41, 42, 43, 44, 45], [
            'filter_fit' => null,
            'thread_size' => 9,
            'connector' => 1,
        ]);

        self::assertSame(
            ['ready', 'missing_source_option', 'ready', 'unsupported_attribute', 'source_mismatch'],
            array_column($steps, 'status')
        );
        self::assertSame([41, 42, 44], $steps[0]['reserved']);
        self::assertSame([], $steps[0]['guards']);
        self::assertSame(['filter_fit', 'unknown_option'], array_column($steps[2]['guards'], 'attribute'));
        self::assertTrue($planner->compatible($steps[2]['guards'], [42, 45], []));
        self::assertFalse($planner->compatible($steps[2]['guards'], [42, 41], ['filter_fit' => '5']));
        self::assertFalse($planner->compatible($steps[2]['guards'], [42, 44], ['unknown_option' => '8']));
    }

    /**
     * Verify custom rules and cross-category guards take precedence over pinned and ranked candidates.
     *
     * @return void
     */
    public function testCustomPolicyUsesSignalsOnlyAfterMandatoryCompatibility(): void
    {
        $policy = [
            'title' => 'Matching accessories',
            'limit' => 2,
            'order' => 'price_asc',
            'pins' => ['WRONG', 'FALLBACK'],
            'excluded_skus' => ['EXCLUDED'],
            'rules' => [
                ['source' => '12', 'target' => '41', 'attribute' => 'filter_fit'],
                ['source' => '*', 'target' => '43', 'attribute' => ''],
                ['source' => '12', 'target' => '42', 'attribute' => 'thread_size'],
            ],
        ];
        $source = $this->createStub(Product::class);
        $source->method('getStoreId')->willReturn(self::STORE_ID);
        $source->method('getId')->willReturn(10);
        $source->method('getCategoryIds')->willReturn([12]);
        $source->method('getRelatedProductIds')->willReturn([15]);
        $source->method('getUpSellProductIds')->willReturn([16]);

        $wrong = $this->candidate(20, 'WRONG', [41, 42], ['thread_size' => '99']);
        $fit = $this->candidate(21, 'FIT', [41, 42], ['thread_size' => '9']);
        $fallback = $this->candidate(30, 'FALLBACK', [43], []);
        $signals = [
            20 => ['orders' => 10, 'confidence' => 0.8, 'lift' => 2.0, 'score' => 0.7],
            21 => ['orders' => 3, 'confidence' => 0.4, 'lift' => 1.2, 'score' => 0.2],
        ];

        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('isEnabled')->with(self::STORE_ID)->willReturn(true);
        $settings->expects(self::never())->method('policy');
        $ranking = $this->createMock(Ranking::class);
        $ranking->expects(self::once())->method('forSource')->with(self::STORE_ID, 10)->willReturn($signals);

        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('activeCategories')
            ->with(self::STORE_ID, [12, 41, 43, 42])->willReturn([12, 41, 43, 42]);
        $catalog->expects(self::once())->method('options')
            ->with($source, ['filter_fit', '', 'thread_size'])->willReturn(['filter_fit' => 5, 'thread_size' => 9]);
        $catalog->expects(self::exactly(2))->method('candidates')->willReturnCallback(
            static function (
                int $storeId,
                array $step,
                array $omitIds,
                array $omitSkus,
                int $window
            ) use (
                $wrong,
                $fit,
                $fallback
            ): array {
                self::assertSame(self::STORE_ID, $storeId);
                self::assertSame(['EXCLUDED'], $omitSkus);
                self::assertSame('price_asc', $step['order']);
                self::assertSame(['WRONG', 'FALLBACK'], $step['pins']);
                self::assertSame([20, 21], $step['ranked_ids']);
                if ($step['rule'] === 1) {
                    self::assertSame([41], $step['category_ids']);
                    self::assertSame('filter_fit', $step['attribute']);
                    self::assertSame(5, $step['option_id']);
                    self::assertSame(['thread_size'], array_column($step['guards'], 'attribute'));
                    self::assertSame([10, 15, 16], $omitIds);
                    self::assertSame(10, $window);
                    return [$wrong, $fit];
                }
                self::assertSame(2, $step['rule']);
                self::assertSame([43], $step['category_ids']);
                self::assertSame([41, 42], $step['reserved']);
                self::assertSame([10, 15, 16, 21], $omitIds);
                self::assertSame(9, $window);
                return [$fallback];
            }
        );
        $catalog->expects(self::exactly(2))->method('salable')->willReturnMap([
            [self::STORE_ID, ['WRONG', 'FIT'], ['WRONG' => true, 'FIT' => true]],
            [self::STORE_ID, ['FALLBACK'], ['FALLBACK' => true]],
        ]);

        $selection = (new Recommender($settings, $catalog, new RulePlanner(), $ranking))
            ->select($source, false, $policy);

        self::assertSame([$fit, $fallback], $selection->items);
        self::assertSame(['evaluated', 'evaluated', 'limit_reached'], array_column($selection->steps, 'status'));
        self::assertSame([
            ['sku' => 'WRONG', 'reason' => 'incompatible', 'pinned' => true, 'evidence' => $signals[20]],
            ['sku' => 'FIT', 'reason' => 'selected', 'evidence' => $signals[21]],
        ], $selection->steps[0]['decisions']);
        self::assertSame(
            [['sku' => 'FALLBACK', 'reason' => 'selected', 'pinned' => true]],
            $selection->steps[1]['decisions']
        );
    }

    /**
     * Create a catalog product with assigned categories and store-scoped dropdown data.
     *
     * @param int $id
     * @param string $sku
     * @param array $categories
     * @param array $values
     * @return Product
     */
    private function candidate(int $id, string $sku, array $categories, array $values): Product
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getSku', 'getCategoryIds'])
            ->getMock();
        $product->expects(self::atLeastOnce())->method('getId')->willReturn($id);
        $product->method('getSku')->willReturn($sku);
        $product->method('getCategoryIds')->willReturn($categories);
        $product->setData($values);
        return $product;
    }
}
