'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { createBridge, mount, mapConsentValue } = require('../../assets/js/consent-bridge.js');

const { createScheduler } = require('./storefront.js');

function savedStatistics(value = 'allow') {
	return {
		document: { cookie: 'wp_consent_statistics=' + value },
		wp_has_consent: category => category === 'statistics' && value === 'allow'
	};
}

test('saved statistics denial uses the configured prefix before the first tracker event', () => {
	const attrs = { 'data-hardal-src': '/tracker.js' };
	const tag = {
		getAttribute: key => attrs[key],
		setAttribute: (key, value) => { attrs[key] = value; },
		removeAttribute: key => { delete attrs[key]; }
	};
	const doc = {
		addEventListener() {}, querySelector: () => tag,
		cookie: 'wp_consent_statistics=allow; site_statistics-anonymous=allow; site_statistics=deny'
	};
	const calls = [];
	const win = {
		wp_consent_type: 'optin', wp_has_consent: () => false, consent_api: { cookie_prefix: 'site' },
		hrd: { consent: value => calls.push(value) }
	};
	const bridge = mount(win, doc, createScheduler());
	assert.equal(attrs['data-consent'], 'denied');
	assert.equal(attrs.src, '/tracker.js');
	assert.deepEqual(calls, ['denied']);
	doc.cookie = 'site_statistics=allow';
	bridge.syncFromWp();
	assert.deepEqual(calls, ['denied', 'granted']);
});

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
		wp_consent_type: 'optin', ...savedStatistics()
	};
	const bridge = createBridge(win, createScheduler());
	assert.equal(bridge.syncFromWp(), true);
	assert.deepEqual(calls, ['granted']);
	bridge.syncFromWp();
	assert.deepEqual(calls, ['granted']);
});

test('opt-in starts unknown until a decision and explicit refusal sends denied', () => {
	const calls = [];
	const win = {
		hrd: { consent: (value) => calls.push(value) },
		wp_consent_type: 'optin', wp_has_consent: () => false
	};
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	assert.deepEqual(calls, []);
	bridge.onChange({ detail: { statistics: 'deny' } });
	assert.deepEqual(calls, ['denied']);
});

test('waits until tracker.js defines hrd.consent', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = {
		hrd: null,
		wp_consent_type: 'optin', wp_has_consent: () => false
	};
	const bridge = createBridge(win, scheduler);
	bridge.onChange({ detail: { statistics: 'deny' } });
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
	const win = { hrd: null, wp_consent_type: 'optin', wp_has_consent: () => false };
	const bridge = createBridge(win, scheduler);
	bridge.onChange({ detail: { statistics: 'deny' } });
	bridge.onChange({ detail: { statistics: 'allow' } });
	win.hrd = { consent: (value) => calls.push(value) };
	scheduler.tick();
	assert.deepEqual(calls, ['granted']);
});

test('updates consent without a reload after the tracker is ready', () => {
	const calls = [];
	const win = {
		hrd: { consent: (value) => calls.push(value) },
		wp_consent_type: 'optin', ...savedStatistics()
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
		wp_consent_type: 'optin', ...savedStatistics()
	};
	createBridge(win, scheduler).syncFromWp();
	assert.deepEqual(calls, []);
	scheduler.tick();
	assert.deepEqual(calls, ['granted']);
});

test('stops polling after the attempt cap, but a later tracker load can still flush', () => {
	const calls = [];
	const scheduler = createScheduler();
	const win = { hrd: null, wp_consent_type: 'optin', ...savedStatistics() };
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
		wp_consent_type: 'optin', wp_has_consent: () => false,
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
	listeners.wp_listen_for_consent_change.fn({ detail: { statistics: 'deny' } });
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
	win.wp_consent_type = 'optin';
	Object.assign(win, savedStatistics());
	scheduler.tick();
	assert.deepEqual(calls, ['granted']);
	assert.equal(scheduler.size, 0);
});

