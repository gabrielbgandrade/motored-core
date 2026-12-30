'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../../assets/js/search-finder.js'), 'utf8');

class Node {
	constructor(tag, cls = '') {
		this.tagName = tag.toUpperCase();
		this.className = cls;
		this.children = [];
		this.attrs = {};
		this.listeners = {};
		this.style = { setProperty() {} };
		this.hidden = false;
		this.parentNode = null;
		this._text = '';
		const self = this;
		this.classList = {
			toggle(name, on) {
				const set = new Set((self.className || '').split(/\s+/).filter(Boolean));
				if (on === undefined ? !set.has(name) : !!on) set.add(name);
				else set.delete(name);
				self.className = [...set].join(' ');
			},
			add(...names) {
				names.forEach((n) => this.toggle(n, true));
			},
			remove(...names) {
				names.forEach((n) => this.toggle(n, false));
			},
			contains(name) {
				return (self.className || '').split(/\s+/).includes(name);
			},
		};
	}
	get textContent() {
		if (this.children.length) {
			return this.children.map((c) => c.textContent).join('');
		}
		return this._text;
	}
	set textContent(v) {
		this.children = [];
		this._text = String(v === undefined || v === null ? '' : v);
	}
	appendChild(child) {
		if (this._text) {
			const t = new TextNode(this._text);
			this._text = '';
			this.children.push(t);
		}
		child.parentNode = this;
		this.children.push(child);
		return child;
	}
	setAttribute(k, v) {
		this.attrs[k] = String(v);
		if (k === 'id') this.id = String(v);
	}
	getAttribute(k) {
		return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null;
	}
	removeAttribute(k) {
		delete this.attrs[k];
	}
	addEventListener(type, fn) {
		(this.listeners[type] = this.listeners[type] || []).push(fn);
	}
	dispatchEvent(ev) {
		(this.listeners[ev.type] || []).forEach((fn) => fn(ev));
	}
	focus() {}
	blur() {}
	scrollIntoView() {}
	contains(node) {
		if (node === this) return true;
		return this.children.some((c) => c.contains && c.contains(node));
	}
	getClientRects() {
		return [{}];
	}
	getBoundingClientRect() {
		return { top: 40 };
	}
	querySelector(sel) {
		return this.querySelectorAll(sel)[0] || null;
	}
	querySelectorAll(sel) {
		const out = [];
		const match = (n) => {
			if (sel.startsWith('[') && sel.endsWith(']')) {
				const inner = sel.slice(1, -1);
				const [k, raw] = inner.split('=');
				if (raw !== undefined) {
					return n.getAttribute && n.getAttribute(k) === raw.replace(/^['"]|['"]$/g, '');
				}
				return n.getAttribute && n.getAttribute(k) !== null;
			}
			if (sel.startsWith('.')) {
				return n.classList && n.classList.contains(sel.slice(1));
			}
			return false;
		};
		const walk = (n) => {
			for (const c of n.children || []) {
				if (match(c)) out.push(c);
				walk(c);
			}
		};
		walk(this);
		return out;
	}
}

class TextNode {
	constructor(text) {
		this.nodeType = 3;
		this._text = String(text);
	}
	get textContent() {
		return this._text;
	}
	set textContent(v) {
		this._text = String(v);
	}
	contains() {
		return false;
	}
}

function flush() {
	return new Promise((r) => setTimeout(r, 20));
}

const TRK_502 = {
	schema: 2,
	slug: 'benelli-trk-502-2017-actual',
	label: 'Benelli TRK 502 2017+',
	shortLabel: 'Benelli TRK 502',
	style: 'trail',
	oem: { f: '120/70ZR17', r: '160/60ZR17' },
	front: { '120/70-17': { t: 'oem' } },
	rear: { '160/60-17': { t: 'oem' } },
	counts: { all: 37, front: 18, rear: 10, kit: 9 },
	inStockCounts: { all: 18, front: 10, rear: 5, kit: 3 },
	usageCounts: {},
	pageUrl: 'http://localhost:8888/cubiertas-para/benelli-trk-502/',
};

const TRK_251 = {
	schema: 2,
	slug: 'benelli-trk-251-2019-actual',
	label: 'Benelli TRK 251 2019+',
	shortLabel: 'Benelli TRK 251',
	style: 'trail',
	oem: { f: '110/70R17', r: '150/60R17' },
	front: { '110/70-17': { t: 'oem' } },
	rear: { '150/60-17': { t: 'oem' } },
	counts: { all: 27, front: 13, rear: 7, kit: 7 },
	inStockCounts: { all: 11, front: 7, rear: 2, kit: 2 },
	usageCounts: {},
	pageUrl: 'http://localhost:8888/cubiertas-para/benelli-trk-251/',
};

function createHarness(opts = {}) {
	const root = new Node('div');
	root.setAttribute('data-motored-global-search', '');
	const panel = new Node('div');
	panel.setAttribute('data-finder-panel', '');
	panel.hidden = true;
	const form = new Node('form');
	form.setAttribute('data-finder-form', '');
	const field = new Node('div');
	field.setAttribute('data-finder-field', '');
	const input = new Node('input');
	input.setAttribute('data-finder-input', '');
	input.setAttribute('placeholder', 'Buscá cubiertas, medidas o tu moto');
	input.placeholder = 'Buscá cubiertas, medidas o tu moto';
	input.value = '';
	const clearBtn = new Node('button');
	clearBtn.setAttribute('data-finder-clear', '');
	clearBtn.hidden = true;
	const ph = new Node('span');
	ph.setAttribute('data-finder-placeholder', '');
	const chips = new Node('div');
	chips.setAttribute('data-finder-chips', '');
	const label = new Node('p');
	label.setAttribute('data-finder-label', '');
	label.id = 'gs-label';
	const list = new Node('ul');
	list.setAttribute('data-finder-list', '');
	list.id = 'gs-list';
	const live = new Node('p');
	live.setAttribute('data-finder-live', '');
	const help = new Node('a');
	help.setAttribute('data-finder-help', '');
	help.hidden = true;
	field.appendChild(input);
	field.appendChild(clearBtn);
	field.appendChild(ph);
	form.appendChild(field);
	panel.appendChild(chips);
	panel.appendChild(label);
	panel.appendChild(list);
	panel.appendChild(live);
	panel.appendChild(help);
	root.appendChild(form);
	root.appendChild(panel);

	let garageList = (opts.garage || []).slice();
	const bikeCalls = [];
	const compatMap = opts.compat || {
		'benelli-trk-502-2017-actual': TRK_502,
		'benelli-trk-251-2019-actual': TRK_251,
	};

	const storage = Object.assign({}, opts.storage || {});
	const doc = {
		readyState: 'complete',
		activeElement: input,
		documentElement: new Node('html'),
		body: new Node('body'),
		head: new Node('head'),
		listeners: {},
		createElement: (t) => new Node(t),
		createTextNode: (t) => new TextNode(t),
		getElementById: () => null,
		querySelectorAll: (sel) => (sel === '[data-motored-global-search]' ? [root] : []),
		addEventListener(t, fn) {
			(this.listeners[t] = this.listeners[t] || []).push(fn);
		},
		dispatchEvent(ev) {
			(this.listeners[ev.type] || []).forEach((fn) => fn(ev));
		},
	};

	const sizesPayload = opts.sizes || {
		version: 'v1',
		inStockOnly: true,
		sizes: [
			{ w: '90', wl: '90', p: '90', pl: '90', r: '21', rl: '21', c: 9, d: [{ l: '90/90-21', k: '', c: 8 }, { l: '90/90R21', k: 'radial', c: 1 }] },
			{ w: '110', wl: '110', p: '70', pl: '70', r: '17', rl: '17', c: 7, d: [{ l: '110/70R17', k: 'radial', c: 3 }, { l: '110/70-17', k: '', c: 2 }, { l: '110/70ZR17', k: 'radial', c: 2 }] },
			{ w: '160', wl: '160', p: '60', pl: '60', r: '17', rl: '17', c: 7, d: [{ l: '160/60ZR17', k: 'radial', c: 6 }, { l: '160/60R17', k: 'radial', c: 1 }] },
		],
		kits: [
			{ k: '110/70-17+140/70-17', f: '110/70-17', r: '140/70-17', c: 3 },
			{ k: '110/70-17+150/70-17', f: '110/70-17', r: '150/70-17', c: 1 },
		],
		brands: [{ s: 'pirelli', l: 'Pirelli', c: 77 }],
	};

	const defaultFetch = async (url) => {
		const u = new URL(url);
		if (u.pathname.includes('/compat/bike/')) {
			const slug = decodeURIComponent(u.pathname.split('/compat/bike/')[1]);
			bikeCalls.push(slug);
			if (compatMap[slug]) {
				return { ok: true, json: async () => compatMap[slug] };
			}
			return { ok: false, status: 404, json: async () => ({}) };
		}
		if (u.pathname.endsWith('/filters/sizes')) {
			return { ok: true, json: async () => sizesPayload };
		}
		if (u.pathname.endsWith('/finder/bikes')) {
			return { ok: true, json: async () => ({ q: u.searchParams.get('q') || '', models: [], more: 0 }) };
		}
		if (u.pathname.endsWith('/finder/products')) {
			return { ok: true, json: async () => ({ products: [], suggestions: [], categories: [] }) };
		}
		return { ok: false, status: 404, json: async () => ({}) };
	};

	const windowListeners = {};
	const windowObj = {
		motoredGarageRemove: opts.remove,
		innerHeight: 800,
		matchMedia: opts.matchMedia || ((q) => ({ matches: false, media: q, addEventListener() {} })),
		getComputedStyle: opts.getComputedStyle || (() => ({ paddingLeft: '12px', paddingRight: '6px' })),
		location: { href: 'http://localhost:8888/' },
		addEventListener(type, fn) {
			(windowListeners[type] = windowListeners[type] || []).push(fn);
		},
		dispatchEvent(ev) {
			(windowListeners[ev.type] || []).forEach((fn) => fn(ev));
		},
		Motored: {
			garage: {
				active: () => garageList[0] || null,
				bikes: () => garageList,
			},
		},
		motoredFinderCfg: {
			bikes: 'http://localhost:8888/wp-json/motored/v1/finder/bikes',
			bike: 'http://localhost:8888/wp-json/motored/v1/compat/bike/',
			sizes: 'http://localhost:8888/wp-json/motored/v1/filters/sizes',
			products: 'http://localhost:8888/wp-json/motored/v1/finder/products',
			shop: 'http://localhost:8888/tienda/',
			home: 'http://localhost:8888/',
			help: opts.help || '',
			brandParam: 'product_brand',
			inStockOnly: true,
			attrs: { w: 'ancho', p: 'perfil', r: 'rodado', k: 'construccion', u: 'uso' },
			kinds: { radial: 'Radial', diagonal: 'Diagonal' },
			intent: { noise: [], usage: {}, tube: [] },
			usageSlugs: {},
			i18n: {
				myGarage: 'Mi Garage',
				globalBikeSizes: 'Medidas de tu moto',
				globalChooseBike: 'Elegí tu moto',
				removeGarage: 'Quitar %s',
				error: 'Error',
				globalRecent: 'Búsquedas recientes',
				globalAvailableSizes: 'Medidas disponibles',
				globalSuggestions: 'Sugerencias',
				globalMotos: 'Motos',
				globalSizes: 'Medidas',
				globalCategories: 'Marcas y categorías',
				globalProducts: 'Productos',
				globalCompatibleProducts: 'Compatibles con %s',
				globalAll: 'Ver todos los resultados',
				globalEmpty: 'Buscá cubiertas.',
				globalPlaceholderMoto: 'Escribí el modelo de tu moto. Ej.: Kawasaki Z400',
				globalPlaceholderSize: 'Escribí la medida de tu cubierta. Ej.: 110/70-17',
				globalPlaceholderMotoMobile: 'Escribí el modelo. Ej.: Z400',
				globalPlaceholderSizeMobile: 'Escribí la medida. Ej.: 110/70-17',
				globalMotoEmpty: 'Escribí la marca o el modelo de tu moto y elegilo de la lista.',
				globalSizeGuide: '110/70-17: ancho 110 mm · perfil 70 % · rodado 17″',
				globalNoResults: 'Sin sugerencias.',
				globalHelp: 'Consultanos por WhatsApp',
				globalSimilarSizes: 'Medidas similares en stock',
				posFront: 'Delantera',
				posRear: 'Trasera',
				posKit: 'Delantera y trasera (kit)',
				posKitFull: 'Kit completo',
				pickPos: '¿Qué cubiertas estás buscando?',
				pickYear: '¿De qué año es tu moto?',
				bikePage: 'Ver la página de la moto',
				kit: 'Kit',
				noKits: 'No encontramos un kit con esas medidas',
				tireOne: '1 cubierta',
				tireMany: '%d cubiertas',
				tireOneInStock: '1 cubierta en stock',
				tireManyInStock: '%d cubiertas en stock',
				kitOne: '1 kit',
				kitMany: '%d kits',
				kitOneInStock: '1 kit en stock',
				kitManyInStock: '%d kits en stock',
				outOfStock: 'Sin stock',
				confirmYear: '%s · Confirmar año',
				loading: 'Cargando...',
				error: 'Error',
				options: 'Opciones',
				results: '%d opciones',
				oneResult: '1 opción',
			},
		},
	};

	vm.runInNewContext(script, {
		window: windowObj,
		document: doc,
		location: windowObj.location,
		URL,
		CustomEvent: class CustomEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		},
		AbortController: globalThis.AbortController,
		Promise,
		setTimeout,
		clearTimeout,
		fetch: opts.fetch || defaultFetch,
		localStorage: {
			getItem: (k) => (k in storage ? storage[k] : null),
			setItem: (k, v) => { storage[k] = String(v); },
			removeItem: (k) => { delete storage[k]; },
		},
		console,
	});

	return {
		root,
		panel,
		input,
		clearBtn,
		help,
		doc,
		window: windowObj,
		list,
		label,
		chips,
		bikeCalls,
		setGarage(next) {
			garageList = next.slice();
			doc.dispatchEvent({ type: 'motored:garage' });
		},
		focus: () => input.dispatchEvent({ type: 'focus' }),
		type(val) {
			input.value = val;
			input.dispatchEvent({ type: 'input' });
		},
		options() {
			return list.querySelectorAll('[role=option]').map((o) => {
				const main = o.querySelector('.motored-finder__main');
				const rest = o.querySelector('.motored-finder__rest');
				const meta = o.querySelector('.motored-finder__meta');
				return {
					main: main ? main.textContent : '',
					rest: rest ? rest.textContent : '',
					meta: meta ? meta.textContent : '',
					className: o.className || '',
					liClassName: (o.parentNode && o.parentNode.className) || o.className || '',
					href: o.href || o.getAttribute('href'),
					node: o,
				};
			});
		},
		groups() {
			return list.querySelectorAll('.motored-search__group-title').map((g) => g.textContent);
		},
	};
}

test('active bike renders MI GARAGE -> MEDIDAS DE TU MOTO -> BÚSQUEDAS RECIENTES with no generic sizes', async () => {
	const h = createHarness({
		garage: [{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' }],
		storage: {
			motoredFinderLast: JSON.stringify({ kind: 'size', l: '110/70-17' }),
		},
	});
	h.focus();
	await flush();

	assert.deepEqual(h.groups(), ['Mi Garage', 'Medidas de tu moto', 'Búsquedas recientes']);
	assert.ok(!h.groups().includes('Medidas disponibles'));
	const opts = h.options();
	assert.equal(opts[0].main, 'Benelli TRK 502');
	assert.equal(opts[1].main, 'Delantera · 120/70ZR17');
	assert.equal(opts[1].meta, '10 cubiertas en stock');
	assert.equal(opts[1].href, 'http://localhost:8888/tienda/?moto=benelli-trk-502-2017-actual&pos=front');
	assert.equal(opts[2].main, 'Trasera · 160/60ZR17');
	assert.equal(opts[2].meta, '5 cubiertas en stock');
	assert.equal(opts[2].href, 'http://localhost:8888/tienda/?moto=benelli-trk-502-2017-actual&pos=rear');
	assert.equal(opts[3].main, 'Kit completo · 120/70ZR17 + 160/60ZR17');
	assert.equal(opts[3].meta, '3 kits en stock');
	assert.equal(opts[3].href, 'http://localhost:8888/tienda/?moto=benelli-trk-502-2017-actual&pos=kit');
	assert.equal(opts[4].main, '110/70-17');

	// Re-focusing empty field reuses cached bike payload without repeating HTTP request.
	assert.equal(h.bikeCalls.length, 1);
	h.focus();
	await flush();
	assert.equal(h.bikeCalls.length, 1);
});

test('switching or removing active bike updates MEDIDAS DE TU MOTO immediately', async () => {
	const h = createHarness({
		garage: [{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' }],
	});
	h.focus();
	await flush();
	assert.ok(h.options().some((o) => o.main === 'Delantera · 120/70ZR17'));

	h.setGarage([
		{ slug: 'benelli-trk-251-2019-actual', label: 'Benelli TRK 251', style: 'trail' },
		{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' },
	]);
	await flush();
	const switched = h.options();
	assert.ok(switched.some((o) => o.main === 'Delantera · 110/70R17'));
	assert.ok(!switched.some((o) => o.main === 'Delantera · 120/70ZR17'));

	h.setGarage([]);
	await flush();
	assert.equal(h.label.textContent, '');
	assert.ok(!h.groups().includes('Medidas de tu moto'));
	assert.ok(!h.groups().includes('Medidas disponibles'));
});

test('empty garage without history stays collapsed until typing', async () => {
	const h = createHarness();
	h.focus();
	assert.equal(h.panel.hidden, true);
	assert.equal(h.input.getAttribute('aria-expanded'), 'false');
	h.type('110/70-17');
	await new Promise((r) => setTimeout(r, 230));
	assert.equal(h.panel.hidden, false);
	assert.equal(h.input.getAttribute('aria-expanded'), 'true');
	assert.ok(h.options().length);
	h.type('');
	assert.equal(h.panel.hidden, true);
	assert.equal(h.input.getAttribute('aria-expanded'), 'false');
});

test('garage remove button is separate from selection and removes inactive and last bikes', async () => {
	let garage = [TRK_502, TRK_251];
	const calls = [];
	const h = createHarness({
		garage,
		remove: async (slug) => {
			calls.push(slug);
			garage = garage.filter((bike) => bike.slug !== slug);
			h.setGarage(garage);
			return true;
		},
	});
	h.focus();
	await flush();
	for (const bike of [TRK_251, TRK_502]) {
		const button = h.list.querySelectorAll('.motored-search__garage-remove').pop();
		assert.equal(button.parentNode.getAttribute('role'), 'presentation');
		assert.equal(button.getAttribute('aria-label'), 'Quitar ' + bike.label);
		let stopped = false;
		button.dispatchEvent({ type: 'click', stopPropagation() { stopped = true; } });
		assert.ok(stopped);
		assert.ok(button.disabled);
		await flush();
		assert.equal(h.list.querySelectorAll('.motored-search__garage-remove').length, garage.length);
	}
	assert.deepEqual(calls, [TRK_251.slug, TRK_502.slug]);
	assert.equal(h.panel.hidden, true);
	assert.equal(h.input.getAttribute('aria-expanded'), 'false');
});

test('removing the active bike keeps the next bike’s pending size request', async () => {
	const h = createHarness({
		garage: [TRK_502, TRK_251],
		remove: async () => {
			h.setGarage([TRK_251]);
			return true;
		},
	});
	h.focus();
	await flush();
	h.list.querySelector('.motored-search__garage-remove').dispatchEvent({ type: 'click', stopPropagation() {} });
	await flush();
	assert.ok(h.options().some((o) => o.main === 'Delantera · 110/70R17'));
	assert.ok(!h.options().some((o) => o.main === 'Delantera · 120/70ZR17'));
});

test('failed garage removal reports the error and allows retry', async () => {
	const h = createHarness({ garage: [TRK_502], remove: async () => false });
	h.focus();
	await flush();
	h.list.querySelector('.motored-search__garage-remove').dispatchEvent({ type: 'click', stopPropagation() {} });
	await flush();
	assert.equal(h.label.textContent, 'Error');
	assert.ok(!h.list.querySelector('.motored-search__garage-remove').disabled);
});

test('empty garage with history keeps BÚSQUEDAS RECIENTES without a generic prompt', async () => {
	const h = createHarness({
		garage: [],
		storage: {
			motoredFinderLast: JSON.stringify({ kind: 'size', l: '110/70-17' }),
		},
	});
	h.focus();
	await flush();
	assert.equal(h.label.textContent, '');
	assert.deepEqual(h.groups(), ['Búsquedas recientes']);
	assert.equal(h.options()[0].main, '110/70-17');
});

test('missing motorcycle year shows explicit confirmation warning in dropdown', async () => {
	const h = createHarness({
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.endsWith('/filters/sizes')) {
				return { ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) };
			}
			if (u.pathname.endsWith('/finder/bikes')) {
				return {
					ok: true,
					json: async () => ({
						q: 'yamaha xtz250 abs 2025',
						more: 0,
						models: [
							{
								brand: 'Yamaha',
								model: 'XTZ 250',
								years: '2026+',
								versions: [{ slug: 'yamaha-xtz-250-abs-2026-actual', years: '2026+', year_from: 2026, year_to: 0, variant: 'ABS' }],
							},
						],
					}),
				};
			}
			return { ok: true, json: async () => ({ products: [], suggestions: [], categories: [] }) };
		},
	});
	h.focus();
	h.type('Yamaha XTZ250 ABS 2025');
	await new Promise((r) => setTimeout(r, 250));
	const opts = h.options();
	assert.equal(opts[0].main, 'Yamaha');
	assert.equal(opts[0].rest, 'XTZ 250');
	assert.equal(opts[0].meta, '2026+ · Confirmar año');
});

test('two-size kit query shows matching kits and strict product results', async () => {
	let productCalls = 0;
	const h = createHarness({
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.endsWith('/filters/sizes')) {
				return {
					ok: true,
					json: async () => ({
						version: 'v1',
						inStockOnly: true,
						sizes: [],
						kits: [
							{ k: '110/70-17+140/70-17', f: '110/70-17', r: '140/70-17', c: 3 },
							{ k: '110/70-17+150/70-17', f: '110/70-17', r: '150/70-17', c: 1 },
						],
						brands: [],
					}),
				};
			}
			if (u.pathname.endsWith('/finder/products')) {
				productCalls++;
				return {
					ok: true,
					json: async () => ({
						products: [{ label: 'Kit Pirelli 110/70-17 + 140/70-17 Diablo Rosso', url: 'http://localhost:8888/p/kit-1' }],
						suggestions: [],
						categories: [],
					}),
				};
			}
			return { ok: true, json: async () => ({ models: [], more: 0 }) };
		},
	});
	h.focus();
	h.type('110/70-17 + 140/70-17');
	await new Promise((r) => setTimeout(r, 250));
	assert.equal(productCalls, 1);
	const opts = h.options();
	assert.equal(opts[0].main, 'Kit');
	assert.equal(opts[0].rest, '110/70-17 + 140/70-17');
	assert.equal(opts[1].main, 'Kit Pirelli 110/70-17 + 140/70-17 Diablo Rosso');
	assert.equal(opts.filter((o) => o.rest === '110/70-17 + 150/70-17').length, 0);
});

test('stale response cannot overwrite newer cleared state and typing replaces active bike sizes', async () => {
	let resolveSlow;
	const h = createHarness({
		garage: [{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' }],
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.includes('/compat/bike/')) {
				return { ok: true, json: async () => TRK_502 };
			}
			if (u.pathname.endsWith('/filters/sizes')) {
				return {
					ok: true,
					json: async () => ({
						version: 'v1',
						inStockOnly: true,
						sizes: [{ w: '110', wl: '110', p: '70', pl: '70', r: '17', rl: '17', c: 7, d: [{ l: '110/70-17', k: '', c: 7 }] }],
						kits: [],
						brands: [],
					}),
				};
			}
			if (u.pathname.endsWith('/finder/products')) {
				return new Promise((resolve) => {
					resolveSlow = () => resolve({
						ok: true,
						json: async () => ({
							products: [{ label: 'STALE PRODUCT', url: 'http://localhost:8888/stale' }],
							suggestions: [],
							categories: [],
						}),
					});
				});
			}
			return { ok: true, json: async () => ({ models: [], more: 0 }) };
		},
	});
	h.focus();
	await flush();
	assert.ok(h.groups().includes('Medidas de tu moto'));
	h.type('Pirelli');
	await new Promise((r) => setTimeout(r, 230));
	assert.ok(!h.groups().includes('Medidas de tu moto'));
	h.type('');
	await flush();
	if (resolveSlow) resolveSlow();
	await flush();
	assert.ok(h.groups().includes('Medidas de tu moto'));
	assert.ok(!h.options().some((o) => o.main.includes('STALE PRODUCT')));
});

test('single-bike query renders compatible products heading and position metadata', async () => {
	const h = createHarness({
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.endsWith('/filters/sizes')) {
				return { ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) };
			}
			if (u.pathname.endsWith('/finder/bikes')) {
				return {
					ok: true,
					json: async () => ({
						q: 'trk 251',
						more: 0,
						models: [{ brand: 'Benelli', model: 'TRK 251', years: '2019+', versions: [{ slug: 'benelli-trk-251-2019-actual', years: '2019+', year_from: 2019, year_to: 0, variant: '' }] }],
					}),
				};
			}
			if (u.pathname.endsWith('/finder/products')) {
				return {
					ok: true,
					json: async () => ({
						bike: { slug: 'benelli-trk-251-2019-actual', label: 'Benelli TRK 251 2019+' },
						suggestions: [],
						categories: [],
						products: [
							{ label: 'Kit de cubiertas Pirelli 110/70R17 + 150/60R17 Diablo Rosso 2', url: 'http://localhost:8888/p/kit', meta: 'Kit completo' },
							{ label: 'Cubierta Dunlop 110/70-17 Arrowmax GT601', url: 'http://localhost:8888/p/front', meta: 'Delantero' },
							{ label: 'Cubierta Pirelli 150/60R17 Diablo Rosso 2', url: 'http://localhost:8888/p/rear', meta: 'Trasero' },
						],
					}),
				};
			}
			return { ok: true, json: async () => ({}) };
		},
	});
	h.focus();
	h.type('trk 251');
	await new Promise((r) => setTimeout(r, 250));
	assert.deepEqual(h.groups(), ['Motos', 'Compatibles con Benelli TRK 251 2019+']);
	const opts = h.options();
	assert.equal(opts[1].meta, 'Kit completo');
	assert.equal(opts[2].meta, 'Delantero');
	assert.equal(opts[3].meta, 'Trasero');
});

