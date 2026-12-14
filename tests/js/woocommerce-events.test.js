'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {
	createQueue,
	payloadFromButton,
	payloadFromBlockDetail,
	onAddedToCart,
	onBlockAddedToCart,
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

test('WooCommerce block added_to_cart maps Store API prices and falls back to the product id', () => {
	const calls = [];
	const queue = createQueue({ hrd: { track: (name, payload) => calls.push(payload) } }, createScheduler());
	onBlockAddedToCart(queue, {
		quantity: 2,
		product: {
			id: 55,
			name: 'Hoodie',
			sku: '',
			prices: { price: '2500', currency_minor_unit: 2, currency_code: 'EUR' }
		}
	});
	assert.equal(calls[0].currency, 'EUR');
	assert.equal(calls[0].value, 50);
	assert.equal(calls[0].items[0].item_id, '55');
	assert.equal(calls[0].items[0].item_name, 'Hoodie');
	assert.equal(calls[0].items[0].quantity, 2);
	assert.equal(calls[0].items[0].price, 25);
	assert.equal(payloadFromBlockDetail({ product: {} }), null);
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
			const action = request.searchParams.get('wc-ajax').replace('hardal_analytics_', '');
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
	const { win, doc, emit, jquery, requests, tracked } = storefront();
	mount(win, doc);
	emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href: '?remove_item=classic' }) } });
	jquery.removed_from_cart(null, null, null, button({ 'data-cart_item_key': 'ajax' }));
	emit('wc-blocks_removed_from_cart', { detail: { cartItemKey: 'block' } });
	await settle();
	assert.deepEqual(requests.slice(1).map(url => url.href), ['classic', 'ajax', 'block'].map(key =>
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
	mounted.onBlockAddedToCart({ product: { id: 42 }, quantity: 1 });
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
