# Hardal Analytics for WordPress

WordPress plugin that prints the current Hardal web tracker and, when WooCommerce is active, sends Hardal's standard store events. Logged-in customers are identified only after statistics consent is granted.

Version 1.2.0. Plugin slug: `hardal-analytics`. License: GPL-2.0-or-later.

## Install

1. Copy this directory to `wp-content/plugins/hardal-analytics`, or install `dist/hardal-analytics.zip` from **Plugins → Add New → Upload Plugin**. Build the zip with `./scripts/build-zip.sh`.
2. Activate **Hardal Analytics**.
3. Open **Settings → Hardal**.
4. Enter the tracking domain, tenant ID, and source ID from Hardal (**Manage → Configuration → Setup**).
5. If the theme or another plugin already prints `tracker.js`, remove that copy. Two tags count the same page view twice.

Deactivating the plugin stops the tag and keeps settings. Deleting it runs `uninstall.php` and removes `hardal_analytics_settings` on the site, and on every site in a multisite network.

## Settings

| Setting | Default | What it does |
| --- | --- | --- |
| Tracking domain | empty, required | HTTPS origin only, such as `https://analytics.example.com`. `http://`, a trailing slash, and a path are saved as `https://host[:port]`. Other schemes, invalid hosts, userinfo, query strings, and fragments are rejected. |
| Tenant ID | empty, required | `data-tenant-id` |
| Source ID | empty, required | `data-source-id` |
| Auto-track | on | `data-auto-track="true"` or `"false"` |
| SPA tracking | on | `data-spa="true"` or `"false"` |
| Send WooCommerce events | on | Standard store events below. Sites that saved settings before this key existed stay on. |
| Identify logged-in customers | on | `hrd.identify()` after consent is granted. Sites that saved settings before this key existed stay on. |

The tracker tag is printed on public pages only after the three required values are valid. It is omitted in wp-admin, the Customizer, previews, feeds, AJAX, cron, REST, XML-RPC, and the login screen.

```html
<script async src="https://analytics.example.com/tracker.js" data-tenant-id="tenant" data-source-id="source" data-auto-track="true" data-spa="true"></script>
```

## Events

With **Send WooCommerce events** on, WooCommerce active, and the tracker tag printed, the public site calls `hrd.track(name, payload)` after `tracker.js` loads.

| Event | When |
| --- | --- |
| `view_item` | Single product page. `value` is the price excluding tax and shipping. |
| `view_item_list` | Shop, product category, product tag, and product search results. Items include a zero-based `index`. |
| `select_item` | Click on a product link in one of those lists. |
| `search` | Search results, with `search_term`. |
| `add_to_cart` | Product form (simple and variable), shop or category AJAX buttons, and WooCommerce blocks. |
| `remove_from_cart` | Classic cart remove link and the Cart block. |
| `view_cart` | Cart page. |
| `begin_checkout` | Classic checkout and the Checkout block. `value` is the items total after discounts, excluding shipping and tax. `coupon` is set when a coupon is applied. |
| `add_shipping_info` | A shipping method is chosen. Includes `shipping_tier`. |
| `add_payment_info` | A payment method is chosen. Includes `payment_type`. |
| `purchase` | Order-received page, once per order, except failed orders. `transaction_id` is the order number. `value` excludes shipping and tax. `tax`, `shipping`, and `coupon` are included when present. |
| `login` | Once after a customer logs in. `method` is `WordPress`. |
| `sign_up` | Once after account registration. `method` is `WordPress`. |

Items use a non-empty SKU as `item_id` and `item_sku`, otherwise the variation or product id. Variations use their own name and attributes (`item_variant`) and inherit categories from the parent product (`item_category`, `item_category2`, `item_category3`). `item_brand` comes from the `product_brand` taxonomy. `item_url`, `price`, `discount`, `quantity`, and `coupon` are included when the store has those values.

`purchase` stores `_hardal_purchase_tracked` with `$order->update_meta_data()` and `$order->save()`, which is compatible with WooCommerce High-Performance Order Storage. Reloading the order-received page does not send a second purchase. The module declares `custom_order_tables` compatibility.

Cart, order, and customer payloads are loaded from uncached requests (`wc-ajax` or `admin-ajax.php`). They are not written into the page HTML, so a full-page cache cannot reuse one visitor's cart or identity.

If Google Tag Manager or another plugin already sends these events, turn **Send WooCommerce events** off. The tracker still loads.

## Consent

If [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) is active, `assets/js/consent-bridge.js` reads the `statistics` category with `wp_has_consent()` and listens for `wp_listen_for_consent_change`. It calls `hrd.consent("granted")` or `hrd.consent("denied")` when `window.hrd` is ready, including when the visitor changes their choice without reloading.

That call is not in the HTML, so a full-page cache serves the same markup to every visitor. After each update the bridge dispatches `hardal_analytics_consent`.

If WP Consent API is not active, the plugin does not call `hrd.consent()`. The tracker then behaves like a pasted script tag.

## Identify

**Identify logged-in customers** calls `hrd.identify(userId, traits)` only when consent is granted.

- `userId` is the WordPress user id as a string.
- Traits are the non-empty values among `email`, `firstName`, `lastName`, `phone`, `city`, `state`, `zip`, and `country`.
- Granted means `hrd.consentStatus().data.consent === "granted"`. If that status is not set yet, the statistics category from WP Consent API is used. Denied or unknown consent does not identify.
- The traits are fetched with the visitor's session cookie. They are not embedded in the cached page.
- If a signed-in visitor grants consent later in the same visit, identify runs then.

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
