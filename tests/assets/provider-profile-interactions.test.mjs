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
	const iconAttributes = new Map([['data-icon-state', 'eye']]);
	const iconChildren = [];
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
		ownerDocument: {
			getElementById(id) {
				if (id !== 'ran-booster-admin-icons') {
					return null;
				}
				return {
					content: {
						querySelector(selector) {
							const match = selector.match(
								/data-ran-booster-admin-icon="([^"]+)"/
							);
							if (!match) {
								return null;
							}
							const iconName = match[1];
							return {
								cloneNode() {
									const cloneAttrs = new Map([
										[
											'data-ran-booster-admin-icon',
											iconName,
										],
									]);
									return {
										iconName,
										removeAttribute(name) {
											cloneAttrs.delete(name);
										},
										hasAttribute(name) {
											return cloneAttrs.has(name);
										},
									};
								},
							};
						},
					},
				};
			},
		},
		setAttribute(name, value) {
			iconAttributes.set(name, String(value));
		},
		replaceChildren(...nodes) {
			iconChildren.splice(0, iconChildren.length, ...nodes);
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
		captureModalHiddenDefaults() {},
		restoreModalHiddenDefaults() {},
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
	assert.equal(iconAttributes.get('data-icon-state'), 'eye');
	assert.equal(iconChildren.length, 1);
	assert.equal(iconChildren[0].iconName, 'eye');
	assert.equal(
		iconChildren[0].hasAttribute('data-ran-booster-admin-icon'),
		false
	);
});

