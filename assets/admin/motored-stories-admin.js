/* global DataTransfer, File, URL, wp */
(function () {
	'use strict';

	var form = document.querySelector('[data-motored-story-admin-form]');
	var fileInput = form ? form.querySelector('[data-motored-story-file]') : null;
	var attachmentInput = form ? form.querySelector('[data-motored-story-attachment-id]') : null;
	var pickBtn = form ? form.querySelector('[data-motored-story-media-pick]') : null;
	var clearBtn = form ? form.querySelector('[data-motored-story-media-clear]') : null;
	var mediaName = form ? form.querySelector('[data-motored-story-media-name]') : null;
	var posterInput = null;
	var mediaFrame = null;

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

	function clearLibrarySelection() {
		if (attachmentInput) {
			attachmentInput.value = '0';
		}
		if (mediaName) {
			mediaName.textContent = '';
		}
		if (clearBtn) {
			clearBtn.hidden = true;
		}
	}

	if (pickBtn && typeof wp !== 'undefined' && wp.media) {
		pickBtn.addEventListener('click', function () {
			if (!mediaFrame) {
				mediaFrame = wp.media({
					library: { type: ['image', 'video'] },
					multiple: false
				});
				mediaFrame.on('select', function () {
					var sel = mediaFrame.state().get('selection').first();
					if (!sel) {
						return;
					}
					var data = sel.toJSON();
					if (attachmentInput) {
						attachmentInput.value = String(data.id || 0);
					}
					if (fileInput) {
						fileInput.value = '';
					}
					if (posterInput) {
						posterInput.value = '';
					}
					if (mediaName) {
						mediaName.textContent = (data.title || data.filename || '#' + data.id) + ' (' + (data.mime || '') + ')';
					}
					if (clearBtn) {
						clearBtn.hidden = false;
					}
				});
			}
			mediaFrame.open();
		});
	}

	if (clearBtn) {
		clearBtn.addEventListener('click', clearLibrarySelection);
	}

	if (fileInput) {
		fileInput.addEventListener('change', function () {
			clearLibrarySelection();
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

	// Confirmation before destructive row actions (permanent delete of the story and its files).
	document.addEventListener('submit', function (e) {
		var target = e.target;
		if (!target || !target.getAttribute) {
			return;
		}
		var question = target.getAttribute('data-motored-confirm');
		if (question && !window.confirm(question)) {
			e.preventDefault();
		}
	}, true);

	// Drag-and-drop and Up/Down story reordering in the admin list table.
	var sortableBody = document.querySelector('[data-motored-story-sortable]');
	var reorderStatus = document.querySelector('[data-motored-reorder-status]');
	if (sortableBody) {
		var draggingRow = null;

		function persistOrder() {
			var rows = sortableBody.querySelectorAll('[data-motored-story-row]');
			var ids = [];
			rows.forEach(function (tr) {
				var id = tr.getAttribute('data-motored-story-row');
				if (id) {
					ids.push(id);
				}
			});
			if (!ids.length) {
				return;
			}
			var url = sortableBody.getAttribute('data-reorder-url') || '';
			var action = sortableBody.getAttribute('data-reorder-action') || '';
			var nonce = sortableBody.getAttribute('data-reorder-nonce') || '';
			if (!url || !action || !nonce) {
				return;
			}
			if (reorderStatus) {
				reorderStatus.textContent = sortableBody.getAttribute('data-msg-saving') || 'Saving...';
			}
			var fd = new FormData();
			fd.append('action', action);
			fd.append('_wpnonce', nonce);
			fd.append('order', ids.join(','));
			fetch(url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' },
				body: fd
			})
				.then(function (res) {
					return res.json();
				})
				.then(function (data) {
					if (reorderStatus) {
						reorderStatus.textContent = (data && data.success)
							? (sortableBody.getAttribute('data-msg-saved') || 'Order saved.')
							: (sortableBody.getAttribute('data-msg-error') || 'Error');
					}
				})
				.catch(function () {
					if (reorderStatus) {
						reorderStatus.textContent = sortableBody.getAttribute('data-msg-error') || 'Error';
					}
				});
		}

		sortableBody.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-motored-move]');
			if (!btn) {
				return;
			}
			var row = btn.closest('[data-motored-story-row]');
			if (!row) {
				return;
			}
			var dir = btn.getAttribute('data-motored-move');
			if (dir === 'up' && row.previousElementSibling) {
				sortableBody.insertBefore(row, row.previousElementSibling);
				persistOrder();
			} else if (dir === 'down' && row.nextElementSibling) {
				sortableBody.insertBefore(row.nextElementSibling, row);
				persistOrder();
			}
		});

		sortableBody.addEventListener('dragstart', function (e) {
			var row = e.target.closest('[data-motored-story-row]');
			if (!row) {
				return;
			}
			draggingRow = row;
			row.classList.add('motored-table__row--dragging');
			if (e.dataTransfer) {
				e.dataTransfer.effectAllowed = 'move';
				e.dataTransfer.setData('text/plain', row.getAttribute('data-motored-story-row') || '');
			}
		});

		sortableBody.addEventListener('dragover', function (e) {
			if (!draggingRow) {
				return;
			}
			var target = e.target.closest('[data-motored-story-row]');
			if (!target || target === draggingRow) {
				return;
			}
			e.preventDefault();
			var rect = target.getBoundingClientRect();
			if (e.clientY < rect.top + rect.height / 2) {
				sortableBody.insertBefore(draggingRow, target);
			} else {
				sortableBody.insertBefore(draggingRow, target.nextElementSibling);
			}
		});

		sortableBody.addEventListener('dragend', function () {
			if (draggingRow) {
				draggingRow.classList.remove('motored-table__row--dragging');
				draggingRow = null;
				persistOrder();
			}
		});
	}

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
