/** Verifies catalog-filters.js mobile CTA ("Ver N productos" / "Ver productos"), close event, updated detail counts, and inline error alert. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/catalog-filters.js'), 'utf8');

function makeNode(tag, attrs = {}, html = '') {
	const listeners = {};
	return {
		tag,
		attrs: { ...attrs },
		href: attrs.href || '',
		innerHTML: html,
		textContent: '',
		hidden: false,
		className: attrs.class || '',
		dataset: {},
		style: {},
		classList: {
			_set: new Set((attrs.class || '').split(/\s+/).filter(Boolean)),
			add(c) { this._set.add(c); },
			remove(c) { this._set.delete(c); },
			toggle(c, force) {
				const on = force === undefined ? !this._set.has(c) : !!force;
				if (on) this._set.add(c); else this._set.delete(c);
				return on;
			},
			contains(c) { return this._set.has(c); },
		},
		getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
		setAttribute(k, v) { this.attrs[k] = String(v); },
		remove() {},
		appendChild() {},
		contains() { return false; },
		closest() { return null; },
		getBoundingClientRect() { return { top: 10 }; },
		scrollIntoView() {},
		querySelector() { return null; },
		querySelectorAll() { return []; },
		addEventListener(type, fn) {
			listeners[type] = listeners[type] || [];
			listeners[type].push(fn);
		},
		dispatch(type, event = {}) {
			(listeners[type] || []).forEach((fn) => fn(event));
		},
		replaceWith(next) {
			if (this._onReplace) this._onReplace(next);
		},
		cloneNode() {
			const c = makeNode(this.tag, this.attrs, this.innerHTML);
			c.dataset = { ...this.dataset };
			return c;
		},
		matches() { return false; },
	};
}

async function run() {
	const events = [];
	const fetchCalls = [];
	let fetchShouldFail = false;

	const errorEl = makeNode('p', { 'data-role': 'error' });
	errorEl.hidden = true;
	const applyBtn = makeNode('button', { 'data-role': 'apply' });
	applyBtn.dataset.total = '12';

	const optPirelli = makeNode('a', { class: 'motored-opt', href: 'http://localhost/tienda/?product_brand=pirelli' });
	optPirelli.dataset.facet = 'product_brand';
	optPirelli.dataset.slug = 'pirelli';

	let currentPanel = makeNode('aside', { 'data-motored-filters': '' });
	currentPanel.dataset.baseUrl = 'http://localhost/tienda/';
	currentPanel.dataset.total = '12';
	currentPanel.dataset.activeCount = '0';
	currentPanel.querySelector = (sel) => {
		if (sel === '[data-role="apply"]') return applyBtn;
		if (sel === '[data-role="error"]') return errorEl;
		return null;
	};
	currentPanel.querySelectorAll = (sel) => {
		if (sel === '.motored-opt[data-facet]') return [optPirelli];
		if (sel === '.motored-opt.is-active') return optPirelli.classList.contains('is-active') ? [optPirelli] : [];
		return [];
	};

	const currentGrid = makeNode('div', { class: 'shop-container' }, '<div class="products">initial</div>');

	const documentObj = {
		title: 'Tienda - Motored',
		head: { querySelector: () => null, appendChild() {} },
		querySelector(sel) {
			if (sel.includes('.shop-container')) return currentGrid;
			if (sel === '[data-motored-filters]') return currentPanel;
			return null;
		},
		querySelectorAll(sel) {
			if (sel === '[data-motored-filters]') return [currentPanel];
			if (sel === '[data-motored-filters] [data-role="error"]') return [errorEl];
			return [];
		},
		addEventListener() {},
		dispatchEvent(ev) { events.push(ev); },
		importNode(n) { return n; },
	};

	const windowObj = {
		location: { href: 'http://localhost/tienda/', origin: 'http://localhost' },
		history: { state: null, pushState() {}, replaceState() {} },
		matchMedia: () => ({ matches: false }), // Mobile viewport.
		motoredFacetCfg: {
			i18n: {
				apply: 'Aplicar filtros',
				viewProducts: 'Ver productos',
				viewCountOne: 'Ver %d producto',
				viewCountMany: 'Ver %d productos',
				loadError: 'No pudimos actualizar los filtros. Intentá de nuevo.',
			},
		},
		addEventListener() {},
		DOMParser: class {
			parseFromString() {
				const nextGrid = makeNode('div', { class: 'shop-container' }, '<div class="products">filtered</div>');
				const nextPanel = makeNode('aside', { 'data-motored-filters': '' });
				nextPanel.dataset.baseUrl = 'http://localhost/tienda/';
				nextPanel.dataset.total = '3';
				nextPanel.dataset.activeCount = '1';
				return {
					title: 'Tienda',
					head: { querySelector: () => null },
					querySelector(sel) {
						if (sel.includes('.shop-container')) return nextGrid;
						return null;
					},
					querySelectorAll(sel) {
						if (sel === '[data-motored-filters]') return [nextPanel];
						return [];
					},
				};
			}
		},
		fetch(url) {
			fetchCalls.push(url);
			if (fetchShouldFail) {
				return Promise.reject(new Error('Network down'));
			}
			return Promise.resolve({
				ok: true,
				redirected: false,
				url,
				text: () => Promise.resolve('<html></html>'),
			});
		},
	};
	currentPanel._onReplace = (next) => {
		next.dataset.total = '3';
		next.dataset.activeCount = '1';
		currentPanel = next;
	};

	const context = {
		window: windowObj,
		document: documentObj,
		location: windowObj.location,
		DOMParser: windowObj.DOMParser,
		URL,
		URLSearchParams,
		CustomEvent: class {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		},
		Event: class {
			constructor(type) { this.type = type; }
		},
		AbortController: class {
			constructor() { this.signal = { aborted: false }; }
			abort() { this.signal.aborted = true; }
		},
	};
	vm.runInNewContext(source, context);

	// 1. Initial mobile button label uses synced total count.
	assert.equal(applyBtn.textContent, 'Ver 12 productos');

	// 2. Tapping "Ver 12 productos" with 0 pending changes dispatches motored:filters-close without fetching.
	applyBtn.dispatch('click');
	assert.equal(fetchCalls.length, 0);
	assert.ok(events.some((e) => e.type === 'motored:filters-close'));

	// 3. Selecting a checkbox on mobile switches label to "Aplicar filtros" (never shows stale count).
	optPirelli.dispatch('click', { preventDefault() {} });
	assert.equal(applyBtn.textContent, 'Aplicar filtros');
	assert.equal(fetchCalls.length, 0);

	// 4. Tapping apply sends batch AJAX and emits activeCount + total on motored:filters-updated.
	applyBtn.dispatch('click');
	await new Promise((r) => setTimeout(r, 15));
	assert.equal(fetchCalls.length, 1);
	assert.match(fetchCalls[0], /product_brand=pirelli/);
	const updated = events.find((e) => e.type === 'motored:filters-updated');
	assert.ok(updated);
	assert.equal(updated.detail.activeCount, 1);
	assert.equal(updated.detail.total, 3);

	// 5. Fetch error shows inline alert and dispatches motored:filters-error instead of navigating.
	fetchShouldFail = true;
	const beforeErr = events.length;
	const retryBtn = makeNode('button', { 'data-role': 'apply' });
	const retryPanel = makeNode('aside', { 'data-motored-filters': '' });
	retryPanel.dataset.baseUrl = 'http://localhost/tienda/';
	retryPanel.dataset.total = '3';
	retryPanel.dataset.activeCount = '1';
	const retryOpt = makeNode('a', { class: 'motored-opt', href: 'http://localhost/tienda/?oferta=1' });
	retryOpt.dataset.facet = 'oferta';
	retryOpt.dataset.slug = '1';
	retryPanel.querySelector = (sel) => (sel === '[data-role="apply"]' ? retryBtn : null);
	retryPanel.querySelectorAll = (sel) => {
		if (sel === '.motored-opt[data-facet]') return [retryOpt];
		if (sel === '.motored-opt.is-active') return retryOpt.classList.contains('is-active') ? [retryOpt] : [];
		return [];
	};
	currentPanel = retryPanel;
	vm.runInNewContext(source, context);
	retryOpt.dispatch('click', { preventDefault() {} });
	retryBtn.dispatch('click');
	await new Promise((r) => setTimeout(r, 15));
	assert.equal(errorEl.hidden, false);
	assert.equal(errorEl.textContent, 'No pudimos actualizar los filtros. Intentá de nuevo.');
	assert.ok(events.slice(beforeErr).some((e) => e.type === 'motored:filters-error'));

	// 6. Inline facet search filters options live (diacritic-insensitive) without firing fetch, and updates scroll shadow.
	const fetchCountBeforeSearch = fetchCalls.length;
	const liPirelli = makeNode('li');
	liPirelli.textContent = 'Pirelli (10)';
	liPirelli.querySelector = () => ({ textContent: 'Pirelli' });
	const liCamara = makeNode('li');
	liCamara.textContent = 'Cámara (4)';
	liCamara.querySelector = () => ({ textContent: 'Cámara' });
	const searchList = makeNode('ul', { class: 'motored-acc__list' });
	searchList.scrollHeight = 400;
	searchList.clientHeight = 240;
	searchList.scrollTop = 0;
	searchList.querySelectorAll = (sel) => (sel === ':scope > li' ? [liPirelli, liCamara] : []);
	const searchInput = makeNode('input', { 'data-role': 'facet-search' });
	searchInput.value = '';
	searchInput.closest = () => ({ querySelector: () => searchList });
	const searchPanel = makeNode('aside', { 'data-motored-filters': '' });
	searchPanel.dataset.baseUrl = 'http://localhost/tienda/';
	searchPanel.dataset.total = '14';
	searchPanel.dataset.activeCount = '0';
	searchPanel.querySelector = () => null;
	searchPanel.querySelectorAll = (sel) => {
		if (sel === '[data-role="facet-search"]') return [searchInput];
		if (sel === '.motored-acc__list') return [searchList];
		return [];
	};
	currentPanel = searchPanel;
	vm.runInNewContext(source, context);
	assert.equal(searchList.classList.contains('has-scroll-bottom'), true);
	assert.equal(searchList.classList.contains('has-scroll-top'), false);
	searchList.scrollTop = 100;
	searchList.dispatch('scroll');
	assert.equal(searchList.classList.contains('has-scroll-top'), true);
	assert.equal(searchList.classList.contains('has-scroll-bottom'), true);
	searchInput.value = 'camara';
	searchInput.dispatch('input');
	assert.equal(liCamara.hidden, false);
	assert.equal(liPirelli.hidden, true);
	assert.equal(fetchCalls.length, fetchCountBeforeSearch);

	// 7. Desktop (>=850px) hides .motored-filters__foot and [data-role="apply"] from layout and tab order,
	//    and directional kit-size controls filter immediately with Rear -> Front dependency.
	fetchShouldFail = false;
	const footEl = makeNode('div', { class: 'motored-filters__foot' });
	const desktopApply = makeNode('button', { 'data-role': 'apply' });
	desktopApply.removeAttribute = function (k) { delete this.attrs[k]; };
	const rearInput = makeNode('input', { 'data-role': 'kit-rear-input' });
	rearInput.value = '';
	rearInput.removeAttribute = function (k) { delete this.attrs[k]; };
	const rearClear = makeNode('button', { 'data-role': 'kit-rear-clear' });
	rearClear.hidden = true;
	const rearOpt160 = makeNode('li', { id: 'opt-160' });
	rearOpt160.dataset.size = '160/60-17';
	const rearOpt150 = makeNode('li', { id: 'opt-150' });
	rearOpt150.dataset.size = '150/70-17';
	const rearList = makeNode('ul', { 'data-role': 'kit-rear-list' });
	rearList.hidden = true;
	rearList.querySelectorAll = (sel) => (sel === 'li[data-size]' ? [rearOpt150, rearOpt160] : []);
	const rearEmpty = makeNode('p', { 'data-role': 'kit-rear-empty' });
	rearEmpty.hidden = true;
	const frontSelect = makeNode('select', { 'data-role': 'kit-front-select' });
	frontSelect.disabled = true;
	frontSelect.value = '';
	frontSelect.options = [];
	Object.defineProperty(frontSelect, 'innerHTML', {
		get() { return ''; },
		set(v) { if (v === '') frontSelect.options = []; },
	});
	frontSelect.appendChild = (o) => { frontSelect.options.push(o); };
	const kitBox = makeNode('div', { 'data-role': 'kit-sizes' });
	kitBox.dataset.kitPairs = JSON.stringify({
		'150/70-17': [{ size: '110/80-19', count: 3 }],
		'160/60-17': [{ size: '120/70-17', count: 5 }],
	});
	kitBox.querySelector = (sel) => {
		if (sel === '[data-role="kit-rear-input"]') return rearInput;
		if (sel === '[data-role="kit-rear-clear"]') return rearClear;
		if (sel === '[data-role="kit-rear-list"]') return rearList;
		if (sel === '[data-role="kit-rear-empty"]') return rearEmpty;
		if (sel === '[data-role="kit-front-select"]') return frontSelect;
		return null;
	};
	const desktopPanel = makeNode('aside', { 'data-motored-filters': '' });
	desktopPanel.dataset.baseUrl = 'http://localhost/categoria-producto/combos/';
	desktopPanel.dataset.total = '10';
	desktopPanel.dataset.activeCount = '0';
	desktopPanel.dataset.kitRear = '';
	desktopPanel.dataset.kitFront = '';
	desktopPanel.querySelector = (sel) => {
		if (sel === '.motored-filters__foot') return footEl;
		if (sel === '[data-role="apply"]') return desktopApply;
		if (sel === '[data-role="kit-sizes"]') return kitBox;
		return null;
	};
	desktopPanel.querySelectorAll = () => [];
	documentObj.createElement = (tag) => makeNode(tag);
	windowObj.matchMedia = () => ({ matches: true }); // Desktop viewport >= 850px.
	currentPanel = desktopPanel;
	const beforeDesktopFetch = fetchCalls.length;
	vm.runInNewContext(source, context);

	assert.equal(footEl.hidden, true);
	assert.equal(desktopApply.hidden, true);
	assert.equal(desktopApply.getAttribute('aria-hidden'), 'true');
	assert.equal(desktopApply.tabIndex, -1);

	// Picking rear 160/60-17 enables front with ONLY 120/70-17 and fetches kit_trasera immediately.
	rearList.dispatch('click', {
		target: { closest: () => rearOpt160 },
		preventDefault() {},
	});
	assert.equal(frontSelect.disabled, false);
	assert.deepEqual(frontSelect.options.map((o) => o.value), ['', '120/70-17']);
	assert.equal(fetchCalls.length, beforeDesktopFetch + 1);
	assert.match(fetchCalls[beforeDesktopFetch], /kit_trasera=160%2F60-17/);
	assert.doesNotMatch(fetchCalls[beforeDesktopFetch], /kit_delantera=/);

	// Picking front 120/70-17 fetches exact pair.
	frontSelect.value = '120/70-17';
	frontSelect.dispatch('change');
	assert.equal(fetchCalls.length, beforeDesktopFetch + 2);
	assert.match(fetchCalls[beforeDesktopFetch + 1], /kit_trasera=160%2F60-17/);
	assert.match(fetchCalls[beforeDesktopFetch + 1], /kit_delantera=120%2F70-17/);

	// Changing rear to 150/70-17 resets front and populates ONLY 110/80-19.
	rearList.dispatch('click', {
		target: { closest: () => rearOpt150 },
		preventDefault() {},
	});
	assert.equal(frontSelect.value, '');
	assert.deepEqual(frontSelect.options.map((o) => o.value), ['', '110/80-19']);
	assert.equal(fetchCalls.length, beforeDesktopFetch + 3);
	assert.match(fetchCalls[beforeDesktopFetch + 2], /kit_trasera=150%2F70-17/);
	assert.doesNotMatch(fetchCalls[beforeDesktopFetch + 2], /kit_delantera=/);

	// Clearing rear disables front and clears both params.
	rearClear.dispatch('click', { preventDefault() {} });
	assert.equal(frontSelect.disabled, true);
	assert.equal(fetchCalls.length, beforeDesktopFetch + 4);
	assert.doesNotMatch(fetchCalls[beforeDesktopFetch + 3], /kit_trasera=/);
	assert.doesNotMatch(fetchCalls[beforeDesktopFetch + 3], /kit_delantera=/);

	// Canonical sorting: button.motored-opt multi-values sort lexicographically and emit canonical parameter order.
	const optLoad72 = makeNode('button', { type: 'button', class: 'motored-opt' });
	optLoad72.dataset.facet = 'indice-carga';
	optLoad72.dataset.slug = '72';
	const optLoad62 = makeNode('button', { type: 'button', class: 'motored-opt is-active' });
	optLoad62.dataset.facet = 'indice-carga';
	optLoad62.dataset.slug = '62';
	const optRim18 = makeNode('button', { type: 'button', class: 'motored-opt is-active' });
	optRim18.dataset.facet = 'rodado';
	optRim18.dataset.slug = '18';

	const sortPanel = makeNode('aside', { 'data-motored-filters': '' });
	sortPanel.dataset.baseUrl = 'http://localhost/marca/metzeler/';
	sortPanel.dataset.total = '5';
	sortPanel.dataset.activeCount = '2';
	sortPanel.dataset.extra = JSON.stringify({ utm_source: 'ig', orderby: 'price' });
	sortPanel.querySelector = () => null;
	sortPanel.querySelectorAll = (sel) => {
		if (sel === '.motored-opt[data-facet]') return [optLoad72, optLoad62, optRim18];
		if (sel === '.motored-opt.is-active') return [optLoad72, optLoad62, optRim18].filter((el) => el.classList.contains('is-active'));
		return [];
	};
	currentPanel = sortPanel;
	const beforeSortFetch = fetchCalls.length;
	vm.runInNewContext(source, context);
	optLoad72.dispatch('click', { preventDefault() {} });
	assert.equal(fetchCalls.length, beforeSortFetch + 1);
	assert.equal(
		fetchCalls[beforeSortFetch],
		'http://localhost/marca/metzeler/?orderby=price&utm_source=ig&filter_rodado=18&query_type_rodado=or&filter_indice-carga=62%2C72&query_type_indice-carga=or'
	);

	// Exact FilterState::to_query_args() parity: extra -> moto+pos -> attrs -> brand -> oferta -> stock -> kit_medida -> kit_trasera/kit_delantera.
	const optPosRear = makeNode('button', { type: 'button', class: 'motored-opt is-active' });
	optPosRear.dataset.facet = 'pos';
	optPosRear.dataset.slug = 'rear';
	const optOffer = makeNode('a', { class: 'motored-opt is-active' });
	optOffer.dataset.facet = 'oferta';
	optOffer.dataset.slug = '1';
	const optStock = makeNode('a', { class: 'motored-opt is-active' });
	optStock.dataset.facet = 'stock';
	optStock.dataset.slug = '1';
	const optBrand = makeNode('a', { class: 'motored-opt is-active' });
	optBrand.dataset.facet = 'product_brand';
	optBrand.dataset.slug = 'pirelli';
	const optUsage = makeNode('button', { type: 'button', class: 'motored-opt' });
	optUsage.dataset.facet = 'uso';
	optUsage.dataset.slug = 'trail';
	const parityPanel = makeNode('aside', { 'data-motored-filters': '' });
	parityPanel.dataset.baseUrl = 'http://localhost/catalogo/';
	parityPanel.dataset.total = '3';
	parityPanel.dataset.activeCount = '5';
	parityPanel.dataset.extra = JSON.stringify({ orderby: 'price' });
	parityPanel.dataset.moto = 'honda-xr-250';
	parityPanel.dataset.pos = 'rear';
	parityPanel.dataset.kitRear = '160/60-17';
	parityPanel.dataset.kitFront = '120/70-17';
	parityPanel.querySelector = (sel) => (sel === '[data-facet="stock"]' ? optStock : (sel === '[data-facet="pos"]' ? optPosRear : null));
	parityPanel.querySelectorAll = (sel) => {
		const all = [optPosRear, optOffer, optStock, optBrand, optUsage];
		if (sel === '.motored-opt[data-facet]') return all;
		if (sel === '.motored-opt.is-active') return all.filter((el) => el.classList.contains('is-active'));
		return [];
	};
	currentPanel = parityPanel;
	const beforeParityFetch = fetchCalls.length;
	vm.runInNewContext(source, context);
	optUsage.dispatch('click', { preventDefault() {} });
	assert.equal(fetchCalls.length, beforeParityFetch + 1);
	assert.equal(
		fetchCalls[beforeParityFetch],
		'http://localhost/catalogo/?orderby=price&moto=honda-xr-250&pos=rear&filter_uso=trail&query_type_uso=or&product_brand=pirelli&oferta=1&stock=1&kit_trasera=160%2F60-17&kit_delantera=120%2F70-17'
	);
}

run().catch((err) => {
	console.error(err);
	process.exit(1);
});
