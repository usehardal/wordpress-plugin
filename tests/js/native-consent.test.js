'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { createBridge } = require('../../assets/js/consent-bridge.js');
const { createScheduler } = require('./storefront.js');

function banner(cookie = '') {
	let status = 'unknown';
	const calls = [];
	const pending = [];
	const win = {
		wp_has_consent: () => false, wp_consent_type: 'optin', document: { cookie },
		hrd: {
			consentStatus: () => ({ data: { consent: status } }),
			consent(value) {
				status = value;
				calls.push(value);
				return new Promise(resolve => pending.push(() => { status = value; resolve(); }));
			}
		}
	};
	return { win, calls, pending };
}

test('saved and event-only statistics refusals block native grants before transmission', () => {
	for (const cookie of ['wp_consent_statistics=deny', '', 'wp_consent_statistics=allow']) {
		const { win, calls } = banner(cookie);
		const bridge = createBridge(win, createScheduler());
		bridge.syncFromWp();
		if (!cookie.endsWith('deny')) bridge.onChange({ detail: { statistics: 'deny' } });
		const before = calls.slice();
		win.hrd.consent('granted');
		assert.deepEqual(calls, before);
		assert.equal(win.hrd.consentStatus().data.consent, 'denied');
		assert.equal(bridge.granted(), false);
		win.document.cookie = 'wp_consent_statistics=allow';
		bridge.onChange({ detail: { statistics: 'allow' } });
		assert.equal(bridge.granted(), true);
	}
});

test('a read-only tracker still accepts WP choices and blocks identity after withdrawal', () => {
	for (const frozen of [true, false]) {
		const { win, calls } = banner('wp_consent_statistics=allow');
		if (frozen) Object.freeze(win.hrd);
		else Object.defineProperty(win.hrd, 'consent', { writable: false });
		const bridge = createBridge(win, createScheduler());
		assert.equal(bridge.granted(), true);
		bridge.onChange({ detail: { accepted: false } });
		assert.deepEqual(calls, ['granted', 'denied']);
		assert.equal(bridge.granted(), false);
	}
});

for (const order of [[0, 1], [1, 0]]) {
	for (const latest of ['denied', 'granted']) {
		test('latest native ' + latest + ' survives response order ' + order, async () => {
			const { win, calls, pending } = banner();
			const bridge = createBridge(win, createScheduler());
			const first = latest === 'denied' ? 'granted' : 'denied';
			const requests = [win.hrd.consent(first), win.hrd.consent(latest)];
			for (const index of order) {
				pending[index]();
				await requests[index];
				assert.equal(bridge.granted(), latest === 'granted');
				assert.equal(win.hrd.consentStatus().data.consent, latest);
			}
			assert.deepEqual(calls, [first, latest, latest]);
		});
	}
}

test('a saved denial blocks grants even before WP consent type is ready', () => {
	const { win, calls } = banner('wp_consent_statistics=deny');
	win.waitfor_consent_hook = true;
	delete win.wp_consent_type;
	const bridge = createBridge(win, createScheduler());
	win.hrd.consent('granted');
	assert.equal(calls.includes('granted'), false);
	assert.equal(bridge.granted(), false);
});

test('a cookie updated with a WP grant cannot replay it after a native withdrawal', () => {
	const { win, calls } = banner('wp_consent_statistics=deny');
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	win.document.cookie = 'wp_consent_statistics=allow';
	bridge.onChange({ detail: { statistics: 'allow' } });
	win.hrd.consent('denied');
	assert.equal(bridge.granted(), false);
	assert.deepEqual(calls, ['denied', 'granted', 'denied']);
});

test('generic withdrawal cannot hide a newly saved statistics denial', () => {
	const { win, calls } = banner();
	const bridge = createBridge(win, createScheduler());
	win.document.cookie = 'wp_consent_statistics=deny';
	bridge.onChange({ detail: { accepted: false } });
	win.hrd.consent('granted');
	assert.deepEqual(calls, ['denied']);
	assert.equal(bridge.granted(), false);
});

test('a withdrawal through a previously captured method survives a late WP grant', async () => {
	const { win, pending } = banner('wp_consent_statistics=allow');
	const consent = win.hrd.consent;
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	consent('denied');
	assert.equal(bridge.granted(), false);
	pending[0]();
	await Promise.resolve();
	assert.equal(bridge.granted(), false);
	assert.equal(win.hrd.consentStatus().data.consent, 'denied');
});

test('without WP Consent API a banner grant does not access statistics cookies', () => {
	const { win, calls } = banner('wp_consent_statistics=deny');
	delete win.wp_has_consent;
	const bridge = createBridge(win, { ...createScheduler(), nativeOnly: true });
	bridge.syncFromWp();
	win.hrd.consent('granted');
	assert.equal(bridge.granted(), true);
	let reads = 0;
	win.document = { get cookie() { reads++; throw Error('blocked'); } };
	assert.equal(bridge.granted(), true);
	assert.equal(reads, 0);
	assert.deepEqual(calls, ['granted']);
});

