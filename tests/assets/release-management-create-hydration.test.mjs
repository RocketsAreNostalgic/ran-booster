import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import {
	createWpStub,
	FakeElement,
	makeEvent,
	readAsset,
	runAsset,
	TestCustomEvent,
} from './helpers.mjs';

const pkgSrc = readAsset('ran-booster-packages.js');
const source = `${readAsset('ran-booster-release-management-shared.js')}\n${readAsset('ran-booster-release-management-create.js')}`;
class TrackedEl extends FakeElement {
	removeEventListener(type, fn) {
		const list = this._listeners.get(type);
		if (list) {
			this._listeners.set(
				type,
				list.filter((e) => e.fn !== fn)
			);
		}
	}
	listenerCount(type) {
		return (this._listeners.get(type) ?? []).length;
	}
}
const el = (tag, props, attrs) => new TrackedEl(tag, props, attrs);
const mkXhr = (status, headers = {}) => ({
	status,
	getResponseHeader: (name) => headers[name] ?? null,
});
const badgeOf = (n) =>
	n.children.map((c) => c.textContent || '').join('') || n.textContent;
const U = 'https://example.test';
const NOOP = () => {};

function bootCreateHydration(attempted, options = {}) {
	const initialBranchPressed = options.initialBranchPressed ?? 'true';
	const initialReleasePressed = options.initialReleasePressed ?? 'false';
	const bBadge = el('span', { hidden: true });
	const rBadge = el('span', { hidden: true });
	const rDesc = el('span', {
		id: 'ran-booster-release-desc',
		textContent: 'Install published release ZIPs.',
	});
	const rNote = el('span', {
		id: 'ran-booster-source-tab-release_asset-note',
		hidden: false,
		textContent: 'Installs verified release ZIPs (built assets).',
	});
	const rMeta = el('span', {
		id: 'ran-booster-source-tab-release_asset-meta',
		hidden: true,
		textContent: '',
	});
	const mkBtn = (badge, pressed, extras = {}) => {
		const selectors = {
			'[data-ran-booster-source-badge]': badge,
			...extras,
		};
		return el('button', { selectors }, { 'aria-pressed': pressed });
	};
	const rBtn = mkBtn(rBadge, initialReleasePressed, {
		'[data-ran-booster-source-description]': rDesc,
		'[data-ran-booster-source-note]': rNote,
		'[data-ran-booster-source-meta]': rMeta,
	});
	const bBtn = mkBtn(bBadge, initialBranchPressed);
	const fieldSpecs = [
		['select', 'ran_booster[provider]', 'select-one', 'gh'],
		[
			'input',
			'ran_booster[repository]',
			'text',
			options.initialRepo ?? 'o/r',
		],
		['input', 'ran_booster[branch]', 'text', 'main'],
		['select', 'ran_booster[deployment_policy]', 'select-one', 'manual'],
		['input', 'ran_booster[action]', 'hidden', 'create'],
	];
	const formFields = fieldSpecs.map(([t, name, type, value]) =>
		el(t, { name, type, value })
	);
	const [providerInput, repoInput, branchInput, policyInput, branchAction] =
		formFields;
	const primarySubmit = el(
		'button',
		{ type: 'submit', textContent: 'Install plugin' },
		{ 'data-ran-booster-install-submit': 'primary' }
	);
	const secondarySubmit = el('button', {
		type: 'submit',
		textContent: 'Add',
	});
	const installActions = el('div', {
		querySelectorAll: (s) =>
			s.includes('submit') ? [primarySubmit, secondarySubmit] : [],
		querySelector: (s) => (s.includes('submit') ? primarySubmit : null),
	});
	const busyStatus = el('span');
	const fSel = {
		'.ran-booster-provider-input': providerInput,
		'[name="ran_booster[repository]"]': repoInput,
		'[name="ran_booster[branch]"]': branchInput,
		'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"], input[name="ran_booster[deployment_policy]"]':
			policyInput,
		'[data-ran-booster-branch-install-actions]': installActions,
		'[data-ran-booster-submit-busy-status]': busyStatus,
	};
	const fAttrs = { 'data-ran-booster-package-create': '1' };
	if (options.repositoryFound !== false) {
		fAttrs['data-ran-booster-repository-found'] = '1';
	}
	if (attempted) {
		fAttrs['data-ran-booster-attempted'] = '';
	}
	if (options.releaseInstallFailed) {
		fAttrs['data-ran-booster-release-install-failed'] = '1';
	}
	if (options.returnReleaseChannel) {
		fAttrs['data-ran-booster-return-release-channel'] =
			options.returnReleaseChannel;
	}
	let htmxSubmits = 0;
	const makeCreateForm = () =>
		el(
			'form',
			{
				id: 'ran-booster-package-create-form',
				elements: Object.assign([...formFields], {
					namedItem: (n) =>
						formFields.find((f) => f.name === n) ?? null,
				}),
				selectors: fSel,
				dispatchEvent: NOOP,
				requestSubmit(submitter = null) {
					const ev = makeEvent({
						stopImmediatePropagation: NOOP,
						target: this,
						submitter,
					});
					this.fire('submit', ev);
					if (!ev.defaultPrevented && this.hasAttribute('hx-post')) {
						ev.preventDefault();
						htmxSubmits += 1;
						this.fire('htmx:beforeSend', {
							target: this,
							detail: { elt: this },
						});
					}
				},
			},
			fAttrs
		);
	let form = makeCreateForm();
	const switchEvents = [];
	const toggleStatus = el(
		'span',
		{
			className:
				'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-draft-intent',
			textContent: 'Inactive',
		},
		{
			'data-ran-booster-badge': '',
			'data-ran-booster-badge-intent': 'draft',
			'data-ran-booster-toggle-status': '',
		}
	);
	const switchRow = el('div', {
		className: 'ran-booster-settings__switch-row',
		selectors: { '[data-ran-booster-toggle-status]': toggleStatus },
	});
	const channelInput = el('input', {
		value: 'prerelease',
		checked: false,
		closest: (selector) =>
			selector === '.ran-booster-settings__switch-row' ? switchRow : null,
		dispatchEvent: (event) => switchEvents.push(event.type),
	});
	const channelControl = el('div', {
		querySelector: (selector) => {
			if (selector === '[data-ran-booster-release-channel]') {
				return channelInput;
			}
			if (selector === '[data-ran-booster-release-channel]:checked') {
				return channelInput.checked ? channelInput : null;
			}
			return null;
		},
	});
	const clicks = [];
	const bind = (t, o, src) =>
		t.addEventListener('click', () => {
			clicks.push(src);
			t.setAttribute('aria-pressed', 'true');
			o.setAttribute('aria-pressed', 'false');
			const detail = { source: src };
			form.fire('ran-booster:package-source-changed', { detail });
		});
	bind(rBtn, bBtn, 'release_asset');
	bind(bBtn, rBtn, 'branch');

	const optA = {
		'data-release-tag': 'v1.0.0',
		'data-release-version': '1.0.0',
	};
	const opt = { value: 'gh-1', getAttribute: (k) => optA[k] ?? null };
	const qOpt = (s) => (s.endsWith('option') ? [opt] : []);
	const makeFrag = () => {
		if (options.fragment) {
			return options.fragment;
		}
		const statusHtmlEl = options.statusHtmlText
			? el('span', {
					childNodes: [
						el('span', { textContent: options.statusHtmlText }),
					],
				})
			: null;
		return el(
			'div',
			{
				querySelectorAll: qOpt,
				selectors: statusHtmlEl
					? {
							'[data-ran-booster-prospective-status-html]':
								statusHtmlEl,
						}
					: null,
			},
			options.fragmentAttrs ?? { 'data-state': 'available' }
		);
	};
	const status = el('div', { hidden: true });
	const statusHeading = el('h4');
	const statusMessage = el('span');
	const retryBtn = el('button', { hidden: true });
	const switchBranchBtn = el('button', { hidden: true });
	const sSel = {
		'[data-ran-booster-release-install]': el('button', { type: 'submit' }),
		'[data-ran-booster-release-select]': el('select'),
		'[data-ran-booster-release-channel-control]': channelControl,
		'[data-ran-booster-release-status]': status,
		'[data-ran-booster-release-status-heading]': statusHeading,
		'[data-ran-booster-release-status-message]': statusMessage,
		'[data-ran-booster-release-retry]': retryBtn,
		'[data-ran-booster-release-switch-branch]': switchBranchBtn,
	};
	const setupEl = el('div', { selectors: sSel });
	const createElement = (t) => el(t);
	const createTextNode = (text) => el('#text', { textContent: text });
	const doc = el('document', {
		readyState: 'complete',
		body: el('body'),
		querySelector: (s) =>
			({
				'#ran-booster-package-edit-form, #ran-booster-package-create-form':
					form,
				'[data-ran-booster-package-create]': form,
				'[data-ran-booster-source-choice="release_asset"]': rBtn,
				'[data-ran-booster-source-choice="branch"]': bBtn,
				'[data-ran-booster-release-setup]': setupEl,
			})[s] ?? null,
		querySelectorAll: () => [],
		createElement,
		createTextNode,
	});

	const timers = [];
	const fetches = [];
	const fetchBodies = [];
	const wp = createWpStub({ doc });
	const htmx = {
		process: NOOP,
		async ajax(_verb, url, ctx) {
			fetches.push(url);
			fetchBodies.push(ctx?.values);
			const detail = {
				xhr: { status: 200 },
				serverResponse: 'data-ran-booster-prospective-list-fragment',
				shouldSwap: true,
				isError: false,
			};
			ctx?.target?.fire?.('htmx:beforeSwap', { detail });
			if (detail.shouldSwap && ctx?.target) {
				const frag = makeFrag();
				ctx.target.querySelector = () => frag;
				ctx.target.append(frag);
			}
		},
	};
	const cfg = { ajaxUrl: `${U}/a`, adminPostUrl: `${U}/p`, type: 'plugin' };
	cfg.supportedProviders = ['gh'];
	cfg.oneShotProviders = options.oneShot ? ['gh'] : [];
	cfg.actions = {
		listCandidates: 'l',
		inspect: 'i',
		install: 'ran_booster_release_install',
	};
	cfg.nonces = {
		listCandidates: '1',
		inspect: '2',
		install: '3',
		installOneShot: options.oneShot ? { manual: 'oneshot-nonce' } : {},
	};
	const nav = el('navigation');
	const win = el('window', {
		wp,
		location: { href: `${U}/`, origin: U },
		history: { state: null, replaceState: NOOP },
		navigation: nav,
		htmx,
		CustomEvent: TestCustomEvent,
	});
	win.setTimeout = (fn) => timers.push(fn);
	win.clearTimeout = NOOP;
	win.ranBoosterReleaseManagement = cfg;
	doc.defaultView = win;
	form.ownerDocument = doc;
	function FormData() {
		this.entries = [];
	}
	Object.assign(FormData.prototype, {
		set(k, v) {
			this.entries.push([k, v]);
		},
		append(k, v) {
			this.entries.push([k, v]);
		},
		delete: NOOP,
	});
	const ctx = {
		window: win,
		document: doc,
		wp,
		URL,
		URLSearchParams,
		FormData,
		queueMicrotask,
		setTimeout: win.setTimeout,
		clearTimeout: NOOP,
	};
	ctx.CustomEvent = TestCustomEvent;
	vm.runInNewContext(
		options.withPackages ? `${pkgSrc}\n${source}` : source,
		ctx
	);

	const tick = () => new Promise((r) => setTimeout(r, 0));
	const flush = async () => {
		while (timers.length) {
			timers.shift()();
		}
		await tick();
		await tick();
	};
	const state = () =>
		[
			fetches.length,
			clicks.join(','),
			branchInput.disabled,
			bBtn.getAttribute('aria-pressed'),
			rBtn.getAttribute('aria-pressed'),
			badgeOf(bBadge),
			badgeOf(rBadge),
		].join('|');
	return {
		doc,
		win,
		nav,
		get form() {
			return form;
		},
		repoInput,
		primarySubmit,
		get htmxSubmits() {
			return htmxSubmits;
		},
		flush,
		state,
		bBtn,
		rBtn,
		rBadge,
		rDesc,
		rNote,
		rMeta,
		status,
		statusHeading,
		statusMessage,
		retryBtn,
		switchBranchBtn,
		channelInput,
		toggleStatus,
		switchEvents,
		fetchBodies,
		async lookup(repo = 'o/r') {
			repoInput.value = repo;
			form.setAttribute('data-ran-booster-repository-found', '1');
			doc.fire('ran-booster:repository-context-changed', {
				detail: { reason: 'lookup', found: true },
			});
			await flush();
		},
		async submitInstall() {
			form.fire(
				'submit',
				makeEvent({
					stopImmediatePropagation: NOOP,
					target: form,
					submitter: primarySubmit,
				})
			);
			await flush();
		},
		respondInstall(statusCode, headers = {}, failed = statusCode >= 400) {
			const xhr = mkXhr(statusCode, headers);
			const loadEvt = {
				defaultPrevented: false,
				target: form,
				detail: { elt: form, xhr },
			};
			form.fire('htmx:beforeOnLoad', loadEvt);
			doc.fire('htmx:beforeOnLoad', loadEvt);
			return () =>
				form.fire('htmx:afterRequest', {
					type: 'htmx:afterRequest',
					target: form,
					detail: { elt: form, xhr, successful: !failed, failed },
				});
		},
		beforeUnloadPrevented() {
			return win.fire('beforeunload', makeEvent()).defaultPrevented;
		},
		installSnapshot() {
			const c = primarySubmit.classList;
			return [
				c.contains('ran-booster-update-is-active'),
				c.contains('ran-booster-enhanced-mutation__submitter--busy'),
				primarySubmit.getAttribute('aria-busy'),
				primarySubmit.disabled,
				secondarySubmit.disabled,
				branchAction.disabled,
				primarySubmit.textContent,
				busyStatus.textContent,
				form.getAttribute('hx-post'),
				form.getAttribute('hx-swap'),
				form.children.some((n) => n.name === 'action'),
			].join('|');
		},
		swapForm() {
			form.isConnected = false;
			form = makeCreateForm();
			form.ownerDocument = doc;
			doc.fire('htmx:afterSwap', {
				detail: { target: { id: 'ran-booster-package-create-region' } },
			});
		},
	};
}

