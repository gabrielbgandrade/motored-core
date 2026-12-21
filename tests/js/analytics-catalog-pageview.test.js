'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function loadAnalytics({ href, route, pageviews = true, utm = true, schemas = {} }) {
	const listeners = {};
	const payloads = [];
	const scriptListeners = {};
	let beforeSend = null;

	const scriptEl = {
		setAttribute() {},
		addEventListener(name, fn) { scriptListeners[name] = fn; },
		remove() {},
	};

	const documentObj = {
		readyState: 'complete',
		prerendering: false,
		cookie: '',
		createElement() { return scriptEl; },
		head: {
			appendChild() {
				// Simulate official Umami script loading.
				windowObj.umami = {
					track(fn) {
						const raw = typeof fn === 'function' ? fn({ referrer: '', screen: '1366x900', language: 'es-AR' }) : fn;
						const hook = windowObj.motoredAnalyticsBeforeSend;
						const out = hook ? hook('event', raw) : false;
						if (out) payloads.push(out);
					},
				};
				if (scriptListeners.load) scriptListeners.load();
			},
		},
		querySelector() { return null; },
		addEventListener(name, fn) {
			listeners[name] = listeners[name] || [];
			listeners[name].push(fn);
		},
		dispatchEvent(ev) {
			for (const fn of (listeners[ev.type] || [])) fn(ev);
		},
	};

	const locUrl = new URL(href);
	const windowObj = {
		top: null,
		location: {
			href: locUrl.href,
			origin: locUrl.origin,
			hostname: locUrl.hostname,
			pathname: locUrl.pathname,
			search: locUrl.search,
			protocol: locUrl.protocol,
		},
		localStorage: { getItem: () => null },
		sessionStorage: { getItem: () => null, removeItem() {}, setItem() {} },
		motoredAnalyticsConfig: {
			id: 'motored-analytics-umami-js',
			target: { base: 'https://stats.example.test', script: 'https://stats.example.test/script.js', website: 'site-test' },
			domains: [locUrl.hostname],
			preview: ['preview'],
			dnt: true,
			gpc: true,
			cookie: 'motored_analytics_optout',
			pageviews,
			performance: false,
			utm,
			route,
			page: { type: 'catalog' },
			schemas,
		},
		motoredAnalyticsEvents: [],
		addEventListener() {},
	};
	windowObj.top = windowObj;

	const code = fs.readFileSync(path.join(__dirname, '../../assets/js/analytics.js'), 'utf8');
	vm.runInNewContext(code, {
		window: windowObj,
		document: documentObj,
		navigator: { webdriver: false, doNotTrack: '0', globalPrivacyControl: false },
		location: windowObj.location,
		URL,
		URLSearchParams,
		TextEncoder,
		CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
		setTimeout,
		clearTimeout,
		Promise,
	});
	beforeSend = windowObj.motoredAnalyticsBeforeSend;
	assert.equal(typeof beforeSend, 'function');

	return {
		payloads,
		windowObj,
		emit(type, detail) {
			documentObj.dispatchEvent({ type, detail });
		},
	};
}

test('analytics tracks distinct contextual catalog pageviews, strips PII, and avoids duplicates', () => {
	const harness = loadAnalytics({
		href: 'https://shop.example.test/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17&email=juan@test.com&token=secret&utm_source=google',
		route: {
			path: '/tienda/',
			url: '/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17',
			title: 'Cubiertas 150/70-17 | Motored',
			verified: true,
		},
		schemas: {
			view_item_list: {
				required: { list_type: 'string', results_count: 'int' },
				optional: { term_id: 'int', page: 'int', catalog_type: 'string', tire_size: 'string', moto: 'string', position: 'string', brand: 'string', facets: 'string' },
			},
		},
	});

	// Initial load pageview includes normalized commercial params + safe UTM + server title, zero PII.
	assert.equal(harness.payloads.length, 1);
	assert.equal(harness.payloads[0].url, '/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17&utm_source=google');
	assert.equal(harness.payloads[0].title, 'Cubiertas 150/70-17 | Motored');
	assert.ok(!harness.payloads[0].url.includes('email'));
	assert.ok(!harness.payloads[0].url.includes('token'));

	// Duplicate same-state event must NOT produce a second pageview.
	harness.emit('motored-analytics-pageview', {
		context: {
			path: '/tienda/',
			url: '/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17',
			title: 'Cubiertas 150/70-17 | Motored',
			verified: true,
		},
	});
	assert.equal(harness.payloads.length, 1);

	// AJAX navigation to kits view emits one new pageview + enriched view_item_list.
	harness.emit('motored-analytics-pageview', {
		context: {
			path: '/tienda/',
			url: '/tienda/?kit_medida=150/70-17',
			title: 'Kits de cubiertas 150/70-17 | Motored',
			verified: true,
			list_type: 'shop',
			catalog_type: 'kit',
			tire_size: '150/70-17',
			position: 'kit',
			results_count: 13,
			page: 1,
		},
	});
	assert.equal(harness.payloads.length, 3);
	assert.equal(harness.payloads[1].url, '/tienda/?kit_medida=150/70-17&utm_source=google');
	assert.equal(harness.payloads[1].title, 'Kits de cubiertas 150/70-17 | Motored');
	assert.equal(harness.payloads[2].name, 'view_item_list');
	assert.equal(harness.payloads[2].data.catalog_type, 'kit');
	assert.equal(harness.payloads[2].data.results_count, 13);

	// PII title on search route is scrubbed.
	harness.emit('motored-analytics-pageview', {
		context: {
			path: '/search',
			url: '/search?s=juan@test.com',
			title: 'Buscar juan@test.com | Motored',
			verified: false,
		},
	});
	assert.equal(harness.payloads[3].url, '/search');
	assert.equal(harness.payloads[3].title, '');
});
