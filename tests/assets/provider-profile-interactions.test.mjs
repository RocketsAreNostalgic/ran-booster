import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function makeEl(props = {}, attrs = {}) {
	const attrMap = new Map(Object.entries(attrs));
	const classes = new Set();
	const listeners = new Map();
	const { selectors, ...rest } = props;
	return {
		isConnected: true,
		hidden: false,
		disabled: false,
		value: '',
		textContent: '',
		dataset: {},
		focusCount: 0,
		children: [],
		classList: {
			add: (...names) => names.forEach((n) => classes.add(n)),
			remove: (...names) => names.forEach((n) => classes.delete(n)),
			contains: (name) => classes.has(name),
		},
		hasAttribute: (name) => attrMap.has(name),
		getAttribute: (name) => attrMap.get(name) ?? null,
		setAttribute: (name, value) => attrMap.set(name, String(value)),
		removeAttribute: (name) => attrMap.delete(name),
		toggleAttribute(name, force) {
			const next =
				force === undefined ? !attrMap.has(name) : Boolean(force);
			if (name === 'hidden') {
				this.hidden = next;
			}
			if (next) {
				attrMap.set(name, '');
			} else {
				attrMap.delete(name);
			}
		},
		addEventListener(type, fn, opts) {
			const list = listeners.get(type) ?? [];
			list.push({ fn, once: Boolean(opts?.once) });
			listeners.set(type, list);
		},
		fire(type, event = {}) {
			const list = listeners.get(type) ?? [];
			listeners.set(
				type,
				list.filter((entry) => !entry.once)
			);
			list.forEach((entry) => entry.fn(event));
			return event;
		},
		click() {
			return this.fire('click', {
				button: 0,
				defaultPrevented: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
			});
		},
		focus() {
			this.focusCount += 1;
		},
		replaceChildren(...nodes) {
			this.children = nodes;
		},
		querySelector: (selector) => selectors?.[selector] ?? null,
		querySelectorAll: () => [],
		matches: () => false,
		contains: () => false,
		...rest,
	};
}

const makeTrigger = (attrs = {}, props = {}) => makeEl(props, attrs);

// Emulate HTML <input type="hidden"> where mutating .value also updates .defaultValue
// and HTMLFormElement.reset() never resets hidden inputs.
function makeHiddenInput(initialValue) {
	let current = String(initialValue);
	const prop = {
		get: () => current,
		set(next) {
			current = String(next);
		},
	};
	return Object.defineProperties(
		{ type: 'hidden' },
		{ value: prop, defaultValue: prop }
	);
}

function makeIconTemplate() {
	return {
		content: {
			querySelector(selector) {
				const match = selector.match(
					/data-ran-booster-admin-icon="([^"]+)"/
				);
				return match
					? {
							cloneNode: () =>
								makeEl(
									{ iconName: match[1] },
									{ 'data-ran-booster-admin-icon': match[1] }
								),
						}
					: null;
			},
		},
	};
}

function bootSecureInputs({
	elements = {},
	lists = {},
	byId = {},
	url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
	dialogEnabled = true,
	openDialogImpl = null,
} = {}) {
	const announcements = [];
	const openDialogCalls = [];
	const confirmCalls = [];
	const replacedUrls = [];
	const docQueries = [];
	let lastClose = null;

	const doc = makeEl({
		getElementById: (id) => byId[id] ?? null,
		querySelector(selector) {
			docQueries.push(selector);
			return elements[selector] ?? null;
		},
		querySelectorAll: (selector) => lists[selector] ?? [],
	});

	const wp = {
		domReady: (cb) => cb(),
		i18n: {
			__: (text) => text,
			_n: (s, p, n) => (n === 1 ? s : p),
			sprintf: (format, value) =>
				format.replace('%s', value).replace('%d', String(value)),
		},
	};

	const win = makeEl({
		wp,
		CSS: { escape: (value) => value },
		location: { href: url, assign() {} },
		history: {
			state: { keep: true },
			replaceState(state, title, nextUrl) {
				replacedUrls.push({ state, title, url: nextUrl });
				win.location.href = nextUrl;
			},
		},
		ranBoosterAnnounce(text, politeness, region) {
			announcements.push({ text, politeness, region });
		},
	});

	if (dialogEnabled) {
		const openDialog =
			openDialogImpl ??
			((trigger, content, options) => {
				openDialogCalls.push({ trigger, content, options });
				lastClose = () => options.onClose?.();
				return { close: lastClose };
			});
		win.ranBoosterOpenDialog = Object.assign(openDialog, {
			confirm(trigger, _title, _description, onConfirm, onCancel) {
				confirmCalls.push({ trigger, onConfirm, onCancel });
				return { close() {} };
			},
		});
	}

	vm.runInNewContext(source, {
		window: win,
		document: doc,
		wp,
		URL,
		WeakMap,
		WeakSet,
		Set,
		Map,
	});

	return {
		doc,
		win,
		docQueries,
		announcements,
		openDialogCalls,
		confirmCalls,
		replacedUrls,
		closeLastDialog: () => lastClose?.(),
	};
}

