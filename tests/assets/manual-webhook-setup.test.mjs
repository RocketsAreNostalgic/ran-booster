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
	inline = false,
	readOnly = false,
	serverSecretError = '',
	secretFormat = '',
	includeDeleteSwapModals = false,
	failGenerate = false,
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
	content.closest = (sel) =>
		!inline && sel === '[data-ran-booster-manual-setup-source]'
			? sourceWrap
			: null;
	const form = readOnly ? null : createElement('form');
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

	const savedHint = createElement('p');
	savedHint.textContent = 'Saved secrets can’t be shown again.';
	savedHint.hidden = !initialValue.startsWith('saved:');

	const toolRoot = readOnly ? null : createElement('div');
	if (toolRoot) {
		toolRoot.hidden =
			initialValue !== '__new__' && initialValue !== '__replace__';
	}
	const secretInput = createElement('input', {
		attributes: {
			'data-error-target': 'ran-booster-manual-webhook-secret-error',
			...(serverSecretError
				? {
						'aria-invalid': 'true',
						'aria-describedby':
							'ran-booster-manual-webhook-secret-error ran-booster-manual-webhook-secret-guidance',
					}
				: {}),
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
		classes: ['ran-booster-secret-visibility-icon'],
		attributes: { 'data-icon-state': 'eye' },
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
	const inlineActions = createElement('div');
	const footer = readOnly ? null : createElement('div');
	if (footer) {
		footer.hidden = true;
	}
	const dialogCancel = readOnly ? null : createElement('button');
	const dialogSave = readOnly ? null : createElement('button');
	if (dialogCancel) {
		dialogCancel.hidden =
			initialValue !== '__new__' && initialValue !== '__replace__';
	}
	if (dialogSave) {
		dialogSave.hidden =
			initialValue !== '__new__' && initialValue !== '__replace__';
	}
	if (footer) {
		footer.querySelector = (sel) => {
			const map = {
				'[data-ran-booster-manual-secret-cancel]': dialogCancel,
				'[data-ran-booster-manual-secret-save]': dialogSave,
			};
			return map[sel] || null;
		};
	}

	const errorIndicator = createElement('p');
	errorIndicator.id = 'ran-booster-manual-webhook-secret-error';
	errorIndicator.hidden = !serverSecretError;
	const errorText = createElement('span');
	errorText.textContent = serverSecretError;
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

	if (toolRoot) {
		if (secretFormat) {
			toolRoot.dataset.ranBoosterSecretFormat = secretFormat;
		}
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
	}
	copyButton.closest = (sel) =>
		sel === '[data-copy-value-tools]' ? toolRoot : null;
	secretInput.closest = (sel) =>
		sel === '[data-copy-value-tools]' ? toolRoot : null;

	if (form) {
		form.querySelector = (sel) => {
			const map = {
				'[data-ran-booster-manual-secret-id]': idInput,
				'[data-ran-booster-manual-secret-label]': labelInput,
				'[data-ran-booster-manual-secret-target]': targetInput,
				'[data-ran-booster-manual-secret-actions]': inlineActions,
				'[data-ran-booster-admin-mutation-error]': errorRegion,
			};
			return map[sel] || null;
		};
	}

	content.querySelector = (sel) => {
		const map = {
			'[data-ran-booster-manual-secret-form]': form,
			'[data-ran-booster-manual-secret-select]': select,
			'[data-ran-booster-manual-saved-hint]': savedHint,
			'[data-ran-booster-manual-setup-footer]': footer,
			'[data-webhook-secret-tools]': toolRoot,
		};
		return map[sel] || null;
	};
	content.querySelectorAll = (sel) =>
		sel === '[data-webhook-secret-tools]' && toolRoot ? [toolRoot] : [];

	const docListeners = new Map();
	const makeCredentialModal = () => {
		const modal = createElement('div');
		const modalForm = createElement('form');
		modalForm.elements = {};
		modal.querySelector = (sel) => (sel === 'form' ? modalForm : null);
		return modal;
	};
	const deleteModal = includeDeleteSwapModals ? makeCredentialModal() : null;
	const swapModal = includeDeleteSwapModals ? makeCredentialModal() : null;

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
		querySelector(sel) {
			if (sel === '[data-credential-delete-modal]') {
				return deleteModal;
			}
			if (sel === '[data-credential-swap-modal]') {
				return swapModal;
			}
			return null;
		},
		querySelectorAll(sel) {
			if (sel === '[data-ran-booster-manual-setup-content]') {
				return [content];
			}
			if (sel === '[data-ran-booster-manual-setup-open]') {
				return inline ? [] : [openButton];
			}
			if (sel === '[data-webhook-secret-tools]') {
				return toolRoot ? [toolRoot] : [];
			}
			return [];
		},
	};
	secretInput.ownerDocument = document;

	const dialogCalls = [];
	const announcements = [];
	let currentDialogHandle = null;
	const windowObj = {
		document,
		ranBoosterAnnounce(message, politeness = 'polite') {
			announcements.push({ message, politeness });
			return true;
		},
		crypto: {
			getRandomValues(bytes) {
				if (failGenerate) {
					throw new Error('CSPRNG unavailable');
				}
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

	const wp = {
		domReady(callback) {
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', callback, {
					once: true,
				});
				return;
			}
			callback();
		},
		i18n: {
			__: (text) => text,
			_n: (s, p, n) => (n === 1 ? s : p),
			sprintf: (fmt, ...args) => {
				let idx = 0;
				return fmt.replace(/%[sd]/g, () => String(args[idx++]));
			},
		},
	};
	windowObj.wp = wp;
	const context = {
		window: windowObj,
		document,
		wp,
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
		deleteModal,
		swapModal,
		form,
		select,
		savedHint,
		toolRoot,
		idInput,
		labelInput,
		targetInput,
		secretInput,
		visibility,
		copyButton,
		status,
		inlineActions,
		footer,
		dialogCancel,
		dialogSave,
		errorIndicator,
		errorText,
		dialogCalls,
		announcements,
		getDialogHandle: () => currentDialogHandle,
	};
}

test('Manual setup opens via ranBoosterOpenDialog with footer actions hidden for saved secrets', () => {
	const fixture = setupManualSetupFixture();

	// Initial state with saved secret selected: secret editor wrapper hidden, saved-secret hint visible, inline actions hidden.
	assert.equal(fixture.toolRoot.hidden, true);
	assert.equal(fixture.savedHint.hidden, false);
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.secretInput.disabled, true);
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.visibility.disabled, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.inlineActions.hidden, true);
	assert.equal(fixture.footer.hidden, true);

	fixture.openButton.dispatchEvent({ type: 'click' });

	assert.equal(fixture.dialogCalls.length, 1);
	const call = fixture.dialogCalls[0];
	assert.equal(call.trigger, fixture.openButton);
	assert.equal(call.node, fixture.content);
	assert.equal(call.opts.title, 'Manual setup');
	assert.equal(call.opts.closeLabel, 'Close');
	assert.equal(call.opts.footer, fixture.footer);
	assert.equal(fixture.footer.hidden, false);
	assert.equal(fixture.dialogCancel.hidden, true);
	assert.equal(fixture.dialogSave.hidden, true);

	// Closing the dialog hides the footer again.
	fixture.getDialogHandle().close();
	assert.equal(fixture.getDialogHandle().closed, true);
	assert.equal(fixture.footer.hidden, true);
});

