import assert from 'node:assert/strict';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const extensionsScript = readAsset('ran-booster-extensions.js');
const cardsScript = readAsset('ran-booster-cards.js');
const dialogScript = readAsset('ran-booster-dialog.js');

function buildExtensionHost(extensionId, sectionSpecs) {
	const detailsId = `ran-booster-extension-details-${extensionId}`;
	const description = makeEl({ textContent: 'Deploy from Bitbucket Cloud.' });
	const section = makeEl(
		{
			selectors: {
				'.ran-booster-extension-details-host__description': description,
			},
		},
		{
			id: detailsId,
			'data-ran-booster-dialog-sections': sectionSpecs
				.map((item) => item.id)
				.join(' '),
		}
	);
	const byId = new Map([[detailsId, section]]);
	const banner = makeEl({}, { id: `${detailsId}-banner` });
	const aside = makeEl({}, { id: `${detailsId}-aside` });
	const footer = makeEl(
		{},
		{ id: `ran-booster-extension-action-${extensionId}` }
	);
	const hostParent = makeEl();
	hostParent.append(banner, aside, footer);
	byId.set(banner.getAttribute('id'), banner);
	byId.set(aside.getAttribute('id'), aside);
	byId.set(footer.getAttribute('id'), footer);

	const sectionNodes = sectionSpecs.map(({ id, label }) => {
		const node = makeEl(
			{},
			{
				id: `${detailsId}-section-${id}`,
				'data-ran-booster-dialog-section-label': label,
			}
		);
		hostParent.appendChild(node);
		byId.set(node.getAttribute('id'), node);
		return node;
	});

	const link = makeEl(
		{
			closestMap: {
				'a[data-ran-booster-extension-details]': null,
			},
		},
		{
			'data-ran-booster-extension-details': extensionId,
			'data-title': 'RAN Booster for Bitbucket Cloud',
		}
	);
	link._closestMap['a[data-ran-booster-extension-details]'] = link;

	return { byId, banner, aside, footer, hostParent, sectionNodes, link };
}

test('extensions script passes Details and Changelog sections to ranBoosterOpenDialog', () => {
	const { byId, banner, aside, footer, sectionNodes, link } =
		buildExtensionHost('ran-booster-bitbucket', [
			{ id: 'details', label: 'Details' },
			{ id: 'changelog', label: 'Changelog' },
		]);
	const opened = [];
	const doc = makeEl({
		getElementById: (id) => byId.get(id) ?? null,
	});
	const win = {
		addEventListener() {},
		ranBoosterOpenDialog(trigger, content, options) {
			opened.push({ trigger, content, options });
			return { close() {}, teardown() {} };
		},
	};

	runAsset(extensionsScript, { doc, win });

	const click = makeEvent({ target: link, button: 0 });
	doc.fire('click', click);

	assert.equal(click.defaultPrevented, true);
	assert.equal(opened.length, 1);
	assert.equal(opened[0].trigger, link);
	assert.equal(opened[0].content, null);
	assert.equal(opened[0].options.size, 'large');
	assert.equal(opened[0].options.banner, banner);
	assert.equal(opened[0].options.aside, aside);
	assert.equal(opened[0].options.footer, footer);
	assert.deepEqual(
		Array.from(opened[0].options.sections, ({ id, label, content }) => ({
			id,
			label,
			content,
		})),
		[
			{ id: 'details', label: 'Details', content: sectionNodes[0] },
			{ id: 'changelog', label: 'Changelog', content: sectionNodes[1] },
		]
	);
});

test('extensions script degrades cleanly to a single Details section when changelog is absent', () => {
	const { byId, sectionNodes, link } = buildExtensionHost(
		'ran-booster-sample',
		[{ id: 'details', label: 'Details' }]
	);
	const opened = [];
	const doc = makeEl({
		getElementById: (id) => byId.get(id) ?? null,
	});
	const win = {
		addEventListener() {},
		ranBoosterOpenDialog(trigger, content, options) {
			opened.push({ trigger, content, options });
			return { close() {}, teardown() {} };
		},
	};

	runAsset(extensionsScript, { doc, win });
	doc.fire('click', makeEvent({ target: link, button: 0 }));

	assert.equal(opened.length, 1);
	assert.deepEqual(
		Array.from(opened[0].options.sections, ({ id, label, content }) => ({
			id,
			label,
			content,
		})),
		[{ id: 'details', label: 'Details', content: sectionNodes[0] }]
	);
});

