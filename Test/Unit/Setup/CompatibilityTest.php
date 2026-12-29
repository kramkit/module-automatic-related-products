<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Setup;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Setup\Compatibility;
use KramKit\AutomaticRelatedProducts\Model\Setup\Samples;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use PHPUnit\Framework\TestCase;

class CompatibilityTest extends TestCase
{
    public function testSuggestsOnlySharedSalableOptionsFromOnePairOfSamples(): void
    {
        $source = [
            1 => ['sku' => 'A', 'options' => ['series' => 1, 'finish' => 3]],
            2 => ['sku' => 'B', 'options' => ['series' => 1, 'finish' => 4]]
        ];
        $target = [
            3 => ['sku' => 'C', 'options' => ['series' => 1, 'finish' => 3]],
            4 => ['sku' => 'D', 'options' => ['series' => 1, 'finish' => 4]]
        ];
        $samples = $this->createMock(Samples::class);
        $samples->expects(self::exactly(2))->method('read')->willReturnCallback(
            static fn (int $storeId, int $category): array => [
                'products' => $category === 9 ? $source : $target,
                'assignments' => 2,
                'truncated' => false
            ]
        );
        $samples->expects(self::once())->method('salable')->willReturn(['C' => true, 'D' => false]);
        $result = $this->compatibility($samples)->suggest(2, 9, 10, ['finish', 'series', 'deleted']);
        self::assertSame(['series', 'finish'], array_column($result, 'attribute'));
        self::assertSame([2, 1], array_column($result, 'matched'));
        self::assertSame(['source' => 'A', 'target' => 'C', 'option' => 1], $result[0]['example']);
    }

    public function testReportsMissingOptionsNoFitAndUnsellableMatchesWithSkuExamples(): void
    {
        $source = [
            1 => $this->product('Missing', null),
            2 => $this->product('Incorrect-option', 3),
            3 => $this->product('Sold-out-fit', 4),
            4 => $this->product('Café-01', 5)
        ];
        $target = [
            4 => $this->product('Café-01', 5),
            5 => $this->product('Missing-target', null),
            6 => $this->product('Out-of-stock', 4),
            7 => $this->product('Pièce-02', 5)
        ];
        $samples = $this->createMock(Samples::class);
        $samples->expects(self::exactly(2))->method('read')->willReturnCallback(
            static fn (int $storeId, int $category): array => [
                'products' => $category === 9 ? $source : $target,
                'assignments' => $category === 9 ? 100 : count($target),
                'truncated' => $category === 9
            ]
        );
        $samples->expects(self::once())->method('salable')->with(2, $target)
            ->willReturn(['Café-01' => true, 'Pièce-02' => true]);
        $rules = [
            ['source' => '*', 'target' => '10', 'attribute' => 'series'],
            ['source' => '9', 'target' => '10', 'attribute' => 'series']
        ];
        $reports = $this->compatibility($samples)->inspect(2, $rules, 9);
        self::assertSame(['assignments' => 100, 'products' => 4, 'truncated' => true], $reports[0]['source_sample']);
        self::assertSame(
            [
                'target_missing' => ['count' => 1, 'examples' => [['sku' => 'Missing-target', 'option' => 0]]],
                'source_missing' => ['count' => 1, 'examples' => [['sku' => 'Missing', 'option' => 0]]],
                'no_other_match' => ['count' => 1, 'examples' => [['sku' => 'Incorrect-option', 'option' => 3]]],
                'no_salable_match' => ['count' => 1, 'examples' => [['sku' => 'Sold-out-fit', 'option' => 4]]]
            ],
            $reports[0]['issues']
        );
        self::assertSame($reports[0]['issues'], $reports[1]['issues']);
        self::assertSame([['source' => 'Café-01', 'target' => 'Pièce-02', 'option' => 5]], $reports[0]['matches']);
    }

    public function testDiagnosesBrokenScopeAndAttributeWithoutReadingProducts(): void
    {
        $samples = $this->createMock(Samples::class);
        $samples->expects(self::never())->method('read');
        $samples->expects(self::never())->method('salable');
        $report = $this->compatibility($samples)->inspect(
            2,
            [['source' => '100', 'target' => '150', 'attribute' => 'deleted_dropdown']],
            0
        )[0];
        self::assertSame(['invalid_source', 'invalid_target', 'unsupported_attribute'], array_keys($report['issues']));
    }

    private function compatibility(Samples $samples): Compatibility
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('activeCategories')->willReturnCallback(
            static fn (int $store, array $scoped): array => array_values(array_intersect($scoped, [9, 10]))
        );
        $attributes = $this->createStub(SourceAttributes::class);
        $attributes->method('forRules')->willReturnCallback(
            static fn (array $rules): array => array_values(array_unique(array_intersect(
                array_column($rules, 'attribute'),
                ['series', 'finish']
            )))
        );
        return new Compatibility($catalog, $attributes, $samples);
    }

    private function product(string $sku, ?int $option): array
    {
        return ['sku' => $sku, 'options' => ['series' => $option]];
    }
}
