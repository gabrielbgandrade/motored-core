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

verifyGuestImport().then(() => console.log('Guest garage import and retry passed.')).catch(error => {
	console.error(error);
	process.exitCode = 1;
});
