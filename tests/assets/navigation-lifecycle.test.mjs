// Non-E2E lifecycle & fallback tests for assets/ran-booster-cards.js section
// navigation (normal Admin Shell mounting and provider/troubleshooting swaps
// are covered in Chromium by J03-J17).
import assert from 'node:assert/strict';
import test from 'node:test';
import { FakeElement, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster-cards.js').replace(
	'function initialize(scope, restoredDisclosure = null) {',
	'window.navigationTest = { mountNavigation, setNavigationCurrent, cleanup, restoreAll, roots }; function initialize(scope, restoredDisclosure = null) {'
);

function fixture({ fail = false } = {}) {
	let destroyed = 0;
	class NavNode extends FakeElement {
		get isConnected() {
			return (
				this === doc.body || Boolean(this.parentElement?.isConnected)
			);
		}
		querySelectorAll(selector) {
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
	const win = {
		ranBoosterUI: {
			createSectionNavigation() {
				return fail
					? null
					: { update() {}, destroy: () => destroyed++ };
			},
		},
	};
	runAsset(source, {
		doc,
		win,
		globals: { queueMicrotask() {}, setTimeout() {} },
	});
	return {
		api: win.navigationTest,
		window: win,
		region,
		host,
		original,
		panel,
		get destroyed() {
			return destroyed;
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
