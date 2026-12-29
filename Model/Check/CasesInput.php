<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Check;

use JsonException;
use KramKit\AutomaticRelatedProducts\Model\Config\ProductLimit;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Framework\Exception\LocalizedException;
use stdClass;

class CasesInput
{
    public const MAX_INPUT_BYTES = 65536;
    private const MAX_CASES = 100;
    private const MAX_SKUS_PER_LIST = 100;
    private const CASE_FIELDS = [
        'label',
        'source_sku',
        'selected_sku',
        'required_skus',
        'forbidden_skus',
        'first_sku',
        'min_count',
        'expect_empty'
    ];

    /**
     * Validate a bounded suite before looking up any catalog data.
     *
     * @param string $json
     * @return list<array{
     *     label: string, source_sku: string, required_skus: list<string>, forbidden_skus: list<string>,
     *     first_sku: ?string, min_count: ?int, expect_empty: bool, selected_sku?: string
     * }>
     * @throws LocalizedException
     */
    public function decode(string $json): array
    {
        if (strlen($json) > self::MAX_INPUT_BYTES) {
            throw new LocalizedException(__('Check input exceeds the %1 byte limit.', self::MAX_INPUT_BYTES));
        }
        try {
            $data = json_decode($json, false, 5, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LocalizedException(__('Provide valid UTF-8 JSON on standard input.'));
        }
        $entries = $data instanceof stdClass && count(get_object_vars($data)) === 1 ? $data->cases ?? null : null;
        [$cases, $members] = $this->parseCases($entries);
        $this->checkMemberCount($json, 1 + $members);
        return $cases;
    }

    /**
     * Validate decoded cases without re-encoding merchant strings or coercing numeric types.
     *
     * @param mixed $entries
     * @return array{0:list<array>,1:int} Normalized cases and their original JSON member count
     * @throws LocalizedException
     */
    public function parseCases(mixed $entries): array
    {
        if (!is_array($entries) || !$entries || count($entries) > self::MAX_CASES) {
            throw new LocalizedException(
                __('Provide a JSON object with a cases array of 1 to %1 cases.', self::MAX_CASES)
            );
        }

        $cases = [];
        $labels = [];
        $memberCount = 0;
        foreach ($entries as $index => $case) {
            if (!$case instanceof stdClass || array_diff(array_keys(get_object_vars($case)), self::CASE_FIELDS)) {
                throw new LocalizedException(__('Case %1 must be an object with documented case fields.', $index + 1));
            }
            $fields = get_object_vars($case);
            $memberCount += count($fields);
            $parsed = $this->parseCase($fields, $index + 1);
            if (isset($labels[$parsed['label']])) {
                throw new LocalizedException(__('Case %1 must have a unique label.', $index + 1));
            }
            $labels[$parsed['label']] = true;
            $cases[] = $parsed;
        }

        return [$cases, $memberCount];
    }

    /**
     * Reject duplicate member names anywhere in the original document.
     *
     * @param string $json
     * @param int $memberCount
     * @return void
     * @throws LocalizedException
     */
    public function checkMemberCount(string $json, int $memberCount): void
    {
        // In valid JSON, only a member name has a colon after its closing quote.
        // Match whole string tokens so escaped quotes, colons and member names are counted correctly.
        preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"\s*(:)?/s', $json, $tokens);
        if (count(array_filter($tokens[1] ?? [])) !== $memberCount) {
            throw new LocalizedException(__('Each JSON object must use unique field names.'));
        }
    }

    /**
     * Validate one case and reject conflicting conditions.
     *
     * @param array $fields
     * @param int $number
     * @return array
     * @throws LocalizedException
     */
    private function parseCase(array $fields, int $number): array
    {
        $label = $fields['label'] ?? null;
        if (!is_string($label) || preg_match('/\A[^\p{Cc}]{1,120}\z/u', $label) !== 1
            || preg_match('/\S/u', $label) !== 1
        ) {
            throw new LocalizedException(__('Enter a label of 1 to 120 characters for case %1.', $number));
        }
        $source = $this->sku($fields['source_sku'] ?? null, 'source_sku', $number);
        $selected = array_key_exists('selected_sku', $fields)
            ? $this->sku($fields['selected_sku'], 'selected_sku', $number)
            : null;
        $required = $this->skuList($fields, 'required_skus', $number);
        $forbidden = $this->skuList($fields, 'forbidden_skus', $number);
        $first = array_key_exists('first_sku', $fields) ? $this->sku($fields['first_sku'], 'first_sku', $number) : null;
        $minCount = null;
        if (array_key_exists('min_count', $fields)) {
            $minCount = $fields['min_count'];
            if (!is_int($minCount) || (new ProductLimit())->parse($minCount) === null) {
                throw new LocalizedException(__('Enter an integer from 1 to 12 for min_count in case %1.', $number));
            }
        }
        $expectEmpty = array_key_exists('expect_empty', $fields) ? $fields['expect_empty'] : false;
        if (!is_bool($expectEmpty)) {
            throw new LocalizedException(__('Enter a boolean for expect_empty in case %1.', $number));
        }
        if (!$required && !$forbidden && $first === null && $minCount === null && !$expectEmpty) {
            throw new LocalizedException(__('Case %1 must specify at least one expectation.', $number));
        }
        if (($expectEmpty && ($required || $first !== null || $minCount !== null))
            || array_intersect($required, $forbidden) || in_array($first, $forbidden, true)
        ) {
            throw new LocalizedException(__('Case %1 has conflicting expectations.', $number));
        }
        $case = [
            'label' => $label,
            'source_sku' => $source,
            'required_skus' => $required,
            'forbidden_skus' => $forbidden,
            'first_sku' => $first,
            'min_count' => $minCount,
            'expect_empty' => $expectEmpty
        ];
        if ($selected !== null) {
            $case['selected_sku'] = $selected;
        }
        return $case;
    }

    /**
     * Preserve the original SKU strings and reject repeated items in a list.
     *
     * @param array $fields
     * @param string $name
     * @param int $number
     * @return list<string>
     * @throws LocalizedException
     */
    private function skuList(array $fields, string $name, int $number): array
    {
        if (!array_key_exists($name, $fields)) {
            return [];
        }
        $values = $fields[$name];
        if (!is_array($values) || count($values) > self::MAX_SKUS_PER_LIST) {
            throw new LocalizedException(
                __('Enter an array of up to %1 SKUs for %2 in case %3.', self::MAX_SKUS_PER_LIST, $name, $number)
            );
        }
        foreach ($values as $value) {
            $this->sku($value, $name, $number);
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new LocalizedException(__('Enter distinct SKUs for %1 in case %2.', $name, $number));
        }
        return $values;
    }

    /**
     * Validate a SKU without casting or normalizing its contents.
     *
     * @param mixed $value
     * @param string $field
     * @param int $number
     * @return string
     * @throws LocalizedException
     */
    private function sku(mixed $value, string $field, int $number): string
    {
        if (!is_string($value) || preg_match('/\A[^\p{Cc}]{1,' . Sku::SKU_MAX_LENGTH . '}\z/u', $value) !== 1
            || preg_match('/\S/u', $value) !== 1
        ) {
            throw new LocalizedException(
                __('Enter a SKU string of 1 to %1 characters for %2 in case %3.', Sku::SKU_MAX_LENGTH, $field, $number)
            );
        }
        return $value;
    }
}
