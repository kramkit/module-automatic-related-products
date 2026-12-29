# Local co-purchase signals

For the intended store view, go to **Stores → Configuration → KramKit → Automatic Related Products** and set **Rank by Completed Purchases** to **Yes**. The feature is off by default. **Minimum Shared Orders** defaults to three and has a hard floor of three. Raise it to require more evidence for each pair.

Use the same store code to build the snapshot and inspect its status.

```sh
bin/magento kramkit:related:signals --store=en_us
bin/magento kramkit:related:signals --store=en_us --status
```

Magento cron refreshes active, opted-in store views daily. A concurrent job for the same store reports `busy`. A successful rebuild replaces the snapshot atomically and invalidates tagged product pages. The status command reads snapshot metadata. It reports `disabled`, `missing`, `empty`, `stale`, or `ready`. Recommendations fall back to catalog rules when the snapshot is absent, empty, at least 48 hours old, or built under a different threshold. A page already in full-page cache follows its Magento cache lifetime until invalidated.

## Which purchases count

The refresh considers the latest 5,000 completed, unrefunded orders created in the previous 90 days for that store view. A product must have invoiced quantity, zero refunded and cancelled quantity, and positive base row value after discounts. Paid selections of a child-priced bundle qualify the bundle parent. Configurable variants and bundle children contribute through the parent product. Multiple qualifying lines for the same parent count once per order.

The basket limit is 12 distinct qualifying parent products. Larger baskets are omitted in full. A one-product basket counts toward product popularity and has no pair. The refresh first counts the accepted baskets for each product. A pair cannot reach the minimum if either product falls below it, so those pairs are skipped. Every accepted basket still counts toward the population used for lift, including a basket with no qualifying pair.

## How to read the ranking

- **Orders** is the number of distinct retained baskets containing both products.
- **Confidence** is the share of baskets with the source product that also contain the candidate.
- **Lift** divides confidence by the share of all retained baskets containing the candidate. A lift of 1 indicates equal observed rates. Lift is an association measure.
- **Score** multiplies confidence by `ln(1 + lift)` and the sum of each joint order's recency weight divided by `(orders + 5)`. The recency weight halves after 45 days. The five-order prior dampens small samples.
- The highest 60 candidates per source are retained. Ties use joint order count, then candidate product ID.

Storefront selection still applies the merchant's compatibility and eligibility settings. The aggregate tables hold store and product IDs, counts, scores, the configured support floor, and the build timestamp. Order identifiers are used transiently to form baskets. Customer data and order identifiers stay out of the snapshot, preview, and CLI output. Computation runs inside Magento with no external data transfer.
