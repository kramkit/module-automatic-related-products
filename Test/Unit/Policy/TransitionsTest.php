<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Policy;

use KramKit\AutomaticRelatedProducts\Model\Policy\Transitions;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TransitionsTest extends TestCase
{
    private const NOW = '2027-01-01 09:00:00';
    private const START = '2027-01-01 10:00:00';
    private const END = '2027-01-01 11:00:00';
    private const LIVE = ['generation' => 4, 'active_id' => 7, 'previous_id' => 5] + Transitions::EMPTY_STATE;

    /**
     * Verify publish, rollback and inheritance preserve the prior active selection.
     *
     * @return void
     */
    public function testPublishesAndRollsBackToThePreviousSelection(): void
    {
        $transitions = new Transitions();
        $published = $transitions->change(self::LIVE, 'publish', 9, self::NOW);
        $rolledBack = $transitions->change($published, 'rollback', 0, self::NOW);
        $inherited = $transitions->change($rolledBack, 'inherit', 0, self::NOW);

        self::assertSame(array_replace(self::LIVE, ['active_id' => 9, 'previous_id' => 7]), $published);
        self::assertSame(array_replace(self::LIVE, ['active_id' => 7, 'previous_id' => 9]), $rolledBack);
        self::assertSame(array_replace(self::LIVE, ['active_id' => 0, 'previous_id' => 7]), $inherited);
    }

    /**
     * Verify start and end boundaries, and preserve a permanent schedule activation.
     *
     * @return void
     */
    public function testAppliesScheduleAtTheStartAndRollsBackAtTheEnd(): void
    {
        $transitions = new Transitions();
        $scheduled = $transitions->change(self::LIVE, 'schedule', 9, self::NOW, self::START, self::END);

        self::assertSame(9, $scheduled['scheduled_id']);
        self::assertSame(7, $scheduled['active_id']);
        self::assertSame($scheduled, $transitions->change($scheduled, 'tick', 0, '2027-01-01 09:59:59'));

        $active = $transitions->change($scheduled, 'tick', 0, self::START);
        self::assertSame(array_replace(self::LIVE, [
            'active_id' => 9,
            'previous_id' => 7,
            'scheduled_id' => null,
            'starts_at' => null,
            'ends_at' => self::END,
        ]), $active);
        self::assertSame($active, $transitions->change($active, 'tick', 0, '2027-01-01 10:59:59'));
        self::assertSame(
            array_replace(self::LIVE, ['active_id' => 7, 'previous_id' => 9]),
            $transitions->change($active, 'tick', 0, self::END)
        );

        $permanent = $transitions->change(self::LIVE, 'schedule', 9, self::NOW, self::START);
        self::assertSame(
            array_replace(self::LIVE, ['active_id' => 9, 'previous_id' => 7]),
            $transitions->change($permanent, 'tick', 0, self::END)
        );
    }

    /**
     * Verify delayed cron skips a completely missed window and still handles a late start in the window.
     *
     * @return void
     */
    public function testLateCronRespectsTheOriginalEndTime(): void
    {
        $transitions = new Transitions();
        $scheduled = $transitions->change(self::LIVE, 'schedule', 9, self::NOW, self::START, self::END);

        self::assertSame(self::LIVE, $transitions->change($scheduled, 'tick', 0, self::END));
        self::assertSame(self::LIVE, $transitions->change($scheduled, 'tick', 0, '2027-01-01 12:00:00'));

        $active = $transitions->change($scheduled, 'tick', 0, '2027-01-01 10:30:00');
        self::assertSame(9, $active['active_id']);
        self::assertSame(self::END, $active['ends_at']);
        self::assertSame(
            array_replace(self::LIVE, ['active_id' => 7, 'previous_id' => 9]),
            $transitions->change($active, 'tick', 0, '2027-01-01 12:00:00')
        );
    }

    /**
     * Verify cancellation preserves the active selection and prevents the scheduled change.
     *
     * @return void
     */
    public function testCancelsAQueuedStartOrAnActiveEnd(): void
    {
        $transitions = new Transitions();
        $scheduled = $transitions->change(self::LIVE, 'schedule', 9, self::NOW, self::START, self::END);

        self::assertSame(self::LIVE, $transitions->change($scheduled, 'cancel', 0, self::NOW));

        $active = $transitions->change($scheduled, 'tick', 0, self::START);
        $cancelled = $transitions->change($active, 'cancel', 0, self::START);
        self::assertSame(array_replace(self::LIVE, ['active_id' => 9, 'previous_id' => 7]), $cancelled);
        self::assertSame($cancelled, $transitions->change($cancelled, 'tick', 0, self::END));
    }

    /**
     * Verify invalid requests and conflicting schedules are rejected.
     *
     * @param array $state
     * @param string $action
     * @param int $revision
     * @param string|null $starts
     * @param string|null $ends
     * @param string $message
     * @return void
     */
    #[DataProvider('invalidTransitions')]
    public function testRejectsInvalidTransitions(
        array $state,
        string $action,
        int $revision,
        ?string $starts,
        ?string $ends,
        string $message
    ): void {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new Transitions())->change($state, $action, $revision, self::NOW, $starts, $ends);
    }

    /**
     * Provide invalid state and operation combinations.
     *
     * @return iterable
     */
    public static function invalidTransitions(): iterable
    {
        yield 'invalid revision' => [self::LIVE, 'publish', 0, null, null, 'Select a saved revision'];
        yield 'already live' => [self::LIVE, 'publish', 7, null, null, 'That policy is already active'];
        yield 'unknown operation' => [self::LIVE, 'delete', 7, null, null, 'Unknown publication operation'];
        yield 'start now' => [self::LIVE, 'schedule', 9, self::NOW, null, 'Choose a future start'];
        yield 'end at start' => [self::LIVE, 'schedule', 9, self::START, self::START, 'Choose a future start'];
        yield 'cancel with no schedule' => [self::LIVE, 'cancel', 0, null, null, 'There is no active schedule'];
        yield 'no previous revision' => [
            Transitions::EMPTY_STATE, 'rollback', 0, null, null, 'No previous selection is available',
        ];
        yield 'overlapping schedule' => [
            ['scheduled_id' => 8] + self::LIVE,
            'schedule',
            9,
            self::START,
            self::END,
            'Cancel the existing schedule',
        ];
    }
}
