<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Explanation;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use KramKit\AutomaticRelatedProducts\Model\PreviewReport;
use KramKit\AutomaticRelatedProducts\Model\PreviewVariants;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PreviewReportTest extends TestCase
{
    public static function decisions(): array
    {
        return [
            'live' => [0, true, 8],
            'draft' => [4, true, 4],
            'ineligible' => [4, false, 4]
        ];
    }

    #[DataProvider('decisions')]
    public function testUsesSamePolicyForVariantResolutionAndExplanation(
        int $revision,
        bool $eligible,
        int $expectedRevision
    ): void {
        $parent = $this->createStub(Product::class);
        $parent->method('getSku')->willReturn('PARENT-0042');
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getWebsiteIds')->willReturn([2]);
        $variant = $this->createStub(Product::class);
        $match = $this->createStub(Product::class);
        $match->method('getSku')->willReturn('RÉF-004');
        $policy = [
            'limit' => 3,
            'rules' => [['source' => '*', 'target' => 'same', 'attribute' => 'size', 'max_price_percent' => '50']]
        ];
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('get')->with('PARENT-0042', false, 5)->willReturn($parent);
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $store->method('getCode')->willReturn('en_gb');
        $store->method('getBaseCurrencyCode')->willReturn('GBP');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(5)->willReturn($store);
        $revisions = $this->createMock(Repository::class);
        $revisions->expects($revision ? self::once() : self::never())->method('get')
            ->with(5, 4)->willReturn(['policy' => $policy]);
        $revisions->expects($revision ? self::never() : self::once())->method('state')
            ->with(5)->willReturn(['active_id' => 8]);
        $settings = $this->createMock(Settings::class);
        $settings->expects($revision ? self::never() : self::once())->method('policy')->with(5)->willReturn($policy);
        $settings->method('isEnabled')->willReturn(false);
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::once())->method('bySelections')
            ->with(5, [['sku' => 'PARENT-0042', 'selected_sku' => '0002']], $policy['rules'])
            ->willReturn($eligible ? [$variant] : []);
        $variants = $this->createMock(PreviewVariants::class);
        $variants->expects(self::once())->method('inspect')
            ->with($parent, 2, $policy['rules'], '0002', 0)->willReturn(['rows' => []]);
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects($eligible ? self::once() : self::never())->method('select')
            ->with($variant, true, $policy)->willReturn(new Selection([$match], $policy['rules']));
        $explanation = $this->createMock(Explanation::class);
        $explanation->expects(self::never())->method('inspect');

        $preview = new PreviewReport(
            $products,
            $recommender,
            $explanation,
            $settings,
            $stores,
            $revisions,
            $sources,
            $variants
        );
        $report = $preview->build(5, 'PARENT-0042', '0002', $revision, '0002', 0);

        self::assertSame($expectedRevision, $report['revision']);
        self::assertSame('0002', $report['selected_sku']);
        self::assertSame('GBP', $report['variants']['currency']);
        self::assertFalse($report['enabled']);
        self::assertSame($eligible, $report['source_eligible']);
        self::assertSame($eligible ? ['RÉF-004'] : [], $report['selected']);
        self::assertSame($eligible ? $policy['rules'] : [], $report['steps']);
        self::assertSame($eligible ? 'selected_variant' : null, $report['candidate']['reason'] ?? null);
    }

    public function testRejectsParentOutsideSelectedWebsite(): void
    {
        $parent = $this->createStub(Product::class);
        $parent->method('getWebsiteIds')->willReturn([3]);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('get')->willReturn($parent);
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::never())->method('bySelections');
        $variants = $this->createMock(PreviewVariants::class);
        $variants->expects(self::never())->method('inspect');
        $report = new PreviewReport(
            $products,
            $this->createStub(Recommender::class),
            $this->createStub(Explanation::class),
            $this->createStub(Settings::class),
            $stores,
            $this->createStub(Repository::class),
            $sources,
            $variants
        );

        $this->expectException(LocalizedException::class);
        $report->build(5, 'OTHER-WEBSITE', null, 0, 'CHILD', 0);
    }
}
