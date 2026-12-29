<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Check;

use KramKit\AutomaticRelatedProducts\Model\Check\CasesInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CasesInputTest extends TestCase
{
    public function testPreservesNumericAndUnicodeSkuStringsAndSetsAbsentAssertions(): void
    {
        $cases = (new CasesInput())->decode(json_encode(['cases' => [[
            'label' => 'Winter "limited": Café',
            'source_sku' => '010',
            'selected_sku' => 'É-01',
            'required_skus' => ['10', '00'],
            'forbidden_skus' => ['É-01', '0'],
            'first_sku' => '00',
            'min_count' => 2
        ], [
            'label' => 'Seasonal empty selection',
            'source_sku' => '010',
            'expect_empty' => true
        ]]], JSON_THROW_ON_ERROR));

        self::assertSame([
            'label' => 'Winter "limited": Café',
            'source_sku' => '010',
            'required_skus' => ['10', '00'],
            'forbidden_skus' => ['É-01', '0'],
            'first_sku' => '00',
            'min_count' => 2,
            'expect_empty' => false,
            'selected_sku' => 'É-01'
        ], $cases[0]);
        self::assertSame([
            'label' => 'Seasonal empty selection',
            'source_sku' => '010',
            'required_skus' => [],
            'forbidden_skus' => [],
            'first_sku' => null,
            'min_count' => null,
            'expect_empty' => true
        ], $cases[1]);
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidSuites(string $json, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new CasesInput())->decode($json);
    }

    public static function invalidInputs(): array
    {
        $case = ['label' => 'Accessories', 'source_sku' => '0001'];
        $document = static fn (array $fields): string => json_encode(['cases' => [$fields]], JSON_THROW_ON_ERROR);

        return [
            'input bytes' => [str_repeat(' ', CasesInput::MAX_INPUT_BYTES + 1), 'byte limit'],
            'invalid JSON' => ['{"cases":', 'valid UTF-8 JSON'],
            'empty list' => ['{"cases":[]}', 'cases array of 1 to 100'],
            'case limit' => [
                json_encode(['cases' => array_fill(0, 101, $case)], JSON_THROW_ON_ERROR), 'cases array of 1 to 100'
            ],
            'root members' => ['{"cases":[{}],"extra":true}', 'cases array of 1 to 100'],
            'list as object' => ['{"cases":{"0":{}}}', 'cases array of 1 to 100'],
            'case as list' => ['{"cases":[[]]}', 'documented case fields'],
            'unknown case member' => [$document($case + ['extra' => true]), 'documented case fields'],
            'duplicate root member' => [
                '{"cases":[],"cases":[{"label":"A","source_sku":"SKU","expect_empty":true}]}', 'unique field names'
            ],
            'duplicate disguised case member' => [
                '{"cases":[{"label":"A","source_sku":"SKU","expect_empty":false,"expect_empt\u0079":true}]}',
                'unique field names'
            ],
            'duplicate labels' => [
                '{"cases":[{"label":"A","source_sku":"1","expect_empty":true},'
                . '{"label":"A","source_sku":"2","expect_empty":true}]}', 'unique label'
            ],
            'invalid label' => [$document(['label' => "A\nB"] + $case + ['expect_empty' => true]), 'Enter a label'],
            'missing source' => [$document(['label' => 'A', 'expect_empty' => true]), 'for source_sku'],
            'numeric source' => [$document(['source_sku' => 1] + $case + ['expect_empty' => true]), 'for source_sku'],
            'null variant' => [$document($case + ['selected_sku' => null, 'expect_empty' => true]), 'for selected_sku'],
            'numeric variant' => [$document($case + ['selected_sku' => 0, 'expect_empty' => true]), 'for selected_sku'],
            'empty variant' => [$document($case + ['selected_sku' => '', 'expect_empty' => true]), 'for selected_sku'],
            'blank variant' => [
                $document($case + ['selected_sku' => '  ', 'expect_empty' => true]), 'for selected_sku'
            ],
            'control in variant' => [
                $document($case + ['selected_sku' => "A\u{0000}B", 'expect_empty' => true]), 'for selected_sku'
            ],
            'overlong variant' => [
                $document($case + ['selected_sku' => str_repeat('É', 65), 'expect_empty' => true]), 'for selected_sku'
            ],
            'variant without assertions' => [$document($case + ['selected_sku' => '001']), 'one expectation'],
            'long SKU' => [$document($case + ['first_sku' => str_repeat('X', 65)]), 'for first_sku'],
            'nonstring SKU in a list' => [$document($case + ['required_skus' => [1]]), 'for required_skus'],
            'list limit' => [
                $document($case + ['forbidden_skus' => array_fill(0, 101, 'X')]), 'array of up to 100 SKUs'
            ],
            'list duplicates' => [$document($case + ['required_skus' => ['X', 'X']]), 'distinct SKUs'],
            'null list' => [$document($case + ['required_skus' => null]), 'array of up to 100 SKUs'],
            'list given as object' => [$document($case + ['required_skus' => (object) ['0' => 'X']]), 'array of up to'],
            'null first' => [$document($case + ['first_sku' => null]), 'for first_sku'],
            'noninteger minimum' => [$document($case + ['min_count' => '1']), 'integer from 1 to 12'],
            'negative minimum' => [$document($case + ['min_count' => -1]), 'integer from 1 to 12'],
            'impossible minimum' => [$document($case + ['min_count' => 13]), 'integer from 1 to 12'],
            'invalid empty' => [$document($case + ['expect_empty' => null]), 'Enter a boolean'],
            'no assertions' => [$document($case + ['required_skus' => [], 'expect_empty' => false]), 'one expectation'],
            'first forbidden' => [$document($case + ['first_sku' => 'X', 'forbidden_skus' => ['X']]), 'conflicting'],
            'required forbidden' => [
                $document($case + ['required_skus' => ['X'], 'forbidden_skus' => ['X']]), 'conflicting'
            ],
            'empty with minimum' => [$document($case + ['expect_empty' => true, 'min_count' => 1]), 'conflicting']
        ];
    }
}
