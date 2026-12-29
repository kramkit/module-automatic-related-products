# Offline holdout evaluation

Use [private trials](Trials.md) to assign visitors to saved revisions on a headless placement and ingest reconciled order contributions. The command below is also available for experiments run elsewhere.

`kramkit:related:experiment` compares an unchanged control experience with a
recommendation treatment, using two aggregate rows from a completed experiment.
It reads the JSON from stdin and writes a JSON report to stdout. The evaluator
does not assign visitors, gather observations, read Magento sales data, or
publish policies.

## Prepare the aggregates

- Use one unit of random assignment per visitor. Assign the arm before any
  treatment exposure and keep it consistent across visits. Keep every eligible
  assigned visitor in the analysis, including visitors who never see or click a
  recommendation.
- Use the same population criteria, time zone, observation window, currency,
  contribution definition, and return follow-up in both arms. Wait for the
  planned observation and return follow-up to finish before calculating totals.
  For the period, give the inclusive start and exclusive end dates.
- Count a visitor as converted once if they placed a qualifying order during
  the observation window. For each converted visitor, total their net
  contribution across all qualifying orders after returns and costs, using a
  consistent accounting definition. A fully refunded order can count as a
  conversion and have zero or negative contribution. Assign zero contribution
  to visitors who did not convert. Sum the visitor totals, then separately sum
  their squares. For example, visitor totals of 10, -4 and 0 yield a sum of 6
  and a squared sum of 116.
- Export the planned treatment share in basis points. A 50% treatment share is
  5000 basis points. Include only the fields shown below. Keep records and
  identifiers out of the input. Apply your organization's handling rules to the
  aggregates and the output.

## Run the report

```bash
bin/magento kramkit:related:experiment <<'JSON'
{
  "currency": "EUR",
  "period": {"start": "2026-08-01", "end": "2026-09-01"},
  "planned_treatment_basis_points": 5000,
  "control": {
    "visitors": 100,
    "converted": 20,
    "net_contribution_sum": 200,
    "net_contribution_squared_sum": 2000
  },
  "treatment": {
    "visitors": 100,
    "converted": 30,
    "net_contribution_sum": 360,
    "net_contribution_squared_sum": 4320
  }
}
JSON
```

The command accepts a single JSON object up to 8192 bytes. Use an uppercase
three-letter currency code, valid calendar dates, integer counts from zero to
one billion per arm, and an integer treatment share from 1 to 9999 basis points.
Conversions cannot exceed visitors. Use finite numeric moments. Nonzero
magnitudes must be between 1e-100 and 1e100. A squared sum must be nonnegative
and consistent with the sum and conversion count. Input errors exit with a
nonzero status and a message on stderr when the command runs in the console.

## Read the report

- Each `absolute_change` is the treatment estimate minus the control estimate.
  Conversion values are fractions, so the example's change of 0.10 is
  10 percentage points. Net contribution values are in the specified currency
  per assigned visitor, so the example's change is EUR 1.60 per visitor.
- `sample_ratio` reports observed arm sizes and checks them against the planned
  split using Pearson's chi-squared statistic for two arms. The flag uses a
  0.001 threshold and requires at least five expected visitors in each arm.
  Investigate a mismatch before interpreting the differences. A split without a
  flag can still have assignment or observation problems.
- The conversion interval uses the Newcombe difference interval based on
  Wilson limits. The contribution interval uses an independent-arm normal
  approximation with estimated visitor-level variances. Both intervals use a
  95% level per metric. Monetary intervals can be unreliable with heavy tails,
  sparse nonzero contributions, or correlated visitor outcomes.
- When either arm has fewer than 30 visitors, the estimates and intervals are
  null. When the sample ratio check flags a mismatch or cannot be evaluated,
  available estimates are descriptive and both intervals are null. The
  contribution interval also requires at least 10 conversions in each arm and
  positive combined estimated variance. `interval_status` gives the reason.

Use the report with a fixed, preplanned analysis and independent visitor-level
assignment. It cannot verify the assignment, outcome measurement, finality
of return adjustments, or distribution assumptions from aggregate totals.
The intervals do not account for repeated looks or multiple comparisons.
The command provides estimates and intervals without a winner or significance
decision.
