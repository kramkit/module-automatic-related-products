<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Explanation;
use KramKit\AutomaticRelatedProducts\Model\RulePlanner;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExplanationTest extends TestCase
{
    #[DataProvider('ineligibleCandidates')]
    public function testReportsCatalogAndMerchantExclusionsBeforeLookingUpStock(
        int $id,
        string $sku,
        array $websites,
        int $status,
        int $visibility,
        string $reason
    ): void {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('salable');
        $catalog->expects(self::never())->method('qualifies');
        $selection = new Selection(manualIds: [17], excludedSkus: ['excluded']);
        $candidate = $this->candidate($id, $sku, $websites, $status, $visibility);

        self::assertSame(
            ['sku' => $sku, 'reason' => $reason],
            $this->explanation($catalog)->inspect($selection, $this->source(), $candidate)
        );
    }

    public static function ineligibleCandidates(): array
    {
        return [
            'current product' => [
                10, 'source', [4], Status::STATUS_ENABLED, Visibility::VISIBILITY_BOTH, 'current_product',
            ],
            'native link takes precedence over excluded SKU' => [
                17, 'excluded', [4], Status::STATUS_ENABLED, Visibility::VISIBILITY_BOTH, 'native_link',
            ],
            'excluded SKU' => [
                20, 'excluded', [4], Status::STATUS_ENABLED, Visibility::VISIBILITY_BOTH, 'excluded_sku',
            ],
            'another website' => [
                20, 'candidate', [8], Status::STATUS_ENABLED, Visibility::VISIBILITY_BOTH, 'other_website',
            ],
            'disabled product' => [
                20, 'candidate', [4], Status::STATUS_DISABLED, Visibility::VISIBILITY_BOTH, 'disabled',
            ],
            'search only' => [
                20, 'candidate', [4], Status::STATUS_ENABLED, Visibility::VISIBILITY_IN_SEARCH, 'not_catalog_visible',
            ],
        ];
    }

    #[DataProvider('observedReasons')]
    public function testReturnsALaterObservedDecisionAndUsesNoDiagnosticLookups(string $reason): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('salable');
        $catalog->expects(self::never())->method('qualifies');
        $decision = ['sku' => 'candidate', 'reason' => $reason, 'pinned' => true, 'evidence' => ['orders' => 2]];
        $selection = new Selection(steps: [
            ['rule' => 1, 'status' => 'evaluated', 'category_ids' => [12], 'attribute' => '', 'window_full' => true],
            ['rule' => 2, 'decisions' => [$decision]],
        ]);

        self::assertSame(
            $decision + ['rule' => 2],
            $this->explanation($catalog)->inspect($selection, $this->source(), $this->candidate())
        );
    }

    public static function observedReasons(): array
    {
        return [
            'selected' => ['selected'],
            'unavailable' => ['not_salable'],
            'incompatible with guard' => ['incompatible'],
            'limit reached' => ['limit_reached'],
        ];
    }

    #[DataProvider('stockResponses')]
    public function testReportsPerRuleEvidenceForAnUnseenCandidate(array $stock, string $reason): void
    {
        $rules = [
            ['source' => '99', 'target' => 'same', 'attribute' => ''],
            ['source' => '*', 'target' => '32', 'attribute' => ''],
            ['source' => '*', 'target' => 'same', 'attribute' => 'finish'],
            ['source' => '*', 'target' => 'same', 'attribute' => ''],
            ['source' => '*', 'target' => 'same', 'attribute' => ''],
        ];
        $steps = (new RulePlanner())->plan($rules, [12], [12, 32], ['finish' => 7]);
        $steps[1]['status'] = 'no_candidates';
        $steps[2]['status'] = 'evaluated';
        $steps[3]['status'] = 'evaluated';
        $steps[3]['window_full'] = true;
        $steps[3]['decisions'] = [['sku' => 'other-product', 'reason' => 'selected']];
        $steps[4]['status'] = 'limit_reached';
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('salable')->with(5, ['candidate'])->willReturn($stock);
        $catalog->expects(self::never())->method('qualifies');

        $result = $this->explanation($catalog)->inspect(
            new Selection(steps: $steps),
            $this->source(),
            $this->candidate()
        );

        self::assertSame([
            'sku' => 'candidate',
            'reason' => $reason,
            'rules' => [
                ['rule' => 1, 'reason' => 'source_mismatch'],
                ['rule' => 2, 'reason' => 'target_mismatch'],
                ['rule' => 3, 'reason' => 'option_mismatch'],
                ['rule' => 4, 'reason' => 'protected_category'],
                ['rule' => 5, 'reason' => 'limit_reached'],
            ],
        ], $result);
    }

    public static function stockResponses(): array
    {
        return [
            'salable' => [['candidate' => true], 'not_selected'],
            'unavailable' => [['candidate' => false], 'not_salable'],
            'response missing' => [[], 'not_salable'],
        ];
    }

    #[DataProvider('bandPrices')]
    public function testInspectsTheExactIndexedPriceOfAnUnseenCandidate(?string $price, string $reason): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('indexedPrices')->with(5, [20])
            ->willReturn($price === null ? [] : [20 => $price]);
        $catalog->expects($reason === 'unsampled_candidate' ? self::once() : self::never())->method('qualifies')
            ->willReturn(true);
        $catalog->method('salable')->willReturn(['candidate' => true]);
        $selection = new Selection(steps: [[
            'rule' => 1,
            'status' => 'no_candidates',
            'category_ids' => [12],
            'attribute' => '',
            'min_price_percent' => '50',
            'max_price_percent' => '125',
            'min_indexed_price' => '50.0000000000',
            'max_indexed_price' => '125.0000000000',
        ]]);

        $result = $this->explanation($catalog)->inspect($selection, $this->source(), $this->candidate());

        self::assertSame([['rule' => 1, 'reason' => $reason]], $result['rules']);
        self::assertSame($price, $result['indexed_price']);
    }

    public static function bandPrices(): iterable
    {
        yield 'missing index row' => [null, 'missing_candidate_price'];
        yield 'below minimum' => ['49.999999', 'outside_price_band'];
        yield 'at minimum' => ['50.000000', 'unsampled_candidate'];
        yield 'at maximum' => ['125.000000', 'unsampled_candidate'];
        yield 'above maximum' => ['125.000001', 'outside_price_band'];
    }

    #[DataProvider('unsampledCandidates')]
    public function testDiagnosesTheUnsampledSkuWithARuleScopedCatalogCheck(
        bool $catalogMatch,
        bool $windowFull,
        string $status,
        int $voltage,
        bool $salable,
        string $ruleReason
    ): void {
        $steps = (new RulePlanner())->plan([
            ['source' => '*', 'target' => 'same', 'attribute' => 'finish'],
            ['source' => '*', 'target' => '32', 'attribute' => 'voltage'],
        ], [12], [12, 32], ['finish' => 8, 'voltage' => 9]);
        $step = ['window_full' => $windowFull] + $steps[0];
        $step['status'] = $status;
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('qualifies')->with(5, $step, 20)->willReturn($catalogMatch);
        $catalog->expects(self::once())->method('salable')->with(5, ['candidate'])
            ->willReturn(['candidate' => $salable]);
        $candidate = $this->candidate(categories: ['12', '32'], values: ['finish' => '8', 'voltage' => $voltage]);

        self::assertSame([
            'sku' => 'candidate',
            'reason' => $salable ? 'not_selected' : 'not_salable',
            'rules' => [['rule' => 1, 'reason' => $ruleReason]],
        ], $this->explanation($catalog)->inspect(new Selection(steps: [$step]), $this->source(), $candidate));
    }

    public static function unsampledCandidates(): array
    {
        return [
            'catalog filter in full window' => [false, true, 'evaluated', 9, true, 'filtered_by_catalog'],
            'catalog filter in empty window' => [false, false, 'no_candidates', 9, false, 'filtered_by_catalog'],
            'guard mismatch in full window' => [true, true, 'evaluated', 12, true, 'incompatible'],
            'matches beyond full window' => [true, true, 'evaluated', 9, true, 'eligible_beyond_window'],
            'unsalable match beyond full window' => [true, true, 'evaluated', 9, false, 'eligible_beyond_window'],
            'matches outside unfilled window' => [true, false, 'evaluated', 9, true, 'unsampled_candidate'],
            'matches on empty window recheck' => [true, false, 'no_candidates', 9, true, 'unsampled_candidate'],
        ];
    }

    private function explanation(Catalog $catalog): Explanation
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn('4');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(5)->willReturn($store);
        $visibility = $this->createStub(Visibility::class);
        $visibility->method('getVisibleInCatalogIds')
            ->willReturn([Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH]);

        return new Explanation($catalog, $visibility, $stores);
    }

    private function source(): Product
    {
        $source = $this->createStub(Product::class);
        $source->method('getId')->willReturn('10');
        $source->method('getStoreId')->willReturn('5');
        return $source;
    }

    private function candidate(
        int $id = 20,
        string $sku = 'candidate',
        array $websites = ['4'],
        int $status = Status::STATUS_ENABLED,
        int $visibility = Visibility::VISIBILITY_BOTH,
        array $categories = ['12'],
        array $values = ['finish' => '8']
    ): Product {
        $candidate = $this->createStub(Product::class);
        $candidate->method('getId')->willReturn($id);
        $candidate->method('getSku')->willReturn($sku);
        $candidate->method('getWebsiteIds')->willReturn($websites);
        $candidate->method('getStatus')->willReturn($status);
        $candidate->method('getVisibility')->willReturn($visibility);
        $candidate->method('getCategoryIds')->willReturn($categories);
        $candidate->method('getData')->willReturnCallback(
            static fn (string $key = '') => $key === '' ? $values : ($values[$key] ?? null)
        );
        return $candidate;
    }
}
