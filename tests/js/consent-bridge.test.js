'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { createBridge, mount, mapConsentValue } = require('../../assets/js/consent-bridge.js');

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

test('maps WP Consent API statistics values and ignores other categories', () => {
	assert.equal(mapConsentValue('allow'), 'granted');
	assert.equal(mapConsentValue('deny'), 'denied');
	assert.equal(mapConsentValue('granted'), null);
	assert.equal(mapConsentValue('maybe'), null);
});

test('calls hrd.consent immediately when the tracker is already ready', () => {
	const calls = [];
	const win = {
		hrd: { consent: (value) => calls.push(value) },
		wp_has_consent: (category) => category === 'statistics'
	};
	const bridge = createBridge(win, createScheduler());
	assert.equal(bridge.syncFromWp(), true);
	assert.deepEqual(calls, ['granted']);
	bridge.syncFromWp();
	assert.deepEqual(calls, ['granted']);
});

test('denied statistics call hrd.consent denied', () => {
	const calls = [];
	const win = {
		hrd: { consent: (value) => calls.push(value) },
		wp_has_consent: () => false
	};
	createBridge(win, createScheduler()).syncFromWp();
	assert.deepEqual(calls, ['denied']);
});

test('waits until tracker.js defines hrd.consent', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = {
		hrd: null,
		wp_has_consent: () => false
	};
	const bridge = createBridge(win, scheduler);
	bridge.syncFromWp();
	assert.deepEqual(calls, []);
	assert.equal(scheduler.size, 1);

	win.hrd = { consent: (value) => calls.push(value) };
	scheduler.tick();
	assert.deepEqual(calls, ['denied']);
	assert.equal(scheduler.size, 0);
	scheduler.tick();
	assert.deepEqual(calls, ['denied']);
});

test('keeps only the latest consent choice if it changes before the tracker is ready', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = { hrd: null, wp_has_consent: () => false };
	const bridge = createBridge(win, scheduler);
	bridge.syncFromWp();
	bridge.onChange({ detail: { statistics: 'allow' } });
	win.hrd = { consent: (value) => calls.push(value) };
	scheduler.tick();
	assert.deepEqual(calls, ['granted']);
});

test('updates consent without a reload after the tracker is ready', () => {
	const calls = [];
	const win = {
		hrd: { consent: (value) => calls.push(value) },
		wp_has_consent: () => true
	};
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	bridge.onChange({ detail: { statistics: 'deny' } });
	bridge.onChange({ detail: { marketing: 'allow' } });
	bridge.onChange({ detail: { statistics: 'maybe' } });
	bridge.onChange({});
	assert.deepEqual(calls, ['granted', 'denied']);
});

test('does not call hrd.consent when wp_has_consent is missing', () => {
	const calls = [];
	const win = { hrd: { consent: (value) => calls.push(value) } };
	const bridge = createBridge(win, createScheduler());
	assert.equal(bridge.syncFromWp(), false);
	bridge.onChange({ detail: { functional: 'allow' } });
	assert.deepEqual(calls, []);
});

test('retries when hrd.consent throws and then succeeds', () => {
	const calls = [];
	let attempts = 0;
	const scheduler = createScheduler();
	const win = {
		hrd: {
			consent(value) {
				attempts += 1;
				if (attempts === 1) {
					throw new Error('tracker not ready');
				}
				calls.push(value);
			}
		},
		wp_has_consent: () => true
	};
	createBridge(win, scheduler).syncFromWp();
	assert.deepEqual(calls, []);
	scheduler.tick();
	assert.deepEqual(calls, ['granted']);
});

test('stops polling after the attempt cap, but a later tracker load can still flush', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = { hrd: null, wp_has_consent: () => true };
	const bridge = createBridge(win, { ...scheduler, maxHrdAttempts: 2 });
	bridge.syncFromWp();
	scheduler.tick();
	scheduler.tick();
	assert.equal(scheduler.size, 0);
	win.hrd = { consent: (value) => calls.push(value) };
	scheduler.tick();
	assert.deepEqual(calls, []);
	bridge.flush();
	assert.deepEqual(calls, ['granted']);
});

test('mount listens for consent changes and tracker load', () => {
	const calls = [];
	const listeners = {};
	const win = {
		hrd: null,
		wp_has_consent: () => false,
		setInterval() {
			return 0;
		},
		clearInterval() {}
	};
	const doc = {
		addEventListener(type, fn, capture) {
			listeners[type] = { fn, capture };
		}
	};
	mount(win, doc);
	assert.equal(typeof listeners.wp_listen_for_consent_change.fn, 'function');
	assert.equal(listeners.load.capture, true);
	assert.deepEqual(calls, []);

	win.hrd = { consent: (value) => calls.push(value) };
	listeners.load.fn({ target: { getAttribute: (name) => (name === 'src' ? 'https://analytics.example.com/tracker.js' : '') } });
	assert.deepEqual(calls, ['denied']);

	listeners.wp_listen_for_consent_change.fn({ detail: { statistics: 'allow' } });
	assert.deepEqual(calls, ['denied', 'granted']);
	listeners.load.fn({ target: { getAttribute: () => 'https://example.com/other.js' } });
	assert.deepEqual(calls, ['denied', 'granted']);
});

test('mount waits for wp_has_consent and then forwards the current choice', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = {
		hrd: { consent: (value) => calls.push(value) }
	};
	const doc = { addEventListener() {} };
	mount(win, doc, scheduler);
	assert.deepEqual(calls, []);
	assert.equal(scheduler.size, 1);
	win.wp_has_consent = () => true;
	scheduler.tick();
	assert.deepEqual(calls, ['granted']);
	assert.equal(scheduler.size, 0);
});
