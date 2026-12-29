<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductLink\Data\ListCriteria;
use Magento\Catalog\Model\ProductLink\ProductLinkQuery;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\DB\Sql\Expression;

/** Load native exclusions on the same product instances used for selection. */
class ManualLinks
{
    private const HAS_LINKS = 'kramkit_related_has_links';

    /**
     * @param ProductLinkQuery $query
     */
    public function __construct(private readonly ProductLinkQuery $query)
    {
    }

    /**
     * Check native link presence as part of the bounded source lookup.
     *
     * Any link keeps the normal provider path. Staged catalogs use their own link identifiers.
     *
     * @param Collection $collection
     * @return void
     */
    public function checkPresence(Collection $collection): void
    {
        $resource = $collection->getResource();
        if ($resource->getLinkField() !== 'entity_id') {
            return;
        }
        $links = $collection->getConnection()->select()
            ->from(['manual_links' => $resource->getTable('catalog_product_link')], [new Expression('1')])
            ->where('manual_links.product_id = e.entity_id');
        $collection->getSelect()->columns([self::HAS_LINKS => new Expression('EXISTS (' . $links . ')')]);
    }

    /**
     * Let the native map provider reuse proven empty sets on the source instance.
     *
     * Leave existing data and getter overrides intact. Still run the provider for every source.
     *
     * @param Product $product
     * @return void
     */
    private function applyPresence(Product $product): void
    {
        if (!$product->hasData(self::HAS_LINKS)) {
            return;
        }
        $present = $product->getData(self::HAS_LINKS);
        $product->unsetData(self::HAS_LINKS);
        if ($present !== 0 && $present !== '0') {
            return;
        }
        foreach (['related_products', 'up_sell_products'] as $key) {
            if (!$product->hasData($key)) {
                $product->setData($key, []);
            }
        }
    }

    /**
     * Magento's link provider populates the related and up-sell collections on each source.
     *
     * The normal product getters still resolve anything a custom provider did not populate.
     *
     * @param Product[] $products
     * @return void
     * @throws \Throwable
     */
    public function preload(array $products): void
    {
        foreach (array_chunk($products, 100) as $batch) {
            $criteria = [];
            foreach ($batch as $product) {
                $this->applyPresence($product);
                $criteria[] = new ListCriteria((string) $product->getSku(), ['related', 'upsell'], $product);
            }
            try {
                $results = $this->query->search($criteria);
            } catch (\Exception) {
                // Some Magento collections reject the same linked ID on two sources.
                // Retry through native single-product loaders and propagate any individual failure.
                foreach ($batch as $product) {
                    $product->getRelatedProductIds();
                    $product->getUpSellProductIds();
                }
                continue;
            }
            foreach ($results as $result) {
                if ($result->getError()) {
                    throw $result->getError();
                }
            }
        }
    }
}
