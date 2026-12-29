<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;

class Comparison
{
    public const MAX_PAGE_SIZE = 100;
    public const MAX_CATALOG_ID = 4294967295;

    /**
     * @param SourceProducts $sources
     * @param Recommender $recommender
     */
    public function __construct(
        private readonly SourceProducts $sources,
        private readonly Recommender $recommender
    ) {
    }

    /**
     * Compare a bounded page of eligible sources inside storefront emulation.
     *
     * @param int $storeId
     * @param int $categoryId
     * @param array|null $policy
     * @param int $afterId
     * @param int $size
     * @return array{rows: list<array{
     *     product_id: int, sku: string, before: list<string>, after: list<string>,
     *     gained: list<string>, lost: list<string>, reasons: list<string>
     * }>, next: int|null}
     * @throws LocalizedException
     */
    public function page(int $storeId, int $categoryId, ?array $policy, int $afterId, int $size): array
    {
        if ($categoryId < 1 || $categoryId > self::MAX_CATALOG_ID || $afterId < 0 || $afterId > self::MAX_CATALOG_ID
            || $size < 1 || $size > self::MAX_PAGE_SIZE
        ) {
            throw new LocalizedException(__('Enter a valid category, product cursor and page size.'));
        }
        $products = $this->sources->load($storeId, $categoryId, $policy, $afterId, $size + 1);
        $hasMore = count($products) > $size;
        $rows = [];
        $lastId = null;
        $page = new PageCache(new PriceWindows());
        foreach (array_slice($products, 0, $size) as $product) {
            $lastId = (int) $product->getId();
            $before = $this->recommender->select($product, true, null, [], $page);
            $after = $policy === null ? $before : $this->recommender->select($product, true, $policy, [], $page);
            $beforeSkus = $this->skus($before);
            $afterSkus = $this->skus($after);
            $reasons = $this->reasons($before, 'before');
            if ($policy !== null) {
                foreach ($this->reasons($after, 'after') as $reason) {
                    $reasons[] = $reason;
                }
            }
            $rows[] = [
                'product_id' => $lastId,
                'sku' => (string) $product->getSku(),
                'before' => $beforeSkus,
                'after' => $afterSkus,
                'gained' => array_values(array_diff($afterSkus, $beforeSkus)),
                'lost' => array_values(array_diff($beforeSkus, $afterSkus)),
                'reasons' => $reasons
            ];
        }
        return ['rows' => $rows, 'next' => $hasMore ? $lastId : null];
    }

    /**
     * Preserve recommendation order.
     *
     * @param Selection $selection
     * @return list<string>
     */
    private function skus(Selection $selection): array
    {
        return array_values(
            array_map(static fn (Product $item): string => (string) $item->getSku(), $selection->items)
        );
    }

    /**
     * Collect observed statuses and decisions once per rule and source.
     *
     * @param Selection $selection
     * @param string $side
     * @return list<string>
     */
    private function reasons(Selection $selection, string $side): array
    {
        if (!$selection->steps) {
            return [$side . ':no_steps'];
        }
        $reasons = [];
        foreach ($selection->steps as $step) {
            $codes = [$step['status'] => true];
            if (!empty($step['window_full'])) {
                $codes['window_full'] = true;
            }
            foreach ($step['decisions'] ?? [] as $decision) {
                $codes[$decision['reason']] = true;
            }
            foreach (array_keys($codes) as $code) {
                $reasons[] = $side . ':rule:' . $step['rule'] . ':' . $code;
            }
        }
        return $reasons;
    }
}
