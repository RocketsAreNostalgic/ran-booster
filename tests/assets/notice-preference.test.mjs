import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/notice-preference.js', import.meta.url),
	'utf8'
);
const announceSource = fs.readFileSync(
	new URL('../../assets/ran-booster-announce.js', import.meta.url),
	'utf8'
);
// Load the real shared helper over a recording wp.a11y.speak.
function withAnnounce(window, announcements = []) {
	window.wp = {
		a11y: {
			speak: (message, politeness) =>
				announcements.push({ message, politeness }),
		},
	};
	vm.runInNewContext(announceSource, { window });
	return announcements;
}
function setup(kind, fetch, mounted = false) {
	let handler;
	const errors = [];
	const lifecycle = [];
	const content = { append: (node) => errors.push(node) };
	const buttons = [{ disabled: false }, { disabled: true }];
	const notice = {
		dataset: {
			ranBoosterNoticeState:
				kind === 'development-safety' ? '' : 'signed-event',
			ranBoosterNoticeScope: 'booster',
		},
		attributes: {},
		setAttribute(name, value) {
			this.attributes[name] = value;
		},
		removeAttribute(name) {
			delete this.attributes[name];
		},
		querySelectorAll() {
			return buttons;
		},
		ownerDocument: {},
		removed: false,
		contains() {
			return false;
		},
		remove() {
			this.removed = true;
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-ui-notice-content]') {
				return mounted ? content : null;
			}
			return errors[0];
		},
		dispatchEvent(event) {
			lifecycle.push({
				type: event.type,
				bubbles: event.bubbles,
				connected: !this.removed,
			});
		},
		append(node) {
			errors.push(node);
		},
	};
	const config = {
		ajaxUrl: '/ajax',
		action: kind,
		nonce: 'nonce',
		errorMessage: 'Localized fallback',
	};
	const document = {
		addEventListener(type, callback, capture) {
			if (type === 'click') {
				assert.equal(capture, true);
				handler = callback;
			}
		},
		querySelectorAll() {
			return [];
		},
		createElement() {
			return {
				dataset: {},
				setAttribute(name, value) {
					this[name] = value;
				},
			};
		},
	};
	const window = {
		fetch,
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.bubbles = options.bubbles;
			}
		},
		ranBoosterCredentialExpiryNotice: config,
		ranBoosterBackgroundFailureNotice: config,
		ranBoosterDevelopmentSafetyNotice: config,
		ranBoosterCoreDevelopmentNotice: config,
	};
	const announcements = withAnnounce(window);
	vm.runInNewContext(source, {
		window,
		document,
		URLSearchParams,
		WeakSet,
		Error,
	});
	function click(mode) {
		const button = {
			getAttribute() {
				return null;
			},
			setAttribute() {},
			removeAttribute() {},
			dataset: mode ? { ranBoosterNoticePreferenceMode: mode } : {},
			closest(selector) {
				return selector.includes(kind) ? notice : null;
			},
		};
		const event = {
			target: {
				closest() {
					return button;
				},
			},
			preventDefault() {},
			stopImmediatePropagation() {},
		};
		handler(event);
	}
	return {
		click,
		notice,
		errors,
		buttons,
		content,
		lifecycle,
		announcements,
	};
}
const flush = () => new Promise((resolve) => setImmediate(resolve));
for (const [kind, mode, expected] of [
	['credential-expiry', undefined, 'dismiss'],
	['credential-expiry', 'snooze', 'snooze'],
	['background-failure', undefined, 'acknowledge'],
	['development-safety', undefined, 'acknowledge'],
	['core-development-notice', undefined, 'acknowledge'],
]) {
	test(`${kind} ${expected} waits for success and blocks duplicate clicks`, async () => {
		let resolve;
		const requests = [];
		const state = setup(kind, (url, options) => {
			requests.push(options);
			return new Promise((done) => {
				resolve = done;
			});
		});
		state.click(mode);
		state.click(mode);
		assert.equal(requests.length, 1);
		assert.equal(
			new URLSearchParams(requests[0].body).get('mode'),
			expected
		);
		assert.equal(state.notice.removed, false);
		assert.equal(state.notice.attributes['aria-busy'], 'true');
		assert.deepEqual(
			state.buttons.map((item) => item.disabled),
			[true, true]
		);
		const body = new URLSearchParams(requests[0].body);
		if (kind !== 'development-safety') {
			assert.equal(body.get('state'), 'signed-event');
		} else {
			assert.equal(body.has('state'), false);
		}
		if (kind === 'credential-expiry') {
			assert.equal(body.get('scope'), 'booster');
		} else {
			assert.equal(body.has('scope'), false);
		}
		resolve({ ok: true, json: async () => ({ success: true }) });
		await flush();
		assert.equal(state.notice.removed, true);
	});
}
for (const [name, fetch] of [
	[
		'HTTP error',
		async () => ({
			ok: false,
			json: async () => ({
				success: false,
				data: { message: 'Server says no' },
			}),
		}),
	],
	[
		'server error',
		async () => ({
			ok: true,
			json: async () => ({
				success: false,
				data: { message: 'Try again' },
			}),
		}),
	],
	[
		'invalid JSON',
		async () => ({
			ok: false,
			json: async () => {
				throw new Error('parse');
			},
		}),
	],
	[
		'network error',
		async () => {
			throw new Error('Offline');
		},
	],
]) {
	test(`${name} keeps notice visible and enables retry`, async () => {
		let calls = 0;
		const state = setup('credential-expiry', (...args) => {
			calls++;
			return fetch(...args);
		});
		state.click();
		await flush();
		assert.equal(state.notice.removed, false);
		const messages = {
			'HTTP error': 'Server says no',
			'server error': 'Try again',
		};
		assert.equal(
			state.errors[0].textContent,
			messages[name] || 'Localized fallback'
		);
		assert.equal(state.notice.attributes['aria-busy'], undefined);
		assert.deepEqual(
			state.buttons.map((item) => item.disabled),
			[false, true]
		);
		state.click();
		assert.equal(state.errors[0].textContent, '');
		await flush();
		assert.equal(calls, 2);
	});
}

