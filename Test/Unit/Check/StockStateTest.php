<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Check;

use KramKit\AutomaticRelatedProducts\Model\Check\StockState;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerInterfaceFactory;
use Magento\Framework\Indexer\StateInterface;
use Magento\Framework\Mview\View\ChangelogInterface;
use Magento\Framework\Mview\ViewInterface;
use Magento\Framework\Mview\View\StateInterface as ViewState;
use PHPUnit\Framework\TestCase;

class StockStateTest extends TestCase
{
    public function testReportsImmediateAndScheduledIndexersAcrossPendingChangingAndSettledVersions(): void
    {
        $indexers = $this->createMock(IndexerInterfaceFactory::class);
        $indexers->expects(self::exactly(6))->method('create')->willReturnOnConsecutiveCalls(
            $this->indexer('valid', false, 'idle', null, null),
            $this->indexer('valid', true, 'idle', 4, 5),
            $this->indexer('valid', true, 'working', 5, 5),
            $this->indexer('valid', true, 'idle', 5, 5),
            $this->indexer('valid', true, 'idle', 5, 5),
            $this->indexer('valid', true, 'idle', 6, 6)
        );

        $check = new StockState($indexers);
        $pending = $check->snapshot();
        self::assertTrue($pending['cataloginventory_stock']['ready']);
        self::assertFalse($pending['inventory']['ready']);
        $changing = $check->snapshot();
        self::assertFalse($changing['cataloginventory_stock']['ready']);
        self::assertTrue($changing['inventory']['ready']);
        $settled = $check->snapshot();
        self::assertTrue($settled['cataloginventory_stock']['ready']);
        self::assertSame(5, $settled['cataloginventory_stock']['applied_version']);
        self::assertSame(5, $settled['cataloginventory_stock']['latest_version']);
    }

    private function indexer(
        string $status,
        bool $scheduled,
        string $viewStatus,
        ?int $applied,
        ?int $latest
    ): IndexerInterface {
        $state = $this->createStub(ViewState::class);
        $state->method('getStatus')->willReturn($viewStatus);
        $state->method('getVersionId')->willReturn($applied);
        $changelog = $this->createStub(ChangelogInterface::class);
        $changelog->method('getVersion')->willReturn($latest);
        $view = $this->createStub(ViewInterface::class);
        $view->method('getState')->willReturn($state);
        $view->method('getChangelog')->willReturn($changelog);
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())->method('load')->willReturnSelf();
        $indexer->method('getStatus')->willReturn($status === 'valid' ? StateInterface::STATUS_VALID : $status);
        $indexer->method('isScheduled')->willReturn($scheduled);
        $indexer->method('getView')->willReturn($view);
        return $indexer;
    }
}
