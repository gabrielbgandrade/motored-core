const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');
const assert = require('node:assert/strict');

const source = readFileSync(join(__dirname, '../../assets/js/analytics.js'), 'utf8');
const defaults = {
	title: 'Private checkout title', url: '/other?token=abc',
	screen: '1024x768', language: 'es-AR',
	referrer: 'https://example.org/private?email=example@example.org#id',
};
function scenario({
	runtime = {}, nav = {}, cookie = '', manual = false, existing = false, ignoreHook = false,
	href = 'https://shop.example.test/shop/?utm_source=newsletter&utm_campaign=unsafe%40secret&gclid=secret#s',
} = {}) {
	const sent = [], scripts = [], action = {};
	const window = {
		location: new URL(href), localStorage: { getItem: () => manual ? '1' : null },
		motoredAnalyticsConfig: {
			route: { path: '/shop/', verified: true }, preview: ['preview', 'uxb_iframe'],
			dnt: true, gpc: true, pageviews: true, utm: true, performance: false,
			cookie: 'motored_analytics_privacy', id: 'motored-analytics-umami-js',
			domains: ['shop.example.test'], target: {
				base: 'https://collector.example.test', script: 'https://collector.example.test/script.js',
				website: '7801d46c-afd2-424c-8680-4ea713b2002a',
			},
			schemas: { known_event: { required: { item: 'int' }, optional: { description: 'string', total: 'number' } } },
			...runtime,
		},
		motoredAnalyticsEvents: [{ name: 'known_event', data: { item: 3, description: ' =SUM(1)', total: 1.23456, secret: 'unlisted' } }],
	};
	window.top = window;
	const document = {
		cookie, querySelector: () => existing ? {} : null,
		addEventListener: (type, handler) => { action[type] = handler; },
		createElement: () => ({
			attrs: {}, handlers: {},
			setAttribute(key, value) { this.attrs[key] = value; },
			addEventListener(type, handler) { this.handlers[type] = handler; },
			remove() {},
		}),
		head: { appendChild: (script) => {
			scripts.push(script);
			window.umami = {
				track(callback) {
					const input = callback(defaults);
					const output = ignoreHook ? input : window[script.attrs['data-before-send']]('event', input);
					if (output) {
						try { sent.push(JSON.parse(JSON.stringify(output))); }
						catch (_) { /* Official tracker catches serialization failure before fetch. */ }
					}
				},
			};
			script.handlers.load();
		} },
	};
	runInNewContext(source, { window, document, navigator: nav, URL, URLSearchParams, TextEncoder, setTimeout: () => 0, clearTimeout: () => {} });
	return { sent, scripts, action, window, document };
}

const normal = scenario();
assert.equal(normal.scripts.length, 1);
assert.equal(normal.scripts[0].attrs['data-auto-track'], 'false');
assert.equal(normal.sent.length, 2);
assert.equal(normal.sent[0].url, '/shop/?utm_source=newsletter');
assert.equal(normal.sent[0].title, '');
assert.equal(normal.sent[0].referrer, 'https://example.org');
assert.deepEqual(normal.sent[1].data, { item: 3, total: 1.2346 });
normal.action['motored-analytics']({ detail: { name: 'unknown_event', data: {} } });
normal.action['motored-analytics']({ detail: { name: 'known_event', data: { item: 1e14 } } });
assert.equal(normal.sent.length, 2);
assert.equal(normal.window.motoredAnalyticsBeforeSend('identify', defaults), false);
assert.equal(normal.window.motoredAnalyticsBeforeSend('event', { name: 'unknown_event' }), false);
assert.equal(scenario({ existing: true }).scripts.length, 0);
assert.equal(scenario({ ignoreHook: true }).sent.length, 0);
assert.equal(scenario({ nav: { webdriver: true } }).scripts.length, 0);
assert.equal(scenario({ href: 'https://shop.example.test/shop/?uxb_iframe' }).scripts.length, 0);
assert.equal(scenario({ href: 'https://mirror.example.test/shop/' }).scripts.length, 0);
assert.equal(scenario({ href: 'https://shop.example.test/shop/?password_token=private' }).sent[0].url, '/shop/');
assert.equal(scenario({ href: 'https://shop.example.test/unknown/private' }).sent[0].url, '/shop/');
assert.equal(scenario({ href: 'https://shop.example.test/unknown/private?utm_source=newsletter', runtime: { route: { path: '/other', verified: false } } }).sent[0].url, '/other');

const signal = scenario({ nav: { globalPrivacyControl: true } });
assert.equal(signal.scripts.length, 0);
assert.match(signal.document.cookie, /^motored_analytics_privacy=gpc; Path=\/; SameSite=Lax; Secure$/);
const manual = scenario({ manual: true });
assert.equal(manual.scripts.length, 0);
assert.match(manual.document.cookie, /^motored_analytics_privacy=off;/);
assert.equal(scenario({ cookie: 'motored_analytics_privacy=off' }).scripts.length, 0);

const perf = scenario({ runtime: { pageviews: false, performance: true } });
assert.equal(perf.scripts[0].attrs['data-auto-track'], 'true');
assert.equal(perf.scripts[0].attrs['data-auto-pageview'], 'false');
const performance = perf.window.motoredAnalyticsBeforeSend('performance', { ...defaults, cls: 0.1, lcp: 60001, inp: 17, duration: 8 });
assert.equal(performance.cls, 0.1);
assert.equal(performance.inp, 17);
assert.equal(performance.duration, undefined);
assert.equal(performance.lcp, undefined);
assert.equal(perf.window.motoredAnalyticsBeforeSend('performance', { cls: 101, lcp: -1 }), false);

console.log('Analytics foundation bridge fixtures passed.');