test('the lifecycle handlers are registered on the post-swap event', () => {
	assert.match(
		source,
		/document\.addEventListener\('htmx:afterSwap', handleProviderProfileSwap\)/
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
			bindFieldErrorValidation() {},
			captureModalHiddenDefaults() {},
			clearAllFieldErrors() {},
			clearFieldError() {},
			clearFormSummaryError() {},
			isModifiedClick: loadFunction('isModifiedClick'),
			populateCredentialModal() {},
			resetCredentialModal() {},
			updateCredentialFields() {},
			updateCredentialSelfDestructFields() {},
			validateCredentialForm() {
				return [];
			},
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
			captureModalHiddenDefaults() {
				return { initialProfileId: null, initialNonce: null };
			},
			restoreModalHiddenDefaults() {},
			deleteCredentialModalStates: new WeakMap(),
			isHtmxFailureEvent: loadFunction('isHtmxFailureEvent'),
			isModifiedClick: loadFunction('isModifiedClick'),
			revealModalErrorRegion: loadFunction('revealModalErrorRegion', {
				window: win,
			}),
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
	// Emulate HTML <input type="hidden"> semantics where mutating .value ALSO updates .defaultValue
	// (the value content attribute), and HTMLFormElement.reset() does not reset hidden inputs.
	const makeHiddenInput = (initialValue) => {
		let current = String(initialValue);
		return {
			type: 'hidden',
			get value() {
				return current;
			},
			set value(next) {
				current = String(next);
			},
			get defaultValue() {
				return current;
			},
			set defaultValue(next) {
				current = String(next);
			},
		};
	};
	const makeButton = (attrs) => {
		const listeners = new Map();
		return {
			dataset: {},
			isConnected: true,
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
			classList: {
				add() {},
				remove() {},
				contains: () => false,
			},
			hasAttribute(name) {
				return Object.prototype.hasOwnProperty.call(attrs, name);
			},
			getAttribute(name) {
				return Object.prototype.hasOwnProperty.call(attrs, name)
					? attrs[name]
					: null;
			},
			setAttribute(name, value) {
				attrs[name] = String(value);
			},
			removeAttribute(name) {
				delete attrs[name];
			},
			addEventListener(type, fn) {
				listeners.set(type, fn);
			},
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
	const makeToggleNode = () => ({
		hidden: false,
		textContent: '',
		toggleAttribute(name, force) {
			if (name === 'hidden') {
				this.hidden = Boolean(force);
			}
		},
	});

	const modalHiddenDefaults = new WeakMap();
	const captureModalHiddenDefaults = loadFunction(
		'captureModalHiddenDefaults',
		{ modalHiddenDefaults }
	);
	const restoreModalHiddenDefaults = loadFunction(
		'restoreModalHiddenDefaults',
		{ captureModalHiddenDefaults }
	);
	const resetCredentialModal = loadFunction('resetCredentialModal', {
		accessSecretToolResets: new WeakMap(),
		resetWebhookSecretTools() {},
		captureModalHiddenDefaults,
		restoreModalHiddenDefaults,
	});
	const syncModalNonce = loadFunction('syncModalNonce');
	const populateCredentialUsageBase = loadFunction(
		'populateCredentialUsageBase',
		{
			__: (text) => text,
			_n: (s, p, n) => (n === 1 ? s : p),
			sprintf: (format, value) =>
				format.replace('%s', value).replace('%d', String(value)),
			captureModalHiddenDefaults,
			syncModalNonce,
		}
	);
	const populateCredentialModal = loadFunction('populateCredentialModal', {
		__: (text) => text,
		sprintf: (format, value) => format.replace('%s', value),
		captureModalHiddenDefaults,
		resetCredentialModal,
		syncModalNonce,
		updateCredentialFields() {},
		updateCredentialSelfDestructFields() {},
		ensureWebhookTargetOption() {},
		updateWebhookFields() {},
	});
	const populateDeleteCredentialModal = loadFunction(
		'populateDeleteCredentialModal',
		{
			populateCredentialUsageBase,
		}
	);
	const populateSwapCredentialModal = loadFunction(
		'populateSwapCredentialModal',
		{
			populateCredentialUsageBase,
		}
	);

	// 1. Access credential modal snapshots initial hidden profile ID & nonce at init, hands off
	//    Profile A/B/Add nonces, and restores initial rendered values on close/cancel even though
	//    mutating hidden .value overwrites .defaultValue.
	const accessNonce = makeHiddenInput('nonce-create-default');
	const accessId = makeHiddenInput('');
	const accessLabel = { value: '' };
	const accessKind = {
		value: 'pat',
		dataset: {},
		options: [{ value: 'pat' }],
		addEventListener() {},
	};
	const accessExpiry = { value: '', dataset: {}, max: '' };
	const accessSelfDestruct = { checked: false, addEventListener() {} };
	const accessSecret = { required: true, dataset: {} };
	const accessCancel = { addEventListener() {} };
	const accessFooter = {};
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
		addEventListener() {},
		getAttribute: () => null,
		removeAttribute() {},
		querySelector(selector) {
			return (
				{
					'[data-dialog-footer]': accessFooter,
					'[data-credential-cancel]': accessCancel,
				}[selector] || null
			);
		},
	};
	const accessModal = {
		dataset: {},
		hidden: true,
		contains: () => true,
		getAttribute(name) {
			return {
				'data-credential-modal': 'access',
				'data-provider-label': 'GitHub',
			}[name];
		},
		querySelector(selector) {
			return (
				{
					form: accessForm,
					'.ran-booster-dialog__title': { textContent: '' },
					'.ran-booster-secret-input': accessSecret,
					'.ran-booster-credential-kind': accessKind,
					'.ran-booster-credential-self-destruct': accessSelfDestruct,
					'[data-credential-native-help]': { hidden: false },
					'[data-access-secret-help]': {
						dataset: {},
						textContent: '',
					},
					'[data-access-secret-tools]': null,
					'[data-webhook-secret-tools]': null,
				}[selector] || null
			);
		},
		querySelectorAll() {
			return [];
		},
	};
	const accessTriggerA = makeButton({
		'data-id': 'cred_a',
		'data-label': 'Token A',
		'data-kind': 'pat',
		'data-nonce': 'nonce-replace-cred-a',
	});
	const accessTriggerB = makeButton({
		'data-id': 'cred_b',
		'data-label': 'Token B',
		'data-kind': 'pat',
		'data-nonce': 'nonce-replace-cred-b',
	});
	const accessTriggerAdd = makeButton({
		'data-nonce': 'nonce-create-access',
	});
	let accessDialogClose = null;
	const initCredentialEditor = loadFunction('initCredentialEditor', {
		document: {
			querySelector(selector) {
				return selector === '#ran-booster-credential-editor'
					? accessModal
					: null;
			},
			querySelectorAll(selector) {
				return selector ===
					'.ran-booster-open-credential-modal[data-modal="access"]'
					? [accessTriggerA, accessTriggerB, accessTriggerAdd]
					: [];
			},
		},
		window: {
			location: {
				href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				assign() {},
			},
			ranBoosterOpenDialog(_trigger, _content, options) {
				accessDialogClose = () => options.onClose?.();
				return { close: accessDialogClose };
			},
		},
		__: (text) => text,
		bindFieldErrorValidation() {},
		captureModalHiddenDefaults,
		clearAllFieldErrors() {},
		clearFieldError() {},
		clearFormSummaryError() {},
		isModifiedClick: loadFunction('isModifiedClick'),
		resetCredentialModal,
		populateCredentialModal,
		updateCredentialFields() {},
		updateCredentialSelfDestructFields() {},
		validateCredentialForm() {
			return [];
		},
	});
	initCredentialEditor();

	accessTriggerA.click();
	assert.equal(accessId.value, 'cred_a');
	assert.equal(accessId.defaultValue, 'cred_a');
	assert.equal(accessNonce.value, 'nonce-replace-cred-a');
	assert.equal(accessNonce.defaultValue, 'nonce-replace-cred-a');

	// Closing/cancelling the dialog restores initial rendered profile ID & nonce, not .defaultValue.
	accessDialogClose();
	assert.equal(accessId.value, '');
	assert.equal(accessNonce.value, 'nonce-create-default');

	accessTriggerB.click();
	assert.equal(accessId.value, 'cred_b');
	assert.equal(accessNonce.value, 'nonce-replace-cred-b');

	accessDialogClose();
	assert.equal(accessId.value, '');
	assert.equal(accessNonce.value, 'nonce-create-default');

	accessTriggerAdd.click();
	assert.equal(accessId.value, '');
	assert.equal(accessNonce.value, 'nonce-create-access');

	// Missing data-nonce on a subsequent trigger falls back to initial rendered nonce, never stale Profile B.
	populateCredentialModal(accessModal, makeButton({}));
	assert.equal(accessId.value, '');
	assert.equal(accessNonce.value, 'nonce-create-default');

	// 2. Delete credential modal snapshots initial empty hidden profile ID & nonce, hands off
	//    per-profile delete nonces, and restores both hidden inputs on AlertDialog cancel / close.
	const deleteNonce = makeHiddenInput('');
	const deleteId = makeHiddenInput('');
	const deleteCancel = { addEventListener() {} };
	const deleteFooter = {
		querySelector(selector) {
			return selector === '[data-delete-credential-cancel]'
				? deleteCancel
				: null;
		},
	};
	const deleteForm = {
		elements: {
			_wpnonce: deleteNonce,
			'ran_booster[id]': deleteId,
		},
		reset() {},
		addEventListener() {},
		querySelector(selector) {
			return (
				{
					'[data-dialog-footer]': deleteFooter,
					'[data-delete-credential-confirm]': { disabled: false },
					'[data-delete-credential-replacement-field]': {
						hidden: true,
					},
					'#ran-booster-delete-access-modal-description': {
						textContent: 'Delete this credential?',
					},
				}[selector] || null
			);
		},
	};
	const deleteModal = {
		hidden: true,
		dataset: {},
		ownerDocument: { getElementById: () => null },
		querySelector(selector) {
			return (
				{
					form: deleteForm,
					'.ran-booster-dialog__title': {
						textContent: 'Delete repository credential?',
					},
					'[data-delete-credential-in-use]': makeToggleNode(),
					'[data-delete-credential-unused]': makeToggleNode(),
					'[data-delete-credential-public-default]': makeToggleNode(),
					'[data-delete-credential-public-transfer]':
						makeToggleNode(),
					'[data-delete-credential-public-transfer-input]': {
						disabled: false,
						checked: false,
					},
					'[data-delete-credential-packages]': makeToggleNode(),
					'[data-delete-credential-package-list]': {
						replaceChildren() {},
					},
					'[data-delete-credential-confirm]': { disabled: false },
					'[data-delete-credential-replacement-field]':
						makeToggleNode(),
					'[data-delete-credential-replacement]': {
						options: [],
						value: '',
						disabled: false,
						required: false,
					},
					'[data-delete-credential-label]': { textContent: '' },
				}[selector] || null
			);
		},
	};
	const deleteTriggerA = makeButton({
		'data-id': 'cred_a',
		'data-label': 'Token A',
		'data-usage-total': '0',
		'data-nonce': 'nonce-delete-cred-a',
	});
	const deleteTriggerB = makeButton({
		'data-id': 'cred_b',
		'data-label': 'Token B',
		'data-usage-total': '0',
		'data-nonce': 'nonce-delete-cred-b',
	});
	let deleteConfirmCancel = null;
	const initDeleteCredentialDialog = loadFunction(
		'initDeleteCredentialDialog',
		{
			document: {
				querySelector(selector) {
					return selector === '[data-credential-delete-modal]'
						? deleteModal
						: null;
				},
				querySelectorAll(selector) {
					return selector ===
						'.ran-booster-open-delete-credential-modal'
						? [deleteTriggerA, deleteTriggerB]
						: [];
				},
			},
			window: {
				ranBoosterOpenDialog: Object.assign(() => null, {
					confirm(_trigger, _title, _desc, _onConfirm, onCancel) {
						deleteConfirmCancel = onCancel;
						return true;
					},
				}),
			},
			__: (text) => text,
			deleteCredentialModalStates: new WeakMap(),
			captureModalHiddenDefaults,
			restoreModalHiddenDefaults,
			isModifiedClick: loadFunction('isModifiedClick'),
			populateDeleteCredentialModal,
			clearAllFieldErrors() {},
			clearFormSummaryError() {},
			bindFieldErrorValidation() {},
			validateDeleteCredentialForm: () => true,
		}
	);
	initDeleteCredentialDialog();

	deleteTriggerA.click();
	assert.equal(deleteId.value, 'cred_a');
	assert.equal(deleteNonce.value, 'nonce-delete-cred-a');
	assert.equal(deleteNonce.defaultValue, 'nonce-delete-cred-a');

	deleteConfirmCancel();
	assert.equal(deleteId.value, '');
	assert.equal(deleteNonce.value, '');

	deleteTriggerB.click();
	assert.equal(deleteId.value, 'cred_b');
	assert.equal(deleteNonce.value, 'nonce-delete-cred-b');

	// A trigger missing data-nonce must clear back to initial rendered value, never Profile B's nonce.
	populateDeleteCredentialModal(
		deleteModal,
		makeButton({
			'data-id': 'cred_c',
			'data-label': 'Token C',
			'data-usage-total': '0',
		})
	);
	assert.equal(deleteId.value, 'cred_c');
	assert.equal(deleteNonce.value, '');

	// 3. Swap credential modal snapshots initial empty hidden profile ID & nonce, hands off
	//    per-profile swap nonces, and restores both hidden inputs on close/cancel.
	const swapNonce = makeHiddenInput('');
	const swapId = makeHiddenInput('');
	const swapCancel = { addEventListener() {} };
	const swapFooter = {
		querySelector(selector) {
			return selector === '[data-swap-credential-cancel]'
				? swapCancel
				: null;
		},
	};
	const swapForm = {
		elements: {
			_wpnonce: swapNonce,
			'ran_booster[id]': swapId,
		},
		reset() {},
		addEventListener() {},
		querySelector(selector) {
			return (
				{
					'[data-dialog-footer]': swapFooter,
				}[selector] || null
			);
		},
	};
	const swapModal = {
		dataset: {},
		ownerDocument: { getElementById: () => null },
		querySelector(selector) {
			return (
				{
					form: swapForm,
					'.ran-booster-dialog__title': {
						textContent: 'Swap credential consumers',
					},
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
				}[selector] || null
			);
		},
	};
	const swapTriggerA = makeButton({
		'data-id': 'cred_a',
		'data-label': 'Token A',
		'data-usage-total': '1',
		'data-nonce': 'nonce-swap-cred-a',
	});
	const swapTriggerB = makeButton({
		'data-id': 'cred_b',
		'data-label': 'Token B',
		'data-usage-total': '1',
		'data-nonce': 'nonce-swap-cred-b',
	});
	let swapDialogClose = null;
	const initSwapCredentialDialog = loadFunction('initSwapCredentialDialog', {
		document: {
			querySelector(selector) {
				return selector === '[data-credential-swap-modal]'
					? swapModal
					: null;
			},
			querySelectorAll(selector) {
				return selector === '.ran-booster-open-swap-credential-modal'
					? [swapTriggerA, swapTriggerB]
					: [];
			},
		},
		window: {
			ranBoosterOpenDialog(_trigger, _content, options) {
				swapDialogClose = () => options.onClose?.();
				return { close: swapDialogClose };
			},
		},
		__: (text) => text,
		activeSwapDialogs: new WeakMap(),
		captureModalHiddenDefaults,
		restoreModalHiddenDefaults,
		isModifiedClick: loadFunction('isModifiedClick'),
		populateSwapCredentialModal,
		clearAllFieldErrors() {},
		clearFormSummaryError() {},
		bindFieldErrorValidation() {},
		validateSwapCredentialForm: () => true,
	});
	initSwapCredentialDialog();

	swapTriggerA.click();
	assert.equal(swapId.value, 'cred_a');
	assert.equal(swapNonce.value, 'nonce-swap-cred-a');
	assert.equal(swapNonce.defaultValue, 'nonce-swap-cred-a');

	swapDialogClose();
	assert.equal(swapId.value, '');
	assert.equal(swapNonce.value, '');

	swapTriggerB.click();
	assert.equal(swapId.value, 'cred_b');
	assert.equal(swapNonce.value, 'nonce-swap-cred-b');

	// 4. Webhook secret modal snapshots initial rendered profile ID & nonce, hands off
	//    Secret A, Secret B, and Add webhook nonces, and restores initial rendered state on close.
	const webhookNonce = makeHiddenInput('nonce-create-webhook-default');
	const webhookId = makeHiddenInput('');
	const webhookLabel = { value: '' };
	const webhookScope = {
		value: 'repository',
		options: [{ value: 'repository' }],
		addEventListener() {},
	};
	const webhookTarget = { value: '' };
	const webhookSecret = { required: true, dataset: {}, placeholder: '' };
	let webhookCancelHandler = null;
	const webhookCancel = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
		addEventListener(type, handler) {
			if (type === 'click') {
				webhookCancelHandler = handler;
			}
		},
		click() {
			const event = {
				defaultPrevented: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
			};
			webhookCancelHandler?.(event);
			return event;
		},
	};
	const webhookFooter = {
		querySelector(selector) {
			return selector === '[data-webhook-cancel]' ? webhookCancel : null;
		},
	};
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
		querySelector(selector) {
			return (
				{
					'[data-dialog-footer]': webhookFooter,
					'.ran-booster-webhook-scope': webhookScope,
				}[selector] || null
			);
		},
	};
	const webhookModal = {
		hidden: true,
		dataset: {},
		getAttribute(name) {
			return {
				'data-credential-modal': 'webhook',
				'data-provider-label': 'GitHub',
			}[name];
		},
		querySelector(selector) {
			return (
				{
					form: webhookForm,
					'.ran-booster-dialog__title': { textContent: '' },
					'.ran-booster-secret-input': webhookSecret,
					'[data-webhook-secret-input]': webhookSecret,
					'[data-ran-booster-webhook-in-use-warning]':
						makeToggleNode(),
					'[data-access-secret-tools]': null,
					'[data-webhook-secret-tools]': null,
				}[selector] || null
			);
		},
		querySelectorAll() {
			return [];
		},
	};
	const webhookTriggerA = makeButton({
		'data-id': 'hook_a',
		'data-label': 'Hook A',
		'data-scope': 'repository',
		'data-target': 'acme/a',
		'data-nonce': 'nonce-replace-hook-a',
	});
	const webhookTriggerB = makeButton({
		'data-id': 'hook_b',
		'data-label': 'Hook B',
		'data-scope': 'repository',
		'data-target': 'acme/b',
		'data-nonce': 'nonce-replace-hook-b',
	});
	const webhookTriggerAdd = makeButton({
		'data-nonce': 'nonce-create-webhook',
	});
	let webhookDialogClose = null;
	const initWebhookSecretDialog = loadFunction('initWebhookSecretDialog', {
		document: {
			querySelector(selector) {
				return selector === '[data-credential-modal="webhook"]'
					? webhookModal
					: null;
			},
			querySelectorAll(selector) {
				return selector ===
					'.ran-booster-open-credential-modal[data-modal="webhook"]'
					? [webhookTriggerA, webhookTriggerB, webhookTriggerAdd]
					: [];
			},
		},
		window: {
			ranBoosterOpenDialog(_trigger, _content, options) {
				webhookDialogClose = () => options.onClose?.();
				return { close: webhookDialogClose };
			},
		},
		__: (text) => text,
		webhookSecretModalStates: new WeakMap(),
		captureModalHiddenDefaults,
		resetCredentialModal,
		populateCredentialModal,
		clearAllFieldErrors() {},
		clearFieldError() {},
		clearFormSummaryError() {},
		bindFieldErrorValidation() {},
		validateWebhookForm: () => true,
		updateWebhookFields() {},
	});
	initWebhookSecretDialog();

	webhookTriggerA.click();
	assert.equal(webhookId.value, 'hook_a');
	assert.equal(webhookId.defaultValue, 'hook_a');
	assert.equal(webhookNonce.value, 'nonce-replace-hook-a');
	assert.equal(webhookNonce.defaultValue, 'nonce-replace-hook-a');

	webhookDialogClose();
	assert.equal(webhookId.value, '');
	assert.equal(webhookNonce.value, 'nonce-create-webhook-default');

	webhookTriggerB.click();
	assert.equal(webhookId.value, 'hook_b');
	assert.equal(webhookNonce.value, 'nonce-replace-hook-b');

	webhookDialogClose();
	assert.equal(webhookId.value, '');
	assert.equal(webhookNonce.value, 'nonce-create-webhook-default');

	webhookTriggerAdd.click();
	assert.equal(webhookId.value, '');
	assert.equal(webhookNonce.value, 'nonce-create-webhook');

	// Clicking a server-rendered Cancel anchor inside the JS webhook dialog prevents navigation and closes.
	const dialogCancelEvent = webhookCancel.click();
	assert.equal(dialogCancelEvent.defaultPrevented, true);
	assert.equal(webhookNonce.value, 'nonce-create-webhook-default');

	// Inline webhook Cancel anchor: prevents navigation and restores focus when JS opened the inline fallback,
	// and preserves native link navigation when opened directly by the server without a JS dialog or trigger.
	let inlineFocusCalls = 0;
	const inlineTrigger = {
		...makeButton({ 'data-nonce': 'nonce-inline-webhook' }),
		focus() {
			inlineFocusCalls += 1;
		},
	};
	let inlineCancelHandler = null;
	const inlineCancel = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
		addEventListener(type, handler) {
			if (type === 'click') {
				inlineCancelHandler = handler;
			}
		},
		click() {
			const event = {
				defaultPrevented: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
			};
			inlineCancelHandler?.(event);
			return event;
		},
	};
	const inlineForm = {
		...webhookForm,
		querySelector(selector) {
			return selector === '[data-dialog-footer]'
				? {
						querySelector: (s) =>
							s === '[data-webhook-cancel]' ? inlineCancel : null,
					}
				: webhookForm.querySelector(selector);
		},
	};
	const inlineModal = {
		...webhookModal,
		hidden: false,
		dataset: {},
		querySelector(selector) {
			return selector === 'form'
				? inlineForm
				: webhookModal.querySelector(selector);
		},
	};
	loadFunction('initWebhookSecretDialog', {
		document: {
			querySelector: (s) =>
				s === '[data-credential-modal="webhook"]' ? inlineModal : null,
			querySelectorAll: (s) =>
				s === '.ran-booster-open-credential-modal[data-modal="webhook"]'
					? [inlineTrigger]
					: [],
		},
		window: {},
		__: (text) => text,
		webhookSecretModalStates: new WeakMap(),
		captureModalHiddenDefaults,
		resetCredentialModal,
		populateCredentialModal,
		clearAllFieldErrors() {},
		clearFieldError() {},
		clearFormSummaryError() {},
		bindFieldErrorValidation() {},
		validateWebhookForm: () => true,
		updateWebhookFields() {},
	})();

	const serverInlineCancelEvent = inlineCancel.click();
	assert.equal(serverInlineCancelEvent.defaultPrevented, false);
	assert.equal(inlineModal.hidden, false);

	inlineModal.hidden = true;
	inlineTrigger.click();
	assert.equal(inlineModal.hidden, false);
	const jsInlineCancelEvent = inlineCancel.click();
	assert.equal(jsInlineCancelEvent.defaultPrevented, true);
	assert.equal(inlineModal.hidden, true);
	assert.equal(inlineFocusCalls, 1);
});
