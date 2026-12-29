<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Check;

use KramKit\AutomaticRelatedProducts\Model\Check\CasesInput;
use KramKit\AutomaticRelatedProducts\Model\Check\ImportInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ImportInputTest extends TestCase
{
    public function testAcceptsSeveralStoreViewsAndPreservesTheirStockIds(): void
    {
        $input = [
            'stores' => [
                ['store' => 'default', 'stock_id' => 1, 'cases' => [$this->case('Default')]],
                ['store' => 'de_store', 'stock_id' => 7, 'cases' => [$this->case('German')]]
            ]
        ];

        self::assertSame([
            ['store' => 'default', 'stock_id' => 1, 'cases' => [$this->parsedCase('Default')]],
            ['store' => 'de_store', 'stock_id' => 7, 'cases' => [$this->parsedCase('German')]]
        ], (new ImportInput(new CasesInput()))->decode(json_encode($input, JSON_THROW_ON_ERROR)));
    }

    public function testRejectsDuplicateKeyInNestedStoreJson(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('unique field names');

        (new ImportInput(new CasesInput()))->decode(
            '{"stores":[{"store":"default","stock_id":1,"cases":[{"label":"A",'
            . '"source_sku":"SKU","expect_empty":true,"expect_empty":true}]}]}'
        );
    }

    public function testFractionalNumberSyntaxCannotBecomeAnIntegerDuringValidation(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('integer');
        (new ImportInput(new CasesInput()))->decode(
            '{"stores":[{"store":"default","stock_id":1,"cases":[{"label":"A","source_sku":"B","min_count":1.0}]}]}'
        );
    }

    public function testLimitAppliesToOriginalUtf8Bytes(): void
    {
        $cases = [];
        for ($i = 0; $i < 100; ++$i) {
            $cases[] = $this->case(str_repeat('é', 110) . $i);
        }
        $manifest = ['stores' => [['store' => 'fr', 'stock_id' => 2, 'cases' => $cases]]];
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertCount(100, (new ImportInput(new CasesInput()))->decode($json)[0]['cases']);
    }

    public function testRejectsInvalidStoreCodeAndStockId(): void
    {
        foreach ([
            ['store' => 'not-valid-code!', 'stock_id' => 1],
            ['store' => 'default', 'stock_id' => 0],
            ['store' => 'default', 'stock_id' => '1']
        ] as $entry) {
            try {
                (new ImportInput(new CasesInput()))->decode(json_encode([
                    'stores' => [$entry + ['cases' => [$this->case('Invalid')]]]
                ], JSON_THROW_ON_ERROR));
                self::fail('Invalid store input was accepted.');
            } catch (LocalizedException $exception) {
                self::assertStringContainsString('unique store code, positive stock_id', $exception->getMessage());
            }
        }
    }

    private function case(string $label): array
    {
        return ['label' => $label, 'source_sku' => 'SKU', 'expect_empty' => true];
    }

    private function parsedCase(string $label): array
    {
        return [
            'label' => $label,
            'source_sku' => 'SKU',
            'required_skus' => [],
            'forbidden_skus' => [],
            'first_sku' => null,
            'min_count' => null,
            'expect_empty' => true
        ];
    }
}
