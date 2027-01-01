// Behavioral and security tests for assets/ran-booster-secure-inputs.js:
// on-demand HTMX provider modals + pointerdown prefetch (C2), same-origin guard,
// authoritative profile swap rebinding (#1396), secret visibility/expiry reset,
// replace_credential deep-link URL cleanup, concurrent delete lock, and manual webhook setup.
import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const noticeSource = readAsset('ran-booster-notice.js');
const source = readAsset('ran-booster-secure-inputs.js');
const makeTrigger = (attrs = {}, props = {}) => makeEl(props, attrs);

function makeHiddenInput(initialValue) {
	let current = String(initialValue);
	const prop = { get: () => current, set: (v) => (current = String(v)) };
	return Object.defineProperties(
		{ type: 'hidden' },
		{ value: prop, defaultValue: prop }
	);
}

function makeModal({
	id = '',
	nonce = '',
	hidden = false,
	elements = {},
	formProps = {},
	modalSelectors = {},
	modalAttrs = {},
	dataset = {},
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
			dataset,
			ownerDocument: { getElementById: () => null },
			selectors: { form, ...modalSelectors },
		},
		modalAttrs
	);
	return { modal, form, idInput, nonceInput };
}

function boot({
	elements = {},
	lists = {},
	byId = {},
	url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
	dialogEnabled = true,
	openDialogImpl = null,
	failGenerate = false,
	fetchImpl = null,
} = {}) {
	const announcements = [];
	const openDialogCalls = [];
	const confirmCalls = [];
	const replacedUrls = [];
	const assignedUrls = [];
	const processedHosts = [];
	const docQueries = [];
	let lastClose = null;
	const doc = makeEl({
		readyState: 'complete',
		getElementById: (id) => byId[id] ?? null,
		querySelector(sel) {
			docQueries.push(sel);
			return elements[sel] ?? null;
		},
		querySelectorAll: (sel) => lists[sel] ?? [],
	});
	const win = makeEl({
		document: doc,
		AbortController: globalThis.AbortController,
		setTimeout: globalThis.setTimeout,
		clearTimeout: globalThis.clearTimeout,
		CSS: { escape: (v) => v },
		btoa: (v) => Buffer.from(v, 'binary').toString('base64'),
		crypto: {
			getRandomValues(bytes) {
				if (failGenerate) {
					throw new Error('unavailable');
				}
				return bytes.fill(0x5a);
			},
		},
		location: {
			href: url,
			origin: new URL(url).origin,
			assign: (next) => assignedUrls.push(next),
		},
		history: {
			state: { keep: true },
			replaceState(state, title, nextUrl) {
				replacedUrls.push({ state, title, url: nextUrl });
				win.location.href = nextUrl;
			},
		},
		htmx: { process: (node) => processedHosts.push(node) },
		fetch: fetchImpl ?? undefined,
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
			confirm(trigger, title, desc, onConfirm, onCancel, opts) {
				confirmCalls.push({
					trigger,
					title,
					desc,
					onConfirm,
					onCancel,
					opts,
				});
				return { close() {} };
			},
		});
	}
	runAsset(noticeSource, { doc, win });
	runAsset(source, {
		doc,
		win,
		globals: { URL, Uint8Array, WeakMap, WeakSet, Set, Map, Date },
	});
	return {
		doc,
		win,
		docQueries,
		announcements,
		openDialogCalls,
		confirmCalls,
		replacedUrls,
		assignedUrls,
		processedHosts,
		closeLastDialog: () => lastClose?.(),
	};
}

