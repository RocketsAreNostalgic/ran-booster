import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function extract(name) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `The ${name} function must exist.`);
	let depth = 0;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}') {
			depth -= 1;
			if (depth === 0) {
				return source.slice(start, i + 1);
			}
		}
	}
	throw new Error(`${name} is incomplete.`);
}

// A small DOM: enough tree, attribute and class behaviour for the receiver
// tabs. Base UI's own roles and keyboard are covered by ui-runtime.test.mjs.
function install({ runtime = true, failRender = false, ready = 'complete' }) {
	class Node {
		constructor(name) {
			this.name = name;
			this.childNodes = [];
			this.parentNode = null;
			this.attributes = new Map();
			this.classes = new Set();
			this.hidden = false;
			this.ownerDocument = doc;
			this.classList = {
				add: (value) => this.classes.add(value),
				remove: (value) => this.classes.delete(value),
				contains: (value) => this.classes.has(value),
			};
		}
		get isConnected() {
			return this === doc.body || !!this.parentNode?.isConnected;
		}
		contains(node) {
			return (
				this === node ||
				this.childNodes.some((child) => child.contains(node))
			);
		}
		appendChild(node) {
			node.remove();
			this.childNodes.push(node);
			node.parentNode = this;
		}
		before(node) {
			node.remove();
			const siblings = this.parentNode.childNodes;
			siblings.splice(siblings.indexOf(this), 0, node);
			node.parentNode = this.parentNode;
		}
		// Like a browser, focus only moves to an element that is shown.
		focus(options) {
			this.focusOptions = options;
			let node = this;
			while (node) {
				if (node.hidden || node.classes.has('hide-if-js')) {
					return;
				}
				node = node.parentNode;
			}
			doc.activeElement = this;
		}
		// Moving or removing the focused element drops focus to the page.
		remove() {
			if (this.contains(doc.activeElement)) {
				doc.activeElement = doc.body;
			}
			if (this.parentNode) {
				const siblings = this.parentNode.childNodes;
				siblings.splice(siblings.indexOf(this), 1);
				this.parentNode = null;
			}
		}
		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		}
		getAttribute(name) {
			return this.attributes.has(name) ? this.attributes.get(name) : null;
		}
		matches(selector) {
			return (
				selector === '[data-ran-booster-receiver-tabs]' &&
				this.attributes.has('data-ran-booster-receiver-tabs')
			);
		}
		descendants() {
			return this.childNodes.flatMap((child) => [
				child,
				...child.descendants(),
			]);
		}
		querySelectorAll(selector) {
			if (selector === ':scope > [data-ran-booster-receiver-panel]') {
				return this.childNodes.filter((node) =>
					node.attributes.has('data-ran-booster-receiver-panel')
				);
			}
			return this.descendants().filter((node) => node.matches(selector));
		}
	}

	const listeners = { window: new Map(), document: new Map() };
	const listen = (map) => (type, fn) =>
		map.set(type, [...(map.get(type) || []), fn]);
	const doc = {
		readyState: ready,
		createElement: (name) => new Node(name),
		addEventListener: listen(listeners.document),
		querySelectorAll: (selector) => doc.body.querySelectorAll(selector),
	};
	doc.body = new Node('body');
	doc.activeElement = doc.body;

	const roots = [];
	const element = {
		createElement(type, props, ...children) {
			return { type, props: props || {}, children: children.flat() };
		},
		createRoot(host) {
			const root = {
				host,
				tree: null,
				slots: [],
				panels: new Map(),
				unmounted: false,
				render(tree) {
					if (failRender) {
						throw new Error('render failed');
					}
					root.tree = tree;
					root.panels = new Map();
					const active = tree.props.defaultValue;
					// React commits each slot div into the host and calls its ref.
					const visit = (node, panelValue = null) => {
						if (!node || typeof node !== 'object') {
							return;
						}
						const current =
							node.type === 'Panel'
								? node.props.value
								: panelValue;
						if (typeof node.props.ref === 'function') {
							const slot = new Node('div');
							slot.hidden =
								current !== null && current !== active;
							host.appendChild(slot);
							root.slots.push(slot);
							if (current !== null) {
								root.panels.set(current, slot);
							}
							node.props.ref(slot);
						}
						node.children.forEach((child) => visit(child, current));
					};
					visit(tree);
				},
				select(value) {
					root.panels.forEach((slot, key) => {
						slot.hidden = key !== value;
					});
				},
				unmount() {
					root.unmounted = true;
					root.slots.forEach((slot) => slot.remove());
				},
			};
			roots.push(root);
			return root;
		},
		flushSync: (fn) => fn(),
	};
	const tabParts = ['Root', 'List', 'Tab', 'Panel'];
	const window = {
		addEventListener: listen(listeners.window),
		wp: { element },
	};
	if (runtime) {
		window.ranBoosterUI = {
			version: '0.26.0',
			Tabs: Object.fromEntries(tabParts.map((part) => [part, part])),
		};
	}

	function card({ label = 'Webhook setup' } = {}) {
		const section = new Node('section');
		const container = new Node('div');
		container.setAttribute('data-ran-booster-receiver-tabs', '');
		if (label !== null) {
			container.setAttribute(
				'data-ran-booster-receiver-tabs-label',
				label
			);
		}
		const panel = (value, text, hidden) => {
			const node = new Node('div');
			node.setAttribute('data-ran-booster-receiver-panel', value);
			node.setAttribute('data-ran-booster-receiver-panel-label', text);
			if (hidden) {
				node.classList.add('hide-if-js');
			}
			container.appendChild(node);
			return node;
		};
		const automated = panel('automated', 'Automated setup', false);
		const manual = panel('manual', 'Manual setup', true);
		const select = new Node('select');
		automated.appendChild(select);
		const copy = new Node('button');
		manual.appendChild(copy);
		section.appendChild(container);
		doc.body.appendChild(section);
		return { section, container, automated, manual, select, copy };
	}

	const initReceiverTabs = Function(
		'window',
		'document',
		`"use strict"; return (${extract('initReceiverTabs')});`
	)(window, doc);

	const fire = (target, type, detail) =>
		(listeners[target].get(type) || []).forEach((fn) =>
			fn({ detail, target: doc })
		);

	return { window, doc, roots, card, fire, initReceiverTabs };
}

