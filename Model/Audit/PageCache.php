<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use Magento\Catalog\Model\Product;

/**
 * Share repeated work within one audit page or GraphQL request.
 */
class PageCache
{
    private const MAX_WINDOWS = 16;

    /** @var array<string, Product[]> */
    private array $windows = [];

    /** @var array<string, array<int, true>> */
    private array $windowIds = [];

    /** @var array<string, Product[]> */
    private array $selected = [];

    /** @var array<string, int[]> */
    private array $categories = [];

    /** @var array<int, array<string, bool>> */
    private array $stock = [];

    /**
     * @param PriceWindows|null $prices Share scoped price ranges across different source prices.
     * @param bool $shareWindows Allow raw candidate windows to be shared across sources.
     */
    public function __construct(
        private readonly ?PriceWindows $prices = null,
        private readonly bool $shareWindows = true
    ) {
    }

    /**
     * Resolve each set of direct category IDs once per page.
     *
     * @param Catalog $catalog
     * @param int $storeId
     * @param int[] $ids
     * @return int[]
     */
    public function activeCategories(Catalog $catalog, int $storeId, array $ids): array
    {
        $key = $storeId . ':' . implode(',', $ids);
        return $this->categories[$key] ??= $catalog->activeCategories($storeId, $ids);
    }

    /**
     * Reuse the untrimmed result only if none of the source-specific exclusions are in the window.
     *
     * If a source conflicts, keep its own selection only when it fills the shelf.
     * Otherwise let Magento apply its exclusions before the limit so later SKUs can fill the gap.
     * The optional picker uses the step, excluded SKUs, open slots and this page's stock observations.
     * An omitted ID anywhere in the original window requires a separate, uncached selection.
     *
     * @param Catalog $catalog
     * @param int $storeId
     * @param array $step
     * @param int[] $omit
     * @param string[] $excluded
     * @param int $window
     * @param callable|null $pick
     * @param int|null $slots Requested number of eligible products when using a picker.
     * @return Product[]
     */
    public function candidates(
        Catalog $catalog,
        int $storeId,
        array $step,
        array $omit,
        array $excluded,
        int $window,
        ?callable $pick = null,
        ?int $slots = null
    ): array {
        if ($this->prices && !$pick && isset($step['source_indexed_price'])) {
            $fits = $this->prices->read($catalog, $storeId, $step, $omit, $excluded, $window);
            if ($fits !== null) {
                return $fits;
            }
        }
        // A priced GraphQL list can finish after the first requested positions. Give this shorter
        // window its own key so a later caller asking for raw candidates still sees the entire pool.
        $prefix = $pick && $slots && $slots < $window && !empty($step['selection_only'])
            && isset($step['source_indexed_price']) && !$step['guards'] && !$step['ranked_ids']
            && in_array($step['order'], ['newest', 'oldest'], true) ? $slots : null;
        if (!$this->shareWindows) {
            $first = $step;
            if ($prefix && $prefix <= 4 && $step['attribute'] !== '' && !$step['pins']) {
                $first['probe_price_prefix'] = true;
            }
            $pool = $catalog->candidates($storeId, $first, $omit, $excluded, $prefix ?? $window);
            $selected = $pick ? $pick($pool) : $pool;
            // A short SQL result already covers all candidates. Only stock or exclusions
            // within a full prefix can require the original lookahead.
            if ($prefix === null || count($pool) < $prefix || count($selected) === $prefix) {
                return $selected;
            }
            return $pick($catalog->candidates($storeId, $step, $omit, $excluded, $window));
        }
        $key = json_encode([$storeId, $step, $excluded, $window, $prefix], JSON_THROW_ON_ERROR);
        if (!isset($this->windows[$key])) {
            if (count($this->windows) >= self::MAX_WINDOWS) {
                $pool = $catalog->candidates($storeId, $step, $omit, $excluded, $window);
                return $pick ? $pick($pool) : $pool;
            }
            if ($pick && $this->prices && isset($step['source_indexed_price'])) {
                $fits = $this->prices->read($catalog, $storeId, $step, $omit, $excluded, $window, $pick, $slots);
                if ($fits !== null) {
                    // This includes the source's own exclusions. Never store it as a shared raw window.
                    return $fits;
                }
            }
            $pool = $catalog->candidates($storeId, $step, [], $excluded, $prefix ?? $window);
            if ($prefix !== null && count($pool) === $prefix) {
                $selected = $pick($pool);
                if (count($selected) === $prefix) {
                    $this->selected[$key] = $selected;
                } else {
                    // An omitted or unavailable item can hide a later eligible SKU. Retain the
                    // original lookahead and reuse only the stock observations from the first pass.
                    $pool = $catalog->candidates($storeId, $step, [], $excluded, $window);
                }
            }
            $ids = [];
            foreach ($pool as $item) {
                $ids[(int) $item->getId()] = true;
            }
            $this->windows[$key] = $pool;
            $this->windowIds[$key] = $ids;
        }
        foreach ($omit as $id) {
            if (isset($this->windowIds[$key][$id])) {
                if ($pick && $slots !== null) {
                    $own = $pick($this->windows[$key]);
                    if (count($own) === $slots) {
                        return $own;
                    }
                }
                $pool = $catalog->candidates($storeId, $step, $omit, $excluded, $window);
                return $pick ? $pick($pool) : $pool;
            }
        }
        if ($pick) {
            return $this->selected[$key] ??= $pick($this->windows[$key]);
        }
        return $this->windows[$key];
    }

    /**
     * Obtain one inventory observation per candidate SKU and store within this page.
     *
     * @param Catalog $catalog
     * @param int $storeId
     * @param string[] $skus
     * @return array<string,bool>
     */
    public function salable(Catalog $catalog, int $storeId, array $skus): array
    {
        $missing = array_values(array_filter($skus, fn (string $sku): bool => !isset($this->stock[$storeId][$sku])));
        if ($missing) {
            $checks = $catalog->salable($storeId, $missing);
            foreach ($missing as $sku) {
                $this->stock[$storeId][$sku] = $checks[$sku] ?? false;
            }
        }
        return $this->stock[$storeId] ?? [];
    }
}
