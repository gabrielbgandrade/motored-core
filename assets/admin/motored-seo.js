/**
 * Admin: live Google SERP snippet preview, effective character counters, redirect delete confirmation and 404 prefill.
 * Loaded only on managed post/term edit screens and WooCommerce > Settings > Motored > SEO; zero dependencies.
 */
(function () {
	'use strict';

	function initSerpBox() {
		var box = document.getElementById('motored-seo-box');
		if (!box) {
			return;
		}
		var titleInput = box.querySelector('[data-seo-title-input]') || document.getElementById('motored-seo-title');
		var descInput  = box.querySelector('[data-seo-desc-input]') || document.getElementById('motored-seo-desc');
		var serpTitle  = box.querySelector('[data-serp-title]');
		var serpDesc   = box.querySelector('[data-serp-desc]');
		var fbTitle    = box.dataset.fallbackTitle || '';
		var fbDesc     = box.dataset.fallbackDesc || '';

		function updateCounter(input, fallbackText) {
			if (!input) {
				return;
			}
			var el = box.querySelector('[data-counter-for="' + input.id + '"]');
			if (!el) {
				return;
			}
			var max       = parseInt(el.dataset.max || '60', 10);
			var custom    = input.value.trim();
			var effective = custom || fallbackText;
			var len       = effective.length;
			el.textContent = custom ? '(' + len + ' / ' + max + ')' : '(' + len + ' / ' + max + ' · auto)';
			el.classList.toggle('motored-box__counter--over', len > max);
		}

		function refresh() {
			if (titleInput && serpTitle) {
				var t = titleInput.value.trim();
				serpTitle.textContent = t || fbTitle;
			}
			if (descInput && serpDesc) {
				var d = descInput.value.trim();
				serpDesc.textContent = d || fbDesc;
			}
			updateCounter(titleInput, fbTitle);
			updateCounter(descInput, fbDesc);
		}

		if (titleInput) {
			titleInput.addEventListener('input', refresh);
		}
		if (descInput) {
			descInput.addEventListener('input', refresh);
		}
		refresh();
	}

	function initSettingsHelpers() {
		document.addEventListener('click', function (ev) {
			var confirmEl = ev.target && ev.target.closest ? ev.target.closest('[data-motored-confirm]') : null;
			if (confirmEl) {
				var msg = confirmEl.getAttribute('data-motored-confirm') || '';
				if (msg && !window.confirm(msg)) {
					ev.preventDefault();
					return;
				}
			}

			var prefillBtn = ev.target && ev.target.closest ? ev.target.closest('[data-motored-prefill-src]') : null;
			if (prefillBtn) {
				ev.preventDefault();
				var srcInput = document.getElementById('motored-redir-src');
				var dstInput = document.getElementById('motored-redir-dst');
				if (srcInput) {
					srcInput.value = prefillBtn.getAttribute('data-motored-prefill-src') || '';
					srcInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
				}
				if (dstInput) {
					dstInput.focus();
				}
			}
		});
	}

	function boot() {
		initSerpBox();
		initSettingsHelpers();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