function makeAccessModal({
	id = '',
	nonce = 'nonce-create-default',
	hidden = true,
	expiryValue = '',
	providerMax = '',
	iconDoc = null,
} = {}) {
	const idInput = makeHiddenInput(id);
	const nonceInput = makeHiddenInput(nonce);
	const kind = makeEl({
		value: 'pat',
		options: [makeEl({ value: 'pat' })],
		selectedIndex: 0,
	});
	const expiry = makeEl({
		value: expiryValue,
		max: providerMax,
		dataset: {
			originalValue: expiryValue,
			providerMax,
			replacementStarted: 'false',
		},
	});
	const selfDestruct = makeEl({ checked: false });
	const secret = makeEl({
		type: 'password',
		required: true,
		dataset: { saved: id ? 'true' : 'false' },
	});
	const visibility = makeEl({
		dataset: { hideLabel: 'Hide token', showLabel: 'Show token' },
	});
	const icon = makeEl(
		{ ownerDocument: iconDoc },
		{ 'data-icon-state': 'eye' }
	);
	const accessTools = makeEl({
		selectors: {
			'.ran-booster-secret-input': secret,
			'[data-access-secret-visibility]': visibility,
			'[data-access-secret-visibility-icon]': icon,
		},
	});
	const footer = makeEl();
	const form = makeEl({
		elements: {
			_wpnonce: nonceInput,
			'ran_booster[id]': idInput,
			'ran_booster[label]': { value: '' },
			'ran_booster[kind]': kind,
			'ran_booster[expires_on]': expiry,
			'ran_booster[self_destruct]': selfDestruct,
			'ran_booster[secret]': secret,
		},
		reset() {
			secret.value = '';
		},
		selectors: {
			'[data-dialog-footer]': footer,
			'[data-credential-cancel]': makeEl(),
		},
	});
	secret.form = form;
	const modal = makeEl(
		{
			hidden,
			selectors: {
				form,
				'.ran-booster-dialog__title': {
					textContent: 'Edit repository credential',
				},
				'.ran-booster-secret-input': secret,
				'.ran-booster-secret-label': { textContent: '' },
				'.ran-booster-credential-kind': kind,
				'.ran-booster-credential-self-destruct': selfDestruct,
				'[data-credential-native-help]': { hidden: false },
				'[data-access-secret-tools]': accessTools,
			},
		},
		{ 'data-credential-modal': 'access', 'data-provider-label': 'GitHub' }
	);
	return {
		modal,
		form,
		footer,
		idInput,
		nonceInput,
		expiry,
		selfDestruct,
		secret,
		visibility,
		icon,
		accessTools,
	};
}

function makeDeleteModal() {
	const idInput = makeHiddenInput('');
	const nonceInput = makeHiddenInput('');
	const errorRegion = makeEl({
		hidden: true,
		textContent: 'Could not delete credential.',
	});
	const confirmBtn = makeEl({ textContent: 'Delete credential' });
	const replacementField = makeEl({ hidden: true });
	const labelNode = { textContent: '' };
	let submitCount = 0;
	const form = makeEl({
		elements: { _wpnonce: nonceInput, 'ran_booster[id]': idInput },
		reset() {},
		requestSubmit() {
			submitCount += 1;
		},
		selectors: {
			'#ran-booster-delete-access-profile-error': errorRegion,
			'[data-delete-credential-confirm]': confirmBtn,
			'[data-delete-credential-replacement-field]': replacementField,
		},
	});
	const modal = makeEl({
		hidden: true,
		ownerDocument: { getElementById: () => null },
		selectors: {
			form,
			'.ran-booster-dialog__title': {
				textContent: 'Delete repository credential?',
			},
			'[data-delete-credential-label]': labelNode,
			'[data-delete-credential-unused]': makeEl(),
			'[data-delete-credential-public-default]': makeEl(),
			'[data-delete-credential-confirm]': confirmBtn,
			'[data-delete-credential-replacement-field]': replacementField,
		},
	});
	return {
		modal,
		form,
		idInput,
		nonceInput,
		errorRegion,
		labelNode,
		get submitCount() {
			return submitCount;
		},
	};
}

