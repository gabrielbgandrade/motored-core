/** Exercises guest import failure, retry and account storage without a browser or REST server. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/compat-garage.js'), 'utf8');

function storage() {
	const values = new Map();
	return {
		getItem: key => values.get(key) ?? null,
		setItem: (key, value) => values.set(key, value),
		removeItem: key => values.delete(key),
	};
}

async function verifyGuestImport() {
	const draftKey = 'motored_garage_guest_v2';
	const bike = { slug: 'test-moto', label: 'Test Moto' };
	const draft = JSON.stringify({ active: bike.slug, bikes: [bike], profiles: {} });
	const localStorage = storage();
	const sessionStorage = storage();
	localStorage.setItem(draftKey, draft);

	const window = {
		motoredCompatCfg: { accountId: 7, loggedIn: true, restBase: 'https://example.test/wp-json/motored/v1' },
		location: { href: 'https://example.test/my-account/mi-garage/' },
		localStorage,
		sessionStorage,
		addEventListener() {},
	};
	const document = { cookie: '', querySelectorAll: () => [], addEventListener() {}, dispatchEvent() {} };
	const attempts = [];
	const fetch = async (url, options) => {
		attempts.push({ url, options });
		if (attempts.length === 1) {
			throw new TypeError('Offline');
		}
		if (attempts.length === 2) {
			return { ok: true, json: async () => ({}) };
		}
		return { ok: true, json: async () => ({ active: bike.slug, bikes: [bike], profiles: {} }) };
	};
	vm.runInNewContext(source, { window, document, fetch, Event, URL });

	const garage = window.motoredGarageApi;
	const flush = () => new Promise(resolve => setImmediate(resolve));
	assert.equal(garage.guestSync(), 'pending');
	garage.syncGuest();
	await flush();
	assert.equal(attempts.length, 1);
	assert.equal(garage.guestSync(), 'failed');
	assert.equal(localStorage.getItem(draftKey), draft);

	garage.syncGuest();
	await flush();
	assert.equal(garage.guestSync(), 'failed');
	assert.equal(localStorage.getItem(draftKey), draft);

	garage.syncGuest();
	await flush();
	assert.equal(garage.guestSync(), '');
	assert.equal(localStorage.getItem(draftKey), null);
	assert.equal(sessionStorage.getItem('motored_garage_account_7_synced'), '1');
	assert.equal(garage.rd().active, bike.slug);
	assert.equal(attempts.length, 3);
	assert.deepEqual(JSON.parse(attempts[2].options.body), {
		action: 'merge', source: 'guest-v2', bikes: [bike], active: bike.slug,
	});
}

function verifyPublicShortLabel() {
	const draftKey = 'motored_garage_guest_v2';
	const localStorage = storage();
	const sessionStorage = storage();
	localStorage.setItem(draftKey, JSON.stringify({
		active: 'royal-enfield-interceptor-650-2019',
		bikes: [
			{ slug: 'royal-enfield-interceptor-650-2019', label: 'Royal Enfield Interceptor 650 2019+' },
			{ slug: 'benelli-trk-502-2017', label: 'Benelli TRK 502 2017+' },
			{ slug: 'honda-twister-2023', label: 'Honda CB300F Twister 2023+' },
		],
		profiles: {
			'royal-enfield-interceptor-650-2019': {
				schema: 2,
				slug: 'royal-enfield-interceptor-650-2019',
				label: 'Royal Enfield Interceptor 650 2019+',
				shortLabel: 'Interceptor 650',
				style: 'custom',
				oem: {},
				front: {},
				rear: {},
				ts: Date.now(),
			},
			'benelli-trk-502-2017': {
				schema: 2,
				slug: 'benelli-trk-502-2017',
				label: 'Benelli TRK 502 2017+',
				style: '<script>xss</script>',
				oem: {},
				front: {},
				rear: {},
				ts: Date.now(),
			},
		},
	}));

	const window = {
		motoredCompatCfg: { loggedIn: false },
		location: { href: 'https://example.test/' },
		localStorage,
		sessionStorage,
		addEventListener() {},
	};
	const document = { cookie: '', querySelectorAll: () => [], addEventListener() {}, dispatchEvent() {} };
	vm.runInNewContext(source, { window, document, Event, URL });

	assert.deepEqual(JSON.parse(JSON.stringify(window.Motored.garage.active())), {
		slug: 'royal-enfield-interceptor-650-2019',
		label: 'Royal Enfield Interceptor 650 2019+',
		shortLabel: 'Interceptor 650',
		style: 'custom',
	});
	assert.deepEqual(JSON.parse(JSON.stringify(window.Motored.garage.bikes())), [
		{
			slug: 'royal-enfield-interceptor-650-2019',
			label: 'Royal Enfield Interceptor 650 2019+',
			shortLabel: 'Interceptor 650',
			style: 'custom',
		},
		{
			slug: 'benelli-trk-502-2017',
			label: 'Benelli TRK 502 2017+',
			shortLabel: 'Benelli TRK 502',
			style: 'sport',
		},
		{
			slug: 'honda-twister-2023',
			label: 'Honda CB300F Twister 2023+',
			shortLabel: 'Honda CB300F Twister',
			style: 'sport',
		},
	]);
}

verifyPublicShortLabel();

async function verifyGarageRemove() {
	// 1. Guest removal + active promotion + analytics + no-op on missing slug.
	const draftKey = 'motored_garage_guest_v2';
	const localStorage = storage();
	const sessionStorage = storage();
	localStorage.setItem(draftKey, JSON.stringify({
		active: 'bike-a',
		bikes: [
			{ slug: 'bike-a', label: 'Bike A 2020+' },
			{ slug: 'bike-b', label: 'Bike B 2021+' },
		],
		profiles: {
			'bike-a': { schema: 2, slug: 'bike-a', label: 'Bike A 2020+', ts: Date.now() },
			'bike-b': { schema: 2, slug: 'bike-b', label: 'Bike B 2021+', ts: Date.now() },
		},
	}));
	const events = [];
	const window = {
		motoredCompatCfg: { loggedIn: false },
		location: { href: 'https://example.test/' },
		localStorage,
		sessionStorage,
		addEventListener() {},
	};
	const document = {
		cookie: '',
		querySelectorAll: () => [],
		addEventListener() {},
		dispatchEvent(ev) {
			events.push({ type: ev.type, detail: ev.detail });
		},
	};
	function CustomEvent(type, init = {}) {
		this.type = type;
		this.detail = init.detail;
	}
	vm.runInNewContext(source, { window, document, CustomEvent, Event, URL });

	assert.equal(await window.motoredGarageRemove(''), false);
	assert.equal(await window.motoredGarageRemove('non-existent'), false);
	assert.equal(events.length, 0);

	assert.equal(await window.motoredGarageRemove('bike-a'), true);
	assert.equal(window.Motored.garage.active().slug, 'bike-b');
	assert.deepEqual(Array.from(window.Motored.garage.bikes().map(b => b.slug)), ['bike-b']);
	assert.equal(JSON.parse(localStorage.getItem(draftKey)).profiles['bike-a'], undefined);
	assert.equal(events.some(e => e.type === 'motored:garage'), true);
	assert.deepEqual(JSON.parse(JSON.stringify(events.find(e => e.type === 'motored-analytics')?.detail)), {
		name: 'garage_remove',
		data: { moto: 'bike-a' },
	});

	// 2. Logged-in DELETE + rollback on failure without clobbering concurrent removals.
	const accLocal = storage();
	const accSession = storage();
	accSession.setItem('motored_garage_account_7_synced', '1');
	accSession.setItem('motored_garage_account_7', JSON.stringify({
		active: 'bike-a',
		bikes: [
			{ slug: 'bike-a', label: 'Bike A 2020+' },
			{ slug: 'bike-b', label: 'Bike B 2021+' },
			{ slug: 'bike-c', label: 'Bike C 2022+' },
		],
		profiles: {
			'bike-a': { schema: 2, slug: 'bike-a', label: 'Bike A 2020+', shortLabel: 'Bike A', style: 'sport', oem: {}, ts: Date.now() },
			'bike-b': { schema: 2, slug: 'bike-b', label: 'Bike B 2021+', shortLabel: 'Bike B', style: 'sport', oem: {}, ts: Date.now() },
			'bike-c': { schema: 2, slug: 'bike-c', label: 'Bike C 2022+', shortLabel: 'Bike C', style: 'sport', oem: {}, ts: Date.now() },
		},
	}));
	const requests = [];
	const accWin = {
		motoredCompatCfg: { accountId: 7, loggedIn: true, restBase: 'https://example.test/wp-json/motored/v1', nonce: 'n1' },
		location: { href: 'https://example.test/' },
		localStorage: accLocal,
		sessionStorage: accSession,
		addEventListener() {},
	};
	const accDoc = { cookie: '', querySelector: () => null, querySelectorAll: () => [], addEventListener() {}, dispatchEvent() {} };
	const accFetch = async (url, options) => {
		requests.push({ url, method: options.method });
		if (url.endsWith('/garage/bike-a')) {
			return { ok: false, status: 500, json: async () => ({}) };
		}
		return { ok: true, status: 200, json: async () => ({ ok: true }) };
	};
	vm.runInNewContext(source, { window: accWin, document: accDoc, fetch: accFetch, CustomEvent, Event, URL, setTimeout, clearTimeout });

	const pA = accWin.motoredGarageRemove('bike-a');
	// Optimistic update immediately promoted bike-b.
	assert.equal(accWin.Motored.garage.active().slug, 'bike-b');
	const pB = accWin.motoredGarageRemove('bike-b');
	assert.equal(accWin.Motored.garage.active().slug, 'bike-c');

	assert.equal(await pA, false);
	assert.equal(await pB, true);
	assert.equal(requests[0].method, 'DELETE');
	assert.match(requests[0].url, /\/garage\/bike-a$/);
	assert.equal(requests[1].method, 'DELETE');
	assert.match(requests[1].url, /\/garage\/bike-b$/);

	// bike-a was rolled back (and became active again), bike-b stayed removed!
	const remaining = Array.from(accWin.Motored.garage.bikes().map(b => b.slug));
	assert.deepEqual(remaining, ['bike-c', 'bike-a']);
	assert.equal(accWin.Motored.garage.active().slug, 'bike-a');
	assert.ok(accWin.motoredGarageApi.rd().profiles['bike-a']);
	assert.equal(accWin.motoredGarageApi.rd().profiles['bike-b'], undefined);
}

Promise.all([verifyGuestImport(), verifyGarageRemove()])
	.then(() => console.log('Guest garage import, retry and remove passed.'))
	.catch(error => {
		console.error(error);
		process.exitCode = 1;
	});

const test = require('node:test');
const page = fs.readFileSync(path.join(__dirname, '../../assets/js/compat-garage-page.js'), 'utf8');

test('only an unresolved garage prompts for another bike across sync, undo and reload', async () => {
	const sessionStorage = storage();
	const localStorage = storage();
	const bike = { slug: 'replacement', label: 'New bike', schema: 2, shortLabel: 'New', style: 'sport', oem: {} };
	const empty = { bikes: [], unavailable: ['Old bike'] };
	const valid = { active: bike.slug, bikes: [bike], profiles: { replacement: bike }, unavailable: ['Old bike'] };
	let payload = empty;
	sessionStorage.setItem('motored_garage_account_7_synced', '1');
	function boot() {
		const window = {
			motoredCompatCfg: { accountId: 7, loggedIn: true, restBase: 'https://example.test/wp-json/motored/v1' },
			motoredGaragePageI18n: { bikeUnavailable: '%s missing', actionFailed: 'Write failed', undo: 'Undo', removeBike: 'Remove' },
			location: { href: 'https://example.test/' }, localStorage, sessionStorage, addEventListener() {},
		};
		const document = new EventTarget();
		const buttons = {};
		const notice = { hidden: true, append() {} };
		const list = { closest: sel => sel === '.motored-garage-page--modal' ? list : null, appendChild() {} };
		document.querySelector = document.getElementById = () => null;
		document.querySelectorAll = sel => ({
			'.motored-garage-list': [list], '.motored-garage-notice': [notice],
		}[sel] || []);
		document.createElement = () => ({
			dataset: {}, appendChild() {}, append() {}, setAttribute() {},
			addEventListener(type, fn) { buttons[this.textContent] = fn; },
		});
		const fetch = async () => ({ ok: true, json: async () => payload });
		const context = { window, document, fetch, Event, CustomEvent, URL, setTimeout, clearTimeout };
		vm.runInNewContext(source, context);
		vm.runInNewContext(page, context);
		return { window, document, buttons, notice, refresh: () => window.motoredGarageApi.api('GET', '/garage') };
	}
	const ui = boot();
	await ui.refresh();
	assert.equal(ui.notice.textContent, 'Old bike missing');
	payload = { bikes: [], unavailable: [] };
	await ui.refresh();
	assert.equal(ui.notice.hidden, true);
	payload = empty;
	await ui.refresh();
	payload = valid;
	await ui.window.motoredGarageSave(bike);
	assert.equal(ui.notice.hidden, true);
	await ui.refresh();
	assert.equal(ui.notice.hidden, true);
	const fresh = boot();
	await fresh.refresh();
	assert.equal(fresh.notice.hidden, true);
	assert.equal(fresh.window.Motored.garage.active().slug, 'replacement');
	fresh.buttons.Remove();
	assert.equal(fresh.window.Motored.garage.active(), null);
	fresh.document.dispatchEvent(new Event('motored:garage'));
	assert.equal(fresh.notice.hidden, false);
	fresh.buttons.Undo();
	assert.equal(fresh.window.Motored.garage.active().slug, 'replacement');
	fresh.document.dispatchEvent(new CustomEvent('motored:garage-error', { detail: 'storage' }));
	await fresh.refresh();
	assert.equal(fresh.notice.textContent, 'Write failed');
});

test('closing the garage modal clears unavailable bikes and deleting last valid bike hides notice when server prunes stale entries', async () => {
	const sessionStorage = storage();
	const localStorage = storage();
	const requests = [];
	const bike = { slug: 'valid-bike', label: 'Valid bike', schema: 2, shortLabel: 'Valid', style: 'sport', oem: {} };
	let payload = { active: '', bikes: [], profiles: {}, unavailable: ['Old unpublished bike'] };
	sessionStorage.setItem('motored_garage_account_7_synced', '1');

	const window = {
		motoredCompatCfg: { accountId: 7, loggedIn: true, restBase: 'https://example.test/wp-json/motored/v1', nonce: 'n1' },
		motoredGaragePageI18n: { bikeUnavailable: '%s missing', actionFailed: 'Write failed', undo: 'Undo', removeBike: 'Remove' },
		location: { href: 'https://example.test/' }, localStorage, sessionStorage, addEventListener() {},
	};
	const document = new EventTarget();
	document.documentElement = { classList: { add() {}, remove() {} } };
	const drawer = new EventTarget();
	drawer.id = 'motored-garage-drawer';
	drawer.open = false;
	drawer.showModal = () => { drawer.open = true; };
	drawer.close = () => { drawer.open = false; drawer.dispatchEvent(new Event('close')); };
	drawer.querySelector = sel => sel === '.motored-garage-drawer__close' ? { addEventListener() {} } : null;
	drawer.querySelectorAll = () => [];
	const notice = { hidden: true, textContent: '', append() {} };
	const buttons = {};
	const list = { closest: sel => sel === '.motored-garage-page--modal' ? list : null, appendChild() {} };
	document.getElementById = id => id === 'motored-garage-drawer' ? drawer : null;
	document.querySelector = () => null;
	document.querySelectorAll = sel => ({
		'.motored-garage-list': [list], '.motored-garage-notice': [notice],
	}[sel] || []);
	document.createElement = () => ({
		dataset: {}, appendChild() {}, append() {}, setAttribute() {},
		addEventListener(type, fn) { buttons[this.textContent] = fn; },
	});
	const fetch = async (url, options) => {
		requests.push({ url, method: options.method, body: options.body ? JSON.parse(options.body) : null });
		return { ok: true, json: async () => payload };
	};
	const context = { window, document, fetch, Event, CustomEvent, URL, setTimeout, clearTimeout };
	vm.runInNewContext(source, context);
	vm.runInNewContext(page, context);

	await window.motoredGarageApi.api('GET', '/garage');
	assert.equal(notice.hidden, false);
	assert.equal(notice.textContent, 'Old unpublished bike missing');

	// Closing the modal with the unavailable warning visible dismisses it server-side.
	payload = { active: '', bikes: [], profiles: {}, unavailable: [] };
	drawer.close();
	await new Promise(resolve => setImmediate(resolve));
	assert.equal(notice.hidden, true);
	const clearReq = requests.find(r => r.method === 'POST' && r.body && r.body.action === 'clear_unavailable');
	assert.ok(clearReq, 'expected POST /garage with action=clear_unavailable');

	// Deleting the last valid bike when the server prunes stale entries keeps the notice hidden.
	payload = { active: bike.slug, bikes: [bike], profiles: { 'valid-bike': bike }, unavailable: [] };
	await window.motoredGarageApi.api('GET', '/garage');
	assert.equal(window.Motored.garage.active().slug, 'valid-bike');
	payload = { active: '', bikes: [], profiles: {}, unavailable: [] };
	buttons.Remove();
	drawer.close();
	await new Promise(resolve => setImmediate(resolve));
	assert.equal(notice.hidden, true);
	assert.equal(window.Motored.garage.active(), null);
	assert.ok(requests.some(r => r.method === 'DELETE' && r.url.endsWith('/garage/valid-bike')));
});
