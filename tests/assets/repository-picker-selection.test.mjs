// Non-E2E form-associated control, inline browse-list selection, hidden-credential,
// and context-event tests for assets/ran-booster-repository-picker.js
// (standard branch='inside' create-form lookup is covered by J03, J12, and J16).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	extractFunctionSource,
	loadFunction,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const findFormControl = loadFunction(source, 'findFormControl');
const repositorySelectionControls = loadFunction(
	source,
	'repositorySelectionControls',
	{ findFormControl }
);
const applyRepositorySelection = loadFunction(
	source,
	'applyRepositorySelection',
	{ repositorySelectionControls }
);

const control = (className, value = '', extra = {}) => ({
	className,
	value,
	...extra,
	matches(selector) {
		return selector === `.${this.className}`;
	},
});

function formFixture({ branch = 'outside', withCredential = true } = {}) {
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

test('selection updates form-associated controls when branch is outside the form, ignores missing branch, and resolves readonly controls', () => {
	const outside = formFixture({ branch: 'outside' });
	const calls = [];
	assert.equal(
		applyRepositorySelection(outside.form, repository, selection(calls)),
		outside.controls.repository
	);
	assert.deepEqual(snapshot(outside.controls), {
		repository: 'RocketsAreNostalgic/booster-fixture-plugin',
		branch: 'main',
		credential: 'classic-pat',
		provider: 'gh',
		providerRepositoryId: '1315521150',
		identitySource: 'picker',
	});
	assert.deepEqual(calls, [
		['updateProviderForm', outside.form],
		['selectCredential', 'gh', 'classic-pat'],
	]);
	assert.deepEqual(outside.appended, []);
	assert.equal(
		findFormControl(outside.form, '.ran-booster-branch-input'),
		outside.controls.branch
	);
	assert.equal(findFormControl(outside.form, '.missing'), null);
	assert.equal(findFormControl(null, '.ran-booster-branch-input'), null);

	const missing = formFixture({ branch: 'missing' });
	const before = snapshot(missing.controls);
	const missingCalls = [];
	assert.equal(
		applyRepositorySelection(
			missing.form,
			repository,
			selection(missingCalls)
		),
		null
	);
	assert.deepEqual(snapshot(missing.controls), before);
	assert.deepEqual(missingCalls, []);
	assert.equal(repositorySelectionControls(missing.form), null);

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
	const body = extractFunctionSource(source, 'selectRepository', {
		indent: '\t\t',
	});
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
	const selectCredential = loadFunction(
		source,
		'selectCredential',
		{},
		{ indent: '\t\t' }
	);
	const updateProviderForm = loadFunction(
		source,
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
		{ indent: '\t\t' }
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
	const dispatch = loadFunction(source, 'dispatchRepositoryContextChanged', {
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

test('restoreReturnFromCredentialScreen preserves return_repository on failed release install redirects while cleaning credential returns', () => {
	const replaced = [];
	const run = (href) => {
		replaced.length = 0;
		const restore = loadFunction(
			source,
			'restoreReturnFromCredentialScreen',
			{
				window: {
					location: { href },
					history: {
						state: null,
						replaceState: (_s, _t, next) => replaced.push(next),
					},
				},
				URL,
				pickerStorage: null,
				getCurrentCreatePageSlug: () => 'ran-booster-plugins-create',
				readInstallReturnState: () => null,
				clearInstallReturnState: () => {},
				findFormControl: () => null,
				getFormProvider: () => null,
				selectCredential: () => {},
				triggerLookupAction: () => {},
			},
			{ indent: '\t\t' }
		);
		restore({
			getAttribute: (name) =>
				name === 'data-ran-booster-package-create' ? '1' : null,
		});
		return [...replaced];
	};

	assert.deepEqual(
		run(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&provider=gh&return_repository=owner%2Fexample&return_credential_id=cred_1&ran_booster_release_result=release_unavailable&ran_booster_release_success=0&ran_booster_release_result_nonce=tok'
		),
		[]
	);
	assert.deepEqual(
		run(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&credential_saved=cred_1&return_repository=owner%2Fexample'
		),
		[
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
		]
	);
});
