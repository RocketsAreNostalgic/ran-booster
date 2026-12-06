import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function createClassList(initial = []) {
	const set = new Set(initial);
	return {
		add: (...names) => names.forEach((n) => set.add(n)),
		remove: (...names) => names.forEach((n) => set.delete(n)),
		toggle(name, force) {
			if (force === undefined) {
				if (set.has(name)) {
					set.delete(name);
					return false;
				}
				set.add(name);
				return true;
			}
			if (force) {
				set.add(name);
				return true;
			}
			set.delete(name);
			return false;
		},
		contains: (name) => set.has(name),
	};
}

function createElement(
	tag,
	{ dataset = {}, attributes = {}, classes = [] } = {}
) {
	const listeners = new Map();
	const attrs = new Map(Object.entries(attributes));
	const el = {
		tagName: tag.toUpperCase(),
		dataset: { ...dataset },
		classList: createClassList(classes),
		hidden: false,
		disabled: false,
		value: '',
		defaultValue: '',
		type: 'text',
		textContent: '',
		isConnected: true,
		focused: false,
		selected: false,
		addEventListener(type, fn) {
			if (!listeners.has(type)) {
				listeners.set(type, []);
			}
			listeners.get(type).push(fn);
		},
		dispatchEvent(event) {
			event.target = event.target || el;
			for (const fn of listeners.get(event.type) || []) {
				fn(event);
			}
			return !event.defaultPrevented;
		},
		getAttribute(name) {
			return attrs.has(name) ? attrs.get(name) : null;
		},
		setAttribute(name, value) {
			attrs.set(name, String(value));
		},
		removeAttribute(name) {
			attrs.delete(name);
		},
		hasAttribute(name) {
			return attrs.has(name);
		},
		focus() {
			el.focused = true;
		},
		select() {
			el.selected = true;
		},
		closest() {
			return null;
		},
		querySelector() {
			return null;
		},
		querySelectorAll() {
			return [];
		},
	};
	return el;
}

