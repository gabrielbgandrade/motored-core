/**
 * Full-screen tire finder (contract 2.0): any [data-motored-search-open] element opens #motored-finder.
 * Motorcycle tab: type a brand or model (GET /finder/bikes, debounced) > single year (the admin ranges, e.g. "2017+",
 * listed year by year; skipped when only one) > version (only when several cover that year) > front / rear / both / kit (counts from /compat/bike/{slug}) > summary with "Show tires" (?moto=…&pos=…, saved in
 * Mi Garage). Size tab: /filters/sizes (unit sizes + kit pairs) loads once and is filtered here > summary with the
 * catalog filter link; "120/80-18 + 90/90-21" lists only the kits made of exactly those sizes (?kit_medida=).
 * The last summary is kept in this browser and shown again when the finder reopens (a kept motorcycle that no longer
 * exists, HTTP 404, is forgotten and the first step shows). Text with no motorcycle or size match offers the tire
 * brands from the sizes payload (?product_brand=) before the whole-catalog search.
 * Loading: the dialog stylesheet (cfg.css) is injected on first intent (hover, focus, touch) or on idle and opening
 * waits for it (max 1.5 s) when it is not in yet. The public GET endpoints go without cookies; typing fires fewer
 * requests (size-looking text skips /finder/bikes, only identical requests reuse results, the
 * previous in-flight request is aborted). Analytics: finder_open, search_suggestion_select, moto_select, size_search
 * and search_no_results (a miss is reported once it stayed on screen 1.2 s, or when the finder closes or the visitor
 * leaves for the catalog search). Focus after a choice rests on the listbox (aria-activedescendant on list and field).
 * Without `<dialog>` support the trigger stays a plain product search form.
 * The home search cascade ([motored_buscador], catalog-search.js) opens the finder with its chosen motorcycle through
 * window.motoredFinderOpenBike(): brand / model / year chips, straight to the front / rear / kit step.
 */
