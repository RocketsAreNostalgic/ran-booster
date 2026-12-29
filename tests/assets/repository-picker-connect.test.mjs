// Non-E2E pure logic, XSS sanitization, and speech-delta tests for
// assets/ran-booster-repository-picker.js (visible WordPress.org and working-copy
// notices are covered by cat5-wordpress-org-branch-only-connect-warning and J13/J15).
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

test('repository picker eliminates raw HTML sinks, renders hostile strings as plain text, and strips script nodes', async () => {
	assert.doesNotMatch(
		source,
		/\.(?:innerHTML|outerHTML|insertAdjacentHTML)\b/
	);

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

	assert.equal(setDomContent(target, null, hostile, ''), true);
	assert.equal('className' in target.children[0], false);

	assert.equal(
		setDomContent(
			target,
			{ childNodes: [{ tagName: 'LI', textContent: hostile }] },
			'ignored'
		),
		true
	);
	assert.equal(imported.length, 1);
	assert.equal(target.children[0].imported, true);
	assert.equal(setDomContent(target, { childNodes: [] }), false);
	assert.equal(target.textContent, '');

	let removedScripts = 0;
	const candidate = {
		getAttribute: (a) =>
			a === 'data-ran-booster-picker-response' ? '1' : null,
		querySelectorAll: (sel) =>
			sel === 'script' ? [{ remove: () => (removedScripts += 1) }] : [],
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

test('initConnectSelect announces WordPress.org warning deltas without page-load speech or option mutation', () => {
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
	const [none, wporg, regular, wporgWc] = [
		opt('', 'None'),
		opt('akismet/akismet.php', 'Akismet', { 'data-wordpress-org': '1' }),
		opt('custom/custom.php', 'Custom'),
		opt('akismet-wc/akismet.php', 'Akismet WC', {
			'data-working-copy': '.git',
			'data-wordpress-org': '1',
		}),
	];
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
	const pick = (o) => {
		select.value = o.value;
		select.selectedOptions = [o];
		onChange();
	};
	initConnectSelect(form, new AbortController().signal, { lookup: () => {} });
	assert.deepEqual(
		[
			notice.hidden,
			exec.hidden,
			working.hidden,
			wporg.textContent,
			spoken.length,
		],
		[false, false, true, 'Akismet', 0]
	);
	pick(regular);
	pick(wporg);
	assert.deepEqual(spoken[0].slice(0, 2), ['Base. Exec.', 'polite']);
	pick(regular);
	pick(wporgWc);
	assert.equal(spoken[1][0], 'Base.');
	pick(wporg);
	assert.deepEqual(spoken[2], [' Exec.', 'polite', notice]);
	pick(wporg);
	pick(wporgWc);
	assert.equal(spoken.length, 3);
	pick(none);
	assert.equal(notice.hidden, true);
});
