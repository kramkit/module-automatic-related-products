<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

class QualityGates
{
    /**
     * Evaluate all requested thresholds against the audited population.
     *
     * @param array $report
     * @param float|null $minCoverage
     * @param int|null $maxLost
     * @param bool $requireComplete
     * @param float|null $minFillRate
     * @param int|null $maxNewlyEmpty
     * @return array
     */
    public function evaluate(
        array $report,
        ?float $minCoverage,
        ?int $maxLost,
        bool $requireComplete,
        ?float $minFillRate = null,
        ?int $maxNewlyEmpty = null
    ): array {
        $sources = $report['summary']['sources'];
        $lost = $report['summary']['recommendations_lost'];
        $coverage = $sources === 0 ? null : 100.0 * $report['summary']['after_covered'] / $sources;
        $fillRate = $minFillRate === null || $sources === 0 ? null : $report['summary']['after_fill_rate_percent'];

        $violations = [];
        if ($sources === 0) {
            $violations[] = ['code' => 'empty_population', 'expected' => 1, 'actual' => $sources];
        } elseif ($minCoverage !== null && $coverage < $minCoverage) {
            $violations[] = ['code' => 'coverage_below_minimum', 'expected' => $minCoverage, 'actual' => $coverage];
        }
        if ($fillRate !== null && $minFillRate !== null && $fillRate < $minFillRate) {
            $violations[] = ['code' => 'fill_rate_below_minimum', 'expected' => $minFillRate, 'actual' => $fillRate];
        }
        if ($maxLost !== null && $lost > $maxLost) {
            $violations[] = ['code' => 'lost_above_maximum', 'expected' => $maxLost, 'actual' => $lost];
        }
        if ($maxNewlyEmpty !== null && $report['summary']['newly_empty'] > $maxNewlyEmpty) {
            $violations[] = [
                'code' => 'newly_empty_above_maximum',
                'expected' => $maxNewlyEmpty,
                'actual' => $report['summary']['newly_empty']
            ];
        }
        if ($requireComplete && !$report['complete']) {
            $violations[] = ['code' => 'incomplete_scan', 'expected' => true, 'actual' => false];
        }

        $result = [
            'passed' => !$violations,
            'min_coverage_percent' => $minCoverage,
            'max_lost' => $maxLost,
            'require_complete' => $requireComplete,
            'coverage_percent' => $coverage,
            'violations' => $violations
        ];
        if ($minFillRate !== null) {
            $result['min_fill_rate_percent'] = $minFillRate;
            $result['fill_rate_percent'] = $fillRate;
        }
        if ($maxNewlyEmpty !== null) {
            $result['max_newly_empty'] = $maxNewlyEmpty;
        }
        return $result;
    }
}
