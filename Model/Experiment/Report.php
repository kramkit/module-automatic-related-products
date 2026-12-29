<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Experiment;

class Report
{
    private const MIN_VISITORS = 30;
    private const MIN_CONVERSIONS_FOR_CONTRIBUTION = 10;
    private const MIN_EXPECTED_ASSIGNMENTS = 5.0;
    private const SRM_CRITICAL_VALUE = 10.8275661707;
    private const INTERVAL_MULTIPLIER = 1.95996398454;

    /**
     * @param Aggregates $aggregates
     */
    public function __construct(private readonly Aggregates $aggregates)
    {
    }

    /**
     * Evaluate a fixed-period experiment from visitor-level aggregates.
     *
     * @param string $json
     * @return array
     */
    public function run(string $json): array
    {
        $data = $this->aggregates->decode($json);
        $control = $data['control'];
        $treatment = $data['treatment'];
        $ratio = $this->sampleRatio(
            $control['visitors'],
            $treatment['visitors'],
            $data['planned_treatment_basis_points']
        );
        $status = match (true) {
            min($control['visitors'], $treatment['visitors']) < self::MIN_VISITORS => 'insufficient_visitors',
            $ratio['status'] === 'mismatch' => 'sample_ratio_mismatch',
            $ratio['status'] === 'insufficient_expected_assignments' => 'sample_ratio_unavailable',
            default => 'estimated'
        };
        return [
            'currency' => $data['currency'],
            'period' => $data['period'],
            'sample_ratio' => $ratio,
            'conversion_rate' => $this->conversion($control, $treatment, $status),
            'net_contribution_per_visitor' => $this->contribution($control, $treatment, $status)
        ];
    }

    /**
     * Compare observed visitor counts with the preassigned split using Pearson's chi-squared statistic.
     *
     * @param int $control
     * @param int $treatment
     * @param int $basisPoints
     * @return array
     */
    private function sampleRatio(int $control, int $treatment, int $basisPoints): array
    {
        $total = $control + $treatment;
        $expectedControl = $total * (10000 - $basisPoints) / 10000.0;
        $expectedTreatment = $total * $basisPoints / 10000.0;
        $statistic = null;
        if (min($expectedControl, $expectedTreatment) >= self::MIN_EXPECTED_ASSIGNMENTS) {
            $difference = $treatment - $expectedTreatment;
            $statistic = $difference ** 2 / $expectedControl + $difference ** 2 / $expectedTreatment;
        }
        return [
            'planned_treatment_basis_points' => $basisPoints,
            'control_visitors' => $control,
            'treatment_visitors' => $treatment,
            'chi_squared' => $statistic,
            'status' => match (true) {
                $statistic === null => 'insufficient_expected_assignments',
                $statistic > self::SRM_CRITICAL_VALUE => 'mismatch',
                default => 'no_mismatch_detected'
            }
        ];
    }

    /**
     * Estimate the difference in proportions and its Newcombe interval from Wilson score limits.
     *
     * @param array $control
     * @param array $treatment
     * @param string $status
     * @return array
     */
    private function conversion(array $control, array $treatment, string $status): array
    {
        if ($status === 'insufficient_visitors') {
            return $this->metric(null, null, $status, null);
        }
        $before = $control['converted'] / $control['visitors'];
        $after = $treatment['converted'] / $treatment['visitors'];
        $interval = null;
        if ($status === 'estimated') {
            [$controlLower, $controlUpper] = $this->wilson($before, $control['visitors']);
            [$treatmentLower, $treatmentUpper] = $this->wilson($after, $treatment['visitors']);
            $difference = $after - $before;
            $interval = [
                'lower' => $difference - hypot($after - $treatmentLower, $controlUpper - $before),
                'upper' => $difference + hypot($treatmentUpper - $after, $before - $controlLower)
            ];
        }
        return $this->metric($before, $after, $status, $interval);
    }

    /**
     * Calculate the Wilson score limits for one proportion.
     *
     * @param float $rate
     * @param int $visitors
     * @return array
     */
    private function wilson(float $rate, int $visitors): array
    {
        $adjustment = self::INTERVAL_MULTIPLIER ** 2 / $visitors;
        $center = $rate + $adjustment / 2;
        $halfWidth = self::INTERVAL_MULTIPLIER * sqrt(($rate * (1 - $rate) + $adjustment / 4) / $visitors);
        return [
            max(0.0, ($center - $halfWidth) / (1 + $adjustment)),
            min(1.0, ($center + $halfWidth) / (1 + $adjustment))
        ];
    }

    /**
     * Estimate the difference in means with independent per-arm variances and a normal approximation.
     *
     * @param array $control
     * @param array $treatment
     * @param string $status
     * @return array
     */
    private function contribution(array $control, array $treatment, string $status): array
    {
        if ($status === 'insufficient_visitors') {
            return $this->metric(null, null, $status, null);
        }
        $before = $control['net_contribution_sum'] / $control['visitors'];
        $after = $treatment['net_contribution_sum'] / $treatment['visitors'];
        if ($status !== 'estimated') {
            return $this->metric($before, $after, $status, null);
        }
        if (min($control['converted'], $treatment['converted']) < self::MIN_CONVERSIONS_FOR_CONTRIBUTION) {
            return $this->metric($before, $after, 'insufficient_conversions', null);
        }
        $variance = $control['net_contribution_variance'] / $control['visitors']
            + $treatment['net_contribution_variance'] / $treatment['visitors'];
        if ($variance === 0.0) {
            return $this->metric($before, $after, 'zero_observed_variance', null);
        }
        $halfWidth = self::INTERVAL_MULTIPLIER * sqrt($variance);
        $difference = $after - $before;
        return $this->metric($before, $after, $status, [
            'lower' => $difference - $halfWidth,
            'upper' => $difference + $halfWidth
        ]);
    }

    /**
     * Normalize the report shape for available and suppressed estimates.
     *
     * @param float|null $control
     * @param float|null $treatment
     * @param string $status
     * @param array|null $interval
     * @return array
     */
    private function metric(?float $control, ?float $treatment, string $status, ?array $interval): array
    {
        return [
            'control' => $control,
            'treatment' => $treatment,
            'absolute_change' => $control === null || $treatment === null ? null : $treatment - $control,
            'interval_95' => $interval,
            'interval_status' => $status
        ];
    }
}
