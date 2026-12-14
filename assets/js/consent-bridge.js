/**
 * Hardal Analytics consent bridge for the WP Consent API.
 *
 * Reads the statistics category in the browser and forwards it to
 * window.hrd.consent. Nothing in this file is rendered per visitor, so a
 * full-page cache can store one copy of the script for everyone.
 *
 * Without wp_has_consent, this file makes no hrd.consent() call. PHP only
 * enqueues it when the WP Consent API plugin is active.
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

	var DEFAULT_HRD_ATTEMPTS = 200;
	var DEFAULT_API_ATTEMPTS = 100;
	var DEFAULT_INTERVAL_MS = 50;

	/**
	 * Map a WP Consent API statistics value onto a Hardal consent signal.
	 *
	 * @param {string} value Category value from the consent API.
	 * @return {string|null} "granted", "denied", or null when unrecognized.
	 */
	function mapConsentValue(value) {
		if (value === 'allow') {
			return 'granted';
		}
		if (value === 'deny') {
			return 'denied';
		}
		return null;
	}

	/**
	 * @param {Window} win
	 * @param {Object=} options Optional timers for tests.
	 * @return {Object}
	 */
	function createBridge(win, options) {
		var settings = options || {};
		var setIntervalFn = settings.setInterval || function (fn, ms) {
			return win.setInterval(fn, ms);
		};
		var clearIntervalFn = settings.clearInterval || function (id) {
			win.clearInterval(id);
		};
		var maxHrdAttempts = settings.maxHrdAttempts || DEFAULT_HRD_ATTEMPTS;
		var intervalMs = settings.intervalMs || DEFAULT_INTERVAL_MS;
		var pending = null;
		var applied = null;
		var waiting = false;
		var attempts = 0;
		var timer = null;

		function hrdReady() {
			return !!(win.hrd && typeof win.hrd.consent === 'function');
		}

		function stopTimer() {
			if (timer !== null) {
				clearIntervalFn(timer);
				timer = null;
			}
			waiting = false;
		}

		function flush() {
			if (!hrdReady()) {
				return false;
			}
			if (pending === null || applied === pending) {
				return true;
			}
			try {
				win.hrd.consent(pending);
			} catch (err) {
				return false;
			}
			applied = pending;
			if (win.document && typeof win.CustomEvent === 'function' && typeof win.document.dispatchEvent === 'function') {
				win.document.dispatchEvent(new win.CustomEvent('hardal_analytics_consent', { detail: { consent: applied } }));
			}
			return true;
		}

		function startTimer() {
			if (waiting) {
				return;
			}
			waiting = true;
			attempts = 0;
			timer = setIntervalFn(function () {
				attempts += 1;
				if (flush() || attempts >= maxHrdAttempts) {
					stopTimer();
				}
			}, intervalMs);
		}

		function setConsent(state) {
			if (state !== 'granted' && state !== 'denied') {
				return;
			}
			pending = state;
			if (flush()) {
				stopTimer();
				return;
			}
			startTimer();
		}

		function syncFromWp() {
			if (typeof win.wp_has_consent !== 'function') {
				return false;
			}
			setConsent(win.wp_has_consent('statistics') ? 'granted' : 'denied');
			return true;
		}

		function onChange(event) {
			var detail = event && event.detail;
			if (!detail || typeof detail !== 'object') {
				return;
			}
			if (Object.prototype.hasOwnProperty.call(detail, 'statistics')) {
				var mapped = mapConsentValue(detail.statistics);
				if (mapped) {
					setConsent(mapped);
				}
			}
		}

		return {
			setConsent: setConsent,
			syncFromWp: syncFromWp,
			onChange: onChange,
			flush: flush
		};
	}

	function isTrackerScript(node) {
		if (!node || typeof node.getAttribute !== 'function') {
			return false;
		}
		var src = node.getAttribute('src') || '';
		return src.indexOf('/tracker.js') !== -1;
	}

	/**
	 * Listen for consent and for the async tracker, then forward the signal.
	 *
	 * @param {Window} win
	 * @param {Document} doc
	 * @param {Object=} options
	 * @return {Object}
	 */
	function mount(win, doc, options) {
		var settings = options || {};
		var bridge = createBridge(win, settings);
		var setIntervalFn = settings.setInterval || function (fn, ms) {
			return win.setInterval(fn, ms);
		};
		var clearIntervalFn = settings.clearInterval || function (id) {
			win.clearInterval(id);
		};

		if (doc && typeof doc.addEventListener === 'function') {
			doc.addEventListener('wp_listen_for_consent_change', function (event) {
				bridge.onChange(event);
			});
			doc.addEventListener('load', function (event) {
				if (isTrackerScript(event && event.target)) {
					bridge.flush();
				}
			}, true);
		}

		if (!bridge.syncFromWp()) {
			var attempts = 0;
			var maxAttempts = settings.maxApiAttempts || DEFAULT_API_ATTEMPTS;
			var poll = setIntervalFn(function () {
				attempts += 1;
				if (bridge.syncFromWp() || attempts >= maxAttempts) {
					clearIntervalFn(poll);
				}
			}, settings.intervalMs || DEFAULT_INTERVAL_MS);
		}

		return bridge;
	}

	return {
		createBridge: createBridge,
		mount: mount,
		mapConsentValue: mapConsentValue
	};
});
