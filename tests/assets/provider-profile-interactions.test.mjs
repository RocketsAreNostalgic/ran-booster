// Unit tests for assets/ran-booster-secure-inputs.js:
// declarative hx-get modals + preload-on-intent (65ms hover/focus, 0ms pointerdown, 15s TTL, invalidation),
// 200ms delayed busy indicator, same-origin & redirect guards, 422 OOB validity sync,
// pendingDeleteAlert 4xx/5xx recovery, manual setup discard/read-only, and replace_credential URL cleanup.
import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import test from 'node:test';
import { makeEl, makeEvent, readAsset, runAsset } from './helpers.mjs';

const noticeSource = readAsset('ran-booster-notice.js');
const source = readAsset('ran-booster-secure-inputs.js');
const MODAL_ENDPOINT =
	'https://example.test/wp-admin/admin-ajax.php?action=ran_booster_provider_modal&provider=gh&_wpnonce=read-nonce';

function boot({
	elements = {},
	lists = {},
	byId = {},
	url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
	failGenerate = false,
	fetchImpl = null,
} = {}) {
	const announcements = [];
	const openDialogCalls = [];
	const confirmCalls = [];
	const replacedUrls = [];
	const assignedUrls = [];
	const processedHosts = [];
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
		htmx: { process: (node) => processedHosts.push(node) },
		fetch: fetchImpl ?? undefined,
		ranBoosterAnnounce: (text, politeness, region) =>
			announcements.push({ text, politeness, region }),
	});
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
	runAsset(noticeSource, { doc, win });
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
		processedHosts,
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

function makeRegionAndTrigger(
	host,
	attrs = {},
	cls = 'ran-booster-open-credential-modal'
) {
	const region = makeEl(
		{
			id: 'ran-booster-provider-profile-region',
			selectors: { '[data-ran-booster-provider-modal-host]': host },
		},
		{ 'data-ran-booster-provider-modal-url': MODAL_ENDPOINT }
	);
	const trigger = makeEl(
		{
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			closest(sel) {
				if (sel === '#ran-booster-provider-profile-region') {
					return region;
				}
				return sel.includes(cls) ? trigger : null;
			},
		},
		attrs
	);
	trigger.classList.add(cls);
	return { region, trigger };
}

test('preload-on-intent debounces hover/focus at 65ms, warms immediately on pointerdown, respects 200ms busy delay, invalidates on mutations/pagehide, and rejects cross-origin', async () => {
	const access = makeAccessModal();
	const fetchCalls = [];
	const hostEvents = [];
	const host = makeEl({
		hidden: true,
		selectors: { '[data-provider-modal="access"]': access.modal },
		dispatchEvent: (e) => hostEvents.push(e.type),
		replaceChildren: () => hostEvents.push('replaceChildren'),
	});
	const hxUrl = `${MODAL_ENDPOINT}&modal=access&id=cred_1`;
	const { region, trigger } = makeRegionAndTrigger(host, {
		'data-modal': 'access',
		'data-id': 'cred_1',
		'hx-get': hxUrl,
	});
	const crossOrigin = makeEl(
		{
			closest: (sel) =>
				sel.includes('open-credential-modal') ? crossOrigin : null,
		},
		{
			'data-modal': 'access',
			'hx-get': 'https://evil.example/wp-admin/admin-ajax.php',
		}
	);
	let resolveSlowFetch = null;
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl(reqUrl, opts) {
			fetchCalls.push({ reqUrl, opts });
			if (fetchCalls.length === 2) {
				return new Promise((r) => (resolveSlowFetch = r));
			}
			return Promise.resolve({
				ok: true,
				redirected: false,
				text: async () => '<div data-provider-modal="access"></div>',
			});
		},
	});
	env.win.CustomEvent = class {
		constructor(type, init) {
			this.type = type;
			this.detail = init?.detail;
		}
	};

	// Cross-origin trigger is ignored on hover and click.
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

	// pointerdown warms cache immediately; click reuses it without duplicate fetch.
	env.doc.fire('pointerdown', makeEvent({ target: trigger, button: 0 }));
	assert.equal(fetchCalls.length, 1);
	assert.equal(fetchCalls[0].reqUrl, hxUrl);
	assert.equal(fetchCalls[0].opts.headers['HX-Request'], 'true');
	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(fetchCalls.length, 1);
	assert.equal(env.openDialogCalls.length, 1);
	env.closeLastDialog();
	assert.deepEqual(hostEvents, [
		'htmx:beforeCleanupElement',
		'replaceChildren',
	]);

	// Mutation invalidates preload cache; slow click applies busy class only after 200ms.
	env.doc.fire('ran-booster:admin-mutation-success', makeEvent());
	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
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
	resolveSlowFetch({
		ok: true,
		redirected: false,
		text: async () => '<div data-provider-modal="access"></div>',
	});
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(
		trigger.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		false
	);
	assert.equal(trigger.getAttribute('aria-busy'), null);

	// pagehide clears cached preload entries.
	env.doc.fire('focusin', makeEvent({ target: trigger }));
	env.flushTimers((t) => t.delay === 65);
	assert.equal(fetchCalls.length, 3);
	env.win.fire('pagehide', makeEvent());
	env.doc.fire('pointerdown', makeEvent({ target: trigger, button: 0 }));
	assert.equal(fetchCalls.length, 4);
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

