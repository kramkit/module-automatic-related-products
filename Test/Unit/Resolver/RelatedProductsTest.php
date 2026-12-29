<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Resolver;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Resolver\GroupItems;
use KramKit\AutomaticRelatedProducts\Model\Resolver\RelatedProductGroups;
use KramKit\AutomaticRelatedProducts\Model\Resolver\RelatedProducts;
use KramKit\AutomaticRelatedProducts\Model\RulePlanner;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\CatalogGraphQl\Model\Resolver\Product\ProductFieldsSelector;
use Magento\CatalogGraphQl\Model\Resolver\Products\DataProvider\Product as ProductDataProvider;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\Resolver\ResolveRequest;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class RelatedProductsTest extends TestCase
{
    private const STORE_ID = 5;
    private const FIELD_NAME = 'kramkitRelatedProducts';

    /** @var Field */
    private Field $field;

    /** @var ContextInterface */
    private ContextInterface $context;

    protected function setUp(): void
    {
        $this->field = $this->createStub(Field::class);
        $this->field->method('getName')->willReturn(self::FIELD_NAME);
        $this->context = $this->createStub(ContextInterface::class);
    }

    public function testSharesEligibleWorkAcrossSourcesAndAliasesOnlyInTheCurrentBatch(): void
    {
        $first = $this->request('first');
        $firstAlias = $this->request('first');
        $second = $this->request('second');
        $third = $this->request('third');
        $sourceOne = $this->source(10);
        $sourceTwo = $this->source(11, [23]);
        $sourceThree = $this->source(12);
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::exactly(2))->method('bySkus')->with(self::STORE_ID, ['first', 'second', 'third'])
            ->willReturn(['first' => $sourceOne, 'second' => $sourceTwo, 'third' => $sourceThree]);

        $shared = $this->product(21, 'shared');
        $unavailable = $this->product(22, 'unavailable');
        $linked = $this->product(23, 'linked');
        $refill = $this->product(24, 'refill');
        $different = $this->product(25, 'different');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(2))->method('activeCategories')->with(self::STORE_ID, [40])->willReturn([40]);
        $catalog->expects(self::exactly(6))->method('options')->willReturnMap([
            [$sourceOne, ['finish'], ['finish' => 8]],
            [$sourceTwo, ['finish'], ['finish' => 8]],
            [$sourceThree, ['finish'], ['finish' => 9]]
        ]);
        $candidateCalls = [];
        $catalog->expects(self::exactly(6))->method('candidates')->willReturnCallback(
            static function (
                int $storeId,
                array $step,
                array $omit,
                array $excluded,
                int $window
            ) use (
                &$candidateCalls,
                $shared,
                $unavailable,
                $linked,
                $refill,
                $different
            ): array {
                self::assertSame(self::STORE_ID, $storeId);
                self::assertSame(['blocked'], $excluded);
                self::assertTrue($step['selection_only']);
                self::assertSame(10, $window);
                $candidateCalls[] = [$step['option_id'], $omit];
                if ($step['option_id'] === 9) {
                    return [$refill, $different];
                }
                return [$shared, $unavailable, $omit ? $refill : $linked];
            }
        );
        $stockReads = [];
        $catalog->expects(self::exactly(8))->method('salable')->willReturnCallback(
            static function (int $storeId, array $skus) use (&$stockReads): array {
                self::assertSame(self::STORE_ID, $storeId);
                $stockReads[] = $skus;
                return array_intersect_key([
                    'shared' => count($stockReads) === 1,
                    'unavailable' => false,
                    'linked' => true,
                    'refill' => true,
                    'different' => true
                ], array_flip($skus));
            }
        );
        $fields = $this->createStub(ProductFieldsSelector::class);
        $fields->method('getProductFieldsFromInfo')->willReturnMap([
            [$first->getInfo(), self::FIELD_NAME, ['sku']],
            [$firstAlias->getInfo(), self::FIELD_NAME, ['name']],
            [$second->getInfo(), self::FIELD_NAME, ['sku']],
            [$third->getInfo(), self::FIELD_NAME, ['sku']]
        ]);
        $resolver = $this->resolver($sources, $catalog, $fields, [
            [21, 23, 24, 25],
            [23, 24, 25]
        ], ['sku', 'name'], [$different, $refill, $linked, $shared]);

        $requests = [$first, $firstAlias, $second, $third];
        $firstBatch = $resolver->resolve($this->context, $this->field, $requests);
        $nextBatch = $resolver->resolve($this->context, $this->field, $requests);

        self::assertSame(['shared', 'linked'], array_column($firstBatch->findResponseFor($first), 'sku'));
        self::assertSame($firstBatch->findResponseFor($first), $firstBatch->findResponseFor($firstAlias));
        self::assertSame(['shared', 'refill'], array_column($firstBatch->findResponseFor($second), 'sku'));
        self::assertSame(['refill', 'different'], array_column($firstBatch->findResponseFor($third), 'sku'));
        self::assertSame(['linked'], array_column($nextBatch->findResponseFor($first), 'sku'));
        self::assertSame(['refill'], array_column($nextBatch->findResponseFor($second), 'sku'));
        self::assertSame(
            [[8, []], [8, [11, 23]], [9, []], [8, []], [8, [11, 23]], [9, []]],
            $candidateCalls
        );
        self::assertSame([
            ['shared', 'unavailable'], ['linked'], ['refill'], ['different'],
            ['shared', 'unavailable'], ['linked'], ['refill'], ['different']
        ], $stockReads);
    }

    public function testOneEligibleSourceUsesItsExclusionsInTheOnlyCandidateQuery(): void
    {
        $first = $this->request('first');
        $firstAlias = $this->request('first');
        $missing = $this->request('missing');
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('bySkus')->with(self::STORE_ID, ['first', 'missing'])
            ->willReturn(['first' => $this->source(10, [23])]);
        $candidate = $this->product(24, 'available');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('activeCategories')->with(self::STORE_ID, [40])->willReturn([40]);
        $catalog->method('options')->willReturn(['finish' => 8]);
        $catalog->expects(self::once())->method('candidates')
            ->with(self::STORE_ID, self::anything(), [10, 23], ['blocked'], 10)->willReturn([$candidate]);
        $catalog->expects(self::once())->method('salable')
            ->with(self::STORE_ID, ['available'])->willReturn(['available' => true]);
        $fields = $this->createStub(ProductFieldsSelector::class);
        $fields->method('getProductFieldsFromInfo')->willReturn(['sku']);
        $resolver = $this->resolver($sources, $catalog, $fields, [[24]], ['sku'], [$candidate]);

        $batch = $resolver->resolve($this->context, $this->field, [$first, $firstAlias, $missing]);

        self::assertSame(['available'], array_column($batch->findResponseFor($first), 'sku'));
        self::assertSame($batch->findResponseFor($first), $batch->findResponseFor($firstAlias));
        self::assertSame([], $batch->findResponseFor($missing));
    }

    public function testPricedSingleSourceOnlyLoadsOpenSlotsUnlessStockRequiresRefill(): void
    {
        $request = $this->request('first');
        $sources = $this->createStub(StorefrontProducts::class);
        $sources->method('bySkus')->willReturn(['first' => $this->source(10, [23])]);
        $unavailable = $this->product(26, 'unavailable');
        $first = $this->product(25, 'first-match');
        $next = $this->product(24, 'next-match');
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('activeCategories')->willReturn([40]);
        $catalog->method('sourcePrice')->willReturn('100.000000');
        $catalog->method('options')->willReturn(['finish' => 8]);
        $windows = [];
        $catalog->expects(self::exactly(3))->method('candidates')->willReturnCallback(
            static function (
                int $storeId,
                array $step,
                array $omitIds,
                array $omitSkus,
                int $window
            ) use (
                &$windows,
                $unavailable,
                $first,
                $next
            ): array {
                self::assertSame(self::STORE_ID, $storeId);
                self::assertSame([10, 23], $omitIds);
                self::assertSame(['blocked'], $omitSkus);
                self::assertSame('95.0000000000', $step['min_indexed_price']);
                self::assertSame('105.0000000000', $step['max_indexed_price']);
                self::assertSame($window === 2, $step['probe_price_prefix'] ?? false);
                $windows[] = $window;
                return match (count($windows)) {
                    1 => [$first, $next],
                    2 => [$unavailable, $first],
                    3 => [$unavailable, $first, $next],
                };
            }
        );
        $stockReads = [];
        $catalog->expects(self::exactly(3))->method('salable')->willReturnCallback(
            static function (int $storeId, array $skus) use (&$stockReads): array {
                self::assertSame(self::STORE_ID, $storeId);
                $stockReads[] = $skus;
                return array_intersect_key(['first-match' => true, 'next-match' => true], array_flip($skus));
            }
        );
        $fields = $this->createStub(ProductFieldsSelector::class);
        $fields->method('getProductFieldsFromInfo')->willReturn(['sku', 'price_range']);
        $resolver = $this->resolver(
            $sources,
            $catalog,
            $fields,
            [[25, 24], [25, 24]],
            ['sku', 'price_range'],
            [$next, $first],
            ['min_price_percent' => '95', 'max_price_percent' => '105']
        );

        for ($iteration = 0; $iteration < 2; $iteration++) {
            $batch = $resolver->resolve($this->context, $this->field, [$request]);
            self::assertSame(['first-match', 'next-match'], array_column($batch->findResponseFor($request), 'sku'));
        }
        self::assertSame([2, 2, 10], $windows);
        self::assertSame([['first-match', 'next-match'], ['unavailable', 'first-match'], ['next-match']], $stockReads);
    }

    public function testGroupedAliasesPreserveOrderingAndHydrateTheUnionOnce(): void
    {
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('bySkus')->with(5, ['1', 'B', 'C', 'UNKNOWN'])
            ->willReturn(['1' => $this->source(10), 'B' => $this->source(11), 'C' => $this->source(12)]);
        $red = $this->product(21, 'Red');
        $blue = $this->product(22, 'Blue');
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('activeCategories')->willReturn([40]);
        $catalog->method('options')->willReturn(['finish' => 2], ['finish' => 2], ['finish' => 3]);
        $catalog->expects(self::exactly(2))->method('candidates')->willReturn([$red, $blue], [$blue, $red]);
        $catalog->expects(self::once())->method('salable')->willReturn(['Red' => true, 'Blue' => true]);
        $fields = $this->createStub(ProductFieldsSelector::class);
        $fields->method('getProductFieldsFromInfo')->willReturn(['sku'], ['sku', 'name'], ['sku']);
        $service = $this->resolver($sources, $catalog, $fields, [[21, 22]], ['sku', 'name'], [$red, $blue]);
        $first = $this->groupRequest(['1', 'B', 'C', 'B', 'UNKNOWN']);
        $second = $this->groupRequest(['C', 'B']);
        $groups = (new RelatedProductGroups($service))->resolve($this->context, $this->field, [$first, $second]);
        $rows = $groups->findResponseFor($first);
        self::assertSame([['1', 'B'], ['C'], ['UNKNOWN']], array_column($rows, 'source_skus'));
        self::assertSame([['C'], ['B']], array_column($groups->findResponseFor($second), 'source_skus'));
        $requests = [];
        foreach ($rows as $row) {
            $requests[] = new ResolveRequest(
                $this->field,
                $this->context,
                $this->createStub(ResolveInfo::class),
                $row,
                []
            );
        }
        $items = (new GroupItems($service))->resolve($this->context, $this->field, $requests);
        self::assertSame(['Red', 'Blue'], array_column($items->findResponseFor($requests[0]), 'sku'));
        self::assertSame(['Blue', 'Red'], array_column($items->findResponseFor($requests[1]), 'sku'));
        self::assertSame([], $items->findResponseFor($requests[2]));
    }

    public function testGroupedAliasesCannotExceedSourceLimit(): void
    {
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('bySkus');
        $resolver = $this->resolver(
            $sources,
            $this->createStub(Catalog::class),
            $this->createStub(ProductFieldsSelector::class),
            [],
            [],
            []
        );
        $this->expectException(GraphQlInputException::class);
        (new RelatedProductGroups($resolver))->resolve($this->context, $this->field, [
            $this->groupRequest(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H']),
            $this->groupRequest(['I'])
        ]);
    }

    private function groupRequest(array $skus): ResolveRequest
    {
        return new ResolveRequest(
            $this->field,
            $this->context,
            $this->createStub(ResolveInfo::class),
            null,
            ['skus' => $skus]
        );
    }

    private function resolver(
        StorefrontProducts $sources,
        Catalog $catalog,
        ProductFieldsSelector $fields,
        array $expectedIds,
        array $expectedFields,
        array $hydrated,
        array $priceBand = []
    ): RelatedProducts {
        $settings = $this->createStub(Settings::class);
        $settings->method('isEnabled')->willReturn(true);
        $settings->method('policy')->willReturn([
            'rules' => [['source' => '*', 'target' => 'same', 'attribute' => 'finish'] + $priceBand],
            'limit' => 2,
            'excluded_skus' => ['blocked'],
            'pins' => [],
            'order' => 'newest'
        ]);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $search = $this->createStub(SearchCriteriaInterface::class);
        $criteria = $this->createMock(SearchCriteriaBuilder::class);
        $criteria->method('create')->willReturn($search);
        $idsByBatch = [];
        $criteria->expects(self::exactly(count($expectedIds)))->method('addFilter')->willReturnCallback(
            static function (
                string $field,
                array $ids,
                string $condition
            ) use (
                $criteria,
                &$idsByBatch
            ): SearchCriteriaBuilder {
                self::assertSame('entity_id', $field);
                self::assertSame('in', $condition);
                $idsByBatch[] = $ids;
                return $criteria;
            }
        );
        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn($hydrated);
        $products = $this->createMock(ProductDataProvider::class);
        $products->expects(self::exactly(count($expectedIds)))->method('getList')
            ->with($search, $expectedFields, false, false, $this->context)
            ->willReturnCallback(static function () use ($results, $expectedIds, &$idsByBatch): SearchResultsInterface {
                self::assertSame(array_slice($expectedIds, 0, count($idsByBatch)), $idsByBatch);
                return $results;
            });
        return new RelatedProducts(
            $settings,
            $sources,
            new Recommender($settings, $catalog, new RulePlanner()),
            $fields,
            $products,
            $criteria,
            $stores
        );
    }

    private function request(string $sku): ResolveRequest
    {
        return new ResolveRequest(
            $this->field,
            $this->context,
            $this->createStub(ResolveInfo::class),
            null,
            ['sku' => $sku]
        );
    }

    private function source(int $id, array $related = []): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStoreId')->willReturn(self::STORE_ID);
        $product->method('getCategoryIds')->willReturn([40]);
        $product->method('getRelatedProductIds')->willReturn($related);
        $product->method('getUpSellProductIds')->willReturn([]);
        return $product;
    }

    private function product(int $id, string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getSku')->willReturn($sku);
        $product->method('getStatus')->willReturn(Status::STATUS_ENABLED);
        $product->method('getData')->willReturn(['sku' => $sku]);
        return $product;
    }
}
