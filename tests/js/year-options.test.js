/**
 * Single-year lists for the shopper (admin ranges stay ranges): motoredUi.yearOptions() / versionsForYear() and the
 * finder's copy in search-finder.js must give the same answers.
 */
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const js = (file) => fs.readFileSync(path.join(__dirname, '../../assets/js', file), 'utf8');

// motored-ui.js: run it with a bare window and take the public helpers.
const uiCtx = { window: {}, document: {}, Date };
vm.runInNewContext(js('motored-ui.js'), uiCtx);
const ui = uiCtx.window.motoredUi;

// search-finder.js: the helper block between yearRange() and hasChoice().
const finderSrc = js('search-finder.js');
const from = finderSrc.indexOf('\tfunction yearRange(');
const to = finderSrc.indexOf('\t/** Whether the model asks anything');
const finder = vm.runInNewContext('(function(){' + finderSrc.slice(from, to) + 'return { yearOptions: yearOptions, versionsForYear: versionsForYear };})()', { Date });

const now = new Date().getFullYear();
const versions = [
	{ slug: 'new', years: '2021+', year_from: 2021, year_to: 0, variant: '' },
	{ slug: 'old', years: '2017–2021', year_from: 2017, year_to: 2021, variant: '' },
	{ slug: 'abs', years: '2017–2018', year_from: 2017, year_to: 2018, variant: 'ABS' },
	{ slug: 'legacy', years: 'Clásica', variant: '' },
];

for (const [name, impl] of [['motored-ui', ui], ['finder', finder]]) {
	test(name + ': every covered year once, newest first, open ranges up to this year', () => {
		const years = Array.from(impl.yearOptions(versions)); // vm realm array -> this realm (deepEqual checks prototypes).
		const expected = [];
		for (let y = now; y >= 2017; y--) {
			expected.push(String(y));
		}
		assert.deepEqual(years.slice(0, expected.length), expected);
		assert.ok(years.includes('Clásica'), 'a version without numbers keeps its label');
		assert.equal(new Set(years).size, years.length);
	});

	test(name + ': a year maps to every version that covers it', () => {
		const slugs = (y) => Array.from(impl.versionsForYear(versions, y), (v) => v.slug).sort();
		assert.deepEqual(slugs(String(now)), ['new']);
		assert.deepEqual(slugs('2019'), ['old']);
		assert.deepEqual(slugs('2021'), ['new', 'old'], 'overlapping boundary year asks the version');
		assert.deepEqual(slugs('2017'), ['abs', 'old'], 'named variant asks the version');
		assert.deepEqual(slugs('Clásica'), ['legacy']);
		assert.deepEqual(slugs('2016'), []);
	});
}