const all = (tree, type) =>
	!tree || typeof tree !== 'object'
		? []
		: [
				...(tree.type === type ? [tree] : []),
				...tree.children.flatMap((child) => all(child, type)),
			];

test('the receiver panels move into public WordPress UI Tabs', () => {
	const page = install({});
	const { section, container, automated, manual } = page.card();

	page.initReceiverTabs();

	assert.equal(page.roots.length, 1);
	const [root] = page.roots;
	assert.equal(root.tree.type, 'Root');
	assert.equal(root.tree.props.defaultValue, 'automated');
	const [list] = all(root.tree, 'List');
	assert.equal(list.props['aria-label'], 'Webhook setup');
	assert.equal(list.props.variant, 'minimal');
	// Arrow keys select as they move, as the hand-rolled tabs did.
	assert.equal(list.props.activateOnFocus, true);
	assert.deepEqual(
		all(root.tree, 'Tab').map((tab) => [tab.props.value, tab.children[0]]),
		[
			['automated', 'Automated setup'],
			['manual', 'Manual setup'],
		]
	);
	const panels = all(root.tree, 'Panel');
	assert.deepEqual(
		panels.map((panel) => panel.props.value),
		['automated', 'manual']
	);
	// Both stay mounted, so the moved form and values are never re-rendered.
	assert.ok(panels.every((panel) => panel.props.keepMounted === true));

	// The host sits where the fallback was; the panels are in its slots.
	assert.equal(section.childNodes[0], root.host);
	assert.equal(root.slots[0].childNodes[0], automated);
	assert.equal(root.slots[1].childNodes[0], manual);
	assert.equal(container.childNodes.length, 0);
	assert.equal(container.hidden, true);
	// The library hides the unselected panel, so the no-JS class goes.
	assert.equal(manual.classList.contains('hide-if-js'), false);

	// A second pass over the same card does not mount again.
	page.fire('document', 'htmx:load', { elt: page.doc.body });
	assert.equal(page.roots.length, 1);
});

test('a control focused before the tabs mount keeps focus', () => {
	const page = install({});
	const { select } = page.card();
	select.focus();

	page.initReceiverTabs();

	assert.equal(page.roots[0].tree.props.defaultValue, 'automated');
	assert.equal(page.doc.activeElement, select);
	assert.deepEqual(select.focusOptions, { preventScroll: true });

	// A cleanup moving the panels back hands focus back too.
	page.fire('document', 'htmx:beforeCleanupElement', {
		elt: page.doc.body,
	});
	assert.equal(page.doc.activeElement, select);
});

test('focus in the manual panel opens that tab and stays there', () => {
	const page = install({});
	const { manual, copy } = page.card();
	// Without the js class the manual panel is shown before enhancement.
	manual.classList.remove('hide-if-js');
	copy.focus();

	page.initReceiverTabs();

	assert.equal(page.roots[0].tree.props.defaultValue, 'manual');
	assert.equal(page.doc.activeElement, copy);
});

test('htmx cleanup keeps the manual panel visible while a control inside it holds focus', () => {
	const page = install({});
	const { section, manual, copy } = page.card();
	assert.equal(manual.classList.contains('hide-if-js'), true);

	page.initReceiverTabs();
	page.roots[0].select('manual');
	copy.focus();
	assert.equal(page.doc.activeElement, copy);

	page.fire('document', 'htmx:beforeCleanupElement', { elt: section });

	assert.equal(manual.classList.contains('hide-if-js'), false);
	assert.equal(manual.hidden, false);
	assert.equal(page.doc.activeElement, copy);
	assert.deepEqual(copy.focusOptions, { preventScroll: true });
});

