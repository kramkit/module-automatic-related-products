<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Resolver;

use KramKit\AutomaticRelatedProducts\Model\Resolver\PricePreload;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\CatalogRule\Model\ResourceModel\Rule;
use Magento\Customer\Model\Group\RetrieverInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class PricePreloadTest extends TestCase
{
    public function testUsesScopedNativeInputsOnceAndPreservesExistingPrices(): void
    {
        $first = $this->product(7, writable: true);
        $second = $this->product(9, 'virtual', writable: true);
        $priced = $this->product(8, existing: ['catalog_rule_price']);
        $first->expects(self::once())->method('setData')->with('catalog_rule_price', '18.950000');
        $second->expects(self::once())->method('setData')->with('catalog_rule_price', false);
        $collection = $this->collection([$first, $priced, $second]);
        $collection->expects(self::once())->method('addTierPriceDataByGroupId')->with(6);
        $collection->expects(self::once())->method('addMediaGalleryData');
        $rules = $this->createMock(Rule::class);
        $rules->expects(self::once())->method('getRulePrices')
            ->with(new \DateTime('2026-05-01'), 3, 2, [7, 9])
            ->willReturn([7 => '18.950000']);
        self::assertSame($collection, $this->processor($rules)->process($collection, ['price_range', 'media_gallery']));
    }

    public function testLeavesUnrelatedFieldsAndUnsupportedScopesToNativePricing(): void
    {
        $rules = $this->createMock(Rule::class);
        $rules->expects(self::never())->method('getRulePrices');
        $processor = $this->processor($rules);
        $first = $this->product(1);
        $second = $this->product(2);
        foreach ([
            [[$first, $second], ['sku'], 4],
            [[$first, $second], ['price_range', 'tier_price'], 4],
            [[$first], ['price_range'], 4],
            [[$first, $second], ['price_range'], 5],
            [[$first, $this->product(3, 'configurable')], ['price_range'], 4],
            [[$first, $this->product(4, store: 5)], ['price_range'], 4]
        ] as [$items, $fields, $store]) {
            $collection = $this->collection($items, $store);
            $collection->expects(self::never())->method('addTierPriceDataByGroupId');
            self::assertSame($collection, $processor->process($collection, $fields));
        }
    }

    public function testDoesNotReplaceExistingTierDataOrOverrideProductGroup(): void
    {
        $rules = $this->createMock(Rule::class);
        $rules->expects(self::never())->method('getRulePrices');
        $processor = $this->processor($rules);
        foreach (['tier_price', 'customer_group_id'] as $field) {
            $items = [
                $this->product(7, existing: ['catalog_rule_price', $field]),
                $this->product(8, existing: ['catalog_rule_price'])
            ];
            $collection = $this->collection($items);
            $collection->expects(self::never())->method('addTierPriceDataByGroupId');
            self::assertSame($collection, $processor->process($collection, ['price_range']));
        }
    }

    private function product(
        int $id,
        string $type = 'simple',
        array $existing = [],
        int $store = 4,
        bool $writable = false
    ): Product {
        $product = $this->createMock(Product::class);
        if (!$writable) {
            $product->expects(self::never())->method('setData');
        }
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getStoreId')->willReturn($store);
        $product->method('hasData')->willReturnCallback(static fn ($key) => in_array($key, $existing, true));
        return $product;
    }

    private function collection(array $items, int $store = 4): Collection
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('isLoaded')->willReturn(true);
        $collection->method('getStoreId')->willReturn($store);
        $collection->method('getItems')->willReturn($items);
        return $collection;
    }

    private function processor(Rule $rules): PricePreload
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $store->method('getWebsiteId')->willReturn(3);
        $stores->method('getStore')->willReturn($store);
        $clock = $this->createStub(TimezoneInterface::class);
        $clock->method('scopeDate')->willReturnCallback(static function ($id) {
            self::assertSame(4, $id);
            return new \DateTime('2026-05-01');
        });
        $session = $this->createStub(Session::class);
        $session->method('getCustomerGroupId')->willReturn(2);
        $groups = $this->createStub(RetrieverInterface::class);
        $groups->method('getCustomerGroupId')->willReturn(6);
        return new PricePreload($stores, $clock, $session, $groups, $rules);
    }
}
