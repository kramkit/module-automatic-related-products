<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Signals;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

class Snapshot
{
    public const MAX_AGE = 48 * 3600;
    private const STATE_TABLE = 'kramkit_related_signal_state';
    private const SIGNAL_TABLE = 'kramkit_related_signal';
    private const WRITE_BATCH = 500;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read a store's current rankings and freshness in one query.
     *
     * @param int $storeId
     * @param int $sourceId
     * @param int $minOrders
     * @param int $asOf
     * @return array
     */
    public function forSource(int $storeId, int $sourceId, int $minOrders, int $asOf): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                ['signal' => $this->resource->getTableName(self::SIGNAL_TABLE)],
                ['candidate_id', 'orders', 'confidence', 'lift', 'score']
            )
            ->joinInner(
                ['state' => $this->resource->getTableName(self::STATE_TABLE)],
                'state.store_id = signal.store_id',
                []
            )
            ->where('signal.store_id = ?', $storeId)
            ->where('signal.source_id = ?', $sourceId)
            ->where('signal.orders >= ?', $minOrders)
            ->where('state.min_orders = ?', $minOrders)
            ->where('state.built_at > ?', gmdate('Y-m-d H:i:s', $asOf - self::MAX_AGE))
            ->order(['signal.score DESC', 'signal.orders DESC', 'signal.candidate_id ASC'])
            ->limit(Calculator::MAX_CANDIDATES);

        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[(int) $row['candidate_id']] = [
                'orders' => (int) $row['orders'],
                'confidence' => (float) $row['confidence'],
                'lift' => (float) $row['lift'],
                'score' => (float) $row['score'],
            ];
        }
        return $result;
    }

    /**
     * Read aggregate snapshot metadata for the status command.
     *
     * @param int $storeId
     * @return array
     */
    public function metadata(int $storeId): array
    {
        $connection = $this->resource->getConnection();
        $hasSignals = $connection->select()
            ->from(['signal' => $this->resource->getTableName(self::SIGNAL_TABLE)], [new Expression('1')])
            ->where('signal.store_id = state.store_id');
        $select = $connection->select()
            ->from(['state' => $this->resource->getTableName(self::STATE_TABLE)], ['built_at', 'min_orders'])
            ->columns(['has_signals' => new Expression('EXISTS (' . $hasSignals . ')')])
            ->where('state.store_id = ?', $storeId);

        return $connection->fetchRow($select) ?: [];
    }

    /**
     * Atomically replace a single storefront's snapshot while the caller holds its rebuild lock.
     *
     * @param int $storeId
     * @param int $minOrders
     * @param int $asOf
     * @param iterable $ranked
     * @return void
     */
    public function replace(int $storeId, int $minOrders, int $asOf, iterable $ranked): void
    {
        $connection = $this->resource->getConnection();
        $stateTable = $this->resource->getTableName(self::STATE_TABLE);
        $signalTable = $this->resource->getTableName(self::SIGNAL_TABLE);
        $connection->beginTransaction();

        try {
            $connection->insertOnDuplicate(
                $stateTable,
                ['store_id' => $storeId, 'built_at' => gmdate('Y-m-d H:i:s', $asOf), 'min_orders' => $minOrders],
                ['built_at', 'min_orders']
            );
            $connection->delete($signalTable, $connection->quoteInto('store_id = ?', $storeId));

            $batch = [];
            foreach ($ranked as $row) {
                $batch[] = ['store_id' => $storeId] + $row;
                if (count($batch) === self::WRITE_BATCH) {
                    $connection->insertMultiple($signalTable, $batch);
                    $batch = [];
                }
            }
            if ($batch) {
                $connection->insertMultiple($signalTable, $batch);
            }

            $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
    }
}
