'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const bridge = fs.readFileSync(path.join(__dirname, '../../assets/js/analytics.js'), 'utf8');

function boot(options = {}) {
	const listeners = new Map();
	const scripts = [];
	const hits = [];
	const timers = new Map();
	const window = {
		location: new URL(options.url || 'https://store.example.com/product/tire/?utm_source=summer&token=private#sensitive'),
		screen: { width: 1280, height: 720 },
		localStorage: { getItem: () => options.optOut ? '1' : null },
		motoredAnalyticsConfig: {
			route: { path: '/product/tire/', verified: true },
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
		window, document, scripts, hits, ready,
		emit: (detail) => listeners.get('motored-analytics')?.({ detail }),
		expire: () => [...timers.values()].forEach((fn) => fn()),
	};
}

test('sends one scrubbed pageview and one valid event emitted before Umami loads', () => {
	const run = boot();
	run.emit({ name: 'view_item', data: { product_id: 23, sku: 'R17', email: 'person@example.com', revenue: 100 } });
	run.emit({ name: 'purchase', data: { revenue: 100 } });
	run.ready();
	assert.equal(run.hits.length, 2);
	assert.equal(run.hits[0].url, '/other');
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