test('Dialog switches cleanly between saved secret and Replace/New; Cancel and Close discard unsaved secrets', () => {
	const fixture = setupManualSetupFixture();
	fixture.openButton.dispatchEvent({ type: 'click' });

	// Select "Replace ... with a new value" -> unhides editor wrapper, hides saved hint, generates 64-char masked secret, switches footer to Cancel + Save.
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });

	assert.equal(fixture.toolRoot.hidden, false);
	assert.equal(fixture.savedHint.hidden, true);
	assert.equal(fixture.secretInput.disabled, false);
	assert.equal(fixture.secretInput.type, 'password');
	assert.equal(fixture.secretInput.value.length, 64);
	assert.equal(fixture.visibility.hidden, false);
	assert.equal(fixture.visibility.disabled, false);
	assert.equal(fixture.copyButton.disabled, false);
	assert.equal(fixture.inlineActions.hidden, true);
	assert.equal(fixture.dialogCancel.hidden, false);
	assert.equal(fixture.dialogSave.hidden, false);
	assert.equal(fixture.idInput.value, 'wh_1');
	assert.equal(fixture.labelInput.value, 'Repo hook');
	assert.equal(fixture.targetInput.value, 'Owner/Repo');

	// Eye toggles reveal/hide.
	fixture.visibility.dispatchEvent({ type: 'click' });
	assert.equal(fixture.secretInput.type, 'text');
	assert.equal(fixture.visibility.getAttribute('aria-pressed'), 'true');

	// Switching back to the saved secret hides the editor wrapper, shows saved hint, and hides Cancel + Save.
	fixture.select.value = 'saved:wh_1';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.toolRoot.hidden, true);
	assert.equal(fixture.savedHint.hidden, false);
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.secretInput.disabled, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.dialogCancel.hidden, true);
	assert.equal(fixture.dialogSave.hidden, true);

	// Select Replace again, then click Cancel -> discards unsaved secret and returns to saved secret.
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.secretInput.value.length, 64);
	fixture.dialogCancel.dispatchEvent({ type: 'click' });
	assert.equal(fixture.select.value, 'saved:wh_1');
	assert.equal(fixture.toolRoot.hidden, true);
	assert.equal(fixture.savedHint.hidden, false);
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.secretInput.type, 'password');
	assert.equal(fixture.secretInput.disabled, true);
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.visibility.disabled, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.dialogCancel.hidden, true);
	assert.equal(fixture.dialogSave.hidden, true);

	// Generate again, then close the dialog -> onClose also discards the unsaved secret and hides footer.
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.secretInput.value.length, 64);

	fixture.getDialogHandle().close();
	assert.equal(fixture.select.value, 'saved:wh_1');
	assert.equal(fixture.toolRoot.hidden, true);
	assert.equal(fixture.savedHint.hidden, false);
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.copyButton.disabled, true);
	assert.equal(fixture.footer.hidden, true);
});

