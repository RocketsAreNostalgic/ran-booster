// Unit tests for shared window.ranBoosterUiMount, window.ranBoosterDisclosure,
// and receiver-tabs lifecycle in ran-booster-cards.js + ran-booster.js.
import assert from 'node:assert/strict';
import test from 'node:test';
import { FakeElement, makeEl, readAsset, runAsset } from './helpers.mjs';

const cardsSource = readAsset('ran-booster-cards.js');
const mainSource = readAsset('ran-booster.js');

function makeElementApi(throwOnRender = false) {
	const state = { rendered: [], unmounts: 0 };
	state.api = {
		createElement: (type, props, ...c) => ({
			type,
			props,
			children: c.flat(),
		}),
		createRoot: () => ({
			render(tree) {
				if (throwOnRender) {
					throw new Error('render failed');
				}
				state.rendered.push(tree);
			},
			unmount: () => (state.unmounts += 1),
		}),
		flushSync: (fn) => fn(),
	};
	return state;
}

function bootCards({
	ui = {},
	element = makeElementApi().api,
	doc,
	microtasks,
} = {}) {
	const d =
		doc ||
		makeEl({
			readyState: 'complete',
			body: makeEl(),
			createElement: (t) => new FakeElement(t),
			querySelectorAll: () => [],
		});
	const win = {
		addEventListener() {},
		ranBoosterUI: ui,
		wp: {
			domReady: (fn) => fn(),
			i18n: { __: (s) => s, _nx: (s) => s, sprintf: (s) => s },
			element,
		},
	};
	const qm = microtasks ? (fn) => microtasks.push(fn) : queueMicrotask;
	runAsset(cardsSource, {
		doc: d,
		win,
		globals: { Map, queueMicrotask: qm, setTimeout() {} },
	});
	return { doc: d, win };
}

test('ranBoosterUiMount.resolve, mount error cleanup, and slot move-without-cloning', () => {
	const elStub = makeElementApi(true);
	const { win } = bootCards({
		element: elStub.api,
		ui: {
			version: '0.26.0',
			Tabs: { Root: 'R', List: 'L', Tab: 'T', Panel: 'P' },
			Popover: { Root: 'R', Trigger: 'Tr' },
		},
	});
	const bridge = win.ranBoosterUiMount;
	assert.ok(bridge.resolve('Tabs', ['Root', 'List', 'Tab', 'Panel']));
	assert.equal(bridge.resolve('Popover', ['Root', 'Popup']), null);
	assert.equal(bridge.resolve('Tabs', ['Root'], true), null);

	win.wp.element.useState = () => [false, () => {}];
	win.wp.element.useEffect = () => {};
	assert.ok(bridge.resolve('Tabs', ['Root'], true));
	win.ranBoosterUI.version = '0.25.0';
	assert.equal(bridge.resolve('Tabs', ['Root']), null);

	assert.throws(() => bridge.mount(makeEl(), { type: 'X' }), /render failed/);
	assert.equal(elStub.unmounts, 1);

	const [parentA, parentB, child] = [makeEl(), makeEl(), makeEl()];
	parentA.appendChild(child);
	bridge.slot(child)(parentB);
	assert.equal(child.parentNode, parentB);
	assert.equal(parentA.children.length, 0);
});

test('ranBoosterUiMount.observe handles mount, htmx cleanup, historySave, and onUnmounted', () => {
	const mounted = new Map();
	const teardowns = [];
	const unmountedFallback = [];
	const microtasks = [];
	const target = new FakeElement('div', {}, { 'data-demo': '' });
	const body = new FakeElement('body');
	body.appendChild(target);
	const doc = new FakeElement('document', {
		readyState: 'complete',
		body,
		querySelectorAll: (s) => (s === '[data-demo]' ? [target] : []),
	});
	const { win } = bootCards({
		doc,
		microtasks,
		ui: { version: '0.26.0', Demo: { Root: 'R' } },
	});
	let available = false;
	win.ranBoosterUiMount.observe({
		selector: '[data-demo]',
		maps: [mounted],
		resolve: () => (available ? { ok: true } : null),
		mount: (el) => (mounted.set(el, true), true),
		teardown: (el) => (mounted.delete(el), teardowns.push(el)),
		onUnmounted: (el) => unmountedFallback.push(el),
		historySave: true,
		immediate: true,
	});
	assert.deepEqual(unmountedFallback, [target]);
	assert.equal(mounted.size, 0);
	available = true;
	doc.fire('ran-booster:ui-ready');
	assert.equal(mounted.get(target), true);
	doc.fire('htmx:beforeHistorySave');
	assert.deepEqual([mounted.size, teardowns.length], [0, 1]);
	while (microtasks.length) {
		microtasks.shift()();
	}
	assert.equal(mounted.get(target), true);
	doc.fire('htmx:beforeCleanupElement', { detail: { elt: body } });
	assert.deepEqual([mounted.size, teardowns.length], [0, 2]);
});

