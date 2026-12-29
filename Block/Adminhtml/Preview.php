<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Preview extends Template
{
    /**
     * List active storefronts, excluding the Admin store.
     *
     * @return array<string,string>
     */
    public function storeOptions(): array
    {
        $options = [];
        foreach ($this->_storeManager->getStores() as $store) {
            if ($store->getIsActive()) {
                $options[$store->getCode()] = $store->getName() . ' (' . $store->getCode() . ')';
            }
        }
        return $options;
    }

    /**
     * Translate a stable diagnostic code for the merchant.
     *
     * @param string $reason
     * @return Phrase
     */
    public function describe(string $reason): Phrase
    {
        return match ($reason) {
            'selected' => __('Selected'),
            'evaluated' => __('Evaluated'),
            'limit_reached' => __('All positions are filled.'),
            'source_mismatch' => __('The source is outside this category.'),
            'target_mismatch' => __('The candidate is outside the target categories.'),
            'no_active_target' => __('No active target category in this store.'),
            'no_candidates' => __('No eligible catalog matches.'),
            'missing_source_option' => __('The source is missing the required option.'),
            'missing_source_price' => __('The source has no indexed price in this website and customer group.'),
            'missing_candidate_price' => __('The candidate has no indexed price in this website and customer group.'),
            'outside_price_band' => __('The candidate is outside the price band.'),
            'protected_price_category' => __('A price band protects this category from rules without a price band.'),
            'unsupported_attribute' => __('Use a merchant-created dropdown attribute with integer option IDs.'),
            'option_mismatch' => __('The candidate does not share the required option.'),
            'protected_category' => __('A fit rule protects this category from generic recommendations.'),
            'incompatible' => __('The product failed another required fit rule.'),
            'current_product' => __('This is the source product.'),
            'native_link', 'already_linked_or_selected' => __('Already linked or selected.'),
            'excluded_sku' => __('Excluded by SKU.'),
            'other_website' => __('Not assigned to this website.'),
            'disabled' => __('Product disabled.'),
            'not_catalog_visible' => __('Not visible in the catalog.'),
            'not_salable' => __('Unavailable for this website stock.'),
            'selected_variant' => __('This is the selected child SKU.'),
            'eligible_variant' => __('Eligible child'),
            'variant_parent_disabled' => __('Enable the configurable parent in this store view to preview a variant.'),
            'variant_parent_hidden' => __('Make the configurable parent visible in this store catalog.'),
            'variant_parent_unavailable' => __('Check the configurable parent’s website stock and salable quantity.'),
            'unsupported_variant_type' => __('Use a linked simple or virtual child.'),
            'incomplete_variant' => __('Check that the linked child has an option for every configurable attribute.'),
            'variant_fit_missing' => __('Set this dropdown on the child where a matching rule needs it.'),
            'variant_fit_different' => __('Differs from the selected child. Review accessory compatibility.'),
            'variant_price_missing' => __('Check the product price and website price index.'),
            'variant_price_different' => __('Differs from the selected child. Review percentage-based price bands.'),
            'filtered_by_catalog' => __('The product failed the current catalog filters.'),
            'eligible_beyond_window' => __('The product passes the catalog checks but fell outside the full sample.'),
            'unsampled_candidate' => __('The product passes a fresh check and was absent from the original sample.'),
            default => __('Not selected')
        };
    }

    /**
     * Show the scoped label and ID of the recorded fit option.
     *
     * @param int|null $value
     * @param array<int,string> $labels
     * @return Phrase
     */
    public function fitOption(?int $value, array $labels): Phrase
    {
        return match (true) {
            $value === null => __('No value'),
            isset($labels[$value]) => __('%1 (ID %2)', $labels[$value], $value),
            default => __('Option ID %1', $value)
        };
    }
}
