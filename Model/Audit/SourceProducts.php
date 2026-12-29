<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\ManualLinks;
use KramKit\AutomaticRelatedProducts\Model\PriceBand;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class SourceProducts
{
    /**
     * @param CollectionFactory $products
     * @param Catalog $catalog
     * @param Settings $settings
     * @param SourceAttributes $attributes
     * @param Visibility $visibility
     * @param StoreManagerInterface $stores
     * @param ManualLinks $links
     */
    public function __construct(
        private readonly CollectionFactory $products,
        private readonly Catalog $catalog,
        private readonly Settings $settings,
        private readonly SourceAttributes $attributes,
        private readonly Visibility $visibility,
        private readonly StoreManagerInterface $stores,
        private readonly ManualLinks $links
    ) {
    }

    /**
     * Load the next directly assigned products with the attributes used by either policy.
     *
     * @param int $storeId
     * @param int $categoryId
     * @param array|null $policy
     * @param int $afterId
     * @param int $size
     * @return list<Product>
     * @throws LocalizedException
     */
    public function load(int $storeId, int $categoryId, ?array $policy, int $afterId, int $size): array
    {
        $store = $this->stores->getStore($storeId);
        if (!$store->getId() || !$store->getIsActive()) {
            throw new LocalizedException(__('Choose an active store view.'));
        }
        if (!$this->catalog->activeCategories($storeId, [$categoryId])) {
            throw new LocalizedException(__('Choose an active category below the store view’s root category.'));
        }
        $rules = array_merge($this->settings->rules($storeId), $policy['rules'] ?? []);
        $products = $this->products->create()
            ->setStoreId($storeId)
            ->addWebsiteFilter([(int) $store->getWebsiteId()])
            ->addCategoriesFilter(['in' => [$categoryId]])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => $this->visibility->getVisibleInCatalogIds()])
            ->addAttributeToFilter('entity_id', ['gt' => $afterId])
            ->addAttributeToSelect($this->attributes->forRules($rules))
            ->addAttributeToSort('entity_id', 'ASC')
            ->setCurPage(1)
            ->setPageSize($size);

        $items = array_values($products->load()->addCategoryIds()->getItems());
        // The extra product establishes whether there is a next page.
        $page = array_slice($items, 0, $size - 1);
        $this->links->preload($page);
        if ($page && (new PriceBand())->needed($rules)) {
            $this->catalog->preloadSourcePrices($storeId, $page);
        }
        return $items;
    }
}
