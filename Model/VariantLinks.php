<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;

/** Validate only the requested children, including every standard variation axis. */
class VariantLinks
{
    /**
     * @param ProductResource $resource
     */
    public function __construct(private readonly ProductResource $resource)
    {
    }

    /**
     * Require a real option on each global configurable dropdown. Never enumerate all children of a parent.
     *
     * @param int[] $parents Parent link field values
     * @param int[] $children Selected child entity IDs
     * @return array<int, array<int, true>>
     */
    public function valid(array $parents, array $children): array
    {
        if (!$parents || !$children) {
            return [];
        }
        $db = $this->resource->getConnection();
        $link = $this->resource->getLinkField();
        $query = $db->select()
            ->from(['l' => $this->resource->getTable('catalog_product_super_link')], ['parent_id', 'product_id'])
            ->joinInner(
                ['a' => $this->resource->getTable('catalog_product_super_attribute')],
                'a.product_id = l.parent_id',
                []
            )
            ->joinInner(
                ['c' => $this->resource->getTable('catalog_product_entity')],
                'c.entity_id = l.product_id',
                []
            )
            ->joinLeft(
                ['v' => $this->resource->getTable('catalog_product_entity_int')],
                "v.$link = c.$link AND v.attribute_id = a.attribute_id AND v.store_id = 0",
                []
            )
            ->joinLeft(
                ['o' => $this->resource->getTable('eav_attribute_option')],
                'o.attribute_id = a.attribute_id AND o.option_id = v.value',
                []
            )
            ->where('l.parent_id IN (?)', $parents)
            ->where('l.product_id IN (?)', $children)
            ->where('c.required_options = 0')
            ->group(['l.parent_id', 'l.product_id'])
            ->having('COUNT(o.option_id) = COUNT(*)');
        $valid = [];
        foreach ($db->fetchAll($query) as $pair) {
            $valid[(int) $pair['parent_id']][(int) $pair['product_id']] = true;
        }
        return $valid;
    }

    /**
     * Read the link field from the store-scoped product collection.
     *
     * @return string
     */
    public function linkField(): string
    {
        return $this->resource->getLinkField();
    }
}