function makeSwapModal() {
	const idInput = makeHiddenInput('');
	const nonceInput = makeHiddenInput('');
	const form = makeEl({
		elements: { _wpnonce: nonceInput, 'ran_booster[id]': idInput },
		reset() {},
	});
	const modal = makeEl({
		hidden: true,
		ownerDocument: { getElementById: () => null },
		selectors: {
			form,
			'[data-swap-credential-in-use]': makeEl(),
			'[data-swap-credential-packages]': makeEl(),
			'[data-swap-credential-package-list]': makeEl(),
			'[data-swap-credential-replacement]': makeEl({
				options: [],
				required: false,
			}),
			'[data-swap-credential-replacement-help]': makeEl(),
			'[data-swap-credential-public-only]': makeEl(),
			'[data-swap-credential-public-transfer]': makeEl(),
			'[data-swap-credential-public-transfer-input]': makeEl({
				checked: false,
			}),
			'[data-swap-credential-confirm]': makeEl(),
			'[data-swap-credential-label]': { textContent: '' },
		},
	});
	return { modal, idInput, nonceInput };
}

function makeWebhookModal({ hidden = true } = {}) {
	const idInput = makeHiddenInput('');
	const nonceInput = makeHiddenInput('nonce-create-webhook-default');
	const scope = makeEl({ value: 'repository', options: [] });
	const secret = makeEl({ required: true, placeholder: '' });
	const cancel = makeEl({
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
	});
	const form = makeEl({
		elements: {
			_wpnonce: nonceInput,
			'ran_booster[id]': idInput,
			'ran_booster[label]': makeEl(),
			'ran_booster[scope]': scope,
			'ran_booster[target]': { value: '' },
		},
		reset() {},
		selectors: {
			'[data-dialog-footer]': makeEl({
				selectors: { '[data-webhook-cancel]': cancel },
			}),
			'.ran-booster-webhook-scope': scope,
		},
	});
	const modal = makeEl(
		{
			hidden,
			selectors: {
				form,
				'.ran-booster-dialog__title': { textContent: '' },
				'.ran-booster-secret-input': secret,
				'[data-webhook-secret-input]': secret,
				'.ran-booster-webhook-scope': scope,
			},
		},
		{ 'data-credential-modal': 'webhook', 'data-provider-label': 'GitHub' }
	);
	return { modal, cancel, idInput, nonceInput, secret };
}

test('authoritative provider profile swaps rebind the live post-swap region instead of the detached target', () => {
	const liveQueries = [];
	const detachedQueries = [];
	const makeRegion = (queries) => ({
		id: 'ran-booster-provider-profile-region',
		querySelectorAll(selector) {
			queries.push(selector);
			return [];
		},
	});
	const liveRegion = makeRegion(liveQueries);
	const detachedTarget = makeRegion(detachedQueries);

	const { doc, docQueries } = bootSecureInputs({
		byId: { 'ran-booster-provider-profile-region': liveRegion },
	});
	docQueries.length = 0;

	doc.fire('htmx:afterSwap', {
		detail: { target: { id: 'unrelated-region' } },
	});
	assert.deepEqual(liveQueries, []);
	assert.deepEqual(detachedQueries, []);
	assert.deepEqual(docQueries, []);

	doc.fire('htmx:afterSwap', { detail: { target: detachedTarget } });
	assert.deepEqual(detachedQueries, []);
	assert.deepEqual(liveQueries, [
		'[data-webhook-secret-tools]',
		'[data-access-secret-tools]',
		'[data-ran-booster-manual-setup-content]',
		'[data-ran-booster-manual-setup-open]',
	]);
	assert.equal(docQueries.includes('#ran-booster-credential-editor'), true);

	liveQueries.length = 0;
	docQueries.length = 0;
	doc.fire('ran-booster:provider-tasks-ready', {
		detail: { root: liveRegion },
	});
	assert.deepEqual(liveQueries, [
		'[data-webhook-secret-tools]',
		'[data-ran-booster-manual-setup-content]',
		'[data-ran-booster-manual-setup-open]',
	]);
	assert.equal(docQueries.includes('#ran-booster-credential-editor'), true);
});

