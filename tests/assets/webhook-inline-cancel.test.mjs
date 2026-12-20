import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `The ${name} function must exist.`);
	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}
	assert.notEqual(end, -1, `The ${name} function must be complete.`);
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

function createHarness({
	cancelHref = '',
	openDialog = null,
	initialHidden = true,
} = {}) {
	let cancelHandler = null;
	let openHandler = null;
	let dialogCloseCalls = 0;
	let resetCalls = 0;
	let triggerFocusCalls = 0;

	const cancel = {
		href: cancelHref,
		addEventListener(type, handler) {
			if (type === 'click') {
				cancelHandler = handler;
			}
		},
	};
	const trigger = {
		dataset: {},
		addEventListener(type, handler) {
			if (type === 'click') {
				openHandler = handler;
			}
		},
		focus() {
			triggerFocusCalls += 1;
		},
	};
	const form = {
		elements: { 'ran_booster[label]': { focus() {} } },
		querySelector(selector) {
			if (selector === '[data-dialog-footer]') {
				return {
					querySelector: (s) =>
						s === '[data-webhook-cancel]' ? cancel : null,
				};
			}
			return null;
		},
	};
	const modal = {
		hidden: initialHidden,
		dataset: {},
		querySelector(selector) {
			if (selector === 'form') {
				return form;
			}
			if (selector === '.ran-booster-dialog__title') {
				return { textContent: 'Add webhook secret' };
			}
			return null;
		},
	};

	const initWebhookSecretDialog = loadFunction('initWebhookSecretDialog', {
		document: {
			querySelector: (s) =>
				s === '[data-credential-modal="webhook"]' ? modal : null,
			querySelectorAll: (s) =>
				s === '.ran-booster-open-credential-modal[data-modal="webhook"]'
					? [trigger]
					: [],
		},
		window: openDialog
			? {
					ranBoosterOpenDialog(_btn, _content, options) {
						return openDialog(() => {
							dialogCloseCalls += 1;
							options.onClose?.();
						});
					},
				}
			: {},
		__: (text) => text,
		webhookSecretModalStates: new WeakMap(),
		captureModalHiddenDefaults() {},
		clearAllFieldErrors() {},
		clearFormSummaryError() {},
		bindFieldErrorValidation() {},
		validateWebhookForm: () => [],
		updateWebhookFields() {},
		clearFieldError() {},
		populateCredentialModal() {},
		resetCredentialModal() {
			resetCalls += 1;
		},
	});

	initWebhookSecretDialog();

	const fireClick = (handler) => {
		const event = {
			defaultPrevented: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		handler(event);
		return event;
	};

	return {
		modal,
		open: () => fireClick(openHandler),
		cancel: () => fireClick(cancelHandler),
		stats: () => ({ dialogCloseCalls, resetCalls, triggerFocusCalls }),
	};
}

test('webhook Cancel anchor prevents navigation when closing a JS dialog', () => {
	const h = createHarness({
		cancelHref:
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
		initialHidden: false,
		openDialog: (close) => ({ close }),
	});

	assert.equal(h.open().defaultPrevented, true);
	const cancelEvent = h.cancel();

	assert.equal(cancelEvent.defaultPrevented, true);
	assert.equal(h.stats().dialogCloseCalls, 1);
	assert.equal(h.stats().resetCalls, 1);
});

test('webhook Cancel anchor prevents navigation when closing JS-opened inline fallback', () => {
	const h = createHarness({
		cancelHref:
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
		initialHidden: true,
		openDialog: null,
	});

	assert.equal(h.open().defaultPrevented, true);
	assert.equal(h.modal.hidden, false);

	const cancelEvent = h.cancel();

	assert.equal(cancelEvent.defaultPrevented, true);
	assert.equal(h.modal.hidden, true);
	assert.equal(h.stats().resetCalls, 1);
	assert.equal(h.stats().triggerFocusCalls, 1);
});

test('server-opened inline Cancel anchor preserves href navigation when no JS dialog or trigger opened it', () => {
	const h = createHarness({
		cancelHref:
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
		initialHidden: false,
		openDialog: null,
	});

	const cancelEvent = h.cancel();

	assert.equal(cancelEvent.defaultPrevented, false);
	assert.equal(h.modal.hidden, false);
	assert.equal(h.stats().resetCalls, 0);
});
