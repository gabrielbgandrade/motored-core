/**
 * PHP/JS parity: gluedKey() and distance() of assets/js/search-finder.js read shopper text like Support\SearchRepair.
 * tests/fixtures/search-repair-cases.json holds the cases; SearchRepairTest (PHPUnit) asserts the same file.
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

const root = path.join(__dirname, '..', '..');
const fixture = JSON.parse(fs.readFileSync(path.join(root, 'tests/fixtures/search-repair-cases.json'), 'utf8'));
const source = fs.readFileSync(path.join(root, 'assets/js/search-finder.js'), 'utf8');

function helpers() {
	const start = source.indexOf('\t/** "1407017"');
	const end = source.indexOf('\tfunction loadSizes(');
	assert.ok(start > 0 && end > start, 'repair helpers not found in search-finder.js');
	const context = { sizes: fixture.known.map((s) => ({ key: s.replace(/[^0-9]+/g, '-') })) };
	vm.createContext(context);
	vm.runInContext(source.slice(start, end) + '\nthis.gluedKey = gluedKey; this.distance = distance;', context);
	return context;
}

test('finder splits glued size digits like the PHP SearchRepair', () => {
	const h = helpers();
	for (const c of fixture.glued) {
		assert.equal(h.gluedKey(c.q), c.size.replace(/[^0-9]+/g, '-'), c.q);
	}
});

test('finder measures typo distance like the PHP SearchRepair', () => {
	const h = helpers();
	for (const c of fixture.distance) {
		assert.equal(h.distance(c.a, c.b, c.max), c.d, c.a + ' / ' + c.b);
	}
});
