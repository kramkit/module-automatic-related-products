<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Resolver;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Audit\PriceWindows;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\CatalogGraphQl\Model\Resolver\Product\ProductFieldsSelector;
use Magento\CatalogGraphQl\Model\Resolver\Products\DataProvider\Product as ProductDataProvider;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\Resolver\BatchResolverInterface;
use Magento\Framework\GraphQl\Query\Resolver\BatchResponse;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;
use Magento\GraphQl\Model\Query\ContextInterface as StoreContextInterface;
use Magento\Store\Model\StoreManagerInterface;

class RelatedProducts implements BatchResolverInterface
{
    public const MAX_SOURCE_SKUS = 8;

    /**
     * @param Settings $settings
     * @param StorefrontProducts $sources
     * @param Recommender $recommender
     * @param ProductFieldsSelector $productFields
     * @param ProductDataProvider $products
     * @param SearchCriteriaBuilder $criteria
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly StorefrontProducts $sources,
        private readonly Recommender $recommender,
        private readonly ProductFieldsSelector $productFields,
        private readonly ProductDataProvider $products,
        private readonly SearchCriteriaBuilder $criteria,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * @inheritDoc
     */
    public function resolve(ContextInterface $context, Field $field, array $requests): BatchResponse
    {
        $response = new BatchResponse();
        $requested = [];
        $pairs = [];
        foreach ($requests as $request) {
            $args = $request->getArgs();
            $sku = (string) ($args['sku'] ?? '');
            $selected = $args['selected_sku'] ?? null;
            if (!$this->isValidSku($sku) || ($selected !== null && !$this->isValidSku($selected))) {
                $response->addResponse($request, []);
                continue;
            }
            $key = $sku;
            if ($selected !== null) {
                // Control characters cannot occur in a valid SKU. Preserve aliases for each distinct pair.
                $key = $sku . "\0" . $selected;
                $pairs[$key] = ['sku' => $sku, 'selected_sku' => $selected];
            }
            $requested[$key][] = $request;
        }
        if (!$requested) {
            return $response;
        }
        $selections = $this->selectIds($context, array_keys($requested), $pairs);
        $itemsBySku = $this->hydrate($context, $field, $selections, $requested);
        foreach ($requested as $sku => $aliases) {
            foreach ($aliases as $alias) {
                $response->addResponse($alias, $itemsBySku[$sku] ?? []);
            }
        }
        return $response;
    }

    /**
     * Both GraphQL shapes use identical source checks, policy decisions and ordered IDs.
     *
     * @param ContextInterface $context
     * @param array $skus Distinct validated input keys, including numeric SKUs
     * @param array $pairs Explicit parent and variant selections indexed by their batch key
     * @return array<string|int, int[]>
     */
    public function selectIds(ContextInterface $context, array $skus, array $pairs = []): array
    {
        $storeId = (int) $this->stores->getStore()->getId();
        if (!$skus || !$context instanceof StoreContextInterface || !$storeId
            || !$this->settings->isEnabled($storeId)
        ) {
            return [];
        }
        if (count($skus) > self::MAX_SOURCE_SKUS) {
            throw new GraphQlInputException(__('Request recommendations for at most %1 SKUs.', self::MAX_SOURCE_SKUS));
        }

        $keys = array_fill_keys($skus, true);
        $pairs = array_intersect_key($pairs, $keys);
        $plain = array_diff_key($keys, $pairs);
        $plainSkus = array_map('strval', array_keys($plain));
        $sources = $pairs
            ? $this->sources->bySelections($storeId, $pairs, null, array_combine($plainSkus, $plainSkus))
            : array_intersect_key($this->sources->bySkus($storeId, $plainSkus), $keys);
        $page = count($sources) > 1 ? new PageCache(new PriceWindows($sources)) : new PageCache(shareWindows: false);
        $selections = [];
        foreach ($sources as $sku => $source) {
            $selections[$sku] = array_map(
                static fn (Product $product): int => (int) $product->getId(),
                $this->recommender->select(
                    $source,
                    page: $page,
                    withExplanation: false,
                    allowEmptyCache: true,
                    selectionOnly: true
                )->items
            );
        }

        return $selections;
    }

    /**
     * Hydrate unique products once, preserving every alias's requested fields and each list's order.
     *
     * @param ContextInterface $context
     * @param Field $field
     * @param array $selections
     * @param array $requested
     * @return array
     */
    public function hydrate(ContextInterface $context, Field $field, array $selections, array $requested): array
    {
        if (!$context instanceof StoreContextInterface || !$selections) {
            return [];
        }
        $ids = array_values(array_unique(array_merge([], ...array_values($selections))));
        $products = [];
        if ($ids) {
            $attributes = [];
            foreach (array_intersect_key($requested, $selections) as $aliases) {
                foreach ($aliases as $alias) {
                    $attributes[] = $this->productFields->getProductFieldsFromInfo(
                        $alias->getInfo(),
                        $field->getName()
                    );
                }
            }
            $fields = array_values(array_unique(array_merge([], ...$attributes)));
            $products = $this->loadProducts($ids, $fields, $context);
        }
        $lists = [];
        foreach ($selections as $key => $selection) {
            $items = [];
            foreach ($selection as $id) {
                if (isset($products[$id])) {
                    $items[] = $products[$id];
                }
            }
            $lists[$key] = $items;
        }
        return $lists;
    }

    /**
     * Validate input before it reaches a product collection.
     *
     * @param string $sku
     * @return bool
     */
    public function isValidSku(string $sku): bool
    {
        return strlen($sku) <= 256 && trim($sku) !== '' && preg_match('/\A[^\p{Cc}]{1,64}\z/u', $sku) === 1;
    }

    /**
     * Hydrate requested fields with the same provider as Magento's native product resolvers.
     *
     * @param int[] $ids
     * @param string[] $attributes
     * @param StoreContextInterface $context
     * @return array<int,array<string,mixed>>
     */
    private function loadProducts(array $ids, array $attributes, StoreContextInterface $context): array
    {
        // Magento's product processor joins status itself. Check the hydrated value before returning it.
        $criteria = $this->criteria->addFilter('entity_id', $ids, 'in')->create();
        $products = [];
        foreach ($this->products->getList($criteria, $attributes, false, false, $context)->getItems() as $product) {
            if ((int) $product->getStatus() !== Status::STATUS_ENABLED) {
                continue;
            }
            $products[(int) $product->getId()] = $product->getData() + ['model' => $product];
        }
        return $products;
    }
}
