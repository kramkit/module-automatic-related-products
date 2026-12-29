# Preview, publish and recover a store policy

## Set up access

Under **System → Permissions → User Roles**, grant **Review and Draft Related Product Rules** to catalog editors. Grant **Publish Related Product Rules** as well to the people who can change live selection. **Preview Related Products** allows single-product inspection. **Automatic Related Products Configuration** controls the underlying defaults and feature switches. Restrict these permissions to staff allowed to inspect the catalog and aggregate purchase evidence across store views. A CLI operator has direct application access.

Open **Catalog → Inventory → Related Product Rules**. Loading another store view or opening another revision discards unsaved edits. Check the store code and current generation before proceeding.

1. Load the live rules or open an existing revision. Choose category IDs by path. The picker lists up to 1,000 active categories in the store root and 500 custom integer dropdowns. You can enter IDs and attribute codes directly.
2. Fill rules from top to bottom. Use a required dropdown for parts that must fit. A generic rule cannot select products assigned to a protected category, even when an item belongs to another category too. A strict rule must satisfy the other applicable fit requirements. Omitted or unsupported source values fail closed. Leave unused rows empty.
3. Enter up to 20 pins in preferred order and up to 200 excluded SKUs. A pin works within its matching rule. It cannot bypass a rule, inventory, visibility, exclusions or native links. Eligible pins come first, followed by any purchase signals and the fallback sort. Price sorts use the storefront product collection and the product ID resolves ties.
4. Give the draft a name and click **Save New Draft**. Each save creates a separate store-specific revision. A draft does not enable the storefront. To check a single product, enter the saved revision number in **Related Products Preview**.
5. Choose a source category and click **Compare**. The page shows up to 20 eligible sources, including their live and proposed SKUs in display order. Gained and lost link counts refer to this page. A reorder can change a page without adding or losing a link. Use the [category audit](Audit.md) for larger reports.
6. Publish the saved revision or schedule its activation. A selected revision replaces the title, limit, rules, pins, exclusions and sort for this store view. The enable switch, cart switch and signal settings still use normal Magento configuration inheritance. Editing configuration defaults will not modify a published revision.

The comparison panel reports the number of products covered and positions filled on the current page. It uses the saved limits on each side. A warning highlights products losing their entire selection. Expand **Check the entire category from the CLI** to copy a command using the selected store, category and revision. Use the [audit thresholds](Audit.md) in a deployment check when a partial sample is insufficient. These checks report risk and do not change publication permissions.

## Scheduling and recovery

Schedule a future start using UTC. An optional later end time restores the prior selection. A minute-level Magento cron job checks pending windows. If a window has already ended when cron resumes, it is skipped. If the store, target categories or required attributes have become unavailable, a queued revision cannot activate. Check Magento logs, fix the catalog or cancel the schedule. A failed validation can be retried by the next cron run while the window remains open.

Each store supports one scheduled change. Canceling a pending start leaves the prior rules live. Canceling a running window leaves the active revision in place and removes its planned end. Cancel a schedule in Admin before another change. An immediate CLI publish, rollback or return to configuration clears the schedule.

Use **Restore** for the last selection or open an older saved revision and publish it. The selector lists the last 100 revisions and history shows 30 changes. Revision zero means the effective store configuration, including later edits to inherited defaults. Returning to configuration restores inheritance. A store row lock and generation check reject stale operations. Refresh and compare again after a conflict.

If recommendations should disappear immediately, disable **Enabled** at the relevant scope. Check overrides and refresh page caches as needed. This leaves the revision history and manual product links intact.

## Reproduce the workflow from a terminal

Replace the example IDs, generation and dates with current values for the target store. Run the commands separately and inspect each result.

```sh
php bin/magento kramkit:related:policy list --store=default
php bin/magento kramkit:related:policy export --store=default > live.json
php bin/magento kramkit:related:policy draft --store=default --label="Compatible filters" <<'JSON'
{
  "title": "Complete your setup",
  "limit": 4,
  "order": "newest",
  "pins": ["FIT"],
  "excluded_skus": ["STOP"],
  "rules": [
    {"source": "3", "target": "4", "attribute": "filter_fit"},
    {"source": "3", "target": "5", "attribute": ""}
  ]
}
JSON
php bin/magento kramkit:related:policy export --store=default --revision=1
php bin/magento kramkit:related:preview MACHINE --store=default --revision=1 --why=WRONG
php bin/magento kramkit:related:audit --store=default --category=3 --revision=1
php bin/magento kramkit:related:policy publish --store=default --revision=1 --generation=0
php bin/magento kramkit:related:policy rollback --store=default --generation=1
php bin/magento kramkit:related:policy schedule --store=default --revision=1 --generation=2 \
  --start=2030-01-01T08:00 --end=2030-01-02T08:00
php bin/magento kramkit:related:policy cancel --store=default --generation=3
```

Use `inherit` with the current generation to return to configuration when a revision is active. The allowed sort values are `newest`, `oldest`, `price_asc` and `price_desc`. The draft input limit is 128 KiB. Category IDs and options belong to the destination catalog. Verify mappings and availability again before importing into a different installation.
