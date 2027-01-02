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
const U = 'https://example.test';
const NOOP = () => {};

function bootCreate(attempted, options = {}) {
	const rDesc = el('small', {
		id: 'ran-booster-source-tab-release_asset-description',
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
	const rBadge = el('span', {
		id: 'ran-booster-source-tab-release_asset-badge',
		hidden: true,
	});
	const rCard = el('div', {
		selectors: {
			'[data-ran-booster-source-description]': rDesc,
			'[data-ran-booster-source-note]': rNote,
			'[data-ran-booster-source-meta]': rMeta,
			'[data-ran-booster-source-badge]': rBadge,
		},
	});
	const rBtn = el(
		'button',
		{ closest: () => rCard },
		{
			'aria-pressed': options.initialReleasePressed ?? 'false',
			'aria-describedby':
				'ran-booster-source-tab-release_asset-description ran-booster-source-tab-release_asset-note',
		}
	);
	const bBtn = el(
		'button',
		{},
		{ 'aria-pressed': options.initialBranchPressed ?? 'true' }
	);
	const fields = [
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
	].map(([t, name, type, value]) => el(t, { name, type, value }));
	const [providerInput, repoInput, branchInput, policyInput] = fields;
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
	const fSel = {
		'.ran-booster-provider-input': providerInput,
		'[name="ran_booster[repository]"]': repoInput,
		'[name="ran_booster[branch]"]': branchInput,
		'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]':
			policyInput,
		'[data-ran-booster-branch-install-actions]': installActions,
		'[data-ran-booster-submit-busy-status]': busyStatus,
	};
	const makeForm = () =>
		el(
			'form',
			{
				id: 'ran-booster-package-create-form',
				elements: Object.assign([...fields], {
					namedItem: (n) => fields.find((f) => f.name === n) ?? null,
				}),
				selectors: fSel,
				dispatchEvent: NOOP,
			},
			fAttrs
		);
	let form = makeForm();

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
		closest: (sel) =>
			sel === '.ran-booster-settings__switch-row' ? switchRow : null,
		dispatchEvent: (ev) => switchEvents.push(ev.type),
	});

	const clicks = [];
	const bind = (t, o, src) =>
		t.addEventListener('click', () => {
			clicks.push(src);
			t.setAttribute('aria-pressed', 'true');
			o.setAttribute('aria-pressed', 'false');
			form.fire('ran-booster:package-source-changed', {
				detail: { source: src },
			});
		});
	bind(rBtn, bBtn, 'release_asset');
	bind(bBtn, rBtn, 'branch');

	const opt = el(
		'option',
		{ value: 'gh-1' },
		{ 'data-release-tag': 'v1.0.0', 'data-release-version': '1.0.0' }
	);
	let relSelect = el('select', { value: '', options: [], children: [] });
	const candidatesEl = el('div', { hidden: true });
	const statusEl = el('div', { hidden: true });
	let listFrag = null;
	const setupEl = el('div', {
		querySelector: (s) => {
			if (s === '[data-ran-booster-release-candidates]') {
				return candidatesEl;
			}
			if (s === '[data-ran-booster-prospective-list-fragment]') {
				return listFrag;
			}
			if (s === '[data-ran-booster-release-select]') {
				return relSelect;
			}
			if (s === '[data-ran-booster-release-status]') {
				return statusEl;
			}
			if (s === '[data-ran-booster-release-channel]') {
				return channelInput;
			}
			if (s === '[data-ran-booster-release-channel]:checked') {
				return channelInput.checked ? channelInput : null;
			}
			return null;
		},
	});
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
		createElement: (t) => el(t),
		createTextNode: (text) => el('#text', { textContent: text }),
	});

	const timers = [];
	const fetches = [];
	const installPosts = [];
	const wp = createWpStub({ doc });
	const listState = options.listState ?? 'available';
	const htmx = {
		process: NOOP,
		async ajax(_verb, url, ctx) {
			if (ctx?.values?.action === 'ran_booster_release_install') {
				installPosts.push(ctx.values);
				return;
			}
			fetches.push(ctx?.values);
			const detail = {
				xhr: { status: 200 },
				serverResponse: 'data-ran-booster-prospective-list-fragment',
				shouldSwap: true,
				isError: false,
			};
			ctx?.target?.fire?.('htmx:beforeSwap', { detail });
			if (detail.shouldSwap) {
				listFrag = el('div', {}, { 'data-state': listState });
				rMeta.textContent = '';
				rMeta.hidden = true;
				if (listState === 'available') {
					relSelect = el('select', {
						value: 'gh-1',
						options: [opt],
						selectedOptions: [opt],
					});
					rBadge.hidden = false;
					rBadge.textContent = 'Available';
				} else {
					relSelect = el('select', { value: '', options: [] });
					rBadge.hidden = false;
					rBadge.textContent =
						listState === 'no_releases'
							? 'No releases'
							: 'Unavailable';
					statusEl.hidden = ctx?.values?.release_selected !== '1';
				}
			}
		},
	};
	const nav = el('navigation');
	const win = el('window', {
		wp,
		location: { href: `${U}/`, origin: U },
		history: { state: null, replaceState: NOOP },
		navigation: nav,
		htmx,
		CustomEvent: TestCustomEvent,
		setTimeout: (fn) => timers.push(fn),
		clearTimeout: NOOP,
		ranBoosterReleaseManagement: {
			ajaxUrl: `${U}/a`,
			adminPostUrl: `${U}/p`,
			type: 'plugin',
			supportedProviders: ['gh'],
			oneShotProviders: options.oneShot ? ['gh'] : [],
			actions: {
				listCandidates: 'l',
				inspect: 'i',
				install: 'ran_booster_release_install',
			},
			nonces: {
				listCandidates: '1',
				inspect: '2',
				install: '3',
				installOneShot: options.oneShot
					? { manual: 'oneshot-nonce' }
					: {},
			},
		},
	});
	doc.defaultView = win;
	form.ownerDocument = doc;
	function FormData() {
		this.entries = fields.map((f) => [f.name, f.value]);
	}
	Object.assign(FormData.prototype, {
		delete(k) {
			this.entries = this.entries.filter(([name]) => name !== k);
		},
	});
	vm.runInNewContext(options.withPackages ? `${pkgSrc}\n${source}` : source, {
		window: win,
		document: doc,
		wp,
		URL,
		URLSearchParams,
		FormData,
		queueMicrotask,
		setTimeout: win.setTimeout,
		clearTimeout: NOOP,
		CustomEvent: TestCustomEvent,
	});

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
			rBadge.textContent,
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
		rBtn,
		bBtn,
		rNote,
		rMeta,
		statusEl,
		channelInput,
		toggleStatus,
		switchEvents,
		fetches,
		installPosts,
		flush,
		state,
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
			const ev = {
				defaultPrevented: false,
				target: form,
				detail: { elt: form, xhr },
			};
			form.fire('htmx:beforeOnLoad', ev);
			doc.fire('htmx:beforeOnLoad', ev);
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
		busySnapshot() {
			return [
				primarySubmit.getAttribute('aria-busy'),
				primarySubmit.disabled,
				secondarySubmit.disabled,
				primarySubmit.textContent,
				busyStatus.textContent,
			].join('|');
		},
		swapForm() {
			form.isConnected = false;
			form = makeForm();
			form.ownerDocument = doc;
			doc.fire('htmx:afterSwap', {
				detail: { target: { id: 'ran-booster-package-create-region' } },
			});
		},
	};
}

