<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

/** Identical counting for a single Admin page and a streamed category audit. */
class Coverage
{
    /** @var int */
    private int $sources = 0;

    /** @var int */
    private int $beforeCovered = 0;

    /** @var int */
    private int $afterCovered = 0;

    /** @var int */
    private int $beforeFilled = 0;

    /** @var int */
    private int $afterFilled = 0;

    /** @var int */
    private int $newlyEmpty = 0;

    /** @var int */
    private int $newlyCovered = 0;

    /** @var int */
    private int $changed = 0;

    /** @var int */
    private int $gained = 0;

    /** @var int */
    private int $lost = 0;

    /** @var array<string, int> */
    private array $reasons = [];

    /**
     * Incorporate a page without retaining the rows or their product objects.
     *
     * @param array $rows
     * @return void
     */
    public function add(array $rows): void
    {
        foreach ($rows as $row) {
            $before = count($row['before']);
            $after = count($row['after']);
            $this->sources++;
            $this->beforeFilled += $before;
            $this->afterFilled += $after;
            $this->beforeCovered += (int) ($before > 0);
            $this->afterCovered += (int) ($after > 0);
            $this->newlyEmpty += (int) ($before && !$after);
            $this->newlyCovered += (int) (!$before && $after);
            $this->changed += (int) ($row['before'] !== $row['after']);
            $this->gained += count($row['gained']);
            $this->lost += count($row['lost']);
            foreach ($row['reasons'] as $reason) {
                $this->reasons[$reason] = ($this->reasons[$reason] ?? 0) + 1;
            }
        }
    }

    /**
     * Include slot and coverage transitions only in the extended report.
     *
     * @param int|null $beforeLimit
     * @param int|null $afterLimit
     * @return array
     */
    public function summary(?int $beforeLimit = null, ?int $afterLimit = null): array
    {
        ksort($this->reasons);
        $summary = [
            'sources' => $this->sources,
            'before_covered' => $this->beforeCovered,
            'before_uncovered' => $this->sources - $this->beforeCovered,
            'after_covered' => $this->afterCovered,
            'after_uncovered' => $this->sources - $this->afterCovered,
            'sources_changed' => $this->changed,
            'recommendations_gained' => $this->gained,
            'recommendations_lost' => $this->lost,
            'reason_counts' => (object) $this->reasons
        ];
        if ($beforeLimit === null) {
            return $summary;
        }
        $before = $this->sources * $beforeLimit;
        $after = $this->sources * ($afterLimit ?? $beforeLimit);
        return $summary + [
            'before_slots_filled' => $this->beforeFilled,
            'before_slots_total' => $before,
            'before_fill_rate_percent' => $before ? 100.0 * $this->beforeFilled / $before : null,
            'after_slots_filled' => $this->afterFilled,
            'after_slots_total' => $after,
            'after_fill_rate_percent' => $after ? 100.0 * $this->afterFilled / $after : null,
            'newly_empty' => $this->newlyEmpty,
            'newly_covered' => $this->newlyCovered
        ];
    }
}