test('a deferred consent region, late API load and page restores use the latest choice once', () => {
	const scheduler = createScheduler();
	const listeners = {};
	const calls = [];
	const listen = (name, fn) => (listeners[name] ||= []).push(fn);
	const emit = (name, event) => listeners[name].forEach(fn => fn(event));
	const doc = { addEventListener: listen };
	const win = {
		addEventListener: listen, waitfor_consent_hook: true, ...savedStatistics(),
		hrd: { consent: choice => calls.push(choice) }
	};
	mount(win, doc, scheduler);
	mount(win, doc, scheduler);
	assert.deepEqual(calls, []);
	win.wp_consent_type = 'optin';
	emit('wp_consent_type_defined');
	assert.deepEqual(calls, ['granted']);
	Object.assign(win, savedStatistics('deny'));
	emit('pageshow', { persisted: true });
	assert.deepEqual(calls, ['granted', 'denied']);
});

test('blocked cookie access fails closed and a delayed API can recover after the poll expires', () => {
	const scheduler = createScheduler();
	const calls = [];
	const win = { hrd: { consent: value => calls.push(value) } };
	const listeners = {};
	mount(win, { addEventListener: (name, fn) => { listeners[name] = fn; } }, { ...scheduler, maxApiAttempts: 1 });
	scheduler.tick();
	assert.equal(scheduler.size, 0);
	win.wp_consent_type = 'optin';
	win.wp_has_consent = () => { throw Error('blocked'); };
	win.document = { get cookie() { throw Error('blocked'); } };
	listeners.load({ target: { tagName: 'SCRIPT' } });
	assert.deepEqual(calls, []);
	Object.assign(win, savedStatistics());
	listeners.load({ target: { tagName: 'SCRIPT' } });
	assert.deepEqual(calls, ['granted']);
});

test('the bridge applies the saved decision before inserting the async tracker', () => {
	const attrs = { 'data-hardal-src': 'https://example.org/tracker.js', 'data-tenant-id': '550e8400-e29b-41d4-a716-446655440000' };
	const tag = {
		getAttribute: key => attrs[key],
		setAttribute: (key, value) => { attrs[key] = value; },
		removeAttribute: key => { delete attrs[key]; }
	};
	const doc = { addEventListener() {}, querySelector: () => tag };
	const win = { wp_consent_type: 'optin', ...savedStatistics() };
	mount(win, doc, createScheduler());
	assert.equal(attrs['data-consent'], 'granted');
	assert.equal(attrs.src, 'https://example.org/tracker.js');
});

test('the implicit allow from an absent consent manager cannot grant identity', () => {
	const calls = [];
	const win = {
		wp_consent_type: false, wp_has_consent: () => true,
		hrd: { consent: value => calls.push(value) }
	};
	createBridge(win, createScheduler()).syncFromWp();
	assert.deepEqual(calls, []);
});

test('a failed grant is not usable for identity until the tracker accepts it', () => {
	const scheduler = createScheduler();
	const win = { wp_consent_type: 'optin', ...savedStatistics(), hrd: { consent() { throw Error('not ready'); } } };
	const bridge = mount(win, { addEventListener() {} }, scheduler);
	assert.equal(bridge.granted(), false);
	win.hrd.consent = () => {};
	scheduler.tick();
	assert.equal(bridge.granted(), false);
	win.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
	assert.equal(bridge.granted(), true);
});

test('an undefined WP type requires a valid fallback before statistics can grant', () => {
	const calls = [];
	const win = { ...savedStatistics(), hrd: { consent: value => calls.push(value) } };
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	assert.deepEqual(calls, []);
	win.wp_fallback_consent_type = 'optin';
	bridge.syncFromWp();
	win.wp_consent_type = false;
	bridge.syncFromWp();
	assert.deepEqual(calls, ['granted']);
	assert.equal(bridge.granted(), false);
});

