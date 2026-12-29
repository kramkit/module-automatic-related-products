<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\PriceBand;
use KramKit\AutomaticRelatedProducts\Model\PriceRange;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\Collection\ProductLimitation;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class PriceRangeTest extends TestCase
{
    public function testJoinedSourceMinimumIsOptionalAndScopedToTheResolvedIndex(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::never())->method('fetchPairs');
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('joinLeft')->with(
            ['kramkit_source_price' => 'catalog_product_index_price_2'],
            'kramkit_source_price.entity_id = e.entity_id AND kramkit_source_price.website_id = 2'
                . ' AND kramkit_source_price.customer_group_id = 7',
            [PriceRange::JOINED_PRICE => 'min_price']
        )->willReturnSelf();
        $products = $this->createStub(Collection::class);
        $products->method('getSelect')->willReturn($select);
        $this->range($db, group: 7)->joinSources(4, $products);
    }

    public function testUnknownIndexDoesNotChangeTheSourceSelect(): void
    {
        $products = $this->createMock(Collection::class);
        $products->expects(self::never())->method('getSelect');
        $this->range($this->createStub(AdapterInterface::class), [])->joinSources(4, $products);
    }

    public function testJoinedDecimalAcceptsFreeProductsAndRejectsInvalidStorageValues(): void
    {
        $band = new PriceBand();
        self::assertSame('0', $band->decimal(0));
        self::assertSame('0.000000', $band->decimal('0.000000'));
        self::assertSame('105.000001', $band->decimal('105.000001'));
        foreach ([null, true, [], '0.0000001', '-1', '1e2', "42\n"] as $value) {
            self::assertNull($band->decimal($value));
        }
    }

    public function testBoundedPrefixUsesNativeDimensionsAndBothDecimalBounds(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchCol')->willReturn(['42', '9']);
        $where = [];
        $range = $this->range($db, group: 3, where: $where);
        $bounds = ['min_indexed_price' => '4.9950000000', 'max_indexed_price' => '5.0100000000'];
        self::assertSame([42, 9], $range->prefix(7, false, 8, $bounds));
        self::assertSame([
            ['website_id = ?', 2],
            ['customer_group_id = ?', 3],
            ['min_price >= CAST(? AS DECIMAL(26,10))', '4.9950000000'],
            ['min_price <= CAST(? AS DECIMAL(26,10))', '5.0100000000']
        ], $where);
    }

    public function testBoundedPrefixSkipsCustomPriceJoin(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::never())->method('fetchCol');
        self::assertSame([], $this->range($db, [])->prefix(7, true, 8, ['max_indexed_price' => '5']));
    }

    public function testIdOrderedProbeUsesScopedPriceRangeAndReturnsOnlyProductIds(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchCol')->willReturn(['31', '21']);
        $db->expects(self::never())->method('fetchAll');
        $where = [];
        $range = $this->range($db, group: 4, where: $where);
        self::assertSame([31, 21], $range->read(7, false, 10, ['min_indexed_price' => '5.0100000000'], true));
        self::assertSame([
            ['website_id = ?', 2],
            ['customer_group_id = ?', 4],
            ['min_price >= CAST(? AS DECIMAL(26,10))', '5.0100000000']
        ], $where);
    }

    public function testPriceProbePreservesExactBoundsAndReturnsCompleteSmallRanges(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(2))->method('fetchAll')->willReturn(
            [['entity_id' => '11', 'min_price' => '16.600000']],
            []
        );
        $where = [];
        $range = $this->range($db, group: 5, where: $where);
        $bounds = ['min_indexed_price' => '16.5999999999', 'max_indexed_price' => '16.6000000000'];
        self::assertSame([11], $range->read(7, true, 15, $bounds));
        self::assertSame([
            ['website_id = ?', 2],
            ['customer_group_id = ?', 5],
            ['min_price >= CAST(? AS DECIMAL(26,10))', '16.5999999999'],
            ['min_price <= CAST(? AS DECIMAL(26,10))', '16.6000000000']
        ], $where);
        self::assertSame([], $range->read(7, false, 15, ['max_indexed_price' => '0']));
        self::assertSame(['min_price >= CAST(? AS DECIMAL(26,10))', '0'], $where[6]);
    }

    public function testBoundaryPriceUsesHighestIdsAcrossTheEntireTie(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['entity_id' => '9', 'min_price' => '12.199900'],
                ['entity_id' => '4', 'min_price' => '12.200000'],
                ['entity_id' => '6', 'min_price' => '12.200000'],
                ['entity_id' => '8', 'min_price' => '12.200000']
            ],
            [
                ['entity_id' => '102', 'min_price' => '12.200000'],
                ['entity_id' => '88', 'min_price' => '12.200000']
            ]
        );
        self::assertSame([9, 102, 88], $this->range($db)->read(7, true, 3));
    }

    public function testUnsplitPriceDoesNotRequestASecondLookup(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchAll')->willReturn([
            ['entity_id' => '5', 'min_price' => '42.00'],
            ['entity_id' => '3', 'min_price' => '41.00']
        ]);
        self::assertSame([5], $this->range($db)->read(7, false, 1));
    }

    public function testCustomPriceJoinDoesNotUseTheNativeTable(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::never())->method('fetchAll');
        self::assertNull($this->range($db, [])->read(7, false, 12));
    }

    public function testReadsSourcePricesInOneScopedQueryAndKeepsFreeProducts(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchPairs')->willReturn([
            20 => '29.999999',
            21 => '0.000000',
            22 => null,
            23 => '-2.000000',
        ]);
        $where = [];
        $range = $this->range($db, group: 6, where: $where);

        self::assertSame([20 => '29.999999', 21 => '0.000000'], $range->forProducts(7, [20, 21, 22, 23, 24]));
        self::assertSame([
            ['website_id = ?', 2],
            ['customer_group_id = ?', 6],
            ['entity_id IN (?)', [20, 21, 22, 23, 24]],
        ], $where);
    }

    private function range(AdapterInterface $db, ?array $from = null, int $group = 0, array &$where = []): PriceRange
    {
        $limits = $this->createStub(ProductLimitation::class);
        $limits->method('isUsingPriceIndex')->willReturn(true);
        $limits->method('getWebsiteId')->willReturn(2);
        $limits->method('getCustomerGroupId')->willReturn($group);
        $query = $this->createStub(Select::class);
        $query->method('getPart')->willReturn($from ?? [
            'price_index' => ['joinType' => Select::INNER_JOIN, 'tableName' => 'catalog_product_index_price_2']
        ]);
        foreach (['from', 'order', 'limit'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $query->method('where')->willReturnCallback(
            static function (string $sql, mixed $value = null) use ($query, &$where): Select {
                $where[] = [$sql, $value];
                return $query;
            }
        );
        $db->method('select')->willReturn($query);
        $products = $this->createStub(Collection::class);
        foreach (['setStoreId', 'addStoreFilter', 'addFinalPrice'] as $method) {
            $products->method($method)->willReturnSelf();
        }
        $products->method('getLimitationFilters')->willReturn($limits);
        $products->method('getSelect')->willReturn($query);
        $products->method('getConnection')->willReturn($db);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($products);
        return new PriceRange($factory);
    }
}
