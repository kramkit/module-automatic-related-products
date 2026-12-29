<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\FitIndex;

use KramKit\AutomaticRelatedProducts\Model\OptionRange;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mview\ViewInterface;
use Magento\Framework\Mview\ViewInterfaceFactory;

/** Manage only this module's explicitly subscribed view and its private change queue. */
class Manager
{
    private const MAX_ATTRIBUTES = 8;
    private const BATCH = 1000;
    private const MAX_BATCHES = 20;

    /**
     * @param ResourceConnection $resource
     * @param ViewInterfaceFactory $views
     * @param SourceAttributes $attributes
     * @param OptionRange $options
     * @param Refresh $refresh
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ViewInterfaceFactory $views,
        private readonly SourceAttributes $attributes,
        private readonly OptionRange $options,
        private readonly Refresh $refresh,
        private readonly LockManagerInterface $locks
    ) {
    }

    /**
     * Serialize builds, incremental refreshes and unsubscription across CLI and cron.
     *
     * @param string $operation
     * @param string[] $codes
     * @return array
     * @throws LocalizedException
     */
    public function run(string $operation, array $codes = []): array
    {
        if (!$this->locks->lock(Presence::VIEW, 0)) {
            return ['state' => 'busy'];
        }
        try {
            $view = $this->views->create()->load(Presence::VIEW);
            $processed = 0;
            switch ($operation) {
                case 'build':
                    $this->rebuild($view, $this->resolve($codes));
                    break;
                case 'disable':
                    $this->resource->getConnection()->delete($this->resource->getTableName(Presence::PAIRS));
                    $view->unsubscribe();
                    break;
                case 'refresh':
                    if ($view->isEnabled() && $view->isIdle()) {
                        $processed = $this->drain($view);
                    }
                    break;
                case 'status':
                    break;
                default:
                    throw new LocalizedException(__('Choose build, refresh, status or disable.'));
            }
            return $this->status($view) + ['processed_changes' => $processed];
        } finally {
            $this->locks->unlock(Presence::VIEW);
        }
    }

    /**
     * Validate the entire request before replacing the current coverage.
     *
     * @param string[] $codes
     * @return int[]
     * @throws LocalizedException
     */
    private function resolve(array $codes): array
    {
        $codes = array_values(array_unique(array_map('trim', $codes)));
        if (!$codes || count($codes) > self::MAX_ATTRIBUTES || in_array('', $codes, true)) {
            throw new LocalizedException(__('Choose one to eight global dropdown attribute codes.'));
        }
        $supported = $this->attributes->supportedCodes($codes);
        $ids = [];
        foreach ($codes as $code) {
            $id = in_array($code, $supported, true) ? $this->options->attributeId($code) : null;
            if (!$id) {
                throw new LocalizedException(__('Choose a global dropdown with standard storage for %1.', $code));
            }
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * Hide previous markers before resetting the queue. Changes during the scan remain pending.
     *
     * @param ViewInterface $view
     * @param int[] $ids
     * @return void
     */
    private function rebuild(ViewInterface $view, array $ids): void
    {
        $db = $this->resource->getConnection();
        $db->delete($this->resource->getTableName(Presence::PAIRS));
        $view->subscribe();
        $db->delete($this->resource->getTableName($view->getChangelog()->getName()));
        $this->refresh->build($ids);
    }

    /**
     * Remove only the exact committed records included in the successful batch.
     *
     * A lower version number can commit later than a higher one in another transaction.
     *
     * @param ViewInterface $view
     * @return int
     */
    private function drain(ViewInterface $view): int
    {
        $table = $this->resource->getTableName($view->getChangelog()->getName());
        $db = $this->resource->getConnection();
        $processed = 0;
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $changes = $db->fetchPairs($db->select()->from($table, ['version_id', 'entity_id'])
                ->order('version_id ASC')->limit(self::BATCH));
            if (!$changes) {
                break;
            }
            $this->refresh->execute(array_values(array_unique($changes)));
            $processed += $db->delete($table, ['version_id IN (?)' => array_keys($changes)]);
            if (count($changes) < self::BATCH) {
                break;
            }
        }
        return $processed;
    }

    /**
     * Describe the latest visible subscription and queue state.
     *
     * @param ViewInterface $view
     * @return array
     */
    private function status(ViewInterface $view): array
    {
        if (!$view->isEnabled()) {
            return ['state' => 'disabled'];
        }
        $attributes = $this->refresh->attributes();
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName($view->getChangelog()->getName());
        $pending = (bool) $db->fetchOne($db->select()->from($table, ['version_id'])->limit(1));
        $state = match (true) {
            !$attributes => 'rebuild_required',
            !$view->isIdle() => 'unavailable',
            $pending => 'pending',
            default => 'ready'
        };
        return ['state' => $state, 'attribute_ids' => $attributes, 'pending' => $pending];
    }
}
