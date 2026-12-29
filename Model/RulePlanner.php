<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

/**
 * Resolve merchant intent without broadening a rule when a category or an option is missing.
 */
class RulePlanner
{
    /**
     * Resolve direct category assignments and required options in priority order.
     *
     * @param array $rules Normalized rules in priority order
     * @param int[] $assigned Direct source categories
     * @param int[] $active Active categories under this store's root
     * @param array<string,int|null> $options Only supported dropdowns are present
     * @return list<array<string,mixed>>
     */
    public function plan(array $rules, array $assigned, array $active, array $options): array
    {
        $assigned = array_values(array_intersect($assigned, $active));
        $steps = [];
        foreach ($rules as $index => $row) {
            $targets = $row['target'] === 'same'
                ? $assigned
                : array_values(array_intersect([(int) $row['target']], $active));
            $code = $row['attribute'];
            $status = match (true) {
                $row['source'] !== '*' && !in_array((int) $row['source'], $assigned, true) => 'source_mismatch',
                !$targets => 'no_active_target',
                $code !== '' && !array_key_exists($code, $options) => 'unsupported_attribute',
                $code !== '' && $options[$code] === null => 'missing_source_option',
                default => 'ready'
            };
            $step = [
                'rule' => $index + 1,
                'source' => $row['source'],
                'target' => $row['target'],
                'category_ids' => $targets,
                'attribute' => $code,
                'option_id' => $options[$code] ?? null,
                'status' => $status
            ];
            $steps[] = $step + array_intersect_key($row, ['min_price_percent' => true, 'max_price_percent' => true]);
        }
        // A generic row must never bypass a more specific fit rule, even when it appears first.
        $guards = [];
        $pricedCategories = [];
        $band = new PriceBand();
        foreach ($steps as $step) {
            if ($step['status'] === 'source_mismatch') {
                continue;
            }
            if ($step['status'] === 'no_active_target' && $step['target'] !== 'same') {
                $step['category_ids'] = [(int) $step['target']];
                $step['option_id'] = null;
            }
            if ($step['category_ids']) {
                if ($band->configured($step)) {
                    $pricedCategories[] = $step['category_ids'];
                }
                if ($step['attribute'] !== '') {
                    $guards[] = $step;
                }
            }
        }
        $pricedCategories = array_values(array_unique(array_merge([], ...$pricedCategories)));
        $reserved = array_values(array_unique(array_merge([], ...array_column($guards, 'category_ids'))));
        foreach ($steps as $index => $step) {
            if ($pricedCategories && !$band->configured($step)) {
                $steps[$index]['price_reserved'] = $pricedCategories;
            }
            $steps[$index]['reserved'] = $step['attribute'] === '' ? $reserved : [];
            $steps[$index]['guards'] = $step['attribute'] === '' ? [] : array_values(array_filter(
                $guards,
                static fn (array $guard): bool => $guard['attribute'] !== $step['attribute']
                    || $guard['status'] === 'no_active_target'
            ));
        }
        return $steps;
    }

    /**
     * A multi-category item must meet every applicable fit requirement.
     *
     * @param array $guards
     * @param array $categories
     * @param array $values
     * @return bool
     */
    public function compatible(array $guards, array $categories, array $values): bool
    {
        foreach ($guards as $guard) {
            if (array_intersect($guard['category_ids'], $categories)
                && ($guard['option_id'] === null || (int) ($values[$guard['attribute']] ?? 0) !== $guard['option_id'])
            ) {
                return false;
            }
        }
        return true;
    }
}
