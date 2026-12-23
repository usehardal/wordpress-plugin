'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {
	createQueue,
	consentGranted,
	mount
} = require('../../assets/js/woocommerce-events.js');

const { createScheduler, button, storefront, settle } = require('./storefront.js');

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

test('classic AJAX added_to_cart uses the confirmed button quantity and product attributes', async () => {
	const session = { events: [] };
	const { win, doc, jquery, tracked } = storefront(session);
	mount(win, doc);
	await settle();
	const element = button({ 'data-product_id': '15', 'data-quantity': '3' });
	const item = { item_id: 'TEE-1', item_name: 'Tee', quantity: 3, item_brand: '', item_category: 'Shirts', price: 19.99 };
	const payload = { currency: 'USD', value: 59.97, items: [item] };
	session.events = [{ event: 'add_to_cart', payload }];
	jquery.added_to_cart(null, null, null, { jquery: true, 0: element });
	await settle();
	assert.deepEqual(tracked, [['add_to_cart', payload]]);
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

function saveStatistics(win, value) {
	win.document = { cookie: 'wp_consent_statistics=' + value };
	win.wp_has_consent = () => value === 'allow';
}

test('classic navigation and AJAX removals use confirmed lines from the current store', async () => {
	const session = { events: [] };
	const { win, doc, emit, jquery, requests, tracked } = storefront(session);
	mount(win, doc);
	await settle();
	emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href: '?remove_item=classic' }) } });
	await settle();
	assert.deepEqual(tracked, [], 'a failed click must not report a removal');
	const removed = key => ({ event: 'remove_from_cart', payload: { items: [{ item_id: key }] } });
	session.events = [removed('ajax')];
	jquery.removed_from_cart(null, null, null, button({ 'data-cart_item_key': 'ajax' }));
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	session.events = [removed('block')];
	emit('wc-blocks_removed_from_cart', { detail: {} });
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	const next = storefront({ events: [removed('classic')] });
	mount(next.win, next.doc);
	await settle();
	assert.deepEqual(requests.map(url => url.href), Array(2).fill('https://example.com/store/?wc-ajax=hardal_analytics_session'));
	assert.deepEqual([...tracked, ...next.tracked].map(([name, data]) => [name, data.items[0].item_id]),
		['ajax', 'block', 'classic'].map(key => ['remove_from_cart', key]));
});

test('select_item finds the product card above a standard WooCommerce loop link', async () => {
	const page = storefront();
	const { win, doc, emit } = page;
	const storage = tabStorage();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.sessionStorage = storage;
	const cards = [{ className: 'product post-12' }, { className: 'product post-42 type-product' }];
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = () => cards;
	mount(win, doc);
	const link = { tagName: 'A', className: 'woocommerce-LoopProduct-link woocommerce-loop-product__link', parentNode: cards[1] };
	emit('click', { target: { parentNode: link } });
	await settle();
	assert.equal(page.requests.some(url => url.href.includes('select_item')), false);
	assert.deepEqual(page.tracked.map(([name]) => name), ['view_item_list', 'select_item']);
	assert.equal(page.tracked[1][1].items[0].item_id, '42');
	assert.equal(storage.values.size, 0);
});

test('identify-only mode skips commerce listeners, search, page requests and session events', async () => {
	const { win, doc, listeners, jquery, requests, tracked } = storefront({
		identify: { userId: '42' }, events: [{ event: 'view_cart', payload: {} }]
	});
	const identified = [];
	doc.currentScript = button({ 'data-hardal-page': JSON.stringify({ identify: { userId: '42' } }), 'data-hardal-commerce': 'off' });
	doc.body.className = 'search woocommerce-cart';
	win.location = { search: '?s=coffee' };
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	saveStatistics(win, 'allow');
	win.hrd.identify = id => identified.push(id);
	mount(win, doc);

	await settle();
	assert.deepEqual(Object.keys(jquery).sort(), ['gform_confirmation_loaded', 'wpformsAjaxSubmitSuccess']);
	assert.deepEqual(Object.keys(listeners).sort(), [
		'hardal_analytics_consent', 'hardal_analytics_lead', 'load', 'wp_listen_for_consent_change',
		'wpcf7mailsent', 'wpformsAjaxSubmitSuccess'
	]);
	assert.deepEqual(requests, []);
	assert.deepEqual(tracked, []);
	assert.deepEqual(identified, ['42']);
});

test('tracker load retries a pending identity once and respects denied consent', async () => {
	for (const consent of ['granted', 'denied']) {
		const { win, doc, emit } = storefront({ identify: { userId: '42' } });
		const identified = [];
		delete win.hrd;
		saveStatistics(win, 'allow');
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
		await settle();
		assert.deepEqual(identified, consent === 'granted' ? ['42'] : []);
	}
});

test('plain permalinks use configured home for session and later requests, with discovery fallback', async () => {
	for (const configured of [true, false]) {
		const { win, doc, emit, requests } = storefront();
		doc.querySelector = selector => selector.startsWith('link') ? { href: 'https://example.com/wp/index.php?rest_route=/' } : null;
		if (configured) doc.currentScript = button({ 'data-hardal-page': JSON.stringify({ nonce: 'fresh' }), 'data-hardal-home': 'https://example.com/shop/' });
		mount(win, doc);
		doc.currentScript = null;
		emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href: '?remove_item=k' }) } });
		const base = 'https://example.com/' + (configured ? 'shop' : 'wp') + '/?wc-ajax=hardal_analytics_';
		await settle();
		emit('wc-blocks_removed_from_cart', {});
		await settle();
		assert.deepEqual(requests.map(url => url.href), [base + 'session']);
	}
});

test('without WooCommerce a rendered account event identifies a consenting customer', async () => {
	const { win, doc, requests, tracked } = storefront();
	doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-page': JSON.stringify({ identify: { userId: '42' } }) });
	const ids = [];
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	saveStatistics(win, 'allow');
	win.hrd.identify = id => ids.push(id);
	mount(win, doc);
	await settle();
	assert.deepEqual(requests, []);
	assert.deepEqual(ids, ['42']);
	assert.deepEqual(tracked, []);
});

test('Blocks keeps the confirmed added quantity and discounted price when the bridge repeats', async () => {
	const session = { events: [] };
	const { win, doc, emit, requests, tracked } = storefront(session);
	mount(win, doc);
	await settle();
	const payload = { currency: 'KWD', value: 1.234, items: [{ item_id: '55', price: 0.617, quantity: 2 }] };
	session.events = [{ event: 'add_to_cart', payload }];
	emit('wc-blocks_added_to_cart', { detail: { preserveCartData: true } });
	emit('wc-blocks_added_to_cart', { detail: {} });
	await settle();
	assert.equal(requests.length, 1);
	assert.deepEqual(tracked, [['add_to_cart', payload]]);
});

test('classic and bridged adds report once in either listener order and ignore stale button prices', async () => {
	for (const first of [true, false]) {
		const session = { events: [] };
		const { win, doc, emit, jquery, tracked } = storefront(session);
		mount(win, doc);
		await settle();
		const payload = { currency: 'EUR', value: 9, items: [{ item_id: '42', price: 9, quantity: 1 }] };
		session.events = [{ event: 'add_to_cart', payload }];
		const classic = () => jquery.added_to_cart(null, null, null, button({ 'data-product_id': '42', 'data-hardal-price': '99' }));
		if (first) classic();
		emit('wc-blocks_added_to_cart', { detail: {} });
		if (!first) classic();
		await settle();
		assert.deepEqual(tracked, [['add_to_cart', payload]]);
	}
});

test('a re-added Blocks line can be removed again after a bridged classic removal', async () => {
	const session = { events: [] };
	const { win, doc, emit, jquery, tracked } = storefront(session);
	mount(win, doc);
	await settle();
	const removed = { event: 'remove_from_cart', payload: { items: [{ item_id: '42' }] } };
	session.events = [removed];
	jquery.removed_from_cart(null, null, null, button({ 'data-cart_item_key': 'key' }));
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	session.events = [{ event: 'add_to_cart', payload: removed.payload }];
	emit('wc-blocks_added_to_cart', { detail: { preserveCartData: false } });
	await settle();
	session.events = [removed];
	emit('wc-blocks_removed_from_cart', { detail: {} });
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['remove_from_cart', 'add_to_cart', 'remove_from_cart']);
});

