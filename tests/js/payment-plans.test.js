'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

test('payment-plans.js updates variation exact/approx wording while preserving amount strong node', () => {
	const handlers = {};
	const lineChildren = [];
	const lineEl = {
		innerHTML: 'en 6 cuotas sin interés de <strong class="motored-plans-line__amount">$ 10.000</strong>',
		set textContent(v) {
			lineChildren.length = 0;
			if (v) { lineChildren.push({ type: 'text', text: v }); }
		},
		get textContent() {
			return lineChildren.map(c => c.text).join('');
		},
		appendChild(node) { lineChildren.push(node); },
	};
	const attrs = { 'data-motored-plans': '{"l":"en 6 cuotas sin interés de $ 10.000","a":"$ 10.000","r":[]}' };
	const linkEl = {
		getAttribute: k => attrs[k],
		setAttribute: (k, v) => { attrs[k] = v; },
	};
	const wrap = {
		hidden: false,
		querySelector: s => s === '.motored-plans-line' ? lineEl : s === '.motored-plans-link' ? linkEl : null,
	};
	const doc = {
		addEventListener() {},
		getElementById: () => null,
		querySelector: s => s === '.motored-plans[data-mv]' ? wrap : null,
		createTextNode: text => ({ type: 'text', text }),
		createElement: (tag) => {
			const node = { type: tag, className: '', text: '' };
			Object.defineProperty(node, 'textContent', {
				get: () => node.text,
				set: v => { node.text = String(v); },
			});
			return node;
		},
	};
	const jQuery = () => ({
		on(evt, sel, fn) {
			handlers[evt] = fn;
			return this;
		},
	});
	const ctx = {
		document: doc,
		window: { jQuery },
		CustomEvent: function (name, opts) { this.name = name; this.detail = opts.detail; },
	};
	vm.runInNewContext(fs.readFileSync('assets/js/payment-plans.js', 'utf8'), ctx);

	// Switch to approximate variation (e.g. $132.200 / 6).
	handlers.found_variation({}, {
		motored_plans: {
			l: 'en 6 cuotas sin interés aprox. de $ 22.033',
			n: '6 cuotas sin interés',
			a: '$ 22.033',
			x: true,
			r: [],
		},
	});
	assert.equal(lineEl.textContent, 'en 6 cuotas sin interés aprox. de $ 22.033');
	assert.equal(lineChildren.length, 2);
	assert.equal(lineChildren[1].type, 'strong');
	assert.equal(lineChildren[1].className, 'motored-plans-line__amount');
	assert.equal(lineChildren[1].text, '$ 22.033');

	// Switch to exact variation.
	handlers.found_variation({}, {
		motored_plans: {
			l: 'en 6 cuotas sin interés de $ 10.000',
			n: '6 cuotas sin interés',
			a: '$ 10.000',
			r: [],
		},
	});
	assert.equal(lineEl.textContent, 'en 6 cuotas sin interés de $ 10.000');
	assert.equal(lineChildren[1].type, 'strong');
	assert.equal(lineChildren[1].text, '$ 10.000');

	// Reset restores original markup and attribute.
	handlers.reset_data({});
	assert.equal(lineEl.innerHTML, 'en 6 cuotas sin interés de <strong class="motored-plans-line__amount">$ 10.000</strong>');
	assert.equal(wrap.hidden, false);
});