test('credential secret visibility reveals only entered text and resets to masked', () => {
	const iconTemplate = makeIconTemplate();
	const access = makeAccessModal({
		id: 'cred_1',
		expiryValue: '2026-10-19',
		providerMax: '2026-10-19',
		iconDoc: {
			getElementById: (id) =>
				id === 'ran-booster-admin-icons' ? iconTemplate : null,
		},
	});
	const trigger = makeTrigger({
		'data-id': 'cred_1',
		'data-label': 'Saved Token',
		'data-kind': 'pat',
		'data-self-destruct': '1',
		'data-destroy-on': '2026-09-01',
		'data-expires-on': '2026-10-19',
		'data-provider-expires-on': '2026-10-19',
		'data-nonce': 'nonce-edit-cred-1',
	});
	const { closeLastDialog } = bootSecureInputs({
		elements: { '#ran-booster-credential-editor': access.modal },
		lists: {
			'[data-access-secret-tools]': [access.accessTools],
			'.ran-booster-open-credential-modal[data-modal="access"]': [
				trigger,
			],
		},
	});

	assert.equal(access.visibility.disabled, true);
	assert.equal(access.visibility.hidden, true);
	assert.equal(access.secret.type, 'password');

	trigger.click();
	assert.equal(access.selfDestruct.checked, true);
	assert.equal(access.expiry.value, '2026-09-01');
	assert.equal(access.expiry.dataset.originalValue, '2026-09-01');

	access.secret.value = 'github_pat_test-value';
	access.secret.fire('input');
	assert.equal(access.visibility.disabled, false);
	assert.equal(access.visibility.hidden, false);
	assert.equal(access.expiry.max, '');
	assert.equal(access.expiry.value, '');

	access.secret.value = '';
	access.secret.fire('input');
	assert.equal(access.expiry.max, '2026-10-19');
	assert.equal(access.expiry.value, '2026-09-01');

	access.secret.value = 'github_pat_test-value';
	access.secret.fire('input');
	access.visibility.click();
	assert.equal(access.secret.type, 'text');
	assert.equal(access.visibility.getAttribute('aria-pressed'), 'true');
	assert.equal(access.visibility.getAttribute('aria-label'), 'Show token');
	assert.equal(access.visibility.getAttribute('title'), 'Hide token');
	assert.equal(access.secret.focusCount, 0);

	// Second click re-masks the revealed secret before a third click verifies close resets revealed state.
	access.visibility.click();
	assert.equal(access.secret.type, 'password');
	assert.equal(access.visibility.getAttribute('aria-pressed'), 'false');
	assert.equal(access.visibility.getAttribute('title'), 'Show token');
	assert.equal(access.icon.getAttribute('data-icon-state'), 'eye');

	access.visibility.click();
	assert.equal(access.secret.type, 'text');

	closeLastDialog();
	assert.equal(access.secret.value, '');
	assert.equal(access.secret.type, 'password');
	assert.equal(access.visibility.hidden, true);
	assert.equal(access.visibility.getAttribute('aria-pressed'), 'false');
	assert.equal(access.visibility.getAttribute('aria-label'), 'Show token');
	assert.equal(access.icon.getAttribute('data-icon-state'), 'eye');
	assert.equal(access.icon.children.length, 1);
	assert.equal(access.icon.children[0].iconName, 'eye');
	assert.equal(
		access.icon.children[0].hasAttribute('data-ran-booster-admin-icon'),
		false
	);
});