test('classic cart changes are consumed once and history restores do not repeat page views', async () => {
	const session = { events: [] };
	const page = storefront(session);
	const { win, doc, emit, jquery, tracked } = page;
	win.addEventListener = doc.addEventListener;
	doc.body.className = 'woocommerce-cart';
	mount(win, doc);
	await settle();
	for (const href of ['https://example.com/cart/?remove_item=abc123&_wpnonce=nonce', '/cart/?remove_item=relative#cart', '/cart/#?remove_item=ignored']) {
		emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href, 'data-cart_item_key': 'fallback' }) } });
		session.events = [{ event: 'remove_from_cart', payload: { items: [{ item_id: '42' }] } }];
		jquery.updated_wc_div();
		await settle();
	}
	session.events = [];
	emit('pageshow', { persisted: true });
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['view_cart', 'remove_from_cart', 'remove_from_cart', 'remove_from_cart']);
});

test('pretty and plain URLs cannot trigger a purchase without a rendered event', async () => {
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
		const events = expected ? [{ event: 'purchase', payload: { transaction_id: '123' } }] : [];
		const { win, doc, requests, tracked } = storefront({ events });
		win.location = { pathname, search };
		mount(win, doc);
		await settle();
		assert.deepEqual(requests, [], endpoint);
		assert.deepEqual(tracked.map(call => call[0]), expected ? ['purchase'] : []);
	}
});

function tabStorage() {
	const values = new Map();
	return {
		values,
		getItem: key => values.get(key),
		setItem: (key, value) => values.set(key, value),
		removeItem: key => values.delete(key)
	};
}

test('stale selection storage is never read, replayed or cleared', () => {
	const { win, doc, tracked } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	Object.defineProperty(win, 'sessionStorage', { get() { assert.fail('storage access'); } });
	doc.body.className = 'single-product postid-42';
	mount(win, doc);
	assert.deepEqual(tracked.map(([name]) => name), ['view_item']);
});

test('storage and consent getters can throw without breaking the storefront', async () => {
	const { win, doc, tracked } = storefront();
	Object.defineProperty(win, 'sessionStorage', { get() { throw Error('blocked'); } });
	win.wp_has_consent = () => { throw Error('cookie'); };
	win.location = { search: '?%xy=s&s=green+tea%3D1' };
	doc.body.className = 'search';
	assert.equal(consentGranted(win), false);
	mount(win, doc);
	await settle();
	assert.deepEqual(tracked, [['search', { search_term: 'green tea=1' }]]);
});

test('the bounded event queue survives timeout, repeated mounting and a late tracker', async () => {
	const { win, doc, emit, requests, tracked } = storefront({ events: [{ event: 'purchase', payload: { transaction_id: '42' } }] });
	const scheduler = createScheduler();
	delete win.hrd;
	win.location = { pathname: '/order-received/42/', search: '?key=wc_example' };
	const options = { ...scheduler, maxHrdAttempts: 1 };
	const { queue } = mount(win, doc, options);
	mount(win, doc, options);
	for (let i = 0; i < 400; i++) queue.enqueue('view_item', { value: i });
	scheduler.tick();
	assert.equal(scheduler.size, 0);
	assert.ok(queue.pending().length <= 100);
	assert.equal(requests.length, 0, 'do not consume one-time records without a tracker');
	win.hrd = { track: (...args) => tracked.push(args) };
	emit('load', { target: button({ src: '/tracker.js' }) });
	emit('load', { target: button({ src: '/tracker.js' }) });
	await settle();
	assert.equal(tracked.filter(([event]) => event === 'purchase').length, 1);
	assert.equal(tracked.filter(([event]) => event === 'view_item').at(-1)[1].value, 399);
	assert.deepEqual(requests, []);
});

test('a purchase is reported sent only after hrd.track takes it, with the order key in the POST body only', async () => {
	const purchase = { event: 'purchase', payload: { transaction_id: '123', items: [{ item_id: '42' }] } };
	const { win, doc, emit, requests, tracked } = storefront({ events: [purchase], order: 123 });
	const scheduler = createScheduler();
	delete win.hrd;
	win.location = { pathname: '/checkout/order-received/123/', search: '?key=wc_order_a%2Bb' };
	mount(win, doc, { ...scheduler, maxHrdAttempts: 1 });
	scheduler.tick();
	await settle();
	assert.deepEqual(requests, [], 'a blocked tracker leaves the order unsent');

	let fail = true;
	win.hrd = { track: (...args) => { if (fail) throw Error('busy'); tracked.push(args); } };
	emit('load', { target: button({ src: '/tracker.js' }) });
	await settle();
	assert.deepEqual(requests, [], 'a failed hand-over is not reported');
	fail = false;
	emit('load', { target: button({ src: '/tracker.js' }) });
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['purchase']);
	assert.equal(requests.length, 1);
	assert.equal(requests[0].searchParams.get('wc-ajax'), 'hardal_analytics_purchase_sent');
	assert.equal(requests[0].search.includes('wc_order'), false);
	assert.equal(requests[0].options.method, 'POST');
	assert.equal(requests[0].options.keepalive, true);
	assert.equal(requests[0].options.headers['X-Hardal-Request'], '1');
	assert.equal(requests[0].options.body, 'order_id=123&key=wc_order_a%2Bb&nonce=fresh');

	const plain = storefront({ events: [purchase] });
	plain.win.location = { pathname: '/checkout/order-received/123/', search: '?key=wc_order_abc' };
	mount(plain.win, plain.doc);
	await settle();
	assert.deepEqual(plain.tracked.map(([name]) => name), ['purchase']);
	assert.deepEqual(plain.requests, [], 'no rendered order, no report');
});

test('a pending order-received page asks for the purchase until it is paid, sends it once and reports it sent', async () => {
	const purchase = { transaction_id: '123', items: [{ item_id: '42' }] };
	const { win, doc, requests, tracked } = storefront({ pending_order: 123 });
	const scheduler = createScheduler();
	let paid = false;
	const fetch = win.fetch;
	win.fetch = async (url, options) => {
		if (url.includes('hardal_analytics_paid_purchase')) {
			requests.push(Object.assign(new URL(url), { options }));
			return { success: true, data: paid ? { event: 'purchase', payload: purchase } : { event: null, payload: null } };
		}
		return fetch.call(win, url, options);
	};
	win.location = { pathname: '/checkout/order-received/123/', search: '?key=wc_order_a%2Bb' };
	mount(win, doc, scheduler);
	await settle();
	assert.equal(requests.length, 1, 'asks once on load');
	assert.equal(requests[0].search.includes('wc_order'), false);
	assert.equal(requests[0].options.method, 'POST');
	assert.equal(requests[0].options.body, 'order_id=123&key=wc_order_a%2Bb&nonce=fresh');
	scheduler.tick();
	await settle();
	assert.equal(requests.length, 2);
	assert.deepEqual(tracked, []);

	paid = true;
	scheduler.tick();
	await settle();
	assert.deepEqual(tracked, [['purchase', purchase]]);
	assert.deepEqual(requests.slice(2).map(url => url.searchParams.get('wc-ajax')), ['hardal_analytics_paid_purchase', 'hardal_analytics_purchase_sent']);
	assert.equal(requests[3].options.body, 'order_id=123&key=wc_order_a%2Bb&nonce=fresh');
	scheduler.tick();
	await settle();
	assert.equal(requests.length, 4, 'stops asking once paid');
	assert.equal(tracked.length, 1);
});

test('paid purchase and its keepalive report each retry once and share the refreshed nonce with cart requests', async () => {
	const { win, doc, requests, tracked, jquery } = storefront({ pending_order: 123 });
	const scheduler = createScheduler();
	win.location = { search: '?key=wc_order_a%2Bb' };
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const result = await fetch(url, options);
		if (requests.length === 2) return { success: true, data: { event: 'purchase', payload: { transaction_id: '123' } } };
		if (requests.length > 4) return result;
		return { success: false, data: { code: 'invalid_nonce', nonce: 'new+' + requests.length } };
	};
	mount(win, doc, scheduler);
	await settle();
	scheduler.tick();
	await settle();
	assert.deepEqual(tracked, [['purchase', { transaction_id: '123' }]]);
	assert.deepEqual(requests.map(url => url.searchParams.get('wc-ajax')), [
		'hardal_analytics_paid_purchase', 'hardal_analytics_paid_purchase',
		'hardal_analytics_purchase_sent', 'hardal_analytics_purchase_sent'
	]);
	assert.deepEqual(requests.map(url => url.options.body), ['fresh', 'new%2B1', 'new%2B1', 'new%2B3']
		.map(nonce => 'order_id=123&key=wc_order_a%2Bb&nonce=' + nonce));
	assert.ok(requests.slice(2).every(url => url.options.keepalive));
	jquery.added_to_cart();
	await settle();
	assert.equal(requests[4].options.body, 'nonce=new%2B4');
});

