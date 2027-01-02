// Unit contracts for 0ms local repository filtering, form-associated controls,
// context events, and credential-return session/URL handling in ran-booster-repository-picker.js.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	FakeElement,
	loadFunction,
	readAsset,
	runAsset,
	sprintf,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const $ = (root, sel) => root?.querySelector?.(sel) || null;
const attr = (el, name) => el?.getAttribute?.(name) || '';
const findFormControl = loadFunction(source, 'findFormControl');
const repositoryResultStatus = loadFunction(source, 'repositoryResultStatus', {
	_n: (s, p, n) => (n === 1 ? s : p),
	sprintf,
});
const normalizeInstallReturnState = loadFunction(
	source,
	'normalizeInstallReturnState',
	{
		CREATE_PAGES: [
			'ran-booster-plugins-create',
			'ran-booster-themes-create',
		],
	}
);
const cleanCredentialReturnUrl = loadFunction(
	source,
	'cleanCredentialReturnUrl',
	{ URL }
);

test('findFormControl resolves form-associated controls outside the form subtree', () => {
	const outside = {
		matches: (sel) => sel === '.ran-booster-branch-input',
	};
	const inside = {
		matches: (sel) => sel === '.ran-booster-repository-input',
	};
	const form = {
		elements: [inside, outside],
		querySelector: (sel) => (inside.matches(sel) ? inside : null),
	};
	assert.equal(
		findFormControl(form, '.ran-booster-repository-input'),
		inside
	);
	assert.equal(findFormControl(form, '.ran-booster-branch-input'), outside);
	assert.equal(findFormControl(form, '.missing'), null);
	assert.equal(findFormControl(null, '.ran-booster-branch-input'), null);
});

test('filterRenderedRepositories filters rows locally in 0ms, preserves partial warnings, and announces politely', () => {
	const spoken = [];
	const filter = loadFunction(source, 'filterRenderedRepositories', {
		$,
		__: (t) => t,
		repositoryResultStatus,
		window: {
			ranBoosterAnnounce: (msg, pol) => spoken.push({ msg, pol }),
		},
	});
	const row = (filterText, label) =>
		Object.assign(new FakeElement('button'), {
			className: 'ran-booster-repository-picker__repository',
			dataset: { ranBoosterRepoFilterText: filterText },
			textContent: label,
		});
	const rows = [
		row('acme/alpha-plugin alpha', 'acme/alpha-plugin'),
		row('acme/beta-theme beta', 'acme/beta-theme'),
	];
	let emptyEl = null;
	const list = {
		ownerDocument: {
			createElement: (tag) => {
				const el = new FakeElement(tag);
				return el;
			},
		},
		querySelectorAll: () => rows,
		querySelector: () => emptyEl,
		appendChild(el) {
			emptyEl = el;
		},
	};
	const status = { textContent: '' };

	filter(list, status, 'Partial warning.', 'alpha');
	assert.equal(rows[0].hidden, false);
	assert.equal(rows[1].hidden, true);
	assert.equal(status.textContent, '1 repository. Partial warning.');
	assert.deepEqual(spoken.at(-1), {
		msg: '1 repository. Partial warning.',
		pol: 'polite',
	});

	filter(list, status, '', 'main');
	assert.equal(rows[0].hidden, true);
	assert.equal(rows[1].hidden, true);
	assert.equal(emptyEl.hidden, false);
	assert.equal(status.textContent, '0 repositories');
	assert.deepEqual(spoken.at(-1), {
		msg: 'No repositories were found for that filter.',
		pol: 'polite',
	});

	filter(list, status, '', '');
	assert.equal(rows[0].hidden, false);
	assert.equal(rows[1].hidden, false);
	assert.equal(emptyEl.hidden, true);
	assert.equal(status.textContent, '2 repositories');
});

