/** Verifies Mi Garage + Last Search memory + 5-second inline Undo UX in #motored-finder. */
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/search-finder.js'), 'utf8');

function makeClassList(initial = []) {
	const set = new Set(initial);
	return {
		add: (...c) => c.forEach((x) => set.add(x)),
		remove: (...c) => c.forEach((x) => set.delete(x)),
		toggle: (c, force) => {
			if (force === undefined) {
				if (set.has(c)) { set.delete(c); return false; }
				set.add(c); return true;
			}
			if (force) { set.add(c); return true; }
			set.delete(c); return false;
		},
		contains: (c) => set.has(c),
	};
}

function matchesSelector(node, sel) {
	if (!sel || !node || !node.className) {
		return false;
	}
	const parts = sel.trim().split(/\s+/);
	if (parts.length > 1) {
		return parts.every((p, idx) => idx === parts.length - 1 ? matchesSelector(node, p) : true);
	}
	if (sel.startsWith('.')) {
		return node.className.split(/\s+/).includes(sel.slice(1));
	}
	return false;
}

function collectNodes(root, sel, out = []) {
	const parts = sel.trim().split(/\s+/);
	if (parts.length > 1) {
		const parents = collectNodes(root, parts.slice(0, -1).join(' '));
		const leafSel = parts[parts.length - 1];
		parents.forEach((p) => collectNodes(p, leafSel, out));
		return out;
	}
	for (const child of root.children || []) {
		if (matchesSelector(child, sel)) {
			out.push(child);
		}
		collectNodes(child, sel, out);
	}
	return out;
}

function makeNode(tag = 'div', onFocus = null) {
	const listeners = new Map();
	const attrs = new Map();
	const node = {
		tagName: tag.toUpperCase(),
		type: '',
		id: '',
		value: '',
		placeholder: '',
		hidden: false,
		disabled: false,
		tabIndex: 0,
		open: false,
		scrollTop: 0,
		children: [],
		_className: '',
		classList: makeClassList(),
		get className() {
			return this._className;
		},
		set className(val) {
			this._className = String(val || '');
			this.classList = makeClassList(this._className.split(/\s+/).filter(Boolean));
		},
		_text: '',
		get textContent() {
			if (this.children.length) {
				return this.children.map((c) => c.textContent).join('');
			}
			return this._text;
		},
		set textContent(val) {
			this.children = [];
			this._text = String(val ?? '');
		},
		appendChild(child) {
			this.children.push(child);
			return child;
		},
		contains(other) {
			if (!other) return false;
			if (other === node) return true;
			return (node.children || []).some((c) => typeof c.contains === 'function' ? c.contains(other) : c === other);
		},
		setAttribute(k, v) {
			attrs.set(k, String(v));
			if (k === 'data-finder-tab') node._tab = String(v);
		},
		getAttribute(k) {
			if (k === 'data-moto') return 'Search moto';
			if (k === 'data-size') return 'Search size';
			return attrs.has(k) ? attrs.get(k) : null;
		},
		removeAttribute(k) { attrs.delete(k); },
		addEventListener(type, fn) {
			if (!listeners.has(type)) listeners.set(type, []);
			listeners.get(type).push(fn);
		},
		dispatch(type, event = {}) {
			(listeners.get(type) || []).forEach((fn) => fn(event));
		},
		focus() {
			if (onFocus) onFocus(node);
		},
		blur() {},
		scrollIntoView() {},
		click() { this.dispatch('click', { preventDefault() {}, stopPropagation() {} }); },
		querySelector(sel) { return collectNodes(node, sel)[0] || null; },
		querySelectorAll(sel) { return collectNodes(node, sel); },
	};
	return node;
}

