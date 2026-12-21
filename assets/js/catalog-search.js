/**
 * Home search [motored_buscador layout="tabs|split"]: tabs (keyboard accessible), size cascade with stock counts and
 * motorcycle cascade (shared motored-ui.js). The header field (layout="smart") is search-finder.js. "Search" on the
 * motorcycle cascade opens that finder on its front / rear / kit step (window.motoredFinderOpenBike); without the
 * finder (checkout, no <dialog>) it still goes straight to the catalog (?moto=).
 * REST data is fetched only when a panel becomes visible.
 */
(function () {
	'use strict';
	var C = window.motoredFiltersCfg || {};
	var B = (C.restBase || '').replace(/\/$/, '');
	var T = C.i18n || {};
	var ui = window.motoredUi;
	var sizesPromise = null;
	if (!B || !ui) {
		return;
	}

	function restEndpoint(configured, path) {
		var url = new URL(configured || B, location.href);
		if (!configured) {
			if (url.searchParams.has('rest_route')) {
				url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + path);
			} else {
				url.pathname = url.pathname.replace(/\/$/, '') + path;
			}
		}
		return url;
	}

	function withQuery(url, query) {
		return url + (url.indexOf('?') > -1 ? '&' : '?') + query;
	}

	function message(el, text, isError) {
		if (!el) {
			return;
		}
		el.hidden = !text;
		el.textContent = text || '';
		el.className = 'motored-search__msg' + (text ? (isError ? ' is-error' : ' is-ok') : '');
	}

	function loadSizes() {
		if (sizesPromise) {
			return sizesPromise;
		}
		sizesPromise = ui
			.getJson(restEndpoint(C.sizesUrl, '/filters/sizes').href)
			.then(function (d) {
				var list = (d && d.sizes) || [];

				return list;
			})
			.catch(function (err) {
				sizesPromise = null;
				throw err;
			});
		return sizesPromise;
	}

	/** Distinct values with summed stock counts: "120 (14)". */
	function options(list, valueKey, labelKey) {
		var byValue = {};
		var out = [];
		list.forEach(function (row) {
			var v = row[valueKey];
			if (v === null || v === undefined || v === '') {
				return;
			}
			v = String(v);
			if (!byValue[v]) {
				byValue[v] = { v: v, label: String(row[labelKey] || v), n: 0 };
				out.push(byValue[v]);
			}
			byValue[v].n += parseInt(row.c, 10) || 0;
		});
		return out.map(function (o) {
			return { v: o.v, l: o.n ? o.label + ' (' + o.n + ')' : o.label };
		});
	}

	/* ---------- tabs (roving tabindex + arrow keys) ---------- */

	function initTabs(root) {
		var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-tab]'));
		var panels = root.querySelectorAll('[data-panel]');
		if (!tabs.length) {
			return;
		}
		function select(tab, focus) {
			tabs.forEach(function (x) {
				var on = x === tab;
				x.classList.toggle('is-active', on);
				x.setAttribute('aria-selected', on ? 'true' : 'false');
				x.tabIndex = on ? 0 : -1;
			});
			panels.forEach(function (p) {
				var on = p.dataset.panel === tab.dataset.tab;
				p.classList.toggle('is-active', on);
				p.hidden = !on;
			});
			if (focus) {
				tab.focus();
			}
		}
		tabs.forEach(function (tab, i) {
			tab.tabIndex = tab.getAttribute('aria-selected') === 'true' ? 0 : -1;
			tab.addEventListener('click', function () {
				select(tab, false);
			});
			tab.addEventListener('keydown', function (e) {
				var next = null;
				if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
					next = tabs[(i + 1) % tabs.length];
				} else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
					next = tabs[(i - 1 + tabs.length) % tabs.length];
				} else if (e.key === 'Home') {
					next = tabs[0];
				} else if (e.key === 'End') {
					next = tabs[tabs.length - 1];
				}
				if (next) {
					e.preventDefault();
					select(next, true);
				}
			});
		});
	}

	/* ---------- size cascade ---------- */

	function initSizes(root, shop) {
		var form = root.querySelector('[data-role="size-form"]');
		if (!form) {
			return;
		}
		var ws = form.querySelector('[data-role="width"]');
		var ps = form.querySelector('[data-role="profile"]');
		var rs = form.querySelector('[data-role="rim"]');
		var submit = form.querySelector('[data-role="size-submit"]');
		var msg = form.querySelector('[data-role="size-msg"]');
		var all = [];

		function sync() {
			var w = ws.value;
			var p = ps.value;
			var r = rs.value;
			var forW = all.filter(function (x) {
				return (!p || x.p === p) && (!r || x.r === r);
			});
			var forP = all.filter(function (x) {
				return (!w || x.w === w) && (!r || x.r === r);
			});
			var forR = all.filter(function (x) {
				return (!w || x.w === w) && (!p || x.p === p);
			});
			ui.fillSelect(ws, options(forW, 'w', 'wl'), T.widthPlaceholder, false);
			var pOpts = options(forP, 'p', 'pl');
			var noProfile = !!w && !pOpts.length;
			ui.fillSelect(ps, pOpts, noProfile ? T.noProfile : T.profilePlaceholder, noProfile);
			ui.fillSelect(rs, options(forR, 'r', 'rl'), T.rimPlaceholder, false);
			// The rim is required (width or profile alone match too many unrelated tires).
			submit.disabled = !rs.value;
		}

		function failed(text, isError) {
			[ws, ps, rs].forEach(function (s, i) {
				ui.fillSelect(s, [], [T.widthPlaceholder, T.profilePlaceholder, T.rimPlaceholder][i], true);
			});
			submit.disabled = true;
			message(msg, text, isError);
		}

		ui.whenVisible(form, function () {
			loadSizes()
				.then(function (list) {
					all = list;
					if (!list.length) {
						failed(T.noSizes || '', false);
						return;
					}
					message(msg, '');
					sync();
				})
				.catch(function () {
					failed(T.loadSelectErr || '', true);
				});
		});
		[ws, ps, rs].forEach(function (s) {
			s.addEventListener('change', sync);
		});
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var q = [];
			if (ws.value) {
				q.push('filter_ancho=' + encodeURIComponent(ws.value), 'query_type_ancho=or');
			}
			if (ps.value && !ps.disabled) {
				q.push('filter_perfil=' + encodeURIComponent(ps.value), 'query_type_perfil=or');
			}
			if (rs.value) {
				q.push('filter_rodado=' + encodeURIComponent(rs.value), 'query_type_rodado=or');
			}
			if (!q.length) {
				return;
			}
			ui.track('size_search', { width: ws.value, profile: ps.value, rim: rs.value });
			if (ui.trackAnalytics) {
				var prof = ps.disabled ? '' : ps.value;
				var sizePayload = { source: 'search', kind: 'size' };
				if (ws.value) { sizePayload.width = ws.value; }
				if (prof) { sizePayload.profile = prof; }
				if (rs.value) { sizePayload.rim = rs.value; }
				if (ws.value && rs.value) {
					sizePayload.tire_size = ws.value + (prof ? '/' + prof : '') + '-' + rs.value;
				}
				ui.trackAnalytics('size_search', sizePayload);
			}
			location.href = withQuery(shop, q.join('&'));
		});
	}

	/* ---------- motorcycle cascade ---------- */

	function saveAndGo(slug, url) {
		return ui
			.getJson(B + '/compat/bike/' + encodeURIComponent(slug))
			.then(function (p) {
				ui.track('moto_select', { moto: p.slug, source: 'search' });
				if (ui.trackAnalytics) { ui.trackAnalytics('moto_select', { moto: p.slug, source: 'search' }); }
				return window.motoredGarageSave ? window.motoredGarageSave(p) : null;
			})
			.catch(function () {})
			.then(function () {
				location.href = url;
			});
	}

	function initMoto(root, shop) {
		var form = root.querySelector('[data-role="moto-form"]');
		if (!form) {
			return;
		}
		var fields = form.querySelector('[data-role="moto-fields"]');
		var submit = form.querySelector('[data-role="moto-submit"]');
		var msg = form.querySelector('[data-role="moto-msg"]');
		var cc = ui.cascade({
			brand: form.querySelector('[data-role="brand"]'),
			model: form.querySelector('[data-role="model"]'),
			year: form.querySelector('[data-role="year"]'),
			variant: form.querySelector('[data-role="variant"]'),
			variantWrap: form.querySelector('[data-role="variant-wrap"]'),
			submit: submit,
			t: T,
			base: B,
			lazy: true,
			message: function (text, isError) {
				message(msg, text, isError);
			},
			onVariant: function (on) {
				if (!fields) {
					return;
				}
				if (on) {
					fields.dataset.hasVariant = '1';
				} else {
					delete fields.dataset.hasVariant;
				}
			},
		});
		ui.whenVisible(form, cc.load);
		var pick = function (role) {
			var s = form.querySelector('[data-role="' + role + '"]');
			var o = s && s.value && s.selectedIndex >= 0 ? s.options[s.selectedIndex] : null;
			return o ? o.text.trim() : '';
		};
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var slug = cc.slug();
			if (!slug) {
				return;
			}
			message(msg, '');
			// With the tire finder on the page, continue there on its "front / rear / kit" step.
			var wrap = form.querySelector('[data-role="variant-wrap"]');
			if (
				window.motoredFinderOpenBike &&
				window.motoredFinderOpenBike({
					slug: slug,
					brand: pick('brand'),
					model: pick('model'),
					years: pick('year'),
					variant: wrap && !wrap.hidden ? pick('variant') : '',
				})
			) {
				return;
			}
			submit.disabled = true;
			message(msg, '');
			saveAndGo(slug, withQuery(shop, 'moto=' + encodeURIComponent(slug)));
		});
	}

	document.querySelectorAll('[data-motored-search]').forEach(function (root) {
		var shop = root.dataset.shopUrl || C.shopUrl || '/';
		initTabs(root);
		initSizes(root, shop);
		initMoto(root, shop);
	});
})();
