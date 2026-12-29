<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\ManualLinks;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductLink\Data\ListResult;
use Magento\Catalog\Model\ProductLink\ProductLinkQuery;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use PHPUnit\Framework\TestCase;

class ManualLinksTest extends TestCase
{
    public function testNonstandardLinkFieldKeepsTheUnmodifiedSourceLookup(): void
    {
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getLinkField')->willReturn('row_id');
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('getResource')->willReturn($resource);
        $collection->expects(self::never())->method('getConnection');
        $collection->expects(self::never())->method('getSelect');
        (new ManualLinks($this->createStub(ProductLinkQuery::class)))->checkPresence($collection);
    }

    public function testOnlyExplicitEmptyLinkSetsSeedTheNativeMapProvider(): void
    {
        $products = [];
        $key = 'kramkit_related_has_links';
        foreach ([0, '0', 1, '1', null, false, 'invalid'] as $i => $present) {
            $product = new class extends Product {
                public function __construct()
                {
                }

                public function getSku()
                {
                    return $this->getData('sku');
                }
            };
            $product->setData(['sku' => 'Part-' . $i, $key => $present]);
            $products[] = $product;
        }
        $products[0]->setData('up_sell_products', [$products[1]]);
        $query = $this->createMock(ProductLinkQuery::class);
        $query->expects(self::once())->method('search')->willReturnCallback(
            static function (array $criteria) use ($products, $key): array {
                self::assertCount(count($products), $criteria);
                foreach ($criteria as $i => $request) {
                    $product = $request->getBelongsToProduct();
                    self::assertSame($products[$i], $product);
                    self::assertFalse($product->hasData($key));
                    self::assertSame($i < 2 ? [] : null, $product->getData('related_products'));
                    self::assertSame($i < 2, $product->hasData('up_sell_products'));
                }
                self::assertSame([$products[1]], $products[0]->getData('up_sell_products'));
                self::assertSame([], $products[1]->getData('up_sell_products'));
                return array_fill(0, count($criteria), new ListResult([], null));
            }
        );
        (new ManualLinks($query))->preload($products);
    }

    public function testRequestsOnlyRequiredTypesForSingleAndBatchedOriginalInstances(): void
    {
        $products = [];
        for ($id = 1; $id <= 101; $id++) {
            $product = $this->createStub(Product::class);
            $product->method('getSku')->willReturn('Part-' . $id);
            $products[$id] = $product;
        }
        $query = $this->createMock(ProductLinkQuery::class);
        $sizes = [];
        $seen = [];
        $query->expects(self::exactly(3))->method('search')->willReturnCallback(
            static function (array $criteria) use (&$sizes, &$seen): array {
                $sizes[] = count($criteria);
                foreach ($criteria as $request) {
                    self::assertSame(['related', 'upsell'], $request->getLinkTypes());
                    $seen[] = $request->getBelongsToProduct();
                }
                return array_fill(0, count($criteria), new ListResult([], null));
            }
        );
        $links = new ManualLinks($query);
        $links->preload([]);
        $links->preload([$products[1]]);
        $links->preload($products);
        self::assertSame([1, 100, 1], $sizes);
        self::assertSame([$products[1], ...array_values($products)], $seen);
    }

    public function testRejectedBatchUsesNativeExclusionsForEverySource(): void
    {
        $query = $this->createStub(ProductLinkQuery::class);
        $query->method('search')->willThrowException(new \Exception('Duplicate product ID'));
        $products = [$this->createMock(Product::class), $this->createMock(Product::class)];
        foreach ($products as $product) {
            $product->expects(self::once())->method('getRelatedProductIds')->willReturn([42]);
            $product->expects(self::once())->method('getUpSellProductIds')->willReturn([]);
        }
        (new ManualLinks($query))->preload($products);
    }

    public function testLinkErrorsAreNotTreatedAsEmptyExclusions(): void
    {
        $query = $this->createStub(ProductLinkQuery::class);
        $error = new \RuntimeException('Cannot load product links');
        $query->method('search')->willReturn([new ListResult([], null), new ListResult(null, $error)]);
        $this->expectExceptionObject($error);
        (new ManualLinks($query))->preload([$this->createStub(Product::class), $this->createStub(Product::class)]);
    }
}
