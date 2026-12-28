import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs
	.readFileSync(
		new URL('../../assets/ran-booster-cards.js', import.meta.url),
		'utf8'
	)
	.replace(
		'function initialize(scope, restoredDisclosure = null) {',
		'window.navigationTest = { initialize, mountNavigation, setNavigationCurrent, cleanup, restoreAll, roots }; function initialize(scope, restoredDisclosure = null) {'
	);

function fixture({ fail = false } = {}) {
	const listeners = new Map();
	const created = [];
	const updates = [];
	const microtasks = [];
	let destroyed = 0;

	class Node {
		constructor(tag, attrs = {}) {
			this.tagName = tag.toUpperCase();
			this.map = new Map(Object.entries(attrs));
			this.children = [];
			this.parentElement = null;
			this.scrollLeft = 0;
		}
		get isConnected() {
			return (
				this === doc.body || Boolean(this.parentElement?.isConnected)
			);
		}
		get classList() {
			return {
				toggle: (name, selected) => {
					const names = new Set(
						(this.getAttribute('class') || '')
							.split(' ')
							.filter(Boolean)
					);
					names[selected ? 'add' : 'delete'](name);
					this.setAttribute('class', [...names].join(' '));
				},
			};
		}
		get previousElementSibling() {
			if (!this.parentElement) {
				return null;
			}
			const index = this.parentElement.children.indexOf(this);
			return index > 0 ? this.parentElement.children[index - 1] : null;
		}
		matches(selector) {
			if (selector.startsWith('.')) {
				return (this.getAttribute('class') || '')
					.split(' ')
					.includes(selector.slice(1));
			}
			return false;
		}
		getAttribute(name) {
			return this.map.has(name) ? this.map.get(name) : null;
		}
		setAttribute(name, value) {
			this.map.set(name, String(value));
		}
		removeAttribute(name) {
			this.map.delete(name);
		}
		appendChild(node) {
			node.parentElement = this;
			this.children.push(node);
			return node;
		}
		replaceChildren(...nodes) {
			this.children.forEach((node) => {
				node.parentElement = null;
			});
			this.children = [];
			nodes.forEach((node) => this.appendChild(node));
		}
		contains(node) {
			return (
				node === this ||
				this.children.some((child) => child.contains(node))
			);
		}
		closest(selector) {
			return selector === '[aria-busy="true"]' &&
				this.getAttribute('aria-busy') === 'true'
				? this
				: this.parentElement?.closest(selector) || null;
		}
		querySelector(selector) {
			if (
				selector ===
				':scope > nav.ran-admin-shell__navigation:not(.ran-admin-shell__navigation--breadcrumbs)'
			) {
				return (
					this.children.find(
						(child) =>
							child.tagName === 'NAV' &&
							child.matches('.ran-admin-shell__navigation') &&
							!child.matches(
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
					(child) =>
						child.matches('.ran-booster-admin') &&
						child.map.has('data-ran-booster-shell-navigation')
				);
			}
			if (selector === ':scope > a') {
				return this.children.filter((child) => child.tagName === 'A');
			}
			if (selector === ':scope > li > a') {
				return this.children.flatMap((li) =>
					li.children.filter((child) => child.tagName === 'A')
				);
			}
			return [];
		}
		focus() {
			doc.activeElement = this;
		}
	}

	const doc = {
		readyState: 'loading',
		activeElement: null,
		addEventListener(type, fn) {
			listeners.set(type, [...(listeners.get(type) || []), fn]);
		},
	};
	doc.body = new Node('body');
	doc.activeElement = doc.body;
	const region = doc.body.appendChild(
		new Node('div', { id: 'ran-booster-provider-tasks' })
	);
	const host = region
		.appendChild(new Node('nav'))
		.appendChild(new Node('ul'));
	const panel = region.appendChild(
		new Node('section', { id: 'ran-booster-provider-task-panel' })
	);
	for (const task of ['status', 'repositories']) {
		host.appendChild(new Node('li')).appendChild(
			new Node('a', {
				'data-ran-booster-provider-task': task,
				class: task === 'status' ? 'current' : '',
				...(task === 'status' ? { 'aria-current': 'page' } : {}),
			})
		);
	}
	const original = [...host.children];
	const window = {
		wp: {
			domReady(callback) {
				if (doc.readyState === 'loading') {
					doc.addEventListener('DOMContentLoaded', callback);
					return;
				}
				callback();
			},
		},
		ranBoosterUI: {
			createSectionNavigation(track) {
				created.push(track);
				return fail
					? null
					: {
							update: (options) => updates.push({ ...options }),
							destroy: () => destroyed++,
						};
			},
		},
	};
	vm.runInNewContext(source, {
		window,
		document: doc,
		queueMicrotask(fn) {
			microtasks.push(fn);
		},
		setTimeout() {},
	});
	return {
		api: window.navigationTest,
		window,
		doc,
		region,
		host,
		original,
		panel,
		created,
		updates,
		get destroyed() {
			return destroyed;
		},
		flushMicrotasks() {
			while (microtasks.length > 0) {
				microtasks.shift()();
			}
		},
		fire(type, event = {}) {
			(listeners.get(type) || []).forEach((fn) =>
				fn({ target: doc.body, detail: {}, ...event })
			);
		},
	};
}

test('mounting adds the indicator behavior once and leaves server links untouched', () => {
	const f = fixture();
	f.host.scrollLeft = 20;
	f.api.mountNavigation(f.host, true);
	assert.equal(f.api.roots.has(f.host), true);
	assert.deepEqual(f.created, [f.host]);
	assert.deepEqual(f.host.children, f.original);
	assert.equal(f.host.scrollLeft, 20);
	f.api.mountNavigation(f.host, true);
	assert.equal(f.created.length, 1, 'a host is mounted only once');
});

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

test('committing a provider task moves aria-current and the indicator without replacing links', () => {
	const f = fixture();
	assert.equal(
		f.api.setNavigationCurrent(f.region, 'repositories'),
		undefined,
		'unmounted navigation leaves the caller to write native state'
	);
	f.api.mountNavigation(f.host, true);
	const [status, repositories] = f.original.map((li) => li.children[0]);
	repositories.focus();

	assert.equal(
		f.api.setNavigationCurrent(f.region, 'repositories'),
		repositories
	);
	assert.equal(repositories.getAttribute('aria-current'), 'page');
	assert.equal(repositories.matches('.current'), true);
	assert.equal(status.getAttribute('aria-current'), null);
	assert.equal(status.matches('.current'), false);
	assert.deepEqual(f.updates, [{ animate: true, afterPaint: true }]);
	assert.equal(f.doc.activeElement, repositories, 'focus is not moved');
	assert.deepEqual(f.host.children, f.original, 'nodes are never replaced');

	assert.equal(f.api.setNavigationCurrent(f.region, 'unknown'), null);
	assert.equal(repositories.getAttribute('aria-current'), null);
	assert.equal(status.getAttribute('aria-current'), null);
});

test('panel cleanup leaves navigation mounted; restoring destroys only the behavior', () => {
	const f = fixture();
	f.api.mountNavigation(f.host, true);
	f.api.cleanup(f.panel);
	assert.equal(f.api.roots.has(f.host), true);
	assert.equal(f.destroyed, 0);

	f.api.setNavigationCurrent(f.region, 'repositories');
	f.api.restoreAll([f.host]);
	assert.equal(f.api.roots.has(f.host), false);
	assert.equal(f.destroyed, 1);
	assert.deepEqual(f.host.children, f.original);
	assert.equal(
		f.original[1].children[0].getAttribute('aria-current'),
		'page',
		'the committed native state survives cleanup'
	);
});

test('mounting is not deferred by pointer, key or busy state because no node is replaced', () => {
	const f = fixture();
	f.fire('pointerdown');
	f.fire('keydown', { key: 'Enter' });
	f.region.setAttribute('aria-busy', 'true');
	const firstLink = f.host.children[0].children[0];
	firstLink.focus();
	f.api.mountNavigation(f.host, true);
	assert.equal(f.api.roots.has(f.host), true);
	assert.equal(f.doc.activeElement, firstLink);
});

test('initialize mounts Admin Shell section navigation when the outer shell is a div', () => {
	const f = fixture();
	const shell = f.doc.body.appendChild(
		new f.doc.body.constructor('div', { class: 'ran-admin-shell' })
	);
	const nav = shell.appendChild(
		new f.doc.body.constructor('nav', {
			class: 'ran-admin-shell__navigation',
		})
	);
	nav.appendChild(
		new f.doc.body.constructor('a', { 'aria-current': 'page' })
	);
	f.doc.body.appendChild(
		new f.doc.body.constructor('div', {
			class: 'wrap ran-booster-admin',
			'data-ran-booster-shell-navigation': '',
		})
	);

	f.api.initialize(f.doc.body);
	f.flushMicrotasks();
	assert.equal(f.api.roots.has(nav), true);
	assert.deepEqual(f.created, [nav]);
});
