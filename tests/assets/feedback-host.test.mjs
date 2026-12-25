import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-feedback.js', import.meta.url),
	'utf8'
);

function resolve(href) {
	try {
		const url = new URL(href, 'https://example.test/wp-admin/admin.php');
		return { href: url.href, origin: url.origin, protocol: url.protocol };
	} catch {
		return { href: '', origin: 'null', protocol: '' };
	}
}

function element(extra = {}) {
	const listeners = new Map();
	return {
		className: '',
		style: {},
		removed: false,
		isConnected: true,
		attributes: new Map(),
		listeners,
		append() {},
		remove() {
			this.removed = true;
			this.isConnected = false;
		},
		addEventListener(name, callback) {
			listeners.set(name, callback);
		},
		setAttribute(name, value) {
			this.attributes.set(name, value);
		},
		hasAttribute(name) {
			return this.attributes.has(name);
		},
		matches: () => false,
		closest: () => null,
		getClientRects: () => [{}],
		focus() {
			this.ownerDocument.activeElement = this;
		},
		...extra,
	};
}

/**
 * Run the real host source against a small fake DOM to verify security,
 * origin-filtering, tamper-resistance, and stylesheet contracts not exercised
 * by Chromium Playwright journeys (J05, J16, J17).
 *
 * @param {Object} options
 */
function build(options = {}) {
	const {
		components = true,
		cssReady = true,
		renderThrows = false,
		noRender = false,
		readyState = 'complete',
	} = options;
	const clock = 0;
	let nextTimer = 1;
	const timers = new Map();
	const documentListeners = new Map();
	const windowListeners = new Map();
	const roots = [];
	const created = [];
	const targets = new Map();
	const containers = [];
	const document = {
		readyState,
		activeElement: null,
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-feedback]') {
				return containers.filter((container) => !container.removed);
			}
			if (
				selector === '[data-ran-booster-ui-notice][data-feedback-key]'
			) {
				return [];
			}
			return options.candidates?.(selector) ?? [];
		},
		getElementById: (id) => targets.get(id) ?? null,
		querySelector: (selector) => targets.get(selector) ?? null,
		createElement() {
			const node = element({ ownerDocument: document });
			node.inside = new Set();
			node.contains = (candidate) => node.inside.has(candidate);
			node.querySelector = () => (node.rendered ? {} : null);
			created.push(node);
			return node;
		},
		addEventListener(name, callback) {
			documentListeners.set(name, callback);
		},
		body: element(),
	};
	const wpcontent = element();
	targets.set('wpcontent', wpcontent);
	targets.set('ran-booster-notice-icons', {
		content: {
			querySelector: (selector) => ({
				cloneNode: (deep) => ({ selector, deep }),
			}),
		},
	});
	const window = {
		innerWidth: 1000,
		innerHeight: 800,
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster',
			origin: 'https://example.test',
		},
		getComputedStyle: () => ({
			paddingLeft: cssReady ? '20px' : '0px',
			backgroundColor: cssReady ? 'rgba(0, 0, 0, 0.85)' : 'transparent',
		}),
		addEventListener(name, callback) {
			windowListeners.set(name, callback);
		},
		setTimeout(callback, delay) {
			const id = nextTimer++;
			timers.set(id, { callback, at: clock + delay });
			return id;
		},
		clearTimeout(id) {
			timers.delete(id);
		},
		wp: {
			domReady(callback) {
				if (document.readyState === 'loading') {
					document.addEventListener('DOMContentLoaded', callback, {
						once: true,
					});
					return;
				}
				callback();
			},
			i18n: { __: (text) => text },
			element: {
				createElement: (component, props) => ({ component, props }),
				flushSync: (callback) => callback(),
				createRoot() {
					const root = {
						notices: [],
						unmounted: false,
						renders: 0,
						render(tree) {
							if (renderThrows) {
								throw new Error('render');
							}
							root.renders++;
							root.notices = tree.props.notices;
							root.onRemove = tree.props.onRemove;
							const host = created.findLast(
								(node) =>
									node.className ===
									'ran-booster-snackbar-host'
							);
							host.rendered =
								!noRender && root.notices.length > 0;
						},
						unmount() {
							root.unmounted = true;
						},
					};
					roots.push(root);
					return root;
				},
			},
			components: components ? { SnackbarList() {} } : {},
		},
	};
	return {
		run: () =>
			Function(
				'window',
				'document',
				'Date',
				'URL',
				source
			)(window, document, { now: () => clock }, URL),
		window,
		get feedback() {
			return window.ranBoosterFeedback;
		},
		get root() {
			return roots.at(-1);
		},
		get notices() {
			return this.root && !this.root.unmounted ? this.root.notices : [];
		},
		staticContainer(items) {
			const marks = new Set();
			const container = {
				removed: false,
				setAttribute: (name) => marks.add(name),
				hasAttribute: (name) => marks.has(name),
				items: [],
				querySelectorAll: () => [...container.items],
				querySelector: () => container.items[0] ?? null,
				remove() {
					container.removed = true;
				},
			};
			for (const spec of items) {
				const text = { textContent: spec.text };
				const link = spec.link
					? {
							textContent: spec.link.text,
							...resolve(spec.link.href),
						}
					: null;
				const itemMarks = new Set();
				const item = {
					removed: false,
					setAttribute: (name) => itemMarks.add(name),
					hasAttribute: (name) => itemMarks.has(name),
					childNodes: link ? [text, link] : [text],
					getAttribute: (name) =>
						({
							'data-feedback-key': spec.key,
							'data-intent': spec.intent,
						})[name] ?? null,
					querySelector: (selector) =>
						selector === 'a.ran-booster-feedback__activity'
							? link
							: null,
					remove() {
						item.removed = true;
						container.items = container.items.filter(
							(candidate) => candidate !== item
						);
					},
				};
				container.items.push(item);
			}
			containers.push(container);
			return container;
		},
	};
}