test('attempted create hydration keeps Branch selected until a fresh lookup', async () => {
	const env = bootCreateHydration(true);
	await env.flush();
	assert.equal(env.state(), '1||false|true|false||Available');
	const detail = { reason: 'lookup', found: true };
	env.doc.fire('ran-booster:repository-context-changed', { detail });
	await env.flush();
	assert.equal(env.state(), '2|release_asset|true|false|true||Available');
});

test('fresh create hydration without data-ran-booster-attempted auto-selects Releases', async () => {
	const env = bootCreateHydration(false);
	await env.flush();
	assert.equal(env.state(), '1|release_asset|true|false|true||Available');
});

test('failed release install restoration checks preview channel, syncs switch and badge, and keeps Branch ready while hydrating Releases', async () => {
	const env = bootCreateHydration(false, {
		releaseInstallFailed: true,
		returnReleaseChannel: 'prerelease',
	});
	await env.flush();
	assert.equal(env.channelInput.checked, true);
	assert.equal(env.toggleStatus.textContent, 'Active');
	assert.equal(
		env.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'stable'
	);
	assert.equal(
		env.toggleStatus.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent'
	);
	assert.deepEqual(env.switchEvents, ['ran-booster:ui-switch-update']);
	assert.equal(env.state(), '1||false|true|false||Available');
	assert.ok(
		env.fetchBodies[0]?.entries.some(
			([k, v]) => k === 'release_channel' && v === 'prerelease'
		)
	);
});

