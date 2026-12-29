<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\Config;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as Categories;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as Products;
use Magento\InventorySalesApi\Api\AreProductsSalableInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

class Catalog
{
    public const SOURCE_PRICE = 'kramkit_related_indexed_min_price';
    private const PRICE_OPTION_PREFIX = 1024;

    /**
     * @param Categories $categories
     * @param Products $products
     * @param SourceAttributes $attributes
     * @param Config $catalogConfig
     * @param Visibility $visibility
     * @param StoreManagerInterface $stores
     * @param StockResolverInterface $stocks
     * @param AreProductsSalableInterface $availability
     * @param ProductResource $productResource
     * @param CandidateWindow $windows
     * @param OptionRange $optionRange
     * @param PriceRange $prices
     */
    public function __construct(
        private readonly Categories $categories,
        private readonly Products $products,
        private readonly SourceAttributes $attributes,
        private readonly Config $catalogConfig,
        private readonly Visibility $visibility,
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $stocks,
        private readonly AreProductsSalableInterface $availability,
        private readonly ProductResource $productResource,
        private readonly CandidateWindow $windows,
        private readonly OptionRange $optionRange,
        private readonly PriceRange $prices
    ) {
    }

    /**
     * Resolve active categories under the current root, excluding the root itself.
     *
     * @param int $storeId
     * @param int[] $ids
     * @return int[]
     */
    public function activeCategories(int $storeId, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rootId = (int) $this->stores->getStore($storeId)->getRootCategoryId();
        $categories = $this->categories->create()
            ->setStoreId($storeId)
            ->addIdFilter($ids)
            ->addAttributeToFilter('path', ['like' => '1/' . $rootId . '/%'])
            ->addAttributeToFilter('is_active', 1);
        return array_map('intval', $categories->getAllIds());
    }

    /**
     * Resolve only merchant dropdowns with integer option IDs.
     *
     * @param Product $product
     * @param string[] $codes
     * @return array<string,int|null>
     */
    public function options(Product $product, array $codes): array
    {
        $options = [];
        foreach ($this->attributes->supportedCodes($codes) as $code) {
            $value = $product->getData($code);
            $options[$code] = is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        }
        return $options;
    }

    /**
     * Load source prices alongside the store collection when native price dimensions are available.
     *
     * @param int $storeId
     * @param Collection $collection
     * @return void
     */
    public function joinSourcePrices(int $storeId, Collection $collection): void
    {
        $this->prices->joinSources($storeId, $collection);
    }

    /**
     * Attach the batch's scoped price to each source, including an explicit missing result.
     *
     * @param int $storeId
     * @param Product[] $products
     * @return void
     */
    public function preloadSourcePrices(int $storeId, array $products): void
    {
        $band = new PriceBand();
        $missing = [];
        foreach ($products as $product) {
            if ($product->hasData(PriceRange::JOINED_PRICE)) {
                $price = $product->getData(PriceRange::JOINED_PRICE);
                $product->unsetData(PriceRange::JOINED_PRICE);
                $product->setData(self::SOURCE_PRICE, $band->decimal($price));
            } else {
                $missing[] = $product;
            }
        }
        if (!$missing) {
            return;
        }
        $ids = array_map(static fn (Product $product): int => (int) $product->getId(), $missing);
        $prices = $this->indexedPrices($storeId, $ids);
        foreach ($missing as $product) {
            $product->setData(self::SOURCE_PRICE, $prices[(int) $product->getId()] ?? null);
        }
    }

