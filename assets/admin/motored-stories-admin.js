/* global DataTransfer, File, URL */
(function () {
	'use strict';

	var form = document.querySelector('[data-motored-story-admin-form]');
	var fileInput = form ? form.querySelector('[data-motored-story-file]') : null;
	var posterInput = null;

	function ensurePosterInput() {
		if (!posterInput && form) {
			posterInput = document.createElement('input');
			posterInput.type = 'file';
			posterInput.name = 'story_poster';
			posterInput.hidden = true;
			form.appendChild(posterInput);
		}
		return posterInput;
	}

	if (fileInput) {
		fileInput.addEventListener('change', function () {
			var file = fileInput.files && fileInput.files[0];
			if (!file || !file.type || file.type.indexOf('video/') !== 0) {
				if (posterInput) {
					posterInput.value = '';
				}
				return;
			}
			capturePoster(file);
		});
	}

	// Visual audio start-second trimmer in the Audio Library tab.
	function fmtSec(sec) {
		var s = Math.max(0, Math.floor(sec || 0));
		var m = Math.floor(s / 60);
		var r = s % 60;
		return (m < 10 ? '0' : '') + m + ':' + (r < 10 ? '0' : '') + r;
	}

	document.querySelectorAll('[data-motored-audio-trimmer]').forEach(function (box) {
		var audio = box.querySelector('[data-motored-trim-audio]');
		var range = box.querySelector('[data-motored-trim-range]');
		var readout = box.querySelector('[data-motored-trim-readout]');
		var testBtn = box.querySelector('[data-motored-trim-test]');
		if (!audio || !range || !readout) {
			return;
		}
		var stopTimer = 0;

		function syncReadout() {
			var max = parseInt(range.max || '180', 10);
			var cur = parseInt(range.value || '0', 10);
			readout.textContent = fmtSec(cur) + (isFinite(audio.duration) && audio.duration > 0 ? ' / ' + fmtSec(audio.duration) : ' / ' + fmtSec(max));
		}

		audio.addEventListener('loadedmetadata', function () {
			if (isFinite(audio.duration) && audio.duration > 1) {
				range.max = String(Math.max(1, Math.floor(audio.duration) - 1));
				if (parseInt(range.value || '0', 10) > parseInt(range.max, 10)) {
					range.value = '0';
				}
			}
			syncReadout();
		});

		range.addEventListener('input', function () {
			var sec = parseInt(range.value || '0', 10);
			syncReadout();
			try {
				audio.currentTime = sec;
			} catch (e) {}
		});

		audio.addEventListener('pause', function () {
			if (!stopTimer && isFinite(audio.currentTime)) {
				range.value = String(Math.floor(audio.currentTime));
				syncReadout();
			}
		});

		if (testBtn) {
			testBtn.addEventListener('click', function () {
				if (stopTimer) {
					clearTimeout(stopTimer);
					stopTimer = 0;
				}
				var sec = parseInt(range.value || '0', 10);
				try {
					audio.currentTime = sec;
				} catch (e) {}
				audio.play().catch(function () {});
				stopTimer = setTimeout(function () {
					stopTimer = 0;
					audio.pause();
				}, 5000);
			});
		}

		syncReadout();
	});

	function capturePoster(file) {
		var video = document.createElement('video');
		var objUrl = URL.createObjectURL(file);
		video.muted = true;
		video.playsInline = true;
		video.preload = 'metadata';
		video.src = objUrl;

		function cleanup() {
			URL.revokeObjectURL(objUrl);
		}

		video.addEventListener('loadeddata', function () {
			try {
				video.currentTime = Math.min(0.4, (video.duration || 1) / 4);
			} catch (e) {
				drawFrame();
			}
		}, { once: true });

		video.addEventListener('seeked', drawFrame, { once: true });
		video.addEventListener('error', cleanup, { once: true });

		function drawFrame() {
			try {
				var vw = video.videoWidth || 240;
				var vh = video.videoHeight || 240;
				var size = 240;
				var canvas = document.createElement('canvas');
				canvas.width = size;
				canvas.height = size;
				var ctx = canvas.getContext('2d');
				if (!ctx) {
					cleanup();
					return;
				}
				var side = Math.min(vw, vh);
				var sx = (vw - side) / 2;
				var sy = (vh - side) / 2;
				ctx.drawImage(video, sx, sy, side, side, 0, 0, size, size);
				canvas.toBlob(function (blob) {
					cleanup();
					if (!blob || typeof DataTransfer === 'undefined') {
						return;
					}
					var dt = new DataTransfer();
					dt.items.add(new File([blob], 'poster.jpg', { type: 'image/jpeg' }));
					ensurePosterInput().files = dt.files;
				}, 'image/jpeg', 0.8);
			} catch (e) {
				cleanup();
			}
		}
	}
})();
