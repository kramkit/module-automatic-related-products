<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Channels;

use KramKit\AutomaticRelatedProducts\Model\Cart\CrossSells;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Link;
use Magento\Catalog\Model\Product\LinkFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Link\Collection as LinkCollection;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\EntityManager\EntityMetadata;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\RelatedProducts;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class CrossSellsTest extends TestCase
{
    public function testKeepsCartChildrenAndManualCrossSellsOutOfABoundedUniqueShelf(): void
    {
        $firstSource = $this->product(1);
        $secondSource = $this->product(2);
        $firstProduct = $this->product(7);
        $secondProduct = $this->product(8);
        $parent = $this->configurableItem(1);
        $child = $this->item(11, 1)->setParentItem($parent);
        $cartItems = [$parent, $this->item(2), $child, $this->item(12, 0, true)];

        $quote = $this->createStub(Quote::class);
        $quote->method('getStoreId')->willReturn(4);
        $quote->method('getItemsCollection')->willReturn($cartItems);
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('byIds')->with(4, [1, 2])
            ->willReturn([2 => $secondSource, 1 => $firstSource]);
        $sources->expects(self::never())->method('byVariantIds');

        $related = $this->createMock(RelatedProducts::class);
        $related->expects(self::once())->method('getRelatedProductIds')
            ->with(array_slice($cartItems, 0, 3))->willReturn([15]);

        $metadata = $this->createStub(EntityMetadata::class);
        $metadata->method('getLinkField')->willReturn('row_id');
        $metadataPool = $this->createStub(MetadataPool::class);
        $metadataPool->method('getMetadata')->willReturn($metadata);

        $products = $this->createMock(Collection::class);
        $products->expects(self::once())->method('setStoreId')->with(4)->willReturnSelf();
        $products->expects(self::once())->method('addIdFilter')->with([1, 2, 11, 15])->willReturnSelf();
        $products->expects(self::once())->method('getColumnValues')->with('row_id')->willReturn([101, 102, 111, 115]);
        $productFactory = $this->createStub(CollectionFactory::class);
        $productFactory->method('create')->willReturn($products);

        $links = $this->createMock(LinkCollection::class);
        $links->expects(self::once())->method('addLinkTypeIdFilter')->willReturnSelf();
        $links->expects(self::once())->method('addFieldToFilter')->with('product_id', ['in' => [101, 102, 111, 115]])
            ->willReturnSelf();
        $links->expects(self::once())->method('getColumnValues')->with('linked_product_id')->willReturn(['16']);
        $link = $this->createMock(Link::class);
        $link->expects(self::once())->method('useCrossSellLinks')->willReturnSelf();
        $link->expects(self::once())->method('getLinkCollection')->willReturn($links);
        $linkFactory = $this->createStub(LinkFactory::class);
        $linkFactory->method('create')->willReturn($link);

        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::exactly(2))->method('select')->willReturnMap([
            [
                $firstSource, false, null, [1, 2, 11, 15, 16], null, false, true,
                new Selection([$this->product(11), $firstProduct]),
            ],
            [
                $secondSource, false, null, [1, 2, 11, 15, 16, 7], null, false, true,
                new Selection([$this->product(16), $firstProduct, $secondProduct, $this->product(9)]),
            ],
        ]);

        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('variantsEnabled')->with(4)->willReturn(false);
        $settings->expects(self::once())->method('limit')->with(4)->willReturn(2);
        $crossSells = new CrossSells(
            $settings,
            $sources,
            $recommender,
            $related,
            $productFactory,
            $linkFactory,
            $metadataPool
        );

        self::assertSame([$firstProduct, $secondProduct], $crossSells->select($quote, 4));
    }

    public function testUsesDistinctVariantPairsAndPlainItemsInQuoteOrderWithinTheSharedSourceLimit(): void
    {
        $firstLine = $this->configurableItem(30);
        $firstChild = $this->item(31)->setParentItem($firstLine);
        $repeatLine = $this->configurableItem(30);
        $repeatChild = $this->item(31)->setParentItem($repeatLine);
        $secondLine = $this->configurableItem(30);
        $secondChild = $this->item(32)->setParentItem($secondLine);
        $lateLine = $this->configurableItem(33);
        $lateChild = $this->item(34)->setParentItem($lateLine);
        $quote = $this->createStub(Quote::class);
        $quote->method('getStoreId')->willReturn(4);
        $quote->method('getItemsCollection')->willReturn([
            $firstLine, $firstChild, $this->item(2), $repeatLine, $repeatChild, $secondLine, $secondChild,
            $this->item(3), $this->item(4), $this->item(5), $this->item(6), $this->item(7), $lateLine, $lateChild,
            $this->item(8),
        ]);

        $firstVariant = $this->product(30);
        $secondVariant = $this->product(30);
        $plain = [];
        foreach (range(2, 7) as $id) {
            $plain[$id] = $this->product($id);
        }
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('byIds')->with(4, [2, 3, 4, 5, 6, 7])->willReturn($plain);
        $sources->expects(self::once())->method('byVariantIds')->with(4, [
            '30:31' => ['parent_id' => 30, 'selected_id' => 31],
            '30:32' => ['parent_id' => 30, 'selected_id' => 32],
        ])->willReturn(['30:32' => $secondVariant, '30:31' => $firstVariant]);

        $seenSources = [];
        $result = $this->product(40);
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::exactly(8))->method('select')->willReturnCallback(
            function (Product $source, bool $useCache, ?array $rules, array $omitIds) use (&$seenSources, $result) {
                $seenSources[] = $source;
                self::assertEmpty(array_diff([8, 30, 31, 32, 33, 34], $omitIds));
                return new Selection([$this->product(31), $result]);
            }
        );

        self::assertSame([$result], $this->variantCrossSells($sources, $recommender)->select($quote, 4));
        self::assertSame([$firstVariant, $plain[2], $secondVariant, ...array_slice($plain, 1)], $seenSources);
    }

    public function testSkipsUnresolvedAndAmbiguousConfigurableLines(): void
    {
        $missing = $this->configurableItem(30);
        $deleted = $this->configurableItem(40);
        $deletedChild = $this->item(41, 0, true)->setParentItem($deleted);
        $ambiguous = $this->configurableItem(50);
        $first = $this->item(51)->setParentItem($ambiguous);
        $second = $this->item(52)->setParentItem($ambiguous);
        $wrongLine = $this->configurableItem(60);
        $wrongLine->addChild($first);
        $unlinked = $this->configurableItem(70);
        $unlinkedChild = $this->item(71)->setParentItem($unlinked);
        $quote = $this->createStub(Quote::class);
        $quote->method('getStoreId')->willReturn(4);
        $quote->method('getItemsCollection')->willReturn([
            $missing, $deleted, $deletedChild, $ambiguous, $first, $second, $wrongLine, $unlinked, $unlinkedChild,
        ]);

        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('byIds');
        $sources->expects(self::once())->method('byVariantIds')->with(4, [
            '70:71' => ['parent_id' => 70, 'selected_id' => 71],
        ])->willReturn([]);
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::never())->method('select');

        self::assertSame([], $this->variantCrossSells($sources, $recommender)->select($quote, 4));
    }

    private function variantCrossSells(StorefrontProducts $sources, Recommender $recommender): CrossSells
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('variantsEnabled')->with(4)->willReturn(true);
        $settings->method('limit')->willReturn(4);
        $metadata = $this->createStub(EntityMetadata::class);
        $metadata->method('getLinkField')->willReturn('entity_id');
        $metadataPool = $this->createStub(MetadataPool::class);
        $metadataPool->method('getMetadata')->willReturn($metadata);
        $products = $this->createStub(Collection::class);
        $products->method('setStoreId')->willReturnSelf();
        $products->method('addIdFilter')->willReturnSelf();
        $products->method('getColumnValues')->willReturn([]);
        $productFactory = $this->createStub(CollectionFactory::class);
        $productFactory->method('create')->willReturn($products);
        $related = $this->createStub(RelatedProducts::class);
        $related->method('getRelatedProductIds')->willReturn([]);

        return new CrossSells(
            $settings,
            $sources,
            $recommender,
            $related,
            $productFactory,
            $this->createStub(LinkFactory::class),
            $metadataPool
        );
    }

    private function configurableItem(int $productId): Item
    {
        return $this->item($productId)->setProductType(Configurable::TYPE_CODE);
    }

    private function item(int $productId, int $parentId = 0, bool $deleted = false): Item
    {
        $item = (new ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $item->setData('product_id', $productId);
        $item->setData('parent_item_id', $parentId);
        $item->isDeleted($deleted);
        return $item;
    }

    private function product(int $id): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        return $product;
    }
}
