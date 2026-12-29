<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Policy;

use KramKit\AutomaticRelatedProducts\Model\Config\ProductLimit;
use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use KramKit\AutomaticRelatedProducts\Model\Config\SkuLines;
use KramKit\AutomaticRelatedProducts\Model\Policy\Normalizer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NormalizerTest extends TestCase
{
    private const DEFAULT_RULES = [['source' => '*', 'target' => 'same', 'attribute' => '']];

    public function testNormalizesPercentagesFromFormAndJsonWithoutRemovingZero(): void
    {
        $normalizer = new Normalizer(new RuleRows(new Json()), new SkuLines(), new ProductLimit());
        $row = self::DEFAULT_RULES[0];
        $policy = $normalizer->normalize(['rules' => [
            $row + ['min_price_percent' => ' 000.00 ', 'max_price_percent' => 37.5],
            $row + ['min_price_percent' => '75.50', 'max_price_percent' => ''],
            $row + ['min_price_percent' => null, 'max_price_percent' => 10000],
            $row,
        ]]);

        self::assertSame([
            $row + ['min_price_percent' => '0', 'max_price_percent' => '37.5'],
            $row + ['min_price_percent' => '75.5'],
            $row + ['max_price_percent' => '10000'],
            $row,
        ], $policy['rules']);
        self::assertSame($policy, $normalizer->normalize($policy));
    }

    /**
     * Verify that Admin form inputs and a portable list normalize consistently.
     *
     * @return void
     */
    public function testNormalizesACompletePolicyWithoutChangingMerchantOrder(): void
    {
        $normalizer = new Normalizer(new RuleRows(new Json()), new SkuLines(), new ProductLimit());
        $policy = $normalizer->normalize([
            'title' => '  Matching accessories  ',
            'limit' => '8',
            'order' => 'price_asc',
            'pins' => [' Spare-07 ', 'Café-01', '0', 'Café-01'],
            'excluded_skus' => " Clearance-01 \r\n Stop-02 \nClearance-01",
            'rules' => [
                '_2' => ['source' => ' 12 ', 'target' => ' 41', 'attribute' => ' filter_fit '],
                '_1' => ['source' => '*', 'target' => 'same', 'attribute' => ''],
                '__empty' => '',
            ],
        ]);

        self::assertSame([
            'title' => 'Matching accessories',
            'limit' => 8,
            'order' => 'price_asc',
            'pins' => ['Spare-07', 'Café-01', '0'],
            'excluded_skus' => ['Clearance-01', 'Stop-02'],
            'rules' => [
                ['source' => '12', 'target' => '41', 'attribute' => 'filter_fit'],
                ['source' => '*', 'target' => 'same', 'attribute' => ''],
            ],
        ], $policy);
        self::assertSame($policy, $normalizer->normalize($policy));
    }

    /**
     * Verify validation of malformed, ambiguous, and conflicting drafts.
     *
     * @param array $invalid
     * @param string $message
     * @return void
     */
    #[DataProvider('invalidPolicies')]
    public function testRejectsInvalidPolicies(array $invalid, string $message): void
    {
        $normalizer = new Normalizer(new RuleRows(new Json()), new SkuLines(), new ProductLimit());

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $normalizer->normalize($invalid + ['rules' => self::DEFAULT_RULES]);
    }

    /**
     * Provide invalid policy fields and their rejection messages.
     *
     * @return iterable
     */
    public static function invalidPolicies(): iterable
    {
        yield 'unknown field' => [['starts_at' => '2027-01-01T00:00'], 'unsupported fields'];
        yield 'invalid limit' => [['limit' => '13'], 'Check the title, product limit and sort order'];
        yield 'invalid order' => [['order' => 'position'], 'Check the title, product limit and sort order'];
        yield 'too-long title' => [['title' => str_repeat('é', 161)], 'Check the title, product limit and sort order'];
        yield 'empty rules' => [['rules' => []], 'Enter at least one rule'];
        yield 'associative pin list' => [['pins' => ['first' => 'Spare-07']], 'Use a list of SKU strings'];
        yield 'non-string pin' => [['pins' => [42]], 'Use a list of SKU strings'];
        yield 'too many pins' => [['pins' => array_map('strval', range(1, 21))], 'Pin up to 20 SKUs'];
        yield 'excluded pin' => [['pins' => ['Spare-07'], 'excluded_skus' => ' Spare-07 '], 'also excluded'];
        $row = self::DEFAULT_RULES[0];
        yield 'negative price bound' => [['rules' => [$row + ['min_price_percent' => '-1']]], '0 to 10000'];
        yield 'price bound above maximum' => [['rules' => [$row + ['max_price_percent' => '10000.01']]], '0 to 10000'];
        yield 'price bound precision' => [['rules' => [$row + ['min_price_percent' => '0.001']]], 'up to two decimals'];
        yield 'price bound type' => [['rules' => [$row + ['min_price_percent' => false]]], '0 to 10000'];
        yield 'inverted price band' => [[
            'rules' => [$row + ['min_price_percent' => '100.01', 'max_price_percent' => '100']],
        ], 'must not exceed'];
        yield 'duplicate price band' => [[
            'rules' => [$row + ['min_price_percent' => '15.00'], $row + ['min_price_percent' => 15]],
        ], 'duplicates rule 1'];
    }
}
