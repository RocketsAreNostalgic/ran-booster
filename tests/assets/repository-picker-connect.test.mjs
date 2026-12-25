import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const syncStart = source.indexOf(`\tfunction ${name}(`);
	const start =
		syncStart !== -1
			? syncStart
			: source.indexOf(`\tasync function ${name}(`);
	assert.notEqual(start, -1, `${name} must exist.`);
	const bodyStart = source.indexOf(') {', start);
	assert.notEqual(bodyStart, -1, `${name} must have a body.`);
	let depth = 0;
	for (let index = bodyStart + 2; index < source.length; index++) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}' && --depth === 0) {
			return Function(
				...Object.keys(dependencies),
				`"use strict"; return (${source.slice(start, index + 1)});`
			)(...Object.values(dependencies));
		}
	}
	throw new Error(`${name} must be complete.`);
}

const connectMode = loadFunction('connectMode');
const connectLookupMatch = loadFunction('connectLookupMatch');

function option(value, workingCopy = '') {
	return {
		value,
		getAttribute: (name) =>
			name === 'data-working-copy' ? workingCopy : '',
	};
}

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
	// Another subfolder of the same repository is a different package.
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
	// No folder-name guessing: an installed folder named like the repository is not a match.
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
	// Multiple eligible installed packages sharing an Update URI (e.g., monorepo) never auto-pivot.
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
	// Multiple managed packages colliding on provider, repository ID, and subfolder stay ambiguous.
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
	const setDomContent = loadFunction('setDomContent', { document: null });
	const imported = [];
	const target = {
		children: [],
		textContent: 'stale',
		ownerDocument: {
			createElement(tag) {
				return { tagName: tag.toUpperCase(), textContent: '' };
			},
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

	// Plain-text fallback writes textContent verbatim without creating elements.
	assert.equal(setDomContent(target, null, hostile), true);
	assert.equal(target.textContent, hostile);
	assert.deepEqual(target.children, []);

	// Paragraph mode wraps hostile text in a single <p> via textContent.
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

	// Empty paragraph class creates a plain <p> without an empty class property.
	assert.equal(setDomContent(target, null, hostile, ''), true);
	assert.equal('className' in target.children[0], false);
	assert.equal(target.children[0].textContent, hostile);

	// Parsed server fragments clone child nodes into the target document.
	const fragment = { childNodes: [{ tagName: 'LI', textContent: hostile }] };
	assert.equal(setDomContent(target, fragment, 'ignored'), true);
	assert.equal(imported.length, 1);
	assert.equal(target.children[0].imported, true);
	assert.equal(target.children[0].textContent, hostile);

	// Empty fragments clear stale text and report empty.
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
	const postHtmxFragment = loadFunction('postHtmxFragment', {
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

test('initConnectSelect toggles the WordPress.org warning notice on select change without altering option text', () => {
	const announcements = [];
	const initConnectSelect = loadFunction('initConnectSelect', {
		connectMode,
		connectLookupMatch,
		__: (text) => text,
		_x: (text) => text,
		sprintf: (format, ...args) => {
			let index = 0;
			return format.replace(/%(?:\d+\$)?s/g, () =>
				String(args[index++] ?? '')
			);
		},
		Event,
		window: {
			ranBoosterAnnounce: (message, politeness, host) =>
				announcements.push({ message, politeness, host }),
		},
	});

	const makeOption = (value, text, attrs = {}) => ({
		value,
		textContent: text,
		disabled: false,
		getAttribute: (name) => attrs[name] ?? '',
	});
	const noneOption = makeOption('', 'None');
	const wporgOption = makeOption('akismet/akismet.php', 'Akismet', {
		'data-wordpress-org': '1',
	});
	const regularOption = makeOption('custom/custom.php', 'Custom Plugin', {
		'data-wordpress-org': '',
	});
	const wporgWorkingOption = makeOption(
		'akismet-dev/akismet.php',
		'Akismet Dev',
		{
			'data-working-copy': '.git',
			'data-wordpress-org': '1',
		}
	);
	const options = [
		noneOption,
		wporgOption,
		regularOption,
		wporgWorkingOption,
	];

	const listeners = new Map();
	const select = {
		value: '',
		selectedOptions: [noneOption],
		querySelectorAll: (selector) => (selector === 'option' ? options : []),
		addEventListener: (name, handler) => listeners.set(name, handler),
	};
	const wrapper = {
		getAttribute: (name) =>
			name === 'data-ran-booster-connect-type' ? 'plugin' : '[]',
	};
	const wordpressOrgNotice = {
		hidden: true,
		textContent:
			'WordPress.org updates pause while Booster manages this plugin.',
	};
	const workingNotice = { hidden: true };
	const workingText = { textContent: '' };
	const selectors = {
		'[data-ran-booster-connect-select]': select,
		'[data-ran-booster-connect]': wrapper,
		'[data-ran-booster-connect-wordpress-org-notice]': wordpressOrgNotice,
		'[data-ran-booster-connect-working-copy-notice]': workingNotice,
		'[data-ran-booster-connect-working-copy-text]': workingText,
	};
	const form = {
		ownerDocument: {},
		querySelector: (selector) => selectors[selector] ?? null,
		querySelectorAll: () => [],
		addEventListener: () => {},
		getAttribute: () => null,
		removeAttribute: () => {},
	};

	initConnectSelect(form, new AbortController().signal, {
		lookup: () => {},
	});
	assert.equal(wordpressOrgNotice.hidden, true);
	assert.equal(workingNotice.hidden, true);
	assert.equal(announcements.length, 0);

	const choose = (opt) => {
		select.value = opt.value;
		select.selectedOptions = [opt];
		listeners.get('change')();
	};

	choose(wporgOption);
	assert.equal(wordpressOrgNotice.hidden, false);
	assert.equal(workingNotice.hidden, true);
	assert.equal(wporgOption.textContent, 'Akismet');
	assert.equal(announcements.length, 1);
	assert.equal(announcements[0].politeness, 'polite');
	assert.equal(announcements[0].host, wordpressOrgNotice);

	choose(regularOption);
	assert.equal(wordpressOrgNotice.hidden, true);
	assert.equal(regularOption.textContent, 'Custom Plugin');

	choose(wporgWorkingOption);
	assert.equal(wordpressOrgNotice.hidden, false);
	assert.equal(workingNotice.hidden, false);
	assert.equal(wporgWorkingOption.textContent, 'Akismet Dev');

	choose(noneOption);
	assert.equal(wordpressOrgNotice.hidden, true);
	assert.equal(workingNotice.hidden, true);
});
