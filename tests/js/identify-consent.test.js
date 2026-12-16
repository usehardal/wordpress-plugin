'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { mount } = require('../../assets/js/woocommerce-events.js');
const { button, createScheduler, storefront, settle } = require('./storefront.js');

test('missing identify attribute keeps identity off even with granted consent', async () => {
	const { win, doc, requests } = storefront({ identify: { userId: '42' } });
	doc.currentScript = null;
	const ids = [];
	win.hrd.identify = id => ids.push(id);
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	mount(win, doc);
	await settle();
	assert.deepEqual(requests, []);
	assert.deepEqual(ids, []);
});

test('generic acceptance keeps events anonymous until statistics consent is granted', async () => {
	const { win, doc, emit, requests, tracked } = storefront({ identify: { userId: '42' }, events: [{ event: 'view_cart', payload: {} }] });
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
	emit('wc-blocks_added_to_cart', {});
	await settle();
	assert.equal(status, 'unknown');
	assert.deepEqual(ids, []);
	assert.equal(tracked.at(-1)[0], 'view_cart');
	emit('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
	await settle();
	assert.equal(status, 'granted');
	assert.deepEqual(ids, ['42']);
	emit('wp_listen_for_consent_change', { detail: { accepted: false } });
	emit('wc-blocks_added_to_cart', {});
	await settle();
	assert.equal(status, 'denied');
	assert.deepEqual(requests.map(url => url.options.body.includes('identify=1')), [false, false]);
});

test('a site banner can grant Hardal consent with WP active and no statistics cookie', async () => {
	const { win, doc } = storefront({ identify: { userId: '42' } });
	const scheduler = createScheduler();
	const ids = [];
	let status = 'unknown';
	win.wp_has_consent = () => false;
	win.wp_consent_type = 'optin';
	win.hrd.consent = value => { status = value; };
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.identify = id => ids.push(id);
	require('../../assets/js/consent-bridge.js').mount(win, doc, scheduler);
	mount(win, doc, scheduler);
	await settle();
	assert.deepEqual(ids, []);
	win.hrd.consent('granted');
	scheduler.tick();
	await settle();
	assert.deepEqual(ids, ['42']);
});

test('native-only identification checks the latest tracker status without wrapping consent', async () => {
	const { win, doc, emit, requests } = storefront({ identify: { userId: '42' } });
	const scheduler = createScheduler();
	const ids = [];
	let status = 'unknown';
	let finish;
	const tracker = win.hrd;
	delete win.hrd;
	doc.currentScript = button({ 'data-hardal-consent': 'native' });
	require('../../assets/js/consent-bridge.js').mount(win, doc, scheduler);
	doc.currentScript = button({ 'data-hardal-page': JSON.stringify({ identify: { userId: '42' } }) });
	win.hrd = tracker;
	tracker.consentStatus = () => ({ data: { consent: status } });
	tracker.identify = id => ids.push(id);
	tracker.consent = value => {
		status = value;
		if (value === 'granted') return new Promise(resolve => { finish = () => { status = value; resolve(); }; });
	};
	emit('load', { target: button({ src: '/tracker.js' }) });
	mount(win, doc, scheduler);
	await settle();
	const pending = tracker.consent('granted');
	finish();
	await pending;
	tracker.consent('denied');
	scheduler.tick();
	await settle();
	assert.equal(status, 'denied');
	assert.deepEqual(ids, []);
	assert.equal(requests.some(url => url.options.body.includes('identify=1')), false);
	tracker.consent('granted');
	scheduler.tick();
	await settle();
	assert.deepEqual(ids, ['42']);
});

test('native-only pages ignore WP events, cookies and API polling', async () => {
	const { win, doc, emit, requests } = storefront({ identify: { userId: '42' } });
	const scheduler = createScheduler();
	const ids = [];
	let status = 'unknown';
	win.hrd.consent = value => { status = value; };
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	win.hrd.identify = id => ids.push(id);
	doc.currentScript = button({ 'data-hardal-consent': 'native' });
	doc.cookie = 'wp_consent_statistics=deny';
	require('../../assets/js/consent-bridge.js').mount(win, doc, scheduler);
	assert.equal(scheduler.size, 0);
	doc.currentScript = button({ 'data-hardal-page': JSON.stringify({ identify: { userId: '42' } }) });
	mount(win, doc, scheduler);
	emit('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
	await settle();
	assert.equal(status, 'unknown');
	assert.deepEqual(requests, []);
	win.hrd.consent('granted');
	scheduler.tick();
	await settle();
	assert.deepEqual(ids, ['42']);
});

test('removing a saved statistics grant while tracker loading is pending blocks identify', async () => {
	const session = { identify: { userId: '42' } };
	const { win, doc, emit, requests } = storefront(session);
	const scheduler = createScheduler();
	const ids = [];
	let status = 'unknown';
	win.wp_has_consent = () => false;
	win.hrd.consent = value => { status = value; };
	win.hrd.consentStatus = () => ({ data: { consent: status } });
	require('../../assets/js/consent-bridge.js').mount(win, doc, scheduler);
	doc.cookie = 'wp_consent_statistics=allow';
	emit('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
	mount(win, doc, scheduler);
	await settle();
	assert.deepEqual(requests, []);
	doc.cookie = '';
	win.hrd.identify = id => ids.push(id);
	scheduler.tick();
	await settle();
	assert.deepEqual(ids, []);
});
