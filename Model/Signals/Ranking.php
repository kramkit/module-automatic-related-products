<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Signals;

use Psr\Log\LoggerInterface;

class Ranking
{
    /**
     * @param Config $config
     * @param Snapshot $snapshot
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly Snapshot $snapshot,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Return ordered co-purchase evidence for the source's most relevant candidates.
     *
     * @param int $storeId
     * @param int $sourceId
     * @return array
     */
    public function forSource(int $storeId, int $sourceId): array
    {
        if ($sourceId <= 0 || !$this->config->enabled($storeId)) {
            return [];
        }

        try {
            return $this->snapshot->forSource($storeId, $sourceId, $this->config->minOrders($storeId), time());
        } catch (\Exception $error) {
            $this->logger->warning('Related product signals could not be read.', [
                'store_id' => $storeId,
                'error_type' => $error::class,
            ]);
            return [];
        }
    }

    /**
     * Report store-scoped freshness without reading sales data.
     *
     * @param int $storeId
     * @return array
     */
    public function status(int $storeId): array
    {
        $minOrders = $this->config->minOrders($storeId);
        if (!$this->config->enabled($storeId)) {
            return ['state' => 'disabled', 'min_orders' => $minOrders];
        }

        $metadata = $this->snapshot->metadata($storeId);
        if (!$metadata) {
            return ['state' => 'missing', 'min_orders' => $minOrders];
        }

        $stale = (int) $metadata['min_orders'] !== $minOrders
            || strtotime($metadata['built_at'] . ' UTC') <= time() - Snapshot::MAX_AGE;

        return [
            'state' => $stale ? 'stale' : ($metadata['has_signals'] ? 'ready' : 'empty'),
            'min_orders' => $minOrders,
            'last_build_utc' => $metadata['built_at'],
        ];
    }
}
