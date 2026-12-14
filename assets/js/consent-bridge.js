/**
 * Hardal Analytics consent bridge for the WP Consent API.
 *
 * Reads the statistics category in the browser and forwards it to
 * window.hrd.consent. Nothing in this file is rendered per visitor, so a
 * full-page cache can store one copy of the script for everyone.
 *
 * If the WP Consent API fails to load, default to anonymous tracking.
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
		var applied;
		var explicitGrant;
		var lastStatistics = null;
		var waiting = false;
		var tag;

		// The cached tag has no src. Set the choice before the first page view.
		function activate() {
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

		function readStatus() {
			var current = win.hrd.consentStatus && win.hrd.consentStatus().data.consent;
			// Remember a native withdrawal even if an earlier grant response arrives later.
			if (current === 'denied' && applied === 'granted') {
				choice = applied = 'denied';
			}
			return current;
		}

		function flush() {
			// Virgo maps every argument other than "granted" to denial.
			if (!choice) {
				return true;
			}
			if (!win.hrd || typeof win.hrd.consent !== 'function') {
				return false;
			}
			try {
				var current = readStatus();
				var repeat = applied === choice;
				if (repeat && (choice !== 'denied' || current !== 'granted')) {
					return true;
				}
				// A saved WP choice cannot undo a native banner's refusal.
				if (choice === 'granted' && !explicitGrant && current === 'denied') {
					choice = applied = 'denied';
					return true;
				}
				// Virgo also updates consentStatus when a response arrives.
				var result;
				if (current !== choice) {
					result = win.hrd.consent(choice);
				}
				applied = choice;
				if (!repeat && result && result.then) {
					result.then(flush, flush);
				}
			} catch (err) {
				return false;
			}
			if (win.document && win.CustomEvent) {
				win.document.dispatchEvent(new win.CustomEvent('hardal_analytics_consent', { detail: { consent: applied } }));
			}
			return true;
		}

		function decide(next, explicit) {
			explicitGrant = explicit && next === 'granted';
			choice = next;
			applied = null;
			activate();
			if (!flush() && !waiting) {
				waiting = true;
				poll(timers, flush, settings.maxHrdAttempts || 200, function () { waiting = false; });
			}
		}

		function syncFromWp() {
			if (typeof win.wp_has_consent !== 'function' || (win.waitfor_consent_hook && typeof win.wp_consent_type === 'undefined')) {
				return false;
			}
			try {
				var statistics = savedStatistics(win, win.document || settings.document);
				if (statistics === 'granted' && !hasConsentType(win)) {
					statistics = null;
				}
				var previous = lastStatistics;
				lastStatistics = statistics;
				if (statistics !== previous) {
					decide(statistics, previous === 'denied');
				}
				return true;
			} catch (err) {
				// Cookie reads can fail. Do not manufacture a refusal.
				lastStatistics = null;
				decide(null);
				return false;
			}
		}

		function onChange(event) {
			var detail = event.detail || {};
			var generic = detail.statistics === undefined && typeof detail.accepted === 'boolean';
			var next = mapConsentValue(generic ? detail.accepted : detail.statistics);
			if (next) {
				decide(next, true);
			}
		}

		function granted() {
			try {
				syncFromWp();
				return applied === 'granted' && readStatus() === 'granted';
			} catch (err) {
				return false;
			}
		}

		return { granted: granted, syncFromWp: syncFromWp, onChange: onChange, flush: flush, activate: activate };
	}

	function mount(win, doc, options) {
		if (win.hardalAnalyticsConsent) {
			return win.hardalAnalyticsConsent;
		}
		var settings = options || {};
		var timers = settings.setInterval ? settings : win;
		settings.document = doc;
		var bridge = createBridge(win, settings);
		win.hardalAnalyticsConsent = bridge;
		var resolved;

		function sync() {
			resolved = bridge.syncFromWp();
			return resolved;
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
		doc.addEventListener('load', function (event) {
			var node = event.target;
			if (!resolved && node && node.tagName === 'SCRIPT') {
				sync();
			}
			if (node && node.getAttribute && (node.getAttribute('src') || '').indexOf('/tracker.js') !== -1) {
				bridge.flush();
			}
		}, true);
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
