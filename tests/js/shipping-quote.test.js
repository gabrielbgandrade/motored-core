const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');

test('a product quote starts empty, only shows confirmed pickup, and clears stale rates on errors and changes', async () => {
	const nodes = {}, calls = [], events = [];
	function node(key) {
		return nodes[key] ||= {
			classList: { add() {}, remove() {}, toggle() {} },
			getAttribute: name => name === 'data-product' ? '42' : '',
			querySelector: node, addEventListener(type, fn) { this[type] = fn; },
			focus() {}, showModal() { this.open = true; }
		};
	}
	const root = node('[data-motored-ship]');
	const doc = Object.assign(node('document'), {
		querySelectorAll: s => s === '[data-motored-ship]' ? [root] : [],
		querySelector: s => s === '[data-motored-ship]' || s === 'form.cart' ? node(s) : null,
		getElementById: node, cookie: '', dispatchEvent: e => events.push(e)
	});
	const form = node('.motored-ship__form'), dialog = node('.motored-loc-dialog__form');
	const pickup = node('[data-motored-ship-pickup]');
	form.elements = dialog.elements = { postcode: node('.motored-loc-dialog__postcode') };
	const cfg = { quote: '/quote', i18n: { invalid: 'Invalid', error: 'Error', loading: 'Loading' } };
	let timer;
	function fetch(url, args) {
		return new Promise((resolve, reject) => {
			calls.push({ url, data: args.body, respond: value => resolve({ json: () => value }), reject });
		});
	}
	vm.runInNewContext(fs.readFileSync('assets/js/shipping.js', 'utf8'), {
		window: { fetch, URLSearchParams, motoredShipCfg: cfg }, document: doc, URLSearchParams, fetch,
		setTimeout(fn) { timer = fn; }, clearTimeout() {},
		CustomEvent: function(name, { detail }) { this.name = name; this.detail = detail; }
	});
	assert.equal(calls.length, 0);
	assert.equal(pickup.hidden, true);
	const submit = (el, value) => { el.elements.postcode.value = value; el.submit({ preventDefault() {} }); };
	const settle = () => new Promise(resolve => setImmediate(resolve));
	submit(form, '1900');
	assert.equal(calls.length, 1);
	assert.equal(calls[0].data.get('postcode'), '1900');
	assert.equal(calls[0].data.get('include_zone'), '1');
	assert.equal(node('.motored-loc-dialog__quote').textContent, 'Loading');
	const quoted = { success: true, data: {
		zone: { postcode: '1900', state: 'B', deliveries: [], expires: Date.now() / 1000 + 60 },
		trigger: { label: 'Delivery' }, html: 'Rates', pickup: { name: 'Shop', price: 'Free' },
		quote: { options: [{ pickup: true }, { pickup: false }] }
	} };
	const qty = Object.assign(node('input[name="quantity"]'), { name: 'quantity', value: '2', closest: () => true });
	assert.equal(form.elements.postcode.readOnly, true);
	doc.input({ target: qty });
	calls.shift().respond(quoted);
	await settle();
	assert.equal(pickup.hidden, true);
	timer();
	assert.equal(calls[0].data.get('qty'), '2');
	assert.equal(calls[0].data.get('postcode'), '1900');
	calls[0].respond(quoted);
	await settle();
	assert.equal(pickup.hidden, false);
	assert.equal(node('.motored-ship__pickup-name').textContent, 'Shop');
	assert.equal(events.filter(e => e.name === 'motored:shipping').length, 1);
	node('motored-loc-dialog').open = false;
	qty.value = '3';
	doc.input({ target: qty });
	assert.equal(pickup.hidden, true);
	timer();
	assert.equal(calls[1].data.get('qty'), '3');
	qty.value = '4';
	doc.change({ target: qty });
	timer();
	calls[2].reject(new Error('offline'));
	calls[1].respond(quoted);
	await settle();
	assert.equal(pickup.hidden, true);
	assert.equal(node('.motored-ship__status').textContent, 'Error');
	submit(form, 'abc');
	calls[3].respond({ success: false, data: { message: 'Invalid' } });
	await settle();
	assert.equal(node('.motored-loc-dialog__error').textContent, 'Invalid');
	assert.equal(node('.motored-loc-dialog__ask').hidden, false);
	submit(dialog, '5000');
	qty.value = '5';
	doc.change({ target: qty });
	timer();
	assert.equal(calls[5].data.get('qty'), '5');
	assert.equal(calls[5].data.get('postcode'), '5000');
	assert.equal(calls[5].data.get('include_zone'), '1');
	calls[4].respond(quoted);
	calls[5].respond({ success: true, data: {
		zone: { postcode: '5000', state: 'X', deliveries: [] },
		trigger: { label: 'Delivery only' }, html: 'Delivery only', quote: { options: [{ pickup: false }] }
	} });
	await settle();
	assert.equal(pickup.hidden, true);
	assert.equal(form.elements.postcode.readOnly, false);
	assert.equal(node('.motored-ship__label').textContent, 'Delivery only');
});