test('unavailable Releases check updates Releases card, hides status pane, and falls back to Branch without blocking inspection', async () => {
	const cardDescription =
		"This repository's provider plan does not include published release downloads.";
	const detailText = 'The Git provider plan does not include this feature.';
	const env = bootCreateHydration(false, {
		initialBranchPressed: 'false',
		initialReleasePressed: 'false',
		fragmentAttrs: {
			'data-state': 'unavailable',
			'data-status-heading': 'Published releases could not be checked',
			'data-card-description': cardDescription,
			'data-card-badge': 'Unavailable',
			'data-card-badge-intent': 'none',
		},
		statusHtmlText: detailText,
	});
	await env.flush();

	assert.equal(env.state(), '1|branch|false|true|false||Unavailable');
	assert.equal(env.rDesc.textContent, cardDescription);
	assert.equal(
		env.rBadge.children[0]?.getAttribute('data-ran-booster-badge-intent'),
		'none'
	);
	assert.equal(env.rBtn.getAttribute('aria-disabled'), null);
	assert.equal(env.rBtn.disabled, false);
	assert.equal(env.status.hidden, true);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'0'
	);

	// Explicitly clicking Releases reveals the detailed notice + Retry / Use branch actions.
	env.rBtn.click();
	await env.flush();

	assert.equal(
		env.state(),
		'2|branch,release_asset|true|false|true||Unavailable'
	);
	assert.equal(env.status.hidden, false);
	assert.equal(
		env.statusHeading.textContent,
		'Published releases could not be checked'
	);
	assert.equal(badgeOf(env.statusMessage), detailText);
	assert.equal(env.retryBtn.hidden, false);
	assert.equal(env.switchBranchBtn.hidden, false);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'1'
	);

	// Clicking Use branch returns selection and keyboard focus to Branch.
	env.switchBranchBtn.click();
	assert.equal(env.bBtn.getAttribute('aria-pressed'), 'true');
	assert.equal(env.rBtn.getAttribute('aria-pressed'), 'false');
	assert.equal(env.bBtn.focusCount, 1);
});

