<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Experiment;

use InvalidArgumentException;
use KramKit\AutomaticRelatedProducts\Model\Experiment\Aggregates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AggregatesTest extends TestCase
{
    private const JSON = <<<'JSON'
        {
            "currency":"EUR",
            "period":{"start":"2024-02-29","end":"2024-03-31"},
            "planned_treatment_basis_points":5000,
            "control":{"visitors":90,"converted":1,"net_contribution_sum":-0.1,"net_contribution_squared_sum":0.01},
            "treatment":{"visitors":90,"converted":2,"net_contribution_sum":0,"net_contribution_squared_sum":50}
        }
        JSON;

    public function testReadsEscapedFieldsAndAcceptsSignedContributionAndFloatingPointRoundoff(): void
    {
        $aggregate = (new Aggregates())->decode(str_replace('"currency"', '"curr\u0065ncy"', self::JSON));

        self::assertSame('EUR', $aggregate['currency']);
        self::assertSame(-0.1, $aggregate['control']['net_contribution_sum']);
        self::assertSame(0.0, $aggregate['treatment']['net_contribution_sum']);
        self::assertEqualsWithDelta(50 / 89, $aggregate['treatment']['net_contribution_variance'], 1e-12);
    }

    #[DataProvider('invalidDocuments')]
    public function testRejectsInvalidInput(string $search, string $replacement, string $error): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);

        (new Aggregates())->decode(str_replace($search, $replacement, self::JSON));
    }

    public static function invalidDocuments(): array
    {
        return [
            'json list' => [self::JSON, '[]', 'Invalid fields in experiment'],
            'malformed JSON' => [self::JSON, '{', 'Provide a valid experiment JSON object'],
            'unsupported currency format' => ['"EUR"', '"eur"', 'three-letter uppercase currency'],
            'extra root field' => ['"currency":"EUR"', '"currency":"EUR","visitors":[]', 'Invalid fields'],
            'extra nested field' => ['"converted":1', '"converted":1,"emails":[]', 'Invalid fields in control'],
            'escaped duplicate field' => ['"currency":"EUR"', '"curr\u0065ncy":"EUR","currency":"EUR"', 'exactly once'],
            'overwritten extra fields' => ['"control":', '"control":{"row":"private"},"control":', 'exactly once'],
            'missing arm' => ['"control":', '"unknown":', 'Invalid fields in experiment'],
            'invalid date' => ['2024-02-29', '2023-02-29', 'valid YYYY-MM-DD'],
            'empty period' => ['2024-03-31', '2024-02-29', 'valid YYYY-MM-DD'],
            'invalid split' => [':5000', ':10000', 'planned_treatment_basis_points'],
            'fractional count' => ['"visitors":90', '"visitors":90.0', 'Use an integer'],
            'string count' => ['"visitors":90', '"visitors":"90"', 'Use an integer'],
            'too many conversions' => ['"converted":1', '"converted":91', 'control.converted'],
            'count exceeds range' => ['"visitors":90', '"visitors":1000000001', 'visitors'],
            'nonfinite moment' => ['-0.1', '1e999', 'Use a finite number'],
            'underflowed moment' => [':50}', ':1e-999}', 'supported range'],
            'boolean moment' => ['-0.1', 'false', 'Use a finite number'],
            'negative squared sum' => [':0.01', ':-0.01', 'Inconsistent contribution moments'],
            'below Cauchy bound' => [
                '"converted":1,"net_contribution_sum":-0.1,"net_contribution_squared_sum":0.01',
                '"converted":2,"net_contribution_sum":-0.1,"net_contribution_squared_sum":0.001',
                'Inconsistent contribution moments'
            ],
            'one conversion above bound' => [':0.01', ':0.02', 'Inconsistent contribution moments'],
            'one conversion below bound' => [':0.01', ':0', 'Inconsistent contribution moments'],
            'nonzero moments with no conversions' => ['"converted":1', '"converted":0', 'Inconsistent contribution'],
            'too many bytes' => [self::JSON, str_pad(self::JSON, Aggregates::MAX_INPUT_BYTES + 1), '8192 byte limit']
        ];
    }
}
