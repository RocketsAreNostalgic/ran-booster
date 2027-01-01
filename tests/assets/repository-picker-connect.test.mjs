// Non-E2E pure logic, HTMX fragment safety, and C6 server-rendered Connect pivot
// tests for assets/ran-booster-repository-picker.js.
import assert from 'node:assert/strict';
import test from 'node:test';
import { FakeElement, loadFunction, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const connectMode = loadFunction(source, 'connectMode');
const connectLookupMatch = loadFunction(source, 'connectLookupMatch');
const buildConnectPivotUrl = loadFunction(source, 'buildConnectPivotUrl', {
	URL,
});
const hasPivotMarkup = loadFunction(source, 'hasPivotMarkup', {
	CREATE_REGION_ID: 'ran-booster-package-create-region',
});
const capturePivotFormState = loadFunction(source, 'capturePivotFormState');
const restorePivotFormState = loadFunction(source, 'restorePivotFormState', {
	Event,
});
const normalizeHtmxValues = loadFunction(source, 'normalizeHtmxValues', {
	URLSearchParams,
});

const option = (value, workingCopy = '') => ({
	value,
	getAttribute: (name) => (name === 'data-working-copy' ? workingCopy : ''),
});

const repository = {
	provider: 'github',
	provider_repository_id: '42',
	locator: 'Owner/Widget',
};
const managed = [
	{
		provider: 'github',
		repository_id: '42',
		subdirectory: 'packages/widget',
		name: 'Widget',
		url: 'admin.php?page=ran-booster-plugins&package=widget%2Fwidget.php',
	},
];
const choices = [
	{
		identifier: 'widget/widget.php',
		provider: 'github',
		repository: 'owner/widget',
	},
];

test('connectMode and connectLookupMatch resolve install, working-copy, managed, and Update URI matches fail-closed', () => {
	assert.equal(connectMode(null), '');
	assert.equal(connectMode(option('')), '');
	assert.equal(connectMode(option('widget/widget.php', '.git')), 'working');
	assert.equal(connectMode(option('widget/widget.php')), 'replace');

	assert.deepEqual(
		connectLookupMatch(choices, managed, repository, '/packages/widget/'),
		{
			kind: 'managed',
			name: 'Widget',
			url: managed[0].url,
		}
	);
	assert.deepEqual(connectLookupMatch(choices, managed, repository, ''), {
		kind: 'installed',
		identifier: 'widget/widget.php',
	});

	for (const [c, m, repo, sub] of [
		[[], managed, { ...repository, provider: 'gitlab' }, 'packages/widget'],
		[
			[],
			managed,
			{ ...repository, provider_repository_id: '' },
			'packages/widget',
		],
		[choices, [], { ...repository, locator: 'owner/widget-pro' }, ''],
		[choices, [], { ...repository, provider: 'bitbucket' }, ''],
		[
			[{ identifier: 'widget/widget.php', provider: '', repository: '' }],
			[],
			repository,
			'',
		],
		[choices, managed, null, ''],
		[
			[
				...choices,
				{
					identifier: 'widget-pro/widget-pro.php',
					provider: 'github',
					repository: 'owner/widget',
				},
			],
			[],
			repository,
			'',
		],
		[
			[],
			[
				...managed,
				{
					...managed[0],
					name: 'Widget Duplicate',
					url: 'admin.php?page=ran-booster-plugins&package=widget-dup%2Fwidget-dup.php',
				},
			],
			repository,
			'packages/widget',
		],
	]) {
		assert.equal(connectLookupMatch(c, m, repo, sub), null);
	}
});

test('repository picker uses real HTMX without fetch/DOMParser/HTML sinks and rejects unmarked HTML', async () => {
	assert.doesNotMatch(
		source,
		/\.(?:innerHTML|outerHTML|insertAdjacentHTML)\b/
	);
	assert.doesNotMatch(source, /window\.fetch\(|DOMParser/);

	const hostile = '<img src=x onerror=alert(1)>';
	const setDomContent = loadFunction(source, 'setDomContent', {
		document: null,
	});
	const imported = [];
	const target = {
		children: [],
		textContent: 'stale',
		ownerDocument: {
			createElement: (tag) => ({
				tagName: tag.toUpperCase(),
				textContent: '',
			}),
			importNode(node, deep) {
				const copy = { ...node, deep, imported: true };
				imported.push(copy);
				return copy;
			},
		},
		replaceChildren(...nodes) {
			this.children = nodes;
		},
	};

	assert.equal(setDomContent(target, null, hostile), true);
	assert.equal(target.textContent, hostile);
	assert.deepEqual(target.children, []);

	assert.equal(
		setDomContent(
			target,
			null,
			hostile,
			'ran-booster-repository-lookup__busy'
		),
		true
	);
	assert.equal(target.children[0].tagName, 'P');
	assert.equal(
		target.children[0].className,
		'ran-booster-repository-lookup__busy'
	);
	assert.equal(target.children[0].textContent, hostile);

	assert.equal(
		setDomContent(
			target,
			{ childNodes: [{ tagName: 'LI', textContent: hostile }] },
			'ignored'
		),
		true
	);
	assert.equal(imported.length, 1);
	assert.equal(setDomContent(target, { childNodes: [] }), false);
	assert.equal(target.textContent, '');

	let removedScripts = 0;
	const makeCandidate = () => ({
		getAttribute: (a) =>
			a === 'data-ran-booster-picker-response' ? '1' : null,
		querySelectorAll: (sel) =>
			sel === 'script' ? [{ remove: () => (removedScripts += 1) }] : [],
		remove() {},
	});
	const body = new FakeElement('body');
	const doc = {
		body,
		createElement: (tag) => new FakeElement(tag),
	};
	const postHtmxFragment = loadFunction(source, 'postHtmxFragment', {
		normalizeHtmxValues,
		document: doc,
		window: {
			htmx: {
				async ajax(_verb, _url, ctx) {
					const detail = {
						xhr: { status: 200 },
						serverResponse:
							'<div data-ran-booster-picker-response="1"><script>alert(1)</script></div>',
						shouldSwap: true,
						isError: false,
					};
					ctx.target.fire('htmx:beforeSwap', { detail });
					if (detail.shouldSwap) {
						ctx.target.firstElementChild = makeCandidate();
					}
				},
			},
		},
	});
	const matched = await postHtmxFragment(
		'/wp-admin/admin-ajax.php',
		{ action: 'ran_booster_list_repositories' },
		'data-ran-booster-picker-response'
	);
	assert.equal(matched.ok, true);
	assert.ok(matched.root);
	assert.equal(removedScripts, 1);
	assert.equal(
		(
			await postHtmxFragment(
				'/wp-admin/admin-ajax.php',
				{},
				'data-ran-booster-branch-response'
			)
		).root,
		null
	);
});

test('C6 buildConnectPivotUrl builds canonical ?connect= pivot URLs while respecting Update URI locks', () => {
	const base =
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&connect=old&repository=old/repo&provider=gh';
	assert.equal(
		buildConnectPivotUrl(base, 'akismet/akismet.php', {
			provider: 'gh',
			repository: 'owner/custom',
		}),
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&connect=akismet%2Fakismet.php&repository=owner%2Fcustom&provider=gh'
	);
	assert.equal(
		buildConnectPivotUrl(base, 'locked/locked.php', {
			lockedRepo: 'owner/locked',
			provider: 'gh',
			repository: 'owner/custom',
		}),
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&connect=locked%2Flocked.php'
	);
	assert.equal(
		buildConnectPivotUrl(base, '', {
			provider: 'gh',
			repository: 'owner/custom',
		}),
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&repository=owner%2Fcustom&provider=gh'
	);
	assert.doesNotMatch(
		source,
		/\bfunction runBranchAction\b|const runBranchAction\b/
	);
});

test('hasPivotMarkup, pivot state preservation, Connect error handling, and prevented replace submit cleanup', async () => {
	const valid =
		'<div id="wpbody-content"><div id="ran-booster-package-create-region"><form></form></div></div>';
	assert.equal(hasPivotMarkup(valid, null, 'wpbody-content'), true);
	assert.equal(
		hasPivotMarkup(valid, null, 'ran-booster-package-create-region'),
		true
	);
	for (const bad of [
		'<form id="loginform"></form>',
		'<div id="ran-booster-package-create-region"></div>',
		'',
	]) {
		assert.equal(hasPivotMarkup(bad, null, 'wpbody-content'), false);
	}

	const mkForm = ({
		connect = '',
		branch = '',
		auto = '',
		subdir = '',
		cred = '',
		credOpts = [
			{ value: '', disabled: false, hidden: false },
			{ value: 'cred-1', disabled: false, hidden: false },
		],
		sourceChoice = '',
		replace = false,
	} = {}) => {
		const form = Object.assign(new FakeElement('form'), {
			isConnected: true,
		});
		const wrap = new FakeElement('div');
		wrap.setAttribute('data-ran-booster-connect-type', 'plugin');
		wrap.setAttribute('data-ran-booster-connect-managed', '[]');
		const select = Object.assign(new FakeElement('select'), {
			id: 'ran-booster-connect',
			value: connect,
			selectedOptions: [
				{
					value: connect,
					textContent: 'Widget',
					getAttribute: () => '',
				},
			],
			focus() {},
		});
		const repo = Object.assign(new FakeElement('input'), {
			value: 'owner/widget',
		});
		const prov = Object.assign(new FakeElement('select'), {
			value: 'github',
		});
		const br = Object.assign(new FakeElement('input'), { value: branch });
		const au = Object.assign(new FakeElement('input'), { value: auto });
		const sub = Object.assign(new FakeElement('input'), { value: subdir });
		const cr = Object.assign(new FakeElement('select'), {
			value: cred,
			options: credOpts,
		});
		const rel = new FakeElement('button');
		rel.setAttribute('data-ran-booster-source-choice', 'release_asset');
		rel.setAttribute(
			'aria-pressed',
			sourceChoice === 'release_asset' ? 'true' : 'false'
		);
		let relClicks = 0;
		rel.click = () => {
			relClicks += 1;
			rel.setAttribute('aria-pressed', 'true');
		};
		const status = Object.assign(new FakeElement('div'), { hidden: true });
		const primary = Object.assign(new FakeElement('button'), {
			disabled: false,
		});
		const confirm = new FakeElement('div');
		const confirmReplace = Object.assign(new FakeElement('input'), {
			checked: false,
		});
		const map = {
			'[data-ran-booster-connect-select]': select,
			'[data-ran-booster-connect]': wrap,
			'.ran-booster-repository-input': repo,
			'.ran-booster-provider-input': prov,
			'.ran-booster-branch-input, [name="ran_booster[branch]"]': br,
			'.ran-booster-branch-auto-filled-input': au,
			'.ran-booster-subdirectory-input, [name="ran_booster[subdirectory]"]':
				sub,
			'select.ran-booster-credential-input, select[name="ran_booster[credential_id]"]':
				cr,
			'[data-ran-booster-source-choice][aria-pressed="true"]':
				sourceChoice === 'release_asset' ? rel : null,
			'[data-ran-booster-source-choice="release_asset"]': rel,
			'[data-ran-booster-repository-lookup-status]': status,
			'[data-ran-booster-install-submit="primary"]': primary,
			'[data-ran-booster-connect-confirm]': confirm,
			'[data-ran-booster-connect-confirm-replace]': replace
				? confirmReplace
				: null,
		};
		form.querySelector = (sel) => map[sel] ?? null;
		form.querySelectorAll = () => [];
		return {
			form,
			select,
			br,
			sub,
			cr,
			relClicks: () => relClicks,
			status,
			primary,
			confirmReplace,
		};
	};

	// Auto-filled branch is ignored; hidden credentials are rejected.
	assert.equal(
		capturePivotFormState(mkForm({ branch: 'main', auto: 'main' }).form)
			.branch,
		''
	);
	const wrongProv = mkForm({
		credOpts: [{ value: 'cred-1', disabled: false, hidden: true }],
	});
	restorePivotFormState(wrongProv.form, {
		branch: '',
		subdirectory: '',
		credential: 'cred-1',
		sourceChoice: '',
	});
	assert.equal(wrongProv.cr.value, '');

	const run = (ajaxImpl, consentImpl) => {
		const wpbody = Object.assign(new FakeElement('div'), {
			id: 'wpbody-content',
		});
		const cur = mkForm({
			branch: 'release-2',
			auto: 'main',
			subdir: 'sub/pkg',
			cred: 'cred-1',
			sourceChoice: 'release_asset',
		});
		let active = cur.form;
		const doc = {
			getElementById: (id) => (id === 'wpbody-content' ? wpbody : null),
			querySelector: (sel) =>
				sel === '[data-ran-booster-package-create]' ? active : null,
			createElement: (t) => new FakeElement(t),
			addEventListener() {},
			removeEventListener() {},
		};
		cur.form.ownerDocument = doc;
		const calls = { ajax: [], replace: [], assign: [], announced: [] };
		const setDomContent = loadFunction(source, 'setDomContent', {
			document: doc,
		});
		const initConnectSelect = loadFunction(source, 'initConnectSelect', {
			CREATE_REGION_ID: 'ran-booster-package-create-region',
			URL,
			Event,
			__: (s) => s,
			_x: (s) => s,
			sprintf: (s, a) => s.replace('%s', a),
			connectMode,
			connectLookupMatch,
			buildConnectPivotUrl,
			hasPivotMarkup,
			capturePivotFormState,
			restorePivotFormState,
			setDomContent,
			connectPivotSeq: 0,
			document: doc,
			window: {
				location: {
					href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
					assign: (u) => calls.assign.push(u),
				},
				history: {
					state: null,
					replaceState: (_s, _t, u) => calls.replace.push(u),
				},
				htmx: {
					ajax: async (v, u, ctx) => {
						calls.ajax.push({ v, u, ctx });
						return ajaxImpl(wpbody, (n) => (active = n));
					},
				},
				ranBoosterAnnounce: (msg, pol) =>
					calls.announced.push({ msg, pol }),
				ranBoosterOpenDialog: consentImpl
					? { consent: consentImpl }
					: undefined,
			},
		});
		return { cur, initConnectSelect, calls, doc };
	};

	// 1. Valid swap targets #wpbody-content, restores manual branch/subdir/cred/source, updates history.
	let swapped;
	const ok = run(async (wpbody, setActive) => {
		const d = {
			xhr: { status: 200 },
			serverResponse: valid,
			shouldSwap: true,
			isError: false,
		};
		wpbody.fire('htmx:beforeSwap', { detail: d });
		assert.equal(d.shouldSwap, true);
		swapped = mkForm({ connect: 'w/w.php' });
		setActive(swapped.form);
	});
	ok.initConnectSelect(ok.cur.form, new AbortController().signal, {
		lookup() {},
	});
	ok.cur.select.value = 'w/w.php';
	ok.cur.select.fire('change');
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(ok.calls.ajax[0].ctx.target, '#wpbody-content');
	assert.equal(ok.calls.ajax[0].ctx.swap, 'outerHTML show:none');
	assert.equal(ok.calls.replace.length, 1);
	assert.equal(swapped.br.value, 'release-2');
	assert.equal(swapped.sub.value, 'sub/pkg');
	assert.equal(swapped.cr.value, 'cred-1');
	assert.equal(swapped.relClicks(), 1);

	// 2. Session-expiry 200 login HTML vetoes swap and navigates cleanly without mutating history.
	const login = run(async (wpbody) => {
		const d = {
			xhr: { status: 200 },
			serverResponse: '<form id="loginform"></form>',
			shouldSwap: true,
			isError: false,
		};
		wpbody.fire('htmx:beforeSwap', { detail: d });
		assert.equal(d.shouldSwap, false);
	});
	login.initConnectSelect(login.cur.form, new AbortController().signal, {
		lookup() {},
	});
	login.cur.select.value = 'w/w.php';
	login.cur.select.fire('change');
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(login.calls.replace.length, 0);
	assert.equal(login.calls.assign.length, 1);

	// 3. Network failure reverts select, shows assertive error, keeps history untouched.
	const err = run(async () => {
		throw new Error('network');
	});
	err.initConnectSelect(err.cur.form, new AbortController().signal, {
		lookup() {},
	});
	err.cur.select.value = 'w/w.php';
	err.cur.select.fire('change');
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(err.calls.replace.length, 0);
	assert.equal(err.calls.assign.length, 0);
	assert.equal(err.cur.select.value, '');
	assert.equal(err.cur.status.hidden, false);
	assert.equal(err.calls.announced[0]?.pol, 'assertive');

	// 4. Intercepted (preventDefault) replace submit clears confirmReplace so second click re-opens dialog.
	const opens = [];
	const consent = run(
		async () => {},
		(_t, opts) => {
			opens.push(opts);
			return { close() {} };
		}
	);
	const rf = mkForm({ connect: 'w/w.php', replace: true });
	rf.form.ownerDocument = consent.doc;
	const ev = (extra = {}) => ({
		...extra,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
	});
	rf.form.requestSubmit = () =>
		rf.form.fire('submit', ev({ target: rf.form }));
	rf.form.addEventListener('submit', (e) => e.preventDefault());
	consent.initConnectSelect(rf.form, new AbortController().signal, {
		lookup() {},
		validate: () => true,
	});
	rf.primary.fire('click', ev());
	assert.equal(opens.length, 1);
	opens[0].onConfirm();
	assert.equal(rf.confirmReplace.checked, false);
	rf.primary.fire('click', ev());
	assert.equal(opens.length, 2);
});
