<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Signals;

class Calculator
{
    public const MAX_CANDIDATES = 60;
    private const HALF_LIFE = 45 * 86400;
    private const PRIOR_ORDERS = 5;

    /**
     * Index products by basket to count every pair without holding a complete pair matrix in memory.
     *
     * @param iterable $baskets Baskets with product IDs and UTC creation timestamps
     * @param int $minOrders
     * @param int $asOf
     * @return iterable
     */
    public function calculate(iterable $baskets, int $minOrders, int $asOf): iterable
    {
        $minOrders = max(Config::MIN_ORDERS, $minOrders);
        $productsByBasket = [];
        $weightByBasket = [];
        $productOrders = [];
        foreach ($baskets as $basket) {
            $products = array_values(array_unique($basket['products']));
            if (!$products || count($products) > BasketReader::MAX_PRODUCTS) {
                continue;
            }

            $productsByBasket[] = $products;
            $weightByBasket[] = 2 ** (-max(0, $asOf - $basket['created_at']) / self::HALF_LIFE);
            foreach ($products as $productId) {
                $productOrders[$productId] = ($productOrders[$productId] ?? 0) + 1;
            }
        }

        $basketsByProduct = [];
        foreach ($productOrders as $productId => $orders) {
            if ($orders >= $minOrders) {
                $basketsByProduct[$productId] = [];
            }
        }
        unset($productOrders);

        // Keep every accepted basket in the sample, even if all of its products fall below the threshold.
        $sampleSize = count($productsByBasket);
        for ($basketId = 0; $basketId < $sampleSize; $basketId++) {
            $eligibleProducts = [];
            foreach ($productsByBasket[$basketId] as $productId) {
                if (isset($basketsByProduct[$productId])) {
                    $eligibleProducts[] = $productId;
                    $basketsByProduct[$productId][] = $basketId;
                }
            }
            $productsByBasket[$basketId] = $eligibleProducts;
        }

        return $this->rank($productsByBasket, $weightByBasket, $basketsByProduct, $minOrders);
    }

    /**
     * Compute directional metrics and retain the highest-ranking pairs for each source.
     *
     * @param list<list<int>> $productsByBasket
     * @param list<float> $weightByBasket
     * @param array $basketsByProduct
     * @param int $minOrders
     * @return iterable
     */
    private function rank(
        array $productsByBasket,
        array $weightByBasket,
        array $basketsByProduct,
        int $minOrders
    ): iterable {
        $sampleSize = count($productsByBasket);
        foreach ($basketsByProduct as $sourceId => $basketIds) {
            $sourceOrders = count($basketIds);
            $support = [];
            $weight = [];
            foreach ($basketIds as $basketId) {
                $basketWeight = $weightByBasket[$basketId];
                foreach ($productsByBasket[$basketId] as $candidateId) {
                    if ($candidateId !== $sourceId) {
                        $support[$candidateId] = ($support[$candidateId] ?? 0) + 1;
                        $weight[$candidateId] = ($weight[$candidateId] ?? 0.0) + $basketWeight;
                    }
                }
            }

            $ranked = $this->metrics(
                $sourceId,
                $sourceOrders,
                $sampleSize,
                $support,
                $weight,
                $basketsByProduct,
                $minOrders
            );
            yield from array_slice($ranked, 0, self::MAX_CANDIDATES);
        }
    }

    /**
     * Score qualified pairs using confidence, lift, recency, and a five-order shrinkage prior.
     *
     * @param int $sourceId
     * @param int $sourceOrders
     * @param int $sampleSize
     * @param array $support
     * @param array $weight
     * @param array $basketsByProduct
     * @param int $minOrders
     * @return list<array{source_id: int, candidate_id: int, orders: int, confidence: float, lift: float, score: float}>
     */
    private function metrics(
        int $sourceId,
        int $sourceOrders,
        int $sampleSize,
        array $support,
        array $weight,
        array $basketsByProduct,
        int $minOrders
    ): array {
        $ranked = [];
        foreach ($support as $candidateId => $orders) {
            if ($orders < $minOrders) {
                continue;
            }

            $confidence = (float) $orders / $sourceOrders;
            $lift = $confidence / (count($basketsByProduct[$candidateId]) / $sampleSize);
            $score = $confidence * log1p($lift) * $weight[$candidateId] / ($orders + self::PRIOR_ORDERS);
            $ranked[] = [
                'source_id' => $sourceId,
                'candidate_id' => $candidateId,
                'orders' => $orders,
                'confidence' => $confidence,
                'lift' => $lift,
                'score' => round($score, 10),
            ];
        }

        usort($ranked, static fn (array $left, array $right): int =>
            ($right['score'] <=> $left['score'])
            ?: ($right['orders'] <=> $left['orders'])
            ?: ($left['candidate_id'] <=> $right['candidate_id']));
        return $ranked;
    }
}
