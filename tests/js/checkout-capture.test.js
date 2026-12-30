'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const file = path.join(__dirname, '../../assets/js/checkout-capture.js');
const source = fs.readFileSync(file, 'utf8');

function boot(options = {}) {
	const docListeners = new Map();
	const winListeners = new Map();
	const timers = new Map();
	const posts = [];
	const beacons = [];
	const fields = { email: '', phone: '', name: '' };
	let status = options.status || 200;
	const input = (key) => ({ get value() { return fields[key]; } });
	const form = {
		contains: () => true,
		querySelectorAll: (sel) => {
			if (sel.includes('email')) return [input('email')];
			if (sel.includes('tel')) return [input('phone')];
			return [input('name')];
		},
	};
	const document = {
		visibilityState: 'visible',
		querySelector: () => form,
		addEventListener: (name, cb) => docListeners.set(name, cb),
	};
	const window = {
		motoredCapture: { url: '/?wc-ajax=motored_capture', nonce: 'n1' },
		addEventListener: (name, cb) => winListeners.set(name, cb),
		fetch: (url, init) => {
			posts.push(Object.fromEntries(init.body));
			return Promise.resolve({ ok: status === 200, status });
		},
	};
	vm.runInNewContext(source, {
		window, document, URLSearchParams, JSON, Date,
		navigator: { sendBeacon: (url, body) => { beacons.push(Object.fromEntries(body)); return true; } },
		fetch: window.fetch,
		setTimeout: (fn, ms) => { const id = Symbol(String(ms)); timers.set(id, { fn, ms }); return id; },
		clearTimeout: (id) => timers.delete(id),
	});
	const flush = async () => {
		const due = [...timers.values()];
		timers.clear();
		due.forEach((t) => t.fn());
		await new Promise((r) => setImmediate(r));
	};
	return {
		fields, posts, beacons, timers, flush,
		setStatus: (s) => { status = s; },
		fire: (name) => docListeners.get(name)({ target: {} }),
		hide: () => { document.visibilityState = 'hidden'; docListeners.get('visibilitychange')(); },
		pagehide: () => winListeners.get('pagehide')(),
	};
}

test('stays under the 3 KB checkout budget', () => {
	assert.ok(fs.statSync(file).size < 3072);
});

test('nothing is sent without a usable e-mail or phone', async () => {
	const s = boot();
	s.fields.phone = '11 23';
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 0);
});

test('typing waits for a pause; leaving the field sends soon', () => {
	const s = boot();
	s.fields.phone = '11 2345';
	s.fire('input');
	assert.deepEqual([...s.timers.values()].map((t) => t.ms), [4000]);
	s.fire('focusout');
	assert.deepEqual([...s.timers.values()].map((t) => t.ms), [600]);
});

test('the same data is sent once', async () => {
	const s = boot();
	s.fields.email = 'ana@correo.com.ar';
	s.fire('change');
	await s.flush();
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 1);
	assert.equal(s.posts[0].email, 'ana@correo.com.ar');
	assert.equal(s.posts[0].nonce, 'n1');
});

test('a failed request is sent again on the next edit', async () => {
	const s = boot({ status: 429 });
	s.fields.email = 'ana@correo.com.ar';
	s.fire('change');
	await s.flush();
	s.setStatus(200);
	s.fire('focusout');
	await s.flush();
	assert.equal(s.posts.length, 2);
});

test('a hidden tab sends the latest data with a beacon', async () => {
	const s = boot();
	s.fields.email = 'ana@correo.com.ar';
	s.fields.phone = '11 2345 6789';
	s.hide();
	assert.equal(s.beacons.length, 1);
	assert.equal(s.beacons[0].phone, '11 2345 6789');
	s.pagehide();
	assert.equal(s.beacons.length, 1, 'Unchanged data is not sent twice.');
});

test('a 422 response is not retried with identical payload', async () => {
	const s = boot({ status: 422 });
	s.fields.email = 'test@example.com';
	s.fields.phone = '11 2345-6789';
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 1);

	s.fire('focusout');
	await s.flush();
	s.hide();
	assert.equal(s.posts.length, 1);
	assert.equal(s.beacons.length, 0);
});

test('avoids premature 422 on 8-9 digit local phones or invalid chars while allowing 10-digit local and international phones', async () => {
	const s = boot();
	s.fields.phone = '11 5555 12'; // 8 digits local: incomplete for AR (+54).
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 0);

	s.fields.phone = '11 5555 1234 ext 2'; // Invalid chars rejected by Phone::normalize.
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 0);

	s.fields.phone = '11 5555 1234'; // 10 digits local: valid AR.
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 1);

	s.fields.phone = '+598 9912 345'; // International 10 digits (or 8+): valid.
	s.fire('change');
	await s.flush();
	assert.equal(s.posts.length, 2);
});