test('clear button stays hidden when empty, appears when typing, and resets input cleanly', async () => {
	const h = createHarness();
	assert.equal(h.clearBtn.hidden, true);
	h.focus();
	assert.equal(h.clearBtn.hidden, true);
	h.type('150/70');
	assert.equal(h.clearBtn.hidden, false);
	let prevented = false;
	h.clearBtn.dispatchEvent({ type: 'mousedown', preventDefault() { prevented = true; } });
	assert.equal(prevented, true);
	h.clearBtn.dispatchEvent({ type: 'click' });
	assert.equal(h.input.value, '');
	assert.equal(h.clearBtn.hidden, true);
});

test('mobile viewport keeps anchored dropdown without reparenting or eager sizes fetch', async () => {
	let sizesCalls = 0;
	const h = createHarness({
		matchMedia: (q) => ({ matches: q === '(max-width: 849px)', media: q, addEventListener() {} }),
		fetch: async (url) => {
			if (new URL(url).pathname.endsWith('/filters/sizes')) {
				sizesCalls++;
				return { ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) };
			}
			return { ok: true, json: async () => ({ models: [], products: [], suggestions: [], categories: [] }) };
		},
	});
	h.focus();
	await flush();
	assert.equal(h.root.classList.contains('is-sheet'), false);
	assert.equal(h.doc.documentElement.classList.contains('motored-search-lock'), false);
	assert.equal(h.doc.body.contains(h.root), false);
	assert.equal(h.panel.hidden, true);
	assert.equal(sizesCalls, 0);
});

