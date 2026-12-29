<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\RulePlanner;
use PHPUnit\Framework\TestCase;

class RulePlannerTest extends TestCase
{
    public function testOnlySourceMatchingBandsProtectCategoriesFromUnbandedRules(): void
    {
        $steps = (new RulePlanner())->plan([
            ['source' => '*', 'target' => '7', 'attribute' => 'finish'],
            ['source' => '3', 'target' => '4', 'attribute' => 'fit', 'min_price_percent' => '0'],
            ['source' => '3', 'target' => '5', 'attribute' => '', 'max_price_percent' => '75'],
            ['source' => '7', 'target' => '6', 'attribute' => '', 'min_price_percent' => '50'],
            ['source' => '3', 'target' => '4', 'attribute' => 'fit', 'max_price_percent' => '125'],
        ], [3], [3, 4, 6, 7], ['fit' => null, 'finish' => 8]);

        self::assertSame([4, 5], $steps[0]['price_reserved']);
        self::assertSame('missing_source_option', $steps[1]['status']);
        self::assertSame('no_active_target', $steps[2]['status']);
        self::assertArrayNotHasKey('price_reserved', $steps[4]);
        self::assertSame('125', $steps[4]['max_price_percent']);
        self::assertFalse((new RulePlanner())->compatible($steps[0]['guards'], [4, 7], ['finish' => 8]));
    }

    /**
     * A secondary category must not reopen a disabled compatible-products category.
     *
     * @return void
     */
    public function testInactiveProtectedTargetStaysReserved(): void
    {
        $planner = new RulePlanner();
        $steps = $planner->plan([
            ['source' => '*', 'target' => '7', 'attribute' => ''],
            ['source' => '3', 'target' => '4', 'attribute' => 'fit'],
            ['source' => '3', 'target' => '7', 'attribute' => 'fit']
        ], [3], [3, 7], ['fit' => 5]);
        self::assertSame([4, 7], $steps[0]['reserved']);
        self::assertSame('no_active_target', $steps[1]['status']);
        self::assertFalse($planner->compatible($steps[2]['guards'], [4, 7], ['fit' => 5]));
        self::assertTrue($planner->compatible($steps[2]['guards'], [7], ['fit' => 5]));
    }

    public function testPreservesRuleOrderAndRestrictsCategoriesToActiveStoreScope(): void
    {
        $rules = [
            ['source' => '12', 'target' => '41', 'attribute' => 'finish'],
            ['source' => '*', 'target' => 'same', 'attribute' => ''],
            ['source' => '99', 'target' => '41', 'attribute' => ''],
            ['source' => '41', 'target' => '12', 'attribute' => ''],
            ['source' => '*', 'target' => '99', 'attribute' => ''],
        ];

        $steps = (new RulePlanner())->plan($rules, [12, 99, 14], [14, 41, 12], ['finish' => 7]);

        self::assertSame([1, 2, 3, 4, 5], array_column($steps, 'rule'));
        self::assertSame(
            ['ready', 'ready', 'source_mismatch', 'source_mismatch', 'no_active_target'],
            array_column($steps, 'status')
        );
        self::assertSame([[41], [12, 14], [41], [12], []], array_column($steps, 'category_ids'));
        self::assertSame([7, null, null, null, null], array_column($steps, 'option_id'));
    }

    public function testMarksMissingTargetsAndOptionsAndAllowsAnExplicitStoreTarget(): void
    {
        $rules = [
            ['source' => '*', 'target' => 'same', 'attribute' => 'finish'],
            ['source' => '*', 'target' => '41', 'attribute' => 'finish'],
            ['source' => '*', 'target' => '41', 'attribute' => 'pattern'],
            ['source' => '*', 'target' => '41', 'attribute' => ''],
        ];

        $steps = (new RulePlanner())->plan($rules, [99], [41], ['finish' => null]);

        self::assertSame(
            ['no_active_target', 'missing_source_option', 'unsupported_attribute', 'ready'],
            array_column($steps, 'status')
        );
        self::assertSame([], $steps[0]['category_ids']);
        self::assertSame([41], $steps[3]['category_ids']);
    }
}
