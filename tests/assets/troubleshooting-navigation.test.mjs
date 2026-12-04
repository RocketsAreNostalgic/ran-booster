import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { createRepositoryNavigationBridge } from '../../scripts/ui-navigation.js';

const regionId = 'ran-booster-troubleshooting-diagnostics-region';
const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `The ${name} function must exist.`);
	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

// One Troubleshooting region: a tab strip with a current tab, the progress
// status and error alert slots, and the Diagnostics form.
function fixture() {
	const listeners = new Map();
	const attributes = new Map();
	const progress = { hidden: true };
	const error = {
		hidden: true,
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView() {},
	};
	const currentTab = {
		focus(options) {
			this.focusOptions = options;
		},
	};
	const strip = {};
	const region = {
		id: regionId,
		dispatchEvent() {},
		querySelector(selector) {
			if (selector === '.ran-booster-troubleshooting__tabs') {
				return strip;
			}
			if (selector.includes('task-progress')) {
				return progress;
			}
			if (selector.includes('task-error')) {
				return error;
			}
			if (
				selector ===
				'.ran-booster-troubleshooting__tabs [aria-current="page"]'
			) {
				return currentTab;
			}
			return null;
		},
		querySelectorAll() {
			return [];
		},
		setAttribute(name, value) {
			attributes.set(name, value);
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
	};
	const document = {
		addEventListener(name, handler) {
			listeners.set(name, [...(listeners.get(name) ?? []), handler]);
		},
		getElementById(id) {
			return id === regionId ? region : null;
		},
	};
	const emit = (name, event) =>
		(listeners.get(name) ?? []).forEach((handler) => handler(event));
	const tabLink = {
		closest: (selector) =>
			selector === '.ran-booster-troubleshooting__tabs' ? strip : null,
	};
	const form = { closest: () => null };
	return {
		attributes,
		currentTab,
		document,
		emit,
		error,
		form,
		listeners,
		progress,
		region,
		tabLink,
	};
}

function init(state, extra = {}) {
	const navigation = [];
	const windowListeners = new Map();
	const location = {
		href: `https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=installation`,
		reload() {
			this.reloads = (this.reloads ?? 0) + 1;
		},
	};
	const htmx = { config: {} };
	loadFunction('initProviderTaskNavigation', {
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.detail = options.detail;
			}
		},
		document: state.document,
		htmx,
		initProviderRepositoryFilter() {},
		window: {
			location,
			addEventListener: (name, fn) => windowListeners.set(name, fn),
			htmx: { process() {} },
			ranBoosterUI: {
				repositoryNavigation: {
					snapshot(region) {
						navigation.push(['snapshot', region]);
						return 'old-indicator';
					},
					transfer(region, previous) {
						navigation.push(['transfer', region, previous]);
					},
				},
			},
		},
		...extra,
	})();
	return { htmx, location, navigation, windowListeners };
}

function swap(state, elt) {
	const detail = {
		target: state.region,
		elt,
		requestConfig: { elt },
		shouldSwap: true,
		xhr: {},
	};
	state.emit('htmx:beforeRequest', { detail });
	const busy = state.attributes.get('aria-busy');
	const progressShown = !state.progress.hidden;
	state.emit('htmx:beforeSwap', { detail });
	state.emit('htmx:afterSwap', { detail: { ...detail, elt: state.region } });
	return { busy, progressShown };
}

test('a Troubleshooting tab swap hands the sliding indicator over and focuses the new tab', () => {
	const state = fixture();
	const { navigation } = init(state);
	const { busy, progressShown } = swap(state, state.tabLink);

	assert.equal(busy, 'true');
	assert.equal(progressShown, true);
	assert.deepEqual(navigation, [
		['snapshot', state.region],
		['transfer', state.region, 'old-indicator'],
	]);
	assert.equal(state.attributes.has('aria-busy'), false);
	assert.equal(state.progress.hidden, true);
	assert.deepEqual(state.currentTab.focusOptions, { preventScroll: true });
});

test('the Diagnostics form swap of the same region is not tab navigation', () => {
	const state = fixture();
	const { navigation } = init(state);
	const { busy, progressShown } = swap(state, state.form);

	assert.equal(busy, undefined);
	assert.equal(progressShown, false);
	assert.deepEqual(navigation, []);
	assert.equal(state.currentTab.focusOptions, undefined);
	state.emit('htmx:responseError', {
		detail: { target: state.region, elt: state.form, xhr: {} },
	});
	assert.equal(state.error.hidden, true);
});

