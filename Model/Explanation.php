<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Store\Model\StoreManagerInterface;

/** Report observable rejection reasons. Never infer that a product outside a bounded window was evaluated. */
class Explanation
{
    /** @var RulePlanner */
    private readonly RulePlanner $planner;

    /**
     * @param Catalog $catalog
     * @param Visibility $visibility
     * @param StoreManagerInterface $stores
     * @param RulePlanner|null $planner
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Visibility $visibility,
        private readonly StoreManagerInterface $stores,
        ?RulePlanner $planner = null
    ) {
        $this->planner = $planner ?? new RulePlanner();
    }

    /**
     * Distinguish recorded decisions from candidates outside the evaluated window.
     *
     * @param Selection $result
     * @param Product $source
     * @param Product $candidate
     * @return array
     */
    public function inspect(Selection $result, Product $source, Product $candidate): array
    {
        $id = (int) $candidate->getId();
        $sku = (string) $candidate->getSku();
        $storeId = (int) $source->getStoreId();
        $websiteId = (int) $this->stores->getStore($storeId)->getWebsiteId();
        $reason = match (true) {
            $id === (int) $source->getId() => 'current_product',
            in_array($id, $result->manualIds, true) => 'native_link',
            in_array($sku, $result->excludedSkus, true) => 'excluded_sku',
            !in_array($websiteId, array_map('intval', $candidate->getWebsiteIds()), true) => 'other_website',
            (int) $candidate->getStatus() !== Status::STATUS_ENABLED => 'disabled',
            !in_array((int) $candidate->getVisibility(), $this->visibility->getVisibleInCatalogIds(), true)
                => 'not_catalog_visible',
            default => null
        };
        if ($reason !== null) {
            return ['sku' => $sku, 'reason' => $reason];
        }
        foreach ($result->steps as $step) {
            foreach ($step['decisions'] ?? [] as $decision) {
                if ($decision['sku'] === $sku) {
                    return $decision + ['rule' => $step['rule']];
                }
            }
        }

        $rules = [];
        $categories = $candidate->getCategoryIds();
        $price = false;
        $band = new PriceBand();
        foreach ($result->steps as $step) {
            $reason = match (true) {
                !in_array($step['status'], ['evaluated', 'no_candidates'], true) => $step['status'],
                !array_intersect($categories, $step['category_ids']) => 'target_mismatch',
                array_intersect($categories, $step['reserved'] ?? []) !== [] => 'protected_category',
                array_intersect($categories, $step['price_reserved'] ?? []) !== [] => 'protected_price_category',
                $step['attribute'] !== ''
                    && (int) $candidate->getData($step['attribute']) !== $step['option_id'] => 'option_mismatch',
                default => null
            };
            if ($reason === null && $band->configured($step)) {
                if ($price === false) {
                    $price = $this->catalog->indexedPrices($storeId, [$id])[$id] ?? null;
                }
                $reason = $band->rejection($step, $price);
            }
            $rules[] = [
                'rule' => $step['rule'],
                'reason' => $reason ?? match (true) {
                    !$this->catalog->qualifies($storeId, $step, $id) => 'filtered_by_catalog',
                    !empty($step['guards']) && !$this->planner->compatible(
                        $step['guards'],
                        $categories,
                        $candidate->getData()
                    ) => 'incompatible',
                    !empty($step['window_full']) => 'eligible_beyond_window',
                    default => 'unsampled_candidate'
                }
            ];
        }
        $salable = $this->catalog->salable($storeId, [$sku]);
        return [
            'sku' => $sku,
            'reason' => ($salable[$sku] ?? false) ? 'not_selected' : 'not_salable',
            'rules' => $rules
        ] + ($price === false ? [] : ['indexed_price' => $price]);
    }
}
