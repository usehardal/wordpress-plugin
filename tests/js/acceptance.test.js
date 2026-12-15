'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { mount } = require('../../assets/js/woocommerce-events.js');
const { button, storefront, settle } = require('./storefront.js');

for (const ready of ['DOMContentLoaded', 'load']) test('late jQuery binds each success once on ' + ready, () => {
	const { win, doc, emit, tracked } = storefront();
	doc.currentScript = button({ 'data-hardal-commerce': 'off' });
	delete win.jQuery;
	const handlers = {};
	const loads = [];
	win.addEventListener = (name, fn) => { if (name === 'load') loads.push(fn); };
	mount(win, doc);
	if (ready === 'load') emit('DOMContentLoaded');
	win.jQuery = Object.assign(() => ({ on(name, fn) { (handlers[name] ||= []).push(fn); } }), { fn: {} });
	emit(ready, { target: button({ src: '/jquery.js' }) });
	assert.equal(handlers.wpformsAjaxSubmitSuccess.length, 1);
	assert.equal(handlers.gform_confirmation_loaded.length, 1);
	emit('load', { target: button({ src: '/forms.js' }) });
	loads.forEach(fn => fn());
	const target = { id: 'wpforms-form-7' };
	emit('submit', { target });
	emit('wpformsAjaxSubmitError', { target });
	assert.deepEqual(tracked, []);
	for (const fn of handlers.wpformsAjaxSubmitSuccess) fn({ target }, { data: { entry_id: 9 } });
	for (const fn of handlers.gform_confirmation_loaded) fn({}, 8);
	emit('wpformsAjaxSubmitSuccess', { target });
	for (const fn of handlers.wpformsAjaxSubmitSuccess) fn({ target, originalEvent: {} });
	emit('wpcf7mailsent', { detail: {} });
	emit('hardal_analytics_lead', { detail: { lead_source: 'Quote' } });
	assert.deepEqual(tracked.map(([name, p]) => name === 'generate_lead' && p.lead_source),
		['WPForms', 'Gravity Forms', 'WPForms', 'Contact Form 7', 'Quote']);
	assert.equal(tracked[0][1].lead_id, '9');
});

for (const block of [false, true]) {
	test('payment title and ID dedupe on ' + (block ? 'Blocks' : 'classic'), async () => {
		const { win, doc, emit, tracked } = storefront();
		doc.body.className = 'woocommerce-checkout';
		const input = { name: block ? 'radio-control-wc-payment-method-options' : 'payment_method',
			value: 'cod', type: 'radio', checked: true, labels: [{ textContent: ' Cash on delivery ' }] };
		if (block) input.labels = [{
			textContent: 'Cash on delivery Extra instructions',
			querySelector: selector => selector.includes('radio-control__label') && { textContent: 'Cash on delivery' }
		}];
		doc.querySelectorAll = () => [input];
		const listeners = [];
		let method = '';
		if (block) win.wp = { data: { select: key => key === 'wc/store/payment' && { getActivePaymentMethod: () => method },
			subscribe: fn => listeners.push(fn) } };
		mount(win, doc);
		await settle();
		method = 'cod';
		listeners.forEach(fn => fn());
		emit('change', { target: input });
		input.labels[0].textContent = 'Changed title';
		emit('submit', { target: { className: 'checkout' } });
		assert.deepEqual(tracked.filter(([name]) => name === 'add_payment_info').map(([, p]) => p.payment_type), ['Cash on delivery']);
	});
}

const banner = { ...button({ 'data-hardal-promotion-id': 'summer' }), tagName: 'A', href: '/shop/' };

for (const consent of ['granted', 'unknown', 'denied']) {
	for (const delayed of [false, true]) {
		test('promotion flushes once after track, consent=' + consent + ', delayed=' + delayed, () => {
			const { win, doc, emit, tracked } = storefront();
			win.location = new URL('https://example.com/');
			win.hrd.consentStatus = () => ({ data: { consent } });
			win.dispatchEvent = event => tracked.push(event.type);
			const track = win.hrd.track;
			if (delayed) delete win.hrd.track;
			mount(win, doc);
			emit('click', { target: { parentNode: banner } });
			const expected = [['select_promotion', { promotion_id: 'summer' }], 'pagehide'];
			assert.deepEqual(tracked, delayed ? [] : expected);
			win.hrd.track = track;
			win.hardalAnalyticsWoo.queue.flush();
			win.hardalAnalyticsWoo.queue.flush();
			assert.deepEqual(tracked, expected);
		});
	}
}

test('only same-tab page changes request a promotion flush', () => {
	const { win, doc, emit, tracked } = storefront();
	win.location = new URL('https://example.com/');
	const events = [];
	win.dispatchEvent = event => events.push(event.type);
	mount(win, doc);
	const clicks = [
		{ defaultPrevented: true }, { ctrlKey: true }, { altKey: true }, { shiftKey: true },
		{ metaKey: true }, { button: 1 }, { target: { ...banner, target: '_blank' } },
		{ target: { ...banner, hasAttribute: key => key === 'download' } },
		...['#details', '/', 'mailto:shop@example.com', ''].map(href => ({ target: { ...banner, href } })),
		{ target: button({ 'data-hardal-promotion-id': 'sale' }) }
	];
	for (const click of clicks) emit('click', { target: banner, ...click });
	const query = doc.querySelector;
	doc.querySelector = selector => selector === 'base[target]' ? { target: '_blank' } : query(selector);
	emit('click', { target: banner });
	doc.querySelector = query;
	assert.deepEqual(events, []);
	emit('click', { target: { ...banner, href: 'https://other.example/' } });
	emit('click', { target: { ...banner, href: '?sale' } });
	assert.deepEqual(events, ['pagehide', 'pagehide']);
	assert.equal(tracked.length, clicks.length + 3);
});
