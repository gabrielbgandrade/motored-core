/** Executes the loop badge renderer with a minimal DOM to verify positive-only output and stale clearing. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/compat-garage.js'), 'utf8');
const start = source.indexOf('function drawLoopBadge(');
const end = source.indexOf('\n\tfunction bikeIcon()', start);
const renderer = vm.runInNewContext('(' + source.slice(start, end) + ')', {
	BADGE: 'motored-compat-badge',
	t: { compatLoop: 'Compatible with %s' },
	el: (tag, className, text) => ({ tag, className, text, attrs: {}, children: [], setAttribute(k, v) { this.attrs[k] = v; }, appendChild(n) { this.children.push(n); }, remove() { if (this.parentNode) this.parentNode.children = this.parentNode.children.filter(node => node !== this); } }),
	ev: fit => ({ ok: fit.ok, ps: ['front'], m: 'oem', w: false, fr: '' }),
	fmt: (s, v) => String(s).replace('%s', v),
	positionText: () => 'Front',
	detailText: () => 'Front details',
	bikeIcon: () => ({ className: 'bike-icon' }),
	cleanStyle: style => (style === 'trail' ? 'trail' : 'sport'),
});

function box() {
	const result = {
		children: [],
		querySelector(selector) { return this.children.find(node => node.className.includes(selector.slice(1))) || null; },
		appendChild(node) { this.children.push(node); node.parentNode = this; },
		insertBefore(node) { this.children.push(node); node.parentNode = this; },
	};
	return result;
}

function marker(fit, slot) {
	const holder = box();
	const card = { querySelector: selector => selector === '[data-motored-fit-slot]' ? slot : null };
	return { marker: { parentNode: holder, nextSibling: null, closest: () => card }, holder };
}

const profile = { label: 'Test Moto', style: 'trail' };
const slot = box();
const slotCase = marker({}, slot);
renderer(slotCase.marker, { ok: true }, profile);
assert.equal(slot.children.length, 1, 'a fitting product gets one slot badge');
assert.match(slot.children[0].className, /--ok/);
assert.equal(slot.children[0].attrs['data-bike-style'], 'trail', 'the slot badge carries the active bike style for the theme icon');
renderer(slotCase.marker, { ok: false }, profile);
assert.equal(slot.children.length, 0, 'a later non-fit removes the existing slot positive');
renderer(slotCase.marker, { ok: true }, null);
assert.equal(slot.children.length, 0, 'a missing active profile leaves the slot empty');

const cardCase = marker({}, null);
renderer(cardCase.marker, { ok: true }, profile);
assert.equal(cardCase.holder.children.length, 1, 'a fitting product gets one fallback badge');
assert.match(cardCase.holder.children[0].className, /--ok/);
renderer(cardCase.marker, { ok: false }, profile);
assert.equal(cardCase.holder.children.length, 0, 'initial non-fit produces no fallback badge');
assert.doesNotMatch(cardCase.holder.children.map(node => node.className).join(' '), /--no/);

const kitRenderer = vm.runInNewContext('(' + source.slice(start, end) + ')', {
	BADGE: 'motored-compat-badge',
	t: { compatLoop: 'Compatible with %s', kit: 'Complete kit' },
	el: (tag, className, text) => ({ tag, className, text, attrs: {}, children: [], setAttribute(k, v) { this.attrs[k] = v; }, appendChild(n) { this.children.push(n); }, remove() { if (this.parentNode) this.parentNode.children = this.parentNode.children.filter(node => node !== this); } }),
	ev: () => ({ ok: true, ps: ['kit'], m: 'oem', w: false, fr: '' }),
	fmt: (s, v) => String(s).replace('%s', v),
	positionText: () => 'Complete kit',
	detailText: () => 'Kit details',
	bikeIcon: () => ({ className: 'bike-icon' }),
	cleanStyle: () => 'sport',
});
const kitSlot = box();
kitRenderer(marker({}, kitSlot).marker, { ok: true }, { label: 'Test Moto', style: 'sport' });
assert.equal(kitSlot.children[0].attrs['aria-label'], 'Compatible with Test Moto', 'a kit card does not repeat Complete kit under a kit title');
assert.equal(kitSlot.children[0].children.find(node => node.className.endsWith('__tip')).text, 'Compatible with Test Moto');

console.log('Loop badge renderer behavior passed for slot and fallback cards.');

// The catalog filter follows the rendered grid, not the previous account/guest selection.
let bar = null;
const catalogProfile = vm.runInNewContext('(' + source.slice(
	source.indexOf('function catalogProfile('), source.indexOf('\n\tfunction draw()', source.indexOf('function catalogProfile('))
) + ')', { D: { querySelector: sel => sel === '.motored-compat-bar' ? bar : null } });
assert.equal(catalogProfile(profile), profile);
bar = { dataset: { moto: 'other', fitProfile: JSON.stringify({ slug: 'other', label: 'Filtered' }) } };
assert.equal(catalogProfile(profile).label, 'Filtered');
assert.equal(catalogProfile(null).label, 'Filtered');
bar.dataset.moto = 'stale';
assert.equal(catalogProfile(profile), null);
bar.dataset = {};
assert.equal(catalogProfile(profile), null);
bar = null;
assert.equal(catalogProfile(profile), profile);


// Compact garage CTA follows the current catalog's kit intent while retaining the standard markup.
const mounts = [];
function ctaNode(tag, className, text) {
	const node = { tag, className, children: [], dataset: {}, attrs: {}, hidden: false, _text: text || '' };
	Object.defineProperty(node, 'textContent', {
		get: () => node._text + node.children.map(child => child.textContent || '').join(''),
		set: value => { node._text = value; node.children = []; }
	});
	node.appendChild = child => node.children.push(child);
	node.setAttribute = (k, v) => { node.attrs[k] = v; };
	node.removeAttribute = k => { delete node.attrs[k]; };
	node.addEventListener = () => {};
	return node;
}
const ctaRenderer = vm.runInNewContext('(' + source.slice(source.indexOf('function drawCta('),
	source.indexOf('function drawBarSwitch(', source.indexOf('function drawCta('))).trim() + ')', {
	D: { querySelectorAll: () => mounts, createTextNode: text => ({ textContent: text }) },
	c: { garageCta: true },
	t: { ctaLead: 'Your motorcycle · %s', ctaLink: 'View compatible tires', ctaLinkKit: 'View compatible kits',
		ctaTiresForBike: 'View tires for %s', ctaKitsForBike: 'View kits for %s' },
	el: ctaNode, fmt: (tpl, v) => tpl.replace('%s', v), cleanStyle: () => 'sport',
	shopUrl: () => 'https://test.invalid/catalogo/',
	urlWithMoto: (slug, pos, from) => from + '?moto=' + slug + (pos ? '&pos=' + pos : ''),
});
const compactCta = ctaNode('div', 'motored-garage-cta'); compactCta.dataset = { compact: '1', catalogPosition: 'kit' };
const standardCta = ctaNode('div', 'motored-garage-cta'); mounts.push(compactCta, standardCta);
const saved = { active: 'bike', profiles: { bike: { slug: 'bike', label: 'Test Moto', style: 'sport' } } };
ctaRenderer(saved);
assert.equal(compactCta.children.length, 1);
assert.equal(compactCta.children[0].textContent, 'View kits for Test Moto');
assert.equal(compactCta.children[0].href, 'https://test.invalid/catalogo/?moto=bike&pos=kit');
assert.equal(standardCta.children.length, 2);
assert.equal(standardCta.children[1].href, 'https://test.invalid/catalogo/?moto=bike');
ctaRenderer({ active: '', profiles: {} });
assert.equal(compactCta.hidden, true);
assert.equal(compactCta.children.length, 0);
