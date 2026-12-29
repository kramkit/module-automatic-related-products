<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;

class StorefrontProducts
{
    /**
     * @param CollectionFactory $products
     * @param Visibility $visibility
     * @param Catalog $catalog
     * @param Settings $settings
     * @param SourceAttributes $attributes
     * @param ManualLinks $links
     * @param VariantLinks $variants
     */
    public function __construct(
        private readonly CollectionFactory $products,
        private readonly Visibility $visibility,
        private readonly Catalog $catalog,
        private readonly Settings $settings,
        private readonly SourceAttributes $attributes,
        private readonly ManualLinks $links,
        private readonly VariantLinks $variants
    ) {
    }

    /**
     * Find eligible source products in the selected store.
     *
     * @param int $storeId
     * @param string[] $skus
     * @param array|null $rules Rules of an explicit selection policy, when supplied
     * @return array<string,Product>
     */
    public function bySkus(int $storeId, array $skus, ?array $rules = null): array
    {
        $products = [];
        foreach ($this->load($storeId, 'sku', $skus, $rules) as $product) {
            $products[$product->getSku()] = $product;
        }
        return $products;
    }

    /**
     * Resolve explicit parent and child SKUs without broadening normal storefront visibility.
     *
     * @param int $storeId
     * @param array $pairs Each keyed selection provides sku and selected_sku
     * @param array|null $rules
     * @param array<array-key,string> $plainSkus Standalone SKUs with distinct request keys
     * @return array<array-key, Product>
     */
    public function bySelections(
        int $storeId,
        array $pairs,
        ?array $rules = null,
        array $plainSkus = []
    ): array {
        return $this->selected($storeId, 'sku', $pairs, $rules, array_diff_key($plainSkus, $pairs));
    }

    /**
     * Resolve one complete storefront selection by Magento product IDs.
     *
     * @param int $storeId
     * @param int $parentId
     * @param int $childId
     * @return Product|null
     */
    public function bySelectionIds(int $storeId, int $parentId, int $childId): ?Product
    {
        return $this->byVariantIds($storeId, [['parent_id' => $parentId, 'selected_id' => $childId]])[0] ?? null;
    }

    /**
     * Validate configurable quote lines in one batch, preserving separate siblings and their order.
     *
     * @param int $storeId
     * @param array $pairs Each keyed selection provides parent_id and selected_id
     * @return array<array-key, Product>
     */
    public function byVariantIds(int $storeId, array $pairs): array
    {
        return $this->selected($storeId, 'entity_id', $pairs, null);
    }

    /**
     * Batch both roles in one store collection. Keys must match exactly even with case-insensitive SQL.
     *
     * @param int $storeId
     * @param string $field
     * @param array $pairs
     * @param array|null $rules
     * @param array<array-key,string> $plainSkus
     * @return array<array-key, Product>
     */
    private function selected(
        int $storeId,
        string $field,
        array $pairs,
        ?array $rules,
        array $plainSkus = []
    ): array {
        if (!$storeId || (!$pairs && !$plainSkus)) {
            return [];
        }
        [$parentField, $childField] = $field === 'sku' ? ['sku', 'selected_sku'] : ['parent_id', 'selected_id'];
        $parentKeys = array_fill_keys(array_column($pairs, $parentField), true);
        $childKeys = array_fill_keys(array_column($pairs, $childField), true);
        $rules ??= $this->settings->rules($storeId);
        $codes = $this->attributes->forRules($rules);
        $keys = array_keys($parentKeys + $childKeys + array_fill_keys($plainSkus, true));
        $values = $field === 'sku' ? array_map('strval', $keys) : $keys;
        $loaded = $this->load($storeId, $field, $values, $rules, $codes);
        $visible = $this->visibility->getVisibleInCatalogIds();
        $link = $this->variants->linkField();
        $parents = $children = [];
        foreach ($loaded as $product) {
            $key = $field === 'sku' ? $product->getSku() : (int) $product->getId();
            if (isset($parentKeys[$key]) && $product->getTypeId() === Configurable::TYPE_CODE
                && in_array((int) $product->getVisibility(), $visible, true)
            ) {
                $parents[$key] = $product;
            } elseif (isset($childKeys[$key])
                && in_array($product->getTypeId(), [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL], true)
            ) {
                $children[$key] = $product;
            }
        }
        $valid = $this->variants->valid(
            array_map(static fn (Product $p): int => (int) $p->getData($link), array_values($parents)),
            array_map(static fn (Product $p): int => (int) $p->getId(), array_values($children))
        );
        $linked = $skus = [];
        foreach ($pairs as $key => $pair) {
            $parent = $parents[$pair[$parentField]] ?? null;
            $child = $children[$pair[$childField]] ?? null;
            if (!$parent || !$child || !isset($valid[(int) $parent->getData($link)][(int) $child->getId()])) {
                continue;
            }
            $linked[$key] = [$parent, $child];
            $skus[$parent->getId()] = (string) $parent->getSku();
            $skus[$child->getId()] = (string) $child->getSku();
        }
        $plain = $plainSkus ? $this->visibleSources($storeId, $plainSkus, $loaded, $visible) : [];
        foreach ($plain as $product) {
            $skus[$product->getId()] = (string) $product->getSku();
        }
        if (!$skus) {
            return [];
        }
        // Inventory providers may resolve reservations per SKU. Check each eligible SKU once.
        $stock = $this->catalog->salable($storeId, array_values($skus));
        $matches = $members = $priced = [];
        foreach ($linked as $key => [$parent, $child]) {
            if (!($stock[$parent->getSku()] ?? false) || !($stock[$child->getSku()] ?? false)) {
                continue;
            }
            $matches[$key] = [$parent, $child];
            $members[$parent->getId()] = $parent;
            $members[$child->getId()] = $priced[$child->getId()] = $child;
        }
        $sources = [];
        foreach ($plain as $key => $product) {
            if ($stock[$product->getSku()] ?? false) {
                $sources[$key] = $members[$product->getId()] = $priced[$product->getId()] = $product;
            }
        }
        if (!$members) {
            return [];
        }
        $this->links->preload($members);
        if ((new PriceBand())->needed($rules)) {
            $this->catalog->preloadSourcePrices($storeId, $priced);
        }
        foreach ($matches as $key => [$parent, $child]) {
            // Keep the parent's categories, identity and purchase history isolated from sibling selections.
            $source = clone $parent;
            foreach ($codes as $code) {
                $source->setData($code, $child->getData($code));
            }
            $source->setData(Catalog::SOURCE_PRICE, $child->getData(Catalog::SOURCE_PRICE));
            $source->setData('related_product_ids', [
                ...$parent->getRelatedProductIds(),
                ...$child->getRelatedProductIds(),
                (int) $child->getId()
            ]);
            $source->setData('up_sell_product_ids', [
                ...$parent->getUpSellProductIds(),
                ...$child->getUpSellProductIds()
            ]);
            $sources[$key] = $source;
        }
        return $sources;
    }

