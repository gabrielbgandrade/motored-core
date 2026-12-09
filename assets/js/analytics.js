(() => {
	'use strict';

	const boot = window.motoredAnalyticsConfig;
	const hook = 'motoredAnalyticsBeforeSend';
	const loc = window.location;
	const own = (object, key) => Object.prototype.hasOwnProperty.call(object, key);
	const excluded = () => {
		const params = new URLSearchParams(loc.search);
		return window.top !== window || navigator.webdriver || document.prerendering ||
			!boot.domains.includes(loc.hostname) || boot.preview.some(key => params.has(key));
	};

	// Never adopt a tracker that may bypass our hook.
	const occupied = () => window.umami || window.umamiConfig || window[hook] ||
		document.querySelector('script[data-website-id]');

	function optedOut() {
		const dnt = boot.dnt && [navigator.doNotTrack, navigator.msDoNotTrack, window.doNotTrack]
			.some(value => ['1', 'yes'].includes(String(value).toLowerCase()));
		const gpc = boot.gpc && navigator.globalPrivacyControl === true;
		let cookie = '';
		let manual = false;
		try {
			cookie = document.cookie.split(/;\s*/).find(value => value.startsWith(`${boot.cookie}=`))?.split('=')[1] || '';
		} catch (_) { /* Cookie access can be blocked. */ }
		try {
			manual = Boolean(window.localStorage.getItem('umami.disabled'));
		} catch (_) { /* Storage can be blocked. */ }
		const value = manual ? 'off' : cookie === 'off' ? '' : dnt && gpc ? 'both' : dnt ? 'dnt' : gpc ? 'gpc' : '';
		if (value && value !== cookie) {
			try {
				document.cookie = `${boot.cookie}=${value}; Path=/; SameSite=Lax${loc.protocol === 'https:' ? '; Secure' : ''}`;
			} catch (_) { /* The current visit is still excluded. */ }
		}
		return manual || cookie === 'off' || dnt || gpc ||
			(boot.dnt && (cookie === 'dnt' || cookie === 'both')) ||
			(boot.gpc && (cookie === 'gpc' || cookie === 'both'));
	}

	if (!boot || excluded() || optedOut() || occupied()) return;

	const metrics = ['ttfb', 'fcp', 'lcp', 'cls', 'inp'];
	const handoffKey = 'motored_analytics_handoff';
	const handoffTtl = 15000;
	let track, pageview = false, expired = false;
	const queue = (window.motoredAnalyticsEvents || []).slice(0, 32);
	const encoder = new TextEncoder();

	function normalize(name, data) {
		if (typeof name !== 'string' || !own(boot.schemas, name)) return null;
		const { required, optional } = boot.schemas[name];
		const cleaned = {};
		for (const [key, type] of Object.entries({ ...optional, ...required })) {
			const value = data && own(data, key) ? data[key] : undefined;
			const valid =
				(type === 'int' && Number.isSafeInteger(value) && value >= 0 && value < 1e14) ||
				(type === 'number' && Number.isFinite(value) && Math.abs(value) < 1e14) ||
				(type === 'bool' && typeof value === 'boolean') ||
				(type === 'string' && typeof value === 'string' && value.trim() &&
					encoder.encode(value).length <= 160 && !/[\u0000-\u001f\u007f<>@]|:\/\/|^[\p{Z}\s]*[=+\-@]/u.test(value));
			if (!valid && own(required, key)) return null;
			if (valid) cleaned[key] = type === 'string' ? value.trim()
				: type === 'number' ? Math.sign(value) * Number(Math.abs(value).toFixed(4)) : value;
		}
		return cleaned;
	}

	function restoreHandoff() {
		try {
			const raw = window.sessionStorage && window.sessionStorage.getItem(handoffKey);
			if (!raw) return;
			window.sessionStorage.removeItem(handoffKey);
			const saved = JSON.parse(raw);
			const now = Date.now();
			if (!Array.isArray(saved)) return;
			for (const entry of saved.slice(0, 8)) {
				if (queue.length >= 32) break;
				if (entry && typeof entry.name === 'string' && Number.isFinite(entry.ts) && now - entry.ts <= handoffTtl) {
					const clean = normalize(entry.name, entry.data);
					if (clean) queue.push({ name: entry.name, data: clean });
				}
			}
		} catch (_) { /* Storage can be blocked or unavailable. */ }
	}

	function persistHandoff() {
		if (track || expired || !queue.length) return;
		try {
			if (!window.sessionStorage) return;
			const now = Date.now();
			const out = [];
			for (const entry of queue) {
				if (out.length >= 8) break;
				if (entry && typeof entry.name === 'string') {
					const clean = normalize(entry.name, entry.data);
					if (clean) out.push({ name: entry.name, data: clean, ts: now });
				}
			}
			if (out.length) window.sessionStorage.setItem(handoffKey, JSON.stringify(out));
		} catch (_) { /* Storage can be blocked. */ }
	}

	restoreHandoff();

	function safeUrl() {
		const url = new URL(loc.href);
		const { path, verified } = boot.route;
		// Never infer a report path from arbitrary history mutations.
		if (!verified) return path;
		// Paginated archives (/shop/page/2/) report their canonical path.
		const rest = url.pathname.startsWith(path) ? url.pathname.slice(path.length) : null;
		if (url.pathname !== path && (rest === null || !/^\/?page\/\d+\/?$/.test(rest))) return '/other';
		for (const key of url.searchParams.keys()) {
			if (key === 's') return '/search';
			if (key === 'orderby') continue; // Catalog sort, not an order id.
			if (/key|token|email|phone|passw|order|recover|redirect|nonce|session|cart|reset/i.test(key)) return '/other';
		}
		if (!boot.utm) return path;
		const utm = new URLSearchParams();
		for (const key of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content']) {
			const values = url.searchParams.getAll(key);
			if (values.length === 1 && /^[a-z][a-z0-9_-]{0,39}$/i.test(values[0]) &&
				!/[0-9]{5,}|[a-f0-9]{12,}/i.test(values[0])) utm.set(key, values[0]);
		}
		const query = utm.toString();
		return query ? `${path}?${query}` : path;
	}

	function referrerOrigin(raw) {
		try {
			const ref = new URL(raw);
			if (/^https?:$/.test(ref.protocol) && !ref.username && !ref.password &&
				ref.origin !== loc.origin && ref.origin.length <= 180) return ref.origin;
		} catch (_) { /* Unparseable or absent. */ }
		return '';
	}

	function envelope(referrer, screen, language) {
		return {
			website: boot.target.website,
			hostname: loc.hostname,
			url: safeUrl(),
			title: '',
			referrer: referrerOrigin(referrer),
			...(typeof screen === 'string' && /^\d{1,5}x\d{1,5}$/.test(screen) ? { screen } : {}),
			...(typeof language === 'string' && /^[a-z]{2,8}(?:-[a-z0-9]{1,8}){0,3}$/i.test(language) ? { language } : {}),
		};
	}

	function beforeSend(type, payload) {
		if (!track || !payload || excluded() || optedOut()) return false;
		const result = envelope(payload.referrer, payload.screen, payload.language);
		if (type === 'performance' && boot.performance) {
			for (const key of metrics) {
				if (Number.isFinite(payload[key]) && payload[key] >= 0 &&
					payload[key] <= (key === 'cls' ? 100 : 60000)) result[key] = payload[key];
			}
			return metrics.some(key => own(result, key)) ? result : false;
		}
		if (type !== 'event') return false;
		if (own(payload, 'name')) {
			const data = normalize(payload.name, payload.data);
			return data ? { ...result, name: payload.name, data } : false;
		}
		if (!pageview || own(payload, 'data')) return false;
		pageview = false;
		return result;
	}

	function send(name, data) {
		if (excluded() || optedOut()) return;
		const payload = {};
		if (name !== undefined) {
			const clean = normalize(name, data);
			if (!clean) return;
			payload.name = name;
			payload.data = clean;
		}
		// Abort serialization if the tracker ignores beforeSend.
		Promise.resolve(track(defaults => ({
			...payload, referrer: defaults.referrer, screen: defaults.screen, language: defaults.language,
			toJSON() { throw new Error('Analytics beforeSend required'); },
		}))).catch(() => {});
	}

	function enqueue(name, data) {
		if (expired || typeof name !== 'string') return;
		if (track) send(name, data);
		else if (queue.length < 32) queue.push({ name, data });
	}

	document.addEventListener('motored-analytics', ({ detail }) => {
		if (!detail || typeof detail.name !== 'string') return;
		enqueue(detail.name, detail.data);
	});

	if (typeof window.addEventListener === 'function') {
		window.addEventListener('pagehide', persistHandoff);
	}

	function contactSource(link) {
		if (link.closest('.motored-wa')) return 'floating';
		if (link.closest('header, .header')) return 'header';
		if (link.closest('footer, .footer-wrapper')) return 'footer';
		if (link.closest('.product, .summary, .product-info')) return 'product';
		return 'page';
	}

	function bindClicks() {
		const watchContact = own(boot.schemas, 'whatsapp_click') || own(boot.schemas, 'phone_click');
		const watchSelect = own(boot.schemas, 'select_item') ||
			own(boot.schemas, 'compatibility_product_select') ||
			own(boot.schemas, 'bike_page_product_select');
		if (!watchContact && !watchSelect) return;

		document.addEventListener('click', (event) => {
			const target = event && event.target;
			const link = target && typeof target.closest === 'function' ? target.closest('a[href]') : null;
			if (!link) return;
			const href = link.getAttribute('href') || '';

			if (watchContact) {
				if (/^tel:/i.test(href)) {
					const data = { page_type: (boot.page && boot.page.type) || 'other', source: contactSource(link) };
					if (boot.page && Number.isSafeInteger(boot.page.product) && boot.page.product > 0) {
						data.product_id = boot.page.product;
					}
					enqueue('phone_click', data);
					return;
				}
				try {
					const parsed = new URL(link.href, loc.href);
					if (/^(?:wa\.me|api\.whatsapp\.com|web\.whatsapp\.com|(?:www\.)?whatsapp\.com)$/i.test(parsed.hostname)) {
						const data = { page_type: (boot.page && boot.page.type) || 'other', source: contactSource(link) };
						if (boot.page && Number.isSafeInteger(boot.page.product) && boot.page.product > 0) {
							data.product_id = boot.page.product;
						}
						enqueue('whatsapp_click', data);
						return;
					}
				} catch (_) { /* Unparseable link. */ }
			}

			if (!watchSelect || link.classList.contains('add_to_cart_button') || link.classList.contains('ajax_add_to_cart')) return;
			let marker = link.hasAttribute('data-motored-analytics-product') ? link : null;
			if (!marker) {
				const card = link.closest('li.product, .product-small, .product, .wc-block-grid__product, article');
				const candidate = card && card.querySelector('[data-motored-analytics-product]');
				if (candidate) {
					const expected = candidate.getAttribute('data-motored-analytics-path') || '';
					try {
						const dest = new URL(link.href, loc.href);
						if (dest.origin === loc.origin && (!expected || dest.pathname === expected)) {
							marker = candidate;
						}
					} catch (_) { /* Ignore invalid href. */ }
				}
			}
			if (!marker) return;
			const productId = Number(marker.getAttribute('data-motored-analytics-product'));
			if (!Number.isSafeInteger(productId) || productId < 1) return;
			enqueue('select_item', { product_id: productId });
			if (marker.getAttribute('data-motored-analytics-compat') === '1') {
				enqueue('compatibility_product_select', { product_id: productId });
			}
			if (boot.page && boot.page.type === 'bike') {
				enqueue('bike_page_product_select', { product_id: productId });
			}
		});
	}

	function bindVariations() {
		if (!boot.page || boot.page.type !== 'product' || !own(boot.schemas, 'select_variation')) return;
		let lastVariation = 0;
		function emitVariation(productId, variationId, inStock) {
			if (!Number.isSafeInteger(productId) || productId < 1 || !Number.isSafeInteger(variationId) || variationId < 1) return;
			if (variationId === lastVariation) return;
			lastVariation = variationId;
			const data = { product_id: productId, variation_id: variationId };
			if (typeof inStock === 'boolean') data.in_stock = inStock;
			enqueue('select_variation', data);
		}
		document.addEventListener('change', (event) => {
			const input = event && event.target;
			if (!input || input.name !== 'variation_id' || typeof input.closest !== 'function') return;
			const form = input.closest('form.variations_form');
			if (!form) return;
			const productId = Number(form.getAttribute('data-product_id') || boot.page.product);
			const variationId = Number(input.value);
			let inStock;
			try {
				const list = JSON.parse(form.getAttribute('data-product_variations') || '[]');
				const found = Array.isArray(list) && list.find(item => item && Number(item.variation_id) === variationId);
				if (found && typeof found.is_in_stock === 'boolean') inStock = found.is_in_stock;
			} catch (_) { /* Ignore unparseable variations. */ }
			emitVariation(productId, variationId, inStock);
		});
		if (window.jQuery) {
			window.jQuery(document).on('found_variation', (event, variation) => {
				if (!variation) return;
				const form = event && event.target && typeof event.target.closest === 'function' ? event.target.closest('form.variations_form') : null;
				const productId = Number((form && form.getAttribute('data-product_id')) || boot.page.product);
				const variationId = Number(variation.variation_id);
				emitVariation(productId, variationId, typeof variation.is_in_stock === 'boolean' ? variation.is_in_stock : undefined);
			});
		}
	}

	function bindAjaxAddToCart() {
		if (!own(boot.schemas, 'add_to_cart') || !window.jQuery) return;
		const $ = window.jQuery;
		$(document).ajaxSend((_, xhr, settings) => {
			if (!settings || String(settings.type || '').toUpperCase() !== 'POST' || typeof settings.url !== 'string') return;
			try {
				const url = new URL(settings.url, loc.href);
				if (url.origin === loc.origin && url.searchParams.get('wc-ajax') === 'add_to_cart') {
					xhr.setRequestHeader('X-Motored-Analytics-Add', '1');
				}
			} catch (_) { /* Ignore invalid URL. */ }
		});
		$(document.body).on('added_to_cart', (_, fragments) => {
			const html = fragments && fragments['template[data-motored-analytics-add]'];
			if (typeof html !== 'string' || typeof window.DOMParser !== 'function') return;
			try {
				const parsed = new window.DOMParser().parseFromString(html, 'text/html');
				const tpl = parsed.querySelector('template[data-motored-analytics-add]');
				const raw = tpl && tpl.getAttribute('data-motored-analytics-add');
				const items = raw ? JSON.parse(raw) : [];
				if (Array.isArray(items)) {
					for (const item of items.slice(0, 8)) enqueue('add_to_cart', item);
				}
			} catch (_) { /* Ignore malformed fragment. */ }
		});
	}

	function bindDom() {
		bindClicks();
		bindVariations();
		bindAjaxAddToCart();
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bindDom, { once: true });
	else bindDom();

	function load() {
		const script = document.createElement('script');
		script.id = boot.id;
		script.defer = true;
		script.referrerPolicy = 'no-referrer';
		const attrs = {
			'website-id': boot.target.website, 'host-url': boot.target.base,
			domains: boot.domains.join(','), 'before-send': hook, 'exclude-hash': 'true',
			'exclude-search': 'true', 'do-not-track': String(boot.dnt),
			'auto-track': String(boot.performance), 'auto-pageview': 'false',
			performance: String(boot.performance), errors: 'false',
		};
		for (const [key, value] of Object.entries(attrs)) script.setAttribute(`data-${key}`, value);
		window[hook] = beforeSend;
		script.src = boot.target.script;

		const cleanup = () => {
			expired = true;
			queue.length = 0;
			script.remove();
		};
		const deadline = setTimeout(cleanup, 4000);
		script.addEventListener('error', () => {
			clearTimeout(deadline);
			cleanup();
		}, { once: true });
		script.addEventListener('load', () => {
			clearTimeout(deadline);
			if (expired || typeof window.umami?.track !== 'function' || optedOut()) return cleanup();
			track = window.umami.track.bind(window.umami);
			if (boot.pageviews) {
				pageview = true;
				send();
			}
			for (const event of queue.splice(0)) send(event.name, event.data);
		}, { once: true });
		document.head.appendChild(script);
	}

	load();
})();
