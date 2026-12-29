<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Signals;

use KramKit\AutomaticRelatedProducts\Model\Signals\Config;
use KramKit\AutomaticRelatedProducts\Model\Signals\Ranking;
use KramKit\AutomaticRelatedProducts\Model\Signals\Snapshot;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RankingTest extends TestCase
{
    /**
     * Verify that opted-out storefronts never query the ranking table.
     *
     * @return void
     */
    public function testDisabledReturnsNoEvidenceWithoutReadingSnapshot(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())
            ->method('isSetFlag')
            ->with('kramkit_related/general/signals_enabled', ScopeInterface::SCOPE_STORE, 4)
            ->willReturn(false);
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::never())->method('forSource');

        self::assertSame([], (new Ranking(new Config($config), $snapshot, new NullLogger()))->forSource(4, 17));
    }

    /**
     * Verify that ranking retains ordering and sends the enforced store threshold.
     *
     * @return void
     */
    public function testReadsTheSelectedStoreAndEnforcesTheMinimumThreshold(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $config->expects(self::once())
            ->method('getValue')
            ->with('kramkit_related/general/min_orders', ScopeInterface::SCOPE_STORE, 4)
            ->willReturn('1');

        $result = [
            81 => ['orders' => 4, 'confidence' => 0.8, 'lift' => 2.0, 'score' => 0.3],
            20 => ['orders' => 3, 'confidence' => 0.6, 'lift' => 1.5, 'score' => 0.2],
        ];
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::once())
            ->method('forSource')
            ->with(4, 17, 3, self::isInt())
            ->willReturn($result);

        self::assertSame($result, (new Ranking(new Config($config), $snapshot, new NullLogger()))->forSource(4, 17));
    }

    /**
     * Verify that expired snapshots and snapshots under an old threshold are stale.
     *
     * @return void
     */
    public function testStatusDistinguishesFreshEmptyAndStaleSnapshots(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $config->method('getValue')->willReturn('4');
        $now = time();
        $snapshot = $this->createStub(Snapshot::class);
        $snapshot->method('metadata')->willReturnMap([
            [1, []],
            [2, ['min_orders' => '4', 'built_at' => gmdate('Y-m-d H:i:s', $now), 'has_signals' => '0']],
            [3, ['min_orders' => '4', 'built_at' => gmdate('Y-m-d H:i:s', $now), 'has_signals' => '1']],
            [4, ['min_orders' => '3', 'built_at' => gmdate('Y-m-d H:i:s', $now), 'has_signals' => '1']],
            [5, ['min_orders' => '4', 'built_at' => gmdate('Y-m-d H:i:s', $now - 172801), 'has_signals' => '1']],
        ]);
        $ranking = new Ranking(new Config($config), $snapshot, new NullLogger());

        self::assertSame('missing', $ranking->status(1)['state']);
        self::assertSame('empty', $ranking->status(2)['state']);
        self::assertSame('ready', $ranking->status(3)['state']);
        self::assertSame('stale', $ranking->status(4)['state']);
        self::assertSame('stale', $ranking->status(5)['state']);
    }
}