    /**
     * Retain the catalog visibility and root category restriction of a standalone lookup.
     *
     * The mixed collection also contains hidden children, so only project the visible IDs here.
     *
     * @param int $storeId
     * @param array $requests
     * @param Product[] $loaded
     * @param int[] $visible
     * @return Product[]
     */
    private function visibleSources(int $storeId, array $requests, array $loaded, array $visible): array
    {
        $wanted = array_fill_keys($requests, true);
        $ids = $products = [];
        foreach ($loaded as $product) {
            if (isset($wanted[$product->getSku()]) && in_array((int) $product->getVisibility(), $visible, true)) {
                $ids[] = (int) $product->getId();
                $products[$product->getSku()] = $product;
            }
        }
        if (!$ids) {
            return [];
        }
        $allowed = $this->products->create()->setStoreId($storeId)->addStoreFilter($storeId)
            ->addIdFilter($ids)->setVisibility($visible)->getAllIds();
        $allowed = array_fill_keys($allowed, true);
        $result = [];
        foreach ($requests as $key => $sku) {
            if (isset($products[$sku], $allowed[$products[$sku]->getId()])) {
                $result[$key] = $products[$sku];
            }
        }
        return $result;
    }

    /**
     * Find eligible source products for cart lines.
     *
     * @param int $storeId
     * @param int[] $ids
     * @return array<int,Product>
     */
    public function byIds(int $storeId, array $ids): array
    {
        $products = [];
        foreach ($this->load($storeId, 'entity_id', $ids) as $product) {
            $products[(int) $product->getId()] = $product;
        }
        return $products;
    }

    /**
     * Load store attributes and check website stock in one batch for the requested sources.
     *
     * @param int $storeId
     * @param string $attribute
     * @param array $values
     * @param array|null $rules
     * @param string[]|null $variantCodes When supplied, validate visibility and stock during pair resolution
     * @return Product[]
     */
    private function load(
        int $storeId,
        string $attribute,
        array $values,
        ?array $rules = null,
        ?array $variantCodes = null
    ): array {
        if (!$storeId || !$values) {
            return [];
        }

        $rules ??= $this->settings->rules($storeId);
        $codes = $variantCodes ?? $this->attributes->forRules($rules);
        $needsPrices = (new PriceBand())->needed($rules);
        $collection = $this->products->create()
            ->setStoreId($storeId)
            ->addStoreFilter($storeId)
            ->addAttributeToFilter($attribute, ['in' => $values])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToSelect(array_merge(
                ['sku', 'type_id', 'status', 'visibility'],
                $codes
            ), count($codes) <= 2 ? 'left' : false);
        $this->links->checkPresence($collection);
        if ($needsPrices) {
            $this->catalog->joinSourcePrices($storeId, $collection);
        }
        if ($variantCodes === null) {
            $collection->setVisibility($this->visibility->getVisibleInCatalogIds());
        }
        $products = $collection->load()->addCategoryIds()->getItems();
        if ($variantCodes !== null) {
            return $products;
        }
        $salable = $this->catalog->salable($storeId, array_map(
            static fn (Product $product): string => (string) $product->getSku(),
            array_values($products)
        ));
        $available = array_filter(
            $products,
            static fn (Product $product): bool => $salable[$product->getSku()] ?? false
        );
        $this->links->preload($available);
        if ($available && $needsPrices) {
            $this->catalog->preloadSourcePrices($storeId, $available);
        }
        return $available;
    }
}
