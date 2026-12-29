import assert from 'node:assert/strict';
import test from 'node:test';
import { loadFunction, readAsset, sprintf } from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const connectMode = loadFunction(source, 'connectMode');
const connectLookupMatch = loadFunction(source, 'connectLookupMatch');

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

test('the Connect choice decides between install, link only and replace', () => {
	assert.equal(connectMode(null), '');
	assert.equal(connectMode(option('')), '');
	assert.equal(connectMode(option('widget/widget.php', '.git')), 'working');
	assert.equal(connectMode(option('widget/widget.php')), 'replace');
});

test('a managed repository matches on provider, repository ID and subfolder only', () => {
	assert.deepEqual(
		connectLookupMatch(choices, managed, repository, '/packages/widget/'),
		{ kind: 'managed', name: 'Widget', url: managed[0].url }
	);
	assert.deepEqual(connectLookupMatch(choices, managed, repository, ''), {
		kind: 'installed',
		identifier: 'widget/widget.php',
	});
	assert.equal(
		connectLookupMatch(
			[],
			managed,
			{ ...repository, provider: 'gitlab' },
			'packages/widget'
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			[],
			managed,
			{ ...repository, provider_repository_id: '' },
			'packages/widget'
		),
		null
	);
});

test('an installed package matches only through the repository its Update URI names', () => {
	assert.equal(
		connectLookupMatch(
			choices,
			[],
			{ ...repository, locator: 'owner/widget-pro' },
			''
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			choices,
			[],
			{ ...repository, provider: 'bitbucket' },
			''
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			[{ identifier: 'widget/widget.php', provider: '', repository: '' }],
			[],
			repository,
			''
		),
		null
	);
	assert.equal(connectLookupMatch(choices, managed, null, ''), null);
	assert.equal(
		connectLookupMatch(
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
			''
		),
		null
	);
	assert.equal(
		connectLookupMatch(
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
			'packages/widget'
		),
		null
	);
});

test('repository picker eliminates raw innerHTML, outerHTML, and insertAdjacentHTML access', () => {
	assert.doesNotMatch(
		source,
		/\.(?:innerHTML|outerHTML|insertAdjacentHTML)\b/
	);
});

test('setDomContent renders hostile strings strictly as plain text and clones parsed fragments safely', () => {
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
	assert.equal(target.children.length, 1);
	assert.equal(target.children[0].tagName, 'P');
	assert.equal(
		target.children[0].className,
		'ran-booster-repository-lookup__busy'
	);
	assert.equal(target.children[0].textContent, hostile);

	assert.equal(setDomContent(target, null, hostile, ''), true);
	assert.equal('className' in target.children[0], false);
	assert.equal(target.children[0].textContent, hostile);

	const fragment = { childNodes: [{ tagName: 'LI', textContent: hostile }] };
	assert.equal(setDomContent(target, fragment, 'ignored'), true);
	assert.equal(imported.length, 1);
	assert.equal(target.children[0].imported, true);
	assert.equal(target.children[0].textContent, hostile);

	assert.equal(setDomContent(target, { childNodes: [] }), false);
	assert.equal(target.textContent, '');
});

test('postHtmxFragment parses via DOMParser, checks markers, and strips script nodes', async () => {
	let removedScripts = 0;
	const candidate = {
		getAttribute: (attr) =>
			attr === 'data-ran-booster-picker-response' ? '1' : null,
		querySelectorAll: (selector) =>
			selector === 'script'
				? [{ remove: () => (removedScripts += 1) }]
				: [],
	};
	const postHtmxFragment = loadFunction(source, 'postHtmxFragment', {
		window: {
			fetch: async () => ({
				ok: true,
				status: 200,
				text: async () =>
					'<div data-ran-booster-picker-response="1"><script>alert(1)</script></div>',
			}),
			DOMParser: class {
				parseFromString() {
					return { body: { firstElementChild: candidate } };
				}
			},
		},
	});

	const matched = await postHtmxFragment(
		'/wp-admin/admin-ajax.php',
		{ action: 'ran_booster_list_repositories' },
		'data-ran-booster-picker-response'
	);
	assert.equal(matched.ok, true);
	assert.equal(matched.root, candidate);
	assert.equal(removedScripts, 1);

	const rejected = await postHtmxFragment(
		'/wp-admin/admin-ajax.php',
		{},
		'data-ran-booster-branch-response'
	);
	assert.equal(rejected.root, null);
});