function developmentLifecycle(
	fetch,
	headingId = 'ran-booster-onboarding-heading'
) {
	const handlers = {};
	let current;
	const heading = {
		attributes: {},
		setAttribute(name, value) {
			this.attributes[name] = value;
		},
		focus() {
			this.ownerDocument.activeElement = this;
		},
	};
	const document = {
		activeElement: null,
		addEventListener(type, callback) {
			(handlers[type] ||= []).push(callback);
		},
		querySelectorAll() {
			return current && !current.removed ? [current] : [];
		},
		getElementById(id) {
			return headingId && id === headingId ? heading : null;
		},
		querySelector(selector) {
			assert.equal(selector, '#wpbody-content h1');
			return heading;
		},
		createElement() {
			return {
				dataset: {},
				setAttribute(name, value) {
					this[name] = value;
				},
			};
		},
	};
	heading.ownerDocument = document;
	const window = {
		fetch,
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.bubbles = options.bubbles;
			}
		},
		ranBoosterDevelopmentSafetyNotice: {
			ajaxUrl: '/ajax',
			action: 'acknowledge',
			nonce: 'nonce',
			errorMessage: 'Retry',
		},
	};
	window.ranBoosterCoreDevelopmentNotice =
		window.ranBoosterDevelopmentSafetyNotice;
	withAnnounce(window);
	const context = { window, document, URLSearchParams, WeakSet, Error };
	function mount(
		version = 'local-development-v2',
		kind = 'development-safety'
	) {
		const button = {
			attributes: {},
			getAttribute(name) {
				return this.attributes[name] ?? null;
			},
			setAttribute(name, value) {
				this.attributes[name] = value;
			},
			removeAttribute(name) {
				delete this.attributes[name];
			},
			hidden: true,
			style: { display: 'none' },
			ownerDocument: document,
			_disabled: false,
			get disabled() {
				return this._disabled;
			},
			set disabled(value) {
				this._disabled = value;
				if (value && this.ownerDocument.activeElement === this) {
					this.ownerDocument.activeElement = null;
				}
			},
			dataset: {},
			closest: () => current,
		};
		const notice = {
			ownerDocument: document,
			dataset: { ranBoosterNoticeState: version },
			removed: false,
			error: null,
			setAttribute() {},
			removeAttribute() {},
			querySelectorAll() {
				return [button];
			},
			querySelector(selector) {
				return selector === '.notice-dismiss' ? button : this.error;
			},
			append(error) {
				this.error = error;
			},
			contains(element) {
				return element === button;
			},
			remove() {
				this.removed = true;
			},
			dispatchEvent() {},
		};
		button.closest = (selector) =>
			selector.includes(kind) ? notice : null;
		current = notice;
		return { notice, button };
	}
	function fire(type) {
		for (const handler of handlers[type] || []) {
			handler({});
		}
	}
	function click(button) {
		for (const handler of handlers.click || []) {
			handler({
				target: { closest: () => button },
				preventDefault() {},
				stopImmediatePropagation() {},
			});
		}
	}
	function init() {
		vm.runInNewContext(source, context);
	}
	return { mount, fire, click, init, document, heading, handlers };
}

