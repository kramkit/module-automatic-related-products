# Optional fit index

Use this on public catalogs where large target categories often have **no product** with the required dropdown option. For example, a filter category can contain hundreds of thousands of products but have no filter for a particular machine fitting. The module can prove that absence before loading a product collection. Measure the common case and catalog write cost before enabling it.

The index is off by default. It covers direct category assignments and one to eight selected merchant-created global dropdown attributes using standard integer storage and entity IDs. Website or store-specific attributes, custom storage and staged entities use Magento's live selection. Index coverage spans the installation. Every website and store still applies its own catalog, eligibility, priority, price and inventory checks to candidates.

## Enable and inspect

Install the current package and run `setup:upgrade` first. Test on a representative staging database. The first build uses Magento's materialized view subscriptions for `catalog_category_product` and `catalog_product_entity_int`. Magento creates a private change table and updates shared database triggers. Plan the initial subscription and final unsubscription for a maintenance window without other schema changes, imports or indexer mode changes. The deployment account needs the permissions Magento uses for scheduled indexing.

```sh
php bin/magento kramkit:related:fit-index --status
php bin/magento kramkit:related:fit-index --build=filter_fit
php bin/magento kramkit:related:fit-index --refresh
php bin/magento kramkit:related:fit-index --status
```

Supply a comma-separated list to replace the complete set, for example `--build=filter_fit,connector_type`. Validation runs before replacement. The base scan reads up to 5,000 product IDs at a time. Previous coverage markers are removed before the scan. A completed scan writes its markers last. During the build, live selection remains available.

| State | Meaning and action |
|---|---|
| `disabled` | No subscription is active. Run a build only if the extra catalog writes are justified. |
| `ready` | The selected attribute IDs have coverage and no pending changes were visible at the status check. |
| `pending` | Catalog changes are waiting. Let the minute cron run or invoke `--refresh` repeatedly. |
| `busy` | Another build, refresh or shutdown holds the module lock. Retry after it completes. |
| `rebuild_required` | A subscription has no complete coverage markers. Review the failed build and repeat it or disable the index. |
| `unavailable` | Magento reports a non-idle view. Inspect its status before resuming updates. |

## Correctness and operating cost

- The table records possible category, attribute and option combinations. It contains no prices, inventory, shopper data or product lists. A possible match always goes through Magento. The index alone can only return an empty result.
- The module records changes through a dedicated Magento view. A lookup checks the coverage marker, view state, existing pairs and up to 256 pending change rows together. It checks the current values of pending products directly. A larger queue returns the lookup to live selection. A deleted assignment can leave a conservative positive entry until the next full build. This can slow a lookup but cannot make a product eligible.
- The minute cron and `--refresh` each process at most 20 batches of 1,000 changes. Only the exact version IDs read in a successful batch are removed. A later commit with an earlier version number remains visible. Refreshes are idempotent and share a lock with builds and shutdown.
- Changes to other integer attributes also create queue entries. Monitor queue state, writer latency, database size and the duration of builds. After large removals, consider rebuilding to discard obsolete positive entries.
- Keep Magento's triggers and changelog intact. Before replacing tables, bypassing triggers, restoring only part of a backup or changing index subscriptions outside Magento, disable the feature and rebuild from the resulting catalog. The index cannot detect out-of-band changes that bypass change capture.
- The separate **Reuse Empty Matches in Cart and GraphQL** switch can delay a newly created match for up to 15 seconds. Keep it off when testing immediate visibility. Existing full-page cache entries follow the normal store cache policy.

## Disable and recover

```sh
php bin/magento kramkit:related:fit-index --disable
php bin/magento kramkit:related:fit-index --status
```

Confirm `disabled` before removing the module or rolling back to a version without the view. This clears the module's coverage and asks Magento to remove its subscription. Do not remove shared triggers manually. Check the normal catalog indexers and a representative SKU after the change. A failed build with no coverage markers uses the live path. Correct the cause and rebuild or unsubscribe to stop queue writes.
