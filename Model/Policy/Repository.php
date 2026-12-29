<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Policy;

use KramKit\AutomaticRelatedProducts\Block\Recommendations;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Repository implements IdentityInterface
{
    private const REVISION = 'kramkit_related_revision';
    private const POLICY = 'kramkit_related_policy';
    private const HISTORY = 'kramkit_related_history';

    /** @var array<int,array|null> */
    private array $active = [];

    /**
     * @param ResourceConnection $resource
     * @param Json $json
     * @param Normalizer $normalizer
     * @param Transitions $transitions
     * @param DateTime $clock
     * @param ManagerInterface $events
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json,
        private readonly Normalizer $normalizer,
        private readonly Transitions $transitions,
        private readonly DateTime $clock,
        private readonly ManagerInterface $events
    ) {
    }

    /**
     * Return the cache tag shared by storefront placements.
     *
     * @return array
     */
    public function getIdentities(): array
    {
        return [Recommendations::CACHE_TAG];
    }

    /**
     * Read the published snapshot once per store view in this request.
     *
     * @param int $storeId
     * @return array|null
     */
    public function active(int $storeId): ?array
    {
        if ($storeId < 1) {
            return null;
        }
        if (!array_key_exists($storeId, $this->active)) {
            $db = $this->resource->getConnection();
            $select = $db->select()->from(['s' => $this->resource->getTableName(self::POLICY)], ['active_id'])
                ->joinLeft(
                    ['r' => $this->resource->getTableName(self::REVISION)],
                    'r.store_id = s.store_id AND r.id = s.active_id',
                    ['policy']
                )->where('s.store_id = ?', $storeId);
            $row = $db->fetchRow($select);
            $this->active[$storeId] = empty($row['active_id']) ? null : $this->decode($row);
        }
        return $this->active[$storeId];
    }

    /**
     * Require a revision that belongs to the requested store view.
     *
     * @param int $storeId
     * @param int $revisionId
     * @return array
     */
    public function get(int $storeId, int $revisionId): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::REVISION))
                ->where('store_id = ?', $storeId)->where('id = ?', $revisionId)
        );
        if (!$row) {
            throw new LocalizedException(__('This revision does not exist in the selected store view.'));
        }
        $row['policy'] = $this->decode($row);
        return $row;
    }

    /**
     * Validate persisted policy data before returning it to the selector.
     *
     * @param array $row
     * @return array
     */
    private function decode(array $row): array
    {
        if (empty($row['policy'])) {
            throw new LocalizedException(__('The published revision is missing. Check the store policy.'));
        }
        return $this->normalizer->normalize($this->json->unserialize($row['policy']));
    }

    /**
     * List up to 100 recent revisions for the picker.
     *
     * @param int $storeId
     * @return array
     */
    public function recent(int $storeId): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::REVISION), ['id','label','created_at','actor'])
                ->where('store_id = ?', $storeId)->order('id DESC')->limit(100)
        );
    }

    /**
     * Read the last 30 publication operations in reverse order.
     *
     * @param int $storeId
     * @return array
     */
    public function history(int $storeId): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::HISTORY))
                ->where('store_id = ?', $storeId)->order('generation DESC')->limit(30)
        );
    }

    /**
     * Store a new revision without changing the live selection.
     *
     * @param int $storeId
     * @param string $label
     * @param array $policy
     * @param string $actor
     * @return int
     */
    public function saveDraft(int $storeId, string $label, array $policy, string $actor): int
    {
        $label = trim($label);
        if ($storeId < 1 || $label === '' || mb_strlen($label) > 100) {
            throw new LocalizedException(__('Select a storefront and enter a name of up to 100 characters.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::REVISION);
        $db->insert($table, [
            'store_id' => $storeId,
            'label' => $label,
            'policy' => $this->json->serialize($this->normalizer->normalize($policy)),
            'actor' => $actor,
            'created_at' => $this->clock->gmtDate()
        ]);
        return (int) $db->lastInsertId($table);
    }

    /**
     * Optionally create and lock the store state inside the caller’s transaction.
     *
     * @param int $storeId
     * @param bool $lock
     * @return array
     */
    public function state(int $storeId, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::POLICY);
        $query = $db->select()->from($table)->where('store_id = ?', $storeId);
        if ($lock) {
            $db->insertOnDuplicate($table, ['store_id' => $storeId], ['store_id']);
            $query->forUpdate(true);
        }
        $state = $db->fetchRow($query) ?: Transitions::EMPTY_STATE;
        unset($state['store_id']);
        foreach (['generation', 'active_id', 'previous_id', 'scheduled_id'] as $field) {
            if ($state[$field] !== null) {
                $state[$field] = (int) $state[$field];
            }
        }
        return $state;
    }

    /**
     * Publish under a per-store row lock. A stale form must never overwrite a newer release.
     *
     * @param int $storeId
     * @param int $expected
     * @param string $action
     * @param int $revision
     * @param string $actor
     * @param string|null $starts
     * @param string|null $ends
     * @return array
     */
    public function change(
        int $storeId,
        int $expected,
        string $action,
        int $revision,
        string $actor,
        ?string $starts = null,
        ?string $ends = null
    ): array {
        if ($storeId < 1) {
            throw new LocalizedException(__('Choose a storefront.'));
        }
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $old = $this->state($storeId, true);
            if ($old['generation'] !== $expected) {
                throw new LocalizedException(__('The live policy changed. Refresh and compare again.'));
            }
            $now = $this->clock->gmtDate();
            if ($action === 'schedule') {
                $this->get($storeId, $revision);
                if ($revision === $old['active_id']) {
                    throw new LocalizedException(__('Choose a revision other than the active one.'));
                }
            }
            $next = $this->transitions->change($old, $action, $revision, $now, $starts, $ends);
            if ($next !== $old) {
                if ($next['active_id']) {
                    $this->get($storeId, $next['active_id']);
                }
                $next['generation']++;
                $db->update($this->resource->getTableName(self::POLICY), $next, ['store_id = ?' => $storeId]);
                $db->insert($this->resource->getTableName(self::HISTORY), [
                    'store_id' => $storeId,
                    'generation' => $next['generation'],
                    'action' => $action,
                    'revision_id' => match ($action) {
                        'schedule' => $revision,
                        'cancel', 'tick' => $old['scheduled_id'] ?? $old['active_id'],
                        default => $next['active_id']
                    },
                    'active_id' => $next['active_id'],
                    'actor' => $actor,
                    'created_at' => $now
                ]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        if ($next['active_id'] !== $old['active_id']) {
            unset($this->active[$storeId]);
            $this->events->dispatch('clean_cache_by_tags', ['object' => $this]);
        }
        return $next;
    }

    /**
     * List store generations with a pending activation or expiry.
     *
     * @return array
     */
    public function due(): array
    {
        $db = $this->resource->getConnection();
        $now = $this->clock->gmtDate();
        return $db->fetchPairs(
            $db->select()->from($this->resource->getTableName(self::POLICY), ['store_id', 'generation'])
                ->where('starts_at <= ?', $now)->orWhere('ends_at <= ?', $now)
        );
    }
}
