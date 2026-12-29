<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\FitIndex;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Mview\ActionInterface;

/** A positive pair is only a hint. Retaining old pairs after removal cannot hide a new match. */
class Refresh implements ActionInterface
{
    private const PAGE = 5000;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Re-read the current assignments for changed products.
     *
     * @param int[] $ids
     * @return void
     */
    public function execute($ids): void
    {
        $attributes = $this->attributes();
        if ($ids && $attributes) {
            $this->store($this->pairs($attributes)->where('fit.entity_id IN (?)', $ids));
        }
    }

    /**
     * Read keyset pages without taking write locks on the catalog. Publish coverage last.
     *
     * @param int[] $attributes
     * @return void
     */
    public function build(array $attributes): void
    {
        $db = $this->resource->getConnection();
        $entity = $this->resource->getTableName('catalog_product_entity');
        $last = 0;
        $end = (int) $db->fetchOne($db->select()->from($entity, ['entity_id'])->order('entity_id DESC')->limit(1));
        while ($last < $end) {
            $ids = $db->fetchCol($db->select()->from($entity, ['entity_id'])
                ->where('entity_id > ?', $last)->where('entity_id <= ?', $end)
                ->order('entity_id ASC')->limit(self::PAGE));
            if (!$ids) {
                break;
            }
            $next = (int) end($ids);
            $this->store($this->pairs($attributes)->where('fit.entity_id > ?', $last)
                ->where('fit.entity_id <= ?', $next));
            $last = $next;
        }
        $markers = [];
        foreach ($attributes as $attribute) {
            $markers[] = ['attribute_id' => $attribute, 'category_id' => 0, 'option_id' => 0];
        }
        $db->insertMultiple($this->resource->getTableName(Presence::PAIRS), $markers);
    }

    /**
     * Get the attributes with a completed base scan.
     *
     * @return int[]
     */
    public function attributes(): array
    {
        $db = $this->resource->getConnection();
        $markers = $db->select()->from($this->resource->getTableName(Presence::PAIRS), ['attribute_id'])
            ->where('category_id = 0 AND option_id = 0')->order('attribute_id ASC');
        return array_map('intval', $db->fetchCol($markers));
    }

    /**
     * Build a superset across all websites, including hidden and unavailable products.
     *
     * @param int[] $attributes
     * @return Select
     */
    private function pairs(array $attributes): Select
    {
        return $this->resource->getConnection()->select()->distinct()
            ->from(['fit' => $this->resource->getTableName('catalog_product_entity_int')], [
                'attribute_id',
                'option_id' => 'value'
            ])->joinInner(
                ['assignment' => $this->resource->getTableName('catalog_category_product')],
                'assignment.product_id = fit.entity_id',
                ['category_id']
            )->where('fit.attribute_id IN (?)', $attributes)
            ->where('fit.store_id = 0 AND fit.value > 0 AND assignment.category_id > 0');
    }

    /**
     * Batch writes independently of the number of category assignments in the input page.
     *
     * @param Select $query
     * @return void
     */
    private function store(Select $query): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Presence::PAIRS);
        $result = $db->query($query);
        $rows = [];
        while ($row = $result->fetch()) {
            $rows[] = $row;
            if (count($rows) === 500) {
                $db->insertOnDuplicate($table, $rows, ['option_id']);
                $rows = [];
            }
        }
        if ($rows) {
            $db->insertOnDuplicate($table, $rows, ['option_id']);
        }
    }
}
