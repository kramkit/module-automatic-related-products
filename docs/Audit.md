# Category recommendation audit

Run the audit from the Magento root. Pass an active store view code and an active category ID below its root. The audit includes enabled, catalog-visible products assigned directly to the category and to the store view's website. It uses the store view's product attributes and website inventory. Sources appear in ascending product ID order.

```sh
php bin/magento kramkit:related:audit --store=default --category=12
php bin/magento kramkit:related:audit --store=default --category=12 --revision=27 --format=csv > related-audit.csv
```

Use the first command to measure coverage of current rules. Add `--revision` with a saved revision from the selected store view to see what it would change. The audit uses the storefront recommender in preview mode, so you can run it before enabling the block. The report includes the current display flag.

## Read the results

- `summary` counts the sources evaluated, the covered and uncovered sources on each side, the sources whose ordered recommendations changed, and total recommendations gained and lost across the evaluated sources. A source is covered when the recommender selects at least one product. A change in order counts as a changed source.
- Each row shows the source SKU, ordered `before` and `after` recommendations, and the individual `gained` and `lost` SKUs. With current rules only, both lists show the current selection and the change lists are empty.
- `reasons` reports rule status and sampled candidate decisions, such as `before:rule:1:missing_source_option` or `after:rule:2:selected`. `summary.reason_counts` counts each reason once per source and rule. Use `selected` to identify rules that supplied products, and `source_mismatch`, `missing_source_option`, `no_candidates`, and `not_salable` to investigate gaps. In current-rules mode, reasons use the `before` prefix.
- `window_full` means the recommender reached its candidate sample size for a rule. Catalog changes, indexing and inventory can affect results between runs.

JSON is the default format. In CSV, the `summary` record contains JSON with the report metadata and counts in the `report` column. Each following `product` record contains a source. The recommendation, gain, loss and reason columns contain JSON arrays to preserve order and punctuation within SKUs. A leading apostrophe protects formula-like source SKUs in spreadsheets. Use JSON for the original SKU text.

## Continue a category scan

The default is 100 sources per run. Set `--limit` from 1 to 500. When `next_after` is a number, use it as `--after` with the same store, category and revision. When `next_after` is null, the scan has reached the end. `complete` means the current report covers the entire category from its first eligible source. Each paginated report's counts describe its own rows.

```sh
php bin/magento kramkit:related:audit --store=default --category=12 --revision=27 --limit=500
php bin/magento kramkit:related:audit --store=default --category=12 --revision=27 --limit=500 --after=742
```

Use the returned cursor in place of `742`. Keep catalog assignments, indexes, stock, and live rules stable during the scan so successive reports measure the same conditions.

## Summarize the entire category

Use `--all-summary` to evaluate all eligible sources, including categories with more than 500 sources. The audit retains the totals as it moves through pages of up to 100 sources. Supply `--all-summary` without `--after` or `--limit`.

```sh
php bin/magento kramkit:related:audit --store=default --category=12 --revision=27 --all-summary
```

The report has `summary_only` and `complete` set to true, `limit` and `next_after` set to null, and an empty JSON `rows` array. CSV includes the header and one `summary` record. Run a paginated audit to inspect individual source SKUs and recommendations.

The whole-category `summary` includes `before_slots_filled`, `after_slots_filled` and the corresponding `before_slots_total` and `after_slots_total`. Each total multiplies the number of sources by that policy's configured recommendation limit. The fill rates divide filled slots by total slots and express the result as a percentage. Fill rates are null for an empty category. A source with one recommendation can contribute to coverage while leaving slots open and lowering the fill rate.

`newly_empty` counts sources that lose their last automatic recommendation. `newly_covered` counts previously empty sources that gain at least one. A flat overall coverage rate can hide changes in both groups. For example, 20 sources gaining recommendations and 20 losing their entire selection leave the coverage rate unchanged.

## Apply prepublication checks

Add one or more quality gates to make the audit exit with status 2 when a check fails. The full report still goes to standard output. JSON includes a `quality_gates` object, and CSV includes the same object in the summary record's `report` column. Each violation contains a code, the expected value and the observed value. Invalid arguments produce a command error.

```sh
php bin/magento kramkit:related:audit --store=default --category=12 --revision=27 --all-summary \
  --min-coverage=95.5 --min-fill-rate=80 --max-newly-empty=0 --require-complete > related-audit.json
```

- `--min-coverage` accepts a whole or decimal percentage from 0 to 100. Coverage is the share of evaluated sources with at least one recommendation under the candidate revision, or the current rules when no revision is supplied. The comparison uses the coverage rate before display rounding.
- `--min-fill-rate` accepts a whole or decimal percentage from 0 to 100 with `--all-summary`. The gate compares the after fill rate before rounding and reports `fill_rate_below_minimum` when the threshold is missed.
- `--max-lost` accepts a non-negative integer. Each removed recommendation counts once per source, and added recommendations leave that count unchanged. Supply a revision to measure losses against the current rules.
- `--max-newly-empty` accepts a non-negative integer with `--all-summary` and `--revision`. Use zero to fail if any previously covered source loses all automatic recommendations. The violation code is `newly_empty_above_maximum`.
- `--require-complete` requires a scan from the first eligible source through the end of the category in one report. A nonzero cursor or another page waiting makes this check fail.

When any gate is active, zero evaluated sources produce an `empty_population` violation and a null coverage rate.

With a cursor or a truncated report, passing the coverage and loss gates applies to the evaluated slice. Use `--all-summary` to apply these gates to the whole category in one command.

## Scope of reused results

Multiple sources share a Magento link query for manual related and up-sell exclusions. If Magento rejects the batch, for example when two sources link to the same item, each source uses its native link loaders. A failed individual lookup stops the operation.

One comparison page can reuse up to 16 candidate windows. Their keys include the store, the matching step, priority order, exclusions and requested size. If a source, manual link or earlier result occurs in a shared window, the audit loads a fresh filtered window for that source. It also reads each SKU's salability once per store in that page. The CLI processes at most 100 sources per internal page and Admin compares up to 20. A new page starts with empty lookup tables. No storefront request reads the audit's observations.

For reproducible comparisons use a stable catalog, website stock and customer group. A single SKU inspection after inventory changes can legitimately differ from a previous audit.
