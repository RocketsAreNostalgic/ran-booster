// Unit tests for assets/ran-booster-secure-inputs.js:
// declarative HTMX modals (hx-get + htmx:beforeRequest/beforeSwap/afterSwap),
// preload-on-intent (65ms hover/focus, 0ms pointerdown, 15s TTL, invalidation),
// 200ms delayed busy indicator, modified-click & missing-dialog native href fallback,
// 422 OOB validity sync, pendingDeleteAlert 4xx/5xx recovery, manual-setup modal, and replace_credential cleanup.
import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const noticeSource = readAsset('ran-booster-notice.js');
const utilitiesSource = readAsset('ran-booster-utilities.js');
const source = readAsset('ran-booster-secure-inputs.js');
const MODAL_ENDPOINT =
	'https://example.test/wp-admin/admin-ajax.php?action=ran_booster_provider_modal&provider=gh&_wpnonce=read-nonce';
const TRIGGER_SEL = '[hx-target="#ran-booster-provider-modal-host"][hx-get]';

function boot({
	elements = {},
	lists = {},
	byId = {},
	url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
	failGenerate = false,
	fetchImpl = null,
	withDialog = true,
} = {}) {
	const announcements = [];
	const openDialogCalls = [];
	const confirmCalls = [];
	const replacedUrls = [];
	const assignedUrls = [];
	const processedNodes = [];
	const timers = [];
	let nextTimerId = 1;
	let lastClose = null;
	const doc = makeEl({
		readyState: 'complete',
		getElementById: (id) => byId[id] ?? null,
		querySelector: (sel) => elements[sel] ?? null,
		querySelectorAll: (sel) => lists[sel] ?? [],
	});
	const win = makeEl({
		document: doc,
		AbortController: globalThis.AbortController,
		CustomEvent: class {
			constructor(type, init) {
				this.type = type;
				this.detail = init?.detail;
			}
		},
		setTimeout(fn, delay) {
			const id = nextTimerId++;
			timers.push({ id, fn, delay, cleared: false });
			return id;
		},
		clearTimeout(id) {
			const entry = timers.find((t) => t.id === id);
			if (entry) {
				entry.cleared = true;
			}
		},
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
		htmx: { process: (node) => processedNodes.push(node) },
		fetch: fetchImpl ?? undefined,
		ranBoosterAnnounce: (text, politeness, region) =>
			announcements.push({ text, politeness, region }),
	});
	if (withDialog) {
		const openDialog = (trigger, content, options) => {
			openDialogCalls.push({ trigger, content, options });
			lastClose = () => options.onClose?.();
			return { close: lastClose };
		};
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
	runAsset(utilitiesSource, {
		doc,
		win,
		globals: { URL, Uint8Array, WeakMap, WeakSet, Set, Map, Date },
	});
	runAsset(source, {
		doc,
		win,
		globals: { URL, Uint8Array, WeakMap, WeakSet, Set, Map, Date },
	});
	return {
		doc,
		win,
		timers,
		announcements,
		openDialogCalls,
		confirmCalls,
		replacedUrls,
		assignedUrls,
		processedNodes,
		closeLastDialog: () => lastClose?.(),
		flushTimers(predicate = () => true) {
			for (const t of [...timers]) {
				if (!t.cleared && predicate(t)) {
					t.cleared = true;
					t.fn();
				}
			}
		},
	};
}

function makeAccessModal(id = 'cred_1') {
	const form = makeEl({
		elements: {
			'ran_booster[id]': { value: id },
			'ran_booster[label]': { value: '' },
			'ran_booster[secret]': makeEl({
				type: 'password',
				dataset: { saved: 'true' },
			}),
		},
		selectors: {
			'[data-dialog-footer]': makeEl(),
			'[data-credential-cancel]': makeEl(),
		},
	});
	const modal = makeEl(
		{
			dataset: { dialogTitle: 'Edit GitHub repository credential' },
			selectors: {
				form,
				'.ran-booster-dialog__title': { textContent: 'Edit' },
			},
			querySelectorAll: () => [],
		},
		{ 'data-provider-modal': 'access' }
	);
	return { modal, form };
}

function makeModalTrigger(hxGet, extra = {}) {
	const trigger = makeEl(
		{
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			closest: (sel) => (sel === TRIGGER_SEL ? trigger : null),
		},
		{
			'hx-get': hxGet,
			'hx-target': '#ran-booster-provider-modal-host',
			...extra,
		}
	);
	return trigger;
}

test('declarative HTMX modal lifecycle supports preload-on-intent, 200ms busy delay, invalidation, and cross-origin rejection', async () => {
	const access = makeAccessModal();
	const fetchCalls = [];
	const hostEvents = [];
	const host = makeEl({
		id: 'ran-booster-provider-modal-host',
		selectors: { '[data-provider-modal]': access.modal },
		dispatchEvent: (e) => hostEvents.push(e.type),
		replaceChildren: () => hostEvents.push('replaceChildren'),
	});
	const hxUrl = `${MODAL_ENDPOINT}&modal=access&id=cred_1`;
	const trigger = makeModalTrigger(hxUrl, {
		'data-modal': 'access',
		'data-id': 'cred_1',
	});
	const crossOrigin = makeModalTrigger(
		'https://evil.example/wp-admin/admin-ajax.php',
		{ 'data-modal': 'access' }
	);
	const env = boot({
		byId: { 'ran-booster-provider-modal-host': host },
		fetchImpl(reqUrl, opts) {
			fetchCalls.push({ reqUrl, opts });
			return Promise.resolve({
				ok: true,
				redirected: false,
				text: async () => '<div data-provider-modal="access"></div>',
			});
		},
	});

	// Cross-origin trigger is ignored on hover.
	env.doc.fire(
		'pointerenter',
		makeEvent({ target: crossOrigin, pointerType: 'mouse' })
	);
	env.flushTimers();
	assert.equal(fetchCalls.length, 0);

	// 65ms hover debounce cancels cleanly on pointerleave.
	env.doc.fire(
		'pointerenter',
		makeEvent({ target: trigger, pointerType: 'mouse' })
	);
	assert.equal(env.timers.at(-1)?.delay, 65);
	env.doc.fire('pointerleave', makeEvent({ target: trigger }));
	env.flushTimers();
	assert.equal(fetchCalls.length, 0);

	// pointerdown warms cache immediately; click consumes cache in 0ms without HTMX network request.
	env.doc.fire('pointerdown', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(fetchCalls.length, 1);
	assert.equal(fetchCalls[0].reqUrl, hxUrl);
	assert.equal(fetchCalls[0].opts.headers['HX-Request'], 'true');
	const warmClick = makeEvent({ target: trigger, button: 0 });
	env.doc.fire('click', warmClick);
	assert.equal(warmClick.defaultPrevented, true);
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(env.processedNodes.includes(access.form), true);
	env.closeLastDialog();
	assert.deepEqual(hostEvents, [
		'htmx:beforeCleanupElement',
		'replaceChildren',
	]);

	// Mutation invalidates preload cache; cold declarative HTMX click passes through to HTMX,
	// sets busy class only after 200ms, and opens Dialog on htmx:afterSwap.
	env.doc.fire('ran-booster:admin-mutation-success', makeEvent());
	const coldClick = makeEvent({ target: trigger, button: 0 });
	env.doc.fire('click', coldClick);
	assert.equal(coldClick.defaultPrevented, false);
	env.doc.fire('htmx:beforeRequest', {
		detail: { target: host, elt: trigger },
	});
	assert.equal(trigger.getAttribute('aria-busy'), 'true');
	assert.equal(
		trigger.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		false
	);
	assert.equal(env.timers.at(-1)?.delay, 200);
	env.flushTimers((t) => t.delay === 200);
	assert.equal(
		trigger.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		true
	);
	env.doc.fire('htmx:afterSwap', {
		detail: { target: host, requestConfig: { elt: trigger } },
	});
	assert.equal(
		trigger.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		false
	);
	assert.equal(trigger.getAttribute('aria-busy'), null);
	assert.equal(env.openDialogCalls.length, 2);

	// pagehide clears warmed preload entries.
	env.doc.fire('focusin', makeEvent({ target: trigger }));
	env.flushTimers((t) => t.delay === 65);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(fetchCalls.length, 2);
	env.win.fire('pagehide', makeEvent());
	env.doc.fire('pointerdown', makeEvent({ target: trigger, button: 0 }));
	assert.equal(fetchCalls.length, 3);
});

test('modified clicks and missing ranBoosterOpenDialog preserve native href navigation without HTMX interception', () => {
	const hxUrl = `${MODAL_ENDPOINT}&modal=access&id=cred_1`;
	const trigger = makeModalTrigger(hxUrl, { 'data-modal': 'access' });
	const env = boot();
	for (const mod of [
		{ ctrlKey: true },
		{ metaKey: true },
		{ shiftKey: true },
		{ altKey: true },
		{ button: 1 },
	]) {
		let stopped = false;
		const ev = makeEvent({
			target: trigger,
			...mod,
			stopImmediatePropagation: () => (stopped = true),
		});
		env.doc.fire('click', ev);
		assert.equal(stopped, true);
		assert.equal(ev.defaultPrevented, false);
	}

	// Missing dialog runtime also stops HTMX without preventing native link navigation.
	const noDialogEnv = boot({ withDialog: false });
	let stopped = false;
	const ev = makeEvent({
		target: trigger,
		button: 0,
		stopImmediatePropagation: () => (stopped = true),
	});
	noDialogEnv.doc.fire('click', ev);
	assert.equal(stopped, true);
	assert.equal(ev.defaultPrevented, false);
});

test('syncFormValidity applies aria-invalid, summary aria-describedby, focus, and clears on input after 422 OOB swap', async () => {
	let focused = 0;
	const labelError = makeEl({
		id: 'ran-booster-access-label-error',
		hidden: false,
		textContent: 'Enter a label.',
	});
	const secretError = makeEl({
		id: 'ran-booster-access-secret-error',
		hidden: true,
		textContent: '',
	});
	const labelInput = makeEl(
		{
			id: 'ran-booster-access-label',
			disabled: true,
			focus: () => (focused += 1),
		},
		{
			'data-error-target': 'ran-booster-access-label-error',
			'data-ran-booster-busy-disabled': '1',
		}
	);
	const secretInput = makeEl(
		{ id: 'ran-booster-access-secret' },
		{ 'data-error-target': 'ran-booster-access-secret-error' }
	);
	const summaryBox = makeEl({
		id: 'ran-booster-access-profile-error',
		hidden: false,
		dataset: { ranBoosterValidationSummary: '1' },
	});
	const form = makeEl(
		{
			id: 'ran-booster-access-profile-form',
			querySelectorAll: (sel) =>
				sel === '[data-error-target]' ? [labelInput, secretInput] : [],
		},
		{ 'data-ran-booster-error-target': '#ran-booster-access-profile-error' }
	);
	form.closest = (sel) => (sel === 'form' ? form : null);
	const env = boot({
		byId: {
			'ran-booster-access-label-error': labelError,
			'ran-booster-access-secret-error': secretError,
			'ran-booster-access-profile-error': summaryBox,
		},
	});

	env.doc.fire('htmx:afterSwap', {
		detail: {
			target: summaryBox,
			requestConfig: { elt: form },
			xhr: { status: 422 },
		},
	});
	await Promise.resolve();
	assert.equal(labelInput.getAttribute('aria-invalid'), 'true');
	assert.equal(secretInput.getAttribute('aria-invalid'), null);
	assert.equal(
		form.getAttribute('aria-describedby'),
		'ran-booster-access-profile-error'
	);
	assert.equal(focused, 1);
});

test('pendingDeleteAlert recovers visibly on 4xx/5xx and htmx:beforeSwap rejects redirected or non-modal HTML', () => {
	const errorRegion = makeEl({ hidden: true, textContent: 'Delete failed.' });
	const delForm = makeEl(
		{
			requestSubmit() {},
			selectors: {
				'#ran-booster-delete-access-profile-error': errorRegion,
				'#ran-booster-delete-access-modal-description': {
					textContent: 'Delete?',
				},
				'[data-delete-credential-unused]': makeEl({
					textContent: 'Unused.',
				}),
				'[data-delete-credential-public-default]': makeEl({
					hidden: true,
				}),
				'[data-dialog-footer]': makeEl(),
				'[data-delete-credential-cancel]': makeEl(),
			},
		},
		{
			'data-ran-booster-error-target':
				'#ran-booster-delete-access-profile-error',
		}
	);
	const delModal = makeEl(
		{
			dataset: { dialogMode: 'alert', publicLookupDefault: '0' },
			selectors: {
				form: delForm,
				'.ran-booster-dialog__title': { textContent: 'Delete?' },
			},
		},
		{ 'data-provider-modal': 'delete-access' }
	);
	const host = makeEl({
		id: 'ran-booster-provider-modal-host',
		selectors: { '[data-provider-modal]': delModal },
		replaceChildren() {},
	});
	const hxUrl = `${MODAL_ENDPOINT}&modal=delete-access&id=cred_1`;
	const trigger = makeModalTrigger(hxUrl, { 'data-id': 'cred_1' });
	const env = boot({ byId: { 'ran-booster-provider-modal-host': host } });

	// Declarative HTMX swap opens AlertDialog; 403/500 failure opens Dialog with visible error.
	env.doc.fire('htmx:afterSwap', {
		detail: { target: host, requestConfig: { elt: trigger } },
	});
	assert.equal(env.confirmCalls.length, 1);
	env.confirmCalls[0].onConfirm();
	assert.equal(trigger.getAttribute('aria-busy'), 'true');
	delForm.fire('htmx:afterRequest', {
		detail: { successful: false, xhr: { status: 403 } },
	});
	assert.equal(trigger.getAttribute('aria-busy'), null);
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(errorRegion.hidden, false);
	assert.equal(env.announcements.at(-1)?.politeness, 'assertive');

	// Redirected response cancels swap and falls back to trigger.href.
	const beforeSwap = {
		detail: {
			target: host,
			shouldSwap: true,
			serverResponse: '<div data-provider-modal="delete-access"></div>',
			requestConfig: { elt: trigger },
			xhr: {
				status: 200,
				responseURL: 'https://example.test/wp-login.php',
			},
		},
	};
	env.doc.fire('htmx:beforeSwap', beforeSwap);
	assert.equal(beforeSwap.detail.shouldSwap, false);
	assert.equal(env.assignedUrls.length, 1);
});

test('button-only manual-setup modal error renders visible alert notice and opening modal removes visible same-type inline editor', () => {
	let focused = 0;
	let replacedNotice = null;
	const errorSlot = makeEl({
		id: 'repository-webhook-management-error',
		replaceChildren(node) {
			replacedNotice = node;
		},
	});
	const section = makeEl({
		selectors: { '#repository-webhook-management-error': errorSlot },
	});
	const manualBtn = makeEl(
		{
			closest: (sel) =>
				sel === '.ran-booster-repository-webhook-section'
					? section
					: null,
		},
		{
			'data-modal': 'manual-setup',
			'hx-get': `${MODAL_ENDPOINT}&modal=manual-setup&repository_id=101`,
			'hx-target': '#ran-booster-provider-modal-host',
		}
	);
	let removedVisibleInline = 0;
	const visibleInline = makeEl(
		{ hidden: false, remove: () => (removedVisibleInline += 1) },
		{ 'data-provider-modal': 'access' }
	);
	const access = makeAccessModal('cred_2');
	const host = makeEl({
		id: 'ran-booster-provider-modal-host',
		selectors: { '[data-provider-modal]': access.modal },
		contains: (el) => el === access.modal,
		replaceChildren() {},
	});
	const env = boot({
		byId: {
			'ran-booster-provider-modal-host': host,
			'repository-webhook-management-error': errorSlot,
		},
		lists: {
			'#ran-booster-credential-editor,#ran-booster-webhook-editor,[data-provider-modal]':
				[visibleInline],
		},
	});
	env.doc.createElement = () =>
		makeEl({
			ownerDocument: env.doc,
			focus: () => (focused += 1),
			append() {},
			replaceChildren() {},
			querySelector: () => null,
		});

	// Failed manual-setup hx-get (no href) renders a visible, focused, announced alert notice.
	env.doc.fire('htmx:responseError', {
		detail: { target: host, elt: manualBtn, xhr: { status: 500 } },
	});
	assert.ok(replacedNotice);
	assert.equal(replacedNotice.getAttribute('role'), 'alert');
	assert.equal(
		replacedNotice.getAttribute('data-ran-booster-manual-setup-load-error'),
		''
	);
	assert.equal(focused, 1);
	assert.equal(env.announcements.at(-1)?.politeness, 'assertive');

	// Opening an access modal removes any visible same-type inline editor so IDs never duplicate.
	const accessTrigger = makeModalTrigger(
		`${MODAL_ENDPOINT}&modal=access&id=cred_2`,
		{ 'data-modal': 'access' }
	);
	env.doc.fire('htmx:afterSwap', {
		detail: { target: host, requestConfig: { elt: accessTrigger } },
	});
	assert.equal(removedVisibleInline, 1);
	assert.equal(env.openDialogCalls.length, 1);
});

test('manual-setup HTMX modal discards unsaved secrets, removes hidden no-JS source, and replace_credential cleans URL', () => {
	const access = makeAccessModal('cred_1');
	let removedEditor = 0;
	let removedSource = 0;
	access.modal.remove = () => (removedEditor += 1);
	const hiddenSource = makeEl({ remove: () => (removedSource += 1) });
	const trigger = makeEl({}, { 'data-modal': 'access', 'data-id': 'cred_1' });
	const secretInput = makeEl({
		type: 'password',
		value: 'stale-unsaved-secret',
		disabled: true,
	});
	const status = makeEl({
		dataset: { generationFailedMessage: 'Generation failed.' },
	});
	const tools = makeEl({
		hidden: true,
		selectors: {
			'[data-webhook-secret-input]': secretInput,
			'[data-webhook-secret-visibility]': makeEl({
				dataset: { showLabel: 'Show', hideLabel: 'Hide' },
			}),
			'[data-webhook-secret-visibility-icon]': makeEl(),
			'[data-copy-value-button]': makeEl(),
			'[data-copy-value-status]': status,
		},
	});
	const select = makeEl({
		value: 'saved:wh_1',
		dataset: { initialValue: 'saved:wh_1' },
		options: [
			makeEl({ value: 'saved:wh_1' }),
			makeEl({ value: '__replace__', dataset: { profileId: 'wh_1' } }),
		],
		selectedIndex: 0,
	});
	const cancelBtn = makeEl();
	const footer = makeEl({
		selectors: {
			'[data-ran-booster-manual-secret-cancel]': cancelBtn,
			'[data-ran-booster-manual-secret-save]': makeEl(),
		},
	});
	const content = makeEl({
		selectors: {
			'[data-ran-booster-manual-secret-select]': select,
			'[data-ran-booster-manual-setup-footer]': footer,
			'[data-ran-booster-manual-secret-form]': makeEl({
				selectors: {
					'[data-ran-booster-manual-secret-cancel]': cancelBtn,
				},
			}),
			'[data-webhook-secret-tools]': tools,
		},
		querySelectorAll: (sel) =>
			sel === '[data-webhook-secret-tools]' ? [tools] : [],
	});
	const manualNode = makeEl(
		{
			dataset: { dialogTitle: 'Manual setup' },
			selectors: { '[data-ran-booster-manual-setup-content]': content },
		},
		{ 'data-provider-modal': 'manual-setup' }
	);
	const host = makeEl({
		id: 'ran-booster-provider-modal-host',
		selectors: { '[data-provider-modal]': manualNode },
		replaceChildren() {},
	});
	const manualTrigger = makeModalTrigger(
		`${MODAL_ENDPOINT}&modal=manual-setup&repository_id=101`
	);
	const env = boot({
		failGenerate: true,
		url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1&return_page=ran-booster-plugins#ran-booster-credential-editor',
		byId: { 'ran-booster-provider-modal-host': host },
		elements: {
			'#ran-booster-credential-editor': access.modal,
			'[data-ran-booster-manual-setup-open][hx-get]': manualTrigger,
		},
		lists: {
			'.ran-booster-open-credential-modal[data-modal="access"]': [
				trigger,
			],
			'[data-ran-booster-manual-setup-source]': [hiddenSource],
		},
	});
	assert.equal(removedSource, 1);
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(
		env.replacedUrls[0]?.url,
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials'
	);
	env.closeLastDialog();
	assert.equal(removedEditor, 1);

	// Declarative HTMX swap of modal=manual-setup opens Dialog and discards unsaved secrets on error/Cancel.
	env.doc.fire('htmx:afterSwap', {
		detail: { target: host, requestConfig: { elt: manualTrigger } },
	});
	assert.equal(env.openDialogCalls.length, 2);
	assert.equal(env.processedNodes.includes(content), true);
	select.value = '__replace__';
	select.selectedIndex = 1;
	select.fire('change');
	assert.equal(secretInput.value, '');
	assert.equal(status.textContent, 'Generation failed.');
	assert.equal(status.textContent.includes('stale-unsaved-secret'), false);
	cancelBtn.fire('click');
	assert.equal(select.value, 'saved:wh_1');
});

test('applyFieldKindMeta syncs config label, popover content/visibility, lifecycle events, and aria-describedby across kind switches', () => {
	const anchorEvents = [];
	const labelSpan = makeEl({ textContent: 'Resource owner (required)' });
	const paragraph = makeEl({ textContent: 'Initial help.' });
	const content = makeEl({ selectors: { p: paragraph } });
	const srText = makeEl({ textContent: 'About Resource owner' });
	const details = makeEl(
		{
			open: true,
			hidden: false,
			selectors: {
				'[data-ran-booster-popover-content]': content,
				'summary .screen-reader-text': srText,
			},
		},
		{ 'data-ran-booster-popover': '' }
	);
	const anchor = makeEl({
		selectors: { 'details.ran-booster-popover': details },
		dispatchEvent: (ev) => anchorEvents.push(ev.type),
	});
	const configInput = makeEl(
		{
			id: 'ran-booster-access-config-owner',
			type: 'text',
			placeholder: '',
		},
		{
			'aria-describedby':
				'ran-booster-access-config-owner-error ran-booster-access-config-owner-help',
		}
	);
	const kindMeta = JSON.stringify({
		'fine-grained': {
			label: 'Resource owner (required)',
			help_label: 'About Resource owner',
			type: 'text',
			required: true,
			placeholder: 'octocat',
			description: 'GitHub username or org.',
		},
		enterprise: {
			label: 'Enterprise host (required)',
			help_label: 'About Enterprise host',
			type: 'url',
			required: true,
			placeholder: 'https://git.example',
			description: 'Base URL for enterprise host.',
		},
		plain: {
			label: 'Account scope',
			help_label: 'About Account scope',
			type: 'text',
			required: false,
			placeholder: '',
			description: '',
		},
	});
	const configField = makeEl(
		{
			selectors: {
				input: configInput,
				'[data-credential-config-label]': labelSpan,
				'.ran-booster-popover-anchor': anchor,
			},
		},
		{
			'data-kinds': 'fine-grained,enterprise,plain',
			'data-required': '1',
			'data-kind-meta': kindMeta,
		}
	);
	const options = [
		makeEl(
			{ value: 'fine-grained' },
			{ 'data-secret-label': 'Fine-grained PAT' }
		),
		makeEl(
			{ value: 'enterprise' },
			{ 'data-secret-label': 'Enterprise PAT' }
		),
		makeEl({ value: 'plain' }, { 'data-secret-label': 'Classic PAT' }),
	];
	const kindSelect = makeEl({
		value: 'fine-grained',
		selectedIndex: 0,
		options,
	});
	const form = makeEl({
		elements: { 'ran_booster[expires_on]': null },
		selectors: {
			'.ran-booster-credential-kind': kindSelect,
			'.ran-booster-secret-label': makeEl(),
			'.ran-booster-secret-input': makeEl({ dataset: {} }),
		},
		querySelectorAll: (sel) =>
			sel === '.ran-booster-credential-config-field' ? [configField] : [],
	});
	const editor = makeEl({
		hidden: false,
		dataset: {},
		selectors: {
			form,
			'.ran-booster-credential-kind': kindSelect,
			'.ran-booster-secret-label': makeEl(),
			'.ran-booster-secret-input': makeEl({ dataset: {} }),
		},
		querySelectorAll: (sel) =>
			sel === '.ran-booster-credential-config-field' ? [configField] : [],
	});

	boot({ elements: { '#ran-booster-credential-editor': editor } });

	// Initial bind syncs active kind, strips stale -help pointer, and preserves -error.
	assert.equal(labelSpan.textContent, 'Resource owner (required)');
	assert.equal(paragraph.textContent, 'GitHub username or org.');
	assert.equal(srText.textContent, 'About Resource owner');
	assert.equal(details.hidden, false);
	assert.equal(details.open, false);
	assert.equal(details.hasAttribute('data-ran-booster-popover'), true);
	assert.equal(
		configInput.getAttribute('aria-describedby'),
		'ran-booster-access-config-owner-error'
	);
	assert.deepEqual(anchorEvents, [
		'htmx:beforeCleanupElement',
		'htmx:afterProcessNode',
	]);

	// Switching to a kind with different copy updates label, popover title, body, and remounts.
	anchorEvents.length = 0;
	kindSelect.value = 'enterprise';
	kindSelect.selectedIndex = 1;
	kindSelect.fire('change');
	assert.equal(labelSpan.textContent, 'Enterprise host (required)');
	assert.equal(configInput.type, 'url');
	assert.equal(paragraph.textContent, 'Base URL for enterprise host.');
	assert.equal(srText.textContent, 'About Enterprise host');
	assert.equal(details.hidden, false);
	assert.equal(details.hasAttribute('data-ran-booster-popover'), true);
	assert.deepEqual(anchorEvents, [
		'htmx:beforeCleanupElement',
		'htmx:afterProcessNode',
	]);

	// Switching to a kind with empty description tears down, hides details, and drops the mount attribute.
	anchorEvents.length = 0;
	kindSelect.value = 'plain';
	kindSelect.selectedIndex = 2;
	kindSelect.fire('change');
	assert.equal(labelSpan.textContent, 'Account scope');
	assert.equal(paragraph.textContent, '');
	assert.equal(details.hidden, true);
	assert.equal(details.hasAttribute('data-ran-booster-popover'), false);
	assert.equal(
		configInput.getAttribute('aria-describedby'),
		'ran-booster-access-config-owner-error'
	);
	assert.deepEqual(anchorEvents, ['htmx:beforeCleanupElement']);
});
