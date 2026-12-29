<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\Output;
use PHPUnit\Framework\TestCase;

class OutputTest extends TestCase
{
    public function testCsvPreservesDataWhileNeutralizingFormulaLikeSkus(): void
    {
        $formula = "\u{00A0}＝1+1";
        $candidate = "Café,\"blue\"\nlarge";
        $report = [
            'store' => 'default',
            'next_after' => 47,
            'rows' => [[
                'product_id' => 47,
                'sku' => $formula,
                'before' => [],
                'after' => [$candidate, '=1+1'],
                'gained' => [$candidate, '=1+1'],
                'lost' => [],
                'reasons' => ['after:rule:1:selected']
            ]]
        ];
        $encoder = new Output();
        self::assertSame($report, json_decode($encoder->json($report, true), true, 512, JSON_THROW_ON_ERROR));
        $lines = explode("\r\n", $encoder->csv($report));
        self::assertCount(4, $lines);
        $header = str_getcsv($lines[0], ',', '"', '');
        $summary = array_combine($header, str_getcsv($lines[1], ',', '"', ''));
        $product = array_combine($header, str_getcsv($lines[2], ',', '"', ''));

        self::assertSame('summary', $summary['record_type']);
        self::assertSame(['store' => 'default', 'next_after' => 47], json_decode($summary['report'], true));
        self::assertSame('product', $product['record_type']);
        self::assertSame("'" . $formula, $product['sku']);
        self::assertSame([$candidate, '=1+1'], json_decode($product['gained'], true));
    }

    public function testGateViolationsAppearInJsonAndInTheCsvSummary(): void
    {
        $gateResult = [
            'passed' => false,
            'violations' => [['code' => 'lost_above_maximum', 'expected' => 0, 'actual' => 2]]
        ];
        $report = ['summary_only' => true, 'quality_gates' => $gateResult, 'rows' => []];
        $output = new Output();
        $json = json_decode($output->json($report), true, 512, JSON_THROW_ON_ERROR);
        $lines = explode("\r\n", $output->csv($report));
        self::assertCount(3, $lines);
        $header = str_getcsv($lines[0], ',', '"', '');
        $summary = array_combine($header, str_getcsv($lines[1], ',', '"', ''));
        $csv = json_decode($summary['report'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('summary', $summary['record_type']);
        self::assertSame([], $json['rows']);
        self::assertTrue($csv['summary_only']);
        self::assertSame($gateResult, $json['quality_gates']);
        self::assertSame($gateResult, $csv['quality_gates']);
    }
}
