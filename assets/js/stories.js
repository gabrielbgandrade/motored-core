/* global FormData, URL, localStorage, XMLHttpRequest */
(function () {
	'use strict';

	var dataEl = document.getElementById('motored-stories-data');
	if (!dataEl) {
		return;
	}

	var cfg;
	try {
		cfg = JSON.parse(dataEl.textContent || '{}');
	} catch (e) {
		return;
	}

	var rawStories = Array.isArray(cfg.stories) ? cfg.stories : [];
	var nowSec = Math.floor(Date.now() / 1000);
	var stories = rawStories.filter(function (s) {
		return !s.expires || Number(s.expires) > nowSec;
	});
	var SEEN_KEY = 'motored_stories_seen_v1';
	var FAB_KEY = 'motored_stories_fab_pos_v1';

	// Hide stories that expired while a full-page cache kept serving this HTML, and remap open indexes.
	var liveIndexById = {};
	stories.forEach(function (s, idx) {
		liveIndexById[String(s.id)] = idx;
	});
	document.querySelectorAll('[data-motored-story-id]').forEach(function (el) {
		var id = el.getAttribute('data-motored-story-id');
		if (Object.prototype.hasOwnProperty.call(liveIndexById, id)) {
			el.setAttribute('data-motored-story-open', String(liveIndexById[id]));
		} else {
			el.hidden = true;
		}
	});
	document.querySelectorAll('[data-motored-stories-fab]').forEach(function (fab) {
		if (!stories.length) {
			fab.hidden = true;
		} else {
			var badge = fab.querySelector('.motored-stories-fab__badge');
			if (badge) {
				badge.textContent = String(stories.length);
			}
		}
	});

	function formatRelativeTime(publishedSec) {
		var ts = Number(publishedSec) || 0;
		if (ts <= 0) {
			return '';
		}
		var diff = Math.max(0, Math.floor(Date.now() / 1000) - ts);
		var i18n = cfg.i18n || {};
		if (diff < 60) {
			return i18n.justNow || 'Recién';
		}
		if (diff < 3600) {
			var mins = Math.floor(diff / 60);
			return (i18n.minAgo || 'hace %d min').replace('%d', String(mins));
		}
		var hours = Math.floor(diff / 3600);
		return (i18n.hAgo || 'hace %d h').replace('%d', String(hours));
	}

	function readJson(key, fallback) {
		try {
			var raw = localStorage.getItem(key);
			return raw ? JSON.parse(raw) : fallback;
		} catch (e) {
			return fallback;
		}
	}

	function writeJson(key, val) {
		try {
			localStorage.setItem(key, JSON.stringify(val));
		} catch (e) {
			// Ignore storage quota or private-mode errors.
		}
	}

	// Track seen story IDs, pruned to currently active stories.
	var activeIds = {};
	stories.forEach(function (s) {
		activeIds[String(s.id)] = true;
	});

	var seenMap = readJson(SEEN_KEY, {});
	var seenDirty = false;
	Object.keys(seenMap).forEach(function (k) {
		if (!activeIds[k]) {
			delete seenMap[k];
			seenDirty = true;
		}
	});
	if (seenDirty) {
		writeJson(SEEN_KEY, seenMap);
	}

	function refreshRingStates() {
		var items = document.querySelectorAll('[data-motored-story-id]');
		var allSeen = stories.length > 0;
		items.forEach(function (el) {
			var id = el.getAttribute('data-motored-story-id');
			var seen = !!seenMap[id];
			el.classList.toggle('is-seen', seen);
			el.classList.toggle('is-unseen', !seen);
			if (!seen) {
				allSeen = false;
			}
		});
		var fabs = document.querySelectorAll('[data-motored-stories-fab]');
		fabs.forEach(function (fab) {
			fab.classList.toggle('is-seen', allSeen);
			fab.classList.toggle('is-unseen', !allSeen);
		});
	}

	// Stories seen for the first time in this browser, counted once each in one beacon when the viewer closes.
	var pendingViews = [];

	function markSeen(id) {
		var key = String(id);
		if (!seenMap[key] && pendingViews.indexOf(key) === -1) {
			pendingViews.push(key);
		}
		seenMap[key] = Date.now();
		writeJson(SEEN_KEY, seenMap);
		refreshRingStates();
	}

	function flushViews() {
		if (!pendingViews.length || !cfg.viewsUrl) {
			pendingViews = [];
			return;
		}
		var fd = new FormData();
		fd.append('ids', pendingViews.slice(0, 50).join(','));
		pendingViews = [];
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(cfg.viewsUrl, fd)) {
				return;
			}
		} catch (e) {
			// Fall through to fetch.
		}
		fetch(cfg.viewsUrl, { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }).catch(function () {});
	}

	window.addEventListener('pagehide', flushViews);

	// Umami via the Motored Analytics bridge (analytics.js). It validates every event against the
	// server allowlist and drops it when Analytics is off, so this is a no-op without the module.
	function track(name, data) {
		try {
			document.dispatchEvent(new CustomEvent('motored-analytics', { detail: { name: name, data: data } }));
		} catch (e) {
			// Never let analytics break the viewer.
		}
	}

	function openSource(trigger) {
		if (trigger.hasAttribute('data-motored-stories-fab')) {
			return 'fab';
		}
		var strip = trigger.closest('[data-motored-stories-strip]');
		if (strip && strip.classList.contains('motored-stories-strip--bar')) {
			return 'bar';
		}
		return strip ? 'shortcode' : 'other';
	}

	// Current viewer session (open -> close): stories shown and whether the last one finished.
	var session = null;

	refreshRingStates();
	initStripCarousel();

	function initStripCarousel() {
		var bound = typeof WeakSet !== 'undefined' ? new WeakSet() : null;
		var strips = [];

		function prefersReducedMotion() {
			return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
		}

		function updateStrip(entry) {
			var track = entry.track;
			var prevBtn = entry.prevBtn;
			var nextBtn = entry.nextBtn;
			var left = Math.max(0, track.scrollLeft);
			var right = Math.max(0, track.scrollWidth - track.clientWidth - left);
			var canPrev = left > 2;
			var canNext = right > 2;

			if (canPrev !== entry.canPrev) {
				entry.canPrev = canPrev;
				track.classList.toggle('is-overflow-left', canPrev);
				if (prevBtn) {
					prevBtn.hidden = !canPrev;
					prevBtn.disabled = !canPrev;
				}
			}
			if (canNext !== entry.canNext) {
				entry.canNext = canNext;
				track.classList.toggle('is-overflow-right', canNext);
				if (nextBtn) {
					nextBtn.hidden = !canNext;
					nextBtn.disabled = !canNext;
				}
			}
		}

		function stepTrack(entry, dir) {
			var track = entry.track;
			var items = track.querySelectorAll ? track.querySelectorAll('.motored-stories-strip__item') : [];
			var visible = [];
			for (var i = 0; i < items.length; i++) {
				if (!items[i].hidden && items[i].offsetWidth > 0) {
					visible.push(items[i]);
				}
			}

			var maxScroll = Math.max(0, track.scrollWidth - track.clientWidth);
			var cur = Math.max(0, track.scrollLeft);
			var target = null;

			if (visible.length > 0 && typeof visible[0].offsetLeft === 'number') {
				var base = visible[0].offsetLeft;
				var offsets = [];
				for (var j = 0; j < visible.length; j++) {
					offsets.push(Math.max(0, visible[j].offsetLeft - base));
				}
				if (dir > 0) {
					for (var k = 0; k < offsets.length; k++) {
						if (offsets[k] > cur + 4) {
							target = Math.min(maxScroll, offsets[k]);
							break;
						}
					}
					if (target === null || maxScroll - target <= 4) {
						target = maxScroll;
					}
				} else {
					for (var m = offsets.length - 1; m >= 0; m--) {
						if (offsets[m] < cur - 4) {
							target = offsets[m];
							break;
						}
					}
					if (target === null || target <= 4) {
						target = 0;
					}
				}
			} else {
				var itemWidth = visible.length > 0 ? visible[0].offsetWidth : 108;
				var gap = 10;
				if (window.getComputedStyle) {
					var cs = window.getComputedStyle(track);
					var parsedGap = parseFloat(cs.columnGap || cs.gap || '');
					if (isFinite(parsedGap) && parsedGap >= 0) {
						gap = parsedGap;
					}
				}
				var step = itemWidth + gap;
				if (dir < 0) {
					target = cur <= step * 1.15 ? 0 : Math.max(0, cur - step);
				} else {
					target = (maxScroll - cur) <= step * 1.15 ? maxScroll : Math.min(maxScroll, cur + step);
				}
			}

			if (typeof track.scrollTo === 'function') {
				track.scrollTo({
					left: target,
					behavior: prefersReducedMotion() ? 'auto' : 'smooth'
				});
			} else {
				track.scrollLeft = target;
				updateStrip(entry);
			}
		}

		function bindStrip(strip) {
			var track = strip.querySelector ? strip.querySelector('.motored-stories-strip__track') : null;
			if (!track) {
				return;
			}
			if (bound) {
				if (bound.has(strip)) {
					return;
				}
				bound.add(strip);
			} else if (strip.getAttribute('data-motored-carousel-bound')) {
				return;
			} else {
				strip.setAttribute('data-motored-carousel-bound', '1');
			}

			var prevBtn = strip.querySelector ? strip.querySelector('[data-motored-stories-strip-prev]') : null;
			var nextBtn = strip.querySelector ? strip.querySelector('[data-motored-stories-strip-next]') : null;
			var entry = { strip: strip, track: track, prevBtn: prevBtn, nextBtn: nextBtn, canPrev: null, canNext: null };
			var pending = false;

			function schedule() {
				if (pending) {
					return;
				}
				pending = true;
				requestAnimationFrame(function () {
					pending = false;
					updateStrip(entry);
				});
			}

			strips.push(entry);
			track.addEventListener('scroll', schedule, { passive: true });
			if (prevBtn) {
				prevBtn.addEventListener('click', function () {
					stepTrack(entry, -1);
				});
			}
			if (nextBtn) {
				nextBtn.addEventListener('click', function () {
					stepTrack(entry, 1);
				});
			}
			if (typeof ResizeObserver !== 'undefined') {
				var ro = new ResizeObserver(schedule);
				ro.observe(strip);
				ro.observe(track);
			}
			updateStrip(entry);
		}

		function scan() {
			var list = document.querySelectorAll('[data-motored-stories-strip]');
			for (var i = 0; i < list.length; i++) {
				bindStrip(list[i]);
			}
			for (var j = 0; j < strips.length; j++) {
				if (strips[j].strip.isConnected !== false) {
					updateStrip(strips[j]);
				}
			}
		}

		scan();
		if (typeof requestAnimationFrame === 'function') {
			requestAnimationFrame(scan);
		}
		window.addEventListener('load', scan, { once: true });

		var resizeRaf = 0;
		window.addEventListener('resize', function () {
			if (resizeRaf) {
				return;
			}
			resizeRaf = requestAnimationFrame(function () {
				resizeRaf = 0;
				scan();
			});
		}, { passive: true });

		// Re-bind when a visual builder (e.g. UX Builder) replaces shortcode HTML inside the preview.
		if (typeof MutationObserver !== 'undefined' && document.body) {
			new MutationObserver(function (mutations) {
				for (var i = 0; i < mutations.length; i++) {
					var added = mutations[i].addedNodes;
					for (var j = 0; j < added.length; j++) {
						var node = added[j];
						if (node && node.nodeType === 1 && ((node.matches && node.matches('[data-motored-stories-strip]')) || (node.querySelector && node.querySelector('[data-motored-stories-strip]')))) {
							scan();
							return;
						}
					}
				}
			}).observe(document.body, { childList: true, subtree: true });
		}
	}

	// Draggable floating button + smart visibility (hide FAB whenever any stories strip is visible in viewport).
	var fabMoved = false;
	var fabEl = document.querySelector('[data-motored-stories-fab]');
	if (fabEl) {
		initDraggableFab(fabEl);
		initSmartFabVisibility(fabEl);
		initScrollTuck(fabEl);
	}

	// Phones: the bubble steps aside while the shopper scrolls down (it covered card prices) and comes back on
	// scroll up or near the top. Never while it has focus or is being dragged.
	function initScrollTuck(el) {
		if (!window.matchMedia) {
			return;
		}
		var phone = window.matchMedia('(max-width: 549px)');
		var lastY = window.pageYOffset;
		var raf = 0;
		function update() {
			raf = 0;
			var y = window.pageYOffset;
			var delta = y - lastY;
			if (Math.abs(delta) < 8) {
				return;
			}
			lastY = y;
			var tuck = phone.matches && delta > 0 && y > 160 && document.activeElement !== el && !el.classList.contains('is-dragging');
			el.classList.toggle('is-tucked', tuck);
		}
		window.addEventListener('scroll', function () {
			if (!raf) {
				raf = requestAnimationFrame(update);
			}
		}, { passive: true });
		if (phone.addEventListener) {
			phone.addEventListener('change', function () {
				if (!phone.matches) {
					el.classList.remove('is-tucked');
				}
			});
		}
	}

	function initSmartFabVisibility(el) {
		var strips = Array.prototype.slice.call(document.querySelectorAll('[data-motored-stories-strip]'));
		if (!strips.length) {
			return;
		}
		var visibleSet = new Set();

		function syncFab() {
			var anyVisible = visibleSet.size > 0;
			el.classList.toggle('is-hidden-by-strip', anyVisible);
			el.setAttribute('aria-hidden', anyVisible ? 'true' : 'false');
			if (anyVisible) {
				el.setAttribute('tabindex', '-1');
			} else {
				el.removeAttribute('tabindex');
			}
		}

		function checkStripBox(strip) {
			var rect = strip.getBoundingClientRect();
			var shown = rect.width > 0 && rect.height > 0 && rect.bottom > 0 && rect.top < window.innerHeight;
			if (shown) {
				visibleSet.add(strip);
			} else {
				visibleSet.delete(strip);
			}
		}

		// Initial synchronous check before first paint, plus post-layout and load re-checks.
		function recheckAll() {
			strips.forEach(checkStripBox);
			syncFab();
		}
		recheckAll();
		if (typeof requestAnimationFrame === 'function') {
			requestAnimationFrame(recheckAll);
		}
		window.addEventListener('load', recheckAll, { once: true });

		if (typeof IntersectionObserver !== 'undefined') {
			var observer = new IntersectionObserver(function (entries) {
				entries.forEach(function (entry) {
					var rect = entry.boundingClientRect;
					if (entry.isIntersecting && rect.width > 0 && rect.height > 0) {
						visibleSet.add(entry.target);
					} else {
						visibleSet.delete(entry.target);
					}
				});
				syncFab();
			}, { threshold: 0.05 });

			strips.forEach(function (strip) {
				observer.observe(strip);
			});
		}

		// Re-check on resize (throttled via rAF so mobile address-bar scrolling never thrashes layout).
		var resizeRaf = 0;
		window.addEventListener('resize', function () {
			if (resizeRaf) {
				return;
			}
			resizeRaf = requestAnimationFrame(function () {
				resizeRaf = 0;
				strips.forEach(checkStripBox);
				syncFab();
			});
		}, { passive: true });
	}

	function initDraggableFab(el) {
		function clampPos(x, y) {
			var rect = el.getBoundingClientRect();
			var pad = 8;
			var maxX = Math.max(pad, window.innerWidth - rect.width - pad);
			var maxY = Math.max(pad, window.innerHeight - rect.height - pad);
			return {
				x: Math.min(Math.max(pad, x), maxX),
				y: Math.min(Math.max(pad, y), maxY)
			};
		}

		function applyPos(pos) {
			el.style.left = pos.x + 'px';
			el.style.top = pos.y + 'px';
			el.style.right = 'auto';
			el.style.bottom = 'auto';
		}

		var saved = readJson(FAB_KEY, null);
		if (saved && typeof saved.x === 'number' && typeof saved.y === 'number') {
			applyPos(clampPos(saved.x, saved.y));
		}

		var fabResizeRaf = 0;
		window.addEventListener('resize', function () {
			if (!el.style.left || fabResizeRaf) {
				return;
			}
			fabResizeRaf = requestAnimationFrame(function () {
				fabResizeRaf = 0;
				var cur = clampPos(parseFloat(el.style.left) || 16, parseFloat(el.style.top) || 16);
				applyPos(cur);
			});
		}, { passive: true });

		var pointerId = null;
		var startX = 0;
		var startY = 0;
		var origX = 0;
		var origY = 0;
		var dragged = false;

		el.addEventListener('pointerdown', function (e) {
			if (e.button !== 0 && e.pointerType === 'mouse') {
				return;
			}
			pointerId = e.pointerId;
			startX = e.clientX;
			startY = e.clientY;
			var rect = el.getBoundingClientRect();
			origX = rect.left;
			origY = rect.top;
			dragged = false;
			fabMoved = false;
			if (el.setPointerCapture) {
				el.setPointerCapture(pointerId);
			}
		});

		el.addEventListener('pointermove', function (e) {
			if (pointerId !== e.pointerId) {
				return;
			}
			var dx = e.clientX - startX;
			var dy = e.clientY - startY;
			if (!dragged && Math.hypot(dx, dy) > 6) {
				dragged = true;
				fabMoved = true;
				el.classList.add('is-dragging');
			}
			if (dragged) {
				applyPos(clampPos(origX + dx, origY + dy));
			}
		});

		function finishDrag(e) {
			if (pointerId !== e.pointerId) {
				return;
			}
			pointerId = null;
			el.classList.remove('is-dragging');
			if (dragged) {
				var rect = el.getBoundingClientRect();
				writeJson(FAB_KEY, { x: Math.round(rect.left), y: Math.round(rect.top) });
			}
		}

		el.addEventListener('pointerup', finishDrag);
		el.addEventListener('pointercancel', finishDrag);
	}

	// Fullscreen story viewer.
	var viewer = document.getElementById('motored-stories-viewer');
	var stage = viewer ? viewer.querySelector('[data-motored-stories-stage]') : null;
	var progressWrap = viewer ? viewer.querySelector('[data-motored-stories-progress]') : null;
	var avatarEl = viewer ? viewer.querySelector('[data-motored-stories-avatar]') : null;
	var nameEl = viewer ? viewer.querySelector('[data-motored-stories-name]') : null;
	var pinEl = viewer ? viewer.querySelector('[data-motored-stories-pin]') : null;
	var timeEl = viewer ? viewer.querySelector('[data-motored-stories-time]') : null;
	var mediaEl = viewer ? viewer.querySelector('[data-motored-stories-media]') : null;
	var overlayEl = viewer ? viewer.querySelector('[data-motored-stories-overlay]') : null;
	var footerEl = viewer ? viewer.querySelector('[data-motored-stories-footer]') : null;
	var captionEl = viewer ? viewer.querySelector('[data-motored-stories-caption]') : null;
	var ctaEl = viewer ? viewer.querySelector('[data-motored-stories-cta]') : null;
	var muteBtn = viewer ? viewer.querySelector('[data-motored-stories-mute]') : null;
	var pauseBtn = viewer ? viewer.querySelector('[data-motored-stories-pause]') : null;
	var closeBtn = viewer ? viewer.querySelector('[data-motored-stories-close]') : null;
	var prevBtn = viewer ? viewer.querySelector('[data-motored-stories-prev]') : null;
	var nextBtn = viewer ? viewer.querySelector('[data-motored-stories-next]') : null;
	var pauseZone = viewer ? viewer.querySelector('[data-motored-stories-pause-zone]') : null;
	var pausedPill = viewer ? viewer.querySelector('[data-motored-stories-paused-pill]') : null;

	var currentIndex = 0;
	var isPaused = false;
	var isMuted = false;
	var currentMuteVideo = false;
	var rafId = 0;
	var stallTimer = 0;
	var activeVideo = null;
	var activeAudio = null;
	var slideStart = 0;
	var slideElapsed = 0;
	var slideRunning = false; // The image timer started (its image loaded): pausing before that keeps no time.
	var slideDurationMs = 5000;
	var barFills = [];

	function buildBars() {
		if (!progressWrap) {
			return;
		}
		progressWrap.innerHTML = '';
		barFills = [];
		stories.forEach(function () {
			var bar = document.createElement('span');
			bar.className = 'motored-stories-viewer__bar';
			var fill = document.createElement('span');
			fill.className = 'motored-stories-viewer__bar-fill';
			bar.appendChild(fill);
			progressWrap.appendChild(bar);
			barFills.push(fill);
		});
	}

	function clearMedia() {
		slideRunning = false;
		if (rafId) {
			cancelAnimationFrame(rafId);
			rafId = 0;
		}
		if (stallTimer) {
			clearTimeout(stallTimer);
			stallTimer = 0;
		}
		if (activeVideo) {
			activeVideo.pause();
			activeVideo.removeAttribute('src');
			activeVideo.load();
			activeVideo = null;
		}
		if (activeAudio) {
			activeAudio.pause();
			activeAudio.removeAttribute('src');
			activeAudio.load();
			activeAudio = null;
		}
		if (mediaEl) {
			mediaEl.innerHTML = '';
		}
		if (overlayEl) {
			overlayEl.innerHTML = '';
			overlayEl.hidden = true;
		}
		if (viewer) {
			viewer.classList.remove('is-paused');
		}
		if (pausedPill) {
			pausedPill.hidden = true;
		}
	}

	function setBarWidths(index, pct) {
		var ratio = Math.min(1, Math.max(0, pct / 100));
		barFills.forEach(function (fill, i) {
			if (i < index) {
				fill.style.transform = 'scaleX(1)';
			} else if (i > index) {
				fill.style.transform = 'scaleX(0)';
			} else {
				fill.style.transform = 'scaleX(' + ratio.toFixed(4) + ')';
			}
		});
	}

	function syncPauseButton() {
		if (!pauseBtn) {
			return;
		}
		var pauseIcon = pauseBtn.querySelector('[data-motored-icon="pause"]');
		var playIcon = pauseBtn.querySelector('[data-motored-icon="play"]');
		if (pauseIcon) {
			pauseIcon.hidden = isPaused;
		}
		if (playIcon) {
			playIcon.hidden = !isPaused;
		}
		var i18n = cfg.i18n || {};
		pauseBtn.setAttribute('aria-label', isPaused ? (i18n.play || 'Play') : (i18n.pause || 'Pause'));
	}

	function syncMuteButton() {
		if (!muteBtn) {
			return;
		}
		var effectivelyMuted = activeAudio ? isMuted : (currentMuteVideo || isMuted);
		var onIcon = muteBtn.querySelector('[data-motored-icon="sound-on"]');
		var offIcon = muteBtn.querySelector('[data-motored-icon="sound-off"]');
		if (onIcon) {
			onIcon.hidden = effectivelyMuted;
		}
		if (offIcon) {
			offIcon.hidden = !effectivelyMuted;
		}
		var i18n = cfg.i18n || {};
		muteBtn.setAttribute('aria-label', effectivelyMuted ? (i18n.unmute || 'Unmute') : (i18n.mute || 'Mute'));
	}

	function showSlide(index) {
		if (!stories.length || !viewer) {
			return;
		}
		if (index < 0) {
			index = 0;
		}
		if (index >= stories.length) {
			if (session) {
				session.completed = true;
			}
			closeViewer();
			return;
		}

		clearMedia();
		currentIndex = index;
		isPaused = false;
		slideElapsed = 0;
		syncPauseButton();

		var item = stories[index];
		var firstView = !seenMap[String(item.id)];
		if (session && !session.viewed[item.id]) {
			session.viewed[item.id] = true;
			session.count += 1;
		}
		track('story_view', {
			story_id: Number(item.id),
			media_type: item.mediaType === 'video' ? 'video' : 'image',
			author_type: item.authorType === 'customer' ? 'customer' : 'store',
			position: index + 1,
			pinned: !!item.pinned,
			first_view: firstView
		});
		markSeen(item.id);
		setBarWidths(index, 0);

		if (avatarEl) {
			if (item.poster) {
				avatarEl.src = item.poster;
				avatarEl.hidden = false;
			} else {
				avatarEl.hidden = true;
			}
		}
		if (nameEl) {
			nameEl.textContent = item.author || '';
		}
		if (pinEl) {
			pinEl.hidden = !item.pinned;
		}
		if (timeEl) {
			if (item.permanent) {
				timeEl.textContent = '';
				timeEl.hidden = true;
			} else {
				timeEl.textContent = item.published ? formatRelativeTime(item.published) : (item.ago || '');
				timeEl.hidden = !timeEl.textContent;
			}
		}

		// Optional UX Builder / custom HTML overlay.
		var musicEl = null;
		if (overlayEl) {
			if (item.overlayHtml) {
				overlayEl.setAttribute('data-pos', item.overlayPos || 'bottom');
				overlayEl.innerHTML = item.overlayHtml;
				overlayEl.hidden = false;
				musicEl = overlayEl.querySelector('[data-motored-story-audio-src]');
			} else {
				overlayEl.innerHTML = '';
				overlayEl.hidden = true;
			}
		}

		// Sync prev/next edge buttons (hidden when only 1 story so center click always pauses).
		if (prevBtn) {
			prevBtn.hidden = stories.length <= 1;
		}
		if (nextBtn) {
			nextBtn.hidden = stories.length <= 1;
		}

		// Optional Story Music track (plays strictly for the story's duration).
		var audioSrc = musicEl ? (musicEl.getAttribute('data-motored-story-audio-src') || '') : '';
		var audioStart = musicEl ? Math.max(0, parseFloat(musicEl.getAttribute('data-motored-story-audio-start') || '0') || 0) : 0;
		if (audioSrc) {
			var audio = document.createElement('audio');
			audio.src = audioSrc;
			audio.preload = 'auto';
			audio.loop = true;
			audio.muted = isMuted;
			activeAudio = audio;
			if (audioStart > 0) {
				audio.addEventListener('loadedmetadata', function () {
					if (activeAudio === audio && audio.duration && audioStart < audio.duration) {
						try {
							audio.currentTime = audioStart;
						} catch (err) {}
					}
				}, { once: true });
			}
			var ap = audio.play();
			if (ap && typeof ap.catch === 'function') {
				ap.catch(function () {
					audio.muted = true;
					isMuted = true;
					syncMuteButton();
					audio.play().catch(function () {});
				});
			}
		}

		// Caption & CTA.
		var hasFooter = !!(item.caption || item.linkUrl);
		if (footerEl) {
			footerEl.hidden = !hasFooter;
		}
		if (captionEl) {
			captionEl.textContent = item.caption || '';
			captionEl.hidden = !item.caption;
		}
		if (ctaEl) {
			if (item.linkUrl) {
				ctaEl.href = item.linkUrl;
				ctaEl.textContent = item.linkLabel || (cfg.i18n && cfg.i18n.defaultCta) || 'Ver más';
				ctaEl.hidden = false;
			} else {
				ctaEl.hidden = true;
			}
		}

		if (item.mediaType === 'video') {
			currentMuteVideo = !!item.muteVideo;
			if (muteBtn) {
				muteBtn.hidden = currentMuteVideo && !activeAudio;
			}
			syncMuteButton();
			var video = document.createElement('video');
			video.src = item.src;
			if (item.poster) {
				video.poster = item.poster;
			}
			video.playsInline = true;
			video.preload = 'auto';
			video.muted = currentMuteVideo || isMuted;
			video.controls = false;
			activeVideo = video;
			mediaEl.appendChild(video);

			var maxDur = Math.max(5, Number(cfg.maxVideoDuration) || 30);
			function tickVideoProgress() {
				if (activeVideo !== video || isPaused || !viewer || !viewer.open) {
					return;
				}
				var dur = video.duration && isFinite(video.duration) ? Math.min(video.duration, maxDur) : maxDur;
				var pct = dur > 0 ? (video.currentTime / dur) * 100 : 0;
				setBarWidths(currentIndex, pct);
				if (video.currentTime >= maxDur) {
					showSlide(currentIndex + 1);
					return;
				}
				rafId = requestAnimationFrame(tickVideoProgress);
			}
			// A video that never starts (slow network, unsupported codec) must not freeze the viewer.
			stallTimer = setTimeout(function () {
				stallTimer = 0;
				if (activeVideo === video && !isPaused && video.currentTime === 0 && viewer && viewer.open) {
					showSlide(currentIndex + 1);
				}
			}, 12000);
			video.addEventListener('playing', function () {
				if (stallTimer) {
					clearTimeout(stallTimer);
					stallTimer = 0;
				}
				if (activeVideo === video && !isPaused) {
					if (rafId) {
						cancelAnimationFrame(rafId);
					}
					rafId = requestAnimationFrame(tickVideoProgress);
				}
			});
			video.addEventListener('ended', function () {
				if (activeVideo === video) {
					showSlide(currentIndex + 1);
				}
			});
			video.addEventListener('error', function () {
				if (activeVideo === video) {
					showSlide(currentIndex + 1);
				}
			});
			var playPromise = video.play();
			if (playPromise && typeof playPromise.catch === 'function') {
				playPromise.catch(function () {
					// Browser blocked unmuted autoplay; retry muted automatically.
					video.muted = true;
					isMuted = true;
					syncMuteButton();
					video.play().catch(function () {});
				});
			}
		} else {
			currentMuteVideo = false;
			if (muteBtn) {
				muteBtn.hidden = !activeAudio;
			}
			syncMuteButton();
			var img = document.createElement('img');
			var slideToken = index;
			img.alt = item.caption || item.author || '';
			slideDurationMs = Math.max(2000, (Number(item.duration) || 5) * 1000);
			function startImageTimer() {
				// A cached image is "complete" right away AND fires load: start one timer only.
				if (slideRunning || currentIndex !== slideToken || activeVideo || !viewer || !viewer.open) {
					return;
				}
				slideRunning = true;
				slideStart = performance.now();
				if (rafId) {
					cancelAnimationFrame(rafId);
					rafId = 0;
				}
				tickImageProgress();
			}
			img.addEventListener('load', startImageTimer, { once: true });
			img.addEventListener('error', function () {
				if (currentIndex === slideToken && viewer && viewer.open) {
					showSlide(currentIndex + 1);
				}
			}, { once: true });
			img.src = item.src;
			mediaEl.appendChild(img);
			if (img.complete && img.naturalWidth > 0) {
				startImageTimer();
			}
		}

		// Preload the next image slide so transitions feel instant.
		var nextItem = stories[index + 1];
		if (nextItem && nextItem.mediaType === 'image' && nextItem.src) {
			var pre = new Image();
			pre.src = nextItem.src;
		}
	}

	function tickImageProgress() {
		if (isPaused || activeVideo || !viewer || !viewer.open) {
			return;
		}
		var elapsed = slideElapsed + (performance.now() - slideStart);
		var pct = (elapsed / slideDurationMs) * 100;
		setBarWidths(currentIndex, pct);
		if (elapsed >= slideDurationMs) {
			showSlide(currentIndex + 1);
			return;
		}
		rafId = requestAnimationFrame(tickImageProgress);
	}

	function togglePause(forceState) {
		var next = typeof forceState === 'boolean' ? forceState : !isPaused;
		if (next === isPaused) {
			return;
		}
		isPaused = next;
		syncPauseButton();
		if (viewer) {
			viewer.classList.toggle('is-paused', isPaused);
		}
		if (pausedPill) {
			pausedPill.hidden = !isPaused;
		}
		if (activeAudio) {
			if (isPaused) {
				activeAudio.pause();
			} else {
				activeAudio.play().catch(function () {});
			}
		}
		if (activeVideo) {
			if (isPaused) {
				activeVideo.pause();
				if (rafId) {
					cancelAnimationFrame(rafId);
					rafId = 0;
				}
			} else {
				activeVideo.play().catch(function () {});
			}
		} else if (isPaused) {
			if (slideRunning) {
				slideElapsed += performance.now() - slideStart;
			}
			if (rafId) {
				cancelAnimationFrame(rafId);
				rafId = 0;
			}
		} else if (slideRunning) {
			slideStart = performance.now();
			tickImageProgress();
		}
	}

	function openViewer(index, source) {
		if (!viewer || !stories.length) {
			return;
		}
		session = { viewed: {}, count: 0, completed: false };
		var first = stories[index] || stories[0];
		track('story_open', {
			source: source || 'strip',
			stories_count: stories.length,
			story_id: Number(first.id)
		});
		buildBars();
		if (!viewer.open) {
			viewer.showModal();
		}
		document.dispatchEvent(new CustomEvent('motored:stories-open', { detail: { index: index } }));
		showSlide(index);
	}

	function closeViewer() {
		clearMedia();
		flushViews();
		if (session) {
			track('story_close', { viewed_count: session.count, completed: session.completed });
			session = null;
		}
		if (viewer && viewer.open) {
			viewer.close();
		}
		document.dispatchEvent(new CustomEvent('motored:stories-close'));
	}

	// Open triggers (strip items and floating button).
	document.addEventListener('click', function (e) {
		var trigger = e.target.closest('[data-motored-story-open]');
		if (!trigger) {
			return;
		}
		if (trigger.hasAttribute('data-motored-stories-fab') && fabMoved) {
			fabMoved = false;
			return;
		}
		e.preventDefault();
		var idx = parseInt(trigger.getAttribute('data-motored-story-open') || '0', 10);
		openViewer(isNaN(idx) ? 0 : idx, openSource(trigger));
	});

	if (viewer) {
		if (closeBtn) {
			closeBtn.addEventListener('click', closeViewer);
		}
		if (ctaEl) {
			ctaEl.addEventListener('click', function () {
				var item = stories[currentIndex];
				if (!item) {
					return;
				}
				var data = { story_id: Number(item.id), link_type: item.productId && !item.linkCustom ? 'product' : 'custom' };
				if (item.productId) {
					data.product_id = Number(item.productId);
				}
				track('story_cta_click', data);
				flushViews();
			});
		}
		if (prevBtn) {
			prevBtn.addEventListener('click', function () {
				showSlide(currentIndex - 1);
			});
		}
		if (nextBtn) {
			nextBtn.addEventListener('click', function () {
				showSlide(currentIndex + 1);
			});
		}
		if (pauseBtn) {
			pauseBtn.addEventListener('click', function () {
				togglePause();
			});
		}
		if (pauseZone) {
			pauseZone.addEventListener('click', function () {
				togglePause();
			});
		}
		if (muteBtn) {
			muteBtn.addEventListener('click', function () {
				isMuted = !isMuted;
				if (activeVideo) {
					activeVideo.muted = currentMuteVideo || isMuted;
				}
				if (activeAudio) {
					activeAudio.muted = isMuted;
				}
				syncMuteButton();
			});
		}
		viewer.addEventListener('close', function () {
			clearMedia();
		});
		viewer.addEventListener('cancel', function (e) {
			e.preventDefault();
			closeViewer();
		});
		viewer.addEventListener('click', function (e) {
			if (e.target === viewer) {
				closeViewer();
			}
		});
		viewer.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				e.preventDefault();
				closeViewer();
			} else if (e.key === 'ArrowRight') {
				e.preventDefault();
				showSlide(currentIndex + 1);
			} else if (e.key === 'ArrowLeft') {
				e.preventDefault();
				showSlide(currentIndex - 1);
			} else if (e.key === ' ') {
				e.preventDefault();
				togglePause();
			}
		});
		document.addEventListener('visibilitychange', function () {
			if (document.hidden && viewer.open && !isPaused) {
				togglePause(true);
			}
		});

		// Hold to pause (like Instagram): pressing a tap zone for a moment pauses, releasing resumes, and the
		// click that follows the release must not also skip to the next / previous story.
		if (stage) {
			var holdTimer = 0;
			var holding = false;
			var suppressClick = false;

			var endHold = function () {
				if (holdTimer) {
					clearTimeout(holdTimer);
					holdTimer = 0;
				}
				if (holding) {
					holding = false;
					suppressClick = true;
					togglePause(false);
				}
			};

			stage.addEventListener('pointerdown', function (e) {
				if (e.pointerType === 'mouse' && e.button !== 0) {
					return;
				}
				if (!e.target.closest('[data-motored-stories-prev],[data-motored-stories-next],[data-motored-stories-pause-zone]')) {
					return;
				}
				suppressClick = false;
				if (isPaused) {
					return;
				}
				holdTimer = setTimeout(function () {
					holdTimer = 0;
					holding = true;
					togglePause(true);
				}, 250);
			});
			stage.addEventListener('pointerup', endHold);
			stage.addEventListener('pointercancel', endHold);
			stage.addEventListener('pointerleave', endHold);
			stage.addEventListener('contextmenu', function (e) {
				// Long-press on mobile opens the context menu over the media; holding is a pause gesture here.
				if (e.target.closest('[data-motored-stories-prev],[data-motored-stories-next],[data-motored-stories-pause-zone]')) {
					e.preventDefault();
				}
			});
			stage.addEventListener('click', function (e) {
				if (suppressClick) {
					suppressClick = false;
					e.stopPropagation();
					e.preventDefault();
				}
			}, true);
		}

		// Swipe down to close.
		if (stage) {
			var touchStartY = 0;
			stage.addEventListener('touchstart', function (e) {
				if (e.touches && e.touches[0]) {
					touchStartY = e.touches[0].clientY;
				}
			}, { passive: true });
			stage.addEventListener('touchend', function (e) {
				if (e.changedTouches && e.changedTouches[0] && e.changedTouches[0].clientY - touchStartY > 90) {
					closeViewer();
				}
			}, { passive: true });
		}
	}

	// Customer story upload dialog.
	var uploadDialog = document.getElementById('motored-stories-upload');
	var uploadForm = uploadDialog ? uploadDialog.querySelector('[data-motored-stories-upload-form]') : null;
	var uploadInput = uploadDialog ? uploadDialog.querySelector('[data-motored-stories-upload-input]') : null;
	var uploadPreview = uploadDialog ? uploadDialog.querySelector('[data-motored-stories-upload-preview]') : null;
	var uploadStatus = uploadDialog ? uploadDialog.querySelector('[data-motored-stories-upload-status]') : null;
	var uploadSubmit = uploadDialog ? uploadDialog.querySelector('[data-motored-stories-upload-submit]') : null;
	var capturedPosterBlob = null;
	var previewObjUrl = '';

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-motored-stories-upload-open]');
		if (!btn || !uploadDialog) {
			return;
		}
		e.preventDefault();
		if (viewer && viewer.open) {
			closeViewer();
		}
		if (uploadStatus) {
			uploadStatus.hidden = true;
			uploadStatus.textContent = '';
			uploadStatus.className = 'motored-stories-upload__status';
		}
		uploadDialog.showModal();
	});

	if (uploadDialog) {
		uploadDialog.addEventListener('click', function (e) {
			if (e.target === uploadDialog) {
				uploadDialog.close();
			}
		});
	}

	function setUploadStatus(msg, type) {
		if (!uploadStatus) {
			return;
		}
		uploadStatus.textContent = msg;
		uploadStatus.className = 'motored-stories-upload__status' + (type ? ' is-' + type : '');
		uploadStatus.hidden = !msg;
	}

	if (uploadInput && uploadPreview) {
		uploadInput.addEventListener('change', function () {
			if (previewObjUrl) {
				URL.revokeObjectURL(previewObjUrl);
				previewObjUrl = '';
			}
			capturedPosterBlob = null;
			uploadPreview.innerHTML = '';
			uploadPreview.hidden = true;
			setUploadStatus('', '');

			var file = uploadInput.files && uploadInput.files[0];
			if (!file) {
				return;
			}
			var isVideo = file.type && file.type.indexOf('video/') === 0;
			var maxBytes = isVideo ? Number(cfg.maxVideoBytes || 15728640) : Number(cfg.maxImageBytes || 5242880);
			if (file.size > maxBytes) {
				setUploadStatus((cfg.i18n && cfg.i18n.tooLarge) || 'File is too large.', 'error');
				uploadInput.value = '';
				return;
			}

			previewObjUrl = URL.createObjectURL(file);
			if (isVideo) {
				var vid = document.createElement('video');
				vid.src = previewObjUrl;
				vid.muted = true;
				vid.playsInline = true;
				vid.controls = true;
				uploadPreview.appendChild(vid);
				uploadPreview.hidden = false;

				vid.addEventListener('loadeddata', function () {
					try {
						var vw = vid.videoWidth || 450;
						var vh = vid.videoHeight || 800;
						var targetW = 450;
						var targetH = 800;
						var scale = Math.max(targetW / vw, targetH / vh);
						var sw = targetW / scale;
						var sh = targetH / scale;
						var canvas = document.createElement('canvas');
						canvas.width = targetW;
						canvas.height = targetH;
						var ctx = canvas.getContext('2d');
						if (ctx) {
							ctx.imageSmoothingEnabled = true;
							ctx.imageSmoothingQuality = 'high';
							ctx.drawImage(vid, (vw - sw) / 2, (vh - sh) / 2, sw, sh, 0, 0, targetW, targetH);
							canvas.toBlob(function (blob) {
								capturedPosterBlob = blob;
							}, 'image/jpeg', 0.92);
						}
					} catch (err) {
						capturedPosterBlob = null;
					}
				}, { once: true });
			} else {
				var img = document.createElement('img');
				img.src = previewObjUrl;
				img.alt = '';
				uploadPreview.appendChild(img);
				uploadPreview.hidden = false;
			}
		});
	}

	if (uploadForm && cfg.uploadUrl) {
		uploadForm.addEventListener('submit', function (e) {
			e.preventDefault();
			if (!uploadInput || !uploadInput.files || !uploadInput.files[0]) {
				return;
			}
			var picked = uploadInput.files[0];
			var uploadType = picked.type && picked.type.indexOf('video/') === 0 ? 'video' : 'image';
			var fd = new FormData(uploadForm);
			fd.append('nonce', cfg.uploadNonce || '');
			if (capturedPosterBlob) {
				fd.append('story_poster', capturedPosterBlob, 'poster.jpg');
			}

			if (uploadSubmit) {
				uploadSubmit.disabled = true;
			}
			setUploadStatus((cfg.i18n && cfg.i18n.uploading) || 'Uploading...', '');

			// XHR instead of fetch: a 15 MB video on mobile data takes a while, so show real progress.
			var i18n = cfg.i18n || {};
			var xhr = new XMLHttpRequest();
			xhr.open('POST', cfg.uploadUrl, true);
			xhr.withCredentials = true;
			xhr.responseType = 'json';
			if (xhr.upload) {
				xhr.upload.addEventListener('progress', function (ev) {
					if (ev.lengthComputable && ev.total > 0 && i18n.uploadPct) {
						var pct = Math.min(99, Math.round((ev.loaded / ev.total) * 100));
						setUploadStatus(i18n.uploadPct.replace('%d', String(pct)).replace('%%', '%'), '');
					}
				});
			}
			xhr.addEventListener('load', function () {
				var data = xhr.response;
				if (typeof data === 'string') {
					try {
						data = JSON.parse(data);
					} catch (err) {
						data = null;
					}
				}
				var ok = xhr.status >= 200 && xhr.status < 300 && !!(data && data.success);
				track('story_upload', { media_type: uploadType, success: ok });
				if (ok) {
					setUploadStatus((data.data && data.data.message) || 'OK', 'ok');
					resetUploadForm();
					setTimeout(function () {
						if (uploadDialog && uploadDialog.open) {
							uploadDialog.close();
						}
					}, 3500);
				} else {
					setUploadStatus((data && data.data && data.data.message) || i18n.error || 'Error', 'error');
				}
			});
			xhr.addEventListener('error', function () {
				track('story_upload', { media_type: uploadType, success: false });
				setUploadStatus(i18n.error || 'Error', 'error');
			});
			xhr.addEventListener('loadend', function () {
				if (uploadSubmit) {
					uploadSubmit.disabled = false;
				}
			});
			xhr.send(fd);
		});
	}

	function resetUploadForm() {
		if (uploadForm) {
			uploadForm.reset();
		}
		if (previewObjUrl) {
			URL.revokeObjectURL(previewObjUrl);
			previewObjUrl = '';
		}
		if (uploadPreview) {
			uploadPreview.innerHTML = '';
			uploadPreview.hidden = true;
		}
		capturedPosterBlob = null;
	}

	if (uploadDialog) {
		// Closing the dialog drops the picked file's preview so its object URL and decoded video are released.
		uploadDialog.addEventListener('close', function () {
			var busy = uploadSubmit && uploadSubmit.disabled;
			if (!busy) {
				resetUploadForm();
			}
		});
	}
})();
