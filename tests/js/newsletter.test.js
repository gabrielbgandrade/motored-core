'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync(require.resolve('../../assets/js/newsletter.js'), 'utf8');

test('cached form stays idle, preserves input on errors and clears only on acceptance', async () => {
	const email = { value: 'test@example.invalid', validity: { valid: false }, focus() {} };
	const button = {};
	const feedback = {};
	const handlers = {};
	const form = {
		elements: { email },
		dataset: { error: 'temporary', invalid: 'invalid' },
		querySelector: selector => selector === 'button' ? button : feedback,
		addEventListener: (event, handler) => { handlers[event] = handler; },
	};
	let calls = 0;
	const submit = () => handlers.submit({ preventDefault() {} });
	vm.runInNewContext(script, {
		document: { querySelector: () => null, querySelectorAll: () => [form] },
		FormData: class {},
		fetch: async (_url, options) => {
			assert.equal(options.method, 'POST');
			assert.equal(options.cache, 'no-store');
			calls++;
			if (calls === 1) throw new Error('offline');
			return { ok: true, json: async () => ({ success: true, data: 'accepted' }) };
		},
	});
	await submit();
	assert.equal(feedback.textContent, 'invalid');
	assert.equal(calls, 0);
	email.validity.valid = true;
	await submit();
	assert.equal(feedback.textContent, 'temporary');
	assert.equal(email.value, 'test@example.invalid');
	const sending = submit();
	assert.equal(button.disabled, true);
	await submit();
	await sending;
	assert.equal(calls, 2);
	assert.equal(button.disabled, false);
	assert.equal(feedback.textContent, 'accepted');
	assert.equal(email.value, '');
});
