import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}, indent = '\t') {
	const start = source.indexOf(`${indent}function ${name}(`);
	assert.notEqual(start, -1, `The ${name} function must exist.`);
	let depth = 0;
	let end = -1;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}') {
			depth -= 1;
		}
		if (depth === 0) {
			end = i + 1;
			break;
		}
	}
	assert.notEqual(end, -1, `The ${name} function must be complete.`);
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

const findFormControl = loadFunction('findFormControl');
const repositorySelectionControls = loadFunction(
	'repositorySelectionControls',
	{ findFormControl }
);
const applyRepositorySelection = loadFunction('applyRepositorySelection', {
	repositorySelectionControls,
});

const control = (className, value = '', extra = {}) => ({
	className,
	value,
	...extra,
	matches(selector) {
		return selector === `.${this.className}`;
	},
});

// Mirrors the Edit screen DOM split: querySelector sees descendants only, while
// form.elements also exposes controls associated via the `form` attribute.
function formFixture({ branch = 'inside', withCredential = true } = {}) {
	const controls = {
		repository: control('ran-booster-repository-input', 'old/repo'),
		branch: control('ran-booster-branch-input', 'old-branch'),
		credential: control('ran-booster-credential-input', 'old-credential'),
		provider: control('ran-booster-provider-input', 'gh'),
		providerRepositoryId: control(
			'ran-booster-provider-repository-id-input',
			'111'
		),
		identitySource: control(
			'ran-booster-provider-repository-identity-source-input',
			'stored'
		),
	};
	const descendants = Object.entries(controls)
		.filter(
			([key]) =>
				(key !== 'branch' || branch === 'inside') &&
				(key !== 'credential' || withCredential)
		)
		.map(([, element]) => element);
	const elements =
		branch === 'outside'
			? descendants.concat(controls.branch)
			: [...descendants];
	const appended = [];

	return {
		controls,
		appended,
		form: {
			elements,
			ownerDocument: { createElement: () => control('') },
			querySelector: (selector) =>
				descendants.find((element) => element.matches(selector)) ||
				null,
			appendChild(element) {
				appended.push(element);
				descendants.push(element);
			},
		},
	};
}

const snapshot = (controls) =>
	Object.fromEntries(
		Object.entries(controls).map(([key, element]) => [key, element.value])
	);

const repository = {
	locator: 'RocketsAreNostalgic/booster-fixture-plugin',
	provider: 'gh',
	provider_repository_id: '1315521150',
	default_branch: 'main',
};

const selection = (calls) => ({
	credentialId: 'classic-pat',
	updateProviderForm: (form) => calls.push(['updateProviderForm', form]),
	selectCredential(select, provider, credentialId) {
		calls.push(['selectCredential', provider, credentialId]);
		select.value = credentialId;
	},
});

for (const branch of ['inside', 'outside']) {
	test(`selection updates every control without public_lookup_profile_id when branch is ${branch} the form`, () => {
		const fixture = formFixture({ branch });
		const calls = [];

		assert.equal(
			applyRepositorySelection(
				fixture.form,
				repository,
				selection(calls)
			),
			fixture.controls.repository
		);
		assert.deepEqual(snapshot(fixture.controls), {
			repository: 'RocketsAreNostalgic/booster-fixture-plugin',
			branch: 'main',
			credential: 'classic-pat',
			provider: 'gh',
			providerRepositoryId: '1315521150',
			identitySource: 'picker',
		});
		assert.deepEqual(calls, [
			['updateProviderForm', fixture.form],
			['selectCredential', 'gh', 'classic-pat'],
		]);
		assert.deepEqual(fixture.appended, []);
	});
}

