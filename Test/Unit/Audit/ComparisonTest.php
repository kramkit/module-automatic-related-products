<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\Comparison;
use KramKit\AutomaticRelatedProducts\Model\Audit\SourceProducts;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class ComparisonTest extends TestCase
{
    public function testComparesOrderedSelectionsAndReservesLookaheadForTheNextPage(): void
    {
        $source = $this->product(17, 'Größe');
        $next = $this->product(26, 'next');
        $policy = ['rules' => [['source' => '8', 'target' => '9', 'attribute' => 'finish']]];
        $sources = $this->createMock(SourceProducts::class);
        $sources->expects(self::once())->method('load')->with(4, 8, $policy, 13, 2)->willReturn([$source, $next]);
        $recommender = $this->createMock(Recommender::class);
        $before = new Selection(
            [$this->product(3, 'keep'), $this->product(4, 'lose')],
            [[
                'rule' => 1,
                'status' => 'evaluated',
                'decisions' => [['reason' => 'selected'], ['reason' => 'selected']]
            ]]
        );
        $after = new Selection(
            [$this->product(5, 'gained'), $this->product(3, 'keep')],
            [
                ['rule' => 1, 'status' => 'missing_source_option'],
                [
                    'rule' => 2,
                    'status' => 'evaluated',
                    'window_full' => true,
                    'decisions' => [['reason' => 'not_salable'], ['reason' => 'selected']]
                ]
            ]
        );
        $recommender->expects(self::exactly(2))->method('select')
            ->with($source, true)
            ->willReturnCallback(
                static fn (Product $product, bool $preview, ?array $revision = null): Selection =>
                    $revision === $policy ? $after : $before
            );

        self::assertSame([
            'rows' => [[
                'product_id' => 17,
                'sku' => 'Größe',
                'before' => ['keep', 'lose'],
                'after' => ['gained', 'keep'],
                'gained' => ['gained'],
                'lost' => ['lose'],
                'reasons' => [
                    'before:rule:1:evaluated',
                    'before:rule:1:selected',
                    'after:rule:1:missing_source_option',
                    'after:rule:2:evaluated',
                    'after:rule:2:window_full',
                    'after:rule:2:not_salable',
                    'after:rule:2:selected'
                ]
            ]],
            'next' => 17
        ], (new Comparison($sources, $recommender))->page(4, 8, $policy, 13, 1));
    }

    public function testEvaluatesSavedSettingsOnceAndCompletesWithoutAnExtraEmptyPage(): void
    {
        $source = $this->product(17, 'source');
        $sources = $this->createMock(SourceProducts::class);
        $sources->expects(self::once())->method('load')->with(4, 8, null, 0, 2)->willReturn([$source]);
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::once())->method('select')->with($source, true)->willReturn(new Selection());

        self::assertSame([
            'rows' => [[
                'product_id' => 17,
                'sku' => 'source',
                'before' => [],
                'after' => [],
                'gained' => [],
                'lost' => [],
                'reasons' => ['before:no_steps']
            ]],
            'next' => null
        ], (new Comparison($sources, $recommender))->page(4, 8, null, 0, 1));
    }

    private function product(int $id, string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn((string) $id);
        $product->method('getSku')->willReturn($sku);
        return $product;
    }
}
