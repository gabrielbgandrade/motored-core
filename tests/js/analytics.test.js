'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const bridge = fs.readFileSync(path.join(__dirname, '../../assets/js/analytics.js'), 'utf8');

function boot(options = {}) {
	const listeners = new Map();
	const winListeners = new Map();
	const scripts = [];
	const hits = [];
	const timers = new Map();
	const sessionStore = new Map(Object.entries(options.session || {}));
	const window = {
		location: new URL(options.url || 'https://store.example.com/product/tire/?utm_source=summer&token=private#sensitive'),
		screen: { width: 1280, height: 720 },
		localStorage: { getItem: () => options.optOut ? '1' : null },
		sessionStorage: {
			getItem: (k) => sessionStore.has(k) ? sessionStore.get(k) : null,
			setItem: (k, v) => sessionStore.set(k, String(v)),
			removeItem: (k) => sessionStore.delete(k),
		},
		addEventListener: (name, callback) => winListeners.set(name, callback),
		motoredAnalyticsConfig: {
			route: { path: '/product/tire/', verified: true },
			page: { type: 'product', product: 23 },
			preview: ['ux_builder', 'preview'],
			cookie: 'motored_analytics_privacy',
			id: 'motored-analytics-umami-js',
			dnt: true,
			gpc: true,
			utm: true,
			pageviews: true,
			performance: false,
			domains: ['store.example.com'],
			target: { website: '94db1cb1-74f4-4a40-ad6c-962362670409', base: 'https://stats.example.com', script: 'https://stats.example.com/script.js' },
			schemas: { view_item: { required: { product_id: 'int' }, optional: { sku: 'string' } } },
		},
		motoredAnalyticsEvents: options.events,
	};
	window.top = window;
	const document = {
		referrer: 'https://source.example.com/private/path?email=user@example.com',
		cookie: options.cookie || '',
		addEventListener: (name, callback) => listeners.set(name, callback),
		querySelector: () => options.externalTracker ? {} : null,
		head: { appendChild: (script) => scripts.push(script) },
		createElement: () => {
			const handlers = new Map();
			return {
				attributes: {},
				addEventListener: (name, handler) => handlers.set(name, handler),
				setAttribute(name, value) { this.attributes[name] = value; },
				fire(name) { handlers.get(name)?.(); },
				remove() { this.removed = true; },
			};
		},
	};
	if (options.config) Object.assign(window.motoredAnalyticsConfig, options.config);

	const sandbox = {
		window, document, URL, URLSearchParams, TextEncoder, AbortController,
		navigator: { language: 'es-AR', ...options.navigator },
		fetch: () => assert.fail('The bridge must not make a per-pageview eligibility request'),
		setTimeout: (fn) => {
			const id = Symbol();
			timers.set(id, fn);
			return id;
		},
		clearTimeout: (id) => timers.delete(id),
	};
	vm.runInNewContext(bridge, sandbox);

	function ready({ beforeSend = true } = {}) {
		assert.equal(scripts.length, 1);
		const key = scripts[0].attributes['data-before-send'];
		window.umami = {
			async track(payload) {
				if (typeof payload === 'function') payload = payload({
					referrer: document.referrer, screen: '1280x720', language: 'es-AR',
				});
				const sanitized = beforeSend ? window[key]('event', payload) : payload;
				if (sanitized) hits.push(JSON.parse(JSON.stringify(sanitized)));
			},
		};
		scripts[0].fire('load');
	}

	return {
		window, document, scripts, hits, ready, sessionStore,
		emit: (detail) => listeners.get('motored-analytics')?.({ detail }),
		click: (target) => listeners.get('click')?.({ target }),
		change: (target) => listeners.get('change')?.({ target }),
		pagehide: () => winListeners.get('pagehide')?.(),
		expire: () => [...timers.values()].forEach((fn) => fn()),
	};
}