test('unavailable Releases check falls back to Branch when neither card is selected even without autoSelect', async () => {
	const env = bootCreateHydration(true, {
		initialBranchPressed: 'false',
		initialReleasePressed: 'false',
		fragmentAttrs: {
			'data-state': 'unavailable',
			'data-status-heading': 'Published releases could not be checked',
			'data-card-description':
				'Published releases could not be checked right now.',
			'data-card-badge': 'Unavailable',
			'data-card-badge-intent': 'none',
		},
	});
	await env.flush();

	assert.equal(env.state(), '1|branch|false|true|false||Unavailable');
	assert.equal(
		env.rDesc.textContent,
		'Published releases could not be checked right now.'
	);
	assert.equal(env.status.hidden, true);
});

test('unavailable Releases check keeps status visible when Releases is already selected on retry without autoSelect', async () => {
	const env = bootCreateHydration(true, {
		initialBranchPressed: 'false',
		initialReleasePressed: 'true',
		fragmentAttrs: {
			'data-state': 'unavailable',
			'data-status-heading': 'Published releases could not be checked',
			'data-card-description':
				'Published releases could not be checked right now.',
			'data-card-badge': 'Unavailable',
			'data-card-badge-intent': 'none',
		},
	});
	await env.flush();

	assert.equal(env.state(), '1||true|false|true||Unavailable');
	assert.equal(env.status.hidden, false);
	assert.equal(env.retryBtn.hidden, false);
	assert.equal(env.switchBranchBtn.hidden, false);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'1'
	);
});

