# Set up and repair compatibility rules

Open **Catalog → Inventory → Related Products Setup** with **Review and Draft Related Product Rules** permission. Choose an active store view, then choose **Live rules** or a saved revision as the base. Work from your latest draft to set up several category mappings before publication.

## Map an accessory category

1. Choose the directly assigned source category and the category containing suitable accessories. For example, select Coffee Machines as the source and Filters as the target. Leave the target blank to use categories shared by the source and candidate.
2. Click **Find Shared Dropdowns**. The wizard checks the first 24 merchant dropdowns in code order and ranks them by the number of sampled sources with a different salable target sharing an option. Confirm the field defines fit, since attributes like color can also have matching options. A global dropdown keeps fit consistent across store views. SKUs with empty values fail the required match.
3. Click **Review** next to a suggested code or enter a supported code manually and click **Review Proposed Change**. A new mapping goes at the top of the rules. If a generic rule has exactly the chosen source and target, setup adds the dropdown to that row and keeps its position and price band. Review any conflict in the Rules editor.
4. Give the reviewed change a name and click **Save Reviewed Draft**. The Rules editor opens the new revision. Compare live and proposed selections, run the [category audit](Audit.md), and check specific products in **Related Products Preview**. See [policy publication and recovery](Policies.md) for the separate release workflow.

## Use the compatibility worklist

Click **Check Existing Rules** to find unavailable category references, unsupported attributes, missing product options, sample gaps in shared values and matching targets that lack salable inventory. Choose a sample source category for rules marked **Any Source**. Setup checks direct membership under the selected store root. The worklist includes rule numbers, affected sample counts and up to three example SKUs for each data issue.

For a missing value, find the example SKU and attribute code in Catalog and confirm its correct fit against the merchant's product data. For a missing match, check target assignments, eligibility, the source's option ID and the website's stock. If a specific SKU still fails, use the revision and the candidate SKU in **Related Products Preview** to identify the rejecting rule or catalog check.

To repair a broken reference, enter its rule number, keep its valid mapping fields and supply active replacement categories or a supported dropdown where indicated. Review the resulting rule and a sample pair with matching options and a salable target. Setup checks again for a matching pair when you save the draft. An unavailable target that still exists can protect products also assigned to other categories. Resolve that category's status or scope in Catalog before replacing that strict rule.

## Retest known combinations

Collect a short list of verified product pairs after a repair. Include incompatible accessories and at least one source with manual links. Run the [recommendation checks](Check.md) against the draft and use a [category audit](Audit.md) to measure the change across the rest of the category. Review failed cases in Related Products Preview before publishing.

## Scope of the check

The worklist loads up to the first 100 direct assignments per category by product ID, then checks which assigned products are enabled, visible in the catalog and on the selected website. Categories with further assignments are labeled as partial. A matching pair is an example of a shared option and salable stock. The [category comparison](Policies.md) and [category audit](Audit.md) account for the full selection rules, including overlapping guards, display limits, price, exclusions and pins.

The review expires after 30 minutes and a later inspection in the same Admin session replaces it. If the base rules or the proposal have changed, review again. Saving creates a separate draft revision. Product edits, publication and storefront configuration each use their existing Admin workflows.
