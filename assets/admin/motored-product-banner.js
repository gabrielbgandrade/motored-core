/**
 * Product banner admin (motored-core ProductBanner): confirm before "Remove design" (the designed banner post is
 * deleted for good). The banner itself is edited in the theme's builder. Vanilla JS.
 */
(function () {
	'use strict';
	document.addEventListener('click', function (e) {
		var a = e.target && e.target.closest ? e.target.closest('[data-motored-banner-confirm]') : null;
		if (a && !window.confirm(a.getAttribute('data-motored-banner-confirm') || '')) {
			e.preventDefault();
		}
	});
})();