function makeAccessModal({
	id = '',
	nonce = 'nonce-create-default',
	hidden = false,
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
		required: !id,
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
	const shell = makeModal({
		id,
		nonce,
		hidden,
		dataset: { dialogTitle: 'Edit GitHub repository credential' },
		elements: {
			'ran_booster[label]': { value: '' },
			'ran_booster[kind]': kind,
			'ran_booster[expires_on]': expiry,
			'ran_booster[self_destruct]': selfDestruct,
			'ran_booster[secret]': secret,
		},
		formProps: {
			selectors: {
				'[data-dialog-footer]': footer,
				'[data-credential-cancel]': makeEl(),
			},
		},
		modalSelectors: {
			'.ran-booster-dialog__title': {
				textContent: 'Edit GitHub repository credential',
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
			'data-provider-modal': 'access',
			'data-provider-label': 'GitHub',
		},
	});
	secret.form = shell.form;
	shell.modal.querySelectorAll = (sel) =>
		sel === '[data-access-secret-tools]' ? [accessTools] : [];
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

function makeDeleteFragmentModal({
	id = 'cred-a',
	nonce = 'nonce-delete-a',
	dialogMode = 'alert',
	publicLookupDefault = '0',
	publicDefault = makeEl({ hidden: true }),
} = {}) {
	const errorRegion = makeEl({
		hidden: true,
		textContent: 'Could not delete credential.',
	});
	let submitCount = 0;
	const shell = makeModal({
		id,
		nonce,
		dataset: { dialogMode, publicLookupDefault },
		formProps: {
			requestSubmit: () => (submitCount += 1),
			selectors: {
				'#ran-booster-delete-access-profile-error': errorRegion,
				'#ran-booster-delete-access-modal-description': {
					textContent: 'Delete “Deploy Token A”?',
				},
				'[data-delete-credential-unused]': makeEl({
					textContent: 'No managed package uses this credential.',
				}),
				'[data-delete-credential-public-default]': publicDefault,
			},
		},
		modalSelectors: {
			'.ran-booster-dialog__title': {
				textContent: 'Delete repository credential?',
			},
		},
		modalAttrs: { 'data-provider-modal': 'delete-access' },
	});
	shell.form.setAttribute(
		'data-ran-booster-error-target',
		'#ran-booster-delete-access-profile-error'
	);
	return {
		...shell,
		errorRegion,
		get submitCount() {
			return submitCount;
		},
	};
}

test('authoritative provider profile swaps rebind the live post-swap region instead of the detached target', () => {
	const liveQueries = [];
	const detachedQueries = [];
	const makeRegion = (queries) => ({
		id: 'ran-booster-provider-profile-region',
		querySelector: () => null,
		querySelectorAll: (sel) => (queries.push(sel), []),
	});
	const liveRegion = makeRegion(liveQueries);
	const detachedTarget = makeRegion(detachedQueries);
	const { doc } = boot({
		byId: { 'ran-booster-provider-profile-region': liveRegion },
	});

	doc.fire('htmx:afterSwap', {
		detail: { target: { id: 'unrelated-region' } },
	});
	assert.deepEqual(liveQueries, []);
	assert.deepEqual(detachedQueries, []);

	doc.fire('htmx:afterSwap', { detail: { target: detachedTarget } });
	assert.deepEqual(detachedQueries, []);
	assert.deepEqual(liveQueries, [
		'[data-webhook-secret-tools]',
		'[data-access-secret-tools]',
		'[data-ran-booster-manual-setup-content]',
		'[data-ran-booster-manual-setup-open]',
	]);

	liveQueries.length = 0;
	doc.fire('ran-booster:provider-tasks-ready', {
		detail: { root: liveRegion },
	});
	assert.deepEqual(liveQueries, [
		'[data-webhook-secret-tools]',
		'[data-access-secret-tools]',
		'[data-ran-booster-manual-setup-content]',
		'[data-ran-booster-manual-setup-open]',
	]);
});

const MODAL_ENDPOINT =
	'https://example.test/wp-admin/admin-ajax.php?action=ran_booster_provider_modal&provider=gh&_wpnonce=read-nonce';
const makeModalRegion = (host = null) =>
	makeEl(
		{
			id: 'ran-booster-provider-profile-region',
			selectors: host
				? { '[data-ran-booster-provider-modal-host]': host }
				: {},
		},
		{ 'data-ran-booster-provider-modal-url': MODAL_ENDPOINT }
	);
const makeModalTrigger = (region, attrs, href) => {
	const t = makeTrigger(attrs, {
		href,
		closest: (sel) => {
			if (sel === '#ran-booster-provider-profile-region') {
				return region;
			}
			return sel.includes('ran-booster-open-credential-modal') ? t : null;
		},
	});
	return t;
};

test('pointerdown prefetches same-origin modal once, reuses on click, rejects cross-origin, and clears host on close', async () => {
	const access = makeAccessModal({ id: 'cred_1', nonce: 'fresh-nonce-1' });
	const fetchCalls = [];
	let cleared = 0;
	const host = makeEl({
		hidden: true,
		selectors: { '[data-provider-modal]': access.modal },
		replaceChildren: () => (cleared += 1),
	});
	const region = makeModalRegion(host);
	const trigger = makeModalTrigger(
		region,
		{ 'data-modal': 'access', 'data-id': 'cred_1' },
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1'
	);
	const crossOriginTrigger = makeModalTrigger(
		null,
		{
			'data-modal': 'access',
			'data-modal-url': 'https://evil.example/wp-admin/admin-ajax.php',
		},
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&add_credential=1'
	);
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl(reqUrl, opts) {
			fetchCalls.push({ reqUrl, opts });
			return Promise.resolve({
				ok: true,
				text: async () =>
					'<div id="ran-booster-credential-editor" data-provider-modal="access"></div>',
			});
		},
	});

	// pointerdown warms the cache once; click reuses the in-flight promise (zero duplicate fetch).
	env.doc.fire('pointerdown', { target: trigger, button: 0 });
	assert.equal(fetchCalls.length, 1);
	assert.equal(fetchCalls[0].opts.credentials, 'same-origin');
	assert.equal(fetchCalls[0].opts.headers['HX-Request'], 'true');
	assert.match(fetchCalls[0].reqUrl, /modal=access/);
	assert.match(fetchCalls[0].reqUrl, /id=cred_1/);

	const clickEv = makeEvent({ target: trigger, button: 0 });
	env.doc.fire('click', clickEv);
	assert.equal(clickEv.defaultPrevented, true);
	await new Promise((r) => setTimeout(r, 0));

	assert.equal(fetchCalls.length, 1);
	assert.deepEqual(env.processedHosts, [host]);
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(env.openDialogCalls[0].trigger, trigger);
	assert.equal(
		env.openDialogCalls[0].options.title,
		'Edit GitHub repository credential'
	);
	assert.equal(trigger.getAttribute('aria-busy'), null);

	// Closing the dialog clears the modal host so zero stale nonces or typed secrets persist.
	env.closeLastDialog();
	assert.equal(cleared, 1);

	// Next click fetches a brand-new server fragment with fresh nonce (cache consumed on open).
	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(fetchCalls.length, 2);

	// Cross-origin data-modal-url fails closed without fetching or preventing default navigation.
	const evilClick = makeEvent({ target: crossOriginTrigger, button: 0 });
	env.doc.fire('pointerdown', { target: crossOriginTrigger, button: 0 });
	env.doc.fire('click', evilClick);
	assert.equal(fetchCalls.length, 2);
	assert.equal(evilClick.defaultPrevented, false);
});

test('modal fetch failure falls back cleanly to no-JS trigger href and clears busy state', async () => {
	const region = makeModalRegion();
	const fallbackUrl =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&add_credential=1';
	const trigger = makeModalTrigger(
		region,
		{ 'data-modal': 'access' },
		fallbackUrl
	);
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl: async () => ({
			ok: false,
			status: 403,
			text: async () => '',
		}),
	});

	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.deepEqual(env.assignedUrls, [fallbackUrl]);
	assert.equal(trigger.getAttribute('aria-busy'), null);
});

