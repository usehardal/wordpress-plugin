/**
 * Hardal lead and WooCommerce events.
 *
 * Public products and private session events come from uncached requests.
 * The tracker handles anonymous collection. Identity requires consent.
 */
(function (root, factory) {
	'use strict';

	var api = factory();

	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	}

	if (root && root.document && typeof root.document.addEventListener === 'function') {
		api.mount(root, root.document);
	}
})(typeof window !== 'undefined' ? window : undefined, function () {
	'use strict';

	var SELECTION_KEY = 'hardalAnalyticsSelectItem:';

	/**
	 * @param {Window} win
	 * @param {Object=} options Timers and fetch for tests.
	 * @return {Object}
	 */
	function createQueue(win, options) {
		var settings = options || {};
		var timers = settings.setInterval ? settings : win;
		var queue = [];
		var whenReady;
		var timer = null;

		function ready() {
			var bridge = win.hardalAnalyticsConsent;
			if (bridge && bridge.syncFromWp) {
				bridge.syncFromWp();
			}
			return !!(win.hrd && typeof win.hrd.track === 'function' && (!bridge || bridge.flush()));
		}

		function flush() {
			if (!ready()) {
				return false;
			}
			if (whenReady) {
				var callback = whenReady;
				whenReady = null;
				callback();
			}
			while (queue.length) {
				try {
					win.hrd.track(queue[0].name, queue[0].payload);
				} catch (err) {
					return false;
				}
				// Ask the tracker to flush only after it has accepted this click.
				if (queue.shift().navigating) {
					win.dispatchEvent(new Event('pagehide'));
				}
			}
			return true;
		}

		function pump() {
			if (flush()) {
				if (timer !== null) {
					timers.clearInterval(timer);
					timer = null;
				}
			} else if (timer === null && timers.setInterval) {
				var attempts = 0;
				timer = timers.setInterval(function () {
					attempts++;
					if (flush() || attempts >= (settings.maxHrdAttempts || 200)) {
						timers.clearInterval(timer);
						timer = null;
					}
				}, 50);
			}
		}

		function enqueue(name, payload, navigating) {
			if (!name || !payload) {
				return;
			}
			if (queue.length >= 100) {
				queue.shift();
			}
			var entry = { name: name, payload: payload };
			if (navigating) {
				entry.navigating = true;
			}
			queue.push(entry);
			pump();
		}

		return {
			whenReady: function (callback) {
				whenReady = callback;
				pump();
			},
			enqueue: enqueue,
			flush: flush,
			pending: function () {
				return queue.slice();
			}
		};
	}

	/**
	 * @param {Element|Object} element
	 * @param {string} name
	 * @return {string}
	 */
	function attr(element, name) {
		return element && element.getAttribute ? element.getAttribute(name) || '' : '';
	}

	/**
	 * @param {Location|Object} location
	 * @param {string} [endpoint]
	 * @return {{id: string, key: string}|null}
	 */
	function orderFromLocation(location, endpoint) {
		if (!location) {
			return null;
		}
		var search = location.search || '';
		var parts = (location.pathname || '').replace(/\/$/, '').split('/');
		var id = parts.pop();
		try {
			var slug = decodeURIComponent(endpoint || 'order-received');
			if (decodeURIComponent(parts.pop() || '') !== slug) {
				id = queryValue(search, slug);
			}
		} catch (err) {
			return null;
		}
		var key = queryValue(search, 'key');
		if (!/^[1-9][0-9]*$/.test(id) || !key) {
			return null;
		}
		return { id: id, key: key };
	}

	/**
	 * @param {Document} doc
	 * @return {string}
	 */
	function homeUrl(doc) {
		var link = doc.querySelector && doc.querySelector('link[rel="https://api.w.org/"]');
		if (link && link.href) {
			return link.href.split(/[?#]/)[0].replace(/\/index\.php$/, '/').replace(/\/wp-json\/?$/, '/');
		}
		if (typeof window !== 'undefined' && window.location) {
			return window.location.origin + '/';
		}
		return '/';
	}

	/**
	 * @param {string} home
	 * @param {string} action
	 * @param {Object} params
	 * @return {string}
	 */
	function wcAjaxUrl(home, action, params) {
		var url = new URL(home || '/', 'https://localhost/');
		url.pathname = url.pathname.replace(/\/?$/, '/');
		url.hash = '';
		url.searchParams.set('wc-ajax', action);
		Object.keys(params).forEach(function (key) {
			if (params[key] !== undefined && params[key] !== null && params[key] !== '') {
				url.searchParams.set(key, params[key]);
			}
		});
		return home && home.indexOf('://') !== -1 ? url.href : url.pathname + url.search;
	}

	/**
	 * Retrieve a payload with the visitor's own cookies. Mutations require a
	 * same-origin POST. Never copy order keys into query strings or referrers.
	 */
	function requestJson(fetchImpl, url, done, body, failed) {
		if (typeof fetchImpl !== 'function') {
			return;
		}
		var options = {
			mode: 'same-origin',
			credentials: 'same-origin',
			cache: 'no-store',
			referrerPolicy: 'origin',
			redirect: 'error'
		};
		if (typeof body === 'string') {
			options.method = 'POST';
			options.body = body;
			options.headers = {
				'Content-Type': 'application/x-www-form-urlencoded',
				'X-Hardal-Request': '1'
			};
		}
		var request;
		try {
			request = fetchImpl(url, options);
		} catch (err) {
			return Promise.resolve();
		}
		return request.then(function (response) {
			return response && response.json ? response.json() : response;
		}).then(function (result) {
			if (result && result.success !== false) {
				return done(result.data || result);
			}
			if (failed && result && result.data) {
				return failed(result.data);
			}
		}).catch(function () {
			// Analytics must not interrupt shopping if a request fails.
		});
	}

	function requestEvent(fetchImpl, url, queue, body, override) {
		return requestJson(fetchImpl, url, function (data) {
			if (data.event && data.payload) {
				queue.enqueue(override || data.event, data.payload);
			}
		}, body);
	}

	function hasClass(classes, name) {
		return new RegExp('(?:^|\\s)' + name + '(?:\\s|$)').test(classes);
	}

	function productForm(doc, selector, parentId) {
		var forms = doc.querySelectorAll ? doc.querySelectorAll(selector) : [];
		for (var i = 0; i < forms.length; i++) {
			var id = attr(forms[i], 'data-product_id');
			var field = !id && forms[i].querySelector('input[name="product_id"]');
			if ((id || (field && field.value)) === parentId) {
				return forms[i];
			}
		}
	}

	function collectProduct(doc, win, queue, settings, parentId, selection) {
		var fetchImpl = settings.fetch;
		var home = settings.homeUrl;
		// Redirect-to-cart also gives the interactive block the classic form class.
		var block = productForm(doc, '.wc-block-add-to-cart-with-options', parentId);
		var form = block || productForm(doc, 'form.variations_form', parentId);
		var selected = form && form.querySelector('input[name="variation_id"]');
		var current = selected && selected.value;
		var viewed;
		var selecting = !!(selection && fetchImpl);
		var classic = form && !block && win.jQuery && win.jQuery.fn;
		var resolving = !!((classic || (block && selected)) && win.setTimeout);

		function viewProduct() {
			var id = /^[1-9][0-9]*$/.test(current) ? String(current) : parentId;
			var url = wcAjaxUrl(home, 'hardal_analytics_view_item', { product_id: id });
			if (selecting || (resolving && id === parentId) || viewed === url) {
				return;
			}
			viewed = url;
			requestJson(fetchImpl, url, function (data) {
				if (viewed === url && data.payload) {
					queue.enqueue('view_item', data.payload);
				}
			});
		}

		function readBlock() {
			var field = form.querySelector('input[name="variation_id"]');
			current = field && field.value;
			if (current && current !== '0') {
				viewProduct();
			}
		}

		if (block) {
			if (win.MutationObserver) {
				new win.MutationObserver(readBlock).observe(block, {
					childList: true, subtree: true, attributes: true, attributeFilter: ['value', 'checked']
				});
			}
			block.addEventListener('change', function () {
				// Allow the Interactivity API to update the bound hidden input.
				win.setTimeout(readBlock, 0);
			});
		} else if (classic) {
			win.jQuery(form).on('found_variation', function (event, variation) {
				current = variation.variation_id;
				viewProduct();
			});
			win.jQuery(form).on('wc_variation_form', function () {
				current = selected && selected.value;
				if (current && current !== '0') {
					viewProduct();
				}
			});
		}
		// Both classic AJAX and the options block can resolve after mount.
		if (resolving && (!current || current === '0')) {
			win.setTimeout(function () {
				resolving = false;
				if (!viewed) {
					current = selected && selected.value;
					viewProduct();
				}
			}, 1500);
		} else if (!classic || (current && current !== '0')) {
			viewProduct();
		}
		if (selecting) {
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_select_item', selection), queue).then(function () {
				selecting = false;
				viewProduct();
			});
		}
	}

	function collectPage(doc, win, queue, settings) {
		var fetchImpl = settings.fetch;
		var home = settings.homeUrl;
		var className = doc.body && doc.body.className || '';
		if (hasClass(className, 'woocommerce-cart')) {
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_view_cart', {}), queue, '');
		}
		var order = orderFromLocation(win.location, settings.orderReceived);
		if (hasClass(className, 'woocommerce-checkout') && !order && !hasClass(className, 'woocommerce-order-received') && !hasClass(className, 'woocommerce-order-pay')) {
			bindCheckoutChoices(doc, win, settings, queue);
		}
		bindProductLists(doc, win, settings, queue);
		var searchTerm = searchTermFromLocation(win.location || {}, attr(doc.currentScript, 'data-hardal-search-base')).trim();
		if (searchTerm && hasClass(className, 'search')) {
			queue.enqueue('search', { search_term: searchTerm });
		}
		bindExtras(doc, win, settings, queue);
		return order;
	}

	function bindProductLists(doc, win, settings, queue) {
		var previous = [];
		var items = {};

		function scan() {
			var classes = doc.body && doc.body.className || '';
			var fallback = listContext(doc, classes);
			var groups = [];
			productCards(doc).forEach(function (card) {
				var collection = card.node.closest && card.node.closest('.wp-block-woocommerce-product-collection, .related.products, .up-sells, .upsells, .cross-sells');
				var group = groups[groups.length - 1];
				if (!group || group.root !== collection) {
					group = { root: collection, ids: [], list: collectionContext(collection) || fallback };
					groups.push(group);
				}
				card.node.hardalList = group.list;
				group.ids.push(card.id);
			});
			groups.forEach(function (group) {
				group.signature = JSON.stringify([group.list, group.ids]);
				var unchanged = previous.some(function (old) {
					return old.root === group.root && old.signature === group.signature;
				});
				if (settings.fetch && !unchanged) {
					for (var offset = 0; offset < group.ids.length; offset += 100) {
						collectList(group.list, group.ids.slice(offset, offset + 100));
					}
				}
			});
			previous = groups;
		}
		scan();
		doc.addEventListener('wc-blocks_product_list_rendered', scan, true);
		bindSelectItem(doc, win, settings, queue, items);

		function collectList(list, ids) {
			var url = wcAjaxUrl(settings.homeUrl, 'hardal_analytics_item_list', {
				product_ids: ids.join(','), item_list_id: list.id, item_list_name: list.name
			});
			requestJson(settings.fetch, url, function (data) {
				if (!data.payload || !data.payload.items) {
					return;
				}
				// A filtered list can skip private products. Only pair complete batches.
				if (data.payload.items.length === ids.length) {
					ids.forEach(function (id, i) { items[id] = data.payload.items[i]; });
				}
				queue.enqueue('view_item_list', data.payload);
			});
		}
	}

	// Some Blocks updates only change the cart store. Fetch the confirmed
	// WooCommerce changes, never infer prices from markup or a click.
	function watchCart(win, doc, refresh) {
		function subscribe() {
			var data = win.wp && win.wp.data;
			if (!data || !data.subscribe || !data.select) {
				return;
			}
			var previous;
			function check() {
				var store = data.select('wc/store/cart');
				var cart = store && store.getCartData && store.getCartData();
				if (!cart || !cart.items) {
					return;
				}
				var snapshot = JSON.stringify(cart.items.map(function (line) {
					return [line.key, line.quantity];
				}));
				if (previous && previous !== snapshot) {
					refresh();
				}
				previous = snapshot;
			}
			check();
			data.subscribe(check);
		}
		if (doc.readyState === 'loading') {
			doc.addEventListener('DOMContentLoaded', subscribe);
		} else {
			subscribe();
		}
	}

	function consentGranted(win) {
		try {
			if (win.hardalAnalyticsConsent) {
				return win.hardalAnalyticsConsent.granted();
			}
			if (!win.hrd || !win.hrd.consentStatus || win.hrd.consentStatus().data.consent !== 'granted') {
				return false;
			}
			if (win.waitfor_consent_hook && typeof win.wp_consent_type === 'undefined') {
				return false;
			}
			if (typeof win.wp_has_consent === 'function') {
				var type = typeof win.wp_consent_type === 'undefined' ? win.wp_fallback_consent_type : win.wp_consent_type;
				var prefix = win.consent_api && win.consent_api.cookie_prefix || 'wp_consent';
				return (type === 'optin' || type === 'optout') && win.document.cookie.split(';').some(function (cookie) {
					return cookie.trim() === prefix + '_statistics=allow';
				});
			}
			return true;
		} catch (err) {
			return false;
		}
	}

	function mount(win, doc, options) {
		if (win.hardalAnalyticsWoo) {
			return win.hardalAnalyticsWoo;
		}
		var settings = options || {};
		var queue = createQueue(win, settings);
		var script = doc.currentScript;
		var commerce = attr(script, 'data-hardal-commerce') !== 'off';
		var identify = attr(script, 'data-hardal-identify') === 'on';
		var admin = attr(script, 'data-hardal-admin-ajax');
		settings.fetch = settings.fetch || (win.fetch && win.fetch.bind(win));
		settings.homeUrl = settings.homeUrl || attr(script, 'data-hardal-home') || homeUrl(doc);
		settings.orderReceived = attr(script, 'data-hardal-order-received');
		var order = commerce && collectPage(doc, win, queue, settings);
		var nonce;
		var granted = false;
		var identified = false;
		var scheduled = false;
		var requests = Promise.resolve();
		var pendingProduct;
		var timers = settings.setInterval ? settings : win;
		var consentTimer;

		function endpoint(action) {
			var name = 'hardal_analytics_' + action;
			if (!admin) {
				return wcAjaxUrl(settings.homeUrl, name, {});
			}
			var url = new URL(admin, win.location && win.location.href);
			url.searchParams.set('action', name);
			return url.href;
		}

		function loadSession(retried) {
			var ask = granted && !identified && consentGranted(win);
			if (!commerce && !ask) {
				return;
			}
			return requestJson(settings.fetch, endpoint('session'), function (data) {
				if (ask && data.identify && consentGranted(win) && typeof win.hrd.identify === 'function') {
					var traits = data.identify.traits;
					try {
						var result = win.hrd.identify(data.identify.userId, !traits || Array.isArray(traits) ? {} : traits);
						identified = true;
						var bridge = win.hardalAnalyticsConsent;
						if (bridge && result && result.then) {
							result.then(bridge.flush, bridge.flush);
						}
					} catch (err) {
						// The tracker can still measure the session anonymously.
					}
				}
				if (commerce) {
					(data.events || []).forEach(function (entry) {
						queue.enqueue(entry.event, entry.payload);
					});
				}
			}, nonce + (ask ? '&identify=1' : ''), function (error) {
				if (!retried && error.code === 'invalid_nonce' && error.nonce) {
					nonce = 'nonce=' + encodeURIComponent(error.nonce);
					return loadSession(true);
				}
			});
		}

		// Classic and Blocks can announce the same change in the same turn.
		function refresh() {
			if (!nonce || scheduled) {
				return;
			}
			scheduled = true;
			requests = requests.then(function () {
				scheduled = false;
				return loadSession();
			});
		}

		function checkConsent() {
			var consent = consentGranted(win);
			if (pendingProduct && consent) {
				var selection = takeSelection(win, settings.homeUrl, pendingProduct);
				pendingProduct = null;
				if (!identify && consentTimer !== undefined) {
					timers.clearInterval(consentTimer);
				}
				if (selection) {
					requestEvent(settings.fetch, wcAjaxUrl(settings.homeUrl, 'hardal_analytics_select_item', selection), queue);
				}
			}
			var allowed = !!(identify && win.hrd && typeof win.hrd.identify === 'function' && consent);
			if (allowed !== granted) {
				granted = allowed;
				identified = false;
				if (allowed && !commerce && !nonce) {
					requestNonce();
				} else if (allowed) {
					refresh();
				}
			}
			return consent;
		}

		function start() {
			if (!settings.fetch) {
				return;
			}
			var consent = checkConsent();
			if (commerce) {
				// Read replay state only once the async tracker has its initial consent.
				var className = doc.body && doc.body.className || '';
				var product = hasClass(className, 'single-product') && className.match(/(?:^|\s)postid-(\d+)(?:\s|$)/);
				var selection = consent && takeSelection(win, settings.homeUrl, product && product[1]);
				if (product) {
					pendingProduct = !consent && product[1];
					collectProduct(doc, win, queue, settings, product[1], selection);
				}
				requestNonce();
			}
			// Native banners can call hrd.consent without a WordPress event.
			if ((identify || pendingProduct) && timers.setInterval) {
				consentTimer = timers.setInterval(checkConsent, 1000);
			}
		}

		function requestNonce() {
			requestJson(settings.fetch, endpoint('nonce'), function (data) {
				if (!data.nonce) {
					return;
				}
				nonce = 'nonce=' + encodeURIComponent(data.nonce);
				refresh();
				if (order) {
					requests.then(function () {
						var url = wcAjaxUrl(settings.homeUrl, 'hardal_analytics_purchase', { order_id: order.id });
						requestEvent(settings.fetch, url, queue, nonce + '&key=' + encodeURIComponent(order.key));
					});
				}
			}, '');
		}

		bindLeads(doc, win, queue);
		if (commerce) {
			if (win.jQuery && win.jQuery.fn) {
				['added_to_cart', 'removed_from_cart', 'updated_wc_div'].forEach(function (name) {
					win.jQuery(doc.body).on(name, refresh);
				});
			}
			doc.addEventListener('wc-blocks_added_to_cart', refresh);
			doc.addEventListener('wc-blocks_removed_from_cart', refresh);
			doc.addEventListener('click', queue.flush);
			watchCart(win, doc, refresh);
			if (win.addEventListener) {
				win.addEventListener('wc-blocks_store_sync_required', function (event) {
					if (event.detail && event.detail.type === 'from_iAPI') {
						refresh();
					}
				});
				win.addEventListener('pageshow', function (event) {
					if (event.persisted) {
						takeSelection(win, settings.homeUrl, null);
						refresh();
					}
				});
			}
		}
		doc.addEventListener('hardal_analytics_consent', checkConsent);
		doc.addEventListener('wp_listen_for_consent_change', checkConsent);
		doc.addEventListener('load', function (event) {
			if (attr(event.target, 'src').indexOf('/tracker.js') !== -1) {
				queue.flush();
				checkConsent();
			}
		}, true);
		win.hardalAnalyticsWoo = { queue: queue };
		queue.whenReady(start);
		return win.hardalAnalyticsWoo;
	}

	function collectionContext(root) {
		if (!root) {
			return null;
		}
		var heading = root.querySelector && root.querySelector('.wp-block-heading, :scope > h2, :scope > h3');
		var title = heading && heading.textContent ? heading.textContent.trim() : '';
		var id = '';
		try {
			var context = JSON.parse(attr(root, 'data-wp-context') || '{}');
			if (typeof context.collection === 'string') {
				id = context.collection.replace(/^woocommerce\/product-collection\//, '');
			}
		} catch (err) {
			// A heading can still identify the collection.
		}
		if (!id) {
			var match = (root.className || '').match(/(?:^|\s)(related|up-?sells|cross-sells)(?:\s|$)/);
			id = match && match[1].replace('up-sells', 'upsells');
		}
		var names = { related: 'Related Products', upsells: 'Upsells', 'cross-sells': 'Cross-sells' };
		var name = Object.prototype.hasOwnProperty.call(names, id) ? names[id] : id;
		return id || title ? { id: id || title, name: title || name } : null;
	}

	function listContext(doc, className) {
		var title = '';
		if (doc.querySelector) {
			var heading = doc.querySelector('.woocommerce-products-header__title, .page-title');
			title = heading && heading.textContent ? heading.textContent.replace(/^\s+|\s+$/g, '') : '';
		}
		if (className.indexOf('tax-product_cat') !== -1) {
			return { id: 'product_cat:' + termSlug(className, 'product_cat'), name: title || 'Category' };
		}
		if (className.indexOf('tax-product_tag') !== -1) {
			return { id: 'product_tag:' + termSlug(className, 'product_tag'), name: title || 'Tag' };
		}
		if (className.indexOf('search') !== -1) {
			return { id: 'search_results', name: title || 'Search Results' };
		}
		if (hasClass(className, 'post-type-archive-product')) {
			return { id: 'shop', name: title || 'Shop' };
		}
		return { id: 'products', name: title || 'Products' };
	}

	function termSlug(className, taxonomy) {
		var match = className.match(new RegExp('(?:^|\\s)term-([^\\s]+)'));
		return match ? match[1] : taxonomy;
	}

	function productCards(doc) {
		var cards = [];
		if (!doc.querySelectorAll) {
			return cards;
		}
		var nodes = doc.querySelectorAll('.products .product, .wc-block-product-template .product');
		for (var i = 0; i < nodes.length; i++) {
			var match = (nodes[i].className || '').match(/(?:^|\s)post-(\d+)(?:\s|$)/);
			if (match) {
				cards.push({ node: nodes[i], id: match[1] });
			}
		}
		return cards;
	}

	function takeSelection(win, home, id) {
		if (!consentGranted(win)) {
			return null;
		}
		try {
			var key = SELECTION_KEY + home;
			var raw = win.sessionStorage.getItem(key);
			if (!raw) {
				return null;
			}
			win.sessionStorage.removeItem(key);
			var entry = JSON.parse(raw);
			var navigation = win.performance && win.performance.getEntriesByType && win.performance.getEntriesByType('navigation')[0];
			var age = Date.now() - entry.ts;
			if (!id || (navigation && (navigation.type === 'back_forward' || navigation.type === 'reload')) ||
				entry.product_id !== id || typeof entry.ts !== 'number' || age < 0 || age >= 300000 ||
				typeof entry.item_list_id !== 'string' || typeof entry.item_list_name !== 'string') {
				return null;
			}
			return {
				product_id: id,
				item_list_id: entry.item_list_id, item_list_name: entry.item_list_name
			};
		} catch (err) {
			return null;
		}
	}

	function isProductLink(link, home, win) {
		var classes = link.className || '';
		if ((link.target && link.target !== '_self') || hasClass(classes, 'ajax_add_to_cart') || hasClass(classes, 'product_type_external')) {
			return false;
		}
		var href = link.href || attr(link, 'href');
		if (href) {
			try {
				var site = new URL(home, win.location && win.location.href);
				var target = new URL(href, site);
				if (target.origin !== site.origin || target.searchParams.has('add-to-cart')) {
					return false;
				}
			} catch (err) {
				return false;
			}
		}
		return hasClass(classes, 'woocommerce-LoopProduct-link') || hasClass(classes, 'woocommerce-loop-product__link') ||
			hasClass(classes, 'product_type_variable') || hasClass(classes, 'product_type_grouped') ||
			hasClass(classes, 'product_type_simple') || hasClass(classes, 'wc-block-components-product-button__button') ||
			(link.closest && link.closest('.wc-block-components-product-image, .wp-block-post-title'));
	}

	function bindSelectItem(doc, win, settings, queue, items) {
		var home = settings.homeUrl;
		doc.addEventListener('click', function (event) {
			if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) {
				return;
			}
			var link = event.target;
			while (link && link !== doc && link.tagName !== 'A') {
				link = link.parentNode;
			}
			if (!link || link === doc || !isProductLink(link, home, win)) {
				return;
			}
			var card = link.parentNode;
			while (card && card !== doc) {
				var classes = card.className || '';
				var match = classes.match(/(?:^|\s)post-(\d+)(?:\s|$)/);
				if (match && hasClass(classes, 'product')) {
					var list = card.hardalList;
					if (!list) {
						return;
					}
					var id = match[1];
					var selection = { product_id: id, item_list_id: list.id, item_list_name: list.name };
					if (consentGranted(win)) {
						try {
							selection.ts = Date.now();
							win.sessionStorage.setItem(SELECTION_KEY + home, JSON.stringify(selection));
							return;
						} catch (err) {
							delete selection.ts;
						}
					}
					// Send before navigation whenever the impression has already loaded.
					if (items[id]) {
						queue.enqueue('select_item', { item_list_id: list.id, item_list_name: list.name, items: [items[id]] });
					} else {
						requestEvent(settings.fetch, wcAjaxUrl(home, 'hardal_analytics_select_item', selection), queue);
					}
					return;
				}
				card = card.parentNode;
			}
		});
	}

	// Keep a current checkout snapshot so a submit can hand the event to
	// the tracker synchronously without racing navigation or an emptied cart.
	function bindCheckoutChoices(doc, win, settings, queue) {
		var checkout;
		var sent = {};
		var pending = {};
		var revision = 0;
		var begun = false;
		var watchingBlocks = false;
		var cartSignature;
		var gateway;
		var blockPaymentName = 'radio-control-wc-payment-method-options';
		var needsPayment;
		var rates = {};

		function send(field, value, key, id) {
			key = key || field;
			id = id || value;
			if (!value || sent[key] === id || (field === 'payment_type' && needsPayment === false)) {
				delete pending[key];
				return;
			}
			if (!checkout) {
				pending[key] = { field: field, value: value, id: id };
				return;
			}
			sent[key] = id;
			var payload = { items: checkout.items, value: checkout.value, currency: checkout.currency };
			if (checkout.coupon) {
				payload.coupon = checkout.coupon;
			}
			payload[field] = value;
			queue.enqueue(field === 'payment_type' ? 'add_payment_info' : 'add_shipping_info', payload);
		}

		function update() {
			var current = ++revision;
			checkout = null;
			requestJson(settings.fetch, wcAjaxUrl(settings.homeUrl, 'hardal_analytics_begin_checkout', {}), function (data) {
				if (current !== revision || !data.payload) {
					return;
				}
				if (!begun) {
					begun = true;
					queue.enqueue('begin_checkout', data.payload);
				}
				checkout = data.payload;
				Object.keys(pending).forEach(function (key) {
					var entry = pending[key];
					send(entry.field, entry.value, key, entry.id);
				});
				pending = {};
			}, '');
		}

		function choice(target) {
			var name = target && target.name || '';
			if (!target || !/^(radio|hidden|select-one)$/.test(target.type) || (target.type === 'radio' && !target.checked)) {
				return;
			}
			var shipping = name.match(/^shipping_method(?:\[(\d+)\])?$/);
			if (name === 'payment_method' || name === blockPaymentName) {
				send('payment_type', choiceLabel(target, true), 'payment_type', target.value);
			} else if (shipping) {
				send('shipping_tier', choiceLabel(target), 'package:' + (shipping[1] || '0'), target.value);
			}
		}

		// Observe confirmed store changes. Never read saved-token controls.
		function blocks(submitting) {
			var data = win.wp && win.wp.data;
			if (!data || !data.select) {
				return;
			}
			var cart = data.select('wc/store/cart');
			var payment = data.select('wc/store/payment');
			var state = cart && cart.getCartData && cart.getCartData();
			if (state) {
				var signature = JSON.stringify([state.totals, state.coupons, (state.items || []).map(function (item) {
					return [item.key, item.quantity, item.totals];
				})]);
				var changed = cartSignature !== undefined && signature !== cartSignature;
				var initial = cartSignature === undefined;
				cartSignature = signature;
				if (changed) {
					update();
				}
				if (!cart.isShippingRateBeingSelected || !cart.isShippingRateBeingSelected()) {
					(state.shippingRates || []).forEach(function (pkg) {
						var key = 'package:' + pkg.package_id;
						(pkg.shipping_rates || []).forEach(function (rate) {
							if (rate.selected) {
								if (submitting || (!initial && rates[key] !== rate.rate_id)) {
									send('shipping_tier', rate.name || rate.rate_id, key, rate.rate_id);
								}
								rates[key] = rate.rate_id;
							}
						});
					});
				}
				needsPayment = state.needsPayment;
				if (needsPayment === false) {
					delete pending.payment_type;
					gateway = undefined;
					return;
				}
			}
			if (payment && payment.getActivePaymentMethod) {
				var method = payment.getActivePaymentMethod();
				if (submitting || (gateway !== undefined && gateway !== method)) {
					var inputs = doc.querySelectorAll('input[name="' + blockPaymentName + '"]');
					var title = method;
					for (var i = 0; i < inputs.length; i++) {
						if (inputs[i].value === method) {
							title = choiceLabel(inputs[i], true);
							break;
						}
					}
					send('payment_type', title, 'payment_type', method);
				}
				gateway = method;
			}
		}

		function watchBlocks() {
			var data = win.wp && win.wp.data;
			if (data && data.subscribe && !(doc.querySelector && doc.querySelector('form.checkout.woocommerce-checkout'))) {
				watchingBlocks = true;
				blocks(false);
				data.subscribe(function () { blocks(false); });
			}
		}

		function submit() {
			if (watchingBlocks) {
				blocks(true);
			}
			var inputs = doc.querySelectorAll('input:checked, input[type="hidden"][name^="shipping_method"], select[name^="shipping_method"]');
			for (var i = 0; i < inputs.length; i++) {
				choice(inputs[i]);
			}
		}
		doc.addEventListener('change', function (event) {
			choice(event.target);
		});
		doc.addEventListener('submit', function (event) {
			if (hasClass(event.target.className, 'checkout') || hasClass(event.target.className, 'wc-block-checkout__form')) {
				submit();
			}
		}, true);
		doc.addEventListener('click', function (event) {
			if (event.target.closest && event.target.closest('#place_order, .wc-block-components-checkout-place-order-button')) {
				submit();
			}
		}, true);
		if (win.jQuery && win.jQuery.fn) {
			win.jQuery(doc.body).on('updated_checkout', update);
		}
		doc.addEventListener('wc-blocks_added_to_cart', update);
		doc.addEventListener('wc-blocks_removed_from_cart', update);
		if (doc.readyState === 'loading') {
			doc.addEventListener('DOMContentLoaded', watchBlocks);
		} else {
			watchBlocks();
		}
		update();
	}

	function bindLeads(doc, win, queue) {
		function send(detail, formId) {
			var id = detail.lead_id || (formId || 'lead') + '-' + Date.now() + '-' + Math.random().toString(36).slice(2);
			var payload = { lead_id: String(id) };
			if (typeof detail.lead_source === 'string' && detail.lead_source) {
				payload.lead_source = detail.lead_source;
			}
			if (typeof detail.value === 'number' && isFinite(detail.value)) {
				payload.value = detail.value;
			}
			if (typeof detail.currency === 'string' && detail.currency) {
				payload.currency = detail.currency;
			}
			queue.enqueue('generate_lead', payload);
		}

		function wpforms(event, response) {
			// Native success events also reach jQuery through its event wrapper.
			if (event.originalEvent) {
				return;
			}
			var result = response || event.detail || {};
			var data = result.data || result;
			send({ lead_id: data.entry_id, lead_source: 'WPForms' }, event.target && event.target.id);
		}

		doc.addEventListener('hardal_analytics_lead', function (event) {
			send(event.detail || {});
		});
		doc.addEventListener('wpcf7mailsent', function (event) {
			var detail = event.detail || {};
			var response = detail.apiResponse || {};
			send({ lead_id: response.submission_id || response.posted_data_id, lead_source: 'Contact Form 7' }, detail.contactFormId);
		});
		doc.addEventListener('wpformsAjaxSubmitSuccess', wpforms, true);
		var bound = false;
		function bindJQuery() {
			if (bound || !win.jQuery || !win.jQuery.fn) {
				return;
			}
			bound = true;
			win.jQuery(doc).on('wpformsAjaxSubmitSuccess', wpforms);
			win.jQuery(doc).on('gform_confirmation_loaded', function (event, formId) {
				send({ lead_source: 'Gravity Forms' }, formId);
			});
		}
		bindJQuery();
		if (!bound) {
			doc.addEventListener('DOMContentLoaded', bindJQuery);
			// Capture late script loads too, including deferred form bundles.
			doc.addEventListener('load', bindJQuery, true);
			if (win.addEventListener) {
				win.addEventListener('load', bindJQuery);
			}
		}
	}

	function bindExtras(doc, win, settings, queue) {
		function promotion(element) {
			var payload = {};
			['promotion_id', 'promotion_name', 'creative_name', 'creative_slot'].forEach(function (key) {
				var value = attr(element, 'data-hardal-' + key.replace('_', '-'));
				if (value) {
					payload[key] = value;
				}
			});
			return payload;
		}

		if (win.IntersectionObserver && doc.querySelectorAll) {
			var promos = doc.querySelectorAll('[data-hardal-promotion-id]');
			var observer = new win.IntersectionObserver(function (entries) {
				entries.forEach(function (entry) {
					if (entry.isIntersecting) {
						observer.unobserve(entry.target);
						queue.enqueue('view_promotion', promotion(entry.target));
					}
				});
			});
			for (var i = 0; i < promos.length; i++) {
				observer.observe(promos[i]);
			}
		}
		doc.addEventListener('click', function (event) {
			var node = event.target;
			while (node && node !== doc) {
				if (attr(node, 'data-hardal-promotion-id')) {
					var link = event.target;
					while (link && link !== doc && link.tagName !== 'A') {
						link = link.parentNode;
					}
					var navigating = false;
					if (link && link.href && !event.defaultPrevented && !event.ctrlKey && !event.metaKey &&
						!event.shiftKey && !event.altKey && !event.button && !(link.hasAttribute && link.hasAttribute('download'))) {
						var base = doc.querySelector('base[target]');
						var target = link.target || (base && base.target);
						if (!target || target.toLowerCase() === '_self') {
							try {
								var url = new URL(link.href, win.location.href);
								navigating = /^https?:$/.test(url.protocol) &&
									(url.origin !== win.location.origin || url.pathname !== win.location.pathname || url.search !== win.location.search);
							} catch (err) {
								// An invalid link still counts as a promotion click.
							}
						}
					}
					queue.enqueue('select_promotion', promotion(node), navigating);
					break;
				}
				node = node.parentNode;
			}
		});
		doc.addEventListener('hardal_analytics_added_to_wishlist', function (event) {
			var id = event.detail && event.detail.product_id;
			if (/^[1-9][0-9]*$/.test(id)) {
				requestEvent(settings.fetch, wcAjaxUrl(settings.homeUrl, 'hardal_analytics_view_item', { product_id: id }), queue, undefined, 'add_to_wishlist');
			}
		});
	}

	function choiceLabel(target, payment) {
		var label = target.labels && target.labels[0];
		// Hidden single rates have a sibling label but no associated labels.
		if (!label && target.nextElementSibling && target.nextElementSibling.tagName === 'LABEL') {
			label = target.nextElementSibling;
		}
		if (payment && label && label.querySelector) {
			label = label.querySelector('.wc-block-components-radio-control__label') || label;
		}
		if (label && label.textContent && label.textContent.trim()) {
			// WooCommerce appends the price and tax after the title's text node.
			var first = label.firstChild;
			var title = first && first.nodeType === 3 && (!payment || first.textContent.trim()) ? first.textContent : label.textContent;
			return title.trim().replace(/\s*:$/, '');
		}
		return attr(target, 'aria-label') || target.value || '';
	}

	function searchTermFromLocation(location, base) {
		var term = queryValue(location.search || '', 's');
		if (term || !base) {
			return term;
		}
		var path = (location.pathname || '').split('/' + base + '/');
		if (path.length === 2) {
			try {
				return decodeURIComponent(path[1].replace(/\/(page\/\d+\/?)?$/, '').replace(/\+/g, ' '));
			} catch (err) {
				return '';
			}
		}
		return '';
	}

	function queryValue(search, key) {
		var parts = String(search).replace(/^\?/, '').split('&');
		for (var i = 0; i < parts.length; i++) {
			var pair = parts[i].split('=');
			try {
				if (decodeURIComponent(pair.shift()) === key) {
					return decodeURIComponent(pair.join('=').replace(/\+/g, ' '));
				}
			} catch (err) {
				// Ignore malformed escape sequences in unrelated parameters.
			}
		}
		return '';
	}

	return {
		createQueue: createQueue,
		orderFromLocation: orderFromLocation,
		wcAjaxUrl: wcAjaxUrl,
		consentGranted: consentGranted,
		mount: mount
	};
});
