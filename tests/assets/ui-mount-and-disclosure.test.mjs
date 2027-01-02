// Unit tests for shared window.ranBoosterUiMount, window.ranBoosterDisclosure,
// and receiver-tabs lifecycle in ran-booster-cards.js + ran-booster-section-tabs.js.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	FakeElement,
	makeEl,
	readAsset,
	runAsset,
	TestCustomEvent,
} from './helpers.mjs';

const cardsSource = readAsset('ran-booster-cards.js');
const mainSource = readAsset('ran-booster-section-tabs.js');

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
		globals: {
			Map,
			Event: TestCustomEvent,
			CustomEvent: TestCustomEvent,
			queueMicrotask: qm,
			setTimeout() {},
		},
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

test('ranBoosterUiMount.match returns scope and matching descendants as pure one-way array', () => {
	const { win } = bootCards();
	const bridge = win.ranBoosterUiMount;
	assert.equal('observe' in bridge, false);

	const matchers = { '[data-demo]': (n) => n.hasAttribute('data-demo') };
	const root = new FakeElement('div', { matchers }, { 'data-demo': 'root' });
	const child = new FakeElement(
		'div',
		{ matchers },
		{ 'data-demo': 'child' }
	);
	root.appendChild(child);

	assert.deepEqual([...bridge.match(root, '[data-demo]')], [root, child]);
	assert.equal(bridge.match(null, '[data-demo]').length, 0);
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

	// Disabled disclosure refuses setOpen(el, true) while still allowing close.
	const disabledHost = el('div', {
		'data-ran-booster-ui-disclosure': 'switch-blocked',
		'data-ran-booster-disclosure-disabled': 'true',
	});
	const disabledDetails = el('details', {
		'data-ran-booster-ui-disclosure-fallback': '',
	});
	disabledHost.appendChild(disabledDetails);
	assert.equal(d.setOpen(disabledHost, true), false);
	assert.equal(disabledDetails.open, false);
	disabledDetails.open = true;
	assert.equal(d.setOpen(disabledHost, false), true);
	assert.equal(disabledDetails.open, false);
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

function bootMountedSwitch(onChange = null) {
	const matchers = {
		'.ran-booster-admin': (n) => n.classList.contains('ran-booster-admin'),
		form: (n) => n.tagName === 'FORM',
		'input[role="switch"]': (n) =>
			n.tagName === 'INPUT' && n.getAttribute('role') === 'switch',
		'button[role="switch"]': (n) =>
			n.tagName === 'BUTTON' && n.getAttribute('role') === 'switch',
		'input[name]': (n) => n.tagName === 'INPUT' && n.hasAttribute('name'),
		':active': () => false,
	};
	for (const [sel, attr] of [
		['[data-ran-booster-ui-switch]', 'data-ran-booster-ui-switch'],
		[
			':scope > [data-ran-booster-ui-switch-fallback]',
			'data-ran-booster-ui-switch-fallback',
		],
		[
			':scope > [data-ran-booster-ui-switch-mount]',
			'data-ran-booster-ui-switch-mount',
		],
		[
			':scope > .ran-booster-settings__switch-control[aria-hidden="true"]',
			'aria-hidden',
		],
	]) {
		matchers[sel] = (n) => n.hasAttribute(attr);
	}
	const body = new FakeElement('body', { matchers });
	const byId = new Map();
	const doc = new FakeElement('document', {
		matchers,
		readyState: 'complete',
		body,
		activeElement: body,
		createElement: (t) => mk(t),
		querySelector: (s) => body.querySelector(s),
		querySelectorAll: (s) => body.querySelectorAll(s),
		getElementById: (id) => byId.get(id) ?? null,
	});
	const mk = (t, p = {}, a = {}) =>
		new FakeElement(t, { matchers, ownerDocument: doc, ...p }, a);
	const form = body
		.appendChild(mk('div', {}, { class: 'ran-booster-admin' }))
		.appendChild(mk('form'));
	const id = 'ran-booster-release-channel-plugin';
	const lbl = form.appendChild(
		mk('label', { id: `${id}-label`, htmlFor: id })
	);
	const host = form.appendChild(
		mk('span', {}, { 'data-ran-booster-ui-switch': 'release-channel' })
	);
	const fb = host.appendChild(
		mk('span', {}, { 'data-ran-booster-ui-switch-fallback': '' })
	);
	const input = fb.appendChild(
		mk(
			'input',
			{
				id,
				type: 'checkbox',
				name: 'release_channel',
				form,
				dispatchEvent(ev) {
					this.events.push(ev);
					ev.target = this;
					this.fire(ev.type, ev);
					return ev.bubbles ? (doc.fire(ev.type, ev), true) : true;
				},
			},
			{ role: 'switch', 'aria-labelledby': lbl.id }
		)
	);
	byId.set(lbl.id, lbl).set(id, input);
	fb.appendChild(mk('span', {}, { 'aria-hidden': 'true' }));
	host.appendChild(
		mk('span', {}, { 'data-ran-booster-ui-switch-mount': '' })
	);
	const renders = [];
	const button = mk(
		'button',
		{ id: `${id}-ui`, type: 'button' },
		{ role: 'switch', 'aria-checked': 'false' }
	);
	const microtasks = [];
	bootCards({
		doc,
		microtasks,
		ui: { version: '0.26.0', Switch: 'Switch' },
		element: {
			Component: class {},
			createElement: (type, props, ...c) => ({
				type,
				props,
				children: c.flat(),
			}),
			createRoot: (container) => ({
				render(tree) {
					const p = tree.children[0].props;
					renders.push(p);
					button.id = p.id;
					button.disabled = Boolean(p.disabled);
					button.setAttribute(
						'aria-checked',
						String(Boolean(p.checked))
					);
					if (button.parentElement !== container) {
						container.appendChild(button);
					}
				},
				unmount() {},
			}),
			flushSync: (fn) => fn(),
		},
	});
	while (microtasks.length) {
		microtasks.shift()();
	}
	if (onChange) {
		doc.addEventListener('change', onChange);
	}
	return {
		doc,
		input,
		button,
		toggle: (checked) => renders.at(-1).onCheckedChange(checked),
		state: () => [
			renders.length,
			button.getAttribute('aria-checked'),
			button.disabled,
		],
	};
}

test('mountSwitch syncs controlled Switch on change, deduplicates renders, and honors listener reverts/locks', () => {
	const env = bootMountedSwitch();
	env.doc.activeElement = env.button;
	env.toggle(true);
	assert.deepEqual(env.state(), [2, 'true', false]);
	assert.equal(env.input.checked, true);
	assert.equal(env.doc.activeElement, env.button);
	env.toggle(false);
	assert.deepEqual(env.state(), [3, 'false', false]);
	assert.equal(env.input.checked, false);

	const emitUpdate = (e) =>
		e.target.dispatchEvent(
			new TestCustomEvent('ran-booster:ui-switch-update', {
				bubbles: true,
			})
		);
	for (const [onChange, expected] of [
		[emitUpdate, [2, 'true', false]],
		[(e) => (e.target.checked = false), [1, 'false', false]],
		[
			(e) => ((e.target.checked = false), (e.target.disabled = true)),
			[2, 'false', true],
		],
		[
			(e) => (emitUpdate(e), (e.target.checked = false)),
			[3, 'false', false],
		],
	]) {
		const caseEnv = bootMountedSwitch(onChange);
		caseEnv.toggle(true);
		assert.deepEqual(caseEnv.state(), expected);
	}
});
