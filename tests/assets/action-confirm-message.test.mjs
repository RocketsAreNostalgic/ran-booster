import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const enhancedMutationsSource = fs.readFileSync(
	new URL('../../assets/ran-booster-enhanced-mutations.js', import.meta.url),
	'utf8'
);
const packagesSource = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);

function createEnvironment({
	loadPackages = false,
	confirmImpl = () => false,
	dialogConfirm = null,
} = {}) {
	const documentListeners = [];
	const windowListeners = [];

	const document = {
		readyState: 'loading',
		documentElement: { clientWidth: 1280 },
		addEventListener(type, handler, capture = false) {
			documentListeners.push({
				type,
				handler,
				capture: Boolean(capture),
			});
		},
		removeEventListener(type, handler, capture = false) {
			const idx = documentListeners.findIndex(
				(entry) =>
					entry.type === type &&
					entry.handler === handler &&
					entry.capture === Boolean(capture)
			);
			if (idx !== -1) {
				documentListeners.splice(idx, 1);
			}
		},
		querySelector: () => null,
		querySelectorAll: () => [],
		getElementById: () => null,
		createElement: () => ({
			setAttribute() {},
			textContent: '',
		}),
		dispatchEvent: () => true,
	};

	const win = {
		innerHeight: 800,
		confirm: confirmImpl,
		addEventListener(type, handler) {
			windowListeners.push({ type, handler });
		},
		removeEventListener() {},
		CustomEvent: class CustomEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		},
	};
	if (dialogConfirm) {
		win.ranBoosterOpenDialog = { confirm: dialogConfirm };
	}

	const wp = {
		i18n: {
			__: (text) => text,
			_n: (single, plural, count) => (count === 1 ? single : plural),
			_x: (text) => text,
			sprintf: (template, ...values) => {
				let i = 0;
				return template.replace(/%(?:\d+\$)?[ds]/g, () =>
					String(values[i++])
				);
			},
		},
	};

	const context = vm.createContext({
		window: win,
		document,
		wp,
		CustomEvent: win.CustomEvent,
		WeakMap,
		WeakSet,
		Map,
		Set,
		URL,
		URLSearchParams,
		queueMicrotask,
	});

	vm.runInContext(enhancedMutationsSource, context);
	if (loadPackages) {
		vm.runInContext(packagesSource, context);
	}

	function dispatchCaptureClick(button, { detail = 0 } = {}) {
		const event = {
			target: button,
			detail,
			defaultPrevented: false,
			stopped: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopPropagation() {
				this.stopped = true;
			},
		};
		for (const entry of documentListeners) {
			if (entry.type === 'click' && entry.capture) {
				entry.handler(event);
			}
		}
		return event;
	}

	return {
		context,
		window: win,
		document,
		documentListeners,
		dispatchCaptureClick,
	};
}

function actionButton(attributes = {}, { isUpdateButton = false } = {}) {
	const attrs = new Map(Object.entries(attributes));
	let blurs = 0;
	const button = {
		disabled: false,
		isConnected: true,
		get blurs() {
			return blurs;
		},
		getAttribute: (name) => (attrs.has(name) ? attrs.get(name) : null),
		hasAttribute: (name) => attrs.has(name),
		setAttribute: (name, value) => attrs.set(name, String(value)),
		blur() {
			blurs += 1;
		},
		click() {},
		closest(selector) {
			if (selector === '.button-update-package') {
				return isUpdateButton ? button : null;
			}
			if (selector === 'button[data-reinstall-confirm-message]') {
				return attrs.has('data-reinstall-confirm-message')
					? button
					: null;
			}
			return null;
		},
	};
	return button;
}

test('provider repository-row action prompts when only ran-booster-enhanced-mutations.js is loaded', () => {
	const prompts = [];
	let answer = false;
	const env = createEnvironment({
		loadPackages: false,
		confirmImpl(message) {
			prompts.push(message);
			return answer;
		},
	});

	// Rendered by AdminActionRenderer on provider repository rows without .button-update-package.
	const button = actionButton({
		'data-reinstall-confirm-message':
			'Remove this webhook from the repository?',
	});

	// Declining via keyboard cancels submission and preserves focus (no blur).
	answer = false;
	const declined = env.dispatchCaptureClick(button, { detail: 0 });
	assert.equal(declined.defaultPrevented, true);
	assert.equal(declined.stopped, true);
	assert.equal(button.blurs, 0);
	assert.deepEqual(prompts, ['Remove this webhook from the repository?']);

	// Confirming allows submission to proceed (native and HTMX paths) with a single prompt.
	answer = true;
	const accepted = env.dispatchCaptureClick(button, { detail: 0 });
	assert.equal(accepted.defaultPrevented, false);
	assert.equal(accepted.stopped, false);
	assert.equal(button.blurs, 0);
	assert.deepEqual(prompts, [
		'Remove this webhook from the repository?',
		'Remove this webhook from the repository?',
	]);
});

test('package page action does not double-prompt when both enhanced-mutations and packages scripts are loaded', () => {
	const dialogCalls = [];
	const nativePrompts = [];
	const env = createEnvironment({
		loadPackages: true,
		confirmImpl(message) {
			nativePrompts.push(message);
			return true;
		},
		dialogConfirm(trigger, title, description, onConfirm, onCancel, opts) {
			dialogCalls.push({
				trigger,
				title,
				description,
				onConfirm,
				onCancel,
				opts,
			});
			return true;
		},
	});

	const button = actionButton(
		{
			'data-reinstall-confirm-title': 'Reinstall Example Plugin?',
			'data-reinstall-confirm-context': 'Installed: main @ a1b2c3d',
			'data-reinstall-confirm-action': 'Reinstall',
			'data-reinstall-confirm-message':
				'Reinstalling replaces the files with the latest commit and overwrites local changes.',
		},
		{ isUpdateButton: true }
	);

	let submitted = 0;
	button.click = () => {
		const resumed = env.dispatchCaptureClick(button, { detail: 0 });
		if (!resumed.defaultPrevented && !resumed.stopped) {
			submitted += 1;
		}
	};

	const initial = env.dispatchCaptureClick(button, { detail: 0 });
	assert.equal(initial.defaultPrevented, true);
	assert.equal(initial.stopped, true);
	assert.equal(dialogCalls.length, 1);
	assert.equal(nativePrompts.length, 0);
	assert.equal(submitted, 0);

	// Cancelling does not submit and keeps focus intact.
	dialogCalls[0].onCancel();
	assert.equal(submitted, 0);
	assert.equal(button.blurs, 0);

	// Confirming submits once without opening a second confirmation.
	dialogCalls[0].onConfirm();
	assert.equal(submitted, 1);
	assert.equal(dialogCalls.length, 1);
	assert.equal(nativePrompts.length, 0);

	// Fallback native confirm path with both scripts loaded also prompts once.
	const providerStyleButton = actionButton(
		{
			'data-reinstall-confirm-message': 'Run repository action?',
		},
		{ isUpdateButton: true }
	);
	const accepted = env.dispatchCaptureClick(providerStyleButton, {
		detail: 1,
	});
	assert.equal(accepted.defaultPrevented, false);
	assert.equal(accepted.stopped, false);
	assert.deepEqual(nativePrompts, ['Run repository action?']);

	// Re-evaluating enhanced-mutations.js on the same window does not register a second listener.
	vm.runInContext(enhancedMutationsSource, env.context);
	env.dispatchCaptureClick(providerStyleButton, { detail: 0 });
	assert.deepEqual(nativePrompts, [
		'Run repository action?',
		'Run repository action?',
	]);
});
