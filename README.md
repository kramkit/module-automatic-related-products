# Automatic Related Products

**KramKit_AutomaticRelatedProducts · 0.7.0-beta.8 · Magento Open Source**

Recommend compatible accessories across product pages, shopping carts and GraphQL clients. Merchants can investigate one missing SKU, compare a revision against a whole category, and schedule or undo a rollout. Optional purchase ranking runs locally. The module leaves native Magento product links intact.

This beta targets Magento Open Source with Inventory Management, public catalog visibility and Magento GraphQL. Development checks use Magento Open Source 2.4.9. Match PHP to the installed Magento version and review [dependencies](composer.json), [release notes](CHANGELOG.md) and [verification steps](docs/Verification.md).

| Merchant task | Guide |
|---|---|
| Discover shared dropdowns and repair a broken rule | [Guided setup](docs/Setup.md) |
| Match accessories to the chosen size or finish | [Configurable variants](docs/Variants.md) |
| Diagnose differences between sibling SKUs and export a check | [Admin variant diagnostics](docs/VariantDiagnostics.md) |
| Update recommendations on a Hyvä product page | [Hyvä variants](docs/HyvaVariants.md) |
| Verify a stock import across websites | [Inventory import checks](docs/Import.md) |
| Compare net contribution, refunds and physical returns | [Profitability](docs/Profitability.md) |
| Restrict accessories by source price | [Price bands](docs/PriceBands.md) |
| Require or forbid specific recommendations before publication | [Check known product pairs](docs/Check.md) |
| Compare two policies by contribution per assigned visitor | [Private headless trials](docs/Trials.md) |
| Validate a new PHP-FPM origin before cutover | [Pool verification](docs/Pool.md) |
| Prepare a campaign, review access and roll back | [Policies](docs/Policies.md) |
| Compare coverage and find lost links | [Category audit](docs/Audit.md) |
| Speed up empty matches in large categories | [Optional fit index](docs/FitIndex.md) |
| Rank eligible products by local purchase evidence | [Purchase signals](docs/Signals.md) |
| Display recommendations on a storefront or headless client | [Channels](docs/Channels.md) |
| Evaluate the results of an existing randomized test | [Offline experiment](docs/Experiment.md) |

## Install in an isolated store

Copy the contents of this package into `app/code/KramKit/AutomaticRelatedProducts`. The module root contains `registration.php`. Avoid installing a second copy by Composer. Run the usual deployment steps from the Magento root.

```sh
php bin/magento module:enable KramKit_AutomaticRelatedProducts
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean config layout block_html full_page
```

