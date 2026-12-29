<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Policy;

use KramKit\AutomaticRelatedProducts\Model\Config\ProductLimit;
use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use KramKit\AutomaticRelatedProducts\Model\Config\SkuLines;
use Magento\Framework\Exception\LocalizedException;

class Normalizer
{
    public const ORDERS = ['newest', 'oldest', 'price_asc', 'price_desc'];

    /**
     * @param RuleRows $rows
     * @param SkuLines $lines
     * @param ProductLimit $limits
     */
    public function __construct(
        private readonly RuleRows $rows,
        private readonly SkuLines $lines,
        private readonly ProductLimit $limits
    ) {
    }

    /**
     * Accept the same portable structure for draft forms, saved data and CLI imports.
     *
     * @param array $policy
     * @return array
     */
    public function normalize(array $policy): array
    {
        $known = ['title', 'limit', 'excluded_skus', 'pins', 'order', 'rules'];
        if (array_diff(array_keys($policy), $known)) {
            throw new LocalizedException(__('The policy contains unsupported fields.'));
        }
        $title = $policy['title'] ?? '';
        $limit = $this->limits->parse($policy['limit'] ?? 4);
        $order = $policy['order'] ?? 'newest';
        if (!is_string($title) || mb_strlen($title) > 160 || !$limit || !in_array($order, self::ORDERS, true)) {
            throw new LocalizedException(__('Check the title, product limit and sort order.'));
        }
        $rules = $this->rows->normalize($policy['rules'] ?? null);
        if (!$rules) {
            throw new LocalizedException(__('Enter at least one rule. Use * and same for shared categories.'));
        }
        $pins = $this->skus($policy['pins'] ?? []);
        $excluded = $this->skus($policy['excluded_skus'] ?? []);
        if (count($pins) > 20 || array_intersect($pins, $excluded)) {
            throw new LocalizedException(__('Pin up to 20 SKUs. Remove any pins that are also excluded.'));
        }
        return [
            'title' => trim($title),
            'limit' => $limit,
            'order' => $order,
            'pins' => $pins,
            'excluded_skus' => $excluded,
            'rules' => $rules
        ];
    }

    /**
     * Normalize line-oriented and JSON lists with the same limits.
     *
     * @param mixed $value
     * @return array
     */
    private function skus(mixed $value): array
    {
        if (is_array($value)) {
            if (!array_is_list($value) || count(array_filter($value, 'is_string')) !== count($value)) {
                throw new LocalizedException(__('Use a list of SKU strings or one SKU per line.'));
            }
            $value = implode("\n", $value);
        }
        return $this->lines->parse($value);
    }
}
