<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Check;

use Magento\Framework\Exception\LocalizedException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

class ImportReport
{
    /**
     * @param StockState $index
     * @param StoreManagerInterface $stores
     * @param StockResolverInterface $stocks
     * @param ReportFactory $reports
     */
    public function __construct(
        private readonly StockState $index,
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $stocks,
        private readonly ReportFactory $reports
    ) {
    }

    /**
     * Check live store policies against their actual website stocks, even when a queue is behind.
     *
     * @param array $entries
     * @return array
     * @throws LocalizedException
     */
    public function run(array $entries): array
    {
        $before = $this->index->snapshot();
        $passed = true;
        $results = [];
        foreach ($entries as $entry) {
            $store = $this->stores->getStore($entry['store']);
            if (!$store->getId() || !$store->getIsActive() || $store->getCode() !== $entry['store']) {
                throw new LocalizedException(__('Choose an active store view by code.'));
            }
            $website = $this->stores->getWebsite($store->getWebsiteId())->getCode();
            $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $website);
            $actual = (int) $stock->getStockId();
            $report = $this->reports->create()->run($entry['store'], null, $entry['cases']);
            $matches = $actual === $entry['stock_id'];
            $ok = $matches && $report['passed'] && $report['live_display_enabled'];
            $passed = $passed && $ok;
            $results[] = [
                'store' => $entry['store'],
                'website' => $website,
                'expected_stock_id' => $entry['stock_id'],
                'actual_stock_id' => $actual,
                'stock_matches' => $matches,
                'passed' => $ok,
                'recommendations' => $report
            ];
        }
        $after = $this->index->snapshot();
        $stable = $before === $after && !in_array(false, array_column($after, 'ready'), true);
        return [
            'passed' => $passed && $stable,
            'stock_indexes_ready_and_unchanged' => $stable,
            'before' => $before,
            'after' => $after,
            'stores' => $results
        ];
    }
}