test('kit queries with 8+ digits or missing from /filters/sizes still display /finder/products matches', async () => {
	for (const query of ['80/100-14+2.50', '90/90-18+80/100-18']) {
		let productQueries = [];
		const h = createHarness({
			fetch: async (url) => {
				const u = new URL(url);
				if (u.pathname.endsWith('/filters/sizes')) {
					return { ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) };
				}
				if (u.pathname.endsWith('/finder/products')) {
					productQueries.push(u.searchParams.get('q'));
					return {
						ok: true,
						json: async () => ({
							products: [{ label: 'Kit matching ' + query, url: 'http://localhost:8888/p/kit' }],
							suggestions: [],
							categories: [],
						}),
					};
				}
				return { ok: true, json: async () => ({ models: [], more: 0 }) };
			},
		});
		h.focus();
		h.type(query);
		await new Promise((r) => setTimeout(r, 250));
		assert.deepEqual(productQueries, [query]);
		assert.equal(h.label.textContent, '');
		assert.equal(h.options()[0].main, 'Kit matching ' + query);
	}
});

test('radial kit query matches plain size kit rows', async () => {
	const h = createHarness({
		sizes: {
			version: 'v1',
			inStockOnly: true,
			sizes: [],
			kits: [{ k: '120/70-17+180/55-17', f: '120/70-17', r: '180/55-17', c: 2 }],
			brands: [],
		},
	});
	h.focus();
	h.type('120/70ZR17 + 180/55ZR17');
	await new Promise((r) => setTimeout(r, 250));
	const opts = h.options();
	assert.equal(opts[0].main, 'Kit');
	assert.equal(opts[0].rest, '120/70-17 + 180/55-17');
});

