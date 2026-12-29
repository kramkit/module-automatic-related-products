<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Trial;

use Magento\Framework\Exception\LocalizedException;

class Profitability
{
    /**
     * @param Repository $trials
     * @param Report $report
     */
    public function __construct(
        private readonly Repository $trials,
        private readonly Report $report
    ) {
    }

    /**
     * Report reconciled ledger totals and differences between assigned cohorts.
     *
     * @param int $trialId
     * @param int $storeId
     * @param string $storeCode
     * @param array|null $cohort
     * @param string|null $fixedCost
     * @return array
     */
    public function run(int $trialId, int $storeId, string $storeCode, ?array $cohort, ?string $fixedCost): array
    {
        if ($fixedCost !== null && preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?\z/', $fixedCost) !== 1) {
            throw new LocalizedException(__('Use a nonnegative decimal with up to four places for fixed cost.'));
        }
        $trial = $this->trials->requireTrial($trialId);
        if ((int) $trial['store_id'] !== $storeId) {
            throw new LocalizedException(__('The trial does not belong to the selected store view.'));
        }
        $enrollment = ['start' => substr($trial['starts_at'], 0, 10), 'end' => substr($trial['ends_at'], 0, 10)];
        $cohort ??= $enrollment;
        if ($cohort['start'] < $enrollment['start'] || $cohort['end'] > $enrollment['end']
            || $cohort['start'] >= $cohort['end']
        ) {
            throw new LocalizedException(__('Choose a nonempty UTC cohort within the trial enrollment dates.'));
        }

        $moments = $this->trials->moments($trialId, $cohort);
        $result = $this->report->evaluate($trialId, $trial, $moments, $cohort);
        foreach ($result['arms'] as $arm => $counts) {
            $result['arms'][$arm] += $this->summarize($counts, $moments[$arm] ?? []);
        }
        $result['store_code'] = $storeCode;
        $result['currency'] = $trial['currency'];
        $result['assignment_cohort_utc'] = $cohort;
        $result['profitability'] = $this->compare($result['arms'], $result['evaluation'], $fixedCost);
        return $result;
    }

    /**
     * Summarize observed outcomes and disclose the denominator for each return metric.
     *
     * @param array $counts
     * @param array $row
     * @return array
     */
    private function summarize(array $counts, array $row): array
    {
        $settled = $counts['settled_orders'];
        $detailed = (int) ($row['orders_with_financial_details'] ?? 0);
        $knownReturns = (int) ($row['orders_with_known_return_status'] ?? 0);
        $refunded = (int) ($row['refunded_orders'] ?? 0);
        $returned = (int) ($row['returned_orders'] ?? 0);
        $totals = [];
        foreach (Settlement::MONEY_FIELDS as $field) {
            $totals[$field] = $this->observedTotal($row, $field, $settled);
        }
        $totals['net_revenue_ex_tax'] = $totals['revenue_ex_tax'] === null ? null : bcsub(
            $totals['revenue_ex_tax'],
            $totals['refunds_ex_tax'],
            4
        );
        $totals['total_order_cost'] = $totals['item_cost'] === null ? null : bcadd(
            bcadd($totals['item_cost'], $totals['fulfillment_cost'], 4),
            bcadd($totals['payment_cost'], $totals['returns_cost'], 4),
            4
        );

        return [
            'exposure_rate' => $this->rate($counts['exposed'], $counts['visitors']),
            'net_contribution_per_assigned_visitor' => $this->rate(
                $counts['net_contribution_sum'],
                $counts['visitors']
            ),
            'orders_with_financial_details' => $detailed,
            'orders_missing_financial_details' => $settled - $detailed,
            'financial_totals_for_detailed_orders' => $totals,
            'refunded_orders' => $refunded,
            'refunded_order_rate_for_detailed_orders' => $this->rate($refunded, $detailed),
            'refund_share_of_gross_revenue_for_detailed_orders' => $this->rate(
                (float) $totals['refunds_ex_tax'],
                (float) $totals['revenue_ex_tax']
            ),
            'orders_with_known_return_status' => $knownReturns,
            'orders_missing_return_status' => $settled - $knownReturns,
            'returned_orders' => $returned,
            'returned_order_rate_for_known_status_orders' => $this->rate($returned, $knownReturns),
            'returned_orders_per_assigned_visitor' => $knownReturns === $settled
                ? $this->rate($returned, $counts['visitors']) : null
        ];
    }

