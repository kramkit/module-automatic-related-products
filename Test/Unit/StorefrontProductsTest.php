<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\ManualLinks;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use KramKit\AutomaticRelatedProducts\Model\VariantLinks;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorefrontProductsTest extends TestCase
{
    public static function sourceLookups(): array
    {
        return [
            'GraphQL' => ['bySkus', 'sku', ['Größe', 'B', 'C'], 'Größe', false, false],
            'cart' => ['byIds', 'entity_id', [11, 12, 13], 11, false, false],
            'GraphQL with explicit pricing rules' => ['bySkus', 'sku', ['Größe', 'B', 'C'], 'Größe', true, true],
            'cart with active price bands' => ['byIds', 'entity_id', [11, 12, 13], 11, true, false],
            'two fit dropdowns' => [
                'byIds', 'entity_id', [11, 12, 13], 11, true, false, ['thread_size', 'finish'], 'left'
            ],
            'three fit dropdowns' => [
                'byIds', 'entity_id', [11, 12, 13], 11, true, false, ['thread_size', 'finish', 'material'], false
            ],
        ];
    }

    #[DataProvider('sourceLookups')]
    public function testLoadsOnlyMatchingAttributesAndBatchesStockAndCategories(
        string $method,
        string $field,
        array $values,
        string|int $resultKey,
        bool $hasBands,
        bool $override,
        array $codes = ['thread_size'],
        string|false $join = 'left'
    ): void {
        $available = $this->createStub(Product::class);
        $available->method('getId')->willReturn(11);
        $available->method('getSku')->willReturn('Größe');
        $unavailable = $this->createStub(Product::class);
        $unavailable->method('getSku')->willReturn('B');
        $unknown = $this->createStub(Product::class);
        $unknown->method('getSku')->willReturn('C');

        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with(4)->willReturnSelf();
        $collection->expects(self::once())->method('addStoreFilter')->with(4)->willReturnSelf();
        $collection->expects(self::exactly(2))->method('addAttributeToFilter')->willReturnCallback(
            static function (string $attribute, array|int $value) use ($collection, $field, $values): Collection {
                self::assertArrayHasKey($attribute, [$field => true, 'status' => true]);
                self::assertSame($attribute === $field ? ['in' => $values] : Status::STATUS_ENABLED, $value);
                return $collection;
            }
        );
        $collection->expects(self::once())->method('setVisibility')->with([2, 4])->willReturnSelf();
        $collection->expects(self::once())->method('addAttributeToSelect')
            ->with(['sku', 'type_id', 'status', 'visibility', ...$codes], $join)->willReturnSelf();
        $collection->expects(self::once())->method('load')->willReturnSelf();
        $collection->expects(self::once())->method('addCategoryIds')->willReturnSelf();
        $collection->expects(self::once())->method('getItems')
            ->willReturn([11 => $available, 12 => $unavailable, 13 => $unknown]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $visibility = $this->createStub(Visibility::class);
        $visibility->method('getVisibleInCatalogIds')->willReturn([2, 4]);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('salable')->with(4, ['Größe', 'B', 'C'])
            ->willReturn(['Größe' => true, 'B' => false]);
        $catalog->expects($hasBands ? self::once() : self::never())->method('joinSourcePrices')
            ->with(4, $collection);
        $catalog->expects($hasBands ? self::once() : self::never())->method('preloadSourcePrices')
            ->with(4, [11 => $available]);
        $settings = $this->createMock(Settings::class);
        $rules = array_map(
            static fn (string $code): array => ['source' => '*', 'target' => 'same', 'attribute' => $code],
            $codes
        );
        if ($hasBands) {
            $rules[0]['max_price_percent'] = '100';
        }
        $settings->expects($override ? self::never() : self::once())->method('rules')->with(4)->willReturn($rules);
        $attributes = $this->createMock(SourceAttributes::class);
        $attributes->expects(self::once())->method('forRules')->with($rules)->willReturn($codes);

        $links = $this->createMock(ManualLinks::class);
        $links->expects(self::once())->method('checkPresence')->with($collection);
        $links->expects(self::once())->method('preload')->with(self::callback(
            static fn (array $items): bool => array_values($items) === [$available]
        ));
        $sources = new StorefrontProducts(
            $factory,
            $visibility,
            $catalog,
            $settings,
            $attributes,
            $links,
            $this->createStub(VariantLinks::class)
        );
        $result = $override ? $sources->bySkus(4, $values, $rules) : $sources->$method(4, $values);
        self::assertSame([$resultKey => $available], $result);
    }
}
