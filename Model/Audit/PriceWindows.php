<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\PriceBand;
use Magento\Catalog\Model\Product;

/** Share ordered, price-indexed candidates within an audit page or a selection batch. */
class PriceWindows
{
    private const MAX_GROUPS = 6;
    private const PREFIX = 128;
    private const BATCH_PREFIX = 64;
    private const SHORT_PREFIX = 80;
    private const NARROW_PREFIX = 160;

    /** @var array<string, int> Distinct price windows already tried on the normal path. */
    private array $probes = [];

    /** @var array<string, Product[]> */
    private array $products = [];

    /** @var array<string, array<string, string>> Bounds covered by each partial price pool. */
    private array $partial = [];

    /**
     * @param Product[] $sources A small GraphQL batch with indexed prices already attached.
     */
    public function __construct(private readonly array $sources = [])
    {
    }

    /**
     * Return an exact window or request normal SQL selection when the prefix is inconclusive.
     *
     * @param Catalog $catalog
     * @param int $storeId
     * @param array $step
     * @param int[] $omit
     * @param string[] $excluded
     * @param int $window
     * @param callable|null $pick Select eligible items for a single source in a small batch.
     * @param int|null $slots Remaining positions in that source's list
     * @return Product[]|null
     */
    public function read(
        Catalog $catalog,
        int $storeId,
        array $step,
        array $omit,
        array $excluded,
        int $window,
        ?callable $pick = null,
        ?int $slots = null
    ): ?array {
        if (!empty($step['ranked_ids']) || !in_array($step['order'], ['newest', 'oldest'], true)) {
            return null;
        }
        // A larger prefix only pays for itself when several distinct price ranges share the same fit.
        $width = isset($step['max_price_percent'])
            ? (float) $step['max_price_percent'] - (float) ($step['min_price_percent'] ?? 0)
            : null;
        $narrow = $pick && $width !== null && $width < 20;
        if ($narrow && ($width < 5 || count($this->sources) < 4)) {
            return null;
        }
        // Keep the scoped index join and its missing-price checks. Change only the inclusive range.
        $base = $step;
        unset($base['max_price_percent'], $base['max_indexed_price']);
        $base['source_indexed_price'] = '0';
        $base['min_price_percent'] = '0';
        $base['min_indexed_price'] = '0';
        ksort($base);
        $size = $pick ? ($narrow ? self::NARROW_PREFIX : self::BATCH_PREFIX) : self::PREFIX;
        // Short, unguarded shelves can often finish with half the shared rows. A truncated
        // prefix still has to fill every open slot after exclusions and stock checks.
        if ($narrow && $width >= 10 && $slots !== null && $slots <= 4
            && !empty($step['selection_only']) && empty($step['guards'])
        ) {
            $size = self::SHORT_PREFIX;
        }
        $key = json_encode([$storeId, $base, $excluded, $size], JSON_THROW_ON_ERROR);
        if (!isset($this->products[$key])) {
            if (count($this->products) >= self::MAX_GROUPS) {
                return null;
            }
            // Avoid two initial probes when the loaded sources already predict repeated lookups.
            if ($pick && ($narrow || ($this->probes[$key] ?? 0) < 2)
                && (!$this->sources || !$catalog->hasPriceSpread($this->sources, $step))
            ) {
                if (!$narrow) {
                    $this->probes[$key] = ($this->probes[$key] ?? 0) + 1;
                }
                return null;
            }
            $bounds = $size === self::SHORT_PREFIX ? $this->poolBounds($step) : null;
            if ($bounds !== null) {
                $this->partial[$key] = $bounds;
                $this->products[$key] = $catalog->pricedPool($storeId, $base, $excluded, $bounds);
            } else {
                $this->products[$key] = $catalog->candidates($storeId, $base, [], $excluded, $size);
            }
        }

        // Normalization removes price bounds from the shared key. A different policy or a
        // source outside the original batch can only reuse a pool covering its entire band.
        $bounds = $this->partial[$key] ?? null;
        if ($bounds !== null && (!isset($step['min_indexed_price'], $step['max_indexed_price'])
            || bccomp($step['min_indexed_price'], $bounds['min_indexed_price'], PriceBand::SCALE) < 0
            || bccomp($step['max_indexed_price'], $bounds['max_indexed_price'], PriceBand::SCALE) > 0)
        ) {
            return null;
        }

        $items = [];
        $band = new PriceBand();
        foreach ($this->products[$key] as $item) {
            $price = $item->getData('min_price');
            if (!is_string($price) || $band->decimal($price) === null) {
                return null;
            }
            if (in_array((int) $item->getId(), $omit, true) || $band->rejection($step, $price) !== null) {
                continue;
            }
            $items[] = $item;
            if (count($items) === $window) {
                return $pick ? $pick($items) : $items;
            }
        }
        if ($bounds === null && count($this->products[$key]) < $size) {
            return $pick ? $pick($items) : $items;
        }
        // A full shelf is final even when later candidates exist. A short one needs an exact read.
        if ($pick && $slots !== null && count($items) >= $slots) {
            $selected = $pick($items);
            if (count($selected) === $slots) {
                return $selected;
            }
        }
        return null;
    }

    /**
     * Bound a short ordered probe by the outer limits of a cluster of preloaded source prices.
     *
     * Only nearby prices benefit from this probe. Widely separated bands keep the larger fit pool.
     * The original source-specific decimal comparisons still decide which rows can fill each shelf.
     *
     * @param array $step
     * @return array<string, string>|null
     */
    private function poolBounds(array $step): ?array
    {
        if (empty($step['attribute']) || !empty($step['pins']) || !isset($step['min_price_percent'])) {
            return null;
        }
        $band = new PriceBand();
        $low = $high = null;
        foreach ($this->sources as $source) {
            if ((int) $source->getData($step['attribute']) !== $step['option_id']) {
                continue;
            }
            $price = $source->getData(Catalog::SOURCE_PRICE);
            if (!is_string($price) || $band->decimal($price) === null) {
                return null;
            }
            if ($low === null || bccomp($price, $low, PriceBand::SCALE) < 0) {
                $low = $price;
            }
            if ($high === null || bccomp($price, $high, PriceBand::SCALE) > 0) {
                $high = $price;
            }
        }
        if ($low === null || bccomp($high, $band->amount($low, '120'), PriceBand::SCALE) > 0) {
            return null;
        }
        return [
            'min_indexed_price' => $band->amount($low, $step['min_price_percent']),
            'max_indexed_price' => $band->amount($high, $step['max_price_percent'])
        ];
    }
}
