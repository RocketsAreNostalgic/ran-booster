// Behavioral tests for assets/ran-booster-secure-inputs.js provider profile swaps,
// secret visibility, credential/delete/swap/webhook modals, and manual webhook setup.
import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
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
	const { selectors, closestMap, ...rest } = props;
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
			toggle: (name, force) =>
				(force === undefined ? !classes.has(name) : force)
					? classes.add(name)
					: classes.delete(name),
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
		select() {},
		querySelector: (selector) => selectors?.[selector] ?? null,
		querySelectorAll: () => [],
		closest: (selector) => closestMap?.[selector] ?? null,
		matches: () => false,
		contains: () => false,
		...rest,
	};
}

const makeTrigger = (attrs = {}, props = {}) => makeEl(props, attrs);

// Emulate HTML <input type="hidden"> where .value/.defaultValue stay synced and form.reset() leaves hidden inputs untouched.
function makeHiddenInput(initialValue) {
	let current = String(initialValue);
	const prop = {
		get: () => current,
		set: (next) => {
			current = String(next);
		},
	};
	return Object.defineProperties(
		{ type: 'hidden' },
		{ value: prop, defaultValue: prop }
	);
}

function makeModalShell({
	id = '',
	nonce = '',
	hidden = true,
	elements = {},
	formProps = {},
	modalSelectors = {},
	modalAttrs = {},
} = {}) {
	const idInput = makeHiddenInput(id);
	const nonceInput = makeHiddenInput(nonce);
	const form = makeEl({
		elements: {
			_wpnonce: nonceInput,
			'ran_booster[id]': idInput,
			...elements,
		},
		reset() {},
		...formProps,
	});
	const modal = makeEl(
		{
			hidden,
			ownerDocument: { getElementById: () => null },
			selectors: { form, ...modalSelectors },
		},
		modalAttrs
	);
	return { modal, form, idInput, nonceInput };
}

