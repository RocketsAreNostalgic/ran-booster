import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const signature = `\tfunction ${name}(`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, `The shared ${name} function must exist.`);

	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}

	assert.notEqual(end, -1, `The shared ${name} function must be complete.`);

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

function control(className, value = '') {
	return {
		className,
		value,
		matches(selector) {
			return selector === `.${this.className}`;
		},
	};
}

// The form stub mirrors the DOM split the Edit screen relies on:
// querySelector sees descendants only, while elements also lists controls
// associated through the form attribute.
function formFixture({ branch = 'inside' } = {}) {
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
		.filter(([key]) => key !== 'branch' || branch === 'inside')
		.map(([, element]) => element);
	const elements =
		branch === 'missing'
			? descendants
			: descendants.concat(branch === 'outside' ? [controls.branch] : []);
	const appended = [];

	return {
		controls,
		appended,
		form: {
			elements,
			ownerDocument: {
				createElement() {
					return control('');
				},
			},
			querySelector(selector) {
				return (
					descendants.find((element) => element.matches(selector)) ||
					null
				);
			},
			appendChild(element) {
				appended.push(element);
				descendants.push(element);
			},
		},
	};
}

function snapshot(controls) {
	return Object.fromEntries(
		Object.entries(controls).map(([key, element]) => [key, element.value])
	);
}

function selection(calls) {
	return {
		credentialId: 'classic-pat',
		updateProviderForm(form) {
			calls.push(['updateProviderForm', form]);
		},
		selectCredential(select, provider, credentialId) {
			calls.push(['selectCredential', provider, credentialId]);
			select.value = credentialId;
		},
	};
}

const repository = {
	locator: 'RocketsAreNostalgic/booster-fixture-plugin',
	provider: 'gh',
	provider_repository_id: '1315521150',
	default_branch: 'main',
};

for (const branch of ['inside', 'outside']) {
	test(`selection updates every control without public_lookup_profile_id when the branch input is ${branch} the form`, () => {
		const fixture = formFixture({ branch });
		const calls = [];

		const result = applyRepositorySelection(
			fixture.form,
			repository,
			selection(calls)
		);

		assert.equal(result, fixture.controls.repository);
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

test('selection leaves the form unchanged when the branch input is missing', () => {
	const fixture = formFixture({ branch: 'missing' });
	const before = snapshot(fixture.controls);
	const calls = [];

	const result = applyRepositorySelection(
		fixture.form,
		repository,
		selection(calls)
	);

	assert.equal(result, null);
	assert.deepEqual(snapshot(fixture.controls), before);
	assert.deepEqual(calls, []);
	assert.deepEqual(fixture.appended, []);
});

test('form controls resolve through the form attribute association', () => {
	const fixture = formFixture({ branch: 'outside' });

	assert.equal(
		findFormControl(fixture.form, '.ran-booster-branch-input'),
		fixture.controls.branch
	);
	assert.equal(
		findFormControl(fixture.form, '.ran-booster-repository-input'),
		fixture.controls.repository
	);
	assert.equal(findFormControl(fixture.form, '.missing'), null);
	assert.equal(findFormControl(null, '.ran-booster-branch-input'), null);
	assert.equal(
		repositorySelectionControls(formFixture({ branch: 'missing' }).form),
		null
	);
});

test('a locked Edit form with a readonly repository input still takes a selection', () => {
	const readonly = control('ran-booster-repository-input', 'acme/fixed');
	readonly.readOnly = true;
	const hiddenProvider = control('ran-booster-provider-input', 'gh');
	const branch = control('ran-booster-branch-input', 'main');
	const form = {
		querySelector: (selector) =>
			[readonly, hiddenProvider, branch].find((item) =>
				item.matches(selector)
			) ?? null,
		elements: [],
	};

	const controls = repositorySelectionControls(form);
	assert.equal(controls?.provider, hiddenProvider);
	assert.equal(controls?.repository, readonly);
});

test('selecting a repository collapses the inline list, shows Repository found., and dispatches context change', () => {
	const start = source.indexOf('\t\tfunction selectRepository(');
	const end = source.indexOf('\t\tfunction runRepositoryLookup(', start);

	assert.notEqual(start, -1);
	assert.notEqual(end, -1);

	const body = source.slice(start, end);

	assert.match(body, /applyRepositorySelection\(/);
	assert.match(body, /hideInlinePanel\(form, els\);/);
	assert.match(body, /showLookupFound\(form, els\);/);
	assert.match(
		body,
		/dispatchRepositoryContextChanged\(form, 'picker', \{\s*found: true,\s*repository,\s*\}\);/
	);
	assert.match(body, /repositoryInput\.focus\?\.\(\);/);
});

test('hidden credential input created when no select exists does not throw in updateProviderForm or selectCredential', () => {
	function loadNestedFunction(name, dependencies = {}) {
		const signature = `\t\tfunction ${name}(`;
		const start = source.indexOf(signature);
		assert.notEqual(start, -1, `The ${name} function must exist.`);
		let depth = 0;
		let end = -1;
		for (
			let index = source.indexOf('{', start);
			index < source.length;
			index++
		) {
			if (source[index] === '{') {
				depth += 1;
			} else if (source[index] === '}') {
				depth -= 1;
				if (depth === 0) {
					end = index + 1;
					break;
				}
			}
		}
		assert.notEqual(end, -1, `The ${name} function must be complete.`);
		return Function(
			...Object.keys(dependencies),
			`"use strict"; return (${source.slice(start, end)});`
		)(...Object.values(dependencies));
	}

	const selectCredential = loadNestedFunction('selectCredential');
	const updateProviderForm = loadNestedFunction('updateProviderForm', {
		findFormControl,
		getFormProvider: () => ({
			code: 'gh',
			repository_url_base: 'https://github.com/',
		}),
		updateRepositoryPickerAvailability() {},
		updateDeploymentPolicyAvailability() {},
		updateProviderTrustNotice() {},
		updateCredentialHint() {},
		formLookupElements: () => ({}),
		getLookupState: () => ({}),
		clearLookupStatus() {},
		clearAutoFilledBranch() {
			return false;
		},
		notifyBranchAutoChange() {},
		clearFieldValidityError() {},
		hideInlinePanel() {},
		dispatchRepositoryContextChanged() {},
	});

	const fixture = formFixture({ branch: 'inside' });
	// Remove the pre-existing credential control so applyRepositorySelection creates a hidden <input>.
	const filtered = fixture.form.elements.filter(
		(el) => el !== fixture.controls.credential
	);
	fixture.form.elements = filtered;
	const origQuery = fixture.form.querySelector;
	fixture.form.querySelector = (selector) => {
		if (selector === '.ran-booster-credential-input') {
			return fixture.appended[0] || null;
		}
		return origQuery(selector);
	};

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
				constructor(type, options) {
					this.type = type;
					this.bubbles = options.bubbles;
					this.detail = options.detail;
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