test('payment polling stops when a nonce is unavailable or rejected twice', async () => {
	for (const nonce of ['', 'replacement']) {
		const { win, doc, requests } = storefront({ pending_order: 123 });
		const scheduler = createScheduler();
		win.location = { search: '?key=wc_order_abc' };
		const fetch = win.fetch.bind(win);
		win.fetch = async (url, options) => {
			const result = await fetch(url, options);
			if (requests.length > 2) return result;
			return { success: false, data: { code: 'invalid_nonce', nonce } };
		};
		mount(win, doc, scheduler);
		await settle();
		scheduler.tick();
		await settle();
		assert.equal(requests.length, nonce ? 2 : 1);
		assert.equal(scheduler.size, 0);
	}
});

test('checkout refresh retries once with the new nonce and stops on a second rejection', async () => {
	const { win, doc, jquery, requests } = storefront();
	doc.body.className = 'woocommerce-checkout';
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const result = await fetch(url, options);
		if (requests.length > 3) return result;
		return { success: false, data: { code: 'invalid_nonce', nonce: 'checkout+' + requests.length } };
	};
	mount(win, doc);
	jquery.applied_coupon_in_checkout();
	jquery.updated_checkout();
	await settle();
	assert.deepEqual(requests.map(url => url.options.body), ['nonce=fresh', 'nonce=checkout%2B1']);
	assert.ok(requests.every(url => url.searchParams.get('wc-ajax') === 'hardal_analytics_begin_checkout' && url.options.method === 'POST'));
});

test('a cached page without a nonce starts no private requests or payment polling', async () => {
	for (const page of [
		{ pending_order: 123 },
		{ order: 123, events: [{ event: 'purchase', payload: { transaction_id: '123' } }] },
		{ events: [{ event: 'begin_checkout', payload: { items: [{}] } }] }
	]) {
		const { win, doc, requests, jquery } = storefront();
		const scheduler = createScheduler();
		win.location = { search: '?key=wc_order_abc' };
		doc.currentScript = button({ 'data-hardal-page': JSON.stringify(page) });
		mount(win, doc, scheduler);
		if (page.events?.[0].event === 'begin_checkout') {
			jquery.applied_coupon_in_checkout();
			jquery.updated_checkout();
		}
		scheduler.tick();
		await settle();
		assert.deepEqual(requests, []);
		assert.equal(scheduler.size, 0);
	}
});

test('a pending order stops asking after the attempt cap and never asks without the order key', async () => {
	const { win, doc, requests } = storefront({ pending_order: 123 });
	const scheduler = createScheduler();
	win.location = { pathname: '/checkout/order-received/123/', search: '?key=wc_order_abc' };
	mount(win, doc, { ...scheduler, maxPaidAttempts: 3 });
	await settle();
	for (let i = 0; i < 5; i++) {
		scheduler.tick();
		await settle();
	}
	assert.equal(requests.filter(url => url.searchParams.get('wc-ajax') === 'hardal_analytics_paid_purchase').length, 3);
	assert.equal(scheduler.size, 0);

	const keyless = storefront({ pending_order: 123 });
	keyless.win.location = { pathname: '/checkout/order-received/123/', search: '' };
	mount(keyless.win, keyless.doc, createScheduler());
	await settle();
	assert.deepEqual(keyless.requests, []);
});

test('session is same-origin and private, and a stale tracker grant cannot override denial', async () => {
	const { win, doc, emit, requests } = storefront({ identify: { userId: '42' } });
	const ids = [];
	win.hrd.identify = id => ids.push(id);
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	saveStatistics(win, 'deny');
	mount(win, doc);
	emit('wc-blocks_added_to_cart', {});
	await settle();
	assert.deepEqual(ids, []);
	assert.equal(requests[0].options.method, 'POST');
	assert.equal(requests[0].options.mode, 'same-origin');
	assert.equal(requests[0].options.cache, 'no-store');
	assert.equal(requests[0].options.headers['X-Hardal-Request'], '1');
	assert.equal(requests[0].options.body.includes('identify=1'), false);
	saveStatistics(win, 'allow');
	emit('hardal_analytics_consent', { detail: { consent: 'granted' } });
	await settle();
	assert.deepEqual(ids, ['42']);
	assert.deepEqual(requests.map(url => url.options.body), ['nonce=fresh']);
});

for (const type of ['radio', 'hidden']) {
	test('classic ' + type + ' shipping uses the method title without price or tax', async () => {
		const { win, doc, emit, tracked } = storefront();
		doc.body.className = 'woocommerce-checkout';
		const label = {
			tagName: 'LABEL', textContent: 'Flat rate: $5.00 (incl. tax)',
			firstChild: { nodeType: 3, textContent: 'Flat rate: ' }
		};
		const rate = {
			name: 'shipping_method[0]', type, checked: type === 'radio', value: 'flat_rate:1',
			labels: type === 'radio' ? [label] : null, nextElementSibling: label
		};
		doc.querySelectorAll = selector => selector.includes('input:checked') ? [rate] : [];
		mount(win, doc);
		await settle();
		if (type === 'radio') emit('change', { target: rate });
		emit('submit', { target: { className: 'checkout' } });
		assert.deepEqual(tracked.filter(([name]) => name === 'add_shipping_info').map(([, data]) => data.shipping_tier), ['Flat rate']);
	});
}

test('checkout never reads payment fields and sends the default choices once on submit', async () => {
	const page = storefront();
	const { win, doc, emit, tracked, requests } = page;
	doc.body.className = 'woocommerce-checkout';
	const payment = { name: 'payment_method', type: 'radio', checked: true, value: 'cod' };
	const shipping = { name: 'shipping_method[0]', type: 'hidden', value: 'pickup' };
	doc.querySelectorAll = () => [payment, shipping];
	mount(win, doc);
	await settle();
	emit('change', { target: { name: 'card', type: 'text', value: 'private', closest: () => true } });
	emit('submit', { target: { className: 'checkout' } });
	emit('submit', { target: { className: 'checkout' } });
	await settle();
	assert.equal(requests.some(url => url.href.includes('private')), false);
	assert.deepEqual(tracked.map(([event, data]) => [event, data.payment_type || data.shipping_tier]),
		[['begin_checkout', undefined], ['add_payment_info', 'cod'], ['add_shipping_info', 'pickup']]);
});

test('Contact Form 7 mail success uses the submission ID without sending form fields', () => {
	const { win, doc, emit, tracked } = storefront();
	delete win.jQuery;
	mount(win, doc);
	for (const apiResponse of [{ submission_id: 51 }, { posted_data_id: 52 }]) {
		emit('wpcf7mailsent', { detail: { contactFormId: 8, apiResponse, inputs: [{ value: 'private' }] } });
	}
	assert.deepEqual(tracked, [
		['generate_lead', { lead_id: '51', lead_source: 'Contact Form 7' }],
		['generate_lead', { lead_id: '52', lead_source: 'Contact Form 7' }]
	]);
});

test('WPForms AJAX success uses the entry ID once for each jQuery or DOM event', () => {
	const { win, doc, emit, jquery, tracked } = storefront();
	mount(win, doc);
	const target = { id: 'wpforms-form-8' };
	jquery.wpformsAjaxSubmitSuccess({ target }, { data: { entry_id: 91 } });
	const native = { target, detail: { data: { entry_id: 92 } } };
	emit('wpformsAjaxSubmitSuccess', native);
	jquery.wpformsAjaxSubmitSuccess({ target, originalEvent: native });
	assert.deepEqual(tracked, [
		['generate_lead', { lead_id: '91', lead_source: 'WPForms' }],
		['generate_lead', { lead_id: '92', lead_source: 'WPForms' }]
	]);
});

test('Gravity Forms confirmations use the supplied ID for the same form', () => {
	const { win, doc, jquery, tracked } = storefront();
	mount(win, doc);
	jquery.gform_confirmation_loaded({}, 17);
	jquery.gform_confirmation_loaded({}, 17);
	assert.equal(tracked.length, 2);
	for (const [name, payload] of tracked) {
		assert.equal(name, 'generate_lead');
		assert.equal(payload.lead_source, 'Gravity Forms');
		assert.equal(payload.lead_id, '17');
	}
});

test('hardal_analytics_lead waits for the tracker with commerce and identify off', () => {
	const { win, doc, emit, tracked, requests, nonces } = storefront();
	const tracker = win.hrd;
	delete win.hrd;
	delete win.jQuery;
	doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-identify': 'off' });
	const { queue } = mount(win, doc);
	const detail = { lead_id: 'quote-7', lead_source: 'Quote', value: 0, currency: 'USD' };
	emit('hardal_analytics_lead', { detail: { ...detail, email: 'private' } });
	emit('hardal_analytics_added_to_wishlist', { detail: { product_id: 42 } });
	assert.deepEqual(tracked, []);
	assert.deepEqual(queue.pending(), [{ name: 'generate_lead', payload: detail }]);
	win.hrd = tracker;
	emit('load', { target: button({ src: 'https://example.com/tracker.js' }) });
	assert.deepEqual(tracked, [['generate_lead', detail]]);
	assert.deepEqual(nonces, []);
	assert.deepEqual(requests, []);
});

