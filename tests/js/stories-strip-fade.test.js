/** Exercises horizontal stories card carousel overflow arrow states, step scrolling, resize and dynamic re-render. */
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/stories.js'), 'utf8');

function makeClassList(initial = []) {
	const set = new Set(initial);
	return {
		add: name => set.add(name),
		remove: name => set.delete(name),
		contains: name => set.has(name),
		toggle(name, force) {
			const next = typeof force === 'boolean' ? force : !set.has(name);
			if (next) {
				set.add(name);
			} else {
				set.delete(name);
			}
			return next;
		},
	};
}

function makeButton() {
	const listeners = new Map();
	return {
		hidden: true,
		disabled: true,
		addEventListener(type, fn) {
			if (!listeners.has(type)) {
				listeners.set(type, []);
			}
			listeners.get(type).push(fn);
		},
		click() {
			for (const fn of listeners.get('click') || []) {
				fn();
			}
		},
	};
}

function makeStrip({ scrollWidth = 1200, clientWidth = 640, scrollLeft = 0, itemWidth = 108, gap = 10, offsets = null } = {}) {
	const listeners = new Map();
	const attrs = new Map();
	const prevBtn = makeButton();
	const nextBtn = makeButton();
	const items = Array.isArray(offsets)
		? offsets.map(left => ({ hidden: false, offsetWidth: itemWidth, offsetLeft: left }))
		: [{ hidden: false, offsetWidth: itemWidth }];
	const scrollCalls = [];

	const track = {
		scrollWidth,
		clientWidth,
		scrollLeft,
		classList: makeClassList(),
		gap,
		querySelectorAll(sel) {
			if (sel === '.motored-stories-strip__item') {
				return items;
			}
			return [];
		},
		addEventListener(type, fn) {
			if (!listeners.has(type)) {
				listeners.set(type, []);
			}
			listeners.get(type).push(fn);
		},
		scrollTo(opts) {
			scrollCalls.push(opts);
			this.scrollLeft = opts.left;
			this.dispatchScroll();
		},
		dispatchScroll() {
			for (const fn of listeners.get('scroll') || []) {
				fn();
			}
		},
	};

	const strip = {
		isConnected: true,
		setAttribute: (k, v) => attrs.set(k, String(v)),
		getAttribute: k => attrs.get(k) ?? null,
		querySelector(sel) {
			if (sel === '.motored-stories-strip__track') {
				return track;
			}
			if (sel === '[data-motored-stories-strip-prev]') {
				return prevBtn;
			}
			if (sel === '[data-motored-stories-strip-next]') {
				return nextBtn;
			}
			return null;
		},
	};

	return { strip, track, prevBtn, nextBtn, scrollCalls };
}

function runStories(initialStrips, { reducedMotion = false } = {}) {
	let strips = [...initialStrips];
	const windowListeners = new Map();
	const resizeObservers = [];
	const mutationObservers = [];

	const windowObj = {
		addEventListener(type, fn) {
			if (!windowListeners.has(type)) {
				windowListeners.set(type, []);
			}
			windowListeners.get(type).push(fn);
		},
		matchMedia: query => ({
			matches: reducedMotion && query === '(prefers-reduced-motion: reduce)',
			addEventListener() {},
		}),
		getComputedStyle: el => ({ columnGap: `${el.gap ?? 16}px`, gap: `${el.gap ?? 16}px` }),
		pageYOffset: 0,
	};

	const dataEl = {
		textContent: JSON.stringify({ stories: [], i18n: {} }),
	};

	const documentObj = {
		body: { nodeType: 1 },
		getElementById: id => (id === 'motored-stories-data' ? dataEl : null),
		querySelector: () => null,
		querySelectorAll(selector) {
			if (selector === '[data-motored-stories-strip]') {
				return strips.map(entry => entry.strip);
			}
			return [];
		},
		addEventListener() {},
		dispatchEvent() {},
	};

	class ResizeObserverStub {
		constructor(cb) {
			this.cb = cb;
			this.targets = [];
			resizeObservers.push(this);
		}
		observe(target) {
			this.targets.push(target);
		}
		trigger() {
			this.cb();
		}
	}

	class MutationObserverStub {
		constructor(cb) {
			this.cb = cb;
			mutationObservers.push(this);
		}
		observe() {}
		triggerAdded(node) {
			this.cb([{ addedNodes: [node] }]);
		}
	}

	vm.runInNewContext(source, {
		window: windowObj,
		document: documentObj,
		localStorage: { getItem: () => null, setItem() {} },
		requestAnimationFrame: fn => {
			fn();
			return 1;
		},
		ResizeObserver: ResizeObserverStub,
		MutationObserver: MutationObserverStub,
		WeakSet,
		CustomEvent: function CustomEvent(name, opts) {
			return { type: name, detail: opts && opts.detail };
		},
		FormData: function FormData() {},
		XMLHttpRequest: function XMLHttpRequest() {},
		URL,
	});

	return {
		setStrips(next) {
			strips = [...next];
		},
		resizeObservers,
		mutationObservers,
		triggerWindowResize() {
			for (const fn of windowListeners.get('resize') || []) {
				fn();
			}
		},
	};
}