function setupHarness(initialStorage = {}, initialBikes = [], initialActiveSlug = '', bikePayloadOverride = null, extraCfg = {}) {
	const storeMap = new Map(Object.entries(initialStorage));
	const localStorage = {
		getItem: (k) => (storeMap.has(k) ? storeMap.get(k) : null),
		setItem: (k, v) => storeMap.set(k, String(v)),
		removeItem: (k) => storeMap.delete(k),
	};

	const docListeners = new Map();
	const winListeners = new Map();
	let activeElement = null;
	const onFocus = (node) => { activeElement = node; };

	const input = makeNode('input', onFocus);
	const fieldWrap = makeNode('div');
	const phBox = makeNode('span');
	const form = makeNode('form');
	const chipsBox = makeNode('div');
	const label = makeNode('p');
	const list = makeNode('ul', onFocus);
	const result = makeNode('div');
	const live = makeNode('div');
	const body = makeNode('div');
	const tabMoto = makeNode('button', onFocus);
	tabMoto.id = 'motored-finder-tab-moto';
	tabMoto.setAttribute('data-finder-tab', 'moto');
	const tabSize = makeNode('button', onFocus);
	tabSize.id = 'motored-finder-tab-size';
	tabSize.setAttribute('data-finder-tab', 'size');

	const dlg = makeNode('dialog', onFocus);
	dlg.showModal = () => { dlg.open = true; };
	dlg.close = () => { dlg.open = false; dlg.dispatch('close'); };
	dlg.querySelector = (sel) => ({
		'[data-finder-input]': input,
		'[data-finder-field]': fieldWrap,
		'[data-finder-placeholder]': phBox,
		'[data-finder-form]': form,
		'[data-finder-chips]': chipsBox,
		'[data-finder-label]': label,
		'[data-finder-list]': list,
		'[data-finder-result]': result,
		'[data-finder-live]': live,
		'[role="tabpanel"]': body,
	}[sel] || null);
	dlg.querySelectorAll = (sel) => (sel === '[data-finder-tab]' ? [tabMoto, tabSize] : []);

	const trigger = {
		closest: (sel) => (sel === '[data-motored-search-open]' ? trigger : null),
		getAttribute: () => 'moto',
		tagName: 'DIV',
	};

	let garageList = initialBikes.map((b) => ({ ...b }));
	let activeSlug = initialActiveSlug || (garageList[0] ? garageList[0].slug : '');
	const fetchedUrls = [];
	const deletedUrls = [];
	let pendingUndoEntry = null;

	function Event(type) {
		this.type = type;
	}
	function CustomEvent(type, init = {}) {
		this.type = type;
		this.detail = init.detail;
	}

	const document = {
		readyState: 'complete',
		get activeElement() { return activeElement; },
		set activeElement(v) { activeElement = v; },
		documentElement: { classList: makeClassList() },
		body: makeNode('body'),
		head: makeNode('head'),
		getElementById: (id) => (id === 'motored-finder' ? dlg : null),
		createElement: (tag) => makeNode(tag, onFocus),
		createTextNode: (t) => {
			const n = makeNode('#text');
			n._text = String(t ?? '');
			return n;
		},
		querySelectorAll: () => [],
		addEventListener: (t, fn) => {
			if (!docListeners.has(t)) docListeners.set(t, []);
			docListeners.get(t).push(fn);
		},
		dispatchEvent: (ev) => {
			(docListeners.get(ev.type) || []).forEach((fn) => fn(ev));
		},
	};

	function commitPending() {
		if (!pendingUndoEntry || pendingUndoEntry.committed) {
			return Promise.resolve(false);
		}
		const p = pendingUndoEntry;
		pendingUndoEntry = null;
		p.committed = true;
		clearTimeout(p.timer);
		deletedUrls.push('/garage/' + p.slug);
		return Promise.resolve(true);
	}

	const window = {
		motoredFinderCfg: {
			bikes: 'https://example.test/wp-json/motored/v1/finder/bikes',
			bike: 'https://example.test/wp-json/motored/v1/compat/bike/',
			sizes: 'https://example.test/wp-json/motored/v1/filters/sizes',
			help: extraCfg.help || '',
			css: '',
			shop: 'https://example.test/tienda/',
			home: 'https://example.test/',
			attrs: { w: 'ancho', p: 'perfil', r: 'rodado', k: 'construccion', u: 'uso' },
			intent: { usage: {}, tube: [], noise: ['modelo', 'moto', 'cubiertas', 'para'] },
			usageSlugs: {},
			i18n: {
				yourBike: 'Tu moto',
				myGarage: 'Mi Garage',
				lastSearch: 'Última búsqueda',
				removeGarage: 'Quitar %s de Mi Garage',
				removedGarage: 'Quitamos %s de Mi Garage.',
				undo: 'Deshacer',
				clearLast: 'Quitar última búsqueda',
				bikeHint: 'Ej: Honda CB300F',
				moto: 'Moto',
				size: 'Medida',
				kit: 'Kit',
				missingYear: 'Año no disponible',
				rim: 'Rodado',
				kind: 'Construcción',
				loading: 'Cargando',
				pickPos: '¿Qué cubiertas estás buscando?',
				posFront: 'Delantera',
				posRear: 'Trasera',
				posKit: 'Delantero y trasero (kit)',
				topSizes: 'Medidas más buscadas',
				tireOne: '1 cubierta',
				tireMany: '%d cubiertas',
				remove: 'Quitar %s',
				edit: 'Editar búsqueda',
				newSearch: 'Nueva búsqueda',
				searched: 'Buscaste cubiertas para',
				matchOne: 'Hay {n}',
				matchMany: 'Hay {n}',
				show: 'Ver cubiertas',
				noMatch: 'Sin cubiertas',
				bikePage: 'Ver ficha',
				oemSize: 'Medida original',
				globalHelp: 'Consultanos por WhatsApp',
			},
		},
		Motored: {
			garage: {
				active: () => garageList.find((b) => b.slug === activeSlug) || null,
				bikes: () => garageList.map((b) => ({ ...b })),
			},
		},
		motoredGarageRemove: (slug) => {
			const bike = garageList.find((b) => b.slug === slug);
			if (!bike) return Promise.resolve(false);
			const wasActive = activeSlug === slug;
			garageList = garageList.filter((b) => b.slug !== slug);
			if (wasActive) {
				activeSlug = garageList[0] ? garageList[0].slug : '';
			}
			deletedUrls.push('/garage/' + slug);
			document.dispatchEvent(new Event('motored:garage'));
			return Promise.resolve(true);
		},
		addEventListener: (t, fn) => {
			if (!winListeners.has(t)) winListeners.set(t, []);
			winListeners.get(t).push(fn);
		},
	};

	const fetch = async (url) => {
		fetchedUrls.push(url);
		if (url.includes('/filters/sizes')) {
			return {
				ok: true,
				status: 200,
				json: async () => ({
					sizes: [
						{ w: '120', p: '70', r: '17', wl: '120', pl: '70', rl: '17', c: 8, d: [] },
						{ w: '190', p: '50', r: '17', wl: '190', pl: '50', rl: '17', c: 4, d: [] },
					],
					kits: [{ k: '120/70-17+190/50-17', f: '120/70-17', r: '190/50-17', c: 1 }],
					brands: [{ s: 'pirelli', l: 'Pirelli', c: 22 }],
				}),
			};
		}
		if (url.includes('/finder/bikes')) {
			return {
				ok: true,
				status: 200,
				json: async () => ({
					models: url.includes('xtz') ? (url.endsWith('abs') ? [
						{ brand: 'Yamaha', model: 'XTZ 250', years: '2026+', versions: [{ slug: 'xtz-abs', years: '2026+', year_from: 2026, year_to: 0, variant: 'ABS' }] },
					] : []) : [{ brand: 'Honda', model: 'CB300F Twister', years: '2023+', versions: [{ slug: 'honda-cb300f-twister-2023', years: '2023+' }] }],
					more: 0,
				}),
			};
		}
		return {
			ok: true,
			status: 200,
			json: async () => bikePayloadOverride || {
				slug: 'benelli-trk-502-2017',
				label: 'Benelli TRK 502 2017+',
				counts: { all: 10, front: 4, rear: 4, kit: 2 },
			},
		};
	};

	const location = { href: 'https://example.test/' };

	vm.runInNewContext(source, {
		window,
		document,
		localStorage,
		location,
		fetch,
		URL,
		CustomEvent,
		Event,
		setTimeout,
		clearTimeout,
	});

	return {
		dlg,
		input,
		label,
		list,
		chipsBox,
		tabMoto,
		tabSize,
		location,
		localStorage,
		fetchedUrls,
		deletedUrls,
		getActiveElement: () => activeElement,
		openFinder() {
			(docListeners.get('click') || []).forEach((fn) => fn({ target: trigger, preventDefault() {} }));
		},
		type(val) {
			input.value = val;
			input.dispatch('input', {});
		},
		setGarage(nextBikes, nextActive = '') {
			garageList = nextBikes.map((b) => ({ ...b }));
			activeSlug = nextActive || (garageList[0] ? garageList[0].slug : '');
			document.dispatchEvent(new Event('motored:garage'));
		},
	};
}

