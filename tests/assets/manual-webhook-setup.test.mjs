import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function makeEl(attrs = {}) {
	const map = new Map(Object.entries(attrs));
	const classes = new Set();
	const listeners = new Map();
	return {
		isConnected: true,
		hidden: false,
		disabled: false,
		value: '',
		type: 'password',
		textContent: '',
		dataset: {},
		classList: {
			add: (...names) => names.forEach((n) => classes.add(n)),
			remove: (...names) => names.forEach((n) => classes.delete(n)),
			toggle(name, force) {
				if (force === undefined ? !classes.has(name) : force) {
					classes.add(name);
				} else {
					classes.delete(name);
				}
			},
			contains: (name) => classes.has(name),
		},
		addEventListener(type, fn) {
			const list = listeners.get(type) ?? [];
			list.push(fn);
			listeners.set(type, list);
		},
		fire(type, event = {}) {
			(listeners.get(type) ?? []).forEach((fn) => fn(event));
			return event;
		},
		getAttribute: (name) => map.get(name) ?? null,
		setAttribute: (name, value) => map.set(name, String(value)),
		removeAttribute: (name) => map.delete(name),
		focus() {
			this.focused = true;
		},
		select() {},
		querySelector: () => null,
		querySelectorAll: () => [],
		closest: () => null,
	};
}

function bootManualSetup({ failGenerate = false } = {}) {
	const announcements = [];
	let dialogOnClose = null;

	const options = [
		{ value: 'saved:wh_1', dataset: {} },
		{
			value: '__replace__',
			dataset: { profileId: 'wh_1', profileLabel: 'owner/repo' },
		},
	];
	const select = makeEl();
	select.options = options;
	select.value = 'saved:wh_1';
	select.dataset = { initialValue: 'saved:wh_1' };
	Object.defineProperty(select, 'selectedIndex', {
		get: () =>
			Math.max(
				0,
				options.findIndex((o) => o.value === select.value)
			),
	});

	const secretInput = makeEl({
		'data-error-target': 'ran-booster-manual-secret-error',
	});
	secretInput.dataset = { copyValue: 'trim' };
	const errorText = { textContent: '' };
	const errorIndicator = makeEl();
	errorIndicator.id = 'ran-booster-manual-secret-error';
	errorIndicator.hidden = true;
	errorIndicator.querySelector = (sel) => (sel === 'span' ? errorText : null);

	const visibility = makeEl({ 'aria-label': 'Show secret' });
	visibility.dataset = { showLabel: 'Show secret', hideLabel: 'Hide secret' };
	const visibilityIcon = makeEl();
	const generateButton = makeEl();
	const copyButton = makeEl({ 'aria-label': 'Copy secret' });
	const status = makeEl();
	status.dataset = {
		generatedMessage: 'Secret generated.',
		generationFailedMessage: 'Generation failed.',
	};
	const toolRoot = makeEl();
	toolRoot.querySelector = (sel) =>
		({
			'[data-webhook-secret-input]': secretInput,
			'[data-webhook-secret-visibility]': visibility,
			'[data-webhook-secret-visibility-icon]': visibilityIcon,
			'[data-webhook-secret-generate]': generateButton,
			'[data-copy-value-button]': copyButton,
			'[data-copy-value-status]': status,
		})[sel] || null;

	const cancelButton = makeEl();
	const saveButton = makeEl();
	const footer = makeEl();
	footer.querySelector = (sel) =>
		({
			'[data-ran-booster-manual-secret-cancel]': cancelButton,
			'[data-ran-booster-manual-secret-save]': saveButton,
		})[sel] || null;
	const savedHint = makeEl();
	const form = makeEl();
	form.querySelector = (sel) =>
		({
			'[data-ran-booster-manual-secret-cancel]': cancelButton,
		})[sel] || null;
	const content = makeEl();
	const sourceWrap = makeEl();
	sourceWrap.querySelector = (sel) =>
		sel === '[data-ran-booster-manual-setup-content]' ? content : null;
	content.closest = (sel) =>
		sel === '[data-ran-booster-manual-setup-source]' ? sourceWrap : null;
	content.querySelector = (sel) =>
		({
			'[data-ran-booster-manual-secret-select]': select,
			'[data-ran-booster-manual-setup-footer]': footer,
			'[data-ran-booster-manual-secret-form]': form,
			'[data-webhook-secret-tools]': toolRoot,
			'[data-ran-booster-manual-saved-hint]': savedHint,
		})[sel] || null;
	content.querySelectorAll = (sel) =>
		sel === '[data-webhook-secret-tools]' ? [toolRoot] : [];

	const openButton = makeEl();
	const section = makeEl();
	section.querySelector = (sel) =>
		sel === '[data-ran-booster-manual-setup-source]' ? sourceWrap : null;
	openButton.closest = (sel) =>
		sel === '.ran-booster-repository-webhook-section' ? section : null;

	const doc = {
		readyState: 'complete',
		addEventListener() {},
		getElementById: (id) =>
			id === errorIndicator.id ? errorIndicator : null,
		querySelector: () => null,
		querySelectorAll: (sel) => {
			if (sel === '[data-ran-booster-manual-setup-content]') {
				return [content];
			}
			if (sel === '[data-ran-booster-manual-setup-open]') {
				return [openButton];
			}
			return [];
		},
	};
	const wp = {
		domReady: (cb) => cb(),
		i18n: { __: (s) => s, sprintf: (s) => s },
	};
	const win = {
		wp,
		btoa: (v) => Buffer.from(v, 'binary').toString('base64'),
		crypto: failGenerate
			? {
					getRandomValues() {
						throw new Error('unavailable');
					},
				}
			: {
					getRandomValues(bytes) {
						bytes.fill(0x5a);
						return bytes;
					},
				},
		ranBoosterAnnounce(message, politeness) {
			announcements.push({ message, politeness });
		},
		ranBoosterOpenDialog(_trigger, _node, opts) {
			dialogOnClose = opts.onClose;
			return {
				close() {
					dialogOnClose?.();
				},
			};
		},
	};

	vm.runInNewContext(source, {
		window: win,
		document: doc,
		wp,
		Uint8Array,
		WeakMap,
		Set,
		Map,
	});

	return {
		openButton,
		select,
		secretInput,
		visibility,
		copyButton,
		status,
		cancelButton,
		form,
		errorIndicator,
		errorText,
		announcements,
		closeDialog: () => dialogOnClose?.(),
	};
}