test('strip without horizontal overflow keeps both nav arrows hidden and disabled', () => {
	const entry = makeStrip({ scrollWidth: 896, clientWidth: 896, scrollLeft: 0 });
	runStories([entry]);

	assert.equal(entry.prevBtn.hidden, true);
	assert.equal(entry.prevBtn.disabled, true);
	assert.equal(entry.nextBtn.hidden, true);
	assert.equal(entry.nextBtn.disabled, true);
	assert.equal(entry.track.classList.contains('is-overflow-left'), false);
	assert.equal(entry.track.classList.contains('is-overflow-right'), false);
});

test('overflowing strip toggles prev/next arrows cleanly across start, middle and end positions', () => {
	const entry = makeStrip({ scrollWidth: 1500, clientWidth: 640, scrollLeft: 0 });
	runStories([entry]);

	// Start: prev hidden, next visible.
	assert.equal(entry.prevBtn.hidden, true);
	assert.equal(entry.prevBtn.disabled, true);
	assert.equal(entry.nextBtn.hidden, false);
	assert.equal(entry.nextBtn.disabled, false);

	// Click next: shifts by itemWidth (108) + gap (10) = 118.
	entry.nextBtn.click();
	assert.equal(entry.track.scrollLeft, 118);
	assert.equal(entry.scrollCalls[0].behavior, 'smooth');
	assert.equal(entry.prevBtn.hidden, false);
	assert.equal(entry.prevBtn.disabled, false);
	assert.equal(entry.nextBtn.hidden, false);

	// Near end: snaps directly to maxScroll (1500 - 640 = 860) and hides next.
	entry.track.scrollLeft = 760;
	entry.track.dispatchScroll();
	entry.nextBtn.click();
	assert.equal(entry.track.scrollLeft, 860);
	assert.equal(entry.prevBtn.hidden, false);
	assert.equal(entry.nextBtn.hidden, true);
	assert.equal(entry.nextBtn.disabled, true);

	// Near start: clicking prev snaps cleanly back to 0 and hides prev.
	entry.track.scrollLeft = 120;
	entry.track.dispatchScroll();
	entry.prevBtn.click();
	assert.equal(entry.track.scrollLeft, 0);
	assert.equal(entry.prevBtn.hidden, true);
	assert.equal(entry.nextBtn.hidden, false);
});

test('carousel respects reduced motion and binds dynamically inserted UX Builder strips', () => {
	const entry1 = makeStrip({ scrollWidth: 900, clientWidth: 900, scrollLeft: 0 });
	const env = runStories([entry1], { reducedMotion: true });
	assert.equal(entry1.nextBtn.hidden, true);

	// Narrowing viewport creates overflow on right.
	entry1.track.clientWidth = 500;
	env.resizeObservers[0].trigger();
	assert.equal(entry1.nextBtn.hidden, false);
	entry1.nextBtn.click();
	assert.equal(entry1.scrollCalls[0].behavior, 'auto');

	// Dynamically swapped strip node (UX Builder live preview).
	const entry2 = makeStrip({ scrollWidth: 1200, clientWidth: 600, scrollLeft: 120 });
	env.setStrips([entry2]);
	env.mutationObservers[0].triggerAdded({
		nodeType: 1,
		matches: sel => sel === '[data-motored-stories-strip]',
	});
	assert.equal(entry2.prevBtn.hidden, false);
	assert.equal(entry2.nextBtn.hidden, false);
});

test('4-card mobile sequence steps cleanly by exact Facebook app 9:16 card offsets forward and back to 0', () => {
	const entry = makeStrip({
		scrollWidth: 428,
		clientWidth: 343,
		scrollLeft: 0,
		itemWidth: 101,
		gap: 8,
		offsets: [0, 109, 218, 327],
	});
	runStories([entry]);

	// Start: 0 -> prev hidden, next visible.
	assert.equal(entry.prevBtn.hidden, true);
	assert.equal(entry.nextBtn.hidden, false);

	// 0 -> 85 (maxScroll = 428 - 343)
	entry.nextBtn.click();
	assert.equal(entry.track.scrollLeft, 85);
	assert.equal(entry.prevBtn.hidden, false);
	assert.equal(entry.nextBtn.hidden, true);

	// 85 -> 0 (Card 0)
	entry.prevBtn.click();
	assert.equal(entry.track.scrollLeft, 0);
	assert.equal(entry.prevBtn.hidden, true);
	assert.equal(entry.nextBtn.hidden, false);
});
