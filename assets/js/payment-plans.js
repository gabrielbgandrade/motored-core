(function () {
	'use strict';
	// Fills the shared <dialog> from the server rows; variation data from WooCommerce's jQuery events, if present.
	var A = 'data-motored-plans', M;

	function dlg() { return M || (M = document.getElementById('motored-plans-dialog')); }

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		e.className = cls;
		e.textContent = text;
		return e;
	}

	// Row (contract 2.2): [name, main, detail, kind, short name, tag, optional discount].
	function fill(v) {
		var b = dlg().querySelector('tbody'), i, r, tr, th, td, k = 'motored-plans-dialog__';
		b.textContent = '';
		for (i = 0; i < v.r.length; i++) {
			r = v.r[i];
			tr = b.insertRow();
			tr.className = k + 'row' + (r[3] ? ' ' + k + 'row--' + r[3] : '');
			th = document.createElement('th');
			th.scope = 'row';
			th.className = k + 'name';
			if (r[4]) {
				th.appendChild(document.createTextNode(r[4] + ' '));
				if (r[5]) { th.appendChild(el('span', k + 'tag', r[5])); }
			} else {
				th.textContent = r[0];
			}
			tr.appendChild(th);
			td = tr.insertCell();
			td.className = k + 'amount';
			if (r[6]) {
				td.appendChild(el('span', k + 'discount', r[6]));
				td.appendChild(document.createElement('br'));
			}
			td.appendChild(el('span', k + 'main', r[1]));
			if (r[2]) {
				td.appendChild(document.createElement('br'));
				td.appendChild(el('small', k + 'detail', r[2]));
			}
		}
	}

	document.addEventListener('click', function (e) {
		var l = e.target.closest ? e.target.closest('.motored-plans-link') : null, m = dlg(), v;
		if (!m) { return; }
		if (!l) {
			if (e.target === m && m.close) { m.close(); }
			return;
		}
		e.preventDefault();
		try { v = JSON.parse(l.getAttribute(A)); } catch (x) { return; }
		if (!v || !v.r) { return; }
		fill(v);
		if (m.showModal) { m.showModal(); } else { m.setAttribute('open', ''); }
		document.dispatchEvent(new CustomEvent('motored-analytics', { detail: { name: 'payment_options_view', data: {} } }));
	});

	function update(v, reset) {
		var w = document.querySelector('.motored-plans[data-mv]'), a, l;
		if (!w) { return; }
		a = w.querySelector('.motored-plans-link');
		l = w.querySelector('.motored-plans-line');
		if (!a || !l) { return; }
		var c = w.querySelector('.motored-plans-cash'), p, o;
		if (!w.o) { w.o = { l: l.innerHTML, a: a.getAttribute(A), c: c ? c.innerHTML : '' }; }
		if (v) {
			// Keep <strong class="motored-plans-line__amount"> (contract 1.8) while reflecting exact vs approx. wording from v.l.
			var idx = v.l && v.a ? v.l.indexOf(v.a) : -1;
			if (idx !== -1) {
				var before = v.l.slice(0, idx), after = v.l.slice(idx + v.a.length);
				l.textContent = '';
				if (before) { l.appendChild(document.createTextNode(before)); }
				l.appendChild(el('strong', 'motored-plans-line__amount', v.a));
				if (after) { l.appendChild(document.createTextNode(after)); }
			} else {
				l.textContent = v.l;
			}
			a.setAttribute(A, JSON.stringify(v));
			// Transfer price (contract 1.8): update it, or hide it when none discounts.
			if (c) {
				p = c.querySelector('.motored-plans-cash__price');
				o = c.querySelector('.motored-plans-cash__off');
				if (v.c && p) {
					p.textContent = v.c.p;
					if (o) { o.textContent = o.textContent.replace(/^[\d.,]+/, v.c.o); }
				}
				c.hidden = !v.c;
			}
		} else if (reset) {
			l.innerHTML = w.o.l;
			a.setAttribute(A, w.o.a);
			if (c) { c.innerHTML = w.o.c; c.hidden = false; }
		}
		w.hidden = !v && !reset;
	}

	if (window.jQuery) {
		window.jQuery(document)
			.on('found_variation', '.variations_form', function (e, v) { update(v && v.motored_plans, false); })
			.on('reset_data', '.variations_form', function () { update(null, true); });
	}
})();