function setupManualSetupFixture({
	initialValue = 'saved:wh_1',
	options = [
		{ value: 'saved:wh_1', dataset: {} },
		{
			value: '__replace__',
			dataset: {
				profileId: 'wh_1',
				profileLabel: 'Repo hook',
				profileTarget: 'Owner/Repo',
			},
		},
	],
} = {}) {
	const openButton = createElement('button', {
		attributes: { 'aria-disabled': 'false' },
	});
	const sourceWrap = createElement('div', { classes: ['hide-if-js'] });
	const content = createElement('div');
	const form = createElement('form');
	const idInput = createElement('input');
	idInput.value = 'wh_1';
	idInput.defaultValue = 'wh_1';
	const labelInput = createElement('input');
	labelInput.value = 'Repo hook';
	labelInput.defaultValue = 'Repo hook';
	const targetInput = createElement('input');
	targetInput.value = 'owner/repo';
	targetInput.defaultValue = 'owner/repo';

	const optionNodes = options.map((opt) => ({
		value: opt.value,
		dataset: { ...opt.dataset },
	}));
	const select = createElement('select', {
		dataset: { initialValue },
	});
	select.options = optionNodes;
	Object.defineProperty(select, 'selectedIndex', {
		get() {
			return Math.max(
				0,
				optionNodes.findIndex((o) => o.value === select.value)
			);
		},
	});
	select.value = initialValue;

	const toolRoot = createElement('div');
	const secretInput = createElement('input', {
		attributes: {
			'data-error-target': 'ran-booster-manual-webhook-secret-error',
		},
		dataset: { copyValue: 'trim' },
	});
	secretInput.type = 'password';
	const visibility = createElement('button', {
		dataset: { showLabel: 'Show secret', hideLabel: 'Hide secret' },
	});
	visibility.hidden = true;
	visibility.disabled = true;
	const visibilityIcon = createElement('span', {
		classes: ['dashicons', 'dashicons-visibility'],
	});
	const copyButton = createElement('button', {
		attributes: { 'aria-label': 'Copy secret', title: 'Copy secret' },
	});
	copyButton.disabled = true;
	const status = createElement('span', {
		dataset: {
			generatedMessage:
				'A secure 64-character webhook secret was generated.',
			copiedMessage: 'Webhook secret copied to the clipboard.',
			generationFailedMessage: 'Generation failed.',
			copyFailedMessage: 'Copy failed.',
			copyMaskedFailedMessage: 'Copy masked failed.',
		},
	});
	const actions = createElement('div');
	const cancelButton = createElement('button');
	const errorIndicator = createElement('p');
	errorIndicator.id = 'ran-booster-manual-webhook-secret-error';
	errorIndicator.hidden = true;
	const errorText = createElement('span');
	errorIndicator.querySelector = (sel) => (sel === 'span' ? errorText : null);

	const errorRegion = createElement('div');
	errorRegion.hidden = true;
	const errorPrimary = createElement('p');
	errorRegion.querySelector = (sel) =>
		sel === '[data-ran-booster-ui-notice-primary]' ? errorPrimary : null;

	const section = createElement('section');
	section.querySelector = (sel) =>
		sel === '[data-ran-booster-manual-setup-source]' ? sourceWrap : null;
	sourceWrap.querySelector = (sel) =>
		sel === '[data-ran-booster-manual-setup-content]' ? content : null;
	openButton.closest = (sel) =>
		sel === '.ran-booster-repository-webhook-section' ? section : null;

	toolRoot.querySelector = (sel) => {
		const map = {
			'[data-webhook-secret-input]': secretInput,
			'[data-webhook-secret-visibility]': visibility,
			'[data-webhook-secret-visibility-icon]': visibilityIcon,
			'[data-copy-value-button]': copyButton,
			'[data-copy-value-status]': status,
		};
		return map[sel] || null;
	};
	toolRoot.closest = (sel) => (sel === 'form' ? form : null);
	copyButton.closest = (sel) =>
		sel === '[data-copy-value-tools]' ? toolRoot : null;
	secretInput.closest = (sel) =>
		sel === '[data-copy-value-tools]' ? toolRoot : null;

	form.querySelector = (sel) => {
		const map = {
			'[data-ran-booster-manual-secret-id]': idInput,
			'[data-ran-booster-manual-secret-label]': labelInput,
			'[data-ran-booster-manual-secret-target]': targetInput,
			'[data-ran-booster-manual-secret-actions]': actions,
			'[data-ran-booster-manual-secret-cancel]': cancelButton,
			'[data-ran-booster-admin-mutation-error]': errorRegion,
		};
		return map[sel] || null;
	};

	content.querySelector = (sel) => {
		const map = {
			'[data-ran-booster-manual-secret-form]': form,
			'[data-ran-booster-manual-secret-select]': select,
			'[data-webhook-secret-tools]': toolRoot,
		};
		return map[sel] || null;
	};
	content.querySelectorAll = (sel) =>
		sel === '[data-webhook-secret-tools]' ? [toolRoot] : [];

	const docListeners = new Map();
	const document = {
		readyState: 'complete',
		addEventListener(type, fn) {
			if (!docListeners.has(type)) {
				docListeners.set(type, []);
			}
			docListeners.get(type).push(fn);
		},
		dispatchEvent(event) {
			for (const fn of docListeners.get(event.type) || []) {
				fn(event);
			}
		},
		getElementById(id) {
			return id === errorIndicator.id ? errorIndicator : null;
		},
		querySelector() {
			return null;
		},
		querySelectorAll(sel) {
			if (sel === '[data-ran-booster-manual-setup-content]') {
				return [content];
			}
			if (sel === '[data-ran-booster-manual-setup-open]') {
				return [openButton];
			}
			if (sel === '[data-webhook-secret-tools]') {
				return [toolRoot];
			}
			return [];
		},
	};
	secretInput.ownerDocument = document;

	const dialogCalls = [];
	let currentDialogHandle = null;
	const windowObj = {
		document,
		crypto: {
			getRandomValues(bytes) {
				for (let i = 0; i < bytes.length; i++) {
					bytes[i] = (i * 7 + 13) % 256;
				}
				return bytes;
			},
		},
		btoa: (str) => Buffer.from(str, 'binary').toString('base64'),
		setTimeout: () => 1,
		clearTimeout: () => {},
		navigator: {
			clipboard: {
				writeText: async () => {},
			},
		},
		ranBoosterOpenDialog(trigger, node, opts) {
			const handle = {
				closed: false,
				close() {
					handle.closed = true;
					opts.onClose?.();
				},
			};
			currentDialogHandle = handle;
			dialogCalls.push({ trigger, node, opts, handle });
			return handle;
		},
	};

	const context = {
		window: windowObj,
		document,
		wp: {
			i18n: {
				__: (text) => text,
				_n: (s, p, n) => (n === 1 ? s : p),
				sprintf: (fmt, ...args) => {
					let idx = 0;
					return fmt.replace(/%[sd]/g, () => String(args[idx++]));
				},
			},
		},
		Uint8Array,
		WeakMap,
		WeakSet,
		Array,
		Map,
		Set,
		Object,
		String,
		Boolean,
		Error,
		URLSearchParams,
		Buffer,
	};
	vm.runInNewContext(source, context);

	return {
		openButton,
		content,
		form,
		select,
		idInput,
		labelInput,
		targetInput,
		secretInput,
		visibility,
		copyButton,
		status,
		actions,
		cancelButton,
		errorIndicator,
		errorText,
		dialogCalls,
		getDialogHandle: () => currentDialogHandle,
	};
}

