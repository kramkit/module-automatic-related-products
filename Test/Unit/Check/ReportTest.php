<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Check;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Check\CasesInput;
use KramKit\AutomaticRelatedProducts\Model\Check\Report;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ReportTest extends TestCase
{
    public function testEvaluatesCasesInOrderWithBoundedBatchesAndAnExplicitIneligibleResult(): void
    {
        $policy = ['rules' => [['source' => '*', 'target' => 'same', 'attribute' => '']]];
        $products = [];
        $cases = [];
        $first = $this->product('01');
        $products['01'] = $first;
        $cases[] = [
            'label' => 'Accessories', 'source_sku' => '01', 'required_skus' => ['10', '0002'],
            'forbidden_skus' => ['2'], 'first_sku' => '10', 'min_count' => 3
        ];
        $batch = ['01'];
        for ($index = 1; $index <= 8; $index++) {
            $sku = (string) $index;
            $batch[] = $sku;
            $products[$sku] = $this->product($sku);
            $cases[] = ['label' => 'Expected empty ' . $sku, 'source_sku' => $sku, 'expect_empty' => true];
        }
        $cases[] = ['label' => 'Missing forbidden check', 'source_sku' => 'missing', 'forbidden_skus' => ['X']];
        $cases[] = ['label' => 'Exact numeric SKU', 'source_sku' => '01', 'first_sku' => '0002'];
        $cases[] = ['label' => 'Missing empty check', 'source_sku' => 'missing', 'expect_empty' => true];

        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('bySelections');
        $sources->expects(self::exactly(2))->method('bySkus')->willReturnMap([
            [4, array_slice($batch, 0, 8), $policy['rules'], array_slice($products, 0, 8, true)],
            [4, ['8', 'missing'], $policy['rules'], [8 => $products[8]]]
        ]);
        $recommender = $this->createMock(Recommender::class);
        $sharedPage = null;
        $recommender->expects(self::exactly(9))->method('select')->willReturnCallback(
            function (
                Product $source,
                bool $preview,
                array $selectedPolicy,
                array $omit,
                ?PageCache $page
            ) use (
                $policy,
                $first,
                &$sharedPage
            ): Selection {
                self::assertTrue($preview);
                self::assertSame($policy, $selectedPolicy);
                self::assertSame([], $omit);
                if ($source->getSku() === '8') {
                    self::assertNull($page);
                } else {
                    $sharedPage ??= $page;
                    self::assertInstanceOf(PageCache::class, $page);
                    self::assertSame($sharedPage, $page);
                }
                return $source === $first
                    ? new Selection([5 => $this->product('0002'), 10 => $this->product('2')])
                    : new Selection();
            }
        );

        $report = $this->report($sources, $recommender, $policy)->run('default', null, $this->cases($cases));

        self::assertFalse($report['passed']);
        self::assertFalse($report['live_display_enabled']);
        self::assertNull($report['revision_id']);
        self::assertSame(['total' => 12, 'passed' => 9, 'failed' => 3], $report['summary']);
        self::assertSame(array_column($cases, 'label'), array_column($report['cases'], 'label'));
        self::assertSame(['0002', '2'], $report['cases'][0]['selected_skus']);
        self::assertSame([
            ['code' => 'required_skus_missing', 'skus' => ['10']],
            ['code' => 'forbidden_skus_selected', 'skus' => ['2']],
            ['code' => 'first_sku_mismatch', 'expected' => '10', 'actual' => '0002'],
            ['code' => 'min_count_not_met', 'expected' => 3, 'actual' => 2]
        ], $report['cases'][0]['failures']);
        self::assertSame([], $report['cases'][1]['selected_skus']);
        self::assertTrue($report['cases'][1]['passed']);
        self::assertNull($report['cases'][9]['selected_skus']);
        self::assertFalse($report['cases'][9]['passed']);
        self::assertSame([['code' => 'source_ineligible']], $report['cases'][9]['failures']);
        self::assertTrue($report['cases'][10]['passed']);
        self::assertSame([['code' => 'source_ineligible']], $report['cases'][11]['failures']);
    }

    public function testChecksDistinctVariantsAndTheParentInOrderWithoutFallingBack(): void
    {
        $policy = ['rules' => [['source' => '*', 'target' => 'same', 'attribute' => 'finish']]];
        $parent = $this->product('A:B');
        $firstVariant = $this->product('A:B');
        $secondVariant = $this->product('A');
        $numericVariant = $this->product('A:B');
        $cases = [
            ['label' => 'First variant', 'source_sku' => 'A:B', 'selected_sku' => 'C', 'first_sku' => 'FIRST'],
            ['label' => 'Parent', 'source_sku' => 'A:B', 'first_sku' => 'PARENT'],
            ['label' => 'Second variant', 'source_sku' => 'A', 'selected_sku' => 'B:C', 'first_sku' => 'SECOND'],
            ['label' => 'First variant again', 'source_sku' => 'A:B', 'selected_sku' => 'C', 'min_count' => 1],
            ['label' => 'Numeric variant', 'source_sku' => 'A:B', 'selected_sku' => '0', 'min_count' => 1],
            ['label' => 'Missing variant', 'source_sku' => 'A:B', 'selected_sku' => '00', 'expect_empty' => true]
        ];

        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('bySkus');
        $sources->expects(self::once())->method('bySelections')->willReturnCallback(
            static function (
                int $storeId,
                array $pairs,
                array $rules,
                array $plain
            ) use (
                $policy,
                $parent,
                $firstVariant,
                $secondVariant,
                $numericVariant
            ): array {
                self::assertSame(4, $storeId);
                self::assertSame($policy['rules'], $rules);
                self::assertSame([
                    ['sku' => 'A:B', 'selected_sku' => 'C'],
                    ['sku' => 'A', 'selected_sku' => 'B:C'],
                    ['sku' => 'A:B', 'selected_sku' => '0'],
                    ['sku' => 'A:B', 'selected_sku' => '00']
                ], array_values($pairs));
                self::assertSame(['A:B'], array_values($plain));
                return [array_key_first($plain) => $parent] + array_combine(array_slice(array_keys($pairs), 0, 3), [
                    $firstVariant, $secondVariant, $numericVariant
                ]);
            }
        );

        $seen = [];
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::exactly(4))->method('select')->willReturnCallback(
            function (Product $source) use (
                &$seen,
                $parent,
                $firstVariant,
                $secondVariant,
                $numericVariant
            ): Selection {
                $seen[] = $source;
                $sku = match ($source) {
                    $parent => 'PARENT',
                    $firstVariant => 'FIRST',
                    $secondVariant => 'SECOND',
                    $numericVariant => 'NUMERIC'
                };
                return new Selection([$this->product($sku)]);
            }
        );

        $report = $this->report($sources, $recommender, $policy, 6)->run('default', 6, $this->cases($cases));

        self::assertSame([$firstVariant, $parent, $secondVariant, $numericVariant], $seen);
        self::assertSame(['total' => 6, 'passed' => 5, 'failed' => 1], $report['summary']);
        self::assertSame(array_column($cases, 'label'), array_column($report['cases'], 'label'));
        self::assertSame(['C', 'B:C', 'C', '0', '00'], array_column($report['cases'], 'selected_sku'));
        self::assertSame([['FIRST'], ['PARENT'], ['SECOND'], ['FIRST'], ['NUMERIC'], null], array_column(
            $report['cases'],
            'selected_skus'
        ));
        self::assertSame([
            'label' => 'Parent',
            'source_sku' => 'A:B',
            'passed' => true,
            'selected_skus' => ['PARENT'],
            'failures' => []
        ], $report['cases'][1]);
        self::assertSame([['code' => 'source_ineligible']], $report['cases'][5]['failures']);
    }

    public function testLoadsSourceAttributesAndSelectsUnderTheSavedPolicyEvenWhenDisplayIsOff(): void
    {
        $policy = ['rules' => [['source' => '*', 'target' => 'same', 'attribute' => 'finish']]];
        $product = $this->product('7');
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('bySkus')->with(4, ['7'], $policy['rules'])
            ->willReturn([7 => $product]);
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::once())->method('select')->with($product, true, $policy)
            ->willReturn(new Selection([$this->product('9')]));

        $report = $this->report($sources, $recommender, $policy, 6)->run('default', 6, $this->cases([
            ['label' => 'Draft first result', 'source_sku' => '7', 'first_sku' => '9'],
            ['label' => 'Draft stays empty', 'source_sku' => '7', 'expect_empty' => true]
        ]));

        self::assertSame(6, $report['revision_id']);
        self::assertFalse($report['live_display_enabled']);
        self::assertTrue($report['cases'][0]['passed']);
        self::assertSame([['code' => 'expected_empty', 'actual' => 1]], $report['cases'][1]['failures']);
    }

    public function testRestoresEmulationWhenCatalogLookupFails(): void
    {
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('bySkus')->willThrowException(
            new LocalizedException(__('Catalog unavailable.'))
        );
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::never())->method('select');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Catalog unavailable.');
        $this->report($sources, $recommender, ['rules' => []])->run('default', null, $this->cases([
            ['label' => 'Boundary check', 'source_sku' => '42', 'expect_empty' => true]
        ]));
    }

    private function report(
        StorefrontProducts $sources,
        Recommender $recommender,
        array $policy,
        ?int $revisionId = null
    ): Report {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('4');
        $store->method('getCode')->willReturn('default');
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with('default')->willReturn($store);
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_FRONTEND)->willReturnCallback(
            static fn (string $area, callable $action): array => $action()
        );
        $emulation = $this->createMock(Emulation::class);
        $emulation->expects(self::once())->method('startEnvironmentEmulation')->with(4, Area::AREA_FRONTEND, true);
        $emulation->expects(self::once())->method('stopEnvironmentEmulation');
        $settings = $this->createMock(Settings::class);
        $settings->method('isEnabled')->willReturn(false);
        $policies = $this->createMock(Repository::class);
        if ($revisionId === null) {
            $settings->expects(self::once())->method('policy')->with(4)->willReturn($policy);
            $policies->expects(self::never())->method('get');
        } else {
            $settings->expects(self::never())->method('policy');
            $policies->expects(self::once())->method('get')->with(4, $revisionId)->willReturn(['policy' => $policy]);
        }
        return new Report($state, $stores, $emulation, $settings, $policies, $sources, $recommender);
    }

    private function cases(array $cases): array
    {
        return (new CasesInput())->decode(json_encode(['cases' => $cases], JSON_THROW_ON_ERROR));
    }

    private function product(string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn($sku);
        return $product;
    }
}