test('imperial partials, decimal commas, 7-digit SKUs and glued pairs before sizes load work cleanly', async () => {
	for (const query of ['2.50', '2.50+80/100-14', '80/100-14 + 2,50', '2795800', '909018+8010018']) {
		let productCalls = 0;
		let bikeCalls = 0;
		let resolveSizes;
		const h = createHarness({
			fetch: async (url) => {
				const u = new URL(url);
				if (u.pathname.endsWith('/filters/sizes')) {
					return new Promise((resolve) => {
						resolveSizes = () => resolve({ ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) });
					});
				}
				if (u.pathname.endsWith('/finder/bikes')) {
					bikeCalls++;
					return { ok: true, json: async () => ({ models: [], more: 0 }) };
				}
				if (u.pathname.endsWith('/finder/products')) {
					productCalls++;
					return {
						ok: true,
						json: async () => ({
							products: [{ label: 'Result for ' + query, url: 'http://localhost:8888/p/1' }],
							suggestions: [],
							categories: [],
						}),
					};
				}
				return { ok: true, json: async () => ({}) };
			},
		});
		h.focus();
		h.type(query);
		await new Promise((r) => setTimeout(r, 240));
		assert.equal(productCalls, 1, 'products called for ' + query);
		if (query !== '2795800') {
			assert.equal(bikeCalls, 0, 'bikes skipped for size ' + query);
		}
		resolveSizes();
		await flush();
		assert.equal(h.options()[0].main, 'Result for ' + query);
	}
});

