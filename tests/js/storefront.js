'use strict';

const assert = require('node:assert/strict');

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

function storefront(session = {}) {
	const listeners = {};
	const jquery = {};
	const requests = [];
	const nonces = [];
	const tracked = [];
	const doc = {
		currentScript: {
			getAttribute(name) {
				if (name !== 'data-hardal-page') return '';
				const events = [...(session.events || [])];
				const payload = doc.checkout || { items: [{ item_id: '42' }], currency: 'USD', value: 15 };
				if (doc.body.className === 'woocommerce-checkout') events.push({ event: 'begin_checkout', payload });
				if (doc.body.className === 'woocommerce-cart') events.push({ event: 'view_cart', payload });
				const products = {};
				for (const id of doc.ids || [1, 2, 9, 12, 42, 55, 56]) {
					products[id] = { currency: 'USD', items: [{ item_id: String(id) }] };
				}
				return JSON.stringify({ nonce: 'fresh', identify: session.identify, events, products, order: session.order, pending_order: session.pending_order });
			}
		},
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

const settle = () => new Promise(resolve => setImmediate(resolve));

module.exports = { createScheduler, button, storefront, settle };
