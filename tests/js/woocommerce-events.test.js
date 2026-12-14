'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {
	createQueue,
	orderFromLocation,
	consentGranted,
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
	const nonces = [];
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
		wp_consent_type: 'optin',
		jQuery: Object.assign(() => ({ on(name, handler) { jquery[name] = handler; } }), { fn: {} }),
		hrd: { track: (...args) => { tracked.push(args); return Promise.resolve(); } },
		async fetch(url, options) {
			assert.equal(this, win);
			const request = new URL(url);
			request.options = options;
			if (url.includes('hardal_analytics_nonce')) {
				nonces.push(request);
				return { success: true, data: { nonce: 'fresh' } };
			}
			requests.push(request);
			const action = (request.searchParams.get('wc-ajax') || request.searchParams.get('action')).replace('hardal_analytics_', '');
			return action === 'session' ? session : { event: action === 'item_list' ? 'view_item_list' : action, payload: { items: [{ item_id: '42' }] } };
		}
	};
	function emit(name, event) {
		for (const handler of listeners[name] || []) {
			handler(event);
		}
	}
	return { win, doc, emit, jquery, requests, tracked, listeners, nonces };
}

function saveStatistics(win, value) {
	win.document = { cookie: 'wp_consent_statistics=' + value };
	win.wp_has_consent = () => value === 'allow';
}

const settle = () => new Promise(resolve => setImmediate(resolve));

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
	assert.deepEqual(requests.map(url => url.href), Array(3).fill('https://example.com/store/?wc-ajax=hardal_analytics_session'));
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
	const next = storefront();
	next.win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	next.win.sessionStorage = storage;
	next.doc.body.className = 'single-product postid-42';
	mount(next.win, next.doc);
	await settle();
	const requests = next.requests.filter(url => url.href.includes('select_item'));
	assert.equal(requests.length, 1);
	assert.deepEqual(Object.fromEntries(requests[0].searchParams), {
		'wc-ajax': 'hardal_analytics_select_item', product_id: '42', item_list_id: 'shop', item_list_name: 'Shop'
	});
	assert.equal(next.tracked.filter(([name]) => name === 'select_item').length, 1);
	const reload = storefront();
	reload.win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	reload.win.sessionStorage = storage;
	reload.doc.body.className = next.doc.body.className;
	mount(reload.win, reload.doc);
	await settle();
	assert.equal(reload.requests.some(url => url.href.includes('select_item')), false);
});

test('identify-only mode skips commerce listeners, search, page requests and session events', async () => {
	const { win, doc, listeners, jquery, requests, tracked } = storefront({
		identify: { userId: '42' }, events: [{ event: 'view_cart', payload: {} }]
	});
	const identified = [];
	doc.currentScript = button({ 'data-hardal-commerce': 'off' });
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
	assert.deepEqual(requests.map(url => url.searchParams.get('wc-ajax')), ['hardal_analytics_session']);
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
		if (configured) doc.currentScript = button({ 'data-hardal-home': 'https://example.com/shop/' });
		mount(win, doc);
		doc.currentScript = null;
		emit('click', { target: { tagName: 'A', className: 'remove', ...button({ href: '?remove_item=k' }) } });
		const base = 'https://example.com/' + (configured ? 'shop' : 'wp') + '/?wc-ajax=hardal_analytics_';
		await settle();
		emit('wc-blocks_removed_from_cart', {});
		await settle();
		assert.deepEqual(requests.map(url => url.href), [base + 'session', base + 'session']);
	}
});