test('truly missing kit pair shows noKits message', async () => {
	const h = createHarness({
		sizes: { version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] },
	});
	h.focus();
	h.type('80/100-14+3.00');
	await new Promise((r) => setTimeout(r, 250));
	assert.equal(h.label.textContent, 'No encontramos un kit con esas medidas');
});

test('size kit rows use kits en stock copy and out-of-stock products get is-out-of-stock class', async () => {
	const h = createHarness({
		sizes: {
			version: 'v1',
			inStockOnly: true,
			sizes: [{ s: '150/70-17', w: '150', p: '70', r: '17', c: 7, d: [] }],
			kits: [{ k: '110/80-19+150/70-17', f: '110/80-19', r: '150/70-17', c: 3 }],
			brands: [],
		},
		i18n: {
			tireOneInStock: '1 cubierta en stock',
			tireManyInStock: '%d cubiertas en stock',
			kitOneInStock: '1 kit en stock',
			kitManyInStock: '%d kits en stock',
		},
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.endsWith('/filters/sizes')) {
				return {
					ok: true,
					json: async () => ({
						version: 'v1',
						inStockOnly: true,
						sizes: [{ s: '150/70-17', w: '150', p: '70', r: '17', c: 7, d: [] }],
						kits: [{ k: '110/80-19+150/70-17', f: '110/80-19', r: '150/70-17', c: 3 }],
						brands: [],
					}),
				};
			}
			if (u.pathname.endsWith('/finder/products')) {
				return {
					ok: true,
					json: async () => ({
						products: [
							{ label: 'Cubierta disponible', url: 'http://localhost:8888/p/in', in_stock: true },
							{ label: 'Cubierta agotada', url: 'http://localhost:8888/p/out', meta: 'Sin stock', in_stock: false },
						],
						suggestions: [],
						categories: [],
					}),
				};
			}
			return { ok: true, json: async () => ({ models: [], more: 0 }) };
		},
	});
	h.focus();
	h.type('110/80-19+150/70-17');
	await new Promise((r) => setTimeout(r, 250));
	const opts = h.options();
	assert.equal(opts[0].main, 'Kit');
	assert.equal(opts[0].meta, '3 kits en stock');
	const outOpt = opts.find((o) => o.main === 'Cubierta agotada');
	assert.ok(outOpt, 'out-of-stock product is rendered');
	assert.equal(outOpt.meta, 'Sin stock');
	assert.match(outOpt.liClassName, /is-out-of-stock/);
});