test('withdrawal during download updates the activated script without reloading it', () => {
	const attrs = { 'data-hardal-src': '/tracker.js' };
	const writes = [];
	const tag = {
		getAttribute: key => attrs[key],
		removeAttribute: key => { delete attrs[key]; },
		setAttribute(key, value) { attrs[key] = value; writes.push(key); }
	};
	const doc = { addEventListener() {}, querySelector: () => attrs['data-hardal-src'] && tag };
	const bridge = mount({ wp_consent_type: 'optin', ...savedStatistics() }, doc, createScheduler());
	assert.equal(attrs['data-consent'], 'granted');
	bridge.onChange({ detail: { statistics: 'deny' } });
	assert.equal(attrs['data-consent'], 'denied');
	assert.equal(writes.filter(key => key === 'src').length, 1);
});

test('a tracker started with the saved choice gets no extra consent call', () => {
	const attrs = { 'data-hardal-src': '/tracker.js' };
	const tag = {
		getAttribute: key => attrs[key],
		setAttribute: (key, value) => { attrs[key] = value; },
		removeAttribute: key => { delete attrs[key]; }
	};
	const doc = { addEventListener() {}, querySelector: () => tag };
	const win = { wp_consent_type: 'optin', ...savedStatistics('deny') };
	const bridge = mount(win, doc, createScheduler());
	assert.equal(attrs['data-consent'], 'denied');
	const calls = [];
	win.hrd = { consent: value => calls.push(value), consentStatus: () => ({ data: { consent: attrs['data-consent'] } }) };
	bridge.flush();
	assert.deepEqual(calls, []);
});

test('focus and returning to a visible tab apply a withdrawal made elsewhere', () => {
	for (const event of ['focus', 'visibilitychange']) {
		const listeners = {};
		const calls = [];
		const listen = (name, fn) => { listeners[name] = fn; };
		const win = {
			addEventListener: listen, wp_consent_type: 'optin', ...savedStatistics(),
			hrd: { consent: value => calls.push(value) }
		};
		mount(win, { visibilityState: 'visible', addEventListener: listen }, createScheduler());
		Object.assign(win, savedStatistics('deny'));
		listeners[event]?.();
		assert.deepEqual(calls, ['granted', 'denied'], event);
	}
});

test('a native denial survives WP rereads and flushes until a new affirmative decision', () => {
	let status;
	const calls = [];
	const win = {
		wp_consent_type: 'optin', ...savedStatistics(),
		hrd: {
			consent(value) { status = value; calls.push(value); },
			consentStatus: () => ({ data: { consent: status } })
		}
	};
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	win.hrd.consent('denied');
	bridge.flush();
	bridge.syncFromWp();
	assert.equal(bridge.granted(), false);
	assert.deepEqual(calls, ['granted', 'denied']);
	bridge.onChange({ detail: { statistics: 'allow' } });
	assert.equal(bridge.granted(), true);
});

test('a native denial before the first saved WP grant survives initial synchronization', () => {
	for (const late of [true, false]) {
		const calls = [];
		let status = 'unknown';
		const tracker = {
			consent(value) { status = value; calls.push(value); },
			consentStatus: () => ({ data: { consent: status } })
		};
		const win = { wp_consent_type: 'optin', ...savedStatistics() };
		const bridge = createBridge(win, createScheduler());
		if (late) bridge.syncFromWp();
		win.hrd = tracker;
		tracker.consent('denied');
		bridge.syncFromWp();
		bridge.flush();
		assert.deepEqual(calls, ['denied']);
		assert.equal(bridge.granted(), false);
		bridge.onChange({ detail: { statistics: 'allow' } });
		assert.equal(bridge.granted(), true);
	}
});

test('a late grant response cannot undo a withdrawal even before the next event', async () => {
	let status;
	let finishGrant;
	const calls = [];
	const win = {
		wp_consent_type: 'optin', ...savedStatistics(),
		hrd: {
			consentStatus: () => ({ data: { consent: status } }),
			consent(value) {
				calls.push(value);
				status = value;
				if (value === 'granted') {
					return new Promise(resolve => { finishGrant = () => { status = value; resolve(); }; });
				}
				return Promise.resolve();
			}
		}
	};
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	Object.assign(win, savedStatistics('deny'));
	bridge.syncFromWp();
	await Promise.resolve();
	finishGrant();
	await Promise.resolve();
	assert.equal(status, 'denied');
	status = 'granted';
	bridge.flush();
	bridge.flush();
	assert.deepEqual(calls, ['granted', 'denied', 'denied', 'denied']);
});

