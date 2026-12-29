<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Cron;

use KramKit\AutomaticRelatedProducts\Model\Policy\Publisher;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Psr\Log\LoggerInterface;

class Publish
{
    /**
     * @param Repository $repository
     * @param Publisher $publisher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Repository $repository,
        private readonly Publisher $publisher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Process due changes independently so one failure does not block other stores.
     *
     * @return void
     */
    public function execute(): void
    {
        foreach ($this->repository->due() as $storeId => $generation) {
            try {
                $this->publisher->tick((int) $storeId, (int) $generation);
            } catch (\Exception $error) {
                $this->logger->error('Scheduled recommendation update failed.', [
                    'store_id' => $storeId, 'exception' => $error
                ]);
            }
        }
    }
}