test('Manual setup opens via ranBoosterOpenDialog with no bottom Close footer button', () => {
	const fixture = setupManualSetupFixture();

	// Initial state with saved secret selected: input empty & disabled, eye hidden/disabled, copy disabled, Save/Cancel hidden.
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.secretInput.disabled, true);
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.visibility.disabled, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.actions.hidden, true);

	fixture.openButton.dispatchEvent({ type: 'click' });

	assert.equal(fixture.dialogCalls.length, 1);
	const call = fixture.dialogCalls[0];
	assert.equal(call.trigger, fixture.openButton);
	assert.equal(call.node, fixture.content);
	assert.equal(call.opts.title, 'Manual setup');
	assert.equal(call.opts.closeLabel, 'Close');
	assert.equal(call.opts.footer, undefined);
});

test('Choosing New/Replace generates a 64-char masked secret immediately; Cancel and Close discard it', () => {
	const fixture = setupManualSetupFixture();
	fixture.openButton.dispatchEvent({ type: 'click' });

	// Select "Replace ... with a new value" -> generates secret into masked input, reveals eye, enables copy, shows Save/Cancel.
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });

	assert.equal(fixture.secretInput.disabled, false);
	assert.equal(fixture.secretInput.type, 'password');
	assert.equal(fixture.secretInput.value.length, 64);
	assert.equal(fixture.visibility.hidden, false);
	assert.equal(fixture.visibility.disabled, false);
	assert.equal(fixture.copyButton.disabled, false);
	assert.equal(fixture.actions.hidden, false);
	assert.equal(fixture.idInput.value, 'wh_1');
	assert.equal(fixture.labelInput.value, 'Repo hook');
	assert.equal(fixture.targetInput.value, 'Owner/Repo');

	// Eye toggles reveal/hide.
	fixture.visibility.dispatchEvent({ type: 'click' });
	assert.equal(fixture.secretInput.type, 'text');
	assert.equal(fixture.visibility.getAttribute('aria-pressed'), 'true');

	// Clicking Cancel discards the unsaved secret and resets field, eye, copy, and select.
	fixture.cancelButton.dispatchEvent({ type: 'click' });
	assert.equal(fixture.select.value, 'saved:wh_1');
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.secretInput.type, 'password');
	assert.equal(fixture.secretInput.disabled, true);
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.visibility.disabled, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.actions.hidden, true);

	// Generate again, then close the dialog -> onClose also discards the unsaved secret.
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.secretInput.value.length, 64);

	fixture.getDialogHandle().close();
	assert.equal(fixture.select.value, 'saved:wh_1');
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.actions.hidden, true);
});

test('Manual setup rejects short secrets on submit and keeps eye/copy disabled when emptied', () => {
	const fixture = setupManualSetupFixture({
		initialValue: '',
		options: [
			{ value: '', dataset: {} },
			{
				value: '__new__',
				dataset: { profileId: '', profileLabel: 'owner/repo' },
			},
		],
	});

	fixture.select.value = '__new__';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.idInput.value, '');
	assert.equal(fixture.labelInput.value, 'owner/repo');
	assert.equal(fixture.secretInput.value.length, 64);

	// Clearing the input hides the eye toggle and disables copy.
	fixture.secretInput.value = '';
	fixture.secretInput.dispatchEvent({ type: 'input' });
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.visibility.disabled, true);
	assert.equal(fixture.copyButton.disabled, true);

	// Submitting a short secret is blocked with inline field validity error.
	fixture.secretInput.value = 'too-short';
	fixture.secretInput.dispatchEvent({ type: 'input' });
	assert.equal(fixture.visibility.hidden, false);
	assert.equal(fixture.copyButton.disabled, false);

	let prevented = false;
	fixture.form.dispatchEvent({
		type: 'submit',
		preventDefault() {
			prevented = true;
		},
	});
	assert.equal(prevented, true);
	assert.equal(fixture.errorIndicator.hidden, false);
	assert.match(fixture.errorText.textContent, /32 and 512/);
});