test('replace_credential deep-link auto-opens the Edit dialog with secret focus and cleans the URL', () => {
	const deepLinkUrl =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1#ran-booster-credential-editor';

	function runScenario({ availableOnInit = true, availableOnLoad = true }) {
		const access = makeAccessModal({
			id: 'cred_1',
			hidden: false,
			expiryValue: '2027-01-01',
		});
		const button = makeTrigger(
			{ 'data-id': 'cred_1' },
			{ href: deepLinkUrl }
		);
		let opened = false;
		let focusTarget = null;
		let canOpen = availableOnInit;

		const env = bootSecureInputs({
			url: deepLinkUrl,
			elements: { '#ran-booster-credential-editor': access.modal },
			lists: {
				'.ran-booster-open-credential-modal[data-modal="access"]': [
					button,
				],
			},
			openDialogImpl(trigger, content, options) {
				if (!canOpen) {
					return null;
				}
				assert.equal(trigger, button);
				assert.equal(content, access.form);
				assert.equal(options.footer, access.footer);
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
			},
		});

		return {
			editor: access.modal,
			secret: access.secret,
			replacedUrls: env.replacedUrls,
			get opened() {
				return opened;
			},
			get focusTarget() {
				return focusTarget;
			},
			fireLoad() {
				canOpen = availableOnLoad;
				env.win.fire('load');
			},
		};
	}

	const immediate = runScenario({ availableOnInit: true });
	assert.equal(immediate.opened, true);
	assert.equal(immediate.editor.hidden, true);
	assert.equal(immediate.focusTarget, immediate.secret);
	assert.deepEqual(immediate.replacedUrls, [
		{
			state: { keep: true },
			title: '',
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
		},
	]);

	const deferred = runScenario({
		availableOnInit: false,
		availableOnLoad: true,
	});
	assert.equal(deferred.opened, false);
	assert.equal(deferred.editor.hidden, false);
	deferred.fireLoad();
	assert.equal(deferred.opened, true);
	assert.equal(deferred.editor.hidden, true);
	assert.equal(deferred.focusTarget, deferred.secret);

	const unavailable = runScenario({
		availableOnInit: false,
		availableOnLoad: false,
	});
	unavailable.fireLoad();
	assert.equal(unavailable.opened, false);
	assert.equal(unavailable.editor.hidden, false);
	assert.deepEqual(unavailable.replacedUrls, []);
});

test('delete credential modal guards other Delete triggers while a shared request is pending and binds failure recovery to the original trigger', () => {
	const del = makeDeleteModal();
	const triggerA = makeTrigger({
		'data-id': 'cred-a',
		'data-label': 'Deploy Token A',
		'data-usage-total': '0',
		'data-nonce': 'nonce-delete-a',
	});
	const triggerB = makeTrigger({
		'data-id': 'cred-b',
		'data-label': 'Deploy Token B',
		'data-usage-total': '0',
		'data-nonce': 'nonce-delete-b',
	});

	const { confirmCalls, openDialogCalls, announcements } = bootSecureInputs({
		elements: { '[data-credential-delete-modal]': del.modal },
		lists: {
			'.ran-booster-open-delete-credential-modal': [triggerA, triggerB],
		},
	});

	assert.equal(triggerA.click().defaultPrevented, true);
	assert.equal(confirmCalls.length, 1);
	assert.equal(confirmCalls[0].trigger, triggerA);
	confirmCalls[0].onConfirm();
	assert.equal(del.submitCount, 1);
	assert.equal(triggerA.getAttribute('aria-busy'), 'true');
	assert.equal(triggerA.getAttribute('aria-disabled'), 'true');

	// Clicking Trigger B while Trigger A is in flight must not mutate the shared form or open another dialog.
	assert.equal(triggerB.click().defaultPrevented, true);
	assert.equal(del.idInput.value, 'cred-a');
	assert.equal(del.labelNode.textContent, '“Deploy Token A”');
	assert.equal(confirmCalls.length, 1);

	// Failure recovery clears busy state on Trigger A and opens the error dialog anchored to Trigger A.
	del.form.fire('htmx:afterRequest', {
		type: 'htmx:afterRequest',
		detail: { successful: false, xhr: { status: 422 } },
	});
	assert.equal(triggerA.getAttribute('aria-busy'), null);
	assert.equal(triggerA.getAttribute('aria-disabled'), null);
	assert.equal(openDialogCalls.length, 1);
	assert.equal(openDialogCalls[0].trigger, triggerA);
	assert.equal(
		openDialogCalls[0].options.title,
		'Delete repository credential?'
	);
	assert.equal(del.errorRegion.hidden, false);
	assert.equal(del.errorRegion.focusCount, 1);
	assert.equal(announcements.length, 1);
	assert.equal(announcements[0].politeness, 'assertive');

	openDialogCalls[0].options.onClose?.();
	assert.equal(triggerB.click().defaultPrevented, true);
	assert.equal(del.idInput.value, 'cred-b');
	assert.equal(confirmCalls.length, 2);
	assert.equal(confirmCalls[1].trigger, triggerB);
});

