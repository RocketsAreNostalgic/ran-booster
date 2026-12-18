import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-popover.js', import.meta.url),
	'utf8'
);
const parts = ['Root', 'Trigger', 'Popup', 'Title', 'Close'];

function install({ runtime = true, failRender = false } = {}) {
	class Node {
		constructor(name) {
			this.name = name;
			this.childNodes = [];
			this.parentNode = null;
			this.attributes = new Map();
			this.className = '';
			this.text = '';
			this.hiddenState = false;
			this.open = false;
			this.ownerDocument = doc;
			this.listeners = new Map();
		}
		// Hiding or removing the focused element drops focus to the page.
		get hidden() {
			return this.hiddenState;
		}
		set hidden(value) {
			this.hiddenState = value;
			if (value && this.contains(doc.activeElement)) {
				doc.activeElement = doc.body;
			}
		}
		focus() {
			doc.activeElement = this;
		}
		addEventListener(type, fn) {
			this.listeners.set(type, [...(this.listeners.get(type) || []), fn]);
		}
		removeEventListener(type, fn) {
			this.listeners.set(
				type,
				(this.listeners.get(type) || []).filter((other) => other !== fn)
			);
		}
		toggle(open) {
			this.open = open;
			(this.listeners.get('toggle') || []).forEach((fn) => fn());
		}
		get isConnected() {
			return this === doc.body || !!this.parentNode?.isConnected;
		}
		get textContent() {
			return (
				this.text +
				this.childNodes.map((child) => child.textContent).join('')
			);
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
		append(...nodes) {
			nodes.forEach((node) => this.appendChild(node));
		}
		after(node) {
			node.remove();
			const siblings = this.parentNode.childNodes;
			siblings.splice(siblings.indexOf(this) + 1, 0, node);
			node.parentNode = this.parentNode;
		}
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
		removeAttribute(name) {
			this.attributes.delete(name);
		}
		cloneNode() {
			const copy = new Node(this.name);
			copy.className = this.className;
			copy.text = this.text;
			for (const [key, value] of this.attributes.entries()) {
				copy.attributes.set(key, value);
			}
			return copy;
		}
		replaceChildren(...nodes) {
			[...this.childNodes].forEach((child) => child.remove());
			this.append(...nodes);
		}
		matches(selector) {
			if (selector === 'svg') {
				return this.name === 'svg';
			}
			if (selector.startsWith('[data-ran-booster-admin-icon="')) {
				const icon = selector.slice(30, -2);
				return (
					this.attributes.get('data-ran-booster-admin-icon') === icon
				);
			}
			return (
				selector === 'details[data-ran-booster-popover]' &&
				this.name === 'details' &&
				this.attributes.has('data-ran-booster-popover')
			);
		}
		descendants() {
			return this.childNodes.flatMap((child) => [
				child,
				...child.descendants(),
			]);
		}
		querySelectorAll(selector) {
			return this.descendants().filter((node) => node.matches(selector));
		}
		querySelector(selector) {
			if (selector === 'svg') {
				return (
					this.descendants().find((node) => node.name === 'svg') ||
					null
				);
			}
			if (selector.startsWith('[data-ran-booster-admin-icon="')) {
				return (
					this.descendants().find((node) => node.matches(selector)) ||
					null
				);
			}
			if (selector === '.ran-booster-popover__trigger') {
				return (
					this.descendants().find(
						(node) =>
							node.className === 'ran-booster-popover__trigger'
					) || null
				);
			}
			if (selector === ':scope > summary') {
				return (
					this.childNodes.find((node) => node.name === 'summary') ||
					null
				);
			}
			if (selector === ':scope > [data-ran-booster-popover-content]') {
				return (
					this.childNodes.find((node) =>
						node.attributes.has('data-ran-booster-popover-content')
					) || null
				);
			}
			throw new Error(`Unexpected selector ${selector}`);
		}
	}

	const listeners = { window: new Map(), document: new Map() };
	const listen = (map) => (type, fn) =>
		map.set(type, [...(map.get(type) || []), fn]);
	const doc = {
		readyState: 'complete',
		createElement: (name) => new Node(name),
		addEventListener: listen(listeners.document),
		querySelectorAll: (selector) => doc.body.querySelectorAll(selector),
	};
	const closeTemplateIcon = new Node('svg');
	closeTemplateIcon.className = 'ran-booster-icon';
	closeTemplateIcon.setAttribute('data-ran-booster-admin-icon', 'close');
	const iconTemplateContent = new Node('fragment');
	iconTemplateContent.append(closeTemplateIcon);
	doc.getElementById = (id) =>
		id === 'ran-booster-admin-icons'
			? { content: iconTemplateContent }
			: null;
	doc.body = new Node('body');
	doc.activeElement = doc.body;

	const roots = [];
	const element = {
		createElement(type, props, ...children) {
			return { type, props: props || {}, children };
		},
		createRoot(host) {
			const root = {
				host,
				tree: null,
				unmounted: false,
				render(tree) {
					if (failRender) {
						throw new Error('render failed');
					}
					root.tree = tree;
					// React renders the trigger button into the host.
					const button = new Node('button');
					button.className = 'ran-booster-popover__trigger';
					host.append(button);
					root.button = button;
				},
				unmount() {
					root.unmounted = true;
					// React removes the trigger, the open popup and its slot.
					root.button?.remove();
					root.slot?.remove();
				},
			};
			roots.push(root);
			return root;
		},
		flushSync: (fn) => fn(),
	};
	const window = {
		addEventListener: listen(listeners.window),
		wp: {
			domReady(callback) {
				if (doc.readyState === 'loading') {
					doc.addEventListener('DOMContentLoaded', callback, {
						once: true,
					});
					return;
				}
				callback();
			},
			element,
		},
	};
	if (runtime) {
		window.ranBoosterUI = {
			version: '0.26.0',
			Popover: Object.fromEntries(parts.map((part) => [part, part])),
		};
	}

	function hint(label = 'About captured events', closeLabel = 'Close') {
		const details = new Node('details');
		details.setAttribute('data-ran-booster-popover', '');
		if (closeLabel !== null) {
			details.setAttribute(
				'data-ran-booster-popover-close-label',
				closeLabel
			);
		}
		const summary = new Node('summary');
		const icon = new Node('svg');
		icon.className = 'ran-booster-popover__icon is-info';
		const name = new Node('span');
		name.text = label;
		summary.append(icon, name);
		const content = new Node('div');
		content.setAttribute('data-ran-booster-popover-content', '');
		const paragraph = new Node('p');
		paragraph.text = 'Background read once.';
		content.append(paragraph);
		details.append(summary, content);
		return { details, summary, content };
	}

	function boot() {
		vm.runInNewContext(source, {
			window,
			document: doc,
			queueMicrotask,
		});
	}

	function emit(type, detail) {
		(listeners.document.get(type) || []).forEach((fn) =>
			fn({ detail, target: doc })
		);
	}

	function find(tree, type) {
		if (!tree || typeof tree !== 'object') {
			return [];
		}
		return [
			...(tree.type === type ? [tree] : []),
			...tree.children.flatMap((child) => find(child, type)),
		];
	}

	return { doc, roots, hint, boot, emit, find, Node, window };
}

test('enhancement renders the public Popover parts with the summary as its name and moves the content out of the page', () => {
	const page = install();
	const { details, content } = page.hint();
	const heading = new page.Node('h4');
	page.doc.body.append(heading, details);
	page.boot();

	assert.equal(page.roots.length, 1);
	const [root] = page.roots;
	assert.equal(root.tree.type, 'Root');
	assert.equal(details.hidden, true, 'the fallback hides');
	assert.equal(details.open, false);
	assert.deepEqual(
		page.doc.body.childNodes.map((node) => node.name),
		['h4', 'details', 'span'],
		'the trigger host follows the fallback in place'
	);
	assert.equal(root.host.className, 'ran-booster-popover__host');
	assert.equal(content.parentNode, null, 'no duplicate text while closed');
	assert.equal(page.doc.body.contains(content), false);

	const trigger = page.find(root.tree, 'Trigger')[0];
	assert.equal(trigger.props.type, 'button');
	assert.equal(trigger.props.className, 'ran-booster-popover__trigger');
	const [icon, name] = trigger.children;
	assert.equal(icon.props.className, 'ran-booster-popover__icon-slot');
	assert.equal(icon.props['aria-hidden'], 'true');
	const triggerIconHost = new page.Node('span');
	icon.props.ref(triggerIconHost);
	assert.equal(triggerIconHost.childNodes.length, 1);
	assert.equal(triggerIconHost.childNodes[0].name, 'svg');
	assert.equal(
		triggerIconHost.childNodes[0].className,
		'ran-booster-popover__icon is-info'
	);
	assert.equal(name.props.className, 'screen-reader-text');
	assert.deepEqual(name.children, ['About captured events']);
	assert.deepEqual(page.find(root.tree, 'Title')[0].children, [
		'About captured events',
	]);
	const close = page.find(root.tree, 'Close')[0];
	assert.equal(close.props['aria-label'], 'Close');
	assert.equal(close.props.type, 'button');
	const [closeIcon] = close.children;
	assert.equal(closeIcon.props.className, 'ran-booster-popover__close-icon');
	assert.equal(closeIcon.props['aria-hidden'], 'true');
	const closeIconHost = new page.Node('span');
	closeIcon.props.ref(closeIconHost);
	assert.equal(closeIconHost.childNodes.length, 1);
	assert.equal(closeIconHost.childNodes[0].name, 'svg');
	assert.equal(
		closeIconHost.childNodes[0].getAttribute('data-ran-booster-admin-icon'),
		null
	);
	assert.equal(
		page.find(root.tree, 'Popup')[0].props.className,
		'ran-booster-popover__popup'
	);
	// Non-modal defaults keep the library's Escape and outside-click dismissal
	// and its focus return to the trigger.
	assert.deepEqual({ ...root.tree.props }, {});
	assert.equal(page.find(root.tree, 'Popup')[0].props.finalFocus, undefined);
});

test('opening moves the same content node into the popup slot and closing leaves it off the page', () => {
	const page = install();
	const { details, content } = page.hint();
	page.doc.body.append(details);
	page.boot();
	const [root] = page.roots;
	const slotElement = page
		.find(root.tree, 'div')
		.find((node) => node.props.className === 'ran-booster-popover__body');

	const portal = new page.Node('div');
	page.doc.body.append(portal);
	const slot = new page.Node('div');
	portal.append(slot);
	root.slot = slot;
	slotElement.props.ref(slot);
	assert.equal(content.parentNode, slot, 'moved, not cloned');
	assert.equal(page.doc.body.contains(content), true);
	assert.equal(details.contains(content), false);

	// React detaches the slot on close; the content goes with it.
	slot.remove();
	slotElement.props.ref(null);
	assert.equal(page.doc.body.contains(content), false);

	// Reopening appends the same node again.
	const again = new page.Node('div');
	portal.append(again);
	slotElement.props.ref(again);
	assert.equal(content.parentNode, again);
});

test('htmx cleanup restores the fallback with its content before the region leaves', () => {
	const page = install();
	const region = new page.Node('section');
	const { details, content } = page.hint();
	region.append(details);
	page.doc.body.append(region);
	page.boot();
	const [root] = page.roots;

	page.emit('htmx:beforeCleanupElement', { elt: region });

	assert.equal(root.unmounted, true);
	assert.equal(details.hidden, false);
	assert.equal(content.parentNode, details);
	assert.equal(root.host.parentNode, null);
	assert.deepEqual(
		region.childNodes.map((node) => node.name),
		['details']
	);
	// Unrelated cleanup is ignored and teardown is idempotent.
	page.emit('htmx:beforeCleanupElement', { elt: new page.Node('div') });
	page.emit('htmx:beforeCleanupElement', { elt: region });
	assert.equal(content.parentNode, details);
});

test('swapped-in hints enhance once and a detached hint is swept on the next pass', () => {
	const page = install();
	const first = page.hint('First');
	page.doc.body.append(first.details);
	page.boot();
	assert.equal(page.roots.length, 1);

	const region = new page.Node('div');
	const second = page.hint('Second');
	region.append(second.details);
	page.doc.body.append(region);
	page.emit('htmx:load', { elt: region });
	page.emit('htmx:load', { elt: region });
	assert.equal(page.roots.length, 2, 'each hint mounts once');
	assert.equal(second.details.hidden, true);

	// A region replaced without htmx cleanup is swept on the next pass.
	first.details.remove();
	page.emit('htmx:load', { elt: second.details });
	assert.equal(page.roots[0].unmounted, true);
	assert.equal(first.content.parentNode, first.details);
	assert.equal(page.roots.length, 2);
});

test('the history snapshot holds the fallback and the page enhances again afterwards', async () => {
	const page = install();
	const { details, content } = page.hint();
	page.doc.body.append(details);
	page.boot();

	page.emit('htmx:beforeHistorySave');
	assert.equal(details.hidden, false, 'snapshot sees the fallback');
	assert.equal(content.parentNode, details);

	await Promise.resolve();
	assert.equal(page.roots.length, 2);
	assert.equal(details.hidden, true);
	assert.equal(content.parentNode, null);
});

test('without the public runtime, a failed render or a missing name, the native disclosure stays untouched', () => {
	for (const options of [{ runtime: false }, { failRender: true }]) {
		const page = install(options);
		const { details, content } = page.hint();
		page.doc.body.append(details);
		page.boot();
		assert.equal(details.hidden, false);
		assert.equal(content.parentNode, details);
		assert.deepEqual(
			page.doc.body.childNodes.map((node) => node.name),
			['details']
		);
	}

	for (const [label, closeLabel] of [
		['', 'Close'],
		['Named', null],
	]) {
		const page = install();
		const { details, content } = page.hint(label, closeLabel);
		page.doc.body.append(details);
		page.boot();
		assert.equal(page.roots.length, 0);
		assert.equal(details.hidden, false);
		assert.equal(content.parentNode, details);
	}

	const page = install();
	page.window.ranBoosterUI.version = '0.27.0';
	const { details } = page.hint();
	page.doc.body.append(details);
	page.boot();
	assert.equal(
		details.hidden,
		false,
		'an unreviewed package version is not used'
	);
});

test('a hint the reader opened before enhancement stays open and enhances once closed', () => {
	const page = install();
	const { details, summary, content } = page.hint();
	page.doc.body.append(details);
	details.open = true;
	summary.focus();
	page.boot();

	assert.equal(page.roots.length, 0, 'not replaced while open');
	assert.equal(details.open, true);
	assert.equal(details.hidden, false);
	assert.equal(content.parentNode, details);
	assert.equal(page.doc.activeElement, summary, 'focus stays put');
	page.emit('htmx:load', { elt: page.doc.body });
	assert.equal(page.roots.length, 0, 'a later pass keeps waiting');

	details.toggle(false);
	assert.equal(page.roots.length, 1);
	assert.equal(details.hidden, true);
	assert.equal(
		page.doc.activeElement,
		page.roots[0].button,
		'focus moves from the summary to the new trigger'
	);
	details.toggle(false);
	assert.equal(page.roots.length, 1, 'the toggle listener is gone');
});

test('htmx cleanup of a waiting hint drops its toggle listener', () => {
	const page = install();
	const region = new page.Node('section');
	const { details } = page.hint();
	region.append(details);
	page.doc.body.append(region);
	details.open = true;
	page.boot();

	page.emit('htmx:beforeCleanupElement', { elt: region });
	assert.deepEqual(details.listeners.get('toggle'), []);
	details.toggle(false);
	assert.equal(page.roots.length, 0);
});

test('a focused summary hands focus to the trigger, and teardown hands it back', () => {
	const page = install();
	const { details, summary } = page.hint();
	const other = page.hint('Other');
	page.doc.body.append(details, other.details);
	summary.focus();
	page.boot();

	const [root] = page.roots;
	assert.equal(page.doc.activeElement, root.button, 'never lost to body');
	assert.equal(page.roots.length, 2);
	assert.notEqual(page.doc.activeElement, page.roots[1].button);

	page.emit('htmx:beforeHistorySave');
	assert.equal(page.doc.activeElement, summary, 'snapshot keeps focus');
	assert.equal(page.doc.activeElement === page.doc.body, false);
});