test('annotated promotions and confirmed wishlist additions use the standard events', async () => {
	const { win, doc, emit, tracked } = storefront();
	const promo = button({ 'data-hardal-promotion-id': 'sale', 'data-hardal-promotion-name': 'Sale', 'data-hardal-creative-name': 'banner', 'data-hardal-creative-slot': 'top' });
	doc.querySelectorAll = selector => selector.includes('promotion') ? [promo] : [];
	let visible;
	win.IntersectionObserver = class {
		constructor(fn) { visible = fn; }
		observe() {}
		unobserve() {}
	};
	mount(win, doc);
	visible([{ target: promo, isIntersecting: true }]);
	emit('click', { target: promo });
	emit('hardal_analytics_added_to_wishlist', { detail: { product_id: 42 } });
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['view_promotion', 'select_promotion', 'add_to_wishlist']);
	assert.deepEqual(tracked[0][1], { promotion_id: 'sale', promotion_name: 'Sale', creative_name: 'banner', creative_slot: 'top' });
	assert.deepEqual(tracked[1][1], tracked[0][1]);
	assert.equal(tracked[2][1].items[0].item_id, '42');
});

test('late native tracker decisions identify once, without replay on regrant', async () => {
	const session = { identify: { userId: '1' } };
	const { win, doc } = storefront(session);
	const scheduler = createScheduler();
	const ids = [];
	let status = 'unknown';
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.identify = id => ids.push(id);
	mount(win, doc, scheduler);
	await settle();
	status = 'granted';
	scheduler.tick();
	await settle();
	scheduler.tick();
	assert.deepEqual(ids, ['1']);
	status = 'denied';
	scheduler.tick();
	session.identify = { userId: '2' };
	status = 'granted';
	scheduler.tick();
	await settle();
	assert.deepEqual(ids, ['1']);
});

test('a history restore does not replay a rendered purchase', async () => {
	const session = { events: [{ event: 'purchase', payload: { transaction_id: '90' } }] };
	const page = storefront(session);
	page.win.addEventListener = page.doc.addEventListener;
	mount(page.win, page.doc);
	session.events = [];
	page.emit('pageshow', { persisted: true });
	await settle();
	assert.deepEqual(page.tracked, [['purchase', { transaction_id: '90' }]]);
	assert.deepEqual(page.requests, []);
});

test('late tracker load with no script load signal is recovered on first interaction after timeout', () => {
	const scheduler = createScheduler();
	const { win, doc, emit, tracked } = storefront();
	delete win.hrd;
	const { queue } = mount(win, doc, { ...scheduler, maxHrdAttempts: 1 });
	queue.enqueue('search', { search_term: 'book' });
	scheduler.tick();
	assert.equal(scheduler.size, 0);
	win.hrd = { track: name => tracked.push(name) };
	emit('click', { target: {} });
	assert.deepEqual(tracked, ['search']);
});

test('plain and pretty searches use the store search base and no misleading class names', async () => {
	const page = storefront();
	page.doc.currentScript = button({ 'data-hardal-search-base': 'find' });
	page.doc.body.className = 'search search-results';
	page.win.location = { pathname: '/store/find/iced%20tea/' };
	mount(page.win, page.doc);
	await settle();
	assert.deepEqual(page.tracked, [['search', { search_term: 'iced tea' }]]);
});

test('storefront does not request disabled identity', async () => {
	const { win, doc, requests } = storefront();
	saveStatistics(win, 'allow');
	doc.currentScript = button({ 'data-hardal-identify': 'off' });
	mount(win, doc);
	await settle();
	assert.deepEqual(requests, []);
});

test('the composer JS test command includes every storefront test', () => {
	assert.equal(require('../../composer.json').scripts['test:js'], 'node --test tests/js/*.test.js');
});

test('cart and checkout use the rendered payload without bootstrap requests', async () => {
	for (const type of ['cart', 'checkout']) {
		const { win, doc, requests, tracked } = storefront();
		doc.body.className = 'woocommerce-' + type;
		mount(win, doc);
		await settle();
		assert.deepEqual(requests, []);
		assert.deepEqual(tracked.map(([name]) => name), [type === 'cart' ? 'view_cart' : 'begin_checkout']);
	}
});

test('without the bridge a tracker grant still requires a WP consent type and saved allow', () => {
	const win = {
		document: { cookie: 'wp_consent_statistics-anonymous=allow' },
		wp_has_consent: () => true, hrd: { consentStatus: () => ({ data: { consent: 'granted' } }) }
	};
	assert.equal(consentGranted(win), false);
	win.wp_fallback_consent_type = 'optout';
	assert.equal(consentGranted(win), false);
	saveStatistics(win, 'allow');
	assert.equal(consentGranted(win), true);
	win.wp_consent_type = false;
	assert.equal(consentGranted(win), false);
});

function blocksCheckout() {
	const page = storefront();
	const { doc, win } = page;
	doc.body.className = 'woocommerce-checkout';
	doc.querySelectorAll = () => [];
	const cart = { coupons: [], totals: { total_price: '1500' }, shippingRates: [], items: [] };
	const payment = { gateway: '', getActivePaymentMethod() { return this.gateway; } };
	const stores = {
		'wc/store/cart': { getCartData: () => cart, getShippingRates: () => cart.shippingRates },
		'wc/store/payment': payment
	};
	const listeners = [];
	win.wp = { data: { select: key => stores[key], subscribe: fn => listeners.push(fn) } };
	return { ...page, cart, payment, notify: () => listeners.forEach(fn => fn()) };
}

test('Blocks shipping rates come from confirmed packages and saved payments expose only the gateway', async () => {
	const { win, doc, emit, tracked, cart, payment, notify } = blocksCheckout();
	mount(win, doc);
	await settle();
	cart.shippingRates = [0, 1].map(package_id => ({ package_id, shipping_rates: [{ rate_id: 'pickup:1', name: 'Pickup', selected: true }] }));
	notify();
	await settle();
	payment.gateway = 'stripe';
	notify();
	emit('change', { target: { type: 'radio', name: 'radio-control-wc-payment-method-saved-tokens', value: 'private-token', checked: true } });
	emit('submit', { target: { className: 'wc-block-checkout__form' } });
	await settle();
	assert.deepEqual(tracked.map(([name, data]) => data.shipping_tier || data.payment_type || name), ['begin_checkout', 'Pickup', 'Pickup', 'stripe']);
	assert.doesNotMatch(JSON.stringify(tracked), /private-token/);
});

test('Blocks coupon changes hold dependent choices until the current checkout snapshot arrives', async () => {
	const { win, doc, emit, tracked, cart, notify } = blocksCheckout();
	let calls = 0;
	win.fetch = async url => {
		if (!url.includes('begin_checkout')) return {};
		calls++;
		return { payload: { items: [{}], currency: 'USD', value: 12, coupon: cart.coupons[0]?.code } };
	};
	mount(win, doc);
	await settle();
	cart.coupons = [{ code: 'SAVE' }];
	cart.totals.total_price = '1200';
	notify();
	notify();
	emit('change', { target: { type: 'radio', checked: true, name: 'payment_method', value: 'cod' } });
	await settle();
	assert.equal(calls, 1);
	assert.deepEqual(tracked.map(([name, data]) => [name, data.value, data.coupon]), [['begin_checkout', 15, undefined], ['add_payment_info', 12, 'SAVE']]);
});

test('classic package and rate IDs deduplicate changes, clicks and submits on the initial checkout', async () => {
	const { win, doc, emit, tracked } = storefront();
	doc.body.className = 'woocommerce-checkout';
	const choices = ['flat:1', 'flat:2'].map((value, index) => ({
		name: 'shipping_method[' + index + ']', value, type: 'radio', checked: true, labels: [{ textContent: 'Flat' }]
	}));
	doc.querySelectorAll = () => choices;
	mount(win, doc);
	emit('click', { target: { closest: () => true } });
	await settle();
	emit('submit', { target: { className: 'checkout' } });
	choices[1].value = 'flat:3';
	emit('change', { target: choices[1] });
	emit('submit', { target: { className: 'checkout' } });
	assert.deepEqual(tracked.map(([name, data]) => data.shipping_tier || name), ['begin_checkout', 'Flat', 'Flat', 'Flat']);
});