const CLEAN_INSTALL = 'false|false||false|false|false|Install plugin||||false';
const BUSY_INSTALL = `true|true|true|true|true|true|Installing…|Installing…|${U}/p|none|true`;
const bootLeaveGuard = () =>
	bootCreateHydration(false, {
		withPackages: true,
		oneShot: true,
		initialRepo: '',
		repositoryFound: false,
	});

test('dirty create form Release install with 200 HX-Redirect suppresses beforeunload', async () => {
	const env = bootLeaveGuard();
	await env.lookup('owner/plugin-repo');
	assert.equal(env.beforeUnloadPrevented(), true);

	await env.submitInstall();
	assert.equal(env.htmxSubmits, 1);
	assert.equal(env.installSnapshot(), BUSY_INSTALL);

	// HTMX 2.0.10 fires htmx:beforeOnLoad synchronously before setting location.href.
	const finish = env.respondInstall(200, { 'HX-Redirect': `${U}/done` });
	assert.equal(env.beforeUnloadPrevented(), false);
	finish();
	assert.equal(env.installSnapshot(), BUSY_INSTALL);
});

test('failed Release install (5xx, no HX-Redirect, sendError) keeps beforeunload active and restores form', async () => {
	for (const kind of ['http-503', 'no-redirect', 'send-error']) {
		const env = bootLeaveGuard();
		await env.lookup('owner/plugin-repo');
		await env.submitInstall();
		if (kind === 'send-error') {
			env.form.fire('htmx:sendError', {
				type: 'htmx:sendError',
				target: env.form,
				detail: { elt: env.form, xhr: mkXhr(0) },
			});
		} else {
			const failed = kind === 'http-503';
			env.respondInstall(
				failed ? 503 : 200,
				failed ? { 'HX-Redirect': `${U}/ignored` } : {},
				failed
			)();
		}
		assert.equal(env.beforeUnloadPrevented(), true, kind);
		assert.equal(env.installSnapshot(), CLEAN_INSTALL, kind);
	}
});

