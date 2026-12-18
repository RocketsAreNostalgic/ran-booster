import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const localizedDependencies = {
		__: (message) => message,
		sprintf: (template, ...values) => {
			let index = 0;
			return template.replace(/%(?:\d+\$)?[ds]/g, () =>
				String(values[index++])
			);
		},
		...dependencies,
	};
	const signature =
		name === 'copyToClipboard'
			? `\tasync function ${name}(`
			: `\tfunction ${name}(`;
	const start = source.indexOf(signature);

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
		...Object.keys(localizedDependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(localizedDependencies));
}

function classes(...initial) {
	const values = new Set(initial);

	return {
		add(...names) {
			names.forEach((name) => values.add(name));
		},
		contains(name) {
			return values.has(name);
		},
		remove(...names) {
			names.forEach((name) => values.delete(name));
		},
		toggle(name, force) {
			if (force === undefined ? !values.has(name) : force) {
				values.add(name);
				return true;
			}
			values.delete(name);
			return false;
		},
	};
}

function control(value = '') {
	const attributes = new Map();
	const listeners = new Map();

	return {
		attributes,
		classList: classes(),
		dataset: {},
		disabled: false,
		focusCount: 0,
		listeners,
		selectCount: 0,
		type: 'button',
		value,
		addEventListener(type, listener) {
			listeners.set(type, listener);
		},
		focus() {
			this.focusCount += 1;
		},
		getAttribute(name) {
			return attributes.get(name) ?? null;
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
		select() {
			this.selectCount += 1;
		},
		setAttribute(name, attributeValue) {
			attributes.set(name, String(attributeValue));
		},
		toggleAttribute(name, force) {
			if (force) {
				attributes.set(name, '');
			} else {
				attributes.delete(name);
			}
		},
	};
}

function fixture({
	clipboard,
	crypto,
	secretValue = '',
	buttonFormat = '',
	rootFormat = '',
} = {}) {
	const secret = control(secretValue);
	secret.type = 'password';
	secret.dataset.copyValue = 'trim';
	secret.dataset.addPlaceholder = 'Long random secret';
	const visibility = control();
	visibility.dataset = {
		hideLabel: 'Hide secret',
		showLabel: 'Show secret',
	};
	const visibilityIcon = control();
	visibilityIcon.setAttribute('data-icon-state', 'eye');
	const generate = control();
	if (buttonFormat) {
		generate.dataset.ranBoosterSecretFormat = buttonFormat;
	}
	const copy = control();
	copy.setAttribute('aria-label', 'Copy secret');
	copy.setAttribute('title', 'Copy secret');
	const status = {
		classList: classes(),
		dataset: {
			copiedMessage: 'Secret copied.',
			copyFailedMessage: 'Clipboard failed; copy manually.',
			copyMaskedFailedMessage:
				'Clipboard failed; choose Show secret, then copy manually.',
			generatedMessage: 'Secret generated.',
			generationFailedMessage: 'Secure generation unavailable.',
		},
		textContent: '',
	};
	const controls = {
		'[data-webhook-secret-input]': secret,
		'[data-copy-value]': secret,
		'[data-webhook-secret-visibility]': visibility,
		'[data-webhook-secret-visibility-icon]': visibilityIcon,
		'[data-webhook-secret-generate]': generate,
		'[data-copy-value-button]': copy,

		'[data-copy-value-status]': status,
	};
	const form = control();
	const root = {
		dataset: rootFormat ? { ranBoosterSecretFormat: rootFormat } : {},
		closest(selector) {
			return selector === 'form' ? form : null;
		},
		querySelector(selector) {
			return controls[selector] || null;
		},
	};

	copy.closest = () => root;

	globalThis.document = {
		querySelectorAll(selector) {
			return selector === '[data-webhook-secret-tools]' ? [root] : [];
		},
	};
	globalThis.window = {
		setTimeout: () => 1,
		clearTimeout: () => {},
		btoa(binary) {
			return Buffer.from(binary, 'binary').toString('base64');
		},
		crypto,
		navigator: { clipboard },
	};

	return {
		copy,

		form,
		generate,
		root,
		secret,
		status,
		visibility,
		visibilityIcon,
	};
}

const readCopyValue = loadFunction('readCopyValue');
const clipboardStates = new WeakMap();
const resetClipboard = loadFunction('resetClipboard', { clipboardStates });
const copyToClipboard = loadFunction('copyToClipboard', {
	readCopyValue,
	clipboardStates,
	resetClipboard,
});
const generateSecureBase64Url = loadFunction('generateSecureBase64Url');
const generateStandardWebhooksSecret = loadFunction(
	'generateStandardWebhooksSecret'
);
const initSecretVisibility = loadFunction('initSecretVisibility');
const initGeneratedSecretTools = loadFunction('initGeneratedSecretTools', {
	readCopyValue,
	generateSecureBase64Url,
	initSecretVisibility,
	resetClipboard,
});
const accessSecretToolResets = new WeakMap();
const webhookSecretToolResets = new WeakMap();
const modalHiddenDefaults = new WeakMap();
const captureModalHiddenDefaults = loadFunction('captureModalHiddenDefaults', {
	modalHiddenDefaults,
});
const restoreModalHiddenDefaults = loadFunction('restoreModalHiddenDefaults', {
	captureModalHiddenDefaults,
});
const syncModalNonce = loadFunction('syncModalNonce');
const resetWebhookSecretTools = loadFunction('resetWebhookSecretTools', {
	webhookSecretToolResets,
});
const resetCredentialModal = loadFunction('resetCredentialModal', {
	accessSecretToolResets,
	captureModalHiddenDefaults,
	restoreModalHiddenDefaults,
	resetWebhookSecretTools,
});
const initWebhookSecretTools = loadFunction('initWebhookSecretTools', {
	generateStandardWebhooksSecret,
	initGeneratedSecretTools,
	webhookSecretToolResets,
});
const ensureWebhookTargetOption = loadFunction('ensureWebhookTargetOption');
const updateWebhookFields = loadFunction('updateWebhookFields');

function initialize(options) {
	const state = fixture(options);
	initWebhookSecretTools();

	return state;
}

function cleanup() {
	delete globalThis.document;
	delete globalThis.window;
}

test('secure generation fills a 64-character webhook secret', () => {
	const state = initialize({
		crypto: {
			getRandomValues(bytes) {
				assert.ok(bytes instanceof Uint8Array);
				assert.equal(bytes.length, 48);
				bytes.fill(251);
				return bytes;
			},
		},
	});

	try {
		assert.equal(state.copy.disabled, true);
		assert.equal(state.visibility.disabled, true);
		assert.equal(state.visibility.hidden, true);

		state.generate.listeners.get('click')();
		assert.match(state.secret.value, /^[A-Za-z0-9_-]{64}$/);
		assert.equal(state.copy.disabled, false);
		assert.equal(state.visibility.disabled, false);
		assert.equal(state.visibility.hidden, false);
		assert.equal(state.status.textContent, 'Secret generated.');
		assert.equal(
			state.status.classList.contains('screen-reader-text'),
			true
		);
		assert.doesNotMatch(
			state.status.textContent,
			new RegExp(state.secret.value)
		);
	} finally {
		cleanup();
	}
});

test('standard-webhooks generation emits canonical whsec_ standard base64 with + / and = padding', () => {
	const cases = [
		{ buttonFormat: 'standard-webhooks', rootFormat: '' },
		{ buttonFormat: '', rootFormat: 'standard-webhooks' },
	];

	for (const formatOptions of cases) {
		const state = initialize({
			...formatOptions,
			crypto: {
				getRandomValues(bytes) {
					assert.ok(bytes instanceof Uint8Array);
					assert.equal(bytes.length, 32);
					// Pattern produces both '+' (62) and '/' (63) in standard base64 plus '=' padding.
					for (let index = 0; index < bytes.length; index++) {
						bytes[index] = index % 2 === 0 ? 0xfb : 0xff;
					}
					return bytes;
				},
			},
		});

		try {
			state.generate.listeners.get('click')();
			assert.match(state.secret.value, /^whsec_[A-Za-z0-9+/]{43}=$/);
			assert.equal(state.secret.value.includes('+'), true);
			assert.equal(state.secret.value.includes('/'), true);
			assert.equal(state.secret.value.includes('-'), false);
			assert.equal(state.secret.value.includes('_'), true);
			const encoded = state.secret.value.slice('whsec_'.length);
			assert.equal(
				Buffer.from(encoded, 'base64').toString('base64'),
				encoded
			);
			assert.equal(Buffer.from(encoded, 'base64').length, 32);
			assert.equal(state.copy.disabled, false);
			assert.equal(state.visibility.disabled, false);
			assert.equal(state.visibility.hidden, false);
			assert.equal(state.status.textContent, 'Secret generated.');
		} finally {
			cleanup();
		}
	}
});

test('hub-hmac-sha256 format attribute keeps 64-character base64url generation unchanged', () => {
	const state = initialize({
		buttonFormat: 'hub-hmac-sha256',
		crypto: {
			getRandomValues(bytes) {
				assert.equal(bytes.length, 48);
				bytes.fill(251);
				return bytes;
			},
		},
	});

	try {
		state.generate.listeners.get('click')();
		assert.match(state.secret.value, /^[A-Za-z0-9_-]{64}$/);
		assert.equal(state.secret.value.startsWith('whsec_'), false);
	} finally {
		cleanup();
	}
});

test('copy and submission match the server-normalized secret', async () => {
	const copied = [];
	const state = initialize({
		clipboard: {
			async writeText(value) {
				copied.push(value);
			},
		},
		crypto: { getRandomValues() {} },
	});

	try {
		state.secret.value = '  exact-manual-webhook-secret-value  ';
		state.secret.listeners.get('input')();
		assert.equal(state.copy.disabled, false);

		await copyToClipboard(state.copy);
		assert.deepEqual(copied, ['exact-manual-webhook-secret-value']);
		assert.equal(state.secret.value, 'exact-manual-webhook-secret-value');
		assert.equal(state.status.textContent, 'Secret copied.');
		assert.equal(state.copy.getAttribute('aria-label'), 'Secret copied.');
		assert.equal(state.copy.classList.contains('is-copied'), true);
		assert.doesNotMatch(state.status.textContent, /exact-manual/);

		state.secret.value = '';
		state.secret.listeners.get('input')();
		assert.equal(state.copy.disabled, true);
		assert.equal(state.visibility.disabled, true);
		assert.equal(state.visibility.hidden, true);
		assert.equal(state.status.textContent, '');
		assert.equal(state.copy.getAttribute('aria-label'), 'Copy secret');
		assert.equal(state.copy.classList.contains('is-copied'), false);

		state.secret.value = '  submitted-webhook-secret-value  ';
		state.form.listeners.get('submit')();
		assert.equal(state.secret.value, 'submitted-webhook-secret-value');
	} finally {
		cleanup();
	}
});

test('visibility and modal reset restore the masked empty state', async () => {
	const state = initialize({
		crypto: { getRandomValues() {} },
		secretValue: 'existing-webhook-secret-value',
		clipboard: { writeText: async () => {} },
	});

	try {
		state.visibility.listeners.get('click')();
		assert.equal(state.secret.type, 'text');
		assert.equal(state.visibility.getAttribute('aria-pressed'), 'true');
		assert.equal(
			state.visibility.getAttribute('aria-label'),
			'Show secret'
		);
		assert.equal(state.visibility.getAttribute('title'), 'Hide secret');
		assert.equal(
			state.visibilityIcon.getAttribute('data-icon-state'),
			'eye-off'
		);
		assert.equal(state.secret.focusCount, 0);

		await copyToClipboard(state.copy);
		assert.equal(state.copy.classList.contains('is-copied'), true);
		state.secret.value = '';
		resetWebhookSecretTools(state.root);

		assert.equal(state.secret.type, 'password');
		assert.equal(state.visibility.getAttribute('aria-pressed'), 'false');
		assert.equal(
			state.visibility.getAttribute('aria-label'),
			'Show secret'
		);
		assert.equal(
			state.visibilityIcon.getAttribute('data-icon-state'),
			'eye'
		);
		assert.equal(state.copy.disabled, true);
		assert.equal(state.visibility.disabled, true);
		assert.equal(state.visibility.hidden, true);
		assert.equal(state.copy.getAttribute('aria-label'), 'Copy secret');
		assert.equal(state.copy.classList.contains('is-copied'), false);
		assert.equal(state.status.textContent, '');
		assert.equal(
			state.status.classList.contains('screen-reader-text'),
			false
		);
	} finally {
		cleanup();
	}
});

test('generation and clipboard failures remain secret-free', async () => {
	const state = initialize({
		clipboard: undefined,
		crypto: {
			getRandomValues() {
				throw new Error('unavailable');
			},
		},
		secretValue: 'existing-webhook-secret-value',
	});

	try {
		state.generate.listeners.get('click')();
		assert.equal(state.secret.value, 'existing-webhook-secret-value');
		assert.equal(
			state.status.textContent,
			'Secure generation unavailable.'
		);
		assert.doesNotMatch(state.status.textContent, /existing-webhook/);

		await copyToClipboard(state.copy);
		assert.equal(state.secret.type, 'password');
		assert.equal(
			state.status.textContent,
			'Clipboard failed; choose Show secret, then copy manually.'
		);
		assert.equal(state.secret.focusCount, 1);
		assert.equal(state.secret.selectCount, 1);
		assert.doesNotMatch(state.status.textContent, /existing-webhook/);

		state.visibility.listeners.get('click')();
		assert.equal(state.secret.type, 'text');
		assert.equal(state.secret.focusCount, 2);
		assert.equal(state.secret.selectCount, 2);
		assert.equal(
			state.status.textContent,
			'Clipboard failed; copy manually.'
		);

		await copyToClipboard(state.copy);
		assert.equal(
			state.status.textContent,
			'Clipboard failed; copy manually.'
		);

		state.visibility.listeners.get('click')();
		assert.equal(state.secret.type, 'password');
		assert.equal(state.secret.focusCount, 3);
		assert.equal(state.secret.selectCount, 3);
		assert.equal(
			state.status.textContent,
			'Clipboard failed; choose Show secret, then copy manually.'
		);
		assert.equal(
			state.status.classList.contains('screen-reader-text'),
			false
		);
		assert.doesNotMatch(state.status.textContent, /existing-webhook/);

		state.visibility.listeners.get('click')();
		assert.equal(state.secret.type, 'text');
		assert.equal(state.secret.focusCount, 4);
		assert.equal(state.secret.selectCount, 4);
		assert.equal(
			state.status.textContent,
			'Clipboard failed; copy manually.'
		);
	} finally {
		cleanup();
	}
});

test('the ready callback initializes webhook tools without a weak fallback', () => {
	assert.match(source, /\t\tinitWebhookSecretTools\(\);/);
	assert.match(
		source,
		/function resetCredentialModal\(modal\)[\s\S]+resetWebhookSecretTools\(webhookTools\);/
	);
	assert.match(source, /resetCredentialModal\(modal\);/);
	assert.doesNotMatch(source, /Math\.random/);
});

test('scope switches between the closed managed owner and repository choices', () => {
	function option(value) {
		return { dataset: {}, disabled: false, parentElement: null, value };
	}

	function group(scope, options) {
		const attributes = new Map();
		const targetGroup = {
			dataset: { webhookTargetOptions: scope },
			disabled: false,
			options,
			querySelector(selector) {
				return selector === 'option[value=""]' ? options[0] : null;
			},
			toggleAttribute(name, force) {
				if (force) {
					attributes.set(name, '');
				} else {
					attributes.delete(name);
				}
			},
		};
		options.forEach((choice) => {
			choice.parentElement = targetGroup;
		});

		return targetGroup;
	}

	const ownerOptions = [option(''), option('managed-owner')];
	const repositoryOptions = [option(''), option('managed-owner/repository')];
	const ownerGroup = group('owner', ownerOptions);
	const repositoryGroup = group('repository', repositoryOptions);
	const target = control();
	target.options = [...ownerOptions, ...repositoryOptions];
	target.selectedIndex = 1;
	target.querySelectorAll = function (selector) {
		return selector === '[data-webhook-target-options]'
			? [ownerGroup, repositoryGroup]
			: [];
	};
	const label = control();
	const help = control();
	const field = control();
	field.toggleAttribute = function (name, force) {
		if (force) {
			this.setAttribute(name, '');
		} else {
			this.removeAttribute(name);
		}
	};
	field.querySelector = function (selector) {
		return (
			{
				'[data-webhook-target]': target,
				'.ran-booster-webhook-target-label': label,
				'.ran-booster-webhook-target-help': help,
			}[selector] || null
		);
	};
	const ownerScope = control('owner');
	ownerScope.setAttribute('data-requires-target', '1');
	ownerScope.setAttribute('data-target-label', 'Owner');
	ownerScope.setAttribute('data-description', 'Choose a managed owner.');
	const repositoryScope = control('repository');
	repositoryScope.setAttribute('data-requires-target', '1');
	repositoryScope.setAttribute('data-target-label', 'Repository');
	repositoryScope.setAttribute(
		'data-description',
		'Choose a managed repository.'
	);
	const scope = control();
	scope.options = [ownerScope, repositoryScope];
	scope.selectedIndex = 0;
	const modal = {
		dataset: {},
		querySelector(selector) {
			return selector === '.ran-booster-webhook-scope' ? scope : field;
		},
	};

	updateWebhookFields(modal);
	assert.equal(target.selectedIndex, 1);
	assert.equal(ownerGroup.disabled, false);
	assert.equal(repositoryGroup.disabled, true);
	assert.equal(label.textContent, 'Owner (required)');

	scope.selectedIndex = 1;
	updateWebhookFields(modal);
	assert.equal(target.selectedIndex, 2);
	assert.equal(ownerGroup.disabled, true);
	assert.equal(repositoryGroup.disabled, false);
	assert.equal(label.textContent, 'Repository (required)');
	assert.equal(help.textContent, 'Choose a managed repository.');

	target.selectedIndex = 3;
	updateWebhookFields(modal);
	assert.equal(target.selectedIndex, 3);
});

test('add mode disables configured webhook targets and rejects occupied deep links', () => {
	function option(value, profileId = '') {
		return {
			dataset: profileId ? { webhookProfileId: profileId } : {},
			disabled: false,
			parentElement: null,
			value,
		};
	}

	const placeholder = option('');
	const occupied = option('managed-owner', 'wh_existing');
	const available = option('other-owner');
	const group = {
		dataset: { webhookTargetOptions: 'owner' },
		disabled: false,
		querySelector() {
			return placeholder;
		},
		toggleAttribute() {},
	};
	[placeholder, occupied, available].forEach((choice) => {
		choice.parentElement = group;
	});
	const target = control();
	target.options = [placeholder, occupied, available];
	target.selectedIndex = 1;
	target.querySelectorAll = () => [group];
	const field = control();
	field.querySelector = (selector) =>
		({
			'[data-webhook-target]': target,
			'.ran-booster-webhook-target-label': control(),
			'.ran-booster-webhook-target-help': control(),
		})[selector];
	const scopeOption = control('owner');
	scopeOption.setAttribute('data-requires-target', '1');
	const scope = control();
	scope.options = [scopeOption];
	scope.selectedIndex = 0;
	const modal = {
		dataset: { webhookProfileId: '' },
		querySelector(selector) {
			return selector === '.ran-booster-webhook-scope' ? scope : field;
		},
	};

	updateWebhookFields(modal);

	assert.equal(occupied.disabled, true);
	assert.equal(available.disabled, false);
	assert.equal(target.selectedIndex, 0);
});

test('edit mode enables only its immutable webhook target', () => {
	function option(value, profileId = '') {
		return {
			dataset: profileId ? { webhookProfileId: profileId } : {},
			disabled: false,
			parentElement: null,
			value,
		};
	}

	const placeholder = option('');
	const current = option('managed-owner', 'wh_current');
	const occupied = option('other-owner', 'wh_other');
	const unused = option('unused-owner');
	const group = {
		dataset: { webhookTargetOptions: 'owner' },
		disabled: false,
		querySelector() {
			return placeholder;
		},
		toggleAttribute() {},
	};
	[placeholder, current, occupied, unused].forEach((choice) => {
		choice.parentElement = group;
	});
	const target = control();
	target.options = [placeholder, current, occupied, unused];
	target.selectedIndex = 1;
	target.querySelectorAll = () => [group];
	const label = control();
	const help = control();
	const field = control();
	field.querySelector = (selector) =>
		({
			'[data-webhook-target]': target,
			'.ran-booster-webhook-target-label': label,
			'.ran-booster-webhook-target-help': help,
		})[selector];
	const ownerScope = control('owner');
	ownerScope.setAttribute('data-requires-target', '1');
	const repositoryScope = control('repository');
	repositoryScope.setAttribute('data-requires-target', '1');
	const scope = control();
	scope.options = [ownerScope, repositoryScope];
	scope.selectedIndex = 0;
	const modal = {
		dataset: { webhookProfileId: 'wh_current' },
		querySelector(selector) {
			return selector === '.ran-booster-webhook-scope' ? scope : field;
		},
	};

	updateWebhookFields(modal);

	assert.equal(ownerScope.disabled, false);
	assert.equal(repositoryScope.disabled, true);
	assert.equal(current.disabled, false);
	assert.equal(occupied.disabled, true);
	assert.equal(unused.disabled, true);
	assert.equal(target.selectedIndex, 1);
});

test('editing a saved target outside managed inventory synthesizes a retained choice', () => {
	const options = [];
	const group = {
		dataset: { webhookTargetOptions: 'owner' },
		appendChild(option) {
			options.push(option);
		},
		querySelectorAll() {
			return options;
		},
	};
	const modal = {
		ownerDocument: {
			createElement() {
				return {
					dataset: {},
					disabled: false,
					textContent: '',
					value: '',
				};
			},
		},
		querySelectorAll() {
			return [group];
		},
	};

	ensureWebhookTargetOption(modal, 'owner', 'retired-owner', 'wh_retired');

	assert.equal(options.length, 1);
	assert.equal(options[0].value, 'retired-owner');
	assert.equal(options[0].dataset.webhookProfileId, 'wh_retired');
	assert.match(options[0].textContent, /already configured/);
});

test('add and edit modal population clear stale generated secret state', () => {
	const state = initialize({
		crypto: {
			getRandomValues(bytes) {
				bytes.fill(123);
				return bytes;
			},
		},
	});
	const fields = {
		'ran_booster[id]': control(),
		'ran_booster[label]': control(),
		'ran_booster[scope]': control(),
		'ran_booster[target]': control(),
	};
	state.form.elements = fields;
	state.form.reset = function () {
		state.secret.value = '';
	};
	const title = control();
	const modal = {
		dataset: {},
		getAttribute(name) {
			return (
				{
					'data-credential-modal': 'webhook',
					'data-provider-label': 'GitHub',
				}[name] || null
			);
		},
		querySelector(selector) {
			return (
				{
					form: state.form,
					'.ran-booster-dialog__title': title,
					'.ran-booster-secret-input': state.secret,
					'[data-webhook-secret-input]': state.secret,
					'[data-webhook-secret-tools]': state.root,
				}[selector] || null
			);
		},
	};
	let webhookFieldUpdates = 0;
	const populateCredentialModal = loadFunction('populateCredentialModal', {
		captureModalHiddenDefaults,
		ensureWebhookTargetOption() {},
		resetCredentialModal,
		syncModalNonce,
		updateWebhookFields() {
			webhookFieldUpdates += 1;
		},
	});
	const button = control();

	try {
		state.generate.listeners.get('click')();
		state.visibility.listeners.get('click')();
		assert.equal(state.secret.value.length, 64);
		assert.equal(state.secret.type, 'text');

		populateCredentialModal(modal, button);
		assert.equal(state.secret.value, '');
		assert.equal(state.secret.type, 'password');
		assert.equal(state.secret.required, true);
		assert.equal(state.secret.dataset.saved, 'false');
		assert.equal(state.secret.placeholder, 'Long random secret');
		assert.equal(state.copy.disabled, true);
		assert.equal(state.visibility.hidden, true);
		assert.equal(title.textContent, 'Add webhook secret');

		state.secret.value = 'stale-secret-value';
		state.visibility.listeners.get('click')();
		button.setAttribute('data-id', 'webhook-profile');
		button.setAttribute('data-label', 'Production webhooks');
		button.setAttribute('data-scope', 'repository');
		button.setAttribute('data-target', 'owner/repository');
		populateCredentialModal(modal, button);

		assert.equal(fields['ran_booster[id]'].value, 'webhook-profile');
		assert.equal(fields['ran_booster[label]'].value, 'Production webhooks');
		assert.equal(fields['ran_booster[scope]'].value, 'repository');
		assert.equal(fields['ran_booster[target]'].value, 'owner/repository');
		assert.equal(state.secret.value, '');
		assert.equal(state.secret.type, 'password');
		assert.equal(state.secret.required, false);
		assert.equal(state.secret.dataset.saved, 'true');
		assert.equal(state.secret.placeholder, '••••••••••');
		assert.equal(state.copy.disabled, true);
		assert.equal(state.visibility.hidden, true);
		assert.equal(title.textContent, 'Edit webhook secret');
		assert.equal(webhookFieldUpdates, 2);
	} finally {
		cleanup();
	}
});

test('adding a secret defaults to repository scope when offered and falls back when absent', () => {
	const state = initialize({ crypto: undefined });
	const ownerScope = control('owner');
	ownerScope.setAttribute('data-requires-target', '1');
	ownerScope.setAttribute('data-target-label', 'Owner');
	const repositoryScope = control('repository');
	repositoryScope.setAttribute('data-requires-target', '1');
	repositoryScope.setAttribute('data-target-label', 'Repository');
	const scope = control();
	scope.options = [ownerScope, repositoryScope];
	Object.defineProperty(scope, 'value', {
		get() {
			return this.options[this.selectedIndex]?.value ?? '';
		},
		set(value) {
			this.selectedIndex = this.options.findIndex(
				(choice) => choice.value === value
			);
		},
	});
	const ownerGroup = {
		dataset: { webhookTargetOptions: 'owner' },
		disabled: false,
		hidden: false,
		toggleAttribute(name, force) {
			this[name] = Boolean(force);
		},
		querySelector: () => null,
	};
	const repoGroup = {
		dataset: { webhookTargetOptions: 'repository' },
		disabled: false,
		hidden: false,
		toggleAttribute(name, force) {
			this[name] = Boolean(force);
		},
		querySelector: () => null,
	};
	const ownerOption = control('acme');
	ownerOption.parentElement = ownerGroup;
	const repoOption = control('acme/plugin');
	repoOption.parentElement = repoGroup;
	const target = control();
	target.options = [ownerOption, repoOption];
	target.selectedIndex = -1;
	target.querySelectorAll = () => [ownerGroup, repoGroup];
	const label = control();
	const field = control();
	field.querySelector = (selector) =>
		({
			'[data-webhook-target]': target,
			'.ran-booster-webhook-target-label': label,
			'.ran-booster-webhook-target-help': control(),
		})[selector] || null;
	state.form.elements = {
		'ran_booster[id]': control(),
		'ran_booster[label]': control(),
		'ran_booster[scope]': scope,
		'ran_booster[target]': control(),
	};
	state.form.reset = () => {};
	const modal = {
		dataset: {},
		getAttribute(name) {
			return name === 'data-credential-modal' ? 'webhook' : null;
		},
		querySelector(selector) {
			return (
				{
					form: state.form,
					'.ran-booster-dialog__title': control(),
					'.ran-booster-secret-input': state.secret,
					'.ran-booster-webhook-scope': scope,
					'.ran-booster-webhook-target-field': field,
					'[data-webhook-secret-input]': state.secret,
					'[data-webhook-secret-tools]': state.root,
				}[selector] || null
			);
		},
		querySelectorAll() {
			return [];
		},
	};
	const populateCredentialModal = loadFunction('populateCredentialModal', {
		captureModalHiddenDefaults,
		ensureWebhookTargetOption,
		resetCredentialModal,
		syncModalNonce,
		updateWebhookFields,
	});

	try {
		// Dual-scope provider (owner listed first, like GitHub) defaults new secrets to repository.
		assert.doesNotThrow(() => populateCredentialModal(modal, control()));
		assert.equal(scope.selectedIndex, 1);
		assert.equal(scope.value, 'repository');
		assert.equal(target.required, true);
		assert.equal(label.textContent, 'Repository (required)');
		assert.equal(ownerOption.disabled, true);
		assert.equal(repoOption.disabled, false);

		// Editing an existing owner-scoped secret keeps owner scope and enables owner targets.
		const editOwner = control();
		editOwner.setAttribute('data-id', 'wh_owner_1');
		editOwner.setAttribute('data-scope', 'owner');
		editOwner.setAttribute('data-target', 'acme');
		ownerOption.dataset.webhookProfileId = 'wh_owner_1';
		populateCredentialModal(modal, editOwner);
		assert.equal(scope.value, 'owner');
		assert.equal(label.textContent, 'Owner (required)');
		assert.equal(ownerOption.disabled, false);
		assert.equal(repoOption.disabled, true);

		// Owner-only provider still falls back to owner scope.
		scope.options = [ownerScope];
		populateCredentialModal(modal, control());
		assert.equal(scope.value, 'owner');

		// Repository-only provider selects repository and tolerates unselected state.
		scope.options = [repositoryScope];
		populateCredentialModal(modal, control());
		assert.equal(scope.selectedIndex, 0);
		assert.equal(scope.value, 'repository');

		scope.selectedIndex = -1;
		assert.doesNotThrow(() => updateWebhookFields(modal));
	} finally {
		cleanup();
	}
});

test('payload URL copy uses the exact displayed endpoint', async () => {
	const copied = [];
	let reset;
	const input = control(
		'https://example.test/wp-json/ran-booster/v1/webhooks/gh?full=' +
			'long-value%2F'.repeat(40) +
			'&literal=a+b#complete'
	);
	const copy = control();
	copy.textContent = '';
	copy.setAttribute('aria-label', 'Copy payload URL');
	copy.setAttribute('title', 'Copy payload URL');
	const status = control();
	status.dataset = {
		copiedMessage: 'Payload URL copied.',
		copyFailedMessage: 'Copy failed.',
	};
	const root = {
		dataset: {},
		querySelector(selector) {
			return (
				{
					'[data-copy-value]': input,
					'[data-copy-value-button]': copy,
					'[data-copy-value-status]': status,
				}[selector] || null
			);
		},
	};
	globalThis.window = {
		setTimeout(callback) {
			reset = callback;
			return 1;
		},
		clearTimeout: () => {},
		navigator: {
			clipboard: {
				async writeText(value) {
					copied.push(value);
				},
			},
		},
	};

	try {
		copy.closest = () => root;
		await copyToClipboard(copy);
		assert.deepEqual(copied, [input.value]);
		assert.equal(copy.textContent, '');
		assert.equal(copy.getAttribute('aria-label'), 'Payload URL copied.');
		assert.equal(copy.getAttribute('title'), 'Payload URL copied.');
		assert.equal(input.focusCount, 0);
		assert.equal(copy.focusCount, 0);
		assert.equal(copy.classList.contains('is-copied'), true);
		assert.equal(status.textContent, 'Payload URL copied.');
		assert.equal(status.classList.contains('screen-reader-text'), true);
		reset();
		assert.equal(copy.classList.contains('is-copied'), false);
		assert.equal(copy.getAttribute('aria-label'), 'Copy payload URL');
		assert.equal(copy.getAttribute('title'), 'Copy payload URL');
		assert.equal(status.textContent, '');
	} finally {
		cleanup();
	}
});

test('payload URL copy failure selects the URL for manual copying', async () => {
	const input = control('https://example.test/webhook');
	const copy = control();
	copy.dataset = { copiedLabel: 'URL copied', copyLabel: 'Copy URL' };
	const status = control();
	status.dataset = {
		copiedMessage: 'Payload URL copied.',
		copyFailedMessage: 'Copy failed; use the browser command.',
	};
	const root = {
		dataset: {},
		querySelector(selector) {
			return (
				{
					'[data-copy-value]': input,
					'[data-copy-value-button]': copy,
					'[data-copy-value-status]': status,
				}[selector] || null
			);
		},
	};
	globalThis.window = {
		navigator: {},
		setTimeout: () => 1,
		clearTimeout: () => {},
	};

	try {
		copy.closest = () => root;
		await copyToClipboard(copy);
		assert.equal(input.focusCount, 1);
		assert.equal(input.selectCount, 1);
		assert.equal(
			status.textContent,
			'Copy failed; use the browser command.'
		);
	} finally {
		cleanup();
	}
});

test('pending URL outcomes cannot overwrite changed, detached or newer state', async () => {
	for (const scenario of [
		'changed',
		'rejected',
		'detached',
		'same-input',
		'repeat',
	]) {
		const input = control('https://example.test/old');
		const copy = control();
		copy.dataset = { copiedLabel: 'URL copied', copyLabel: 'Copy URL' };
		const status = control();
		status.dataset = {
			copiedMessage: 'URL copied.',
			copyFailedMessage: 'Copy failed.',
		};
		const root = {
			dataset: {},
			querySelector: (selector) =>
				({
					'[data-copy-value]': input,
					'[data-copy-value-button]': copy,
					'[data-copy-value-status]': status,
				})[selector],
		};
		const pending = [];
		globalThis.window = {
			setTimeout: () => 1,
			clearTimeout: () => {},
			navigator: {
				clipboard: {
					writeText: () =>
						new Promise((resolve, reject) =>
							pending.push({ resolve, reject })
						),
				},
			},
		};
		try {
			copy.closest = () => root;
			const first = copyToClipboard(copy);
			if (scenario === 'detached') {
				input.isConnected = false;
			}
			if (scenario === 'changed' || scenario === 'rejected') {
				input.value = 'https://example.test/new';
			}
			if (scenario === 'same-input') {
				resetClipboard(copy);
			}
			let second;
			if (scenario === 'repeat') {
				second = copyToClipboard(copy);
				assert.equal(pending.length, 1);
			}
			if (scenario === 'rejected') {
				pending[0].reject(new Error('denied'));
			} else {
				pending[0].resolve();
			}
			await first;
			assert.equal(
				status.textContent,
				scenario === 'repeat' ? 'URL copied.' : '',
				scenario
			);
			assert.equal(input.focusCount, 0, scenario);
			if (second) {
				await second;
				assert.equal(status.textContent, 'URL copied.');
			}
		} finally {
			cleanup();
		}
	}
});

test('initWebhookSecretTools binds each root once and scopes to the passed container', () => {
	const state = fixture({
		crypto: {
			getRandomValues(bytes) {
				bytes.fill(7);
			},
		},
	});
	state.root.dataset = {};
	let clickBindings = 0;
	let inputBindings = 0;
	let submitBindings = 0;
	const origGenAdd = state.generate.addEventListener;
	state.generate.addEventListener = (type, listener) => {
		if (type === 'click') {
			clickBindings += 1;
		}
		origGenAdd.call(state.generate, type, listener);
	};
	const origSecretAdd = state.secret.addEventListener;
	state.secret.addEventListener = (type, listener) => {
		if (type === 'input') {
			inputBindings += 1;
		}
		origSecretAdd.call(state.secret, type, listener);
	};
	const origFormAdd = state.form.addEventListener;
	state.form.addEventListener = (type, listener) => {
		if (type === 'submit') {
			submitBindings += 1;
		}
		origFormAdd.call(state.form, type, listener);
	};
	const scopedContainer = {
		querySelectorAll(selector) {
			assert.equal(selector, '[data-webhook-secret-tools]');
			return [state.root];
		},
	};
	try {
		initWebhookSecretTools(scopedContainer);
		initWebhookSecretTools(scopedContainer);
		initWebhookSecretTools();
		assert.equal(state.root.dataset.ranBoosterWebhookSecretBound, 'true');
		assert.equal(clickBindings, 1);
		assert.equal(inputBindings, 1);
		assert.equal(submitBindings, 1);
	} finally {
		cleanup();
	}
});