test('a late WP grant without a change event cannot override a native denial', () => {
	for (const unavailable of [{}, { wp_has_consent: () => true, document: { get cookie() { throw Error('blocked'); } } }, { wp_consent_type: false, wp_has_consent: () => true }]) {
		let status = 'denied';
		const scheduler = createScheduler();
		const win = {
			wp_consent_type: 'optin', ...unavailable,
			hrd: {
				consentStatus: () => ({ data: { consent: status } }),
				consent(value) { status = value; }
			}
		};
		const bridge = mount(win, { addEventListener() {} }, { ...scheduler, maxApiAttempts: 1 });
		scheduler.tick();
		win.wp_consent_type = 'optin';
		Object.assign(win, savedStatistics());
		bridge.syncFromWp();
		bridge.flush();
		assert.equal(status, 'denied');
		assert.equal(bridge.granted(), false);
		bridge.onChange({ detail: { statistics: 'allow' } });
		assert.equal(status, 'granted');
	}
});

test('matching initial tracker consent needs no request that could race a native refusal', () => {
	for (const initial of ['granted', 'denied']) {
		let status = initial;
		const calls = [];
		const win = {
			wp_consent_type: 'optin', ...savedStatistics(initial === 'granted' ? 'allow' : 'deny'),
			hrd: {
				consentStatus: () => ({ data: { consent: status } }),
				consent(value) { status = value; calls.push(value); }
			}
		};
		const bridge = createBridge(win, createScheduler());
		bridge.syncFromWp();
		assert.equal(bridge.granted(), initial === 'granted');
		win.hrd.consent('denied');
		bridge.syncFromWp();
		assert.equal(bridge.granted(), false);
		assert.deepEqual(calls, ['denied']);
	}
});

test('a native refusal observed during a grant survives its late response', async () => {
	let status = 'unknown';
	let finish;
	const win = {
		wp_consent_type: 'optin', ...savedStatistics(),
		hrd: {
			consentStatus: () => ({ data: { consent: status } }),
			consent(value) {
				status = value;
				if (value === 'granted') {
					return new Promise(resolve => { finish = () => { status = value; resolve(); }; });
				}
			}
		}
	};
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	win.hrd.consent('denied');
	assert.equal(bridge.granted(), false);
	finish();
	await Promise.resolve();
	bridge.syncFromWp();
	assert.equal(status, 'denied');
	assert.equal(bridge.granted(), false);
});

test('unknown consent loads the tracker without data-consent or a fallback call', () => {
	for (const api of [undefined, () => null, () => undefined, () => { throw Error('blocked'); }]) {
		const scheduler = createScheduler();
		const attrs = { 'data-hardal-src': '/tracker.js' };
		const tag = {
			getAttribute: name => attrs[name],
			setAttribute(name, value) { attrs[name] = value; },
			removeAttribute(name) { delete attrs[name]; }
		};
		const calls = [];
		const win = { wp_consent_type: 'optin', wp_has_consent: api, hrd: { consent: v => calls.push(v) } };
		const bridge = mount(win, { addEventListener() {}, querySelector: () => tag }, { ...scheduler, maxApiAttempts: 1 });
		scheduler.tick();
		assert.equal(attrs.src, '/tracker.js');
		assert.equal(attrs['data-consent'], undefined);
		assert.deepEqual(calls, []);
		assert.equal(bridge.granted(), false);
	}
});