test('a failed render still hands focus back', () => {
	const page = install({ failRender: true });
	const { container, select } = page.card();
	select.focus();
	const original = page.window.wp.element.createRoot;
	page.window.wp.element.createRoot = (host) => {
		const root = original(host);
		const render = root.render;
		root.render = (tree) => {
			// React may commit a slot before an error escapes.
			const slot = page.doc.createElement('div');
			host.appendChild(slot);
			slot.appendChild(container.childNodes[0]);
			render(tree);
		};
		return root;
	};

	page.initReceiverTabs();

	assert.equal(page.doc.activeElement, select);
});

test('htmx cleanup restores the fallback and a swapped card mounts again', () => {
	const page = install({});
	const { section, container, automated, manual } = page.card();
	page.initReceiverTabs();
	const [root] = page.roots;

	page.fire('document', 'htmx:beforeCleanupElement', { elt: section });

	assert.equal(root.unmounted, true);
	assert.equal(root.host.parentNode, null);
	assert.deepEqual(container.childNodes, [automated, manual]);
	assert.equal(container.hidden, false);
	assert.equal(manual.classList.contains('hide-if-js'), true);
	assert.equal(automated.classList.contains('hide-if-js'), false);

	section.remove();
	const swapped = page.card();
	page.fire('document', 'htmx:load', { elt: swapped.section });

	assert.equal(page.roots.length, 2);
	assert.equal(page.roots[1].slots[1].childNodes[0], swapped.manual);
});

test('without the runtime both panels show once the page has loaded', () => {
	const page = install({ runtime: false, ready: 'interactive' });
	const { container, manual } = page.card();

	page.initReceiverTabs();

	// Script modules may still be running: keep the server layout.
	assert.equal(page.roots.length, 0);
	assert.equal(manual.classList.contains('hide-if-js'), true);

	page.doc.readyState = 'complete';
	page.fire('window', 'load');

	assert.equal(page.roots.length, 0);
	assert.equal(container.hidden, false);
	assert.equal(manual.classList.contains('hide-if-js'), false);
});

test('a runtime that arrives by the window load still mounts', () => {
	const page = install({ runtime: false, ready: 'interactive' });
	const { manual } = page.card();
	page.initReceiverTabs();

	page.window.ranBoosterUI = {
		version: '0.26.0',
		Tabs: { Root: 'Root', List: 'List', Tab: 'Tab', Panel: 'Panel' },
	};
	page.doc.readyState = 'complete';
	page.fire('window', 'load');

	assert.equal(page.roots.length, 1);
	assert.equal(page.roots[0].slots[1].childNodes[0], manual);
});

test('an unexpected runtime version or failed render keeps the fallback', () => {
	const stale = install({});
	stale.window.ranBoosterUI.version = '0.25.0';
	const old = stale.card();
	stale.initReceiverTabs();
	assert.equal(stale.roots.length, 0);
	assert.equal(old.manual.classList.contains('hide-if-js'), false);

	const broken = install({ failRender: true });
	const { section, container, automated, manual } = broken.card();
	broken.initReceiverTabs();
	assert.equal(broken.roots.length, 1);
	assert.deepEqual(section.childNodes, [container]);
	assert.deepEqual(container.childNodes, [automated, manual]);
	assert.equal(container.hidden, false);
	assert.equal(manual.classList.contains('hide-if-js'), false);
});

test('a card without its tab list label is left as the fallback', () => {
	const page = install({});
	const { container, manual } = page.card({ label: null });

	page.initReceiverTabs();

	assert.equal(page.roots.length, 0);
	assert.equal(container.hidden, false);
	assert.equal(manual.classList.contains('hide-if-js'), false);
});

test('the hand-rolled tab switching is gone', () => {
	assert.equal(source.includes('selectReceiverTab'), false);
	assert.equal(source.includes('data-ran-booster-receiver-tab]'), false);
});

test('the receiver button is disabled until a repository is chosen', () => {
	const syncReceiverSubmit = Function(
		`"use strict"; return (${extract('syncReceiverSubmit')});`
	)();
	const button = { disabled: false, textContent: 'Manage webhook' };
	const select = {
		value: '',
		selectedIndex: 0,
		options: [
			{ dataset: {} },
			{ dataset: { ranBoosterWebhookSet: 'true' } },
		],
		form: { querySelector: () => button },
	};

	syncReceiverSubmit(select);
	assert.equal(button.disabled, true);
	assert.equal(button.textContent, 'Manage webhook');

	select.value = 'a';
	select.selectedIndex = 1;
	syncReceiverSubmit(select);
	assert.equal(button.disabled, false);
	assert.equal(button.textContent, 'Manage webhook');
});
