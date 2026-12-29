<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

class PriceBand
{
    // Magento stores six decimals. Multiplying by a percentage with two decimals adds four more.
    public const SCALE = 10;

    /**
     * Accept only a nonnegative Magento price with at most six decimal places.
     *
     * @param mixed $value
     * @return string|null
     */
    public function decimal(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[0-9]+(?:\.[0-9]{1,6})?\z/', (string) $value)
            ? (string) $value : null;
    }

    /**
     * Check whether the normalized rule defines either bound.
     *
     * @param array $rule
     * @return bool
     */
    public function configured(array $rule): bool
    {
        return isset($rule['min_price_percent']) || isset($rule['max_price_percent']);
    }

    /**
     * Check whether a batch of sources needs indexed prices for these rules.
     *
     * @param array $rules
     * @return bool
     */
    public function needed(array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($this->configured($rule)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Convert a percentage to an exact bound in website base currency.
     *
     * @param string $price
     * @param string $percent
     * @return string
     */
    public function amount(string $price, string $percent): string
    {
        return bcmul($price, bcdiv($percent, '100', 4), self::SCALE);
    }

    /**
     * Diagnose a candidate price with the same inclusive comparison used by the catalog query.
     *
     * @param array $step
     * @param string|null $price
     * @return string|null
     */
    public function rejection(array $step, ?string $price): ?string
    {
        return match (true) {
            $price === null => 'missing_candidate_price',
            isset($step['min_indexed_price']) && bccomp($price, $step['min_indexed_price'], self::SCALE) < 0,
            isset($step['max_indexed_price']) && bccomp($price, $step['max_indexed_price'], self::SCALE) > 0
                => 'outside_price_band',
            default => null
        };
    }
}
