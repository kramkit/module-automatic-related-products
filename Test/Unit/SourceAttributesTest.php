<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;

class SourceAttributesTest extends TestCase
{
    public function testResolvesDistinctMerchantDropdownsWithIntegerOptions(): void
    {
        $metadata = [
            'thread_size' => $this->attribute('thread_size', true, 'select', 'int'),
            'visibility' => $this->attribute('visibility', false, 'select', 'int'),
            'finishes' => $this->attribute('finishes', true, 'multiselect', 'varchar'),
            'brand' => $this->attribute('brand', true, 'select', 'varchar'),
            'wrong_code' => $this->attribute('other_code', true, 'select', 'int'),
            'finish' => $this->attribute('finish', true, 'select', 'int'),
        ];
        $repository = $this->createMock(ProductAttributeRepositoryInterface::class);
        $repository->expects(self::exactly(7))->method('get')->willReturnCallback(
            static fn (string $code): ProductAttributeInterface => $metadata[$code]
                ?? throw new NoSuchEntityException()
        );
        $codes = [
            'thread_size', '', 'visibility', 'finishes', 'brand', 'wrong_code', 'deleted', 'finish', 'thread_size'
        ];
        $rules = array_map(static fn (string $code): array => ['attribute' => $code], $codes);

        self::assertSame(['thread_size', 'finish'], (new SourceAttributes($repository))->forRules($rules));
    }

    private function attribute(
        string $code,
        bool $userDefined,
        string $input,
        string $backend
    ): ProductAttributeInterface {
        $attribute = $this->createStub(ProductAttributeInterface::class);
        $attribute->method('getAttributeCode')->willReturn($code);
        $attribute->method('getIsUserDefined')->willReturn($userDefined);
        $attribute->method('getFrontendInput')->willReturn($input);
        $attribute->method('getBackendType')->willReturn($backend);
        return $attribute;
    }
}