test('sends one scrubbed pageview and one valid event emitted before Umami loads', () => {
	const run = boot();
	run.emit({ name: 'view_item', data: { product_id: 23, sku: 'R17', email: 'person@example.com', revenue: 100 } });
	run.emit({ name: 'purchase', data: { revenue: 100 } });
	run.ready();
	assert.equal(run.hits.length, 2);
	assert.equal(run.hits[0].url, '/product/tire/?utm_source=summer');
	assert.ok(!run.hits[0].url.includes('token'));
	assert.ok(!run.hits[0].url.includes('sensitive'));
	assert.equal(run.hits[0].referrer, 'https://source.example.com');
	assert.equal(run.hits[0].title, '');
	assert.equal(run.hits[0].name, undefined);
	assert.deepEqual(run.hits[1].data, { product_id: 23, sku: 'R17' });
});

test('retains only eligible campaign labels; does not send sensitive paths or fragments', () => {
	const run = boot({
		url: 'https://store.example.com/product/tire/?utm_source=summer&utm_campaign=Buyer12345678&utm_term=some%40example.com&junk=secret#fragment',
	});
	run.ready();
	assert.equal(run.hits[0].url, '/product/tire/?utm_source=summer');

	const checkout = boot({
		url: 'https://store.example.com/checkout/order-received/3649/?key=wc_order_secret',
		config: { route: { path: '/checkout', verified: false } },
	});
	checkout.ready();
	assert.equal(checkout.hits[0].url, '/checkout');
});

test('allows non-monetary browser purchase on /checkout/order-received and rejects missing transaction_ref', () => {
	const run = boot({
		url: 'https://store.example.com/checkout/order-received/3649/?key=wc_order_secret',
		config: {
			route: { path: '/checkout/order-received', verified: false },
			schemas: {
				purchase: {
					required: { transaction_ref: 'string' },
					optional: {
						attribution: 'string',
						currency: 'string',
						items_count: 'int',
						total_quantity: 'int',
						payment_method: 'string',
						shipping_method: 'string',
					},
				},
			},
		},
		events: [
			{
				name: 'purchase',
				data: {
					transaction_ref: '0123456789abcdef0123456789abcdef',
					currency: 'ARS',
					items_count: 1,
					total_quantity: 2,
					payment_method: 'woo-mercado-pago-basic',
					shipping_method: 'flat_rate',
					revenue: 250000,
					order_value: 250000,
					shipping_value: 5000,
					discount_value: 0,
					tax_value: 0,
					email: 'buyer@example.com',
				},
			},
			{ name: 'purchase', data: { currency: 'ARS', revenue: 250000 } },
		],
	});
	run.ready();
	assert.equal(run.hits.length, 2);
	assert.equal(run.hits[0].url, '/checkout/order-received');
	assert.equal(run.hits[1].name, 'purchase');
	assert.equal(run.hits[1].url, '/checkout/order-received');
	assert.deepEqual(run.hits[1].data, {
		transaction_ref: '0123456789abcdef0123456789abcdef',
		currency: 'ARS',
		items_count: 1,
		total_quantity: 2,
		payment_method: 'woo-mercado-pago-basic',
		shipping_method: 'flat_rate',
	});
});

test('privacy, preview and duplicate tracker checks stop before the external script loads', () => {
	for (const options of [
		{ optOut: true },
		{ navigator: { globalPrivacyControl: true } },
		{ navigator: { doNotTrack: '1' } },
		{ navigator: { webdriver: true } },
		{ cookie: 'motored_analytics_privacy=off' },
		{ url: 'https://store.example.com/?ux_builder=1' },
		{ url: 'https://other.example.com/product/tire/' },
		{ externalTracker: true },
	]) {
		assert.equal(boot(options).scripts.length, 0, JSON.stringify(options));
	}
});

test('bounds early events, abandons a blocked tracker, and follows the pageview toggle', () => {
	const waiting = boot({ config: { pageviews: false } });
	for (let id = 1; id <= 50; id++) waiting.emit({ name: 'view_item', data: { product_id: id } });
	waiting.ready();
	assert.equal(waiting.hits.length, 32);
	assert.ok(waiting.hits.every((hit) => hit.name === 'view_item'));

	const blocked = boot();
	blocked.emit({ name: 'view_item', data: { product_id: 23 } });
	blocked.expire();
	assert.equal(blocked.scripts[0].removed, true);
	assert.deepEqual(blocked.hits, []);
});

