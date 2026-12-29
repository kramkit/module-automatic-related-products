<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Signals\Ranking;
use Magento\Catalog\Model\Product;

class Recommender
{
    /**
     * @param Settings $settings
     * @param Catalog $catalog
     * @param RulePlanner $planner
     * @param Ranking|null $ranking
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Catalog $catalog,
        private readonly RulePlanner $planner,
        private readonly ?Ranking $ranking = null
    ) {
    }

    /**
     * Select in the product store scope. Preview bypasses only the enable switch.
     *
     * @param Product $source
     * @param bool $preview
     * @param array|null $policy
     * @param int[] $omitIds
     * @param PageCache|null $page
     * @param bool $withExplanation Include every candidate decision. Preview always includes explanations.
     * @param bool $allowEmptyCache Only for dynamic placements outside the full-page cache
     * @param bool $selectionOnly Skip display attributes when a caller hydrates the final selection separately
     * @return Selection
     */
    public function select(
        Product $source,
        bool $preview = false,
        ?array $policy = null,
        array $omitIds = [],
        ?PageCache $page = null,
        bool $withExplanation = true,
        bool $allowEmptyCache = false,
        bool $selectionOnly = false
    ): Selection {
        $storeId = (int) $source->getStoreId();
        if (!$storeId || !$source->getId() || (!$preview && !$this->settings->isEnabled($storeId))) {
            return new Selection();
        }

        $withExplanation = $preview || $withExplanation;
        $policy ??= $this->settings->policy($storeId);
        $rules = $policy['rules'];
        $limit = $policy['limit'];
        $excluded = $policy['excluded_skus'];
        $assigned = array_map('intval', $source->getCategoryIds());
        $categories = array_values(array_unique(array_merge(
            $assigned,
            array_filter(array_map('intval', array_column($rules, 'target')))
        )));
        $active = $page?->activeCategories($this->catalog, $storeId, $categories)
            ?? $this->catalog->activeCategories($storeId, $categories);
        $steps = $this->planner->plan(
            $rules,
            $assigned,
            $active,
            $this->catalog->options($source, array_column($rules, 'attribute'))
        );

        $manual = array_values(array_unique(array_map('intval', array_merge(
            $source->getRelatedProductIds(),
            $source->getUpSellProductIds()
        ))));
        $omit = array_merge([(int) $source->getId()], $manual, array_map('intval', $omitIds));
        $signals = null;
        $sourcePrice = false;
        $band = new PriceBand();
        $items = [];
        foreach ($steps as $index => $step) {
            if ($step['status'] !== 'ready') {
                continue;
            }
            $remaining = $limit - count($items);
            if (!$remaining) {
                $steps[$index]['status'] = 'limit_reached';
                continue;
            }
            if ($band->configured($step)) {
                if ($sourcePrice === false) {
                    $sourcePrice = $this->catalog->sourcePrice($source);
                }
                if ($sourcePrice === null) {
                    $steps[$index]['status'] = 'missing_source_price';
                    continue;
                }
                $step['source_indexed_price'] = $sourcePrice;
                foreach (['min', 'max'] as $bound) {
                    if (isset($step[$bound . '_price_percent'])) {
                        $step[$bound . '_indexed_price'] = $band->amount(
                            $sourcePrice,
                            $step[$bound . '_price_percent']
                        );
                    }
                }
                $steps[$index] = $step;
            }

            // Leave room for unavailable items without walking the entire catalog on a page request.
            $window = $remaining + 8;
            $signals ??= $this->ranking?->forSource($storeId, (int) $source->getId()) ?? [];
            $step['pins'] = $policy['pins'];
            $step['ranked_ids'] = array_keys($signals);
            $step['order'] = $policy['order'];
            if ($selectionOnly && !$withExplanation) {
                $step['selection_only'] = true;
            }
            if ($allowEmptyCache && !$withExplanation && $this->settings->reuseEmptyMatches($storeId)) {
                $step['reuse_empty'] = true;
            }
            $pick = $page && $selectionOnly && !$withExplanation
                ? fn (array $pool): array => $this->available(
                    $pool,
                    $step['guards'],
                    $excluded,
                    $storeId,
                    $page,
                    $remaining,
                    $omit
                )
                : null;
            $pool = $page?->candidates(
                $this->catalog,
                $storeId,
                $step,
                $omit,
                $excluded,
                $window,
                $pick,
                $remaining
            ) ?? $this->catalog->candidates($storeId, $step, $omit, $excluded, $window);
            if (!$withExplanation) {
                $selected = $pick ? $pool
                    : $this->available($pool, $step['guards'], $excluded, $storeId, $page, $remaining, $omit);
                foreach ($selected as $product) {
                    $this->addItem($product, $items, $omit);
                }
                continue;
            }

            $stock = $this->salable($pool, $storeId, $page);
            $decisions = [];
            foreach ($pool as $product) {
                $sku = (string) $product->getSku();
                $reason = $this->exclusionReason($product, $step['guards'], $omit, $excluded) ?? match (true) {
                    !($stock[$sku] ?? false) => 'not_salable',
                    count($items) === $limit => 'limit_reached',
                    default => 'selected'
                };
                if ($reason === 'selected') {
                    $this->addItem($product, $items, $omit);
                }
                $decision = ['sku' => $sku, 'reason' => $reason];
                if (in_array($sku, $policy['pins'], true)) {
                    $decision['pinned'] = true;
                }
                $id = (int) $product->getId();
                if (isset($signals[$id])) {
                    $decision['evidence'] = $signals[$id];
                }
                $decisions[] = $decision;
            }
            $steps[$index]['status'] = $pool ? 'evaluated' : 'no_candidates';
            $steps[$index]['window_full'] = count($pool) === $window;
            $steps[$index]['decisions'] = $decisions;
        }
        return new Selection($items, $withExplanation ? $steps : [], $categories, $manual, $excluded);
    }

