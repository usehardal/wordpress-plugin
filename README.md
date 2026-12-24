<p align="center">
  <a href="https://usehardal.com/">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://imge.usehardal.com/cdn/logo/new/svg/hnav0hronsb1fttdnmph.svg?raw=1">
      <source media="(prefers-color-scheme: light)" srcset="https://imge.usehardal.com/cdn/logo/new/svg/ptlior6hfvknmblekenh.svg?raw=1">
      <img src="https://imge.usehardal.com/cdn/logo/new/svg/ptlior6hfvknmblekenh.svg?raw=1" alt="Hardal" width="180">
    </picture>
  </a>
</p>

# Hardal Analytics for WordPress

WordPress plugin that loads the Hardal web tracker, tracks successful lead forms and, when WooCommerce is active, sends Hardal's standard store events. Identification is off by default and requires visitor consent.

Version 1.4.0. Plugin slug: `hardal-analytics`. License: GPL-2.0-or-later.

[![License: GPL-2.0-or-later](https://img.shields.io/badge/License-GPL--2.0--or--later-blue.svg)](LICENSE)

## Install

1. Copy this directory to `wp-content/plugins/hardal-analytics`, or install `dist/hardal-analytics.zip` from **Plugins → Add New → Upload Plugin**. Build the zip with `./scripts/build-zip.sh`.
2. Activate **Hardal Analytics**.
3. Open **Settings → Hardal**.
4. Enter the tracking domain, tenant ID, and source ID from Hardal (**Manage → Configuration → Setup**).
5. Save and check the public page source for one async `tracker.js` tag. If the theme or another plugin already prints `tracker.js`, remove that copy. Two tags count the same page view twice.

Deactivating the plugin stops the tag and keeps settings. Deleting it runs `uninstall.php` and removes `hardal_analytics_settings` on the site, and on every site in a multisite network.

## Settings

| Setting | Default | What it does |
| --- | --- | --- |
| Tracking domain | empty, required | HTTPS origin only, such as `https://analytics.example.com`. A bare host, `http://`, a trailing slash, and a path are saved as `https://host[:port]`. Other schemes, invalid hosts, userinfo, query strings, and fragments are rejected. |
| Tenant ID | empty, required | `data-tenant-id` |
| Source ID | empty, required | `data-source-id` |
| Auto-track | on | `data-auto-track="true"` or `"false"` |
| SPA tracking | on | `data-spa="true"` or `"false"` |
| Send WooCommerce events | on | Standard store events below. Sites that saved settings before this key existed stay on. |
| Identify logged-in customers | off | Enable `hrd.identify()` for customers who grant analytics consent. |

Both IDs must be UUIDs. All three destination fields are saved together. If validation fails, the previous destination stays in effect. The form shows rejected values for correction in the same response without saving a draft. Addresses containing credentials, query strings or fragments are cleared. If a plugin customizes the Hardal settings permission through `option_page_capability_hardal_analytics`, WordPress handles the save and the redirect discards rejected values. On multisite, changing the tracking domain requires both `manage_options` and `unfiltered_html`.

The tracker tag is printed on public pages only after the three required values are valid. It is omitted in wp-admin, the Customizer, previews, feeds, AJAX, cron, REST, XML-RPC, and the login screen.

```html
<script async src="https://analytics.example.com/tracker.js" data-tenant-id="550e8400-e29b-41d4-a716-446655440000" data-source-id="661f9511-f3ac-4d4c-995b-cbfbcb724111" data-auto-track="true" data-spa="true"></script>
```

## Events

The plugin queues events until `tracker.js` loads, then calls `hrd.track(name, payload)`. Lead tracking works on every public page with the tracker, even when WooCommerce and customer identification are off. Store events require WooCommerce and **Send WooCommerce events**.

| Event | When |
| --- | --- |
| `generate_lead` | Contact Form 7, WPForms or Gravity Forms confirms success, or the site dispatches `hardal_analytics_lead`. |
| `view_item` | Single product page. Classic forms and the Add to Cart with Options block supply the resolved variation ID and net price. An unresolved selection falls back to the parent. |
| `view_item_list` | WooCommerce product grids on any page, including shortcodes, archives, search results and interactive Product Collection updates. |
| `select_item` | A same-tab click on a product in a list. The plugin sends the selection on click using the displayed list data. |
| `view_promotion`, `select_promotion` | A marked promotion enters the viewport or is clicked. |
| `add_to_wishlist` | A wishlist integration confirms an addition. |
| `search` | Search results, with `search_term`. |
| `add_to_cart` | Product form (simple, variable, and grouped), shop or category AJAX buttons, WooCommerce blocks, and quantity increases or undo in the classic cart. |
| `remove_from_cart` | Quantity decreases and removals in the classic cart and Cart block. |
| `view_cart` | Cart page. |
| `begin_checkout` | Classic checkout and the Checkout block. `value` is the items total after discounts, excluding shipping and tax. `coupon` is set when a coupon is applied. |
| `add_shipping_info` | A shipping method is chosen. `shipping_tier` is the method title without price or tax. |
| `add_payment_info` | A payment method is chosen. `payment_type` uses the payment method title when available, otherwise the gateway ID. |
| `purchase` | Order-received page, for processing, completed, or on-hold orders. If the order is still pending payment, the open page checks every five seconds for up to five minutes and sends `purchase` once it is paid. `transaction_id` is the order number. `value` excludes shipping and tax. `tax` and `shipping` are separate. `shipping_tier` and `payment_type` use the order’s shipping and payment method titles. `coupon` is included when applied. |
| `refund` | The plugin does not send refunds. Send them through the Hardal API. |
| `login` | Once after a customer logs in. `method` is `WordPress`. |
| `sign_up` | Once when registration creates an authenticated session. `method` is `WordPress`. |

### Lead forms

The plugin listens for Contact Form 7 (`wpcf7mailsent`), WPForms (`wpformsAjaxSubmitSuccess`) and Gravity Forms (`gform_confirmation_loaded`). WPForms and Gravity Forms need AJAX submissions. The plugin also listens when jQuery loads later. The plugin uses the form plugin's name as `lead_source`. It sends the submission or entry ID when available, otherwise the form’s own ID. A form ID can repeat across submissions. If the form supplies no usable ID, the plugin omits `lead_id`. It never copies form fields or generates IDs.

In WordPress, open WPForms → All Forms and copy the shortcode next to your form. For example, in `[wpforms id="123"]`, the form ID is `123`. Use the number from your own shortcode in the page’s Shortcode block. Enable AJAX form submission in the form builder under Settings → General → Advanced. No extra tracking snippet is needed.

For other forms, dispatch this event once after a successful submission.

```js
document.dispatchEvent(new CustomEvent('hardal_analytics_lead', {
  detail: { lead_id: 'quote-42', value: 50, currency: 'USD', lead_source: 'Quote request' }
}));
```

Pass a real ID from the form as `lead_id`, or omit it. The source label, numeric `value` and `currency` are optional. Include a three-letter currency code when you send a value.

### Store events

Promotions and wishlists need a store integration. Add `data-hardal-promotion-id="summer"` to a banner. Optional attributes are `data-hardal-promotion-name`, `data-hardal-creative-name`, and `data-hardal-creative-slot`. Impressions use IntersectionObserver. After a wishlist plugin confirms success, dispatch `document.dispatchEvent(new CustomEvent('hardal_analytics_added_to_wishlist', { detail: { product_id: 42 } }))` with the actual product or variation ID.

Each item contains only `item_id`, `item_name`, `item_brand`, `item_category`, `price` and `quantity`. The ID is the item's own non-empty SKU or the plain product or variation ID. Variations inherit the parent’s brand and primary category. Missing terms are empty strings. Prices reflect discounts and exclude tax.

Hardal requires integer quantities. A fractional line, such as 2.5 kg of coffee, is one item priced at the full discounted line total. A fractional cart change uses just the amount added or removed. This preserves revenue without inventing a unit of measure.

The plugin recognizes the store’s order-received endpoint with pretty or plain permalinks. It checks the order key and requires the signed-in owner for registered orders. For guest orders, the visitor must be signed out and either within ten minutes of order creation (less if WooCommerce sets a shorter window) or using the checkout session that owns the order.

Classic cart AJAX updates compare the quantities WooCommerce renders before and after each edit, removal or undo. Only the changed units are sent. The plugin keeps other confirmed cart changes in a five-minute WordPress transient for the current site and WooCommerce session. Reading events leaves the cart session untouched. On WooCommerce 10.6 and later, Cart block quantity edits report only the units added or removed. WordPress queues login and registration events per site and user and renders them once within five minutes. Classic and Blocks notifications retrieve confirmed cart changes.

WordPress renders the initial events and product data into the page. No page-load or identity request is needed. WooCommerce AJAX still handles cart changes, checkout updates, new product collections and wishlist confirmations after interaction. Private cart changes use same-origin POST and a nonce.

**Exclude logged-in pages from all shared and full-page caches**, including page-cache plugins, reverse proxies and CDNs. After login or sign-up, the HTML can contain customer data for identification. Also exclude WooCommerce sessions, cart, checkout and order confirmation pages. Private HTML can include account traits, cart contents and order details. Clear page and script caches after upgrading. Keep the theme’s wp_head() and wp_footer() calls and remove any duplicate Hardal snippet.

If Google Tag Manager or another plugin already sends these events, turn **Send WooCommerce events** off. The tracker still loads.

## Consent

With WP Consent API active, Hardal listens for changes to the `statistics` category. To honor a saved allow on later pages, your consent management platform (CMP) must declare a consent type (`optin` or `optout`) through WP Consent API. A live statistics `allow` event grants analytics consent. A statistics `deny` blocks identification even if the banner also grants Hardal consent. Generic `accepted: true` never grants consent. Without a statistics choice in the event, `accepted: false` withdraws consent.

With WP Consent API active, the bridge starts the async tracker with the saved WP choice, so its first page view already carries it and a saved choice adds no extra event. Cached HTML contains no visitor decision. Later WP changes are forwarded to `hrd.consent("granted")` or `hrd.consent("denied")`. Without a recorded choice the bridge sends no default, including on opt-out sites. A banner can call Hardal directly. The plugin never wraps tracker methods, so the tracker handles the timing of direct banner calls. A WP denial still blocks plugin identification.

The plugin writes no cookies, local storage or session storage. Up to 100 events wait in memory for the tracker.

## Identify

**Identify logged-in customers** is off by default. If you upgraded from a version that defaulted to on, enable it again under **Settings → Hardal**. Once enabled, `hrd.identify(userId, traits)` runs only with analytics consent through WP statistics or Hardal.

- `userId` is the WordPress user id as a string.
- On multisite, only current site members qualify. Shared billing metadata is omitted.
- Traits are the non-empty values among `email`, `firstName`, `lastName`, `phone`, `city`, `state`, `zip`, and `country`.
- The tracker must report `hrd.consentStatus().data.consent === "granted"`. The consent bridge must also confirm the grant.
- Phone numbers are sent as entered, so a leading `+` country code is kept.

After login or registration that starts a WordPress session, the plugin renders the account data once on the next public page that user visits while signed in to the same site within five minutes. This also works without WooCommerce. A registration can wait up to five minutes for an authenticated session. If the user signs in later, only the login qualifies. With identification enabled, traits are present in that private HTML before the browser checks consent. The plugin calls `hrd.identify` at most once if analytics consent is granted on that page, including a later grant on the same page. Other page views and cart updates never trigger identification.

## Known limitations

1. The tracker's automatic page URL, referrer and click data can include a WooCommerce order key or signed download links. The plugin does not rewrite URLs. A tracker fix is planned.
2. The order is marked sent only after the order-received page hands `purchase` to the tracker, so a page closed or blocked before that sends it again on the next visit to that page. A purchase can rarely be counted twice: the tracker has no delivery receipt, the page's report back to WordPress can fail after the hand-over, and two copies of the page open before either hands it over both send it.
3. The plugin does not send refunds. Send them through the Hardal API.
4. Fast navigation can interrupt `select_item` and `select_promotion`. The plugin does not delay navigation or replay clicks.
5. Promotions need marked banners and impressions require IntersectionObserver. Wishlists need a confirmation event from the store.
6. Items include only the primary category. Variation options, list position and per-item coupons are omitted.
7. Fractional quantities count as one item priced at the total for the measured amount.
8. The cart queue holds the latest 50 changes for five minutes. Simultaneous requests can miss or repeat a change.
9. Events still waiting for the tracker are lost when the page closes.

## Checks

PHP 7.4 or newer and Node.js 18 or newer.

```bash
composer install
find . -name '*.php' -not -path './vendor/*' -not -path './dist/*' -print0 | xargs -0 -n1 php -l
php tests/run.php
node --test tests/js/*.test.js
vendor/bin/phpcs
./scripts/build-zip.sh
```

`php tests/run.php` is a standalone runner. It does not need WordPress or PHPUnit, and it also lints every PHP file outside `vendor/` and `dist/`.

GitHub Actions workflow `validate`, job `checks`, runs these steps on pull requests and on pushes to `main`. On a pull request it also rejects a head branch that is not `feature/dev-1234` or `bug/dev-1234`. Dependabot may keep a `dependabot/` branch.

## External service

When the required settings are valid, public pages load `{tracking domain}/tracker.js` and the tracker sends measurement requests to `{tracking domain}/collect/`. That host is the site's own Hardal collection endpoint.

- Privacy policy: https://usehardal.com/legal/privacy
- Terms: https://usehardal.com/legal/terms
- Data collection: https://usehardal.com/legal/data-collection
- Standard events: https://docs.usehardal.com/setup/events/standard-events
- Identify: https://docs.usehardal.com/setup/events/identify
- Consent: https://docs.usehardal.com/user-guide/concepts/consent

## Links

- [Hardal documentation](https://docs.usehardal.com)
- [Hardal website](https://usehardal.com)
- [Report an issue](https://github.com/usehardal/wordpress-plugin/issues)