test('credential secret visibility reveals only entered text and clears expiry on replacement', () => {
	const sampleToken = 'github_pat_' + 'test-value';
	const iconTemplate = {
		content: {
			querySelector(sel) {
				const m = sel.match(/data-ran-booster-admin-icon="([^"]+)"/);
				return m
					? {
							cloneNode: () =>
								makeEl(
									{ iconName: m[1] },
									{ 'data-ran-booster-admin-icon': m[1] }
								),
						}
					: null;
			},
		},
	};
	const access = makeAccessModal({
		id: 'cred_1',
		expiryValue: '2026-09-01',
		providerMax: '2026-10-19',
		iconDoc: {
			getElementById: (id) =>
				id === 'ran-booster-admin-icons' ? iconTemplate : null,
		},
	});
	boot({
		elements: { '#ran-booster-credential-editor': access.modal },
		lists: { '[data-access-secret-tools]': [access.accessTools] },
	});
	const typeSecret = (value) => {
		access.secret.value = value;
		access.secret.fire('input');
	};
	assert.equal(access.visibility.disabled, true);
	assert.equal(access.visibility.hidden, true);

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
	assert.equal(access.secret.type, 'text');
	assert.equal(access.visibility.getAttribute('aria-pressed'), 'true');
	assert.equal(access.visibility.getAttribute('aria-label'), 'Show token');
	assert.equal(access.visibility.getAttribute('title'), 'Hide token');

	access.visibility.click();
	assert.equal(access.secret.type, 'password');
	assert.equal(access.visibility.getAttribute('aria-pressed'), 'false');
	assert.equal(access.icon.getAttribute('data-icon-state'), 'eye');
});

