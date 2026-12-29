<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Option\CollectionFactory as Options;

class PreviewVariants
{
    private const PAGE_SIZE = 20;

    /**
     * @param CollectionFactory $products
     * @param VariantLinks $links
     * @param SourceAttributes $attributes
     * @param Catalog $catalog
     * @param Visibility $visibility
     * @param Options $options
     */
    public function __construct(
        private readonly CollectionFactory $products,
        private readonly VariantLinks $links,
        private readonly SourceAttributes $attributes,
        private readonly Catalog $catalog,
        private readonly Visibility $visibility,
        private readonly Options $options
    ) {
    }

    /**
     * Inspect one website-scoped page and, if requested, an exact linked child outside that page.
     *
     * @param Product $parent
     * @param int $websiteId
     * @param array $rules
     * @param string|null $selectedSku
     * @param int $after
     * @return array
     */
    public function inspect(Product $parent, int $websiteId, array $rules, ?string $selectedSku, int $after): array
    {
        $storeId = (int) $parent->getStoreId();
        $parentKey = (int) $parent->getData($this->links->linkField());
        $codes = $this->attributes->forRules($rules);

        $page = $this->children($storeId, $websiteId, $parentKey, $codes);
        $page->addAttributeToFilter('entity_id', ['gt' => $after])
            ->addAttributeToSort('entity_id', 'ASC')
            ->setPageSize(self::PAGE_SIZE + 1)
            ->setCurPage(1);
        $loaded = $page->getItems();
        $children = array_slice($loaded, 0, self::PAGE_SIZE, true);
        $next = count($loaded) > self::PAGE_SIZE ? (int) array_key_last($children) : null;

        $selectedId = null;
        foreach ($children as $id => $child) {
            if ($child->getSku() === $selectedSku) {
                $selectedId = (int) $id;
                break;
            }
        }
        $samples = $children;
        if ($selectedSku !== null && $selectedId === null) {
            $exact = $this->children($storeId, $websiteId, $parentKey, $codes)
                ->addAttributeToFilter('sku', ['eq' => $selectedSku])
                ->setPageSize(1)
                ->setCurPage(1)
                ->getFirstItem();
            if ($exact->getId() && $exact->getSku() === $selectedSku) {
                $selectedId = (int) $exact->getId();
                $samples[$selectedId] = $exact;
            }
        }

        $ids = array_map('intval', array_keys($samples));
        $valid = $this->links->valid([$parentKey], $ids)[$parentKey] ?? [];
        $stockSkus = [(string) $parent->getSku()];
        $childIssues = [];
        foreach ($samples as $id => $child) {
            $childIssues[$id] = match (true) {
                (int) $child->getStatus() !== Status::STATUS_ENABLED => 'disabled',
                !in_array($child->getTypeId(), [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL], true)
                    => 'unsupported_variant_type',
                !isset($valid[$id]) => 'incomplete_variant',
                default => null
            };
            if ($childIssues[$id] === null) {
                $stockSkus[] = (string) $child->getSku();
            }
        }
        $stock = $this->catalog->salable($storeId, $stockSkus);
        $prices = $this->catalog->indexedPrices($storeId, $ids);
        $parentIssue = match (true) {
            (int) $parent->getStatus() !== Status::STATUS_ENABLED => 'variant_parent_disabled',
            !in_array((int) $parent->getVisibility(), $this->visibility->getVisibleInCatalogIds(), true)
                => 'variant_parent_hidden',
            !($stock[$parent->getSku()] ?? false) => 'variant_parent_unavailable',
            default => null
        };

        $rows = [];
        $optionIds = [];
        foreach ($samples as $id => $child) {
            $sku = (string) $child->getSku();
            $fit = [];
            foreach ($codes as $code) {
                $value = $child->getData($code);
                $fit[$code] = is_numeric($value) && (int) $value > 0 ? (int) $value : null;
                if ($fit[$code] !== null) {
                    $optionIds[$fit[$code]] = true;
                }
            }
            $rows[$id] = [
                'sku' => $sku,
                'is_selected' => $id === $selectedId,
                'availability' => $childIssues[$id] ?? (($stock[$sku] ?? false) ? 'eligible_variant' : 'not_salable'),
                'fit' => $fit,
                'price' => $prices[$id] ?? null
            ];
        }
        $reference = $selectedId === null ? null : $rows[$selectedId];
        $labels = $this->optionLabels($storeId, array_keys($optionIds));
        $rows = array_intersect_key($rows, $children);
        foreach ($rows as $id => $row) {
            $rows[$id]['fit_issues'] = [];
            foreach ($row['fit'] as $code => $value) {
                if ($value === null) {
                    $rows[$id]['fit_issues'][$code] = 'variant_fit_missing';
                } elseif ($reference !== null && $value !== $reference['fit'][$code]) {
                    $rows[$id]['fit_issues'][$code] = 'variant_fit_different';
                }
            }
            $rows[$id]['price_issue'] = match (true) {
                $row['price'] === null => 'variant_price_missing',
                $reference !== null && $reference['price'] !== null
                    && bccomp($row['price'], $reference['price'], PriceBand::SCALE) !== 0 => 'variant_price_different',
                default => null
            };
        }
        return [
            'after' => $after,
            'next' => $next,
            'rows' => $rows,
            'reference' => $reference,
            'parent_issue' => $parentIssue,
            'option_labels' => $labels
        ];
    }

    /**
     * Load real linked products, including disabled children and children hidden individually.
     *
     * @param int $storeId
     * @param int $websiteId
     * @param int $parentKey
     * @param string[] $codes
     * @return Collection
     */
    private function children(int $storeId, int $websiteId, int $parentKey, array $codes): Collection
    {
        $children = $this->products->create()->setStoreId($storeId)->addWebsiteFilter([$websiteId])
            ->addAttributeToSelect(array_merge(['sku', 'type_id', 'status'], $codes));
        $children->getSelect()->joinInner(
            ['siblings' => $children->getTable('catalog_product_super_link')],
            'siblings.product_id = e.entity_id',
            []
        )->where('siblings.parent_id = ?', $parentKey);
        return $children;
    }

    /**
     * Load only the option labels in the current sample, with store fallback.
     *
     * @param int $storeId
     * @param int[] $ids
     * @return array<int,string>
     */
    private function optionLabels(int $storeId, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $labels = [];
        foreach ($this->options->create()->setIdFilter($ids)->setStoreFilter($storeId)->toOptionArray() as $option) {
            $labels[(int) $option['value']] = (string) $option['label'];
        }
        return $labels;
    }
}