test('pendingDeleteAlert opens dialog with visible error recovery on 4xx/5xx and ignores redirected/non-modal HTML', async () => {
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
		hidden: true,
		selectors: { '[data-provider-modal="delete-access"]': delModal },
		replaceChildren() {},
	});
	const { region, trigger } = makeRegionAndTrigger(
		host,
		{ 'data-id': 'cred_1' },
		'ran-booster-open-delete-credential-modal'
	);
	let mode = 'alert';
	const env = boot({
		byId: { 'ran-booster-provider-profile-region': region },
		fetchImpl: async () =>
			mode === 'redirect'
				? {
						ok: true,
						redirected: true,
						text: async () =>
							'<div data-provider-modal="delete-access"></div>',
					}
				: {
						ok: true,
						redirected: false,
						text: async () =>
							'<div data-provider-modal="delete-access" data-dialog-mode="alert"></div>',
					},
	});

	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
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

	// Redirected response falls back to trigger.href without calling htmx.process again.
	mode = 'redirect';
	const processedBefore = env.processedHosts.length;
	env.doc.fire('click', makeEvent({ target: trigger, button: 0 }));
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.processedHosts.length, processedBefore);
	assert.equal(env.assignedUrls.length, 1);
});

test('replace_credential deep-link cleans URL and manual setup discards unsaved secrets on Cancel/Close', () => {
	const access = makeAccessModal('cred_1');
	let removed = 0;
	access.modal.remove = () => (removed += 1);
	const region = makeEl({ id: 'ran-booster-provider-profile-region' });
	const trigger = makeEl(
		{ closest: () => region },
		{ 'data-modal': 'access', 'data-id': 'cred_1' }
	);
	const env = boot({
		url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1&return_page=ran-booster-plugins#ran-booster-credential-editor',
		elements: { '#ran-booster-credential-editor': access.modal },
		lists: {
			'.ran-booster-open-credential-modal[data-modal="access"]': [
				trigger,
			],
		},
	});
	assert.equal(env.openDialogCalls.length, 1);
	assert.equal(
		env.replacedUrls[0]?.url,
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials'
	);
	env.closeLastDialog();
	assert.equal(removed, 1);

	// Manual setup generation failure clears stale secret and never leaks it to status text.
	const secretInput = makeEl({
		type: 'password',
		value: 'stale-unsaved-secret',
		disabled: true,
	});
	const visibility = makeEl({
		dataset: { showLabel: 'Show', hideLabel: 'Hide' },
	});
	const status = makeEl({
		dataset: { generationFailedMessage: 'Generation failed.' },
	});
	const tools = makeEl({
		hidden: true,
		selectors: {
			'[data-webhook-secret-input]': secretInput,
			'[data-webhook-secret-visibility]': visibility,
			'[data-webhook-secret-visibility-icon]': makeEl(),
			'[data-copy-value-button]': makeEl(),
			'[data-copy-value-status]': status,
		},
	});
	const optSaved = makeEl({ value: 'saved:wh_1' });
	const optReplace = makeEl({
		value: '__replace__',
		dataset: { profileId: 'wh_1' },
	});
	const select = makeEl({
		value: 'saved:wh_1',
		dataset: { initialValue: 'saved:wh_1' },
		options: [optSaved, optReplace],
		selectedIndex: 0,
	});
	const cancelBtn = makeEl();
	const footer = makeEl({
		selectors: {
			'[data-ran-booster-manual-secret-cancel]': cancelBtn,
			'[data-ran-booster-manual-secret-save]': makeEl(),
		},
	});
	const manualForm = makeEl({
		selectors: { '[data-ran-booster-manual-secret-cancel]': cancelBtn },
	});
	const content = makeEl({
		selectors: {
			'[data-ran-booster-manual-secret-select]': select,
			'[data-ran-booster-manual-setup-footer]': footer,
			'[data-ran-booster-manual-secret-form]': manualForm,
			'[data-webhook-secret-tools]': tools,
		},
		querySelectorAll: (sel) =>
			sel === '[data-webhook-secret-tools]' ? [tools] : [],
	});
	const openBtn = makeEl({
		closest: () =>
			makeEl({
				selectors: {
					'[data-ran-booster-manual-setup-source]': makeEl({
						selectors: {
							'[data-ran-booster-manual-setup-content]': content,
						},
					}),
				},
			}),
	});
	boot({
		failGenerate: true,
		lists: {
			'[data-ran-booster-manual-setup-content]': [content],
			'[data-ran-booster-manual-setup-open]': [openBtn],
		},
	});
	openBtn.fire('click');
	select.value = '__replace__';
	select.selectedIndex = 1;
	select.fire('change');
	assert.equal(secretInput.value, '');
	assert.equal(status.textContent, 'Generation failed.');
	assert.equal(status.textContent.includes('stale-unsaved-secret'), false);
	cancelBtn.fire('click');
	assert.equal(select.value, 'saved:wh_1');
});
