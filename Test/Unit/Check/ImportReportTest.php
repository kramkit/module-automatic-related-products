<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Check;

use KramKit\AutomaticRelatedProducts\Model\Check\ImportReport;
use KramKit\AutomaticRelatedProducts\Model\Check\ReportFactory;
use KramKit\AutomaticRelatedProducts\Model\Check\StockState;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;

class ImportReportTest extends TestCase
{
    public function testReportsMultipleStoresAndFailsWhenPolicyIsDisabled(): void
    {
        $before = ['inventory' => ['ready' => true]];
        $index = $this->createMock(StockState::class);
        $index->expects(self::exactly(2))->method('snapshot')->willReturn($before);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::exactly(2))->method('getStore')->willReturnMap([
            ['default', $this->store('default', 4, 10, true)],
            ['fr', $this->store('fr', 5, 11, true)]
        ]);
        $stores->expects(self::exactly(2))->method('getWebsite')->willReturnMap([
            [10, $this->website('base')], [11, $this->website('europe')]
        ]);
        $stocks = $this->createMock(StockResolverInterface::class);
        $stocks->expects(self::exactly(2))->method('execute')->willReturnMap([
            [SalesChannelInterface::TYPE_WEBSITE, 'base', $this->stock(1)],
            [SalesChannelInterface::TYPE_WEBSITE, 'europe', $this->stock(2)]
        ]);
        $reports = $this->createMock(ReportFactory::class);
        $reports->expects(self::exactly(2))->method('create')->willReturnCallback(function (): object {
            $report = $this->createMock(\KramKit\AutomaticRelatedProducts\Model\Check\Report::class);
            $report->expects(self::once())->method('run')->willReturn([
                'passed' => true, 'live_display_enabled' => false
            ]);
            return $report;
        });

        $result = (new ImportReport($index, $stores, $stocks, $reports))->run([
            ['store' => 'default', 'stock_id' => 1, 'cases' => []],
            ['store' => 'fr', 'stock_id' => 2, 'cases' => []]
        ]);

        self::assertFalse($result['passed']);
        self::assertTrue($result['stock_indexes_ready_and_unchanged']);
        self::assertSame([1, 2], array_column($result['stores'], 'actual_stock_id'));
        self::assertFalse($result['stores'][0]['passed']);
    }

    public function testRejectsInactiveOrMismatchedStoreCode(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with('default')
            ->willReturn($this->store('other', 4, 10, true));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('active store view by code');
        (new ImportReport(
            $this->stubIndex(),
            $stores,
            $this->createStub(StockResolverInterface::class),
            $this->createStub(ReportFactory::class)
        ))->run([['store' => 'default', 'stock_id' => 1, 'cases' => []]]);
    }

    public function testMarksMismatchedActualStockAsFailedEvenWithPassingReport(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->willReturn($this->store('default', 4, 10, true));
        $stores->method('getWebsite')->willReturn($this->website('base'));
        $stocks = $this->createMock(StockResolverInterface::class);
        $stocks->expects(self::once())->method('execute')
            ->with(SalesChannelInterface::TYPE_WEBSITE, 'base')->willReturn($this->stock(9));
        $report = $this->createMock(\KramKit\AutomaticRelatedProducts\Model\Check\Report::class);
        $report->expects(self::once())->method('run')->willReturn(['passed' => true, 'live_display_enabled' => true]);
        $factory = $this->createMock(ReportFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($report);

        $result = (new ImportReport($this->stubIndex(), $stores, $stocks, $factory))->run([
            ['store' => 'default', 'stock_id' => 1, 'cases' => []]
        ]);

        self::assertFalse($result['passed']);
        self::assertFalse($result['stores'][0]['stock_matches']);
        self::assertFalse($result['stores'][0]['passed']);
    }

    private function stubIndex(): StockState
    {
        $index = $this->createMock(StockState::class);
        $index->expects(self::atLeastOnce())->method('snapshot')->willReturn(['inventory' => ['ready' => true]]);
        return $index;
    }

    private function store(string $code, int $id, int $websiteId, bool $active): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn($code);
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn($websiteId);
        $store->method('getIsActive')->willReturn($active);
        return $store;
    }

    private function website(string $code): Website
    {
        $website = $this->createStub(Website::class);
        $website->method('getCode')->willReturn($code);
        return $website;
    }

    private function stock(int $id): StockInterface
    {
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn($id);
        return $stock;
    }
}
