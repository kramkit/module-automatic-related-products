<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use KramKit\AutomaticRelatedProducts\Model\FitIndex\Presence;
use Magento\Catalog\Model\Attribute\Backend\DefaultBackend;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\Cache\Type\Block;
use Magento\Framework\DB\Select;

/**
 * Prefer the smaller side of the category / option intersection for rare global dropdowns.
 */
class OptionRange
{
    private const MAX_IDS = 1536;
    private const MAX_INTERSECTION = 128;
    private const EMPTY_SECONDS = 15;

    /**
     * @param ProductResource $products
     * @param Block|null $cache
     * @param Presence|null $presence
     */
    public function __construct(
        private readonly ProductResource $products,
        private readonly ?Block $cache = null,
        private readonly ?Presence $presence = null
    ) {
    }

    /**
     * Return all possible IDs in catalog order or null when a category seek is preferable.
     *
     * Store-specific values, staged entities and custom storage require the normal collection filters.
     *
     * @param string $code
     * @param int $option
     * @param bool $ascending
     * @param int[] $categories
     * @return int[]|null
     */
    public function read(string $code, int $option, bool $ascending, array $categories = []): ?array
    {
        $attribute = $this->attributeId($code);
        if (!$attribute) {
            return null;
        }

        $query = $this->forAttribute($attribute, $option);
        $db = $this->products->getConnection();
        // Probe the covering attribute/store/value index before fetching product IDs for a common option.
        $probe = (clone $query)->limit(1, self::MAX_IDS);
        if ($this->presence && $categories && $option > 0) {
            $type = $this->presence->classify($attribute, $option, $categories, $probe);
            if ($type !== Presence::SMALL) {
                return $type === Presence::ABSENT ? [] : null;
            }
        } elseif ($db->fetchOne($probe) !== false) {
            return null;
        }
        $ids = $db->fetchCol($query->reset('columns')->columns('entity_id')->limit(self::MAX_IDS + 1));
        if (count($ids) > self::MAX_IDS) {
            return null;
        }
        $ids = array_map('intval', $ids);
        if ($ascending) {
            sort($ids, SORT_NUMERIC);
        } else {
            rsort($ids, SORT_NUMERIC);
        }
        return $ids;
    }

    /**
     * Retry sparse category scans from the option side, keeping the current product order.
     *
     * @param string $code
     * @param int $option
     * @param bool $ascending
     * @param int $limit
     * @return int[]|null
     */
    public function prefix(string $code, int $option, bool $ascending, int $limit): ?array
    {
        $query = $this->query($code, $option);
        if (!$query) {
            return null;
        }
        $query->reset('columns')->columns('entity_id')
            ->order($ascending ? 'entity_id ASC' : 'entity_id DESC')->limit($limit);
        return array_map('intval', $this->products->getConnection()->fetchCol($query));
    }

    /**
     * Narrow large price windows before the more expensive Magento collection joins.
     *
     * @param string $code
     * @param int $option
     * @param int[] $ids
     * @return int[]
     */
    public function filterIds(string $code, int $option, array $ids): array
    {
        $query = $this->query($code, $option);
        if (!$query || !$ids) {
            return $ids;
        }
        $query->reset('columns')->columns('entity_id')->where('entity_id IN (?)', $ids);
        return array_map('intval', $this->products->getConnection()->fetchCol($query));
    }

    /**
     * Prove an empty intersection before Magento joins inventory, price and store attributes.
     *
     * @param string $code
     * @param int $option
     * @param int[] $categories
     * @param int|null $cacheStore Store ID only for opted-in dynamic requests
     * @return bool
     */
    public function isDisjoint(string $code, int $option, array $categories, ?int $cacheStore = null): bool
    {
        return $this->intersection($code, $option, $categories, $cacheStore) === [];
    }

    /**
     * Keep the complete small intersection for Magento to filter and sort. A partial result is unusable.
     *
     * @param string $code
     * @param int $option
     * @param int[] $categories
     * @param int|null $cacheStore
     * @return int[]|null
     */
    public function intersection(string $code, int $option, array $categories, ?int $cacheStore = null): ?array
    {
        $query = $this->query($code, $option);
        if (!$query || !$categories) {
            return null;
        }
        $key = null;
        if ($cacheStore && $this->cache) {
            sort($categories, SORT_NUMERIC);
            $key = 'KK_RELATED_EMPTY_' . hash('sha256', json_encode(
                [$cacheStore, $code, $option, $categories],
                JSON_THROW_ON_ERROR
            ));
            if ($this->cache->load($key) === '1') {
                return [];
            }
        }
        $query->reset('columns')->columns('entity_id')->joinInner(
            ['assignment' => $this->products->getTable('catalog_category_product')],
            'assignment.product_id = fit.entity_id',
            []
        )->where('assignment.category_id IN (?)', $categories)->limit(self::MAX_INTERSECTION + 1);
        $ids = $this->products->getConnection()->fetchCol($query);
        if (count($ids) > self::MAX_INTERSECTION) {
            return null;
        }
        if (!$ids && $key !== null) {
            $this->cache->save('1', $key, [], self::EMPTY_SECONDS);
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Restrict direct option reads to standard, unversioned global dropdown storage.
     *
     * @param string $code
     * @param int $option
     * @return Select|null
     */
    private function query(string $code, int $option): ?Select
    {
        $id = $this->attributeId($code);
        return $id ? $this->forAttribute($id, $option) : null;
    }

    /**
     * Prepare the standard global option filter.
     *
     * @param int $id
     * @param int $option
     * @return Select
     */
    private function forAttribute(int $id, int $option): Select
    {
        return $this->products->getConnection()->select()
            ->from(['fit' => $this->products->getTable('catalog_product_entity_int')], ['attribute_id'])
            ->where('attribute_id = ?', $id)
            ->where('store_id = ?', 0)
            ->where('value = ?', $option);
    }

    /**
     * Return the ID only for attributes safe to read from standard global storage.
     *
     * @param string $code
     * @return int|null
     */
    public function attributeId(string $code): ?int
    {
        $attribute = $this->products->getAttribute($code);
        if (!$attribute || !$attribute->isScopeGlobal()
            || !in_array($attribute->getBackendModel(), [null, '', DefaultBackend::class], true)
            || $this->products->getLinkField() !== 'entity_id'
            || $attribute->getBackendTable() !== $this->products->getTable('catalog_product_entity_int')
        ) {
            return null;
        }
        return (int) $attribute->getId();
    }
}
