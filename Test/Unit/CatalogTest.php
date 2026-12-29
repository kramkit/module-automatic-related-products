<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\PriceRange;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class CatalogTest extends TestCase
{
    public function testPreloadPreservesJoinedNullAndZeroAndQueriesOnlyMissingColumns(): void
    {
        $catalog = new class extends Catalog {
            /** @var array */
            public array $calls = [];

            public function __construct()
            {
            }

            public function indexedPrices(int $storeId, array $ids): array
            {
                $this->calls[] = [$storeId, $ids];
                return [7 => '99.000000'];
            }
        };
        $products = [];
        foreach ([4 => null, 5 => '0.000000', 6 => 'bad', 7 => null] as $id => $price) {
            $product = new class extends Product {
                public function __construct()
                {
                }

                public function getId()
                {
                    return $this->getData('entity_id');
                }
            };
            $product->setData('entity_id', $id);
            if ($id !== 7) {
                $product->setData(PriceRange::JOINED_PRICE, $price);
            }
            $products[$id] = $product;
        }
        $catalog->preloadSourcePrices(3, $products);
        self::assertSame([[3, [7]]], $catalog->calls);
        foreach ([4 => null, 5 => '0.000000', 6 => null, 7 => '99.000000'] as $id => $expected) {
            self::assertFalse($products[$id]->hasData(PriceRange::JOINED_PRICE));
            self::assertTrue($products[$id]->hasData(Catalog::SOURCE_PRICE));
            self::assertSame($expected, $catalog->sourcePrice($products[$id]));
        }
    }

    public function testPriceSpreadCountsOnlyPreloadedPricesForTheSameFit(): void
    {
        $catalog = new class extends Catalog {
            public function __construct()
            {
            }
        };
        $sources = [];
        $step = ['attribute' => 'fit', 'option_id' => 4];
        foreach ([[4, '0'], [4, '0'], [4, null], [9, '90'], [4, '20'], [4, '30'], [4, '40']] as [$fit, $price]) {
            $source = $this->createStub(Product::class);
            $source->method('getData')->willReturnCallback(
                static fn (string $key): mixed => $key === 'fit' ? $fit : $price
            );
            $sources[] = $source;
            self::assertSame(count($sources) === 7, $catalog->hasPriceSpread($sources, $step));
        }
    }

    public function testFullyReservedTargetsNeedNoPinLookupOrCollection(): void
    {
        $catalog = new class extends Catalog {
            public function __construct()
            {
            }
        };
        $step = ['pins' => ['PIN'], 'ranked_ids' => [123], 'category_ids' => [4, 5]];
        foreach ([[[4, 5], []], [[], [4, 5]], [[4], [5]]] as [$fit, $price]) {
            $step['reserved'] = $fit;
            $step['price_reserved'] = $price;
            self::assertSame([], $catalog->candidates(1, $step, [], [], 12));
        }
    }
}