test('access, webhook, delete, and swap modals hand off each trigger target-bound nonce and reset cleanly', () => {
	const access = makeAccessModal({ nonce: 'nonce-create-default' });
	const del = makeDeleteModal();
	const swap = makeSwapModal();
	const webhook = makeWebhookModal();

	const credAttrs = (id, label, extra) => ({
		'data-id': id,
		'data-label': label,
		...extra,
	});
	const accessA = makeTrigger(
		credAttrs('cred_a', 'Token A', {
			'data-kind': 'pat',
			'data-nonce': 'nonce-replace-cred-a',
		})
	);
	const accessB = makeTrigger(
		credAttrs('cred_b', 'Token B', {
			'data-kind': 'pat',
			'data-nonce': 'nonce-replace-cred-b',
		})
	);
	const accessAdd = makeTrigger({ 'data-nonce': 'nonce-create-access' });
	const accessNoNonce = makeTrigger();

	const deleteA = makeTrigger(
		credAttrs('cred_a', 'Token A', {
			'data-usage-total': '0',
			'data-nonce': 'nonce-delete-cred-a',
		})
	);
	const deleteB = makeTrigger(
		credAttrs('cred_b', 'Token B', {
			'data-usage-total': '0',
			'data-nonce': 'nonce-delete-cred-b',
		})
	);
	const deleteNoNonce = makeTrigger(
		credAttrs('cred_c', 'Token C', { 'data-usage-total': '0' })
	);

	const swapA = makeTrigger(
		credAttrs('cred_a', 'Token A', {
			'data-usage-total': '1',
			'data-nonce': 'nonce-swap-cred-a',
		})
	);
	const swapB = makeTrigger(
		credAttrs('cred_b', 'Token B', {
			'data-usage-total': '1',
			'data-nonce': 'nonce-swap-cred-b',
		})
	);

	const webhookA = makeTrigger(
		credAttrs('hook_a', 'Hook A', {
			'data-scope': 'repository',
			'data-target': 'acme/a',
			'data-nonce': 'nonce-replace-hook-a',
		})
	);
	const webhookB = makeTrigger(
		credAttrs('hook_b', 'Hook B', {
			'data-scope': 'repository',
			'data-target': 'acme/b',
			'data-nonce': 'nonce-replace-hook-b',
		})
	);
	const webhookAdd = makeTrigger({ 'data-nonce': 'nonce-create-webhook' });

	const { confirmCalls, closeLastDialog } = bootSecureInputs({
		elements: {
			'#ran-booster-credential-editor': access.modal,
			'[data-credential-delete-modal]': del.modal,
			'[data-credential-swap-modal]': swap.modal,
			'[data-credential-modal="webhook"]': webhook.modal,
		},
		lists: {
			'.ran-booster-open-credential-modal[data-modal="access"]': [
				accessA,
				accessB,
				accessAdd,
				accessNoNonce,
			],
			'.ran-booster-open-delete-credential-modal': [
				deleteA,
				deleteB,
				deleteNoNonce,
			],
			'.ran-booster-open-swap-credential-modal': [swapA, swapB],
			'.ran-booster-open-credential-modal[data-modal="webhook"]': [
				webhookA,
				webhookB,
				webhookAdd,
			],
		},
	});

	function assertNonceRoundTrip(
		modal,
		triggerA,
		triggerB,
		resetModal,
		{ idA, nonceA, idB, nonceB, defaultNonce }
	) {
		triggerA.click();
		assert.equal(modal.idInput.value, idA);
		assert.equal(modal.idInput.defaultValue, idA);
		assert.equal(modal.nonceInput.value, nonceA);
		assert.equal(modal.nonceInput.defaultValue, nonceA);
		resetModal();
		assert.equal(modal.idInput.value, '');
		assert.equal(modal.nonceInput.value, defaultNonce);

		triggerB.click();
		assert.equal(modal.idInput.value, idB);
		assert.equal(modal.nonceInput.value, nonceB);
	}

	// 1. Access modal hands off target-bound nonces and restores initial rendered defaults on close or missing data-nonce.
	assertNonceRoundTrip(access, accessA, accessB, closeLastDialog, {
		idA: 'cred_a',
		nonceA: 'nonce-replace-cred-a',
		idB: 'cred_b',
		nonceB: 'nonce-replace-cred-b',
		defaultNonce: 'nonce-create-default',
	});
	closeLastDialog();
	assert.equal(access.idInput.value, '');
	assert.equal(access.nonceInput.value, 'nonce-create-default');
	accessAdd.click();
	assert.equal(access.idInput.value, '');
	assert.equal(access.nonceInput.value, 'nonce-create-access');
	accessNoNonce.click();
	assert.equal(access.idInput.value, '');
	assert.equal(access.nonceInput.value, 'nonce-create-default');

	// 2. Delete modal restores empty defaults on cancel and clears stale nonce when data-nonce is absent.
	assertNonceRoundTrip(
		del,
		deleteA,
		deleteB,
		() => confirmCalls[0].onCancel(),
		{
			idA: 'cred_a',
			nonceA: 'nonce-delete-cred-a',
			idB: 'cred_b',
			nonceB: 'nonce-delete-cred-b',
			defaultNonce: '',
		}
	);
	deleteNoNonce.click();
	assert.equal(del.idInput.value, 'cred_c');
	assert.equal(del.nonceInput.value, '');

	// 3. Swap modal hands off per-profile nonces and restores empty defaults on close.
	assertNonceRoundTrip(swap, swapA, swapB, closeLastDialog, {
		idA: 'cred_a',
		nonceA: 'nonce-swap-cred-a',
		idB: 'cred_b',
		nonceB: 'nonce-swap-cred-b',
		defaultNonce: '',
	});

	// 4. Webhook modal hands off per-profile nonces, tracks saved secret state, and honors inline Cancel mode.
	assertNonceRoundTrip(webhook, webhookA, webhookB, closeLastDialog, {
		idA: 'hook_a',
		nonceA: 'nonce-replace-hook-a',
		idB: 'hook_b',
		nonceB: 'nonce-replace-hook-b',
		defaultNonce: 'nonce-create-webhook-default',
	});
	assert.equal(webhook.secret.dataset.saved, 'true');
	assert.equal(webhook.secret.placeholder, '••••••••••');
	closeLastDialog();
	assert.equal(webhook.idInput.value, '');
	assert.equal(webhook.nonceInput.value, 'nonce-create-webhook-default');
	webhookAdd.click();
	assert.equal(webhook.secret.dataset.saved, 'false');
	assert.equal(webhook.idInput.value, '');
	assert.equal(webhook.nonceInput.value, 'nonce-create-webhook');
	assert.equal(webhook.cancel.click().defaultPrevented, true);
	assert.equal(webhook.nonceInput.value, 'nonce-create-webhook-default');

	// Inline webhook Cancel preserves native link navigation when server-opened, and closes/restores focus when JS-opened.
	const inlineWebhook = makeWebhookModal({ hidden: false });
	const inlineTrigger = makeTrigger({ 'data-nonce': 'nonce-inline-webhook' });
	bootSecureInputs({
		dialogEnabled: false,
		elements: { '[data-credential-modal="webhook"]': inlineWebhook.modal },
		lists: {
			'.ran-booster-open-credential-modal[data-modal="webhook"]': [
				inlineTrigger,
			],
		},
	});

	assert.equal(inlineWebhook.cancel.click().defaultPrevented, false);
	assert.equal(inlineWebhook.modal.hidden, false);

	inlineWebhook.modal.hidden = true;
	inlineTrigger.click();
	assert.equal(inlineWebhook.modal.hidden, false);
	assert.equal(inlineWebhook.cancel.click().defaultPrevented, true);
	assert.equal(inlineWebhook.modal.hidden, true);
	assert.equal(inlineTrigger.focusCount, 1);
});
