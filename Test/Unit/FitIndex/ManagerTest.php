<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\FitIndex;

use KramKit\AutomaticRelatedProducts\Model\FitIndex\Manager;
use KramKit\AutomaticRelatedProducts\Model\FitIndex\Presence;
use KramKit\AutomaticRelatedProducts\Model\FitIndex\Refresh;
use KramKit\AutomaticRelatedProducts\Model\OptionRange;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mview\View\ChangelogInterface;
use Magento\Framework\Mview\ViewInterface;
use Magento\Framework\Mview\ViewInterfaceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ManagerTest extends TestCase
{
    private const QUEUE = 'shop_' . Presence::VIEW . '_cl';

    /** @var ResourceConnection&MockObject */
    private ResourceConnection $resource;

    /** @var ViewInterfaceFactory&MockObject */
    private ViewInterfaceFactory $views;

    /** @var ViewInterface&MockObject */
    private ViewInterface $view;

    /** @var Refresh&MockObject */
    private Refresh $refresh;

    /** @var LockManagerInterface&MockObject */
    private LockManagerInterface $locks;

    /** @var SourceAttributes */
    private SourceAttributes $attributes;

    /** @var OptionRange */
    private OptionRange $options;

    protected function setUp(): void
    {
        $this->resource = $this->createMock(ResourceConnection::class);
        $this->views = $this->createMock(ViewInterfaceFactory::class);
        $this->view = $this->createMock(ViewInterface::class);
        $this->refresh = $this->createMock(Refresh::class);
        $this->locks = $this->createMock(LockManagerInterface::class);
        $this->attributes = $this->createStub(SourceAttributes::class);
        $this->options = $this->createStub(OptionRange::class);
    }

    public function testBusyIndexSkipsAllWorkAndLeavesTheForeignLockHeld(): void
    {
        $this->locks->expects(self::once())->method('lock')->with(Presence::VIEW, 0)->willReturn(false);
        $this->locks->expects(self::never())->method('unlock');
        $this->views->expects(self::never())->method('create');
        $this->resource->expects(self::never())->method('getConnection');
        $this->view->expects(self::never())->method('load');
        $this->refresh->expects(self::never())->method('build');

        self::assertSame(['state' => 'busy'], $this->manager()->run('build', ['thread_size']));
    }

    public function testUnsupportedAttributeLeavesCurrentCoverageAndSubscriptionsIntact(): void
    {
        $this->openView(true);
        $this->attributes->method('supportedCodes')->willReturn(['thread_size']);
        $this->options->method('attributeId')->willReturnMap([['thread_size', 42]]);
        $this->resource->expects(self::never())->method('getConnection');
        $this->view->expects(self::never())->method('subscribe');
        $this->refresh->expects(self::never())->method('build');

        $this->expectException(LocalizedException::class);
        $this->manager()->run('build', ['thread_size', 'custom_fit']);
    }

    public function testRefreshAcknowledgesOnlyAppliedVersionsAndKeepsLateCommitsPending(): void
    {
        $this->openView(true);
        $db = $this->connection();
        $queue = [11 => 61, 14 => 61, 16 => 88];
        $db->method('fetchPairs')->willReturn($queue);
        $this->refresh->expects(self::once())->method('execute')->with([61, 88])->willReturnCallback(
            static function () use (&$queue): void {
                $queue[13] = 73;
            }
        );
        $db->expects(self::once())->method('delete')->with(self::QUEUE, ['version_id IN (?)' => [11, 14, 16]])
            ->willReturnCallback(
                static function (string $table, array $where) use (&$queue): int {
                    $queue = array_diff_key($queue, array_flip($where['version_id IN (?)']));
                    return count($where['version_id IN (?)']);
                }
            );
        $db->method('fetchOne')->willReturnCallback(static function () use (&$queue): int|false {
            return array_key_first($queue) ?? false;
        });
        $this->refresh->method('attributes')->willReturn([42]);

        self::assertSame(
            ['state' => 'pending', 'attribute_ids' => [42], 'pending' => true, 'processed_changes' => 3],
            $this->manager()->run('refresh')
        );
        self::assertSame([13 => 73], $queue);
    }

    public function testFailedRefreshLeavesChangesQueuedAndReleasesTheLock(): void
    {
        $this->openView(true);
        $db = $this->connection();
        $db->method('fetchPairs')->willReturn([14 => 61]);
        $db->expects(self::never())->method('delete');
        $this->refresh->expects(self::once())->method('execute')->with([61])
            ->willThrowException(new RuntimeException('Could not persist pairs.'));

        $this->expectExceptionMessage('Could not persist pairs.');
        $this->manager()->run('refresh');
    }

    public static function statuses(): array
    {
        return [
            'disabled' => [false, true, [], false, 'disabled'],
            'interrupted rebuild' => [true, true, [], false, 'rebuild_required'],
            'non-idle view' => [true, false, [42], false, 'unavailable'],
            'queued changes' => [true, true, [42], true, 'pending'],
            'empty queue with coverage' => [true, true, [42], false, 'ready'],
        ];
    }

    #[DataProvider('statuses')]
    public function testStatusReportsWhenTheIndexCanBeUsed(
        bool $enabled,
        bool $idle,
        array $attributes,
        bool $pending,
        string $state
    ): void {
        $this->openView($enabled, $idle);
        $this->refresh->expects(self::never())->method('execute');
        if ($enabled) {
            $db = $this->connection();
            $db->method('fetchOne')->willReturn($pending ? 11 : false);
            $db->expects(self::never())->method('delete');
            $this->refresh->method('attributes')->willReturn($attributes);
        } else {
            $this->resource->expects(self::never())->method('getConnection');
            $this->refresh->expects(self::never())->method('attributes');
        }
        $expected = ['state' => $state, 'processed_changes' => 0];
        if ($enabled) {
            $expected = ['state' => $state, 'attribute_ids' => $attributes, 'pending' => $pending]
                + $expected;
        }

        self::assertSame($expected, $this->manager()->run('status'));
    }

    private function openView(bool $enabled, bool $idle = true): void
    {
        $this->locks->expects(self::once())->method('lock')->with(Presence::VIEW, 0)->willReturn(true);
        $this->locks->expects(self::once())->method('unlock')->with(Presence::VIEW)->willReturn(true);
        $this->views->expects(self::once())->method('create')->willReturn($this->view);
        $this->view->expects(self::once())->method('load')->with(Presence::VIEW)->willReturnSelf();
        $this->view->method('isEnabled')->willReturn($enabled);
        $this->view->method('isIdle')->willReturn($idle);
        $changelog = $this->createStub(ChangelogInterface::class);
        $changelog->method('getName')->willReturn(Presence::VIEW . '_cl');
        $this->view->method('getChangelog')->willReturn($changelog);
    }

    private function connection(): AdapterInterface&MockObject
    {
        $query = $this->createStub(Select::class);
        foreach (['from', 'order', 'limit'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($query);
        $this->resource->expects(self::atLeastOnce())->method('getConnection')->willReturn($db);
        $this->resource->method('getTableName')->willReturnCallback(
            static fn (string $table): string => 'shop_' . $table
        );
        return $db;
    }

    private function manager(): Manager
    {
        return new Manager(
            $this->resource,
            $this->views,
            $this->attributes,
            $this->options,
            $this->refresh,
            $this->locks
        );
    }
}