for (const consent of ['denied', 'unknown', 'granted']) {
	test('list click uses rendered data immediately with ' + consent + ' consent', () => {
		const { win, doc, emit, tracked, requests } = storefront();
		win.hrd.consentStatus = () => ({ data: { consent } });
		const card = { className: 'product post-42' };
		doc.querySelectorAll = () => [card];
		mount(win, doc);
		emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
		assert.deepEqual(tracked.map(([name]) => name), ['view_item_list', 'select_item']);
		assert.deepEqual(requests, []);
	});
}

test('classic checkout ignores unrelated Blocks stores even on submit', async () => {
	const { win, doc, payment, emit, tracked } = blocksCheckout();
	const query = doc.querySelector;
	doc.querySelector = selector => selector === 'form.checkout.woocommerce-checkout' ? {} : query(selector);
	doc.querySelectorAll = () => [{ type: 'radio', name: 'payment_method', checked: true, value: 'cod' }];
	payment.gateway = 'irrelevant';
	mount(win, doc);
	await settle();
	emit('submit', { target: { className: 'checkout' } });
	assert.deepEqual(tracked.map(([name, data]) => data.payment_type || name), ['begin_checkout', 'cod']);
});

test('Cart block line disappearance refreshes confirmed events without a DOM notification', async () => {
	const { win, doc, cart, notify, requests, tracked } = blocksCheckout();
	doc.body.className = 'woocommerce-cart';
	cart.items = [{ key: 'a' }, { key: 'b' }];
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const data = await fetch(url, options);
		return url.includes('_session') && cart.items.length === 1
			? { events: [{ event: 'remove_from_cart', payload: { value: 17 } }] } : data;
	};
	mount(win, doc);
	await settle();
	notify();
	cart.items.pop();
	notify();
	notify();
	await settle();
	assert.equal(requests.filter(url => url.href.includes('_session')).length, 1);
	assert.deepEqual(tracked.at(-1), ['remove_from_cart', { value: 17 }]);
});

test('variation initialization uses the selected ID and ignores repeat notifications', async () => {
	const { win, doc, jquery, tracked } = storefront();
	doc.body.className = 'single-product postid-42';
	const field = { value: '' };
	const form = { querySelector: () => field, addEventListener() {} };
	variationForms(doc, [{ ...form, selector: 'form.variations_form', ...button({ 'data-product_id': '42' }) }]);
	mount(win, doc);
	field.value = '55';
	jquery.found_variation?.({}, { variation_id: 55 });
	jquery.wc_variation_form?.();
	jquery.found_variation?.({}, { variation_id: 55 });
	await settle();
	jquery.found_variation?.({}, { variation_id: 56 });
	await settle();
	assert.deepEqual(tracked.filter(([name]) => name === 'view_item').map(([, data]) => data.items[0].item_id), ['55', '56']);
});

test('product views send only the resolved ID and fall back to the parent', async () => {
	for (const resolved of [true, false]) {
		const { win, doc, jquery, requests, tracked } = storefront();
		doc.body.className = 'single-product postid-42';
		const form = {
			querySelector: () => ({ value: '' }),
			querySelectorAll: () => [{ name: 'attribute_pa_size', value: 'medium' }, { name: 'other', value: 'private' }]
		};
		variationForms(doc, [{ ...form, selector: 'form.variations_form', ...button({ 'data-product_id': '42' }) }]);
		const timers = [];
		win.setTimeout = fn => timers.push(fn);
		mount(win, doc);
		if (resolved) jquery.found_variation({}, { variation_id: 55, attributes: { attribute_pa_size: '' } });
		timers.shift()();
		await settle();
		assert.deepEqual(tracked.filter(([name]) => name === 'view_item').map(([, data]) => data.items[0].item_id), [resolved ? '55' : '42']);
		assert.deepEqual(requests, []);
	}
});

test('stale selection data cannot cause an extra parent impression', async () => {
	const { win, doc, jquery, tracked } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.sessionStorage = tabStorage();
	win.sessionStorage.setItem('hardalAnalyticsSelectItem:https://example.com/store/', JSON.stringify({
		product_id: '42', item_list_id: 'shop', item_list_name: 'Shop', ts: Date.now()
	}));
	doc.body.className = 'single-product postid-42';
	variationForms(doc, [{ selector: 'form.variations_form', ...button({ 'data-product_id': '42' }), querySelector: () => ({ value: '0' }) }]);
	win.setTimeout = () => {};
	mount(win, doc);
	await settle();
	jquery.found_variation({}, { variation_id: 55 });
	await settle();
	assert.deepEqual(tracked.filter(([name]) => name === 'view_item').map(([, data]) => data.items[0].item_id), ['55']);
});

test('the options block follows its bound variation ID without jQuery', async () => {
	const { win, doc, requests, tracked } = storefront();
	delete win.jQuery;
	doc.body.className = 'single-product postid-42';
	let update;
	const field = { value: '0' };
	const choice = { name: 'attribute_pa_size', value: 'small' };
	const block = {
		selector: '.wc-block-add-to-cart-with-options',
		querySelector: name => name.includes('product_id') ? { value: '42' } : field,
		querySelectorAll: () => [choice, { name: 'attribute_pa_color', value: 'red', type: 'radio', checked: false }],
		addEventListener() {}
	};
	variationForms(doc, [block]);
	win.MutationObserver = class { constructor(fn) { update = fn; } observe() {} };
	win.setTimeout = () => {};
	mount(win, doc);
	field.value = '55';
	update?.();
	update?.();
	await settle();
	field.value = '56';
	choice.value = 'large';
	update?.();
	await settle();
	assert.deepEqual(tracked.filter(([name]) => name === 'view_item').map(([, data]) => data.items[0].item_id), ['55', '56']);
	assert.deepEqual(requests, []);
});

test('collection renders deduplicate initial products and refresh impressions and click context', async () => {
	const { win, doc, requests, emit, tracked } = storefront();
	doc.body.className = 'post-type-archive-product';
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	doc.ids = [42, 44, 55];
	let cards = [{ className: 'product post-42' }];
	let title = 'Sale';
	const query = doc.querySelector;
	doc.querySelector = selector => selector.includes('.page-title') ? { textContent: title } : query(selector);
	doc.querySelectorAll = selector => selector.includes('.product,') ? cards : [];
	mount(win, doc);
	emit('wc-blocks_product_list_rendered', { target: doc.body });
	await settle();
	cards = [{ className: 'product post-55' }, { className: 'product post-44' }];
	title = 'Coats';
	emit('wc-blocks_product_list_rendered', { target: doc.body });
	emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: cards[1] } });
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['view_item_list', 'view_item_list', 'select_item']);
	assert.equal(tracked[2][1].item_list_name, 'Coats');
	assert.equal(tracked[2][1].items[0].item_id, '44');
	assert.deepEqual(requests, []);
});

test('query-based storefront languages survive WooCommerce URL construction', async () => {
	const { win, doc, requests, jquery } = storefront();
	doc.currentScript = button({ 'data-hardal-page': JSON.stringify({ nonce: 'fresh' }), 'data-hardal-home': 'https://example.com/shop?lang=de#top' });
	mount(win, doc);
	jquery.added_to_cart();
	await settle();
	assert.equal(requests[0].href, 'https://example.com/shop/?lang=de&wc-ajax=hardal_analytics_session');
});

test('an empty PHP traits array reaches Virgo as an object', async () => {
	const { win, doc } = storefront({ identify: { userId: '42', traits: [] } });
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	let traits;
	win.hrd.identify = async (_, data) => { traits = data; return Promise.resolve(); };
	mount(win, doc);
	await settle();
	assert.deepEqual(traits, {});
});

test('a collection becoming empty does not replay its unchanged sibling', async () => {
	const { win, doc, emit, tracked } = storefront();
	const roots = [{}, {}];
	let cards = roots.map((root, i) => ({ className: 'product post-' + (i + 1), closest: () => root }));
	doc.querySelectorAll = selector => selector.includes('.product,') ? cards : [];
	mount(win, doc);
	await settle();
	cards = cards.slice(1);
	emit('wc-blocks_product_list_rendered', { target: roots[0] });
	await settle();
	const ids = tracked.map(([, data]) => data.items[0].item_id);
	assert.deepEqual(ids, ['1', '2']);
});

test('account events need no nonce request', async () => {
	const { win, doc, requests, nonces, tracked } = storefront({
		events: ['login', 'sign_up'].map(event => ({ event, payload: { method: 'WordPress' } }))
	});
	win.location = { pathname: '/order-received/23/', search: '?key=test' };
	mount(win, doc);
	await settle();
	assert.deepEqual([...requests, ...nonces], []);
	assert.deepEqual(tracked.slice(0, 2), [['login', { method: 'WordPress' }], ['sign_up', { method: 'WordPress' }]]);
});

