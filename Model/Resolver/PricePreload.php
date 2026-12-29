<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Resolver;

use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\CatalogGraphQl\Model\Resolver\Products\DataProvider\Product\CollectionPostProcessor;
use Magento\CatalogRule\Model\ResourceModel\Rule;
use Magento\CatalogRule\Pricing\Price\CatalogRulePrice;
use Magento\Customer\Model\Group\RetrieverInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Load the inputs for native price models once per related product collection.
 */
class PricePreload extends CollectionPostProcessor
{
    /**
     * @param StoreManagerInterface $stores
     * @param TimezoneInterface $clock
     * @param Session $session
     * @param RetrieverInterface $groups
     * @param Rule $rules
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly TimezoneInterface $clock,
        private readonly Session $session,
        private readonly RetrieverInterface $groups,
        private readonly Rule $rules
    ) {
    }

    /**
     * @inheritDoc
     */
    public function process(
        Collection $collection,
        array $attributeNames,
        ?ContextInterface $context = null
    ): Collection {
        $collection = parent::process($collection, $attributeNames, $context);
        // The deprecated tier_price GraphQL field expects a scalar, not the backend's row list.
        if (!in_array('price_range', $attributeNames, true) || in_array('tier_price', $attributeNames, true)
            || count($collection->getItems()) < 2
        ) {
            return $collection;
        }
        $store = $this->stores->getStore();
        if ((int) $store->getId() !== (int) $collection->getStoreId()) {
            return $collection;
        }

        $missing = [];
        $loadTiers = true;
        foreach ($collection->getItems() as $product) {
            if (!in_array($product->getTypeId(), ['simple', 'virtual'], true)
                || (int) $product->getStoreId() !== (int) $store->getId()
            ) {
                return $collection;
            }
            if ($product->hasData('tier_price') || $product->hasData('customer_group_id')) {
                $loadTiers = false;
            }
            if (!$product->hasData(CatalogRulePrice::PRICE_CODE)) {
                $missing[(int) $product->getId()] = $product;
            }
        }

        // Use the same group sources as Magento's TierPrice and CatalogRulePrice respectively.
        if ($loadTiers) {
            $collection->addTierPriceDataByGroupId((int) $this->groups->getCustomerGroupId());
        }
        if ($missing) {
            $prices = $this->rules->getRulePrices(
                $this->clock->scopeDate($store->getId()),
                $store->getWebsiteId(),
                $this->session->getCustomerGroupId(),
                array_keys($missing)
            );
            foreach ($missing as $id => $product) {
                // A miss must be explicit or CatalogRulePrice repeats the lookup on first access.
                $product->setData(CatalogRulePrice::PRICE_CODE, $prices[$id] ?? false);
            }
        }
        return $collection;
    }
}