test('Manual setup discards unsaved generated secret on switch-back, Cancel, and dialog Close', () => {
	const f = bootManualSetup();
	f.openButton.fire('click');

	// Switching to Replace generates a secret; switching back to saved discards & re-masks it.
	f.select.value = '__replace__';
	f.select.fire('change');
	assert.equal(f.secretInput.value.length, 64);
	f.visibility.fire('click');
	assert.equal(f.secretInput.type, 'text');
	f.select.value = 'saved:wh_1';
	f.select.fire('change');
	assert.equal(f.secretInput.value, '');
	assert.equal(f.secretInput.type, 'password');
	assert.equal(f.secretInput.disabled, true);

	// Cancel discards unsaved generated secret.
	f.select.value = '__replace__';
	f.select.fire('change');
	assert.equal(f.secretInput.value.length, 64);
	f.cancelButton.fire('click');
	assert.equal(f.secretInput.value, '');
	assert.equal(f.secretInput.type, 'password');
	assert.equal(f.select.value, 'saved:wh_1');

	// Dialog Close discards unsaved generated secret.
	f.select.value = '__replace__';
	f.select.fire('change');
	assert.equal(f.secretInput.value.length, 64);
	f.closeDialog();
	assert.equal(f.secretInput.value, '');
	assert.equal(f.secretInput.type, 'password');
	assert.equal(f.select.value, 'saved:wh_1');
});

test('Manual setup blocks empty, short, and overlong secrets and clears stale secret on generation failure', () => {
	const f = bootManualSetup();
	f.openButton.fire('click');
	f.select.value = '__replace__';
	f.select.fire('change');

	for (const [candidate, expectedPattern] of [
		['', /Enter the webhook secret/],
		['too-short', /32 and 512/],
		['a'.repeat(513), /32 and 512/],
	]) {
		f.secretInput.value = candidate;
		let prevented = false;
		f.form.fire('submit', {
			preventDefault() {
				prevented = true;
			},
		});
		assert.equal(prevented, true);
		assert.equal(f.secretInput.getAttribute('aria-invalid'), 'true');
		assert.equal(f.errorIndicator.hidden, false);
		assert.match(f.errorText.textContent, expectedPattern);
	}

	f.secretInput.value = 'a'.repeat(32);
	let validPrevented = false;
	f.form.fire('submit', {
		preventDefault() {
			validPrevented = true;
		},
	});
	assert.equal(validPrevented, false);

	// Generation failure clears stale secret, hides visibility, and emits secret-free status.
	const failing = bootManualSetup({ failGenerate: true });
	failing.openButton.fire('click');
	failing.secretInput.value = 'stale-unsaved-secret-value';
	failing.select.value = '__replace__';
	failing.select.fire('change');
	assert.equal(failing.secretInput.value, '');
	assert.equal(failing.visibility.hidden, true);
	assert.equal(failing.visibility.disabled, true);
	assert.equal(failing.status.textContent, 'Generation failed.');
	assert.equal(
		failing.status.textContent.includes('stale-unsaved-secret-value'),
		false
	);
});
