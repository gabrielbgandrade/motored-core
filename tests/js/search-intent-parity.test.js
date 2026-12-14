/**
 * PHP/JS parity: intentOf() of assets/js/search-finder.js reads shopper text like Support\SearchIntent (the finder
 * gets SearchIntent::client_config() as cfg.intent). tests/fixtures/search-intent-cases.json holds the vocabulary and
 * the expected readings; SearchIntentTest (PHPUnit) asserts the same file against the PHP class.
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

const root = path.join(__dirname, '..', '..');
const fixture = JSON.parse(fs.readFileSync(path.join(root, 'tests/fixtures/search-intent-cases.json'), 'utf8'));
const source = fs.readFileSync(path.join(root, 'assets/js/search-finder.js'), 'utf8');

/** The pure helpers, from `function plain(` up to the option builder that needs the DOM. */
function helpers() {
	const start = source.indexOf('\tfunction plain(');
	const end = source.indexOf('\t/** "Dual-purpose tires');
	assert.ok(start > 0 && end > start, 'intent helpers not found in search-finder.js');
	const context = { I: fixture.config, noiseSet: {} };
	fixture.config.noise.forEach((w) => {
		context.noiseSet[w] = true;
	});
	vm.createContext(context);
	vm.runInContext(source.slice(start, end) + '\nthis.intentOf = intentOf;', context);
	return context.intentOf;
}

test('finder reads riding style and motorcycle words like the PHP SearchIntent', () => {
	const intentOf = helpers();
	for (const c of fixture.cases) {
		const got = intentOf(c.q);
		assert.equal(got.bike, c.bike, c.q);
		assert.equal(got.usage, c.usage, c.q);
	}
});