test('Inline manual setup switches between saved secret and New repository secret without showing dialog footer', () => {
	const fixture = setupManualSetupFixture({
		inline: true,
		initialValue: 'saved:wh_owner',
		options: [
			{ value: 'saved:wh_owner', dataset: {} },
			{
				value: '__new__',
				dataset: {
					profileId: '',
					profileLabel: 'owner/repo',
					profileTarget: 'owner/repo',
				},
			},
		],
	});

	// Saved secret initially selected: no field, no copy, no Save; saved hint visible; dialog footer stays hidden.
	assert.equal(fixture.toolRoot.hidden, true);
	assert.equal(fixture.savedHint.hidden, false);
	assert.equal(fixture.inlineActions.hidden, true);
	assert.equal(fixture.footer.hidden, true);

	// Switch to "New repository secret": shows editor wrapper, inline Save button, hides saved hint, generates 64-char secret.
	fixture.select.value = '__new__';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.toolRoot.hidden, false);
	assert.equal(fixture.savedHint.hidden, true);
	assert.equal(fixture.inlineActions.hidden, false);
	assert.equal(fixture.footer.hidden, true);
	assert.equal(fixture.secretInput.value.length, 64);
	assert.equal(fixture.copyButton.disabled, false);
	assert.equal(fixture.idInput.value, '');
	assert.equal(fixture.labelInput.value, 'owner/repo');

	// Switch back to saved secret: hides editor wrapper and inline Save button again, shows saved hint.
	fixture.select.value = 'saved:wh_owner';
	fixture.select.dispatchEvent({ type: 'change' });
	assert.equal(fixture.toolRoot.hidden, true);
	assert.equal(fixture.savedHint.hidden, false);
	assert.equal(fixture.inlineActions.hidden, true);
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.copyButton.disabled, true);
});

test('Dialog with no saved secrets starts on New repository secret and Cancel closes the dialog', () => {
	const fixture = setupManualSetupFixture({
		initialValue: '__new__',
		options: [
			{
				value: '__new__',
				dataset: {
					profileId: '',
					profileLabel: 'owner/repo',
					profileTarget: 'owner/repo',
				},
			},
		],
	});

	fixture.openButton.dispatchEvent({ type: 'click' });
	assert.equal(fixture.toolRoot.hidden, false);
	assert.equal(fixture.savedHint.hidden, true);
	assert.equal(fixture.secretInput.value.length, 64);
	assert.equal(fixture.dialogCancel.hidden, false);
	assert.equal(fixture.dialogSave.hidden, false);
	assert.equal(fixture.inlineActions.hidden, true);

	fixture.dialogCancel.dispatchEvent({ type: 'click' });
	assert.equal(fixture.getDialogHandle().closed, true);
	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.footer.hidden, true);
});

test('Read-only manual setup (Booster-created repository secret) opens dialog without footer', () => {
	const fixture = setupManualSetupFixture({
		readOnly: true,
		initialValue: 'saved:wh_assisted',
		options: [{ value: 'saved:wh_assisted', dataset: {} }],
	});

	fixture.openButton.dispatchEvent({ type: 'click' });
	assert.equal(fixture.dialogCalls.length, 1);
	assert.equal(fixture.dialogCalls[0].opts.footer, null);
	assert.equal(fixture.savedHint.hidden, false);

	fixture.getDialogHandle().close();
	assert.equal(fixture.getDialogHandle().closed, true);
});

