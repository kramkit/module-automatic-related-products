<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Trial;

use KramKit\AutomaticRelatedProducts\Model\Experiment\Report as Evaluator;

class Report
{
    /**
     * @param Repository $trials
     * @param Evaluator $evaluator
     */
    public function __construct(
        private readonly Repository $trials,
        private readonly Evaluator $evaluator
    ) {
    }

    /**
     * Evaluate both arms from private visitor-level rollups.
     *
     * @param int $trialId
     * @return array
     */
    public function run(int $trialId): array
    {
        return $this->evaluate($trialId, $this->trials->requireTrial($trialId), $this->trials->moments($trialId));
    }

    /**
     * Evaluate the rollups using the trial's allocation and the selected assignment dates.
     *
     * @param int $trialId
     * @param array $trial
     * @param array $moments
     * @param array|null $cohort
     * @return array
     */
    public function evaluate(int $trialId, array $trial, array $moments, ?array $cohort = null): array
    {
        $data = [
            'currency' => $trial['currency'],
            'period' => $cohort ?? [
                'start' => substr($trial['starts_at'], 0, 10),
                'end' => substr($trial['ends_at'], 0, 10)
            ],
            'planned_treatment_basis_points' => (int) $trial['treatment_bps']
        ];
        $counts = [];
        foreach (['control', 'treatment'] as $arm) {
            $row = $moments[$arm] ?? [];
            $data[$arm] = [
                'visitors' => (int) ($row['visitors'] ?? 0),
                'converted' => (int) ($row['converted'] ?? 0),
                'net_contribution_sum' => (float) ($row['net_contribution_sum'] ?? 0),
                'net_contribution_squared_sum' => (float) ($row['net_contribution_squared_sum'] ?? 0)
            ];
            $counts[$arm] = $data[$arm] + [
                'exposed' => (int) ($row['exposed'] ?? 0),
                'settled_orders' => (int) ($row['orders'] ?? 0)
            ];
        }
        return [
            'trial_id' => $trialId,
            'store_id' => (int) $trial['store_id'],
            'control_revision' => (int) $trial['control_revision'],
            'treatment_revision' => (int) $trial['treatment_revision'],
            'stopped_at_utc' => $trial['stopped_at'],
            'finalized_at_utc' => $trial['finalized_at'],
            'provisional' => $trial['finalized_at'] === null,
            'attribution_days' => (int) $trial['attribution_days'],
            'arms' => $counts,
            'evaluation' => $this->evaluator->run(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))
        ];
    }
}