test('initConnectSelect toggles WordPress.org warning and exec copy on change without page-load announcements or option mutation', () => {
	const spoken = [];
	const initConnectSelect = loadFunction(source, 'initConnectSelect', {
		connectMode,
		connectLookupMatch,
		__: (t) => t,
		_x: (t) => t,
		sprintf,
		Event,
		window: { ranBoosterAnnounce: (...args) => spoken.push(args) },
	});
	const opt = (value, textContent, a = {}) => ({
		value,
		textContent,
		disabled: false,
		getAttribute: (k) => a[k] ?? '',
	});
	const none = opt('', 'None');
	const wporg = opt('akismet/akismet.php', 'Akismet', {
		'data-wordpress-org': '1',
	});
	const regular = opt('custom/custom.php', 'Custom');
	const wporgWc = opt('akismet-wc/akismet.php', 'Akismet WC', {
		'data-working-copy': '.git',
		'data-wordpress-org': '1',
	});
	let onChange;
	const select = {
		value: wporg.value,
		selectedOptions: [wporg],
		querySelectorAll: () => [none, wporg, regular, wporgWc],
		addEventListener: (e, h) => e === 'change' && (onChange = h),
	};
	const exec = { hidden: true, textContent: ' Exec.' };
	const working = { hidden: true };
	const notice = {
		hidden: true,
		textContent: 'Base. Exec.',
		querySelector: (s) =>
			s.includes('exec') ? exec : { textContent: 'Base.' },
	};
	const els = {
		'[data-ran-booster-connect-select]': select,
		'[data-ran-booster-connect]': {
			getAttribute: (k) => (k.endsWith('type') ? 'plugin' : '[]'),
		},
		'[data-ran-booster-connect-wordpress-org-notice]': notice,
		'[data-ran-booster-connect-working-copy-notice]': working,
		'[data-ran-booster-connect-working-copy-text]': { textContent: '' },
	};
	const form = {
		ownerDocument: {},
		querySelector: (s) => els[s] ?? null,
		querySelectorAll: () => [],
		addEventListener: () => {},
		getAttribute: () => null,
		removeAttribute: () => {},
	};

	const state = (o) => [
		notice.hidden,
		exec.hidden,
		working.hidden,
		o.textContent,
		spoken.length,
	];
	const pick = (o) => {
		select.value = o.value;
		select.selectedOptions = [o];
		onChange();
	};
	initConnectSelect(form, new AbortController().signal, { lookup: () => {} });
	assert.deepEqual(state(wporg), [false, false, true, 'Akismet', 0]);
	pick(regular);
	assert.deepEqual(state(regular), [true, true, true, 'Custom', 0]);
	pick(wporg);
	assert.deepEqual(state(wporg), [false, false, true, 'Akismet', 1]);
	assert.deepEqual(spoken[0].slice(0, 2), ['Base. Exec.', 'polite']);
	pick(regular);
	pick(wporgWc);
	assert.deepEqual(state(wporgWc), [false, true, false, 'Akismet WC', 2]);
	assert.equal(spoken[1][0], 'Base.');
	pick(wporg);
	assert.deepEqual(state(wporg), [false, false, true, 'Akismet', 3]);
	assert.deepEqual(spoken[2].slice(0, 2), [' Exec.', 'polite']);
	assert.equal(spoken[2][2], notice);
	pick(wporg);
	pick(wporgWc);
	assert.deepEqual(state(wporgWc), [false, true, false, 'Akismet WC', 3]);
	pick(none);
	assert.deepEqual(state(none), [true, true, true, 'None', 3]);
});