test('without WooCommerce the admin AJAX success envelope identifies a consenting customer', async () => {
	const { win, doc, requests, tracked } = storefront({ success: true, data: { identify: { userId: '42' }, events: [] } });
	const admin = 'https://example.com/wp/wp-admin/admin-ajax.php';
	doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-admin-ajax': admin });
	const ids = [];
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	saveStatistics(win, 'allow');
	win.hrd.identify = id => ids.push(id);
	mount(win, doc);
	await settle();
	assert.deepEqual(requests.map(url => url.href), [admin + '?action=hardal_analytics_session']);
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
	assert.equal(requests.length, 2);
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

test('classic cart refresh and page restores consume changes without repeating page views', async () => {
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
			{ 'wc-ajax': 'hardal_analytics_purchase', order_id: '123' }
		] : [], pathname + search);
		if (expected) {
			assert.equal(purchases[0].options.method, 'POST');
			assert.equal(new URLSearchParams(purchases[0].options.body).get('nonce'), 'fresh');
			assert.equal(new URLSearchParams(purchases[0].options.body).get('key'), 'wc_order_abc');
			assert.equal(purchases[0].options.referrerPolicy, 'origin');
		}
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

test('selection is discarded on the wrong page, history traversal, timeout or malformed storage', async () => {
	for (const [classes, age, navigation] of [
		['single-product postid-421', 0], ['postid-42', 0], ['not-single-product postid-42', 0],
		['single-product postid-42', 300000], ['single-product postid-42', -60000],
		['single-product postid-42', 0, 'back_forward'], ['single-product postid-42', 0, 'reload'],
		['single-product postid-42', null]
	]) {
		const storage = tabStorage();
		const page = storefront();
		page.win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
		page.win.sessionStorage = storage;
		page.doc.body.className = 'tax-product_cat term-shirts';
		const card = { className: 'product post-42' };
		page.doc.querySelectorAll = selector => selector.includes('.product') ? [card] : [];
		mount(page.win, page.doc);
		page.emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
		assert.equal(storage.values.size, 1);
		const [key, raw] = [...storage.values][0];
		const entry = JSON.parse(raw);
		assert.equal(entry.item_list_id, 'product_cat:shirts');
		assert.equal(typeof entry.ts, 'number');
		storage.setItem(key, age === null ? '{' : JSON.stringify({ ...entry, ts: Date.now() - age }));
		const next = storefront();
		next.win.performance = { getEntriesByType: () => [{ type: navigation || 'navigate' }] };
		next.win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
		next.win.sessionStorage = storage;
		next.doc.body.className = classes;
		mount(next.win, next.doc);
		await settle();
		assert.equal(storage.values.size, 0);
		assert.equal(next.requests.some(url => url.href.includes('select_item')), false);
	}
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
	const { win, doc, emit, requests, tracked } = storefront();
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
	assert.equal(requests.filter(url => url.href.includes('session')).length, 1);
});

test('session is same-origin and private, and a stale tracker grant cannot override denial', async () => {
	const { win, doc, emit, requests } = storefront({ identify: { userId: '42' } });
	const ids = [];
	win.hrd.identify = id => ids.push(id);
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	saveStatistics(win, 'deny');
	mount(win, doc);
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
	assert.equal(requests.at(-1).options.body.includes('identify=1'), true);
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

test('Gravity Forms confirmations generate separate lead IDs for the same form', () => {
	const { win, doc, jquery, tracked } = storefront();
	mount(win, doc);
	jquery.gform_confirmation_loaded({}, 17);
	jquery.gform_confirmation_loaded({}, 17);
	assert.equal(tracked.length, 2);
	for (const [name, payload] of tracked) {
		assert.equal(name, 'generate_lead');
		assert.equal(payload.lead_source, 'Gravity Forms');
		assert.match(payload.lead_id, /^17-.+/);
	}
	assert.notEqual(tracked[0][1].lead_id, tracked[1][1].lead_id);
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

test('late native tracker decisions identify once, forget revoked data and refetch on regrant', async () => {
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
	assert.deepEqual(ids, ['1', '2']);
});

test('a page restored from history discards an unconsumed selection without replaying it', async () => {
	const page = storefront();
	const storage = tabStorage();
	page.win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	page.win.sessionStorage = storage;
	page.win.addEventListener = page.doc.addEventListener;
	const cards = [{ className: 'post-42 product' }];
	page.doc.querySelectorAll = () => cards;
	page.doc.body.className = 'post-type-archive-product';
	mount(page.win, page.doc);
	const target = { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: cards[0] };
	page.emit('click', { target, ctrlKey: true });
	assert.equal(storage.values.size, 0);
	page.emit('click', { target });
	assert.equal(storage.values.size, 1);
	page.emit('pageshow', { persisted: true });
	assert.equal(storage.values.size, 0);
	assert.equal(page.requests.some(url => url.href.includes('select_item')), false);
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
	assert.equal(requests[0].options.body, 'nonce=fresh');
});

test('the composer JS test command includes every storefront test', () => {
	assert.equal(require('../../composer.json').scripts['test:js'], 'node --test tests/js/*.test.js');
});

test('private cart requests use the same POST protection as session events', async () => {
	for (const slug of ['cart', 'checkout']) {
		const { win, doc, requests } = storefront();
		doc.body.className = 'woocommerce-' + slug;
		mount(win, doc);
		await settle();
		assert.equal(requests[0].options.method, 'POST');
		assert.equal(requests[0].options.headers['X-Hardal-Request'], '1');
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
	win.fetch = async url => !url.includes('begin_checkout') ? {} : {
		payload: { items: [{}], currency: 'USD', value: ++calls === 1 ? 15 : 12, coupon: cart.coupons[0]?.code }
	};
	mount(win, doc);
	await settle();
	cart.coupons = [{ code: 'SAVE' }];
	cart.totals.total_price = '1200';
	notify();
	notify();
	emit('change', { target: { type: 'radio', checked: true, name: 'payment_method', value: 'cod' } });
	await settle();
	assert.equal(calls, 2);
	assert.deepEqual(tracked.map(([name, data]) => [name, data.value, data.coupon]), [['begin_checkout', 15, undefined], ['add_payment_info', 12, 'SAVE']]);
});

test('classic package and rate IDs deduplicate changes, clicks and submits even before checkout loads', async () => {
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

test('a delayed grant retries selection once with identify off and preserves navigation checks', async () => {
	for (const [id, age, navigation, expected, native] of [
		['42', 0, 'navigate', 1, true], ['42', 0, 'navigate', 1],
		['43', 0, 'navigate', 0], ['42', 300000, 'navigate', 0],
		['42', 0, 'reload', 0], ['42', 0, 'back_forward', 0]
	]) {
		const { win, doc, tracked, emit } = storefront();
		const scheduler = createScheduler();
		doc.currentScript = button({ 'data-hardal-identify': 'off' });
		doc.body.className = 'single-product postid-42';
		let consent = 'unknown';
		win.hrd.consentStatus = () => ({ data: { consent } });
		win.performance = { getEntriesByType: () => [{ type: navigation }] };
		win.sessionStorage = tabStorage();
		const key = 'hardalAnalyticsSelectItem:https://example.com/store/';
		const entry = JSON.stringify({ product_id: id, item_list_id: 'shop', item_list_name: 'Shop', ts: Date.now() - age });
		win.sessionStorage.setItem(key, entry);
		mount(win, doc, native ? scheduler : undefined);
		await settle();
		assert.equal(win.sessionStorage.getItem(key), entry);
		consent = 'granted';
		if (native) scheduler.tick();
		else emit('hardal_analytics_consent', {});
		await settle();
		assert.equal(scheduler.size, 0);
		assert.equal(tracked.filter(([name]) => name === 'select_item').length, expected);
		assert.equal(win.sessionStorage.values.size, 0);
		win.sessionStorage.setItem(key, entry);
		emit('hardal_analytics_consent', {});
		scheduler.tick();
		await settle();
		assert.equal(win.sessionStorage.getItem(key), entry);
		assert.equal(tracked.filter(([name]) => name === 'view_item').length, 1);
	}
});

test('a slow selection precedes view_item and a failed selection still permits the view', async () => {
	for (const fail of [false, true]) {
		const { win, doc, tracked } = storefront();
		doc.body.className = 'single-product postid-42';
		win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
		win.sessionStorage = tabStorage();
		win.sessionStorage.setItem('hardalAnalyticsSelectItem:https://example.com/store/', JSON.stringify({
			product_id: '42', item_list_id: 'shop', item_list_name: 'Shop', ts: Date.now()
		}));
		let finish;
		const fetch = win.fetch.bind(win);
		win.fetch = url => !url.includes('select_item') ? fetch(url) : new Promise((resolve, reject) => {
			finish = () => fail ? reject(Error('offline')) : resolve({ event: 'select_item', payload: {} });
		});
		mount(win, doc);
		await settle();
		assert.equal(tracked.length, 0);
		finish();
		await settle();
		assert.deepEqual(tracked.map(([name]) => name), fail ? ['view_item'] : ['select_item', 'view_item']);
	}
});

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
	assert.equal(requests.filter(url => url.href.includes('_session')).length, 2);
	assert.deepEqual(tracked.at(-1), ['remove_from_cart', { value: 17 }]);
});

test('variation initialization uses the selected ID and ignores repeat notifications', async () => {
	const { win, doc, jquery, requests } = storefront();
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
	assert.deepEqual(requests.filter(url => url.href.includes('view_item')).map(url => url.searchParams.get('product_id')), ['55', '56']);
});

test('encoded confirmation slugs match pretty and plain URLs without accepting malformed paths', () => {
	const order = { id: '42', key: 'abc' };
	assert.deepEqual(orderFromLocation({ pathname: '/store/te%C5%9Fekk%C3%BCr/42/', search: '?key=abc' }, 'teşekkür'), order);
	assert.deepEqual(orderFromLocation({ search: '?te%C5%9Fekk%C3%BCr=42&key=abc' }, 'te%C5%9Fekk%C3%BCr'), order);
	assert.equal(orderFromLocation({ pathname: '/%zz/42/', search: '?key=abc' }, 'thanks'), null);
});

test('product views send only the resolved ID and fall back to the parent', async () => {
	for (const resolved of [true, false]) {
		const { win, doc, jquery, requests } = storefront();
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
		const view = requests.filter(url => url.href.includes('_view_item'));
		assert.equal(view.length, 1);
		assert.equal(view[0].searchParams.get('product_id'), resolved ? '55' : '42');
		assert.equal(view[0].searchParams.has('variation'), false);
	}
});

test('select_item finishing before variation initialization does not send a parent impression', async () => {
	const { win, doc, jquery, requests } = storefront();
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
	assert.deepEqual(requests.filter(url => url.href.includes('view_item')).map(url => url.searchParams.get('product_id')), ['55']);
});

test('the options block follows its bound variation ID without jQuery', async () => {
	const { win, doc, requests } = storefront();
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
	const views = requests.filter(url => url.href.includes('_view_item'));
	assert.deepEqual(views.map(url => url.searchParams.get('product_id')), ['55', '56']);
	assert.equal(views[1].searchParams.has('variation'), false);
});

test('collection renders deduplicate initial products and refresh impressions and click context', async () => {
	const { win, doc, requests, emit } = storefront();
	doc.body.className = 'post-type-archive-product';
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.sessionStorage = tabStorage();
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
	const lists = requests.filter(url => url.href.includes('_item_list'));
	assert.deepEqual(lists.map(url => url.searchParams.get('product_ids')), ['42', '55,44']);
	assert.equal(win.sessionStorage.values.size, 1);
	const selection = JSON.parse([...win.sessionStorage.values.values()][0]);
	assert.equal(selection.item_list_name, 'Coats');
	assert.equal(selection.product_id, '44');
});

test('query-based storefront languages survive WooCommerce URL construction', async () => {
	const { win, doc, requests } = storefront();
	doc.currentScript = button({ 'data-hardal-home': 'https://example.com/shop?lang=de#top' });
	mount(win, doc);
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
	const { win, doc, emit, requests } = storefront();
	const roots = [{}, {}];
	let cards = roots.map((root, i) => ({ className: 'product post-' + (i + 1), closest: () => root }));
	doc.querySelectorAll = selector => selector.includes('.product,') ? cards : [];
	mount(win, doc);
	await settle();
	cards = cards.slice(1);
	emit('wc-blocks_product_list_rendered', { target: roots[0] });
	await settle();
	const ids = requests.filter(url => url.href.includes('_item_list')).map(url => url.searchParams.get('product_ids'));
	assert.deepEqual(ids, ['1', '2']);
});

test('private events use a fresh nonce from an uncached same-origin POST', async () => {
	const { win, doc, requests, nonces, tracked } = storefront({
		events: ['login', 'sign_up'].map(event => ({ event, payload: { method: 'WordPress' } }))
	});
	win.location = { pathname: '/order-received/23/', search: '?key=test' };
	mount(win, doc);
	await settle();
	assert.equal(nonces.length, 1);
	assert.equal(nonces[0].options.method, 'POST');
	assert.equal(nonces[0].options.cache, 'no-store');
	assert.equal(nonces[0].options.credentials, 'same-origin');
	assert.equal(nonces[0].options.mode, 'same-origin');
	assert.equal(requests.length, 2);
	for (const request of requests) assert.equal(new URLSearchParams(request.options.body).get('nonce'), 'fresh');
	assert.deepEqual(tracked.slice(0, 2), [['login', { method: 'WordPress' }], ['sign_up', { method: 'WordPress' }]]);
});

test('no identity request for unknown or denied consent and no identify after withdrawal during fetch', async () => {
	for (const initial of ['unknown', 'denied', 'granted']) {
		const { win, doc, tracked, requests } = storefront();
		let status = initial;
		win.hrd.consentStatus = () => ({ data: { consent: status } });
		const ids = [];
		win.hrd.identify = id => ids.push(id);
		const fetch = win.fetch.bind(win);
		win.fetch = async (url, options) => {
			const data = await fetch(url, options);
			if (!url.includes('_session')) return data;
			status = 'denied';
			return { identify: { userId: '42' }, events: [{ event: 'login', payload: { method: 'WordPress' } }] };
		};
		mount(win, doc);
		await settle();
		assert.equal(requests[0].options.body.includes('identify=1'), initial === 'granted');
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
	assert.equal(requests[0].options.body.includes('identify=1'), false);
	choice = 'granted';
	emit('hardal_analytics_consent', {});
	await settle();
	emit('hardal_analytics_consent', {});
	await settle();
	assert.deepEqual(ids, ['7']);
});

test('a list selection is private to its site and carries only list context', async () => {
	const storage = tabStorage();
	const { win, doc, emit } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	win.sessionStorage = storage;
	const card = { className: 'post-42 product' };
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = () => [card];
	mount(win, doc);
	emit('click', { target: { tagName: 'A', parentNode: card, className: 'woocommerce-LoopProduct-link' } });
	assert.equal(storage.values.size, 1);
	const entry = JSON.parse([...storage.values.values()][0]);
	assert.deepEqual(entry, { product_id: '42', item_list_id: 'shop', item_list_name: 'Shop', ts: entry.ts });
	for (const site of ['other', 'store']) {
		const page = storefront();
		page.win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
		page.win.sessionStorage = storage;
		page.doc.currentScript = button({ 'data-hardal-home': 'https://example.com/' + site + '/' });
		page.doc.body.className = 'single-product postid-42';
		mount(page.win, page.doc);
		await settle();
		assert.deepEqual(page.tracked.map(([event]) => event), site === 'store' ? ['select_item', 'view_item'] : ['view_item']);
	}
});

test('list batches retain category names and all public items', async () => {
	const { win, doc, requests, tracked } = storefront();
	doc.body.className = 'tax-product_cat term-coats';
	doc.querySelectorAll = () => Array.from({ length: 101 }, (_, i) => ({ className: 'post-' + (i + 1) + ' product' }));
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const data = await fetch(url, options);
		if (data.event === 'view_item_list') {
			const params = new URL(url).searchParams;
			data.payload = {
				item_list_id: params.get('item_list_id'),
				item_list_name: params.get('item_list_name'),
				items: params.get('product_ids').split(',').map(item_id => ({ item_id }))
			};
		}
		return data;
	};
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
	win.fetch = async url => url.includes('begin_checkout') ? { payload } : {};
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

test('an unavailable nonce prevents consuming the session and purchase', async () => {
	const { win, doc, requests, tracked } = storefront({ events: [{ event: 'login', payload: {} }] });
	win.location = { pathname: '/order-received/12/', search: '?key=test' };
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => url.includes('_nonce') ? { success: false } : fetch(url, options);
	mount(win, doc);
	await settle();
	assert.deepEqual(requests, []);
	assert.deepEqual(tracked, []);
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
	const { win, doc, emit } = storefront();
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
		assert.equal(win.sessionStorage.values.size, Number(selected), className);
		win.sessionStorage.values.clear();
	}
});

test('collection impressions and clicks use each local context, heading or archive fallback', async () => {
	const { win, doc, requests, emit } = storefront();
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
	const lists = requests.filter(url => url.href.includes('_item_list'));
	assert.deepEqual(lists.map(url => [url.searchParams.get('item_list_id'), url.searchParams.get('item_list_name')]), [
		['related', 'Related products'], ['upsells', 'Upsells'], ['cross-sells', 'Pairs well with'],
		['new-arrivals', 'New this week'], ['Staff picks', 'Staff picks'], ['product_cat:shirts', 'Category']
	]);
	emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: cards[2] } });
	const selection = JSON.parse([...win.sessionStorage.values.values()][0]);
	assert.deepEqual([selection.item_list_id, selection.item_list_name], ['cross-sells', 'Pairs well with']);
});

test('classic shortcode and brand grids share list context between impressions and clicks', async () => {
	for (const [classes, title] of [['home page', ''], ['archive tax-product_brand term-acme', 'Acme']]) {
		const { win, doc, requests, tracked, emit } = storefront();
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
		const list = requests.find(url => url.href.includes('_item_list')).searchParams;
		assert.equal(list.get('item_list_id'), 'products');
		assert.equal(list.get('item_list_name'), title || 'Products');
		assert.equal(tracked[1][1].item_list_id, list.get('item_list_id'));
		assert.equal(tracked[1][1].item_list_name, list.get('item_list_name'));
	}
});

test('classic related, upsells and cross-sells are separate lists outside archives', async () => {
	const { win, doc, requests } = storefront();
	doc.body.className = 'single-product postid-9';
	const cards = ['related', 'up-sells', 'cross-sells'].map(className => {
		const root = { className: className + ' products' };
		return { className: 'product post-42', closest: selector => selector.includes('.' + className) ? root : null };
	});
	doc.querySelectorAll = selector => selector.includes('.products .product') ? cards : [];
	mount(win, doc);
	await settle();
	assert.deepEqual(requests.filter(url => url.href.includes('_item_list')).map(url => url.searchParams.get('item_list_id')),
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
	await settle();
	assert.deepEqual(requests.map(url => url.options.body), ['nonce=fresh&identify=1', 'nonce=new%2B1&identify=1']);
	assert.deepEqual(ids, ['42']);
	assert.deepEqual(tracked, [['add_to_cart', { value: 2 }]]);
	jquery.updated_wc_div();
	await settle();
	assert.deepEqual(requests.slice(2).map(url => url.options.body), ['nonce=new%2B1', 'nonce=new%2B3']);
});

test('identify-only pages wait for a grant before requesting a nonce or session', async () => {
	for (const initial of ['unknown', 'denied']) {
		const { win, doc, nonces, requests } = storefront({ identify: { userId: '42' } });
		const scheduler = createScheduler();
		doc.currentScript = button({ 'data-hardal-commerce': 'off', 'data-hardal-admin-ajax': 'https://example.com/admin-ajax.php' });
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
		assert.equal(nonces.length, 1);
		assert.equal(requests.length, 1);
		assert.match(requests[0].options.body, /identify=1/);
		assert.deepEqual(ids, ['42']);
	}
});

test('identify-only withdrawal while the nonce loads prevents the session request', async () => {
	const { win, doc, requests } = storefront();
	doc.currentScript = button({ 'data-hardal-commerce': 'off' });
	let status = 'granted';
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.identify = () => {};
	mount(win, doc);
	status = 'denied';
	await settle();
	assert.equal(requests.length, 0);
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
	assert.equal(requests.length, 2);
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
	const { win, doc, requests } = storefront();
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
	assert.deepEqual(requests.filter(url => url.href.includes('_view_item')).map(url => url.searchParams.get('product_id')), ['55']);
});

test('unrelated quick views and options blocks cannot replace the current product', async () => {
	for (const selector of ['form.variations_form', '.wc-block-add-to-cart-with-options']) {
		for (const hasOwnForm of [false, true]) {
			const { win, doc, requests } = storefront();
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
			const views = requests.filter(url => url.href.includes('_view_item'));
			assert.deepEqual(views.map(url => url.searchParams.get('product_id')), [hasOwnForm ? '55' : '42']);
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
			const page = storefront({ ...session, identify: { userId: '42' } });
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
		const shop = open('post-type-archive-product', {});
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
			{ events: [{ event: 'add_to_cart', payload: { items: [{ item_id: '42' }] } }] });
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
		for (const [name, payload] of leads.tracked) {
			assert.equal(name, 'generate_lead');
			assert.match(payload.lead_id, /.+/);
		}
		const granted = choice === 'granted';
		assert.deepEqual(writes, granted ? [
			['sessionStorage', 'remove', key], ['sessionStorage', 'set', key], ['sessionStorage', 'remove', key]
		] : []);
		if (!granted) assert.deepEqual(reads, []);
		assert.deepEqual(identified, granted ? ['42', '42', '42'] : []);
		assert.equal(shop.requests.some(url => url.options.body?.includes('identify=1')), granted);
		assert.deepEqual(calls, []);
		assert.deepEqual(shop.tracked.map(([name]) => name), granted ?
			['view_item_list', 'select_promotion'] : ['view_item_list', 'select_promotion', 'select_item']);
		assert.deepEqual(product.tracked.map(([name]) => name), granted ? ['select_item', 'view_item'] : ['view_item']);
	});
}

test('WP permission requires a literal tracker grant for storage and identity', () => {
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
	const fetch = win.fetch.bind(win);
	win.fetch = async (url, options) => {
		const data = await fetch(url, options);
		if (data.event === 'view_item_list') data.payload.items = [item];
		return data;
	};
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

test('blocked storage and a pending product list fall back to the public selection request', async () => {
	const { win, doc, emit, tracked, requests } = storefront();
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	Object.defineProperty(win, 'sessionStorage', { get() { throw Error('blocked'); } });
	const card = { className: 'post-42 product' };
	doc.body.className = 'post-type-archive-product';
	doc.querySelectorAll = selector => selector.includes('.product') ? [card] : [];
	mount(win, doc);
	emit('click', { target: { tagName: 'A', className: 'woocommerce-LoopProduct-link', parentNode: card } });
	const request = requests.find(url => url.href.includes('select_item'));
	assert.deepEqual(Object.fromEntries(request.searchParams), {
		'wc-ajax': 'hardal_analytics_select_item', product_id: '42', item_list_id: 'shop', item_list_name: 'Shop'
	});
	await settle();
	assert.equal(tracked.filter(([name]) => name === 'select_item').length, 1);
});

test('a generic grant enables identify and withdrawal blocks it on later refreshes', async () => {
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
	emit('wp_listen_for_consent_change', { detail: { accepted: true } });
	await settle();
	assert.equal(status, 'granted');
	assert.deepEqual(ids, ['42']);
	emit('wp_listen_for_consent_change', { detail: { accepted: false } });
	emit('wc-blocks_added_to_cart', {});
	await settle();
	assert.equal(status, 'denied');
	assert.deepEqual(requests.map(url => url.options.body.includes('identify=1')), [false, true, false]);
});
