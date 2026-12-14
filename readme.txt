=== Hardal Analytics ===
Contributors: hardal
Tags: analytics, statistics, consent, privacy, tracking
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds the Hardal tracker to public pages and honors the WP Consent API statistics category.

== Description ==

Hardal Analytics installs the current Hardal web tracker on a WordPress site. You do not paste anything into the theme. Enter the tracking domain, tenant ID, and source ID from Hardal Setup, and the plugin prints one tracker script tag in the head of public pages.

The plugin does not connect a Hardal account or store an API key. It loads `tracker.js` from the tracking domain you configure. When WooCommerce is active, it can also send four ecommerce events.

= What gets added =

When the three required settings are valid, a public page includes one tag:

`<script async src="https://analytics.example.com/tracker.js" data-tenant-id="..." data-source-id="..." data-auto-track="true" data-spa="true"></script>`

Nothing is added until those values are valid. Nothing is added in wp-admin, the Customizer, post previews, feeds, AJAX, cron, REST, XML-RPC, or the login screen.

Auto-track and SPA tracking map to `data-auto-track` and `data-spa`. Both default to on, which is the tracker default. Turn a switch off to set that attribute to `false`. Leaving the attribute off would not disable the feature, because the tracker treats a missing attribute as on.

= Consent =

If the WP Consent API plugin is active, a small script reads the `statistics` category with `wp_has_consent()` and listens for `wp_listen_for_consent_change`. It calls `hrd.consent("granted")` or `hrd.consent("denied")` when the tracker is ready, including when the visitor changes their choice without reloading.

That call happens in the browser. It is not written into the HTML, so a full-page cache can serve the same markup to every visitor.

If the WP Consent API plugin is not active, this plugin does not call `hrd.consent()` at all. The tracker then behaves the same way it does with a script tag pasted into the theme.

= Already using a theme snippet? =

Remove the theme snippet or deactivate this plugin. Two copies of the tracker count page views twice.

= WooCommerce =

With WooCommerce active, Settings -> Hardal includes **Send WooCommerce events**. It defaults to on, including after an update from the tracker-only release. Turn it off and the tracker still loads, without ecommerce events.

While the switch is on and the tracker tag is printed, the public site can send:

* `view_item` on a single product page. `value` is the product price excluding tax and shipping.
* `add_to_cart` from the product form (simple and variable products), shop and category AJAX buttons, and WooCommerce Add to Cart blocks.
* `view_item_list` on the shop, a category, a tag, and product search results, with a zero-based `index` on each item.
* `select_item` when a product link in one of those lists is clicked.
* `search` on search results, with `search_term`.
* `remove_from_cart` from the classic cart and the Cart block.
* `view_cart` when the cart page opens.
* `begin_checkout` when classic checkout or the Checkout block opens. `value` is the cart items total after discounts, excluding shipping and tax. `coupon` is included when a coupon is applied.
* `add_shipping_info` when a shipping method is chosen, including `shipping_tier`.
* `add_payment_info` when a payment method is chosen, including `payment_type`.
* `purchase` once on the order-received page, for every status except failed. `transaction_id` is the order number. `value` excludes shipping and tax. `tax`, `shipping`, and `coupon` are included when present. Reloading that page does not send it again.
* `login` and `sign_up` once, with `method` set to `WordPress`, after a customer logs in or registers.

Logged-in customers can be identified with `hrd.identify(userId, traits)` only after statistics consent is `granted`. The traits are fetched in a separate request for that authenticated session and are not written into the page. If consent is granted later in the same visit, identify runs then. Turn **Identify logged-in customers** off to skip it. The switch defaults to on.

Items use the SKU when it exists, otherwise the variation or product id. A variation uses its own name and id, and takes its category from the parent product. `item_brand` is included when the `product_brand` taxonomy has a term.

These events call `hrd.track()` after the tracker loads. They follow the consent signal the tracker already has. Cart and order payloads are loaded from WooCommerce AJAX, not written into the cached page.

If Google Tag Manager or another plugin already sends these four events, turn this switch off. Two sources count the same order twice.

= Verify =

Open the site in a normal browser window, then in Hardal open Engagement -> Events for the same tenant and source and look for `page_view`. On a store, place a test order and look for `purchase` under Engagement -> Events and Commerce.

== External services ==

This plugin connects to an external service: the Hardal collection endpoint at the tracking domain you enter under Settings -> Hardal. You choose that host (for example `https://analytics.example.com`). The service is operated by Hardal Inc. and Bubrise Teknoloji A.Ş.

The service is contacted only on ordinary public page views, and only after a valid tracking domain, tenant ID, and source ID have been saved. The plugin loads `tracker.js` from `{tracking domain}/tracker.js`. The tracker then sends measurement requests to `{tracking domain}/collect/`.

What is sent, and when:

