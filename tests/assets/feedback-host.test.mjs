// Non-E2E origin-filtering, tamper-resistance, single-slot WPDS toast, timer/pause,
// keyboard dismiss, announcement, and progressive-enhancement contracts for
// assets/ran-booster-feedback.js (live toast display is covered by J05, J16, J17).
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

function makeElement(tagName, ownerDocument) {
	const attrs = new Map();
	const listeners = new Map();
	const el = {
		tagName: tagName.toUpperCase(),
		ownerDocument,
		parentNode: null,
		children: [],
		className: '',
		style: {},
		textContent: '',
		href: '',
		type: '',
		setAttribute(name, value) {
			attrs.set(name, String(value));
		},
		getAttribute(name) {
			return attrs.has(name) ? attrs.get(name) : null;
		},
		hasAttribute(name) {
			return attrs.has(name);
		},
		removeAttribute(name) {
			attrs.delete(name);
		},
		append(...nodes) {
			for (const child of nodes) {
				if (!child) {
					continue;
				}
				if (child.parentNode && child.parentNode !== el) {
					child.remove();
				}
				child.parentNode = el;
				el.children.push(child);
			}
		},
		replaceChildren(...nodes) {
			el.children.forEach((child) => {
				child.parentNode = null;
			});
			el.children = [];
			el.append(...nodes);
		},
		remove() {
			if (!el.parentNode) {
				return;
			}
			const list = el.parentNode.children;
			const index = list.indexOf(el);
			if (index !== -1) {
				list.splice(index, 1);
			}
			el.parentNode = null;
		},
		contains(target) {
			if (!target) {
				return false;
			}
			if (target === el) {
				return true;
			}
			return el.children.some((child) => child.contains?.(target));
		},
		addEventListener(type, fn) {
			if (!listeners.has(type)) {
				listeners.set(type, []);
			}
			listeners.get(type).push(fn);
		},
		dispatch(type, event = {}) {
			(listeners.get(type) ?? []).forEach((fn) => fn(event));
		},
		matches(selector) {
			return selector
				.split(',')
				.map((part) => part.trim())
				.some((part) => {
					if (part.startsWith('.')) {
						return el.className
							.split(/\s+/)
							.includes(part.slice(1));
					}
					return el.tagName.toLowerCase() === part.toLowerCase();
				});
		},
		querySelector(selector) {
			for (const child of el.children) {
				if (child.matches(selector)) {
					return child;
				}
				const nested = child.querySelector(selector);
				if (nested) {
					return nested;
				}
			}
			return null;
		},
		querySelectorAll(selector) {
			const found = [];
			for (const child of el.children) {
				if (child.matches(selector)) {
					found.push(child);
				}
				found.push(...child.querySelectorAll(selector));
			}
			return found;
		},
	};
	return el;
}