test('dispatchRepositoryContextChanged includes reason, found state, and optional repository payload', () => {
	const dispatched = [];
	const attributes = new Map([['data-ran-booster-repository-found', '1']]);
	const form = {
		getAttribute: (name) => attributes.get(name) ?? null,
		dispatchEvent: (event) => dispatched.push(event),
	};
	const dispatch = loadFunction(source, 'dispatchRepositoryContextChanged', {
		attr,
		window: { CustomEvent: TestCustomEvent },
	});

	dispatch(form, 'lookup', {
		found: true,
		repository: { locator: 'acme/widget', default_branch: 'main' },
	});
	assert.equal(dispatched[0].type, 'ran-booster:repository-context-changed');
	assert.deepEqual(dispatched[0].detail, {
		reason: 'lookup',
		found: true,
		repository: { locator: 'acme/widget', default_branch: 'main' },
	});

	attributes.set('data-ran-booster-repository-found', '0');
	dispatch(form, 'repository');
	assert.deepEqual(dispatched[1].detail, {
		reason: 'repository',
		found: false,
		repository: null,
	});
});

test('credential-return normalization and URL cleanup preserve release-failure redirects', () => {
	assert.equal(
		normalizeInstallReturnState({ version: 1, page: 'other' }),
		null
	);
	assert.deepEqual(
		normalizeInstallReturnState({
			version: 1,
			page: 'ran-booster-plugins-create',
			provider: 'gh',
			repository: 'acme/plugin',
			credentialId: 'cred_1',
			branch: 'main',
			subdirectory: 'packages/app',
			deploymentPolicy: 'automatic',
			focusField: 'credential',
			retryLookup: true,
		}),
		{
			version: 1,
			page: 'ran-booster-plugins-create',
			provider: 'gh',
			repository: 'acme/plugin',
			credentialId: 'cred_1',
			branch: 'main',
			subdirectory: 'packages/app',
			deploymentPolicy: 'automatic',
			focusField: 'credential',
			retryLookup: true,
		}
	);

	const runClean = (href) => {
		const replaced = [];
		cleanCredentialReturnUrl({
			location: { href },
			history: {
				state: null,
				replaceState: (_s, _t, next) => replaced.push(next),
			},
		});
		return replaced;
	};
	assert.deepEqual(
		runClean(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&provider=gh&return_repository=owner%2Fexample&ran_booster_release_result=release_unavailable&ran_booster_release_success=0'
		),
		[]
	);
	assert.deepEqual(
		runClean(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&credential_saved=cred_1&return_repository=owner%2Fexample'
		),
		[
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
		]
	);
});

