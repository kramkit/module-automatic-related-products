<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Signals;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\Order;

class BasketReader
{
    public const WINDOW_DAYS = 90;
    public const MAX_ORDERS = 5000;
    public const MAX_PRODUCTS = 12;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read capped, distinct parent product baskets using one consistent sales query.
     *
     * @param int $storeId
     * @param int $asOf
     * @return iterable<array{products: list<int>, created_at: int}>
     */
    public function read(int $storeId, int $asOf): iterable
    {
        $connection = $this->resource->getConnection('sales');
        $itemsTable = $this->resource->getTableName('sales_order_item', 'sales');
        $recent = $connection->select()
            ->from($this->resource->getTableName('sales_order', 'sales'), ['entity_id', 'created_at'])
            ->where('store_id = ?', $storeId)
            ->where('state = ?', Order::STATE_COMPLETE)
            ->where('COALESCE(base_total_refunded, 0) = 0')
            ->where('created_at >= ?', gmdate('Y-m-d H:i:s', $asOf - self::WINDOW_DAYS * 86400))
            ->where('created_at <= ?', gmdate('Y-m-d H:i:s', $asOf))
            ->order(['created_at DESC', 'entity_id DESC'])
            ->limit(self::MAX_ORDERS);

        $paidChildren = $connection->select()
            ->from(['child' => $itemsTable], [new Expression('1')])
            ->where('child.order_id = item.order_id')
            ->where('child.parent_item_id = item.item_id')
            ->where($this->fulfilledLine('child'))
            ->where('child.base_row_total > COALESCE(child.base_discount_amount, 0)');
        $ranked = $connection->select()
            ->from(['recent' => $recent], ['order_id' => 'entity_id', 'created_at'])
            ->joinInner(['item' => $itemsTable], 'item.order_id = recent.entity_id', ['product_id'])
            ->columns(['basket_position' => new Expression(
                'ROW_NUMBER() OVER (PARTITION BY recent.entity_id ORDER BY item.product_id)'
            )])
            ->where('item.parent_item_id IS NULL')
            ->where('item.product_id > 0')
            ->where($this->fulfilledLine('item'))
            ->where(
                'item.base_row_total > COALESCE(item.base_discount_amount, 0)'
                . " OR (item.product_type = 'bundle' AND EXISTS (" . $paidChildren . '))'
            )
            ->group(['recent.entity_id', 'recent.created_at', 'item.product_id']);

        $rows = $connection->select()
            ->from(['ranked' => $ranked], ['order_id', 'created_at', 'product_id'])
            ->where('basket_position <= ?', self::MAX_PRODUCTS + 1)
            ->order(['order_id ASC', 'product_id ASC']);

        yield from $this->baskets($rows);
    }

    /**
     * Require invoiced units with no cancelled or refunded quantity.
     *
     * @param string $alias
     * @return string
     */
    private function fulfilledLine(string $alias): string
    {
        return "$alias.qty_invoiced > 0 AND COALESCE($alias.qty_refunded, 0) = 0"
            . " AND COALESCE($alias.qty_canceled, 0) = 0";
    }

    /**
     * Group ordered query rows in memory and discard oversized baskets in full.
     *
     * @param Select $query
     * @return iterable<array{products: list<int>, created_at: int}>
     */
    private function baskets(Select $query): iterable
    {
        $statement = $query->query();
        $orderId = 0;
        $products = [];
        $createdAt = 0;
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            if ((int) $row['order_id'] !== $orderId) {
                if ($products && count($products) <= self::MAX_PRODUCTS) {
                    yield ['products' => $products, 'created_at' => $createdAt];
                }
                $orderId = (int) $row['order_id'];
                $createdAt = (int) strtotime($row['created_at'] . ' UTC');
                $products = [];
            }
            $products[] = (int) $row['product_id'];
        }
        if ($products && count($products) <= self::MAX_PRODUCTS) {
            yield ['products' => $products, 'created_at' => $createdAt];
        }
    }
}
