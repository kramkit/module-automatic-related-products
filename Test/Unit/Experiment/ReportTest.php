<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Experiment;

use KramKit\AutomaticRelatedProducts\Model\Experiment\Aggregates;
use KramKit\AutomaticRelatedProducts\Model\Experiment\Report;
use PHPUnit\Framework\TestCase;

class ReportTest extends TestCase
{
    public function testReportsAbsoluteChangesWithIndependentArmUncertainty(): void
    {
        $report = $this->evaluate([100, 20, 200, 2000], [100, 30, 360, 4320]);

        self::assertSame('no_mismatch_detected', $report['sample_ratio']['status']);
        self::assertSame(0.0, $report['sample_ratio']['chi_squared']);
        $conversion = $report['conversion_rate'];
        self::assertSame('estimated', $conversion['interval_status']);
        self::assertEqualsWithDelta(0.10, $conversion['absolute_change'], 1e-12);
        self::assertEqualsWithDelta(-0.020249362153, $conversion['interval_95']['lower'], 1e-10);
        self::assertEqualsWithDelta(0.216734354018, $conversion['interval_95']['upper'], 1e-10);
        $contribution = $report['net_contribution_per_visitor'];
        self::assertSame('estimated', $contribution['interval_status']);
        self::assertSame(2.0, $contribution['control']);
        self::assertSame(3.6, $contribution['treatment']);
        self::assertEqualsWithDelta(1.6, $contribution['absolute_change'], 1e-12);
        self::assertEqualsWithDelta(0.260510213714, $contribution['interval_95']['lower'], 1e-10);
        self::assertEqualsWithDelta(2.939489786286, $contribution['interval_95']['upper'], 1e-10);
    }

    public function testUsesThePlannedSplitAndRetainsDescriptiveChangesDuringMismatch(): void
    {
        $control = [120, 20, 200, 2000];
        $treatment = [40, 20, -200, 2000];
        $planned = $this->evaluate($control, $treatment, 2500);
        self::assertSame('no_mismatch_detected', $planned['sample_ratio']['status']);

        $mismatch = $this->evaluate($control, $treatment);
        self::assertSame('mismatch', $mismatch['sample_ratio']['status']);
        self::assertSame(40.0, $mismatch['sample_ratio']['chi_squared']);
        self::assertSame('sample_ratio_mismatch', $mismatch['conversion_rate']['interval_status']);
        self::assertNull($mismatch['conversion_rate']['interval_95']);
        self::assertSame(-5.0, $mismatch['net_contribution_per_visitor']['treatment']);
        self::assertEqualsWithDelta(
            -20 / 3,
            $mismatch['net_contribution_per_visitor']['absolute_change'],
            1e-12
        );
        self::assertNull($mismatch['net_contribution_per_visitor']['interval_95']);
    }

    public function testSuppressesEstimatesWhenAnArmIsTooSmall(): void
    {
        $report = $this->evaluate([0, 0, 0, 0], [60, 10, 100, 1000]);

        self::assertSame('mismatch', $report['sample_ratio']['status']);
        foreach (['conversion_rate', 'net_contribution_per_visitor'] as $metric) {
            self::assertSame('insufficient_visitors', $report[$metric]['interval_status']);
            self::assertNull($report[$metric]['control']);
            self::assertNull($report[$metric]['treatment']);
            self::assertNull($report[$metric]['absolute_change']);
            self::assertNull($report[$metric]['interval_95']);
        }
    }

    public function testWithholdsIntervalsWhenTheSampleRatioCannotBeChecked(): void
    {
        $arm = [30, 20, 200, 2000];
        $report = $this->evaluate($arm, $arm, 1);

        self::assertSame('insufficient_expected_assignments', $report['sample_ratio']['status']);
        self::assertNull($report['sample_ratio']['chi_squared']);
        self::assertSame('sample_ratio_unavailable', $report['conversion_rate']['interval_status']);
        self::assertNull($report['conversion_rate']['interval_95']);
    }

    public function testRareConversionsAndZeroObservedVarianceHaveDifferentGuards(): void
    {
        $emptyOutcomes = [100, 0, 0, 0];
        $rare = $this->evaluate($emptyOutcomes, $emptyOutcomes);
        self::assertSame('insufficient_conversions', $rare['net_contribution_per_visitor']['interval_status']);
        self::assertNull($rare['net_contribution_per_visitor']['interval_95']);
        self::assertLessThan(0, $rare['conversion_rate']['interval_95']['lower']);
        self::assertGreaterThan(0, $rare['conversion_rate']['interval_95']['upper']);

        $constant = $this->evaluate([40, 40, 200, 1000], [40, 40, 240, 1440]);
        self::assertSame('zero_observed_variance', $constant['net_contribution_per_visitor']['interval_status']);
        self::assertSame(1.0, $constant['net_contribution_per_visitor']['absolute_change']);
        self::assertNull($constant['net_contribution_per_visitor']['interval_95']);
    }

    private function evaluate(array $control, array $treatment, int $basisPoints = 5000): array
    {
        $fields = ['visitors', 'converted', 'net_contribution_sum', 'net_contribution_squared_sum'];
        return (new Report(new Aggregates()))->run(json_encode([
            'currency' => 'EUR',
            'period' => ['start' => '2026-08-01', 'end' => '2026-09-01'],
            'planned_treatment_basis_points' => $basisPoints,
            'control' => array_combine($fields, $control),
            'treatment' => array_combine($fields, $treatment)
        ], JSON_THROW_ON_ERROR));
    }
}