function createPickerHarness({
	savedLastProvider = '',
	initialProvider = 'gh',
	settling = false,
} = {}) {
	const spoken = [];
	const triggers = [];
	const processed = [];
	const notices = [];
	const store = new Map();
	if (savedLastProvider) {
		store.set(
			'ran-booster-repository-picker',
			JSON.stringify({ version: 3, lastProvider: savedLastProvider })
		);
	}
	const settlingHost = settling
		? Object.assign(new FakeElement('div'), { id: 'wpbody-content' })
		: null;
	const form = Object.assign(
		new FakeElement(
			'form',
			{},
			{
				'data-ran-booster-package-create': '1',
				'data-ran-booster-repository-found': '0',
			}
		),
		{ isConnected: true }
	);
	const prov = Object.assign(new FakeElement('select'), {
		form,
		value: initialProvider,
		options: [{ value: 'gh' }, { value: 'bb' }, { value: 'bad' }],
		closest: (sel) => (sel.includes('htmx-settling') ? settlingHost : null),
	});
	const cred = Object.assign(new FakeElement('select'), {
		form,
		value: 'cred_old',
		options: [{ value: '' }, { value: 'cred_old' }],
		matches: (sel) => sel === '.ran-booster-credential-input',
	});
	const repo = Object.assign(new FakeElement('input'), {
		form,
		value: 'acme/widget',
		readOnly: false,
	});
	const subdir = Object.assign(new FakeElement('input'), {
		form,
		value: 'packages/sub',
	});
	const branch = Object.assign(new FakeElement('input'), {
		form,
		value: '',
	});
	const primary = Object.assign(new FakeElement('button'), {
		disabled: false,
		hidden: false,
	});
	const connectWrap = new FakeElement(
		'div',
		{},
		{
			'data-ran-booster-connect-type': 'plugin',
			'data-ran-booster-connect-managed': JSON.stringify([
				{
					provider: 'gh',
					repository_id: '42',
					subdirectory: 'packages/sub',
					name: 'Managed',
					url: 'admin.php?page=ran-booster-plugins&package=m',
				},
			]),
		}
	);
	const connectSelect = Object.assign(new FakeElement('select'), {
		value: '',
		selectedOptions: [{ value: '', getAttribute: () => '' }],
		querySelectorAll: () => [],
	});
	const btn = Object.assign(
		new FakeElement(
			'button',
			{},
			{
				'data-package-type': 'plugin',
				'data-ran-booster-browse-available': '1',
			}
		),
		{
			form,
			closest: (sel) =>
				sel.includes('htmx-settling') ? settlingHost : null,
		}
	);
	const repoErr = Object.assign(new FakeElement('p'), {
		id: 'ran-booster-repository-name-error',
		hidden: true,
	});
	const credErr = Object.assign(new FakeElement('p'), {
		id: 'ran-booster-credential-id-error',
		hidden: true,
	});
	const status = Object.assign(new FakeElement('div'), {
		id: 'ran-booster-repository-lookup-status',
		hidden: true,
	});
	const panel = Object.assign(new FakeElement('div'), { hidden: true });
	const panelStatus = new FakeElement('p');
	const search = Object.assign(new FakeElement('input'), { disabled: true });
	const close = Object.assign(new FakeElement('button'), { hidden: true });
	const list = new FakeElement('div');
	const bySel = {
		'.ran-booster-provider-input': prov,
		'.ran-booster-repository-input': repo,
		'.ran-booster-credential-input': cred,
		'.ran-booster-branch-input': branch,
		'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]':
			subdir,
		'[data-ran-booster-repository-lookup]': btn,
		'.ran-booster-open-repository-picker': btn,
		'[data-ran-booster-field-error="repository"]': repoErr,
		'[data-ran-booster-field-error="credential"]': credErr,
		'[data-ran-booster-repository-lookup-status]': status,
		'[data-ran-booster-repository-picker-panel]': panel,
		'.ran-booster-repository-picker__status': panelStatus,
		'.ran-booster-repository-picker__search': search,
		'.ran-booster-repository-picker__close': close,
		'.ran-booster-repository-picker__list': list,
		'[data-ran-booster-connect]': connectWrap,
		'[data-ran-booster-connect-select]': connectSelect,
		'[data-ran-booster-install-submit="primary"]': primary,
	};
	form.querySelector = (sel) => bySel[sel] ?? null;
	form.querySelectorAll = () => [];
	form.elements = [prov, cred, repo, subdir, branch, btn];

	const doc = Object.assign(new FakeElement('document'), {
		readyState: 'complete',
		createElement: (tag) => new FakeElement(tag),
		querySelectorAll: (sel) => {
			if (sel === '.ran-booster-provider-input') {
				return [prov];
			}
			if (sel === '[data-ran-booster-repository-lookup]') {
				return [btn];
			}
			return [];
		},
		querySelector: () => null,
	});
	form.ownerDocument = doc;
	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
		},
		history: { state: null, replaceState() {} },
		CustomEvent: TestCustomEvent,
		sessionStorage: {
			getItem: (k) => store.get(k) ?? null,
			setItem: (k, v) => store.set(k, v),
			removeItem: (k) => store.delete(k),
		},
		ranBoosterRepoPicker: {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'ran_booster_list_repositories',
			nonce: 'nonce-123',
			defaultProvider: 'gh',
			providers: [
				{ code: 'gh', available: true, browse: true, webhooks: true },
				{ code: 'bb', available: true, browse: true, webhooks: false },
			],
		},
		ranBoosterAnnounce: (msg, pol) => spoken.push({ msg, pol }),
		ranBoosterNotice: {
			create: (intent, opts) => {
				const host = new FakeElement('div');
				const content = new FakeElement('div');
				notices.push({ intent, opts, host, content });
				return { host, content };
			},
		},
		htmx: {
			process: (el) => processed.push(el),
			trigger: (el, name) => triggers.push({ el, name }),
		},
	};
	runAsset(source, {
		doc,
		win,
		globals: { URL, Event, AbortController, setTimeout },
	});
	const fireConfig = (el) => {
		const ev = {
			defaultPrevented: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			detail: { elt: el, path: '', parameters: {} },
		};
		el.fire('htmx:configRequest', ev);
		return ev;
	};
	return {
		doc,
		win,
		form,
		prov,
		cred,
		repo,
		subdir,
		primary,
		btn,
		status,
		close,
		settlingHost,
		spoken,
		triggers,
		processed,
		notices,
		fireConfig,
	};
}

