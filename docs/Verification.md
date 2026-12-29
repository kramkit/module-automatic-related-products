# Verification guide

Use a disposable installation with synthetic products. Confirm each store's indexes and inventory before testing. Preserve a snapshot of existing manual links for comparison.

## Test catalog

Create active sibling categories for Machines, Filters and Care under the active store root, plus an inactive Retired category. Create a dropdown named Filter fit with code `filter_fit` on both product attribute sets. Provide options 53 mm and 58 mm. Use simple, enabled, catalog-visible, assigned and salable products unless a row says otherwise.

| SKU | Category | Option or special condition |
|---|---|---|
| MACHINE | Machines | 53 mm |
| OTHER | Machines | 58 mm |
| NOFIT | Machines | No option |
| FIT | Filters | 53 mm |
| SPARE | Filters | 53 mm, created after FIT |
| WRONG | Filters | 58 mm |
| BLANK | Filters | No option |
| HAND | Filters | 53 mm, manually related to MACHINE |
| UP | Filters | 53 mm, manually assigned upsell for MACHINE |
| STOP | Filters | 53 mm, add to exclusions |
| HIDDEN | Filters | 53 mm, not individually visible |
| SEARCH | Filters | 53 mm, visible in search only |
| OFF | Filters | 53 mm, disabled |
| EMPTY | Filters | 53 mm, out of stock without backorders |
| BRUSH | Care | No option required |
| TORN | Retired | 53 mm |