test('unmatched size in global search suggests same-rim stocked sizes and shows WhatsApp help', async () => {
	const h = createHarness({
		help: 'https://wa.me/5491100000000',
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.endsWith('/filters/sizes')) {
				return {
					ok: true,
					json: async () => ({
						version: 'v1',
						inStockOnly: true,
						sizes: [
							{ w: '150', wl: '150', p: '70', pl: '70', r: '17', rl: '17', c: 7, d: [] },
							{ w: '140', wl: '140', p: '70', pl: '70', r: '17', rl: '17', c: 4, d: [] },
							{ w: '100', wl: '100', p: '90', pl: '90', r: '18', rl: '18', c: 9, d: [] },
						],
						kits: [],
						brands: [],
					}),
				};
			}
			return { ok: true, json: async () => ({ products: [], suggestions: [], categories: [], models: [], more: 0 }) };
		},
	});
	h.focus();
	h.type('155/70-17');
	await new Promise((r) => setTimeout(r, 250));
	assert.ok(h.groups().includes('Medidas similares en stock'));
	const labels = h.options().map((o) => o.main);
	assert.ok(labels.includes('150/70-17'));
	assert.ok(labels.includes('140/70-17'));
	assert.ok(!labels.includes('100/90-18'));
	assert.equal(h.help.hidden, false);
	assert.equal(h.help.textContent, 'Consultanos por WhatsApp');
});

test('contextual shortcuts set desktop/mobile placeholders, switch cleanly, and restore generic on close', async () => {
	const contexts = [];
	const h = createHarness();
	h.doc.addEventListener('motored:global-search-context', (e) => contexts.push(e.detail.mode));

	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	await flush();
	assert.equal(h.input.placeholder, 'Escribí el modelo de tu moto. Ej.: Kawasaki Z400');
	assert.equal(h.panel.hidden, false);
	assert.equal(h.label.textContent, 'Escribí la marca o el modelo de tu moto y elegilo de la lista.');
	assert.equal(h.label.classList.contains('is-guide'), true);
	assert.equal(h.options().length, 0);

	// Switching shortcut while open updates context cleanly without residual state.
	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'size' } });
	await flush();
	assert.equal(h.input.placeholder, 'Escribí la medida de tu cubierta. Ej.: 110/70-17');
	assert.equal(h.panel.hidden, false);
	assert.equal(h.label.textContent, '110/70-17: ancho 110 mm · perfil 70 % · rodado 17″');
	assert.equal(h.label.classList.contains('is-guide'), true);

	// Escape closes and restores original generic placeholder and context.
	h.doc.dispatchEvent({ type: 'keydown', key: 'Escape', target: h.input, preventDefault() {}, stopPropagation() {} });
	assert.equal(h.panel.hidden, true);
	assert.equal(h.input.placeholder, 'Buscá cubiertas, medidas o tu moto');
	assert.deepEqual(contexts, ['moto', 'size', '']);

	// Direct focus stays generic even though default tab is moto.
	h.focus();
	await flush();
	assert.equal(h.input.placeholder, 'Buscá cubiertas, medidas o tu moto');
	assert.equal(h.panel.hidden, true);

	// Mobile viewport uses shorter contextual placeholders.
	const hm = createHarness({
		matchMedia: (q) => ({ matches: q === '(max-width: 849px)', media: q, addEventListener() {} }),
	});
	hm.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	assert.equal(hm.input.placeholder, 'Escribí el modelo. Ej.: Z400');
	hm.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'size' } });
	assert.equal(hm.input.placeholder, 'Escribí la medida. Ej.: 110/70-17');
});

