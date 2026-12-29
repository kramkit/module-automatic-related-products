<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Channels;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Resolver\RelatedProducts;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\CatalogGraphQl\Model\Resolver\Product\ProductFieldsSelector;
use Magento\CatalogGraphQl\Model\Resolver\Products\DataProvider\Product as ProductDataProvider;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\Resolver\BatchRequestItemInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class RelatedProductsTest extends TestCase
{
    public function testBatchesAliasesAndHydratesProductFieldsInSelectionOrder(): void
    {
        $source = $this->product(1, 'MACHINE');
        $firstProduct = $this->product(3, 'FILTER');
        $secondProduct = $this->product(5, 'SPARE');
        $firstAlias = $this->request('MACHINE');
        $secondAlias = $this->request('MACHINE');
        $unknown = $this->request('UNKNOWN');
        $invalid = $this->request("MACHINE\n");

        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('bySkus')->with(4, ['MACHINE', 'UNKNOWN'])
            ->willReturn(['MACHINE' => $source]);

        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::once())->method('select')
            ->with($source, false, null, [], new PageCache(shareWindows: false), false, true, true)
            ->willReturn(new Selection([$firstProduct, $secondProduct], [['private' => 'diagnostic']]));

        $fields = $this->createMock(ProductFieldsSelector::class);
        $fields->expects(self::exactly(2))->method('getProductFieldsFromInfo')->willReturnMap([
            [$firstAlias->getInfo(), 'kramkitRelatedProducts', ['sku', 'name']],
            [$secondAlias->getInfo(), 'kramkitRelatedProducts', ['sku', 'small_image']],
        ]);

        $criteria = new SearchCriteria();
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->expects(self::once())->method('addFilter')->with('entity_id', [3, 5], 'in')->willReturnSelf();
        $builder->expects(self::once())->method('create')->willReturn($criteria);
        $context = $this->createStub(ContextInterface::class);
        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn([5 => $secondProduct, 3 => $firstProduct]);
        $products = $this->createMock(ProductDataProvider::class);
        $products->expects(self::once())->method('getList')
            ->with($criteria, ['sku', 'name', 'small_image'], false, false, $context)->willReturn($results);

        $resolver = new RelatedProducts(
            $this->settings(true),
            $sources,
            $recommender,
            $fields,
            $products,
            $builder,
            $this->storeManager()
        );
        $response = $resolver->resolve($context, $this->field(), [$firstAlias, $secondAlias, $unknown, $invalid]);
        $expected = [
            ['sku' => 'FILTER', 'type_id' => 'simple', 'model' => $firstProduct],
            ['sku' => 'SPARE', 'type_id' => 'simple', 'model' => $secondProduct],
        ];
        self::assertSame($expected, $response->findResponseFor($firstAlias));
        self::assertSame($expected, $response->findResponseFor($secondAlias));
        self::assertSame([], $response->findResponseFor($unknown));
        self::assertSame([], $response->findResponseFor($invalid));
    }

    public function testSeparatesAliasesForTheSameParentAndNeverRetriesAnInvalidChildAsTheParent(): void
    {
        $plain = $this->request('A');
        $first = $this->request('A', 'B:C');
        $again = $this->request('A', 'B:C');
        $other = $this->request('A:B', 'C');
        $invalid = $this->request('A', '');
        $missing = $this->request('A', '404');
        $parent = $this->product(1, 'A');
        $copper = $this->product(2, 'B:C');
        $silver = $this->product(3, 'C');
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('bySkus');
        $sources->expects(self::once())->method('bySelections')->willReturnCallback(
            static function (
                int $store,
                array $pairs,
                ?array $rules,
                array $plain
            ) use (
                $parent,
                $copper,
                $silver
            ): array {
                self::assertSame(['A' => 'A'], $plain);
                self::assertSame(4, $store);
                self::assertSame([
                    ['sku' => 'A', 'selected_sku' => 'B:C'],
                    ['sku' => 'A:B', 'selected_sku' => 'C'],
                    ['sku' => 'A', 'selected_sku' => '404']
                ], array_values($pairs));
                [$one, $two] = array_keys($pairs);
                return ['A' => $parent, $one => $copper, $two => $silver];
            }
        );
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::exactly(3))->method('select')
            ->willReturnCallback(static fn (Product $source): Selection => new Selection([$source]));
        $fields = $this->createStub(ProductFieldsSelector::class);
        $fields->method('getProductFieldsFromInfo')->willReturn(['sku']);
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->expects(self::once())->method('addFilter')->with('entity_id', [1, 2, 3], 'in')->willReturnSelf();
        $builder->method('create')->willReturn(new SearchCriteria());
        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn([$silver, $copper, $parent]);
        $products = $this->createMock(ProductDataProvider::class);
        $products->expects(self::once())->method('getList')->willReturn($results);
        $resolver = new RelatedProducts(
            $this->settings(true),
            $sources,
            $recommender,
            $fields,
            $products,
            $builder,
            $this->storeManager()
        );
        $response = $resolver->resolve(
            $this->createStub(ContextInterface::class),
            $this->field(),
            [$plain, $first, $again, $other, $invalid, $missing]
        );
        self::assertSame('A', $response->findResponseFor($plain)[0]['sku']);
        self::assertSame('B:C', $response->findResponseFor($first)[0]['sku']);
        self::assertSame($response->findResponseFor($first), $response->findResponseFor($again));
        self::assertSame('C', $response->findResponseFor($other)[0]['sku']);
        self::assertSame([], $response->findResponseFor($invalid));
        self::assertSame([], $response->findResponseFor($missing));
    }

    public function testEightVariantsAndOneParentExceedTheSameLimit(): void
    {
        $requests = [$this->request('A')];
        foreach (range(1, 8) as $number) {
            $requests[] = $this->request('A', (string) $number);
        }
        $this->expectException(GraphQlInputException::class);
        $this->resolverWithoutCatalogAccess(true)->resolve(
            $this->createStub(ContextInterface::class),
            $this->field(),
            $requests
        );
    }

    public function testRejectsMoreThanEightDistinctSkusBeforeLoadingSources(): void
    {
        $requests = [];
        foreach (range(1, 9) as $number) {
            $requests[] = $this->request('SKU-' . $number);
        }

        $this->expectException(GraphQlInputException::class);
        $this->resolverWithoutCatalogAccess(true)->resolve(
            $this->createStub(ContextInterface::class),
            $this->field(),
            $requests
        );
    }

    public function testReturnsAnEmptyListWhenDisabledForTheCurrentStore(): void
    {
        $request = $this->request('MACHINE');
        $response = $this->resolverWithoutCatalogAccess(false)->resolve(
            $this->createStub(ContextInterface::class),
            $this->field(),
            [$request]
        );

        self::assertSame([], $response->findResponseFor($request));
    }

    private function resolverWithoutCatalogAccess(bool $enabled): RelatedProducts
    {
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('bySkus');
        return new RelatedProducts(
            $this->settings($enabled),
            $sources,
            $this->createStub(Recommender::class),
            $this->createStub(ProductFieldsSelector::class),
            $this->createStub(ProductDataProvider::class),
            $this->createStub(SearchCriteriaBuilder::class),
            $this->storeManager()
        );
    }

    private function settings(bool $enabled): Settings
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('isEnabled')->with(4)->willReturn($enabled);
        return $settings;
    }

    private function storeManager(): StoreManagerInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturn($store);
        return $manager;
    }

    private function field(): Field
    {
        $field = $this->createStub(Field::class);
        $field->method('getName')->willReturn('kramkitRelatedProducts');
        return $field;
    }

    private function request(string $sku, ?string $selected = null): BatchRequestItemInterface
    {
        $request = $this->createStub(BatchRequestItemInterface::class);
        $request->method('getArgs')->willReturn(['sku' => $sku, 'selected_sku' => $selected]);
        $request->method('getInfo')->willReturn($this->createStub(ResolveInfo::class));
        return $request;
    }

    private function product(int $id, string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStatus')->willReturn(1);
        $product->method('getData')->willReturn(['sku' => $sku, 'type_id' => 'simple']);
        return $product;
    }
}