(function () {
	'use strict';
	var C = window.motoredFinderCfg;
	if (!C) {
		return;
	}
	var memo = Object.create(null);
	var inlineHosts = [];
	var legacyOpen = null;

	function mount(dlg, inline) {
	var panel = inline && dlg.querySelector('[data-finder-panel]');
	var help = inline && dlg.querySelector('[data-finder-help]');
	var clearBtn = inline && dlg.querySelector('[data-finder-clear]');
	var fitRaf = 0;
	var lastSpace = -1;
	function syncClear() {
		if (clearBtn) { clearBtn.hidden = !input.value; }
	}
	var source = inline ? 'header' : 'finder';
	var T = C.i18n || {};
	var input = dlg.querySelector('[data-finder-input]');
	var fieldWrap = dlg.querySelector('[data-finder-field]');
	var phBox = dlg.querySelector('[data-finder-placeholder]');
	var form = dlg.querySelector('[data-finder-form]');
	var chipsBox = dlg.querySelector('[data-finder-chips]');
	var label = dlg.querySelector('[data-finder-label]');
	var list = dlg.querySelector('[data-finder-list]');

	var live = dlg.querySelector('[data-finder-live]');
	var tabs = Array.prototype.slice.call(dlg.querySelectorAll('[data-finder-tab]'));
	var STORE = 'motoredFinderLast';
	var tab = C.bikes ? 'moto' : 'size';
	var searchMode = '';
	var defaultPlaceholder = inline ? (input.getAttribute('placeholder') || input.placeholder || '') : '';
	var fieldLabel = inline && input.id && form ? form.querySelector('label[for="' + input.id + '"]') : null;
	var defaultFieldLabel = fieldLabel ? fieldLabel.textContent : '';
	var state = {};
	var rows = [];
	var active = -1;
	var seq = 0;
	var timer = 0;
	var sizesPromise = null;
	var sizes = null;
	var sizesInStockOnly = !!C.inStockOnly;
	var kits = [];
	var brands = []; // Tire brands { s, l, c } from the sizes payload (optional).
	var body = dlg.querySelector('[role="tabpanel"]');
	var pendingChoose = false; // Enter pressed while the list for the typed text was still loading.
	var bikeCtl = null; // AbortController of the in-flight /finder/bikes request.
	var bikeUrl = '';
	var bikeBusy = false;
	var productCtl = null; // AbortController of the in-flight /finder/products request.
	var productUrl = '';
	var productBusy = false;
	var activeBikeCache = Object.create(null); // In-memory browser cache per slug; never stored in public server cache.
	var activeBikeInFlight = Object.create(null);
	var kbd = false; // Last interaction was the keyboard (not a pointer).
	var cssPromise = null;
	var cssReady = inline || !C.css;
	var opening = false;
	var missTimer = 0;
	var miss = null; // The "no results" screen waiting to be reported.
	var missSeen = {};
	var I = C.intent || {};
	var noiseSet = {};
	(I.noise || []).forEach(function (w) {
		noiseSet[w] = true;
	});
	var chose = false; // Something was chosen since the finder opened (then closing is not an abandon).
	var wantUsage = ''; // Riding style typed with the motorcycle ("mixtas" = dual): preselected tire type of its summary.
	var lastList = null; // { text, n, intent } of the last reported list, for search_abandon.
	var BIKE_STYLES = { sport: 1, touring: 1, trail: 1, scooter: 1, custom: 1, motocross: 1 };

	function cleanStyle(s) {
		return Object.prototype.hasOwnProperty.call(BIKE_STYLES, s) ? s : 'sport';
	}

	if (fieldWrap && phBox) {
		fieldWrap.classList.add('has-wrap-placeholder');
	}
	if (inline) {
		input.setAttribute('role', 'combobox');
		input.setAttribute('aria-autocomplete', 'list');
		input.setAttribute('aria-expanded', 'false');
		input.setAttribute('aria-controls', list.id);
	} else {
		dlg.tabIndex = -1;
	}
	list.tabIndex = -1;

	// Keep the focused search session alive even when there is nothing to display.
	var inlineOpen = false;
	function isOpen() {
		return inline ? inlineOpen : dlg.open;
	}

	function isMobileViewport() {
		return !!(window.matchMedia && window.matchMedia('(max-width: 849px)').matches);
	}

	function normalizeSearchMode(which) {
		if (which === 'moto' && C.bikes) {
			return 'moto';
		}
		return which === 'size' ? 'size' : '';
	}

	var measureCtx = null;
	function textWidthPx(text) {
		var s = String(text || '');
		if (!s) {
			return 0;
		}
		if (!measureCtx && document.createElement) {
			var canvas = document.createElement('canvas');
			if (canvas && typeof canvas.getContext === 'function') {
				measureCtx = canvas.getContext('2d');
			}
		}
		if (measureCtx) {
			if (typeof window.getComputedStyle === 'function') {
				var cs = window.getComputedStyle(input);
				if (cs) {
					var font = cs.font || ((cs.fontWeight || '500') + ' ' + (cs.fontSize || '14px') + ' ' + (cs.fontFamily || 'sans-serif'));
					if (font.trim()) {
						measureCtx.font = font;
					}
				}
			}
			return measureCtx.measureText(s).width;
		}
		return s.length * 7.8;
	}

	function fitsInputPlaceholder(text) {
		var rawWidth = input.clientWidth || (input.getBoundingClientRect ? input.getBoundingClientRect().width : 0) || 0;
		if (!rawWidth) {
			return true;
		}
		var pad = 18;
		if (typeof window.getComputedStyle === 'function') {
			var cs = window.getComputedStyle(input);
			if (cs) {
				pad = (parseFloat(cs.paddingLeft) || 0) + (parseFloat(cs.paddingRight) || 0);
			}
		}
		var usable = Math.max(0, rawWidth - pad);
		return textWidthPx(text) + 8 <= usable;
	}

	function contextPlaceholder(mode) {
		var longText = '';
		var shortText = '';
		if (mode === 'moto') {
			longText = T.globalPlaceholderMoto || 'Escribí el modelo de tu moto. Ej.: Kawasaki Z400';
			shortText = T.globalPlaceholderMotoMobile || 'Escribí el modelo. Ej.: Z400';
		} else if (mode === 'size') {
			longText = T.globalPlaceholderSize || 'Escribí la medida de tu cubierta. Ej.: 110/70-17';
			shortText = T.globalPlaceholderSizeMobile || 'Escribí la medida. Ej.: 110/70-17';
		} else {
			return defaultPlaceholder;
		}
		if (isMobileViewport() || !fitsInputPlaceholder(longText)) {
			return shortText;
		}
		return longText;
	}

	function applySearchPlaceholder() {
		if (!inline) {
			return;
		}
		var ph = contextPlaceholder(searchMode);
		input.placeholder = ph;
		if (fieldLabel) {
			fieldLabel.textContent = searchMode ? ph : defaultFieldLabel;
		}
	}

	function setSearchMode(which) {
		if (!inline) {
			return;
		}
		searchMode = normalizeSearchMode(which);
		if (searchMode) {
			dlg.setAttribute('data-search-mode', searchMode);
		} else {
			dlg.removeAttribute('data-search-mode');
		}
		applySearchPlaceholder();
		document.dispatchEvent(new CustomEvent('motored:global-search-context', { detail: { root: dlg, mode: searchMode } }));
	}

	function navigate(url) {
		if (inline) {
			closeInline();
		}
		location.href = url;
	}

	/** Takes focus off the field (closes the phone keyboard) onto the list, or the dialog when there is no list. */
	function blurInput() {
		if (inline) {
			input.focus({ preventScroll: true });
			return;
		}
		input.blur();
		if (!isOpen()) {
			return;
		}
		var target = list.hidden ? dlg : list;
		if (document.activeElement !== target) {
			target.focus({ preventScroll: true });
		}
	}

	function syncField() {
		if (fieldWrap) {
			fieldWrap.classList.toggle('has-value', !!input.value);
		}
	}

	/* ---------- helpers ---------- */

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	/**
	 * Public GET endpoints only: no cookies, so page and edge caches are not bypassed by login cookies. Rejects with
	 * an Error carrying `.status` (HTTP code) for non-2xx answers. Failed (and aborted) requests are not memoized.
	 */
	function getJson(url, ctl) {
		if (!memo[url]) {
			var req = fetch(url, { credentials: 'omit', signal: ctl ? ctl.signal : undefined }).then(function (r) {
				if (!r.ok) {
					var err = new Error('HTTP ' + r.status);
					err.status = r.status;
					throw err;
				}
				return r.json();
			});
			memo[url] = req;
			req.catch(function () {
				if (memo[url] === req) {
					delete memo[url];
				}
			});
		}
		return memo[url];
	}

	/** /finder/bikes for the typed text; the previous in-flight request is aborted when a newer one starts. */
	function bikesJson(q) {
		var url = link(C.bikes, { q: q });
		if (memo[url]) {
			return memo[url];
		}
		if (bikeCtl && bikeBusy) {
			bikeCtl.abort();
			delete memo[bikeUrl];
		}
		bikeCtl = typeof AbortController === 'function' ? new AbortController() : null;
		bikeUrl = url;
		bikeBusy = true;
		var req = getJson(url, bikeCtl);
		var settled = function () {
			if (bikeUrl === url) {
				bikeBusy = false;
			}
		};
		req.then(settled, settled);
		return req;
	}

	/** /finder/products for the typed text; aborts the previous in-flight preview request. */
	function productsJson(q) {
		var url = link(C.products, { q: q });
		if (memo[url]) {
			return memo[url];
		}
		if (productCtl && productBusy) {
			productCtl.abort();
			delete memo[productUrl];
		}
		productCtl = typeof AbortController === 'function' ? new AbortController() : null;
		productUrl = url;
		productBusy = true;
		var req = getJson(url, productCtl);
		var settled = function () {
			if (productUrl === url) {
				productBusy = false;
			}
		};
		req.then(settled, settled);
		return req;
	}

	function isAbort(err) {
		return !!err && err.name === 'AbortError';
	}

	function link(base, params) {
		var url = new URL(base, location.href);
		Object.keys(params).forEach(function (k) {
			if (params[k] !== '' && params[k] !== null && params[k] !== undefined) {
				url.searchParams.set(k, params[k]);
			}
		});
		return url.href;
	}

	function tires(n, inStock) {
		if (inStock && T.tireOneInStock && T.tireManyInStock) {
			return n === 1 ? T.tireOneInStock : String(T.tireManyInStock).replace('%d', n);
		}
		return n === 1 ? T.tireOne : String(T.tireMany || '%d').replace('%d', n);
	}

	function kitsCount(n, inStock) {
		if (inStock && T.kitOneInStock && T.kitManyInStock) {
			return n === 1 ? T.kitOneInStock : String(T.kitManyInStock).replace('%d', n);
		}
		if (T.kitOne && T.kitMany) {
			return n === 1 ? T.kitOne : String(T.kitMany).replace('%d', n);
		}
		return tires(n, inStock);
	}

	function bikeOemSize(p, axle) {
		if (!p || typeof p !== 'object') {
			return '';
		}
		var oemKey = axle === 'front' ? 'f' : 'r';
		if (p.oem && p.oem[oemKey]) {
			return String(p.oem[oemKey]).trim();
		}
		var map = p[axle];
		if (map && typeof map === 'object') {
			var keys = Object.keys(map);
			for (var i = 0; i < keys.length; i++) {
				if (map[keys[i]] && map[keys[i]].t === 'oem') {
					return String(keys[i]).trim();
				}
			}
		}
		return '';
	}

	function bikePositionMeta(key, total, inStockCounts) {
		var hasStock = !!(
			inStockCounts &&
			typeof inStockCounts === 'object' &&
			typeof inStockCounts[key] === 'number' &&
			isFinite(inStockCounts[key]) &&
			inStockCounts[key] >= 0
		);
		if (hasStock) {
			var stockN = Math.min(total, Math.floor(inStockCounts[key]));
			if (stockN > 0) {
				return key === 'kit' ? kitsCount(stockN, true) : tires(stockN, true);
			}
			var base = key === 'kit' ? kitsCount(total, false) : tires(total, false);
			return T.outOfStock ? base + ' · ' + T.outOfStock : base;
		}
		// Unknown stock breakdown: never label total compatible items as "in stock".
		return key === 'kit' ? kitsCount(total, false) : tires(total, false);
	}

	function bikePositionOptions(p, opts) {
		opts = opts || {};
		var c = (p && p.counts) || {};
		var sc = (p && p.inStockCounts) || null;
		var uc = (p && p.usageCounts) || {};
		var fSize = bikeOemSize(p, 'front');
		var rSize = bikeOemSize(p, 'rear');
		var out = [];
		['front', 'rear', 'kit'].forEach(function (key) {
			var n = parseInt(c[key], 10) || 0;
			if (!n || !p || !p.slug) {
				return;
			}
			var label = posName(key);
			if (key === 'front' && fSize) {
				label += ' · ' + fSize;
			} else if (key === 'rear' && rSize) {
				label += ' · ' + rSize;
			} else if (key === 'kit' && fSize && rSize) {
				label += ' · ' + fSize + ' + ' + rSize;
			}
			var usage = opts.useUsage && wantUsage && uc[wantUsage] && uc[wantUsage][key] > 0 ? wantUsage : '';
			var params = { moto: p.slug, pos: key };
			if (usage) {
				params['filter_' + C.attrs.u] = ((C.usageSlugs || {})[usage] || []).join(',');
				params['query_type_' + C.attrs.u] = 'or';
			}
			var href = link(C.shop, params);
			var row = {
				main: label,
				meta: bikePositionMeta(key, n, sc),
				pos: key,
				act: function () {
					if (opts.initial) {
						picked('bike_size', label);
						goMotoForBike(p, key, '');
					} else {
						goMoto(key, usage);
					}
				},
			};
			if (opts.initial) {
				row.url = href;
			}
			out.push(row);
		});
		if (opts.initial && !out.length && p && p.pageUrl && T.bikePage) {
			out.push({
				main: T.bikePage,
				url: p.pageUrl,
				cls: 'is-bike-page',
				act: function () {
					picked('bike_page', p.label || p.slug || '');
					navigate(p.pageUrl);
				},
			});
		}
		return out;
	}

	/** Search terms for analytics: no URLs, e-mails or phone-like numbers. */
	function term(raw) {
		var t = String(raw || '').replace(/\s+/g, ' ').trim();
		if (t.length < 2 || t.length > 60 || /[\u0000-\u001f\u007f<>@]|:\/\/|\bwww\.|^[=+\-@]|\d{7,}|(?:\d[\s._()+-]*){8,}/i.test(t)) {
			return '';
		}
		return t.toLowerCase();
	}

	/** Whether typed text is valid to query the public finder endpoints (allows kit pairs, glued sizes and SKUs). */
	function canQuery(raw) {
		var t = String(raw || '').replace(/\s+/g, ' ').trim();
		return t.length >= 2 && t.length <= 80 && !/[\u0000-\u001f\u007f<>@]|:\/\/|\bwww\./i.test(t);
	}

	function track(name, data) {
		document.dispatchEvent(new CustomEvent('motored-analytics', { detail: { name: name, data: data } }));
		if (C.events && Array.isArray(window.dataLayer)) {
			var ev = { event: 'motored_' + name };
			Object.keys(data).forEach(function (k) {
				ev[k] = data[k];
			});
			window.dataLayer.push(ev);
		}
	}

	function picked(type, value) {
		var data = { type: type, source: source };
		var typed = term(input.value);
		var usage = intentOf(input.value).usage;
		chose = true;
		if (value) {
			data.value = String(value);
		}
		if (typed) {
			data.search_term = typed;
		}
		if (usage) {
			data.usage = usage;
		}
		track('search_suggestion_select', data);
	}

	/* ---------- search analytics: a list is reported once it stayed on screen, once per (event, tab, term) ---------- */

	function flushMiss() {
		clearTimeout(missTimer);
		var m = miss;
		miss = null;
		if (m && !missSeen[m.key]) {
			missSeen[m.key] = true;
			track(m.name, m.data);
		}
	}

	function cancelMiss() {
		clearTimeout(missTimer);
		miss = null;
	}

	/**
	 * A list for this tab and text is on screen; reported after 1200 ms without further input. `search` carries what
	 * was understood (search_intent: moto, size, kit, brand, usage; usage: dual or knobby) and how many options
	 * showed; `search_no_results` the text nothing answered. The customer's own text is sent (term() scrubs it).
	 */
	function report(name, forTab, text, n, extra) {
		var t = term(text);
		cancelMiss();
		if (!t) {
			return;
		}
		var data = { source: source, search_term: t, tab: forTab };
		Object.keys(extra || {}).forEach(function (k) {
			if (extra[k] !== '' && extra[k] !== undefined && extra[k] !== null) {
				data[k] = extra[k];
			}
		});
		if (name === 'search') {
			data.results_count = n;
		}
		lastList = { text: t, n: n, intent: data.search_intent || '' };
		var key = name + '|' + forTab + '|' + t;
		if (missSeen[key]) {
			return;
		}
		miss = { key: key, name: name, data: data };
		if (!inline) { missTimer = setTimeout(flushMiss, 1200); }
	}

	/** Nothing found for this tab and text. */
	function missPending(forTab, text, extra) {
		report('search_no_results', forTab, text, 0, extra);
	}

	/** n options found for this tab and text. */
	function hitPending(forTab, text, n, extra) {
		report('search', forTab, text, n, extra);
	}

	/* ---------- the dialog stylesheet, fetched on first intent ---------- */

	function ensureCss() {
		if (!cssPromise) {
			cssPromise = new Promise(function (resolve) {
				var done = function () {
					cssReady = true;
					resolve();
				};
				if (!C.css || document.getElementById('motored-finder-css')) {
					done();
					return;
				}
				var sheet = document.createElement('link');
				sheet.rel = 'stylesheet';
				sheet.id = 'motored-finder-css';
				sheet.href = C.css;
				sheet.onload = done;
				sheet.onerror = done;
				document.head.appendChild(sheet);
			});
		}
		return cssPromise;
	}

	function busy(on) {
		dlg.classList.toggle('is-loading', !!on);
		list.setAttribute('aria-busy', on ? 'true' : 'false');
	}

	/* ---------- the last search, kept in this browser ---------- */

	function save(data) {
		try {
			localStorage.setItem(STORE, JSON.stringify(data));
		} catch (e) {}
	}

	function saved() {
		try {
			var d = JSON.parse(localStorage.getItem(STORE) || 'null');
			return d && typeof d === 'object' && d.kind ? d : null;
		} catch (e) {
			return null;
		}
	}

	function forget() {
		try {
			localStorage.removeItem(STORE);
		} catch (e) {}
	}

	function activeGarage() {
		var g = window.Motored && window.Motored.garage;
		return g && typeof g.active === 'function' ? g.active() : null;
	}

	function garageBikes() {
		var g = window.Motored && window.Motored.garage;
		var act = activeGarage();
		var actSlug = act && act.slug ? act.slug : '';
		var rawBikes = g && typeof g.bikes === 'function' ? g.bikes() : act ? [act] : [];
		var clean = (Array.isArray(rawBikes) ? rawBikes : []).filter(function (b) {
			return b && b.slug;
		});
		var ordered = [];
		clean.forEach(function (b) {
			if (b.slug === actSlug) {
				ordered.unshift({ slug: b.slug, label: String(b.label || b.slug), style: cleanStyle(b.style), active: true });
			} else {
				ordered.push({ slug: b.slug, label: String(b.label || b.slug), style: cleanStyle(b.style), active: false });
			}
		});
		return ordered;
	}

	function recentInfo(s) {
		if (!s || !s.kind) {
			return null;
		}
		if (s.kind === 'moto') {
			if (!C.bikes) {
				return null;
			}
			var slug = s.slug || (s.version && s.version.slug) || (s.garage && s.garage.slug) || '';
			var modelLabel = s.model && typeof s.model === 'object' ? (String(s.model.brand || '') + ' ' + String(s.model.model || '')).trim() : '';
			var lbl = s.label || (s.garage && s.garage.label) || modelLabel;
			if (!slug || !lbl) {
				return null;
			}
			var posLabel = s.pos ? posName(s.pos) : '';
			return { prefix: T.moto, value: lbl + (posLabel ? ' · ' + posLabel : ''), kind: 'moto' };
		}
		if (s.kind === 'size' && s.l && String(s.l).trim()) {
			return { prefix: T.size, value: String(s.l).trim(), kind: 'size' };
		}
		if (s.kind === 'kit' && (s.l || s.k) && String(s.l || s.k).trim()) {
			return { prefix: T.kit, value: String(s.l || s.k).trim(), kind: 'kit' };
		}
		if (s.kind === 'rim' && s.r && String(s.r).trim()) {
			return { prefix: T.rim, value: String(s.r).trim(), kind: 'rim' };
		}
		return null;
	}

	/** Updates an open finder in real time when Mi Garage changes. */
	function syncGarage() {
		if (!isOpen() || (!inline && tab !== 'moto')) {
			return;
		}
		var bikes = garageBikes();
		if (state.garage) {
			var found = bikes.filter(function (b) {
				return b.slug === state.garage.slug;
			})[0] || null;
			if (!found) {
				input.value = '';
				restart();
			} else if (found.label !== state.garage.label) {
				state.garage = found;
				renderChips();
			}
			return;
		}
		if (!state.model) {
			renderChips();
			var raw = input.value.trim();
			if (inline && !raw) {
				globalList();
				return;
			}
			var it = intentOf(raw);
			var q = it.bike || (it.usage || it.tube ? '' : raw);
			if (q.length < 2 && !it.usage) {
				refresh();
			}
		}
	}

	/* ---------- list, label, chips ---------- */

	function setLabel(text, isGuide) {
		label.textContent = text || '';
		label.hidden = !text;
		label.classList.toggle('is-guide', !!(text && isGuide));
		// The list is named by its visible label, or by a fixed name when there is none.
		if (text) {
			list.removeAttribute('aria-label');
			list.setAttribute('aria-labelledby', label.id);
		} else {
			list.removeAttribute('aria-labelledby');
			list.setAttribute('aria-label', T.options || '');
		}
	}

	/** The active option is announced from whichever element holds focus: the field or the list. */
	function setActive(id) {
		[input, list].forEach(function (node) {
			if (id) {
				node.setAttribute('aria-activedescendant', id);
			} else {
				node.removeAttribute('aria-activedescendant');
			}
		});
	}

	function highlight(i) {
		active = i;
		Array.prototype.forEach.call(inline ? list.querySelectorAll('[role=option]') : list.children, function (li, n) {
			var on = n === i;
			li.classList.toggle('is-active', on);
			li.setAttribute('aria-selected', on ? 'true' : 'false');
			if (on) {
				setActive(li.id);
				li.scrollIntoView({ block: 'nearest' });
			}
		});
		if (i < 0) {
			setActive('');
		}
	}

	function appendMatched(node, text) {
		text = String(text);
		if (!text) {
			return;
		}
		if (!inline || state.model || state.garage || !input.value.trim()) {
			node.appendChild(document.createTextNode(text));
			return;
		}
		var words = plain(input.value).match(/[a-z0-9]+/g) || [];
		var pattern = words.sort(function (a, b) { return b.length - a.length; }).join('|');
		if (!pattern) {
			node.appendChild(document.createTextNode(text));
			return;
		}
		var match = new RegExp(pattern, 'gi');
		var clean = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
		var at = 0;
		var hit;
		while ((hit = match.exec(clean))) {
			if (hit.index > at) {
				node.appendChild(document.createTextNode(text.slice(at, hit.index)));
			}
			at = hit.index + hit[0].length;
			node.appendChild(el('strong', '', text.slice(hit.index, at)));
		}
		if (at < text.length) {
			node.appendChild(document.createTextNode(text.slice(at)));
		}
	}

	function optionText(cls, text) {
		var node = el('span', cls);
		// Permit line breaks between tires while keeping each metric designation together.
		if (inline && /\d\/\d/.test(text)) {
			String(text).split(/(\d{2,3}\/\d{2,3}(?:ZR|VR|R|B|D|-)?\d{1,2})/i).forEach(function (part, index) {
				if (!part) {
					return;
				}
				var target = index % 2 ? node.appendChild(el('span', 'motored-search__measure')) : node;
				appendMatched(target, part);
			});
		} else {
			appendMatched(node, text);
		}
		return node;
	}

	function garageRemoveButton(bike) {
		var button = el('button', 'motored-search__garage-remove', '×');
		button.type = 'button';
		button.setAttribute('aria-label', String(T.removeGarage || T.remove || '%s').replace('%s', bike.label));
		button.addEventListener('click', async function (event) {
			event.stopPropagation();
			if (button.disabled) { return; }
			button.disabled = true;
			button.setAttribute('aria-busy', 'true');
			// The garage event can replace this row before the request settles.
			input.focus({ preventScroll: true });
			var removed = false;
			try {
				removed = await window.motoredGarageRemove(bike.slug);
			} catch (e) {
				// Handle rejected requests like a rolled-back removal.
			}
			if (!isOpen() || input.value.trim() || state.model || state.garage) { return; }
			// Avoid invalidating the new active bike request started by motored:garage.
			if (list.contains(button)) { syncGarage(); }
			if (!removed) {
				setLabel(T.error);
				live.textContent = T.error;
			}
		});
		return button;
	}

	/** Options: { main, rest, meta, cls, search, act }. grid: short options (years) as a grid of buttons. */
	function setOptions(opts, grid) {
		var clean = (opts || []).filter(function (o) {
			return o && o.main !== undefined && o.main !== null && String(o.main).trim() !== '';
		});
		rows = clean;
		active = -1;
		list.textContent = '';
		list.classList.toggle('is-grid', !!grid);
		var group;
		var groupLabel;
		clean.forEach(function (o, i) {
			var li = el('li', 'motored-finder__option' + (o.cls ? ' ' + o.cls : ''));
			var content = li;
			if (o.garageBike) {
				li.setAttribute('role', 'presentation');
				content = el('span', 'motored-search__garage-pick');
				li.appendChild(content);
				li.appendChild(garageRemoveButton(o.garageBike));
			} else if (o.url) {
				li.setAttribute('role', 'presentation');
				content = el('a', 'motored-search__option-link');
				content.href = o.url;
				content.tabIndex = -1;
				li.appendChild(content);
			}
			content.id = inline ? list.id + '-o' + i : 'motored-finder-o' + i;
			content.setAttribute('role', 'option');
			content.setAttribute('aria-selected', 'false');
			if (o.main) {
				content.appendChild(optionText('motored-finder__main', o.main));
			}
			if (o.rest) {
				content.appendChild(optionText('motored-finder__rest', o.rest));
			}
			if (o.meta) {
				content.appendChild(el('span', 'motored-finder__meta', o.meta));
			}
			li.addEventListener('click', function (event) {
				if (o.url && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)) {
					return;
				}
				if (o.url) { event.preventDefault(); }
				o.act();
			});
			if (o.group && groupLabel !== o.group) {
				groupLabel = o.group;
				var section = el('li', 'motored-search__group');
				section.setAttribute('role', 'presentation');
				var heading = el('span', 'motored-search__group-title', o.group);
				heading.id = content.id + '-group';
				section.appendChild(heading);
				group = el('ul');
				group.setAttribute('role', 'group');
				group.setAttribute('aria-labelledby', heading.id);
				section.appendChild(group);
				list.appendChild(section);
			}
			(o.group ? group : list).appendChild(li);
		});
		list.hidden = !clean.length;
		list.scrollTop = 0;
		if (inline) { panel.scrollTop = 0; }
		input.setAttribute('aria-expanded', (inline ? !panel.hidden : clean.length) ? 'true' : 'false');
		setActive('');
		live.textContent = clean.length === 1 && T.oneResult ? T.oneResult : String(T.results || '').replace('%d', clean.length);
		if (!clean.length) { live.textContent = inline ? label.textContent : ''; }
		// Focus left on the dialog (phone keyboard closed after a choice): move it to the list so screen readers follow.
		var at = document.activeElement;
		if (!inline && clean.length && isOpen() && (at === dlg || at === document.body || at === list)) {
			if (at !== list) {
				list.focus({ preventScroll: true });
			}
			if (kbd) {
				highlight(0);
			}
		}
	}

	function chip(name, value, onRemove) {
		var b = el('button', 'motored-finder__chip');
		b.type = 'button';
		b.appendChild(el('span', 'motored-finder__chip-name', name + ':'));
		b.appendChild(el('strong', 'motored-finder__chip-value', value));
		if (onRemove) {
			b.setAttribute('aria-label', String(T.remove || '%s').replace('%s', name + ': ' + value));
			b.appendChild(el('span', 'motored-finder__chip-x', '×')).setAttribute('aria-hidden', 'true');
			b.addEventListener('click', onRemove);
		} else {
			b.disabled = true;
		}
		chipsBox.appendChild(b);
	}

	function garageChip(bike, container) {
		var wrap = el('span', 'motored-finder__chip motored-finder__chip--garage' + (bike.active ? ' is-active' : ''));
		wrap.setAttribute('data-garage-slug', bike.slug);
		wrap.setAttribute('data-bike-style', bike.style);

		var pick = el('button', 'motored-finder__chip-pick');
		pick.type = 'button';
		var icon = el('span', 'motored-finder__chip-icon');
		icon.setAttribute('aria-hidden', 'true');
		pick.appendChild(icon);
		pick.appendChild(el('strong', 'motored-finder__chip-value', bike.label));
		pick.addEventListener('click', function () {
			picked('garage', bike.label);
			wantUsage = intentOf(input.value).usage;
			state = { garage: bike };
			pickVersion({ slug: bike.slug, years: '', variant: '' });
		});

		var rem = el('button', 'motored-finder__chip-remove');
		rem.type = 'button';
		rem.setAttribute('aria-label', String(T.removeGarage || T.remove || '%s').replace('%s', bike.label));
		rem.appendChild(el('span', 'motored-finder__chip-x', '×')).setAttribute('aria-hidden', 'true');
		rem.addEventListener('click', function (e) {
			if (e && typeof e.stopPropagation === 'function') {
				e.stopPropagation();
			}
			rem.disabled = true;
			if (typeof window.motoredGarageRemove === 'function') {
				window.motoredGarageRemove(bike.slug);
			}
			var nextTarget =
				chipsBox.querySelector('.motored-finder__chip-group--garage .motored-finder__chip-pick') ||
				chipsBox.querySelector('.motored-finder__chip-pick');
			if (nextTarget && typeof nextTarget.focus === 'function') {
				nextTarget.focus();
			} else {
				input.focus();
			}
		});

		wrap.appendChild(pick);
		wrap.appendChild(rem);
		container.appendChild(wrap);
	}

	function recentChip(last, info, container) {
		var wrap = el('span', 'motored-finder__chip motored-finder__chip--recent');

		var pick = el('button', 'motored-finder__chip-pick');
		pick.type = 'button';
		if (info.kind !== 'moto' && info.prefix) {
			pick.appendChild(el('span', 'motored-finder__chip-name', info.prefix + ':'));
		}
		pick.appendChild(el('span', 'motored-finder__chip-value', info.value));
		pick.addEventListener('click', function () {
			restore(last);
		});

		var rem = el('button', 'motored-finder__chip-remove');
		rem.type = 'button';
		var ariaText = info.kind !== 'moto' && info.prefix ? info.prefix + ': ' + info.value : info.value;
		rem.setAttribute('aria-label', String(T.clearLast || T.remove || '%s').replace('%s', ariaText));
		rem.appendChild(el('span', 'motored-finder__chip-x', '×')).setAttribute('aria-hidden', 'true');
		rem.addEventListener('click', function (e) {
			if (e && typeof e.stopPropagation === 'function') {
				e.stopPropagation();
			}
			forget();
			renderChips();
			if (tab === 'moto' && !input.value.trim()) {
				motoList();
			}
			input.focus();
		});

		wrap.appendChild(pick);
		wrap.appendChild(rem);
		container.appendChild(wrap);
	}

	function renderChips() {
		var keepFocus = isOpen() && typeof chipsBox.contains === 'function' && chipsBox.contains(document.activeElement);
		chipsBox.textContent = '';
		chipsBox.classList.toggle('motored-finder__chips--grouped', false);
		var m = state.model;
		if (tab === 'moto' && m) {
			chip(T.brand, m.brand, function () {
				input.value = '';
				restart();
			});
			chip(T.model, m.model, function () {
				input.value = m.brand;
				restart();
			});
			// No "Year: All" chip while the year is still to choose: it read as if choosing were optional.
			if (state.version || state.year) {
				var yearText = state.version ? state.version.years + (state.version.variant ? ' ' + state.version.variant : '') : state.year;
				chip(T.year, yearText, hasChoice(m) ? function () {
					pickModel(m);
				} : null);
			}
		} else if (tab === 'moto' && state.garage) {
			chip(T.moto, state.garage.label, function () {
				input.value = '';
				restart();
			});
		} else if (!inline && !state.model && !state.garage && !input.value.trim()) {
			var bikes = tab === 'moto' ? garageBikes() : [];
			var last = saved();
			var rInfo = recentInfo(last);
			if (tab === 'size' && rInfo && rInfo.kind === 'moto') {
				rInfo = null;
			}
			if (bikes.length || rInfo) {
				chipsBox.classList.toggle('motored-finder__chips--grouped', true);
				if (tab === 'moto' && bikes.length) {
					var grp = el('div', 'motored-finder__chip-group motored-finder__chip-group--garage');
					grp.appendChild(el('p', 'motored-finder__chip-heading', T.myGarage || 'Mi Garage'));
					var row = el('div', 'motored-finder__chip-row');
					bikes.forEach(function (bike) {
						garageChip(bike, row);
					});
					grp.appendChild(row);
					chipsBox.appendChild(grp);
				}
				if (rInfo) {
					var rGrp = el('div', 'motored-finder__chip-group motored-finder__chip-group--recent');
					rGrp.appendChild(el('p', 'motored-finder__chip-heading', T.lastSearch || 'Última búsqueda'));
					var rRow = el('div', 'motored-finder__chip-row');
					recentChip(last, rInfo, rRow);
					rGrp.appendChild(rRow);
					chipsBox.appendChild(rGrp);
				}
			}
		}
		chipsBox.hidden = !chipsBox.children.length;
		if (keepFocus) {
			var nextTarget =
				chipsBox.querySelector('.motored-finder__chip-group--garage .motored-finder__chip-pick') ||
				chipsBox.querySelector('.motored-finder__chip-pick');
			if (nextTarget && typeof nextTarget.focus === 'function') {
				nextTarget.focus();
			} else {
				input.focus();
			}
		}
	}

	/** Back to the first step of the active tab, keeping the typed text. */
	function restart() {
		state = {};
		wantUsage = '';
		seq++;
		clearTimeout(timer);
		syncField();
		renderChips();
		refresh();
		input.focus();
	}

	/* ---------- tabs ---------- */

	function setTab(name) {
		tab = name;
		tabs.forEach(function (b) {
			var on = b.getAttribute('data-finder-tab') === name;
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-selected', on ? 'true' : 'false');
			b.tabIndex = on ? 0 : -1;
			if (on && body && b.id) {
				body.setAttribute('aria-labelledby', b.id);
			}
		});
		var ph = input.getAttribute(name === 'moto' ? 'data-moto' : 'data-size') || '';
		if (!inline) { input.placeholder = ph; }
		if (phBox) {
			phBox.textContent = ph;
		}
		dlg.setAttribute('data-tab', name);
	}

	tabs.forEach(function (b, i) {
		b.addEventListener('click', function () {
			flushMiss();
			var nextTab = b.getAttribute('data-finder-tab');
			if (nextTab !== tab) {
				input.value = '';
			}
			setTab(nextTab);
			restart();
		});
		b.addEventListener('keydown', function (e) {
			var next = e.key === 'ArrowRight' ? tabs[(i + 1) % tabs.length] : e.key === 'ArrowLeft' ? tabs[(i - 1 + tabs.length) % tabs.length] : null;
			if (next) {
				e.preventDefault();
				next.focus();
				next.click();
				next.focus();
			}
		});
	});

	/* ---------- refresh (the list for the current text) ---------- */

	function refresh() {
		cancelMiss();
		if (inline) {
			globalList();
		} else if (tab === 'moto') {
			motoList();
		} else {
			sizeList();
		}
	}

	function addGroup(rows, group, options, limit) {
		if (!group) {
			return;
		}
		var seen = {};
		var added = 0;
		(options || []).forEach(function (option) {
			if (added >= limit || !option || option.main === undefined || option.main === null) {
				return;
			}
			var labelKey = String(option.main).trim();
			if (!labelKey) {
				return;
			}
			var dedupeKey = (option.url || '') + '|' + labelKey.toLowerCase() + '|' + String(option.rest || '').trim().toLowerCase();
			if (seen[dedupeKey]) {
				return;
			}
			seen[dedupeKey] = true;
			option.group = group;
			rows.push(option);
			added++;
		});
	}

	function initialOptions() {
		var options = [];
		var bikes = C.bikes ? garageBikes() : [];
		var active = bikes.filter(function (b) { return b.active; })[0] || null;
		var last = saved();
		var info = recentInfo(last);
		var lastSlug = last ? (last.slug || (last.version && last.version.slug) || (last.garage && last.garage.slug) || '') : '';

		if (searchMode === 'moto') {
			if (bikes.length) {
				addGroup(options, T.myGarage, bikes.map(function (bike) {
					return {
						main: bike.label,
						garageBike: bike,
						cls: bike.active ? 'is-garage-active' : 'is-garage',
						act: function () {
							picked('garage', bike.label);
							setTab('moto');
							state = { garage: bike };
							pickVersion({ slug: bike.slug, years: '', variant: '' });
						},
					};
				}), 5);
			}
			if (info && info.kind === 'moto') {
				var dupMoto = bikes.some(function (b) { return b.slug === lastSlug; });
				if (!dupMoto) {
					addGroup(options, T.globalRecent, [{
						main: info.value,
						act: function () {
							picked('recent', info.value);
							restore(last);
						},
					}], 1);
				}
			}
			var motoGuide = options.length ? '' : (T.globalMotoEmpty || 'Escribí la marca o el modelo de tu moto y elegilo de la lista.');
			setLabel(motoGuide, !options.length);
			panel.hidden = false;
			setOptions(options);
			return;
		}

		if (searchMode === 'size') {
			if (info && (info.kind === 'size' || info.kind === 'kit' || info.kind === 'rim')) {
				addGroup(options, T.globalRecent, [{
					main: info.value,
					act: function () {
						picked('recent', info.value);
						restore(last);
					},
				}], 1);
			}
			if (active && activeBikeCache[active.slug] && activeBikeCache[active.slug].slug === active.slug) {
				var sizeBikeRows = bikePositionOptions(activeBikeCache[active.slug], { initial: true });
				addGroup(options, T.globalBikeSizes || T.myGarage, sizeBikeRows, 4);
			}
			setLabel(T.globalSizeGuide || '110/70-17: ancho 110 mm · perfil 70 % · rodado 17″', true);
			panel.hidden = false;
			setOptions(options);
			return;
		}

		if (bikes.length) {
			addGroup(options, T.myGarage, bikes.map(function (bike) {
				return {
					main: bike.label,
					garageBike: bike,
					cls: bike.active ? 'is-garage-active' : 'is-garage',
					act: function () {
						picked('garage', bike.label);
						setTab('moto');
						state = { garage: bike };
						pickVersion({ slug: bike.slug, years: '', variant: '' });
					},
				};
			}), 5);
		}
		var bikeSizeRows = [];
		if (active && activeBikeCache[active.slug] && activeBikeCache[active.slug].slug === active.slug) {
			bikeSizeRows = bikePositionOptions(activeBikeCache[active.slug], { initial: true });
			addGroup(options, T.globalBikeSizes || T.myGarage, bikeSizeRows, 4);
		}
		if (info) {
			var dupGarage = info.kind === 'moto' && bikes.some(function (b) { return b.slug === last.slug; }) && !last.pos;
			var dupBikeSize = info.kind === 'moto' && active && last.slug === active.slug && last.pos && bikeSizeRows.some(function (r) { return r.pos === last.pos; });
			if (!dupGarage && !dupBikeSize) {
				addGroup(options, T.globalRecent, [{
					main: info.value,
					act: function () {
						picked('recent', info.value);
						restore(last);
					},
				}], 1);
			}
		}
		setLabel('');
		panel.hidden = !options.length;
		setOptions(options);
	}

	function catalogOptions(items, kind, consultedBike) {
		return (items || []).filter(function (item) {
			return item.label && item.url;
		}).map(function (item) {
			var url = new URL(item.url, location.href);
			if (kind === 'suggestion') {
				url.searchParams.set('motored_search_source', source);
			}
			var option = {
				main: item.label,
				url: url.href,
				meta: item.meta,
				act: function () {
					if (kind === 'product') {
						try {
							if (consultedBike && consultedBike.slug) {
								sessionStorage.setItem('motored_consulted_bike_v1', JSON.stringify({ slug: String(consultedBike.slug), label: String(consultedBike.label || consultedBike.slug), ts: Date.now() }));
							} else {
								sessionStorage.removeItem('motored_consulted_bike_v1');
							}
						} catch (e) {}
					}
					picked(kind, item.label);
					navigate(url.href);
				},
			};
			if (item.in_stock === false) {
				option.cls = 'is-out-of-stock';
			}
			return option;
		});
	}

	function ensureActiveBike(mine) {
		if (!C.bikes || !C.bike || searchMode === 'moto') {
			return;
		}
		var active = activeGarage();
		if (!active || !active.slug) {
			return;
		}
		var slug = active.slug;
		if (activeBikeCache[slug] || activeBikeInFlight[slug]) {
			return;
		}
		activeBikeInFlight[slug] = true;
		getJson(C.bike + encodeURIComponent(slug))
			.then(function (p) {
				delete activeBikeInFlight[slug];
				if (p && p.slug) {
					activeBikeCache[slug] = p;
				}
				var current = activeGarage();
				if (mine === seq && !input.value.trim() && !state.model && !state.garage && current && current.slug === slug) {
					initialOptions();
				}
			})
			.catch(function () {
				delete activeBikeInFlight[slug];
			});
	}

	function globalList() {
		panel.hidden = false;
		var raw = input.value.trim();
		var mine = ++seq;
		clearTimeout(timer);
		help.hidden = true;
		setOptions([]);
		if (raw.length < 2) {
			busy(false);
			if (!raw) {
				initialOptions();
				ensureActiveBike(mine);
			} else if (searchMode === 'moto') {
				setLabel(T.globalMotoEmpty || T.globalEmpty, true);
			} else if (searchMode === 'size') {
				setLabel(T.globalSizeGuide || T.globalEmpty, true);
			} else {
				setLabel(T.globalEmpty);
			}
			return;
		}
		busy(true);
		setLabel(T.loading);
		var intent = intentOf(raw);
		var query = intent.bike || raw;
		var isSize = isSizeText(query) || looksLikeSize(query);
		var safe = canQuery(raw);
		timer = setTimeout(function () {
			// All datasets finish before declaring a miss. Ignore every old response, including failures.
			var bikes = safe && C.bikes && (!isSize || (searchMode === 'moto' && !isSizeText(query))) && (intent.bike || !intent.usage) ? bikesJson(query) : null;
			var catalog = safe && C.products ? productsJson(raw) : null;
			Promise.allSettled([loadSizes(), bikes, catalog]).then(function (results) {
				if (mine !== seq) {
					return;
				}
				busy(false);
				var options = [];
				var pair = isSize && kitQuery(query);
				var sizeRows = isSize && sizes ? (pair ? kitsFor(pair).map(function (k) {
					return kitOption(k, pair);
				}) : sizeOptions(query)) : [];
				var models = (results[1].value || {}).models || [];
				var data = results[2].value || {};
				var suggestions = catalogOptions(data.suggestions, 'suggestion');
				if (intent.usage && !models.length) {
					suggestions.unshift(usageOption(intent.usage));
				}
				var brandsFound = !isSize && safe ? brandOptions(brandsFor(query), query) : [];
				var productsTitle = data.bike && data.bike.label && T.globalCompatibleProducts ? String(T.globalCompatibleProducts).replace('%s', data.bike.label) : T.globalProducts;
				if (pair) {
					addGroup(options, T.globalSizes, sizeRows, 5);
					addGroup(options, T.globalProducts, catalogOptions(data.products, 'product'), 5);
				} else if (searchMode === 'moto' && models.length) {
					addGroup(options, T.globalMotos, bikeOptions(models, query, intent), 5);
					addGroup(options, T.globalSuggestions, suggestions, 4);
					addGroup(options, T.globalSizes, sizeRows, 5);
					addGroup(options, T.globalCategories, brandsFound.concat(catalogOptions(data.categories, 'category')), 3);
					addGroup(options, productsTitle, catalogOptions(data.products, 'product', data.bike), 4);
				} else if (searchMode === 'size' && sizeRows.length) {
					addGroup(options, T.globalSizes, sizeRows, 5);
					addGroup(options, productsTitle, catalogOptions(data.products, 'product', data.bike), 4);
					addGroup(options, T.globalSuggestions, suggestions, 3);
					addGroup(options, T.globalMotos, bikeOptions(models, query, intent), 4);
					addGroup(options, T.globalCategories, brandsFound.concat(catalogOptions(data.categories, 'category')), 3);
				} else if (isSize && !models.length) {
					addGroup(options, T.globalSizes, sizeRows, 5);
					addGroup(options, T.globalProducts, catalogOptions(data.products, 'product'), 4);
					addGroup(options, T.globalSuggestions, suggestions, 3);
					addGroup(options, T.globalCategories, brandsFound.concat(catalogOptions(data.categories, 'category')), 3);
				} else {
					addGroup(options, T.globalSuggestions, suggestions, 4);
					addGroup(options, T.globalMotos, bikeOptions(models, query, intent), 4);
					addGroup(options, T.globalSizes, sizeRows, 5);
					addGroup(options, T.globalCategories, brandsFound.concat(catalogOptions(data.categories, 'category')), 3);
					addGroup(options, productsTitle, catalogOptions(data.products, 'product', data.bike), 4);
				}
				var hasDirect = options.length > 0;
				var failed = results.some(function (result) { return result.status === 'rejected'; });
				if (!hasDirect && !failed && isSize && !pair && sizes) {
					var similar = similarSizeOptions(query);
					if (similar.length) {
						addGroup(options, T.globalSimilarSizes || T.globalSizes, similar, 4);
					}
				}
				var emptyLabel = failed ? T.error : (pair ? T.noKits : T.globalNoResults);
				setLabel(options.length ? '' : emptyLabel);
				help.hidden = hasDirect || !C.help;
				if (!help.hidden) {
					help.href = C.help;
					help.textContent = T.globalHelp;
				}
				if (!hasDirect && !failed) {
					missPending('global', raw, { search_intent: pair ? 'kit' : isSize ? 'size' : 'text' });
				}
				options.push(searchAll(raw));
				setOptions(options);
				if (!options[0].group && label.textContent) {
					live.textContent = label.textContent;
				}
			});
		}, 200);
	}

	function searchAll(q) {
		var url = link(C.home, { s: q, post_type: 'product', motored_search_source: inline ? source : '' });
		return {
			main: inline ? T.globalAll : String(T.searchAll || '%s').replace('%s', q),
			url: inline ? url : '',
			cls: 'is-search',
			search: true,
			act: function () {
				if (inline) { cancelMiss(); } else { flushMiss(); }
				if (!inline || active >= 0) { picked('search', ''); }
				chose = true;
				navigate(url);
			},
		};
	}

	/* ---------- motorcycle ---------- */

	/* ---------- what the text asks for (mirrors Support\SearchIntent: cfg.intent) ---------- */

	function plain(q) {
		return String(q || '')
			.toLowerCase()
			.normalize('NFD')
			.replace(/[\u0300-\u036f]/g, '')
			.replace(/([a-z])[\/-](?=[a-z])/g, '$1 ')
			.replace(/\s+/g, ' ')
			.trim();
	}

	function cutPhrase(text, phrase) {
		var re = new RegExp('(^|[^a-z0-9])' + phrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(?=[^a-z0-9]|$)', 'g');
		return re.test(text) ? text.replace(re, '$1 ') : null;
	}

	/**
	 * "cubierta royal enfield interceptor con tacos" > { bike: "royal enfield interceptor", usage: "knobby" }: riding
	 * style phrases (mixtas, doble propósito, doble terreno = dual; tacos = knobby), tube phrases and filler words out.
	 */
	function intentOf(raw) {
		var text = plain(raw);
		var usage = '';
		var tube = false;
		Object.keys(I.usage || {}).forEach(function (phrase) {
			var cut = cutPhrase(text, phrase);
			if (cut !== null) {
				text = cut;
				usage = usage === 'knobby' ? usage : I.usage[phrase];
			}
		});
		(I.tube || []).forEach(function (phrase) {
			var cut = cutPhrase(text, phrase);
			if (cut !== null) {
				text = cut;
				tube = true;
			}
		});
		var year = '';
		var words = text.replace(/(\d)-?abs\b/g, '$1 abs').split(/\s+/).filter(function (w, i, parts) {
			if (/^(19|20)\d{2}$/.test(w)) {
				year = w;
				return false;
			}
			return w && (!noiseSet[w] || (w === 'sin' && parts[i + 1] === 'abs'));
		});
		return { bike: words.join(' '), usage: usage, tube: tube, year: year };
	}

	/** "Dual-purpose tires (mixed)" / "Knobby tires": the catalog filtered by the riding styles of that intent. */
	function usageOption(usage) {
		var q = {};
		q['filter_' + C.attrs.u] = ((C.usageSlugs || {})[usage] || []).join(',');
		q['query_type_' + C.attrs.u] = 'or';
		return {
			main: usage === 'knobby' ? T.usageKnobby : T.usageDual,
			cls: 'is-usage',
			act: function () {
				flushMiss();
				picked('usage', usage);
				navigate(link(C.shop, q));
			},
		};
	}

	function looksLikeSize(q) {
		return /^\d{2,3}(?:[\/\s.,x-]|$)/i.test(q) || /^[2-7][.,]\d{1,2}(?:[\s\/+,xrb-]|$)/i.test(q) || /^\d{6,8}$/.test(q) || /^(?:r|rodado|aro)\s*\d{2}$/i.test(q);
	}

	/* "TRK-502", "trk 502" and "Benelli TRK502" compare equal. */
	function squash(s) {
		return String(s || '')
			.toLowerCase()
			.normalize('NFD')
			.replace(/[^a-z0-9]/g, '');
	}

	/** Unmistakably a tire size ("120/70", "3.50-18", "2.50", "rodado 17"): no model request needed. "120" alone is ambiguous. */
	function isSizeText(q) {
		return /^\d{6,8}(?:$|\s*[+,&]\s*\d|\s+y\s+\d)/i.test(q) || /^\d{2,3}[\s-]+\d{2,3}[\s-]+\d{2}\b/.test(q) || /^\d{2,3}\s*\/\s*\d{1,3}/.test(q) || /^[2-7][.,]\d{1,2}(?:$|[\s\/+,xrb-])/i.test(q) || /^(?:rodado|aro)\s*\d{2}$/i.test(q);
	}

	/**
	 * Tire brands whose name (or any word of it) starts with the typed text, accents, case and spaces ignored; with
	 * none, a brand one letter off from 5 letters (two from 8): "pireli", "metzler" (SearchRepair::fix_typos).
	 */
	function brandsFor(q) {
		var sq = squash(q);
		if (!sq) {
			return [];
		}
		var hits = brandsByPrefix(sq);
		if (hits.length || sq.length < 5 || /\d/.test(sq)) {
			return hits;
		}
		var max = sq.length >= 8 ? 2 : 1;
		return brands.filter(function (b) {
			return distance(sq, squash(b.l), max) <= max;
		});
	}

	function brandsByPrefix(sq) {
		return brands
			.filter(function (b) {
				return (
					squash(b.l).indexOf(sq) === 0 ||
					String(b.l)
						.split(/\s+/)
						.some(function (w) {
							return squash(w).indexOf(sq) === 0;
						})
				);
			})
			.slice(0, 8);
	}

	function brandOptions(found, q) {
		var sq = squash(q);
		return found.map(function (b) {
			return {
				main: b.l,
				meta: tires(b.c, sizesInStockOnly),
				cls: 'is-brand',
				exact: squash(b.l) === sq,
				act: function () {
					flushMiss();
					picked('brand', b.l);
					var params = {};
					params[C.brandParam || 'product_brand'] = b.s;
					navigate(link(C.shop, params));
				},
			};
		});
	}

	/** No model matched: offer the tire brands that do, else report the miss once it stayed on screen. */
	function noBikes(q, mine) {
		var raw = input.value.trim();
		var usage = intentOf(raw).usage;
		var tail = (usage ? [usageOption(usage)] : []).concat(searchAll(raw));
		setLabel(T.noBikes);
		setOptions(tail);
		loadSizes()
			.then(
				function () {
					return brandsFor(q);
				},
				function () {
					return [];
				}
			)
			.then(function (found) {
				if (mine !== seq || tab !== 'moto' || state.model || state.garage) {
					return;
				}
				if (found.length) {
					setLabel(T.pickBrand);
					setOptions(brandOptions(found, q).concat(tail));
					hitPending('moto', raw, found.length, { search_intent: 'brand', usage: usage });
				} else {
					missPending('moto', raw, { search_intent: usage ? 'usage' : 'moto', usage: usage });
					if (C.help) {
						setOptions(tail.concat([{
							main: T.globalHelp,
							url: C.help,
							cls: 'is-help',
							act: function () {
								navigate(C.help);
							},
						}]));
					}
				}
				chooseIfPending();
			});
	}

	function bikeOptions(models, q, intent) {
		var typed = squash(q);
		return models.map(function (m) {
			var years = yearOptions(m.versions);
			var hasYear = intent.year && years.includes(intent.year);
			var meta = m.years;
			if (inline && intent.year) {
				meta = hasYear ? intent.year : (T.confirmYear ? String(T.confirmYear).replace('%s', m.years) : m.years);
			}
			return {
				main: m.brand,
				rest: m.model,
				meta: meta,
				cls: 'is-bike',
				exact: squash(m.model) === typed || squash(m.brand + m.model) === typed,
				act: function () {
					picked('moto', m.brand + ' ' + m.model);
					// "royal interceptor mixtas": the riding style is not a motorcycle; it preselects the tire type of
					// this bike's summary (its compatible mixed tires), never the general mixed-tire listing.
					setTab('moto');
					wantUsage = intent.usage;
					pickModel(m, intent.year);
				},
			};
		});
	}

	function showBikes(d, q, mine) {
		if (mine !== seq || tab !== 'moto' || state.model || state.garage) {
			return;
		}
		busy(false);
		var models = (d && d.models) || [];
		if (!models.length && looksLikeSize(q)) {
			setTab('size');
			refresh();
			if (sizes) {
				chooseIfPending();
			}
			return;
		}
		if (!models.length) {
			noBikes(q, mine);
			return;
		}
		setLabel(T.pickBike);
		var raw = input.value.trim();
		var intent = intentOf(raw);
		var usage = intent.usage;
		var opts = bikeOptions(models, q, intent);
		opts.push(searchAll(raw));
		setOptions(opts);
		hitPending('moto', raw, models.length + ((d && d.more) || 0), { search_intent: 'moto', usage: usage });
		chooseIfPending();
	}

	function motoList() {
		var raw = input.value.trim();
		var it = intentOf(raw);
		// The motorcycle words only; a text made only of filler ("moto") is searched as typed (Moto Guzzi).
		var q = it.bike || (it.usage || it.tube ? '' : raw);
		var mine = ++seq;
		clearTimeout(timer);
		if (q.length >= 2 && isSizeText(q)) {
			setTab('size');
			refresh();
			return;
		}
		if (!q && it.usage) {
			busy(false);
			setLabel(T.pickUsage);
			setOptions([usageOption(it.usage), searchAll(raw)]);
			hitPending('moto', raw, 1, { search_intent: 'usage', usage: it.usage });
			return;
		}
		if (q.length < 2) {
			busy(false);
			var hasInitial = !raw && (garageBikes().length > 0 || !!recentInfo(saved()));
			setLabel(hasInitial ? '' : T.bikeHint);
			setOptions([]);
			return;
		}
		busy(true);
		timer = setTimeout(function () {
			bikesJson(q)
				.then(function (d) {
					showBikes(d, q, mine);
				})
				.catch(function (err) {
					if (!isAbort(err) && mine === seq) {
						busy(false);
						setLabel(T.error);
						setOptions([searchAll(raw)]);
						chooseIfPending();
					}
				});
		}, 180);
	}

	/* Years: the admin keeps ranges ("2017–2020", "2017+"); the shopper picks the single year of their motorcycle.
	   Same rules as motoredUi.yearOptions() / versionsForYear() (motored-ui.js is not loaded with the finder). */

	function yearRange(v) {
		var from = parseInt(v && v.year_from, 10) || 0;
		var to = parseInt(v && v.year_to, 10) || 0;
		if (from < 1900) {
			return null;
		}
		if (!to) {
			to = Math.max(new Date().getFullYear(), from);
		}
		return to < from || to - from > 80 ? null : [from, to];
	}

	function yearOptions(versions) {
		var seen = {};
		var out = [];
		(versions || []).forEach(function (v) {
			var r = yearRange(v);
			if (!r) {
				var label = String((v && v.years) || '');
				if (label && !seen[label]) {
					seen[label] = 1;
					out.push(label);
				}
				return;
			}
			for (var y = r[0]; y <= r[1]; y++) {
				if (!seen[y]) {
					seen[y] = 1;
					out.push(String(y));
				}
			}
		});
		return out.sort(function (a, b) {
			return (parseInt(b, 10) || 0) - (parseInt(a, 10) || 0);
		});
	}

	function versionsForYear(versions, year) {
		var y = String(year);
		var n = parseInt(y, 10);
		return (versions || []).filter(function (v) {
			var r = yearRange(v);
			return r ? String(n) === y && n >= r[0] && n <= r[1] : String((v && v.years) || '') === y;
		});
	}

	/** Whether the model asks anything after the model (a year or a version to choose). */
	function hasChoice(m) {
		return !!m && (m.versions.length > 1 || yearOptions(m.versions).length > 1);
	}

	/** The chosen version, labelled with the shopper's year (chips, kept search). */
	function withYear(v, year) {
		return { slug: v.slug, years: String(year), variant: v.variant || '', year_from: v.year_from, year_to: v.year_to };
	}

	function pickModel(m, requestedYear) {
		state = { model: m };
		seq++;
		input.value = m.brand + ' ' + m.model;
		syncField();
		blurInput();
		var years = yearOptions(m.versions);
		if (requestedYear && years.includes(requestedYear)) {
			pickYear(m, requestedYear);
			return;
		}
		if (!requestedYear && years.length === 1) {
			pickYear(m, years[0]);
			return;
		}
		renderChips();
		setLabel(requestedYear ? T.missingYear : T.pickYear);
		setOptions(
			years.map(function (y) {
				return {
					main: y,
					act: function () {
						pickYear(m, y);
					},
				};
			}),
			true
		);
	}

	/** One version covers the year: its tire step. Several (overlapping ranges, named variants): choose the version. */
	function pickYear(m, year) {
		var match = versionsForYear(m.versions, year);
		if (!match.length) {
			return;
		}
		if (match.length === 1) {
			pickVersion(withYear(match[0], year));
			return;
		}
		state = { model: m, year: year };
		seq++;
		renderChips();
		setLabel(T.pickVersion || T.pickYear);
		setOptions(
			match.map(function (v) {
				return {
					main: v.variant || v.years,
					rest: v.variant ? v.years : '',
					act: function () {
						pickVersion(withYear(v, year));
					},
				};
			})
		);
	}

	function pickVersion(v, pos) {
		state.version = v;
		var mine = ++seq;
		blurInput();
		renderChips();
		setLabel(T.loading);
		setOptions([]);
		busy(true);
		getJson(C.bike + encodeURIComponent(v.slug))
			.then(function (p) {
				if (mine !== seq) {
					return;
				}
				busy(false);
				state.bike = p;
				var c = p.counts || {};
				if (!c.all) {
					if (p.slug) {
						var missKey = 'moto|' + p.slug;
						if (!missSeen[missKey]) {
							missSeen[missKey] = true;
							track('search_no_results', { source: source, moto: String(p.slug) });
						}
					}
					setLabel(T.noMatch);
					var emptyOpts = [];
					if (p.pageUrl) {
						emptyOpts.push({
							main: T.bikePage,
							cls: 'is-search',
							act: function () {
								navigate(p.pageUrl);
							},
						});
					}
					if (p.oem && (p.oem.f || p.oem.r)) {
						var seenOem = {};
						[
							{ raw: p.oem.f, label: T.posFront },
							{ raw: p.oem.r, label: T.posRear },
						].forEach(function (side) {
							String(side.raw || '').split(/\s+\/\s+/).forEach(function (desig) {
								var clean = desig.trim();
								var key = digits(clean);
								if (!clean || !key || seenOem[key]) {
									return;
								}
								seenOem[key] = true;
								var matchedRow = (sizes || []).find(function (row) {
									return row.key === key;
								});
								emptyOpts.push({
									main: clean,
									meta: side.label + (T.oemSize ? ' · ' + T.oemSize : ''),
									cls: 'is-size',
									act: function () {
										if (matchedRow) {
											goSize(matchedRow, '');
										} else {
											navigate(link(C.home, { s: clean, post_type: 'product' }));
										}
									},
								});
							});
						});
					}
					if (C.help) {
						emptyOpts.push({
							main: T.globalHelp,
							url: C.help,
							cls: 'is-help',
							act: function () {
								navigate(C.help);
							},
						});
					}
					setOptions(emptyOpts);
					return;
				}
				positionStep();
			})
			.catch(function (err) {
				if (mine !== seq) {
					return;
				}
				busy(false);
				if (err && err.status === 404 && (typeof pos === 'string' || state.garage)) {
					// The kept (or garage) motorcycle no longer exists: forget it and show the normal first step.
					forget();
					restart();
					return;
				}
				setLabel(T.error);
				setOptions([
					{
						main: T.tryAgain,
						act: function () {
							pickVersion(v, pos);
						},
					},
				]);
			});
	}

	/**
	 * Last step of the motorcycle search (no summary screen): front / rear / kit with their counts, positions without
	 * tires left out; a click opens the catalog. The tire type is chosen there (style tiles, filters); a riding style
	 * typed with the motorcycle ("cb300f mixtas") still filters the catalog when the bike has such tires there.
	 */
	function positionStep() {
		var p = state.bike || {};
		var opts = bikePositionOptions(p, { useUsage: true });
		setLabel(T.pickPos);
		setOptions(opts);
	}

	/** Opens the catalog for the given bike payload, position and tire type, saving the bike in Mi Garage on the way. */
	function goMotoForBike(p, pos, usage) {
		p = p || {};
		var params = { moto: p.slug, pos: pos };
		if (usage) {
			params['filter_' + C.attrs.u] = ((C.usageSlugs || {})[usage] || []).join(',');
			params['query_type_' + C.attrs.u] = 'or';
		}
		save({
			kind: 'moto',
			slug: String(p.slug || (state.version && state.version.slug) || ''),
			label: String(p.label || (state.garage && state.garage.label) || (state.model ? state.model.brand + ' ' + state.model.model : '')),
			pos: pos || '',
			usage: usage || '',
			model: state.model || null,
			version: state.version || null,
			garage: state.garage || activeGarage() || null,
		});
		var data = { moto: String(p.slug || ''), source: source, position: pos };
		if (usage) {
			data.usage = usage;
		}
		track('moto_select', data);
		var href = link(C.shop, params);
		busy(true);
		setLabel(T.loading);
		// Never hold the visitor on the Mi Garage POST: go after it ends or after 1.2 s, whichever comes first.
		Promise.race([
			Promise.resolve()
				.then(function () {
					return window.motoredGarageSave ? window.motoredGarageSave(p) : null;
				})
				.catch(function () {}),
			new Promise(function (resolve) {
				setTimeout(resolve, 1200);
			}),
		]).then(function () {
			navigate(href);
		});
	}

	/** Opens the catalog for the motorcycle, position and tire type, saving the bike in Mi Garage on the way. */
	function goMoto(pos, usage) {
		goMotoForBike(state.bike || {}, pos, usage);
	}

	function posName(key) {
		return { front: T.posFront, rear: T.posRear, kit: T.posKitFull || T.posKit }[key] || '';
	}

	/* ---------- tire size ---------- */

	function digits(s) {
		return String(s).toLowerCase().replace(/,/g, '.').replace(/[^0-9.]+/g, '-').replace(/^-+|-+$/g, '');
	}

	/** "1407017" / "909021" / "8010018": the one way to split the digits into a size we sell (SearchRepair::split_digits). */
	function gluedKey(q) {
		var t = String(q).trim();
		if (!sizes || !/^\d{6,8}$/.test(t)) {
			return '';
		}
		var found = {};
		[2, 3].forEach(function (w) {
			[2, 3].forEach(function (p) {
				if (t.length - w - p !== 2 || t.charAt(0) === '0' || t.charAt(w) === '0') {
					return;
				}
				var key = parseInt(t.slice(0, w), 10) + '-' + parseInt(t.slice(w, w + p), 10) + '-' + t.slice(w + p);
				if (sizes.some(function (row) {
					return row.key === key;
				})) {
					found[key] = true;
				}
			});
		});
		var keys = Object.keys(found);
		return keys.length === 1 ? keys[0] : '';
	}

	/** Optimal string alignment distance capped at max + 1 (SearchRepair::distance). */
	function distance(a, b, max) {
		if (Math.abs(a.length - b.length) > max) {
			return max + 1;
		}
		var d = [];
		var i;
		var j;
		for (i = 0; i <= a.length; i++) {
			d[i] = [i];
		}
		for (j = 0; j <= b.length; j++) {
			d[0][j] = j;
		}
		for (i = 1; i <= a.length; i++) {
			for (j = 1; j <= b.length; j++) {
				d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
				if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) {
					d[i][j] = Math.min(d[i][j], d[i - 2][j - 2] + 1);
				}
			}
		}
		return Math.min(d[a.length][b.length], max + 1);
	}

	function loadSizes() {
		if (!sizesPromise) {
			sizesPromise = getJson(C.sizes)
				.then(function (d) {
					sizes = [];
					if (d && typeof d.inStockOnly === 'boolean') {
						sizesInStockOnly = d.inStockOnly;
					}
					((d && d.sizes) || []).forEach(function (c) {
						// One row per size: "130/70-18" and "130/70R18" are the same tire size to a shopper (R is only the
						// construction), so they are merged under the plain size. Only tag a generic size row with a
						// construction when every tire in that row shares it (never label mixed sizes as "Radial").
						var base = c.pl ? c.wl + '/' + c.pl + '-' + c.rl : c.wl + '-' + c.rl;
						var total = parseInt(c.c, 10) || 0;
						var kindCounts = {};
						var counted = 0;
						(c.d || []).forEach(function (v) {
							var cnt = parseInt(v.c, 10) || 0;
							counted += cnt;
							if (v.k) {
								kindCounts[v.k] = (kindCounts[v.k] || 0) + cnt;
							}
						});
						var effectiveTotal = counted || total;
						var kindList = Object.keys(kindCounts).filter(function (k) {
							return effectiveTotal > 0 && kindCounts[k] === effectiveTotal;
						});
						sizes.push({ label: base, kinds: kindList, n: total, c: c, key: digits(base) });
					});
					kits = ((d && d.kits) || []).map(function (k) {
						return { k: String(k.k), f: String(k.f), r: String(k.r), n: parseInt(k.c, 10) || 0, label: k.f + ' + ' + k.r, keys: [digits(k.f), digits(k.r)] };
					});
					brands = ((d && d.brands) || [])
						.map(function (b) {
							return { s: String(b.s || ''), l: String(b.l || ''), c: parseInt(b.c, 10) || 0 };
						})
						.filter(function (b) {
							return b.s && b.l;
						});
					return sizes;
				})
				.catch(function (err) {
					sizesPromise = null;
					throw err;
				});
		}
		return sizesPromise;
	}

	/** Readable constructions of a size row ("Radial", "Radial / Diagonal"); '' when the catalog does not say. */
	function kindNames(row) {
		return (row.kinds || [])
			.map(function (k) {
				return C.kinds && C.kinds[k] ? C.kinds[k] : '';
			})
			.filter(Boolean)
			.join(' / ');
	}

	function sizeOption(row, kind, exact) {
		var kinds = kind ? (C.kinds || {})[kind] : kindNames(row);
		var label = kind === 'radial' ? row.label.replace(/-(\d+)$/, 'R$1') : row.label;
		var count = kind ? constructionCount(row, kind) : row.n;
		return {
			main: label,
			exact: inline && !!exact,
			meta: tires(count, sizesInStockOnly) + (kinds ? ' · ' + kinds : ''),
			act: function () {
				picked('size', label);
				goSize(row, kind);
			},
		};
	}

	/** "120/80-18 + 90/90-21", "120/80-18, 90" or two full sizes split by a space: the two typed parts. */
	function kitQuery(q) {
		var normalized = String(q || '').trim().replace(/\b([2-7]),(\d{1,2})(?=\s*(?:[-xrb+,&]|$))/gi, '$1.$2');
		var parts = normalized.split(/\s*(?:[+,&]|\by\b)\s*/i).filter(Boolean);
		if (parts.length !== 2) {
			var m = /^(\d\S*[\/.-]\S+)\s+(\d\S*[\/.-]\S+)$/.exec(normalized);
			parts = m ? [m[1], m[2]] : null;
		}
		if (!parts || parts.length !== 2 || !/^\d/.test(parts[0]) || !/^\d/.test(parts[1])) {
			return null;
		}
		var a = gluedKey(parts[0]) || digits(parts[0]);
		var b = gluedKey(parts[1]) || digits(parts[1]);
		return a && b ? [a, b] : null;
	}

	/** Kits whose two sizes start with the two typed parts, in either order. */
	function kitsFor(pair) {
		return kits.filter(function (k) {
			return (k.keys[0].indexOf(pair[0]) === 0 && k.keys[1].indexOf(pair[1]) === 0) || (k.keys[1].indexOf(pair[0]) === 0 && k.keys[0].indexOf(pair[1]) === 0);
		});
	}

	function kitOption(kit, pair) {
		return {
			main: T.kit,
			rest: kit.label,
			meta: kitsCount(kit.n, sizesInStockOnly),
			cls: 'is-kit',
			exact: !!pair && ((kit.keys[0] === pair[0] && kit.keys[1] === pair[1]) || (kit.keys[1] === pair[0] && kit.keys[0] === pair[1])),
			act: function () {
				picked('kit', kit.label);
				goKit(kit);
			},
		};
	}

	var SIZE_WORDS = { rodado: 1, aro: 1, zr: 1, tl: 1, tt: 1, rf: 1, mc: 1, radial: 1, diagonal: 1, tubeless: 1 };

	/** Text on the Size tab carrying non-size letters (e.g. "twister", "cb 190", "trk 502"): belongs on the Motorcycle tab. */
	function isBikeTextInSize(q) {
		if (!C.bikes || q.length < 2 || isSizeText(q) || looksLikeSize(q) || kitQuery(q)) {
			return false;
		}
		var words = plain(q).match(/[a-z]{2,}/g) || [];
		return words.some(function (w) {
			return !Object.prototype.hasOwnProperty.call(SIZE_WORDS, w);
		});
	}

	function sizeKind(q) {
		if (/\d\s*z?r\s*\d|\bradial\b/i.test(q)) { return 'radial'; }
		if (/\d\s*b\s*\d|\bcinturad[ao]\b/i.test(q)) { return 'cinturado'; }
		return /\bdiagonal\b/i.test(q) ? 'diagonal' : '';
	}

	function constructionCount(row, kind) {
		return (row.c.d || []).reduce(function (total, variant) {
			return total + (variant.k === kind ? Number(variant.c) || 0 : 0);
		}, 0);
	}

	function sizeOptions(q) {
		var kind = inline ? sizeKind(q) : '';
		var rim = /^(?:r|rodado|aro)?\s*(\d{2})$/i.exec(q);
		var qd = gluedKey(q) || digits(q);
		var first = [];
		var rest = [];
		sizes.forEach(function (row) {
			if (!qd || (kind && !constructionCount(row, kind))) {
				return;
			}
			if (row.key.indexOf(qd) === 0) {
				first.push(row);
			} else if (row.key.indexOf('-' + qd) > -1) {
				rest.push(row);
			}
		});
		first.sort(function (a, b) {
			return a.key.localeCompare(b.key, undefined, { numeric: true });
		});
		rest.sort(function (a, b) {
			return b.n - a.n;
		});
		var opts = [];
		if (rim) {
			var total = 0;
			sizes.forEach(function (row) {
				if (row.c.r === rim[1]) {
					total += row.n;
				}
			});
			if (total) {
				opts.push({
					main: String(T.rimAll || '%s').replace('%s', rim[1]),
					meta: tires(total),
					act: function () {
						picked('rim', rim[1]);
						goRim(rim[1]);
					},
				});
			}
		}
		opts = opts.concat(first.concat(rest).slice(0, 60).map(function (row) {
			return sizeOption(row, kind, row.key === qd);
		}));
		// A complete size also lists the kits that carry it ("90/90-21" > its kits after the unit tires).
		if (!kind && (qd.split('-').length >= 3 || /^\d+\.\d{1,2}-\d{1,2}$/.test(qd))) {
			opts = opts.concat(
				kits
					.filter(function (k) {
						return k.keys[0].indexOf(qd) === 0 || k.keys[1].indexOf(qd) === 0;
					})
					.slice(0, 8)
					.map(function (k) {
						return kitOption(k, null);
					})
			);
		}
		return opts;
	}

	function similarSizeOptions(q) {
		var m = /(\d{2,3})\s*(?:\/|\s+)\s*(\d{2,3})\s*(?:zr|vr|vb|r|b|d|-|\s+)\s*(\d{1,2})/i.exec(String(q || ''));
		if (!m || !sizes || !sizes.length) {
			return [];
		}
		var w = parseFloat(m[1]);
		var p = parseInt(m[2], 10);
		var rim = String(parseInt(m[3], 10));
		return sizes
			.filter(function (row) {
				return String(parseInt(row.c.rl, 10)) === rim;
			})
			.sort(function (a, b) {
				var dwa = Math.abs(parseFloat(String(a.c.wl).replace(',', '.')) - w);
				var dwb = Math.abs(parseFloat(String(b.c.wl).replace(',', '.')) - w);
				if (dwa !== dwb) {
					return dwa - dwb;
				}
				var dpa = Math.abs((parseInt(a.c.pl, 10) || 0) - p);
				var dpb = Math.abs((parseInt(b.c.pl, 10) || 0) - p);
				if (dpa !== dpb) {
					return dpa - dpb;
				}
				return b.n - a.n;
			})
			.slice(0, 4)
			.map(function (row) {
				return sizeOption(row, '', false);
			});
	}

	function sizeList() {
		var raw = input.value.trim();
		var cleaned = intentOf(raw).bike;
		var q = isSizeText(cleaned) || looksLikeSize(cleaned) ? cleaned : raw;
		var mine = ++seq;
		clearTimeout(timer);
		if (!sizes) {
			busy(true);
			loadSizes()
				.then(function () {
					busy(false);
					if (mine === seq && tab === 'size') {
						sizeList();
						chooseIfPending();
					}
				})
				.catch(function () {
					busy(false);
					if (mine === seq) {
						setLabel(T.error);
						setOptions(q.length >= 2 ? [searchAll(raw)] : []);
					}
				});
			return;
		}
		if (q.length < 1) {
			setLabel(T.topSizes);
			setOptions(
				sizes
					.slice()
					.sort(function (a, b) {
						return b.n - a.n;
					})
					.slice(0, 8)
					.map(function (row) { return sizeOption(row); })
			);
			return;
		}
		var pair = kitQuery(q);
		if (pair) {
			var found = kitsFor(pair);
			setLabel(found.length ? T.pickKit : T.noKits);
			var kitOpts = found.slice(0, 40).map(function (k) {
				return kitOption(k, pair);
			});
			kitOpts.push(searchAll(raw));
			setOptions(kitOpts);
			if (!found.length) {
				missPending('size', raw, { search_intent: 'kit' });
			} else {
				hitPending('size', raw, found.length, { search_intent: 'kit' });
			}
			return;
		}
		if (isBikeTextInSize(q) && !brandsFor(q).length) {
			setTab('moto');
			renderChips();
			refresh();
			return;
		}
		var opts = sizeOptions(q);
		// Letters and no size: the text may be a tire brand ("pirelli").
		var brandHits = !opts.length && /[a-z]/i.test(q) ? brandsFor(q) : [];
		if (brandHits.length) {
			setLabel(T.pickBrand);
			setOptions(brandOptions(brandHits, q).concat(searchAll(raw)));
			hitPending('size', raw, brandHits.length, { search_intent: 'brand' });
			return;
		}
		// Single-letter + digits motorcycle models ("z900", "r3") that matched neither sizes nor tire brands.
		if (!opts.length && C.bikes && q.length >= 2 && /[a-z]/i.test(q) && !isSizeText(q) && !looksLikeSize(q)) {
			setTab('moto');
			renderChips();
			refresh();
			return;
		}
		setLabel(opts.length ? T.pickSize : T.noSizes);
		if (q.length >= 2) {
			opts.push(searchAll(raw));
		}
		setOptions(opts);
		var real = opts.filter(function (o) {
			return !o.search;
		}).length;
		if (!real) {
			missPending('size', raw, { search_intent: 'size' });
		} else if (q.length >= 2) {
			hitPending('size', raw, real, { search_intent: 'size' });
		}
	}

	function sizeQuery(c, k) {
		var a = C.attrs;
		var q = {};
		q['filter_' + a.w] = c.w;
		q['query_type_' + a.w] = 'or';
		if (c.p) {
			q['filter_' + a.p] = c.p;
			q['query_type_' + a.p] = 'or';
		}
		q['filter_' + a.r] = c.r;
		q['query_type_' + a.r] = 'or';
		if (k) {
			q['filter_' + a.k] = k;
			q['query_type_' + a.k] = 'or';
		}
		return q;
	}

	function goSize(row, kind) {
		var c = row.c;
		save({ kind: 'size', l: row.label, construction: kind || '' });
		var data = { source: source, kind: 'size', width: String(c.w), rim: String(c.r), tire_size: c.w + (c.p ? '/' + c.p : '') + '-' + c.r };
		if (c.p) {
			data.profile = String(c.p);
		}
		track('size_search', data);
		busy(true);
		setLabel(T.loading);
		navigate(link(C.shop, sizeQuery(c, kind || '')));
	}

	function goRim(r) {
		var q = {};
		q['filter_' + C.attrs.r] = r;
		q['query_type_' + C.attrs.r] = 'or';
		save({ kind: 'rim', r: r });
		track('size_search', { source: source, kind: 'rim', rim: String(r) });
		busy(true);
		setLabel(T.loading);
		navigate(link(C.shop, q));
	}

	function goKit(kit) {
		save({ kind: 'kit', k: kit.k, l: kit.label });
		track('size_search', { source: source, kind: 'kit', kit_sizes: kit.label });
		busy(true);
		setLabel(T.loading);
		navigate(link(C.shop, { kit_medida: kit.k }));
	}

	/** Opens a kept search (motorcycle position step, or direct catalog jump for size/kit/rim). */
	function restore(s) {
		busy(true);
		setLabel('');
		setOptions([]);
		var mine = ++seq;
		var ver = s.version && s.version.slug ? s.version : (s.slug ? { slug: s.slug, years: '', variant: '' } : null);
		if (s.kind === 'moto' && C.bikes && ver && ver.slug) {
			var validModel = s.model && typeof s.model === 'object' && Array.isArray(s.model.versions) ? s.model : null;
			setTab('moto');
			state = {
				model: validModel,
				garage: s.garage || (!validModel ? { slug: s.slug || ver.slug, label: s.label || s.slug || ver.slug } : null),
			};
			wantUsage = String(s.usage || '');
			input.value = validModel ? (String(validModel.brand || '') + ' ' + String(validModel.model || '')).trim() : '';
			syncField();
			pickVersion(ver, String(s.pos || ''));
			return;
		}
		setTab('size');
		renderChips();
		loadSizes()
			.then(function () {
				if (mine !== seq) { return; }
				var hit = null;
				if (s.kind === 'size') {
					hit = sizes.filter(function (row) {
						// Digits only: a size saved as "130/70R18" before the merge still finds "130/70-18".
						return row.key === digits(s.l) && (!s.construction || constructionCount(row, s.construction));
					})[0];
					if (hit) {
						goSize(hit, s.construction);
						return;
					}
				} else if (s.kind === 'kit') {
					hit = kits.filter(function (k) {
						return k.k === s.k;
					})[0];
					if (hit) {
						goKit(hit);
						return;
					}
				} else if (s.kind === 'rim') {
					var total = 0;
					sizes.forEach(function (row) {
						if (row.c.r === String(s.r)) {
							total += row.n;
						}
					});
					if (total) {
						goRim(String(s.r));
						return;
					}
				}
				forget();
				busy(false);
				renderChips();
				refresh();
			})
			.catch(function () {
				busy(false);
				renderChips();
				refresh();
			});
	}

	/* ---------- input ---------- */

	input.addEventListener('input', function () {
		if (inline && !isOpen()) { open(); return; }
		pendingChoose = false;
		cancelMiss();
		syncField();
		if (state.model || state.garage || state.bike) {
			state = {};
		}
		renderChips();
		refresh();
	});

	document.addEventListener('keydown', function (e) {
		if (e.isComposing) { return; }
		if (inline && !isOpen() && e.target === input && e.key === 'ArrowDown') {
			e.preventDefault();
			open();
			if (rows.length) { highlight(0); }
			return;
		}
		if (!isOpen()) { return; }
		if (inline && e.key === 'Escape' && dlg.contains(e.target)) {
			e.preventDefault();
			e.stopPropagation();
			input.focus({ preventScroll: true });
			closeInline();
			return;
		}
		if (!rows.length || (inline && e.target !== input && e.target !== list)) {
			return;
		}
		var count = rows.length;
		// Year grid: left / right move along the row (never while typing in the field).
		var sideways = list.classList.contains('is-grid') && document.activeElement !== input;
		if (sideways && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
			e.preventDefault();
			highlight(e.key === 'ArrowRight' ? (active + 1) % count : active <= 0 ? count - 1 : active - 1);
		} else if (e.key === 'ArrowDown') {
			e.preventDefault();
			highlight((active + 1) % count);
		} else if (e.key === 'ArrowUp') {
			e.preventDefault();
			highlight(active <= 0 ? count - 1 : active - 1);
		} else if (e.key === 'Enter' && document.activeElement !== input && active >= 0 && rows[active]) {
			var tag = document.activeElement ? document.activeElement.tagName : '';
			if (tag !== 'BUTTON' && tag !== 'A') {
				e.preventDefault();
				rows[active].act();
			}
		}
	});

	/** After a typed list arrives: run the Enter that was pressed while it loaded. */
	function chooseIfPending() {
		if (pendingChoose) {
			pendingChoose = false;
			choose();
		}
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		if (inline && !isOpen()) {
			var q = input.value.trim();
			if (q.length >= 2) { searchAll(q).act(); }
			return;
		}
		if (inline) { choose(); return; }
		var listing = (tab === 'moto' && !state.model && !state.garage) || (tab === 'size' && !sizes);
		if (dlg.classList.contains('is-loading') && listing) {
			pendingChoose = true;
			return;
		}
		choose();
	});

	function choose() {
		if (active >= 0 && rows[active]) {
			rows[active].act();
			return;
		}
		var real = rows.filter(function (r) {
			return !r.search;
		});
		var exact = real.filter(function (r) {
			return r.exact;
		});
		if ((!inline && real.length === 1) || exact.length === 1) {
			(exact[0] || real[0]).act();
			return;
		}
		if (state.model || state.garage) {
			if (rows.length) {
				highlight(0);
			}
			return;
		}
		var q = input.value.trim();
		if (q.length >= 2) {
			searchAll(q).act();
		}
	}

	/* ---------- open / close ---------- */

	/**
	 * Opens at once when the stylesheet is in (keeps focus inside the click, so phone keyboards open); else waits for it.
	 * bike (optional): { slug, brand, model, years, variant } already chosen elsewhere (the home search cascade); the
	 * finder opens on its "Which tires are you looking for?" step.
	 */
	function open(which, text, bike, mode) {
		if (isOpen() || opening) {
			return;
		}
		if (inline || cssReady) {
			show(which, text, bike, mode);
			return;
		}
		opening = true;
		var go = function () {
			if (opening) {
				opening = false;
				show(which, text, bike, mode);
			}
		};
		ensureCss().then(go);
		setTimeout(go, 1500);
	}

	function show(which, text, bike, mode) {
		if (isOpen()) {
			return;
		}
		if ((which === 'moto' && C.bikes) || which === 'size') {
			setTab(which);
		}
		if (bike) {
			text = (bike.brand + ' ' + bike.model).trim();
		}
		if (typeof text === 'string') {
			input.value = text;
		} else if (!inline) {
			input.value = '';
		}
		syncField();
		state = {};
		wantUsage = '';
		chose = false;
		lastList = null;
		renderChips();
		if (inline) {
			inlineOpen = true;
			setSearchMode(bike ? '' : mode);
			panel.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			syncClear();
			fitPanel();
			document.dispatchEvent(new CustomEvent('motored:global-search-open', { detail: { root: dlg } }));
		} else {
			document.documentElement.classList.add('motored-finder-lock');
			dlg.showModal();
		}
		if (bike) {
			// The motorcycle was chosen before opening: brand / model / year chips, then the position step.
			var v = { slug: bike.slug, years: bike.years || '', variant: bike.variant || '' };
			chose = true;
			state = { model: { brand: bike.brand || '', model: bike.model || '', versions: [v] } };
			pickVersion(v);
		} else {
			input.focus({ preventScroll: true });
			refresh();
		}
		track('finder_open', { tab: inline ? 'global' : tab });
		if (!inline) {
			document.dispatchEvent(new CustomEvent('motored:finder-open', { detail: { tab: tab } }));
		}
	}

	function fitPanel() {
		if (!inline || !isOpen()) {
			return;
		}
		var view = window.visualViewport;
		var bottom = view ? view.offsetTop + view.height : window.innerHeight;
		var height = Math.max(0, Math.floor(bottom - panel.getBoundingClientRect().top - 10));
		if (height !== lastSpace) {
			lastSpace = height;
			panel.style.setProperty('--motored-search-space', height + 'px');
		}
	}

	function scheduleFitPanel() {
		if (!inline || !isOpen()) {
			return;
		}
		if (typeof window.requestAnimationFrame !== 'function') {
			fitPanel();
			return;
		}
		if (fitRaf) {
			return;
		}
		fitRaf = window.requestAnimationFrame(function () {
			fitRaf = 0;
			fitPanel();
		});
	}

	function scrollHeaderIntoView() {
		if (!inline || typeof dlg.getBoundingClientRect !== 'function') {
			return;
		}
		var rect = dlg.getBoundingClientRect();
		var vh = window.innerHeight || (document.documentElement && document.documentElement.clientHeight) || 0;
		if (vh && rect.top >= 0 && rect.bottom <= vh) {
			return;
		}
		if (typeof window.scrollTo !== 'function') {
			return;
		}
		var pageY = window.scrollY || window.pageYOffset || 0;
		var rawTop = Math.max(0, Math.round(pageY + rect.top - 16));
		var inHeader = dlg.closest && dlg.closest('#header');
		var targetTop = inHeader || rawTop <= 140 ? 0 : rawTop;
		var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		try {
			window.scrollTo({ top: targetTop, behavior: reduced ? 'auto' : 'smooth' });
		} catch (err) {
			window.scrollTo(0, targetTop);
		}
	}

	function closeInline() {
		if (!isOpen()) { return; }
		inlineOpen = false;
		panel.hidden = true;
		input.setAttribute('aria-expanded', 'false');
		lastSpace = -1;
		setSearchMode('');
		state = {};
		wantUsage = '';
		pendingChoose = false;
		renderChips();
		setLabel('');
		setOptions([]);
		onClose();
	}

	function onClose() {
		flushMiss();
		// Typed, saw a list, chose nothing: what was looked for and not followed.
		var typed = term(input.value);
		if (typed && !chose) {
			var ab = { source: source, search_term: typed, tab: tab };
			var usage = intentOf(input.value).usage;
			if (lastList && lastList.text === typed) {
				ab.results_count = lastList.n;
				if (lastList.intent) {
					ab.search_intent = lastList.intent;
				}
			}
			if (usage) {
				ab.usage = usage;
			}
			track('search_abandon', ab);
		}
		seq++;
		clearTimeout(timer);
		busy(false);
		if (inline) {
			document.dispatchEvent(new CustomEvent('motored:global-search-close', { detail: { root: dlg } }));
		} else {
			document.documentElement.classList.remove('motored-finder-lock');
			document.dispatchEvent(new CustomEvent('motored:finder-close'));
		}
	}

	if (inline) {
		inlineHosts.push({
			visible: function () { return input.getClientRects().length > 0; },
			activate: function (which, bike) {
				if (bike) {
					if (isOpen()) { closeInline(); }
					open(which, undefined, bike);
					scrollHeaderIntoView();
					fitPanel();
					return;
				}
				var nextMode = normalizeSearchMode(which);
				if (nextMode) {
					if (bikeCtl && bikeBusy) {
						bikeCtl.abort();
						delete memo[bikeUrl];
					}
					if (productCtl && productBusy) {
						productCtl.abort();
						delete memo[productUrl];
					}
					seq++;
					clearTimeout(timer);
					busy(false);
					cancelMiss();
					input.value = '';
					syncField();
					syncClear();
					state = {};
					wantUsage = '';
					pendingChoose = false;
					active = -1;
				}
				if (isOpen()) {
					if ((which === 'moto' && C.bikes) || which === 'size') {
						setTab(which);
					}
					setSearchMode(nextMode);
					renderChips();
					input.focus({ preventScroll: true });
					refresh();
					scrollHeaderIntoView();
					fitPanel();
					return;
				}
				open(which, undefined, undefined, nextMode);
				scrollHeaderIntoView();
				fitPanel();
			},
		});
		syncClear();
		input.addEventListener('focus', function () { open(); });
		input.addEventListener('click', function () { open(); });
		input.addEventListener('input', syncClear);
		if (clearBtn) {
			clearBtn.addEventListener('mousedown', function (event) {
				event.preventDefault();
			});
			clearBtn.addEventListener('click', function () {
				input.value = '';
				syncClear();
				state = {};
				renderChips();
				input.focus({ preventScroll: true });
				if (!isOpen()) {
					open();
				} else {
					refresh();
				}
			});
		}
		document.addEventListener('motored:global-search-dismiss', closeInline);
		document.addEventListener('motored:global-search-open', function (event) {
			if (event.detail.root !== dlg) { closeInline(); }
		});
		function outside(event) {
			if (isOpen() && !dlg.contains(event.target)) { closeInline(); }
		}
		document.addEventListener('pointerdown', outside);
		document.addEventListener('focusin', outside);
		list.addEventListener('mousedown', function (event) {
			if (!event.target.closest('.motored-search__garage-remove')) { event.preventDefault(); }
		});
		if (window.visualViewport) {
			window.visualViewport.addEventListener('resize', scheduleFitPanel);
			window.visualViewport.addEventListener('scroll', scheduleFitPanel);
		}
		window.addEventListener('resize', function () {
			if (searchMode) { applySearchPlaceholder(); }
			scheduleFitPanel();
		});
		window.addEventListener('scroll', scheduleFitPanel, { passive: true });
	} else {
		dlg.addEventListener('close', onClose);
		legacyOpen = open;

	function host(target) {
		return target && target.closest ? target.closest('[data-motored-search-open]') : null;
	}

	document.addEventListener('click', function (e) {
		var h = host(e.target);
		if (!h) {
			return;
		}
		e.preventDefault();
		var field = e.target.tagName === 'INPUT' && e.target.type === 'search' ? e.target : null;
		open(h.getAttribute('data-motored-search-open'), field && field.value ? field.value : undefined);
	});

	document.addEventListener('keydown', function (e) {
		var h = host(e.target);
		if (!h || isOpen() || e.target.tagName !== 'INPUT' || e.ctrlKey || e.metaKey || e.altKey) {
			return;
		}
		if (e.key === 'Enter' || e.key === 'ArrowDown') {
			e.preventDefault();
			open(h.getAttribute('data-motored-search-open'), e.target.value || undefined);
		} else if (e.key.length === 1) {
			e.preventDefault();
			open(h.getAttribute('data-motored-search-open'), e.target.value + e.key);
		}
	});

	// First intent on a trigger (and idle time after load) fetches the dialog stylesheet; it is never render-blocking.
	['pointerover', 'pointerdown', 'focusin', 'touchstart'].forEach(function (type) {
		document.addEventListener(
			type,
			function (e) {
				if (!cssPromise && host(e.target)) {
					ensureCss();
				}
			},
			{ passive: true }
		);
	});
	function idleCss() {
		if (typeof window.requestIdleCallback === 'function') {
			window.requestIdleCallback(ensureCss, { timeout: 3000 });
		} else {
			setTimeout(ensureCss, 2000);
		}
	}
	if (document.querySelectorAll('[data-motored-search-open]').length) {
		if (document.readyState === 'complete') {
			idleCss();
		} else {
			window.addEventListener('load', idleCss);
		}
	}

	}
	// Keyboard or pointer: after a keyboard choice the first row of the next list is highlighted.
	document.addEventListener(
		'keydown',
		function () {
			kbd = true;
		},
		true
	);
	document.addEventListener(
		'pointerdown',
		function () {
			kbd = false;
		},
		true
	);

	// The header field only opens the finder: no keyboard flash on phones, no half-typed text left behind.
	if (!inline) {
		Array.prototype.forEach.call(document.querySelectorAll('[data-motored-search-open] input[type="search"]'), function (field) {
			field.readOnly = true;
		});
	}

	document.addEventListener('motored:garage', syncGarage);
	window.addEventListener('pageshow', syncGarage);

	setTab(tab);
	}

	Array.prototype.forEach.call(document.querySelectorAll('[data-motored-global-search]'), function (root) {
		mount(root, true);
	});
	var legacy = document.getElementById('motored-finder');
	if (legacy && typeof legacy.showModal === 'function') {
		mount(legacy, false);
	}

	function activateHeader(which, bike) {
		var target = inlineHosts.find(function (host) { return host.visible(); });
		if (!target) { return false; }
		target.activate(which, bike);
		return true;
	}

	document.addEventListener('motored:global-search-focus', function (event) {
		activateHeader(event.detail && event.detail.tab);
	});

	// Home search supplies the already confirmed motorcycle; direct catalog fallback remains available.
	window.motoredFinderOpenBike = function (bike) {
		if (!C.bikes || !bike || !bike.slug) { return false; }
		if (activateHeader('moto', bike)) { return true; }
		if (!legacyOpen) { return false; }
		legacyOpen('moto', undefined, bike);
		return true;
	};
})();
