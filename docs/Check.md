# Check recommendation expectations

Use `kramkit:related:check` to verify the ordered recommendations for products that matter to your store. For example, check that a compatible accessory appears first, a manually linked product stays out of the automatic selection, or a seasonal product has no recommendations.

Save a UTF-8 JSON file such as `checks.json`.

```json
{
  "cases": [
    {
      "label": "Camera recommends a compatible battery first",
      "source_sku": "0042",
      "required_skus": ["BATTERY-42", "CHARGER-42"],
      "forbidden_skus": ["MANUAL-KIT-42"],
      "first_sku": "BATTERY-42",
      "min_count": 2
    },
    {
      "label": "Trail jacket in navy recommends the matching hood",
      "source_sku": "TRAIL-JACKET",
      "selected_sku": "TRAIL-JACKET-NAVY-M",
      "first_sku": "TRAIL-HOOD-NAVY"
    },
    {
      "label": "Seasonal display has no recommendations",
      "source_sku": "DISPLAY-2026",
      "expect_empty": true
    }
  ]
}
```

Run the same suite against the store's effective policy and against a saved revision before publication.

```bash
php bin/magento kramkit:related:check --store=default < checks.json
php bin/magento kramkit:related:check --store=default --revision=42 < checks.json
```

The store view must be active. `--store` defaults to `default`. A saved revision must belong to that store view. Both checks use the current store catalog, website inventory and manual related and up-sell exclusions. Checks also run while automatic recommendations are disabled for display. The report records the current display setting in `live_display_enabled`. Running the command leaves product links, store settings and revisions unchanged.

## Input fields

The root object contains a `cases` array with 1 to 100 cases. The entire document can be at most 65,536 bytes. Use unique field names within each object and a unique label for each case. Several cases can use the same source SKU, with the same variant, a different variant, or no variant selection.

| Field | Meaning |
| --- | --- |
| `label` | Required case name of 1 to 120 characters. |
| `source_sku` | Required exact product SKU for the store's eligible source. |
| `selected_sku` | Optional exact SKU of the selected child of the configurable source. Omit this field to check the source before a variant is selected. |
| `required_skus` | All listed product SKUs must appear. |
| `forbidden_skus` | All listed product SKUs must be absent. |
| `first_sku` | This product SKU must be first. |
| `min_count` | At least this many recommendations must appear. Use an integer from 1 to 12. |
| `expect_empty` | Use `true` to require an empty selection. A value of `false` adds no expectation. |

Each case needs at least one expectation. Use arrays of up to 100 distinct strings for `required_skus` and `forbidden_skus`. Match the catalog's SKU spelling and case. Use strings of 1 to 64 characters, including quotes around all-digit SKUs such as `"0042"` to preserve leading zeros. Keep required and forbidden SKUs distinct, and avoid combining `expect_empty: true` with an expectation that requires an item.

## Results and exit status

The command writes a JSON report to standard output when the checks run. `summary` contains `total`, `passed` and `failed` counts. Each case appears in input order with its label, source SKU, ordered `selected_skus`, `passed` status and `failures`. Variant cases also include the requested `selected_sku`. A missing or ineligible source or variant has `selected_skus` set to `null` and always fails, including cases that only forbid a SKU or expect an empty list. An eligible source with an empty selection has `selected_skus` set to `[]`.

| Failure code | Details |
| --- | --- |
| `source_ineligible` | The source is missing, disabled, outside the store website, not visible in its catalog, or unavailable for sale. For variant cases, the selected SKU must also be an eligible child of the configurable source. |
| `required_skus_missing` | `skus` lists the missing required recommendations. |
| `forbidden_skus_selected` | `skus` lists the forbidden recommendations that appeared. |
| `first_sku_mismatch` | `expected` is the requested first SKU. `actual` is the selected first SKU or `null` for an empty selection. |
| `min_count_not_met` | `expected` is the requested minimum. `actual` is the number selected. |
| `expected_empty` | `actual` is the number selected when the case expected zero. |

| Status | Meaning |
| --- | --- |
| `0` | All expectations passed. |
| `1` | The command could not complete the checks. For example, the input is invalid or the store or revision could not be resolved. See standard error. |
| `2` | The checks ran and at least one case failed. Read the JSON report. |

Use [`kramkit:related:audit`](Audit.md) when you need coverage across a whole category. Use `kramkit:related:preview` for the rule and candidate decisions behind an individual selection.
