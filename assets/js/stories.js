/* global FormData, URL, localStorage */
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
	Object.keys(seenMap).forEach(function (k) {
		if (!activeIds[k]) {
			delete seenMap[k];
		}
	});
	writeJson(SEEN_KEY, seenMap);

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

	function markSeen(id) {
		seenMap[String(id)] = Date.now();
		writeJson(SEEN_KEY, seenMap);
		refreshRingStates();
	}

	refreshRingStates();

	// Draggable floating button + smart visibility (hide FAB whenever any stories strip is visible in viewport).
	var fabMoved = false;
	var fabEl = document.querySelector('[data-motored-stories-fab]');
	if (fabEl) {
		initDraggableFab(fabEl);
		initSmartFabVisibility(fabEl);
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

		// Initial synchronous check before first paint.
		strips.forEach(checkStripBox);
		syncFab();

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

		// Re-check on resize (e.g. crossing mobile/desktop breakpoint where a strip toggles display:none).
		window.addEventListener('resize', function () {
			strips.forEach(checkStripBox);
			syncFab();
		});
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

		window.addEventListener('resize', function () {
			if (el.style.left) {
				var cur = clampPos(parseFloat(el.style.left) || 16, parseFloat(el.style.top) || 16);
				applyPos(cur);
			}
		});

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
	var rafId = 0;
	var activeVideo = null;
	var activeAudio = null;
	var slideStart = 0;
	var slideElapsed = 0;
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
		if (rafId) {
			cancelAnimationFrame(rafId);
			rafId = 0;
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
		barFills.forEach(function (fill, i) {
			if (i < index) {
				fill.style.width = '100%';
			} else if (i > index) {
				fill.style.width = '0%';
			} else {
				fill.style.width = Math.min(100, Math.max(0, pct)) + '%';
			}
		});
	}

	function showSlide(index) {
		if (!stories.length || !viewer) {
			return;
		}
		if (index < 0) {
			index = 0;
		}
		if (index >= stories.length) {
			closeViewer();
			return;
		}

		clearMedia();
		currentIndex = index;
		isPaused = false;
		slideElapsed = 0;

		var item = stories[index];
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
		if (timeEl) {
			timeEl.textContent = item.published ? formatRelativeTime(item.published) : (item.ago || '');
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
			if (muteBtn) {
				muteBtn.hidden = false;
			}
			var video = document.createElement('video');
			video.src = item.src;
			if (item.poster) {
				video.poster = item.poster;
			}
			video.playsInline = true;
			video.preload = 'metadata';
			video.muted = isMuted;
			video.controls = false;
			activeVideo = video;
			mediaEl.appendChild(video);

			var maxDur = Math.max(5, Number(cfg.maxVideoDuration) || 30);
			video.addEventListener('timeupdate', function () {
				if (activeVideo !== video) {
					return;
				}
				var dur = video.duration && isFinite(video.duration) ? Math.min(video.duration, maxDur) : maxDur;
				var pct = dur > 0 ? (video.currentTime / dur) * 100 : 0;
				setBarWidths(currentIndex, pct);
				if (video.currentTime >= maxDur) {
					showSlide(currentIndex + 1);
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
					video.play().catch(function () {});
				});
			}
		} else {
			if (muteBtn) {
				muteBtn.hidden = !activeAudio;
			}
			var img = document.createElement('img');
			var slideToken = index;
			img.alt = item.caption || item.author || '';
			slideDurationMs = Math.max(2000, (Number(item.duration) || 5) * 1000);
			function startImageTimer() {
				if (currentIndex !== slideToken || activeVideo || !viewer || !viewer.open) {
					return;
				}
				slideStart = performance.now();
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
			} else {
				activeVideo.play().catch(function () {});
			}
		} else if (isPaused) {
			slideElapsed += performance.now() - slideStart;
			if (rafId) {
				cancelAnimationFrame(rafId);
				rafId = 0;
			}
		} else {
			slideStart = performance.now();
			tickImageProgress();
		}
	}

	function openViewer(index) {
		if (!viewer || !stories.length) {
			return;
		}
		buildBars();
		if (!viewer.open) {
			viewer.showModal();
		}
		document.dispatchEvent(new CustomEvent('motored:stories-open', { detail: { index: index } }));
		showSlide(index);
	}

	function closeViewer() {
		clearMedia();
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
		openViewer(isNaN(idx) ? 0 : idx);
	});

	if (viewer) {
		if (closeBtn) {
			closeBtn.addEventListener('click', closeViewer);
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
					activeVideo.muted = isMuted;
				}
				if (activeAudio) {
					activeAudio.muted = isMuted;
				}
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

		// Swipe down to close & hold to pause.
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
						var vw = vid.videoWidth || 240;
						var vh = vid.videoHeight || 240;
						var side = Math.min(vw, vh);
						var canvas = document.createElement('canvas');
						canvas.width = 240;
						canvas.height = 240;
						var ctx = canvas.getContext('2d');
						if (ctx) {
							ctx.drawImage(vid, (vw - side) / 2, (vh - side) / 2, side, side, 0, 0, 240, 240);
							canvas.toBlob(function (blob) {
								capturedPosterBlob = blob;
							}, 'image/jpeg', 0.8);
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
			var fd = new FormData(uploadForm);
			fd.append('nonce', cfg.uploadNonce || '');
			if (capturedPosterBlob) {
				fd.append('story_poster', capturedPosterBlob, 'poster.jpg');
			}

			if (uploadSubmit) {
				uploadSubmit.disabled = true;
			}
			setUploadStatus((cfg.i18n && cfg.i18n.uploading) || 'Uploading...', '');

			fetch(cfg.uploadUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: fd
			})
				.then(function (res) {
					return res.json();
				})
				.then(function (data) {
					if (data && data.success) {
						setUploadStatus((data.data && data.data.message) || 'OK', 'ok');
						uploadForm.reset();
						if (uploadPreview) {
							uploadPreview.innerHTML = '';
							uploadPreview.hidden = true;
						}
						capturedPosterBlob = null;
					} else {
						setUploadStatus((data && data.data && data.data.message) || (cfg.i18n && cfg.i18n.error) || 'Error', 'error');
					}
				})
				.catch(function () {
					setUploadStatus((cfg.i18n && cfg.i18n.error) || 'Error', 'error');
				})
				.finally(function () {
					if (uploadSubmit) {
						uploadSubmit.disabled = false;
					}
				});
		});
	}
})();
