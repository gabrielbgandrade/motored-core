const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');

test('a product quote starts empty, quotes inline with confirmed options, clears stale rates on errors/changes, and supports Cambiar', async () => {
	const nodes = {}, calls = [], events = [];
	function node(key) {
		if (!nodes[key]) {
			const classes = new Set();
			nodes[key] = {
				hidden: false,
				innerHTML: '',
				textContent: '',
				classList: {
					add(...c) { c.forEach(x => classes.add(x)); },
					remove(...c) { c.forEach(x => classes.delete(x)); },
					toggle(c, on) { const v = on === undefined ? !classes.has(c) : !!on; if (v) classes.add(c); else classes.delete(c); return v; },
					contains(c) { return classes.has(c); }
				},
				getAttribute: name => name === 'data-product' ? '42' : '',
				querySelector: node, addEventListener(type, fn) { this[type] = fn; },
				focus() { this.focused = true; }, select() {}, showModal() { this.open = true; }
			};
		}
		return nodes[key];
	}
	const root = node('[data-motored-ship]');
	const doc = Object.assign(node('document'), {
		querySelectorAll: s => s === '[data-motored-ship]' ? [root] : [],
		querySelector: s => s === '[data-motored-ship]' || s === 'form.cart' ? node(s) : null,
		getElementById: node, cookie: '', dispatchEvent: e => events.push(e)
	});
	const form = node('.motored-ship__form'), dialog = node('.motored-loc-dialog__form');
	const pickup = node('[data-motored-ship-pickup]');
	const results = node('[data-motored-ship-results]');
	const status = node('.motored-ship__status');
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
	assert.equal(results.hidden, true);
	const submit = (el, value) => { el.elements.postcode.value = value; el.submit({ preventDefault() {} }); };
	const settle = () => new Promise(resolve => setImmediate(resolve));

	// Inline product form quotes directly inside the card without opening the modal.
	submit(form, '1900');
	assert.equal(calls.length, 1);
	assert.equal(calls[0].data.get('postcode'), '1900');
	assert.equal(calls[0].data.get('include_zone'), '1');
	assert.equal(status.textContent, 'Loading');
	assert.equal(node('motored-loc-dialog').open, undefined);

	const quoted = { success: true, data: {
		zone: { postcode: '1900', state: 'B', deliveries: [], expires: Date.now() / 1000 + 60 },
		trigger: { label: 'Delivery' }, html: '<ul><li>Envío Flex</li><li>Retiro en local</li></ul>',
		pickup: { name: 'Shop', price: 'Free' },
		quote: { options: [{ pickup: true }, { pickup: false }] }
	} };

	// Quantity change mid-flight discards stale response and requotes with new qty.
	const qty = Object.assign(node('input[name="quantity"]'), { name: 'quantity', value: '2', closest: () => true });
	assert.equal(form.elements.postcode.readOnly, true);
	doc.input({ target: qty });
	calls.shift().respond(quoted);
	await settle();
	assert.equal(results.hidden, true);
	assert.equal(pickup.hidden, true);
	timer();
	assert.equal(calls[0].data.get('qty'), '2');
	assert.equal(calls[0].data.get('postcode'), '1900');
	calls[0].respond(quoted);
	await settle();
	assert.equal(results.hidden, false);
	assert.equal(results.innerHTML, quoted.data.html);
	assert.equal(form.hidden, true);
	assert.equal(node('.motored-ship__trigger').hidden, true);
	assert.equal(pickup.hidden, true, 'pickup stays hidden when inline results already show it');
	assert.equal(events.filter(e => e.name === 'motored:shipping').length, 1);

	// Clicking Cambiar inside the inline results switches back to the postcode form without letting qty blur hijack it.
	const changeBtn = { closest: sel => sel === '[data-motored-location-change]' ? changeBtn : (sel === '[data-motored-ship]' ? root : null) };
	doc.click({ target: changeBtn, preventDefault() {} });
	assert.equal(results.hidden, true);
	assert.equal(form.hidden, false);
	assert.equal(form.elements.postcode.value, '1900');
	doc.change({ target: qty });
	assert.equal(form.hidden, false, 'qty blur while editing postcode keeps form open');

	// Submit again, then test quantity change + network error clears stale rates and shows error status.
	submit(form, '1900');
	calls[1].respond(quoted);
	await settle();
	assert.equal(results.hidden, false);
	qty.value = '3';
	doc.input({ target: qty });
	assert.equal(results.hidden, true);
	timer();
	assert.equal(calls[2].data.get('qty'), '3');
	qty.value = '4';
	doc.change({ target: qty });
	timer();
	calls[3].reject(new Error('offline'));
	calls[2].respond(quoted);
	await settle();
	assert.equal(results.hidden, true);
	assert.equal(status.textContent, 'Error');

	// Invalid postcode stays inline on the form and displays validation message.
	submit(form, 'abc');
	calls[4].respond({ success: false, data: { message: 'Invalid' } });
	await settle();
	assert.equal(status.textContent, 'Invalid');
	assert.equal(form.hidden, false);
	assert.equal(results.hidden, true);

	// Valid postcode 5000 updates inline results cleanly.
	submit(form, '5000');
	qty.value = '5';
	doc.change({ target: qty });
	timer();
	assert.equal(calls[6].data.get('qty'), '5');
	assert.equal(calls[6].data.get('postcode'), '5000');
	assert.equal(calls[6].data.get('include_zone'), '1');
	calls[5].respond(quoted);
	calls[6].respond({ success: true, data: {
		zone: { postcode: '5000', state: 'X', deliveries: [] },
		trigger: { label: 'Delivery only' }, html: '<ul><li>Correo Argentino</li></ul>',
		quote: { options: [{ pickup: false }] }
	} });
	await settle();
	assert.equal(results.hidden, false);
	assert.equal(results.innerHTML, '<ul><li>Correo Argentino</li></ul>');
	assert.equal(pickup.hidden, true);
	assert.equal(form.elements.postcode.readOnly, false);
	assert.equal(node('.motored-ship__label').textContent, 'Delivery only');
});
