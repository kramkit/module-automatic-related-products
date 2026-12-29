# Private recommendation trials

A trial compares two immutable recommendation policy revisions in one Magento store view. This workflow is opt-in and is intended for a headless product detail page with a merchant-operated backend. Creating a trial has no effect on the standard Magento storefront, published policies, GraphQL recommendations, or cart recommendations. The integration calls the trial route for the selected placement.

## Configure enrollment

1. Save the current recommendation policy as the control revision and the proposed policy as a separate treatment revision in the same store. Enable the recommendation module for that store.
2. Decide the eligibility rules for the placement, enrollment dates, attribution window, treatment share, minimum useful contribution change, and ledger reconciliation date before enrollment. Apply the same placement and eligibility rules for both arms. Use one trial per placement during this window.
3. Create the trial. Dates use UTC, and the end date is exclusive. Enrollment can run for up to 90 days. Attribution can run for 1–30 days from each visitor's assignment.

```bash
bin/magento kramkit:related:trial create \
  --store=default --control=12 --treatment=13 \
  --start=2027-01-10 --end=2027-02-10 \
  --treatment-bps=5000 --attribution-days=7
```

The command outputs the trial ID and a backend key once. Save them in the headless backend's secret configuration. Limit shell and standard-output access on the Magento host. If the key is lost or exposed, stop that trial and use a new one for subsequent enrollment.

## Serve the assigned placement

From your headless backend, call `POST /kramkit_related_trial/trial/serve` on the configured HTTPS Magento store base URL. If Magento uses store codes in URLs, include the store code before the route. Send `Content-Type: application/json` and `X-KramKit-Trial-Key` with the backend key. Route this request around all shared page, API and CDN caches. The response sets `Cache-Control: private, no-store, max-age=0`. Keep the backend key, raw visitor key, attribution token and request body out of logs and shared caches. Keep the backend key out of browser code. Protect the backend integration with the same session and traffic controls as the storefront.

Follow this sequence in the backend and page code.

1. Check that the shopper granted the consent needed for experimentation and measurement. Use the normal recommendations if consent is absent or withdrawn. When consent permits, generate a 32-byte random visitor key and retain its 64-character lowercase hexadecimal representation in the consenting first-party storefront context. Reuse it across eligible pages and checkout. Use a key per trial, and never derive it from an email, account identifier, IP address or other customer attribute.
2. Send a serve request for the eligible product. The endpoint runs the normal store-scoped recommendations selector using the assigned revision.

   ```json
   {
     "trial_id": 7,
     "action": "serve",
     "consent": true,
     "visitor_key": "6b2d63a173c07d008a4c75b8728d4fd428ddd5f7a3c3685a89c90bdaf2f9d858",
     "sku": "LAPTOP-13"
   }
   ```

3. When `active` is true, render the returned `items` (an ordered list of SKUs) as the trial placement. Fetch product details with your usual eligible product query in the same store. Preserve their order and accept an empty list as an empty treatment or control result. Suppress other automatic recommendation output for this placement during the trial. When `active` is false, use the regular placement. Make the backend request with the same pricing context as the recommendation shown to the shopper. For a cookie-free deployment, run the pilot on guest traffic so group prices are consistent.
4. Hold the returned `attribution_token` in server-side checkout context. When the placement actually renders, acknowledge it through the backend with the same route and headers. An empty placement records exposure only when the shopper sees a rendered placement associated with the assigned experience. Check the `exposed` response to confirm recording.

   ```json
   {
     "trial_id": 7,
     "action": "expose",
     "consent": true,
     "attribution_token": "<token returned by serve>"
   }
   ```

5. When the order is placed, have the backend associate the current trial ID and token with the Magento order entity ID created from that checkout. Keep the association in protected merchant storage until finance reconciliation. Stop carrying the key and token through the storefront after a consent withdrawal. Do not accept attribution tokens or settlement amounts from untrusted storefront request fields.

The same visitor key always receives the same arm within a trial. Repeated product requests count one assignment, and repeated acknowledgments count one exposed visitor. The trial stores a trial-specific pseudonym, timestamps and arm for each assignment. It does not save raw visitor keys, cookies, IP addresses, emails, or purchased SKUs.

