# Diagnose recommendations for a configurable variant

Open **Catalog > Related Products Preview** with an Admin role that has the **Preview Related Products** permission. Choose an active store view and enter the configurable parent's SKU in **Source SKU**. Enter the exact child SKU in **Selected Child SKU**. To browse the available choices, first preview the parent with the child field empty, then choose an eligible SKU from the child field's suggestions. Those suggestions follow the current sibling page. You can also type a SKU from any page.

Leave **Revision** empty to use the effective storefront policy. Enter a saved revision from the same store view to test it against the same catalog, price, and inventory indexes. The preview shows the store view, policy revision, recommended products, and rule decisions. Enter a SKU in **Check Candidate SKU** for a specific inclusion or exclusion explanation. Preview works while the storefront block is disabled.

## Compare linked children

The sibling table shows up to 20 linked children assigned to the store website, ordered by product ID. Use **Next Page** to continue and **First Page** to restart. Every page retains the selected variant, candidate, store view, and revision.

- **Website Availability** shows whether the child is eligible, disabled, unavailable for this website stock, or missing a valid configurable selection. Check enabled status, website stock, and configurable attribute assignments. Review the parent notice if the parent is disabled, hidden, or unavailable.
- **Policy Fit Options** shows the supported dropdowns referenced by the selected policy, using the store's option labels when available. Review missing values and differences from the comparison child against the accessories that should fit. Differences are diagnostic signals. The individual variant preview evaluates the full rules.
- **Indexed Price** shows the website’s indexed child minimum price in base currency for the preview customer group. Check the price and price index if the value is missing. A difference from the comparison child can change percentage-based price bands.

An invalid or unavailable variant yields no recommendations and cannot be exported. Check SKU spelling, the store website, and the configurable relationship. A linked child can be individually hidden from the catalog. Previewing a different child uses its own fit and indexed price.

## Export a check case

Use **Download CLI Check Case** after a successful child preview. The downloaded JSON uses the [check command's input format](Check.md). It includes the parent and child SKUs and draft assertions from the observed result. Review them against the intended recommendations before adding the case to a test suite. Repeat for other variants and merge the reviewed case objects into the suite's `cases` array.

Run the command with the same store view and, if specified in Admin, the same revision. For example:

```bash
php bin/magento kramkit:related:check --store=default < related-variant-check.json
php bin/magento kramkit:related:check --store=default --revision=42 < related-variant-check.json
```

Preview and export leave catalog data, storefront settings and policy revisions unchanged.