test('moto shortcut prioritizes Mi Garage and recent moto without bike sizes, and prioritizes models while typing', async () => {
	const h = createHarness({
		garage: [{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' }],
		storage: {
			motoredFinderLast: JSON.stringify({ kind: 'moto', slug: 'benelli-trk-251-2019-actual', label: 'Benelli TRK 251 2019+' }),
		},
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.endsWith('/filters/sizes')) {
				return { ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) };
			}
			if (u.pathname.endsWith('/finder/bikes')) {
				return {
					ok: true,
					json: async () => ({
						q: 'z400',
						more: 0,
						models: [{ brand: 'Kawasaki', model: 'Z400', years: '2019+', versions: [{ slug: 'kawasaki-z400-2019-actual', years: '2019+', year_from: 2019, year_to: 0, variant: '' }] }],
					}),
				};
			}
			if (u.pathname.endsWith('/finder/products')) {
				return {
					ok: true,
					json: async () => ({
						suggestions: [{ label: 'Cubiertas Kawasaki Z400', url: 'http://localhost:8888/?s=z400' }],
						products: [{ label: 'Pirelli Diablo Rosso 110/70-17', url: 'http://localhost:8888/p/1' }],
						categories: [],
					}),
				};
			}
			return { ok: false, status: 404, json: async () => ({}) };
		},
	});

	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	await flush();
	assert.deepEqual(h.groups(), ['Mi Garage', 'Búsquedas recientes']);
	assert.ok(!h.groups().includes('Medidas de tu moto'));
	assert.equal(h.bikeCalls.length, 0);
	assert.equal(h.options()[0].main, 'Benelli TRK 502');
	assert.equal(h.options()[1].main, 'Benelli TRK 251 2019+');

	// Typing prioritizes real motorcycle models without blocking suggestions or products.
	h.type('z400');
	await new Promise((r) => setTimeout(r, 250));
	assert.deepEqual(h.groups(), ['Motos', 'Sugerencias', 'Productos']);
	assert.equal(h.options()[0].main, 'Kawasaki');
	assert.equal(h.options()[0].rest, 'Z400');
});

test('size shortcut prioritizes recent size and active bike sizes with guide that disappears in results', async () => {
	const h = createHarness({
		garage: [{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' }],
		storage: {
			motoredFinderLast: JSON.stringify({ kind: 'size', l: '110/70-17' }),
		},
	});

	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'size' } });
	await flush();
	assert.equal(h.label.textContent, '110/70-17: ancho 110 mm · perfil 70 % · rodado 17″');
	assert.equal(h.label.classList.contains('is-guide'), true);
	assert.deepEqual(h.groups(), ['Búsquedas recientes', 'Medidas de tu moto']);
	assert.ok(!h.groups().includes('Mi Garage'));
	assert.equal(h.options()[0].main, '110/70-17');
	assert.equal(h.options()[1].main, 'Delantera · 120/70ZR17');

	// Typing replaces guide with real results so the guide never persists.
	h.type('110/70-17');
	await new Promise((r) => setTimeout(r, 250));
	assert.equal(h.label.textContent, '');
	assert.equal(h.label.classList.contains('is-guide'), false);
	assert.ok(h.groups().includes('Medidas'));
});

test('explicit shortcut activation clears transient query while open or after close, ignores stale async, and keeps direct focus query', async () => {
	let resolveSlowProducts;
	const h = createHarness({
		garage: [{ slug: 'benelli-trk-502-2017-actual', label: 'Benelli TRK 502', style: 'trail' }],
		storage: {
			motoredFinderLast: JSON.stringify({ kind: 'size', l: '110/70-17' }),
		},
		fetch: async (url) => {
			const u = new URL(url);
			if (u.pathname.includes('/compat/bike/')) {
				return { ok: true, json: async () => TRK_502 };
			}
			if (u.pathname.endsWith('/filters/sizes')) {
				return { ok: true, json: async () => ({ version: 'v1', inStockOnly: true, sizes: [], kits: [], brands: [] }) };
			}
			if (u.pathname.endsWith('/finder/bikes')) {
				return {
					ok: true,
					json: async () => ({
						q: 'z400',
						more: 0,
						models: [{ brand: 'Kawasaki', model: 'Z400', years: '2019+', versions: [{ slug: 'kawasaki-z400-2019-actual', years: '2019+', year_from: 2019, year_to: 0, variant: '' }] }],
					}),
				};
			}
			if (u.pathname.endsWith('/finder/products')) {
				return new Promise((resolve) => {
					resolveSlowProducts = () => resolve({
						ok: true,
						json: async () => ({
							products: [{ label: 'STALE Z400 RESULT', url: 'http://localhost:8888/p/z400' }],
							suggestions: [],
							categories: [],
						}),
					});
				});
			}
			return { ok: false, status: 404, json: async () => ({}) };
		},
	});

	// 1) Open Moto -> type Z400 -> switch to Medida while open: clears Z400, hides clear btn, ignores stale async.
	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	h.type('Z400');
	assert.equal(h.clearBtn.hidden, false);
	await new Promise((r) => setTimeout(r, 230));
	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'size' } });
	assert.equal(h.input.value, '');
	assert.equal(h.clearBtn.hidden, true);
	assert.equal(h.input.placeholder, 'Escribí la medida de tu cubierta. Ej.: 110/70-17');
	if (resolveSlowProducts) resolveSlowProducts();
	await flush();
	assert.equal(h.label.textContent, '110/70-17: ancho 110 mm · perfil 70 % · rodado 17″');
	assert.ok(!h.options().some((o) => o.main.includes('STALE Z400')));
	assert.deepEqual(h.groups(), ['Búsquedas recientes', 'Medidas de tu moto']);

	// 2) Type 110/70-17 -> Escape -> open Moto shortcut after close: clears 110/70-17 and shows Moto panel.
	h.type('110/70-17');
	assert.equal(h.clearBtn.hidden, false);
	h.doc.dispatchEvent({ type: 'keydown', key: 'Escape', target: h.input, preventDefault() {}, stopPropagation() {} });
	assert.equal(h.panel.hidden, true);
	assert.equal(h.input.value, '110/70-17');
	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	await flush();
	assert.equal(h.input.value, '');
	assert.equal(h.clearBtn.hidden, true);
	assert.equal(h.input.placeholder, 'Escribí el modelo de tu moto. Ej.: Kawasaki Z400');
	assert.deepEqual(h.groups(), ['Mi Garage']);

	// 3) Direct focus after Escape preserves typed query (no shortcut).
	h.type('Pirelli');
	h.doc.dispatchEvent({ type: 'keydown', key: 'Escape', target: h.input, preventDefault() {}, stopPropagation() {} });
	assert.equal(h.input.value, 'Pirelli');
	h.focus();
	assert.equal(h.input.value, 'Pirelli');
	assert.equal(h.clearBtn.hidden, false);
	assert.equal(h.input.placeholder, 'Buscá cubiertas, medidas o tu moto');
});