test('attempted create hydration keeps Branch selected until fresh lookup; fresh create auto-selects Releases', async () => {
	const attempted = bootCreate(true);
	await attempted.flush();
	assert.equal(attempted.state(), '1||false|true|false|Available');
	attempted.doc.fire('ran-booster:repository-context-changed', {
		detail: { reason: 'lookup', found: true },
	});
	await attempted.flush();
	assert.equal(
		attempted.state(),
		'2|release_asset|true|false|true|Available'
	);

	const fresh = bootCreate(false);
	await fresh.flush();
	assert.equal(fresh.state(), '1|release_asset|true|false|true|Available');
});

test('failed release install restoration syncs preview switch and badge while hydrating Releases', async () => {
	const env = bootCreate(false, {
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
	assert.deepEqual(env.switchEvents, ['ran-booster:ui-switch-update']);
	assert.equal(env.state(), '1||false|true|false|Available');
	assert.equal(env.fetches[0]?.release_channel, 'prerelease');
});

test('unavailable Releases falls back to Branch and reveals status when Releases is clicked', async () => {
	const env = bootCreate(false, {
		listState: 'unavailable',
		initialBranchPressed: 'false',
		initialReleasePressed: 'false',
	});
	await env.flush();
	assert.equal(env.state(), '1|branch|false|true|false|Unavailable');
	assert.equal(env.statusEl.hidden, true);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'0'
	);

	env.rBtn.click();
	await env.flush();
	assert.equal(
		env.state(),
		'2|branch,release_asset|true|false|true|Unavailable'
	);
	assert.equal(env.statusEl.hidden, false);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'1'
	);
});