test('removing an old allow cannot erase an event denial or change the error contract', async () => {
	const { win, calls } = banner('wp_consent_statistics=allow');
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	bridge.onChange({ detail: { statistics: 'deny' } });
	win.document.cookie = '';
	const response = win.hrd.consent('granted');
	assert.equal(bridge.granted(), false);
	assert.deepEqual(calls, ['granted', 'denied']);
	const result = await response;
	assert.equal(result.error.code, 'CONSENT_REQUIRED');
	assert.equal(result.path, '/collect/');
	assert.equal(new Date(result.timestamp).toISOString(), result.timestamp);
});

test('clearing the statistics cookie cannot erase a native withdrawal', async () => {
	const { win, pending } = banner('wp_consent_statistics=allow');
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	win.hrd.consent('denied');
	win.document.cookie = '';
	pending[0]();
	await Promise.resolve();
	assert.equal(win.hrd.consentStatus().data.consent, 'denied');
	assert.equal(bridge.granted(), false);
});

test('a banner that updates the cookie and grants sends one grant', () => {
	const { win, calls } = banner('wp_consent_statistics=deny');
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	win.document.cookie = 'wp_consent_statistics=allow';
	win.hrd.consent('granted');
	assert.deepEqual(calls, ['denied', 'granted']);
	assert.equal(bridge.granted(), true);
});

test('a failed banner withdrawal immediately blocks identify', () => {
	const { win } = banner();
	const send = win.hrd.consent;
	win.hrd.consent = value => {
		if (value === 'denied') throw Error('unavailable');
		return send(value);
	};
	const bridge = createBridge(win, createScheduler());
	win.hrd.consent('granted');
	assert.equal(bridge.granted(), true);
	assert.throws(() => win.hrd.consent('denied'));
	assert.equal(bridge.granted(), false);
});

test('a native grant already made before the observer loads is recognized', () => {
	const { win, calls } = banner();
	delete win.wp_has_consent;
	win.hrd.consent('granted');
	const bridge = createBridge(win, { ...createScheduler(), nativeOnly: true });
	assert.equal(bridge.granted(), true);
	assert.deepEqual(calls, ['granted']);
});

test('a change from a reported and saved denial to saved allow takes effect once', () => {
	const { win, calls } = banner('wp_consent_statistics=deny');
	const bridge = createBridge(win, createScheduler());
	bridge.onChange({ detail: { statistics: 'deny' } });
	win.document.cookie = 'wp_consent_statistics=allow';
	win.hrd.consent('granted');
	assert.equal(bridge.granted(), true);
	assert.deepEqual(calls, ['denied', 'granted']);
});

test('WP mode checks denials before API load and waits for readiness before identifying', () => {
	for (const cookie of ['wp_consent_statistics=deny', '']) {
		const { win, calls } = banner(cookie);
		delete win.wp_has_consent;
		const bridge = createBridge(win, createScheduler());
		bridge.syncFromWp();
		win.hrd.consent('granted');
		assert.equal(calls.includes('granted'), !cookie);
		assert.equal(bridge.granted(), false);
		win.wp_has_consent = () => false;
		assert.equal(bridge.granted(), !cookie);
	}
});

test('a statistics event backed by a cookie loses its grant when cookie access fails', () => {
	const { win } = banner('wp_consent_statistics=allow');
	const bridge = createBridge(win, createScheduler());
	bridge.onChange({ detail: { statistics: 'allow' } });
	assert.equal(bridge.granted(), true);
	win.document = { get cookie() { throw Error('blocked'); } };
	assert.equal(bridge.granted(), false);
	win.document = { cookie: '' };
	assert.equal(bridge.granted(), false);
});

test('an independent Hardal grant survives removal of a matching statistics cookie', () => {
	for (const nativeFirst of [true, false]) {
		const { win } = banner();
		const bridge = createBridge(win, createScheduler());
		if (nativeFirst) win.hrd.consent('granted');
		win.document.cookie = 'wp_consent_statistics=allow';
		bridge.syncFromWp();
		bridge.onChange({ detail: { statistics: 'allow' } });
		if (!nativeFirst) win.hrd.consent('granted');
		win.document.cookie = '';
		assert.equal(bridge.granted(), true);
	}
});

test('a saved allow cannot undo a native withdrawal through a captured method', () => {
	const { win } = banner();
	const consent = win.hrd.consent;
	const bridge = createBridge(win, createScheduler());
	win.hrd.consent('granted');
	consent('denied');
	win.document.cookie = 'wp_consent_statistics=allow';
	assert.equal(bridge.granted(), false);
});