    /**
     * Use the control contribution per assigned visitor to value the observed treatment volume.
     *
     * @param array $arms
     * @param array $evaluation
     * @param string|null $fixedCost
     * @return array
     */
    private function compare(array $arms, array $evaluation, ?string $fixedCost): array
    {
        $control = $arms['control'];
        $treatment = $arms['treatment'];
        $visitors = $treatment['visitors'];
        $contribution = $evaluation['net_contribution_per_visitor'];
        $ratioOk = $evaluation['sample_ratio']['status'] === 'no_mismatch_detected';
        $lift = $ratioOk ? $contribution['absolute_change'] : null;
        $incremental = $lift === null ? null : round($lift * $visitors, 4);
        return [
            'incremental_contribution_per_assigned_visitor' => $lift,
            'incremental_contribution_at_observed_treatment_volume' => $incremental,
            'contribution_interval_status' => $contribution['interval_status'],
            'refunded_order_rate_change' => $ratioOk ? $this->rateChange(
                $control,
                $treatment,
                'orders_missing_financial_details',
                'refunded_order_rate_for_detailed_orders'
            ) : null,
            'returned_order_rate_change' => $ratioOk ? $this->rateChange(
                $control,
                $treatment,
                'orders_missing_return_status',
                'returned_order_rate_for_known_status_orders'
            ) : null,
            'returned_orders_per_assigned_visitor_change' => $lift === null ? null : $this->rateChange(
                $control,
                $treatment,
                'orders_missing_return_status',
                'returned_orders_per_assigned_visitor'
            ),
            'break_even_at_observed_treatment_volume' => [
                'additional_treatment_fixed_cost' => $fixedCost === null ? null : bcadd($fixedCost, '0', 4),
                'required_lift_per_treatment_visitor' => $fixedCost === null
                    ? null : $this->rate((float) $fixedCost, $visitors),
                'maximum_additional_spend_at_observed_lift' => $incremental === null
                    ? null : max(0.0, $incremental),
                'incremental_contribution_after_fixed_cost' => $incremental === null || $fixedCost === null
                    ? null : round($incremental - (float) $fixedCost, 4)
            ]
        ];
    }

    /**
     * Compare observed order rates when their details cover each arm's settled orders.
     *
     * @param array $control
     * @param array $treatment
     * @param string $missingField
     * @param string $rateField
     * @return float|null
     */
    private function rateChange(array $control, array $treatment, string $missingField, string $rateField): ?float
    {
        if ($control[$missingField] || $treatment[$missingField]
            || $control[$rateField] === null || $treatment[$rateField] === null
        ) {
            return null;
        }
        return $treatment[$rateField] - $control[$rateField];
    }

    /**
     * Preserve SQL decimal precision and distinguish missing detail from zero sales.
     *
     * @param array $row
     * @param string $field
     * @param int $settled
     * @return string|null
     */
    private function observedTotal(array $row, string $field, int $settled): ?string
    {
        if ($settled === 0) {
            return '0.0000';
        }
        return isset($row[$field]) ? (string) $row[$field] : null;
    }

    /**
     * Leave rates undefined when the denominator is empty.
     *
     * @param float $count
     * @param float $total
     * @return float|null
     */
    private function rate(float $count, float $total): ?float
    {
        return $total > 0 ? $count / $total : null;
    }
}
