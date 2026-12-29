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
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class VariantSourcesTest extends TestCase
{
    private const STORE_ID = 4;
    private const FIT_CODES = ['thread_size', 'finish'];
    private const RULES = [['source' => '*', 'target' => 'same', 'attribute' => 'thread_size']];
    private const PRICED_RULES = [
        ['source' => '*', 'target' => 'same', 'attribute' => 'thread_size', 'max_price_percent' => '100'],
        ['source' => '*', 'target' => 'same', 'attribute' => 'finish'],
    ];

    /**
     * @var Catalog&MockObject
     */
    private Catalog $catalog;

    /**
     * @var Settings&MockObject
     */
    private Settings $settings;

    /**
     * @var ManualLinks&MockObject
     */
    private ManualLinks $links;

    /**
     * @var VariantLinks&MockObject
     */
    private VariantLinks $variants;

    /**
     * @var SourceAttributes&MockObject
     */
    private SourceAttributes $attributes;

    /**
     * Set up the collaborators shared by the two selection entry points.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog = $this->createMock(Catalog::class);
        $this->settings = $this->createMock(Settings::class);
        $this->links = $this->createMock(ManualLinks::class);
        $this->variants = $this->createMock(VariantLinks::class);
        $this->attributes = $this->createMock(SourceAttributes::class);
    }

    /**
     * Preserve labeled, exact selections and derive each source from its own child.
     *
     * @return void
     */
    public function testResolvesSkuPairsInOneStoreScopedBatch(): void
    {
        $parent = $this->product(11, 'TAP', Configurable::TYPE_CODE, Visibility::VISIBILITY_BOTH, [
            'row_id' => 111,
            'category_ids' => [31, 32],
            'thread_size' => 700,
            'finish' => 800,
            Catalog::SOURCE_PRICE => '71.000000',
            'related_product_ids' => [51],
            'up_sell_product_ids' => [52],
        ]);
        $other = $this->product(12, 'SINK', Configurable::TYPE_CODE, Visibility::VISIBILITY_IN_CATALOG, [
            'row_id' => 112,
            'category_ids' => [33],
        ]);
        $hidden = $this->product(13, 'HIDDEN', Configurable::TYPE_CODE, Visibility::VISIBILITY_NOT_VISIBLE, [
            'row_id' => 113,
        ]);
        $chrome = $this->product(21, 'TAP-Chrome', Type::TYPE_SIMPLE, Visibility::VISIBILITY_NOT_VISIBLE, [
            'category_ids' => [99],
            'thread_size' => 701,
            'finish' => 801,
            'related_product_ids' => [61, 62],
            'up_sell_product_ids' => [63],
        ]);
        $sibling = $this->product(22, 'TAP-Satin', Type::TYPE_VIRTUAL, Visibility::VISIBILITY_NOT_VISIBLE, [
            'thread_size' => 702,
        ]);
        $basin = $this->product(23, 'SINK-White', Type::TYPE_SIMPLE, Visibility::VISIBILITY_IN_CATALOG, [
            'thread_size' => 703,
            'finish' => 803,
        ]);
        $soldOutParent = $this->product(14, 'SOLD-OUT', Configurable::TYPE_CODE, Visibility::VISIBILITY_BOTH, [
            'row_id' => 114,
        ]);
        $soldOut = $this->product(24, 'TAP-SoldOut', Type::TYPE_SIMPLE);
        $stockUnknown = $this->product(25, 'SINK-UnknownStock', Type::TYPE_SIMPLE);
        $configurableChild = $this->product(26, 'NESTED', Configurable::TYPE_CODE, Visibility::VISIBILITY_NOT_VISIBLE, [
            'row_id' => 126,
        ]);
        $original = $parent->getData();
        $pairs = [
            'chrome' => ['sku' => 'TAP', 'selected_sku' => 'TAP-Chrome'],
            'crossed' => ['sku' => 'SINK', 'selected_sku' => 'TAP-Chrome'],
            'satin' => ['sku' => 'TAP', 'selected_sku' => 'TAP-Satin'],
            4 => ['sku' => 'TAP', 'selected_sku' => 'TAP-Chrome'],
            'basin' => ['sku' => 'SINK', 'selected_sku' => 'SINK-White'],
            'wrong-parent-case' => ['sku' => 'tap', 'selected_sku' => 'TAP-Chrome'],
            'wrong-child-case' => ['sku' => 'TAP', 'selected_sku' => 'tap-chrome'],
            'hidden-parent' => ['sku' => 'HIDDEN', 'selected_sku' => 'TAP-Chrome'],
            'sold-out-parent' => ['sku' => 'SOLD-OUT', 'selected_sku' => 'TAP-Chrome'],
            'sold-out' => ['sku' => 'TAP', 'selected_sku' => 'TAP-SoldOut'],
            'unknown-stock' => ['sku' => 'SINK', 'selected_sku' => 'SINK-UnknownStock'],
            'missing-child' => ['sku' => 'SINK', 'selected_sku' => 'MISSING'],
            'configurable-child' => ['sku' => 'TAP', 'selected_sku' => 'NESTED'],
            'simple-parent' => ['sku' => 'TAP-Chrome', 'selected_sku' => 'TAP-Satin'],
        ];
        $sources = $this->expectSourceLoad(
            'sku',
            [
                'TAP', 'SINK', 'tap', 'HIDDEN', 'SOLD-OUT', 'TAP-Chrome', 'TAP-Satin', 'SINK-White', 'tap-chrome',
                'TAP-SoldOut', 'SINK-UnknownStock', 'MISSING', 'NESTED',
            ],
            [
                11 => $parent, 12 => $other, 13 => $hidden, 14 => $soldOutParent,
                21 => $chrome, 22 => $sibling, 23 => $basin,
                24 => $soldOut, 25 => $stockUnknown, 26 => $configurableChild,
            ],
            [
                'TAP' => true, 'TAP-Chrome' => true, 'TAP-Satin' => true, 'SINK' => true,
                'SINK-White' => true, 'SOLD-OUT' => false, 'TAP-SoldOut' => false, 'SINK-UnknownStock' => null,
            ],
            self::FIT_CODES
        );
        $this->settings->expects(self::never())->method('rules');
        $this->attributes->expects(self::atLeastOnce())->method('forRules')
            ->with(self::PRICED_RULES)->willReturn(self::FIT_CODES);
        $this->variants->expects(self::once())->method('valid')->with([111, 112, 114], [21, 22, 23, 24, 25])
            ->willReturn([
                111 => [21 => true, 22 => true, 24 => true],
                112 => [23 => true, 25 => true],
                114 => [21 => true],
            ]);
        $this->links->expects(self::once())->method('preload')->with(self::identicalTo([
            11 => $parent, 21 => $chrome, 22 => $sibling, 12 => $other, 23 => $basin,
        ]));
        $this->catalog->expects(self::once())->method('preloadSourcePrices')
            ->with(self::STORE_ID, self::identicalTo([21 => $chrome, 22 => $sibling, 23 => $basin]))
            ->willReturnCallback(static function (int $storeId, array $children): void {
                $children[21]->setData(Catalog::SOURCE_PRICE, '19.500000');
                $children[22]->setData(Catalog::SOURCE_PRICE, null);
                $children[23]->setData(Catalog::SOURCE_PRICE, '28.000000');
            });

        $resolved = $sources->bySelections(self::STORE_ID, $pairs, self::PRICED_RULES);

        self::assertSame(['chrome', 'satin', 4, 'basin'], array_keys($resolved));
        self::assertNotSame($parent, $resolved['chrome']);
        self::assertNotSame($resolved['chrome'], $resolved[4]);
        self::assertSame($resolved['chrome']->getData(), $resolved[4]->getData());
        self::assertSame(array_replace($original, [
            'thread_size' => 701,
            'finish' => 801,
            Catalog::SOURCE_PRICE => '19.500000',
            'related_product_ids' => [51, 61, 62, 21],
            'up_sell_product_ids' => [52, 63],
        ]), $resolved['chrome']->getData());
        self::assertSame(array_replace($original, [
            'thread_size' => 702,
            'finish' => null,
            Catalog::SOURCE_PRICE => null,
            'related_product_ids' => [51, 22],
        ]), $resolved['satin']->getData());
        self::assertNotSame($other, $resolved['basin']);
        self::assertSame(12, $resolved['basin']->getId());
        self::assertSame([33], $resolved['basin']->getCategoryIds());
        self::assertSame(703, $resolved['basin']->getData('thread_size'));
        self::assertSame($original, $parent->getData());
    }

    /**
     * Resolve a cart selection by its own entity IDs using the store's active rules.
     *
     * @return void
     */
    public function testResolvesAnIdPairWithActiveRules(): void
    {
        $parent = $this->product(11, 'TAP', Configurable::TYPE_CODE, Visibility::VISIBILITY_BOTH, ['row_id' => 111]);
        $child = $this->product(21, 'TAP-Chrome', Type::TYPE_SIMPLE, Visibility::VISIBILITY_NOT_VISIBLE, [
            'thread_size' => 701,
            'related_product_ids' => [61],
            'up_sell_product_ids' => [63],
        ]);
        $sources = $this->expectSourceLoad(
            'entity_id',
            [11, 21],
            [11 => $parent, 21 => $child],
            ['TAP' => true, 'TAP-Chrome' => true],
            ['thread_size']
        );
        $this->settings->expects(self::once())->method('rules')->with(self::STORE_ID)->willReturn(self::RULES);
        $this->attributes->expects(self::atLeastOnce())->method('forRules')
            ->with(self::RULES)->willReturn(['thread_size']);
        $this->variants->expects(self::once())->method('valid')->with([111], [21])->willReturn([111 => [21 => true]]);
        $this->links->expects(self::once())->method('preload')->with(self::identicalTo([11 => $parent, 21 => $child]));
        $this->catalog->expects(self::never())->method('preloadSourcePrices');

        $source = $sources->bySelectionIds(self::STORE_ID, 11, 21);

        self::assertInstanceOf(Product::class, $source);
        self::assertSame(11, $source->getId());
        self::assertSame('TAP', $source->getSku());
        self::assertSame(701, $source->getData('thread_size'));
        self::assertSame([61, 21], $source->getRelatedProductIds());
        self::assertSame([63], $source->getUpSellProductIds());
    }

    /**
     * Skip enrichment when the child is linked to a different parent.
     *
     * @return void
     */
    public function testRejectsUnlinkedIdPair(): void
    {
        $parent = $this->product(11, 'TAP', Configurable::TYPE_CODE, Visibility::VISIBILITY_BOTH, ['row_id' => 111]);
        $child = $this->product(23, 'SINK-White', Type::TYPE_SIMPLE);
        $sources = $this->expectSourceLoad(
            'entity_id',
            [11, 23],
            [11 => $parent, 23 => $child],
            [],
            self::FIT_CODES
        );
        $this->settings->expects(self::once())->method('rules')->with(self::STORE_ID)->willReturn(self::PRICED_RULES);
        $this->attributes->expects(self::atLeastOnce())->method('forRules')
            ->with(self::PRICED_RULES)->willReturn(self::FIT_CODES);
        $this->variants->expects(self::once())->method('valid')->with([111], [23])->willReturn([112 => [23 => true]]);
        $this->links->expects(self::never())->method('preload');
        $this->catalog->expects(self::never())->method('preloadSourcePrices');

        self::assertNull($sources->bySelectionIds(self::STORE_ID, 11, 23));
    }

    public function testMixedLookupSharesParentAndPreservesStandaloneVisibility(): void
    {
        $this->settings->expects(self::never())->method('rules');
        $parent = $this->product(11, 'A', Configurable::TYPE_CODE, Visibility::VISIBILITY_BOTH, [
            'row_id' => 111,
            'thread_size' => 700
        ]);
        $child = $this->product(21, 'B', Type::TYPE_SIMPLE, Visibility::VISIBILITY_NOT_VISIBLE, [
            'thread_size' => 701
        ]);
        $outside = $this->product(32, 'OUT', Type::TYPE_SIMPLE, Visibility::VISIBILITY_BOTH);
        $visible = $this->createMock(Collection::class);
        $visible->expects(self::once())->method('setStoreId')->with(self::STORE_ID)->willReturnSelf();
        $visible->expects(self::once())->method('addStoreFilter')->with(self::STORE_ID)->willReturnSelf();
        $visible->expects(self::once())->method('addIdFilter')->with([11, 32])->willReturnSelf();
        $visible->expects(self::once())->method('setVisibility')->with([2, 4])->willReturnSelf();
        $visible->expects(self::once())->method('getAllIds')->willReturn(['11']);
        $sources = $this->expectSourceLoad(
            'sku',
            ['A', 'B', 'OUT', 'a'],
            [$parent, $child, $outside],
            ['A' => true, 'B' => true],
            self::FIT_CODES,
            $visible
        );
        $this->attributes->expects(self::once())->method('forRules')->willReturn(self::FIT_CODES);
        $this->variants->expects(self::once())->method('valid')->with([111], [21])->willReturn([111 => [21 => true]]);
        $this->links->expects(self::once())->method('preload')->with([11 => $parent, 21 => $child]);
        $this->catalog->expects(self::once())->method('preloadSourcePrices')
            ->with(self::STORE_ID, [21 => $child, 11 => $parent]);
        $result = $sources->bySelections(
            self::STORE_ID,
            ['pair' => ['sku' => 'A', 'selected_sku' => 'B']],
            self::PRICED_RULES,
            ['a1' => 'A', 'b' => 'B', 'outside' => 'OUT', 'lower' => 'a']
        );
        self::assertSame(['a1', 'pair'], array_keys($result));
        self::assertSame($parent, $result['a1']);
        self::assertSame(700, $result['a1']->getData('thread_size'));
        self::assertSame(701, $result['pair']->getData('thread_size'));
    }

    /**
     * Expect a single query for both roles, followed by one salability lookup.
     *
     * @param string $field
     * @param array $values
     * @param Product[] $items
     * @param array $salable
     * @param string[] $codes
     * @param Collection|null $visibilityQuery
     * @return StorefrontProducts
     */
    private function expectSourceLoad(
        string $field,
        array $values,
        array $items,
        array $salable,
        array $codes,
        ?Collection $visibilityQuery = null
    ): StorefrontProducts {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with(self::STORE_ID)->willReturnSelf();
        $collection->expects(self::once())->method('addStoreFilter')->with(self::STORE_ID)->willReturnSelf();
        $filters = [];
        $collection->expects(self::exactly(2))->method('addAttributeToFilter')->willReturnCallback(
            static function (string $attribute, array|int $value) use ($collection, &$filters): Collection {
                $filters[$attribute] = $value;
                return $collection;
            }
        );
        $collection->expects(self::once())->method('addAttributeToSelect')
            ->with(array_merge(['sku', 'type_id', 'status', 'visibility'], $codes))->willReturnSelf();
        $collection->expects(self::never())->method('setVisibility');
        $collection->expects(self::once())->method('load')->willReturnCallback(
            static function () use ($collection, $field, $values, &$filters): Collection {
                self::assertSame([$field => ['in' => $values], 'status' => Status::STATUS_ENABLED], $filters);
                return $collection;
            }
        );
        $collection->expects(self::once())->method('addCategoryIds')->willReturnSelf();
        $collection->expects(self::once())->method('getItems')->willReturn($items);
        $factory = $this->createMock(CollectionFactory::class);
        $queries = $visibilityQuery ? [$collection, $visibilityQuery] : [$collection];
        $factory->expects(self::exactly(count($queries)))->method('create')->willReturn(...$queries);
        $visibility = $this->createStub(Visibility::class);
        $visibility->method('getVisibleInCatalogIds')
            ->willReturn([Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH]);
        $this->variants->method('linkField')->willReturn('row_id');
        $skus = array_keys($salable);
        $this->catalog->expects($salable ? self::once() : self::never())->method('salable')
            ->with(self::STORE_ID, $skus)->willReturn(array_filter($salable, static fn ($value) => $value !== null));

        return new StorefrontProducts(
            $factory,
            $visibility,
            $this->catalog,
            $this->settings,
            $this->attributes,
            $this->links,
            $this->variants
        );
    }

    /**
     * Make a product that supports Magento data and native link getters without using a catalog database.
     *
     * @param int $id
     * @param string $sku
     * @param string $type
     * @param int $visibility
     * @param array $data
     * @return Product
     */
    private function product(
        int $id,
        string $sku,
        string $type,
        int $visibility = Visibility::VISIBILITY_IN_CATALOG,
        array $data = []
    ): Product {
        $product = new class extends Product {
            public function __construct()
            {
            }

            public function getSku()
            {
                return $this->getData('sku');
            }
        };
        $product->setData($data + [
            'entity_id' => $id,
            'sku' => $sku,
            'type_id' => $type,
            'visibility' => $visibility,
            'category_ids' => [],
            'related_product_ids' => [],
            'up_sell_product_ids' => [],
        ]);

        return $product;
    }
}
