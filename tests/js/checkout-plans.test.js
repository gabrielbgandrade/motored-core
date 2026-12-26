'use strict';

const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const file = path.join(__dirname, '../../assets/js/checkout-plans.js');
const source = fs.readFileSync(file, 'utf8');

function makeOption(value, text = value) {
	const node = {
		value: String(value),
		text,
		parentNode: null,
		getAttribute: (k) => (k === 'value' ? node.value : null),
	};
	return node;
}

function makeSelect(id, options, initial = '') {
	const sel = {
		id,
		value: initial,
		children: [],
		appendChild(o) {
			if (o.parentNode === sel) {
				sel.children = sel.children.filter((c) => c !== o);
			}
			o.parentNode = sel;
			sel.children.push(o);
			return o;
		},
		removeChild(o) {
			sel.children = sel.children.filter((c) => c !== o);
			o.parentNode = null;
			return o;
		},
		querySelectorAll(q) {
			return q === 'option' ? sel.children.slice() : [];
		},
	};
	options.forEach((o) => sel.appendChild(o));
	return sel;
}

function boot({ wrapper = null, orderPlan = null, selects = [], rows = [], paymentRadio = null } = {}) {
	const docListeners = new Map();
	const hidden = { value: '12' };
	const taxInfo = { style: { display: 'block' } };
	const byId = new Map([
		['cardInstallments', hidden],
		['mp-installments-tax-info', taxInfo],
	]);
	selects.forEach((s) => byId.set(s.id, s));

	const document = {
		body: { addEventListener: () => {} },
		createElement: (tag) => ({ tag, type: '', name: '', value: '', parentNode: null }),
		getElementById: (id) => byId.get(id) || null,
		querySelector: (q) => {
			if (q === '.motored-plan-selector') return wrapper;
			if (q.startsWith('input[name="payment_method"][value="')) return paymentRadio;
			if (q === '#cardInstallments') return hidden;
			if (q === '#mp-installments-tax-info') return taxInfo;
			return null;
		},
		querySelectorAll: (q) => {
			if (q.includes('#form-checkout__installments')) return selects;
			if (q === '[data-type]') return rows;
			return [];
		},
		addEventListener: (name, cb) => docListeners.set(name, cb),
	};
	const window = { motoredOrderPlan: orderPlan };
	class Event { constructor(type, opts) { this.type = type; this.bubbles = !!(opts && opts.bubbles); } }
	vm.runInNewContext(source, { window, document, WeakMap, Set, Array, Event, parseInt, isNaN });

	return {
		hidden,
		taxInfo,
		click: (target) => docListeners.get('click')({ target }),
		change: (target) => docListeners.get('change')({ target }),
	};
}

test('stays under the 3 KB minified checkout budget', () => {
	const bin = path.join(__dirname, '../../node_modules/.bin/esbuild');
	const out = execFileSync(bin, [file, '--minify'], { encoding: 'utf8' });
	assert.ok(Buffer.byteLength(out, 'utf8') < 3072, `minified size ${Buffer.byteLength(out, 'utf8')} >= 3072`);
});

test('caps #form-checkout__installments options, keeps debit 1, clears invalid selection, and restores on increase', () => {
	const opt1 = makeOption('1', '1x');
	const opt3 = makeOption('3', '3x');
	const opt6 = makeOption('6', '6x');
	const opt12 = makeOption('12', '12x');
	const sel = makeSelect('form-checkout__installments', [makeOption('', 'Choose'), opt1, opt3, opt6, opt12], '12');
	const wrapper = {
		dataset: { motoredPlanMax: '3', motoredPlanType: 'card', motoredPlanExclCredit: '1' },
		querySelector: () => null,
	};

	const s = boot({ wrapper, selects: [sel] });
	assert.deepEqual(sel.children.map((o) => o.value), ['', '1', '3']);
	assert.equal(sel.value, '');
	assert.equal(s.hidden.value, '');
	assert.equal(s.taxInfo.style.display, 'none');

	wrapper.dataset.motoredPlanMax = '6';
	s.change({ matches: () => true });
	assert.deepEqual(sel.children.map((o) => o.value), ['', '1', '3', '6']);
});

