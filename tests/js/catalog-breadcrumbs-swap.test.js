/** Verifies catalog-filters.js swaps [data-motored-swap="catalog-breadcrumbs"] on AJAX filter, clear and popstate. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/catalog-filters.js'), 'utf8');

function makeNode(tag, attrs = {}, html = '') {
	return {
		tag,
		attrs: { ...attrs },
		href: attrs.href || '',
		innerHTML: html,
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
		getBoundingClientRect() { return { top: 10 }; },
		scrollIntoView() {},
		querySelector() { return null; },
		querySelectorAll() { return []; },
		addEventListener() {},
		replaceWith(next) {
			if (this._onReplace) this._onReplace(next);
		},
		cloneNode() { return makeNode(this.tag, this.attrs, this.innerHTML); },
		matches(sel) { return sel.includes('clear') && this.className.includes('clear'); },
	};
}

async function run() {
	let currentBreadcrumb = makeNode('div', { 'data-motored-swap': 'catalog-breadcrumbs' }, '<nav>Inicio / <span aria-current="page">Tienda</span></nav>');
	const currentGrid = makeNode('div', { class: 'shop-container' }, '<div class="products">initial</div>');
	const filterPanel = makeNode('aside', { 'data-motored-filters': '' });
	const clearListeners = [];
	const clearLink = makeNode('a', { class: 'motored-filters__clear-all', href: 'http://localhost/tienda/' });
	clearLink.addEventListener = (type, fn) => { if (type === 'click') clearListeners.push(fn); };
	filterPanel.querySelectorAll = (sel) => (sel.includes('.motored-filters__clear-all') ? [clearLink] : []);

	const wireReplace = () => {
		currentBreadcrumb._onReplace = (next) => {
			currentBreadcrumb = next;
			wireReplace();
		};
	};
	wireReplace();

	const windowListeners = {};
	const historyCalls = [];
	const pages = {
		'http://localhost/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17': {
			title: 'Cubiertas 150/70-17 - Motored',
			breadcrumb: '<nav>Inicio / Tienda / <span aria-current="page">Cubiertas 150/70-17</span></nav>',
		},
		'http://localhost/tienda/': {
			title: 'Tienda - Motored',
			breadcrumb: '<nav>Inicio / <span aria-current="page">Tienda</span></nav>',
		},
	};

	const locationObj = { href: 'http://localhost/tienda/', origin: 'http://localhost' };

	function buildDoc(html) {
		const page = JSON.parse(html);
		const nextGrid = makeNode('div', { class: 'shop-container' }, '<div class="products">updated</div>');
		const nextBreadcrumb = makeNode('div', { 'data-motored-swap': 'catalog-breadcrumbs' }, page.breadcrumb);
		return {
			title: page.title,
			head: { querySelector: () => null, appendChild() {} },
			querySelector(sel) {
				if (sel.includes('.shop-container')) return nextGrid;
				if (sel === '[data-motored-swap="catalog-breadcrumbs"]') return nextBreadcrumb;
				return null;
			},
			querySelectorAll() { return []; },
		};
	}

	const documentObj = {
		title: 'Tienda - Motored',
		head: { querySelector: () => null, appendChild() {} },
		querySelector(sel) {
			if (sel.includes('.shop-container')) return currentGrid;
			if (sel === '.motored-compat-bar, .motored-garage-cta') return null;
			if (sel === '[data-motored-filters]') return filterPanel;
			return null;
		},
		querySelectorAll(sel) {
			if (sel === '[data-motored-filters]') return [filterPanel];
			if (sel === '[data-motored-swap]') return [currentBreadcrumb];
			return [];
		},
		addEventListener(type, fn) {
			if (type === 'click') this._click = fn;
		},
		dispatchEvent() {},
		importNode(node) { return node.cloneNode(true); },
	};

	const windowObj = {
		location: locationObj,
		history: {
			state: null,
			pushState(state, _title, url) {
				historyCalls.push({ kind: 'push', url });
				locationObj.href = url;
			},
			replaceState(state, _title, url) {
				historyCalls.push({ kind: 'replace', url });
				locationObj.href = url;
			},
		},
		fetch(url) {
			const page = pages[url];
			if (!page) return Promise.reject(new Error('Unexpected URL: ' + url));
			return Promise.resolve({
				ok: true,
				status: 200,
				redirected: false,
				url,
				text: () => Promise.resolve(JSON.stringify(page)),
			});
		},
		DOMParser: function () {
			this.parseFromString = (html) => buildDoc(html);
		},
		matchMedia: () => ({ matches: true }),
		addEventListener(type, fn) { windowListeners[type] = fn; },
	};

	vm.runInNewContext(source, {
		window: windowObj,
		document: documentObj,
		location: locationObj,
		DOMParser: windowObj.DOMParser,
		URL,
		URLSearchParams,
		CustomEvent: function (name, opts) { this.type = name; this.detail = opts && opts.detail; },
		Event: function (name) { this.type = name; },
		console,
	});

	// 1. Clicking a quick/AJAX link updates catalog-breadcrumbs and pushes history.
	const filterUrl = 'http://localhost/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17';
	documentObj._click({
		target: {
			closest: (sel) => (sel.includes('[data-motored-ajax]') ? {
				href: filterUrl,
				target: '',
				classList: { contains: () => false },
				closest: () => null,
				getAttribute: () => null,
			} : null),
		},
		defaultPrevented: false,
		button: 0,
		preventDefault() {},
	});
	await new Promise((r) => setTimeout(r, 20));
	assert.equal(currentBreadcrumb.innerHTML, pages[filterUrl].breadcrumb);
	assert.equal(documentObj.title, pages[filterUrl].title);
	assert.equal(historyCalls.at(-1).url, filterUrl);

	// 2. Clicking "clear all" restores Inicio / Tienda.
	assert.equal(clearListeners.length, 1);
	clearListeners[0]({ preventDefault() {} });
	await new Promise((r) => setTimeout(r, 20));
	assert.equal(currentBreadcrumb.innerHTML, pages['http://localhost/tienda/'].breadcrumb);
	assert.equal(historyCalls.at(-1).url, 'http://localhost/tienda/');

	// 3. Browser Back (popstate) restores the filtered breadcrumb without pushing history.
	locationObj.href = filterUrl;
	const beforePop = historyCalls.length;
	windowListeners.popstate();
	await new Promise((r) => setTimeout(r, 20));
	assert.equal(currentBreadcrumb.innerHTML, pages[filterUrl].breadcrumb);
	assert.equal(historyCalls.length, beforePop, 'popstate must not push a new history entry');

	console.log('Catalog breadcrumbs swap passed for AJAX apply, clear-all and popstate.');
}

run().catch((err) => {
	console.error(err);
	process.exit(1);
});
