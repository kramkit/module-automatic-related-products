<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config;

use InvalidArgumentException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

class RuleRows
{
    private const MAX_ROWS = 8;
    private const MAX_CATEGORY_ID = 4294967295;
    private const ROW_FIELDS = ['source', 'target', 'attribute', 'min_price_percent', 'max_price_percent'];

    /**
     * @param Json $json
     */
    public function __construct(private readonly Json $json)
    {
    }

    /**
     * Decode and validate a saved rule list.
     *
     * @param mixed $value
     * @return list<array{source: string, target: string, attribute: string,
     *     min_price_percent?: string, max_price_percent?: string}>
     * @throws LocalizedException
     */
    public function fromConfig(mixed $value): array
    {
        if ($value === '' || $value === null) {
            return [];
        }
        if (is_string($value)) {
            try {
                $value = $this->json->unserialize($value);
            } catch (InvalidArgumentException) {
                throw new LocalizedException(__('Recommendation Rules must contain a valid rule list.'));
            }
        }

        return $this->normalize($value);
    }

    /**
     * Validate form rows and normalize them to an ordered list.
     *
     * @param mixed $value
     * @return list<array{source: string, target: string, attribute: string,
     *     min_price_percent?: string, max_price_percent?: string}>
     * @throws LocalizedException
     */
    public function normalize(mixed $value): array
    {
        if (!is_array($value)) {
            throw new LocalizedException(__('Recommendation Rules must contain a valid rule list.'));
        }
        unset($value['__empty']);

        if (count($value) > self::MAX_ROWS) {
            throw new LocalizedException(__('Enter no more than %1 recommendation rules.', self::MAX_ROWS));
        }

        $rules = [];
        $seen = [];
        foreach (array_values($value) as $index => $row) {
            $position = $index + 1;
            if (!is_array($row)
                || array_diff(array_keys($row), self::ROW_FIELDS)
                || !is_string($row['source'] ?? null)
                || !is_string($row['target'] ?? null)
                || !is_string($row['attribute'] ?? null)
            ) {
                throw new LocalizedException(
                    __('Rule %1 must contain a source, target and attribute field.', $position)
                );
            }

            $source = trim($row['source'], " \t");
            $target = trim($row['target'], " \t");
            $attribute = trim($row['attribute'], " \t");
            if ($source !== '*' && !$this->isCategoryId($source)) {
                throw new LocalizedException(__('Enter a positive source category ID or * in rule %1.', $position));
            }
            if ($target !== 'same' && !$this->isCategoryId($target)) {
                throw new LocalizedException(__('Enter a positive target category ID or same in rule %1.', $position));
            }
            if ($attribute !== '' && preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,59}\z/', $attribute) !== 1) {
                throw new LocalizedException(__('Enter a valid product attribute code in rule %1.', $position));
            }

            $min = $this->percent($row['min_price_percent'] ?? null, $position, __('Minimum Price'));
            $max = $this->percent($row['max_price_percent'] ?? null, $position, __('Maximum Price'));
            if ($min !== null && $max !== null && bccomp($min, $max, 2) > 0) {
                throw new LocalizedException(
                    __('The minimum price must not exceed the maximum in rule %1.', $position)
                );
            }
            $key = $source . ':' . $target . ':' . $attribute . ':' . $min . ':' . $max;
            if (isset($seen[$key])) {
                throw new LocalizedException(__('Rule %1 duplicates rule %2.', $position, $seen[$key]));
            }
            $seen[$key] = $position;
            $rules[] = ['source' => $source, 'target' => $target, 'attribute' => $attribute] + array_filter(
                ['min_price_percent' => $min, 'max_price_percent' => $max],
                static fn (?string $percent): bool => $percent !== null
            );
        }

        return $rules;
    }

    /**
     * Normalize an optional percentage and preserve zero as a meaningful bound.
     *
     * @param mixed $value
     * @param int $position
     * @param \Magento\Framework\Phrase $label
     * @return string|null
     */
    private function percent(mixed $value, int $position, \Magento\Framework\Phrase $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new LocalizedException(__('%1 in rule %2 must be a percentage from 0 to 10000.', $label, $position));
        }
        $value = trim((string) $value, " \t");
        if ($value === '') {
            return null;
        }
        if (preg_match('/\A[0-9]{1,5}(?:\.[0-9]{1,2})?\z/', $value) !== 1 || bccomp($value, '10000', 2) > 0) {
            throw new LocalizedException(
                __('Enter %1 as a percentage from 0 to 10000 with up to two decimals in rule %2.', $label, $position)
            );
        }
        [$whole, $decimal] = array_pad(explode('.', $value, 2), 2, '');
        $decimal = rtrim($decimal, '0');
        return (string) (int) $whole . ($decimal !== '' ? '.' . $decimal : '');
    }

    /**
     * Check that a category ID fits the catalog's unsigned integer field.
     *
     * @param string $value
     * @return bool
     */
    private function isCategoryId(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1 && (int) $value <= self::MAX_CATEGORY_ID;
    }
}
