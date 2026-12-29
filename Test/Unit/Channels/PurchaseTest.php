<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Channels;

use KramKit\AutomaticRelatedProducts\Block\Purchase;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\Simple;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PurchaseTest extends TestCase
{
    public function testVariantAddUsesTheBrowserReferrerAndLeavesRegularFormUrlsIntact(): void
    {
        $item = $this->createStub(Product::class);
        foreach ([true, false] as $variant) {
            $purchase = $this->getMockBuilder(Purchase::class)
                ->disableOriginalConstructor()->onlyMethods(['getAddToCartUrl'])->getMock();
            $purchase->setData('variant_fragment', $variant);
            $purchase->expects(self::once())->method('getAddToCartUrl')
                ->with($item, $variant ? ['uenc' => null] : [])->willReturn('/checkout/cart/add/');
            self::assertSame('/checkout/cart/add/', $purchase->addUrl($item));
        }
    }

    /**
     * Confirm that only simple products without choices receive a direct purchase form.
     *
     * @param string $type
     * @param int $options
     * @param int $required
     * @param bool $allowed
     * @param bool $salable
     * @param bool $expected
     * @return void
     */
    #[DataProvider('items')]
    public function testPurchaseAction(
        string $type,
        int $options,
        int $required,
        bool $allowed,
        bool $salable,
        bool $expected
    ): void {
        $purchase = $this->getMockBuilder(Purchase::class)
            ->disableOriginalConstructor()->onlyMethods(['getProductUrl'])->getMock();
        $purchase->expects(self::never())->method('getProductUrl');
        $instance = $this->createStub(Simple::class);
        $instance->method('isPossibleBuyFromList')->willReturn($allowed);
        $item = $this->createStub(Product::class);
        $item->method('getTypeId')->willReturn($type);
        $item->method('getData')->willReturnCallback(static fn ($key) => match ($key) {
            'has_options' => $options,
            'required_options' => $required,
            default => null
        });
        $item->method('getTypeInstance')->willReturn($instance);
        $item->method('isSaleable')->willReturn($salable);
        self::assertSame($expected, $purchase->canAdd($item));
    }

    /**
     * Provide product type, options, catalog restrictions and salability.
     *
     * @return array
     */
    public static function items(): array
    {
        return [
            'plain simple' => ['simple', 0, 0, true, true, true],
            'optional engraving' => ['simple', 1, 0, true, true, false],
            'required selection' => ['simple', 0, 1, true, true, false],
            'parent product' => ['configurable', 0, 0, true, true, false],
            'catalog restriction' => ['simple', 0, 0, false, true, false],
            'unavailable' => ['simple', 0, 0, true, false, false]
        ];
    }
}