test('narrow desktop input uses short contextual placeholders and restores long ones on resize', () => {
	const h = createHarness();
	h.input.clientWidth = 321;

	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	assert.equal(h.input.placeholder, 'Escribí el modelo. Ej.: Z400');

	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'size' } });
	assert.equal(h.input.placeholder, 'Escribí la medida. Ej.: 110/70-17');

	// Widening desktop input restores the full desktop placeholder on resize.
	h.input.clientWidth = 580;
	h.window.dispatchEvent({ type: 'resize' });
	assert.equal(h.input.placeholder, 'Escribí la medida de tu cubierta. Ej.: 110/70-17');

	h.doc.dispatchEvent({ type: 'motored:global-search-focus', detail: { tab: 'moto' } });
	assert.equal(h.input.placeholder, 'Escribí el modelo de tu moto. Ej.: Kawasaki Z400');

	// Narrowing again switches back to the short placeholder.
	h.input.clientWidth = 321;
	h.window.dispatchEvent({ type: 'resize' });
	assert.equal(h.input.placeholder, 'Escribí el modelo. Ej.: Z400');
});

test('bike positions use real inStockCounts, keep zero-stock positions visible, and never label unknown totals as en stock', async () => {
	const z400 = {
		schema: 2,
		slug: 'kawasaki-z400-2019-actual',
		label: 'Kawasaki Z400 2019+',
		shortLabel: 'Kawasaki Z400',
		style: 'sport',
		oem: { f: '110/70R17', r: '150/60R17' },
		front: { '110/70-17': { t: 'oem' } },
		rear: { '150/60-17': { t: 'oem' } },
		counts: { all: 27, front: 13, rear: 7, kit: 7 },
		inStockCounts: { all: 9, front: 7, rear: 0, kit: 2 },
		usageCounts: {},
	};
	const legacyNoStockBreakdown = {
		schema: 2,
		slug: 'honda-cb190r-2016-actual',
		label: 'Honda CB 190R 2016+',
		shortLabel: 'Honda CB 190R',
		style: 'sport',
		oem: { f: '110/70-17', r: '140/70-17' },
		front: { '110/70-17': { t: 'oem' } },
		rear: { '140/70-17': { t: 'oem' } },
		counts: { all: 20, front: 10, rear: 6, kit: 4 },
		usageCounts: {},
	};

	// 1) Real inStockCounts: shows 7 in stock, keeps 0-stock rear visible as "7 cubiertas · Sin stock", shows 2 kits in stock.
	const h = createHarness({
		garage: [{ slug: z400.slug, label: z400.shortLabel, style: 'sport' }],
		compat: {
			[z400.slug]: z400,
			[legacyNoStockBreakdown.slug]: legacyNoStockBreakdown,
		},
	});
	h.focus();
	await flush();
	const zOpts = h.options();
	assert.equal(zOpts[1].main, 'Delantera · 110/70R17');
	assert.equal(zOpts[1].meta, '7 cubiertas en stock');
	assert.equal(zOpts[2].main, 'Trasera · 150/60R17');
	assert.equal(zOpts[2].meta, '7 cubiertas · Sin stock');
	assert.equal(zOpts[3].main, 'Kit completo · 110/70R17 + 150/60R17');
	assert.equal(zOpts[3].meta, '2 kits en stock');

	// 2) Unknown fallback (no inStockCounts): never labels total compatible counts as "en stock".
	h.setGarage([{ slug: legacyNoStockBreakdown.slug, label: legacyNoStockBreakdown.shortLabel, style: 'sport' }]);
	await flush();
	const lOpts = h.options();
	assert.equal(lOpts[1].main, 'Delantera · 110/70-17');
	assert.equal(lOpts[1].meta, '10 cubiertas');
	assert.equal(lOpts[2].main, 'Trasera · 140/70-17');
	assert.equal(lOpts[2].meta, '6 cubiertas');
	assert.equal(lOpts[3].main, 'Kit completo · 110/70-17 + 140/70-17');
	assert.equal(lOpts[3].meta, '4 kits');
});

test('motoredFinderOpenBike scrolls header search into view when off-screen and skips scroll when visible', async () => {
	const h = createHarness();
	const scrollCalls = [];
	h.window.scrollY = 400;
	h.window.scrollTo = (arg) => scrollCalls.push(arg);

	// 1) Header search is above the viewport (top: -320, bottom: -280): scrolls to top cleanly.
	h.root.getBoundingClientRect = () => ({ top: -320, bottom: -280 });
	h.root.closest = (sel) => (sel === '#header' ? {} : null);
	const opened = h.window.motoredFinderOpenBike({
		slug: TRK_502.slug,
		brand: 'Benelli',
		model: 'TRK 502',
		years: '2017+',
	});
	assert.equal(opened, true);
	assert.equal(scrollCalls.length, 1);
	assert.equal(scrollCalls[0].top, 0);
	assert.equal(scrollCalls[0].behavior, 'smooth');
	await flush();
	assert.equal(h.panel.hidden, false);

	// 2) Header search is already inside the viewport: does not scroll again.
	h.root.getBoundingClientRect = () => ({ top: 55, bottom: 93 });
	h.window.motoredFinderOpenBike({
		slug: TRK_251.slug,
		brand: 'Benelli',
		model: 'TRK 251',
		years: '2019+',
	});
	assert.equal(scrollCalls.length, 1);
	await flush();
});
