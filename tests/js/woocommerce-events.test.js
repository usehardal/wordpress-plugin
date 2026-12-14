'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {
	createQueue,
	payloadFromButton,
	onAddedToCart,
	orderFromLocation,
	consentGranted,
	maybeIdentify,
	mount
} = require('../../assets/js/woocommerce-events.js');

function createScheduler() {
	let nextId = 1;
	const timers = new Map();
	return {
		setInterval(fn) {
			const id = nextId++;
			timers.set(id, fn);
			return id;
		},
		clearInterval(id) {
			timers.delete(id);
		},
		tick() {
			for (const fn of [...timers.values()]) {
				fn();
			}
		},
		get size() {
			return timers.size;
		}
	};
}

function button(attrs) {
	return {
		getAttribute(name) {
			return attrs[name] || '';
		}
	};
}

test('calls hrd.track immediately and in order when the tracker is ready', () => {
	const calls = [];
	const win = { hrd: { track: (name, payload) => calls.push([name, payload.value]) } };
	const queue = createQueue(win, createScheduler());
	queue.enqueue('view_item', { currency: 'USD', value: 10, items: [] });
	queue.enqueue('add_to_cart', { currency: 'USD', value: 20, items: [] });
	assert.deepEqual(calls, [['view_item', 10], ['add_to_cart', 20]]);
});

test('flushes queued events in order after tracker.js loads', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = { hrd: null };
	const queue = createQueue(win, scheduler);
	queue.enqueue('view_item', { value: 1 });
	queue.enqueue('begin_checkout', { value: 2 });
	assert.deepEqual(calls, []);
	assert.equal(scheduler.size, 1);
	win.hrd = { track: (name, payload) => calls.push([name, payload.value]) };
	scheduler.tick();
	assert.deepEqual(calls, [['view_item', 1], ['begin_checkout', 2]]);
	assert.equal(scheduler.size, 0);
});

test('classic AJAX added_to_cart uses the button quantity and catalog attributes', () => {
	const calls = [];
	const queue = createQueue({ hrd: { track: (name, payload) => calls.push([name, payload]) } }, createScheduler());
	const element = button({
		'data-product_id': '15',
		'data-quantity': '3',
		'data-hardal-item-id': 'TEE-1',
		'data-hardal-item-name': 'Tee',
		'data-hardal-price': '19.99',
		'data-hardal-currency': 'USD',
		'data-hardal-item-category': 'Shirts'
	});
	onAddedToCart(queue, { jquery: true, 0: element, get: () => element });
	assert.equal(calls[0][0], 'add_to_cart');
	assert.equal(calls[0][1].value, 59.97);
	assert.equal(calls[0][1].items[0].quantity, 3);
	assert.equal(calls[0][1].items[0].item_id, 'TEE-1');
	assert.equal(calls[0][1].items[0].item_category, 'Shirts');
	assert.equal(payloadFromButton(element, 3).value, 59.97);
});

test('a thrown hrd.track is retried and does not skip the earlier event', () => {
	const calls = [];
	let attempts = 0;
	const scheduler = createScheduler();
	const win = {
		hrd: {
			track(name, payload) {
				attempts += 1;
				if (attempts === 1) {
					throw new Error('not ready');
				}
				calls.push([name, payload.value]);
			}
		}
	};
	const queue = createQueue(win, scheduler);
	queue.enqueue('view_item', { value: 1 });
	assert.deepEqual(calls, []);
	assert.equal(scheduler.size, 1);
	queue.enqueue('add_to_cart', { value: 2 });
	assert.deepEqual(calls, [['view_item', 1], ['add_to_cart', 2]]);
});

test('stops waiting after the attempt cap', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = { hrd: null };
	const queue = createQueue(win, { ...scheduler, maxHrdAttempts: 2 });
	queue.enqueue('purchase', { value: 9 });
	scheduler.tick();
	scheduler.tick();
	assert.equal(scheduler.size, 0);
	win.hrd = { track: (name) => calls.push(name) };
	scheduler.tick();
	assert.deepEqual(calls, []);
	queue.flush();
	assert.deepEqual(calls, ['purchase']);
});

