<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Setup;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\CategoryRange;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

class Samples
{
    public const MAX_ASSIGNMENTS = 100;

    /**
     * @param CategoryRange $categories
     * @param CollectionFactory $products
     * @param StoreManagerInterface $stores
     * @param Visibility $visibility
     * @param Catalog $catalog
     */
    public function __construct(
        private readonly CategoryRange $categories,
        private readonly CollectionFactory $products,
        private readonly StoreManagerInterface $stores,
        private readonly Visibility $visibility,
        private readonly Catalog $catalog
    ) {
    }

    /**
     * Seek the direct category-assignment index first, then apply Magento store filters to those IDs.
     *
     * Even a category containing mostly hidden products reads at most 101 assignment IDs.
     *
     * @param int $storeId
     * @param int $category
     * @param string[] $attributes
     * @return array{products: array, assignments: int, truncated: bool}
     */
    public function read(int $storeId, int $category, array $attributes): array
    {
        $ids = $this->categories->read([$category], true, null, self::MAX_ASSIGNMENTS + 1);
        $truncated = count($ids) > self::MAX_ASSIGNMENTS;
        $ids = array_slice($ids, 0, self::MAX_ASSIGNMENTS);
        if (!$ids) {
            return ['products' => [], 'assignments' => 0, 'truncated' => false];
        }

        $websiteId = (int) $this->stores->getStore($storeId)->getWebsiteId();
        $collection = $this->products->create()
            ->setStoreId($storeId)
            ->addWebsiteFilter([$websiteId])
            ->addIdFilter($ids)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => $this->visibility->getVisibleInCatalogIds()])
            ->addAttributeToSelect($attributes)
            ->addAttributeToSort('entity_id', 'ASC');

        $products = [];
        foreach ($collection as $product) {
            $options = [];
            foreach ($attributes as $code) {
                $value = $product->getData($code);
                $options[$code] = is_numeric($value) && (int) $value > 0 ? (int) $value : null;
            }
            $products[(int) $product->getId()] = [
                'sku' => (string) $product->getSku(),
                'options' => $options
            ];
        }
        return ['products' => $products, 'assignments' => count($ids), 'truncated' => $truncated];
    }

    /**
     * Check the same website inventory used by storefront recommendation selection.
     *
     * @param int $storeId
     * @param array $products
     * @return array<string, bool>
     */
    public function salable(int $storeId, array $products): array
    {
        return $this->catalog->salable($storeId, array_values(array_column($products, 'sku')));
    }
}