test('no identity request for unknown or denied consent and no identify after withdrawal while the tracker loads', async () => {
	for (const initial of ['unknown', 'denied', 'granted']) {
		const { win, doc, tracked, requests, emit } = storefront({ identify: { userId: '42' }, events: [{ event: 'login', payload: { method: 'WordPress' } }] });
		let status = initial;
		win.hrd.consentStatus = () => ({ data: { consent: status } });
		const ids = [];
		win.hrd.identify = id => ids.push(id);
		const tracker = win.hrd;
		delete win.hrd;
		mount(win, doc);
		if (initial === 'granted') status = 'denied';
		win.hrd = tracker;
		emit('load', { target: button({ src: '/tracker.js' }) });
		await settle();
		assert.deepEqual(requests, []);
		assert.deepEqual(ids, []);
		assert.deepEqual(tracked, [['login', { method: 'WordPress' }]]);
	}
});

test('Cart block snapshots pick up additions and increased quantity without a DOM notification', async () => {
	const { win, doc, cart, notify, tracked } = blocksCheckout();
	doc.body.className = '';
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const data = await fetch(url, options);
		return url.includes('_session') && cart.items.length
			? { events: [{ event: 'add_to_cart', payload: { value: 9 } }] } : data;
	};
	mount(win, doc);
	await settle();
	cart.items.push({ key: 'line', quantity: 1 });
	notify();
	await settle();
	cart.items[0].quantity++;
	notify();
	await settle();
	notify();
	await settle();
	assert.deepEqual(tracked, [['add_to_cart', { value: 9 }], ['add_to_cart', { value: 9 }]]);
});

test('form submission alone never tracks, only the next confirmed session line does', async () => {
	const { win, doc, emit, tracked } = storefront();
	mount(win, doc);
	emit('submit', { target: { className: 'cart' } });
	await settle();
	assert.deepEqual(tracked, []);
	for (const confirmed of [true, false]) {
		const payload = { currency: 'USD', value: 9, items: [{ item_id: '55', price: 9, quantity: 1 }] };
		const next = storefront({ events: confirmed ? [{ event: 'add_to_cart', payload }] : [] });
		mount(next.win, next.doc);
		await settle();
		assert.deepEqual(next.tracked, confirmed ? [['add_to_cart', payload]] : []);
	}
});

test('an explicit tracker denial wins over WP statistics even before a late grant', async () => {
	const { win, doc, emit, tracked, requests } = storefront({ identify: { userId: '7' } });
	saveStatistics(win, 'allow');
	let choice = 'denied';
	const ids = [];
	win.hrd.consentStatus = () => ({ data: { consent: choice } });
	win.hrd.identify = id => ids.push(id);
	doc.body.className = 'search';
	win.location = { search: '?s=tea' };
	mount(win, doc);
	await settle();
	assert.deepEqual(tracked, [['search', { search_term: 'tea' }]]);
	assert.deepEqual(ids, []);
	assert.deepEqual(requests, []);
	choice = 'granted';
	emit('hardal_analytics_consent', {});
	await settle();
	emit('hardal_analytics_consent', {});
	await settle();
	assert.deepEqual(ids, ['7']);
});

test('list batches retain category names and all public items', async () => {
	const { win, doc, requests, tracked } = storefront();
	doc.body.className = 'tax-product_cat term-coats';
	doc.querySelectorAll = () => Array.from({ length: 101 }, (_, i) => ({ className: 'post-' + (i + 1) + ' product' }));
	doc.ids = Array.from({ length: 101 }, (_, i) => i + 1);
	mount(win, doc);
	await settle();
	assert.equal(requests.some(r => r.searchParams.has('offset')), false);
	assert.deepEqual(tracked.map(([name, payload]) => [name, payload.items.length]), [['view_item_list', 100], ['view_item_list', 1]]);
	assert.deepEqual(tracked[1][1], { item_list_id: 'product_cat:coats', item_list_name: 'Category', items: [{ item_id: '101' }] });
});

test('shipping and payment add only the selected field to the discounted checkout', async () => {
	const { win, doc, emit, tracked } = storefront();
	const payload = { currency: 'KWD', value: 9.123, items: [{ item_id: '45', price: 9.123, quantity: 1 }], coupon: 'SAVE' };
	doc.body.className = 'woocommerce-checkout';
	doc.checkout = payload;
	mount(win, doc);
	await settle();
	emit('change', { target: { name: 'shipping_method[0]', type: 'radio', checked: true, value: 'pickup' } });
	emit('change', { target: { name: 'payment_method', type: 'radio', checked: true, value: 'cod' } });
	assert.deepEqual(tracked, [
		['begin_checkout', payload],
		['add_shipping_info', { ...payload, shipping_tier: 'pickup' }],
		['add_payment_info', { ...payload, payment_type: 'cod' }]
	]);
});

test('without a rendered nonce cart notifications cannot consume private events', async () => {
	const { win, doc, emit, requests } = storefront();
	doc.currentScript = button({});
	mount(win, doc);
	emit('wc-blocks_added_to_cart', {});
	await settle();
	assert.deepEqual(requests, []);
});

test('a tracker exposing identify on load after track becomes available still identifies once', async () => {
	const { win, doc, emit } = storefront({ identify: { userId: '42' } });
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	mount(win, doc);
	await settle();
	const ids = [];
	win.hrd.identify = id => ids.push(id);
	const target = button({ src: '/tracker.js' });
	emit('load', { target });
	emit('load', { target });
	await settle();
	assert.deepEqual(ids, ['42']);
});

test('a failed identify does not discard confirmed commerce events', async () => {
	const line = { event: 'remove_from_cart', payload: { currency: 'EUR', value: 10, items: [{ item_id: '17' }] } };
	const { win, doc, tracked } = storefront({ identify: { userId: '42' }, events: [line] });
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.hrd.identify = () => { throw Error('unavailable'); };
	mount(win, doc);
	await settle();
	assert.deepEqual(tracked, [[line.event, line.payload]]);
});

test('a late identify response is reconciled with withdrawn WP consent', async () => {
	const { createBridge } = require('../../assets/js/consent-bridge.js');
	const { win, doc } = storefront({ identify: { userId: '42' } });
	let status;
	let finish;
	saveStatistics(win, 'allow');
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.consent = value => { status = value; };
	win.hrd.identify = () => new Promise(resolve => { finish = () => { status = 'granted'; resolve(); }; });
	const bridge = win.hardalAnalyticsConsent = createBridge(win, createScheduler());
	mount(win, doc);
	await settle();
	saveStatistics(win, 'deny');
	bridge.syncFromWp();
	finish();
	await settle();
	assert.equal(status, 'denied');
});

test('classic and Blocks product navigation buttons select items, cart actions and external links do not', () => {
	const { win, doc, emit, tracked } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.sessionStorage = tabStorage();
	const card = { className: 'product post-42' };
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = () => [card];
	mount(win, doc);
	for (const [className, href, selected] of [
		['button product_type_variable add_to_cart_button', '/product/tee/', true],
		['wc-block-components-product-button__button product_type_grouped add_to_cart_button', '/product/set/', true],
		['wc-block-components-product-button__button product_type_simple', '/product/read-more/', true],
		['button product_type_simple', '/product/sold-out/', true],
		['product_type_variable add_to_cart_button ajax_add_to_cart', '/product/tee/', false],
		['product_type_variable add_to_cart_button', 'https://outside.example/product/', false],
		['product_type_simple add_to_cart_button', '/?add-to-cart=42', false],
		['woocommerce-LoopProduct-link', 'https://outside.example/product/', false]
	]) {
		const link = { tagName: 'A', parentNode: card, className, href };
		emit('click', { target: { parentNode: link } });
		assert.equal(tracked.filter(([name]) => name === 'select_item').length, Number(selected), className);
		tracked.length = 0;
	}
});

test('collection impressions and clicks use each local context, heading or archive fallback', async () => {
	const { win, doc, emit, tracked } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.sessionStorage = tabStorage();
	doc.body.className = 'tax-product_cat term-shirts';
	const roots = [
		['related', 'Related products'], ['upsells', ''], ['cross-sells', 'Pairs well with'],
		['new-arrivals', 'New this week'], ['', 'Staff picks'], ['', '']
	].map(([slug, title]) => ({
		...button({ 'data-wp-context': slug ? JSON.stringify({ collection: 'woocommerce/product-collection/' + slug }) : '{' }),
		querySelector: () => title && { textContent: title }
	}));
	const cards = roots.map(root => ({ className: 'product post-42', closest: () => root }));
	doc.querySelectorAll = () => cards;
	mount(win, doc);
	await settle();
	assert.deepEqual(tracked.map(([, data]) => [data.item_list_id, data.item_list_name]), [
		['related', 'Related products'], ['upsells', 'Upsells'], ['cross-sells', 'Pairs well with'],
		['new-arrivals', 'New this week'], ['Staff picks', 'Staff picks'], ['product_cat:shirts', 'Category']
	]);
	emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: cards[2] } });
	const selection = tracked.at(-1)[1];
	assert.deepEqual([selection.item_list_id, selection.item_list_name], ['cross-sells', 'Pairs well with']);
});