function bootSecureInputs({
	elements = {},
	lists = {},
	byId = {},
	url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
	dialogEnabled = true,
	openDialogImpl = null,
	failGenerate = false,
} = {}) {
	const announcements = [];
	const openDialogCalls = [];
	const confirmCalls = [];
	const replacedUrls = [];
	const docQueries = [];
	let lastClose = null;

	const doc = makeEl({
		readyState: 'complete',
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
		btoa: (v) => Buffer.from(v, 'binary').toString('base64'),
		crypto: {
			getRandomValues(bytes) {
				if (failGenerate) {
					throw new Error('unavailable');
				}
				return bytes.fill(0x5a);
			},
		},
		location: { href: url, assign() {} },
		history: {
			state: { keep: true },
			replaceState(state, title, nextUrl) {
				replacedUrls.push({ state, title, url: nextUrl });
				win.location.href = nextUrl;
			},
		},
		ranBoosterAnnounce: (text, politeness, region) =>
			announcements.push({ text, politeness, region }),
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
		Uint8Array,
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
	const shell = makeModalShell({
		id,
		nonce,
		hidden,
		elements: {
			'ran_booster[label]': { value: '' },
			'ran_booster[kind]': kind,
			'ran_booster[expires_on]': expiry,
			'ran_booster[self_destruct]': selfDestruct,
			'ran_booster[secret]': secret,
		},
		formProps: {
			reset() {
				secret.value = '';
			},
			selectors: {
				'[data-dialog-footer]': footer,
				'[data-credential-cancel]': makeEl(),
			},
		},
		modalSelectors: {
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
		modalAttrs: {
			'data-credential-modal': 'access',
			'data-provider-label': 'GitHub',
		},
	});
	secret.form = shell.form;
	return {
		...shell,
		footer,
		expiry,
		selfDestruct,
		secret,
		visibility,
		icon,
		accessTools,
	};
}

function makeDeleteModal() {
	const errorRegion = makeEl({
		hidden: true,
		textContent: 'Could not delete credential.',
	});
	const confirmBtn = makeEl({ textContent: 'Delete credential' });
	const replacementField = makeEl({ hidden: true });
	const labelNode = { textContent: '' };
	let submitCount = 0;
	const shell = makeModalShell({
		formProps: {
			requestSubmit() {
				submitCount += 1;
			},
			selectors: {
				'#ran-booster-delete-access-profile-error': errorRegion,
				'[data-delete-credential-confirm]': confirmBtn,
				'[data-delete-credential-replacement-field]': replacementField,
			},
		},
		modalSelectors: {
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
		...shell,
		errorRegion,
		labelNode,
		get submitCount() {
			return submitCount;
		},
	};
}

const makeSwapModal = () =>
	makeModalShell({
		modalSelectors: {
			'[data-swap-credential-label]': { textContent: '' },
			'[data-swap-credential-package-list]': makeEl(),
		},
	});

function makeWebhookModal({ hidden = true } = {}) {
	const scope = makeEl({ value: 'repository', options: [] });
	const secret = makeEl({ required: true, placeholder: '' });
	const cancel = makeEl({
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
	});
	const shell = makeModalShell({
		nonce: 'nonce-create-webhook-default',
		hidden,
		elements: {
			'ran_booster[label]': makeEl(),
			'ran_booster[scope]': scope,
			'ran_booster[target]': { value: '' },
		},
		formProps: {
			selectors: {
				'[data-dialog-footer]': makeEl({
					selectors: { '[data-webhook-cancel]': cancel },
				}),
				'.ran-booster-webhook-scope': scope,
			},
		},
		modalSelectors: {
			'.ran-booster-dialog__title': { textContent: '' },
			'.ran-booster-secret-input': secret,
			'[data-webhook-secret-input]': secret,
			'.ran-booster-webhook-scope': scope,
		},
		modalAttrs: {
			'data-credential-modal': 'webhook',
			'data-provider-label': 'GitHub',
		},
	});
	return { ...shell, cancel, secret };
}

test('authoritative provider profile swaps rebind the live post-swap region instead of the detached target', () => {
	const liveQueries = [];
	const detachedQueries = [];
	const makeRegion = (queries) => ({
		id: 'ran-booster-provider-profile-region',
		querySelectorAll: (selector) => {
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
	const sampleToken = 'github_pat_' + 'test-value';
	const iconTemplate = {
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
	const typeSecret = (value) => {
		access.secret.value = value;
		access.secret.fire('input');
	};
	const assertMask = (type, pressed, title) => {
		assert.equal(access.secret.type, type);
		assert.equal(access.visibility.getAttribute('aria-pressed'), pressed);
		assert.equal(
			access.visibility.getAttribute('aria-label'),
			'Show token'
		);
		assert.equal(access.visibility.getAttribute('title'), title);
	};

	assert.equal(access.visibility.disabled, true);
	assert.equal(access.visibility.hidden, true);
	assert.equal(access.secret.type, 'password');

	trigger.click();
	assert.equal(access.selfDestruct.checked, true);
	assert.equal(access.expiry.value, '2026-09-01');
	assert.equal(access.expiry.dataset.originalValue, '2026-09-01');

	typeSecret(sampleToken);
	assert.equal(access.visibility.disabled, false);
	assert.equal(access.visibility.hidden, false);
	assert.equal(access.expiry.max, '');
	assert.equal(access.expiry.value, '');

	typeSecret('');
	assert.equal(access.expiry.max, '2026-10-19');
	assert.equal(access.expiry.value, '2026-09-01');

	typeSecret(sampleToken);
	access.visibility.click();
	assertMask('text', 'true', 'Hide token');
	assert.equal(access.secret.focusCount, 0);

	// Second click re-masks before a third click verifies close resets revealed state.
	access.visibility.click();
	assertMask('password', 'false', 'Show token');
	assert.equal(access.icon.getAttribute('data-icon-state'), 'eye');

	access.visibility.click();
	assert.equal(access.secret.type, 'text');

	closeLastDialog();
	assert.equal(access.secret.value, '');
	assert.equal(access.visibility.hidden, true);
	assertMask('password', 'false', 'Show token');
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

	function runScenario(availableOnInit, availableOnLoad = true) {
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
			secret: access.secret,
			replacedUrls: env.replacedUrls,
			state: () => ({ opened, hidden: access.modal.hidden, focusTarget }),
			fireLoad() {
				canOpen = availableOnLoad;
				env.win.fire('load');
			},
		};
	}

	const immediate = runScenario(true);
	assert.deepEqual(immediate.state(), {
		opened: true,
		hidden: true,
		focusTarget: immediate.secret,
	});
	assert.deepEqual(immediate.replacedUrls, [
		{
			state: { keep: true },
			title: '',
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
		},
	]);

	// Inline fallback stays visible until the dialog runtime publishes Dialog.
	const closedState = { opened: false, hidden: false, focusTarget: null };
	const deferred = runScenario(false, true);
	assert.deepEqual(deferred.state(), closedState);
	deferred.fireLoad();
	assert.deepEqual(deferred.state(), {
		opened: true,
		hidden: true,
		focusTarget: deferred.secret,
	});

	const unavailable = runScenario(false, false);
	unavailable.fireLoad();
	assert.deepEqual(unavailable.state(), closedState);
	assert.deepEqual(unavailable.replacedUrls, []);
});

test('delete credential modal guards other Delete triggers while a shared request is pending and binds failure recovery to the original trigger', () => {
	const del = makeDeleteModal();
	const [triggerA, triggerB] = ['a', 'b'].map((k) =>
		makeTrigger({
			'data-id': `cred-${k}`,
			'data-label': `Deploy Token ${k.toUpperCase()}`,
			'data-usage-total': '0',
			'data-nonce': `nonce-delete-${k}`,
		})
	);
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

	// Trigger B while Trigger A is in flight must not mutate the shared form or open another dialog.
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
	const pair = (idPrefix, noncePrefix, extra) =>
		['a', 'b'].map((k) =>
			makeTrigger({
				'data-id': `${idPrefix}_${k}`,
				'data-label': `${idPrefix}-${k}`,
				'data-nonce': `${noncePrefix}-${k}`,
				...extra(k),
			})
		);

	const accessPair = pair('cred', 'nonce-replace-cred', () => ({
		'data-kind': 'pat',
	}));
	const accessAdd = makeTrigger({ 'data-nonce': 'nonce-create-access' });
	const accessNoNonce = makeTrigger();
	const deletePair = pair('cred', 'nonce-delete-cred', () => ({
		'data-usage-total': '0',
	}));
	const deleteNoNonce = makeTrigger({
		'data-id': 'cred_c',
		'data-label': 'Token C',
		'data-usage-total': '0',
	});
	const swapPair = pair('cred', 'nonce-swap-cred', () => ({
		'data-usage-total': '1',
	}));
	const webhookPair = pair('hook', 'nonce-replace-hook', (k) => ({
		'data-scope': 'repository',
		'data-target': `acme/${k}`,
	}));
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
				...accessPair,
				accessAdd,
				accessNoNonce,
			],
			'.ran-booster-open-delete-credential-modal': [
				...deletePair,
				deleteNoNonce,
			],
			'.ran-booster-open-swap-credential-modal': swapPair,
			'.ran-booster-open-credential-modal[data-modal="webhook"]': [
				...webhookPair,
				webhookAdd,
			],
		},
	});

	const assertHidden = (modal, id, nonce) => {
		assert.equal(modal.idInput.value, id);
		assert.equal(modal.nonceInput.value, nonce);
	};
	const checkRoundTrip = (
		modal,
		[first, second],
		resetModal,
		idPrefix,
		noncePrefix,
		defaultNonce = ''
	) => {
		first.click();
		assertHidden(modal, `${idPrefix}_a`, `${noncePrefix}-a`);
		assert.equal(modal.idInput.defaultValue, `${idPrefix}_a`);
		assert.equal(modal.nonceInput.defaultValue, `${noncePrefix}-a`);
		resetModal();
		assertHidden(modal, '', defaultNonce);
		second.click();
		assertHidden(modal, `${idPrefix}_b`, `${noncePrefix}-b`);
	};

	checkRoundTrip(
		access,
		accessPair,
		closeLastDialog,
		'cred',
		'nonce-replace-cred',
		'nonce-create-default'
	);
	closeLastDialog();
	assertHidden(access, '', 'nonce-create-default');
	accessAdd.click();
	assertHidden(access, '', 'nonce-create-access');
	accessNoNonce.click();
	assertHidden(access, '', 'nonce-create-default');

	checkRoundTrip(
		del,
		deletePair,
		() => confirmCalls[0].onCancel(),
		'cred',
		'nonce-delete-cred'
	);
	deleteNoNonce.click();
	assertHidden(del, 'cred_c', '');

	checkRoundTrip(swap, swapPair, closeLastDialog, 'cred', 'nonce-swap-cred');

	checkRoundTrip(
		webhook,
		webhookPair,
		closeLastDialog,
		'hook',
		'nonce-replace-hook',
		'nonce-create-webhook-default'
	);
	assert.equal(webhook.secret.dataset.saved, 'true');
	assert.equal(webhook.secret.placeholder, '••••••••••');
	closeLastDialog();
	assertHidden(webhook, '', 'nonce-create-webhook-default');
	webhookAdd.click();
	assert.equal(webhook.secret.dataset.saved, 'false');
	assertHidden(webhook, '', 'nonce-create-webhook');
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

function bootManualSetup({ failGenerate = false } = {}) {
	const options = [
		{ value: 'saved:wh_1', dataset: {} },
		{
			value: '__replace__',
			dataset: { profileId: 'wh_1', profileLabel: 'owner/repo' },
		},
	];
	const select = makeEl({
		options,
		value: 'saved:wh_1',
		dataset: { initialValue: 'saved:wh_1' },
	});
	Object.defineProperty(select, 'selectedIndex', {
		get: () =>
			Math.max(
				0,
				options.findIndex((o) => o.value === select.value)
			),
	});
	const secretInput = makeEl(
		{ type: 'password', dataset: { copyValue: 'trim' } },
		{ 'data-error-target': 'ran-booster-manual-secret-error' }
	);
	const errorText = { textContent: '' };
	const errorIndicator = makeEl({
		id: 'ran-booster-manual-secret-error',
		hidden: true,
		selectors: { span: errorText },
	});
	const visibility = makeEl(
		{ dataset: { showLabel: 'Show secret', hideLabel: 'Hide secret' } },
		{ 'aria-label': 'Show secret' }
	);
	const status = makeEl({
		dataset: {
			generatedMessage: 'Secret generated.',
			generationFailedMessage: 'Generation failed.',
		},
	});
	const toolRoot = makeEl({
		selectors: {
			'[data-webhook-secret-input]': secretInput,
			'[data-webhook-secret-visibility]': visibility,
			'[data-webhook-secret-visibility-icon]': makeEl(),
			'[data-copy-value-button]': makeEl(
				{},
				{ 'aria-label': 'Copy secret' }
			),
			'[data-copy-value-status]': status,
		},
	});
	const cancelButton = makeEl();
	const form = makeEl();
	const sourceWrap = makeEl();
	const content = makeEl({
		closestMap: { '[data-ran-booster-manual-setup-source]': sourceWrap },
		selectors: {
			'[data-ran-booster-manual-secret-select]': select,
			'[data-ran-booster-manual-setup-footer]': makeEl({
				selectors: {
					'[data-ran-booster-manual-secret-cancel]': cancelButton,
				},
			}),
			'[data-ran-booster-manual-secret-form]': form,
			'[data-webhook-secret-tools]': toolRoot,
		},
		querySelectorAll: (sel) =>
			sel === '[data-webhook-secret-tools]' ? [toolRoot] : [],
	});
	sourceWrap.querySelector = (sel) =>
		sel === '[data-ran-booster-manual-setup-content]' ? content : null;
	const openButton = makeEl({
		closestMap: {
			'.ran-booster-repository-webhook-section': makeEl({
				selectors: {
					'[data-ran-booster-manual-setup-source]': sourceWrap,
				},
			}),
		},
	});

	const { closeLastDialog } = bootSecureInputs({
		failGenerate,
		byId: { [errorIndicator.id]: errorIndicator },
		lists: {
			'[data-ran-booster-manual-setup-content]': [content],
			'[data-ran-booster-manual-setup-open]': [openButton],
		},
	});
	return {
		openButton,
		select,
		secretInput,
		visibility,
		status,
		cancelButton,
		form,
		errorIndicator,
		errorText,
		closeDialog: closeLastDialog,
	};
}

test('Manual setup discards unsaved generated secret on switch-back, Cancel, and dialog Close', () => {
	const f = bootManualSetup();
	f.openButton.fire('click');

	const selectReplace = () => {
		f.select.value = '__replace__';
		f.select.fire('change');
		assert.equal(f.secretInput.value.length, 64);
	};

	selectReplace();
	f.visibility.fire('click');
	assert.equal(f.secretInput.type, 'text');
	f.select.value = 'saved:wh_1';
	f.select.fire('change');
	assert.equal(f.secretInput.value, '');
	assert.equal(f.secretInput.type, 'password');
	assert.equal(f.secretInput.disabled, true);

	for (const dismiss of [
		() => f.cancelButton.fire('click'),
		() => f.closeDialog(),
	]) {
		selectReplace();
		dismiss();
		assert.equal(f.secretInput.value, '');
		assert.equal(f.secretInput.type, 'password');
		assert.equal(f.select.value, 'saved:wh_1');
	}
});

test('Manual setup blocks empty, short, and overlong secrets and clears stale secret on generation failure', () => {
	const f = bootManualSetup();
	f.openButton.fire('click');
	f.select.value = '__replace__';
	f.select.fire('change');

	const submitValue = (candidate) => {
		f.secretInput.value = candidate;
		let prevented = false;
		f.form.fire('submit', {
			preventDefault() {
				prevented = true;
			},
		});
		return prevented;
	};

	for (const [candidate, expectedPattern] of [
		['', /Enter the webhook secret/],
		['too-short', /32 and 512/],
		['a'.repeat(513), /32 and 512/],
	]) {
		assert.equal(submitValue(candidate), true);
		assert.equal(f.secretInput.getAttribute('aria-invalid'), 'true');
		assert.equal(f.errorIndicator.hidden, false);
		assert.match(f.errorText.textContent, expectedPattern);
	}
	assert.equal(submitValue('a'.repeat(32)), false);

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
