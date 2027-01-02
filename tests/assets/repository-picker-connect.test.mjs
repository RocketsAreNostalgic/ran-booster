// Non-E2E pure logic, declarative HTMX Connect pivot, Branch tools, and retirement
// contracts for assets/ran-booster-repository-picker.js, dialog.js, and release-management.js.
import assert from 'node:assert/strict';
import test from 'node:test';
import { FakeElement, loadFunction, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const dialogSource = readAsset('ran-booster-dialog.js');
const releaseSource = readAsset('ran-booster-release-management.js');
const connectMode = loadFunction(source, 'connectMode');
const connectLookupMatch = loadFunction(source, 'connectLookupMatch');
const buildConnectPivotUrl = loadFunction(source, 'buildConnectPivotUrl', {
	URL,
});
const hasPivotMarkup = loadFunction(source, 'hasPivotMarkup', {
	CREATE_REGION_ID: 'ran-booster-package-create-region',
});
const $ = (root, sel) => root?.querySelector?.(sel) || null;
const attr = (el, name) => el?.getAttribute?.(name) || '';
const SUBDIR_SEL =
	'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]';
const POLICY_SEL =
	'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]';
const capturePivotFormState = loadFunction(source, 'capturePivotFormState', {
	$,
	attr,
	SUBDIR_SEL,
});
const restorePivotFormState = loadFunction(source, 'restorePivotFormState', {
	$,
	attr,
	Event,
	SUBDIR_SEL,
});
const findFormControl = loadFunction(source, 'findFormControl');
const buildBranchRequestParams = loadFunction(
	source,
	'buildBranchRequestParams',
	{
		SUBDIR_SEL,
		POLICY_SEL,
		attr,
		findFormControl,
	}
);
const filterBranchRows = loadFunction(source, 'filterBranchRows', {
	__: (s) => s,
	window: { ranBoosterAnnounce() {} },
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

test('C2b retires imperative dialog.consent, postHtmxFragment, and Direct Branch Switcher without HTML sinks', () => {
	assert.doesNotMatch(
		source,
		/\.(?:innerHTML|outerHTML|insertAdjacentHTML)\b/
	);
	assert.doesNotMatch(source, /window\.fetch\(|DOMParser|htmx\.ajax/);
	assert.doesNotMatch(
		source,
		/\bfunction (?:runBranchAction|postHtmxFragment|setDomContent|openConnectConsentDialog)\b/
	);
	assert.doesNotMatch(
		dialogSource,
		/\bopenConsentDialog\b|openDialog\.consent/
	);
	assert.doesNotMatch(
		releaseSource,
		/\brunDirectBranchPreflight\b|\bshouldInterceptDirectSave\b|\bDIRECT_FIELDS\b/
	);
});

test('buildConnectPivotUrl builds canonical ?connect= pivot URLs while respecting Update URI locks', () => {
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
});

test('hasPivotMarkup, declarative Connect pivot state restore, error rollback, and Release/fallback hx-post gating', () => {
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
		connectDialogUrl = '',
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
			options: [
				{ value: '', getAttribute: () => '' },
				{ value: 'w/w.php', getAttribute: () => '' },
			],
			get selectedOptions() {
				return [
					{
						value: this.value,
						textContent: 'Widget',
						getAttribute: () => '',
					},
				];
			},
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
		let relSelected = sourceChoice === 'release_asset';
		const rel = new FakeElement('button');
		rel.setAttribute('data-ran-booster-source-choice', 'release_asset');
		rel.setAttribute('aria-pressed', relSelected ? 'true' : 'false');
		let relClicks = 0;
		rel.click = () => {
			relClicks += 1;
			relSelected = true;
			rel.setAttribute('aria-pressed', 'true');
		};
		const status = Object.assign(new FakeElement('div'), { hidden: true });
		const primary = Object.assign(new FakeElement('button'), {
			disabled: false,
		});
		if (connectDialogUrl) {
			primary.setAttribute('hx-post', connectDialogUrl);
			primary.setAttribute('data-ran-booster-enhanced-mutation', '');
		}
		const confirm = new FakeElement('div');
		const confirmReplace = Object.assign(new FakeElement('input'), {
			checked: false,
			required: false,
		});
		const map = {
			'[data-ran-booster-connect-select]': select,
			'[data-ran-booster-connect]': wrap,
			'.ran-booster-repository-input': repo,
			'.ran-booster-provider-input': prov,
			'.ran-booster-branch-input, [name="ran_booster[branch]"]': br,
			'.ran-booster-branch-auto-filled-input': au,
			[SUBDIR_SEL]: sub,
			'select.ran-booster-credential-input, select[name="ran_booster[credential_id]"]':
				cr,
			'[data-ran-booster-source-choice="release_asset"]': rel,
			'[data-ran-booster-repository-lookup-status]': status,
			'[data-ran-booster-install-submit="primary"]': primary,
			'[data-ran-booster-connect-confirm]': confirm,
			'[data-ran-booster-connect-confirm-replace]': replace
				? confirmReplace
				: null,
		};
		form.querySelector = (sel) => {
			if (
				sel === '[data-ran-booster-source-choice][aria-pressed="true"]'
			) {
				return relSelected ? rel : null;
			}
			return map[sel] ?? null;
		};
		form.querySelectorAll = () => [];
		return {
			form,
			select,
			br,
			sub,
			cr,
			rel,
			setRelSelected: (v) => {
				relSelected = v;
				rel.setAttribute('aria-pressed', v ? 'true' : 'false');
			},
			relClicks: () => relClicks,
			status,
			primary,
			confirm,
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

	// Declarative HTMX Connect pivot configRequest + finishConnectPivotSwap + error rollback.
	const cur = mkForm({
		branch: 'release-2',
		auto: 'main',
		subdir: 'sub/pkg',
		cred: 'cred-1',
		sourceChoice: 'release_asset',
	});
	const swapped = mkForm({ connect: 'w/w.php' });
	const calls = { replace: [], announced: [], processed: 0 };
	const doc = {
		getElementById: () => null,
		querySelector: (sel) =>
			sel === '[data-ran-booster-package-create]' ? swapped.form : null,
		createElement: (t) => new FakeElement(t),
	};
	cur.form.ownerDocument = doc;
	const connectPivot = { active: null, pendingMeta: null };
	const env = {
		SUBDIR_SEL,
		URL,
		Event,
		$,
		attr,
		setParagraph: (target, text) => {
			target.textContent = text;
		},
		__: (s) => s,
		_x: (s) => s,
		sprintf: (s, a) => s.replace('%s', a),
		connectMode,
		connectLookupMatch,
		buildConnectPivotUrl,
		capturePivotFormState,
		restorePivotFormState,
		isCreateReleaseSourceSelected: (f) =>
			Boolean(
				f.querySelector(
					'[data-ran-booster-source-choice][aria-pressed="true"]'
				)
			),
		openDisclosureHost() {},
		afterHtmxSettle: (_el, fn) => fn(),
		latestPickerCtx: null,
		connectPivot,
		document: doc,
		window: {
			location: {
				href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			},
			history: {
				state: null,
				replaceState: (_s, _t, u) => calls.replace.push(u),
			},
			htmx: {
				trigger() {},
				process() {
					calls.processed += 1;
				},
			},
			ranBoosterAnnounce: (msg, pol) =>
				calls.announced.push({ msg, pol }),
			ranBoosterOpenDialog: () => ({ close() {} }),
		},
	};
	const initConnectSelect = loadFunction(source, 'initConnectSelect', env);
	const finishConnectPivotSwap = loadFunction(
		source,
		'finishConnectPivotSwap',
		env
	);
	initConnectSelect(cur.form, new AbortController().signal, {
		lookup() {},
	});

	// 1. configRequest builds canonical URL, captures manual state, and finishConnectPivotSwap restores it.
	cur.select.value = 'w/w.php';
	const xhrOk = { status: 200 };
	const cfgDetail = { elt: cur.select, path: '' };
	cur.select.fire('htmx:configRequest', { detail: cfgDetail });
	assert.match(cfgDetail.path, /connect=w%2Fw\.php/);
	cur.select.fire('htmx:beforeRequest', {
		detail: { elt: cur.select, xhr: xhrOk },
	});
	connectPivot.active.swapped = true;
	finishConnectPivotSwap({ detail: { xhr: xhrOk } });
	assert.equal(calls.replace.length, 1);
	assert.equal(swapped.br.value, 'release-2');
	assert.equal(swapped.sub.value, 'sub/pkg');
	assert.equal(swapped.cr.value, 'cred-1');
	assert.equal(swapped.relClicks(), 1);

	// 2. Network error reverts select, reveals error status, and announces assertively.
	const xhrErr = { status: 0 };
	cur.select.value = 'w/w.php';
	cur.select.fire('htmx:configRequest', {
		detail: { elt: cur.select, path: '' },
	});
	cur.select.fire('htmx:beforeRequest', {
		detail: { elt: cur.select, xhr: xhrErr },
	});
	cur.select.fire('htmx:sendError', {
		detail: { elt: cur.select, xhr: xhrErr },
	});
	assert.equal(cur.select.value, '');
	assert.equal(cur.status.hidden, false);
	assert.equal(calls.announced[0]?.pol, 'assertive');

	// 3. Branch/Releases toggle disables primary hx-post in Releases mode and restores it on Branch.
	const dlgForm = mkForm({
		connect: 'w/w.php',
		replace: true,
		connectDialogUrl: '/wp-admin/admin.php?page=ran-booster-plugins-create',
	});
	initConnectSelect(dlgForm.form, new AbortController().signal, {
		lookup() {},
	});
	assert.equal(dlgForm.primary.hasAttribute('hx-post'), true);
	dlgForm.setRelSelected(true);
	dlgForm.form.fire('ran-booster:package-source-changed');
	assert.equal(dlgForm.primary.hasAttribute('hx-post'), false);
	dlgForm.setRelSelected(false);
	dlgForm.form.fire('ran-booster:package-source-changed');
	assert.equal(dlgForm.primary.hasAttribute('hx-post'), true);
	assert.ok(calls.processed >= 1);

	// 4. Without ranBoosterOpenDialog, primary strips hx-post and reveals inline replace consent.
	env.window.ranBoosterOpenDialog = undefined;
	const fallback = mkForm({
		connect: 'w/w.php',
		replace: true,
		connectDialogUrl: '/wp-admin/admin.php?page=ran-booster-plugins-create',
	});
	initConnectSelect(fallback.form, new AbortController().signal, {
		lookup() {},
	});
	assert.equal(fallback.primary.hasAttribute('hx-post'), false);
	assert.equal(fallback.confirm.hidden, false);
	assert.equal(fallback.confirmReplace.required, true);
});

test('buildBranchRequestParams and filterBranchRows preserve 0ms local branch filtering and form-associated reads', () => {
	const field = new FakeElement('div');
	field.setAttribute('data-ran-booster-branch-context', 'edit');
	field.setAttribute('data-ran-booster-branch-package-type', 'plugin');
	const branchInput = Object.assign(new FakeElement('input'), {
		value: ' develop ',
	});
	const controls = {
		'.ran-booster-provider-input, [name="ran_booster[provider]"]': {
			value: 'github',
		},
		'.ran-booster-repository-input, [name="ran_booster[repository]"]': {
			value: 'owner/repo',
		},
		'input[name="ran_booster[file]"]': { value: 'demo/demo.php' },
	};
	const form = {
		querySelector: (sel) => controls[sel] ?? null,
		elements: [],
	};
	const params = buildBranchRequestParams(
		form,
		field,
		branchInput,
		'ran_booster_list_branches',
		'nonce-123'
	);
	assert.equal(params.action, 'ran_booster_list_branches');
	assert.equal(params.nonce, 'nonce-123');
	assert.equal(params.branch, 'develop');
	assert.equal(params.provider, 'github');
	assert.equal(params.file, 'demo/demo.php');

	const mkRow = (name) => ({
		hidden: false,
		dataset: { ranBoosterBranchFilterText: name },
		textContent: name,
	});
	const rows = [mkRow('main'), mkRow('develop'), mkRow('release-1.0')];
	const listEl = { hidden: false, querySelectorAll: () => rows };
	const statusEl = Object.assign(new FakeElement('div'), { hidden: true });
	filterBranchRows(listEl, statusEl, 'dev', null);
	assert.deepEqual(
		rows.map((r) => r.hidden),
		[true, false, true]
	);
	assert.equal(listEl.hidden, false);
	filterBranchRows(listEl, statusEl, 'nope', null);
	assert.equal(listEl.hidden, true);
	assert.equal(statusEl.hidden, false);
});
