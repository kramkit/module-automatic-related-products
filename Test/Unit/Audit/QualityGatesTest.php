<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\Coverage;
use KramKit\AutomaticRelatedProducts\Model\Audit\QualityGates;
use PHPUnit\Framework\TestCase;

class QualityGatesTest extends TestCase
{
    public function testStableOverallCoverageCannotMaskSourcesThatLoseEveryRecommendation(): void
    {
        $coverage = new Coverage();
        $coverage->add([
            ['before' => ['A'], 'after' => [], 'gained' => [], 'lost' => ['A'], 'reasons' => []]
        ]);
        $coverage->add([
            ['before' => [], 'after' => ['B', 'C'], 'gained' => ['B', 'C'], 'lost' => [], 'reasons' => []]
        ]);
        $summary = $coverage->summary(2, 4);
        self::assertSame(1, $summary['newly_empty']);
        self::assertSame(1, $summary['newly_covered']);
        self::assertSame($summary['before_covered'], $summary['after_covered']);
        self::assertSame(25.0, $summary['before_fill_rate_percent']);
        self::assertSame(25.0, $summary['after_fill_rate_percent']);
        $report = ['summary' => $summary, 'complete' => true];
        $gates = new QualityGates();
        self::assertTrue($gates->evaluate($report, 50, 1, true, 25, 1)['passed']);
        $result = $gates->evaluate($report, 50, 1, true, 25, 0);
        self::assertFalse($result['passed']);
        self::assertSame(0, $result['max_newly_empty']);
        self::assertSame([
            ['code' => 'newly_empty_above_maximum', 'expected' => 0, 'actual' => 1]
        ], $result['violations']);
    }

    public function testPassesWhenCoverageAndLossEqualTheirThresholds(): void
    {
        $report = [
            'summary' => ['sources' => 8, 'after_covered' => 7, 'recommendations_lost' => 2],
            'complete' => true
        ];
        $result = (new QualityGates())->evaluate($report, 87.5, 2, true);

        self::assertSame([
            'passed' => true,
            'min_coverage_percent' => 87.5,
            'max_lost' => 2,
            'require_complete' => true,
            'coverage_percent' => 87.5,
            'violations' => []
        ], $result);
    }

    public function testReportsAllMissedThresholdsAndAnIncompleteScan(): void
    {
        $report = [
            'summary' => ['sources' => 8, 'after_covered' => 4, 'recommendations_lost' => 2],
            'complete' => false
        ];
        $result = (new QualityGates())->evaluate($report, 87.5, 1, true);

        self::assertFalse($result['passed']);
        self::assertSame([
            ['code' => 'coverage_below_minimum', 'expected' => 87.5, 'actual' => 50.0],
            ['code' => 'lost_above_maximum', 'expected' => 1, 'actual' => 2],
            ['code' => 'incomplete_scan', 'expected' => true, 'actual' => false]
        ], $result['violations']);
    }

    public function testEmptyPopulationFailsWithOnlyALossThreshold(): void
    {
        $report = [
            'summary' => ['sources' => 0, 'after_covered' => 0, 'recommendations_lost' => 0],
            'complete' => true
        ];
        $result = (new QualityGates())->evaluate($report, null, 0, false);

        self::assertFalse($result['passed']);
        self::assertNull($result['coverage_percent']);
        self::assertSame([['code' => 'empty_population', 'expected' => 1, 'actual' => 0]], $result['violations']);
    }

    public function testCoverageUsesTheUnroundedRateAcrossTheAuditedSlice(): void
    {
        $report = [
            'summary' => ['sources' => 3, 'after_covered' => 2, 'recommendations_lost' => 0],
            'complete' => false
        ];
        $gates = new QualityGates();

        self::assertTrue($gates->evaluate($report, 66.6666, null, false)['passed']);
        $result = $gates->evaluate($report, 66.6667, null, false);
        self::assertFalse($result['passed']);
        self::assertSame('coverage_below_minimum', $result['violations'][0]['code']);
    }

    public function testFullCoverageCanStillMissTheFillRateThreshold(): void
    {
        $rate = 200.0 / 3;
        $report = [
            'complete' => true,
            'summary' => [
                'sources' => 1,
                'after_covered' => 1,
                'recommendations_lost' => 0,
                'after_fill_rate_percent' => $rate
            ]
        ];
        $gates = new QualityGates();

        self::assertTrue($gates->evaluate($report, 100.0, 0, true, $rate)['passed']);
        $result = $gates->evaluate($report, 100.0, 0, true, 66.6667);
        self::assertFalse($result['passed']);
        self::assertSame(66.6667, $result['min_fill_rate_percent']);
        self::assertSame($rate, $result['fill_rate_percent']);
        self::assertSame([
            ['code' => 'fill_rate_below_minimum', 'expected' => 66.6667, 'actual' => $rate]
        ], $result['violations']);
    }
}