test('development initialization is once per document and reveals the existing button', () => {
	const state = developmentLifecycle(() => {});
	const { button } = state.mount();
	state.init();
	state.init();
	assert.equal(button.hidden, false);
	assert.equal(button.style.display, '');
	assert.equal(state.handlers.click.length, 1);
	assert.equal(state.handlers['htmx:load'].length, 1);
});

test('confirmed development acknowledgement restores focus and suppresses cached same event', async () => {
	const state = developmentLifecycle(async () => ({
		ok: true,
		json: async () => ({ success: true }),
	}));
	const first = state.mount();
	state.init();
	state.document.activeElement = first.button;
	state.click(first.button);
	await flush();
	assert.equal(first.notice.removed, true);
	assert.equal(state.document.activeElement, state.heading);
	assert.equal(state.heading.attributes.tabindex, '-1');
	const restored = state.mount();
	state.fire('htmx:historyRestore');
	assert.equal(restored.notice.removed, true);
	const newer = state.mount('local-development-v3');
	state.fire('htmx:load');
	assert.equal(newer.notice.removed, false);
	assert.equal(newer.button.hidden, false);
});

test('source-checkout dismissal posts its own state, removes the notice and moves focus to the page heading', async () => {
	const bodies = [];
	const state = developmentLifecycle(async (url, options) => {
		bodies.push(new URLSearchParams(options.body));
		return { ok: true, json: async () => ({ success: true }) };
	}, null);
	const first = state.mount('source-checkout-v1', 'core-development-notice');
	state.init();
	assert.equal(first.button.hidden, false);
	state.document.activeElement = first.button;
	state.click(first.button);
	await flush();
	assert.equal(bodies[0].get('state'), 'source-checkout-v1');
	assert.equal(bodies[0].get('mode'), 'acknowledge');
	assert.equal(first.notice.removed, true);
	assert.equal(state.document.activeElement, state.heading);
	const restored = state.mount(
		'source-checkout-v1',
		'core-development-notice'
	);
	state.fire('htmx:historyRestore');
	assert.equal(restored.notice.removed, true);
});

test('install reminder dismissal restores focus to the package create heading without hiding onboarding', async () => {
	const bodies = [];
	const state = developmentLifecycle(async (url, options) => {
		bodies.push(new URLSearchParams(options.body));
		return { ok: true, json: async () => ({ success: true }) };
	}, 'ran-booster-package-create-heading');
	const install = state.mount('local-development-install-v1');
	state.init();
	state.document.activeElement = install.button;
	state.click(install.button);
	await flush();
	assert.equal(bodies[0].get('state'), 'local-development-install-v1');
	assert.equal(install.notice.removed, true);
	assert.equal(state.document.activeElement, state.heading);
	assert.equal(state.heading.attributes.tabindex, '-1');
	const onboarding = state.mount('local-development-onboarding-v1');
	state.fire('htmx:load');
	assert.equal(onboarding.notice.removed, false);
	assert.equal(onboarding.button.hidden, false);
});

test('delayed success affects its original event and does not steal focus', async () => {
	let resolve;
	const state = developmentLifecycle(
		() =>
			new Promise((done) => {
				resolve = done;
			})
	);
	const first = state.mount();
	state.init();
	state.click(first.button);
	const newer = state.mount('local-development-v3');
	const elsewhere = {};
	state.document.activeElement = elsewhere;
	resolve({ ok: true, json: async () => ({ success: true }) });
	await flush();
	assert.equal(first.notice.removed, true);
	assert.equal(newer.notice.removed, false);
	assert.equal(state.document.activeElement, elsewhere);
	state.fire('htmx:historyRestore');
	assert.equal(newer.notice.removed, false);
});

