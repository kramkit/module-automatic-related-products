<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config;

use Magento\Framework\Exception\LocalizedException;

class SkuLines
{
    private const MAX_LINES = 200;

    /**
     * Parse a newline-separated SKU list while preserving SKU text and order.
     *
     * @param mixed $value
     * @return list<string>
     * @throws LocalizedException
     */
    public function parse(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_string($value)) {
            throw new LocalizedException(__('Enter Excluded Product SKUs as text with one SKU per line.'));
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $value));
        $skus = [];
        foreach ($lines as $index => $line) {
            $sku = trim($line, " \t");
            if ($sku === '') {
                continue;
            }
            if (count($skus) >= self::MAX_LINES) {
                throw new LocalizedException(__('Enter no more than %1 excluded SKU lines.', self::MAX_LINES));
            }
            if (preg_match('/\A[^\p{Cc}]{1,64}\z/u', $sku) !== 1) {
                throw new LocalizedException(
                    __('Enter a valid product SKU of up to 64 characters on line %1.', $index + 1)
                );
            }
            $skus[] = $sku;
        }

        return array_values(array_unique($skus));
    }
}