test('ranBoosterDisclosure queries and toggles native details, mounted triggers, and nested descendants', () => {
	const { win } = bootCards();
	const d = win.ranBoosterDisclosure;
	const matchers = {
		'[data-ran-booster-ui-disclosure]': (n) =>
			n.hasAttribute('data-ran-booster-ui-disclosure'),
		'[role="button"][aria-expanded], button[aria-expanded]': (n) =>
			(n.getAttribute('role') === 'button' || n.tagName === 'BUTTON') &&
			n.hasAttribute('aria-expanded'),
	};
	const el = (tag, attrs = {}, extra = {}) =>
		new FakeElement(tag, { matchers, ...extra }, attrs);

	const host = el('div', { 'data-ran-booster-ui-disclosure': 'settings' });
	const details = el('details', {
		'data-ran-booster-ui-disclosure-fallback': '',
	});
	const innerInput = el('input');
	details.appendChild(innerInput);
	host.appendChild(details);
	assert.equal(d.isOpen(host), false);
	assert.equal(d.setOpen(innerInput, true), true);
	assert.deepEqual([details.open, d.isOpen(host)], [true, true]);
	assert.equal(d.setOpen(host, false), true);
	assert.equal(details.open, false);

	let clicks = 0;
	const trigger = el(
		'div',
		{ role: 'button', 'aria-expanded': 'false' },
		{
			click() {
				clicks += 1;
				const next =
					this.getAttribute('aria-expanded') === 'true'
						? 'false'
						: 'true';
				this.setAttribute('aria-expanded', next);
			},
		}
	);
	const mountedHost = el('div', {
		'data-ran-booster-ui-disclosure': 'outer',
	});
	const nestedHost = el('div', {
		'data-ran-booster-ui-disclosure': 'inner',
	});
	nestedHost.appendChild(
		el('div', { role: 'button', 'aria-expanded': 'true' })
	);
	mountedHost.append(nestedHost, trigger);
	assert.equal(d.isOpen(mountedHost), false);
	assert.equal(d.setOpen(mountedHost, true), true);
	assert.equal(d.setOpen(mountedHost, true), true);
	assert.deepEqual([clicks, d.isOpen(mountedHost)], [1, true]);
});

test('initReceiverTabs mounts via ranBoosterUiMount and restores panels on htmx:beforeCleanupElement', () => {
	const matchers = {
		'[data-ran-booster-receiver-tabs]': (n) =>
			n.hasAttribute('data-ran-booster-receiver-tabs'),
		':scope > [data-ran-booster-receiver-panel]': (n) =>
			n.hasAttribute('data-ran-booster-receiver-panel'),
	};
	const body = new FakeElement('body', { matchers });
	const doc = new FakeElement('document', {
		matchers,
		readyState: 'complete',
		body,
		activeElement: body,
		createElement: (tag) => new FakeElement(tag, { ownerDocument: doc }),
		querySelector: (s) => body.querySelector(s),
		querySelectorAll: (s) => body.querySelectorAll(s),
		getElementById: () => null,
	});
	const mk = (attrs, extra = {}) =>
		new FakeElement(
			'div',
			{ matchers, ownerDocument: doc, ...extra },
			attrs
		);
	const container = mk(
		{
			'data-ran-booster-receiver-tabs': '',
			'data-ran-booster-receiver-tabs-label': 'Setup',
		},
		{
			before(n) {
				const idx = this.parentElement.children.indexOf(this);
				this.parentElement.children.splice(idx, 0, n);
				n.parentElement = this.parentElement;
			},
		}
	);
	const panelA = mk({
		'data-ran-booster-receiver-panel': 'auto',
		'data-ran-booster-receiver-panel-label': 'Auto',
	});
	const panelB = mk({
		'data-ran-booster-receiver-panel': 'manual',
		'data-ran-booster-receiver-panel-label': 'Manual',
		class: 'hide-if-js',
	});
	container.append(panelA, panelB);
	body.appendChild(container);

	const elStub = makeElementApi();
	const { win } = bootCards({
		doc,
		element: elStub.api,
		ui: {
			version: '0.26.0',
			Tabs: { Root: 'R', List: 'L', Tab: 'T', Panel: 'P' },
		},
	});
	runAsset(mainSource, {
		doc,
		win,
		globals: { Map, Set, WeakSet, queueMicrotask },
	});
	assert.equal(elStub.rendered.length, 1);
	assert.equal(container.hidden, true);
	assert.equal(panelB.classList.contains('hide-if-js'), false);
	doc.fire('htmx:beforeCleanupElement', { detail: { elt: body } });
	assert.equal(elStub.unmounts, 1);
	assert.equal(container.hidden, false);
	assert.equal(panelB.classList.contains('hide-if-js'), true);
	assert.deepEqual(container.children, [panelA, panelB]);
});