test('failed development acknowledgement remains retryable and is not remembered', async () => {
	let calls = 0;
	const state = developmentLifecycle(async () => ({
		ok: ++calls > 1,
		json: async () => ({ success: calls > 1 }),
	}));
	const first = state.mount();
	state.init();
	state.click(first.button);
	await flush();
	assert.equal(first.notice.removed, false);
	assert.equal(first.notice.error.textContent, 'Retry');
	assert.equal(first.button.disabled, false);
	const restored = state.mount();
	state.fire('htmx:historyRestore');
	assert.equal(restored.notice.removed, false);
	state.click(restored.button);
	await flush();
	assert.equal(restored.notice.removed, true);
});

test('delayed success removes a mounted restore of the same event and restores its focus', async () => {
	let resolve;
	const state = developmentLifecycle(
		() =>
			new Promise((done) => {
				resolve = done;
			})
	);
	const first = state.mount();
	state.init();
	state.click(first.button);
	const restored = state.mount();
	state.fire('htmx:historyRestore');
	state.document.activeElement = restored.button;
	resolve({ ok: true, json: async () => ({ success: true }) });
	await flush();
	assert.equal(first.notice.removed, true);
	assert.equal(restored.notice.removed, true);
	assert.equal(state.document.activeElement, state.heading);
});

test('pending development dismissal retains focus and blocks duplicate activation', async () => {
	let resolve;
	let calls = 0;
	const state = developmentLifecycle(() => {
		calls++;
		return new Promise((done) => {
			resolve = done;
		});
	});
	const { notice, button } = state.mount();
	state.init();
	state.document.activeElement = button;
	state.click(button);
	state.click(button);
	assert.equal(calls, 1);
	assert.equal(button.disabled, false);
	assert.equal(button.getAttribute('aria-disabled'), 'true');
	assert.equal(state.document.activeElement, button);
	resolve({ ok: true, json: async () => ({ success: true }) });
	await flush();
	assert.equal(notice.removed, true);
	assert.equal(state.document.activeElement, state.heading);
	assert.equal(button.getAttribute('aria-disabled'), null);
});

test('owned dismissal schedules Notice cleanup while the host remains connected', async () => {
	const state = setup(
		'credential-expiry',
		async () => ({
			ok: true,
			json: async () => ({ success: true }),
		}),
		true
	);
	state.click();
	await flush();
	assert.deepEqual(state.lifecycle, [
		{
			type: 'ran-booster:ui-notice-update',
			bubbles: true,
			connected: true,
		},
	]);
	assert.equal(state.notice.removed, true);
});

test('dismissal failures remain in the retained Notice content and reuse the same message on retry', async () => {
	const state = setup(
		'credential-expiry',
		async () => ({
			ok: false,
			json: async () => ({
				success: false,
				data: { message: 'Try again' },
			}),
		}),
		true
	);
	state.notice.append = () => {
		throw new Error('Do not append outside the mounted content.');
	};
	state.click();
	await flush();
	const original = state.errors[0];
	assert.equal(original.textContent, 'Try again');
	assert.equal(original.role, undefined);
	state.click();
	await flush();
	assert.equal(state.errors.length, 1);
	assert.equal(state.errors[0], original);
	// Each failure is spoken once, assertively, through the shared helper.
	assert.deepEqual(state.announcements, [
		{ message: 'Try again', politeness: 'assertive' },
		{ message: 'Try again', politeness: 'assertive' },
	]);
	assert.equal(state.notice.removed, false);
	assert.deepEqual(state.lifecycle, []);
});

