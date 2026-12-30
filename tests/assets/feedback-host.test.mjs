// Non-E2E origin-filtering, tamper-resistance, and stylesheet/static contracts
// for assets/ran-booster-feedback.js (live toast display is covered by J05, J16, J17).
import assert from 'node:assert/strict';
import test from 'node:test';
import { readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-feedback.js');

function resolve(href) {
	try {
		const url = new URL(href, 'https://example.test/wp-admin/admin.php');
		return { href: url.href, origin: url.origin, protocol: url.protocol };
	} catch {
		return { href: '', origin: 'null', protocol: '' };
	}
}

function boot(options = {}) {
	const containers = [];
	const bodyClasses = new Set();
	const docListeners = new Map();
	const spoken = [];
	let notices = [];
	let readyCallback = null;
	const node = () => ({
		className: '',
		style: {},
		append() {},
		remove() {},
		addEventListener() {},
		querySelector: () => (notices.length > 0 ? {} : null),
	});
	const body = {
		...node(),
		classList: {
			add: (name) => bodyClasses.add(name),
			contains: (name) => bodyClasses.has(name),
		},
	};
	const document = {
		readyState: options.readyState ?? 'complete',
		body,
		querySelectorAll: (sel) => {
			if (options.onQuerySelectorAll) {
				options.onQuerySelectorAll(sel);
			}
			return sel === '[data-ran-booster-feedback]'
				? containers.filter((c) => !c.removed)
				: [];
		},
		getElementById: () => node(),
		querySelector: () => null,
		createElement: () => node(),
		addEventListener(type, fn) {
			if (!docListeners.has(type)) {
				docListeners.set(type, []);
			}
			docListeners.get(type).push(fn);
		},
	};
	const wp =
		options.wp === null
			? undefined
			: {
					...(options.domReady === false
						? {}
						: {
								domReady: (cb) => {
									readyCallback = cb;
									if (options.deferDomReady) {
										return;
									}
									cb();
								},
							}),
					a11y: {
						speak: (text, politeness) =>
							spoken.push({ text, politeness }),
					},
					element: {
						createElement: (component, props) => ({
							component,
							props,
						}),
						flushSync: (cb) => cb(),
						createRoot: () => ({
							render(tree) {
								notices = tree.props.notices;
								options.onRender?.(notices);
							},
							unmount() {
								notices = [];
							},
						}),
					},
					components:
						options.snackbarList === false
							? {}
							: { SnackbarList() {} },
				};
	const window = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster',
			origin: 'https://example.test',
		},
		getComputedStyle: () => ({
			paddingLeft: '20px',
			backgroundColor: 'rgba(0, 0, 0, 0.85)',
		}),
		addEventListener() {},
		setTimeout: () => 1,
		clearTimeout() {},
		wp,
	};
	Function(
		'window',
		'document',
		'Date',
		'URL',
		source
	)(window, document, { now: () => 0 }, URL);

	return {
		window,
		document,
		bodyClasses,
		spoken,
		runDomReady() {
			readyCallback?.();
		},
		dispatchDocument(type, event = {}) {
			(docListeners.get(type) ?? []).forEach((fn) => fn(event));
		},
		get feedback() {
			return window.ranBoosterFeedback;
		},
		get notices() {
			return notices;
		},
		staticItem(spec) {
			const attrs = new Set();
			const text = { textContent: spec.text };
			const link = spec.link
				? { textContent: spec.link.text, ...resolve(spec.link.href) }
				: null;
			let active = {
				childNodes: link ? [text, link] : [text],
				hasAttribute: (name) => attrs.has(name),
				setAttribute: (name) => attrs.add(name),
				getAttribute: (name) =>
					({
						'data-feedback-key': spec.key,
						'data-intent': spec.intent,
					})[name] ?? null,
				querySelector: (sel) =>
					sel === 'a.ran-booster-feedback__activity' ? link : null,
				remove() {
					active = null;
				},
			};
			const container = {
				removed: false,
				querySelectorAll: () => (active ? [active] : []),
				querySelector: () => active,
				remove() {
					container.removed = true;
				},
			};
			containers.push(container);
			return container;
		},
	};
}

function consumeItem(spec, search = '') {
	const env = boot();
	if (search) {
		env.window.location.search = search;
	}
	env.staticItem({ key: 'k', intent: 'success', ...spec });
	env.feedback.consume();
	return env.notices[0];
}