test('identify runs only after consent is granted and again if consent is granted later', () => {
	const calls = [];
	const win = {
		hrd: {
			consentStatus: () => ({ data: { consent: 'denied' } }),
			identify: (userId, traits) => calls.push([userId, traits.email])
		},
		wp_has_consent: () => true
	};
	const options = { state: { identity: { userId: '42', traits: { email: 'alex@example.com' } }, identified: false, granted: false } };
	maybeIdentify(win, options);
	assert.deepEqual(calls, []);
	assert.equal(consentGranted(win), false);

	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	maybeIdentify(win, options);
	assert.deepEqual(calls, [['42', 'alex@example.com']]);
	maybeIdentify(win, options);
	assert.equal(calls.length, 1);

	win.hrd.consentStatus = () => ({ data: { consent: 'denied' } });
	maybeIdentify(win, options);
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	maybeIdentify(win, options);
	assert.deepEqual(calls, [['42', 'alex@example.com'], ['42', 'alex@example.com']]);
});

test('order-received URLs supply the order id and key', () => {
	assert.deepEqual(
		orderFromLocation({ pathname: '/checkout/order-received/1001/', search: '?key=wc_order_abc' }),
		{ id: '1001', key: 'wc_order_abc' }
	);
	assert.equal(orderFromLocation({ pathname: '/product/tee/', search: '' }), null);
});

function storefront(session = {}) {
	const listeners = {};
	const jquery = {};
	const requests = [];
	const tracked = [];
	const doc = {
		body: {},
		querySelector: selector => selector === 'link[rel="https://api.w.org/"]'
			? { href: 'https://example.com/store/wp-json/' } : null,
		addEventListener(name, handler) {
			(listeners[name] ||= []).push(handler);
		}
	};
	const win = {
		jQuery: Object.assign(() => ({ on(name, handler) { jquery[name] = handler; } }), { fn: {} }),
		hrd: { track: (...args) => tracked.push(args) },
		async fetch(url) {
			assert.equal(this, win);
			const request = new URL(url);
			requests.push(request);
			const action = (request.searchParams.get('wc-ajax') || request.searchParams.get('action')).replace('hardal_analytics_', '');
			return action === 'session' ? session : { event: action, payload: { items: [{ item_id: '42' }] } };
		}
	};
	function emit(name, event) {
		for (const handler of listeners[name] || []) {
			handler(event);
		}
	}
	return { win, doc, emit, jquery, requests, tracked, listeners };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('storefront removals use browser fetch and the WordPress subdirectory', async () => {
	const session = { cart: { block: { product_id: 42, quantity: 1 } } };
	const { win, doc, emit, jquery, requests, tracked } = storefront(session);
	mount(win, doc);
	emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href: '?remove_item=classic' }) } });
	jquery.removed_from_cart(null, null, null, button({ 'data-cart_item_key': 'ajax' }));
	await settle();
	session.cart = {};
	emit('wc-blocks_removed_from_cart', { detail: {} });
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	assert.deepEqual(requests.filter(url => url.searchParams.has('cart_item_key')).map(url => url.href), ['classic', 'ajax', 'block'].map(key =>
		'https://example.com/store/?wc-ajax=hardal_analytics_remove_from_cart&cart_item_key=' + key));
	assert.deepEqual(tracked.map(([name]) => name), Array(3).fill('remove_from_cart'));
});

test('select_item finds the product card above a standard WooCommerce loop link', async () => {
	const { win, doc, emit, requests, tracked } = storefront();
	const cards = [{ className: 'product post-12' }, { className: 'product post-42 type-product' }];
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = () => cards;
	mount(win, doc);
	const link = { tagName: 'A', className: 'woocommerce-LoopProduct-link woocommerce-loop-product__link', parentNode: cards[1] };
	emit('click', { target: { parentNode: link } });
	await settle();
	assert.deepEqual(Object.fromEntries(requests.at(-1).searchParams), {
		'wc-ajax': 'hardal_analytics_select_item', product_id: '42', index: '1', item_list_id: 'shop', item_list_name: 'Shop'
	});
	assert.equal(tracked.at(-1)[0], 'select_item');
});

