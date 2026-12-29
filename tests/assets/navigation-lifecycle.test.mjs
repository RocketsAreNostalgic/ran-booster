// Non-E2E lifecycle & fallback tests for assets/ran-booster-cards.js section navigation
// (normal mounting and provider/troubleshooting aria-current swaps are covered by J03 and J10).
import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { createWpStub, FakeElement, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-cards.js').replace(
	'function initialize(scope, restoredDisclosure = null) {',
	'window.navigationTest = { initialize, mountNavigation, setNavigationCurrent, cleanup, restoreAll, roots }; function initialize(scope, restoredDisclosure = null) {'
);

function fixture({ fail = false } = {}) {
	const created = [];
	const microtasks = [];
	let destroyed = 0;

	class NavNode extends FakeElement {
		get isConnected() {
			return (
				this === doc.body || Boolean(this.parentElement?.isConnected)
			);
		}
		get previousElementSibling() {
			const siblings = this.parentElement?.children;
			const index = siblings ? siblings.indexOf(this) : -1;
			return index > 0 ? siblings[index - 1] : null;
		}
		matches(selector) {
			return (
				selector.startsWith('.') &&
				this.classList.contains(selector.slice(1))
			);
		}
		querySelector(selector) {
			if (
				selector ===
				':scope > nav.ran-admin-shell__navigation:not(.ran-admin-shell__navigation--breadcrumbs)'
			) {
				return (
					this.children.find(
						(c) =>
							c.tagName === 'NAV' &&
							c.matches('.ran-admin-shell__navigation') &&
							!c.matches(
								'.ran-admin-shell__navigation--breadcrumbs'
							)
					) || null
				);
			}
			return null;
		}
		querySelectorAll(selector) {
			if (
				selector ===
				'.ran-booster-admin[data-ran-booster-shell-navigation]'
			) {
				return this.children.filter(
					(c) =>
						c.matches('.ran-booster-admin') &&
						c.hasAttribute('data-ran-booster-shell-navigation')
				);
			}
			if (selector === ':scope > a') {
				return this.children.filter((c) => c.tagName === 'A');
			}
			if (selector === ':scope > li > a') {
				return this.children.flatMap((li) =>
					li.children.filter((c) => c.tagName === 'A')
				);
			}
			return [];
		}
	}

	const doc = new NavNode('document', { readyState: 'loading' });
	doc.body = new NavNode('body');
	const region = doc.body.appendChild(
		new NavNode('div', {}, { id: 'ran-booster-provider-tasks' })
	);
	const host = region
		.appendChild(new NavNode('nav'))
		.appendChild(new NavNode('ul'));
	const panel = region.appendChild(
		new NavNode('section', {}, { id: 'ran-booster-provider-task-panel' })
	);
	for (const task of ['status', 'repositories']) {
		host.appendChild(new NavNode('li')).appendChild(
			new NavNode(
				'a',
				{},
				{
					'data-ran-booster-provider-task': task,
					class: task === 'status' ? 'current' : '',
					...(task === 'status' ? { 'aria-current': 'page' } : {}),
				}
			)
		);
	}
	const original = [...host.children];
	const window = {
		wp: createWpStub({ doc }),
		ranBoosterUI: {
			createSectionNavigation(track) {
				created.push(track);
				return fail
					? null
					: { update() {}, destroy: () => destroyed++ };
			},
		},
	};
	vm.runInNewContext(source, {
		window,
		document: doc,
		queueMicrotask: (fn) => microtasks.push(fn),
		setTimeout() {},
	});
	return {
		api: window.navigationTest,
		NavNode,
		window,
		doc,
		region,
		host,
		original,
		panel,
		created,
		get destroyed() {
			return destroyed;
		},
		flushMicrotasks() {
			while (microtasks.length > 0) {
				microtasks.shift()();
			}
		},
	};
}

test('a track the section navigation declines or lacks stays an ordinary native list', () => {
	const declined = fixture({ fail: true });
	declined.api.mountNavigation(declined.host, true);
	assert.equal(declined.api.roots.size, 0);
	assert.deepEqual(declined.host.children, declined.original);

	const absent = fixture();
	delete absent.window.ranBoosterUI.createSectionNavigation;
	absent.api.mountNavigation(absent.host, true);
	assert.equal(absent.api.roots.has(absent.host), false);
});

test('panel cleanup preserves mounted navigation, restoreAll destroys behavior only, and unknown/unmounted tasks return null/undefined', () => {
	const f = fixture();
	assert.equal(
		f.api.setNavigationCurrent(f.region, 'repositories'),
		undefined
	);

	f.api.mountNavigation(f.host, true);
	f.api.cleanup(f.panel);
	assert.equal(f.api.roots.has(f.host), true);
	assert.equal(f.destroyed, 0);

	assert.equal(f.api.setNavigationCurrent(f.region, 'unknown'), null);
	assert.equal(f.original[0].children[0].getAttribute('aria-current'), null);

	f.api.setNavigationCurrent(f.region, 'repositories');
	f.api.restoreAll([f.host]);
	assert.equal(f.api.roots.has(f.host), false);
	assert.equal(f.destroyed, 1);
	assert.deepEqual(f.host.children, f.original);
	assert.equal(
		f.original[1].children[0].getAttribute('aria-current'),
		'page'
	);
});

test('initialize mounts Admin Shell section navigation when the outer shell is a div', () => {
	const f = fixture();
	const shell = f.doc.body.appendChild(
		new f.NavNode('div', {}, { class: 'ran-admin-shell' })
	);
	const nav = shell.appendChild(
		new f.NavNode('nav', {}, { class: 'ran-admin-shell__navigation' })
	);
	nav.appendChild(new f.NavNode('a', {}, { 'aria-current': 'page' }));
	f.doc.body.appendChild(
		new f.NavNode(
			'div',
			{},
			{
				class: 'wrap ran-booster-admin',
				'data-ran-booster-shell-navigation': '',
			}
		)
	);

	f.api.initialize(f.doc.body);
	f.flushMicrotasks();
	assert.equal(f.api.roots.has(nav), true);
	assert.deepEqual(f.created, [nav]);
});