test('classic shortcode and brand grids share list context between impressions and clicks', async () => {
	for (const [classes, title] of [['home page', ''], ['archive tax-product_brand term-acme', 'Acme']]) {
		const { win, doc, tracked, emit } = storefront();
		doc.body.className = classes;
		const card = { className: 'product post-42', closest: () => null };
		doc.querySelectorAll = selector => selector.includes('.products .product') ? [card] : [];
		const query = doc.querySelector;
		doc.querySelector = selector => selector.includes('.page-title') ? { textContent: title } : query(selector);
		mount(win, doc);
		await settle();
		emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
		await settle();
		assert.deepEqual(tracked.map(([event]) => event), ['view_item_list', 'select_item']);
		const list = new URLSearchParams(tracked[0][1]);
		assert.equal(list.get('item_list_id'), 'products');
		assert.equal(list.get('item_list_name'), title || 'Products');
		assert.equal(tracked[1][1].item_list_id, list.get('item_list_id'));
		assert.equal(tracked[1][1].item_list_name, list.get('item_list_name'));
	}
});

test('classic related, upsells and cross-sells are separate lists outside archives', async () => {
	const { win, doc, tracked } = storefront();
	doc.body.className = 'single-product postid-9';
	const cards = ['related', 'up-sells', 'cross-sells'].map(className => {
		const root = { className: className + ' products' };
		return { className: 'product post-42', closest: selector => selector.includes('.' + className) ? root : null };
	});
	doc.querySelectorAll = selector => selector.includes('.products .product') ? cards : [];
	mount(win, doc);
	await settle();
	assert.deepEqual(tracked.filter(([name]) => name === 'view_item_list').map(([, data]) => data.item_list_id),
		['related', 'upsells', 'cross-sells']);
});

test('an expired session nonce retries once, keeps consent checks and replaces the nonce for later refreshes', async () => {
	const { win, doc, jquery, requests, tracked } = storefront();
	const ids = [];
	win.hrd.identify = id => ids.push(id);
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	saveStatistics(win, 'allow');
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const data = await fetch(url, options);
		if (!url.includes('_session')) return data;
		if (requests.length === 2) return { success: true, data: {
			identify: { userId: '42' }, events: [{ event: 'add_to_cart', payload: { value: 2 } }]
		} };
		return { success: false, data: { code: 'invalid_nonce', nonce: 'new+' + requests.length } };
	};
	mount(win, doc);
	jquery.added_to_cart();
	await settle();
	assert.deepEqual(requests.map(url => url.options.body), ['nonce=fresh', 'nonce=new%2B1']);
	assert.deepEqual(ids, []);
	assert.deepEqual(tracked, [['add_to_cart', { value: 2 }]]);
	jquery.updated_wc_div();
	await settle();
	assert.deepEqual(requests.slice(2).map(url => url.options.body), ['nonce=new%2B1', 'nonce=new%2B3']);
});

test('identify-only pages wait for a grant without a nonce or session request', async () => {
	for (const initial of ['unknown', 'denied']) {
		const { win, doc, nonces, requests } = storefront({ identify: { userId: '42' } });
		const scheduler = createScheduler();
		doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-page': JSON.stringify({ identify: { userId: '42' } }) });
		let status = initial;
		const ids = [];
		win.hrd.consentStatus = () => ({ data: { consent: status } });
		win.hrd.identify = id => ids.push(id);
		mount(win, doc, scheduler);
		scheduler.tick();
		await settle();
		assert.equal(nonces.length, 0);
		assert.equal(requests.length, 0);
		status = 'granted';
		scheduler.tick();
		scheduler.tick();
		await settle();
		assert.deepEqual([...requests, ...nonces], []);
		assert.deepEqual(ids, ['42']);
	}
});

test('an interactive Mini-Cart removal refreshes the session without a cart store', async () => {
	const session = { events: [] };
	const { win, doc, tracked, requests } = storefront(session);
	const listeners = {};
	win.addEventListener = (name, fn) => { listeners[name] = fn; };
	mount(win, doc);
	await settle();
	session.events.push({ event: 'remove_from_cart', payload: { value: 12 } });
	listeners['wc-blocks_store_sync_required']?.({ detail: { type: 'from_iAPI' } });
	await settle();
	assert.equal(requests.length, 1);
	assert.deepEqual(tracked, [['remove_from_cart', { value: 12 }]]);
});

test('Blocks shipping ignores optimistic changes and compares only the settled rate', async () => {
	const { win, doc, cart, notify, tracked } = blocksCheckout();
	let selecting = false;
	win.wp.data.select('wc/store/cart').isShippingRateBeingSelected = () => selecting;
	const pkg = { package_id: 0 };
	cart.shippingRates = [pkg];
	const rate = name => [{ rate_id: name, name, selected: true }];
	pkg.shipping_rates = rate('Surface');
	mount(win, doc);
	await settle();
	for (const settled of ['Surface', 'Air']) {
		selecting = true;
		pkg.shipping_rates = rate('Air');
		notify();
		assert.equal(tracked.length, 1);
		selecting = false;
		pkg.shipping_rates = rate(settled);
		notify();
	}
	assert.deepEqual(tracked.map(([name, payload]) => payload.shipping_tier || name), ['begin_checkout', 'Air']);
});

test('free Blocks checkout clears pending payments and ignores the default gateway on submit', async () => {
	const { win, doc, cart, payment, emit, notify, tracked } = blocksCheckout();
	cart.needsPayment = true;
	mount(win, doc);
	cart.coupons = [{ code: 'FREE' }];
	notify();
	payment.gateway = 'stripe';
	notify();
	cart.needsPayment = false;
	notify();
	await settle();
	assert.deepEqual(tracked.map(([name]) => name), ['begin_checkout']);
	const radio = { type: 'radio', name: 'radio-control-wc-payment-method-options', value: 'stripe', checked: true };
	doc.querySelectorAll = () => [radio];
	emit('change', { target: radio });
	emit('submit', { target: { className: 'wc-block-checkout__form' } });
	assert.deepEqual(tracked.map(([name]) => name), ['begin_checkout']);
});

function variationForms(doc, forms) {
	const query = doc.querySelector;
	const matches = selector => forms.filter(form => selector === form.selector || (form.redirect && selector === 'form.variations_form'));
	doc.querySelector = selector => matches(selector)[0] || query(selector);
	doc.querySelectorAll = matches;
}

test('the options block still observes the bound variation when redirect adds variations_form', async () => {
	const { win, doc, tracked } = storefront();
	doc.body.className = 'single-product postid-42';
	const field = { value: '0' };
	const block = {
		selector: '.wc-block-add-to-cart-with-options', redirect: true,
		querySelector: selector => selector.includes('product_id') ? { value: '42' } : field,
		addEventListener() {}
	};
	variationForms(doc, [block]);
	let update;
	win.MutationObserver = class { constructor(fn) { update = fn; } observe() {} };
	win.setTimeout = () => {};
	mount(win, doc);
	field.value = '55';
	update?.();
	await settle();
	assert.deepEqual(tracked.filter(([name]) => name === 'view_item').map(([, data]) => data.items[0].item_id), ['55']);
});

test('unrelated quick views and options blocks cannot replace the current product', async () => {
	for (const selector of ['form.variations_form', '.wc-block-add-to-cart-with-options']) {
		for (const hasOwnForm of [false, true]) {
			const { win, doc, tracked } = storefront();
			doc.body.className = 'single-product postid-42';
			const form = (parent, variation) => ({
				selector, addEventListener() {},
				getAttribute: name => name === 'data-product_id' && selector === 'form.variations_form' ? parent : null,
				querySelector: name => ({ value: name.includes('product_id') ? parent : variation })
			});
			const forms = [form('99', '100')];
			if (hasOwnForm) forms.push(form('42', '55'));
			variationForms(doc, forms);
			mount(win, doc);
			await settle();
			assert.deepEqual(tracked.filter(([name]) => name === 'view_item').map(([, data]) => data.items[0].item_id), [hasOwnForm ? '55' : '42']);
		}
	}
});

