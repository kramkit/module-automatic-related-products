# Match a selected configurable variant

A machine comes in two sizes. Its parent belongs to Machines. Its hidden children carry different values of the `filter_fit` dropdown and different indexed prices. Map Machines to Filters and require the same `filter_fit` value. A shopper who chooses the small machine should see only filters for that size in the protected category.

## Choose a channel

| Channel | How to select a variant |
|---|---|
| Luma and [Hyvä product pages](HyvaVariants.md) | Turn on **Enabled** and **Match Selected Variants on Product Pages and in the Cart** under **Stores → Configuration → KramKit → Automatic Related Products**. |
| Shopping cart | Turn on both switches above and **Show in Shopping Cart**. The current quote supplies each selection. |
| Headless storefront | Enable recommendations. Supply the parent and selected child explicitly on the single-list GraphQL field. |
| Admin preview | [Compare siblings](VariantDiagnostics.md), inspect an exact selection and download a check case. |
| Before publication | Run a [known-pair check](Check.md) against the store or a revision, even when display is off. |

The variant switch is off by default. Without it, product pages and the cart use the parent. Explicit Admin, command-line and single-list GraphQL selections work independently of this switch. The grouped query, category audit and trial service still use the original source SKU.

## Integrate a headless storefront

Use the selected child's exact SKU from the storefront's existing configurable data. Send it after all options resolve to a single child. Discard earlier replies when the shopper changes or clears the selection.

```graphql
query Accessories($parent: String!, $child: String!) {
  kramkitRelatedProducts(sku: $parent, selected_sku: $child) {
    sku
    name
    price_range { minimum_price { final_price { value currency } } }
  }
}
```

Omitting `selected_sku` or passing null requests the original parent selection. Pass a non-null variable for a required choice. A supplied empty, unknown, unrelated or unavailable child yields an empty list. A hidden child used as a stand-alone source also yields an empty list. An alias for the parent and one for each of its two variants count as three of eight distinct selections. Duplicate pairs share selection work. Product details are loaded once per distinct recommendation across the batch.

## How a pair is evaluated

1. Load enabled products assigned to this website. Require a catalog-visible configurable parent and a linked simple or virtual child without required custom options. Each variation axis must have a valid global Magento dropdown option on the child. Custom variation storage and third-party option providers require separate integration.
2. Ask Magento for salability in the store's stock for both members of the verified pair. A missing answer rejects the pair. The variant can be hidden individually. Its details are never returned as a substitute for the parent.
3. Use the parent's direct categories and purchase evidence. Read each fit value and the scoped indexed minimum price from the child. A missing fit value cannot borrow the parent's option. A missing price skips price-limited rules. Unrelated rules for other categories can still apply. Use [protected targets](PriceBands.md) for accessories that must always match.
4. Exclude both members and their native related and up-sell links. Keep the store's other exclusions, pins, stock checks and ordering. Each sibling has its own source data and price bounds.

## Verify the customer experience

On a standard Luma page, no automatic list is rendered before a complete choice. Test both dropdowns and swatches. Select the first child, switch quickly to the second and clear the last selection. Confirm that old items disappear immediately and only the latest complete choice can display recommendations. The page contains the public parent ID and a store URL. A read-only same-origin request returns private, non-cacheable HTML. Keep this path outside any shared response cache. A failed request leaves the list hidden.

In the cart, each configurable line must have exactly one active child associated with that line. The first eight distinct sources in quote order share the display limit. Two children of the same parent are separate sources. A full first list may fill the entire shelf. Deleted, ambiguous or unlinked selections cannot fall back to the parent. Products already in the cart remain excluded.

Check a missing option, a disabled child, a child assigned only to another website, a wrong parent, a missing indexed price, a stock change and a linked accessory. Compare the results to the expected ordered SKUs before enabling the switch on a new theme. Deploy static content and refresh layout, configuration, GraphQL and page caches after an upgrade.
