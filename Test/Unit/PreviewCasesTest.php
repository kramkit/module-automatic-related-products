<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Model\Check\CasesInput;
use KramKit\AutomaticRelatedProducts\Model\PreviewCases;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class PreviewCasesTest extends TestCase
{
    public function testExportMatchesCliContractAndKeepsNumericAndUnicodeSkus(): void
    {
        $json = (new PreviewCases())->export([
            'source_eligible' => true,
            'source' => '0005',
            'selected_sku' => 'Größe',
            'selected' => ['0002', 'Café'],
            'candidate' => ['sku' => 'Größe', 'reason' => 'selected_variant']
        ]);
        [$case] = (new CasesInput())->decode($json);
        self::assertSame('0005', $case['source_sku']);
        self::assertSame('Größe', $case['selected_sku']);
        self::assertSame('0002', $case['first_sku']);
        self::assertSame(['0002', 'Café'], $case['required_skus']);
        self::assertSame(['Größe'], $case['forbidden_skus']);
        self::assertSame(2, $case['min_count']);
    }

    public function testEligibleEmptyResultCanBeExported(): void
    {
        $json = (new PreviewCases())->export([
            'source_eligible' => true,
            'source' => 'PARENT',
            'selected_sku' => 'CHILD',
            'selected' => []
        ]);
        [$case] = (new CasesInput())->decode($json);
        self::assertTrue($case['expect_empty']);
    }

    public function testIneligibleVariantCannotBeExported(): void
    {
        $this->expectException(LocalizedException::class);
        (new PreviewCases())->export(['source_eligible' => false, 'selected_sku' => 'INELIGIBLE']);
    }
}
