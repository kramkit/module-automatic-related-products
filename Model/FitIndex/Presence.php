<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\FitIndex;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\TableNotFoundException;
use Magento\Framework\DB\Select;
use Magento\Framework\Mview\View\StateInterface;

/** Prove absence from a completed view and the current assignments of any pending products. */
class Presence
{
    public const VIEW = 'kramkit_related_fit';
    public const PAIRS = 'kramkit_related_fit_pair';
    public const ABSENT = 'absent';
    public const COMMON = 'common';
    public const SMALL = 'small';
    private const LIVE_LIMIT = 256;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Send the size probe and the possible absence check together. Both branches return at most one row.
     *
     * The marker's category ID is always zero. The size probe can only return a positive attribute ID.
     * A missing table or a queue change cannot turn a partial list into proof of absence.
     *
     * @param int $attribute
     * @param int $option
     * @param int[] $categories
     * @param Select $sizeProbe
     * @return string
     */
    public function classify(int $attribute, int $option, array $categories, Select $sizeProbe): string
    {
        $db = $this->resource->getConnection();
        $marker = $this->marker($attribute, $option, $categories);
        $probe = $db->select()->union([
            (clone $marker)->reset(Select::COLUMNS)->columns('category_id'),
            $db->select()->from(['size_probe' => $sizeProbe], ['attribute_id'])
        ], Select::SQL_UNION_ALL);
        try {
            $flags = array_map('intval', $db->fetchCol($probe));
            if (in_array(0, $flags, true) && $this->confirm($attribute, $option, $categories, $marker)) {
                return self::ABSENT;
            }
            return in_array($attribute, $flags, true) ? self::COMMON : self::SMALL;
        } catch (TableNotFoundException) {
            return $db->fetchOne($sizeProbe) === false ? self::SMALL : self::COMMON;
        }
    }

    /**
     * An absent marker means that the attribute is unindexed or a rebuild is in progress.
     *
     * Repeat the marker test with the live queue and pair checks in a single database snapshot.
     *
     * @param int $attribute
     * @param int $option
     * @param int[] $categories
     * @return bool
     */
    public function absent(int $attribute, int $option, array $categories): bool
    {
        if ($attribute <= 0 || $option <= 0 || !$categories) {
            return false;
        }
        $marker = $this->marker($attribute, $option, $categories);
        try {
            return $this->resource->getConnection()->fetchOne($marker)
                && $this->confirm($attribute, $option, $categories, $marker);
        } catch (TableNotFoundException) {
            return false;
        }
    }

    /**
     * Return coverage only for an option with no known matching pair.
     *
     * @param int $attribute
     * @param int $option
     * @param int[] $categories
     * @return Select
     */
    private function marker(int $attribute, int $option, array $categories): Select
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::PAIRS);
        $pair = $db->select()->from($table, ['category_id'])
            ->where('attribute_id = ?', $attribute)
            ->where('option_id = ?', $option)
            ->where('category_id IN (?)', $categories);
        // Known pairs and unindexed attributes need no view or changelog reads.
        return $db->select()->from(['coverage' => $table], ['attribute_id'])
            ->where('coverage.attribute_id = ?', $attribute)
            ->where('coverage.category_id = 0 AND coverage.option_id = 0')
            ->where('NOT EXISTS (?)', $pair);
    }

    /**
     * Check the current view, pending mutations and marker in one snapshot.
     *
     * @param int $attribute
     * @param int $option
     * @param int[] $categories
     * @param Select $marker
     * @return bool
     */
    private function confirm(int $attribute, int $option, array $categories, Select $marker): bool
    {
        $db = $this->resource->getConnection();
        $queue = $this->resource->getTableName(self::VIEW . '_cl');
        $overflow = $db->select()->from($queue, ['version_id'])->limit(1, self::LIVE_LIMIT);
        $pending = $db->select()->from($queue, ['entity_id'])->limit(self::LIVE_LIMIT);
        // Limit the derived table before either catalog join. A larger queue forces live selection.
        $changed = $db->select()->from(['pending' => $pending], ['entity_id'])
            ->joinInner(
                ['v' => $this->resource->getTableName('catalog_product_entity_int')],
                'v.entity_id = pending.entity_id',
                []
            )->joinInner(
                ['c' => $this->resource->getTableName('catalog_category_product')],
                'c.product_id = pending.entity_id',
                []
            )->where('v.attribute_id = ?', $attribute)
            ->where('v.store_id = 0')->where('v.value = ?', $option)
            ->where('c.category_id IN (?)', $categories);
        $state = $db->select()->from($this->resource->getTableName('mview_state'), ['view_id'])
            ->where('view_id = ?', self::VIEW)
            ->where('mode = ?', StateInterface::MODE_ENABLED)
            ->where('status = ?', StateInterface::STATUS_IDLE);
        return (bool) $db->fetchOne(
            $marker->where('EXISTS (?)', $state)
                ->where('NOT EXISTS (?)', $overflow)
                ->where('NOT EXISTS (?)', $changed)
        );
    }
}