test('initial screen shows MI GARAGE heading with data-bike-style and ÚLTIMA BÚSQUEDA chip without auto-hijacking', async () => {
	const kept = JSON.stringify({
		kind: 'moto',
		slug: 'honda-cb300f-twister-2023',
		label: 'Honda CB300F Twister 2023+',
		pos: 'front',
	});
	const h = setupHarness(
		{ motoredFinderLast: kept },
		[
			{ slug: 'honda-cb300f-twister-2023', label: 'Honda CB300F Twister 2023+', style: 'sport' },
			{ slug: 'benelli-trk-502-2017', label: 'Benelli TRK 502 2017+', style: 'trail' },
		],
		'benelli-trk-502-2017'
	);

	h.openFinder();
	await new Promise((r) => setImmediate(r));

	assert.equal(h.dlg.open, true);
	assert.equal(h.fetchedUrls.length, 0);
	assert.equal(h.getActiveElement(), h.input);
	assert.equal(h.chipsBox.classList.contains('motored-finder__chips--grouped'), true);

	const garageGrp = h.chipsBox.querySelector('.motored-finder__chip-group--garage');
	const recentGrp = h.chipsBox.querySelector('.motored-finder__chip-group--recent');
	assert.ok(garageGrp);
	assert.ok(recentGrp);
	assert.equal(garageGrp.querySelector('.motored-finder__chip-heading').textContent, 'Mi Garage');
	assert.equal(recentGrp.querySelector('.motored-finder__chip-heading').textContent, 'Última búsqueda');

	const pinned = garageGrp.querySelectorAll('.motored-finder__chip--garage');
	assert.equal(pinned.length, 2);
	assert.equal(pinned[0].getAttribute('data-garage-slug'), 'benelli-trk-502-2017');
	assert.equal(pinned[0].getAttribute('data-bike-style'), 'trail');
	assert.equal(pinned[0].classList.contains('is-active'), true);
	assert.equal(pinned[1].getAttribute('data-garage-slug'), 'honda-cb300f-twister-2023');
	assert.equal(pinned[1].getAttribute('data-bike-style'), 'sport');
	assert.ok(pinned[0].querySelector('.motored-finder__chip-icon'));

	const recentChip = recentGrp.querySelector('.motored-finder__chip--recent');
	assert.ok(recentChip);
	assert.equal(recentChip.querySelector('.motored-finder__chip-name'), null);
	assert.match(recentChip.textContent, /^Honda CB300F Twister 2023\+ · Delantera/);
	assert.equal(h.list.querySelectorAll('.is-garage').length, 0);
});

