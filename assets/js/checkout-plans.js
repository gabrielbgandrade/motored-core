(() => {
	'use strict';
	let st = new WeakMap(), busy = 0, lastMsg = '', seen = 0;
	const D = document, SEL = '#form-checkout__installments,select[id^="mp-super-token-installments-select-"]';
	const PS = '.motored-plan-selector', PM = 'input[name="payment_method"]', PI = '.motored-plan-option__input';
	const $ = (q, r) => (r || D).querySelector(q);
	const $$ = (q, r) => (r || D).querySelectorAll(q);
	const int = (v) => parseInt(v, 10);


	const plan = () => {
		const w = $(PS), d = w && w.dataset;
		if (d && d.motoredPlanMax) {
			const r = $(PI + ':checked', w);
			const m = int((r && r.dataset && r.dataset.planMax) || d.motoredPlanMax);
			if (m > 0) { return { m, t: d.motoredPlanType || '', c: d.motoredPlanExclCredit !== '0' }; }
		}
		const o = window.motoredOrderPlan;
		return o && int(o.max) > 0 ? { m: int(o.max), t: o.type || '', c: o.exclCredit !== false } : null;
	};

	const ld = () => $$(PS + ',[data-motored-checkout-total]').forEach((e) => {
		e.classList.add('is-loading');
		e.setAttribute('aria-busy', 'true');
	});

	const cap = (sel, max) => {
		const cur = Array.from($$('option', sel));
		let e = st.get(sel);
		(!e || cur.some((o) => !e.s.has(o))) && st.set(sel, e = { l: cur.slice(), s: new Set(cur) });
		const keep = e.l.filter((o) => { const n = int(o.value); return isNaN(n) || n <= max; });
		const val = sel.value, bad = !isNaN(int(val)) && int(val) > max;
		const ch = cur.length !== keep.length || keep.some((o, i) => o !== cur[i]);
		if (ch) {
			keep.forEach((o) => sel.appendChild(o));
			cur.forEach((o) => keep.indexOf(o) < 0 && o.parentNode === sel && sel.removeChild(o));
		}
		if (bad) {
			sel.value = '';
			if (sel.id === 'form-checkout__installments') {
				const h = $('#cardInstallments'), tx = $('#mp-installments-tax-info');
				h && (h.value = '');
				tx && (tx.style.display = 'none');
			}
		} else if (ch) { sel.value = val; }
	};

	const sync = () => {
		const pn = $('[data-motored-ship-progress=checkout]');
		const m = (pn && pn.getAttribute('data-motored-ship-progress-msg')) || '';
		const lv = seen && m && m !== lastMsg && $('.motored-ship-progress__live');
		lv && (lv.textContent = m);
		lastMsg = m; seen = 1;
		const p = !busy && plan();
		if (!p) { return; }
		busy = 1;
		try {
			$$(SEL).forEach((s) => cap(s, p.m));
			$$('[data-type]', $('#payment') || D).forEach((el) => {
				const t = el.getAttribute('data-type') || '';
				el.toggleAttribute('hidden', (p.c && t === 'digital_currency') || (p.t === 'cash' && /_card$/.test(t)));
			});
		} finally { busy = 0; }
	};

	D.addEventListener('click', (e) => {
		const c = e.target.closest && e.target.closest('[data-motored-plans-more]');
		if (!c) { return; }
		const w = c.closest(PS), cd = c.dataset;
		if (!w) { return; }
		const open = w.classList.toggle('is-expanded');
		c.setAttribute('aria-expanded', open ? 'true' : 'false');
		c.textContent = (open ? cd.less : cd.more) || c.textContent;
	});

	D.addEventListener('change', (e) => {
		const t = e.target;
		if (!t || !t.matches) { return; }
		// WooCommerce also clicks radios while restoring fragments.
		if (e.isTrusted && t.matches(PM)) {
			D.body.dispatchEvent(new Event('update_checkout', { bubbles: true }));
		}
		if (e.isTrusted && t.matches(PI) && t.dataset.motoredPreviewGateway) {
			const id = t.dataset.motoredPreviewGateway;
			const radio = $(PM + '[value="' + id + '"]');
			if (radio) { radio.click(); }
		}
		t.matches(PI + ',' + PM + ',input.shipping_method') && (ld(), sync());
	});

	const root = $('form.checkout,form#order_review') || D.body;
	root && typeof MutationObserver === 'function' && new MutationObserver(sync).observe(root, { childList: true, subtree: true });
	sync();
})();
