<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config;

class ProductLimit
{
    /**
     * Resolve a valid product count from a configuration value.
     *
     * @param mixed $value
     * @return int|null
     */
    public function parse(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/\A[0-9]{1,2}\z/', $value) === 1) {
            $value = (int) $value;
        }
        return is_int($value) && $value >= 1 && $value <= 12 ? $value : null;
    }
}