test('identify-only mode skips commerce listeners, search, page requests and session events', async () => {
	const { win, doc, listeners, jquery, requests, tracked } = storefront({
		identify: { userId: '42' }, events: [{ event: 'view_cart', payload: {} }]
	});
	const identified = [];
	doc.currentScript = button({ 'data-hardal-commerce': 'off' });
	doc.body.className = 'search woocommerce-cart';
	win.location = { search: '?s=coffee' };
	win.wp_has_consent = () => true;
	win.hrd.identify = id => identified.push(id);
	const mounted = mount(win, doc);
	mounted.onAddedToCart(button({ 'data-product_id': '42' }), 1);

	await settle();
	assert.deepEqual(Object.keys(jquery), []);
	assert.deepEqual(Object.keys(listeners).sort(), ['hardal_analytics_consent', 'load', 'wp_listen_for_consent_change']);
	assert.deepEqual(requests.map(url => url.searchParams.get('wc-ajax')), ['hardal_analytics_session']);
	assert.deepEqual(tracked, []);
	assert.deepEqual(identified, ['42']);
});

test('tracker load retries a pending identity once and respects denied consent', async () => {
	for (const consent of ['granted', 'denied']) {
		const { win, doc, emit } = storefront({ identify: { userId: '42' } });
		const identified = [];
		delete win.hrd;
		win.wp_has_consent = () => true;
		mount(win, doc);
		await settle();
		win.hrd = {
			track() {},
			consentStatus: () => ({ data: { consent } }),
			identify: id => identified.push(id)
		};
		const target = button({ src: 'https://analytics.example.com/tracker.js' });
		emit('load', { target });
		emit('load', { target });
		assert.deepEqual(identified, consent === 'granted' ? ['42'] : []);
	}
});

test('plain permalinks use configured home for session and later requests, with discovery fallback', async () => {
	for (const configured of [true, false]) {
		const { win, doc, emit, requests } = storefront();
		doc.querySelector = selector => selector.startsWith('link') ? { href: 'https://example.com/wp/index.php?rest_route=/' } : null;
		if (configured) doc.currentScript = button({ 'data-hardal-home': 'https://example.com/shop/' });
		mount(win, doc);
		doc.currentScript = null;
		emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href: '?remove_item=k' }) } });
		const base = 'https://example.com/' + (configured ? 'shop' : 'wp') + '/?wc-ajax=hardal_analytics_';
		assert.deepEqual(requests.map(url => url.href), [base + 'session', base + 'remove_from_cart&cart_item_key=k']);
	}
});

test('without WooCommerce the admin AJAX success envelope identifies a consenting customer', async () => {
	const { win, doc, requests, tracked } = storefront({ success: true, data: { identify: { userId: '42' }, events: [] } });
	const admin = 'https://example.com/wp/wp-admin/admin-ajax.php';
	doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-admin-ajax': admin });
	const ids = [];
	win.wp_has_consent = () => true;
	win.hrd.identify = id => ids.push(id);
	mount(win, doc);
	await settle();
	assert.deepEqual(requests.map(url => url.href), [admin + '?action=hardal_analytics_session']);
	assert.deepEqual(ids, ['42']);
	assert.deepEqual(tracked, []);
});

test('Blocks uses the added quantity and variation even when the bridge repeats the event', async () => {
	const line = { product_id: 42, variation_id: 55, quantity: 3 };
	const session = { cart: { key: line } };
	const { win, doc, emit, requests, tracked } = storefront(session);
	mount(win, doc);
	await settle();
	session.cart = { key: { ...line, quantity: 5 } };
	emit('wc-blocks_added_to_cart', { detail: { preserveCartData: true } });
	emit('wc-blocks_added_to_cart', { detail: {} });
	await settle();
	const adds = requests.filter(url => url.searchParams.has('product_id'));
	assert.deepEqual(adds.map(url => Object.fromEntries(url.searchParams)), [{
		'wc-ajax': 'hardal_analytics_add_to_cart', product_id: '42', variation_id: '55', quantity: '2'
	}]);
	assert.deepEqual(tracked.map(([name]) => name), ['add_to_cart']);
});

test('classic and bridged adds report once in either listener order', async () => {
	for (const first of [true, false]) {
		const session = { cart: {} };
		const { win, doc, emit, jquery, tracked } = storefront(session);
		mount(win, doc);
		await settle();
		session.cart = { key: { product_id: 42, quantity: 1 } };
		const classic = () => jquery.added_to_cart(null, null, null, button({ 'data-product_id': '42' }));
		if (first) classic();
		emit('wc-blocks_added_to_cart', { detail: {} });
		if (!first) classic();
		await settle();
		assert.deepEqual(tracked.map(([name]) => name), ['add_to_cart']);
	}
});

