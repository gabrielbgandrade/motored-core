/** Exercises horizontal stories strip edge fade state on load, scroll, resize and dynamic re-render. */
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

function makeTrack({ scrollWidth = 500, clientWidth = 320, scrollLeft = 0 } = {}) {
	const listeners = new Map();
	const props = new Map();
	const attrs = new Map();
	return {
		scrollWidth,
		clientWidth,
		scrollLeft,
		isConnected: true,
		classList: makeClassList(),
		style: {
			setProperty: (k, v) => props.set(k, v),
			getPropertyValue: k => props.get(k) || '',
		},
		setAttribute: (k, v) => attrs.set(k, String(v)),
		getAttribute: k => attrs.get(k) ?? null,
		addEventListener(type, fn) {
			if (!listeners.has(type)) {
				listeners.set(type, []);
			}
			listeners.get(type).push(fn);
		},
		dispatchScroll() {
			for (const fn of listeners.get('scroll') || []) {
				fn();
			}
		},
	};
}

function runStories(initialTracks) {
	let tracks = [...initialTracks];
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
		matchMedia: () => ({ matches: false, addEventListener() {} }),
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
			if (selector === '[data-motored-stories-strip] .motored-stories-strip__track') {
				return tracks;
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
		setTracks(next) {
			tracks = [...next];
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

test('strip without horizontal overflow applies neither fade class', () => {
	const track = makeTrack({ scrollWidth: 320, clientWidth: 320, scrollLeft: 0 });
	runStories([track]);

	assert.equal(track.classList.contains('is-fade-left'), false);
	assert.equal(track.classList.contains('is-fade-right'), false);
	assert.equal(track.style.getPropertyValue('--_fade-l'), '0px');
	assert.equal(track.style.getPropertyValue('--_fade-r'), '0px');
});

test('strip fades only overflowing edges across start, middle and end scroll positions', () => {
	const track = makeTrack({ scrollWidth: 600, clientWidth: 320, scrollLeft: 0 });
	runStories([track]);

	// Start: left crisp, right fades.
	assert.equal(track.classList.contains('is-fade-left'), false);
	assert.equal(track.classList.contains('is-fade-right'), true);
	assert.equal(track.style.getPropertyValue('--_fade-l'), '0px');
	assert.equal(track.style.getPropertyValue('--_fade-r'), '48px');

	// Middle (e.g. partial scroll): both sides fade smoothly.
	track.scrollLeft = 20;
	track.dispatchScroll();
	assert.equal(track.classList.contains('is-fade-left'), true);
	assert.equal(track.classList.contains('is-fade-right'), true);
	assert.equal(track.style.getPropertyValue('--_fade-l'), '20px');
	assert.equal(track.style.getPropertyValue('--_fade-r'), '48px');

	// End: left fades, right crisp.
	track.scrollLeft = 280;
	track.dispatchScroll();
	assert.equal(track.classList.contains('is-fade-left'), true);
	assert.equal(track.classList.contains('is-fade-right'), false);
	assert.equal(track.style.getPropertyValue('--_fade-l'), '48px');
	assert.equal(track.style.getPropertyValue('--_fade-r'), '0px');
});

test('strip re-evaluates on resize and binds dynamically inserted UX Builder strips', () => {
	const track1 = makeTrack({ scrollWidth: 400, clientWidth: 400, scrollLeft: 0 });
	const env = runStories([track1]);
	assert.equal(track1.classList.contains('is-fade-right'), false);

	// Narrowing viewport creates overflow on right.
	track1.clientWidth = 300;
	env.resizeObservers[0].trigger();
	assert.equal(track1.classList.contains('is-fade-right'), true);

	// Dynamically swapped strip node (UX Builder live preview).
	const track2 = makeTrack({ scrollWidth: 500, clientWidth: 300, scrollLeft: 12 });
	env.setTracks([track2]);
	env.mutationObservers[0].triggerAdded({
		nodeType: 1,
		matches: sel => sel === '[data-motored-stories-strip]',
	});
	assert.equal(track2.classList.contains('is-fade-left'), true);
	assert.equal(track2.classList.contains('is-fade-right'), true);
	assert.equal(track2.style.getPropertyValue('--_fade-l'), '12px');
});
