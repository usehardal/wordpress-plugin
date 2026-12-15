/**
 * Hardal Analytics consent bridge for the WP Consent API.
 *
 * Reads the statistics category in the browser and forwards it to
 * window.hrd.consent. Nothing in this file is rendered per visitor, so a
 * full-page cache can store one copy of the script for everyone.
 *
 * Without WP Consent API, only the site's Hardal decisions apply.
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

	function mapConsentValue(value) {
		if (value === 'allow' || value === true) {
			return 'granted';
		}
		return value === 'deny' || value === false ? 'denied' : null;
	}

	function hasConsentType(win) {
		var type = typeof win.wp_consent_type === 'undefined' ? win.wp_fallback_consent_type : win.wp_consent_type;
		return type === 'optin' || type === 'optout';
	}

	// wp_has_consent includes opt-in and opt-out defaults even before a choice.
	function savedStatistics(win, doc) {
		var prefix = win.consent_api && win.consent_api.cookie_prefix || 'wp_consent';
		var name = prefix + '_statistics=';
		var cookies = (doc && doc.cookie || '').split(';');
		for (var i = 0; i < cookies.length; i++) {
			var cookie = cookies[i].trim();
			if (cookie.indexOf(name) === 0) {
				return mapConsentValue(cookie.slice(name.length));
			}
		}
		return null;
	}

	// WP and the async tracker can load in either order.
	function poll(timers, ready, limit, done) {
		var timer = timers.setInterval(function () {
			if (ready() || --limit <= 0) {
				timers.clearInterval(timer);
				if (done) {
					done();
				}
			}
		}, 50);
	}

	function createBridge(win, options) {
		var settings = options || {};
		var timers = settings.setInterval ? settings : win;
		var choice = null;
		var pending = false;
		var source;
		var lastCookie = null;
		var eventDenied = false;
		var nativeConsent;
		var observer;
		var waiting = false;
		var tag;

		// The cached tag has no src. Set the choice before the first page view.
		function activate() {
			if (settings.nativeOnly) {
				return;
			}
			var doc = settings.document;
			tag = tag || (doc && doc.querySelector && doc.querySelector('script[data-hardal-src]'));
			if (!tag) {
				return;
			}
			if (choice) {
				tag.setAttribute('data-consent', choice);
			} else {
				tag.removeAttribute('data-consent');
			}
			var src = tag.getAttribute('data-hardal-src');
			if (src) {
				tag.removeAttribute('data-hardal-src');
				tag.setAttribute('src', src);
			}
		}

		function status() {
			var tracker = win.hrd;
			try {
				return tracker && tracker.consentStatus && tracker.consentStatus().data.consent;
			} catch (err) {
				return null;
			}
		}

		// Only decisions change permission. Virgo can also update status from
		// an older response, so a granted status alone cannot undo a refusal.
		function remember(next, origin) {
			choice = next;
			source = origin;
			pending = false;
			activate();
		}

		function watch(result, sent) {
			if (result && typeof result.then === 'function') {
				var reconcile = function () {
					if (sent !== choice) {
						syncFromWp();
						flush(sent === 'denied');
					}
				};
				result.then(reconcile, reconcile);
			}
			return result;
		}

		// Read only. A banner may update the cookie and call Hardal together.
		function readCookie() {
			if (settings.nativeOnly) {
				return null;
			}
			var value = savedStatistics(win, win.document || settings.document);
			return value === 'granted' && !hasConsentType(win) ? null : value;
		}

		// A positive cookie transition is a new statistics decision. A missing
		// cookie cannot cancel a denial reported separately by the banner.
		function snapshotCookie() {
			try {
				var saved = readCookie();
				if (lastCookie === 'denied' && saved === 'granted') {
					eventDenied = false;
				}
				lastCookie = saved;
			} catch (err) {
				// Keep the last known WP decision.
			}
		}

		// A grant and withdrawal can both happen between two status checks.
		function observeTracker() {
			var tracker = win.hrd;
			if (!tracker || typeof tracker.consent !== 'function' || tracker.consent === observer) {
				return;
			}
			// Only accept pre-existing native consent on first attachment.
			if (settings.nativeOnly && !nativeConsent && status() === 'granted') {
				remember('granted', 'native');
			}
			var original = tracker.consent;
			nativeConsent = original;
			observer = function (value) {
				var next = value === 'granted' ? 'granted' : 'denied';
				snapshotCookie();
				if (next === 'granted' && (eventDenied || lastCookie === 'denied')) {
					decide('denied');
					return Promise.resolve({
						success: false,
						error: { code: 'CONSENT_REQUIRED', message: 'Statistics consent denied' },
						timestamp: new Date().toISOString(),
						path: (tracker.consentStatus && tracker.consentStatus().path) || '/collect/'
					});
				}
				if (next === 'denied') {
					remember(next, 'native');
				}
				var result = original.apply(this, arguments);
				if (next === 'granted') {
					remember(next, 'native');
				}
				return watch(result, next);
			};
			try {
				tracker.consent = observer;
			} catch (err) {
				// Read-only trackers still support status checks and WP decisions.
				observer = original;
			}
		}

		function flush(staleDenial) {
			observeTracker();
			if (!choice) {
				return true;
			}
			if (!win.hrd || typeof win.hrd.consent !== 'function') {
				return false;
			}
			try {
				var current = status();
				if (choice === 'granted' && current === 'denied' && staleDenial !== true && (!pending || source === 'saved')) {
					// Also covers a banner holding an earlier reference to consent.
					remember('denied', 'native');
				}
				if (!pending && (!current || current === choice || current === 'unknown')) {
					return true;
				}
				if (current !== choice) {
					watch(nativeConsent.call(win.hrd, choice), choice);
				}
				pending = false;
			} catch (err) {
				return false;
			}
			if (win.document && win.CustomEvent) {
				win.document.dispatchEvent(new win.CustomEvent('hardal_analytics_consent', { detail: { consent: choice } }));
			}
			return true;
		}

		function decide(next, origin) {
			// A matching WP grant does not replace an independent Hardal grant.
			if (next === 'granted' && choice === 'granted' && source === 'native') {
				if (origin === 'saved') {
					return;
				}
				origin = 'native';
			}
			remember(next, origin);
			pending = true;
			if (!flush() && !waiting) {
				waiting = true;
				poll(timers, flush, settings.maxHrdAttempts || 200, function () { waiting = false; });
			}
		}

		// Losing cookie access invalidates only a grant based on that cookie.
		function forgetCookieGrant() {
			if (source === 'saved' || source === 'changed') {
				lastCookie = null;
				remember(null);
			}
		}

		function syncFromWp() {
			observeTracker();
			if (settings.nativeOnly) {
				return false;
			}
			var ready = typeof win.wp_has_consent === 'function' &&
				!(win.waitfor_consent_hook && typeof win.wp_consent_type === 'undefined');
			try {
				var saved = readCookie();
				if (!ready && saved !== 'denied') {
					return false;
				}
				var previous = lastCookie;
				if (saved === previous) {
					return ready;
				}
				lastCookie = saved;
				if (saved === 'denied') {
					decide('denied');
				} else if (!saved) {
					forgetCookieGrant();
				} else if (previous === 'denied' || (!eventDenied && choice !== 'denied')) {
					eventDenied = false;
					decide('granted', previous === 'denied' ? 'changed' : 'saved');
				} else {
					remember('denied', 'native');
				}
				return ready;
			} catch (err) {
				forgetCookieGrant();
				return false;
			}
		}

		function onChange(event) {
			var detail = event.detail || {};
			var statistics = mapConsentValue(detail.statistics);
			if (!statistics && detail.accepted !== false) {
				return;
			}
			snapshotCookie();
			if (statistics) {
				eventDenied = statistics === 'denied';
			}
			var next = statistics || 'denied';
			var backed = next === 'granted' && lastCookie === 'granted';
			decide(lastCookie === 'denied' ? 'denied' : next, backed ? 'changed' : undefined);
		}

		function granted() {
			try {
				if (!syncFromWp() && !settings.nativeOnly) {
					return false;
				}
				var current = status();
				if (current === 'denied' && choice !== 'denied' && !pending) {
					remember('denied', 'native');
				}
				return !pending && choice === 'granted' && current === 'granted';
			} catch (err) {
				return false;
			}
		}

		observeTracker();
		return { granted: granted, syncFromWp: syncFromWp, onChange: onChange, flush: flush, activate: activate };
	}

	function mount(win, doc, options) {
		if (win.hardalAnalyticsConsent) {
			return win.hardalAnalyticsConsent;
		}
		var settings = options || {};
		var timers = settings.setInterval ? settings : win;
		settings.document = doc;
		settings.nativeOnly = doc.currentScript && doc.currentScript.getAttribute('data-hardal-consent') === 'native';
		var bridge = createBridge(win, settings);
		win.hardalAnalyticsConsent = bridge;
		var resolved;

		function sync() {
			resolved = bridge.syncFromWp();
			return resolved;
		}

		doc.addEventListener('load', function (event) {
			var node = event.target;
			if (!settings.nativeOnly && !resolved && node && node.tagName === 'SCRIPT') {
				sync();
			}
			if (node && node.getAttribute && (node.getAttribute('src') || '').indexOf('/tracker.js') !== -1) {
				bridge.flush();
			}
		}, true);
		if (settings.nativeOnly) {
			return bridge;
		}
		doc.addEventListener('wp_listen_for_consent_change', bridge.onChange);
		doc.addEventListener('wp_consent_type_defined', sync);
		doc.addEventListener('visibilitychange', function () {
			if (doc.visibilityState === 'visible') {
				sync();
			}
		});
		doc.addEventListener('DOMContentLoaded', function () {
			sync();
			bridge.activate();
		});
		if (win.addEventListener) {
			win.addEventListener('focus', sync);
			win.addEventListener('pageshow', sync);
		}
		sync();
		bridge.activate();
		if (!resolved) {
			poll(timers, sync, settings.maxApiAttempts || 100);
		}
		return bridge;
	}

	return { createBridge: createBridge, mount: mount, mapConsentValue: mapConsentValue };
});
