<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Signals;

use KramKit\AutomaticRelatedProducts\Block\Recommendations;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Lock\LockManagerInterface;

class Rebuild implements IdentityInterface
{
    public const BUILT = 'rebuilt';
    public const BUSY = 'busy';
    public const DISABLED = 'disabled';

    /**
     * @param Config $config
     * @param BasketReader $reader
     * @param Calculator $calculator
     * @param Snapshot $snapshot
     * @param LockManagerInterface $locks
     * @param ManagerInterface $events
     */
    public function __construct(
        private readonly Config $config,
        private readonly BasketReader $reader,
        private readonly Calculator $calculator,
        private readonly Snapshot $snapshot,
        private readonly LockManagerInterface $locks,
        private readonly ManagerInterface $events
    ) {
    }

    /**
     * Rebuild a single store's signals and invalidate product pages after commit.
     *
     * @param int $storeId
     * @return string
     */
    public function run(int $storeId): string
    {
        if (!$this->config->enabled($storeId)) {
            return self::DISABLED;
        }

        $lock = 'kramkit_related_signals_' . $storeId;
        if (!$this->locks->lock($lock, 0)) {
            return self::BUSY;
        }

        try {
            $asOf = time();
            $minOrders = $this->config->minOrders($storeId);
            $ranked = $this->calculator->calculate($this->reader->read($storeId, $asOf), $minOrders, $asOf);
            $this->snapshot->replace($storeId, $minOrders, $asOf, $ranked);
            $this->events->dispatch('clean_cache_by_tags', ['object' => $this]);
            return self::BUILT;
        } finally {
            $this->locks->unlock($lock);
        }
    }

    /**
     * Identify product pages that can show recommendations.
     *
     * @return string[]
     */
    public function getIdentities(): array
    {
        return [Recommendations::CACHE_TAG];
    }
}