function boot(options = {}) {
	const containers = [];
	const bodyClasses = new Set();
	const docListeners = new Map();
	const spoken = [];
	const timers = new Map();
	let nextTimerId = 1;
	let now = 0;
	let readyCallback = null;

	const document = {
		readyState: options.readyState ?? 'complete',
		activeElement: null,
		body: null,
		querySelectorAll: (sel) => {
			if (options.onQuerySelectorAll) {
				options.onQuerySelectorAll(sel);
			}
			if (sel === '[data-ran-booster-feedback]') {
				return containers.filter((c) => !c.removed);
			}
			return document.body?.querySelectorAll(sel) ?? [];
		},
		getElementById: () => null,
		querySelector: (sel) => document.body?.querySelector(sel) ?? null,
		createElement: (tag) => makeElement(tag, document),
		addEventListener(type, fn) {
			if (!docListeners.has(type)) {
				docListeners.set(type, []);
			}
			docListeners.get(type).push(fn);
		},
	};

	const body = makeElement('body', document);
	body.classList = {
		add: (name) => bodyClasses.add(name),
		contains: (name) => bodyClasses.has(name),
	};
	document.body = body;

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
					i18n: { __: (text) => text },
					a11y: {
						speak: (text, politeness) =>
							spoken.push({ text, politeness }),
					},
				};

	const window = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster',
			origin: 'https://example.test',
		},
		innerWidth: 1280,
		innerHeight: 800,
		getComputedStyle: () =>
			options.stylesReady === false
				? { containerType: 'normal' }
				: { containerType: 'inline-size' },
		addEventListener() {},
		setTimeout(fn, delay) {
			const id = nextTimerId++;
			timers.set(id, { fn, runAt: now + delay, delay });
			return id;
		},
		clearTimeout(id) {
			timers.delete(id);
		},
		wp,
	};

	Function(
		'window',
		'document',
		'Date',
		'URL',
		source
	)(window, document, { now: () => now }, URL);

	function snackbars() {
		return body.querySelectorAll('.ran-booster-snackbar');
	}

	return {
		window,
		document,
		body,
		bodyClasses,
		spoken,
		timers,
		advance(ms) {
			now += ms;
			for (const [id, entry] of [...timers.entries()]) {
				if (entry.runAt <= now) {
					timers.delete(id);
					entry.fn();
				}
			}
		},
		runDomReady() {
			readyCallback?.();
		},
		dispatchDocument(type, event = {}) {
			(docListeners.get(type) ?? []).forEach((fn) => fn(event));
		},
		get feedback() {
			return window.ranBoosterFeedback;
		},
		get snackbars() {
			return snackbars();
		},
		get host() {
			return body.querySelector('.ran-booster-snackbar-host');
		},
		get toast() {
			return snackbars()[0] ?? null;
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
						'data-feedback-standalone': spec.standalone
							? '1'
							: null,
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
	return env.toast;
}

test('Activity actions accept same-origin http/https links and drop cross-origin, script, or non-HTTP URLs', () => {
	for (const href of [
		'https://evil.test/x',
		'javascript:alert(1)',
		'http://[bad',
		'blob:https://example.test/abc',
		'ftp://example.test/x',
	]) {
		const toast = consumeItem({
			text: 'Done.',
			link: { text: 'Open', href },
		});
		assert.equal(
			toast.querySelector('.ran-booster-snackbar__action'),
			null,
			href
		);
	}

	const activityHref =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity';
	const allowed = consumeItem({
		text: 'Done.',
		link: { text: 'Open', href: activityHref },
	});
	const action = allowed.querySelector('.ran-booster-snackbar__action');
	assert.ok(action);
	assert.equal(action.tagName, 'A');
	assert.equal(action.textContent, 'Open');
	assert.equal(action.href, activityHref);

	// Direct show() callers are also guarded against unsafe URLs.
	const direct = boot();
	direct.feedback.show('Done.', {
		action: { label: 'Injected', url: 'javascript:alert(1)' },
	});
	assert.equal(
		direct.toast.querySelector('.ran-booster-snackbar__action'),
		null
	);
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
	const toast = consumeItem({ text: 'Fixed copy.' }, '?message=Injected');
	assert.equal(
		toast.querySelector('.ran-booster-snackbar__content').textContent,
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

test('consumeLoaded removes consumed static feedback, speaks once via wp.a11y.speak without duplicate live-region roles, and releases body.ran-booster-feedback-ready', () => {
	const env = boot({ deferDomReady: true });
	const container = env.staticItem({
		key: 'extension_activated',
		intent: 'success',
		text: 'Extension activated.',
	});
	assert.equal(env.bodyClasses.has('ran-booster-feedback-ready'), false);

	env.runDomReady();

	assert.equal(container.removed, true);
	assert.equal(env.snackbars.length, 1);
	assert.equal(
		env.toast.querySelector('.ran-booster-snackbar__content').textContent,
		'Extension activated.'
	);
	// Announcements flow exclusively through wp.a11y.speak (no duplicate role="status"/aria-live).
	assert.equal(env.toast.getAttribute('role'), null);
	assert.equal(env.toast.getAttribute('aria-live'), null);
	assert.deepEqual(env.spoken, [
		{ text: 'Extension activated.', politeness: 'polite' },
	]);
	assert.equal(env.bodyClasses.has('ran-booster-feedback-ready'), true);
});

test('single-slot WPDS toast replaces active toast cleanly, pauses 10s timer on hover/focus, and supports button + Escape dismiss', () => {
	const env = boot();

	// 1. Newest result replaces active toast cleanly (solving LIMIT=3 overflow).
	for (let i = 1; i <= 3; i += 1) {
		assert.equal(
			env.feedback.show(`Error ${i}`, {
				intent: 'error',
				target: { isConnected: true },
			}),
			true
		);
	}
	assert.equal(env.snackbars.length, 1);
	assert.equal(
		env.toast.querySelector('.ran-booster-snackbar__content').textContent,
		'Error 3'
	);
	// Error pointers are silent and never auto-dismiss.
	assert.deepEqual(env.spoken, []);
	assert.equal(env.timers.size, 0);

	// A new success replaces the error pointer cleanly in the single slot.
	assert.equal(env.feedback.show('Settings saved.'), true);
	assert.equal(env.snackbars.length, 1);
	assert.equal(
		env.toast.querySelector('.ran-booster-snackbar__content').textContent,
		'Settings saved.'
	);
	assert.deepEqual(env.spoken, [
		{ text: 'Settings saved.', politeness: 'polite' },
	]);

	// 2. 10s timer pauses on pointer hover AND keyboard focus, then resumes with remaining time.
	env.advance(4000);
	assert.equal(env.snackbars.length, 1);
	env.toast.dispatch('mouseenter');
	env.advance(10000);
	assert.equal(env.snackbars.length, 1, 'Hover pauses auto-dismiss.');

	env.host.dispatch('focusin');
	env.toast.dispatch('mouseleave');
	env.advance(10000);
	assert.equal(env.snackbars.length, 1, 'Focus keeps auto-dismiss paused.');

	env.host.dispatch('focusout', { relatedTarget: null });
	env.advance(5999);
	assert.equal(env.snackbars.length, 1);
	env.advance(1);
	assert.equal(env.snackbars.length, 0, 'Remaining 6s expires cleanly.');

	// 3. Explicit dismiss button and Escape key both dismiss cleanly.
	assert.equal(env.feedback.show('Saved again.'), true);
	const dismissBtn = env.toast.querySelector(
		'.ran-booster-snackbar__dismiss'
	);
	assert.equal(dismissBtn.getAttribute('aria-label'), 'Dismiss notice');
	dismissBtn.dispatch('click');
	assert.equal(env.snackbars.length, 0);

	assert.equal(env.feedback.show('Saved a third time.'), true);
	env.host.dispatch('keydown', { key: 'Escape' });
	assert.equal(env.snackbars.length, 0);
});

test('consumeLoaded still releases body.ran-booster-feedback-ready when styles are unavailable, wp.domReady is absent, or consume throws', () => {
	// 1. Stylesheet unavailable: static item stays, spoken once, and ready class reveals it.
	const noStyles = boot({ deferDomReady: true, stylesReady: false });
	const unmountedContainer = noStyles.staticItem({
		key: 'general_saved',
		intent: 'success',
		text: 'Settings saved.',
	});
	noStyles.runDomReady();
	assert.equal(unmountedContainer.removed, false);
	assert.equal(noStyles.snackbars.length, 0);
	assert.equal(noStyles.bodyClasses.has('ran-booster-feedback-ready'), true);
	assert.deepEqual(noStyles.spoken, [
		{ text: 'Settings saved.', politeness: 'polite' },
	]);

	// 2. Missing wp.domReady falls back to DOMContentLoaded when loading, or runs immediately when already loaded.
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

	// 3. Unexpected consume() error still releases the ready class via finally.
	const throwing = boot({
		deferDomReady: true,
		onQuerySelectorAll() {
			throw new Error('boom');
		},
	});
	assert.throws(() => throwing.runDomReady(), /boom/);
	assert.equal(throwing.bodyClasses.has('ran-booster-feedback-ready'), true);
});

test('HTMX afterSwap consumes swapped feedback synchronously after ready and announces politely once', () => {
	const env = boot();
	assert.equal(env.bodyClasses.has('ran-booster-feedback-ready'), true);

	const swapped = env.staticItem({
		key: 'release_check_update',
		intent: 'success',
		text: 'Release check complete.',
	});
	env.dispatchDocument('htmx:afterSwap');

	assert.equal(swapped.removed, true);
	assert.equal(env.snackbars.length, 1);
	assert.equal(
		env.toast.querySelector('.ran-booster-snackbar__content').textContent,
		'Release check complete.'
	);
	assert.deepEqual(env.spoken, [
		{ text: 'Release check complete.', politeness: 'polite' },
	]);
});
