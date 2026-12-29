<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Check;

use Magento\Framework\Indexer\IndexerInterfaceFactory;
use Magento\Framework\Indexer\StateInterface;
use Magento\Framework\Mview\View\StateInterface as ViewState;

class StockState
{
    /**
     * @param IndexerInterfaceFactory $indexers
     */
    public function __construct(private readonly IndexerInterfaceFactory $indexers)
    {
    }

    /**
     * Use fresh indexers for both observations. A changelog version is a watermark, not a row count.
     *
     * @return array
     */
    public function snapshot(): array
    {
        $result = [];
        foreach (['cataloginventory_stock', 'inventory'] as $id) {
            $indexer = $this->indexers->create()->load($id);
            $status = $indexer->getStatus();
            $scheduled = $indexer->isScheduled();
            $view = $indexer->getView();
            $state = $view->getState();
            $applied = $scheduled ? (int) $state->getVersionId() : null;
            $latest = $scheduled ? (int) $view->getChangelog()->getVersion() : null;
            $result[$id] = [
                'status' => $status,
                'scheduled' => $scheduled,
                'view_status' => $state->getStatus(),
                'applied_version' => $applied,
                'latest_version' => $latest,
                'ready' => $status === StateInterface::STATUS_VALID && (!$scheduled
                    || ($state->getStatus() === ViewState::STATUS_IDLE && $latest <= $applied))
            ];
        }
        return $result;
    }
}
