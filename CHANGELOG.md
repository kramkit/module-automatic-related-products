# Release notes

## 0.7.0-beta.8

- Add checks for [session cleanup in PHP-FPM](docs/Pool.md#check-session-cleanup-when-p99-jumps) and for [single and four-variant GraphQL requests](docs/Verification.md#single-sku-and-four-selected-variants).
- Load up to two fit dropdowns and the scoped source price with the [storefront source query](docs/Channels.md#verify-source-lookups-after-upgrading). Skip empty native link collections when Magento's link table confirms the product has no links.
- Use a bounded price index lookup for [short shelves with nearby prices](docs/PriceBands.md#how-batches-handle-different-prices). Verify the entire requested band, exclusions and stock for each source before accepting a shared result.

This beta adds no schema or configuration changes. Follow the [upgrade steps](README.md#install-in-an-isolated-store) and verify prices and manual exclusions in each store.

## 0.7.0-beta.7

- Preserve Magento-approved inline script hashes with the built-in page cache entry for [Hyvä variant shelves](docs/HyvaVariants.md#built-in-page-cache-and-csp). Regenerate the page when the saved approvals cannot be reused. Keep Magento in charge of rendering CSP.
- Start eligible single-source [GraphQL price-band selections](docs/PriceBands.md#how-batches-handle-different-prices) with the number of open positions. Reuse inventory checks when a larger candidate set is needed.
- Use the native related and up-sell link query for a single source as well as batches. Keep the original product getters and the cart's separate cross-sell exclusions.

This beta adds Magento_Csp and Magento_PageCache dependencies. Recompile dependency injection and clean configuration, layout, block HTML and full-page caches during the [upgrade](README.md#install-in-an-isolated-store).

## 0.7.0-beta.6

- Reduce the candidate set for short, unguarded [GraphQL](docs/Channels.md) lists that share a fit and use distinct price bands. Recheck exclusions and salability for each source. Fall back to an exact read when a truncated set cannot fill the shelf.
- Batch tier and catalog rule inputs for eligible related product collections with `price_range`. Magento still calculates final prices. Recompile dependency injection on upgrade. This release declares the Magento Customer and CatalogRule modules as dependencies.
- Extend [Hyvä](docs/HyvaVariants.md) regression coverage to out-of-order responses and response bodies, late failures, clearing a choice and returning to the original variant.

## 0.7.0-beta.5

- Resolve regular SKUs and selected children in one request-scoped batch. Retain catalog visibility for standalone products and reuse stock, manual links and source prices. Read fewer indexed IDs first for dense price bands and expand incomplete results.
- Compare [sibling fit and price](docs/VariantDiagnostics.md) in Admin, explain a missing accessory and download a repeatable check for a valid selection.
- Update the shelf on a complete choice in [Hyvä Default and Default CSP](docs/HyvaVariants.md). Clear stale results when the choice changes.
- [Verify inventory imports](docs/Import.md) across store views and website stocks, including pending scheduled inventory updates.
- [Reconcile contribution and returns](docs/Profitability.md) by assignment cohort. Distinguish refunds from physical returns and disclose missing settlement details.

Run `setup:upgrade` for the seven nullable ledger columns, recompile, deploy static content and refresh caches. See the [upgrade steps](README.md#install-in-an-isolated-store).

## 0.7.0-beta.4

- Match [selected configurable variants](docs/Variants.md) on standard Luma product pages and in cart recommendations. The store switch is off by default.
- Supply an optional child SKU in GraphQL and [known-pair checks](docs/Check.md). Preserve the parent's categories and the manual exclusions of both members. Validate the relationship and variation options before asking Magento for stock.
- Share a bounded list for [narrow price bands](docs/PriceBands.md#how-batches-handle-different-prices) when several prices use the same fit. Keep exact lookups for incomplete results.

This upgrade requires Magento_ConfigurableProduct. There is no new database table. Recompile, deploy static content, clean caches and verify the intended storefront theme using the [installation guide](README.md#install-in-an-isolated-store).

## 0.7.0-beta.3

- [Check known product pairs](docs/Check.md) against live rules or a saved revision. The new read-only command verifies required, forbidden and first recommendations, minimum counts and deliberately empty shelves.
- Filter the active website and customer group price index before loading Magento products for price-limited rules. Use the same inclusive bounds for ID order, price order and price ties.
- Reuse a bounded candidate list for repeated fit options with different source prices. Each source keeps its own price limits, manual exclusions and stock checks. Incomplete selections still get an exact lookup.
- Skip an additional lookup when a source-specific exclusion leaves enough eligible items to fill all positions.

No database schema changes are required from beta.2. Refresh configuration before dependency compilation and verify the new command as described in the [installation guide](README.md#install-in-an-isolated-store).

## 0.7.0-beta.2

- Reuse an eligible selection within a GraphQL batch when all selection inputs agree and no source-specific exclusion touches the candidate window. A conflicting source still gets its own refill.
- Query multiple sources with [grouped GraphQL recommendations](docs/Channels.md) to resolve identical ordered product lists and nested product fields once. The existing single-SKU field and its response shape remain available.
- The [pool guide](docs/Pool.md) now covers a PHP-FPM runtime-cache crash during startup. Use a supported PHP patch with the upstream fix and matching dependencies.

For an upgrade from beta.1, recompile dependency injection, refresh the Magento configuration and GraphQL caches, then verify the replacement PHP-FPM pool. There is no database schema change in this update.

## 0.7.0-beta.1

Upgrade the schema, compile dependency injection, deploy Admin assets and clean caches. Add BCMath and cURL to both CLI and PHP-FPM. Review [installation and rollback](README.md) before changing versions.

- [Guided setup](docs/Setup.md) ranks shared dropdowns from bounded samples. A compatibility worklist shows affected SKUs and supports reviewed draft repairs without changing catalog data.
- [Price bands](docs/PriceBands.md) use the website and customer group's indexed minimum price. Pins and generic fallbacks respect the limits. Category audits reuse ordered candidates across price ranges and repeat the exact query when the shared list is insufficient.
- [Private trials](docs/Trials.md) compare two saved revisions on a merchant's headless placement. Record consented allocations, exposures and versioned contribution after returns. Enrollment needs an explicit trial and a server-side credential.
- GraphQL defers display attributes, tax and URL hydration until final product loading. The optional fit index checks size and coverage in one round trip. A possible absence still requires a current queue and coverage check.
- [Pool verification](docs/Pool.md) checks both a missing SKU and a known result before routing shoppers to a new origin.

## 0.6.0-beta.1

Adds one declarative table. Run setup upgrade, compile generated code, deploy the Admin assets and clean caches. The optional [fit index](docs/FitIndex.md) remains inactive until explicitly built. Disable it before uninstalling or rolling back the module.

- Review coverage and filled positions for a comparison page in Admin. A warning identifies proposals that leave previously covered products empty.
- Batch native related and up-sell exclusions for category audits, multi-product GraphQL requests and cart sources.
- Audit an entire category with `--all-summary`. Apply `--min-fill-rate` and `--max-newly-empty` without merging partial reports.
- Explain catalog rejection separately from a full sample for an inspected SKU. Fix the reason shown for a protected category. Update consumers of the old combined reason using the [diagnostic guide](README.md).
- Check indexed global dropdown combinations, including a bounded set of pending changes. Keep live selection for unknown coverage. Reuse complete small intersections even when the category and option are both common.

## 0.5.0-beta.3

Performance update for large catalogs and concurrent GraphQL requests. Rebuild dependency injection and clear the configuration, block and page caches on upgrade. No schema migration is required.

- Merge overlapping category ranges in groups of eight, up to 64 categories. Check sparse dropdowns in product order, detect empty intersections and narrow large price windows before loading the product collection.
- Check salability for open positions, then refill in the original order. Keep full candidate explanations for preview and audit.
- Share eligible lookups within a GraphQL batch. Preserve native link exclusions, inventory checks and alias-specific fields.
- Optionally reuse empty matches in cart and GraphQL for 15 seconds. This setting is disabled by default.

## 0.5.0-beta.2

Performance update for the existing rules and storefront placements. Rebuild generated code and clear Magento caches on upgrade. No data migration or new feature switch is required.

- Seek ordered product IDs across overlapping direct categories. Use the smaller option set for rare global dropdowns on standard storage.
- Read a scoped price range before loading the Magento collection. Preserve pins, purchase priority, price ties and the complete-query fallback.
- Limit cart and GraphQL source attributes to fields needed for matching and load category assignments in batches.
- Reuse compatible candidate windows, category lookups and inventory observations within one audit page. Refill a window when an omitted product would change it.
- Count purchase pairs only for products meeting the store support threshold. All accepted baskets still contribute to the sample size.

## 0.5.0-beta.1

Local prerelease for isolated acceptance. Run setup upgrade, compilation, static deployment and cache refresh. Back up the database before changing module status.

- Save named revisions, compare category impact, schedule UTC windows, audit changes and restore previous rules. Drafting and publishing have separate permissions. Publication checks the observed generation.
- Protect fit requirements from broad fallback rows and multi-category assignments. Check older configurations for intentionally changed results.
- Pin eligible SKUs and select the fallback order. Use a bounded leading ID range for single-category ID sorts, with a full query when the range is insufficient.
- Add optional local co-purchase ranking, a separate cart shelf, direct add-to-cart forms, Hyvä layouts, a native GraphQL query and an offline aggregate experiment report.
- Set optional coverage, lost-link and complete-scan thresholds on the audit command. A failed threshold returns status 2 with the full JSON or CSV report.
- Keep existing configuration as the fallback. The new cart and order-ranking switches are opt-in. Five new tables and two scheduled jobs support the features.

## 0.1.0-alpha.1

Initial local development build for Magento Open Source.

- Configure ordered category mappings, shared dropdown options, SKU exclusions, titles and limits by store view.
- Render an additional product-page list with Magento product links, images and prices. Keep manual associations intact.
- Preview a source and an optional candidate in Admin or with `kramkit:related:preview`, including when the storefront is disabled.
- Use website inventory checks and page cache tags. The candidate window is bounded and a rule can underfill.
- No production qualification or public registry release. See the [verification guide](docs/Verification.md).
