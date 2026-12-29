# Match a selected variant on Hyvä product pages

Enable recommendations and **Match Selected Variants on Product Pages and in the Cart** for the Hyvä store view under **Stores → Configuration → KramKit → Automatic Related Products**. Deploy the module's static content for the active theme and locales and refresh configuration, layout and full-page caches.

Hyvä Default and Hyvä Default CSP 1.5.7 both publish the `configurable-selection-changed` window event from their standard dropdowns and swatches. The module reads the parent ID, selected options and candidate IDs from that event. It requests a shelf only after every configurable attribute has a value and Hyvä supplies exactly one candidate matching its selected product ID. Storefronts that override configurable options should preserve this event and its payload. See [how a pair is evaluated](Variants.md#how-a-pair-is-evaluated) for server-side eligibility and matching rules.

The page cache holds a hidden shelf and public parent metadata. The storefront serves recommendations for the current store and customer context from the same-origin `kramkit_related/variant/view` GET route. The response is private and non-cacheable. Keep the route outside shared response caches. Magento chooses the Hyvä fragment through the active theme's layout handles.

The theme owns the option controls. When a dropdown is cleared, the shelf disappears. A text swatch may stay selected on a second click. In that case the shelf continues to show accessories for the active choice. A custom reset action must also send the selection event with the cleared values.

## Built-in page cache and CSP

On Magento Open Source 2.4.9, the built-in full-page cache can return the product HTML before the theme has a chance to register its script hashes again. The controls can then stop working on the second page view. Starting with 0.7.0-beta.7, a cacheable product page containing the enabled Hyvä variant shelf stores the matching script hashes inside the same cache entry as the HTML. Magento renders the policy on each response. Cleaning or expiring that entry removes the stored approvals with it.

Only dynamic script hashes already registered by Magento and matched to the rendered script text qualify. The module does not authorize arbitrary inline content, replay nonces, copy complete policy headers or change host permissions. Old entries without the metadata, changed content, a different store, nonce policies and product-specific CSP configuration require a fresh render. Product-specific overrides can therefore reduce the hit rate for these pages.

After upgrading or changing the theme or CSP configuration, clean the configuration, layout, block HTML and full-page caches. With enforcement enabled, verify that a first request and a cache hit for the same product initialize the options and show the right accessories. Check a second product, then revisit the first. Keep script restrictions in force. If the controls fail, inspect the blocked scripts and the cache layer serving the response.

This integration applies to Magento's built-in cache and the opted-in Hyvä variant product page. Other pages, custom response processors, Varnish and CDN behavior need separate verification. Check for other extensions replacing the frontend page cache kernel's serializer before installation.

## Verify after a theme or module update

1. Open a configurable product with two known children that recommend different accessories. Check dropdowns, swatches and a product using both. Leave one attribute unselected even when the others narrow the choice to one child. The shelf should remain hidden.
2. Complete the choice and verify the expected heading, product links, images and prices. Check an initial selection restored by Hyvä from a configured default, a query parameter or the URL fragment when applicable.
3. Switch quickly between children, then clear an option. The previous shelf should disappear immediately. Only the most recent complete choice can display its recommendations.
4. Repeat on Hyvä Default CSP and inspect the browser console for Content Security Policy and Alpine errors. With quick add enabled, submit an eligible simple recommendation and verify the cart. A recommendation that requires choices should link to its product page.
5. Disable the selected-variant setting in the same store view and verify that the configurable product uses its parent shelf. Check a simple product with the setting enabled and confirm that its shelf renders on the first page load.

## Check rapid changes under CSP

Use a test store with an enforced Content-Security-Policy header. Check that the product page's script policy omits both `unsafe-inline` and `unsafe-eval`. Choose two variants with disjoint, known recommendations. Delay the first variant's fragment on a local test origin so the second can finish first.

- Switch A → B → A while earlier requests are pending. Each change should immediately remove the old cards. Only the last A may display its shelf.
- Clear a dropdown while a request is pending. Wait past the slow response and confirm that the shelf stays hidden and empty.
- Switch A → B → A → B. Check the four expected product links for B after the last slow response. Repeat with text swatches. Check the network and console for blocked scripts or failed requests and distinguish a cancelled request from an origin error.

The JavaScript suite also exercises every completion order for the three fetches and for their response bodies, including transports that finish after cancellation.
