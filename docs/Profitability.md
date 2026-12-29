# Recommendation profitability and returns

Use the profitability report after enrolling visitors through a [private recommendation trial](Trials.md) and importing reconciled order snapshots. It compares the assigned policy revisions for one store view using the trial's original base currency. The CLI reads the trial ledger and outputs aggregates without publishing either policy.

```bash
bin/magento kramkit:related:trial profitability 7 --store=default
```

To review an assignment cohort over a narrower period and evaluate a treatment cost:

```bash
bin/magento kramkit:related:trial profitability 7 --store=default \
  --cohort-start=2027-01-10 --cohort-end=2027-01-17 \
  --treatment-fixed-cost=150.00
```

Supply both cohort dates together as UTC calendar dates inside the planned enrollment dates. The start is inclusive and the end is exclusive. The dates select visitors by their first assignment. Their qualifying orders can arrive later in each visitor's original attribution window. Omitting the cohort dates includes every assignment in the trial. A stopped trial retains assignments made before it stopped.

## Reconcile revenue, costs and returns

Import every qualifying order for each assigned visitor using the merchant ledger and [settlement command](Trials.md#import-settled-orders). Use the same reconciliation rules in both arms. Each snapshot supplies gross settled revenue after discounts and excluding tax, refunds excluding tax, landed item cost after approved recoveries, fulfillment cost, payment cost, and return cost. The report subtracts refunds to get net settled revenue and then subtracts those four costs to get net contribution. Include refunds from late returns through a higher settlement version before finalizing the trial.

To measure physical returns separately from refunds, include `"return_occurred": true` when at least one item from the order was physically returned, or `"return_occurred": false` when the returns ledger confirms there was no physical return as of reconciliation. Omit the field if the outcome is unknown. Use a higher version and supply the full snapshot to correct an amount or change the return outcome. An order with a goodwill refund may have `return_occurred` set to `false`. A physically returned order may have zero refunds. The report uses order counts and does not infer returned item quantities.

Orders settled before the detailed ledger upgrade still contribute their saved net contribution. Their gross revenue, refunds and costs remain unknown until the original snapshot is replayed while the trial is open. An exact replay of the same version restores those financial fields without counting the order again. Supply a higher version to add a return outcome to one of those snapshots. A finalized trial keeps its existing financial coverage.

## Interpret the report

Each arm reports assigned visitors, confirmed exposures, settled orders, and converting visitors. Visitors who never see the placement or have no settled orders stay in their assigned arm. Visitors with no settled orders contribute zero to the per-visitor measure.

- `financial_totals_for_detailed_orders` shows gross and net settled revenue, refunds, and the separate cost totals as decimal strings. Check `orders_missing_financial_details` before comparing arms. Missing details can make these totals partial or unavailable even when net contribution is available.
- `refunded_order_rate_for_detailed_orders` divides orders with positive refunds by orders with financial details. `refund_share_of_gross_revenue_for_detailed_orders` divides refund value by gross settled revenue in the same subset.
- `returned_order_rate_for_known_status_orders` divides physically returned orders by orders with an explicit return outcome. `orders_missing_return_status` tracks the rest. `returned_orders_per_assigned_visitor` is available when all settled orders in the arm have a known return outcome. It includes all assigned visitors in the denominator and can exceed one when a visitor returns items from multiple orders.
- Rate changes show treatment minus control as fractions. Order rates describe the respective sets of settled orders, whose composition can change with the treatment. The report omits their differences when the relevant order coverage is incomplete or the sample-ratio check fails. Fields with no valid denominator are `null`.
- `incremental_contribution_at_observed_treatment_volume` multiplies the difference in net contribution per assigned visitor by the number of assigned treatment visitors. This estimates the aggregate difference for the observed treatment volume. Review the [sample-ratio check, confidence interval and sample requirements](Experiment.md#read-the-report) in `evaluation`. The report suppresses incremental contribution if the contribution estimate or sample-ratio check is unavailable, or the check flags a mismatch.

Enter `--treatment-fixed-cost` as a nonnegative decimal in the trial currency for extra costs attributable to the selected treatment cohort. Include only costs outside the order ledger. The break-even figures show how much contribution lift per assigned treatment visitor covers that cost, the extra spend supported by a positive observed lift, and the incremental contribution after that cost. With no fixed cost input, the report still shows the spend supported by the estimated lift. Treat these as point estimates and use the confidence interval when assessing uncertainty.

Results are provisional until the trial is finalized. Allow the planned attribution and returns follow-up to finish, reconcile both arms consistently, and then finalize. Trial finalization freezes the imported ledger. The report cannot confirm that every qualifying order was imported, that an exposure acknowledgement was received for every rendered placement, or that a return occurred after reconciliation. Findings apply to the consenting, assigned population, store view, and placement in the trial. They measure outcomes by assigned policy across qualifying orders. The report does not identify which recommendation or item caused a purchase or return.
