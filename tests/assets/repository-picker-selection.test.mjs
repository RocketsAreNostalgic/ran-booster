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
	const outside = { matches: (s) => s === '.ran-booster-branch-input' };
	const inside = { matches: (s) => s === '.ran-booster-repository-input' };
	const form = {
		elements: [inside, outside],
		querySelector: (s) => (inside.matches(s) ? inside : null),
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
		window: { ranBoosterAnnounce: (msg, pol) => spoken.push({ msg, pol }) },
	});
	const row = (text, label) =>
		Object.assign(new FakeElement('button'), {
			className: 'ran-booster-repository-picker__repository',
			dataset: { ranBoosterRepoFilterText: text },
			textContent: label,
		});
	const rows = [
		row('acme/alpha-plugin alpha', 'acme/alpha-plugin'),
		row('acme/beta-theme beta', 'acme/beta-theme'),
	];
	let emptyEl = null;
	const list = {
		ownerDocument: { createElement: (t) => new FakeElement(t) },
		querySelectorAll: () => rows,
		querySelector: () => emptyEl,
		appendChild(el) {
			emptyEl = el;
		},
	};
	const status = { textContent: '' };

	filter(list, status, 'Partial warning.', 'alpha');
	assert.deepEqual(
		[rows[0].hidden, rows[1].hidden, status.textContent],
		[false, true, '1 repository. Partial warning.']
	);
	assert.deepEqual(spoken.at(-1), {
		msg: '1 repository. Partial warning.',
		pol: 'polite',
	});

	filter(list, status, '', 'main');
	assert.deepEqual(
		[rows[0].hidden, rows[1].hidden, emptyEl.hidden, status.textContent],
		[true, true, false, '0 repositories']
	);
	assert.deepEqual(spoken.at(-1), {
		msg: 'No repositories were found for that filter.',
		pol: 'polite',
	});

	filter(list, status, '', '');
	assert.deepEqual(
		[rows[0].hidden, rows[1].hidden, emptyEl.hidden, status.textContent],
		[false, false, true, '2 repositories']
	);
});