function boot(options) {
	const env = build(options);
	env.run();
	return env;
}

test('a link to another origin or a script URL is dropped, never made an action', () => {
	for (const href of [
		'https://evil.test/x',
		'javascript:alert(1)',
		'http://[bad',
	]) {
		const env = boot();
		env.staticContainer([
			{
				key: 'k',
				intent: 'success',
				text: 'Done.',
				link: { text: 'Open', href },
			},
		]);
		env.feedback.consume();
		assert.deepEqual(env.notices[0].actions, [], href);
	}
});

test('the Activity action needs an http or https link on this origin', () => {
	for (const href of [
		'blob:https://example.test/abc',
		'ftp://example.test/x',
	]) {
		const env = boot();
		env.staticContainer([
			{
				key: 'k',
				intent: 'success',
				text: 'Done.',
				link: { text: 'Open', href },
			},
		]);
		env.feedback.consume();
		assert.deepEqual(env.notices[0].actions, [], href);
	}
});

test('the message is only the fixed item text, not the URL, storage or any other source', () => {
	assert.doesNotMatch(
		source.slice(
			0,
			source.indexOf(
				"document.addEventListener('htmx:historyItemCreated'"
			)
		),
		/location\.(search|hash)|URLSearchParams|document\.cookie|localStorage|sessionStorage|innerHTML|insertAdjacentHTML|fetch\(|XMLHttpRequest/
	);
	const env = boot();
	env.window.location.search = '?message=Injected';
	env.staticContainer([{ key: 'k', intent: 'success', text: 'Fixed copy.' }]);
	env.feedback.consume();
	assert.equal(env.notices[0].content, 'Fixed copy.');
});

test('the public entry cannot be replaced or changed', () => {
	const env = boot();
	const descriptor = Object.getOwnPropertyDescriptor(
		env.window,
		'ranBoosterFeedback'
	);
	assert.equal(descriptor.writable, false);
	assert.equal(descriptor.configurable, false);
	assert.equal(Object.isFrozen(descriptor.value), true);
	assert.throws(() => {
		'use strict';
		env.window.ranBoosterFeedback = {};
	});
});

test('no stylesheet rule hides a feedback result: a coded notice is the only element', () => {
	const css = fs.readFileSync(
		new URL(
			'../../assets/ran-booster/25-admin-primitives.css',
			import.meta.url
		),
		'utf8'
	);
	assert.doesNotMatch(css, /data-feedback-target/);
	assert.doesNotMatch(
		css,
		/\.ran-booster-feedback__item[^{]*\{[^}]*display:\s*none/
	);
	assert.doesNotMatch(source, /data-feedback-target/);
});

test('package update progress and Transporter apply/review results never call ranBoosterFeedback', () => {
	// R9: Package update progress and Transporter Apply results stay local (only Download Blueprint toasts via ranBoosterFeedback),
	// backing tests/e2e/journeys/j16-step3-install-transporter-feedback.spec.mjs Test 4.
	const packagesJs = fs.readFileSync(
		new URL('../../assets/ran-booster-packages.js', import.meta.url),
		'utf8'
	);
	assert.doesNotMatch(
		packagesJs,
		/ranBoosterFeedback/,
		'assets/ran-booster-packages.js'
	);

	const portabilityJs = fs.readFileSync(
		new URL('../../assets/ran-booster-portability.js', import.meta.url),
		'utf8'
	);
	const previewIndex = portabilityJs.indexOf(
		'function initPortabilityPreview()'
	);
	assert.notEqual(
		previewIndex,
		-1,
		'Expected initPortabilityPreview() in assets/ran-booster-portability.js'
	);
	assert.doesNotMatch(
		portabilityJs.slice(previewIndex),
		/ranBoosterFeedback/,
		'assets/ran-booster-portability.js (apply/review)'
	);
});
