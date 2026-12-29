<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Setup;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;

class Compatibility
{
    public const ATTRIBUTES_PER_CHECK = 24;
    private const MAX_EXAMPLES = 3;
    private const EMPTY_SAMPLE = ['products' => [], 'assignments' => 0, 'truncated' => false];

    /**
     * @param Catalog $catalog
     * @param SourceAttributes $attributes
     * @param Samples $samples
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly SourceAttributes $attributes,
        private readonly Samples $samples
    ) {
    }

    /**
     * Compare a bounded set of dropdowns in one pair of samples and one inventory read.
     *
     * @param int $storeId
     * @param int $source
     * @param int $target
     * @param string[] $codes
     * @return array
     */
    public function suggest(int $storeId, int $source, int $target, array $codes): array
    {
        if (!$source || !$target || !$codes) {
            return [];
        }
        $rules = [];
        foreach (array_slice(array_unique($codes), 0, self::ATTRIBUTES_PER_CHECK) as $code) {
            $rules[] = ['source' => (string) $source, 'target' => (string) $target, 'attribute' => $code];
        }
        $suggestions = [];
        foreach ($this->inspect($storeId, $rules, $source) as $report) {
            if (!$report['matches']) {
                continue;
            }
            $total = $report['source_sample']['products'];
            $missing = 0;
            foreach (['source_missing', 'no_other_match', 'no_salable_match'] as $issue) {
                $missing += $report['issues'][$issue]['count'] ?? 0;
            }
            $suggestions[] = [
                'attribute' => $report['mapping']['attribute'],
                'matched' => $total - $missing,
                'total' => $total,
                'example' => $report['matches'][0]
            ];
        }
        usort($suggestions, static fn (array $a, array $b): int => $b['matched'] <=> $a['matched']);
        return $suggestions;
    }

    /**
     * Inspect every rule and use the selected category to sample wildcard rules.
     *
     * Reuse category samples and salability results across rules in a single review.
     *
     * @param int $storeId
     * @param array $rules
     * @param int $sampleCategory
     * @return array
     */
    public function inspect(int $storeId, array $rules, int $sampleCategory): array
    {
        $categories = $sampleCategory ? [$sampleCategory] : [];
        $scopes = [];
        foreach ($rules as $rule) {
            $source = $rule['source'] === '*' ? $sampleCategory : (int) $rule['source'];
            $target = $rule['target'] === 'same' ? $source : (int) $rule['target'];
            $categories[] = $source;
            $categories[] = $target;
            $scopes[] = [$source, $target];
        }
        $active = array_fill_keys(
            $this->catalog->activeCategories($storeId, array_values(array_unique(array_filter($categories)))),
            true
        );
        $attributes = $this->attributes->forRules($rules);
        $reports = $catalogSamples = $stock = [];
        foreach ($rules as $index => $rule) {
            [$sourceId, $targetId] = $scopes[$index];
            $attribute = $rule['attribute'];
            $issues = [];
            if (!$sourceId) {
                $issues['choose_sample'] = ['examples' => []];
            } elseif (!isset($active[$sourceId])) {
                $issues['invalid_source'] = ['examples' => []];
            }
            if ($targetId && !isset($active[$targetId]) && $rule['target'] !== 'same') {
                $issues['invalid_target'] = ['examples' => []];
            }
            if ($attribute !== '' && !in_array($attribute, $attributes, true)) {
                $issues['unsupported_attribute'] = ['examples' => []];
            }
            foreach ([$sourceId, $targetId] as $id) {
                if (isset($active[$id])) {
                    $catalogSamples[$id] ??= $this->samples->read($storeId, $id, $attributes);
                }
            }
            $source = $catalogSamples[$sourceId] ?? self::EMPTY_SAMPLE;
            $target = $catalogSamples[$targetId] ?? self::EMPTY_SAMPLE;
            if (isset($active[$sourceId]) && !$source['products']) {
                $issues['no_source'] = ['examples' => []];
            }
            if (isset($active[$targetId]) && !$target['products']) {
                $issues['no_target'] = ['examples' => []];
            }
            $matches = [];
            if (!isset($issues['unsupported_attribute'])) {
                $stock[$targetId] ??= $this->samples->salable($storeId, $target['products']);
                $this->checkOptions(
                    $attribute,
                    $source['products'],
                    $target['products'],
                    $stock[$targetId],
                    isset($active[$targetId]),
                    $issues,
                    $matches
                );
            }
            $reports[] = [
                'rule' => $index + 1,
                'mapping' => $rule,
                'source_category' => $sourceId,
                'target_category' => $targetId,
                'source_sample' => $this->sampleSummary($source),
                'target_sample' => $this->sampleSummary($target),
                'issues' => $issues,
                'matches' => $matches
            ];
        }
        return $reports;
    }

    /**
     * Compare product option buckets in linear time.
     *
     * Two distinct products per bucket let us find a target other than the source in a shared category.
     *
     * @param string $attribute
     * @param array $sources
     * @param array $targets
     * @param array $salability
     * @param bool $activeTarget
     * @param array $issues
     * @param array $matches
     * @return void
     */
    private function checkOptions(
        string $attribute,
        array $sources,
        array $targets,
        array $salability,
        bool $activeTarget,
        array &$issues,
        array &$matches
    ): void {
        $options = $salableOptions = [];
        foreach ($targets as $id => $product) {
            $sku = $product['sku'];
            $option = $attribute === '' ? 0 : $product['options'][$attribute];
            if ($option === null) {
                $this->record($issues, 'target_missing', $sku);
                continue;
            }
            if (count($options[$option] ?? []) < 2) {
                $options[$option][$id] = $sku;
            }
            if (!empty($salability[$sku]) && count($salableOptions[$option] ?? []) < 2) {
                $salableOptions[$option][$id] = $sku;
            }
        }
        foreach ($sources as $id => $product) {
            $sku = $product['sku'];
            $option = $attribute === '' ? 0 : $product['options'][$attribute];
            if ($option === null) {
                $this->record($issues, 'source_missing', $sku);
                continue;
            }
            if (!$activeTarget || !$targets) {
                continue;
            }
            $fit = $options[$option] ?? [];
            unset($fit[$id]);
            if (!$fit) {
                $this->record($issues, $attribute === '' ? 'no_other_candidate' : 'no_other_match', $sku, $option);
                continue;
            }
            $available = $salableOptions[$option] ?? [];
            unset($available[$id]);
            if (!$available) {
                $this->record($issues, 'no_salable_match', $sku, $option);
                continue;
            }
            if (count($matches) < self::MAX_EXAMPLES) {
                $matches[] = ['source' => $sku, 'target' => reset($available), 'option' => $option];
            }
        }
    }

    /**
     * Count an issue and keep a bounded set of example SKUs.
     *
     * @param array $issues
     * @param string $code
     * @param string $sku
     * @param int $option
     * @return void
     */
    private function record(array &$issues, string $code, string $sku, int $option = 0): void
    {
        $issues[$code] ??= ['count' => 0, 'examples' => []];
        $issues[$code]['count']++;
        if (count($issues[$code]['examples']) < self::MAX_EXAMPLES) {
            $issues[$code]['examples'][] = ['sku' => $sku, 'option' => $option];
        }
    }

    /**
     * Summarize the inspected assignments and resulting products for one category.
     *
     * @param array $sample
     * @return array
     */
    private function sampleSummary(array $sample): array
    {
        return [
            'assignments' => $sample['assignments'],
            'products' => count($sample['products']),
            'truncated' => $sample['truncated']
        ];
    }
}