For an upgrade from 0.5 or 0.6, back up the database and current package, confirm BCMath and cURL are installed, replace the module files and run the same commands. Existing policies retain their prior behavior until price limits are configured. Version 0.7 adds three private trial tables. Run the [pool check](docs/Pool.md) on a store with a known selection. Before downgrading, stop enrollment and preserve trial data, schedules and revisions. Older modules cannot enforce price bands. Restore a compatible database snapshot. Before reverting to 0.5, use the [fit index shutdown procedure](docs/FitIndex.md#disable-and-recover).

When upgrading from an earlier 0.7 beta, back up the database and confirm Magento_ConfigurableProduct, Magento_Csp and Magento_PageCache are enabled. Clear stale generated classes in the new build before bootstrapping Magento. Run the deployment steps above, including `setup:upgrade`. The order ledger gains seven nullable columns. [Legacy settlements](docs/Profitability.md) keep their recorded contribution. Deploy the new JavaScript for each active theme and locale. Refresh GraphQL, block HTML and full-page caches. On Hyvä, [verify both the first and cached product views](docs/HyvaVariants.md#built-in-page-cache-and-csp). Verify `php bin/magento help kramkit:related:import-check` and follow the [pool checks](docs/Pool.md) before admitting traffic.

The main switch, selected variant matching, cart placement, quick add, optional fit index and purchase ranking are off by default on a fresh install. Keep display off while preparing rules. Configure Magento cron for scheduled publication, fit index refresh and purchase ranking. Keep product, category, price and inventory indexes current.

## Configure accessories

1. Open **Stores → Configuration → KramKit → Automatic Related Products**. Select the intended website or store view.
2. Leave **Enabled** at **No**. Set a storefront title or use the translatable default “You might also like”. Set **Product Limit** from 1 to 12. The default is 4. The limit applies to the automatic block only.
3. Enter up to 200 excluded SKUs, one per line, using the catalog spelling. Exclusions apply to candidates. A product can still be the page being viewed.
4. Add up to eight **Recommendation Rules** in priority order. Save the configuration. Each scope inherits or replaces the complete rule table.

| Source Category | Target Category | Matching Attribute Code | Example |
|---|---|---|---|
| 3 | 4 | filter_fit | For a machine, recommend filters that have the same fit option. |
| 3 | 5 | | Fill remaining positions with general cleaning supplies. |

Replace the example IDs with the IDs from **Catalog → Categories**. Use the attribute code from **Stores → Attributes → Product**. Assign the same merchant-created dropdown attribute with integer option IDs to both attribute sets. Matching compares the stored option ID, so translated labels can differ. The current source product must have the value. Child options are not inferred for a parent.

- A source of `*` accepts any source product. A target of `same` uses the product's directly assigned active categories under this store's root. An empty table selects `* → same` without a dropdown constraint. To suppress automatic recommendations entirely, turn off the feature.
- An explicit category ID uses direct product assignments. Its own active flag and location under the store root are checked. Descendants are not expanded. Category ancestry and category permissions are separate concerns.
- A fit rule protects its target from generic rows for the matching source, including earlier rows. A missing or unsupported dropdown blocks that fit rule. A separate care category can still fill positions. A multi-category item must pass every applicable fit requirement.
- Magento filters by store, enabled status, catalog visibility, category and required option. The source, native related and upsell assignments, excluded SKUs and earlier selections are omitted. Website stock must report the SKU as salable. Backorders and inventory configuration can affect that answer.
- The default order is descending product ID. Within each rule, eligible pins and optional purchase signals take priority. The final salability and compatibility check covers at most the remaining positions plus eight candidates. The order is deterministic for the same catalog and configuration. A window full of unavailable products can leave the block short even if older products are available.

## Preview and enable

Open **Catalog → Inventory → Related Products Preview**. Choose an active store view, enter the source SKU and optionally the SKU to investigate. Leave **Revision** blank for live settings or enter a saved revision number. Click **Preview Products**. Check the selected order, skipped rules and candidate reasons. The preview reads saved settings and ignores only the display switch. It does not check whether the source URL itself is accessible to a particular shopper. Use the preview permission only for staff authorized to inspect product data across the store views.

To reproduce the selection from a terminal, substitute your store code and catalog SKUs.

```sh
php bin/magento kramkit:related:preview MACHINE --store=default --why=WRONG
```

The command returns JSON with `enabled`, `selected`, `steps` and an optional `candidate`. Each evaluated row lists its sampled decisions. For example, `option_mismatch` identifies a different or missing dropdown option. Invalid stores and unknown SKUs return an error status.

For a SKU outside the original sample, the diagnostic checks that ID against the current scoped collection. `filtered_by_catalog` means the collection rejected it. `incompatible` identifies another required fit rule. `eligible_beyond_window` indicates that the SKU passes the catalog and fit checks but was absent from a full sample. `unsampled_candidate` means it passes a fresh check despite being absent from a sample with room left. Check for concurrent catalog updates. Website salability is reported separately. These codes replace the earlier combined reason `outside_window_or_filtered_by_catalog`.

Run a [whole-category check](docs/Audit.md) before publishing a saved revision. This example requires every previously covered source to keep at least one automatic recommendation and at least 80% of all proposed positions to be filled.

```sh
php bin/magento kramkit:related:audit --store=default --category=12 --revision=27 --all-summary --max-newly-empty=0 --min-fill-rate=80
```

For a new campaign, open **Catalog → Inventory → Related Product Rules**, save a named revision, compare a source category and publish the saved revision. Turn **Enabled** to **Yes** and save. Visit the product in the same store view. On Luma, the automatic list follows the native related block in `content.aside`. Hyvä uses dedicated layout handles. To add a second placement, enable **Show in Shopping Cart**. It links to the product so shoppers can choose options there. If nothing qualifies, the entire automatic block disappears.

Enable **Show Add to Cart Buttons** to allow direct purchases of eligible simple products without options. Products requiring a choice still open their detail pages. See [shopping cart behavior](docs/Channels.md#add-a-recommended-product).

## Operations and limits

- The configuration and preview permissions are `KramKit_AutomaticRelatedProducts::config` and `KramKit_AutomaticRelatedProducts::preview`. Assign them separately. No public diagnostic endpoint is installed.
- The module tags product pages, including empty results, and invalidates its tag after an Admin setting changes. A change can refresh pages in other store views. Direct configuration imports and changes to previously unseen products may require a full-page cache clean after reindexing. Existing cached pages are snapshots. Always verify stock and price at purchase.
- For ID sorts the module merges up to 64 direct categories in groups of eight. A sparse global dropdown can supply an ordered set of candidates. Store-specific and custom attribute storage use the normal Magento filters. Price sorts use Magento's website and customer group, resolve ties by descending product ID and can sort the complete set of a small category or rare option.
- Product pages, cart and GraphQL check inventory for the remaining positions and refill from the same candidate window. Preview and audit evaluate the whole window for explanations. GraphQL aliases can reuse equivalent selections within a resolver batch. For grids that frequently recommend the same accessories, use [grouped lists](docs/Channels.md#group-identical-lists) to request native product details once per distinct list.
- **Reuse Empty Matches in Cart and GraphQL** is off by default. On catalogs with frequent empty matches, it lets those two placements reuse a confirmed absence of a category and global option combination for 15 seconds in Magento's block cache. A newly matching product may appear up to 15 seconds later. Leave it off for immediate changes. Product pages, preview and audit bypass this cache. It stores no products, prices, stock or customer information.
- Magento still filters every window for eligibility. Pins and purchase evidence participate in the first probe, even for distant products. When a shortcut cannot establish the full window it falls back to the complete filtered collection. Keep the native indexes current and profile broad or heavily excluded rules on your own data.
- This beta targets publicly visible catalogs. Custom eligibility rules, restricted catalogs, group-specific access, custom variant storage, non-default stocks, Adobe Commerce, Varnish and sustained production loads need independent acceptance. Keep the feature off where additional access policies are required. Dynamic recommendations from other extensions can overlap.
- Standard placements do not track visits or assign experiments. Private trials require a merchant backend, explicit consent and settlement imports. The separate offline evaluation command consumes externally prepared totals. The module does not change selling prices or apply discounts.
- Disable display for immediate rollback and check each overriding scope. Cancel schedules before uninstalling. Back up the database before disabling the module or changing schema. Disabling a declarative-schema module and running setup can remove its tables. Preserve any required history first. Native assignments remain separate.

[MIT license](LICENSE)
