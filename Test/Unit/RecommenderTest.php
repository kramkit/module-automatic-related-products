<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\RulePlanner;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class RecommenderTest extends TestCase
{
    private const STORE_ID = 5;

    public function testAppliesPriorityAndLimitWhileCheckingEveryCandidateInEachWindow(): void
    {
        $rules = [
            ['source' => '99', 'target' => 'same', 'attribute' => ''],
            ['source' => '*', 'target' => '88', 'attribute' => ''],
            ['source' => '*', 'target' => 'same', 'attribute' => 'finish'],
            ['source' => '12', 'target' => 'same', 'attribute' => ''],
            ['source' => '*', 'target' => '32', 'attribute' => ''],
            ['source' => '*', 'target' => 'same', 'attribute' => 'color'],
        ];
        $source = $this->source();
        $first = $this->candidate(21, 'first-choice');
        $second = $this->candidate(22, 'second-choice');
        $firstPool = [
            $this->candidate(10, 'source'),
            $this->candidate(17, 'manual-related'),
            $this->candidate(18, 'manual-upsell'),
            $this->candidate(41, 'excluded'),
            $this->candidate(42, 'stock-response-missing'),
            $this->candidate(43, 'out-of-stock'),
            $first,
        ];
        $secondPool = [$first, $second, $this->candidate(29, 'over-limit')];
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('sourcePrice');
        $catalog->expects(self::once())->method('activeCategories')
            ->with(self::STORE_ID, [12, 99, 88, 32])->willReturn([12, 32]);
        $catalog->expects(self::once())->method('options')
            ->with($source, ['', '', 'finish', '', '', 'color'])->willReturn(['finish' => null, 'color' => 7]);
        $catalog->expects(self::exactly(2))->method('candidates')->willReturnCallback(
            static function (
                int $storeId,
                array $step,
                array $omitIds,
                array $omitSkus,
                int $window
            ) use (
                $firstPool,
                $secondPool
            ): array {
                self::assertSame(self::STORE_ID, $storeId);
                self::assertSame(['excluded'], $omitSkus);
                self::assertContains($step['rule'], [4, 5]);
                if ($step['rule'] === 4) {
                    self::assertSame([12], $step['category_ids']);
                    self::assertSame([10, 17, 18], $omitIds);
                    self::assertSame(10, $window);
                    return $firstPool;
                }
                self::assertSame([32], $step['category_ids']);
                self::assertSame([10, 17, 18, 21], $omitIds);
                self::assertSame(9, $window);
                return $secondPool;
            }
        );
        $catalog->expects(self::exactly(2))->method('salable')->willReturnMap([
            [
                self::STORE_ID,
                [
                    'source', 'manual-related', 'manual-upsell', 'excluded',
                    'stock-response-missing', 'out-of-stock', 'first-choice',
                ],
                [
                    'source' => true,
                    'manual-related' => true,
                    'manual-upsell' => true,
                    'excluded' => true,
                    'out-of-stock' => false,
                    'first-choice' => true,
                ],
            ],
            [
                self::STORE_ID,
                ['first-choice', 'second-choice', 'over-limit'],
                ['first-choice' => true, 'second-choice' => true, 'over-limit' => true],
            ],
        ]);

        $selection = (new Recommender($this->settings(true, $rules), $catalog, new RulePlanner()))->select($source);

        self::assertSame([$first, $second], $selection->items);
        self::assertTrue($first->getData('do_not_use_category_id'));
        self::assertTrue($second->getData('do_not_use_category_id'));
        self::assertSame([17, 18], $selection->manualIds);
        self::assertSame(['excluded'], $selection->excludedSkus);
        self::assertSame(
            ['source_mismatch', 'no_active_target', 'missing_source_option', 'evaluated', 'evaluated', 'limit_reached'],
            array_column($selection->steps, 'status')
        );
        self::assertSame([
            ['sku' => 'source', 'reason' => 'already_linked_or_selected'],
            ['sku' => 'manual-related', 'reason' => 'already_linked_or_selected'],
            ['sku' => 'manual-upsell', 'reason' => 'already_linked_or_selected'],
            ['sku' => 'excluded', 'reason' => 'excluded_sku'],
            ['sku' => 'stock-response-missing', 'reason' => 'not_salable'],
            ['sku' => 'out-of-stock', 'reason' => 'not_salable'],
            ['sku' => 'first-choice', 'reason' => 'selected'],
        ], $selection->steps[3]['decisions']);
        self::assertSame([
            ['sku' => 'first-choice', 'reason' => 'already_linked_or_selected'],
            ['sku' => 'second-choice', 'reason' => 'selected'],
            ['sku' => 'over-limit', 'reason' => 'limit_reached'],
        ], $selection->steps[4]['decisions']);
        self::assertFalse($selection->steps[3]['window_full']);
        self::assertFalse($selection->steps[4]['window_full']);
    }

    public function testStorefrontChecksOnlyTheFirstFourCandidatesWhenAllAreSalable(): void
    {
        $source = $this->source();
        $pool = array_map(fn (int $id): Product => $this->candidate($id, 'item-' . $id), range(21, 32));
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('activeCategories')->willReturn([12]);
        $catalog->method('options')->willReturn([]);
        $catalog->expects(self::once())->method('candidates')
            ->with(self::STORE_ID, self::anything(), [10, 17, 18], ['excluded'], 12)
            ->willReturn($pool);
        $catalog->expects(self::once())->method('salable')
            ->with(self::STORE_ID, ['item-21', 'item-22', 'item-23', 'item-24'])
            ->willReturn(['item-21' => true, 'item-22' => true, 'item-23' => true, 'item-24' => true]);
        $recommender = new Recommender($this->settings(true, limit: 4), $catalog, new RulePlanner());

        $selection = $recommender->select($source, withExplanation: false);

        self::assertSame(array_slice($pool, 0, 4), $selection->items);
        self::assertSame([], $selection->steps);
        self::assertSame([12, 99], $selection->categories);
        self::assertTrue($pool[0]->getData('do_not_use_category_id'));
    }

    public function testStorefrontRefillsFromTheSameWindowAfterMissingAndUnavailableStock(): void
    {
        $source = $this->source();
        $rules = [
            ['source' => '12', 'target' => '32', 'attribute' => 'finish'],
            ['source' => '12', 'target' => '33', 'attribute' => 'thread_size'],
        ];
        $pins = ['incompatible-pin', 'unavailable-pin', 'first-choice'];
        $first = $this->candidate(21, 'first-choice', [32]);
        $second = $this->candidate(22, 'second-choice', [32, 33], ['thread_size' => '9']);
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('activeCategories')->willReturn([12, 32, 33]);
        $catalog->method('options')->willReturn(['finish' => 5, 'thread_size' => 9]);
        $catalog->expects(self::once())->method('candidates')
            ->with(
                self::STORE_ID,
                self::callback(static fn (array $step): bool => $step['pins'] === $pins && $step['rule'] === 1),
                [10, 17, 18, 41],
                ['excluded'],
                10
            )
            ->willReturn([
                $this->candidate(10, 'source'),
                $this->candidate(17, 'manual'),
                $this->candidate(41, 'cart-omit'),
                $this->candidate(42, 'excluded'),
                $this->candidate(43, 'incompatible-pin', [32, 33], ['thread_size' => '3']),
                $this->candidate(44, 'unavailable-pin', [32]),
                $first,
                $this->candidate(45, 'missing-stock', [32]),
                $second,
                $this->candidate(46, 'over-limit', [32]),
            ]);
        $stockBatches = [];
        $catalog->expects(self::exactly(3))->method('salable')->willReturnCallback(
            static function (int $storeId, array $skus) use (&$stockBatches): array {
                self::assertSame(self::STORE_ID, $storeId);
                $stockBatches[] = $skus;
                return array_intersect_key(
                    ['unavailable-pin' => false, 'first-choice' => true, 'second-choice' => true],
                    array_flip($skus)
                );
            }
        );
        $recommender = new Recommender($this->settings(true, $rules), $catalog, new RulePlanner());
        $policy = [
            'rules' => $rules,
            'limit' => 2,
            'excluded_skus' => ['excluded'],
            'pins' => $pins,
            'order' => 'newest',
        ];

        $selection = $recommender->select($source, policy: $policy, omitIds: [41], withExplanation: false);

        self::assertSame([['unavailable-pin', 'first-choice'], ['missing-stock'], ['second-choice']], $stockBatches);
        self::assertSame([$first, $second], $selection->items);
    }

    public function testUsesTheSameCandidateFiltersWhenPreviewingWithStorefrontDisabled(): void
    {
        $source = $this->source();
        $candidate = $this->candidate(21, 'available');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('activeCategories')->with(self::STORE_ID, [12, 99])->willReturn([12]);
        $catalog->expects(self::once())->method('options')->with($source, [''])->willReturn([]);
        $catalog->expects(self::once())->method('candidates')
            ->with(
                self::STORE_ID,
                self::callback(static fn (array $step): bool => $step['category_ids'] === [12]),
                [10, 17, 18],
                ['excluded'],
                10
            )
            ->willReturn([$candidate, $this->candidate(22, 'excluded'), $this->candidate(23, 'unknown')]);
        $catalog->expects(self::once())->method('salable')
            ->with(self::STORE_ID, ['available', 'excluded', 'unknown'])
            ->willReturn(['available' => true, 'excluded' => true]);
        $recommender = new Recommender($this->settings(false), $catalog, new RulePlanner());

        $storefront = $recommender->select($source);
        $preview = $recommender->select($source, true, withExplanation: false);

        self::assertSame([], $storefront->items);
        self::assertSame([], $storefront->steps);
        self::assertSame([$candidate], $preview->items);
        self::assertSame(
            ['selected', 'excluded_sku', 'not_salable'],
            array_column($preview->steps[0]['decisions'], 'reason')
        );
    }

    public function testResolvesScopedPriceOnceAndKeepsConditionalBoundsInTheSelection(): void
    {
        $source = $this->source();
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('activeCategories')->willReturn([12, 32]);
        $catalog->method('options')->willReturn([]);
        $catalog->expects(self::once())->method('sourcePrice')->with($source)->willReturn('100.123456');
        $expected = [
            1 => ['min_indexed_price' => '0.0000000000', 'max_indexed_price' => '50.0717403456'],
            2 => ['min_indexed_price' => '100.1234560000'],
        ];
        $catalog->expects(self::exactly(2))->method('candidates')->willReturnCallback(
            static function (int $storeId, array $step) use ($expected): array {
                self::assertSame(self::STORE_ID, $storeId);
                self::assertSame('100.123456', $step['source_indexed_price']);
                self::assertSame($expected[$step['rule']], array_intersect_key($step, [
                    'min_indexed_price' => true,
                    'max_indexed_price' => true,
                ]));
                return [];
            }
        );
        $rules = [
            [
                'source' => '*', 'target' => '32', 'attribute' => '',
                'min_price_percent' => '0', 'max_price_percent' => '50.01',
            ],
            ['source' => '*', 'target' => '32', 'attribute' => '', 'min_price_percent' => '100'],
        ];
        $result = (new Recommender($this->settings(true, $rules), $catalog, new RulePlanner()))->select($source);

        self::assertSame(['no_candidates', 'no_candidates'], array_column($result->steps, 'status'));
        self::assertSame($expected[1]['max_indexed_price'], $result->steps[0]['max_indexed_price']);
    }

    public function testMissingSourcePriceSkipsEveryBandAndRetainsFallbackProtection(): void
    {
        $source = $this->source();
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('activeCategories')->willReturn([12, 32, 33]);
        $catalog->method('options')->willReturn([]);
        $catalog->expects(self::once())->method('sourcePrice')->with($source)->willReturn(null);
        $catalog->expects(self::once())->method('candidates')->with(
            self::STORE_ID,
            self::callback(static fn (array $step): bool => $step['rule'] === 1 && $step['price_reserved'] === [32])
        )->willReturn([]);
        $rules = [
            ['source' => '*', 'target' => '33', 'attribute' => ''],
            ['source' => '*', 'target' => '32', 'attribute' => '', 'max_price_percent' => '100'],
            ['source' => '*', 'target' => '32', 'attribute' => '', 'max_price_percent' => '140'],
        ];
        $result = (new Recommender($this->settings(true, $rules), $catalog, new RulePlanner()))->select($source);

        self::assertSame([], $result->items);
        self::assertSame(
            ['no_candidates', 'missing_source_price', 'missing_source_price'],
            array_column($result->steps, 'status')
        );
    }

    private function settings(bool $enabled, array $rules = [], int $limit = 2): Settings
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('isSetFlag')
            ->with('kramkit_related/general/enabled', ScopeInterface::SCOPE_STORE, self::STORE_ID)
            ->willReturn($enabled);
        $config->method('getValue')->willReturnMap([
            ['kramkit_related/general/rules', ScopeInterface::SCOPE_STORE, self::STORE_ID, $rules],
            ['kramkit_related/general/limit', ScopeInterface::SCOPE_STORE, self::STORE_ID, (string) $limit],
            ['kramkit_related/general/excluded_skus', ScopeInterface::SCOPE_STORE, self::STORE_ID, 'excluded'],
        ]);
        return new Settings($config, new RuleRows(new Json()));
    }

    private function source(): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getStoreId')->willReturn(self::STORE_ID);
        $product->method('getId')->willReturn('10');
        $product->method('getCategoryIds')->willReturn(['12', '99']);
        $product->method('getRelatedProductIds')->willReturn(['17']);
        $product->method('getUpSellProductIds')->willReturn(['17', '18']);
        return $product;
    }

    private function candidate(int $id, string $sku, array $categories = [], array $values = []): Product
    {
        $product = (new ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $type = $this->createStub(Simple::class);
        $type->method('getSku')->willReturn($sku);
        $product->setTypeInstance($type);
        $product->setData(['entity_id' => $id, 'category_ids' => $categories] + $values);
        return $product;
    }
}
