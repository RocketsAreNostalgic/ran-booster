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
});
