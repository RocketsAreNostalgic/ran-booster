import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const signature = `\tfunction ${name}(`;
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
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

test('authoritative provider profile swaps rebind the live post-swap region instead of the detached target', () => {
	const calls = [];
	const liveRegion = {
		id: 'ran-booster-provider-profile-region',
		role: 'live',
	};
	const detachedTarget = {
		id: 'ran-booster-provider-profile-region',
		role: 'detached',
	};
	const handleProviderProfileSwap = loadFunction(
		'handleProviderProfileSwap',
		{
			document: {
				getElementById(id) {
					return id === 'ran-booster-provider-profile-region'
						? liveRegion
						: null;
				},
			},
			initCredentialSettings() {
				calls.push(['credentials']);
			},
			initAccessSecretTools(target) {
				calls.push(['access-tools', target.id, target.role]);
			},
			initWebhookSecretTools(target) {
				calls.push(['secret-tools', target.id, target.role]);
			},
			initManualWebhookSetup(target) {
				calls.push(['manual-setup', target.id, target.role]);
			},
		}
	);

	handleProviderProfileSwap({
		detail: { target: { id: 'unrelated-region' } },
	});
	assert.deepEqual(calls, []);

	handleProviderProfileSwap({
		detail: { target: detachedTarget },
	});
	assert.deepEqual(calls, [
		['secret-tools', 'ran-booster-provider-profile-region', 'live'],
		['access-tools', 'ran-booster-provider-profile-region', 'live'],
		['credentials'],
		['manual-setup', 'ran-booster-provider-profile-region', 'live'],
	]);
});

test('credential secret visibility reveals only entered text and resets to masked', () => {
	const listeners = new Map();
	const classes = new Set(['dashicons-visibility']);
	const attributes = new Map();
	const expiryInput = {
		dataset: {
			originalValue: '2026-10-19',
			providerMax: '2026-10-19',
			replacementStarted: 'false',
		},
		max: '2026-10-19',
		value: '2026-10-19',
	};
	const input = {
		dataset: { saved: 'true' },
		type: 'password',
		value: '',
		focusCount: 0,
		form: {
			elements: { 'ran_booster[expires_on]': expiryInput },
		},
		addEventListener(type, listener) {
			listeners.set(type, listener);
		},
		focus() {
			this.focusCount += 1;
		},
	};
	const visibility = {
		dataset: { hideLabel: 'Hide token', showLabel: 'Show token' },
		disabled: false,
		addEventListener(type, listener) {
			listeners.set(`visibility:${type}`, listener);
		},
		setAttribute(name, value) {
			attributes.set(name, String(value));
		},
	};
	const icon = {
		classList: {
			add(name) {
				classes.add(name);
			},
			remove(name) {
				classes.delete(name);
			},
			toggle(name, force) {
				if (force) {
					classes.add(name);
				} else {
					classes.delete(name);
				}
			},
		},
	};
	const tools = {
		dataset: {},
		querySelector(selector) {
			return {
				'.ran-booster-secret-input': input,
				'[data-access-secret-visibility]': visibility,
				'[data-access-secret-visibility-icon]': icon,
			}[selector];
		},
	};
	const accessSecretToolResets = new WeakMap();
	const initSecretVisibility = loadFunction('initSecretVisibility');
	const initAccessSecretTools = loadFunction('initAccessSecretTools', {
		accessSecretToolResets,
		document: null,
		initSecretVisibility,
	});

	initAccessSecretTools({
		querySelectorAll(selector) {
			assert.equal(selector, '[data-access-secret-tools]');
			return [tools];
		},
	});
	assert.equal(visibility.disabled, true);
	assert.equal(visibility.hidden, true);
	assert.equal(input.type, 'password');

	input.value = 'github_pat_test-value';
	listeners.get('input')();
	assert.equal(visibility.disabled, false);
	assert.equal(visibility.hidden, false);
	assert.equal(expiryInput.max, '');
	assert.equal(expiryInput.value, '');
	input.value = '';
	listeners.get('input')();
	assert.equal(expiryInput.max, '2026-10-19');
	assert.equal(expiryInput.value, '2026-10-19');
	input.value = 'github_pat_test-value';
	listeners.get('input')();
	listeners.get('visibility:click')();
	assert.equal(input.type, 'text');
	assert.equal(attributes.get('aria-pressed'), 'true');
	assert.equal(attributes.get('aria-label'), 'Show token');
	assert.equal(attributes.get('title'), 'Hide token');
	assert.equal(input.focusCount, 0);

	const resetCredentialModal = loadFunction('resetCredentialModal', {
		accessSecretToolResets,
		resetWebhookSecretTools() {
			assert.fail('An access modal must not reset webhook tools.');
		},
	});
	resetCredentialModal({
		querySelector(selector) {
			return {
				form: {
					reset() {
						input.value = '';
					},
				},
				'[data-access-secret-tools]': tools,
				'[data-webhook-secret-tools]': null,
			}[selector];
		},
	});
	assert.equal(input.value, '');
	assert.equal(input.type, 'password');
	assert.equal(visibility.hidden, true);
	assert.equal(attributes.get('aria-pressed'), 'false');
	assert.equal(attributes.get('aria-label'), 'Show token');
	assert.equal(classes.has('dashicons-visibility'), true);
	assert.equal(classes.has('dashicons-hidden'), false);
});