test('dispatchRepositoryContextChanged includes reason, found state, and optional repository payload', () => {
	const dispatched = [];
	const attrs = new Map([['data-ran-booster-repository-found', '1']]);
	const form = {
		getAttribute: (n) => attrs.get(n) ?? null,
		dispatchEvent: (e) => dispatched.push(e),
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

	attrs.set('data-ran-booster-repository-found', '0');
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
	const sample = {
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
	};
	assert.deepEqual(normalizeInstallReturnState(sample), sample);
	const runClean = (href) => {
		const replaced = [];
		cleanCredentialReturnUrl({
			location: { href },
			history: {
				state: null,
				replaceState: (_s, _t, n) => replaced.push(n),
			},
		});
		return replaced;
	};
	const base =
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';
	assert.deepEqual(
		runClean(
			`${base}&provider=gh&return_repository=owner%2Fexample&ran_booster_release_result=release_unavailable&ran_booster_release_success=0`
		),
		[]
	);
	assert.deepEqual(
		runClean(
			`${base}&credential_saved=cred_1&return_repository=owner%2Fexample`
		),
		[base]
	);
});

function createPickerHarness({
	savedLastProvider = '',
	initialProvider = 'gh',
	settling = false,
} = {}) {
	const mk = (tag, props = {}, attrs = {}) =>
		Object.assign(new FakeElement(tag, {}, attrs), props);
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
	const settlingHost = settling ? mk('div', { id: 'wpbody-content' }) : null;
	const closestSettle = (s) =>
		s.includes('htmx-settling') ? settlingHost : null;
	const form = mk(
		'form',
		{ isConnected: true },
		{
			'data-ran-booster-package-create': '1',
			'data-ran-booster-repository-found': '0',
		}
	);
	const prov = mk('select', {
		form,
		value: initialProvider,
		options: [{ value: 'gh' }, { value: 'bb' }, { value: 'bad' }],
		closest: closestSettle,
	});
	const cred = mk('select', {
		form,
		value: 'cred_old',
		options: [{ value: '' }, { value: 'cred_old' }],
		matches: (s) => s === '.ran-booster-credential-input',
	});
	const repo = mk('input', { form, value: 'acme/widget', readOnly: false });
	const subdir = mk('input', { form, value: 'packages/sub' });
	const branch = mk('input', { form, value: '' });
	branch.dispatchEvent = (ev) => {
		branch.events.push(ev);
		branch.fire(ev.type, ev);
		return true;
	};
	const primary = mk('button', { disabled: false, hidden: false });
	const connectWrap = mk(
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
	const connectSelect = mk('select', {
		value: '',
		selectedOptions: [{ value: '', getAttribute: () => '' }],
		querySelectorAll: () => [],
	});
	const btn = mk(
		'button',
		{ form, closest: closestSettle },
		{
			'data-package-type': 'plugin',
			'data-ran-booster-browse-available': '1',
		}
	);
	const makeManagedNotice = () => {
		const manageA = mk('a', { href: '#', textContent: 'Manage ' });
		const p1 = mk('p');
		const p2 = mk('p', { textContent: 'Installing from a subdirectory?' });
		Object.defineProperty(p1, 'textContent', {
			get: () => `Already managed by Booster. ${manageA.textContent}`,
		});
		const notice = mk('div', {
			className: 'ran-booster-repository-lookup__match',
			querySelector: (s) =>
				s.includes('managed-match-notice-link') ? manageA : null,
			querySelectorAll: (s) => (s === 'p' ? [p1, p2] : []),
			cloneNode: () => makeManagedNotice(),
			remove() {
				const i = status.children.indexOf(this);
				if (i >= 0) {
					status.children.splice(i, 1);
				}
			},
		});
		Object.defineProperty(notice, 'textContent', {
			get: () => `${p1.textContent}${p2.textContent}`,
		});
		return notice;
	};
	let responseNode = null;
	const status = mk('div', {
		id: 'ran-booster-repository-lookup-status',
		hidden: true,
		querySelector(sel) {
			if (sel.includes('picker-response')) {
				return responseNode;
			}
			return sel === '.ran-booster-repository-lookup__match'
				? this.children.find((c) =>
						String(c.className || '').includes('lookup__match')
					) || null
				: null;
		},
	});
	const close = mk('button', { hidden: true });
	const list = mk('div', {
		contains: (node) => list.children.includes(node),
	});
	const bySel = {
		'.ran-booster-provider-input': prov,
		'.ran-booster-repository-input': repo,
		'.ran-booster-credential-input': cred,
		'.ran-booster-branch-input': branch,
		'.ran-booster-branch-input, [name="ran_booster[branch]"]': branch,
		'.ran-booster-subdirectory-input, [name="ran_booster[subdirectory]"]':
			subdir,
		'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]':
			subdir,
		'[data-ran-booster-repository-lookup]': btn,
		'.ran-booster-open-repository-picker': btn,
		'[data-ran-booster-field-error="repository"]': mk('p', {
			id: 'ran-booster-repository-name-error',
			hidden: true,
		}),
		'[data-ran-booster-field-error="credential"]': mk('p', {
			id: 'ran-booster-credential-id-error',
			hidden: true,
		}),
		'[data-ran-booster-repository-lookup-status]': status,
		'template[data-ran-booster-managed-match-template]': {
			content: { firstElementChild: makeManagedNotice() },
		},
		'[data-ran-booster-repository-picker-panel]': mk('div', {
			hidden: true,
		}),
		'.ran-booster-repository-picker__status': new FakeElement('p'),
		'.ran-booster-repository-picker__search': mk('input', {
			disabled: true,
		}),
		'.ran-booster-repository-picker__close': close,
		'.ran-booster-repository-picker__list': list,
		'[data-ran-booster-connect]': connectWrap,
		'[data-ran-booster-connect-select]': connectSelect,
		'[data-ran-booster-install-submit="primary"]': primary,
	};
	form.dispatchEvent = (ev) => {
		form.events.push(ev);
		form.fire(ev.type, ev);
		return true;
	};
	form.querySelector = (sel) => bySel[sel] ?? null;
	form.querySelectorAll = (sel) =>
		sel.includes('lookup__match')
			? status.children.filter((c) =>
					String(c.className || '').includes('lookup__match')
				)
			: [];
	form.elements = [prov, cred, repo, subdir, branch, btn];

	const doc = mk('document', {
		readyState: 'complete',
		createElement: (tag) => new FakeElement(tag),
		querySelectorAll: (s) =>
			({
				'.ran-booster-provider-input': [prov],
				'.ran-booster-branch-input': [branch],
				'[data-ran-booster-repository-lookup]': [btn],
			})[s] || [],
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
	const fireConfirm = (el) => {
		const ev = { defaultPrevented: false, detail: { elt: el } };
		ev.preventDefault = () => (ev.defaultPrevented = true);
		el.fire('htmx:confirm', ev);
		return ev;
	};
	const swap = (xhr, serverResponse, dataset) => {
		const ev = {
			detail: { xhr, serverResponse, shouldSwap: false, isError: false },
		};
		status.fire('htmx:beforeSwap', ev);
		assert.equal(ev.detail.shouldSwap, true);
		responseNode = mk('div', { dataset });
		status.fire('htmx:afterSwap', { detail: { xhr } });
	};
	return {
		doc,
		form,
		prov,
		cred,
		repo,
		subdir,
		primary,
		btn,
		status,
		list,
		close,
		settlingHost,
		spoken,
		triggers,
		processed,
		notices,
		fireConfirm,
		fireConfig: (el) => {
			const ev = {
				defaultPrevented: false,
				detail: { elt: el, path: '', parameters: {} },
			};
			ev.preventDefault = () => (ev.defaultPrevented = true);
			el.fire('htmx:configRequest', ev);
			return ev;
		},
		swap,
		mk,
	};
}

test('S2 + S4 + S5: saved-provider restore binds first, queues lookups during switch, and rolls back on refusal or error', () => {
	// S2: restoring saved lastProvider runs AFTER handlers bind, so configRequest populates params.
	const h = createPickerHarness({ savedLastProvider: 'bb' });
	assert.equal(h.prov.value, 'bb');
	assert.equal(h.triggers[0]?.name, 'ran-booster:provider-switch');
	const cfg = h.fireConfig(h.prov);
	assert.equal(cfg.defaultPrevented, false);
	assert.deepEqual(
		[
			cfg.detail.parameters.mode,
			cfg.detail.parameters.provider,
			cfg.detail.parameters.nonce,
		],
		['provider_switch', 'bb', 'nonce-123']
	);

	// S4 + M3: provider switch sets aria-busy; direct Look up click during switch is blocked & queued.
	const xhr1 = { id: 1 };
	h.prov.fire('htmx:beforeRequest', { detail: { elt: h.prov, xhr: xhr1 } });
	assert.equal(h.prov.getAttribute('aria-busy'), 'true');
	assert.equal(h.btn.getAttribute('aria-busy'), 'true');
	assert.equal(h.fireConfig(h.btn).defaultPrevented, true);

	// Switch succeeds -> clears aria-busy and drains queued lookup.
	h.swap(
		xhr1,
		'<div data-ran-booster-picker-response="1" data-ran-booster-picker-mode="provider_switch" data-ran-booster-picker-ok="1"></div>',
		{
			ranBoosterPickerResponse: '1',
			ranBoosterPickerOk: '1',
			ranBoosterProviderAvailable: '1',
			ranBoosterProviderBrowse: '1',
		}
	);
	assert.equal(h.prov.getAttribute('aria-busy'), null);
	assert.equal(h.triggers.at(-1)?.name, 'ran-booster:repository-lookup');

	// S5: 400 refusal (picker-ok="0") preserves notice, announces assertively, and rolls back select to 'bb'.
	h.prov.value = 'bad';
	h.fireConfig(h.prov);
	const xhr2 = { id: 2 };
	h.prov.fire('htmx:beforeRequest', { detail: { elt: h.prov, xhr: xhr2 } });
	h.swap(
		xhr2,
		'<div data-ran-booster-picker-response="1" data-ran-booster-picker-mode="provider_switch" data-ran-booster-picker-ok="0"></div>',
		{
			ranBoosterPickerResponse: '1',
			ranBoosterPickerOk: '0',
			ranBoosterPickerAnnouncement:
				'The selected Git provider is not available.',
		}
	);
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

test('S1 + S3 + N1 + stale subdirectory: settles before trigger, stays silent on abort, ignores stale match, and restores managed notice', () => {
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

	// S3: aborting lookup via Close (afterRequest before sendAbort) emits ZERO error notices or announcements.
	const h2 = createPickerHarness();
	h2.fireConfig(h2.btn);
	const xhrA = { id: 10 };
	h2.btn.fire('htmx:beforeRequest', { detail: { elt: h2.btn, xhr: xhrA } });
	const [spokenBefore, noticesBefore] = [h2.spoken.length, h2.notices.length];
	h2.close.fire('click');
	h2.btn.fire('htmx:afterRequest', { detail: { xhr: xhrA } });
	h2.btn.fire('htmx:sendAbort', { detail: { xhr: xhrA } });
	assert.equal(h2.spoken.length, spokenBefore);
	assert.equal(h2.notices.length, noticesBefore);
	assert.equal(h2.btn.getAttribute('aria-busy'), null);

	// Stale subdirectory + single context event + in-flight dedupe before hx-sync abort.
	h2.subdir.value = 'packages/sub';
	h2.fireConfig(h2.btn);
	const xhrB = { id: 11 };
	h2.btn.fire('htmx:beforeRequest', { detail: { elt: h2.btn, xhr: xhrB } });
	assert.equal(h2.fireConfirm(h2.btn).defaultPrevented, true);
	h2.subdir.value = 'packages/new';
	const countCtx = () =>
		h2.form.events.filter(
			(e) => e.type === 'ran-booster:repository-context-changed'
		).length;
	const ctxBefore = countCtx();
	h2.swap(xhrB, '<div data-ran-booster-picker-response="1"></div>', {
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
	});
	assert.equal(countCtx() - ctxBefore, 1);
	assert.equal(h2.form.getAttribute('data-ran-booster-managed-match'), null);
	assert.equal(h2.primary.disabled, false);

	// N1 + M7: selecting an already-managed repo from browse list & toggling subdirectory renders notice with spaced announcement.
	const h3 = createPickerHarness();
	const rowBtn = h3.mk('button', {
		dataset: {
			ranBoosterRepoLocator: 'acme/widget',
			ranBoosterRepoId: '42',
			ranBoosterRepoDefaultBranch: 'main',
		},
		closest: (s) =>
			s === '.ran-booster-repository-picker__repository' ? rowBtn : null,
	});
	h3.list.appendChild(rowBtn);
	h3.form.fire('click', { target: rowBtn, preventDefault() {} });
	assert.equal(h3.form.getAttribute('data-ran-booster-managed-match'), '1');
	assert.equal(h3.primary.hidden, true);
	assert.equal(h3.status.hidden, false);
	const getNotice = () =>
		h3.status.querySelector('.ran-booster-repository-lookup__match');
	assert.match(
		getNotice()?.textContent || '',
		/Already managed by Booster\. Manage Managed/
	);
	assert.equal(
		h3.spoken.at(-1)?.msg,
		'Already managed by Booster. Manage Managed. Installing from a subdirectory?'
	);
	assert.equal(
		getNotice().querySelector(
			'[data-ran-booster-managed-match-notice-link]'
		).href,
		'admin.php?page=ran-booster-plugins&package=m'
	);

	h3.subdir.value = 'packages/other';
	h3.subdir.fire('input');
	assert.equal(getNotice(), null);
	assert.equal(h3.primary.hidden, false);
	h3.subdir.value = 'packages/sub';
	h3.subdir.fire('input');
	assert.equal(h3.primary.hidden, true);
	assert.equal(h3.status.hidden, false);
	assert.match(
		getNotice()?.textContent || '',
		/Already managed by Booster\. Manage Managed/
	);
});