test('a failed Troubleshooting tab request keeps the view and shows its alert', () => {
	const state = fixture();
	init(state);
	const detail = {
		target: state.region,
		requestConfig: { elt: state.tabLink },
		xhr: {},
	};
	state.emit('htmx:beforeRequest', { detail });
	state.emit('htmx:responseError', { detail });

	assert.equal(state.progress.hidden, true);
	assert.equal(state.error.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
});

test('Troubleshooting enables history-miss refresh and reloads Back to another view', () => {
	const state = fixture();
	const { htmx, location, windowListeners } = init(state);
	assert.equal(htmx.config.refreshOnHistoryMiss, true);

	swap(state, state.tabLink);
	location.href = location.href.replace(
		'panel=installation',
		'panel=activity'
	);
	windowListeners.get('popstate')({ state: null });
	assert.equal(location.reloads, 1);
});

test('modified clicks on a Troubleshooting tab keep the browser default', () => {
	const state = fixture();
	init(state);
	for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
		let stopped = false;
		state.emit('click', {
			[modifier]: true,
			target: {
				closest: (selector) =>
					selector ===
					'.ran-booster-troubleshooting__tabs a[href][hx-get]'
						? {}
						: null,
			},
			stopPropagation() {
				stopped = true;
			},
		});
		assert.equal(stopped, true, modifier);
	}
});

test('the shared bridge snapshots and transfers the Troubleshooting strip', () => {
	const roots = new Map();
	const bridge = createRepositoryNavigationBridge(roots);
	const calls = [];
	const track = (name) => ({
		isConnected: true,
		name,
	});
	const oldTrack = track('old');
	const newTrack = track('new');
	roots.set(oldTrack, {
		sectionNavigation: { snapshot: () => 'old-indicator' },
	});
	roots.set(newTrack, {
		sectionNavigation: {
			transfer: (previous) => calls.push(previous),
		},
	});
	const region = (host) => ({
		querySelector: (selector) =>
			selector
				.split(', ')
				.includes(
					'.ran-booster-troubleshooting__tabs > .ran-section-navigation'
				)
				? host
				: null,
	});

	assert.ok(
		bridge.selector
			.split(', ')
			.includes(
				'.ran-booster-repository-detail__tabs > .ran-section-navigation'
			)
	);
	// The provider task strip uses the same strip class but slides on its own.
	assert.ok(
		!bridge.selector
			.split(', ')
			.some((part) => part.startsWith('.ran-booster-provider-task-tabs'))
	);
	const previous = bridge.snapshot(region(oldTrack));
	bridge.transfer(region(newTrack), previous);
	assert.deepEqual(calls, ['old-indicator']);
});

test('Load older starts after a Troubleshooting swap and binds only once', () => {
	const documentListeners = new Map();
	let clickBindings = 0;
	let present = false;
	const loadOlder = {
		dataset: {},
		addEventListener(type) {
			if (type === 'click') {
				clickBindings += 1;
			}
		},
		getAttribute: () => null,
	};
	const root = {
		dataset: { ranBoosterActivityFilter: 'a'.repeat(64) },
		querySelector(selector) {
			return (
				{
					'[data-ran-booster-activity-list]': {},
					'[data-ran-booster-activity-load-older]': loadOlder,
				}[selector] ?? null
			);
		},
	};
	const region = { querySelector: () => null };
	const document = {
		readyState: 'complete',
		addEventListener(type, listener) {
			documentListeners.set(type, [
				...(documentListeners.get(type) ?? []),
				listener,
			]);
		},
		getElementById: () => null,
		querySelector(selector) {
			if (selector === '[data-ran-booster-activity]') {
				return present ? root : null;
			}
			return selector === `#${regionId}` ? region : null;
		},
		querySelectorAll: () => [],
	};
	const context = {
		URL,
		document,
		htmx: { ajax() {} },
		window: { location: new URL('https://example.test/') },
		wp: { i18n: { __: (text) => text } },
	};
	context.globalThis = context;
	vm.runInNewContext(source, context);
	assert.equal(clickBindings, 0);

	// Installation -> Activity: the swapped region now holds Activity.
	present = true;
	const afterSwap = () =>
		documentListeners
			.get('htmx:afterSwap')
			.forEach((listener) =>
				listener({ detail: { target: { id: regionId } } })
			);
	afterSwap();
	assert.equal(clickBindings, 1);
	assert.equal(loadOlder.dataset.ranBoosterActivityAppendBound, 'true');
	afterSwap();
	assert.equal(clickBindings, 1);
});
