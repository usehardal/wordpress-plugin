=== Hardal Analytics ===
Contributors: hardal
Tags: analytics, statistics, consent, privacy, tracking
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds the Hardal tracker to public pages and honors the WP Consent API statistics category.

== Description ==

Hardal Analytics installs the current Hardal web tracker on a WordPress site. You do not paste anything into the theme. Enter the tracking domain, tenant ID, and source ID from Hardal Setup, and the plugin prints one tracker script tag in the head of public pages.

The plugin does not connect a Hardal account or store an API key. It loads `tracker.js` from the tracking domain you configure. When WooCommerce is active, it can also send standard ecommerce events.

= What gets added =

When the three required settings are valid, a public page includes one tag:

`<script async src="https://analytics.example.com/tracker.js" data-tenant-id="..." data-source-id="..." data-auto-track="true" data-spa="true"></script>`

Both IDs must be UUIDs. All three destination fields are saved together. If validation fails, the previous destination stays in effect. The form shows rejected values for correction in the same response without saving a draft. Addresses containing credentials, query strings or fragments are cleared. If a plugin customizes the Hardal settings permission through `option_page_capability_hardal_analytics`, WordPress handles the save and the redirect discards rejected values. Changing the tracking domain on multisite requires manage_options and unfiltered_html. Nothing is added until those values are valid. Nothing is added in wp-admin, the Customizer, post previews, feeds, AJAX, cron, REST, XML-RPC, or the login screen.

Auto-track and SPA tracking map to `data-auto-track` and `data-spa`. Both default to on, which is the tracker default. Turn a switch off to set that attribute to `false`. Leaving the attribute off would not disable the feature, because the tracker treats a missing attribute as on.

= Consent =

With WP Consent API active, Hardal listens for changes to the `statistics` category. To honor a saved allow on later pages, your consent management platform (CMP) must declare a consent type (`optin` or `optout`) through WP Consent API. A live statistics `allow` event grants analytics consent. A statistics `deny` blocks identification even if the banner also grants Hardal consent. Generic `accepted: true` never grants consent. Without a statistics choice in the event, `accepted: false` withdraws consent.

With WP Consent API active, the bridge starts the async tracker with the saved WP choice, so its first page view already carries it and a saved choice adds no extra event. Cached HTML contains no visitor decision. Later WP changes are forwarded to `hrd.consent("granted")` or `hrd.consent("denied")`. Without a recorded choice the bridge sends no default, including on opt-out sites. A banner can call Hardal directly. The plugin never wraps tracker methods, so the tracker handles the timing of direct banner calls. A WP denial still blocks plugin identification.

The plugin writes no cookies, local storage or session storage. Up to 100 events wait in memory for the tracker.

= Already using a theme snippet? =

Remove the theme snippet or deactivate this plugin. Two copies of the tracker count page views twice.

= Events =

Lead tracking works on every public page with the tracker, even when WooCommerce and customer identification are off. Store events require WooCommerce and **Send WooCommerce events** under Settings -> Hardal. This switch defaults to on, including after an update from the tracker-only release.

* `generate_lead` when Contact Form 7, WPForms or Gravity Forms confirms success, or the site dispatches `hardal_analytics_lead`.
* `view_item` on a single product page. `value` is the product price excluding tax and shipping.
* `add_to_cart` from the product form (simple, variable, and grouped products), shop and category AJAX buttons, and WooCommerce Add to Cart blocks.
* `view_item_list` for WooCommerce product grids on any page, including shortcodes, archives, search results and interactive Product Collection updates.
* `select_item` when a shopper clicks a product. The plugin sends the selection on click using the displayed list data.
* `view_promotion` and `select_promotion` for banners marked with `data-hardal-promotion-id`.
* `add_to_wishlist` when the wishlist integration dispatches `hardal_analytics_added_to_wishlist` with the product ID after a successful add.
* `search` on search results, with `search_term`.
* `remove_from_cart` from the classic cart and the Cart block.
* `view_cart` when the cart page opens.
* `begin_checkout` when classic checkout or the Checkout block opens. `value` is the cart items total after discounts, excluding shipping and tax. `coupon` is included when a coupon is applied.
* `add_shipping_info` when a shipping method is chosen. `shipping_tier` is the method title without price or tax.
* `add_payment_info` when a payment method is chosen. `payment_type` uses the payment method title when available, otherwise the gateway ID.
* `purchase` on the order-received page, for processing, completed, and on-hold orders. If the order is still pending payment, the open page checks every five seconds for up to five minutes and sends `purchase` once it is paid. `transaction_id` is the order number. `value` excludes shipping and tax. `tax` and `shipping` are separate. `shipping_tier` and `payment_type` use the order’s shipping and payment method titles. `coupon` is included when applied.
* `refund` — The plugin does not send refunds. Send them through the Hardal API.
* `login` and `sign_up` once, with `method` set to `WordPress`, after a customer logs in or registers.

= Lead forms =