test('caps Super Token select and hides disallowed rows according to plan', () => {
	const stSel = makeSelect('mp-super-token-installments-select-1', [makeOption('1'), makeOption('3'), makeOption('9')], '9');
	const attrs = (type) => {
		const map = new Map([['data-type', type]]);
		return {
			getAttribute: (k) => map.get(k) || null,
			toggleAttribute: (k, force) => (force ? map.set(k, '') : map.delete(k)),
			has: (k) => map.has(k),
		};
	};
	const creditRow = attrs('digital_currency');
	const cardRow = attrs('credit_card');
	const moneyRow = attrs('account_money');
	const wrapper = {
		dataset: { motoredPlanMax: '1', motoredPlanType: 'cash', motoredPlanExclCredit: '1' },
		querySelector: () => null,
	};

	boot({ wrapper, selects: [stSel], rows: [creditRow, cardRow, moneyRow] });
	assert.deepEqual(stSel.children.map((o) => o.value), ['1']);
	assert.equal(creditRow.has('hidden'), true);
	assert.equal(cardRow.has('hidden'), true);
	assert.equal(moneyRow.has('hidden'), false);
});

test('uses window.motoredOrderPlan fallback on order-pay', () => {
	const sel = makeSelect('form-checkout__installments', [makeOption('1'), makeOption('3'), makeOption('6')], '6');
	boot({ orderPlan: { id: 'c3', max: 3, type: 'card', exclCredit: true }, selects: [sel] });
	assert.deepEqual(sel.children.map((o) => o.value), ['1', '3']);
	assert.equal(sel.value, '');
});

test('mobile toggle expands and collapses extra plans', () => {
	let expanded = false;
	const classes = { toggle: () => (expanded = !expanded) };
	const attrs = {};
	const wrapper = { classList: classes };
	const btn = {
		dataset: { more: 'More', less: 'Less' },
		textContent: 'More',
		closest: (q) => (q === '[data-motored-plans-more],[data-motored-switch-gateway]' ? btn : wrapper),
		hasAttribute: (k) => k === 'data-motored-plans-more',
		setAttribute: (k, v) => { attrs[k] = v; },
	};

	const s = boot({ wrapper });
	s.click(btn);
	assert.equal(expanded, true);
	assert.equal(attrs['aria-expanded'], 'true');
	assert.equal(btn.textContent, 'Less');

	s.click(btn);
	assert.equal(expanded, false);
	assert.equal(attrs['aria-expanded'], 'false');
	assert.equal(btn.textContent, 'More');
});

test('1-click gateway switch unchecks card radios, sets hidden motored_plan=cash, and clicks target gateway', () => {
	const radio = { checked: true };
	const appended = [];
	const wrapper = {
		querySelectorAll: () => [radio],
		querySelector: () => null,
		appendChild: (n) => appended.push(n),
	};
	let clicked = false;
	const dispatched = [];
	const targetGateway = {
		checked: false,
		click: () => { clicked = true; },
		dispatchEvent: (ev) => dispatched.push(ev.type),
	};
	const sw = {
		dataset: { motoredSwitchGateway: 'woo-mercado-pago-basic', motoredSwitchPlan: 'cash' },
		closest: (q) => (q === '[data-motored-plans-more],[data-motored-switch-gateway]' ? sw : wrapper),
		hasAttribute: () => false,
	};

	const s = boot({ wrapper, paymentRadio: targetGateway });
	s.click(sw);
	assert.equal(radio.checked, false);
	assert.equal(appended.length, 1);
	assert.equal(appended[0].name, 'motored_plan');
	assert.equal(appended[0].value, 'cash');
	assert.equal(clicked, true);
	assert.equal(targetGateway.checked, true);
	assert.deepEqual(dispatched, ['change']);
});
