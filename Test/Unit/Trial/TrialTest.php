<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Trial;

use KramKit\AutomaticRelatedProducts\Model\Experiment\Aggregates;
use KramKit\AutomaticRelatedProducts\Model\Experiment\Report as Evaluator;
use KramKit\AutomaticRelatedProducts\Model\Trial\Assignment;
use KramKit\AutomaticRelatedProducts\Model\Trial\Report;
use KramKit\AutomaticRelatedProducts\Model\Trial\Repository;
use KramKit\AutomaticRelatedProducts\Model\Trial\Settlement;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\TestCase;

class TrialTest extends TestCase
{
    public function testVisitorAllocationIsStableAndScopedToTrial(): void
    {
        $assignment = new Assignment();
        $visitor = str_repeat('a', 64);
        $token = $assignment->token($visitor, 'first');
        self::assertTrue($assignment->isOpaqueKey($token));
        self::assertFalse($assignment->isOpaqueKey('shopper@example.com'));
        self::assertNotSame($visitor, $token);
        self::assertSame($token, $assignment->token($visitor, 'first'));
        self::assertNotSame($token, $assignment->token($visitor, 'second'));

        self::assertSame('treatment', $assignment->arm('7fffffff' . str_repeat('0', 56), 5000));
        self::assertSame('control', $assignment->arm('80000000' . str_repeat('0', 56), 5000));
        self::assertSame('control', $assignment->arm(str_repeat('f', 64), 9999));
    }

    public function testSettlementDeductsRefundsAndEveryCostInExactDecimalUnits(): void
    {
        $service = new Settlement(new Assignment(), $this->createStub(OrderRepositoryInterface::class));
        $json = json_encode($this->settlement(), JSON_THROW_ON_ERROR);
        $event = $service->decode($json);
        $equivalent = $service->decode(str_replace('"35.0"', '"35.0000"', $json));

        self::assertSame('-59.0001', $event['net_contribution']);
        self::assertSame('100.0000', $event['refunds_ex_tax']);
        self::assertSame('35.0000', $event['item_cost']);
        self::assertNull($event['return_occurred']);
        self::assertSame(hash('sha256', '1000000|1000000|350000|80000|30000|130001'), $event['payload_hash']);
        self::assertSame($event, $equivalent);
    }

    public function testSettlementTracksExplicitReturnStatusInTheVersionedPayload(): void
    {
        $service = new Settlement(new Assignment(), $this->createStub(OrderRepositoryInterface::class));
        $returned = $service->decode(json_encode(
            $this->settlement() + ['return_occurred' => true],
            JSON_THROW_ON_ERROR
        ));
        $noReturn = $service->decode(json_encode(
            $this->settlement() + ['return_occurred' => false],
            JSON_THROW_ON_ERROR
        ));

        self::assertSame(1, $returned['return_occurred']);
        self::assertSame(0, $noReturn['return_occurred']);
        self::assertSame($returned['net_contribution'], $noReturn['net_contribution']);
        self::assertNotSame($returned['payload_hash'], $noReturn['payload_hash']);
    }

    public function testSettlementRejectsUnsupportedMonetaryPrecision(): void
    {
        $service = new Settlement(new Assignment(), $this->createStub(OrderRepositoryInterface::class));
        $document = ['returns_cost' => '0.00005'] + $this->settlement();
        $this->expectException(LocalizedException::class);

        $service->decode(json_encode($document, JSON_THROW_ON_ERROR));
    }

    public function testReportIncludesUnexposedAndNonconvertingVisitors(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('requireTrial')->with(13)->willReturn([
            'store_id' => 1,
            'currency' => 'EUR',
            'control_revision' => 9,
            'treatment_revision' => 10,
            'starts_at' => '2026-01-01 00:00:00',
            'ends_at' => '2026-03-01 00:00:00',
            'treatment_bps' => 5000,
            'attribution_days' => 7,
            'stopped_at' => null,
            'finalized_at' => null
        ]);
        $repository->expects(self::once())->method('moments')->with(13)->willReturn([
            'control' => [
                'visitors' => '30',
                'exposed' => '15',
                'converted' => '1',
                'orders' => '2',
                'net_contribution_sum' => '-30.0000',
                'net_contribution_squared_sum' => '900.00000000'
            ],
            'treatment' => ['visitors' => '30', 'exposed' => '21']
        ]);

        $report = (new Report($repository, new Evaluator(new Aggregates())))->run(13);

        self::assertTrue($report['provisional']);
        self::assertSame(15, $report['arms']['control']['exposed']);
        self::assertSame(2, $report['arms']['control']['settled_orders']);
        self::assertSame(1, $report['arms']['control']['converted']);
        self::assertSame(30, $report['arms']['treatment']['visitors']);
        self::assertSame(0, $report['arms']['treatment']['settled_orders']);
        self::assertSame(-1.0, $report['evaluation']['net_contribution_per_visitor']['control']);
        self::assertSame(0.0, $report['evaluation']['net_contribution_per_visitor']['treatment']);
    }

    private function settlement(): array
    {
        return [
            'attribution_token' => str_repeat('a', 64),
            'order_id' => 1,
            'event_version' => 1,
            'revenue_ex_tax' => '100',
            'refunds_ex_tax' => '100',
            'item_cost' => '35.0',
            'fulfillment_cost' => '8',
            'payment_cost' => '3',
            'returns_cost' => '13.0001'
        ];
    }
}