for (const choice of ['unknown', 'opt-out default', 'denied', 'granted']) {
	test('mounted storefront storage with ' + choice + ' consent', async () => {
		const bridge = require('../../assets/js/consent-bridge.js');
		const writes = [];
		const reads = [];
		const identified = [];
		const calls = [];
		const storage = {};
		const key = 'hardalAnalyticsSelectItem:https://example.com/store/';
		for (const api of ['localStorage', 'sessionStorage']) {
			const values = new Map([[key, 'stale']]);
			storage[api] = new Proxy({
				getItem(k) { reads.push([api, k]); return values.get(k); },
				setItem(k, v) { writes.push([api, 'set', k]); values.set(k, v); },
				removeItem(k) { writes.push([api, 'remove', k]); values.delete(k); },
				clear() { writes.push([api, 'clear']); values.clear(); }
			}, {
				set(target, k) { writes.push([api, 'assign', k]); return true; },
				deleteProperty(target, k) { writes.push([api, 'delete', k]); return true; }
			});
		}
		function open(classes, location, session) {
			const page = storefront(session);
			const { win, doc } = page;
			Object.assign(win, storage, { location });
			const decision = { granted: 'allow', denied: 'deny' }[choice];
			Object.defineProperty(doc, 'cookie', {
				get() { return decision ? 'wp_consent_statistics=' + decision : 'wp_consent_statistics-anonymous=allow'; },
				set(value) { writes.push(['cookie', value]); }
			});
			doc.body.className = classes;
			let status = decision ? choice : 'unknown';
			win.hrd.identify = id => identified.push(id);
			win.hrd.consentStatus = () => ({ data: { consent: status } });
			win.hrd.consent = value => { calls.push(value); status = value; };
			win.wp_consent_type = choice === 'opt-out default' ? 'optout' : 'optin';
			win.wp_has_consent = () => choice === 'granted' || choice === 'opt-out default';
			bridge.mount(win, doc, createScheduler());
			return page;
		}
		const shop = open('post-type-archive-product', {}, { identify: { userId: '42' } });
		const card = { className: 'product post-42' };
		shop.doc.querySelectorAll = selector => selector.includes('.product') ? [card] : [];
		mount(shop.win, shop.doc);
		await settle();
		shop.emit('click', { target: button({ 'data-hardal-promotion-id': 'sale' }) });
		shop.emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
		await settle();
		const product = open('single-product postid-42', {});
		mount(product.win, product.doc);
		product.emit('submit', { target: { className: 'cart' } });
		await settle();
		const order = open('woocommerce-order-received', { pathname: '/order-received/17/', search: '?key=example' },
			{ events: ['add_to_cart', 'purchase'].map(event => ({ event, payload: { items: [{ item_id: '42' }] } })) });
		mount(order.win, order.doc);
		await settle();
		assert.deepEqual(order.tracked.map(([name]) => name), ['add_to_cart', 'purchase']);
		const leads = open('', {});
		leads.doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-identify': 'off' });
		mount(leads.win, leads.doc);
		leads.emit('wpcf7mailsent', { detail: { contactFormId: 3 } });
		leads.jquery.wpformsAjaxSubmitSuccess({ target: { id: 'wpforms-form-4' } }, { data: {} });
		leads.jquery.gform_confirmation_loaded({}, 5);
		leads.emit('hardal_analytics_lead', { detail: {} });
		assert.equal(leads.tracked.length, 4);
		assert.ok(leads.tracked.every(([name]) => name === 'generate_lead'));
		assert.deepEqual(leads.tracked.map(([, payload]) => payload.lead_id), ['3', '4', '5', undefined]);
		assert.deepEqual(writes, []);
		assert.deepEqual(reads, []);
		assert.deepEqual(identified, choice === 'granted' ? ['42'] : []);
		assert.deepEqual([...shop.requests, ...product.requests, ...order.requests], []);
		assert.deepEqual(calls, []);
		assert.deepEqual(shop.tracked.map(([name]) => name), ['view_item_list', 'select_promotion', 'select_item']);
		assert.deepEqual(product.tracked.map(([name]) => name), ['view_item']);
	});
}

test('WP permission requires a literal tracker grant for identity', () => {
	for (const consent of [undefined, 'unknown', 'denied', true, 'true', 'granted']) {
		const win = { wp_consent_type: 'optin', hrd: { consentStatus: () => ({ data: { consent } }) } };
		saveStatistics(win, 'allow');
		assert.equal(consentGranted(win), consent === 'granted');
	}
});

test('a withdrawal before a list click stops writes and sends the cached SKU immediately', async () => {
	const { win, doc, emit, tracked, requests } = storefront();
	let status = 'unknown';
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.consent = value => { status = value; };
	saveStatistics(win, 'allow');
	win.sessionStorage = tabStorage();
	const card = { className: 'post-42 product' };
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = selector => selector.includes('.product') ? [card] : [];
	const item = { item_id: 'CAP', item_name: 'Cap', item_brand: '', item_category: 'Hats', price: 8, quantity: 1 };
	doc.currentScript = button({ 'data-hardal-page': JSON.stringify({ products: { 42: { items: [item] } } }) });
	require('../../assets/js/consent-bridge.js').mount(win, doc, createScheduler());
	mount(win, doc);
	await settle();
	assert.equal(status, 'granted');
	saveStatistics(win, 'deny');
	emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
	assert.equal(win.sessionStorage.values.size, 0);
	assert.equal(status, 'denied');
	assert.deepEqual(tracked.at(-1), ['select_item', { item_list_id: 'shop', item_list_name: 'Shop', items: [item] }]);
	assert.equal(requests.some(url => url.href.includes('select_item')), false);
});

test('blocked storage does not prevent immediate selection', async () => {
	const { win, doc, emit, tracked, requests } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	Object.defineProperty(win, 'sessionStorage', { get() { throw Error('blocked'); } });
	const card = { className: 'post-42 product' };
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = selector => selector.includes('.product') ? [card] : [];
	mount(win, doc);
	emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
	assert.deepEqual(requests, []);
	await settle();
	assert.equal(tracked.filter(([name]) => name === 'select_item').length, 1);
});

test('a statistics grant enables identify and withdrawal blocks it on later refreshes', async () => {
	const { win, doc, emit, requests } = storefront({ identify: { userId: '42' } });
	let status = 'unknown';
	const ids = [];
	win.hrd.identify = id => ids.push(id);
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.consent = value => { status = value; };
	win.wp_has_consent = () => false;
	require('../../assets/js/consent-bridge.js').mount(win, doc, createScheduler());
	mount(win, doc);
	await settle();
	assert.equal(status, 'unknown');
	emit('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
	await settle();
	assert.equal(status, 'granted');
	assert.deepEqual(ids, ['42']);
	emit('wp_listen_for_consent_change', { detail: { accepted: false } });
	emit('wc-blocks_added_to_cart', {});
	await settle();
	assert.equal(status, 'denied');
	assert.deepEqual(requests.map(url => url.options.body), ['nonce=fresh']);
});

test('classic cart tracks only confirmed edits, removal to empty and undo', () => {
	const { win, doc, jquery, tracked } = storefront();
	let state;
	function render(quantity, price = 8) {
		const lines = quantity ? { x: { quantity, item: { item_id: '42', price } } } : {};
		state = button({ 'data-hardal-cart': JSON.stringify({ currency: 'USD', decimals: 2, lines }) });
	}
	render(1);
	doc.querySelector = selector => selector === '[data-hardal-cart]' ? state : null;
	mount(win, doc);
	function change(quantity, url = '/cart/', data = 'cart%5Bx%5D%5Bqty%5D=' + quantity + '&update_cart=Update+Cart') {
		let done;
		jquery.ajaxSend({}, { done(fn) { done = fn; } }, { dataType: 'html', url, data });
		render(quantity);
		jquery.updated_wc_div();
		if (done) done();
		jquery.updated_wc_div();
	}
	change(3);
	change(3);
	change(2);
	change(0, '/cart/?remove_item=x', null);
	// Woo reloads on undo from empty. Only its response has the restored line.
	let restore;
	jquery.ajaxSend({}, { done(fn) { restore = fn; } }, { dataType: 'html', url: '/cart/?undo_item=x' });
	doc.createElement = () => ({ set innerHTML(html) { this.content = { querySelector: () => html }; } });
	const empty = state;
	render(2);
	const restored = state;
	state = empty;
	restore(restored);
	change(4, '/cart/', 'cart%5Bx%5D=4'); // Passive refresh after a mini-cart change.
	change(4.5);
	assert.deepEqual(tracked.map(([name, p]) => [name, p.items[0].quantity, p.value]), [
		['add_to_cart', 2, 16], ['remove_from_cart', 1, 8], ['remove_from_cart', 2, 16],
		['add_to_cart', 2, 16], ['add_to_cart', 1, 4]
	]);
});
