<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Signals;

use KramKit\AutomaticRelatedProducts\Model\Signals\BasketReader;
use KramKit\AutomaticRelatedProducts\Model\Signals\Calculator;
use KramKit\AutomaticRelatedProducts\Model\Signals\Config;
use KramKit\AutomaticRelatedProducts\Model\Signals\Rebuild;
use KramKit\AutomaticRelatedProducts\Model\Signals\Snapshot;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

class RebuildTest extends TestCase
{
    /**
     * Verify a busy store never reads orders or changes its snapshot.
     *
     * @return void
     */
    public function testBusyStoreSkipsAllRebuildWork(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn(true);
        $reader = $this->createMock(BasketReader::class);
        $reader->expects(self::never())->method('read');
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::never())->method('replace');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_related_signals_2', 0)->willReturn(false);
        $locks->expects(self::never())->method('unlock');
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');

        $rebuild = new Rebuild($config, $reader, new Calculator(), $snapshot, $locks, $events);

        self::assertSame(Rebuild::BUSY, $rebuild->run(2));
    }

    /**
     * Verify a failed replacement always releases the acquired lock before returning.
     *
     * @return void
     */
    public function testFailureReleasesTheStoreLockWithoutInvalidatingPages(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn(true);
        $config->method('minOrders')->willReturn(3);
        $reader = $this->createStub(BasketReader::class);
        $reader->method('read')->willReturn([]);
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::once())->method('replace')->willThrowException(new \RuntimeException('Write error'));
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_related_signals_2', 0)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_related_signals_2')->willReturn(true);
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');

        $rebuild = new Rebuild($config, $reader, new Calculator(), $snapshot, $locks, $events);

        $this->expectExceptionMessage('Write error');
        $rebuild->run(2);
    }
}
