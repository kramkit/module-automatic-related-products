<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\Product;

class CandidateWindow
{
    private const MAX_CATEGORIES = 64;
    private const CATEGORY_BATCH = 8;
    private const SMALL_CATEGORY = 512;
    private const NEXT_RANGE = 512;
    private const MAX_RANGES = 4;

    /**
     * @param CategoryRange $ranges
     * @param PriceRange $prices
     */
    public function __construct(
        private readonly CategoryRange $ranges,
        private readonly PriceRange $prices
    ) {
    }

    /**
     * Try to fill a small unranked shelf with one scoped price prefix and the normal collection.
     *
     * @param int $storeId
     * @param string $order
     * @param int $window
     * @param callable $load
     * @param array $bounds
     * @return Product[]|null
     */
    public function firstPriced(int $storeId, string $order, int $window, callable $load, array $bounds): ?array
    {
        $ids = $this->prices->prefix($storeId, $order === 'oldest', $window * 4, $bounds);
        if (count($ids) < $window) {
            return null;
        }
        $items = $load($ids, $window);
        return count($items) === $window ? $items : null;
    }

    /**
     * Fill an ordered window without sorting the entire catalog for each rule.
     *
     * The loader applies the same Magento collection filters to every range. Pass every prioritized ID
     * through those filters in the first query, even a pin far beyond the current range. Skip those IDs
     * on later reads. A null return requests the unrestricted collection for the original window.
     *
     * @param int $storeId
     * @param int[] $categories
     * @param string $order
     * @param int[] $priorityIds
     * @param int $window
     * @param callable $load
     * @param int[]|null $matching Complete IDs for a rare option, ordered for ID-based rules
     * @param array $bounds Inclusive indexed price bounds, expressed in website base currency
     * @return Product[]|null
     */
    public function collect(
        int $storeId,
        array $categories,
        string $order,
        array $priorityIds,
        int $window,
        callable $load,
        ?array $matching = null,
        array $bounds = []
    ): ?array {
        if (!$categories) {
            return [];
        }
        if ($matching === []) {
            return [];
        }
        if (in_array($order, ['price_asc', 'price_desc'], true)) {
            $ascending = $order === 'price_asc';
            return $this->byPrice($storeId, $categories, $ascending, $priorityIds, $window, $load, $matching, $bounds);
        }
        if (($matching === null && count($categories) > self::MAX_CATEGORIES)
            || !in_array($order, ['oldest', 'newest'], true)
        ) {
            return null;
        }

        // Short price bands can be extremely sparse in category order. Probe the scoped index first.
        // An underfilled, truncated prefix cannot prove which later products would qualify.
        if ($matching === null && $bounds && (isset($bounds['max_indexed_price'])
            || ($bounds['min_indexed_price'] ?? '0') !== '0')
        ) {
            // A smaller first pass reduces joins on dense price bands. A promising partial match
            // gets the wider pass before switching to category order.
            foreach (array_unique([max(24, $window * 6), $window * 12]) as $size) {
                $ids = $this->prices->read($storeId, $order === 'oldest', $size, $bounds, true);
                if ($ids === null) {
                    break;
                }
                if (!$ids) {
                    return [];
                }
                $items = $load(array_values(array_unique([...$ids, ...$priorityIds])), $window);
                if (count($items) === $window || count($ids) < $size) {
                    return $items;
                }
                if (count($items) * 2 < $window) {
                    break;
                }
            }
        }

        $items = [];
        $cursor = null;
        $offset = 0;
        $size = max(64, $window * 8);
        for ($page = 0; $page < self::MAX_RANGES; $page++) {
            $ids = $matching === null
                ? $this->categoryIds($categories, $order === 'oldest', $cursor, $size + 1)
                : array_slice($matching, $offset, $size + 1);
            if (!$ids) {
                return $items;
            }
            // The extra ID determines whether another seek is needed. Include it in the current query.
            $hasMore = count($ids) > $size;
            $offset += count($ids);
            $cursor = $ids[count($ids) - 1];
            if ($priorityIds) {
                $ids = $page === 0
                    ? array_unique([...$ids, ...$priorityIds])
                    : array_diff($ids, $priorityIds);
            }
            if ($ids) {
                foreach ($load(array_values($ids), $window - count($items)) as $product) {
                    $items[] = $product;
                }
            }
            if (count($items) === $window || !$hasMore) {
                return $items;
            }
            if ($matching === null && count($categories) === 1 && count($items) <= 1) {
                // For very sparse single targets the native attribute index avoids repeated empty probes.
                return null;
            }
            $size = self::NEXT_RANGE;
        }
        return null;
    }

    /**
     * Merge bounded, sorted batches so each SQL union has a fixed upper bound.
     *
     * @param int[] $categories
     * @param bool $ascending
     * @param int|null $cursor
     * @param int $size
     * @return int[]
     */
    private function categoryIds(array $categories, bool $ascending, ?int $cursor, int $size): array
    {
        if (count($categories) <= self::CATEGORY_BATCH) {
            return $this->ranges->read($categories, $ascending, $cursor, $size);
        }
        $ids = [];
        foreach (array_chunk($categories, self::CATEGORY_BATCH) as $group) {
            $more = $this->ranges->read($group, $ascending, $cursor, $size);
            $ids = array_unique([...$ids, ...$more]);
            if ($ascending) {
                sort($ids, SORT_NUMERIC);
            } else {
                rsort($ids, SORT_NUMERIC);
            }
            $ids = array_slice($ids, 0, $size);
        }
        return $ids;
    }

    /**
     * A complete category or option can be sorted directly. A price prefix must fill the entire window.
     *
     * @param int $storeId
     * @param int[] $categories
     * @param bool $ascending
     * @param int[] $priorityIds
     * @param int $window
     * @param callable $load
     * @param int[]|null $matching
     * @param array $bounds
     * @return Product[]|null
     */
    private function byPrice(
        int $storeId,
        array $categories,
        bool $ascending,
        array $priorityIds,
        int $window,
        callable $load,
        ?array $matching,
        array $bounds
    ): ?array {
        if ($matching !== null) {
            return $load($matching, $window);
        }
        if (count($categories) === 1) {
            $all = $this->ranges->read($categories, true, null, self::SMALL_CATEGORY + 1);
            if (count($all) <= self::SMALL_CATEGORY) {
                return $all ? $load($all, $window) : [];
            }
        }
        $ids = $this->prices->read($storeId, $ascending, $window * 16, $bounds);
        if (!$ids) {
            return $ids;
        }
        $items = $load(array_values(array_unique([...$ids, ...$priorityIds])), $window);
        if (count($items) === $window || ($bounds && count($ids) < $window * 16)) {
            return $items;
        }
        if (count($categories) > 1 && count($categories) <= self::CATEGORY_BATCH) {
            $all = $this->ranges->read($categories, true, null, self::SMALL_CATEGORY + 1);
            if (count($all) <= self::SMALL_CATEGORY) {
                return $all ? $load($all, $window) : [];
            }
        }
        $more = $this->prices->read($storeId, $ascending, $window * 192, $bounds);
        if (!$more) {
            return $more;
        }
        $items = $load(array_values(array_unique([...$more, ...$priorityIds])), $window);
        return count($items) === $window || ($bounds && count($more) < $window * 192) ? $items : null;
    }
}
