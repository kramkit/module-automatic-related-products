<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Signals;

use KramKit\AutomaticRelatedProducts\Model\Signals\Calculator;
use PHPUnit\Framework\TestCase;

class CalculatorTest extends TestCase
{
    private const AS_OF = 1800000000;

    /**
     * Verify directional confidence, actual support, and whole-basket limits.
     *
     * @return void
     */
    public function testCountsOneOccurrencePerOrderAndOmitsOversizedBaskets(): void
    {
        $baskets = array_map(
            static fn (array $products): array => ['products' => $products, 'created_at' => self::AS_OF],
            [[1, 2, 2], [1, 2], [1, 2], [1, 3], [2], [2], [3], range(1, 13)]
        );
        $calculator = new Calculator();
        $pairs = iterator_to_array($calculator->calculate($baskets, 3, self::AS_OF), false);

        self::assertCount(2, $pairs);
        self::assertSame([1, 2], array_column($pairs, 'source_id'));
        self::assertSame([2, 1], array_column($pairs, 'candidate_id'));
        self::assertSame([3, 3], array_column($pairs, 'orders'));
        self::assertSame([0.75, 0.6], array_column($pairs, 'confidence'));
        self::assertEqualsWithDelta(1.05, $pairs[0]['lift'], 0.000001);
        self::assertEqualsWithDelta(1.05, $pairs[1]['lift'], 0.000001);
        self::assertSame([], iterator_to_array($calculator->calculate($baskets, 4, self::AS_OF), false));
    }

    /**
     * Verify the hard privacy floor even when a lower threshold is passed.
     *
     * @return void
     */
    public function testRejectsLowSupport(): void
    {
        $baskets = array_fill(0, 2, ['products' => [1, 2, 2], 'created_at' => self::AS_OF]);

        self::assertSame([], iterator_to_array((new Calculator())->calculate($baskets, 1, self::AS_OF), false));
    }

    /**
     * Verify that rare products leave the sample size intact and frequent products still need shared orders.
     *
     * @return void
     */
    public function testKeepsAcceptedBasketsInSampleAndRequiresSharedSupport(): void
    {
        $baskets = [
            ['products' => [9, 20, 5, 5], 'created_at' => self::AS_OF],
            ['products' => [9, 20, 5], 'created_at' => self::AS_OF - 45 * 86400],
            ['products' => array_merge([9, 20], range(31, 40)), 'created_at' => self::AS_OF + 86400],
            ['products' => [5], 'created_at' => self::AS_OF],
            ['products' => [91], 'created_at' => self::AS_OF],
        ];
        $pairs = iterator_to_array((new Calculator())->calculate($baskets, 3, self::AS_OF), false);
        $lift = 1 / (3 / 5);
        $score = round(log1p($lift) * 2.5 / 8, 10);

        self::assertSame([
            ['source_id' => 9, 'candidate_id' => 20, 'orders' => 3, 'confidence' => 1.0,
                'lift' => $lift, 'score' => $score],
            ['source_id' => 20, 'candidate_id' => 9, 'orders' => 3, 'confidence' => 1.0,
                'lift' => $lift, 'score' => $score],
        ], $pairs);
    }

    /**
     * Verify that lift and recency affect ranking while exposed metrics remain unweighted.
     *
     * @return void
     */
    public function testRanksByPopularityAndRecencyWithShrunkScores(): void
    {
        $baskets = array_merge(
            array_fill(0, 3, ['products' => [1, 2, 3], 'created_at' => self::AS_OF]),
            array_fill(0, 3, ['products' => [1, 4], 'created_at' => self::AS_OF - 45 * 86400]),
            array_fill(0, 3, ['products' => [2], 'created_at' => self::AS_OF])
        );

        $pairs = iterator_to_array((new Calculator())->calculate($baskets, 3, self::AS_OF), false);
        $source = array_values(array_filter($pairs, static fn (array $pair): bool => $pair['source_id'] === 1));

        self::assertSame([3, 2, 4], array_column($source, 'candidate_id'));
        self::assertSame([3, 3, 3], array_column($source, 'orders'));
        self::assertSame([0.5, 0.5, 0.5], array_column($source, 'confidence'));
        self::assertSame([1.5, 0.75, 1.5], array_column($source, 'lift'));
        self::assertEqualsWithDelta(0.5 * log1p(1.5) * 3 / 8, $source[0]['score'], 0.000001);
        self::assertEqualsWithDelta($source[0]['score'] / 2, $source[2]['score'], 0.000001);
    }

    /**
     * Verify that a large tie returns only the lowest 60 candidate IDs.
     *
     * @return void
     */
    public function testCapsAStableCandidateOrder(): void
    {
        $baskets = [];
        foreach (array_reverse(range(2, 63)) as $candidateId) {
            array_push(
                $baskets,
                ...array_fill(0, 3, ['products' => [$candidateId, 1], 'created_at' => self::AS_OF])
            );
        }

        $pairs = iterator_to_array((new Calculator())->calculate($baskets, 3, self::AS_OF), false);
        $source = array_filter($pairs, static fn (array $pair): bool => $pair['source_id'] === 1);

        self::assertSame(range(2, 61), array_column($source, 'candidate_id'));
    }
}
