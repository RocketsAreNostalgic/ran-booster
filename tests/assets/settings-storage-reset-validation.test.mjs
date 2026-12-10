import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-settings.js', import.meta.url),
	'utf8'
);

function createResetHarness({
	expected = 'RESET EMPTY STORAGE',
	errorMessage = 'Type RESET EMPTY STORAGE exactly to confirm resetting credential storage.',
	initialInvalid = false,
	collapsed = false,
} = {}) {
	const listeners = new Map();
	const on = (name, fn) =>
		listeners.set(name, [...(listeners.get(name) || []), fn]);

	let triggerClicks = 0;
	let expanded = collapsed ? 'false' : 'true';
	const trigger = {
		getAttribute: (name) => (name === 'aria-expanded' ? expanded : null),
		click() {
			triggerClicks += 1;
			expanded = 'true';
		},
	};
	const cardHost = {
		parentElement: null,
		querySelector(selector) {
			if (selector === '[role="button"]') {
				return trigger;
			}
			return null;
		},
	};

	const indicatorSpan = { textContent: initialInvalid ? errorMessage : '' };
	const indicator = {
		id: 'ran-booster-reset-confirmation-error',
		hidden: !initialInvalid,
		querySelector: (selector) =>
			selector === 'span' ? indicatorSpan : null,
	};

	const inputAttrs = new Map([
		['data-ran-booster-reset-confirmation', expected],
		['pattern', expected],
		['data-error-target', indicator.id],
		['data-error-message', errorMessage],
		[
			'aria-describedby',
			initialInvalid
				? `${indicator.id} ran-booster-reset-confirmation-help`
				: 'ran-booster-reset-confirmation-help',
		],
	]);
	if (initialInvalid) {
		inputAttrs.set('aria-invalid', 'true');
	}

	let focusCount = 0;
	const body = { classList: { add() {} } };
	const doc = {
		activeElement: body,
		body,
		addEventListener: on,
		querySelectorAll: () => [],
		querySelector(selector) {
			if (
				selector ===
					'[data-ran-booster-storage-reset-form] [data-ran-booster-reset-confirmation][aria-invalid="true"]' &&
				input.getAttribute('aria-invalid') === 'true'
			) {
				return input;
			}
			return null;
		},
		getElementById: (id) => (id === indicator.id ? indicator : null),
	};
	const input = {
		id: 'ran-booster-reset-confirmation',
		value: '',
		ownerDocument: doc,
		getAttribute: (name) => inputAttrs.get(name) ?? null,
		hasAttribute: (name) => inputAttrs.has(name),
		setAttribute: (name, value) => inputAttrs.set(name, String(value)),
		removeAttribute: (name) => inputAttrs.delete(name),
		closest: (selector) =>
			selector === '[data-ran-booster-ui-disclosure="settings-card"]'
				? cardHost
				: null,
		focus() {
			focusCount += 1;
			doc.activeElement = input;
		},
	};

	const form = {
		hasAttribute: (name) => name === 'data-ran-booster-storage-reset-form',
		closest: () => null,
		querySelector: (selector) =>
			selector === '[data-ran-booster-reset-confirmation]' ? input : null,
	};

	const window = {
		document: doc,
		location: { hash: '' },
		addEventListener() {},
		ranBoosterAnnounce() {},
	};

	vm.runInNewContext(source, {
		window,
		document: doc,
		FormData: class {},
		Event: class {},
		CustomEvent: class {},
		queueMicrotask,
		setTimeout,
	});

	const fire = (name, target) => {
		const event = {
			target,
			defaultPrevented: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopImmediatePropagation() {},
		};
		for (const fn of listeners.get(name) || []) {
			fn(event);
		}
		return event;
	};

	return {
		fire,
		form,
		input,
		indicator,
		indicatorSpan,
		document: doc,
		getFocusCount: () => focusCount,
		getTriggerClicks: () => triggerClicks,
	};
}

test('invalid storage-reset submit prevents submission, shows ValidityIndicator, reveals card, and focuses input', () => {
	const harness = createResetHarness({ collapsed: true });
	harness.input.value = 'reset empty storage';

	const submit = harness.fire('submit', harness.form);

	assert.equal(submit.defaultPrevented, true);
	assert.equal(harness.indicator.hidden, false);
	assert.equal(
		harness.indicatorSpan.textContent,
		'Type RESET EMPTY STORAGE exactly to confirm resetting credential storage.'
	);
	assert.equal(harness.input.getAttribute('aria-invalid'), 'true');
	assert.equal(
		harness.input.getAttribute('aria-describedby'),
		'ran-booster-reset-confirmation-error ran-booster-reset-confirmation-help'
	);
	assert.equal(harness.getTriggerClicks(), 1);
	assert.equal(harness.getFocusCount(), 1);
	assert.equal(harness.document.activeElement, harness.input);

	// Editing the input clears the shown field error while preserving the help description.
	harness.input.value = 'RESET';
	harness.fire('input', harness.input);

	assert.equal(harness.indicator.hidden, true);
	assert.equal(harness.indicatorSpan.textContent, '');
	assert.equal(harness.input.getAttribute('aria-invalid'), null);
	assert.equal(
		harness.input.getAttribute('aria-describedby'),
		'ran-booster-reset-confirmation-help'
	);
});

test('exact storage-reset confirmation phrase allows submission', () => {
	const harness = createResetHarness();
	harness.input.value = 'RESET EMPTY STORAGE';

	const submit = harness.fire('submit', harness.form);

	assert.equal(submit.defaultPrevented, false);
	assert.equal(harness.indicator.hidden, true);
	assert.equal(harness.input.getAttribute('aria-invalid'), null);
});

test('server-rendered invalid storage-reset input reveals its card and receives focus on load', () => {
	const harness = createResetHarness({
		initialInvalid: true,
		collapsed: true,
	});

	assert.equal(harness.getTriggerClicks(), 1);
	assert.equal(harness.getFocusCount(), 1);
	assert.equal(harness.document.activeElement, harness.input);
});