test('navigateerror ignores unrelated pre-redirect aborts and restores full state after HX-Redirect', async () => {
	const env = bootLeaveGuard();
	await env.lookup('owner/plugin-repo');
	await env.submitInstall();

	// Unrelated navigateerror while install XHR is still pending must keep busy lock and outcome listeners intact.
	env.nav.fire('navigateerror', {});
	assert.equal(env.installSnapshot(), BUSY_INSTALL);
	assert.equal(env.form.listenerCount('htmx:afterRequest'), 1);
	assert.equal(env.form.listenerCount('htmx:sendError'), 1);

	env.respondInstall(200, { 'HX-Redirect': `${U}/done` })();
	assert.equal(env.beforeUnloadPrevented(), false);

	env.nav.fire('navigateerror', {});
	assert.equal(env.installSnapshot(), CLEAN_INSTALL);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'0'
	);
	assert.equal(env.beforeUnloadPrevented(), true);

	// Idempotent across repeated navigateerror and bfcache pageshow; retries cleanly.
	env.nav.fire('navigateerror', {});
	env.win.fire('pageshow', { persisted: true });
	await env.submitInstall();
	assert.equal(env.htmxSubmits, 2);
});

test('edit form 200 HX-Redirect suppresses beforeunload, pageshow resets it, and HTMX swaps avoid duplicate listeners', () => {
	const env = bootLeaveGuard();
	assert.equal(env.nav.listenerCount('navigateerror'), 2);
	env.swapForm();
	assert.equal(env.nav.listenerCount('navigateerror'), 2);

	const field = el('input', { name: 'ran_booster[branch]', value: 'main' });
	const editForm = el('form', {
		id: 'ran-booster-package-edit-form',
		elements: Object.assign([field], { namedItem: () => null }),
	});
	const btn = el('button', { type: 'submit', form: editForm });
	const nav = el('navigation');
	const doc = el('document', {
		readyState: 'complete',
		querySelector: (s) => (s.includes('edit-form') ? editForm : null),
		querySelectorAll: () => [],
	});
	const win = el('window', {
		location: { href: `${U}/` },
		navigation: nav,
		history: { state: null, replaceState: NOOP },
	});
	runAsset(pkgSrc, { doc, win, globals: { URL, queueMicrotask } });
	field.value = 'develop';
	const ask = () => win.fire('beforeunload', makeEvent()).defaultPrevented;
	assert.equal(ask(), true);
	doc.fire('htmx:beforeOnLoad', {
		detail: { elt: btn, xhr: mkXhr(200, { 'HX-Redirect': `${U}/done` }) },
	});
	assert.equal(ask(), false);
	win.fire('pageshow', { persisted: true });
	assert.equal(ask(), true);
	assert.equal(nav.listenerCount('navigateerror'), 1);
});

test('Releases card hydration keeps static companion note visible and wires aria-describedby strictly to visible elements (#2865)', async () => {
	const env = bootCreateHydration(false);
	await env.flush();

	assert.equal(env.rNote.hidden, false);
	assert.equal(
		env.rNote.textContent,
		'Installs verified release ZIPs (built assets).'
	);
	assert.equal(env.rMeta.hidden, true);
	assert.equal(env.rMeta.textContent, '');
	assert.equal(
		env.rBtn.getAttribute('aria-describedby'),
		'ran-booster-release-desc ran-booster-source-tab-release_asset-note'
	);

	// Waiting state after clearing repository also preserves the companion note and omits hidden meta.
	env.form.setAttribute('data-ran-booster-repository-found', '0');
	env.doc.fire('ran-booster:repository-context-changed', {
		detail: { reason: 'clear', found: false },
	});
	await env.flush();
	assert.equal(env.rNote.hidden, false);
	assert.equal(
		env.rNote.textContent,
		'Installs verified release ZIPs (built assets).'
	);
	assert.equal(env.rMeta.hidden, true);
	assert.equal(
		env.rBtn.getAttribute('aria-describedby'),
		'ran-booster-release-desc ran-booster-source-tab-release_asset-note'
	);
});
