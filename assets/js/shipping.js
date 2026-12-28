(function () {
	'use strict';
	// Shipping (docs/THEME-CONTRACT.md 1.20): the visitor's postcode, remembered in this browser like Mi Garage.
	// Fills location triggers, the "Free shipping" tags, the floating benefit and the product box. Vanilla,
	// theme-agnostic: only plugin markup and WooCommerce core form.cart inputs.
	var cfg = window.motoredShipCfg, KEY = 'motored_ship_v2', t = cfg && cfg.i18n;
	if (!cfg || !window.fetch || !window.URLSearchParams) { return; }
	var doc = document, state = load();

	function load() {
		var s = null;
		try {
			s = JSON.parse(localStorage.getItem(KEY) || 'null');
			if (!s) {
				var old = JSON.parse(localStorage.getItem('motored_ship_v1') || 'null');
				s = old && old.postcode ? { postcode: String(old.postcode) } : null;
			}
		} catch (e) { /* private mode */ }
		return s || {};
	}
	function save() {
		try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) { /* private mode */ }
	}
	function all(sel, fn) { Array.prototype.forEach.call(doc.querySelectorAll(sel), fn); }
	function el(tag, cls, text) {
		var n = doc.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}
	function post(url, data) {
		return fetch(url, { method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin' }).then(function (r) { return r.json(); });
	}
	// Reopen the same quote without a second request. Never reuse a quote across cart changes or cut-offs.
	var lastQuote, revision = 0, zoneRevision = 0, cartEpoch = 0, requoteTimer, pendingInput, lastInputs = '';
	function cartHash() {
		return (doc.cookie.match(/(?:^|; *)woocommerce_cart_hash=([^;]*)/) || [])[1] || '';
	}
	var lastCartHash = cartHash();
	function cachedQuote(data) {
		var hash = cartHash();
		lastCartHash = hash;
		var key = [data.product_id, data.variation_id, data.qty, data.postcode, hash, cartEpoch].join('|');
		if (!data.include_zone && lastQuote && lastQuote.key === key && lastQuote.until > Date.now()) {
			return Promise.resolve(lastQuote.response);
		}
		var current = revision;
		return post(cfg.quote, data).then(function (r) {
			if (current === revision && r && r.success) {
				var zone = r.data.zone || state.zone;
				var until = zone && zone.expires ? Math.min(Date.now() + 300000, zone.expires * 1000) : Date.now() + 300000;
				lastQuote = { key: key, response: r, until: until };
			}
			return r;
		});
	}
	function money(v) {
		var m = cfg.money, n = Number(v).toFixed(m.decimals).split('.');
		var s = n[0].replace(/\B(?=(\d{3})+(?!\d))/g, m.thou) + (n[1] ? m.dec + n[1] : '');
		return { left: m.symbol + s, right: s + m.symbol, left_space: m.symbol + ' ' + s, right_space: s + ' ' + m.symbol }[m.pos] || m.symbol + s;
	}
	function where(z) { return t.where.replace('%s', z.postcode) + (z.place ? ' · ' + z.place : ''); }
	function emit(name, detail) { doc.dispatchEvent(new CustomEvent(name, { detail: detail })); }
	function region(properties, zone) {
		// Use the processed province only, never a postcode, name, zone label or address.
		if (zone && /^[A-HJ-NP-Z]$/.test(zone.state)) { properties.destination_region = 'AR-' + zone.state; }
		return properties;
	}

	// --- Location -----------------------------------------------------------------------------------------
	function set(raw, quiet, source) {
		var pc = String(raw || '').trim();
		if (!pc) { return Promise.reject(new Error(t.invalid)); }
		var currentZone = ++zoneRevision;
		return post(cfg.zone, { postcode: pc }).then(function (r) {
			if (currentZone !== zoneRevision) { return state.zone || null; }
			if (!r || !r.success) { throw new Error((r && r.data && r.data.message) || t.error); }
			var z = r.data;
			adopt(z, pc, quiet, source);
			boxes();
			return z;
		}, function () {
			if (currentZone !== zoneRevision) { return state.zone || null; }
			throw new Error(t.error);
		});
	}
	function adopt(z, pc, quiet, source) {
		var before = state.postcode, province = state.zone && state.zone.state;
		state = { postcode: z.postcode, input: pc, zone: z, exp: z.expires, dismissed: state.dismissed };
		save();
		paint();
		emit('motored:location', pub());
		if (!quiet && (before !== z.postcode || province !== z.state)) {
			var locData = region({
				has_delivery: z.deliveries.length > 0,
				has_free_shipping: z.deliveries.some(function (d) { return d.from === 0; }),
				has_pickup: !!z.pickup
			}, z);
			if (source) { locData.source = source; }
			emit('motored-analytics', { name: 'shipping_location_set', data: locData });
		}
		// Cart rates are rendered by the server: reload when they were not calculated for this postcode, also when
		// the browser already remembered it but the WooCommerce session did not (expired, another device).
		if (cfg.cart && !quiet && (before !== z.postcode || province !== z.state || cfg.session !== z.postcode)) {
			location.reload();
		} else if (!cfg.cart && !quiet && (before !== z.postcode || province !== z.state) && window.jQuery && window.wc_cart_fragments_params) {
			// Refresh mini-cart fragments once so the free-shipping progress bar reflects the new postcode.
			window.jQuery(doc.body).trigger('wc_fragment_refresh');
		}
	}
	function clear() {
		var had = !!state.postcode;
		state = { dismissed: state.dismissed };
		save();
		paint();
		emit('motored:location', null);
		lastQuote = null;
		boxes();
		if (had) {
			emit('motored-analytics', { name: 'shipping_location_clear', data: {} });
			post(cfg.zone, { clear: '1' }).then(function () {
				if (cfg.cart) { location.reload(); }
			}, function () {});
		}
	}
	function pub() {
		var z = state.zone, from = -1;
		if (!z) { return null; }
		z.deliveries.forEach(function (d) { if (d.from >= 0 && (from < 0 || d.from < from)) { from = d.from; } });
		return { postcode: z.postcode, state: z.state, place: z.place, zone: z.zone, freeFrom: from, perk: z.perk || '' };
	}

	function paint() {
		var z = state.zone;
		all('[data-motored-location]', function (n) { n.classList.toggle('is-set', !!z); });
		all('[data-motored-location-label]', function (n) {
			n.textContent = z ? where(z) : (n.getAttribute('data-empty') || '');
		});
		all('[data-motored-ship-tag]', tag);
		perk();
	}

	// "Envío gratis · Te llega mañana" when the price reaches a free delivery of the zone.
	function tag(n) {
		if (n.closest && n.closest('.out-of-stock, .outofstock')) {
			n.textContent = '';
			n.hidden = true;
			return;
		}
		var z = state.zone, price = parseFloat(n.getAttribute('data-price')) || 0, best = null;
		(price > 0 && z ? z.deliveries : []).forEach(function (d) {
			if (d.from >= 0 && price >= d.from && (!best || d.offset < best.offset)) { best = d; }
		});
		n.textContent = '';
		n.classList.remove('is-today', 'is-tomorrow', 'is-later');
		if (!best) { n.hidden = true; return; }
		n.appendChild(el('span', 'motored-ship-tag__free', t.free));
		if (best.text) {
			n.appendChild(doc.createTextNode(' '));
			n.appendChild(el('span', 'motored-ship-tag__when', best.text));
		}
		if (best.when) { n.classList.add('is-' + best.when); }
		n.hidden = false;
	}

	function perk() {
		var box = doc.querySelector('[data-motored-ship-perk]'), z = state.zone;
		if (!box) { return; }
		var show = !!(cfg.perk && !cfg.cart && z && z.perk && state.dismissed !== z.postcode);
		if (show) { box.querySelector('[data-motored-perk-text]').textContent = z.perk; }
		box.hidden = !show;
	}

	// --- Dialog: "location" (header trigger) or "product" (product button: every option for that product) ---------
	var mode = 'location', product = null;
	function dlg() { return doc.getElementById('motored-loc-dialog'); }
	function part(cls) { return dlg().querySelector('.motored-loc-dialog__' + cls); }
	function open(m, root, input) {
		var d = dlg();
		if (!d) { return; }
		mode = m === 'product' && root ? 'product' : 'location';
		product = mode === 'product' ? root : null;
		d.classList.toggle('is-product', mode === 'product');
		part('title').textContent = mode === 'product' ? t.shipping : t.title;
		part('done').textContent = mode === 'product' ? t.done : t.more;
		part('postcode').value = input || state.input || state.postcode || '';
		msg('');
		ask(!state.postcode || mode === 'location');
		result(mode === 'location' ? state.zone || null : null);
		part('quote').hidden = true;
		if (d.showModal && !d.open) { d.showModal(); } else { d.setAttribute('open', ''); }
		if (mode === 'product') { quote(product, true, true, input); }
		if (!state.postcode && !input) { part('postcode').focus(); }
	}
	function ask(show) {
		part('ask').hidden = !show;
		if (show && dlg().open) { part('postcode').focus(); }
	}
	function close() {
		var d = dlg();
		if (d && d.close) { d.close(); } else if (d) { d.removeAttribute('open'); }
	}
	function msg(text) {
		var p = dlg() && part('error');
		if (p) { p.textContent = text; p.hidden = !text; }
	}
	function result(z) {
		var out = part('result'), acts = part('actions');
		out.textContent = '';
		out.hidden = !z || mode === 'product';
		acts.hidden = !z;
		part('clear').hidden = mode === 'product';
		if (!z || mode === 'product') { return; }
		out.appendChild(el('p', 'motored-loc-dialog__where', where(z)));
		var ul = el('ul', 'motored-loc-dialog__list');
		function li(cls, name, detail) {
			var i = el('li', 'motored-loc-dialog__item ' + cls);
			i.appendChild(el('span', 'motored-loc-dialog__name', name));
			if (detail) { i.appendChild(el('span', 'motored-loc-dialog__detail', detail)); }
			ul.appendChild(i);
		}
		z.deliveries.forEach(function (x) {
			var head = x.from === 0 ? t.free : (x.from > 0 ? t.freeFrom.replace('%s', money(x.from)) : t.paid);
			li(x.from === 0 ? 'is-free' : 'is-delivery', x.name, head + (x.text ? ' · ' + x.text : ''));
		});
		if (z.pickup) { li('is-pickup', z.pickup.name, z.pickup.text); }
		if (z.perk) { li('is-perk', z.perk, ''); }
		if (!z.deliveries.length) { out.appendChild(el('p', 'motored-loc-dialog__empty', z.pickup ? t.none : t.noZone)); }
		if (ul.children.length) { out.appendChild(ul); }
	}
	function submit(pc, btn, source) {
		var d = dlg();
		msg('');
		if (mode === 'product') { return quote(product, true, true, pc.trim(), source); }
		if (btn) { btn.disabled = true; }
		d.classList.add('is-loading');
		return set(pc, false, source || (cfg.cart ? 'cart' : 'header')).then(function (z) {
			result(z);
		}, function (e) { msg(e.message || t.error); }).then(function () {
			if (btn) { btn.disabled = false; }
			d.classList.remove('is-loading');
		});
	}
	// Browser location -> postcode through the configured reverse geocoder, only on this click.
	function geo(btn) {
		var text = btn.querySelector('.motored-loc-dialog__geo-text'), label = text.textContent;
		function done(failed) {
			btn.disabled = false;
			text.textContent = label;
			if (failed) { msg(t.geoNo); }
		}
		if (!navigator.geolocation || !cfg.geo) { msg(t.geoNo); return; }
		msg('');
		btn.disabled = true;
		text.textContent = t.geoWait;
		navigator.geolocation.getCurrentPosition(function (p) {
			var q = new URLSearchParams({ format: 'jsonv2', lat: p.coords.latitude.toFixed(5), lon: p.coords.longitude.toFixed(5), zoom: '18', addressdetails: '1', 'accept-language': 'es' });
			fetch(cfg.geo + '?' + q, { credentials: 'omit' }).then(function (r) { return r.json(); }).then(function (r) {
				var pc = r && r.address && r.address.postcode;
				if (!pc) { throw new Error('none'); }
				dlg().querySelector('.motored-loc-dialog__postcode').value = pc;
				done(false);
				return submit(pc, null, 'geo');
			}).then(null, function () { done(true); });
		}, function () { done(true); }, { timeout: 10000, maximumAge: 600000 });
	}

	// --- Product button -------------------------------------------------------------------------------------------
	function cartValue(name) {
		var f = doc.querySelector('form.cart'), i = f && f.querySelector('input[name="' + name + '"]');
		return i ? i.value : '';
	}
	function inlineResults(root, html) {
		var box = root.querySelector('[data-motored-ship-results]');
		if (!box) { return false; }
		box.innerHTML = html || '';
		box.hidden = !html;
		return !!html;
	}
	function label(root, tr, html) {
		var l = root.querySelector('.motored-ship__label'), s = root.querySelector('.motored-ship__sub');
		var hasInline = inlineResults(root, tr ? (html || '') : '');
		root.querySelector('.motored-ship__form').hidden = !!tr;
		root.querySelector('.motored-ship__trigger').hidden = !tr || hasInline;
		l.textContent = tr ? tr.label : l.getAttribute('data-empty');
		s.textContent = tr ? tr.sub : s.getAttribute('data-empty');
		root.classList.toggle('has-result', !!tr);
		root.classList.toggle('is-free', !!(tr && tr.free));
		root.classList.remove('is-today', 'is-tomorrow', 'is-later');
		if (tr && tr.when) { root.classList.add('is-' + tr.when); }
	}
	function pickup(root, pk) {
		var line = root.querySelector('[data-motored-ship-pickup]');
		if (!line) { return; }
		var res = root.querySelector('[data-motored-ship-results]');
		if (res && !res.hidden) { line.hidden = true; return; }
		line.hidden = !pk;
		if (!pk) { return; }
		var set = function (cls, text) {
			var e = line.querySelector('.motored-ship__pickup-' + cls);
			if (e) { e.textContent = text || ''; e.hidden = !text; }
		};
		set('name', pk.name);
		set('price', pk.price);
		set('eta', pk.eta);
		set('detail', pk.benefit);
	}
	// Quotes the product; fills its button, and the dialog when it shows this product.
	function quote(root, inDialog, explicit, input, source) {
		clearTimeout(requoteTimer);
		var d = dlg(), box = d && part('quote'), current = ++revision;
		var status = root.querySelector('.motored-ship__status'), form = root.querySelector('.motored-ship__form');
		var pc = input === undefined ? (state.input || state.postcode) : input;
		var productId = Number(root.getAttribute('data-product'));
		var variationId = Number(cartValue('variation_id'));
		function showing() { return box && mode === 'product' && product === root && d.open; }
		function finish(error) {
			pendingInput = undefined;
			form.elements.postcode.readOnly = false;
			status.textContent = error || '';
			root.classList.remove('is-loading');
			form.querySelector('button').disabled = false;
			if (d && product === root) { d.classList.remove('is-loading'); }
			if (showing()) {
				if (error) { box.hidden = true; ask(true); msg(error); }
			}
		}
		label(root, null);
		pickup(root, null);
		form.elements.postcode.value = pc || '';
		if (!pc) { finish(input === undefined ? '' : t.invalid); return; }
		if (doc.querySelector('form.variations_form input[name="variation_id"]') && !variationId) { finish(t.choose); return; }
		pendingInput = input;
		form.elements.postcode.readOnly = true;
		root.classList.add('is-loading');
		form.querySelector('button').disabled = true;
		status.textContent = t.loading;
		if (showing()) {
			d.classList.add('is-loading');
			msg('');
			ask(false);
			part('actions').hidden = true;
			box.hidden = false;
			box.textContent = t.loading;
		}
		var shouldTrack = inDialog || !!explicit;
		function outcome(name, zone, extra) {
			if (!shouldTrack || !Number.isSafeInteger(productId) || productId < 1) { return; }
			var properties = { product_id: productId };
			if (Number.isSafeInteger(variationId) && variationId > 0) { properties.variation_id = variationId; }
			if (extra) {
				for (var k in extra) { if (Object.prototype.hasOwnProperty.call(extra, k)) { properties[k] = extra[k]; } }
			}
			emit('motored-analytics', { name: name, data: region(properties, zone) });
		}
		outcome('shipping_quote_request', state.zone);
		var dataIn = {
			product_id: root.getAttribute('data-product') || '',
			variation_id: cartValue('variation_id'),
			qty: cartValue('quantity') || '1',
			postcode: pc
		};
		lastInputs = dataIn.variation_id + '|' + dataIn.qty;
		if (input !== undefined) { dataIn.include_zone = '1'; }
		return cachedQuote(dataIn).then(function (r) {
			if (current !== revision) { return; }
			var data = (r && r.data) || {};
			if (!r || !r.success || !data.quote || !Array.isArray(data.quote.options) || !data.trigger) {
				finish(data.message || t.error);
				outcome('shipping_quote_error');
				return;
			}
			if (input !== undefined && data.zone) { adopt(data.zone, pc, !explicit, source || 'product'); }
			label(root, data.trigger, data.html || '');
			pickup(root, data.quote.options.some(function (o) { return !o.pickup; }) ? data.pickup : null);
			if (showing()) {
				box.innerHTML = data.html || '';
				box.hidden = !data.html;
				part('actions').hidden = false;
			}
			finish();
			emit('motored:shipping', data.quote);
			var opts = data.quote.options;
			if (opts.length) {
				outcome('shipping_quote_success', data.quote, {
					options_count: opts.length,
					has_free_shipping: opts.some(function (o) { return o && o.free; }),
					has_pickup: !!data.pickup
				});
			} else {
				outcome('shipping_quote_unavailable', data.quote);
			}
		}, function () {
			if (current !== revision) { return; }
			finish(t.error);
			outcome('shipping_quote_error');
		});
	}
	function boxes(explicit) {
		all('[data-motored-ship]', function (root) { quote(root, mode === 'product' && product === root && dlg().open, explicit === true); });
	}

	// --- Wiring ---------------------------------------------------------------------------------------------------
	function init() {
		all('[data-motored-ship]', function (root) {
			root.hidden = false;
			root.querySelector('.motored-ship__form').addEventListener('submit', function (e) {
				e.preventDefault();
				var pc = this.elements.postcode.value.trim();
				if (!pc) { root.querySelector('.motored-ship__status').textContent = t.invalid; return; }
				quote(root, false, true, pc, 'product');
			});
		});
		var d = dlg();
		if (d) {
			part('form').addEventListener('submit', function (e) {
				e.preventDefault();
				submit(this.elements.postcode.value, this.querySelector('button'));
			});
			d.addEventListener('click', function (e) {
				if (e.target === d) { close(); return; } // Backdrop.
				var b = e.target.closest('button');
				if (!b) { return; }
				if (b.hasAttribute('data-motored-location-geo')) { geo(b); }
				if (b.hasAttribute('data-motored-location-change')) { part('quote').hidden = true; part('actions').hidden = true; ask(true); }
				if (b.hasAttribute('data-motored-location-done')) { close(); }
				if (b.hasAttribute('data-motored-location-clear')) {
					clear();
					result(null);
					part('postcode').value = '';
				}
			});
		}
		doc.addEventListener('click', function (e) {
			if (!e.target.closest) { return; }
			var ch = e.target.closest('[data-motored-location-change]');
			if (ch && ch.closest('[data-motored-ship]')) {
				e.preventDefault();
				clearTimeout(requoteTimer);
				revision++;
				pendingInput = undefined;
				var shipRoot = ch.closest('[data-motored-ship]');
				var shipForm = shipRoot.querySelector('.motored-ship__form');
				var shipStatus = shipRoot.querySelector('.motored-ship__status');
				inlineResults(shipRoot, '');
				if (shipStatus) { shipStatus.textContent = ''; }
				shipRoot.classList.remove('has-result', 'is-loading');
				if (shipForm) {
					shipForm.hidden = false;
					shipForm.elements.postcode.readOnly = false;
					var shipBtn = shipForm.querySelector('button');
					if (shipBtn) { shipBtn.disabled = false; }
					shipForm.elements.postcode.value = state.input || state.postcode || '';
					shipForm.elements.postcode.focus();
					if (shipForm.elements.postcode.select) { shipForm.elements.postcode.select(); }
				}
				return;
			}
			var p = e.target.closest('[data-motored-ship-open]');
			if (p && dlg()) { e.preventDefault(); open('product', p.closest('[data-motored-ship]')); return; }
			var o = e.target.closest('[data-motored-location-open]');
			if (o && dlg() && !o.closest('#motored-loc-dialog')) { e.preventDefault(); open('location'); }
			if (e.target.closest('.motored-ship-perk__close')) {
				state.dismissed = state.postcode;
				save();
				perk();
			}
		});
		// New markup arrives without our state: AJAX catalog swaps (card tags) and cart totals redraws (postcode trigger).
		doc.addEventListener('motored:filters-updated', paint);
		var lastProgressMsg = '';
		function syncProgress(announce) {
			var node = doc.querySelector('[data-motored-ship-progress]');
			var msg = node ? (node.getAttribute('data-motored-ship-progress-msg') || '') : '';
			if (announce && msg && msg !== lastProgressMsg) {
				var live = doc.querySelector('[data-motored-ship-progress-live]');
				if (live) { live.textContent = msg; }
			}
			lastProgressMsg = msg;
		}
		syncProgress(false);
		function invalidateQuotes() {
			lastQuote = null;
			cartEpoch++;
			if (state.postcode && doc.querySelector('[data-motored-ship]')) { boxes(); }
		}
		if (window.addEventListener) {
			window.addEventListener('pageshow', function (e) {
				if (e && e.persisted) {
					paint();
					invalidateQuotes();
					syncProgress(false);
				}
			});
		}
		if (window.jQuery) {
			var $b = window.jQuery(doc.body);
			$b.on('updated_cart_totals', function () { paint(); syncProgress(true); });
			$b.on('added_to_cart removed_from_cart updated_wc_div', function () { invalidateQuotes(); syncProgress(true); });
			$b.on('wc_fragments_refreshed', function () {
				var h = cartHash();
				if (h !== lastCartHash) {
					lastCartHash = h;
					invalidateQuotes();
				}
				syncProgress(true);
			});
		}
		function requote(e) {
			var target = e.target;
			if ((!state.postcode && !pendingInput) || !target || !target.closest || !target.closest('form.cart')) { return; }
			if (target.name === 'quantity' || target.name === 'variation_id' || (target.tagName === 'SELECT' && target.name && target.name.indexOf('attribute_') === 0)) {
				var root = doc.querySelector('[data-motored-ship]');
				if (!root) { return; }
				var form = root.querySelector('.motored-ship__form');
				if (form && !form.hidden && !root.classList.contains('is-loading')) { return; }
				var curInputs = cartValue('variation_id') + '|' + (cartValue('quantity') || '1');
				if (curInputs === lastInputs) { return; }
				lastInputs = curInputs;
				revision++;
				form.elements.postcode.readOnly = true;
				form.querySelector('button').disabled = true;
				label(root, null);
				pickup(root, null);
				clearTimeout(requoteTimer);
				requoteTimer = setTimeout(function () {
					// A new destination is not saved until its current quote succeeds.
					quote(root, mode === 'product' && product === root && dlg().open, true, pendingInput);
				}, 250);
			}
		}
		doc.addEventListener('input', requote);
		doc.addEventListener('change', requote);
		if (window.jQuery) { window.jQuery(doc.body).on('change', 'form.cart input[name="variation_id"], form.cart input[name="quantity"]', requote); }

		paint();
		var stale = !!state.postcode && (!state.zone || !state.exp || state.exp * 1000 < Date.now());
		if (cfg.cart && cfg.session) {
			try { sessionStorage.removeItem('motored_ship_sync'); } catch (e) { /* private mode */ }
		}
		if (cfg.cart && cfg.session && cfg.session !== state.postcode) {
			set(cfg.session, true).then(null, function () {}); // Changed with the cart's own shipping calculator.
		} else if (cfg.cart && state.postcode && !cfg.session) {
			var synced = '';
			try { synced = sessionStorage.getItem('motored_ship_sync') || ''; } catch (e) { /* private mode */ }
			if (synced !== state.postcode) {
				try { sessionStorage.setItem('motored_ship_sync', state.postcode); } catch (e) { /* private mode */ }
				set(state.input || state.postcode, true).then(function () { location.reload(); }, function () {});
			} else {
				set(state.input || state.postcode, true).then(null, function () {});
			}
		} else if (stale && doc.querySelector('[data-motored-ship]')) {
			quote(doc.querySelector('[data-motored-ship]'), false, false, state.input || state.postcode);
		} else if (stale) {
			set(state.input || state.postcode, true).then(null, function () {});
		} else {
			boxes();
		}
	}

	window.Motored = window.Motored || {};
	window.Motored.shipping = {
		version: 1,
		get: pub,
		open: function () { open('location'); },
		set: function (pc) { return set(pc, false, 'api').then(pub); }
	};

	if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
