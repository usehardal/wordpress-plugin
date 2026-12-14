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
	maybeIdentify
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
