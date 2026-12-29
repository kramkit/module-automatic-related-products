# GraphQL and cart recommendations

## GraphQL

Use the `Store` header to select the Magento store view and query `kramkitRelatedProducts` by SKU.

```graphql
query RelatedProducts($sku: String!) {
  kramkitRelatedProducts(sku: $sku) {
    uid
    sku
    name
    small_image { url }
    price_range { minimum_price { final_price { value currency } } }
  }
}
```

Set `sku` to `MACHINE` when using the [test catalog](Verification.md#test-catalog). The field returns native Magento products in recommendation order, with the active store's rule configuration and product data. An invalid, unknown, disabled, unavailable, or catalog-hidden source returns an empty list, as does a store where recommendations are disabled. The aliases of this field can request up to eight distinct sources in a batch. Use [selected_sku](Variants.md#integrate-a-headless-storefront) to request a particular configurable variant. Each distinct parent and child pair counts as one source. Magento completes aliases for this field in a batch and the query opts out of the GraphQL response cache.

### Verify source lookups after upgrading

For rules using up to two fit dropdowns, Magento loads those values with the source products. For a price band, the query can also read the indexed minimum for the active website and customer group. A missing price leaves the source available for independent rules that have no price band.

With standard product IDs the same query checks for native links. When a product has no links, the module supplies empty related and up-sell lists on that instance unless they are already populated. Magento still runs the link provider. Products with links, unknown link state or a different link field keep the usual lookup.

Test a source with no links, add a related product to the parent and an up-sell to the child, then query the pair again. Both accessories should disappear from the automatic shelf. Remove the links and verify the original order returns. Repeat on a second website and check any custom link providers.

### Verify prices after upgrading

For a collection of at least two simple or virtual recommendations in the current store, requesting `price_range` lets the related product provider load tier prices and catalog rule inputs in batches. Magento calculates the displayed prices. The inputs live only on the products loaded for that request. Configurable and other composite recommendations keep the standard loading path. The same applies to queries that request the deprecated scalar `tier_price`.

Check an all-groups tier, a group discount, a percentage tier, a website-specific rule and a product without a discount. Compare the related products with the same SKUs in the store for both a guest and a signed-in customer. Verify minimum final prices and `price_tiers` after changing a rule and refreshing the relevant index. Stores that customize individual rule lookups should also check their implementation of Magento's bulk `getRulePrices` method.

## Group identical lists

For a headless grid, ask for up to eight SKUs together. The grouped field sends one list of native products per distinct recommendation order. This avoids resolving the same nested product fields repeatedly when multiple sources share the same accessories.

```graphql
query RelatedGroups($skus: [String!]!) {
  kramkitRelatedProductGroups(skus: $skus) {
    source_skus
    items {
      uid
      sku
      name
      price_range { minimum_price { final_price { value currency } } }
    }
  }
}
```

For each returned group, associate its ordered `items` with every SKU in `source_skus`. Group order follows the first occurrence in the input. Duplicate source SKUs occur once. For example, when A and B both recommend X then Y, their group contains two source SKUs and two products. If B has a manual link to X, its automatic recommendations can differ and B receives its own group. The same products in a different order also form a separate group.

After checking the GraphQL response for errors, restore the grid order from the original input. Treat shared product data as read-only.

```js
const bySku = new Map()
for (const { source_skus, items } of data.kramkitRelatedProductGroups) {
  for (const sku of source_skus) bySku.set(sku, items)
}
const rows = skus.map(sku => ({ sku, items: bySku.get(sku) ?? [] }))
```

Use one to eight entries per list. Blank or malformed SKUs and more than eight distinct SKUs across grouped aliases raise an input error. Unknown or unavailable sources remain in an empty group. A disabled store returns empty item lists. The response opts out of public GraphQL caching. Keep the single-SKU field when a separate response per alias is easier for the client.

Each field has its own Magento resolver batch, source limit and selection cache. For a single grid, use one field to avoid loading the sources twice. Reusing a final selection requires the same store, rule, target categories, guards, fit option, price bounds, pins, ranking, exclusions and available slots. Each source keeps its manual links. If a source, manual link or previous pick occurs in the original window, Magento checks that source separately and refills it when the original pool cannot fill the shelf.

For [price bands](PriceBands.md#how-batches-handle-different-prices), several sources can share an ordered pool even when their final recommendations differ. The grouped field still compares the exact ordered result for each source.

## Shopping cart

Enable cart recommendations for the desired store view at `kramkit_related/general/cart_enabled`. The module's main enable setting must also be on. The automatic shelf uses at most the first eight distinct sources in quote order and applies one display limit to the combined results. It excludes products and child items in the current cart, plus manual cross-sells assigned to cart products. With [variant matching](Variants.md) enabled, the selected child of each configurable line supplies its fit values and indexed price. The native manual cross-sell shelf uses its own Magento configuration. The cart page renders the automatic shelf for the current quote without full-page caching.

## Add a recommended product

Turn on **Show Add to Cart Buttons** at the intended scope to offer a native one-item cart form. Both placements use Magento's form key and add URL. The action is available only for salable simple products without options that Magento allows shoppers to buy from a list. The other products link to their detail pages so shoppers can choose a configuration. Quantity requirements, inventory and final cart validation remain with Magento. The switch is off by default.

On the product page, the list is public and independent of the shopper's cart. On the shopping cart page, products already present in the quote are removed from the recommendation pool. Verify this distinction when testing a custom theme.

## Hyvä storefront

Use [selected variants](HyvaVariants.md) to wait for a complete configurable selection. With the switch off, the parent determines the product-page recommendations.

Hyvä Default and Hyvä Default CSP use the `hyva_catalog_product_view` and `hyva_checkout_cart_index` layout handles. The automatic product shelf appears below the main product information. The automatic cart shelf stays within the PHP cart content so that cart updates also refresh the recommendations. Both shelves use a responsive product grid with Magento image, price and product URL rendering.

## Verify both channels

1. In an enabled store view, query `MACHINE` and compare the ordered SKUs with the expected automatic product shelf. Request `uid`, `small_image` and `price_range` to verify native product data. Repeat with aliases requesting different fields for `MACHINE`, plus one alias for an unknown SKU. Request nine distinct SKUs and verify the input error.
2. Test an unavailable, hidden, disabled and unknown source. Test a source assigned only to another website. Expect an empty list for each. Override the limit or exclusions in a second store view and compare responses with the same query in both stores. Repeat a GET request that also queries `products` and check the response has no public cache header.
3. Leave the cart setting off, add `MACHINE` and verify only Magento's manual cross-sells can appear. Enable the cart setting, assign `FIT` as a manual cross-sell for a product in the cart, and verify the native shelf can still show it. Confirm `FIT` is absent from the automatic shelf.
4. Add `SPARE` to the cart and check it is removed from the automatic shelf. Repeat with the configured child of a composite cart item. Compare carts with different items in separate browser sessions to verify quote isolation. Check the catalog links, prices and images on each supported storefront theme.
5. Try an empty cart, a quote with no eligible source products, and a store with recommendations disabled. Confirm the automatic shelf is absent. Verify the shelf stays within the configured limit and every displayed SKU is unique when sources have overlapping recommendations.
6. On Hyvä Default and Hyvä Default CSP, check the automatic shelf on the product and cart pages at mobile and desktop widths. Follow a product link from each shelf. On the cart page, update a line and confirm the automatic shelf refreshes with the cart content and the native cross-sell shelf still renders when eligible.