test('fails closed when the collector script does not support beforeSend', () => {
	const run = boot();
	run.emit({ name: 'view_item', data: { product_id: 23 } });
	run.ready({ beforeSend: false });
	assert.deepEqual(run.hits, []);
});

test('hands off queued events across fast navigation via sessionStorage with short TTL', () => {
	const first = boot({ config: { pageviews: false } });
	first.emit({ name: 'view_item', data: { product_id: 77, sku: 'MOTO17' } });
	first.pagehide();
	const raw = first.sessionStore.get('motored_analytics_handoff');
	assert.ok(raw);

	const second = boot({ config: { pageviews: false }, session: { motored_analytics_handoff: raw } });
	assert.equal(second.sessionStore.has('motored_analytics_handoff'), false);
	second.ready();
	assert.equal(second.hits.length, 1);
	assert.deepEqual(second.hits[0].data, { product_id: 77, sku: 'MOTO17' });

	const expired = JSON.stringify([{ name: 'view_item', data: { product_id: 99 }, ts: Date.now() - 30000 }]);
	const third = boot({ config: { pageviews: false }, session: { motored_analytics_handoff: expired } });
	third.ready();
	assert.deepEqual(third.hits, []);
});

test('delegates WhatsApp, phone, product card and variation events cleanly', () => {
	const run = boot({
		config: {
			pageviews: false,
			page: { type: 'product', product: 23 },
			schemas: {
				whatsapp_click: { required: {}, optional: { page_type: 'string', source: 'string', product_id: 'int' } },
				phone_click: { required: {}, optional: { page_type: 'string', source: 'string', product_id: 'int' } },
				select_item: { required: { product_id: 'int' }, optional: {} },
				compatibility_product_select: { required: { product_id: 'int' }, optional: {} },
				select_variation: { required: { product_id: 'int', variation_id: 'int' }, optional: { in_stock: 'bool' } },
			},
		},
	});
	const makeLink = (href, attrs = {}, cls = [], match = {}) => ({
		href,
		getAttribute: (k) => (k === 'href' ? href : attrs[k] ?? null),
		hasAttribute: (k) => Object.prototype.hasOwnProperty.call(attrs, k),
		classList: { contains: (c) => cls.includes(c) },
		closest: (sel) => {
			if (sel === 'a[href]') return linkRef;
			for (const [key, val] of Object.entries(match)) {
				if (sel.includes(key)) return val;
			}
			return null;
		},
	});
	let linkRef;
	linkRef = makeLink('https://wa.me/5491112345678?text=hola', {}, [], { '.motored-wa': {} });
	run.click(linkRef);
	linkRef = makeLink('tel:+5491112345678', {}, [], { 'header': {} });
	run.click(linkRef);
	linkRef = makeLink(
		'https://store.example.com/product/pirelli/',
		{ 'data-motored-analytics-product': '55', 'data-motored-analytics-compat': '1' }
	);
	run.click(linkRef);

	const form = {
		getAttribute: (k) => (k === 'data-product_id' ? '23' : JSON.stringify([{ variation_id: 230, is_in_stock: true }])),
	};
	const varInput = {
		name: 'variation_id',
		value: '230',
		closest: (sel) => (sel === 'form.variations_form' ? form : null),
	};
	run.change(varInput);
	run.change(varInput); // Deduplicated.

	run.ready();
	assert.deepEqual(
		run.hits.map((h) => [h.name, h.data]),
		[
			['whatsapp_click', { page_type: 'product', source: 'floating', product_id: 23 }],
			['phone_click', { page_type: 'product', source: 'header', product_id: 23 }],
			['select_item', { product_id: 55 }],
			['compatibility_product_select', { product_id: 55 }],
			['select_variation', { product_id: 23, variation_id: 230, in_stock: true }],
		]
	);
});