test('only generic false withdraws consent', () => {
	const calls = [];
	const win = { hrd: { consent: v => calls.push(v) } };
	const bridge = createBridge(win, createScheduler());
	for (const accepted of ['true', 'false', null, true]) bridge.onChange({ detail: { accepted } });
	assert.deepEqual(calls, []);
	bridge.onChange({ detail: { statistics: 'allow' } });
	bridge.onChange({ detail: { accepted: false } });
	bridge.onChange({ detail: { accepted: true } });
	assert.deepEqual(calls, ['granted', 'denied']);
});

test('a new decision can wait for the tracker after earlier polling ended', () => {
	const scheduler = createScheduler();
	const calls = [];
	const win = {};
	const bridge = createBridge(win, { ...scheduler, maxHrdAttempts: 1 });
	bridge.onChange({ detail: { statistics: 'allow' } });
	scheduler.tick();
	assert.equal(scheduler.size, 0);
	bridge.onChange({ detail: { statistics: 'deny' } });
	win.hrd = { consent: value => calls.push(value) };
	scheduler.tick();
	assert.deepEqual(calls, ['denied']);
});

test('Hardal consent works without a WP choice but cannot override withdrawal', () => {
	for (const withdrawal of [{ statistics: 'deny' }, { accepted: false }]) {
		let status = 'unknown';
		const win = {
			wp_consent_type: 'optin', wp_has_consent: () => false, document: { cookie: '' },
			hrd: {
				consent(value) { status = value; },
				consentStatus: () => ({ data: { consent: status } })
			}
		};
		const bridge = createBridge(win, createScheduler());
		assert.equal(bridge.granted(), false);
		win.hrd.consent('granted');
		assert.equal(bridge.granted(), true);
		win.hrd.consent('denied');
		assert.equal(bridge.granted(), false);
		bridge.onChange({ detail: withdrawal });
		status = 'granted';
		assert.equal(bridge.granted(), false);
	}
});

test('removing a saved WP choice cannot turn stale tracker status into a native grant', () => {
	for (const choice of ['allow', 'deny']) {
		const win = {
			...savedStatistics(choice), wp_consent_type: 'optin',
			hrd: { consent() {}, consentStatus: () => ({ data: { consent: 'granted' } }) }
		};
		const bridge = createBridge(win, createScheduler());
		assert.equal(bridge.granted(), choice === 'allow');
		win.document.cookie = '';
		assert.equal(bridge.granted(), false);
		bridge.onChange({ detail: { statistics: 'allow' } });
		assert.equal(bridge.granted(), true);
	}
});

test('a late native grant response cannot undo a newer native withdrawal', async () => {
	let status = 'unknown';
	let finishGrant;
	const win = {
		wp_has_consent: () => false, wp_consent_type: 'optin', document: { cookie: '' },
		hrd: {
			consentStatus: () => ({ data: { consent: status } }),
			consent(value) {
				status = value;
				if (value === 'granted') {
					return new Promise(resolve => { finishGrant = () => { status = value; resolve(); }; });
				}
			}
		}
	};
	const bridge = createBridge(win, createScheduler());
	bridge.syncFromWp();
	const pending = win.hrd.consent('granted');
	assert.equal(bridge.granted(), true);
	win.hrd.consent('denied');
	assert.equal(bridge.granted(), false);
	finishGrant();
	await pending;
	assert.equal(bridge.granted(), false);
	bridge.onChange({ detail: { statistics: 'allow' } });
	assert.equal(bridge.granted(), true);
});

test('a stale tracker grant cannot turn an initial WP cookie read into a regrant', () => {
	let status = 'unknown';
	const win = {
		wp_consent_type: 'optin',
		hrd: {
			consent(value) { status = value; },
			consentStatus: () => ({ data: { consent: status } })
		}
	};
	const bridge = createBridge(win, createScheduler());
	bridge.onChange({ detail: { accepted: false } });
	status = 'granted';
	Object.assign(win, savedStatistics());
	assert.equal(bridge.granted(), false);
	bridge.onChange({ detail: { statistics: 'allow' } });
	assert.equal(bridge.granted(), true);
});