const bootLeave = () =>
	bootCreate(false, {
		withPackages: true,
		oneShot: true,
		initialRepo: '',
		repositoryFound: false,
	});

test('Release install 200 HX-Redirect suppresses beforeunload; failures keep it active and restore busy state', async () => {
	const env = bootLeave();
	await env.lookup('owner/plugin-repo');
	assert.equal(env.beforeUnloadPrevented(), true);

	await env.submitInstall();
	assert.equal(env.installPosts.length, 1);
	assert.equal(env.installPosts[0]['ran_booster[branch]'], undefined);
	assert.equal(env.busySnapshot(), 'true|true|true|Installing…|Installing…');

	const finish = env.respondInstall(200, { 'HX-Redirect': `${U}/done` });
	assert.equal(env.beforeUnloadPrevented(), false);
	finish();
	assert.equal(env.busySnapshot(), 'true|true|true|Installing…|Installing…');

	for (const kind of ['http-503', 'no-redirect', 'send-error']) {
		const f = bootLeave();
		await f.lookup('owner/plugin-repo');
		await f.submitInstall();
		if (kind === 'send-error') {
			f.form.fire('htmx:sendError', {
				type: 'htmx:sendError',
				target: f.form,
				detail: { elt: f.form, xhr: mkXhr(0) },
			});
		} else {
			const bad = kind === 'http-503';
			f.respondInstall(
				bad ? 503 : 200,
				bad ? { 'HX-Redirect': `${U}/ignored` } : {},
				bad
			)();
		}
		assert.equal(f.beforeUnloadPrevented(), true, kind);
		assert.equal(f.busySnapshot(), '|false|false|Install plugin|', kind);
	}
});

test('portal form with data-ran-booster-suppresses-leave-guard suppresses beforeunload on 200 HX-Redirect (#2868, #2870)', async () => {
	const env = bootLeave();
	await env.lookup('owner/plugin-repo');
	assert.equal(env.beforeUnloadPrevented(), true);

	const portalForm = el(
		'form',
		{},
		{ 'data-ran-booster-suppresses-leave-guard': '' }
	);
	env.doc.fire('htmx:beforeOnLoad', {
		defaultPrevented: false,
		target: portalForm,
		detail: {
			elt: portalForm,
			xhr: mkXhr(200, { 'HX-Redirect': `${U}/connected` }),
		},
	});
	assert.equal(env.beforeUnloadPrevented(), false);

	env.nav.fire('navigateerror', {});
	assert.equal(env.beforeUnloadPrevented(), true);
});

test('navigateerror ignores pre-redirect aborts, restores after HX-Redirect, and HTMX swaps avoid duplicate listeners', async () => {
	const env = bootLeave();
	assert.equal(env.nav.listenerCount('navigateerror'), 2);
	env.swapForm();
	assert.equal(env.nav.listenerCount('navigateerror'), 2);

	const run = bootLeave();
	await run.lookup('owner/plugin-repo');
	await run.submitInstall();
	run.nav.fire('navigateerror', {});
	assert.equal(run.busySnapshot(), 'true|true|true|Installing…|Installing…');

	run.respondInstall(200, { 'HX-Redirect': `${U}/done` })();
	assert.equal(run.beforeUnloadPrevented(), false);
	run.nav.fire('navigateerror', {});
	assert.equal(run.busySnapshot(), '|false|false|Install plugin|');
	assert.equal(run.beforeUnloadPrevented(), true);

	run.win.fire('pageshow', { persisted: true });
	await run.submitInstall();
	assert.equal(run.installPosts.length, 2);
});

test('Releases card preserves static companion note and wires aria-describedby strictly to visible elements (#2865)', async () => {
	const env = bootCreate(false);
	await env.flush();
	assert.equal(env.rNote.hidden, false);
	assert.equal(env.rMeta.hidden, true);
	assert.equal(
		env.rBtn.getAttribute('aria-describedby'),
		'ran-booster-source-tab-release_asset-description ran-booster-source-tab-release_asset-note'
	);

	env.form.setAttribute('data-ran-booster-repository-found', '0');
	env.doc.fire('ran-booster:repository-context-changed', {
		detail: { reason: 'clear', found: false },
	});
	await env.flush();
	assert.equal(env.rNote.hidden, false);
	assert.equal(env.rMeta.hidden, true);
	assert.equal(
		env.rBtn.getAttribute('aria-describedby'),
		'ran-booster-source-tab-release_asset-description ran-booster-source-tab-release_asset-note'
	);
});

test('edit form 200 HX-Redirect suppresses beforeunload and pageshow resets it', () => {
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