test('clicking a size or ÚLTIMA BÚSQUEDA size navigates directly to the catalog without a summary screen, and × forgets only memory', async () => {
	const kept = JSON.stringify({ kind: 'size', l: '120/70-17' });
	const h = setupHarness(
		{ motoredFinderLast: kept },
		[{ slug: 'benelli-trk-502-2017', label: 'Benelli TRK 502 2017+', style: 'trail' }],
		'benelli-trk-502-2017'
	);

	h.openFinder();
	// Clicking × on ÚLTIMA BÚSQUEDA removes only memory while keeping MI GARAGE untouched.
	h.chipsBox.querySelector('.motored-finder__chip--recent .motored-finder__chip-remove').click();
	assert.equal(h.localStorage.getItem('motoredFinderLast'), null);
	assert.equal(h.chipsBox.querySelector('.motored-finder__chip-group--recent'), null);
	assert.equal(h.chipsBox.querySelectorAll('.motored-finder__chip--garage').length, 1);
	assert.deepEqual(h.deletedUrls, []);

	// Clicking a size row in MEDIDA goes straight to the catalog (no summary screen).
	h.tabSize.click();
	await new Promise((r) => setImmediate(r));
	h.list.children[0].click();
	assert.equal(h.dlg.classList.contains('is-result'), false);
	assert.match(h.location.href, /filter_ancho=120/);
	assert.match(h.location.href, /filter_perfil=70/);
	assert.match(h.location.href, /filter_rodado=17/);

	// Reopening keeps ÚLTIMA BÚSQUEDA; clicking it also goes straight to the catalog.
	h.location.href = 'https://example.test/';
	h.dlg.close();
	h.openFinder();
	h.chipsBox.querySelector('.motored-finder__chip--recent .motored-finder__chip-pick').click();
	await new Promise((r) => setImmediate(r));
	assert.match(h.location.href, /filter_ancho=120/);
	assert.match(h.location.href, /filter_rodado=17/);
});