test('selection leaves the form unchanged when branch is missing, and resolves form-associated and readonly controls', () => {
	const missing = formFixture({ branch: 'missing' });
	const before = snapshot(missing.controls);
	const calls = [];
	assert.equal(
		applyRepositorySelection(missing.form, repository, selection(calls)),
		null
	);
	assert.deepEqual(snapshot(missing.controls), before);
	assert.deepEqual(calls, []);
	assert.deepEqual(missing.appended, []);
	assert.equal(repositorySelectionControls(missing.form), null);

	const outside = formFixture({ branch: 'outside' });
	assert.equal(
		findFormControl(outside.form, '.ran-booster-branch-input'),
		outside.controls.branch
	);
	assert.equal(
		findFormControl(outside.form, '.ran-booster-repository-input'),
		outside.controls.repository
	);
	assert.equal(findFormControl(outside.form, '.missing'), null);
	assert.equal(findFormControl(null, '.ran-booster-branch-input'), null);

	const readonly = control('ran-booster-repository-input', 'acme/fixed', {
		readOnly: true,
	});
	const hiddenProvider = control('ran-booster-provider-input', 'gh');
	const branch = control('ran-booster-branch-input', 'main');
	const lockedControls = repositorySelectionControls({
		elements: [],
		querySelector: (selector) =>
			[readonly, hiddenProvider, branch].find((item) =>
				item.matches(selector)
			) ?? null,
	});
	assert.equal(lockedControls?.provider, hiddenProvider);
	assert.equal(lockedControls?.repository, readonly);
});

test('selecting a repository collapses the inline list, shows Repository found., and dispatches context change', () => {
	const start = source.indexOf('\t\tfunction selectRepository(');
	const end = source.indexOf('\t\tfunction runRepositoryLookup(', start);
	assert.notEqual(start, -1);
	assert.notEqual(end, -1);
	const body = source.slice(start, end);

	for (const pattern of [
		/applyRepositorySelection\(/,
		/hideInlinePanel\(form, els\);/,
		/showLookupFound\(form, els\);/,
		/dispatchRepositoryContextChanged\(form, 'picker', \{\s*found: true,\s*repository,\s*\}\);/,
		/repositoryInput\.focus\?\.\(\);/,
	]) {
		assert.match(body, pattern);
	}
});

test('hidden credential input created when no select exists works in updateProviderForm and selectCredential', () => {
	const noop = () => {};
	const selectCredential = loadFunction('selectCredential', {}, '\t\t');
	const updateProviderForm = loadFunction(
		'updateProviderForm',
		{
			findFormControl,
			getFormProvider: () => ({
				code: 'gh',
				repository_url_base: 'https://github.com/',
			}),
			updateRepositoryPickerAvailability: noop,
			updateDeploymentPolicyAvailability: noop,
			updateProviderTrustNotice: noop,
			updateCredentialHint: noop,
			formLookupElements: () => ({}),
			resetRepositoryLookupContext: noop,
			dispatchRepositoryContextChanged: noop,
		},
		'\t\t'
	);

	const fixture = formFixture({ branch: 'inside', withCredential: false });
	const result = applyRepositorySelection(fixture.form, repository, {
		credentialId: 'classic-pat',
		updateProviderForm,
		selectCredential,
	});

	assert.equal(result, fixture.controls.repository);
	assert.equal(fixture.appended.length, 1);
	assert.equal(fixture.appended[0].type, 'hidden');
	assert.equal(fixture.appended[0].value, 'classic-pat');

	updateProviderForm(fixture.form, true);
	assert.equal(fixture.appended[0].value, '');
});

test('dispatchRepositoryContextChanged includes reason, found state, and optional repository payload', () => {
	const dispatched = [];
	const attributes = new Map([['data-ran-booster-repository-found', '1']]);
	const form = {
		getAttribute: (name) => attributes.get(name) ?? null,
		dispatchEvent: (event) => dispatched.push(event),
	};
	const dispatch = loadFunction('dispatchRepositoryContextChanged', {
		window: {
			CustomEvent: class {
				constructor(type, { bubbles, detail }) {
					Object.assign(this, { type, bubbles, detail });
				}
			},
		},
	});

	dispatch(form, 'lookup', {
		found: true,
		repository: { locator: 'acme/widget', default_branch: 'main' },
	});
	assert.equal(dispatched.length, 1);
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