test('replace_credential deep-link auto-opens the Edit dialog with secret focus and cleans the URL', () => {
	const deepLinkUrl =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1#ran-booster-credential-editor';

	const runScenario = (availableOnInit, availableOnLoad = true) => {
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
		const env = boot({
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
				assert.equal(options.disablePointerDismissal, true);
				focusTarget = options.initialFocus();
				opened = true;
				return {
					close: () => {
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
			fireLoad: () => {
				canOpen = availableOnLoad;
				env.win.fire('load');
			},
		};
	};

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

test('delete credential alert modal locks concurrent triggers and opens dialog error region on HTMX failure', async () => {
	const del = makeDeleteFragmentModal();
	const host = makeEl({
		hidden: true,
		selectors: { '[data-provider-modal]': del.modal },
		replaceChildren() {},
	});
	const region = makeEl(
		{
			id: 'ran-booster-provider-profile-region',
			selectors: { '[data-ran-booster-provider-modal-host]': host },
		},
		{
			'data-ran-booster-provider-modal-url':
				'https://example.test/wp-admin/admin-ajax.php?action=ran_booster_provider_modal&provider=gh&_wpnonce=read-nonce',
		}
	);
	const makeDelTrigger = (id) => {
		const t = makeTrigger(
			{ 'data-id': id },
			{
				closest: (sel) => {
					if (sel === '#ran-booster-provider-profile-region') {
						return region;
					}
					return sel.includes(
						'ran-booster-open-delete-credential-modal'
					)
						? t
						: null;
				},
			}
		);
		t.classList.add('ran-booster-open-delete-credential-modal');
		return t;
	};
	const triggerA = makeDelTrigger('cred-a');
	const triggerB = makeDelTrigger('cred-b');
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl: async () => ({
			ok: true,
			text: async () =>
				'<div id="ran-booster-delete-access-modal" data-provider-modal="delete-access"></div>',
		}),
	});

	env.doc.fire('click', makeEvent({ target: triggerA, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.confirmCalls.length, 1);
	env.confirmCalls[0].onConfirm();
	assert.equal(del.submitCount, 1);
	assert.equal(triggerA.getAttribute('aria-busy'), 'true');
	assert.equal(triggerA.getAttribute('aria-disabled'), 'true');

	// Second delete click is blocked while the first delete is pending.
	const secondEv = makeEvent({ target: triggerB, button: 0 });
	env.doc.fire('click', secondEv);
	assert.equal(secondEv.defaultPrevented, true);
	assert.equal(env.confirmCalls.length, 1);

	del.form.fire('htmx:afterRequest', {
		type: 'htmx:afterRequest',
		detail: { successful: false, xhr: { status: 422 } },
	});
	assert.equal(triggerA.getAttribute('aria-busy'), null);
	assert.equal(triggerA.getAttribute('aria-disabled'), null);
	assert.equal(env.openDialogCalls[0].trigger, triggerA);
	assert.equal(del.errorRegion.hidden, false);
	assert.equal(del.errorRegion.focusCount, 1);
	assert.equal(env.announcements[0].politeness, 'assertive');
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
	const env = boot({
		failGenerate,
		byId: { [errorIndicator.id]: errorIndicator },
		lists: {
			'[data-ran-booster-manual-setup-content]': [content],
			'[data-ran-booster-manual-setup-open]': [openButton],
		},
	});
	secretInput.ownerDocument = env.doc;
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
		closeDialog: env.closeLastDialog,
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

test('Manual setup blocks empty, short, and overlong secrets via ranBoosterNotice and clears stale secret on generation failure', () => {
	const f = bootManualSetup();
	f.openButton.fire('click');
	f.select.value = '__replace__';
	f.select.fire('change');
	const submitValue = (candidate) => {
		f.secretInput.value = candidate;
		return f.form.fire('submit', makeEvent()).defaultPrevented;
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

test('concurrent provider modal clicks ignore stale responses and never hijack newer dialog', async () => {
	const slowAccess = makeAccessModal({ id: 'cred_a', nonce: 'nonce-a' });
	const fastAccess = makeAccessModal({ id: 'cred_b', nonce: 'nonce-b' });
	const resolvers = new Map();
	const host = makeEl({
		hidden: true,
		querySelector(sel) {
			if (!sel.includes('data-provider-modal')) {
				return null;
			}
			return host.innerHTML.includes('cred_b')
				? fastAccess.modal
				: slowAccess.modal;
		},
		replaceChildren: () => (host.innerHTML = ''),
	});
	const region = makeModalRegion(host);
	const triggerA = makeModalTrigger(
		region,
		{ 'data-modal': 'access', 'data-id': 'cred_a' },
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_a'
	);
	const triggerB = makeModalTrigger(
		region,
		{ 'data-modal': 'access', 'data-id': 'cred_b' },
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_b'
	);
	const signals = [];
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl: (reqUrl, opts) => {
			signals.push(opts.signal);
			return new Promise((resolve) => resolvers.set(reqUrl, resolve));
		},
	});

	env.doc.fire('click', makeEvent({ target: triggerA, button: 0 }));
	env.doc.fire('click', makeEvent({ target: triggerB, button: 0 }));
	assert.equal(signals[0]?.aborted, true);
	assert.equal(signals[1]?.aborted, false);
	const [[urlA, resolveA], [urlB, resolveB]] = Array.from(
		resolvers.entries()
	);
	assert.match(urlA, /id=cred_a/);
	assert.match(urlB, /id=cred_b/);

	resolveB({
		ok: true,
		redirected: false,
		text: async () =>
			'<div data-provider-modal="access" data-id="cred_b"></div>',
	});
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(env.openDialogCalls[0].trigger, triggerB);

	resolveA({
		ok: true,
		redirected: false,
		text: async () =>
			'<div data-provider-modal="access" data-id="cred_a"></div>',
	});
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(env.processedHosts.length, 1);
	assert.deepEqual(env.assignedUrls, []);
	assert.equal(host.innerHTML.includes('cred_b'), true);
	assert.equal(triggerA.getAttribute('aria-busy'), null);
});

test('redirected or non-modal 200 OK HTML (wp-login) never mutates modal host or invokes htmx.process', async () => {
	let innerHtmlWrites = 0;
	const host = makeEl({ hidden: true, replaceChildren() {} });
	Object.defineProperty(host, 'innerHTML', {
		get: () => '',
		set: () => (innerHtmlWrites += 1),
	});
	const region = makeModalRegion(host);
	const fallbackUrl =
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&add_credential=1';
	const trigger = makeModalTrigger(
		region,
		{ 'data-modal': 'access' },
		fallbackUrl
	);

	for (const response of [
		{
			ok: true,
			redirected: true,
			text: async () =>
				'<div data-provider-modal="access"><form></form></div>',
		},
		{
			ok: true,
			redirected: false,
			text: async () =>
				'<html><body><form id="loginform"></form></body></html>',
		},
	]) {
		innerHtmlWrites = 0;
		const env = boot({
			byId: { 'ran-booster-provider-profile-region': region },
			fetchImpl: async () => response,
		});
		env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
		await new Promise((r) => setTimeout(r, 0));
		assert.equal(innerHtmlWrites, 0);
		assert.deepEqual(env.processedHosts, []);
		assert.equal(env.openDialogCalls.length, 0);
		assert.deepEqual(env.assignedUrls, [fallbackUrl]);
	}
});

test('deep-link replace_credential close and subsequent modal open remove stale inline editors to prevent duplicate form IDs', async () => {
	const inlineEditor = makeAccessModal({ id: 'cred_1', nonce: 'old-nonce' });
	let inlineRemoved = 0;
	inlineEditor.modal.remove = () => (inlineRemoved += 1);
	const freshAccess = makeAccessModal({ id: 'cred_1', nonce: 'fresh-nonce' });
	const host = makeEl({
		hidden: true,
		selectors: { '[data-provider-modal="access"]': freshAccess.modal },
		contains: () => false,
		replaceChildren() {},
	});
	const region = makeModalRegion(host);
	const editTrigger = makeModalTrigger(
		region,
		{ 'data-modal': 'access', 'data-id': 'cred_1' },
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1'
	);
	const env = boot({
		url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1',
		elements: { '#ran-booster-credential-editor': inlineEditor.modal },
		byId: { 'ran-booster-provider-profile-region': region },
		lists: {
			'.ran-booster-open-credential-modal[data-modal="access"]': [
				editTrigger,
			],
			'#ran-booster-credential-editor,#ran-booster-webhook-editor,[data-provider-modal]':
				[inlineEditor.modal],
		},
		fetchImpl: async () => ({
			ok: true,
			redirected: false,
			text: async () =>
				'<div id="ran-booster-credential-editor" data-provider-modal="access"></div>',
		}),
	});

	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(inlineEditor.modal.hidden, true);
	env.closeLastDialog();
	assert.equal(inlineRemoved, 1);

	env.doc.fire('click', makeEvent({ target: editTrigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(inlineRemoved, 2);
	assert.equal(env.openDialogCalls.length, 2);
	assert.equal(env.openDialogCalls[1].content, freshAccess.form);
});

test('provider modal click waits briefly for async UI overlay module readiness instead of falling back prematurely', async () => {
	const access = makeAccessModal({ id: 'cred_1', nonce: 'fresh-nonce' });
	const host = makeEl({
		hidden: true,
		selectors: { '[data-provider-modal="access"]': access.modal },
		replaceChildren() {},
	});
	const region = makeModalRegion(host);
	const trigger = makeModalTrigger(
		region,
		{ 'data-modal': 'access', 'data-id': 'cred_1' },
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&add_credential=1'
	);
	let overlayReady = false;
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl: async () => ({
			ok: true,
			redirected: false,
			text: async () =>
				'<div id="ran-booster-credential-editor" data-provider-modal="access"></div>',
		}),
	});
	env.win.ranBoosterUiMount = {
		resolve: (name) => (overlayReady && name === 'Dialog' ? {} : null),
	};

	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 10));
	assert.deepEqual(env.assignedUrls, []);
	assert.equal(env.openDialogCalls.length, 0);

	overlayReady = true;
	env.doc.fire('ran-booster:ui-ready');
	await new Promise((r) => setTimeout(r, 10));
	assert.deepEqual(env.assignedUrls, []);
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(env.openDialogCalls[0].trigger, trigger);
});

test('unused delete AlertDialog omits Popover text, dialog close dispatches cleanup, and popover mounts on htmx:afterProcessNode', async () => {
	const runDelete = async (dialogMode) => {
		const events = [];
		const del = makeDeleteFragmentModal({
			dialogMode,
			publicLookupDefault: dialogMode === 'alert' ? '1' : '0',
			publicDefault: makeEl({
				hidden: dialogMode !== 'alert',
				textContent:
					'Public lookup reverts to Anonymous. About public lookup fallback',
				selectors: {
					'[data-delete-credential-public-default-text]': makeEl({
						textContent: 'Public lookup reverts to Anonymous.',
					}),
				},
			}),
		});
		const host = makeEl({
			hidden: true,
			selectors: { '[data-provider-modal]': del.modal },
			dispatchEvent: (ev) => events.push(ev.type),
			replaceChildren: () => events.push('replaceChildren'),
		});
		const region = makeModalRegion(host);
		const trigger = makeTrigger(
			{ 'data-id': `cred-${dialogMode}` },
			{
				closest(sel) {
					if (sel === '#ran-booster-provider-profile-region') {
						return region;
					}
					return sel.includes('open-delete-credential-modal')
						? trigger
						: null;
				},
			}
		);
		trigger.classList.add('ran-booster-open-delete-credential-modal');
		const env = boot({
			byId: { 'ran-booster-provider-profile-region': region },
			fetchImpl: async () => ({
				ok: true,
				text: async () =>
					`<div id="ran-booster-delete-access-modal" data-provider-modal="delete-access" data-dialog-mode="${dialogMode}"></div>`,
			}),
		});
		env.win.CustomEvent = class {
			constructor(type, init) {
				this.type = type;
				this.detail = init?.detail;
			}
		};
		env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
		await new Promise((r) => setTimeout(r, 0));
		return { env, events };
	};

	const alertRun = await runDelete('alert');
	assert.deepEqual(
		[...(alertRun.env.confirmCalls[0]?.opts.details || [])],
		[
			'No managed package uses this credential.',
			'Public lookup reverts to Anonymous.',
		]
	);
	alertRun.env.confirmCalls[0].onCancel();
	assert.deepEqual(alertRun.events, [
		'htmx:beforeCleanupElement',
		'replaceChildren',
	]);

	const dialogRun = await runDelete('dialog');
	assert.equal(dialogRun.env.openDialogCalls.length, 1);
	dialogRun.env.closeLastDialog();
	assert.deepEqual(dialogRun.events, [
		'htmx:beforeCleanupElement',
		'replaceChildren',
	]);

	// Popover runtime mounts <details data-ran-booster-popover> inside on-demand fragments on htmx:afterProcessNode.
	const listeners = new Map();
	let mounts = 0;
	const doc = makeEl({
		readyState: 'complete',
		activeElement: null,
		createElement: () => ((mounts += 1), makeEl({ remove() {} })),
		querySelectorAll: () => [],
		addEventListener: (t, fn) =>
			listeners.set(t, [...(listeners.get(t) || []), fn]),
	});
	const details = makeEl(
		{
			ownerDocument: doc,
			selectors: {
				':scope > summary': makeEl({ textContent: 'About deleting' }),
				':scope > [data-ran-booster-popover-content]': makeEl({
					remove() {},
				}),
			},
			after() {},
			append() {},
		},
		{ 'data-ran-booster-popover-close-label': 'Close' }
	);
	const win = makeEl({
		ranBoosterUI: {
			version: '0.26.0',
			Popover: { Root: 1, Trigger: 1, Popup: 1, Title: 1, Close: 1 },
		},
		wp: {
			domReady: (fn) => fn(),
			element: {
				createElement: (t, p, ...c) => ({ t, p, c }),
				createRoot: () => ({ render() {}, unmount() {} }),
				flushSync: (fn) => fn(),
				useState: (v) => [v, () => {}],
				useEffect: () => {},
			},
		},
	});
	const globals = { Map, queueMicrotask };
	runAsset(readAsset('ran-booster-cards.js'), { doc, win, globals });
	runAsset(readAsset('ran-booster-popover.js'), { doc, win, globals });
	assert.equal(mounts, 0);
	const elt = makeEl({
		matches: () => false,
		querySelectorAll: (s) =>
			s === 'details[data-ran-booster-popover]' ? [details] : [],
	});
	(listeners.get('htmx:afterProcessNode') || []).forEach((fn) =>
		fn({ detail: { elt } })
	);
	assert.equal(mounts, 1);
	assert.equal(details.hidden, true);
});