Use the [two example rules](../README.md#configure-accessories) with the actual category IDs, followed by `* → Retired` using its numeric ID. Set limit 4 and exclude STOP.

## Expected behavior

1. Preview MACHINE while disabled. Expect SPARE, FIT, BRUSH. Inspect WRONG and check the first rule reports a different option. HAND and UP must have native-link reasons. STOP is excluded. SEARCH and HIDDEN fail catalog visibility. OFF is disabled and EMPTY is unavailable.
2. Preview OTHER and expect WRONG and BRUSH. Preview NOFIT and expect BRUSH alone with a missing source option. Remove the Care rule and verify NOFIT produces no automatic block.
3. Confirm that an unknown dropdown code or a non-dropdown field cannot widen the match. Try a malformed category, a duplicate row, a limit of 13 and an invalid SKU line. Admin must refuse malformed input.
4. Enable with a title containing markup and Unicode. Check escaped text, prices, image links, one URL per selected product and the separate manual links. Open the first product. Repeat on a warm cache. Disable, re-enable and reduce the limit to 1. Check each transition without a manual cache clean.
5. In a second store view, override the limit to 1, exclude SPARE and STOP and leave display disabled. Its preview should select FIT. The first store should retain all three results. Check unknown store, Admin store and unknown product errors.
6. Compare native assignments before and after the run. Test authorized and denied roles separately before release. Confirm the Admin form key and Magento secret URL checks are active. Recheck with compiled dependency injection and the intended page cache backend.

## Regression scenarios for versioned rules

1. Begin with both display switches and purchase signals off. Keep only the two active mappings in the draft. The publisher must reject a target in Retired. Add a new active Outlet category and assign WRONG and BLANK there as well as in Filters. Add an unrestricted Outlet row before the protected Filters row, another generic Filters row after it, and pin WRONG first. On MACHINE and NOFIT, neither WRONG nor BLANK may re-enter through the fallback. Keep the Care results.
2. Follow the [policy workflow](Policies.md). Run an [audit](Audit.md) with a complete-scan requirement and a one-row limit on a larger category. Expect exit status 2 and an incomplete-scan violation. Repeat with a full scan and compare the gained and lost lists. A low-coverage report should fail the requested threshold. A CLI gate affects its caller. It does not automatically prevent publication from a separate Admin request.
3. Publish once. Repeat with an outdated generation and verify that both the live selection and history remain unchanged. Roll back. Schedule a start and an end in UTC. Verify both transitions, including the cached storefront title. Check manual links again.
4. Exercise [purchase ranking](Signals.md) with duplicate items, canceled, refunded, old and zero-value orders, then repeat in another store. The highest-ranked incompatible SKU must be excluded. Test missing and stale snapshots.
5. Follow [channel checks](Channels.md). With quick add enabled, add a recommended filter. Add MACHINE separately. The cart shelf must omit both products, preserve native cross-sells and remove the next recommendation after it is added. Ensure a configurable product and a simple product with optional engraving have detail links.
6. Run the [aggregate report](Experiment.md) with its numeric example. Inspect the two different units. Reject unknown fields, an impossible sum of squares and extra identifiers. A sample-ratio mismatch should suppress intervals.

## Performance regression checks

1. Before upgrading, export a representative audit and record the ordered SKUs and prices for each storefront case. Use a stable test database. Repeat the same checks after compilation.
2. Assign products to overlapping categories. Check newest and oldest order with one distant eligible pin, one ineligible pin and a purchase-ranked candidate. Include a long run of excluded items and a category with no matches.
3. Compare rare and common dropdown values, then exercise a store-level override. Check that changing the required value never expands a strict match.
4. Set more equal-priced products than can fit in the candidate window. Assign different group prices and alternate customer groups. Verify ascending and descending prices with descending ID order for ties.
5. Compare the entire category audit, including gained, lost, reasons and cursors. Include a source whose manual link is another source's first result. Verify that a fresh page observes subsequent inventory changes.

## Concurrent catalog verification

1. Use an isolated database. Confirm exact product, website, price, inventory and category assignment counts before measuring. Warm each worker. Retain the previous package and the expected ordered SKUs, prices, coverage, reasons and pagination cursors.
2. Include 11 overlapping categories, a distant pin, a large exclusion list, a rare global option, a medium-frequency option, a small target sorted by price and an option that exists only outside the target. Compare complete results across versions.
3. Send uncached GraphQL POST requests from four clients. Alternate single sources, eight sources with one shared fit and eight sources with different fits. Validate every field in each response, including missing sources. Record throughput, median, p95, maximum and error count. Repeat with eight clients during controlled stock and price updates. Check that the fixture returns to its original state.
4. With **Reuse Empty Matches in Cart and GraphQL** disabled, confirm that the empty intersection is checked on every request. Enable it on one test store and verify a warm hit and a fresh read after 15 seconds. Verify another store, a different option, an Admin preview and the category audit independently. Restore the original setting.
5. Keep SQL profiling separate from end-to-end HTTP timings. Delay production acceptance until the actual store, inventory topology, customer groups and cache configuration have passed the same checks.

### Single SKU and four selected variants

1. Use a [price band](PriceBands.md#how-batches-handle-different-prices) of 95% to 105% and a limit of four. Pick four different configurable parents with selected children that share a fit option and have different indexed prices within 20% of the cheapest. Include a simple source with the same fit.
2. Save the expected ordered results for each source separately. Request all four parent and child pairs as aliases in one [GraphQL query](Channels.md). Compare each list with its individual result, including minimum final price and currency. Repeat with a manual link on one parent, an up-sell on a different child and the first three matches unavailable on a second stock.
3. Move the only four eligible accessories beyond the first 512 price index rows in the requested order. Repeat with newest and oldest ordering. Verify that an incomplete shared lookup still finds every eligible accessory. Restore the fixture before timing.
4. Measure single sources and four aliases separately. Alternate build order for identical inputs. Repeat at the worker count and at twice that concurrency. Also run a fixed arrival rate and include waiting time from each scheduled arrival. Keep client and worker p99 figures separate and report every repeat, including regressions.

## Fit and publication checks

1. On a stable catalog compare the whole-category summary with every page of the same revision. Include an exact multiple of 100 sources, a final partial page, different proposed limits and a category with no eligible sources. Confirm a newly covered product cannot cancel a newly empty one. Check both CSV and JSON, exit status and the absence of individual source rows from summary output.
2. Assign one accessory to two different sources as a native related product. Add an up-sell and a cross-sell to just one source. Compare each single preview with the Admin comparison, multi-source GraphQL result and cart source selection. Ensure each source retains its own exclusions, replacement order and position count.
3. Use the [optional fit index](FitIndex.md) with empty-result reuse disabled. Compare before and after results on both sides of the 128-row intersection limit. Add the first matching option and the first new assignment separately. Confirm each becomes visible before and after refresh. Remove the last match and check again. Restore the fixture.
4. Measure catalog writes with the subscription disabled and enabled. Check 256 pending changes, then 257. Commit two transactions in reverse version order and refresh between commits. Verify the later commit is still observed. Disable the index, verify Magento's other subscriptions and repeat a normal selection.

## Unit suite

From the root of a Magento development installation that has this module registered and PHPUnit installed, run the following for an app/code install.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php app/code/KramKit/AutomaticRelatedProducts/Test/Unit
```

The suite covers configuration parsing, rule planning, candidate ordering, eligibility diagnostics and unknown inventory responses. It uses doubles for catalog access. Run the separate catalog checks above to verify real collections and rendering.