* Page URL (protocol, hostname, and path), referrer, and UTM parameters when they are present.
* Device and browser data such as user agent, viewport, and screen size, plus locale derived from the browser language and timezone.
* Events this install is configured to collect. With auto-track on, that includes `page_view`, scroll milestones, and outbound clicks. With SPA tracking on, client-side route changes can send further page views.
* When Send WooCommerce events is on, product and list views, search terms, cart changes, checkout steps, and one purchase per order. Purchase `value` excludes shipping and tax; `tax` and `shipping` are sent as their own numbers. When Identify logged-in customers is on and statistics consent is granted, the authenticated request can also send the customer id and non-empty name, email, phone, and address traits. Those traits are not placed in the cached page.
* When statistics consent is granted, the collection endpoint may set a first-party visitor cookie on the tracking domain and keep visitor identifiers. When statistics consent is denied, the plugin calls `hrd.consent("denied")` so identity fields are removed and an existing identity cookie is cleared. IP addresses are used transiently by the collector for geolocation and abuse prevention.

Nothing is sent from wp-admin, the Customizer, previews, feeds, AJAX, cron, XML-RPC, or REST responses. Nothing is sent while the required settings are empty or invalid.

This plugin does not send data to a domain of its own. It sends data only to the tracking domain saved by a site administrator.

* Privacy policy: https://usehardal.com/legal/privacy
* Terms of service: https://usehardal.com/legal/terms
* Data collection: https://usehardal.com/legal/data-collection
* Tracker setup: https://docs.usehardal.com/setup/web
* Consent behavior: https://docs.usehardal.com/user-guide/concepts/consent

The site owner is responsible for the consent banner, the privacy notice, and whether statistics consent is required for their visitors.

== Installation ==

1. Upload the plugin zip via Plugins -> Add New -> Upload Plugin, or copy the `hardal-analytics` directory into `wp-content/plugins/`.
2. Activate Hardal Analytics on the Plugins screen.
3. Open Settings -> Hardal. Enter the tracking domain, tenant ID, and source ID from Hardal (Manage -> Configuration -> Setup).
4. Save. View the source of a public page and confirm it contains one `tracker.js` tag.
5. If a Hardal snippet is already in the theme or in another plugin, remove that copy.

Deactivating the plugin stops the tag from printing. Saved settings are kept. Deleting the plugin runs `uninstall.php` and removes `hardal_analytics_settings`.

== Frequently Asked Questions ==

= Where do I find the tracking domain, tenant ID, and source ID? =

In Hardal, open Manage -> Configuration, choose the source, and open Setup. The tracking domain is the HTTPS origin only, such as `https://analytics.example.com`, with no path.

= What happens if I enter http://, a trailing slash, or a path? =

`http://` is saved as `https://`. A trailing slash and a path are removed, leaving the origin. A non-default port is kept. Other schemes, invalid hosts, usernames, query strings, and fragments are rejected, the previous domain is kept, and the settings page explains what is wrong.

= Why is the tracker missing from my page source? =

The tracking domain, tenant ID, or source ID is empty or invalid, or the request is wp-admin, the Customizer, a preview, a feed, AJAX, cron, or REST. The settings page lists what is still required.

= Will a WooCommerce order be sent twice? =

No. The first view of the order-received page claims that order. A reload, or opening the same link from the email, does not send another `purchase`. Failed orders are not sent.

= Does this work with Complianz, Cookiebot, or another banner? =

Use a banner that integrates with the WP Consent API and map its statistics category. This plugin reads that category. It does not ship a separate integration for an individual banner. Without the WP Consent API, it sends no consent signal.

= Can a full-page cache freeze one visitor's consent choice? =

No. Every visitor receives the same HTML. Consent is applied in JavaScript after the page loads, and it updates if the visitor changes their choice without a reload.

= What do deactivation and deletion remove? =

Deactivation removes the tracker tag on the next request. Settings remain. Deleting the plugin from the Plugins screen removes the saved option on a single site and, on Multisite, on every site.

== Changelog ==

= 1.2.0 =
* Standard store events: view_item_list, select_item, search, remove_from_cart, view_cart, add_shipping_info, add_payment_info, login, and sign_up. Purchase includes tax, shipping, and coupon. Logged-in customers are identified only after consent is granted, from an uncached request.

= 1.1.0 =
* Optional WooCommerce events: view_item, add_to_cart, begin_checkout, and purchase. Send WooCommerce events defaults to on. Each purchase is sent once.

= 1.0.0 =
* Initial release. Settings for tracking domain, tenant ID, source ID, auto-track, and SPA tracking. One public tracker tag. A WP Consent API statistics bridge that stays out of the HTML. Uninstall cleanup.

== Upgrade Notice ==

= 1.2.0 =
Adds the rest of the standard store events and identifies logged-in customers only after statistics consent is granted. Existing settings are kept.

= 1.1.0 =
Stores with WooCommerce send view_item, add_to_cart, begin_checkout, and purchase. Existing tracker settings are kept. Turn Send WooCommerce events off if another integration already sends those events.

= 1.0.0 =
Initial release.
