/**
 * Full-screen tire finder (contract 2.0): any [data-motored-search-open] element opens #motored-finder.
 * Motorcycle tab: type a brand or model (GET /finder/bikes, debounced) > year (when the model has several versions)
 * > front / rear / both / kit (counts from /compat/bike/{slug}) > summary with "Show tires" (?moto=…&pos=…, saved in
 * Mi Garage). Size tab: /filters/sizes (unit sizes + kit pairs) loads once and is filtered here > summary with the
 * catalog filter link; "120/80-18 + 90/90-21" lists only the kits made of exactly those sizes (?kit_medida=).
 * The last summary is kept in this browser and shown again when the finder reopens (a kept motorcycle that no longer
 * exists, HTTP 404, is forgotten and the first step shows). Text with no motorcycle or size match offers the tire
 * brands from the sizes payload (?product_brand=) before the whole-catalog search.
 * Loading: the dialog stylesheet (cfg.css) is injected on first intent (hover, focus, touch) or on idle and opening
 * waits for it (max 1.5 s) when it is not in yet. The public GET endpoints go without cookies; typing fires fewer
 * requests (size-looking text skips /finder/bikes, queries that extend a known empty one are answered locally, the
 * previous in-flight request is aborted). Analytics: finder_open, search_suggestion_select, moto_select, size_search
 * and search_no_results (a miss is reported once it stayed on screen 1.2 s, or when the finder closes or the visitor
 * leaves for the catalog search). Focus after a choice rests on the listbox (aria-activedescendant on list and field).
 * Without `<dialog>` support the trigger stays a plain product search form.
 */