test('a motorcycle with zero tires in stock shows inline noMatch message and bike page link without a summary screen', async () => {
	const h = setupHarness(
		{},
		[{ slug: 'empty-bike-2025', label: 'Empty Bike 2025+', style: 'sport' }],
		'empty-bike-2025',
		{ slug: 'empty-bike-2025', label: 'Empty Bike 2025+', counts: { all: 0 }, pageUrl: 'https://example.test/motos/empty-bike-2025/' }
	);

	h.openFinder();
	h.chipsBox.querySelector('.motored-finder__chip--garage .motored-finder__chip-pick').click();
	await new Promise((r) => setImmediate(r));
	assert.equal(h.dlg.classList.contains('is-result'), false);
	assert.equal(h.label.textContent, 'Sin cubiertas');
	assert.equal(h.list.children.length, 1);
	assert.equal(h.list.children[0].textContent, 'Ver ficha');
	h.list.children[0].click();
	assert.equal(h.location.href, 'https://example.test/motos/empty-bike-2025/');
});

test('a motorcycle with zero tires in stock offers OEM sizes and WhatsApp when configured', async () => {
	const h = setupHarness(
		{},
		[{ slug: 'empty-bike-2025', label: 'Empty Bike 2025+', style: 'sport' }],
		'empty-bike-2025',
		{
			slug: 'empty-bike-2025',
			label: 'Empty Bike 2025+',
			counts: { all: 0 },
			oem: { f: '100/90-18', r: '130/70-18' },
			pageUrl: 'https://example.test/motos/empty-bike-2025/',
		},
		{ help: 'https://wa.me/5491100000000' }
	);

	h.openFinder();
	h.chipsBox.querySelector('.motored-finder__chip--garage .motored-finder__chip-pick').click();
	await new Promise((r) => setImmediate(r));
	assert.equal(h.label.textContent, 'Sin cubiertas');
	assert.equal(h.list.children.length, 4);
	assert.match(h.list.children[1].textContent, /100\/90-18/);
	assert.match(h.list.children[2].textContent, /130\/70-18/);
	assert.match(h.list.children[3].textContent, /Consultanos por WhatsApp/);
});

test('removing from MI GARAGE removes immediately with no inline undo bar', () => {
	const h = setupHarness(
		{},
		[
			{ slug: 'benelli-trk-502-2017', label: 'Benelli TRK 502 2017+', style: 'trail' },
			{ slug: 'yamaha-mt-09-2021', label: 'Yamaha MT-09 2021+', style: 'sport' },
		],
		'benelli-trk-502-2017'
	);

	h.openFinder();
	h.chipsBox.querySelectorAll('.motored-finder__chip--garage .motored-finder__chip-remove')[0].click();
	assert.deepEqual(h.deletedUrls, ['/garage/benelli-trk-502-2017']);
	assert.equal(h.chipsBox.querySelector('.motored-finder__undo'), null);
	const remaining = h.chipsBox.querySelectorAll('.motored-finder__chip--garage');
	assert.equal(remaining.length, 1);
	assert.equal(remaining[0].getAttribute('data-garage-slug'), 'yamaha-mt-09-2021');
	assert.equal(remaining[0].classList.contains('is-active'), true);

	remaining[0].querySelector('.motored-finder__chip-remove').click();
	assert.deepEqual(h.deletedUrls, ['/garage/benelli-trk-502-2017', '/garage/yamaha-mt-09-2021']);
	assert.equal(h.chipsBox.children.length, 0);
	assert.equal(h.label.textContent, 'Ej: Honda CB300F');
});

test('typing hides grouped chips, clearing restores them, and external motored:garage updates open chips', async () => {
	const h = setupHarness(
		{},
		[{ slug: 'benelli-trk-502-2017', label: 'Benelli TRK 502 2017+', style: 'trail' }],
		'benelli-trk-502-2017'
	);

	h.openFinder();
	assert.equal(h.chipsBox.classList.contains('motored-finder__chips--grouped'), true);

	h.type('b');
	assert.equal(h.chipsBox.children.length, 0);
	assert.equal(h.chipsBox.hidden, true);
	assert.equal(h.label.textContent, 'Ej: Honda CB300F');

	h.type('');
	assert.equal(h.chipsBox.querySelectorAll('.motored-finder__chip--garage').length, 1);
	assert.equal(h.label.hidden, true);

	// Open step 2 -> remove externally -> resets to initial screen cleanly.
	h.chipsBox.querySelector('.motored-finder__chip--garage .motored-finder__chip-pick').click();
	await new Promise((r) => setImmediate(r));
	assert.equal(h.label.textContent, '¿Qué cubiertas estás buscando?');
	h.setGarage([]);
	assert.equal(h.chipsBox.children.length, 0);
	assert.equal(h.label.textContent, 'Ej: Honda CB300F');
});

