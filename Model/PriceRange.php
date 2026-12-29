<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\DB\Select;

class PriceRange
{
    public const JOINED_PRICE = 'kramkit_related_source_min_price';
    private const PROBE_ROWS = 512;

    /**
     * @param CollectionFactory $products
     */
    public function __construct(private readonly CollectionFactory $products)
    {
    }

    /**
     * Read a prefix of Magento's website and customer-group price index.
     *
     * Use the table already resolved for this collection, including any price index dimensions.
     * Keep decimal values as strings. A missing standard join or a small index needs no shortcut.
     *
     * @param int $storeId
     * @param bool $ascending
     * @param int $size
     * @param array $bounds Inclusive bounds for the current rule
     * @param bool $byId Keep ID order while filtering indexed prices for newest and oldest rules.
     * @return int[]|null
     */
    public function read(int $storeId, bool $ascending, int $size, array $bounds = [], bool $byId = false): ?array
    {
        $scope = $this->products->create()->setStoreId($storeId)->addStoreFilter($storeId)->addFinalPrice();
        $table = $this->indexTable($scope);
        if ($table === null) {
            return null;
        }

        $db = $scope->getConnection();
        $base = $this->scopedPrices($scope, $table);
        $this->applyBounds($base, $bounds);
        if ($byId) {
            $base->order($ascending ? 'entity_id ASC' : 'entity_id DESC')->limit($size);
            return array_map('intval', $db->fetchCol($base));
        }
        $rows = $db->fetchAll((clone $base)->order($ascending ? 'min_price ASC' : 'min_price DESC')->limit($size + 1));
        if ($bounds && count($rows) <= $size) {
            return array_map('intval', array_column($rows, 'entity_id'));
        }
        if (count($rows) <= $size || $rows[0]['min_price'] === null || $rows[$size]['min_price'] === null) {
            return null;
        }

        $boundary = $rows[$size]['min_price'];
        array_pop($rows);
        // The price-only index can return equal prices in either ID order. Resolve a split tie explicitly.
        if ($rows[$size - 1]['min_price'] === $boundary) {
            while ($rows && $rows[count($rows) - 1]['min_price'] === $boundary) {
                array_pop($rows);
            }
            $ties = $db->fetchAll(
                $base->where('min_price = ?', $boundary)->order('entity_id DESC')->limit($size - count($rows))
            );
            $rows = array_merge($rows, $ties);
        }
        return array_map('intval', array_column($rows, 'entity_id'));
    }

    /**
     * Try a bounded prefix before probing the size of a dropdown option.
     *
     * Limit physical rows first, even on a shared index with a sparse website or customer group.
     * The caller may accept a full ordered selection only. A short read never proves absence.
     *
     * @param int $storeId
     * @param bool $ascending
     * @param int $size
     * @param array $bounds
     * @return int[]
     */
    public function prefix(int $storeId, bool $ascending, int $size, array $bounds): array
    {
        $scope = $this->products->create()->setStoreId($storeId)->addStoreFilter($storeId)->addFinalPrice();
        $table = $this->indexTable($scope);
        if ($table === null) {
            return [];
        }
        $db = $scope->getConnection();
        $order = $ascending ? 'entity_id ASC' : 'entity_id DESC';
        $prefix = $db->select()->from($table, ['entity_id', 'min_price', 'website_id', 'customer_group_id'])
            ->order($order)->limit(self::PROBE_ROWS);
        $base = $this->scopedPrices($scope, ['recent' => $prefix]);
        $this->applyBounds($base, $bounds);
        return array_map('intval', $db->fetchCol($base->order($order)->limit($size)));
    }

    /**
     * Apply identical decimal comparisons to complete and speculative reads.
     *
     * @param Select $base
     * @param array $bounds
     * @return void
     */
    private function applyBounds(Select $base, array $bounds): void
    {
        if ($bounds) {
            $base->where('min_price >= CAST(? AS DECIMAL(26,10))', $bounds['min_indexed_price'] ?? '0');
            if (isset($bounds['max_indexed_price'])) {
                $base->where('min_price <= CAST(? AS DECIMAL(26,10))', $bounds['max_indexed_price']);
            }
        }
    }

    /**
     * Add only the scoped minimum to the source query.
     *
     * Keep sources without a price available for independent unpriced rules.
     *
     * @param int $storeId
     * @param Collection $products
     * @return void
     */
    public function joinSources(int $storeId, Collection $products): void
    {
        $scope = $this->products->create()->setStoreId($storeId)->addStoreFilter($storeId)->addFinalPrice();
        $table = $this->indexTable($scope);
        if ($table === null) {
            return;
        }
        $limits = $scope->getLimitationFilters();
        $products->getSelect()->joinLeft(
            ['kramkit_source_price' => $table],
            'kramkit_source_price.entity_id = e.entity_id'
                . ' AND kramkit_source_price.website_id = ' . (int) $limits->getWebsiteId()
                . ' AND kramkit_source_price.customer_group_id = ' . (int) $limits->getCustomerGroupId(),
            [self::JOINED_PRICE => 'min_price']
        );
    }

    /**
     * Read the same indexed min_price for a batch of source or diagnostic product IDs.
     *
     * @param int $storeId
     * @param int[] $ids
     * @return array<int, string>
     */
    public function forProducts(int $storeId, array $ids): array
    {
        if (!$storeId || !$ids) {
            return [];
        }
        $scope = $this->products->create()->setStoreId($storeId)->addStoreFilter($storeId)->addFinalPrice();
        $table = $this->indexTable($scope);
        if ($table === null) {
            return [];
        }

        $query = $this->scopedPrices($scope, $table)->where('entity_id IN (?)', $ids);
        $rows = $scope->getConnection()->fetchPairs($query);
        $band = new PriceBand();
        $prices = [];
        foreach ($rows as $id => $price) {
            $value = $band->decimal($price);
            if ($value !== null) {
                $prices[(int) $id] = $value;
            }
        }
        return $prices;
    }

    /**
     * Resolve the Magento price table only when the standard scoped join is present.
     *
     * @param Collection $scope
     * @return string|null
     */
    public function indexTable(Collection $scope): ?string
    {
        $limits = $scope->getLimitationFilters();
        $join = $scope->getSelect()->getPart(Select::FROM)['price_index'] ?? [];
        if (!$limits->isUsingPriceIndex() || !$limits->getWebsiteId() || $limits->getCustomerGroupId() === null
            || ($join['joinType'] ?? null) !== Select::INNER_JOIN || !is_string($join['tableName'] ?? null)
        ) {
            return null;
        }
        return $join['tableName'];
    }

    /**
     * Restrict reads even when the native index table uses separate dimensions.
     *
     * @param Collection $scope
     * @param string|array $table
     * @return Select
     */
    private function scopedPrices(Collection $scope, string|array $table): Select
    {
        $limits = $scope->getLimitationFilters();
        return $scope->getConnection()->select()->from($table, ['entity_id', 'min_price'])
            ->where('website_id = ?', (int) $limits->getWebsiteId())
            ->where('customer_group_id = ?', (int) $limits->getCustomerGroupId());
    }
}
