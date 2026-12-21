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

	// 3. Selecting a checkbox on mobile switches label to "Ver productos" (never shows stale count).
	optPirelli.dispatch('click', { preventDefault() {} });
	assert.equal(applyBtn.textContent, 'Ver productos');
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
}

run().catch((err) => {
	console.error(err);
	process.exit(1);
});