test('S2 + S4 + S5: saved-provider restore binds first, queues lookups during switch, and rolls back on refusal or error', () => {
	// S2: restoring saved lastProvider runs AFTER handlers bind, so configRequest populates params.
	const h = createPickerHarness({ savedLastProvider: 'bb' });
	assert.equal(h.prov.value, 'bb');
	assert.equal(h.triggers[0]?.name, 'ran-booster:provider-switch');
	const cfg = h.fireConfig(h.prov);
	assert.equal(cfg.defaultPrevented, false);
	assert.equal(cfg.detail.parameters.mode, 'provider_switch');
	assert.equal(cfg.detail.parameters.provider, 'bb');
	assert.equal(cfg.detail.parameters.nonce, 'nonce-123');

	// S4 + M3: provider switch sets aria-busy; direct Look up click during switch is blocked & queued.
	const xhr1 = { id: 1 };
	h.prov.fire('htmx:beforeRequest', { detail: { elt: h.prov, xhr: xhr1 } });
	assert.equal(h.prov.getAttribute('aria-busy'), 'true');
	assert.equal(h.btn.getAttribute('aria-busy'), 'true');
	const blockedLookup = h.fireConfig(h.btn);
	assert.equal(blockedLookup.defaultPrevented, true);

	// Switch succeeds -> clears aria-busy and drains queued lookup.
	const swap1 = {
		detail: {
			xhr: xhr1,
			serverResponse:
				'<div data-ran-booster-picker-response="1" data-ran-booster-picker-mode="provider_switch" data-ran-booster-picker-ok="1"></div>',
			shouldSwap: false,
			isError: false,
		},
	};
	h.status.fire('htmx:beforeSwap', swap1);
	assert.equal(swap1.detail.shouldSwap, true);
	const okNode = Object.assign(new FakeElement('div'), {
		dataset: {
			ranBoosterPickerResponse: '1',
			ranBoosterPickerOk: '1',
			ranBoosterProviderAvailable: '1',
			ranBoosterProviderBrowse: '1',
		},
	});
	h.status.querySelector = () => okNode;
	h.status.fire('htmx:afterSwap', { detail: { xhr: xhr1 } });
	assert.equal(h.prov.getAttribute('aria-busy'), null);
	assert.equal(h.triggers.at(-1)?.name, 'ran-booster:repository-lookup');

	// S5: 400 refusal (picker-ok="0") preserves notice, announces assertively, and rolls back select to 'bb'.
	h.prov.value = 'bad';
	h.fireConfig(h.prov);
	const xhr2 = { id: 2 };
	h.prov.fire('htmx:beforeRequest', { detail: { elt: h.prov, xhr: xhr2 } });
	const swap2 = {
		detail: {
			xhr: xhr2,
			serverResponse:
				'<div data-ran-booster-picker-response="1" data-ran-booster-picker-mode="provider_switch" data-ran-booster-picker-ok="0"></div>',
			shouldSwap: false,
			isError: false,
		},
	};
	h.status.fire('htmx:beforeSwap', swap2);
	assert.equal(swap2.detail.shouldSwap, true);
	const errNode = Object.assign(new FakeElement('div'), {
		dataset: {
			ranBoosterPickerResponse: '1',
			ranBoosterPickerOk: '0',
			ranBoosterPickerAnnouncement:
				'The selected Git provider is not available.',
		},
	});
	h.status.querySelector = () => errNode;
	h.status.fire('htmx:afterSwap', { detail: { xhr: xhr2 } });
	assert.equal(h.prov.value, 'bb');
	assert.equal(h.status.hidden, false);
	assert.deepEqual(h.spoken.at(-1), {
		msg: 'The selected Git provider is not available.',
		pol: 'assertive',
	});

	// S5 transport error rolls back select and announces assertively.
	h.prov.value = 'gh';
	h.fireConfig(h.prov);
	const xhr3 = { id: 3 };
	h.prov.fire('htmx:beforeRequest', { detail: { elt: h.prov, xhr: xhr3 } });
	h.prov.fire('htmx:sendError', { detail: { xhr: xhr3 } });
	assert.equal(h.prov.value, 'bb');
	assert.equal(h.spoken.at(-1)?.pol, 'assertive');
});