    /**
     * Estimate reuse from already loaded sources without fetching prices or making eligibility decisions.
     *
     * @param Product[] $sources
     * @param array $step
     * @return bool
     */
    public function hasPriceSpread(array $sources, array $step): bool
    {
        $prices = [];
        foreach ($sources as $source) {
            $price = $source->getData(self::SOURCE_PRICE);
            if ($price === null || ($step['attribute'] !== ''
                && (int) $source->getData($step['attribute']) !== $step['option_id'])
            ) {
                continue;
            }
            $prices[$price] = true;
            if (count($prices) >= 4) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reuse the batch result or read a single source in its product page or preview scope.
     *
     * @param Product $source
     * @return string|null
     */
    public function sourcePrice(Product $source): ?string
    {
        if ($source->hasData(self::SOURCE_PRICE)) {
            return $source->getData(self::SOURCE_PRICE);
        }
        $id = (int) $source->getId();
        return $this->indexedPrices((int) $source->getStoreId(), [$id])[$id] ?? null;
    }

    /**
     * Read prices with Magento's active website and customer-group index dimensions.
     *
     * @param int $storeId
     * @param int[] $ids
     * @return array<int,string>
     */
    public function indexedPrices(int $storeId, array $ids): array
    {
        return $this->prices->forProducts($storeId, $ids);
    }

    /**
     * Read a partial pool for nearby source prices, in the same order as the full selection.
     *
     * A partial pool cannot prove that a source has no more matches. The caller checks each
     * source's own band, omitted IDs and stock before accepting a full shelf.
     *
     * @param int $storeId
     * @param array $step
     * @param string[] $excluded
     * @param array $bounds
     * @return Product[]
     */
    public function pricedPool(int $storeId, array $step, array $excluded, array $bounds): array
    {
        $ids = $this->prices->prefix($storeId, $step['order'] === 'oldest', 64, $bounds);
        if (!$ids) {
            return [];
        }
        return $this->loadWindow($storeId, $bounds + $step, [], $excluded, count($ids), [], $ids);
    }

    /**
     * Apply catalog filters before the bounded stock check and hydrate a single window.
     *
     * @param int $storeId
     * @param array<string,mixed> $step
     * @param int[] $omitIds
     * @param string[] $omitSkus
     * @param int $window
     * @return Product[]
     */
    public function candidates(int $storeId, array $step, array $omitIds, array $omitSkus, int $window): array
    {
        // A fully reserved fallback cannot match, even with pins. Avoid scanning a whole category to prove it.
        if ($step['reserved'] || !empty($step['price_reserved'])) {
            $step['category_ids'] = array_values(array_diff(
                $step['category_ids'],
                $step['reserved'],
                $step['price_reserved'] ?? []
            ));
            if (!$step['category_ids']) {
                return [];
            }
        }
        $priorities = [];
        if ($step['pins']) {
            $ids = $this->productResource->getProductsIdsBySkus($step['pins']);
            foreach ($step['pins'] as $sku) {
                if (isset($ids[$sku])) {
                    $priorities[(int) $ids[$sku]] = count($priorities);
                }
            }
        }
        foreach ($step['ranked_ids'] as $id) {
            $priorities[(int) $id] ??= count($priorities);
        }

        $load = fn (array $ids, int $size): array => $this->loadWindow(
            $storeId,
            $step,
            $omitIds,
            $omitSkus,
            $size,
            $priorities,
            $ids
        );
        $bounds = array_intersect_key($step, ['min_indexed_price' => true, 'max_indexed_price' => true]);
        if (!empty($step['probe_price_prefix'])) {
            $items = $this->windows->firstPriced($storeId, $step['order'], $window, $load, $bounds);
            if ($items !== null) {
                return $items;
            }
        }
        $matching = null;
        if ($step['attribute'] !== '') {
            $matching = $this->optionRange->read(
                $step['attribute'],
                $step['option_id'],
                $step['order'] === 'oldest',
                $step['category_ids']
            );
        }
        $items = $this->windows->collect(
            $storeId,
            $step['category_ids'],
            $step['order'],
            array_keys($priorities),
            $window,
            $load,
            $matching,
            $bounds
        );
        if ($items !== null) {
            return $items;
        }
        if ($matching === null && $step['attribute'] !== '' && in_array($step['order'], ['oldest', 'newest'], true)) {
            // A narrow price band can exhaust a short option prefix even on a very large target.
            $size = isset($step['source_indexed_price']) ? self::PRICE_OPTION_PREFIX : $window * 4;
            $ids = $this->optionRange->prefix(
                $step['attribute'],
                $step['option_id'],
                $step['order'] === 'oldest',
                $size
            );
            if ($ids !== null) {
                if (!$ids) {
                    return [];
                }
                $items = $load(array_values(array_unique([...$ids, ...array_keys($priorities)])), $window);
                if (count($ids) < $size || count($items) === $window) {
                    return $items;
                }
            }
        }
        if ($step['attribute'] !== '') {
            $intersection = $this->optionRange->intersection(
                $step['attribute'],
                $step['option_id'],
                $step['category_ids'],
                !empty($step['reuse_empty']) ? $storeId : null
            );
            if ($intersection !== null) {
                return $intersection ? $load($intersection, $window) : [];
            }
        }
        return $load([], $window);
    }

    /**
     * Inspect one SKU with the same scoped collection independently of its rank or sample position.
     *
     * @param int $storeId
     * @param array $step
     * @param int $candidateId
     * @return bool
     */
    public function qualifies(int $storeId, array $step, int $candidateId): bool
    {
        if ($candidateId <= 0 || $storeId <= 0 || !$step['category_ids']) {
            return false;
        }
        $step += ['order' => 'newest', 'guards' => [], 'reserved' => []];
        return $this->loadWindow($storeId, $step, [], [], 1, [], [$candidateId]) !== [];
    }

    /**
     * Apply all scope and eligibility filters to every candidate, including pins and purchase signals.
     *
     * @param int $storeId
     * @param array $step
     * @param int[] $omitIds
     * @param string[] $omitSkus
     * @param int $window
     * @param int[] $priorities
     * @param int[] $ids
     * @return Product[]
     */
    private function loadWindow(
        int $storeId,
        array $step,
        array $omitIds,
        array $omitSkus,
        int $window,
        array $priorities,
        array $ids
    ): array {
        if ($ids && $omitIds) {
            // Remove source-specific exclusions before sending the ID range to Magento.
            $ids = array_values(array_diff($ids, $omitIds));
            if (!$ids) {
                return [];
            }
        }
        $filterThreshold = !empty($step['selection_only']) ? 512 : 1024;
        if (count($ids) > $filterThreshold && $step['attribute'] !== '') {
            $ids = $this->optionRange->filterIds($step['attribute'], $step['option_id'], $ids);
            if (!$ids) {
                return [];
            }
        }
        $collection = $this->products->create()
            ->setStoreId($storeId)
            ->addStoreFilter($storeId)
            ->addCategoriesFilter(['in' => $step['category_ids']])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->setVisibility($this->visibility->getVisibleInCatalogIds())
            ->addFinalPrice();
        if (empty($step['selection_only'])) {
            $collection->addAttributeToSelect($this->catalogConfig->getProductAttributes())
                ->addAttributeToSelect(['name', 'small_image', 'small_image_label', 'required_options', 'has_options'])
                ->addTaxPercents()
                ->addUrlRewrite();
        }
        if ((new PriceBand())->configured($step)) {
            if (!isset($step['source_indexed_price']) || $this->prices->indexTable($collection) === null) {
                return [];
            }
            $select = $collection->getSelect();
            $select->where('price_index.min_price >= CAST(? AS DECIMAL(26,10))', $step['min_indexed_price'] ?? '0');
            if (isset($step['max_indexed_price'])) {
                $select->where('price_index.min_price <= CAST(? AS DECIMAL(26,10))', $step['max_indexed_price']);
            }
        }
        if (!$ids && $omitIds) {
            $collection->addIdFilter($omitIds, true);
        }
        if ($ids) {
            $collection->addIdFilter($ids);
        }
        if ($omitSkus) {
            $collection->addAttributeToFilter('sku', ['nin' => $omitSkus]);
        }
        if ($step['attribute'] !== '') {
            $collection->addAttributeToFilter($step['attribute'], ['eq' => $step['option_id']]);
        }
        $reserved = $step['reserved'];
        if (isset($step['price_reserved'])) {
            $reserved = array_values(array_unique(array_merge($reserved, $step['price_reserved'])));
        }
        if ($reserved) {
            $collection->addCategoriesFilter(['nin' => $reserved]);
        }
        foreach ($step['guards'] as $guard) {
            if ($guard['option_id'] !== null) {
                $collection->addAttributeToSelect($guard['attribute']);
            }
        }
        if ($priorities) {
            $collection->getSelect()->order(
                $collection->getConnection()->getCaseSql('e.entity_id', $priorities, count($priorities))
            );
        }
        if (in_array($step['order'], ['price_asc', 'price_desc'], true)) {
            $collection->setOrder('price', $step['order'] === 'price_asc' ? 'ASC' : 'DESC');
        }
        $collection->addAttributeToSort('entity_id', $step['order'] === 'oldest' ? 'ASC' : 'DESC')
            ->setPageSize($window)->setCurPage(1);
        $collection->load();
        if ($step['guards']) {
            $collection->addCategoryIds();
        }
        return array_values($collection->getItems());
    }

    /**
     * Check the website stock for this window. Missing responses fail closed.
     *
     * @param int $storeId
     * @param string[] $skus
     * @return array<string,bool>
     */
    public function salable(int $storeId, array $skus): array
    {
        if (!$skus) {
            return [];
        }
        $websiteId = $this->stores->getStore($storeId)->getWebsiteId();
        $website = $this->stores->getWebsite($websiteId);
        $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, (string) $website->getCode());
        $result = [];
        foreach ($this->availability->execute($skus, (int) $stock->getStockId()) as $item) {
            $result[$item->getSku()] = $item->isSalable();
        }
        return $result;
    }
}