test('Manual setup rejects short secrets on submit and keeps eye/copy disabled when emptied', () => {
	const fixture = setupManualSetupFixture({
		inline: true,
		initialValue: '__new__',
		options: [
			{
				value: '__new__',
				dataset: { profileId: '', profileLabel: 'owner/repo' },
			},
		],
	});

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
	assert.equal(fixture.secretInput.getAttribute('aria-invalid'), 'true');
	assert.match(fixture.errorText.textContent, /32 and 512/);
	assert.equal(fixture.announcements.length, 1);
	assert.equal(fixture.announcements[0].politeness, 'assertive');
	assert.match(fixture.announcements[0].message, /32 and 512/);

	// Typing into the secret input clears the shown field error.
	fixture.secretInput.value = 'a'.repeat(32);
	fixture.secretInput.dispatchEvent({ type: 'input' });
	assert.equal(fixture.errorIndicator.hidden, true);
	assert.equal(fixture.secretInput.getAttribute('aria-invalid'), null);
	assert.equal(fixture.errorText.textContent, '');
});

test('Inline manual setup preserves a server-rendered ValidityIndicator error on load until the secret changes', () => {
	const fixture = setupManualSetupFixture({
		inline: true,
		initialValue: '__new__',
		serverSecretError: 'Enter the webhook secret.',
		options: [
			{
				value: '__new__',
				dataset: { profileId: '', profileLabel: 'owner/repo' },
			},
		],
	});

	assert.equal(fixture.errorIndicator.hidden, false);
	assert.equal(fixture.errorText.textContent, 'Enter the webhook secret.');
	assert.equal(fixture.secretInput.getAttribute('aria-invalid'), 'true');
	assert.equal(fixture.secretInput.value, '');

	fixture.secretInput.value = 'x'.repeat(32);
	fixture.secretInput.dispatchEvent({ type: 'input' });
	assert.equal(fixture.errorIndicator.hidden, true);
	assert.equal(fixture.secretInput.getAttribute('aria-invalid'), null);
	assert.equal(
		fixture.secretInput.getAttribute('aria-describedby'),
		'ran-booster-manual-webhook-secret-guidance'
	);
});

test('Manual setup clears the current swapped error notice element after an HTMX outerHTML swap', () => {
	const fixture = setupManualSetupFixture({
		inline: false,
		initialValue: 'saved:wh_1',
	});

	fixture.openButton.dispatchEvent({ type: 'click' });
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });

	// Simulate HTMX outerHTML replacing the original error region with a brand-new element.
	const swappedRegion = createElement('div');
	swappedRegion.id = 'ran-booster-manual-webhook-profile-error';
	swappedRegion.hidden = false;
	const swappedPrimary = createElement('p');
	swappedPrimary.textContent =
		'Choose a managed repository for this webhook secret.';
	swappedRegion.querySelector = (sel) =>
		sel === '[data-ran-booster-ui-notice-primary]' ? swappedPrimary : null;
	const originalQuery = fixture.form.querySelector;
	fixture.form.querySelector = (sel) =>
		sel === '[data-ran-booster-admin-mutation-error]'
			? swappedRegion
			: originalQuery(sel);

	// Closing the dialog resets Manual setup and must clear the swapped notice (not the detached initial element).
	fixture.getDialogHandle().close();
	assert.equal(swappedRegion.hidden, true);
	assert.equal(swappedPrimary.textContent, '');
});

test('Manual setup auto-generates canonical whsec_ standard base64 secret for standard-webhooks providers', () => {
	const fixture = setupManualSetupFixture({
		inline: false,
		initialValue: 'saved:wh_1',
		secretFormat: 'standard-webhooks',
	});

	fixture.openButton.dispatchEvent({ type: 'click' });
	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });

	assert.match(fixture.secretInput.value, /^whsec_[A-Za-z0-9+/]{43}=$/);
	assert.equal(fixture.copyButton.disabled, false);
	assert.equal(fixture.visibility.hidden, false);
});

test('Synchronous wp.domReady initializes delete and swap credential modals without TDZ ReferenceError', () => {
	const fixture = setupManualSetupFixture({
		inline: false,
		includeDeleteSwapModals: true,
	});

	assert.equal(fixture.deleteModal.dataset.bound, 'true');
	assert.equal(fixture.swapModal.dataset.bound, 'true');
	assert.equal(fixture.content.dataset.ranBoosterManualSetupBound, 'true');
});

test('Manual setup hides and disables the visibility toggle when secret generation fails', () => {
	const fixture = setupManualSetupFixture({
		inline: false,
		initialValue: 'saved:wh_1',
		failGenerate: true,
	});

	fixture.openButton.dispatchEvent({ type: 'click' });
	fixture.secretInput.value = 'stale-secret-value';
	fixture.visibility.hidden = false;
	fixture.visibility.disabled = false;

	fixture.select.value = '__replace__';
	fixture.select.dispatchEvent({ type: 'change' });

	assert.equal(fixture.secretInput.value, '');
	assert.equal(fixture.visibility.hidden, true);
	assert.equal(fixture.visibility.disabled, true);
	assert.equal(fixture.status.textContent, 'Generation failed.');
});
