/**
 * Full-screen tire finder (contract 2.0): any [data-motored-search-open] element opens #motored-finder.
 * Motorcycle tab: type a brand or model (GET /finder/bikes, debounced) > year (when the model has several versions)
 * > front / rear / both / kit (counts from /compat/bike/{slug}) > summary with "Show tires" (?moto=…&pos=…, saved in
 * Mi Garage). Size tab: /filters/sizes (unit sizes + kit pairs) loads once and is filtered here > summary with the
 * catalog filter link; "120/80-18 + 90/90-21" lists only the kits made of exactly those sizes (?kit_medida=).
 * The last summary is kept in this browser and shown again when the finder reopens; the placeholders type
 * themselves (not with reduced motion). Without <dialog> support the trigger stays a plain product search form.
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
	var phTyped = dlg.querySelector('[data-finder-placeholder-typed]');
	var phRest = dlg.querySelector('[data-finder-placeholder-rest]');
	var form = dlg.querySelector('[data-finder-form]');
	var chipsBox = dlg.querySelector('[data-finder-chips]');
	var label = dlg.querySelector('[data-finder-label]');
	var list = dlg.querySelector('[data-finder-list]');
	var result = dlg.querySelector('[data-finder-result]');
	var live = dlg.querySelector('[data-finder-live]');
	var tabs = Array.prototype.slice.call(dlg.querySelectorAll('[data-finder-tab]'));
	var STORE = 'motoredFinderLast';
	var reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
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
	var pendingChoose = false; // Enter pressed while the list for the typed text was still loading.

	if (fieldWrap && phBox && phTyped && phRest) {
		fieldWrap.classList.add('has-wrap-placeholder');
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

	function getJson(url) {
		if (!memo[url]) {
			memo[url] = fetch(url, { credentials: 'same-origin' }).then(function (r) {
				if (!r.ok) {
					throw new Error('HTTP ' + r.status);
				}
				return r.json();
			});
			memo[url].catch(function () {
				delete memo[url];
			});
		}
		return memo[url];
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
		if (value) {
			data.value = String(value);
		}
		if (typed) {
			data.search_term = typed;
		}
		track('search_suggestion_select', data);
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
	}

	function highlight(i) {
		active = i;
		Array.prototype.forEach.call(list.children, function (li, n) {
			var on = n === i;
			li.classList.toggle('is-active', on);
			li.setAttribute('aria-selected', on ? 'true' : 'false');
			if (on) {
				input.setAttribute('aria-activedescendant', li.id);
				li.scrollIntoView({ block: 'nearest' });
			}
		});
		if (i < 0) {
			input.removeAttribute('aria-activedescendant');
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
		input.removeAttribute('aria-activedescendant');
		live.textContent = opts.length ? String(T.results || '').replace('%d', opts.length) : '';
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
		});
		var ph = input.getAttribute(name === 'moto' ? 'data-moto' : 'data-size') || '';
		input.placeholder = ph;
		if (phTyped && phRest) {
			phTyped.textContent = reduceMotion ? ph : '';
			phRest.textContent = reduceMotion ? '' : ph;
		}
		dlg.setAttribute('data-tab', name);
	}

	tabs.forEach(function (b, i) {
		b.addEventListener('click', function () {
			setTab(b.getAttribute('data-finder-tab'));
			restart();
			typing.kick();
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
				picked('search', '');
				location.href = link(C.home, { s: q, post_type: 'product' });
			},
		};
	}

	/* ---------- motorcycle ---------- */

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

	function motoList() {
		var q = input.value.trim();
		var mine = ++seq;
		clearTimeout(timer);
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
			getJson(link(C.bikes, { q: q }))
				.then(function (d) {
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
					setLabel(models.length ? T.pickBike : T.noBikes);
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
					opts.push(searchAll(q));
					setOptions(opts);
					chooseIfPending();
				})
				.catch(function () {
					if (mine === seq) {
						busy(false);
						setLabel(T.error);
						setOptions([searchAll(q)]);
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
		input.focus();
	}

	/** pos (optional): go straight to that summary once the counts arrive (reopening a kept search). */
	function pickVersion(v, pos) {
		state.version = v;
		var mine = ++seq;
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
					motoResult('');
					return;
				}
				if (typeof pos === 'string' && pos && c[pos]) {
					motoResult(pos);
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
				input.focus();
			})
			.catch(function () {
				if (mine === seq) {
					busy(false);
					setLabel(T.error);
				}
			});
	}

	function posName(key) {
		return { front: T.posFront, rear: T.posRear, kit: T.posKit }[key] || '';
	}

	function motoResult(pos) {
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
		showResult(facts, n, link(C.shop, { moto: p.slug, pos: pos }), p.pageUrl || '', function () {
			track('moto_select', { moto: String(p.slug || ''), source: 'finder' });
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
		setLabel(opts.length ? T.pickSize : T.noSizes);
		if (q.length >= 2) {
			opts.push(searchAll(q));
		}
		setOptions(opts);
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
			track('size_search', { width: String(c.w), profile: String(c.p || ''), rim: String(c.r), tire_size: c.w + (c.p ? '/' + c.p : '') + '-' + c.r });
		});
	}

	function rimResult(r, n) {
		var q = {};
		q['filter_' + C.attrs.r] = r;
		q['query_type_' + C.attrs.r] = 'or';
		state = { rim: r };
		save({ kind: 'rim', r: r });
		showResult([[T.rim, r]], n, link(C.shop, q), '', function () {
			track('size_search', { width: '', profile: '', rim: String(r) });
		});
	}

	function kitResult(kit) {
		state = { kit: kit };
		save({ kind: 'kit', k: kit.k });
		showResult([[T.kit, kit.label], [T.posFront, kit.f], [T.posRear, kit.r]], kit.n, link(C.shop, { kit_medida: kit.k }), '', function () {
			track('size_search', { width: '', profile: '', rim: '', tire_size: kit.label });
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
				Promise.resolve()
					.then(onGo)
					.catch(function () {})
					.then(function () {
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
		syncField();
		if (state.model || state.garage || state.bike || state.size || state.rim || state.kit) {
			state = {};
			showList();
			renderChips();
		}
		refresh();
	});

	input.addEventListener('keydown', function (e) {
		var count = rows.length;
		if (e.key === 'ArrowDown' && count) {
			e.preventDefault();
			highlight((active + 1) % count);
		} else if (e.key === 'ArrowUp' && count) {
			e.preventDefault();
			highlight(active <= 0 ? count - 1 : active - 1);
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
		var q = input.value.trim();
		if (q.length >= 2) {
			searchAll(q).act();
		}
	}

	/* ---------- open / close ---------- */

	function open(which, text) {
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
		showList();
		renderChips();
		document.documentElement.classList.add('motored-finder-lock');
		dlg.showModal();
		input.focus();
		var last = typeof text === 'string' && text ? null : saved();
		if (last && (!which || which === (last.kind === 'moto' ? 'moto' : 'size'))) {
			restore(last);
		} else {
			refresh();
		}
		typing.kick();
		document.dispatchEvent(new CustomEvent('motored:finder-open', { detail: { tab: tab } }));
	}

	dlg.addEventListener('close', function () {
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

	// The header field only opens the finder: no keyboard flash on phones, no half-typed text left behind.
	var heads = Array.prototype.slice.call(document.querySelectorAll('[data-motored-search-open] input[type="search"]'));
	heads.forEach(function (field) {
		field.readOnly = true;
	});

	/* ---------- placeholders that type themselves over the faint full text ---------- */

	/**
	 * Keeps the full placeholder always visible in a translucent tone while highlighting characters
	 * letter by letter in stronger contrast with a gliding caret bar. One timer for every field;
	 * idles while the tab is hidden and stays static with reduced motion.
	 */
	var typing = (function () {
		function makeHeaderOverlay(f) {
			var wrap = f.parentNode;
			if (!wrap || !wrap.classList || !wrap.classList.contains('motored-search__smart-wrap')) {
				return null;
			}
			var box = el('span', 'motored-search__placeholder');
			box.setAttribute('aria-hidden', 'true');
			var inner = el('span', 'motored-search__placeholder-text');
			var typed = el('span', 'motored-search__placeholder-typed');
			var caret = el('span', 'motored-search__placeholder-caret', '\u2060');
			var rest = el('span', 'motored-search__placeholder-rest');
			inner.appendChild(typed);
			inner.appendChild(caret);
			inner.appendChild(rest);
			box.appendChild(inner);
			wrap.appendChild(box);
			wrap.classList.add('has-typed-placeholder');
			return { wrap: wrap, box: box, typed: typed, rest: rest };
		}

		heads.forEach(function (f) {
			f.setAttribute('data-placeholder', f.placeholder || '');
		});
		var fields = heads.map(function (f) {
			var overlay = makeHeaderOverlay(f);
			return {
				el: f,
				box: overlay ? overlay.box : null,
				typed: overlay ? overlay.typed : null,
				rest: overlay ? overlay.rest : null,
				text: function () {
					return f.getAttribute('data-placeholder') || '';
				},
			};
		});
		fields.push({
			el: input,
			finder: true,
			box: phBox,
			typed: phTyped,
			rest: phRest,
			text: function () {
				return input.getAttribute(tab === 'moto' ? 'data-moto' : 'data-size') || '';
			},
		});
		var step = 0;
		var timer = 0;
		function live(f) {
			return f.finder ? dlg.open : !dlg.open && f.el.offsetParent !== null;
		}
		function setTwoTone(f, text, n, holding) {
			f.el.placeholder = text;
			if (!f.typed || !f.rest) {
				var caret = document.activeElement === f.el ? '' : '|';
				f.el.placeholder = n <= text.length ? text.slice(0, n) + (n < text.length ? caret : '') : '';
				return;
			}
			var cut = Math.max(0, Math.min(n, text.length));
			f.typed.textContent = text.slice(0, cut);
			f.rest.textContent = text.slice(cut);
			if (f.box) {
				f.box.hidden = !!f.el.value;
				f.box.classList.toggle('is-holding', !!holding);
			}
		}
		function paint() {
			var any = false;
			var longest = 0;
			fields.forEach(function (f) {
				var text = f.text();
				if (!live(f) || f.el.value) {
					setTwoTone(f, text, f.el.value ? 0 : (reduceMotion ? text.length : 0), false);
					return;
				}
				any = true;
				longest = Math.max(longest, text.length);
				setTwoTone(f, text, step, step >= text.length);
			});
			return { any: any, longest: longest };
		}
		function tick() {
			timer = 0;
			if (document.hidden) {
				return;
			}
			var r = paint();
			if (!r.any) {
				timer = setTimeout(tick, 1500);
				return;
			}
			var delay = 80;
			if (step >= r.longest) {
				delay = 1800; // hold with full phrase highlighted
				step = -1;
			}
			step++;
			timer = setTimeout(tick, delay);
		}
		function kick() {
			if (reduceMotion) {
				fields.forEach(function (f) {
					setTwoTone(f, f.text(), f.text().length, false);
				});
				return;
			}
			clearTimeout(timer);
			step = 0;
			tick();
		}
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden && !timer) {
				kick();
			}
		});
		input.addEventListener('input', function () {
			if (!input.value) {
				kick();
			}
		});
		return { kick: kick };
	})();

	setTab(tab);
	typing.kick();
})();
