<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;

class CategoryRange
{
    /**
     * @param ProductResource $products
     */
    public function __construct(private readonly ProductResource $products)
    {
    }

    /**
     * Seek each category's (category_id, product_id) index, then merge distinct IDs in product order.
     *
     * An ID beyond the first N distinct IDs of a category cannot be in the first N of the union.
     * Limiting inside each branch bounds the merge even for overlapping categories.
     *
     * @param int[] $categories
     * @param bool $ascending
     * @param int|null $cursor
     * @param int $size
     * @return int[]
     */
    public function read(array $categories, bool $ascending, ?int $cursor, int $size): array
    {
        $db = $this->products->getConnection();
        $table = $this->products->getTable('catalog_category_product');
        $order = $ascending ? 'product_id ASC' : 'product_id DESC';
        $parts = [];
        foreach ($categories as $category) {
            $range = $db->select()->from($table, ['product_id'])
                ->where('category_id = ?', (int) $category)->order($order)->limit($size);
            if ($cursor !== null) {
                $range->where($ascending ? 'product_id > ?' : 'product_id < ?', $cursor);
            }
            if (count($categories) === 1) {
                return array_map('intval', $db->fetchCol($range));
            }
            $parts[] = $db->select()->from(['category_slice' => $range], ['product_id']);
        }
        $merged = $db->select()->union($parts)->order($order)->limit($size);
        return array_map('intval', $db->fetchCol($merged));
    }
}