The plugin listens for Contact Form 7 (`wpcf7mailsent`), WPForms (`wpformsAjaxSubmitSuccess`) and Gravity Forms (`gform_confirmation_loaded`). WPForms and Gravity Forms need AJAX submissions. The plugin also listens when jQuery loads later. The plugin uses the form plugin's name as `lead_source`. It sends the submission or entry ID when available, otherwise the form’s own ID. A form ID can repeat across submissions. If the form supplies no usable ID, the plugin omits `lead_id`. It never copies form fields or generates IDs.

In WordPress, open WPForms → All Forms and copy the shortcode next to your form. For example, in `[wpforms id="123"]`, the form ID is `123`. Use the number from your own shortcode in the page’s Shortcode block. Enable AJAX form submission in the form builder under Settings → General → Advanced. No extra tracking snippet is needed.

For other forms, dispatch this event once after a successful submission.

`document.dispatchEvent(new CustomEvent('hardal_analytics_lead', { detail: { lead_id: 'quote-42', value: 50, currency: 'USD', lead_source: 'Quote request' } }));`

Pass a real ID from the form as `lead_id`, or omit it. The source label, numeric `value` and `currency` are optional. Include a three-letter currency code when you send a value.

= WooCommerce =

**Identify logged-in customers** is off by default. Enable it under Settings -> Hardal, even if it was on in a version that defaulted to on. Logged-in customers can be identified with `hrd.identify(userId, traits)` only with analytics consent through WP statistics or Hardal. On multisite, only current site members qualify and shared billing data is omitted. After login or registration that starts a WordPress session, the plugin renders the account data once on the next public page that user visits while signed in to the same site within five minutes. This also works without WooCommerce. A registration can wait up to five minutes for an authenticated session. If the user signs in later, only the login qualifies. With identification enabled, traits are present in that private HTML before the browser checks consent. The plugin calls `hrd.identify` at most once if analytics consent is granted on that page, including a later grant on the same page. Other page views and cart updates never trigger identification.

Each item contains only `item_id`, `item_name`, `item_brand`, `item_category`, `price` and `quantity`. The ID is the item's own non-empty SKU or the plain product or variation ID. Variations inherit the parent’s brand and primary category. Missing terms are empty strings. Prices reflect discounts and exclude tax.

Hardal requires integer quantities. Fractional quantities are reported as one item priced at the total for the measured amount. The plugin stores confirmed cart changes in a separate WordPress transient for the current site and WooCommerce session. On WooCommerce 10.6 and later, quantity edits report only the units added or removed. WordPress queues login and registration events per site and user and renders them once within five minutes.

WordPress renders the initial events and product data into the page. No page-load or identity request is needed. WooCommerce AJAX still handles cart changes, checkout updates, new product collections and wishlist confirmations after interaction. Private cart changes use same-origin POST and a nonce.

Exclude signed-in visitors, WooCommerce sessions, cart, checkout and order confirmation pages from shared page and CDN caches. Private HTML can include account traits, cart contents and order details. Clear page and script caches after upgrading. Keep the theme’s wp_head() and wp_footer() calls and remove any duplicate Hardal snippet.

The plugin verifies the order-received route. It checks the order key and requires the signed-in owner for registered orders. For guest orders, the visitor must be signed out and either within ten minutes of order creation (less if WooCommerce sets a shorter window) or using the checkout session that owns the order.

For promotions, mark the banner with data-hardal-promotion-id. You can also set data-hardal-promotion-name, data-hardal-creative-name and data-hardal-creative-slot. For wishlists, dispatch the hardal_analytics_added_to_wishlist event on document with detail.product_id after the addition succeeds.

If Google Tag Manager or another plugin already sends store events, turn **Send WooCommerce events** off. The tracker and lead forms still work.

= Verify =

Open the site in a normal browser window, then in Hardal open Engagement -> Events for the same tenant and source and look for `page_view`. On a store, place a test order and look for `purchase` under Engagement -> Events and Commerce.

== Known limitations ==

1. The tracker's automatic page URL, referrer and click data can include a WooCommerce order key or signed download links. The plugin does not rewrite URLs. A tracker fix is planned.
2. The order is marked sent only after the order-received page hands `purchase` to the tracker, so a page closed or blocked before that sends it again on the next visit to that page. A purchase can rarely be counted twice: the tracker has no delivery receipt, the page's report back to WordPress can fail after the hand-over, and two copies of the page open before either hands it over both send it.
3. The plugin does not send refunds. Send them through the Hardal API.
4. Fast navigation can interrupt `select_item` and `select_promotion`. The plugin does not delay navigation or replay clicks.
5. Promotions need marked banners and impressions require IntersectionObserver. Wishlists need a confirmation event from the store.
6. Items include only the primary category. Variation options, list position and per-item coupons are omitted.
7. Fractional quantities count as one item priced at the total for the measured amount.
8. The cart queue holds the latest 50 changes for five minutes. Simultaneous requests can miss or repeat a change.
9. Events still waiting for the tracker are lost when the page closes.

== External services ==

This plugin connects to an external service: the Hardal collection endpoint at the tracking domain you enter under Settings -> Hardal. You choose that host (for example `https://analytics.example.com`). The service is operated by Hardal Inc. and Bubrise Teknoloji A.Ş.

