# Source-relative price bands

Set an optional minimum, maximum or both on a recommendation rule. Enter a percentage of the source product's price. A minimum of `50` and a maximum of `125` let a source priced at 100 recommend products priced from 50 through 125, inclusive. Each bound accepts a value from `0` to `10000` with up to two decimal places. Leave a field blank to omit that bound. A zero price is valid. For a free source, any configured maximum resolves to zero.

## Configure a rule

In **Catalog → Related Product Rules**, enter the values in **Min. Price (%)** and **Max. Price (%)**, save a draft, preview it, then publish the revision. In **Stores → Configuration**, add the values to the corresponding **Recommendation Rules** columns when the store uses configuration rules. An active revision takes precedence over configuration.

Rules still run in order. Use another rule with an explicit band if the same category needs a broader range after a tight band. Rules without a band skip products assigned to a category protected by any banded rule that matches the source. This also applies to products assigned to a second target category. An unbanded rule can still fill positions from unprotected categories. Dropdown fit requirements, stock and catalog eligibility apply to every automatic selection, including pins and purchase-ranked products. Magento's native links stay under their own configuration.

The product page, cart and GraphQL use each source product's Magento indexed minimum price in the current website and customer group. The comparison uses the website's base currency before display conversion and rounding. For a [verified variant selection](Variants.md), use the indexed child minimum. Parent-only requests use the indexed parent minimum. Each eligible cart source supplies its own reference price. Quote quantity, coupons, selected options and cart discounts can change what the shopper pays separately from the indexed price. A band skips a source or candidate whose scoped indexed price is unavailable.

## Preview a revision and compare coverage

Use actual category IDs, attribute codes and SKUs from the selected storefront. Draft import accepts numeric percentages or decimal strings. Export uses normalized decimal strings.

```sh
php bin/magento kramkit:related:policy draft --store=default --label="Matching filters in range" <<'JSON'
{
  "title": "Complete your setup",
  "limit": 4,
  "pins": ["PREFERRED-FILTER"],
  "rules": [
    {"source": "3", "target": "4", "attribute": "filter_fit", "min_price_percent": "50", "max_price_percent": "125"},
    {"source": "3", "target": "5", "attribute": ""}
  ]
}
JSON
php bin/magento kramkit:related:preview MACHINE --store=default --revision=27 --why=PREFERRED-FILTER
php bin/magento kramkit:related:audit --store=default --category=3 --revision=27 --all-summary
```

Replace `27` with the saved draft's revision ID. A preview shows each evaluated band's indexed source price and resolved bounds. Candidate inspection can report `outside_price_band`, `missing_candidate_price` or `protected_price_category`. The audit counts `missing_source_price` when a band cannot run. An empty window reports `no_candidates`; the audit samples the bounded eligible results and does not count every price-filtered product.

## How batches handle different prices

For common options, Magento can load an ordered set of product IDs from the price index for the current website and customer group. Each ID still passes through the scoped product collection. When a partial result cannot fill the original candidate window, selection continues through the existing category and option queries.

For a single-source shelf with a dropdown, a price band, at most four open positions and no pins, guards or purchase ranking, the module can try the first 512 price index rows in the requested ID order. Website, customer group and price bounds still apply. Only a full result from the normal filtered collection can finish this probe. If the prefix misses a sparse option or a different website occupies most of the rows, selection continues with the regular option and category strategy.

For a mixed GraphQL request, standalone products and selected variants share one source collection and stock check. Standalone products must also pass the catalog visibility query. A selected variant cannot make a hidden product eligible on its own.

For a GraphQL request with one eligible source, an unguarded newest or oldest rule with a price band and no purchase ranking can request exactly the open positions. Magento applies the source and manual link exclusions before limiting the result. If the result fills the requested positions but stock checks reject a product, the module retries with the usual eight extra candidates and reuses the inventory results from that request. A shorter SQL result already exhausts the candidates.

A batch can also start with the open positions. Each source retains its own exclusions. A shorter read cannot replace a full diagnostic window.

For newest and oldest rules without purchase ranking, a GraphQL batch normally reuses up to 64 ordered candidates per group. The module looks at prices already loaded for the same fit option. Four different source prices allow immediate reuse. Otherwise, two separate windows are tried before building the shared pool. For bands from 5 to under 20 percentage points, a batch with at least four distinct source prices for the same fit can share up to 160 candidates. Other narrow bands use direct indexed lookups.

For bands from 10 to under 20 percentage points, unguarded lists with at most four open slots can start with 80 candidates. When both bounds are set, there are no pins and the highest matching source price is at most 120% of the lowest, the module can narrow the search further. It reads up to 512 price index rows in the requested ID order and takes up to 64 IDs within the combined price range for the active website and customer group. A source can use this result only if the combined range covers its entire band.

The module checks each source's exact bounds, native links, guards and salability separately. A truncated pool that cannot supply a complete candidate window or fill the shelf triggers an exact lookup. All shared data expires with the batch. To verify a sensitive rule, [check known combinations](Check.md) before publication.

## Verify in a disposable catalog

1. Compare a draft with the sample band against the same rule without a band. Verify both exact endpoints, a product immediately below each lower bound and a product immediately above each upper bound. Try zero, fractional percentages, one-sided ranges, equal bounds and an inverted range. Check special prices and the scoped price index after reindexing.
2. Use a different price for a second website or customer group. Verify the changed range with the matching storefront session and GraphQL token. Switch to a display currency weaker and then stronger than the base currency. The same scope and source should retain its recommendation IDs when only the display currency changes.
3. Compare a parent-only source against its indexed parent minimum, then select a more expensive child and verify its own bounds. Verify a free source and one with no scoped price row. The missing row should skip banded rules, while an unbanded rule can still select from unprotected targets.
4. Pin an out-of-band product and assign it to both a banded target and an unbanded fallback category. Put the unbanded rule before the banded rule, then after it. The pin stays excluded. Repeat with a price-eligible product whose required option does not match, and with a price-eligible product whose website stock is unavailable.
5. Compare the product page, cart and GraphQL for the same eligible source and shopper scope. Account for cart, native link and previously selected product exclusions. Compare guest results to the Admin and CLI previews. Confirm the audit still counts eligible sources even when their price index entries are absent.
