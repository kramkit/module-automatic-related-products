<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Cron;

use KramKit\AutomaticRelatedProducts\Model\Signals\Rebuild;
use Magento\Store\Api\StoreRepositoryInterface;
use Psr\Log\LoggerInterface;

class Signals
{
    /**
     * @param StoreRepositoryInterface $stores
     * @param Rebuild $rebuild
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly Rebuild $rebuild,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Refresh local signals for active, opted-in storefronts.
     *
     * @return void
     */
    public function execute(): void
    {
        foreach ($this->stores->getList() as $store) {
            $storeId = (int) $store->getId();
            if ($storeId <= 0 || !$store->getIsActive()) {
                continue;
            }

            try {
                $this->rebuild->run($storeId);
            } catch (\Throwable $error) {
                $this->logger->error('Related product signals could not be rebuilt.', [
                    'store_id' => $storeId,
                    'error_type' => $error::class,
                ]);
            }
        }
    }
}
