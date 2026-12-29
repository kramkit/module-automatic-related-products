<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Audit;

use KramKit\AutomaticRelatedProducts\Model\Audit\Comparison;
use KramKit\AutomaticRelatedProducts\Model\Audit\Report;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ReportTest extends TestCase
{
    public function testCombinesBoundedSourcePagesAndReportsAPartialCategory(): void
    {
        $policy = ['rules' => [['source' => '*', 'target' => 'same', 'attribute' => 'finish']]];
        $firstPage = [];
        for ($id = 1; $id <= 100; $id++) {
            $firstPage[] = $this->row($id);
        }
        $comparison = $this->createMock(Comparison::class);
        $comparison->expects(self::exactly(2))->method('page')->willReturnMap([
            [4, 8, $policy, 0, 100, ['rows' => $firstPage, 'next' => 100]],
            [4, 8, $policy, 100, 1, ['rows' => [$this->row(102, true)], 'next' => 102]]
        ]);

        $report = $this->report($comparison, $policy)->run('default', 8, 6, 0, 101);

        self::assertFalse($report['live_display_enabled']);
        self::assertFalse($report['complete']);
        self::assertSame(102, $report['next_after']);
        self::assertSame(101, $report['summary']['sources']);
        self::assertSame(100, $report['summary']['before_uncovered']);
        self::assertSame(100, $report['summary']['after_uncovered']);
        self::assertSame(1, $report['summary']['sources_changed']);
        self::assertSame(1, $report['summary']['recommendations_gained']);
        self::assertSame(1, $report['summary']['recommendations_lost']);
        self::assertSame([
            'after:rule:1:no_candidates' => 100,
            'after:rule:1:selected' => 1,
            'before:rule:1:no_candidates' => 100,
            'before:rule:1:selected' => 1
        ], (array) $report['summary']['reason_counts']);
        self::assertSame(102, $report['rows'][100]['product_id']);
        self::assertArrayNotHasKey('summary_only', $report);
        self::assertArrayNotHasKey('after_slots_filled', $report['summary']);
    }

    public function testSummarizesBeyondThePaginatedLimitWithSeparatePolicyCapacities(): void
    {
        $policy = ['limit' => 3, 'rules' => []];
        $comparison = $this->createMock(Comparison::class);
        $expectedCursor = 0;
        $comparison->expects(self::exactly(6))->method('page')->willReturnCallback(
            function (
                int $store,
                int $category,
                array $revision,
                int $cursor,
                int $size
            ) use (
                $policy,
                &$expectedCursor
            ): array {
                self::assertSame([4, 8, $policy, $expectedCursor, 100], [$store, $category, $revision, $cursor, $size]);
                $page = [];
                $end = min($cursor + 2 * $size, 1004);
                for ($id = $cursor + 2; $id <= $end; $id += 2) {
                    $page[] = $this->row($id, $id > 1000);
                }
                $expectedCursor = $end;
                return ['rows' => $page, 'next' => $end === 1004 ? null : $end];
            }
        );

        $report = $this->report($comparison, $policy)->runAllSummary('default', 8, 6);

        self::assertTrue($report['complete']);
        self::assertTrue($report['summary_only']);
        self::assertSame(0, $report['after']);
        self::assertNull($report['limit']);
        self::assertNull($report['next_after']);
        self::assertSame([], $report['rows']);
        $summary = $report['summary'];
        self::assertSame(502, $summary['sources']);
        self::assertSame(2, $summary['before_covered']);
        self::assertSame(500, $summary['after_uncovered']);
        self::assertSame(2, $summary['sources_changed']);
        self::assertSame(2, $summary['recommendations_gained']);
        self::assertSame(2, $summary['recommendations_lost']);
        self::assertSame(2, $summary['before_slots_filled']);
        self::assertSame(1004, $summary['before_slots_total']);
        self::assertSame(200.0 / 1004, $summary['before_fill_rate_percent']);
        self::assertSame(2, $summary['after_slots_filled']);
        self::assertSame(1506, $summary['after_slots_total']);
        self::assertSame(200.0 / 1506, $summary['after_fill_rate_percent']);
        self::assertSame([
            'after:rule:1:no_candidates' => 500,
            'after:rule:1:selected' => 2,
            'before:rule:1:no_candidates' => 500,
            'before:rule:1:selected' => 2
        ], (array) $summary['reason_counts']);
    }

    public function testSummarizesAnEmptyCategoryWithAnUndefinedFillRate(): void
    {
        $comparison = $this->createMock(Comparison::class);
        $comparison->expects(self::once())->method('page')->with(4, 8, null, 0, 100)
            ->willReturn(['rows' => [], 'next' => null]);

        $report = $this->report($comparison)->runAllSummary('default', 8, null);

        self::assertTrue($report['complete']);
        self::assertSame(0, $report['summary']['sources']);
        self::assertSame(0, $report['summary']['after_slots_total']);
        self::assertNull($report['summary']['after_fill_rate_percent']);
    }

    public function testRejectsAStalledCursorAndStopsEmulation(): void
    {
        $comparison = $this->createMock(Comparison::class);
        $comparison->expects(self::exactly(2))->method('page')->willReturnMap([
            [4, 8, null, 0, 100, ['rows' => [$this->row(2)], 'next' => 2]],
            [4, 8, null, 2, 100, ['rows' => [$this->row(2)], 'next' => 2]]
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The category audit could not advance past product ID 2.');
        $this->report($comparison)->runAllSummary('default', 8, null);
    }

    private function report(Comparison $comparison, ?array $policy = null): Report
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('4');
        $store->method('getCode')->willReturn('default');
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with('default')->willReturn($store);
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_FRONTEND)->willReturnCallback(
            static fn (string $area, callable $callback): array => $callback()
        );
        $emulation = $this->createMock(Emulation::class);
        $emulation->expects(self::once())->method('startEnvironmentEmulation')->with(4, Area::AREA_FRONTEND, true);
        $emulation->expects(self::once())->method('stopEnvironmentEmulation');
        $settings = $this->createStub(Settings::class);
        $settings->method('isEnabled')->willReturn(false);
        $settings->method('limit')->willReturn(2);
        $policies = $this->createMock(Repository::class);
        if ($policy === null) {
            $policies->expects(self::never())->method('get');
        } else {
            $policies->expects(self::once())->method('get')->with(4, 6)->willReturn(['policy' => $policy]);
        }
        return new Report($state, $stores, $emulation, $settings, $policies, $comparison);
    }

    private function row(int $id, bool $covered = false): array
    {
        return [
            'product_id' => $id,
            'sku' => 'source-' . $id,
            'before' => $covered ? ['old'] : [],
            'after' => $covered ? ['new'] : [],
            'gained' => $covered ? ['new'] : [],
            'lost' => $covered ? ['old'] : [],
            'reasons' => $covered
                ? ['before:rule:1:selected', 'after:rule:1:selected']
                : ['before:rule:1:no_candidates', 'after:rule:1:no_candidates']
        ];
    }
}
