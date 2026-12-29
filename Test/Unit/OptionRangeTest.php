<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\OptionRange;
use Magento\Catalog\Model\Attribute\Backend\DefaultBackend;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\Cache\Type\Block;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OptionRangeTest extends TestCase
{
    #[DataProvider('unsupportedStorage')]
    public function testLeavesNonstandardStorageAndScopedValuesToMagento(
        bool $global,
        ?string $backend,
        string $link
    ): void {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('isScopeGlobal')->willReturn($global);
        $attribute->method('getBackendModel')->willReturn($backend);
        $product = $this->createMock(Product::class);
        $product->method('getAttribute')->willReturn($attribute);
        $product->method('getLinkField')->willReturn($link);
        $product->expects(self::never())->method('getConnection');
        self::assertNull((new OptionRange($product))->read('fit', 3, false));
    }

    public static function unsupportedStorage(): array
    {
        return [
            'store view' => [false, null, 'entity_id'],
            'staging' => [true, null, 'row_id'],
            'custom backend' => [true, 'CustomBackend', 'entity_id']
        ];
    }

    public function testSmallSetUsesNumericOrderAndAllowsTheInitializedDefaultBackend(): void
    {
        $db = $this->connection();
        $db->expects(self::exactly(2))->method('fetchOne')->willReturn(false);
        $db->expects(self::exactly(2))->method('fetchCol')->willReturn(['12', '3', '7']);
        $range = $this->range($db, DefaultBackend::class);
        self::assertSame([3, 7, 12], $range->read('fit', 3, true));
        self::assertSame([12, 7, 3], $range->read('fit', 3, false));
    }

    public function testCommonValueDoesNotLoadAProductIdList(): void
    {
        $db = $this->connection();
        $db->expects(self::once())->method('fetchOne')->willReturn('137');
        $db->expects(self::never())->method('fetchCol');
        self::assertNull($this->range($db)->read('fit', 3, true));
    }

    public function testGrowthBetweenTheTwoReadsNeverReturnsTruncatedMatches(): void
    {
        $db = $this->connection();
        $db->expects(self::once())->method('fetchOne')->willReturn(false);
        $db->expects(self::once())->method('fetchCol')->willReturn(range(1, 1537));
        self::assertNull($this->range($db)->read('fit', 3, true));
    }

    public function testOrderedPrefixAndLargeSliceReturnIntegerIds(): void
    {
        $db = $this->connection();
        $db->expects(self::exactly(3))->method('fetchCol')->willReturn(['7', '3'], ['3', '7'], ['3']);
        $range = $this->range($db);
        self::assertSame([7, 3], $range->prefix('fit', 3, false, 2));
        self::assertSame([3, 7], $range->prefix('fit', 3, true, 2));
        self::assertSame([3], $range->filterIds('fit', 3, [2, 3, 4]));
    }

    public function testStoreScopedValuesBypassEveryDirectLookupIncludingTheEmptyCache(): void
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('isScopeGlobal')->willReturn(false);
        $product = $this->createMock(Product::class);
        $product->method('getAttribute')->willReturn($attribute);
        $product->expects(self::never())->method('getConnection');
        $cache = $this->createMock(Block::class);
        $cache->expects(self::never())->method('load');
        $range = new OptionRange($product, $cache);
        self::assertNull($range->prefix('fit', 3, true, 5));
        self::assertSame([2, 3, 4], $range->filterIds('fit', 3, [2, 3, 4]));
        self::assertFalse($range->isDisjoint('fit', 3, [4], 2));
    }

    public function testEmptyMatchIsShortLivedAndIsolatedByStoreCategoriesAndOption(): void
    {
        $db = $this->connection();
        $db->expects(self::exactly(5))->method('fetchCol')->willReturn([], [1], [1], [1], [1]);
        $cache = $this->createMock(Block::class);
        $saved = [];
        $cache->expects(self::exactly(5))->method('load')->willReturnCallback(
            static function (string $key) use (&$saved) {
                return $saved[$key] ?? false;
            }
        );
        $cache->expects(self::once())->method('save')->willReturnCallback(
            static function (string $value, string $key, array $tags, int $ttl) use (&$saved): bool {
                self::assertSame('1', $value);
                self::assertSame(15, $ttl);
                $saved[$key] = $value;
                return true;
            }
        );
        $range = $this->range($db, null, $cache);
        self::assertTrue($range->isDisjoint('fit', 3, [5, 4], 1));
        self::assertTrue($range->isDisjoint('fit', 3, [4, 5], 1));
        self::assertFalse($range->isDisjoint('fit', 3, [4, 5], 2));
        self::assertFalse($range->isDisjoint('fit', 3, [4], 1));
        self::assertFalse($range->isDisjoint('fit', 4, [4, 5], 1));
        self::assertFalse($range->isDisjoint('fit', 3, [4, 5]));
    }

    public function testSmallIntersectionDeduplicatesAssignmentsAndRejectsTruncatedReads(): void
    {
        $db = $this->connection();
        $db->expects(self::exactly(2))->method('fetchCol')->willReturn(['17', '8', '17'], range(1, 129));
        $range = $this->range($db);
        self::assertSame([17, 8], $range->intersection('fit', 3, [4, 5]));
        self::assertNull($range->intersection('fit', 3, [4, 5]));
    }

    private function connection(): AdapterInterface
    {
        $query = $this->createStub(Select::class);
        foreach (['from', 'where', 'limit', 'reset', 'columns', 'order', 'joinInner'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($query);
        return $db;
    }

    private function range(AdapterInterface $db, ?string $backend = null, ?Block $cache = null): OptionRange
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getId')->willReturn(137);
        $attribute->method('isScopeGlobal')->willReturn(true);
        $attribute->method('getBackendModel')->willReturn($backend);
        $attribute->method('getBackendTable')->willReturn('p_catalog_product_entity_int');
        $resource = $this->createStub(Product::class);
        $resource->method('getTable')->willReturn('p_catalog_product_entity_int');
        $resource->method('getLinkField')->willReturn('entity_id');
        $resource->method('getAttribute')->willReturn($attribute);
        $resource->method('getConnection')->willReturn($db);
        return new OptionRange($resource, $cache);
    }
}