    /**
     * Check inventory in order, batching at most one eligible candidate per open slot.
     *
     * @param Product[] $pool
     * @param array $guards
     * @param string[] $excluded
     * @param int $storeId
     * @param PageCache|null $page
     * @param int $limit
     * @param int[] $omit
     * @return Product[]
     */
    private function available(
        array $pool,
        array $guards,
        array $excluded,
        int $storeId,
        ?PageCache $page,
        int $limit,
        array $omit
    ): array {
        $items = [];
        $pool = array_values($pool);
        $offset = 0;
        $size = count($pool);
        while ($offset < $size && count($items) < $limit) {
            $batch = [];
            $remaining = $limit - count($items);
            while ($offset < $size && count($batch) < $remaining) {
                $product = $pool[$offset++];
                if ($this->exclusionReason($product, $guards, $omit, $excluded) === null) {
                    $batch[] = $product;
                }
            }
            if (!$batch) {
                break;
            }

            $stock = $this->salable($batch, $storeId, $page);
            foreach ($batch as $product) {
                if (($stock[(string) $product->getSku()] ?? false)
                    && !in_array((int) $product->getId(), $omit, true)
                ) {
                    $items[] = $product;
                    $omit[] = (int) $product->getId();
                }
            }
        }
        return $items;
    }

    /**
     * Apply candidate exclusions in the same order for storefront and explainable selections.
     *
     * @param Product $product
     * @param array $guards
     * @param int[] $omit
     * @param string[] $excluded
     * @return string|null
     */
    private function exclusionReason(Product $product, array $guards, array $omit, array $excluded): ?string
    {
        return match (true) {
            in_array((int) $product->getId(), $omit, true) => 'already_linked_or_selected',
            in_array((string) $product->getSku(), $excluded, true) => 'excluded_sku',
            $guards && !$this->planner->compatible($guards, $product->getCategoryIds(), $product->getData())
                => 'incompatible',
            default => null
        };
    }

    /**
     * Delegate inventory checks to the shared page cache when available.
     *
     * @param Product[] $products
     * @param int $storeId
     * @param PageCache|null $page
     * @return array<string,bool>
     */
    private function salable(array $products, int $storeId, ?PageCache $page): array
    {
        $skus = array_map(static fn (Product $item): string => (string) $item->getSku(), $products);
        return $page?->salable($this->catalog, $storeId, $skus) ?? $this->catalog->salable($storeId, $skus);
    }

    /**
     * Prepare a selected product for storefront URLs and exclude it from later selections.
     *
     * @param Product $product
     * @param Product[] $items
     * @param int[] $omit
     * @return void
     */
    private function addItem(Product $product, array &$items, array &$omit): void
    {
        $product->setDoNotUseCategoryId(true);
        $items[] = $product;
        $omit[] = (int) $product->getId();
    }
}