test('Activity actions accept same-origin http/https links and drop cross-origin, script, or non-HTTP URLs', () => {
	for (const href of [
		'https://evil.test/x',
		'javascript:alert(1)',
		'http://[bad',
		'blob:https://example.test/abc',
		'ftp://example.test/x',
	]) {
		const notice = consumeItem({
			text: 'Done.',
			link: { text: 'Open', href },
		});
		assert.deepEqual(notice.actions, [], href);
	}

	const activityHref =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity';
	const allowed = consumeItem({
		text: 'Done.',
		link: { text: 'Open', href: activityHref },
	});
	assert.deepEqual(allowed.actions, [{ label: 'Open', url: activityHref }]);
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
	assert.equal(
		consumeItem({ text: 'Fixed copy.' }, '?message=Injected').content,
		'Fixed copy.'
	);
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

test('no stylesheet rule hides a feedback result and package/apply flows never call ranBoosterFeedback', () => {
	const css = readAsset('ran-booster/25-admin-primitives.css');
	assert.doesNotMatch(css, /data-feedback-target/);
	assert.doesNotMatch(
		css,
		/\.ran-booster-feedback__item[^{]*\{[^}]*display:\s*none/
	);
	assert.doesNotMatch(source, /data-feedback-target/);

	assert.doesNotMatch(
		readAsset('ran-booster-packages.js'),
		/ranBoosterFeedback/
	);
	const portabilityJs = readAsset('ran-booster-portability.js');
	const previewIndex = portabilityJs.indexOf(
		'function initPortabilityPreview()'
	);
	assert.notEqual(previewIndex, -1);
	assert.doesNotMatch(
		portabilityJs.slice(previewIndex),
		/ranBoosterFeedback/
	);
});

test('consumeLoaded removes consumed static feedback before releasing body.ran-booster-feedback-ready', () => {
	let readyDuringRender = null;
	const env = boot({
		deferDomReady: true,
		onRender() {
			readyDuringRender = env.bodyClasses.has(
				'ran-booster-feedback-ready'
			);
		},
	});
	const container = env.staticItem({
		key: 'extension_activated',
		intent: 'success',
		text: 'Extension activated.',
	});
	assert.equal(env.bodyClasses.has('ran-booster-feedback-ready'), false);

	env.runDomReady();

	assert.equal(readyDuringRender, false);
	assert.equal(container.removed, true);
	assert.equal(env.notices.length, 1);
	assert.equal(env.notices[0].content, 'Extension activated.');
	assert.equal(env.bodyClasses.has('ran-booster-feedback-ready'), true);
	assert.deepEqual(env.spoken, []);
});

test('consumeLoaded still releases body.ran-booster-feedback-ready when host is unavailable, slots are full, wp.domReady is absent, or consume throws', () => {
	// 1. SnackbarList unavailable: static item stays, spoken once, and ready class reveals it.
	const noHost = boot({ deferDomReady: true, snackbarList: false });
	const unmountedContainer = noHost.staticItem({
		key: 'general_saved',
		intent: 'success',
		text: 'Settings saved.',
	});
	noHost.runDomReady();
	assert.equal(unmountedContainer.removed, false);
	assert.equal(noHost.notices.length, 0);
	assert.equal(noHost.bodyClasses.has('ran-booster-feedback-ready'), true);
	assert.deepEqual(noHost.spoken, [
		{ text: 'Settings saved.', politeness: 'polite' },
	]);

	// 2. Snackbar slots full of 3 persistent error pointers: static success item stays and reveals.
	const full = boot({ deferDomReady: true });
	for (let i = 1; i <= 3; i += 1) {
		assert.equal(
			full.feedback.show(`Error ${i}`, {
				intent: 'error',
				target: { isConnected: true },
			}),
			true
		);
	}
	const overflowContainer = full.staticItem({
		key: 'general_saved',
		intent: 'success',
		text: 'Settings saved.',
	});
	full.runDomReady();
	assert.equal(overflowContainer.removed, false);
	assert.equal(full.notices.length, 3);
	assert.equal(full.bodyClasses.has('ran-booster-feedback-ready'), true);

	// 3. Missing wp.domReady falls back to DOMContentLoaded when loading, or runs immediately when already loaded.
	const loadingFallback = boot({ wp: null, readyState: 'loading' });
	assert.equal(
		loadingFallback.bodyClasses.has('ran-booster-feedback-ready'),
		false
	);
	loadingFallback.dispatchDocument('DOMContentLoaded');
	assert.equal(
		loadingFallback.bodyClasses.has('ran-booster-feedback-ready'),
		true
	);
	const loadedFallback = boot({ wp: null, readyState: 'complete' });
	assert.equal(
		loadedFallback.bodyClasses.has('ran-booster-feedback-ready'),
		true
	);

	// 4. Unexpected consume() error still releases the ready class via finally.
	const throwing = boot({
		deferDomReady: true,
		onQuerySelectorAll() {
			throw new Error('boom');
		},
	});
	assert.throws(() => throwing.runDomReady(), /boom/);
	assert.equal(throwing.bodyClasses.has('ran-booster-feedback-ready'), true);
});

test('HTMX afterSwap consumes swapped feedback synchronously after ready without duplicate speech', () => {
	const env = boot();
	assert.equal(env.bodyClasses.has('ran-booster-feedback-ready'), true);

	const swapped = env.staticItem({
		key: 'release_check_update',
		intent: 'success',
		text: 'Release check complete.',
	});
	env.dispatchDocument('htmx:afterSwap');

	assert.equal(swapped.removed, true);
	assert.equal(env.notices.length, 1);
	assert.equal(env.notices[0].content, 'Release check complete.');
	assert.deepEqual(env.spoken, []);
});