## Import settled orders

Optionally include `return_occurred` as a JSON boolean with each full snapshot. Omit it when physical return status is unknown. Use a higher version for corrections. See [profitability and returns](Profitability.md) for cost coverage, refunds and break-even reporting.

Use the merchant's reconciled payments, costs, tax and returns ledger. Settlement is available to operators with Magento CLI access. Magento checks that the order exists in the trial store, uses its base currency, is complete or closed, and was created within that visitor's attribution window. Use `sales_order.entity_id` (the Magento order entity ID) and the token your backend associated with that checkout. The operator supplies the monetary amounts in the store base currency as nonnegative decimal strings with up to four decimal places.

```bash
bin/magento kramkit:related:trial settle 7 < private-settlement.json
```

```json
{
  "attribution_token": "<token from the associated checkout>",
  "order_id": 142,
  "event_version": 1,
  "revenue_ex_tax": "100.00",
  "refunds_ex_tax": "10.00",
  "item_cost": "35.00",
  "fulfillment_cost": "8.00",
  "payment_cost": "3.00",
  "returns_cost": "4.00"
}
```

- `revenue_ex_tax` is settled revenue after discounts, excluding tax and before refunds. Include charged shipping revenue if the fulfillment cost includes shipping.
- `refunds_ex_tax` includes refunded revenue and shipping, excluding tax.
- `item_cost` is landed product cost after any approved stock-recovery adjustment.
- `fulfillment_cost`, `payment_cost` and `returns_cost` are the costs actually borne by the merchant. Avoid counting a refund or recovered value twice.

In this example, net contribution is 40.00. A fully refunded order may have a negative contribution. Import all qualifying orders for each assigned visitor, including orders without a recommendation click. This measures the effect of assignment across the store checkout outcomes. Each order contributes once per trial. Resubmitting an identical version is safe. Submit corrected or late return amounts with a higher `event_version`, using the full updated snapshot. The trial keeps the original order-to-visitor association. An older version is ignored. A conflicting copy of the same version fails.

## Review and retain the results

```bash
bin/magento kramkit:related:trial report 7
```

The report shows assigned visitors, exposed visitors, settled orders, converted visitors and contribution moments for each arm. Each assigned visitor contributes their total across attributed settled orders, or zero if no order qualified. Missing exposure is counted separately and does not remove a visitor from their assigned arm. The existing experiment evaluator checks for sample-ratio mismatch and estimates changes in conversion and net contribution per assigned visitor. Reports with insufficient data or a sample-ratio mismatch can have unavailable confidence intervals.

Reports are provisional until you finish reconciling attribution and returns. After the last possible attribution window closes and orders have settled, run `bin/magento kramkit:related:trial finalize 7` to freeze the ledger. Compare finalized results with the minimum useful effect and review placement delivery and settlement completeness before making a policy decision. Trial results never publish a policy.

Use `bin/magento kramkit:related:trial stop 7` to end enrollment immediately. Settled outcomes can still be imported for earlier assignments until finalization. Agree on a retention date before enrolling. Save any required aggregate reports in private merchant storage, then run `bin/magento kramkit:related:trial purge 7` after stop or expiration to delete the trial, its assignments and order associations. Remove the associated tokens and raw visitor keys from your integration under the same retention schedule.

## Verify an integration

- Save two policies with a known visible difference for a fixture SKU. Before the trial period, and with false consent, verify that the endpoint returns inactive and no assignment exists.
- During the period, use consenting test visitors to observe each policy. Confirm a repeat visitor gets the same result and token. Send an exposure acknowledgment for only some visitors and verify that the exposure counts reflect this.
- Confirm that a wrong key and a different store receive an authorization error, the trial response is private and non-cacheable, and published policy output stays the same in the ordinary GraphQL route.
- Place an order after assignment. Complete it in Magento, then import its contribution twice and verify a single counted order. Import a newer refund-adjusted snapshot and check that contribution changes without adding a conversion. Leave another enrolled visitor without any order and confirm the report includes both visitors in its denominator.
- Stop the trial and confirm that the integration falls back to the normal placement.