test('MEDIDA tab auto-switches to MOTO for motorcycle queries (including alphanumeric like cb 190 and z900) while keeping tire brands and sizes', async () => {
	const h = setupHarness({}, [], '');
	h.openFinder();

	// Switch to MEDIDA tab and wait for /filters/sizes payload.
	h.tabSize.click();
	await new Promise((r) => setImmediate(r));
	assert.equal(h.tabSize.classList.contains('is-active'), true);

	// 1. Tire brand ("pirelli") stays on MEDIDA and shows brands with 0 /finder/bikes calls.
	h.type('pirelli');
	assert.equal(h.tabSize.classList.contains('is-active'), true);
	assert.equal(h.fetchedUrls.some((u) => u.includes('/finder/bikes')), false);

	// 2. Pure-letter motorcycle ("twister") switches automatically to MOTO and queries /finder/bikes.
	h.type('twister');
	assert.equal(h.tabMoto.classList.contains('is-active'), true);
	assert.equal(h.tabSize.classList.contains('is-active'), false);
	await new Promise((r) => setTimeout(r, 220));
	assert.equal(h.fetchedUrls.some((u) => u.includes('/finder/bikes?q=twister')), true);

	// 3. Alphanumeric motorcycle ("cb 190") does NOT false-match 190/50-17 width -> switches to MOTO.
	h.tabSize.click();
	h.type('cb 190');
	assert.equal(h.tabMoto.classList.contains('is-active'), true);

	// 4. Single-letter + digits model ("z900") switches to MOTO.
	h.tabSize.click();
	h.type('z900');
	assert.equal(h.tabMoto.classList.contains('is-active'), true);

	// 5. Tire size ("120/70-17") switches back from MOTO to MEDIDA without any ping-pong loop.
	h.type('120/70-17');
	assert.equal(h.tabSize.classList.contains('is-active'), true);
	assert.equal(h.tabMoto.classList.contains('is-active'), false);
});

test('an empty prefix does not suppress the full query and a missing year requires a choice', async () => {
	const h = setupHarness();
	h.openFinder();
	for (const q of ['yamaha xtz250 a', 'yamaha xtz250 abs modelo 2025', 'Yámaha XTZ250ABS 2025']) {
		h.type(q);
		await new Promise((r) => setTimeout(r, 230));
	}
	assert.equal(h.fetchedUrls.filter((u) => u.includes('/finder/bikes')).length, 2);
	assert.match(h.list.textContent, /XTZ 250/);
	h.list.children[0].click();
	assert.equal(h.label.textContent, 'Año no disponible');
	assert.doesNotMatch(h.list.textContent, /2025/);
	assert.match(h.list.textContent, /2026/);
	assert.equal(h.fetchedUrls.some((u) => u.includes('/compat/bike/')), false);
	h.type('Yamaha XTZ250 ABS 2026');
	await new Promise((r) => setTimeout(r, 230));
	h.list.children[0].click();
	assert.equal(h.fetchedUrls.filter((u) => u.includes('/compat/bike/xtz-abs')).length, 1);
});

test('pasted sizes and kits reuse the size snapshot without a bike request', async () => {
	const h = setupHarness();
	h.openFinder();
	for (const q of ['1207017', '120/70ZR17', '120-70-17', '120 70 17', 'cubiertas para 120/70-17']) {
		h.type(q);
		await new Promise((r) => setImmediate(r));
		assert.match(h.list.children[0].textContent, /120\/70-17/, q);
	}
	for (const q of ['120/70-17 + 190/50-17', '190/50R17 120/70R17', '1207017+1905017']) {
		h.type(q);
		assert.match(h.list.children[0].textContent, /Kit120\/70-17 \+ 190\/50-17/, q);
	}
	assert.equal(h.fetchedUrls.length, 1);
});
