/**
 * Motored storefront helpers shared by the Compatibility selector, the home search and the Compatibility tab.
 *
 * - motoredUi.norm() / compact(): accent and spacing insensitive text (mirrors Support\SearchText).
 * - motoredUi.track(): optional legacy dataLayer events, independent of Umami.
 * - motoredUi.trackAnalytics(): private semantic signal for the analytics bridge.
 * - motoredUi.cascade(): brand -> model -> year -> version selects backed by the Compatibility REST API. The year
 *   select lists single years (yearOptions(): "2017+" becomes 2017 … this year); the version select only shows when
 *   several versions cover the chosen year (versionsForYear()).
 *
 * Vanilla, no dependencies, loaded with `defer`.
 */
(function () {
	'use strict';

	var FILTER_MIN = 30;
	var brandsPromise = null;

	function cfg() {
		return window.motoredCompatCfg || window.motoredFiltersCfg || {};
	}

	function norm(s) {
		return String(s == null ? '' : s)
			.toLowerCase()
			.normalize('NFD')
			.replace(/[̀-ͯ]/g, '')
			.replace(/\s+/g, ' ')
			.trim();
	}

	function compact(s) {
		return norm(s).replace(/[\s\-._/]+/g, '');
	}

	/** Same rule as SearchText::matches(): whole compact query, or every token (plain or compact). */
	function matches(haystack, query) {
		var q = norm(query);
		if (!q) {
			return true;
		}
		var whole = compact(query);
		if (whole && haystack.indexOf(whole) > -1) {
			return true;
		}
		return q.split(' ').every(function (tok) {
			return !tok || haystack.indexOf(tok) > -1 || haystack.indexOf(compact(tok)) > -1;
		});
	}

	function trackAnalytics(name, data) {
		document.dispatchEvent(new CustomEvent('motored-analytics', { detail: { name: name, data: data || {} } }));
	}

	function track(name, data) {
		if (!cfg().events || !Array.isArray(window.dataLayer)) {
			return;
		}
		var ev = { event: 'motored_' + name };
		for (var k in data || {}) {
			ev[k] = data[k];
		}
		window.dataLayer.push(ev);
	}

	function restUrl(base, path) {
		var url = new URL(base, window.location.href);
		if (url.searchParams.has('rest_route')) {
			url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + path);
		} else {
			url.pathname = url.pathname.replace(/\/$/, '') + path;
		}
		return url.href;
	}

	function getJson(url) {
		return fetch(url, { credentials: 'omit' }).then(function (r) {
			if (!r.ok) {
				throw new Error('HTTP ' + r.status);
			}
			return r.json();
		});
	}

	function fillSelect(select, items, placeholder, disabled) {
		var current = select.value;
		select.textContent = '';
		var first = document.createElement('option');
		first.value = '';
		first.textContent = placeholder || '';
		select.appendChild(first);
		var keep = false;
		items.forEach(function (it) {
			var o = document.createElement('option');
			o.value = it.v;
			o.textContent = it.l;
			if (it.v === current) {
				keep = true;
			}
			select.appendChild(o);
		});
		select.value = keep ? current : '';
		select.disabled = disabled != null ? !!disabled : !items.length;
	}

	/**
	 * Adds (or removes) a native "type to filter" box above long selects; options are rebuilt, never hidden
	 * (hidden <option> is not supported everywhere).
	 */
	function setFilterable(select, items, placeholder, label) {
		var box = select.previousElementSibling;
		var has = box && box.classList && box.classList.contains('motored-cascade__filter');
		if (items.length <= FILTER_MIN) {
			if (has) {
				box.remove();
			}
			return;
		}
		if (!has) {
			box = document.createElement('input');
			box.type = 'search';
			box.className = 'motored-cascade__filter';
			box.autocomplete = 'off';
			box.placeholder = label || '';
			box.setAttribute('aria-label', label || '');
			select.parentNode.insertBefore(box, select);
		}
		box.value = '';
		box.oninput = function () {
			var q = box.value;
			fillSelect(
				select,
				items.filter(function (it) {
					return matches(it.h, q);
				}),
				placeholder,
				false
			);
		};
	}

	/**
	 * Wires a brand/model/year/version cascade.
	 *
	 * @param {Object} o Elements and options: brand, model, year, variant, variantWrap, submit, t (i18n),
	 *                   base (REST base), lazy (bool), message(text, isError), onVariant(bool), onReady(slug).
	 * @return {{slug: function(): string, reset: function(): void, load: function(): void}}
	 */
	function cascade(o) {
		var t = o.t || {};
		var versions = [];
		var slug = '';
		var brandSeq = 0;
		var modelSeq = 0;
		var loaded = false;
		var loading = false;
		var msg = o.message || function () {};

		function setVariant(on) {
			if (o.variantWrap) {
				o.variantWrap.hidden = !on;
			}
			if (o.onVariant) {
				o.onVariant(on);
			}
		}

		function setSlug(s) {
			slug = s || '';
			if (o.submit) {
				o.submit.disabled = !slug;
			}
		}

		function resetYears() {
			versions = [];
			setSlug('');
			fillSelect(o.year, [], t.yearPlaceholder, true);
			setVariant(false);
			if (o.variant) {
				o.variant.textContent = '';
			}
		}

		function load() {
			if (loaded || loading) {
				return;
			}
			loading = true;
			msg('');
			fillSelect(o.brand, [], t.loading || t.brandPlaceholder, true);
			brandsPromise = brandsPromise || getJson(restUrl(o.base, '/compat/brands'));
			brandsPromise
				.then(function (d) {
					loading = false;
					loaded = true;
					var list = (d.brands || []).map(function (x) {
						return { v: String(x.id), l: x.name, h: compact(x.name) + ' ' + norm(x.name) };
					});
					fillSelect(o.brand, list, t.brandPlaceholder, false);
					setFilterable(o.brand, list, t.brandPlaceholder, t.filterList);
				})
				.catch(function () {
					loading = false;
					brandsPromise = null;
					fillSelect(o.brand, [], t.brandPlaceholder, false);
					msg(t.loadSelectErr || '', true);
				});
		}

		o.brand.addEventListener('focus', load);
		o.brand.addEventListener('pointerdown', load);
		o.brand.addEventListener('change', function () {
			msg('');
			var seq = ++brandSeq;
			++modelSeq;
			resetYears();
			if (!o.brand.value) {
				fillSelect(o.model, [], t.modelPlaceholder, true);
				return;
			}
			fillSelect(o.model, [], t.loading || t.modelPlaceholder, true);
			getJson(restUrl(o.base, '/compat/brands/' + encodeURIComponent(o.brand.value) + '/models'))
				.then(function (d) {
					if (seq !== brandSeq) {
						return;
					}
					var list = (d.models || []).map(function (x) {
						return { v: String(x.id), l: x.name, h: compact(x.name) + ' ' + norm(x.name) };
					});
					fillSelect(o.model, list, list.length ? t.modelPlaceholder : t.noModels || t.modelPlaceholder, !list.length);
					setFilterable(o.model, list, t.modelPlaceholder, t.filterList);
				})
				.catch(function () {
					if (seq !== brandSeq) {
						return;
					}
					fillSelect(o.model, [], t.modelPlaceholder, true);
					msg(t.loadSelectErr || '', true);
				});
		});

		o.model.addEventListener('change', function () {
			msg('');
			var seq = ++modelSeq;
			resetYears();
			if (!o.model.value) {
				return;
			}
			fillSelect(o.year, [], t.loading || t.yearPlaceholder, true);
			getJson(restUrl(o.base, '/compat/models/' + encodeURIComponent(o.model.value) + '/years'))
				.then(function (d) {
					if (seq !== modelSeq) {
						return;
					}
					versions = d.versions || [];
					var years = yearOptions(versions).map(function (y) {
						return { v: y, l: y };
					});
					fillSelect(o.year, years, t.yearPlaceholder, false);
					if (years.length === 1) {
						o.year.value = years[0].v;
						o.year.dispatchEvent(new Event('change'));
					}
				})
				.catch(function () {
					if (seq !== modelSeq) {
						return;
					}
					fillSelect(o.year, [], t.yearPlaceholder, true);
					msg(t.loadSelectErr || '', true);
				});
		});

		o.year.addEventListener('change', function () {
			setSlug('');
			setVariant(false);
			if (!o.year.value) {
				return;
			}
			// One version covers the year: done. Several (overlapping ranges, named variants): the version select.
			var match = versionsForYear(versions, o.year.value);
			if (match.length === 1) {
				setSlug(match[0].slug);
			} else if (match.length > 1 && o.variant) {
				setVariant(true);
				fillSelect(
					o.variant,
					match.map(function (x) {
						return { v: x.slug, l: x.variant || x.years };
					}),
					t.varPlaceholder,
					false
				);
			}
		});

		if (o.variant) {
			o.variant.addEventListener('change', function () {
				setSlug(o.variant.value);
			});
		}

		if (!o.lazy) {
			load();
		}

		return {
			slug: function () {
				return slug;
			},
			load: load,
			reset: function () {
				o.brand.value = '';
				var f = o.brand.previousElementSibling;
				if (f && f.classList && f.classList.contains('motored-cascade__filter') && f.value) {
					f.value = '';
					f.dispatchEvent(new Event('input'));
				}
				fillSelect(o.model, [], t.modelPlaceholder, true);
				resetYears();
			},
		};
	}

	/**
	 * [first, last] year of a version ({ year_from, year_to }; year_to 0 = still produced, up to this year).
	 * Null when the version has no usable numbers (then its label is listed as is).
	 */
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

	/**
	 * The admin keeps year ranges ("2017–2020", "2017+"); the shopper picks the single year of their motorcycle.
	 * Returns every year covered by the versions, newest first, as strings.
	 */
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

	/** Versions that cover a year from yearOptions() (several when ranges overlap or a year has variants). */
	function versionsForYear(versions, year) {
		var y = String(year);
		var n = parseInt(y, 10);
		return (versions || []).filter(function (v) {
			var r = yearRange(v);
			return r ? String(n) === y && n >= r[0] && n <= r[1] : String((v && v.years) || '') === y;
		});
	}

	/** Runs fn once the element is (or becomes) visible: lazy REST loading for hidden tabs/below-the-fold forms. */
	function whenVisible(el, fn) {
		var done = false;
		function run() {
			if (!done) {
				done = true;
				fn();
			}
		}
		if (!el || !('IntersectionObserver' in window)) {
			run();
			return run;
		}
		var io = new IntersectionObserver(function (entries) {
			if (entries.some(function (e) {
				return e.isIntersecting;
			})) {
				io.disconnect();
				run();
			}
		});
		io.observe(el);
		return run;
	}

	window.motoredUi = {
		norm: norm,
		compact: compact,
		matches: matches,
		track: track,
		trackAnalytics: trackAnalytics,
		restUrl: restUrl,
		getJson: getJson,
		fillSelect: fillSelect,
		cascade: cascade,
		yearOptions: yearOptions,
		versionsForYear: versionsForYear,
		whenVisible: whenVisible,
	};
})();
