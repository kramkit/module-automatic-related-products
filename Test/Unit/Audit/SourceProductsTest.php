<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\SourceProducts;
use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\ManualLinks;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SourceProductsTest extends TestCase
{
    #[DataProvider('priceBands')]
    public function testLoadsADirectCategoryPageWithAttributesForBothPolicies(bool $hasBand): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(4);
        $store->method('getIsActive')->willReturn(true);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(4)->willReturn($store);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('activeCategories')->with(4, [8])->willReturn([8]);
        $catalog->expects(self::never())->method('salable');
        $visibility = $this->createStub(Visibility::class);
        $visibility->method('getVisibleInCatalogIds')->willReturn([2, 4]);

        $current = ['source' => '*', 'target' => 'same', 'attribute' => 'thread_size'];
        $revision = ['source' => '*', 'target' => 'same', 'attribute' => 'finish'];
        if ($hasBand) {
            $revision['max_price_percent'] = '75';
        }
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('rules')->with(4)->willReturn([$current]);
        $attributes = $this->createMock(SourceAttributes::class);
        $attributes->expects(self::once())->method('forRules')->with([$current, $revision])
            ->willReturn(['thread_size', 'finish']);

        $first = $this->createStub(Product::class);
        $next = $this->createStub(Product::class);
        $catalog->expects($hasBand ? self::once() : self::never())->method('preloadSourcePrices')->with(4, [$first]);
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with(4)->willReturnSelf();
        $collection->expects(self::once())->method('addWebsiteFilter')->with([2])->willReturnSelf();
        $collection->expects(self::once())->method('addCategoriesFilter')->with(['in' => [8]])->willReturnSelf();
        $filters = ['status' => Status::STATUS_ENABLED, 'visibility' => ['in' => [2, 4]], 'entity_id' => ['gt' => 13]];
        $collection->expects(self::exactly(3))->method('addAttributeToFilter')->willReturnCallback(
            static function (string $attribute, array|int $value) use ($collection, $filters): Collection {
                self::assertSame($filters[$attribute], $value);
                return $collection;
            }
        );
        $collection->expects(self::once())->method('addAttributeToSelect')
            ->with(['thread_size', 'finish'])->willReturnSelf();
        $collection->expects(self::once())->method('addAttributeToSort')->with('entity_id', 'ASC')->willReturnSelf();
        $collection->expects(self::once())->method('setCurPage')->with(1)->willReturnSelf();
        $collection->expects(self::once())->method('setPageSize')->with(2)->willReturnSelf();
        $collection->expects(self::once())->method('load')->willReturnSelf();
        $collection->expects(self::once())->method('addCategoryIds')->willReturnSelf();
        $collection->expects(self::once())->method('getItems')->willReturn([17 => $first, 26 => $next]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $links = $this->createMock(ManualLinks::class);
        $links->expects(self::once())->method('preload')->with([$first]);
        $sources = new SourceProducts($factory, $catalog, $settings, $attributes, $visibility, $stores, $links);
        self::assertSame([$first, $next], $sources->load(4, 8, ['rules' => [$revision]], 13, 2));
    }

    public static function priceBands(): iterable
    {
        yield 'legacy policies' => [false];
        yield 'draft alone needs prices' => [true];
    }
}
