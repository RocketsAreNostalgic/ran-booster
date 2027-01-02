// Unit contracts for 0ms local repository filtering, form-associated controls,
// context events, and credential-return session/URL handling in ran-booster-repository-picker.js.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	FakeElement,
	loadFunction,
	readAsset,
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
