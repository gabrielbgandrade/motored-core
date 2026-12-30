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
		moto: 'motorcycle', oferta: 'sale', stock: 'stock', kit_medida: 'kit_size',
		kit_trasera: 'kit_rear', kit_delantera: 'kit_front'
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

	function normalizeSize(value) {
		return normalizeText(value).replace(/[\s/.-]+/g, '');
	}

	function syncApplyVisibility(box) {
		var desktop = isDesktop();
		var foot = box.querySelector('.motored-filters__foot');
		var apply = box.querySelector('[data-role="apply"]');
		if (foot) {
			foot.hidden = desktop;
		}
		if (apply) {
			apply.hidden = desktop;
			if (desktop) {
				apply.setAttribute('aria-hidden', 'true');
				apply.tabIndex = -1;
			} else {
				if (typeof apply.removeAttribute === 'function') {
					apply.removeAttribute('aria-hidden');
					apply.removeAttribute('tabindex');
				}
				apply.tabIndex = 0;
			}
		}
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
		var kitRear = box.dataset.kitRear || '';
		var kitFront = kitRear ? (box.dataset.kitFront || '') : '';
		var initialKitRear = kitRear;
		var initialKitFront = kitFront;
		var apply = box.querySelector('[data-role="apply"]');
		var extra = {};
		var initial = {};
		try {
			extra = JSON.parse(box.dataset.extra || '{}') || {};
		} catch (e) {}

		syncApplyVisibility(box);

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
			if (kitRear !== initialKitRear) {
				n++;
			}
			if (kitFront !== initialKitFront) {
				n++;
			}
			return n;
		}

		function buildUrl() {
			var url = new URL(base, location.href);
			var operators = JSON.parse(box.dataset.operators || '{}');
			var params = [];
			var byFacet = {};
			var attrOrder = ['posicion', 'ancho', 'perfil', 'rodado', 'indice-carga', 'indice-velocidad', 'construccion', 'camara', 'uso'];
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
			Object.keys(extra).sort().forEach(function (k) {
				if (extra[k]) {
					params.push(encodeURIComponent(k) + '=' + encodeURIComponent(extra[k]));
				}
			});
			if (moto) {
				params.push('moto=' + encodeURIComponent(moto));
				var activePos = (byFacet.pos && byFacet.pos.length) ? byFacet.pos[0] : pos;
				if (activePos) {
					params.push('pos=' + encodeURIComponent(activePos));
				}
			}
			attrOrder.forEach(function (fk) {
				if (byFacet[fk] && byFacet[fk].length) {
					byFacet[fk].sort();
					params.push('filter_' + encodeURIComponent(fk) + '=' + byFacet[fk].map(encodeURIComponent).join(','), 'query_type_' + encodeURIComponent(fk) + '=' + (operators[fk] || 'or'));
				}
			});
			if (byFacet.product_brand && byFacet.product_brand.length) {
				byFacet.product_brand.sort();
				params.push('product_brand=' + byFacet.product_brand.map(encodeURIComponent).join(','));
			}
			if (byFacet.oferta && byFacet.oferta.length) {
				params.push('oferta=1');
			}
			var hasStockOpt = !!box.querySelector('[data-facet="stock"]');
			if ((byFacet.stock && byFacet.stock.length) || (!hasStockOpt && box.dataset.stock)) {
				params.push('stock=1');
			}
			if (kit) {
				params.push('kit_medida=' + encodeURIComponent(kit));
			}
			if (kitRear) {
				params.push('kit_trasera=' + encodeURIComponent(kitRear));
				if (kitFront) {
					params.push('kit_delantera=' + encodeURIComponent(kitFront));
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
				apply.textContent = T.apply || T.viewProducts || apply.textContent;
				return;
			}
			var rawTotal = box.dataset.total !== undefined ? box.dataset.total : apply.dataset.total;
			var total = rawTotal !== undefined && rawTotal !== '' ? Number(rawTotal) : NaN;
			if (total === 0 && T.closeFilters) {
				apply.textContent = T.closeFilters;
			} else if (Number.isFinite(total)) {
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

		// Directional kit sizes (Combos): searchable Rear -> dependent Front.
		var kitBox = box.querySelector('[data-role="kit-sizes"]');
		if (kitBox) {
			var kitPairs = {};
			try {
				kitPairs = JSON.parse(kitBox.dataset.kitPairs || '{}') || {};
			} catch (e) {}
			var rearInput = kitBox.querySelector('[data-role="kit-rear-input"]');
			var rearClear = kitBox.querySelector('[data-role="kit-rear-clear"]');
			var rearList = kitBox.querySelector('[data-role="kit-rear-list"]');
			var rearEmpty = kitBox.querySelector('[data-role="kit-rear-empty"]');
			var frontSelect = kitBox.querySelector('[data-role="kit-front-select"]');
			var rearItems = rearList ? Array.prototype.slice.call(rearList.querySelectorAll('li[data-size]')) : [];
			var focusedIdx = -1;
			var blurTimer = null;

			function visibleRearItems() {
				return rearItems.filter(function (li) { return !li.hidden; });
			}

			function setFocused(idx) {
				var visible = visibleRearItems();
				rearItems.forEach(function (li) { li.classList.remove('is-focused'); });
				if (!visible.length || idx < 0 || idx >= visible.length) {
					focusedIdx = -1;
					if (rearInput && typeof rearInput.removeAttribute === 'function') {
						rearInput.removeAttribute('aria-activedescendant');
					}
					return;
				}
				focusedIdx = idx;
				var item = visible[idx];
				item.classList.add('is-focused');
				if (rearInput && item.id) {
					rearInput.setAttribute('aria-activedescendant', item.id);
				}
				if (typeof item.scrollIntoView === 'function') {
					item.scrollIntoView({ block: 'nearest' });
				}
			}

			function filterRearList(query) {
				var qRaw = normalizeText(query).trim();
				var qNorm = normalizeSize(query);
				var shown = 0;
				rearItems.forEach(function (li) {
					var size = li.dataset.size || '';
					var match = !qRaw || normalizeText(size).indexOf(qRaw) >= 0 || (qNorm && normalizeSize(size).indexOf(qNorm) >= 0);
					li.hidden = !match;
					if (match) {
						shown++;
					}
				});
				if (rearEmpty) {
					rearEmpty.hidden = shown > 0;
				}
				setFocused(-1);
			}

			function openRearList(query) {
				if (!rearList) {
					return;
				}
				filterRearList(query);
				rearList.hidden = false;
				if (rearInput) {
					rearInput.setAttribute('aria-expanded', 'true');
				}
			}

			function closeRearList() {
				if (rearList) {
					rearList.hidden = true;
				}
				if (rearEmpty) {
					rearEmpty.hidden = true;
				}
				if (rearInput) {
					rearInput.setAttribute('aria-expanded', 'false');
				}
				setFocused(-1);
			}

			function syncRearState() {
				rearItems.forEach(function (li) {
					var active = !!kitRear && li.dataset.size === kitRear;
					li.classList.toggle('is-active', active);
					li.setAttribute('aria-selected', active ? 'true' : 'false');
				});
				if (rearClear) {
					rearClear.hidden = !kitRear;
				}
			}

			function syncFrontSelect() {
				if (!frontSelect) {
					return;
				}
				frontSelect.innerHTML = '';
				if (!kitRear) {
					frontSelect.disabled = true;
					var placeholder = document.createElement('option');
					placeholder.value = '';
					placeholder.textContent = T.kitFrontChooseRear || 'Choose rear first';
					frontSelect.appendChild(placeholder);
					frontSelect.value = '';
					return;
				}
				frontSelect.disabled = false;
				var allOpt = document.createElement('option');
				allOpt.value = '';
				allOpt.textContent = T.kitFrontAll || 'All front sizes';
				frontSelect.appendChild(allOpt);
				var list = Array.isArray(kitPairs[kitRear]) ? kitPairs[kitRear] : [];
				var foundSelected = false;
				list.forEach(function (entry) {
					var opt = document.createElement('option');
					opt.value = entry.size;
					opt.textContent = entry.size + ' (' + entry.count + ')';
					if (entry.size === kitFront) {
						opt.selected = true;
						foundSelected = true;
					}
					frontSelect.appendChild(opt);
				});
				if (kitFront && !foundSelected) {
					var missingOpt = document.createElement('option');
					missingOpt.value = kitFront;
					missingOpt.textContent = kitFront + ' (0)';
					missingOpt.selected = true;
					frontSelect.appendChild(missingOpt);
				}
				frontSelect.value = kitFront;
			}

			function commitRear(nextRear) {
				var clean = String(nextRear || '').trim();
				if (clean === kitRear) {
					if (rearInput) {
						rearInput.value = kitRear;
					}
					closeRearList();
					return;
				}
				kitRear = clean;
				kitFront = '';
				box.dataset.kitRear = kitRear;
				box.dataset.kitFront = '';
				if (rearInput) {
					rearInput.value = kitRear;
				}
				closeRearList();
				syncRearState();
				syncFrontSelect();
				if (isDesktop()) {
					track('filter_apply', { changes: 1, mode: 'instant' });
					applyAjax(buildUrl(), true, { changes: 1, mode: 'instant' });
				} else {
					refreshApply();
				}
			}

			if (rearInput) {
				rearInput.addEventListener('focus', function () {
					if (blurTimer) {
						clearTimeout(blurTimer);
						blurTimer = null;
					}
					openRearList('');
				});
				rearInput.addEventListener('click', function () {
					if (rearList && rearList.hidden) {
						openRearList('');
					}
				});
				rearInput.addEventListener('input', function () {
					openRearList(rearInput.value);
				});
				rearInput.addEventListener('search', function () {
					if (rearInput.value === '' && kitRear !== '') {
						commitRear('');
					}
				});
				rearInput.addEventListener('keydown', function (e) {
					if (e.key === 'ArrowDown') {
						e.preventDefault();
						if (rearList && rearList.hidden) {
							openRearList('');
						}
						var visDown = visibleRearItems();
						if (visDown.length) {
							setFocused((focusedIdx + 1) % visDown.length);
						}
					} else if (e.key === 'ArrowUp') {
						e.preventDefault();
						if (rearList && rearList.hidden) {
							openRearList('');
						}
						var visUp = visibleRearItems();
						if (visUp.length) {
							setFocused(focusedIdx <= 0 ? visUp.length - 1 : focusedIdx - 1);
						}
					} else if (e.key === 'Enter') {
						e.preventDefault();
						var visEnter = visibleRearItems();
						if (focusedIdx >= 0 && visEnter[focusedIdx]) {
							commitRear(visEnter[focusedIdx].dataset.size || '');
						} else if (rearInput.value.trim() === '') {
							commitRear('');
						} else {
							var typedNorm = normalizeSize(rearInput.value);
							var exact = rearItems.find(function (li) {
								return normalizeSize(li.dataset.size || '') === typedNorm;
							});
							if (exact) {
								commitRear(exact.dataset.size || '');
							} else if (visEnter.length === 1) {
								commitRear(visEnter[0].dataset.size || '');
							}
						}
					} else if (e.key === 'Escape') {
						e.preventDefault();
						rearInput.value = kitRear;
						closeRearList();
					}
				});
				rearInput.addEventListener('blur', function () {
					blurTimer = setTimeout(function () {
						rearInput.value = kitRear;
						closeRearList();
					}, 150);
				});
			}

			if (rearList) {
				rearList.addEventListener('mousedown', function (e) {
					e.preventDefault();
				});
				rearList.addEventListener('click', function (e) {
					var opt = e.target && e.target.closest ? e.target.closest('li[data-size]') : null;
					if (!opt || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
						return;
					}
					e.preventDefault();
					commitRear(opt.dataset.size || '');
				});
			}

			if (rearClear) {
				rearClear.addEventListener('click', function (e) {
					e.preventDefault();
					commitRear('');
					if (rearInput && typeof rearInput.focus === 'function') {
						rearInput.focus();
					}
				});
			}

			if (frontSelect) {
				frontSelect.addEventListener('change', function () {
					var nextFront = kitRear ? (frontSelect.value || '') : '';
					if (nextFront === kitFront) {
						return;
					}
					kitFront = nextFront;
					box.dataset.kitFront = kitFront;
					if (isDesktop()) {
						track('filter_apply', { changes: 1, mode: 'instant' });
						applyAjax(buildUrl(), true, { changes: 1, mode: 'instant' });
					} else {
						refreshApply();
					}
				});
			}
		}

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

	if (window.matchMedia) {
		var desktopMq = window.matchMedia(DESKTOP_MQ);
		var onViewportChange = function () {
			document.querySelectorAll('[data-motored-filters]').forEach(syncApplyVisibility);
		};
		if (desktopMq && typeof desktopMq.addEventListener === 'function') {
			desktopMq.addEventListener('change', onViewportChange);
		}
	}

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
