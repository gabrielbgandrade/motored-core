/**
 * Faceted sidebar [motored_filtros] and quick bar [motored_filtros layout="quick"]: options are real links (work without JS).
 * On desktop (>= 850px), clicking any filter, chip or clear link applies immediately via AJAX
 * (swapping the catalog grid, counts, chips and URL without a full page reload).
 * On mobile (< 850px), the shopper can tick several options and apply them at once via AJAX.
 */
(function () {
	'use strict';
	var C = window.motoredFacetCfg || {};
	var T = C.i18n || {};
	var DESKTOP_MQ = '(min-width: 850px)';
	var GRID_SEL = '.shop-container, .mt-catalog__results';
	var BAR_SEL = '.motored-compat-bar, .motored-garage-cta';
	var AJAX_LINK_SEL = [
		'[data-motored-quick] a[href]',
		'.motored-compat-bar__tab[href]',
		'.motored-compat-bar__clear[href]',
		'.motored-compat-bar__switch a[href]',
		'.motored-garage-cta__link[href]',
		'#motored-garage-drawer .motored-garage-current__primary[href]',
		'#motored-garage-drawer .motored-garage-card__primary[href]',
		'[data-motored-ajax] a[href]',
		'a[data-motored-ajax][href]'
	].join(', ');
	var inflight = null;
	var FACETS = {
		filter_posicion: 'position', filter_ancho: 'width', filter_perfil: 'profile', filter_rodado: 'rim',
		'filter_indice-carga': 'load', 'filter_indice-velocidad': 'speed', filter_construccion: 'construction',
		filter_camara: 'tube', filter_uso: 'usage', product_brand: 'brand', product_tag: 'tag', pos: 'axle',
		moto: 'motorcycle', oferta: 'sale', stock: 'stock', kit_medida: 'kit_size'
	};

	function signal(name, data) {
		document.dispatchEvent(new CustomEvent('motored-analytics', { detail: { name: name, data: data } }));
	}

	// Compare only our public facet keys. Single public catalog slugs are emitted when safe.
	function describeChange(before, after, mode) {
		var added = 0, removed = 0, addedFacets = [], removedFacets = [], addedValues = [], removedValues = [], active = 0;
		Object.keys(FACETS).forEach(function (key) {
			var prev = (before.searchParams.get(key) || '').split(',').filter(Boolean);
			var next = (after.searchParams.get(key) || '').split(',').filter(Boolean);
			var gains = next.filter(function (term, i) { return next.indexOf(term) === i && prev.indexOf(term) < 0; });
			var losses = prev.filter(function (term, i) { return prev.indexOf(term) === i && next.indexOf(term) < 0; });
			if (gains.length) { added += gains.length; addedFacets.push(FACETS[key]); addedValues = addedValues.concat(gains); }
			if (losses.length) { removed += losses.length; removedFacets.push(FACETS[key]); removedValues = removedValues.concat(losses); }
			if (next.length) { active++; }
		});
		function properties(count, keys, values) {
			var data = { changes: Math.min(50, count), mode: mode };
			if (keys.length === 1) { data.facet = keys[0]; }
			if (values.length === 1 && /^[a-z0-9._-]{1,80}$/i.test(values[0])) { data.value = values[0]; }
			return data;
		}
		if (added + removed) {
			signal('filter_apply', { changes: Math.min(50, added + removed), mode: mode });
			if (added) { signal('filter_add', properties(added, addedFacets, addedValues)); }
			if (removed && mode === 'clear' && !added) {
				signal('filter_clear', { changes: Math.min(50, removed), mode: mode });
			} else if (removed) {
				signal('filter_remove', properties(removed, removedFacets, removedValues));
			}
		}
		var prevSort = before.searchParams.get('orderby') || '';
		var nextSort = after.searchParams.get('orderby') || '';
		if (nextSort && nextSort !== prevSort && ['menu_order', 'popularity', 'rating', 'date', 'price', 'price-desc'].indexOf(nextSort) > -1) {
			signal('catalog_sort', { sort: nextSort });
		}
		function pageNum(url) {
			var m = url.pathname.match(/\/page\/(\d+)\/?$/);
			return m ? Number(m[1]) : Number(url.searchParams.get('paged') || 1);
		}
		var nextPage = pageNum(after);
		if (Number.isSafeInteger(nextPage) && nextPage > 1 && nextPage !== pageNum(before)) {
			signal('catalog_paginate', { page: nextPage });
		}
		var moto = after.searchParams.get('moto') || '';
		var out = { facets_count: active, with_motorcycle: !!moto };
		if (moto) { out.moto = moto; }
		return out;
	}

	function isDesktop() {
		return window.matchMedia && window.matchMedia(DESKTOP_MQ).matches;
	}

	function track(name, data) {
		if (window.motoredUi) {
			window.motoredUi.track(name, data);
		} else if (C.events && Array.isArray(window.dataLayer)) {
			data.event = 'motored_' + name;
			window.dataLayer.push(data);
		}
	}

	function normalizeText(value) {
		var s = String(value || '').toLowerCase();
		return typeof s.normalize === 'function' ? s.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : s;
	}

	function syncScrollShadow(list) {
		if (!list || !list.classList) {
			return;
		}
		var overflow = list.scrollHeight - list.clientHeight > 2;
		list.classList.toggle('has-scroll-top', overflow && list.scrollTop > 2);
		list.classList.toggle('has-scroll-bottom', overflow && list.scrollTop + list.clientHeight < list.scrollHeight - 2);
	}

	function setLoading(on) {
		var grid = document.querySelector(GRID_SEL);
		if (grid) {
			grid.classList.toggle('motored-catalog-loading', on);
			grid.setAttribute('aria-busy', on ? 'true' : 'false');
		}
		document.querySelectorAll('[data-motored-filters], ' + BAR_SEL).forEach(function (el) {
			el.classList.toggle('is-loading', on);
		});
	}

	function setError(message) {
		document.querySelectorAll('[data-motored-filters] [data-role="error"]').forEach(function (el) {
			if (message) {
				el.textContent = message;
				el.hidden = false;
			} else {
				el.textContent = '';
				el.hidden = true;
			}
		});
	}

	function applyAjax(targetUrl, pushHistory, analytics) {
		var previousUrl = new URL(location.href);
		var currentGrid = document.querySelector(GRID_SEL);
		if (!currentGrid || typeof window.fetch !== 'function' || typeof window.DOMParser !== 'function') {
			window.location.href = targetUrl;
			return;
		}

		if (inflight && typeof inflight.abort === 'function') {
			inflight.abort();
		}
		var controller = typeof window.AbortController === 'function' ? new AbortController() : null;
		inflight = controller;
		setError('');
		setLoading(true);
		// Public contract event (docs/THEME-CONTRACT.md): an AJAX catalog swap started; `motored:filters-updated`
		// follows (or a full page load to `detail.url` when the request fails). The theme shows its progress UI.
		document.dispatchEvent(new CustomEvent('motored:filters-loading', { detail: { url: targetUrl } }));

		window.fetch(targetUrl, {
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' },
			signal: controller ? controller.signal : undefined
		})
			.then(function (res) {
				if (!res.ok) {
					throw new Error('HTTP ' + res.status);
				}
				if (res.redirected && new URL(res.url).origin === location.origin) {
					targetUrl = res.url;
				}
				return res.text();
			})
			.then(function (html) {
				if (controller && controller.signal.aborted) {
					return;
				}
				if (inflight === controller) {
					inflight = null;
				}
				var nextDoc = new DOMParser().parseFromString(html, 'text/html');
				var nextGrid = nextDoc.querySelector(GRID_SEL);
				if (!nextGrid) {
					window.location.href = targetUrl;
					return;
				}

				var currentBar = document.querySelector(BAR_SEL);
				var nextBar = nextDoc.querySelector(BAR_SEL);
				var externalBar = currentBar && !currentGrid.contains(currentBar);
				var nextExternalBar = nextBar && !nextGrid.contains(nextBar);
				if (!!externalBar !== !!nextExternalBar) {
					window.location.href = targetUrl;
					return;
				}
				if (externalBar) {
					currentBar.replaceWith(document.importNode(nextBar, true));
				}
				currentGrid.innerHTML = nextGrid.innerHTML;
				currentGrid.className = nextGrid.className;

				// Sync result count (often rendered in the page header outside the grid container).
				var curCounts = document.querySelectorAll('.woocommerce-result-count');
				var nextCounts = nextDoc.querySelectorAll('.woocommerce-result-count');
				curCounts.forEach(function (el, idx) {
					if (nextCounts[idx]) {
						el.innerHTML = nextCounts[idx].innerHTML;
					}
				});

				// Sync all filter panels (desktop sidebar + off-canvas mobile sidebar if both exist).
				var curPanels = document.querySelectorAll('[data-motored-filters]');
				var nextPanels = nextDoc.querySelectorAll('[data-motored-filters]');
				curPanels.forEach(function (panel, idx) {
					var replacement = nextPanels[idx] || nextPanels[0];
					if (replacement) {
						panel.replaceWith(replacement.cloneNode(true));
					}
				});

				// Public contract (docs/THEME-CONTRACT.md): every [data-motored-swap="key"] region (theme catalog title,
				// sort form, our quick bar) is replaced by the element with the same key in the new page.
				document.querySelectorAll('[data-motored-swap]').forEach(function (region) {
					if (region.isConnected === false) {
						return;
					}
					var key = region.getAttribute('data-motored-swap') || '';
					var next = key ? nextDoc.querySelector('[data-motored-swap="' + key.replace(/["\\]/g, '') + '"]') : null;
					if (next) {
						region.replaceWith(document.importNode(next, true));
					}
				});

				if (nextDoc.title) {
					document.title = nextDoc.title;
				}
				// Keep the server's metadata, including the absence of a canonical on filtered URLs.
				[
					'meta[name="description"]',
					'meta[property="og:title"]',
					'meta[property="og:description"]',
					'meta[property="og:url"]',
					'meta[name="twitter:title"]',
					'meta[name="twitter:description"]',
					'meta[name="robots"]',
					'link[rel="canonical"]'
				].forEach(function (selector) {
					var old = document.head.querySelector(selector);
					var next = nextDoc.head.querySelector(selector);
					if (old) old.remove();
					if (next) document.head.appendChild(document.importNode(next, true));
				});
				if (pushHistory && window.history && typeof window.history.pushState === 'function') {
					window.history.pushState({ motoredFilter: true }, '', targetUrl);
				} else if (!pushHistory && targetUrl !== location.href) {
					window.history.replaceState(window.history.state, '', targetUrl);
				}

				initAll();
				setLoading(false);

				// Keep the shopper's scroll position unless they scrolled far below the catalog grid.
				var rect = currentGrid.getBoundingClientRect();
				if (rect.top < -(window.innerHeight * 0.5)) {
					currentGrid.scrollIntoView({ behavior: 'smooth', block: 'start' });
				}

				// Re-hydrate Mi Garage CTA ("Tu moto: ..."), product card compatibility badges and bike switcher bar.
				document.dispatchEvent(new Event('motored:garage'));
				// Public contract event (docs/THEME-CONTRACT.md): the theme re-attaches its own behaviors on `root`
				// and closes its off-canvas filter panel. The plugin never calls theme code.
				var syncedPanel = document.querySelector('[data-motored-filters]');
				var detailActiveCount = syncedPanel && syncedPanel.dataset.activeCount !== undefined ? Number(syncedPanel.dataset.activeCount) : null;
				var detailTotal = syncedPanel && syncedPanel.dataset.total !== undefined ? Number(syncedPanel.dataset.total) : null;
				document.dispatchEvent(new CustomEvent('motored:filters-updated', { detail: { url: targetUrl, root: currentGrid, activeCount: detailActiveCount, total: detailTotal } }));

				var count = nextDoc.querySelector('[data-motored-analytics-results]');
				var analyticsCtx = null;
				if (count && count.dataset.motoredAnalyticsContext) {
					try {
						analyticsCtx = JSON.parse(count.dataset.motoredAnalyticsContext);
					} catch (e) {
						analyticsCtx = null;
					}
				}
				if (analyticsCtx) {
					document.dispatchEvent(new CustomEvent('motored-analytics-pageview', { detail: { context: analyticsCtx } }));
				}
				if (analytics) {
					var context = describeChange(previousUrl, new URL(targetUrl, location.href), analytics.mode);
					if (count) {
						var results = Number(count.dataset.motoredAnalyticsResults);
						context.results_count = Number.isFinite(results) ? results : (analyticsCtx && Number.isFinite(analyticsCtx.results_count) ? analyticsCtx.results_count : 0);
						if (analyticsCtx) {
							['catalog_type', 'tire_size', 'position', 'brand', 'facets', 'page', 'facets_count'].forEach(function (k) {
								if (analyticsCtx[k] !== undefined && analyticsCtx[k] !== '') {
									context[k] = analyticsCtx[k];
								}
							});
							if (analyticsCtx.moto) {
								context.moto = analyticsCtx.moto;
								context.with_motorcycle = true;
							}
						}
						signal('result_count', context);
						if (count.dataset.motoredAnalyticsPosition) {
							var compatData = { results_count: context.results_count, position: count.dataset.motoredAnalyticsPosition };
							if (count.dataset.motoredAnalyticsMoto) { compatData.moto = count.dataset.motoredAnalyticsMoto; }
							if (analyticsCtx) {
								['catalog_type', 'tire_size', 'brand', 'page'].forEach(function (k) {
									if (analyticsCtx[k] !== undefined && analyticsCtx[k] !== '') {
										compatData[k] = analyticsCtx[k];
									}
								});
							}
							signal('compatibility_search', compatData);
						}
					}
				}
			})
			.catch(function (err) {
				if (err && err.name === 'AbortError') {
					return;
				}
				if (inflight === controller) {
					inflight = null;
				}
				setLoading(false);
				var msg = T.loadError || 'Could not update filters. Please try again.';
				setError(msg);
				document.dispatchEvent(new CustomEvent('motored:filters-error', { detail: { url: targetUrl, error: err && err.message ? err.message : String(err) } }));
			});
	}

	function initPanel(box) {
		if (box.dataset.motoredFiltersBound) {
			return;
		}
		box.dataset.motoredFiltersBound = '1';

		var base = box.dataset.baseUrl || '/';
		var moto = box.dataset.moto || '';
		var pos = box.querySelector('[data-facet="pos"]') ? '' : box.dataset.pos || '';
		var kit = box.dataset.kit || '';
		var apply = box.querySelector('[data-role="apply"]');
		var extra = {};
		var initial = {};
		try {
			extra = JSON.parse(box.dataset.extra || '{}') || {};
		} catch (e) {}

		// Facet options only: the quick filters inside the panel (2.15) are plain links handled by AJAX_LINK_SEL.
		var opts = box.querySelectorAll('.motored-opt[data-facet]');
		opts.forEach(function (a) {
			initial[a.dataset.facet + ':' + a.dataset.slug] = a.classList.contains('is-active');
		});

		function pendingCount() {
			var n = 0;
			opts.forEach(function (a) {
				if (a.classList.contains('is-active') !== initial[a.dataset.facet + ':' + a.dataset.slug]) {
					n++;
				}
			});
			return n;
		}

		function buildUrl() {
			var url = new URL(base, location.href);
			var operators = JSON.parse(box.dataset.operators || '{}');
			var params = [];
			var byFacet = {};
			for (var k in extra) {
				if (extra[k]) {
					params.push(encodeURIComponent(k) + '=' + encodeURIComponent(extra[k]));
				}
			}
			if (moto) {
				params.push('moto=' + encodeURIComponent(moto));
				if (pos) {
					params.push('pos=' + encodeURIComponent(pos));
				}
			}
			if (kit) {
				params.push('kit_medida=' + encodeURIComponent(kit));
			}
			var hasStockOpt = !!box.querySelector('[data-facet="stock"]');
			if (!hasStockOpt && box.dataset.stock) {
				params.push('stock=1');
			}
			box.querySelectorAll('.motored-opt.is-active').forEach(function (a) {
				var f = a.dataset.facet;
				var s = a.dataset.slug;
				if (!f || !s) {
					return;
				}
				byFacet[f] = byFacet[f] || [];
				if (byFacet[f].indexOf(s) < 0) {
					byFacet[f].push(s);
				}
			});
			for (var fk in byFacet) {
				if (fk === 'oferta') {
					params.push('oferta=1');
				} else if (fk === 'stock') {
					params.push('stock=1');
				} else if (fk === 'product_brand') {
					params.push('product_brand=' + byFacet[fk].map(encodeURIComponent).join(','));
				} else if (fk === 'pos') {
					params.push('pos=' + encodeURIComponent(byFacet[fk][0]));
				} else {
					params.push('filter_' + encodeURIComponent(fk) + '=' + byFacet[fk].map(encodeURIComponent).join(','), 'query_type_' + encodeURIComponent(fk) + '=' + (operators[fk] || 'or'));
				}
			}
			new URLSearchParams(params.join('&')).forEach(function (value, key) {
				url.searchParams.set(key, value);
			});
			return url.href;
		}

		function refreshApply() {
			if (!apply) {
				return;
			}
			var n = pendingCount();
			if (n > 0) {
				apply.textContent = T.viewProducts || T.apply || apply.textContent;
				return;
			}
			var rawTotal = box.dataset.total !== undefined ? box.dataset.total : apply.dataset.total;
			var total = rawTotal !== undefined && rawTotal !== '' ? Number(rawTotal) : NaN;
			if (Number.isFinite(total)) {
				var tpl = total === 1 ? T.viewCountOne : T.viewCountMany;
				apply.textContent = tpl ? tpl.replace('%d', total) : (T.viewProducts || apply.textContent);
			} else {
				apply.textContent = T.viewProducts || apply.textContent;
			}
		}

		refreshApply();

		if (apply) {
			apply.addEventListener('click', function () {
				var changes = pendingCount();
				if (changes === 0) {
					document.dispatchEvent(new CustomEvent('motored:filters-close'));
					return;
				}
				track('filter_apply', { changes: changes });
				applyAjax(buildUrl(), true, { changes: changes, mode: 'batch' });
			});
		}

		opts.forEach(function (a) {
			a.addEventListener('click', function (e) {
				// Modifier clicks keep native link behavior (open in new tab, etc.).
				if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
					return;
				}
				e.preventDefault();
				var on = !a.classList.contains('is-active');
				if (on && a.dataset.facet === 'pos') {
					box.querySelectorAll('[data-facet="pos"].is-active').forEach(function (previous) {
						previous.classList.remove('is-active');
						previous.setAttribute('aria-pressed', 'false');
					});
				}
				a.classList.toggle('is-active', on);
				a.setAttribute('aria-pressed', on ? 'true' : 'false');

				if (isDesktop()) {
					track('filter_apply', { changes: 1, mode: 'instant' });
					applyAjax(buildUrl(), true, { changes: 1, mode: 'instant' });
				} else {
					refreshApply();
				}
			});
		});

		// Instant AJAX on active filter chips & "Clear all" links.
		box.querySelectorAll('.motored-chip, .motored-filters__clear, .motored-filters__clear-all').forEach(function (link) {
			link.addEventListener('click', function (e) {
				if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
					return;
				}
				e.preventDefault();
				applyAjax(link.href, true, { mode: link.matches('.motored-filters__clear, .motored-filters__clear-all') ? 'clear' : 'chip' });
			});
		});

		// Inline facet search (live client-side filter, no AJAX request).
		box.querySelectorAll('[data-role="facet-search"]').forEach(function (input) {
			var panel = input.closest('.motored-acc__panel');
			var list = panel ? panel.querySelector('.motored-acc__list') : null;
			if (!list) {
				return;
			}
			input.addEventListener('input', function () {
				var q = normalizeText(input.value).trim();
				list.querySelectorAll(':scope > li').forEach(function (li) {
					var label = li.querySelector('.motored-opt__label');
					var text = normalizeText(label ? label.textContent : li.textContent);
					li.hidden = q !== '' && text.indexOf(q) < 0;
				});
				list.scrollTop = 0;
				syncScrollShadow(list);
			});
		});

		// Scroll shadows on overflowing option lists.
		box.querySelectorAll('.motored-acc__list').forEach(function (list) {
			syncScrollShadow(list);
			list.addEventListener('scroll', function () {
				syncScrollShadow(list);
			}, { passive: true });
			var details = list.closest('details.motored-acc');
			if (details) {
				details.addEventListener('toggle', function () {
					if (details.open) {
						syncScrollShadow(list);
					}
				});
			}
		});
	}

	function initAll() {
		document.querySelectorAll('[data-motored-filters]').forEach(initPanel);
	}

	initAll();

	// Quick bar, catalog motorcycle bar (All / Front / Rear / Kits, Remove, Switch, Mi Garage CTA / modal)
	// and theme catalog links marked [data-motored-ajax] (contract 1.18): apply via AJAX with loading UI.
	document.addEventListener('click', function (e) {
		var link = e.target.closest && e.target.closest(AJAX_LINK_SEL);
		if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
			return;
		}
		if (link.target && link.target !== '_self') {
			return;
		}
		if (!document.querySelector(GRID_SEL)) {
			return;
		}
		var target;
		try {
			target = new URL(link.href, location.href);
		} catch (err) {
			return;
		}
		if (target.origin !== location.origin) {
			return;
		}
		e.preventDefault();
		if (link.classList.contains('motored-compat-bar__tab') && link.classList.contains('is-active') && link.getAttribute('aria-current') === 'true') {
			return;
		}
		var drawer = link.closest('#motored-garage-drawer');
		if (drawer && drawer.open && typeof drawer.close === 'function') {
			drawer.close();
		}
		var mode = link.closest('[data-motored-quick]') ? 'quick' : (link.closest(BAR_SEL) || drawer ? 'moto' : 'catalog');
		track('filter_apply', { changes: 1, mode: mode });
		applyAjax(target.href, true, { changes: 1, mode: mode });
	});

	window.addEventListener('popstate', function () {
		if (document.querySelector(GRID_SEL) && (document.querySelector('[data-motored-filters]') || document.querySelector(BAR_SEL))) {
			applyAjax(window.location.href, false);
		}
	});
})();
