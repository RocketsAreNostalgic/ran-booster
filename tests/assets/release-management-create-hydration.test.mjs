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

function bootCreate(attempted, opts = {}) {
	const rDesc = el('small', {
		textContent: 'Install published release ZIPs.',
	});
	const rMeta = el('span', { hidden: true, textContent: '' });
	const rBadge = el('span', { hidden: true });
	const rCard = el('div', {
		selectors: {
			'[data-ran-booster-source-description]': rDesc,
			'[data-ran-booster-source-meta]': rMeta,
			'[data-ran-booster-source-badge]': rBadge,
		},
	});
	const rRadio = el(
		'input',
		{ type: 'radio', checked: false, closest: () => rCard },
		{ 'data-ran-booster-source-choice': 'release_asset' }
	);
	const bRadio = el(
		'input',
		{ type: 'radio', checked: true },
		{ 'data-ran-booster-source-choice': 'branch' }
	);
	const fields = [
		['select', 'ran_booster[provider]', 'select-one', 'gh'],
		['input', 'ran_booster[repository]', 'text', opts.initialRepo ?? 'o/r'],
		['input', 'ran_booster[branch]', 'text', 'b'.repeat(220)],
		['select', 'ran_booster[deployment_policy]', 'select-one', 'manual'],
		['input', 'ran_booster[action]', 'hidden', 'install-plugin'],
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
	if (opts.repositoryFound !== false) {
		fAttrs['data-ran-booster-repository-found'] = '1';
	}
	if (attempted) {
		fAttrs['data-ran-booster-attempted'] = '';
	}
	if (opts.releaseInstallFailed) {
		fAttrs['data-ran-booster-release-install-failed'] = '1';
	}
	if (opts.returnReleaseChannel) {
		fAttrs['data-ran-booster-return-release-channel'] =
			opts.returnReleaseChannel;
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
				querySelectorAll: (s) => {
					const m = /^\[name="(.+)"\]$/.exec(s);
					return m ? fields.filter((f) => f.name === m[1]) : [];
				},
				dispatchEvent: NOOP,
			},
			fAttrs
		);
	let form = makeForm();
	const switchEvents = [];
	const toggleStatus = el(
		'span',
		{ textContent: 'Inactive' },
		{ 'data-ran-booster-badge-intent': 'draft' }
	);
	const switchRow = el('div', {
		selectors: { '[data-ran-booster-toggle-status]': toggleStatus },
	});
	const channelInput = el('input', {
		value: 'prerelease',
		checked: false,
		closest: (s) =>
			s === '.ran-booster-settings__switch-row' ? switchRow : null,
		dispatchEvent: (ev) => switchEvents.push(ev.type),
	});
	const clicks = [];
	for (const [t, o, src] of [
		[rRadio, bRadio, 'release_asset'],
		[bRadio, rRadio, 'branch'],
	]) {
		t.addEventListener('click', () => {
			clicks.push(src);
			t.checked = true;
			o.checked = false;
			form.fire('ran-booster:package-source-changed', {
				detail: { source: src },
			});
		});
	}
	const opt = el(
		'option',
		{ value: 'gh-1' },
		{ 'data-release-tag': 'v1.0.0', 'data-release-version': '1.0.0' }
	);
	let relSelect = el('select', { value: '', options: [], children: [] });
	const candidatesEl = el('div', { hidden: true });
	const statusInner = el('div', { hidden: true });
	let listFrag = null;
	const setupEl = el('div', {
		querySelector: (s) =>
			({
				'[data-ran-booster-release-candidates]': candidatesEl,
				'[data-ran-booster-prospective-list-fragment]': listFrag,
				'[data-ran-booster-release-select]': relSelect,
				'[data-ran-booster-release-status-inner]': statusInner,
				'[data-ran-booster-release-channel]': channelInput,
				'[data-ran-booster-release-channel]:checked':
					channelInput.checked ? channelInput : null,
			})[s] ?? null,
	});
	const dialogHost = el('div', { append: NOOP });
	const doc = el('document', {
		readyState: 'complete',
		body: el('body', { append: NOOP }),
		querySelector: (s) =>
			({
				'#ran-booster-package-edit-form, #ran-booster-package-create-form':
					form,
				'[data-ran-booster-package-create]': form,
				'[data-ran-booster-source-choice="release_asset"]': rRadio,
				'[data-ran-booster-source-choice="branch"]': bRadio,
				'[data-ran-booster-release-setup]': setupEl,
				'[data-ran-booster-connect-release-dialog-host]': dialogHost,
			})[s] ?? null,
		querySelectorAll: () => [],
		createElement: (t) => el(t, { remove: NOOP }),
		createTextNode: (text) => el('#text', { textContent: text }),
	});

	const timers = [];
	const fetches = [];
	const installPosts = [];
	let lastInstallSource = null;
	const wp = createWpStub({ doc });
	const htmx = {
		process: NOOP,
		trigger(target, eventName) {
			if (eventName !== 'ran-booster:prospective-discover') {
				return;
			}
			const params = {};
			target.fire('htmx:configRequest', {
				target,
				detail: { elt: target, parameters: params, path: `${U}/a` },
			});
			fetches.push(params);
			const xhr = mkXhr(200);
			target.fire('htmx:beforeRequest', {
				target,
				detail: { elt: target, xhr },
			});
			const swapDetail = {
				xhr,
				serverResponse: 'data-ran-booster-prospective-list-fragment',
				shouldSwap: true,
				isError: false,
			};
			target.fire('htmx:beforeSwap', { target, detail: swapDetail });
			if (swapDetail.shouldSwap) {
				listFrag = el('div', {}, { 'data-state': 'available' });
				rMeta.hidden = true;
				relSelect = el('select', {
					value: 'gh-1',
					options: [opt],
					selectedOptions: [opt],
				});
				rBadge.hidden = false;
				rBadge.textContent = 'Available';
			}
			target.fire('htmx:afterOnLoad', {
				type: 'htmx:afterOnLoad',
				target,
				detail: { elt: target, xhr },
			});
		},
		async ajax(_verb, _url, ctx) {
			if (ctx?.values?.action === 'ran_booster_release_install') {
				lastInstallSource = ctx.source;
				installPosts.push(ctx.values);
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
			oneShotProviders: opts.oneShot ? ['gh'] : [],
			actions: {
				listCandidates: 'l',
				inspect: 'i',
				install: 'ran_booster_release_install',
			},
			nonces: {
				listCandidates: '1',
				inspect: '2',
				install: '3',
				installOneShot: opts.oneShot ? { manual: 'oneshot-nonce' } : {},
			},
		},
	});
	doc.defaultView = win;
	form.ownerDocument = doc;
	vm.runInNewContext(opts.withPackages ? `${pkgSrc}\n${source}` : source, {
		window: win,
		document: doc,
		wp,
		URL,
		URLSearchParams,
		queueMicrotask,
		setTimeout: win.setTimeout,
		clearTimeout: NOOP,
		CustomEvent: TestCustomEvent,
	});
	const flush = async () => {
		while (timers.length) {
			timers.shift()();
		}
		await new Promise((r) => setTimeout(r, 0));
		await new Promise((r) => setTimeout(r, 0));
	};
	return {
		doc,
		win,
		nav,
		get form() {
			return form;
		},
		repoInput,
		bRadio,
		channelInput,
		toggleStatus,
		switchEvents,
		fetches,
		installPosts,
		get installSource() {
			return lastInstallSource;
		},
		flush,
		state: () =>
			[
				fetches.length,
				clicks.join(','),
				branchInput.disabled,
				bRadio.checked,
				rRadio.checked,
				rBadge.textContent,
			].join('|'),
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
			const src = lastInstallSource;
			const xhr = mkXhr(statusCode, headers);
			const ev = {
				defaultPrevented: false,
				target: src,
				detail: { elt: src, xhr },
			};
			src.fire('htmx:beforeOnLoad', ev);
			doc.fire('htmx:beforeOnLoad', ev);
			return () =>
				src.fire('htmx:afterRequest', {
					type: 'htmx:afterRequest',
					target: src,
					detail: { elt: src, xhr, successful: !failed, failed },
				});
		},
		beforeUnloadPrevented: () =>
			win.fire('beforeunload', makeEvent()).defaultPrevented,
		busySnapshot: () =>
			[
				primarySubmit.getAttribute('aria-busy'),
				primarySubmit.disabled,
				secondarySubmit.disabled,
				primarySubmit.textContent,
				busyStatus.textContent,
			].join('|'),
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

test('attempted create keeps Branch until lookup; fresh create auto-selects Releases and excludes parent action/branch', async () => {
	const attempted = bootCreate(true);
	await attempted.flush();
	assert.equal(attempted.state(), '1||false|true|false|Available');
	assert.equal(attempted.fetches[0]['ran_booster[action]'], undefined);
	assert.equal(attempted.fetches[0]['ran_booster[branch]'], undefined);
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
	assert.deepEqual(env.switchEvents, ['ran-booster:ui-switch-update']);
	assert.equal(env.state(), '1||false|true|false|Available');
	assert.equal(env.fetches[0]?.release_channel, 'prerelease');
});

const bootLeave = () =>
	bootCreate(false, {
		withPackages: true,
		oneShot: true,
		initialRepo: '',
		repositoryFound: false,
	});

test('Release install 200 HX-Redirect suppresses beforeunload, preserves mid-install lock on Branch switch, and recovers on failure', async () => {
	const env = bootLeave();
	await env.lookup('owner/plugin-repo');
	assert.equal(env.beforeUnloadPrevented(), true);
	await env.submitInstall();
	assert.equal(env.installPosts.length, 1);
	assert.equal(env.installPosts[0]['ran_booster[action]'], undefined);
	assert.equal(env.installPosts[0]['ran_booster[branch]'], undefined);
	assert.equal(env.busySnapshot(), 'true|true|true|Installing…|Installing…');

	env.bRadio.click();
	assert.equal(env.busySnapshot(), 'true|true|true|Installing…|Installing…');
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-in-flight'),
		'1'
	);

	const finish = env.respondInstall(200, { 'HX-Redirect': `${U}/done` });
	assert.equal(env.beforeUnloadPrevented(), false);
	finish();

	for (const kind of ['http-503', 'no-redirect', 'send-error']) {
		const f = bootLeave();
		await f.lookup('owner/plugin-repo');
		await f.submitInstall();
		if (kind === 'send-error') {
			f.installSource.fire('htmx:sendError', {
				type: 'htmx:sendError',
				target: f.installSource,
				detail: { elt: f.installSource, xhr: mkXhr(0) },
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

test('portal form leave-guard suppression, navigateerror/pageshow recovery, swap dedupe, and edit form redirect (#2868, #2870)', async () => {
	const env = bootLeave();
	assert.equal(env.nav.listenerCount('navigateerror'), 2);
	env.swapForm();
	assert.equal(env.nav.listenerCount('navigateerror'), 2);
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

	await env.submitInstall();
	env.respondInstall(200, { 'HX-Redirect': `${U}/done` })();
	assert.equal(env.beforeUnloadPrevented(), false);
	env.nav.fire('navigateerror', {});
	assert.equal(env.busySnapshot(), '|false|false|Install plugin|');
	assert.equal(env.beforeUnloadPrevented(), true);

	env.win.fire('pageshow', { persisted: true });
	await env.submitInstall();
	assert.equal(env.installPosts.length, 2);

	const field = el('input', { name: 'ran_booster[branch]', value: 'main' });
	const editForm = el('form', {
		id: 'ran-booster-package-edit-form',
		elements: Object.assign([field], { namedItem: () => null }),
	});
	const btn = el('button', { type: 'submit', form: editForm });
	const doc = el('document', {
		readyState: 'complete',
		querySelector: (s) => (s.includes('edit-form') ? editForm : null),
		querySelectorAll: () => [],
	});
	const win = el('window', {
		location: { href: `${U}/` },
		navigation: el('navigation'),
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
});
