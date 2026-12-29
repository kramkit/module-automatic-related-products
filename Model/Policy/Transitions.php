<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Policy;

use Magento\Framework\Exception\LocalizedException;

class Transitions
{
    public const EMPTY_STATE = [
        'generation' => 0,
        'active_id' => 0,
        'previous_id' => null,
        'scheduled_id' => null,
        'starts_at' => null,
        'ends_at' => null
    ];

    /**
     * Apply one publish operation to a locked snapshot. Times use sortable UTC values.
     *
     * @param array $state
     * @param string $action
     * @param int $revision
     * @param string $now
     * @param string|null $starts
     * @param string|null $ends
     * @return array
     */
    public function change(
        array $state,
        string $action,
        int $revision,
        string $now,
        ?string $starts = null,
        ?string $ends = null
    ): array {
        if (in_array($action, ['publish', 'schedule'], true) && $revision < 1) {
            throw new LocalizedException(__('Select a saved revision.'));
        }
        if ($action === 'schedule') {
            if (!$starts || $starts <= $now || ($ends && $ends <= $starts)) {
                throw new LocalizedException(__('Choose a future start and a later end time.'));
            }
            if ($state['scheduled_id'] || $state['ends_at']) {
                throw new LocalizedException(__('Cancel the existing schedule or let it finish first.'));
            }
            return array_replace($state, ['scheduled_id' => $revision, 'starts_at' => $starts, 'ends_at' => $ends]);
        }

        $clear = ['scheduled_id' => null, 'starts_at' => null, 'ends_at' => null];
        if ($action === 'cancel') {
            if (!$state['scheduled_id'] && !$state['ends_at']) {
                throw new LocalizedException(__('There is no active schedule.'));
            }
            return array_replace($state, $clear);
        }
        if ($action === 'tick') {
            if ($state['scheduled_id'] && $state['starts_at'] <= $now) {
                if ($state['ends_at'] && $state['ends_at'] <= $now) {
                    return array_replace($state, $clear);
                }
                $revision = (int) $state['scheduled_id'];
                $clear['ends_at'] = $state['ends_at'];
            } elseif (!$state['scheduled_id'] && $state['ends_at'] && $state['ends_at'] <= $now) {
                $action = 'rollback';
            } else {
                return $state;
            }
        } elseif (!in_array($action, ['publish', 'inherit', 'rollback'], true)) {
            throw new LocalizedException(__('Unknown publication operation.'));
        }

        if ($action === 'rollback') {
            if ($state['previous_id'] === null) {
                throw new LocalizedException(__('No previous selection is available.'));
            }
            $revision = (int) $state['previous_id'];
        }
        $revision = $action === 'inherit' ? 0 : $revision;
        if ($state['active_id'] === $revision) {
            throw new LocalizedException(__('That policy is already active.'));
        }
        return array_replace($state, $clear, ['active_id' => $revision, 'previous_id' => $state['active_id']]);
    }
}