test('S1 + S3 + stale subdirectory: settles before trigger, stays silent on abort, and ignores stale managed match', () => {
	// S1: while host has .htmx-settling, trigger defers until htmx:afterSettle and calls htmx.process.
	const h = createPickerHarness({ settling: true });
	h.repo.fire('keydown', {
		key: 'Enter',
		isComposing: false,
		keyCode: 13,
		preventDefault() {},
		stopPropagation() {},
	});
	assert.equal(h.triggers.length, 0);
	h.doc.fire('htmx:afterSettle', {
		target: h.settlingHost,
		detail: { elt: h.settlingHost },
	});
	assert.equal(h.processed.at(-1), h.btn);
	assert.equal(h.triggers.at(-1)?.name, 'ran-booster:repository-lookup');

	// S3: aborting lookup via typing or Close (afterRequest before sendAbort) emits ZERO error notices or announcements.
	const h2 = createPickerHarness();
	h2.fireConfig(h2.btn);
	const xhrA = { id: 10 };
	h2.btn.fire('htmx:beforeRequest', { detail: { elt: h2.btn, xhr: xhrA } });
	const spokenBeforeAbort = h2.spoken.length;
	const noticesBeforeAbort = h2.notices.length;
	h2.close.fire('click');
	h2.btn.fire('htmx:afterRequest', { detail: { xhr: xhrA } });
	h2.btn.fire('htmx:sendAbort', { detail: { xhr: xhrA } });
	assert.equal(h2.spoken.length, spokenBeforeAbort);
	assert.equal(h2.notices.length, noticesBeforeAbort);
	assert.equal(h2.btn.getAttribute('aria-busy'), null);

	// Stale subdirectory: lookup started on packages/sub, user edited to packages/new before response arrived.
	h2.subdir.value = 'packages/sub';
	h2.fireConfig(h2.btn);
	const xhrB = { id: 11 };
	h2.btn.fire('htmx:beforeRequest', { detail: { elt: h2.btn, xhr: xhrB } });
	h2.subdir.value = 'packages/new';
	const swapB = {
		detail: {
			xhr: xhrB,
			serverResponse: '<div data-ran-booster-picker-response="1"></div>',
			shouldSwap: false,
			isError: false,
		},
	};
	h2.status.fire('htmx:beforeSwap', swapB);
	assert.equal(swapB.detail.shouldSwap, true);
	const foundNode = Object.assign(new FakeElement('div'), {
		dataset: {
			ranBoosterPickerResponse: '1',
			ranBoosterPickerOk: '1',
			ranBoosterPickerField: 'status',
			ranBoosterPickerAnnouncement: 'Repository found.',
			ranBoosterRepoLocator: 'acme/widget',
			ranBoosterRepoId: '42',
			ranBoosterRepoDefaultBranch: 'main',
			ranBoosterMatchKind: 'managed',
			ranBoosterMatchName: 'Managed',
			ranBoosterMatchUrl: 'admin.php?page=ran-booster-plugins&package=m',
			ranBoosterMatchSubdirectory: 'packages/sub',
		},
	});
	h2.status.querySelector = (sel) =>
		sel.includes('picker-response') ? foundNode : null;
	h2.status.fire('htmx:afterSwap', { detail: { xhr: xhrB } });
	assert.equal(h2.form.getAttribute('data-ran-booster-managed-match'), null);
	assert.equal(h2.primary.disabled, false);
});