(function () {
	'use strict';
	var C = window.motoredFinderCfg;
	var dlg = document.getElementById('motored-finder');
	if (!C || !dlg || typeof dlg.showModal !== 'function') {
		return;
	}
	var T = C.i18n || {};
	var input = dlg.querySelector('[data-finder-input]');
	var fieldWrap = dlg.querySelector('[data-finder-field]');
	var phBox = dlg.querySelector('[data-finder-placeholder]');
	var form = dlg.querySelector('[data-finder-form]');
	var chipsBox = dlg.querySelector('[data-finder-chips]');
	var label = dlg.querySelector('[data-finder-label]');
	var list = dlg.querySelector('[data-finder-list]');
	var result = dlg.querySelector('[data-finder-result]');
	var live = dlg.querySelector('[data-finder-live]');
	var tabs = Array.prototype.slice.call(dlg.querySelectorAll('[data-finder-tab]'));
	var STORE = 'motoredFinderLast';
	var tab = C.bikes ? 'moto' : 'size';
	var state = {};
	var rows = [];
	var active = -1;
	var seq = 0;
	var timer = 0;
	var memo = {};
	var sizesPromise = null;
	var sizes = null;
	var kits = [];
	var brands = []; // Tire brands { s, l, c } from the sizes payload (optional).
	var body = dlg.querySelector('[role="tabpanel"]');
	var pendingChoose = false; // Enter pressed while the list for the typed text was still loading.
	var bikeCtl = null; // AbortController of the in-flight /finder/bikes request.
	var bikeUrl = '';
	var bikeBusy = false;
	var dead = []; // Normalized queries that returned no model and nothing more: longer ones cannot match either.
	var kbd = false; // Last interaction was the keyboard (not a pointer).
	var cssPromise = null;
	var cssReady = !C.css;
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
	var lastList = null; // { text, n, intent } of the last reported list, for search_abandon.

	if (fieldWrap && phBox) {
		fieldWrap.classList.add('has-wrap-placeholder');
	}
	dlg.tabIndex = -1;
	list.tabIndex = -1;

	/** Takes focus off the field (closes the phone keyboard) onto the list, or the dialog when there is no list. */
	function blurInput() {
		input.blur();
		if (!dlg.open) {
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

	function tires(n) {
		return n === 1 ? T.tireOne : String(T.tireMany || '%d').replace('%d', n);
	}

	/** Search terms for analytics: no URLs, e-mails or phone-like numbers. */
	function term(raw) {
		var t = String(raw || '').replace(/\s+/g, ' ').trim();
		if (t.length < 2 || t.length > 60 || /[\u0000-\u001f\u007f<>@]|:\/\/|\bwww\.|^[=+\-@]|\d{7,}|(?:\d[\s._()+-]*){8,}/i.test(t)) {
			return '';
		}
		return t.toLowerCase();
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
		var data = { type: type, source: 'finder' };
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
		var data = { source: 'finder', search_term: t, tab: forTab };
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
		missTimer = setTimeout(flushMiss, 1200);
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

	/* ---------- list, label, chips ---------- */

	function setLabel(text) {
		label.textContent = text || '';
		label.hidden = !text;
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
		Array.prototype.forEach.call(list.children, function (li, n) {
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

	/** Options: { main, rest, meta, cls, search, act }. */
	function setOptions(opts) {
		rows = opts;
		active = -1;
		list.textContent = '';
		opts.forEach(function (o, i) {
			var li = el('li', 'motored-finder__option' + (o.cls ? ' ' + o.cls : ''));
			li.id = 'motored-finder-o' + i;
			li.setAttribute('role', 'option');
			li.setAttribute('aria-selected', 'false');
			if (o.main) {
				li.appendChild(el('span', 'motored-finder__main', o.main));
			}
			if (o.rest) {
				li.appendChild(el('span', 'motored-finder__rest', o.rest));
			}
			if (o.meta) {
				li.appendChild(el('span', 'motored-finder__meta', o.meta));
			}
			li.addEventListener('click', o.act);
			list.appendChild(li);
		});
		list.hidden = !opts.length;
		list.scrollTop = 0;
		input.setAttribute('aria-expanded', opts.length ? 'true' : 'false');
		setActive('');
		live.textContent = opts.length ? String(T.results || '').replace('%d', opts.length) : '';
		// Focus left on the dialog (phone keyboard closed after a choice): move it to the list so screen readers follow.
		var at = document.activeElement;
		if (opts.length && dlg.open && (at === dlg || at === document.body || at === list)) {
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

	function renderChips() {
		chipsBox.textContent = '';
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
			var many = m.versions.length > 1;
			chip(T.year, state.version ? state.version.years + (state.version.variant ? ' ' + state.version.variant : '') : T.allYears, many && state.version ? function () {
				pickModel(m);
			} : null);
		} else if (tab === 'moto' && state.garage) {
			chip(T.moto, state.garage.label, function () {
				input.value = '';
				restart();
			});
		}
		chipsBox.hidden = !chipsBox.children.length;
	}

	function showList() {
		dlg.classList.remove('is-result');
		result.hidden = true;
		result.textContent = '';
	}

	/** Back to the first step of the active tab, keeping the typed text. */
	function restart() {
		state = {};
		seq++;
		clearTimeout(timer);
		syncField();
		showList();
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
		input.placeholder = ph;
		if (phBox) {
			phBox.textContent = ph;
		}
		dlg.setAttribute('data-tab', name);
	}

	tabs.forEach(function (b, i) {
		b.addEventListener('click', function () {
			flushMiss();
			setTab(b.getAttribute('data-finder-tab'));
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
		if (tab === 'moto') {
			motoList();
		} else {
			sizeList();
		}
	}

	function searchAll(q) {
		return {
			main: String(T.searchAll || '%s').replace('%s', q),
			cls: 'is-search',
			search: true,
			act: function () {
				flushMiss();
				picked('search', '');
				location.href = link(C.home, { s: q, post_type: 'product' });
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
		var words = text.split(/\s+/).filter(function (w) {
			return w && !noiseSet[w];
		});
		return { bike: words.join(' '), usage: usage, tube: tube };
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
				location.href = link(C.shop, q);
			},
		};
	}

	function looksLikeSize(q) {
		return /^\d{2,3}(?:[\/\s.,x-]|$)/i.test(q) || /^(?:r|rodado|aro)\s*\d{2}$/i.test(q);
	}

	/* "TRK-502", "trk 502" and "Benelli TRK502" compare equal. */
	function squash(s) {
		return String(s || '')
			.toLowerCase()
			.normalize('NFD')
			.replace(/[^a-z0-9]/g, '');
	}

	/** Unmistakably a tire size ("120/70", "3.50-18", "rodado 17"): no model request needed. "120" alone is ambiguous. */
	function isSizeText(q) {
		return /^\d{2,3}\s*\/\s*\d{2,3}/.test(q) || /^\d{1,2}[.,]\d{2}\s*[-x\/r]?\s*\d{2}/i.test(q) || /^(?:rodado|aro)\s*\d{2}$/i.test(q);
	}

	function norm(q) {
		return String(q || '').toLowerCase().replace(/\s+/g, ' ').trim();
	}

	/** The server needs every typed token inside a model: a text that starts with a known empty query is empty too. */
	function knownEmpty(q) {
		var n = norm(q);
		return dead.some(function (d) {
			return n.indexOf(d) === 0;
		});
	}

	/** Tire brands whose name (or any word of it) starts with the typed text, accents, case and spaces ignored. */
	function brandsFor(q) {
		var sq = squash(q);
		if (!sq) {
			return [];
		}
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
				meta: tires(b.c),
				cls: 'is-brand',
				exact: squash(b.l) === sq,
				act: function () {
					flushMiss();
					picked('brand', b.l);
					var params = {};
					params[C.brandParam || 'product_brand'] = b.s;
					location.href = link(C.shop, params);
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
				}
				chooseIfPending();
			});
	}

	function showBikes(d, q, mine) {
		if (mine !== seq || tab !== 'moto' || state.model || state.garage) {
			return;
		}
		busy(false);
		var models = (d && d.models) || [];
		if (!models.length && !(d && d.more) && !knownEmpty(q)) {
			dead.push(norm(q));
		}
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
		var typed = squash(q);
		var opts = models.map(function (m) {
			return {
				main: m.brand,
				rest: m.model,
				meta: m.years,
				cls: 'is-bike',
				exact: squash(m.model) === typed || squash(m.brand + m.model) === typed,
				act: function () {
					picked('moto', m.brand + ' ' + m.model);
					pickModel(m);
				},
			};
		});
		var raw = input.value.trim();
		var usage = intentOf(raw).usage;
		if (usage) {
			opts.push(usageOption(usage));
		}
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
		if (q.length >= 2 && knownEmpty(q)) {
			showBikes({ models: [], more: 0 }, q, mine);
			return;
		}
		if (q.length < 2) {
			busy(false);
			var garage = window.Motored && window.Motored.garage && window.Motored.garage.active ? window.Motored.garage.active() : null;
			if (garage && garage.slug) {
				setLabel(T.yourBike);
				setOptions([
					{
						main: garage.label,
						cls: 'is-bike is-garage',
						act: function () {
							picked('garage', garage.label);
							state = { garage: garage };
							pickVersion({ slug: garage.slug, years: '', variant: '' });
						},
					},
				]);
			} else {
				setLabel(T.bikeHint);
				setOptions([]);
			}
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

	function pickModel(m) {
		state = { model: m };
		seq++;
		input.value = m.brand + ' ' + m.model;
		syncField();
		blurInput();
		if (m.versions.length === 1) {
			pickVersion(m.versions[0]);
			return;
		}
		showList();
		renderChips();
		setLabel(T.pickYear);
		setOptions(
			m.versions.map(function (v) {
				return {
					main: v.years,
					rest: v.variant,
					act: function () {
						pickVersion(v);
					},
				};
			})
		);
	}

	/** pos (optional): go straight to that summary once the counts arrive (reopening a kept search). */
	function pickVersion(v, pos) {
		state.version = v;
		var mine = ++seq;
		blurInput();
		showList();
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
					motoResult('', typeof pos === 'string');
					return;
				}
				if (typeof pos === 'string' && pos && c[pos]) {
					motoResult(pos, true);
					return;
				}
				var opts = [
					{ key: 'front', main: T.posFront, n: c.front || 0 },
					{ key: 'rear', main: T.posRear, n: c.rear || 0 },
					{ key: 'kit', main: T.posKit, n: c.kit || 0 },
				];
				setLabel(T.pickPos);
				setOptions(
					opts.map(function (o) {
						return {
							main: o.main,
							meta: o.n ? tires(o.n) : '',
							act: function () {
								motoResult(o.key);
							},
						};
					})
				);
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

	function posName(key) {
		return { front: T.posFront, rear: T.posRear, kit: T.posKit }[key] || '';
	}

	/** kept: the summary of a search kept from an earlier visit (its "no results" was reported back then). */
	function motoResult(pos, kept) {
		var p = state.bike || {};
		var c = p.counts || {};
		var n = (pos ? c[pos] : c.all) || 0;
		var facts = [[T.moto, p.label || '']];
		var oem = [];
		if (p.oem && p.oem.f) {
			oem.push(T.posFront + ' ' + p.oem.f);
		}
		if (p.oem && p.oem.r) {
			oem.push(T.posRear + ' ' + p.oem.r);
		}
		if (oem.length) {
			facts.push([T.oem, oem.join(' · ')]);
		}
		var posLabel = posName(pos);
		if (posLabel) {
			facts.push([T.position, posLabel]);
		}
		save({ kind: 'moto', model: state.model || null, version: state.version || null, garage: state.garage || null, pos: pos || '' });
		if (!n && p.slug && !kept) {
			var key = 'moto|' + p.slug + '|' + (pos || '');
			if (!missSeen[key]) {
				missSeen[key] = true;
				track('search_no_results', { source: 'finder', moto: String(p.slug) });
			}
		}
		showResult(facts, n, link(C.shop, { moto: p.slug, pos: pos }), p.pageUrl || '', function () {
			var data = { moto: String(p.slug || ''), source: 'finder' };
			if (pos) {
				data.position = pos;
			}
			track('moto_select', data);
			return window.motoredGarageSave ? window.motoredGarageSave(p) : null;
		});
	}

	/* ---------- tire size ---------- */

	function digits(s) {
		return String(s).toLowerCase().replace(/,/g, '.').replace(/[^0-9.]+/g, '-').replace(/^-+|-+$/g, '');
	}

	function loadSizes() {
		if (!sizesPromise) {
			sizesPromise = getJson(C.sizes)
				.then(function (d) {
					sizes = [];
					((d && d.sizes) || []).forEach(function (c) {
						var base = c.pl ? c.wl + '/' + c.pl + '-' + c.rl : c.wl + '-' + c.rl;
						var variants = c.d && c.d.length ? c.d : [{ l: base, k: '', c: c.c }];
						variants.forEach(function (v) {
							sizes.push({ label: v.l, k: v.k || '', n: parseInt(v.c, 10) || 0, multi: variants.length > 1, c: c, key: digits(v.l) });
						});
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

	function sizeOption(row) {
		return {
			main: row.label,
			meta: (C.kinds && C.kinds[row.k] ? C.kinds[row.k] + ' · ' : '') + tires(row.n),
			act: function () {
				picked('size', row.label);
				sizeResult(row);
			},
		};
	}

	/** "120/80-18 + 90/90-21", "120/80-18, 90" or two full sizes split by a space: the two typed parts. */
	function kitQuery(q) {
		var parts = q.split(/\s*[+,]\s*/).filter(Boolean);
		if (parts.length !== 2) {
			var m = /^(\d\S*[\/.-]\S+)\s+(\d\S*[\/.-]\S+)$/.exec(q);
			parts = m ? [m[1], m[2]] : null;
		}
		if (!parts || parts.length !== 2) {
			return null;
		}
		var a = digits(parts[0]);
		var b = digits(parts[1]);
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
			meta: tires(kit.n),
			cls: 'is-kit',
			exact: !!pair && ((kit.keys[0] === pair[0] && kit.keys[1] === pair[1]) || (kit.keys[1] === pair[0] && kit.keys[0] === pair[1])),
			act: function () {
				picked('kit', kit.label);
				kitResult(kit);
			},
		};
	}

	function sizeList() {
		var q = input.value.trim();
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
						setOptions(q.length >= 2 ? [searchAll(q)] : []);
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
					.map(sizeOption)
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
			kitOpts.push(searchAll(q));
			setOptions(kitOpts);
			if (!found.length) {
				missPending('size', q, { search_intent: 'kit' });
			} else {
				hitPending('size', q, found.length, { search_intent: 'kit' });
			}
			return;
		}
		var rim = /^(?:r|rodado|aro)?\s*(\d{2})$/i.exec(q);
		var qd = digits(q);
		var first = [];
		var rest = [];
		sizes.forEach(function (row) {
			if (!qd) {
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
						rimResult(rim[1], total);
					},
				});
			}
		}
		opts = opts.concat(first.concat(rest).slice(0, 60).map(sizeOption));
		// A complete size also lists the kits that carry it ("90/90-21" > its kits after the unit tires).
		if (qd.split('-').length >= 3) {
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
		// Letters and no size: the text may be a tire brand ("pirelli").
		var brandHits = !opts.length && /[a-z]/i.test(q) ? brandsFor(q) : [];
		if (brandHits.length) {
			setLabel(T.pickBrand);
			setOptions(brandOptions(brandHits, q).concat(searchAll(q)));
			hitPending('size', q, brandHits.length, { search_intent: 'brand' });
			return;
		}
		setLabel(opts.length ? T.pickSize : T.noSizes);
		if (q.length >= 2) {
			opts.push(searchAll(q));
		}
		setOptions(opts);
		var real = opts.filter(function (o) {
			return !o.search;
		}).length;
		if (!real) {
			missPending('size', q, { search_intent: 'size' });
		} else if (q.length >= 2) {
			hitPending('size', q, real, { search_intent: 'size' });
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

	function sizeResult(row) {
		var c = row.c;
		var facts = [[T.size, row.label], [T.width, c.wl]];
		if (c.pl) {
			facts.push([T.profile, c.pl]);
		}
		facts.push([T.rim, c.rl]);
		if (row.k && C.kinds && C.kinds[row.k]) {
			facts.push([T.kind, C.kinds[row.k]]);
		}
		state = { size: row };
		save({ kind: 'size', l: row.label });
		showResult(facts, row.n, link(C.shop, sizeQuery(c, row.multi ? row.k : '')), '', function () {
			var data = { source: 'finder', kind: 'size', width: String(c.w), rim: String(c.r), tire_size: c.w + (c.p ? '/' + c.p : '') + '-' + c.r };
			if (c.p) {
				data.profile = String(c.p);
			}
			track('size_search', data);
		});
	}

	function rimResult(r, n) {
		var q = {};
		q['filter_' + C.attrs.r] = r;
		q['query_type_' + C.attrs.r] = 'or';
		state = { rim: r };
		save({ kind: 'rim', r: r });
		showResult([[T.rim, r]], n, link(C.shop, q), '', function () {
			track('size_search', { source: 'finder', kind: 'rim', rim: String(r) });
		});
	}

	function kitResult(kit) {
		state = { kit: kit };
		save({ kind: 'kit', k: kit.k });
		showResult([[T.kit, kit.label], [T.posFront, kit.f], [T.posRear, kit.r]], kit.n, link(C.shop, { kit_medida: kit.k }), '', function () {
			track('size_search', { source: 'finder', kind: 'kit', kit_sizes: kit.label });
		});
	}

	/** Shows the kept summary again (fresh counts); falls back to the first step when it no longer exists. */
	function restore(s) {
		busy(true);
		setLabel('');
		setOptions([]);
		if (s.kind === 'moto' && C.bikes && s.version && s.version.slug) {
			setTab('moto');
			state = { model: s.model || null, garage: s.garage || null };
			input.value = s.model ? s.model.brand + ' ' + s.model.model : '';
			syncField();
			pickVersion(s.version, String(s.pos || ''));
			return;
		}
		setTab('size');
		loadSizes()
			.then(function () {
				var hit = null;
				if (s.kind === 'size') {
					hit = sizes.filter(function (row) {
						return row.label === s.l;
					})[0];
					if (hit) {
						input.value = hit.label;
						syncField();
						sizeResult(hit);
						return;
					}
				} else if (s.kind === 'kit') {
					hit = kits.filter(function (k) {
						return k.k === s.k;
					})[0];
					if (hit) {
						input.value = hit.label;
						syncField();
						kitResult(hit);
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
						input.value = String(s.r);
						syncField();
						rimResult(String(s.r), total);
						return;
					}
				}
				forget();
				busy(false);
				refresh();
			})
			.catch(function () {
				busy(false);
				refresh();
			});
	}

	/* ---------- summary ---------- */

	function showResult(facts, n, href, pageUrl, onGo) {
		seq++;
		busy(false);
		result.textContent = '';
		var back = el('button', 'motored-finder__back');
		back.type = 'button';
		back.setAttribute('aria-label', T.edit);
		back.appendChild(el('span', 'motored-finder__back-text', T.edit));
		back.addEventListener('click', function () {
			if (state.bike && (state.bike.counts || {}).all) {
				showList();
				var v = state.version;
				var m = state.model;
				var g = state.garage;
				state = { model: m, garage: g };
				pickVersion(v);
			} else if (state.model && state.model.versions.length > 1) {
				pickModel(state.model);
			} else {
				restart();
			}
		});
		var again = el('button', 'motored-finder__new', T.newSearch);
		again.type = 'button';
		again.addEventListener('click', function () {
			forget();
			input.value = '';
			restart();
		});
		var nav = el('div', 'motored-finder__nav');
		nav.appendChild(back);
		nav.appendChild(again);
		result.appendChild(nav);
		result.appendChild(el('p', 'motored-finder__summary-title', T.searched));
		var dl = el('dl', 'motored-finder__facts');
		facts.forEach(function (f) {
			var row = el('div', 'motored-finder__fact');
			row.appendChild(el('dt', '', f[0]));
			row.appendChild(el('dd', '', f[1]));
			dl.appendChild(row);
		});
		result.appendChild(dl);
		var cta = el('div', 'motored-finder__cta' + (n ? '' : ' is-empty'));
		var text = el('p', 'motored-finder__cta-text');
		var go = null;
		if (n) {
			var parts = String(n === 1 ? T.matchOne : T.matchMany).split('{n}');
			text.appendChild(document.createTextNode(parts[0] || ''));
			text.appendChild(el('strong', 'motored-finder__count', tires(n)));
			text.appendChild(document.createTextNode(parts[1] || ''));
			go = el('a', 'motored-finder__show', T.show);
			go.href = href;
			go.addEventListener('click', function (e) {
				if (e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
					return;
				}
				e.preventDefault();
				go.classList.add('is-pending');
				go.setAttribute('aria-busy', 'true');
				// Never hold the visitor on the Mi Garage POST: go after it ends or after 1.2 s, whichever comes first.
				Promise.race([
					Promise.resolve()
						.then(onGo)
						.catch(function () {}),
					new Promise(function (resolve) {
						setTimeout(resolve, 1200);
					}),
				]).then(function () {
					location.href = href;
				});
			});
		} else {
			text.textContent = T.noMatch;
		}
		cta.appendChild(text);
		if (go) {
			cta.appendChild(go);
		}
		result.appendChild(cta);
		if (pageUrl) {
			var page = el('a', 'motored-finder__page', T.bikePage);
			page.href = pageUrl;
			result.appendChild(page);
		}
		setLabel('');
		setOptions([]);
		dlg.classList.add('is-result');
		result.hidden = false;
		(go || back).focus();
	}

	/* ---------- input ---------- */

	input.addEventListener('input', function () {
		pendingChoose = false;
		cancelMiss();
		syncField();
		if (state.model || state.garage || state.bike || state.size || state.rim || state.kit) {
			state = {};
			showList();
			renderChips();
		}
		refresh();
	});

	document.addEventListener('keydown', function (e) {
		if (!dlg.open || dlg.classList.contains('is-result') || !rows.length) {
			return;
		}
		var count = rows.length;
		if (e.key === 'ArrowDown') {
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
		var listing = (tab === 'moto' && !state.model && !state.garage) || (tab === 'size' && !sizes);
		if (dlg.classList.contains('is-loading') && listing && !dlg.classList.contains('is-result')) {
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
		if (real.length === 1 || exact.length === 1) {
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

	/** Opens at once when the stylesheet is in (keeps focus inside the click, so phone keyboards open); else waits for it. */
	function open(which, text) {
		if (dlg.open || opening) {
			return;
		}
		if (cssReady) {
			show(which, text);
			return;
		}
		opening = true;
		var go = function () {
			if (opening) {
				opening = false;
				show(which, text);
			}
		};
		ensureCss().then(go);
		setTimeout(go, 1500);
	}

	function show(which, text) {
		if (dlg.open) {
			return;
		}
		if ((which === 'moto' && C.bikes) || which === 'size') {
			setTab(which);
		}
		if (typeof text === 'string') {
			input.value = text;
		}
		syncField();
		state = {};
		chose = false;
		lastList = null;
		showList();
		renderChips();
		document.documentElement.classList.add('motored-finder-lock');
		dlg.showModal();
		var last = typeof text === 'string' && text ? null : saved();
		if (last && (!which || which === (last.kind === 'moto' ? 'moto' : 'size'))) {
			restore(last);
		} else {
			input.focus();
			refresh();
		}
		track('finder_open', { tab: tab });
		document.dispatchEvent(new CustomEvent('motored:finder-open', { detail: { tab: tab } }));
	}

	dlg.addEventListener('close', function () {
		flushMiss();
		// Typed, saw a list, chose nothing: what was looked for and not followed.
		var typed = term(input.value);
		if (typed && !chose && !dlg.classList.contains('is-result')) {
			var ab = { source: 'finder', search_term: typed, tab: tab };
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
		document.documentElement.classList.remove('motored-finder-lock');
		document.dispatchEvent(new CustomEvent('motored:finder-close'));
	});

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
		if (!h || dlg.open || e.target.tagName !== 'INPUT' || e.ctrlKey || e.metaKey || e.altKey) {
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
	if (document.readyState === 'complete') {
		idleCss();
	} else {
		window.addEventListener('load', idleCss);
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
	var heads = Array.prototype.slice.call(document.querySelectorAll('[data-motored-search-open] input[type="search"]'));
	heads.forEach(function (field) {
		field.readOnly = true;
	});

	setTab(tab);
})();
