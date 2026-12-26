import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);
const legacySource = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `The shared ${name} function must exist.`);
	let depth = 0;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}' && --depth === 0) {
			return Function(
				...Object.keys(dependencies),
				`"use strict"; return (${source.slice(start, i + 1)});`
			)(...Object.values(dependencies));
		}
	}
	assert.fail(`The shared ${name} function must be complete.`);
}

test('repository picker initializes only from its dedicated asset and avoids legacy lookup controls', () => {
	assert.match(source, /window\.wp\.domReady\(initRepositoryPicker\)/);
	assert.doesNotMatch(legacySource, /initRepositoryPicker/);
	for (const forbidden of [
		/public_lookup_profile_id/,
		/public_lookup_identity/,
		/ran-booster-public-lookup-profile-input/,
		/ran-booster-repository-picker__credential/,
		/ran-booster-repository-picker__public-profile/,
		/All configured credentials/,
		/activeProvider\.code\s*===\s*['"](?:gh|bb)['"]/,
	]) {
		assert.doesNotMatch(source, forbidden);
	}
	assert.match(source, /ranBoosterPickerPartialMessage/);
});

test('provider switching toggles Automatic policy and Look up browse capability from provider metadata', () => {
	const updatePolicy = loadFunction('updateDeploymentPolicyAvailability');
	const automatic = { disabled: false, value: 'automatic' };
	const select = {
		options: [{ disabled: false, value: 'manual' }, automatic],
		value: 'automatic',
	};
	const policyForm = {
		querySelector: (selector) =>
			selector.includes('ran-booster-deployment-policy-input')
				? select
				: null,
	};

	updatePolicy(policyForm, { code: 'fixture-provider', webhooks: false });
	assert.equal(automatic.disabled, true);
	assert.equal(select.value, 'manual');

	updatePolicy(policyForm, { code: 'gh', webhooks: true });
	assert.equal(automatic.disabled, false);
	assert.equal(select.value, 'manual');

	const updatePicker = loadFunction('updateRepositoryPickerAvailability', {
		__: (message) => message,
	});
	const attrs = new Map();
	const button = {
		disabled: false,
		hidden: false,
		title: '',
		hasAttribute: () => false,
		setAttribute: (name, value) => attrs.set(name, value),
	};
	const pickerForm = {
		querySelector: (selector) =>
			selector === '.ran-booster-open-repository-picker' ? button : null,
	};

	updatePicker(pickerForm, {
		code: 'fixture-provider',
		available: true,
		browse: false,
	});
	assert.equal(button.disabled, false);
	assert.equal(button.hidden, false);
	assert.equal(attrs.get('data-ran-booster-browse-available'), '0');

	updatePicker(pickerForm, { code: 'bb', available: true, browse: true });
	assert.equal(button.disabled, false);
	assert.equal(button.hidden, false);
	assert.equal(attrs.get('data-ran-booster-browse-available'), '1');

	updatePicker(pickerForm, {
		code: 'missing',
		available: false,
		browse: false,
	});
	assert.equal(button.disabled, true);
	assert.equal(button.hidden, true);
});

test('provider switching updates credential example, permission hint, aria-describedby, and trust notice', () => {
	const findFormControl = loadFunction('findFormControl');
	const updateHint = loadFunction('updateCredentialHint', {
		findFormControl,
		__: (message) => message,
		sprintf: (format, arg) => format.replace('%s', arg),
	});
	const help = { textContent: '' };
	const permission = {
		id: 'ran-booster-credential-permission-hint',
		textContent: '',
		hidden: true,
	};
	const describedBy = new Map([
		['aria-describedby', 'ran-booster-credential-id-help'],
	]);
	const credentialSelect = {
		getAttribute: (name) => describedBy.get(name) ?? null,
		setAttribute: (name, value) => describedBy.set(name, value),
	};
	const trustText = { textContent: '' };
	const trustNotice = {
		hidden: true,
		querySelector: (selector) =>
			selector === '[data-ran-booster-provider-trust-notice-text]'
				? trustText
				: null,
	};
	const form = {
		querySelector: (selector) =>
			({
				'[data-ran-booster-credential-help]': help,
				'[data-ran-booster-credential-permission-hint]': permission,
				'.ran-booster-credential-input': credentialSelect,
				'[data-ran-booster-provider-trust-notice]': trustNotice,
			})[selector] ?? null,
	};

	updateHint(form, {
		code: 'bb',
		credential_example: 'an access token',
		credential_permission_hint:
			'Reads the repository. Needs Repositories: Read.',
	});
	assert.equal(help.textContent, 'Credential (for example, an access token)');
	assert.equal(
		permission.textContent,
		'Reads the repository. Needs Repositories: Read.'
	);

	updateHint(form, {
		code: 'gh',
		credential_example: 'a personal access token',
		credential_permission_hint:
			'Reads the repository. Needs Contents: read.',
	});
	assert.equal(
		help.textContent,
		'Credential (for example, a personal access token)'
	);
	assert.equal(
		permission.textContent,
		'Reads the repository. Needs Contents: read.'
	);
	assert.equal(permission.hidden, false);
	assert.equal(
		describedBy.get('aria-describedby'),
		'ran-booster-credential-id-help ran-booster-credential-permission-hint'
	);

	updateHint(form, null);
	assert.equal(help.textContent, 'Credential (for example, an access token)');
	assert.equal(permission.hidden, true);
	assert.equal(
		describedBy.get('aria-describedby'),
		'ran-booster-credential-id-help'
	);

	const updateTrust = loadFunction('updateProviderTrustNotice');
	const bbNotice =
		'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';
	updateTrust(form, { code: 'bb', trust_notice: bbNotice });
	assert.equal(trustNotice.hidden, false);
	assert.equal(trustText.textContent, bbNotice);

	for (const provider of [{ code: 'gh', trust_notice: null }, null]) {
		updateTrust(form, provider);
		assert.equal(trustNotice.hidden, true);
		assert.equal(trustText.textContent, '');
	}
});

test('repository filtering preserves bounded partial-results warnings and Core JS translations', () => {
	const status = loadFunction('repositoryResultStatus', {
		_n: (single, plural, count) => (count === 1 ? single : plural),
		sprintf: (message, count) => message.replace('%d', String(count)),
	});
	const warning =
		'Some repositories are shown. The provider request limit was reached.';

	assert.equal(status(3, warning), `3 repositories. ${warning}`);
	assert.equal(status(1, warning), `1 repository. ${warning}`);
	assert.equal(status(0, ''), '0 repositories');

	const translated = loadFunction('repositoryResultStatus', {
		_n: (_s, _p, count) => (count > 1 ? '%d dépôts' : '%d dépôt'),
		sprintf: (message, count) => message.replace('%d', String(count)),
	});
	assert.equal(translated(1, ''), '1 dépôt');
	assert.equal(translated(3, ''), '3 dépôts');

	assert.match(source, /repositoryResultStatus\(\s*visible,/);
	assert.match(source, /__\(\s*'Checking repository…',\s*'ran-booster'\s*\)/);
	assert.match(source, /__\(\s*'Repository found\.',\s*'ran-booster'\s*\)/);
});