The service is contacted for public page views, leads and store events, only after a valid tracking domain, tenant ID, and source ID have been saved. The plugin loads `tracker.js` from `{tracking domain}/tracker.js`. The tracker then sends measurement requests to `{tracking domain}/collect/`.

What is sent, and when:

* The tracker includes the full page URL and referrer. These may include campaign parameters and WooCommerce order keys even when consent is denied. Tracked clicks may include signed download URLs.
* Device and browser data such as user agent, viewport, and screen size, plus locale derived from the browser language and timezone.
* Events this install is configured to collect. With auto-track on, that includes `page_view`, scroll milestones, and outbound clicks. With SPA tracking on, client-side route changes can send further page views.
* A confirmed lead sends a lead ID when provided and, when available, the source label, value and currency.
* When Send WooCommerce events is on, product and list views, search terms, cart changes, checkout steps, and confirmed purchases. Purchase `value` excludes shipping and tax; `tax` and `shipping` are sent as their own numbers. When Identify logged-in customers is on and analytics consent is granted, the first public page after login or sign-up can also send the customer id and non-empty name, email, phone, and address traits. Never share that page through a cache.
* When analytics consent is granted, the collection endpoint may set a first-party visitor cookie on the tracking domain and keep visitor identifiers. On withdrawal, the bridge calls `hrd.consent("denied")` so identity fields are removed and an existing identity cookie is cleared. IP addresses are used transiently by the collector for geolocation and abuse prevention.

The browser tracker is omitted from wp-admin, the Customizer, previews, feeds, AJAX, cron, XML-RPC, and REST responses. Nothing is sent while the required settings are empty or invalid.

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

= What happens if I enter a bare host, http://, a trailing slash, or a path? =

A bare host such as `analytics.example.com` and an address starting with `http://` are saved with `https://`. A trailing slash and a path are removed, leaving the origin. A non-default port is kept. Other schemes, invalid hosts, usernames, query strings, and fragments are rejected, the previous domain is kept, and the settings page explains what is wrong.

= Why is the tracker missing from my page source? =

The tracking domain, tenant ID, or source ID is empty or invalid, or the request is wp-admin, the Customizer, a preview, a feed, AJAX, cron, or REST. The settings page lists what is still required.

= Does this work with Complianz, Cookiebot, or another banner? =

Use a banner that integrates with the WP Consent API and map its statistics category. This plugin reads that category. It does not ship a separate integration for an individual banner. A banner can also call `hrd.consent("granted")` when there is no WP decision.

= Can a full-page cache freeze one visitor's consent choice? =

Consent is checked in the browser. Account, cart and order data vary by visitor, so exclude private pages and sessions from shared caches.

= What do deactivation and deletion remove? =

Deactivation removes the tracker tag on the next request. Settings remain. Deleting the plugin from the Plugins screen removes the saved option on a single site and, on Multisite, on every site.

== Changelog ==

= 1.4.0 =
* Send the customer phone as entered, so a leading `+` country code is kept.
* Mark a purchase sent only after the tracker takes it. A blocked tracker or a page closed too early sends it on the next visit to the order-received page.
* Send `purchase` for an order that is still pending payment when the order-received page opens, once it is paid within five minutes while the page is open.

= 1.3.0 =
* Track confirmed leads from Contact Form 7, WPForms, Gravity Forms and custom forms, with or without WooCommerce.
* Default customer identification to off. Generic acceptance alone no longer grants analytics consent.
* Forward statistics consent through the standard tracker API and send selections on click.
* Send six standard item fields and include shipping and payment method titles with purchases.
* Restrict guest purchase access and render initial events on the server.
* Store pending events separately from cart data, track quantity edits and product selections, and preserve collection names.
* Refresh expired session nonces and update cached storefront scripts.

= 1.2.0 =
* Standard store events: view_item_list, select_item, search, remove_from_cart, view_cart, add_shipping_info, add_payment_info, login, and sign_up. Purchase includes tax, shipping, and coupon. Logged-in customers are identified only after consent is granted, from an uncached request.

= 1.1.0 =
* Optional WooCommerce events: view_item, add_to_cart, begin_checkout, and purchase. Send WooCommerce events defaults to on.

= 1.0.0 =
* Initial release. Settings for tracking domain, tenant ID, source ID, auto-track, and SPA tracking. One public tracker tag. A WP Consent API statistics bridge that stays out of the HTML. Uninstall cleanup.

== Upgrade Notice ==

= 1.4.0 =
Keeps the phone country code. A purchase the tracker missed is sent on the next visit to the order-received page, and a pending order is sent once paid within five minutes.

= 1.3.0 =
Tightens guest purchase access and fixes consent, cart and collection tracking. To identify customers, enable **Identify logged-in customers** again after upgrading from a default-on build.

= 1.2.0 =
Adds the rest of the standard store events and identifies logged-in customers only after statistics consent is granted. Existing settings are kept.

= 1.1.0 =
Stores with WooCommerce send view_item, add_to_cart, begin_checkout, and purchase. Existing tracker settings are kept. Turn Send WooCommerce events off if another integration already sends those events.

= 1.0.0 =
Initial release.
