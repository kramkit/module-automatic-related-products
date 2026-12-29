<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Cart;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\LinkFactory;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\RelatedProducts;

class CrossSells
{
    private const MAX_SOURCE_PRODUCTS = 8;

    /**
     * @param Settings $settings
     * @param StorefrontProducts $sources
     * @param Recommender $recommender
     * @param RelatedProducts $relatedProducts
     * @param CollectionFactory $products
     * @param LinkFactory $links
     * @param MetadataPool $metadata
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly StorefrontProducts $sources,
        private readonly Recommender $recommender,
        private readonly RelatedProducts $relatedProducts,
        private readonly CollectionFactory $products,
        private readonly LinkFactory $links,
        private readonly MetadataPool $metadata
    ) {
    }

    /**
     * Build a single shelf from eligible top-level items in quote order.
     *
     * @param Quote $quote
     * @param int $storeId
     * @return Product[]
     */
    public function select(Quote $quote, int $storeId): array
    {
        if (!$storeId || (int) $quote->getStoreId() !== $storeId) {
            return [];
        }

        $useVariants = $this->settings->variantsEnabled($storeId);
        $cartIds = [];
        $cartItems = [];
        $sourceKeys = [];
        $sourceIds = [];
        $variantPairs = [];
        foreach ($quote->getItemsCollection() as $item) {
            $id = (int) $item->getProductId();
            if ($item->isDeleted() || !$id) {
                continue;
            }
            $cartItems[] = $item;
            $cartIds[$id] = true;
            if ($item->getParentItemId() || $item->getParentItem() || count($sourceKeys) >= self::MAX_SOURCE_PRODUCTS) {
                continue;
            }
            if ($useVariants && $item->getRealProductType() === Configurable::TYPE_CODE) {
                $childId = $this->selectedChildId($item);
                if ($childId === null) {
                    continue;
                }
                $key = $id . ':' . $childId;
                $variantPairs[$key] = ['parent_id' => $id, 'selected_id' => $childId];
                $sourceKeys[$key] = true;
            } else {
                $sourceIds[$id] = $id;
                $sourceKeys[$id] = true;
            }
        }

        $sources = $sourceIds ? $this->sources->byIds($storeId, array_values($sourceIds)) : [];
        if ($variantPairs) {
            $sources += $this->sources->byVariantIds($storeId, $variantPairs);
        }
        if (!$sources) {
            return [];
        }

        $relatedIds = array_map('intval', $this->relatedProducts->getRelatedProductIds($cartItems));
        $omit = $cartIds + array_fill_keys($relatedIds, true);
        $omit += array_fill_keys($this->manualCrossSellIds($storeId, array_keys($omit)), true);
        $limit = $this->settings->limit($storeId);
        $results = [];
        foreach (array_keys($sourceKeys) as $key) {
            if (!isset($sources[$key])) {
                continue;
            }
            $selection = $this->recommender->select(
                $sources[$key],
                omitIds: array_keys($omit),
                withExplanation: false,
                allowEmptyCache: true
            );
            foreach ($selection->items as $product) {
                $id = (int) $product->getId();
                if (isset($omit[$id])) {
                    continue;
                }
                $omit[$id] = true;
                $results[] = $product;
                if (count($results) >= $limit) {
                    return $results;
                }
            }
        }
        return $results;
    }

    /**
     * Read the single active child assigned to this exact quote line by Magento.
     *
     * @param Item $item
     * @return int|null
     */
    private function selectedChildId(Item $item): ?int
    {
        $selectedId = null;
        foreach ($item->getChildren() as $child) {
            if ($child->isDeleted()) {
                continue;
            }
            $childId = (int) $child->getProductId();
            if ($selectedId !== null || $child->getParentItem() !== $item
                || $childId <= 0 || $childId === (int) $item->getProductId()
            ) {
                return null;
            }
            $selectedId = $childId;
        }
        return $selectedId;
    }

    /**
     * Reserve native manual cross-sells from the cart and Magento's related cart products.
     *
     * @param int $storeId
     * @param int[] $productIds
     * @return int[]
     */
    private function manualCrossSellIds(int $storeId, array $productIds): array
    {
        $linkField = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $sources = $this->products->create()->setStoreId($storeId)->addIdFilter($productIds);
        $linkIds = array_filter($sources->getColumnValues($linkField));
        if (!$linkIds) {
            return [];
        }

        $links = $this->links->create()->useCrossSellLinks()->getLinkCollection()
            ->addLinkTypeIdFilter()
            ->addFieldToFilter('product_id', ['in' => $linkIds]);
        return array_map('intval', $links->getColumnValues('linked_product_id'));
    }
}
