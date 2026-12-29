<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\PreviewVariants;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use KramKit\AutomaticRelatedProducts\Model\VariantLinks;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Option\Collection as OptionCollection;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Option\CollectionFactory as Options;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PreviewVariantsTest extends TestCase
{
    public function testBoundsPageAndBatchesScopeAvailabilityFitAndPriceAgainstReference(): void
    {
        $parent = $this->product('PARENT', 15, 0);
        $pageProducts = [31 => $this->product('NO-STOCK', 31, 2), 32 => $this->product('MISSING', 32, 0)];
        for ($id = 33; $id <= 51; $id++) {
            $pageProducts[$id] = $this->product('SKU-' . $id, $id, 1);
        }
        $selected = $this->product('Größe', 60, 1);
        $page = $this->collection();
        $page->expects(self::once())->method('addAttributeToFilter')->with('entity_id', ['gt' => 30])
            ->willReturnSelf();
        $page->expects(self::once())->method('addAttributeToSort')->with('entity_id', 'ASC')->willReturnSelf();
        $page->expects(self::once())->method('setPageSize')->with(21)->willReturnSelf();
        $page->expects(self::once())->method('getItems')->willReturn($pageProducts);
        $reference = $this->collection();
        $reference->expects(self::once())->method('addAttributeToFilter')->with('sku', ['eq' => 'Größe'])
            ->willReturnSelf();
        $reference->expects(self::once())->method('setPageSize')->with(1)->willReturnSelf();
        $reference->expects(self::once())->method('getFirstItem')->willReturn($selected);
        $products = $this->createMock(CollectionFactory::class);
        $products->expects(self::exactly(2))->method('create')->willReturnOnConsecutiveCalls($page, $reference);

        $ids = [...range(31, 50), 60];
        $links = $this->createMock(VariantLinks::class);
        $links->method('linkField')->willReturn('entity_id');
        $links->expects(self::once())->method('valid')->with([15], $ids)
            ->willReturn([15 => array_fill_keys($ids, true)]);
        $catalog = $this->createMock(Catalog::class);
        $stockSkus = array_map(
            static fn (Product $product): string => $product->getSku(),
            [$parent, ...array_slice($pageProducts, 0, 20), $selected]
        );
        $catalog->expects(self::once())->method('salable')
            ->with(4, $stockSkus)
            ->willReturn(['PARENT' => true, 'Größe' => true]);
        $catalog->expects(self::once())->method('indexedPrices')->with(4, $ids)
            ->willReturn([31 => '19.99', 60 => '30.00']);
        $attributes = $this->createStub(SourceAttributes::class);
        $attributes->method('forRules')->willReturn(['fit']);
        $visibility = $this->createStub(Visibility::class);
        $visibility->method('getVisibleInCatalogIds')->willReturn([2, 4]);
        $optionCollection = $this->createMock(OptionCollection::class);
        $optionCollection->expects(self::once())->method('setIdFilter')->with([2, 1])->willReturnSelf();
        $optionCollection->expects(self::once())->method('setStoreFilter')->with(4)->willReturnSelf();
        $optionCollection->method('toOptionArray')->willReturn([['value' => '2', 'label' => 'Québec']]);
        $options = $this->createMock(Options::class);
        $options->expects(self::once())->method('create')->willReturn($optionCollection);

        $diagnostic = (new PreviewVariants($products, $links, $attributes, $catalog, $visibility, $options))
            ->inspect($parent, 2, [['attribute' => 'fit']], 'Größe', 30);

        self::assertSame(50, $diagnostic['next']);
        self::assertCount(20, $diagnostic['rows']);
        self::assertSame('Größe', $diagnostic['reference']['sku']);
        self::assertSame('eligible_variant', $diagnostic['reference']['availability']);
        self::assertSame('not_salable', $diagnostic['rows'][31]['availability']);
        self::assertSame(['fit' => 'variant_fit_different'], $diagnostic['rows'][31]['fit_issues']);
        self::assertSame(['fit' => 'variant_fit_missing'], $diagnostic['rows'][32]['fit_issues']);
        self::assertSame('variant_price_different', $diagnostic['rows'][31]['price_issue']);
        self::assertSame('variant_price_missing', $diagnostic['rows'][32]['price_issue']);
        self::assertSame([2 => 'Québec'], $diagnostic['option_labels']);
    }

    private function product(string $sku, int $id, int $option): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getSku')->willReturn($sku);
        $product->method('getStatus')->willReturn(1);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getVisibility')->willReturn(4);
        $product->method('getStoreId')->willReturn(4);
        $product->method('getData')->willReturnCallback(static fn (string $key): int => $key === 'fit' ? $option : $id);
        return $product;
    }

    private function collection(): Collection&MockObject
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('joinInner')
            ->with(['siblings' => 'catalog_product_super_link'], 'siblings.product_id = e.entity_id', [])
            ->willReturnSelf();
        $select->expects(self::once())->method('where')->with('siblings.parent_id = ?', 15)->willReturnSelf();
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with(4)->willReturnSelf();
        $collection->expects(self::once())->method('addWebsiteFilter')->with([2])->willReturnSelf();
        $collection->expects(self::once())->method('addAttributeToSelect')
            ->with(['sku', 'type_id', 'status', 'fit'])->willReturnSelf();
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->with('catalog_product_super_link')->willReturn('catalog_product_super_link');
        $collection->expects(self::once())->method('setCurPage')->with(1)->willReturnSelf();
        return $collection;
    }
}
