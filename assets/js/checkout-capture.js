(function () {
	'use strict';
	// Theme-agnostic: only WooCommerce core markup (classic form.checkout, Blocks checkout) and standard
	// input type/autocomplete attributes; no layout ids or theme classes.
	var c = window.motoredCapture, t, last = '', busy = 0;
	var ROOT = 'form.checkout, form.wc-block-checkout__form, .wp-block-woocommerce-checkout';
	if (!c) { return; }

	function root() { return document.querySelector(ROOT); }

	function val(r, sel) {
		var n = r.querySelectorAll(sel), i, v;
		for (i = 0; i < n.length; i++) {
			v = (n[i].value || '').trim();
			if (v) { return v; }
		}
		return '';
	}

	function data() {
		var r = root();
		if (!r) { return null; }
		var d = {
			email: val(r, 'input[type="email"], input[autocomplete~="email"]'),
			phone: val(r, 'input[type="tel"], input[autocomplete~="tel"]'),
			name: val(r, 'input[autocomplete~="given-name"]')
		};
		var emailOk = d.email.length >= 6 && d.email.length <= 100 && /^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/.test(d.email);
		var digits = d.phone.replace(/\D/g, '');
		var intl = /^(\+|00)/.test(d.phone);
		var phoneOk = !/[^\d\s().+\-\/]/.test(d.phone) && digits.length <= 15 && digits.length >= (intl ? 8 : 10);
		return (emailOk || phoneOk) ? d : null;
	}

	// exit: the page is going away (tab hidden, navigation): send now with a beacon.
	function send(exit) {
		clearTimeout(t);
		var d = data();
		if (!d) { return; }
		var key = JSON.stringify(d);
		if (key === last) { return; }
		var body = new URLSearchParams({ email: d.email, phone: d.phone, name: d.name, nonce: c.nonce });
		if (exit && navigator.sendBeacon) {
			if (navigator.sendBeacon(c.url, body)) { last = key; }
			return;
		}
		if (!window.fetch) { return; }
		if (busy) { queue(2000); return; }
		busy = 1;
		last = key;
		try {
			fetch(c.url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true })
				// Not stored (rate limit, server error): forget it so the next edit or exit sends it again.
				.then(function (res) { if (!res.ok && res.status !== 422) { last = ''; } })
				.catch(function () { last = ''; })
				.then(function () { busy = 0; });
		} catch (e) { last = ''; busy = 0; }
	}

	function queue(ms) {
		clearTimeout(t);
		t = setTimeout(function () { send(false); }, ms);
	}

	// Typing waits for a pause (no half-typed phone); leaving the field or picking autofill sends soon.
	function on(ms) {
		return function (e) {
			var r = root();
			if (r && e.target && r.contains(e.target)) { queue(ms); }
		};
	}

	// Blocks renders the checkout after this script runs: listen on the document, resolve the form lazily.
	document.addEventListener('input', on(4000));
	document.addEventListener('change', on(600));
	document.addEventListener('focusout', on(600));
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') { send(true); }
	});
	window.addEventListener('pagehide', function () { send(true); });
	queue(1500);
}());