test('a re-added Blocks line can be removed again after a bridged classic removal', async () => {
	const line = { product_id: 42, quantity: 1 };
	const session = { cart: { key: line } };
	const { win, doc, emit, jquery, tracked } = storefront(session);
	mount(win, doc);
	await settle();
	session.cart = {};
	jquery.removed_from_cart(null, null, null, button({ 'data-cart_item_key': 'key' }));
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	session.cart = { key: line };
	emit('wc-blocks_added_to_cart', { detail: { preserveCartData: false } });
	await settle();
	session.cart = {};
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['remove_from_cart', 'add_to_cart', 'remove_from_cart']);
});

test('classic remove links read absolute and relative URLs and fall back to the cart key', async () => {
	const { win, doc, emit, requests } = storefront();
	mount(win, doc);
	for (const href of ['https://example.com/cart/?remove_item=abc123&_wpnonce=nonce', '/cart/?remove_item=relative#cart', '/cart/#?remove_item=ignored']) {
		emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href, 'data-cart_item_key': 'fallback' }) } });
	}
	await settle();
	assert.deepEqual(requests.map(url => url.searchParams.get('cart_item_key')).filter(Boolean), ['abc123', 'relative', 'fallback']);
});

for (const accepted of [false, true]) {
	test(accepted ? 'confirmed form add tracks once across navigations' : 'rejected form add never tracks', async () => {
		const storage = new Map();
		const sessionStorage = {
			getItem: key => storage.get(key),
			setItem: (key, value) => storage.set(key, value),
			removeItem: key => storage.delete(key)
		};
		const page = storefront();
		page.win.sessionStorage = sessionStorage;
		let submit, field;
		const form = {
			querySelector: selector => selector === '[name="add-to-cart"]' ? { value: '42' } : null,
			addEventListener: (name, fn) => { if (name === 'submit') submit = fn; },
			appendChild: input => { field = input; }
		};
		const query = page.doc.querySelector;
		page.doc.querySelector = selector => selector === 'form.cart' ? form : query(selector);
		page.doc.createElement = () => ({});
		mount(page.win, page.doc);
		submit();
		await settle();
		assert.ok(field.value);
		assert.equal(field.name, 'hardal_form_add');
		assert.deepEqual(page.tracked, []);
		const payload = { currency: 'USD', value: 20, items: [{ item_id: '42', quantity: 2, price: 10 }] };
		const next = storefront({ events: accepted ? [{ event: 'add_to_cart', payload }] : [] });
		next.win.sessionStorage = sessionStorage;
		mount(next.win, next.doc);
		await settle();
		assert.equal(next.requests.length, 1);
		assert.equal(next.requests[0].searchParams.get('hardal_form_add'), field.value);
		assert.deepEqual(next.tracked, accepted ? [['add_to_cart', payload]] : []);
		const reload = storefront();
		reload.win.sessionStorage = sessionStorage;
		mount(reload.win, reload.doc);
		await settle();
		assert.equal(reload.requests[0].searchParams.has('hardal_form_add'), false);
		assert.deepEqual(reload.tracked, []);
	});
}

test('purchase resolves pretty and plain endpoints once and requires a key and numeric id', async () => {
	for (const [endpoint, pathname, search, expected] of [
		['', '/checkout/order-received/123/', '?key=wc_order_abc', true],
		['', '/', '?page_id=7&order-received=123&key=wc_order_abc', true],
		['order.done', '/checkout/order.done/123/', '?key=wc_order_abc', true],
		['thanks', '/', '?thanks=123&key=wc_order_abc', true],
		['thanks', '/thanks/123/', '?thanks=123&key=wc_order_abc', true],
		['order.done', '/checkout/orderXdone/123/', '?key=wc_order_abc', false],
		['thanks', '/', '?thanks=123', false],
		['thanks', '/', '?thanks=123x&key=wc_order_abc', false]
	]) {
		const { win, doc, requests, tracked } = storefront();
		doc.currentScript = button({ 'data-hardal-order-received': endpoint });
		win.location = { pathname, search };
		mount(win, doc);
		await settle();
		const purchases = requests.filter(url => url.searchParams.get('wc-ajax') === 'hardal_analytics_purchase');
		assert.deepEqual(purchases.map(url => Object.fromEntries(url.searchParams)), expected ? [
			{ 'wc-ajax': 'hardal_analytics_purchase', order_id: '123', key: 'wc_order_abc' }
		] : [], pathname + search);
		assert.deepEqual(tracked.map(call => call[0]), expected ? ['purchase'] : []);
	}
});
