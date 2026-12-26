(function () {
	'use strict';
	var st = new WeakMap(), busy = 0;
	var SEL = '#form-checkout__installments,select[id^="mp-super-token-installments-select-"]';
	var $ = function (q, r) { return (r || document).querySelector(q); };
	var $$ = function (q, r) { return (r || document).querySelectorAll(q); };
	var int = function (v) { return parseInt(v, 10); };

	function plan() {
		var w = $('.motored-plan-selector'), d = w && w.dataset;
		if (d && d.motoredPlanMax) {
			var r = $('.motored-plan-option__input:checked', w);
			var m = int((r && r.dataset && r.dataset.planMax) || d.motoredPlanMax);
			if (m > 0) { return { m: m, t: d.motoredPlanType || '', c: d.motoredPlanExclCredit !== '0' }; }
		}
		var o = window.motoredOrderPlan;
		return o && int(o.max) > 0 ? { m: int(o.max), t: o.type || '', c: o.exclCredit !== false } : null;
	}

	function cap(sel, max) {
		var cur = Array.from($$('option', sel)), e = st.get(sel);
		if (!e || cur.some(function (o) { return !e.s.has(o); })) {
			st.set(sel, e = { l: cur.slice(), s: new Set(cur) });
		}
		var keep = e.l.filter(function (o) { var n = int(o.value); return isNaN(n) || n <= max; });
		var val = sel.value, bad = !isNaN(int(val)) && int(val) > max;
		var ch = cur.length !== keep.length || keep.some(function (o, i) { return o !== cur[i]; });
		if (ch) {
			keep.forEach(function (o) { sel.appendChild(o); });
			cur.forEach(function (o) { if (keep.indexOf(o) < 0 && o.parentNode === sel) { sel.removeChild(o); } });
		}
		if (bad) {
			sel.value = '';
			if (sel.id === 'form-checkout__installments') {
				var h = $('#cardInstallments'), tx = $('#mp-installments-tax-info');
				if (h) { h.value = ''; }
				if (tx) { tx.style.display = 'none'; }
			}
		} else if (ch) { sel.value = val; }
	}

	function sync() {
		var p = !busy && plan();
		if (!p) { return; }
		busy = 1;
		try {
			$$(SEL).forEach(function (s) { cap(s, p.m); });
			$$('[data-type]', $('#payment') || document).forEach(function (el) {
				var t = el.getAttribute('data-type') || '';
				var hide = (p.c && t === 'digital_currency') || (p.t === 'cash' && /_card$/.test(t));
				el.toggleAttribute ? el.toggleAttribute('hidden', hide) : (hide ? el.setAttribute('hidden', '') : el.removeAttribute('hidden'));
			});
		} finally { busy = 0; }
	}

	document.addEventListener('click', function (e) {
		var c = e.target.closest && e.target.closest('[data-motored-plans-more],[data-motored-switch-gateway]');
		if (!c) { return; }
		var w = c.closest('.motored-plan-selector');
		if (c.hasAttribute('data-motored-plans-more')) {
			if (!w) { return; }
			var open = w.classList.toggle('is-expanded');
			c.setAttribute('aria-expanded', open ? 'true' : 'false');
			c.textContent = open ? (c.dataset.less || c.textContent) : (c.dataset.more || c.textContent);
			return;
		}
		if (w) {
			$$('.motored-plan-option__input', w).forEach(function (r) { r.checked = false; });
			var sp = c.dataset.motoredSwitchPlan;
			if (sp) {
				var h = $('input[type="hidden"][name="motored_plan"]', w) || document.createElement('input');
				h.type = 'hidden'; h.name = 'motored_plan'; h.value = sp;
				if (!h.parentNode) { w.appendChild(h); }
			}
		}
		var tg = $('input[name="payment_method"][value="' + c.dataset.motoredSwitchGateway + '"]');
		if (tg) {
			var was = tg.checked; tg.click();
			if (!was) { tg.checked = true; tg.dispatchEvent(new Event('change', { bubbles: true })); }
		}
	});

	document.addEventListener('change', function (e) {
		var t = e.target;
		if (t && t.matches && t.matches('.motored-plan-option__input,input[name="payment_method"]')) { sync(); }
	});

	var root = $('form.checkout,form#order_review') || document.body;
	if (root && typeof MutationObserver === 'function') {
		new MutationObserver(sync).observe(root, { childList: true, subtree: true });
	}
	sync();
}());