test('only verified provider profile success operations restore focus', () => {
	let focusCount = 0;
	globalThis.document = {
		querySelector(selector) {
			assert.equal(
				selector,
				'#ran-booster-provider-profile-region [data-ran-booster-provider-profile-focus]'
			);

			return {
				focus(options) {
					assert.deepEqual(options, { preventScroll: true });
					focusCount += 1;
				},
			};
		},
	};

	try {
		const handleProviderProfileSuccess = loadFunction(
			'handleProviderProfileSuccess',
			{ activeManualSetupDialog: null }
		);

		handleProviderProfileSuccess({
			detail: {
				operation: 'repository-webhook-management:manage-webhook',
			},
		});
		handleProviderProfileSuccess({ detail: {} });
		assert.equal(focusCount, 0);

		for (const operation of [
			'core:save-access-profile',
			'core:delete-access-profile',
			'core:save-webhook-profile',
		]) {
			handleProviderProfileSuccess({ detail: { operation } });
		}
		handleProviderProfileSuccess({
			detail: {
				value: { operation: 'core:delete-webhook-profile' },
			},
		});
		assert.equal(focusCount, 4);
	} finally {
		delete globalThis.document;
	}
});

test('the lifecycle handlers are registered on the post-swap and safe success events', () => {
	assert.match(
		source,
		/document\.addEventListener\('htmx:afterSwap', handleProviderProfileSwap\)/
	);
	assert.match(
		source,
		/'ran-booster:admin-mutation-success',\s+handleProviderProfileSuccess/
	);
	assert.match(source, /secretInput\.dataset\.saved === 'true'/);
	assert.match(source, /secretHelp\.dataset\.editMessage/);
	assert.match(
		source,
		/onClose:\s*\(\)\s*=>\s*\{[\s\S]+?resetCredentialModal\(modal\);/
	);
});

test('replace_credential deep-link auto-opens the Edit dialog with secret focus and cleans the URL', () => {
	function makeFixture({ availableOnInit = true, availableOnLoad = true }) {
		const document = new EventTarget();
		const window = new EventTarget();
		const replacedUrls = [];
		window.location = {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1#ran-booster-credential-editor',
			assign() {},
		};
		window.history = {
			state: { keep: true },
			replaceState(state, title, url) {
				replacedUrls.push({ state, title, url });
				window.location.href = url;
			},
		};
		const cancel = new EventTarget();
		const kind = new EventTarget();
		const removal = new EventTarget();
		const button = new EventTarget();
		button.isConnected = true;
		button.href = window.location.href;
		button.getAttribute = (name) => (name === 'data-id' ? 'cred_1' : '');
		const footer = { dataset: { dialogFooter: '' } };
		const form = new EventTarget();
		form.elements = {
			'ran_booster[id]': { value: 'cred_1' },
			'ran_booster[label]': { name: 'label' },
			'ran_booster[secret]': { name: 'secret' },
			'ran_booster[expires_on]': { value: '2027-01-01', dataset: {} },
		};
		form.querySelector = (selector) =>
			({
				'[data-dialog-footer]': footer,
				'[data-credential-cancel]': cancel,
			})[selector] || null;
		const editor = {
			isConnected: true,
			dataset: {},
			hidden: false,
			contains: () => !opened,
			querySelector(selector) {
				return {
					form,
					'.ran-booster-credential-kind': kind,
					'.ran-booster-credential-self-destruct': removal,
					'[data-credential-native-help]': {},
					'.ran-booster-dialog__title': {
						textContent: 'Edit repository credential',
					},
				}[selector];
			},
		};
		let opened = false;
		let focusTarget = null;
		let canOpen = availableOnInit;
		window.ranBoosterOpenDialog = (trigger, content, options) => {
			if (!canOpen) {
				return null;
			}
			assert.equal(trigger, button);
			assert.equal(content, form);
			assert.equal(options.footer, footer);
			assert.equal(options.title, 'Edit repository credential');
			assert.equal(options.disablePointerDismissal, true);
			focusTarget = options.initialFocus();
			opened = true;
			return {
				close() {
					opened = false;
					options.onClose?.();
				},
			};
		};
		document.querySelector = (selector) =>
			selector === '#ran-booster-credential-editor' ? editor : null;
		document.querySelectorAll = (selector) =>
			selector ===
			'.ran-booster-open-credential-modal[data-modal="access"]'
				? [button]
				: [];

		const initCredentialEditor = loadFunction('initCredentialEditor', {
			document,
			window,
			__: (text) => text,
			populateCredentialModal() {},
			updateCredentialFields() {},
			updateCredentialSelfDestructFields() {},
		});
		initCredentialEditor();
		return {
			editor,
			form,
			window,
			replacedUrls,
			get opened() {
				return opened;
			},
			get focusTarget() {
				return focusTarget;
			},
			fireLoad() {
				canOpen = availableOnLoad;
				window.dispatchEvent(new Event('load'));
			},
		};
	}

	const immediate = makeFixture({ availableOnInit: true });
	assert.equal(immediate.opened, true);
	assert.equal(immediate.editor.hidden, true);
	assert.equal(
		immediate.focusTarget,
		immediate.form.elements['ran_booster[secret]']
	);
	assert.deepEqual(immediate.replacedUrls, [
		{
			state: { keep: true },
			title: '',
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
		},
	]);

	const deferred = makeFixture({
		availableOnInit: false,
		availableOnLoad: true,
	});
	assert.equal(deferred.opened, false);
	assert.equal(
		deferred.editor.hidden,
		false,
		'inline fallback stays visible until the overlay runtime publishes Dialog'
	);
	deferred.fireLoad();
	assert.equal(deferred.opened, true);
	assert.equal(deferred.editor.hidden, true);
	assert.equal(
		deferred.focusTarget,
		deferred.form.elements['ran_booster[secret]']
	);

	const unavailable = makeFixture({
		availableOnInit: false,
		availableOnLoad: false,
	});
	unavailable.fireLoad();
	assert.equal(unavailable.opened, false);
	assert.equal(
		unavailable.editor.hidden,
		false,
		'inline fallback stays visible when the dialog runtime never loads'
	);
	assert.deepEqual(unavailable.replacedUrls, []);
});

test('delete credential modal guards other Delete triggers while a shared request is pending and binds failure recovery to the original trigger', () => {
	const formListeners = new Map();
	const makeButton = (id, label) => {
		const attrs = new Map();
		const classes = new Set();
		const listeners = new Map();
		return {
			id,
			label,
			dataset: { credentialId: id, credentialLabel: label },
			classList: {
				add: (name) => classes.add(name),
				remove: (name) => classes.delete(name),
				contains: (name) => classes.has(name),
			},
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener: (type, fn) => listeners.set(type, fn),
			click() {
				const event = {
					button: 0,
					defaultPrevented: false,
					preventDefault() {
						this.defaultPrevented = true;
					},
				};
				listeners.get('click')?.(event);
				return event;
			},
		};
	};

	const triggerA = makeButton('cred-a', 'Deploy Token A');
	const triggerB = makeButton('cred-b', 'Deploy Token B');
	const cancel = { addEventListener() {} };
	const errorRegion = {
		hidden: true,
		textContent: 'Could not delete credential.',
		focusCalls: 0,
		focus() {
			this.focusCalls += 1;
		},
	};
	const footer = {
		querySelector(selector) {
			return selector === '[data-delete-credential-cancel]'
				? cancel
				: null;
		},
	};
	let submitCount = 0;
	const form = {
		reset() {},
		requestSubmit() {
			submitCount += 1;
		},
		addEventListener(type, fn) {
			formListeners.set(type, fn);
		},
		querySelector(selector) {
			return (
				{
					'[data-dialog-footer]': footer,
					'#ran-booster-delete-access-profile-error': errorRegion,
					'[data-delete-credential-confirm]': {
						disabled: false,
						textContent: 'Delete credential',
					},
					'[data-delete-credential-replacement-field]': {
						hidden: true,
					},
				}[selector] || null
			);
		},
	};
	const titleNode = { textContent: '' };
	const modal = {
		hidden: true,
		dataset: {},
		removeAttribute() {},
		querySelector(selector) {
			return (
				{
					form,
					'.ran-booster-dialog__title': titleNode,
				}[selector] || null
			);
		},
	};

	const populated = [];
	const confirmCalls = [];
	const openDialogCalls = [];
	const announcements = [];
	const win = {
		ranBoosterAnnounce(text, politeness, region) {
			announcements.push({ text, politeness, region });
		},
		ranBoosterOpenDialog: Object.assign(
			(trigger, content, options) => {
				openDialogCalls.push({ trigger, content, options });
				return {
					close() {
						options.onClose?.();
					},
				};
			},
			{
				confirm(
					trigger,
					title,
					description,
					onConfirm,
					onCancel,
					options
				) {
					confirmCalls.push({
						trigger,
						title,
						description,
						onConfirm,
						onCancel,
						options,
					});
					return { close() {} };
				},
			}
		),
	};
	const doc = {
		querySelector(selector) {
			return selector === '[data-credential-delete-modal]' ? modal : null;
		},
		querySelectorAll(selector) {
			return selector === '.ran-booster-open-delete-credential-modal'
				? [triggerA, triggerB]
				: [];
		},
	};

	const initDeleteCredentialDialog = loadFunction(
		'initDeleteCredentialDialog',
		{
			document: doc,
			window: win,
			__: (text) => text,
			deleteCredentialModalStates: new WeakMap(),
			populateDeleteCredentialModal(_modal, button) {
				populated.push(button.id);
				titleNode.textContent = `Delete ${button.label}?`;
			},
			clearAllFieldErrors() {},
			clearFormSummaryError() {},
			bindFieldErrorValidation() {},
			validateDeleteCredentialForm() {
				return true;
			},
		}
	);
	initDeleteCredentialDialog();

	// 1. Click Credential A and confirm its AlertDialog so the shared delete request becomes pending.
	const clickA = triggerA.click();
	assert.equal(clickA.defaultPrevented, true);
	assert.equal(confirmCalls.length, 1);
	assert.equal(confirmCalls[0].trigger, triggerA);
	confirmCalls[0].onConfirm();
	assert.equal(submitCount, 1);
	assert.equal(triggerA.getAttribute('aria-busy'), 'true');
	assert.equal(triggerA.getAttribute('aria-disabled'), 'true');

	// 2. While Credential A's request is in flight, clicking Credential B must be prevented
	//    without mutating the shared form or opening a second AlertDialog.
	const clickBWhilePending = triggerB.click();
	assert.equal(clickBWhilePending.defaultPrevented, true);
	assert.deepEqual(populated, ['cred-a']);
	assert.equal(confirmCalls.length, 1);

	// 3. When Credential A's request fails, triggerA clears busy state and the error dialog opens
	//    anchored to triggerA with Credential A's title (never hijacked by triggerB).
	formListeners.get('htmx:afterRequest')({
		type: 'htmx:afterRequest',
		detail: { successful: false, xhr: { status: 422 } },
	});
	assert.equal(triggerA.getAttribute('aria-busy'), null);
	assert.equal(triggerA.getAttribute('aria-disabled'), null);
	assert.equal(openDialogCalls.length, 1);
	assert.equal(openDialogCalls[0].trigger, triggerA);
	assert.equal(openDialogCalls[0].options.title, 'Delete Deploy Token A?');
	assert.equal(errorRegion.hidden, false);
	assert.equal(announcements.length, 1);
	assert.equal(announcements[0].politeness, 'assertive');

	// 4. After recovery closes, clicking Credential B works normally again.
	openDialogCalls[0].options.onClose?.();
	const clickBAfter = triggerB.click();
	assert.equal(clickBAfter.defaultPrevented, true);
	assert.deepEqual(populated, ['cred-a', 'cred-b']);
	assert.equal(confirmCalls.length, 2);
	assert.equal(confirmCalls[1].trigger, triggerB);
});

test('access, webhook, delete, and swap modals hand off each trigger target-bound nonce and reset cleanly', () => {
	const makeButton = (attrs) => ({
		hasAttribute(name) {
			return Object.prototype.hasOwnProperty.call(attrs, name);
		},
		getAttribute(name) {
			return Object.prototype.hasOwnProperty.call(attrs, name)
				? attrs[name]
				: null;
		},
	});

	// 1. Access credential modal hands off Profile A, Profile B, and Add nonces.
	const accessNonce = {
		value: 'nonce-create-default',
		defaultValue: 'nonce-create-default',
	};
	const accessId = { value: '' };
	const accessLabel = { value: '' };
	const accessKind = {
		value: 'pat',
		dataset: {},
		options: [{ value: 'pat' }],
	};
	const accessExpiry = { value: '', dataset: {}, max: '' };
	const accessSelfDestruct = { checked: false };
	const accessSecret = { required: true, dataset: {} };
	const accessForm = {
		elements: {
			_wpnonce: accessNonce,
			'ran_booster[id]': accessId,
			'ran_booster[label]': accessLabel,
			'ran_booster[kind]': accessKind,
			'ran_booster[expires_on]': accessExpiry,
			'ran_booster[self_destruct]': accessSelfDestruct,
		},
		reset() {},
	};
	const accessModal = {
		dataset: {},
		getAttribute(name) {
			return {
				'data-credential-modal': 'access',
				'data-provider-label': 'GitHub',
			}[name];
		},
		querySelector(selector) {
			return {
				form: accessForm,
				'.ran-booster-dialog__title': { textContent: '' },
				'.ran-booster-secret-input': accessSecret,
				'[data-access-secret-help]': { dataset: {}, textContent: '' },
				'[data-access-secret-tools]': null,
				'[data-webhook-secret-tools]': null,
			}[selector];
		},
		querySelectorAll() {
			return [];
		},
	};
	const resetCredentialModal = loadFunction('resetCredentialModal', {
		accessSecretToolResets: new WeakMap(),
		resetWebhookSecretTools() {},
	});
	const populateCredentialModal = loadFunction('populateCredentialModal', {
		__: (text) => text,
		sprintf: (format, value) => format.replace('%s', value),
		resetCredentialModal,
		updateCredentialFields() {},
		updateCredentialSelfDestructFields() {},
		ensureWebhookTargetOption() {},
		updateWebhookFields() {},
	});

	populateCredentialModal(
		accessModal,
		makeButton({
			'data-id': 'cred_a',
			'data-label': 'Token A',
			'data-kind': 'pat',
			'data-nonce': 'nonce-replace-cred-a',
		})
	);
	assert.equal(accessId.value, 'cred_a');
	assert.equal(accessNonce.value, 'nonce-replace-cred-a');

	populateCredentialModal(
		accessModal,
		makeButton({
			'data-id': 'cred_b',
			'data-label': 'Token B',
			'data-kind': 'pat',
			'data-nonce': 'nonce-replace-cred-b',
		})
	);
	assert.equal(accessId.value, 'cred_b');
	assert.equal(accessNonce.value, 'nonce-replace-cred-b');

	populateCredentialModal(
		accessModal,
		makeButton({
			'data-nonce': 'nonce-create-access',
		})
	);
	assert.equal(accessId.value, '');
	assert.equal(accessNonce.value, 'nonce-create-access');

	resetCredentialModal(accessModal);
	assert.equal(accessNonce.value, 'nonce-create-default');

	// 2. Delete credential modal hands off per-profile delete nonce and clears when absent.
	const deleteNonce = { value: '', defaultValue: '' };
	const deleteId = { value: '' };
	const deleteForm = {
		elements: {
			_wpnonce: deleteNonce,
			'ran_booster[id]': deleteId,
		},
		reset() {},
	};
	const makeToggleNode = () => ({
		hidden: false,
		textContent: '',
		toggleAttribute(name, force) {
			if (name === 'hidden') {
				this.hidden = Boolean(force);
			}
		},
	});
	const deleteModal = {
		dataset: {},
		ownerDocument: { getElementById: () => null },
		querySelector(selector) {
			return {
				form: deleteForm,
				'[data-delete-credential-in-use]': makeToggleNode(),
				'[data-delete-credential-unused]': makeToggleNode(),
				'[data-delete-credential-public-default]': makeToggleNode(),
				'[data-delete-credential-public-transfer]': makeToggleNode(),
				'[data-delete-credential-public-transfer-input]': {
					disabled: false,
					checked: false,
				},
				'[data-delete-credential-packages]': makeToggleNode(),
				'[data-delete-credential-package-list]': {
					replaceChildren() {},
				},
				'[data-delete-credential-confirm]': { disabled: false },
				'[data-delete-credential-replacement-field]': makeToggleNode(),
				'[data-delete-credential-replacement]': {
					options: [],
					value: '',
					disabled: false,
					required: false,
				},
				'[data-delete-credential-label]': { textContent: '' },
			}[selector];
		},
	};
	const populateDeleteCredentialModal = loadFunction(
		'populateDeleteCredentialModal',
		{
			__: (text) => text,
			_n: (s, p, n) => (n === 1 ? s : p),
			sprintf: (format, value) =>
				format.replace('%s', value).replace('%d', String(value)),
		}
	);

	populateDeleteCredentialModal(
		deleteModal,
		makeButton({
			'data-id': 'cred_a',
			'data-label': 'Token A',
			'data-usage-total': '0',
			'data-nonce': 'nonce-delete-cred-a',
		})
	);
	assert.equal(deleteId.value, 'cred_a');
	assert.equal(deleteNonce.value, 'nonce-delete-cred-a');

	populateDeleteCredentialModal(
		deleteModal,
		makeButton({
			'data-id': 'cred_b',
			'data-label': 'Token B',
			'data-usage-total': '0',
			'data-nonce': 'nonce-delete-cred-b',
		})
	);
	assert.equal(deleteId.value, 'cred_b');
	assert.equal(deleteNonce.value, 'nonce-delete-cred-b');

	// 3. Swap credential modal hands off per-profile swap nonce.
	const swapNonce = { value: '', defaultValue: '' };
	const swapId = { value: '' };
	const swapForm = {
		elements: {
			_wpnonce: swapNonce,
			'ran_booster[id]': swapId,
		},
		reset() {},
	};
	const swapModal = {
		dataset: {},
		ownerDocument: { getElementById: () => null },
		querySelector(selector) {
			return {
				form: swapForm,
				'[data-swap-credential-in-use]': makeToggleNode(),
				'[data-swap-credential-packages]': makeToggleNode(),
				'[data-swap-credential-package-list]': {
					replaceChildren() {},
				},
				'[data-swap-credential-replacement]': {
					options: [],
					value: '',
					disabled: false,
					required: false,
				},
				'[data-swap-credential-replacement-help]': {
					dataset: {},
					textContent: '',
				},
				'[data-swap-credential-public-only]': makeToggleNode(),
				'[data-swap-credential-public-transfer]': makeToggleNode(),
				'[data-swap-credential-public-transfer-input]': {
					disabled: false,
					checked: false,
				},
				'[data-swap-credential-confirm]': { disabled: false },
				'[data-swap-credential-label]': { textContent: '' },
			}[selector];
		},
	};
	const populateSwapCredentialModal = loadFunction(
		'populateSwapCredentialModal',
		{
			__: (text) => text,
			_n: (s, p, n) => (n === 1 ? s : p),
			sprintf: (format, value) =>
				format.replace('%s', value).replace('%d', String(value)),
		}
	);

	populateSwapCredentialModal(
		swapModal,
		makeButton({
			'data-id': 'cred_a',
			'data-label': 'Token A',
			'data-usage-total': '1',
			'data-nonce': 'nonce-swap-cred-a',
		})
	);
	assert.equal(swapId.value, 'cred_a');
	assert.equal(swapNonce.value, 'nonce-swap-cred-a');

	populateSwapCredentialModal(
		swapModal,
		makeButton({
			'data-id': 'cred_b',
			'data-label': 'Token B',
			'data-usage-total': '1',
			'data-nonce': 'nonce-swap-cred-b',
		})
	);
	assert.equal(swapId.value, 'cred_b');
	assert.equal(swapNonce.value, 'nonce-swap-cred-b');

	// 4. Webhook secret modal hands off Secret A, Secret B, and Add webhook nonces.
	const webhookNonce = {
		value: 'nonce-create-webhook-default',
		defaultValue: 'nonce-create-webhook-default',
	};
	const webhookId = { value: '' };
	const webhookLabel = { value: '' };
	const webhookScope = {
		value: 'repository',
		options: [{ value: 'repository' }],
	};
	const webhookTarget = { value: '' };
	const webhookSecret = { required: true, dataset: {}, placeholder: '' };
	const webhookForm = {
		dataset: {},
		elements: {
			_wpnonce: webhookNonce,
			'ran_booster[id]': webhookId,
			'ran_booster[label]': webhookLabel,
			'ran_booster[scope]': webhookScope,
			'ran_booster[target]': webhookTarget,
		},
		reset() {},
	};
	const webhookModal = {
		dataset: {},
		getAttribute(name) {
			return {
				'data-credential-modal': 'webhook',
				'data-provider-label': 'GitHub',
			}[name];
		},
		querySelector(selector) {
			return {
				form: webhookForm,
				'.ran-booster-dialog__title': { textContent: '' },
				'.ran-booster-secret-input': webhookSecret,
				'[data-webhook-secret-input]': webhookSecret,
				'[data-ran-booster-webhook-in-use-warning]': makeToggleNode(),
				'[data-access-secret-tools]': null,
				'[data-webhook-secret-tools]': null,
			}[selector];
		},
		querySelectorAll() {
			return [];
		},
	};

	populateCredentialModal(
		webhookModal,
		makeButton({
			'data-id': 'hook_a',
			'data-label': 'Hook A',
			'data-scope': 'repository',
			'data-target': 'acme/a',
			'data-nonce': 'nonce-replace-hook-a',
		})
	);
	assert.equal(webhookId.value, 'hook_a');
	assert.equal(webhookNonce.value, 'nonce-replace-hook-a');

	populateCredentialModal(
		webhookModal,
		makeButton({
			'data-id': 'hook_b',
			'data-label': 'Hook B',
			'data-scope': 'repository',
			'data-target': 'acme/b',
			'data-nonce': 'nonce-replace-hook-b',
		})
	);
	assert.equal(webhookId.value, 'hook_b');
	assert.equal(webhookNonce.value, 'nonce-replace-hook-b');

	populateCredentialModal(
		webhookModal,
		makeButton({
			'data-nonce': 'nonce-create-webhook',
		})
	);
	assert.equal(webhookId.value, '');
	assert.equal(webhookNonce.value, 'nonce-create-webhook');
});
