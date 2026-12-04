/* Cart link (CartLink module): "Compartir este carrito" opens the share dialog; copy the link. Cart page only. */
(function () {
	'use strict';
	function copied(b) {
		var label = b.textContent;
		b.textContent = b.getAttribute('data-done') || label;
		b.classList.add('is-done');
		setTimeout(function () { b.textContent = label; b.classList.remove('is-done'); }, 2000);
	}
	document.addEventListener('click', function (e) {
		var open = e.target.closest('[data-motored-cart-link-open]');
		if (open) {
			// The cart totals are replaced by WooCommerce's AJAX update: always look the dialog up again.
			var d = document.getElementById(open.getAttribute('aria-controls'));
			if (d && typeof d.showModal === 'function') {
				d.showModal();
				document.dispatchEvent(new CustomEvent('motored-analytics', { detail: { name: 'cart_link_open', data: {} } }));
			}
			return;
		}
		if (e.target.matches && e.target.matches('dialog[data-motored-cart-link]')) {
			e.target.close(); // Backdrop.
			return;
		}
		var b = e.target.closest('[data-motored-cart-link-copy]');
		if (!b) { return; }
		var box = b.closest('[data-motored-cart-link]');
		var input = box && box.querySelector('input');
		if (!input) { return; }
		// Older or embedded browsers refuse the Clipboard API: select the link and try the legacy copy.
		var legacy = function () {
			input.focus();
			input.select();
			try { if (document.execCommand('copy')) { copied(b); } } catch (err) { /* Selected: the visitor copies it. */ }
		};
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(input.value).then(function () { copied(b); }, legacy);
		} else {
			legacy();
		}
	});
	document.addEventListener('focusin', function (e) {
		if (e.target.matches && e.target.matches('[data-motored-cart-link] input')) { e.target.select(); }
	});
}());