test('dialog host mounts multi-tab sections via Tabs and restores both nodes on teardown', () => {
	const rendered = [];
	const body = makeEl();
	const doc = {
		body,
		activeElement: body,
		createElement(tag) {
			const el = makeEl({ ownerDocument: doc });
			el.tagName = tag.toUpperCase();
			return el;
		},
		createComment() {
			return {
				parentNode: null,
				removed: false,
				remove() {
					this.removed = true;
				},
				replaceWith(node) {
					if (this.parentNode) {
						const idx = this.parentNode.children.indexOf(this);
						if (idx !== -1) {
							this.parentNode.children.splice(idx, 1, node);
							node.parentElement = this.parentNode;
						}
					}
					this.parentNode = null;
				},
			};
		},
		addEventListener() {},
		removeEventListener() {},
	};

	const parent = makeEl({ ownerDocument: doc });
	parent.insertBefore = (marker, ref) => {
		const idx = parent.children.indexOf(ref);
		marker.parentNode = parent;
		parent.children.splice(idx, 0, marker);
	};
	const detailsNode = makeEl({ ownerDocument: doc });
	const changelogNode = makeEl({ ownerDocument: doc });
	parent.append(detailsNode, changelogNode);

	const trigger = makeEl({ ownerDocument: doc });
	const makeComp = (name) => name;
	const win = {
		addEventListener() {},
		removeEventListener() {},
		wp: {
			i18n: { __: (text) => text },
			element: {
				createElement(type, props, ...children) {
					return { type, props, children: children.flat() };
				},
				createRoot() {
					return {
						render(tree) {
							rendered.push(tree);
						},
						unmount() {},
					};
				},
				flushSync(fn) {
					fn();
				},
			},
		},
		ranBoosterUI: {
			version: '0.26.0',
			Dialog: Object.fromEntries(
				[
					'Root',
					'Popup',
					'Header',
					'Title',
					'Description',
					'Content',
					'CloseIconButton',
					'Portal',
					'Footer',
				].map((key) => [key, makeComp(`Dialog.${key}`)])
			),
			Tabs: Object.fromEntries(
				['Root', 'List', 'Tab', 'Panel'].map((key) => [
					key,
					makeComp(`Tabs.${key}`),
				])
			),
		},
	};

	runAsset(cardsScript, {
		doc,
		win,
		globals: { AbortController, queueMicrotask },
	});
	runAsset(dialogScript, {
		doc,
		win,
		globals: { AbortController },
	});

	const handle = win.ranBoosterOpenDialog(trigger, null, {
		title: 'RAN Booster for Bitbucket Cloud',
		sections: [
			{ id: 'details', label: 'Details', content: detailsNode },
			{ id: 'changelog', label: 'Changelog', content: changelogNode },
		],
	});

	assert.ok(handle, 'Dialog handle must be returned for two tab sections.');
	const walk = (node, predicate, out = []) => {
		if (!node || typeof node !== 'object') {
			return out;
		}
		if (predicate(node)) {
			out.push(node);
		}
		if (Array.isArray(node.children)) {
			node.children.forEach((child) => walk(child, predicate, out));
		}
		return out;
	};
	const tree = rendered.at(-1);
	const tabsRoot = walk(tree, (n) => n.type === 'Tabs.Root')[0];
	const tabsList = walk(tree, (n) => n.type === 'Tabs.List')[0];
	const tabs = walk(tree, (n) => n.type === 'Tabs.Tab');
	const panels = walk(tree, (n) => n.type === 'Tabs.Panel');

	assert.equal(tabsRoot.props.defaultValue, 'details');
	assert.equal(tabsList.props.activateOnFocus, true);
	assert.deepEqual(
		tabs.map((tab) => [tab.props.value, tab.children[0]]),
		[
			['details', 'Details'],
			['changelog', 'Changelog'],
		]
	);
	assert.deepEqual(
		panels.map((panel) => [panel.props.value, panel.props.keepMounted]),
		[
			['details', true],
			['changelog', true],
		]
	);

	// Simulate React mounting both slots and verify teardown restores them in order.
	const slots = walk(
		tree,
		(n) => n.props?.className === 'ran-booster-ui-dialog__section'
	);
	assert.equal(slots.length, 2);
	const mountA = makeEl({ ownerDocument: doc });
	const mountB = makeEl({ ownerDocument: doc });
	slots[0].props.ref(mountA);
	slots[1].props.ref(mountB);
	assert.equal(detailsNode.parentNode, mountA);
	assert.equal(changelogNode.parentNode, mountB);

	handle.teardown();
	assert.deepEqual(parent.children, [detailsNode, changelogNode]);
	assert.equal(detailsNode.parentNode, parent);
	assert.equal(changelogNode.parentNode, parent);
});

test('warning AlertDialog confirmation marks confirm button with ran-booster-button--caution via ref', () => {
	const mounted = [];
	const body = makeEl();
	const doc = {
		body,
		activeElement: body,
		createElement(tag) {
			const el = makeEl({ ownerDocument: doc });
			el.tagName = tag.toUpperCase();
			return el;
		},
		addEventListener() {},
		removeEventListener() {},
	};
	const trigger = makeEl({ ownerDocument: doc });
	const makeComp = (name) => name;
	const win = {
		addEventListener() {},
		removeEventListener() {},
		wp: {
			i18n: { __: (text) => text },
			element: {
				createElement(type, props, ...children) {
					return { type, props, children: children.flat() };
				},
				createRoot() {
					return {
						render(tree) {
							mounted.push(tree);
						},
						unmount() {},
					};
				},
				flushSync(fn) {
					fn();
				},
			},
		},
		ranBoosterUI: {
			version: '0.26.0',
			AlertDialog: {
				Root: makeComp('AlertDialog.Root'),
				Popup: makeComp('AlertDialog.Popup'),
				Portal: makeComp('AlertDialog.Portal'),
			},
		},
	};

	runAsset(cardsScript, {
		doc,
		win,
		globals: { AbortController, queueMicrotask },
	});
	runAsset(dialogScript, {
		doc,
		win,
		globals: { AbortController, queueMicrotask },
	});

	const opened = win.ranBoosterOpenDialog.confirm(
		trigger,
		'Switch channel',
		'Confirm change.',
		() => {},
		() => {},
		{ intent: 'warning', confirmButtonText: 'Continue' }
	);
	assert.equal(opened, true);

	const popup = mounted.at(-1).children[0];
	assert.equal(popup.type, 'AlertDialog.Popup');
	assert.equal(typeof popup.props.ref, 'function');

	const cancelBtn = makeEl();
	const confirmBtn = makeEl();
	const popupEl = makeEl({
		querySelectorAll: (selector) =>
			selector === 'button' ? [cancelBtn, confirmBtn] : [],
	});
	popup.props.ref(popupEl);

	assert.equal(
		cancelBtn.classList.contains('ran-booster-button--caution'),
		false
	);
	assert.equal(
		confirmBtn.classList.contains('ran-booster-button--caution'),
		true
	);
});