test('expiry and failure dismiss buttons reveal only when their dismissal config is localized', () => {
	const makeNotice = () => {
		const button = { hidden: true, style: { display: 'none' } };
		return {
			button,
			notice: {
				dataset: { ranBoosterNoticeState: 'state-1' },
				querySelector: (selector) =>
					selector === '.notice-dismiss' ? button : null,
			},
		};
	};
	const expiry = makeNotice();
	const failure = makeNotice();
	const handlers = {};
	const document = {
		addEventListener(type, callback) {
			(handlers[type] ||= []).push(callback);
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-credential-expiry-notice]') {
				return [expiry.notice];
			}
			if (selector === '[data-ran-booster-background-failure-notice]') {
				return [failure.notice];
			}
			return [];
		},
	};
	const window = {
		ranBoosterBackgroundFailureNotice: {
			ajaxUrl: '/ajax',
			action: 'failure',
			nonce: 'nonce',
			errorMessage: 'Retry',
		},
	};
	withAnnounce(window);
	vm.runInNewContext(source, {
		window,
		document,
		URLSearchParams,
		WeakSet,
		Error,
	});
	assert.equal(
		expiry.button.hidden,
		true,
		'expiry dismiss stays hidden when ranBoosterCredentialExpiryNotice is not localized'
	);
	assert.equal(expiry.button.style.display, 'none');
	assert.equal(failure.button.hidden, false);
	assert.equal(failure.button.style.display, '');

	window.ranBoosterCredentialExpiryNotice = {
		ajaxUrl: '/ajax',
		action: 'expiry',
		nonce: 'nonce',
		errorMessage: 'Retry',
	};
	for (const handler of handlers['htmx:load'] || []) {
		handler({});
	}
	assert.equal(expiry.button.hidden, false);
	assert.equal(expiry.button.style.display, '');
});

for (const [kind, mode] of [
	['credential-expiry', 'dismiss'],
	['credential-expiry', 'snooze'],
	['background-failure', 'acknowledge'],
]) {
	test(`${kind} ${mode} keeps focus via aria-disabled while pending and hands focus to h1 on removal`, async () => {
		let resolve;
		const handlers = {};
		const heading = {
			attributes: {},
			setAttribute(name, value) {
				this.attributes[name] = value;
			},
			focus() {
				doc.activeElement = this;
			},
		};
		const doc = {
			activeElement: null,
			addEventListener(type, callback) {
				(handlers[type] ||= []).push(callback);
			},
			querySelectorAll() {
				return [];
			},
			getElementById() {
				return null;
			},
			querySelector(selector) {
				return selector === '#wpbody-content h1' ? heading : null;
			},
			createElement() {
				return { dataset: {} };
			},
		};
		const activeButton = {
			attributes: {},
			dataset: { ranBoosterNoticePreferenceMode: mode },
			_disabled: false,
			get disabled() {
				return this._disabled;
			},
			set disabled(value) {
				this._disabled = value;
				if (value && doc.activeElement === this) {
					doc.activeElement = null;
				}
			},
			getAttribute(name) {
				return this.attributes[name] ?? null;
			},
			setAttribute(name, value) {
				this.attributes[name] = value;
			},
			removeAttribute(name) {
				delete this.attributes[name];
			},
		};
		const siblingButton = { disabled: false };
		const notice = {
			ownerDocument: doc,
			dataset: {
				ranBoosterNoticeState: 'signed-state',
				ranBoosterNoticeScope: 'booster',
			},
			removed: false,
			setAttribute() {},
			removeAttribute() {},
			querySelectorAll() {
				return [activeButton, siblingButton];
			},
			querySelector() {
				return null;
			},
			contains(node) {
				return node === activeButton;
			},
			dispatchEvent() {},
			remove() {
				this.removed = true;
			},
		};
		activeButton.closest = (selector) =>
			selector.includes(kind) ? notice : null;
		const config = {
			ajaxUrl: '/ajax',
			action: kind,
			nonce: 'nonce',
			errorMessage: 'Failed',
		};
		const window = {
			fetch: () =>
				new Promise((done) => {
					resolve = done;
				}),
			CustomEvent: class {
				constructor(type, options) {
					this.type = type;
					this.bubbles = options.bubbles;
				}
			},
			ranBoosterCredentialExpiryNotice: config,
			ranBoosterBackgroundFailureNotice: config,
		};
		withAnnounce(window);
		vm.runInNewContext(source, {
			window,
			document: doc,
			URLSearchParams,
			WeakSet,
			Error,
		});

		doc.activeElement = activeButton;
		handlers.click[0]({
			target: { closest: () => activeButton },
			preventDefault() {},
			stopImmediatePropagation() {},
		});

		assert.equal(activeButton.disabled, false);
		assert.equal(activeButton.getAttribute('aria-disabled'), 'true');
		assert.equal(siblingButton.disabled, true);
		assert.equal(doc.activeElement, activeButton);

		resolve({ ok: true, json: async () => ({ success: true }) });
		await flush();

		assert.equal(notice.removed, true);
		assert.equal(doc.activeElement, heading);
		assert.equal(heading.attributes.tabindex, '-1');
		assert.equal(activeButton.getAttribute('aria-disabled'), null);
	});
}
