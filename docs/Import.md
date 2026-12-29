# Verify a stock import across websites

This command requires the standard Magento Inventory and Stock indexers. Use this read-only check after an inventory import and again after scheduled indexing finishes. Pick a source that should still sell, an accessory that left stock on one website and an alternative that must replace it there. Check another website where the original accessory must stay first.

Save an input file outside the web root. Replace the example store codes, stock IDs and SKUs with your own values. A stock ID identifies a website stock, which can have several inventory sources.

```json
{
  "stores": [
    {
      "store": "default",
      "stock_id": 1,
      "cases": [
        {"label": "Copper remains available", "source_sku": "P-1", "selected_sku": "V-1001",
         "first_sku": "F-999981", "min_count": 4}
      ]
    },
    {
      "store": "west",
      "stock_id": 2,
      "cases": [
        {"label": "West replacement", "source_sku": "P-1", "selected_sku": "V-1001",
         "first_sku": "F-999942", "forbidden_skus": ["F-999981"], "min_count": 4}
      ]
    }
  ]
}
```

```sh
bin/magento kramkit:related:import-check < stock-checks.json
```

Use 1 to 8 distinct active store codes, positive integer stock IDs and 1 to 100 [known-pair cases](Check.md) per store. The whole UTF-8 document must fit in 65,536 bytes. Use unique field names. The command resolves the actual website stock and evaluates the active policy in each store. The expected ID is an assertion and cannot redirect stock reads. Run the command as the Magento filesystem owner in the storefront environment.

- Exit 0 indicates enabled display, matching stocks and passing cases in every store. Both observed inventory index snapshots must be ready and identical.
- Exit 2 indicates an unmet expectation, disabled display, a different stock, an invalid index or scheduled changes awaiting processing or observed during the check. Inspect `before`, `after` and each store's `recommendations.cases`. Wait for the ordinary index workers and retry with the same file.
- Exit 1 indicates invalid input or an execution failure. Check the store codes, inventory configuration and Magento logs.

The snapshots cover `cataloginventory_stock` and `inventory`. Scheduled views must be idle and their latest retained changelog version must be at or below the applied version. A version gap is not a count of affected products. Cleanup can remove older changelog rows. Real-time indexers have no queue watermark. A write can race a check, so keep testing after the writer has finished.

The command neither imports data nor starts reindexing. It checks sampled guest recommendations. Verify price and category indexes separately after catalog changes. Check the served storefront too, especially when full-page caching, additional stock providers or custom product access rules are in use.
