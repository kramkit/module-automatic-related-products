<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Trial;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Repository
{
    private const TRIAL = 'kramkit_related_trial';
    private const VISITOR = 'kramkit_related_trial_visitor';
    private const ORDER = 'kramkit_related_trial_order';

    /**
     * @param ResourceConnection $resource
     * @param DateTime $clock
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DateTime $clock
    ) {
    }

    /**
     * Persist a trial, its planned window, and its two immutable revisions.
     *
     * @param array $trial
     * @return int
     */
    public function create(array $trial): int
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TRIAL);
        $db->insert($table, $trial);
        return (int) $db->lastInsertId($table);
    }

    /**
     * Read a trial and optionally lock it in the current transaction.
     *
     * @param int $trialId
     * @param bool $lock
     * @return array|null
     */
    public function find(int $trialId, bool $lock = false): ?array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TRIAL))->where('trial_id = ?', $trialId);
        return $db->fetchRow($query->forUpdate($lock)) ?: null;
    }

    /**
     * Read an existing trial for a CLI operation.
     *
     * @param int $trialId
     * @param bool $lock
     * @return array
     */
    public function requireTrial(int $trialId, bool $lock = false): array
    {
        return $this->find($trialId, $lock) ?? throw new LocalizedException(__('The trial does not exist.'));
    }

    /**
     * Check the UTC enrollment window and any explicit stop.
     *
     * @param array $trial
     * @param string|null $now
     * @return bool
     */
    public function isEnrolling(array $trial, ?string $now = null): bool
    {
        $now ??= $this->clock->gmtDate();
        return $trial['stopped_at'] === null && $trial['finalized_at'] === null
            && $trial['starts_at'] <= $now && $now < $trial['ends_at'];
    }

    /**
     * Persist the first assignment under the trial lock.
     *
     * @param int $trialId
     * @param string $token
     * @param string $arm
     * @return bool
     */
    public function enroll(int $trialId, string $token, string $arm): bool
    {
        return $this->transaction(function () use ($trialId, $token, $arm): bool {
            $trial = $this->find($trialId, true);
            $now = $this->clock->gmtDate();
            if (!$trial || !$this->isEnrolling($trial, $now)) {
                return false;
            }

            $this->resource->getConnection()->insertOnDuplicate($this->resource->getTableName(self::VISITOR), [
                'trial_id' => $trialId,
                'visitor_token' => $token,
                'arm' => $arm,
                'assigned_at' => $now
            ], ['visitor_token']);
            return true;
        });
    }

    /**
     * Record the first confirmed exposure for an assigned visitor.
     *
     * @param int $trialId
     * @param string $token
     * @return bool
     */
    public function expose(int $trialId, string $token): bool
    {
        return $this->transaction(function () use ($trialId, $token): bool {
            $trial = $this->find($trialId, true);
            $now = $this->clock->gmtDate();
            if (!$trial || !$this->isEnrolling($trial, $now) || !$this->visitor($trialId, $token)) {
                return false;
            }

            $this->resource->getConnection()->update(
                $this->resource->getTableName(self::VISITOR),
                ['exposed_at' => $now],
                ['trial_id = ?' => $trialId, 'visitor_token = ?' => $token, 'exposed_at IS NULL']
            );
            return true;
        });
    }

    /**
     * Attribute an order once and apply only newer full settlement snapshots.
     *
     * @param int $trialId
     * @param array $event
     * @param string $orderDate
     * @return string
     */
    public function settle(int $trialId, array $event, string $orderDate): string
    {
        return $this->transaction(function () use ($trialId, $event, $orderDate): string {
            $trial = $this->requireTrial($trialId, true);
            if ($trial['finalized_at'] !== null) {
                throw new LocalizedException(__('This trial has been finalized.'));
            }
            $token = $event['attribution_token'];
            $visitor = $this->visitor($trialId, $token);
            if (!$visitor || $orderDate < $visitor['assigned_at']
                || $orderDate >= $this->afterDays($visitor['assigned_at'], (int) $trial['attribution_days'])
            ) {
                throw new LocalizedException(__('The order is outside the visitor attribution window.'));
            }

            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::ORDER);
            $where = ['trial_id = ?' => $trialId, 'order_id = ?' => $event['order_id']];
            $existing = $db->fetchRow($db->select()->from($table)->where(
                'trial_id = ?',
                $trialId
            )->where('order_id = ?', $event['order_id']));
            $data = [
                'event_version' => $event['event_version'],
                'payload_hash' => $event['payload_hash'],
                'net_contribution' => $event['net_contribution']
            ];
            foreach ([...Settlement::MONEY_FIELDS, 'return_occurred'] as $field) {
                $data[$field] = $event[$field] ?? null;
            }
            if (!$existing) {
                $db->insert($table, $data + [
                    'trial_id' => $trialId,
                    'order_id' => $event['order_id'],
                    'visitor_token' => $token
                ]);
                return 'recorded';
            }
            if (!hash_equals($existing['visitor_token'], $token)) {
                throw new LocalizedException(__('This order is already attributed to a different trial visitor.'));
            }
            $version = (int) $existing['event_version'];
            if ($event['event_version'] < $version) {
                return 'older_version_ignored';
            }
            if ($event['event_version'] === $version) {
                if (!hash_equals($existing['payload_hash'], $event['payload_hash'])) {
                    throw new LocalizedException(__('The existing settlement version has different details.'));
                }
                if ($existing['revenue_ex_tax'] === null && $data['revenue_ex_tax'] !== null) {
                    $db->update($table, $data, $where);
                }
                return 'unchanged';
            }
            $db->update($table, $data, $where);
            return 'updated';
        });
    }

    /**
     * End enrollment and preserve earlier assignments for settlement.
     *
     * @param int $trialId
     * @return void
     */
    public function stop(int $trialId): void
    {
        $this->change($trialId, function (array $trial, string $now): array {
            return ['stopped_at' => $trial['stopped_at'] ?? $now];
        });
    }

    /**
     * Freeze settlement after the last possible attribution window closes.
     *
     * @param int $trialId
     * @return void
     */
    public function finalize(int $trialId): void
    {
        $this->change($trialId, function (array $trial, string $now): array {
            $lastEnrollment = min($trial['ends_at'], $trial['stopped_at'] ?? $trial['ends_at']);
            if ($now < $this->afterDays($lastEnrollment, (int) $trial['attribution_days'])) {
                throw new LocalizedException(__('Wait until the last possible order attribution window ends.'));
            }
            return ['finalized_at' => $trial['finalized_at'] ?? $now];
        });
    }

    /**
     * Delete a stopped or expired trial and its dependent rows.
     *
     * @param int $trialId
     * @return void
     */
    public function purge(int $trialId): void
    {
        $this->transaction(function () use ($trialId): void {
            $trial = $this->requireTrial($trialId, true);
            if ($trial['stopped_at'] === null && $this->clock->gmtDate() < $trial['ends_at']) {
                throw new LocalizedException(__('Stop the trial or wait until enrollment ends before purging.'));
            }
            $this->resource->getConnection()->delete(
                $this->resource->getTableName(self::TRIAL),
                ['trial_id = ?' => $trialId]
            );
        });
    }

    /**
     * Roll up orders per visitor before calculating arm-level moments and optional cohort details.
     *
     * @param int $trialId
     * @param array|null $cohort
     * @return array
     */
    public function moments(int $trialId, ?array $cohort = null): array
    {
        $db = $this->resource->getConnection();
        $orderColumns = [
            'visitor_token',
            'amount' => new Expression('SUM(net_contribution)'),
            'orders' => new Expression('COUNT(*)')
        ];
        $visitorColumns = [
            'arm',
            'visitors' => new Expression('COUNT(*)'),
            'exposed' => new Expression('COUNT(v.exposed_at)'),
            'converted' => new Expression('COUNT(o.visitor_token)'),
            'orders' => new Expression('SUM(o.orders)'),
            'net_contribution_sum' => new Expression('SUM(o.amount)'),
            'net_contribution_squared_sum' => new Expression('SUM(o.amount * o.amount)')
        ];
        if ($cohort !== null) {
            $details = [
                'orders_with_financial_details' => 'COUNT(revenue_ex_tax)',
                'refunded_orders' => 'SUM(refunds_ex_tax > 0)',
                'orders_with_known_return_status' => 'COUNT(return_occurred)',
                'returned_orders' => 'SUM(return_occurred)'
            ];
            foreach (Settlement::MONEY_FIELDS as $field) {
                $details[$field] = 'SUM(' . $field . ')';
            }
            foreach ($details as $field => $aggregate) {
                $orderColumns[$field] = new Expression($aggregate);
                $visitorColumns[$field] = new Expression('SUM(o.' . $field . ')');
            }
        }
        $orders = $db->select()->from($this->resource->getTableName(self::ORDER), $orderColumns)
            ->where('trial_id = ?', $trialId)->group('visitor_token');
        $query = $db->select()->from(['v' => $this->resource->getTableName(self::VISITOR)], $visitorColumns)
            ->joinLeft(['o' => $orders], 'o.visitor_token = v.visitor_token', [])
            ->where('v.trial_id = ?', $trialId)->group('v.arm');
        if ($cohort !== null) {
            $query->where('v.assigned_at >= ?', $cohort['start'] . ' 00:00:00')
                ->where('v.assigned_at < ?', $cohort['end'] . ' 00:00:00');
        }
        return $db->fetchAssoc($query);
    }

    /**
     * Read the assignment for a token within its trial.
     *
     * @param int $trialId
     * @param string $token
     * @return array|null
     */
    private function visitor(int $trialId, string $token): ?array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::VISITOR))
                ->where('trial_id = ?', $trialId)->where('visitor_token = ?', $token)
        ) ?: null;
    }

    /**
     * Serialize trial state changes with enrollment and settlement writes.
     *
     * @param int $trialId
     * @param callable $data
     * @return void
     */
    private function change(int $trialId, callable $data): void
    {
        $this->transaction(function () use ($trialId, $data): void {
            $trial = $this->requireTrial($trialId, true);
            $this->resource->getConnection()->update(
                $this->resource->getTableName(self::TRIAL),
                $data($trial, $this->clock->gmtDate()),
                ['trial_id = ?' => $trialId]
            );
        });
    }

    /**
     * Compute an exclusive UTC attribution deadline.
     *
     * @param string $date
     * @param int $days
     * @return string
     */
    private function afterDays(string $date, int $days): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($date . ' UTC') + $days * 86400);
    }

    /**
     * Run one trial mutation and roll back if any part fails.
     *
     * @param callable $operation
     * @return mixed
     */
    private function transaction(callable $operation): mixed
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }
}
