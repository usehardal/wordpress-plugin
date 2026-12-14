/**
 * Hardal WooCommerce events.
 *
 * Queues view_item, add_to_cart, begin_checkout, and purchase, then calls
 * hrd.track after tracker.js is ready. The file is the same for every visitor.
 * Payloads come from uncached wc-ajax responses, button data attributes, or
 * WooCommerce block events. Consent stays in consent-bridge.js.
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

	var DEFAULT_HRD_ATTEMPTS = 200;
	var DEFAULT_INTERVAL_MS = 50;
	var STORAGE_KEY = 'hardalAnalyticsWooQueue';

	/**
	 * @param {Window} win
	 * @param {Object=} options Timers and fetch for tests.
	 * @return {Object}
	 */
	function createQueue(win, options) {
		var settings = options || {};
		var setIntervalFn = settings.setInterval || function (fn, ms) {
			return win.setInterval(fn, ms);
		};
		var clearIntervalFn = settings.clearInterval || function (id) {
			win.clearInterval(id);
		};
		var maxHrdAttempts = settings.maxHrdAttempts || DEFAULT_HRD_ATTEMPTS;
		var intervalMs = settings.intervalMs || DEFAULT_INTERVAL_MS;
		var queue = [];
		var waiting = false;
		var attempts = 0;
		var timer = null;

		function ready() {
			return !!(win.hrd && typeof win.hrd.track === 'function');
		}

		function stopTimer() {
			if (timer !== null) {
				clearIntervalFn(timer);
				timer = null;
			}
			waiting = false;
		}

		function flush() {
			if (!ready()) {
				return false;
			}
			while (queue.length) {
				try {
					win.hrd.track(queue[0].name, queue[0].payload);
				} catch (err) {
					return false;
				}
				queue.shift();
			}
			return true;
		}

		function startTimer() {
			if (waiting) {
				return;
			}
			waiting = true;
			attempts = 0;
			timer = setIntervalFn(function () {
				attempts += 1;
				if (flush() || attempts >= maxHrdAttempts) {
					stopTimer();
				}
			}, intervalMs);
		}

		function pump() {
			if (flush()) {
				stopTimer();
				return;
			}
			startTimer();
		}

		function enqueue(name, payload) {
			if (!name || !payload) {
				return;
			}
			queue.push({ name: name, payload: payload });
			pump();
		}

		return {
			enqueue: enqueue,
			flush: flush,
			pending: function () {
				return queue.slice();
			}
		};
	}

	/**
	 * @param {number} price
	 * @return {number}
	 */
	function money(price) {
		var value = parseFloat(price);
		if (isNaN(value)) {
			value = 0;
		}
		return Math.round(value * 100) / 100;
	}

	/**
	 * @param {Element|Object} element
	 * @param {string} name
	 * @return {string}
	 */
	function attr(element, name) {
		if (!element) {
			return '';
		}
		if (typeof element.getAttribute === 'function') {
			var value = element.getAttribute(name);
			if (value) {
				return value;
			}
		}
		if (element.attrs && element.attrs[name]) {
			return String(element.attrs[name]);
		}
		return '';
	}

	/**
	 * @param {Element|Object} button
	 * @param {number|string=} quantityOverride
	 * @return {Object|null}
	 */
	function payloadFromButton(button, quantityOverride) {
		var element = button && button.jquery ? button[0] : button;
		if (element && element.get) {
			element = element.get(0);
		}
		var quantity = parseInt(quantityOverride || attr(element, 'data-quantity') || '1', 10);
		if (!quantity || quantity < 1) {
			quantity = 1;
		}
		var price = money(attr(element, 'data-hardal-price'));
		var item = {
			item_id: attr(element, 'data-hardal-item-id') || attr(element, 'data-product_id') || attr(element, 'data-product-id'),
			item_name: attr(element, 'data-hardal-item-name'),
			price: price,
			quantity: quantity
		};
		var category = attr(element, 'data-hardal-item-category');
		var brand = attr(element, 'data-hardal-item-brand');
		if (category) {
			item.item_category = category;
		}
		if (brand) {
			item.item_brand = brand;
		}
		if (!item.item_id) {
			return null;
		}
		return {
			currency: attr(element, 'data-hardal-currency'),
			value: money(price * quantity),
			items: [item]
		};
	}

	/**
	 * @param {Object} detail wc-blocks_added_to_cart detail.
	 * @return {Object|null}
	 */
	function payloadFromBlockDetail(detail) {
		if (!detail || typeof detail !== 'object') {
			return null;
		}
		if (detail.payload && detail.eventName) {
			return detail.payload;
		}
		var product = detail.product || {};
		var quantity = parseInt(detail.quantity || product.quantity || 1, 10);
		if (!quantity || quantity < 1) {
			quantity = 1;
		}
		var price = 0;
		var currency = product.currency || '';
		if (product.prices && product.prices.price !== undefined) {
			var minor = parseInt(product.prices.currency_minor_unit, 10);
			if (isNaN(minor)) {
				minor = 2;
			}
			price = money(parseFloat(product.prices.price) / Math.pow(10, minor));
			currency = product.prices.currency_code || currency;
		} else if (product.price !== undefined) {
			price = money(product.price);
		}
		var itemId = product.sku ? String(product.sku) : (product.id !== undefined ? String(product.id) : '');
		if (!itemId && product.item_id) {
			itemId = String(product.item_id);
		}
		if (!itemId) {
			return null;
		}
		var item = {
			item_id: itemId,
			item_name: product.name || product.item_name || '',
			price: price,
			quantity: quantity
		};
		if (product.item_category) {
			item.item_category = product.item_category;
		}
		if (product.item_brand) {
			item.item_brand = product.item_brand;
		}
		return {
			currency: currency,
			value: money(price * quantity),
			items: [item]
		};
	}

	/**
	 * @param {Object} queue
	 * @param {Element|Object} button
	 * @param {number|string=} quantity
	 * @return {void}
	 */
	function onAddedToCart(queue, button, quantity) {
		var payload = payloadFromButton(button, quantity);
		if (payload) {
			queue.enqueue('add_to_cart', payload);
		}
	}

	/**
	 * @param {Object} queue
	 * @param {Object} detail
	 * @return {void}
	 */
	function onBlockAddedToCart(queue, detail) {
		var payload = payloadFromBlockDetail(detail);
		if (!payload) {
			return;
		}
		var name = detail && detail.eventName ? detail.eventName : 'add_to_cart';
		queue.enqueue(name, payload);
	}

	/**
	 * @param {Location|Object} location
	 * @return {{id: string, key: string}|null}
	 */
	function orderFromLocation(location) {
		if (!location) {
			return null;
		}
		var path = location.pathname || '';
		var match = path.match(/order-received\/(\d+)/);
		var search = location.search || '';
		var key = '';
		var parts = search.replace(/^\?/, '').split('&');
		for (var i = 0; i < parts.length; i++) {
			var pair = parts[i].split('=');
			if (decodeURIComponent(pair[0] || '') === 'key') {
				key = decodeURIComponent(pair[1] || '');
			}
		}
		if (!match || !key) {
			return null;
		}
		return { id: match[1], key: key };
	}

	/**
	 * @param {Document} doc
	 * @return {string}
	 */
	function homeUrl(doc) {
		var link = doc.querySelector && doc.querySelector('link[rel="https://api.w.org/"]');
		if (link && link.href) {
			return link.href.replace(/\/wp-json\/?$/, '/');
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
		var base = home || '/';
		if (base.charAt(base.length - 1) !== '/') {
			base += '/';
		}
		var url = base + '?wc-ajax=' + encodeURIComponent(action);
		var key;
		for (key in params) {
			if (Object.prototype.hasOwnProperty.call(params, key) && params[key] !== undefined && params[key] !== null && params[key] !== '') {
				url += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(String(params[key]));
			}
		}
		return url;
	}

	/**
	 * @param {Function} fetchImpl
	 * @param {string} url
	 * @param {Object} queue
	 * @return {void}
	 */
	function requestEvent(fetchImpl, url, queue) {
		if (typeof fetchImpl !== 'function') {
			return;
		}
		fetchImpl(url).then(function (response) {
			return response && response.json ? response.json() : response;
		}).then(function (body) {
			var data = body && body.data ? body.data : body;
			if (data && data.event && data.payload) {
				queue.enqueue(data.event, data.payload);
			}
		}).catch(function () {
			return null;
		});
	}

	/**
	 * @param {Document} doc
	 * @param {Window} win
	 * @param {Object} queue
	 * @param {Object} options
	 * @return {void}
	 */
	function collectPage(doc, win, queue, options) {
		var settings = options || {};
		var fetchImpl = settings.fetch || (win && win.fetch ? win.fetch.bind(win) : null);
		var home = settings.homeUrl || homeUrl(doc);
		var body = doc.body;
		var className = body && body.className ? body.className : '';

		if (className.indexOf('single-product') !== -1) {
			var productMatch = className.match(/(?:^|\s)postid-(\d+)(?:\s|$)/);
			if (productMatch) {
				requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_view_item', { product_id: productMatch[1] }), queue);
			}
		}

		if (className.indexOf('woocommerce-cart') !== -1) {
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_view_cart', {}), queue);
		}

		if (className.indexOf('woocommerce-checkout') !== -1 && className.indexOf('woocommerce-order-received') === -1) {
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_begin_checkout', {}), queue);
			bindCheckoutChoices(doc, fetchImpl, home, queue);
		}

		if (isProductList(className, doc)) {
			var list = listContext(doc, className, win.location || {});
			var ids = productIds(doc);
			if (ids.length) {
				requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_item_list', {
					product_ids: ids.join(','),
					item_list_id: list.id,
					item_list_name: list.name
				}), queue);
			}
			bindSelectItem(doc, fetchImpl, home, queue, list);
		}

		var searchTerm = searchTermFromLocation(win.location || {});
		if (searchTerm && className.indexOf('search') !== -1) {
			queue.enqueue('search', { search_term: searchTerm });
		}

		var order = orderFromLocation(win.location || {});
		if (order) {
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_purchase', { order_id: order.id, key: order.key }), queue);
		}

		bindProductForm(doc, win, queue);
		replayStoredAdds(win, fetchImpl, home, queue);
	}

	/**
	 * @param {Document} doc
	 * @param {Function} fetchImpl
	 * @param {string} home
	 * @param {Object} queue
	 * @return {void}
	 */
	function bindProductForm(doc, win, queue) {
		if (!doc.querySelector) {
			return;
		}
		var form = doc.querySelector('form.cart');
		if (!form || typeof form.addEventListener !== 'function') {
			return;
		}
		form.addEventListener('submit', function () {
			var button = form.querySelector && form.querySelector('.single_add_to_cart_button');
			if (button && button.className && button.className.indexOf('ajax_add_to_cart') !== -1) {
				return;
			}
			var productId = fieldValue(form, 'product_id') || fieldValue(form, 'add-to-cart');
			var variationId = fieldValue(form, 'variation_id');
			var quantity = fieldValue(form, 'quantity') || '1';
			if (!productId) {
				return;
			}
			var params = { product_id: productId, quantity: quantity };
			if (variationId && variationId !== '0') {
				params.variation_id = variationId;
			}
			// The form navigates away. The next public page replays this once.
			rememberAdd(win, params);
			queue.flush();
		});
	}

	function rememberAdd(win, params) {
		var storage = win.sessionStorage;
		if (!storage || typeof storage.getItem !== 'function') {
			return;
		}
		var list = [];
		try {
			list = JSON.parse(storage.getItem(STORAGE_KEY) || '[]');
		} catch (err) {
			list = [];
		}
		if (!list || !list.length) {
			list = [];
		}
		list.push(params);
		storage.setItem(STORAGE_KEY, JSON.stringify(list));
	}

	/**
	 * @param {Element} form
	 * @param {string} name
	 * @return {string}
	 */
	function fieldValue(form, name) {
		if (!form.querySelector) {
			return '';
		}
		var field = form.querySelector('[name="' + name + '"]');
		if (!field) {
			return '';
		}
		return field.value || field.getAttribute('value') || '';
	}

	/**
	 * @param {Window} win
	 * @param {Function} fetchImpl
	 * @param {string} home
	 * @param {Object} queue
	 * @return {void}
	 */
	function replayStoredAdds(win, fetchImpl, home, queue) {
		var storage = win.sessionStorage;
		if (!storage || typeof storage.getItem !== 'function') {
			return;
		}
		var raw = storage.getItem(STORAGE_KEY);
		if (!raw) {
			return;
		}
		var list = [];
		try {
			list = JSON.parse(raw);
		} catch (err) {
			list = [];
		}
		storage.removeItem(STORAGE_KEY);
		if (!list || !list.length) {
			return;
		}
		for (var i = 0; i < list.length; i++) {
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_add_to_cart', list[i]), queue);
		}
	}

	/**
	 * @param {Window} win
	 * @param {Document} doc
	 * @param {Object=} options
	 * @return {Object}
	 */
	function mount(win, doc, options) {
		var queue = createQueue(win, options);
		var settings = options || {};

		var commerceEnabled = attr(doc.currentScript, 'data-hardal-commerce') !== 'off';

		function jqueryAdded(event, fragments, cartHash, button) {
			onAddedToCart(queue, button);
		}

		if (commerceEnabled && win.jQuery && win.jQuery.fn) {
			win.jQuery(doc.body).on('added_to_cart', jqueryAdded);
			win.jQuery(doc.body).on('removed_from_cart', function (event, fragments, cartHash, button) {
				var key = attr(button && button.jquery ? button[0] : button, 'data-cart_item_key');
				if (key) {
					onRemoveFromCart(win, doc, queue, key, settings);
				}
			});
		}
		if (commerceEnabled && doc.addEventListener) {
			doc.addEventListener('click', function (event) {
				var node = event.target;
				while (node && node !== doc) {
					if (node.tagName === 'A' && node.className && node.className.indexOf('remove') !== -1) {
						var href = node.getAttribute('href') || '';
						var key = queryValue(href, 'remove_item') || attr(node, 'data-cart_item_key');
						if (key) {
							onRemoveFromCart(win, doc, queue, key, settings);
						}
						break;
					}
					node = node.parentNode;
				}
			});
			doc.addEventListener('wc-blocks_added_to_cart', function (event) {
				onBlockAddedToCart(queue, event && event.detail);
			});
			doc.addEventListener('wc-blocks_removed_from_cart', function (event) {
				var detail = event && event.detail;
				var key = detail && (detail.cartItemKey || detail.cart_item_key);
				if (key) {
					onRemoveFromCart(win, doc, queue, key, settings);
				} else if (detail) {
					var removed = payloadFromBlockDetail(detail);
					if (removed) {
						queue.enqueue('remove_from_cart', removed);
					}
				}
			});
		}
		if (doc.addEventListener) {
			doc.addEventListener('hardal_analytics_consent', function () {
				maybeIdentify(win, settings);
			});
			doc.addEventListener('wp_listen_for_consent_change', function () {
				maybeIdentify(win, settings);
			});
			doc.addEventListener('load', function (event) {
				var target = event && event.target;
				var src = target && target.getAttribute && target.getAttribute('src');
				if (src && src.indexOf('/tracker.js') !== -1) {
					queue.flush();
					maybeIdentify(win, settings);
				}
			}, true);
		}

		if (!settings.skipCollect) {
			if (commerceEnabled) {
				collectPage(doc, win, queue, settings);
			}
			loadSession(win, doc, queue, settings, commerceEnabled);
		}

		return {
			queue: queue,
			onAddedToCart: function (button, quantity) {
				if (commerceEnabled) {
					onAddedToCart(queue, button, quantity);
				}
			},
			onBlockAddedToCart: function (detail) {
				if (commerceEnabled) {
					onBlockAddedToCart(queue, detail);
				}
			},
			maybeIdentify: function () {
				maybeIdentify(win, settings);
			}
		};
	}

	function consentGranted(win) {
		var status = null;
		if (win.hrd && typeof win.hrd.consentStatus === 'function') {
			try {
				status = win.hrd.consentStatus();
			} catch (err) {
				status = null;
			}
			if (status && status.data && status.data.consent === 'denied') {
				return false;
			}
			if (status && status.data && status.data.consent === 'granted') {
				return true;
			}
		}
		if (typeof win.wp_has_consent === 'function') {
			return !!win.wp_has_consent('statistics');
		}
		return false;
	}

	function maybeIdentify(win, options) {
		var settings = options || {};
		var state = settings.state || (settings.state = { identity: null, identified: false, granted: false });
		var granted = consentGranted(win);
		if (!granted) {
			state.identified = false;
			state.granted = false;
			return;
		}
		if (!state.identity || !win.hrd || typeof win.hrd.identify !== 'function') {
			return;
		}
		if (state.identified && state.granted) {
			return;
		}
		try {
			win.hrd.identify(state.identity.userId, state.identity.traits || {});
			state.identified = true;
			state.granted = true;
		} catch (err) {
			state.identified = false;
		}
	}

	function loadSession(win, doc, queue, options, commerceEnabled) {
		var settings = options || {};
		var fetchImpl = settings.fetch || (win && win.fetch ? win.fetch.bind(win) : null);
		var home = settings.homeUrl || homeUrl(doc);
		requestJson(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_session', {}), function (data) {
			if (!data) {
				return;
			}
			if (commerceEnabled && data.events && data.events.length) {
				for (var i = 0; i < data.events.length; i++) {
					queue.enqueue(data.events[i].event, data.events[i].payload);
				}
			}
			if (data.identify && data.identify.userId) {
				var state = settings.state || (settings.state = { identity: null, identified: false, granted: false });
				state.identity = data.identify;
				maybeIdentify(win, settings);
			}
		});
	}

	function requestJson(fetchImpl, url, done) {
		if (typeof fetchImpl !== 'function') {
			return;
		}
		fetchImpl(url).then(function (response) {
			return response && response.json ? response.json() : response;
		}).then(function (body) {
			done(body && body.data ? body.data : body);
		}).catch(function () {
			return null;
		});
	}

	function onRemoveFromCart(win, doc, queue, key, options) {
		var settings = options || {};
		var seen = settings.removed || (settings.removed = {});
		if (!key || seen[key]) {
			return;
		}
		seen[key] = true;
		var fetchImpl = settings.fetch || (win && win.fetch ? win.fetch.bind(win) : null);
		var home = settings.homeUrl || homeUrl(doc);
		requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_remove_from_cart', { cart_item_key: key }), queue);
	}

	function isProductList(className, doc) {
		if (className.indexOf('single-product') !== -1) {
			return false;
		}
		return className.indexOf('post-type-archive-product') !== -1 ||
			className.indexOf('tax-product_cat') !== -1 ||
			className.indexOf('tax-product_tag') !== -1 ||
			(className.indexOf('search') !== -1 && doc.querySelector && doc.querySelector('.products .product'));
	}

	function listContext(doc, className, location) {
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
		return { id: 'shop', name: title || 'Shop' };
	}

	function termSlug(className, taxonomy) {
		var match = className.match(new RegExp('(?:^|\\s)term-([^\\s]+)'));
		return match ? match[1] : taxonomy;
	}

	function productIds(doc) {
		var ids = [];
		if (!doc.querySelectorAll) {
			return ids;
		}
		var nodes = doc.querySelectorAll('.products .product, ul.products li.product');
		for (var i = 0; i < nodes.length; i++) {
			var match = (nodes[i].className || '').match(/(?:^|\s)post-(\d+)(?:\s|$)/);
			if (match) {
				ids.push(match[1]);
			}
		}
		return ids;
	}

	function bindSelectItem(doc, fetchImpl, home, queue, list) {
		if (!doc.addEventListener) {
			return;
		}
		doc.addEventListener('click', function (event) {
			var node = event.target;
			var link = null;
			while (node && node !== doc) {
				if (node.tagName === 'A' && node.className && node.className.indexOf('woocommerce-LoopProduct-link') !== -1) {
					link = node;
					break;
				}
				node = node.parentNode;
			}
			if (!link) {
				return;
			}
			var card = link.parentNode;
			var idMatch;
			while (card && card !== doc) {
				var classes = card.className || '';
				if (/(?:^|\s)product(?:\s|$)/.test(classes)) {
					idMatch = classes.match(/(?:^|\s)post-(\d+)(?:\s|$)/);
					if (idMatch) {
						break;
					}
				}
				card = card.parentNode;
			}
			if (!idMatch) {
				return;
			}
			var ids = productIds(doc);
			var index = 0;
			for (var i = 0; i < ids.length; i++) {
				if (ids[i] === idMatch[1]) {
					index = i;
				}
			}
			requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_select_item', {
				product_id: idMatch[1],
				index: String(index),
				item_list_id: list.id,
				item_list_name: list.name
			}), queue);
		});
	}

	function bindCheckoutChoices(doc, fetchImpl, home, queue) {
		if (!doc.addEventListener) {
			return;
		}
		var sent = { shipping: '', payment: '' };
		doc.addEventListener('change', function (event) {
			var target = event.target;
			if (!target) {
				return;
			}
			var name = target.name || '';
			if (name.indexOf('shipping_method') === 0 || (target.closest && target.closest('.wc-block-components-shipping-rates-control'))) {
				var tier = choiceLabel(target);
				if (tier && tier !== sent.shipping) {
					sent.shipping = tier;
					requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_shipping_info', { shipping_tier: tier }), queue);
				}
			}
			if (name === 'payment_method' || name === 'radio-control-wc-payment-method-options' || (target.closest && target.closest('.wc-block-checkout__payment-method'))) {
				var type = choiceLabel(target);
				if (type && type !== sent.payment) {
					sent.payment = type;
					requestEvent(fetchImpl, wcAjaxUrl(home, 'hardal_analytics_payment_info', { payment_type: type }), queue);
				}
			}
		});
	}

	function choiceLabel(target) {
		if (target.getAttribute && target.getAttribute('aria-label')) {
			return target.getAttribute('aria-label');
		}
		if (target.labels && target.labels[0] && target.labels[0].textContent) {
			return target.labels[0].textContent.replace(/^\s+|\s+$/g, '');
		}
		return target.value || '';
	}

	function searchTermFromLocation(location) {
		return queryValue(location.search || '', 's');
	}

	function queryValue(search, key) {
		var parts = String(search).replace(/^\?/, '').split('&');
		for (var i = 0; i < parts.length; i++) {
			var pair = parts[i].split('=');
			if (decodeURIComponent(pair[0] || '') === key) {
				return decodeURIComponent((pair[1] || '').replace(/\+/g, ' '));
			}
		}
		return '';
	}

	return {
		createQueue: createQueue,
		payloadFromButton: payloadFromButton,
		payloadFromBlockDetail: payloadFromBlockDetail,
		onAddedToCart: onAddedToCart,
		onBlockAddedToCart: onBlockAddedToCart,
		orderFromLocation: orderFromLocation,
		wcAjaxUrl: wcAjaxUrl,
		consentGranted: consentGranted,
		maybeIdentify: maybeIdentify,
		mount: mount
	};
});
