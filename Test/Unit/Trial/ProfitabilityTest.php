<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Trial;

use KramKit\AutomaticRelatedProducts\Model\Experiment\Aggregates;
use KramKit\AutomaticRelatedProducts\Model\Experiment\Report as Evaluator;
use KramKit\AutomaticRelatedProducts\Model\Trial\Profitability;
use KramKit\AutomaticRelatedProducts\Model\Trial\Report;
use KramKit\AutomaticRelatedProducts\Model\Trial\Repository;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ProfitabilityTest extends TestCase
{
    public function testComparesAssignedArmsUsingSettledAmountsAndASeparateFixedCost(): void
    {
        $cohort = ['start' => '2026-01-02', 'end' => '2026-02-01'];
        $trials = $this->trial();
        $trials->expects(self::once())->method('moments')->with(7, $cohort)->willReturn([
            'control' => [
                'net_contribution_sum' => '43.0000',
                'net_contribution_squared_sum' => '1849.00000000',
                'revenue_ex_tax' => '80.0000',
                'refunds_ex_tax' => '0.0000',
                'item_cost' => '30.0000',
                'returns_cost' => '0.0000',
                'refunded_orders' => 0,
                'returned_orders' => 0
            ] + $this->counts(),
            'treatment' => [
                'net_contribution_sum' => '50.0000',
                'net_contribution_squared_sum' => '2500.00000000',
                'revenue_ex_tax' => '100.0000',
                'refunds_ex_tax' => '15.0000',
                'item_cost' => '25.0000',
                'returns_cost' => '3.0000',
                'refunded_orders' => 1,
                'returned_orders' => 1
            ] + $this->counts()
        ]);

        $report = $this->service($trials)->run(7, 1, 'default', $cohort, '4');

        $treatment = $report['arms']['treatment'];
        self::assertSame('default', $report['store_code']);
        self::assertSame($cohort, $report['assignment_cohort_utc']);
        self::assertTrue($report['provisional']);
        self::assertSame(0.5, $treatment['exposure_rate']);
        self::assertSame('85.0000', $treatment['financial_totals_for_detailed_orders']['net_revenue_ex_tax']);
        self::assertSame('35.0000', $treatment['financial_totals_for_detailed_orders']['total_order_cost']);
        self::assertSame(1.0, $treatment['returned_order_rate_for_known_status_orders']);
        self::assertSame(1.0, $report['profitability']['refunded_order_rate_change']);
        self::assertSame(1 / 30, $report['profitability']['returned_orders_per_assigned_visitor_change']);
        self::assertSame(7.0, $report['profitability']['incremental_contribution_at_observed_treatment_volume']);
        self::assertSame('insufficient_conversions', $report['profitability']['contribution_interval_status']);
        self::assertSame(3.0, $report['profitability']['break_even_at_observed_treatment_volume'][
            'incremental_contribution_after_fixed_cost'
        ]);
    }

    public function testLegacyOrderContributionRemainsAvailableWithMissingReturnAndCostCoverage(): void
    {
        $trials = $this->trial();
        $trials->expects(self::once())->method('moments')->with(7, ['start' => '2026-01-01', 'end' => '2026-03-01'])
            ->willReturn([
                'control' => [
                    'visitors' => 1,
                    'converted' => 1,
                    'exposed' => 0,
                    'orders' => 1,
                    'net_contribution_sum' => '-12.0000',
                    'net_contribution_squared_sum' => '144.00000000'
                ],
                'treatment' => ['visitors' => 1, 'exposed' => 1]
            ]);

        $report = $this->service($trials)->run(7, 1, 'default', null, '5');

        $control = $report['arms']['control'];
        self::assertSame(-12.0, $control['net_contribution_per_assigned_visitor']);
        self::assertSame(1, $control['orders_missing_financial_details']);
        self::assertSame(1, $control['orders_missing_return_status']);
        self::assertNull($control['financial_totals_for_detailed_orders']['refunds_ex_tax']);
        self::assertNull($control['returned_order_rate_for_known_status_orders']);
        self::assertNull($report['profitability']['incremental_contribution_at_observed_treatment_volume']);
        self::assertNull($report['profitability']['break_even_at_observed_treatment_volume'][
            'incremental_contribution_after_fixed_cost'
        ]);
    }

    public function testRejectsTrialsFromAnotherStoreBeforeReadingAnyOutcomes(): void
    {
        $trials = $this->trial();
        $trials->expects(self::never())->method('moments');
        $this->expectException(LocalizedException::class);
        $this->service($trials)->run(7, 2, 'other', null, null);
    }

    private function trial(): Repository
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('requireTrial')->with(7)->willReturn([
            'store_id' => 1,
            'currency' => 'EUR',
            'control_revision' => 9,
            'treatment_revision' => 10,
            'starts_at' => '2026-01-01 00:00:00',
            'ends_at' => '2026-03-01 00:00:00',
            'treatment_bps' => 5000,
            'attribution_days' => 7,
            'stopped_at' => null,
            'finalized_at' => null
        ]);
        return $repository;
    }

    private function service(Repository $repository): Profitability
    {
        return new Profitability($repository, new Report($repository, new Evaluator(new Aggregates())));
    }

    private function counts(): array
    {
        return [
            'visitors' => 30,
            'exposed' => 15,
            'converted' => 1,
            'orders' => 1,
            'orders_with_financial_details' => 1,
            'orders_with_known_return_status' => 1,
            'fulfillment_cost' => '5.0000',
            'payment_cost' => '2.0000'
        ];
    }
}
