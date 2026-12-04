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

	function safeUrl() {
		const url = new URL(loc.href);
		const { path, verified } = boot.route;
		// Never infer a report path from arbitrary history mutations.
		if (!verified) return path;
		if (url.pathname !== path) return '/other';
		for (const key of url.searchParams.keys()) {
			if (key === 's') return '/search';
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

	document.addEventListener('motored-analytics', ({ detail }) => {
		if (expired || !detail || typeof detail.name !== 'string') return;
		if (track) send(detail.name, detail.data);
		else if (queue.length < 32) queue.push(detail);
	});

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
