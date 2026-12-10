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

function fixture() {
	const automatic = {
		disabled: false,
		value: 'automatic',
	};
	const manual = {
		disabled: false,
		value: 'manual',
	};
	const form = {
		querySelector(selector) {
			return selector.includes('ran-booster-deployment-policy-input')
				? select
				: null;
		},
	};
	const select = {
		options: [manual, automatic],
		value: 'automatic',
	};

	return { automatic, form, select };
}

function pickerFixture() {
	const attributes = new Map();
	const button = {
		disabled: false,
		hidden: false,
		title: '',
		hasAttribute: () => false,
		setAttribute(name, value) {
			attributes.set(name, value);
		},
	};
	const form = {
		querySelector(selector) {
			return selector === '.ran-booster-open-repository-picker'
				? button
				: null;
		},
	};

	return { attributes, button, form };
}

test('repository picker initializes only from its dedicated asset', () => {
	assert.match(source, /onDomReady\(initRepositoryPicker\)/);
	assert.doesNotMatch(legacySource, /initRepositoryPicker/);
});

test('provider switching disables Automatic and falls back to Manual without webhook support', () => {
	const update = loadFunction('updateDeploymentPolicyAvailability');
	const { automatic, form, select } = fixture();

	update(form, { code: 'fixture-provider', webhooks: false });

	assert.equal(automatic.disabled, true);
	assert.equal(select.value, 'manual');
});

test('provider switching enables Automatic without changing Manual selection', () => {
	const update = loadFunction('updateDeploymentPolicyAvailability');
	const { automatic, form, select } = fixture();

	select.value = 'manual';
	automatic.disabled = true;
	update(form, { code: 'gh', webhooks: true });

	assert.equal(automatic.disabled, false);
	assert.equal(select.value, 'manual');
});

test('provider switching keeps Look up available and marks browse capability accurately', () => {
	const update = loadFunction('updateRepositoryPickerAvailability', {
		__: (message) => message,
	});
	const { attributes, button, form } = pickerFixture();

	update(form, { code: 'fixture-provider', available: true, browse: false });
	assert.equal(button.disabled, false);
	assert.equal(button.hidden, false);
	assert.equal(attributes.get('data-ran-booster-browse-available'), '0');

	update(form, { code: 'bb', available: true, browse: true });
	assert.equal(button.disabled, false);
	assert.equal(button.hidden, false);
	assert.equal(attributes.get('data-ran-booster-browse-available'), '1');

	update(form, { code: 'missing', available: false, browse: false });
	assert.equal(button.disabled, true);
	assert.equal(button.hidden, true);
});

test('provider switching updates credential example and permission hint from provider metadata', () => {
	const findFormControl = loadFunction('findFormControl');
	const update = loadFunction('updateCredentialHint', {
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
	const form = {
		querySelector(selector) {
			if (selector === '[data-ran-booster-credential-help]') {
				return help;
			}
			if (selector === '[data-ran-booster-credential-permission-hint]') {
				return permission;
			}
			if (selector === '.ran-booster-credential-input') {
				return credentialSelect;
			}
			return null;
		},
	};

	update(form, {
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

	update(form, {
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
	assert.equal(permission.hidden, false);

	update(form, null);
	assert.equal(help.textContent, 'Credential (for example, an access token)');
	assert.equal(permission.hidden, true);
	assert.equal(
		describedBy.get('aria-describedby'),
		'ran-booster-credential-id-help'
	);
});

test('provider switching toggles the install-form provider trust notice only for non-bundled providers', () => {
	const update = loadFunction('updateProviderTrustNotice');
	const textNode = { textContent: '' };
	const notice = {
		hidden: true,
		querySelector(selector) {
			return selector === '[data-ran-booster-provider-trust-notice-text]'
				? textNode
				: null;
		},
	};
	const form = {
		querySelector(selector) {
			return selector === '[data-ran-booster-provider-trust-notice]'
				? notice
				: null;
		},
	};
	const bitbucketNotice =
		'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';

	update(form, { code: 'bb', trust_notice: bitbucketNotice });
	assert.equal(notice.hidden, false);
	assert.equal(textNode.textContent, bitbucketNotice);

	update(form, { code: 'gh', trust_notice: null });
	assert.equal(notice.hidden, true);
	assert.equal(textNode.textContent, '');

	update(form, null);
	assert.equal(notice.hidden, true);
	assert.equal(textNode.textContent, '');
});

test('inline lookup uses the form Repository access control alone without public_lookup_profile_id or a second dropdown', () => {
	assert.doesNotMatch(source, /public_lookup_profile_id/);
	assert.doesNotMatch(source, /public_lookup_identity/);
	assert.doesNotMatch(source, /ran-booster-public-lookup-profile-input/);
	assert.doesNotMatch(source, /ran-booster-repository-picker__credential/);
	assert.doesNotMatch(
		source,
		/ran-booster-repository-picker__public-profile/
	);
	assert.doesNotMatch(source, /All configured credentials/);
	assert.doesNotMatch(
		source,
		/activeProvider\.code\s*===\s*['"](?:gh|bb)['"]/
	);
	assert.match(source, /data\.partial === true/);
	assert.match(source, /provider\??\.credentials_url/);
});

test('repository filtering preserves the bounded partial-results warning', () => {
	const status = loadFunction('repositoryResultStatus', {
		_n: (single, plural, count) => (count === 1 ? single : plural),
		sprintf: (message, count) => message.replace('%d', String(count)),
	});
	const warning =
		'Some repositories are shown. The provider request limit was reached.';

	assert.equal(status(3, warning), `3 repositories. ${warning}`);
	assert.equal(status(1, warning), `1 repository. ${warning}`);
	assert.equal(status(0, ''), '0 repositories');
	assert.match(source, /repositoryResultStatus\(\s*filtered\.length,/);
});

test('repository count and lookup wording use the Core JavaScript catalogue', () => {
	const translations = {
		'%d repository': '%d dépôt',
		'%d repositories': '%d dépôts',
	};
	const status = loadFunction('repositoryResultStatus', {
		_n: (single, plural, count) =>
			translations[count > 1 ? plural : single],
		sprintf: (message, count) => message.replace('%d', String(count)),
	});

	assert.equal(status(1, ''), '1 dépôt');
	assert.equal(status(3, ''), '3 dépôts');
	assert.match(source, /__\(\s*'Checking repository…',\s*'ran-booster'\s*\)/);
	assert.match(source, /__\(\s*'Repository found\.',\s*'ran-booster'\s*\)/);
	assert.match(
		source,
		/__\(\s*'Not found, or private\.',\s*'ran-booster'\s*\)/
	);
	assert.match(
		source,
		/__\(\s*'%1\$s Check the name, or choose or %2\$s in %3\$s\.',\s*'ran-booster'\s*\)/
	);
	assert.match(
		source,
		/__\(\s*'%1\$s Choose or %2\$s in %3\$s\.',\s*'ran-booster'\s*\)/
	);
	assert.match(source, /__\(\s*'add a credential',\s*'ran-booster'\s*\)/);
	assert.match(source, /__\(\s*'Repository access',\s*'ran-booster'\s*\)/);
	assert.match(source, /__\(\s*'Replace it',\s*'ran-booster'\s*\)/);
});

test('credential editing contains no unreleased legacy-profile branch', () => {
	assert.doesNotMatch(
		source,
		/isLegacy|Legacy profile labels|data-id.*legacy/
	);
});
