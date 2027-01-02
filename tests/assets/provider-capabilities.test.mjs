import assert from 'node:assert/strict';
import test from 'node:test';
import { loadFunction, readAsset, sprintf } from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const legacySource = readAsset('ran-booster.js');
const $ = (root, sel) => root?.querySelector?.(sel) || null;
const POLICY_SEL =
	'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]';

test('repository picker initializes only from its dedicated asset and retires legacy imperative plumbing', () => {
	assert.doesNotMatch(legacySource, /initRepositoryPicker/);
	for (const forbidden of [
		/public_lookup_profile_id/,
		/ran-booster-public-lookup-profile-input/,
		/ran-booster-repository-picker__credential/,
		/ran-booster-repository-picker__public-profile/,
		/activeProvider\.code\s*===\s*['"](?:gh|bb)['"]/,
		/\bfunction runRepositoryLookup\b/,
		/\bfunction loadRepositories\b/,
		/\bfunction updateProviderForm\b/,
	]) {
		assert.doesNotMatch(source, forbidden);
	}
});

test('provider capability helpers toggle Automatic policy and Look up browse state from server metadata', () => {
	const updatePolicy = loadFunction(
		source,
		'updateDeploymentPolicyAvailability',
		{ $, POLICY_SEL }
	);
	const automatic = { disabled: false, value: 'automatic' };
	const select = {
		options: [{ disabled: false, value: 'manual' }, automatic],
		value: 'automatic',
	};
	const policyForm = {
		querySelector: (sel) =>
			sel.includes('ran-booster-deployment-policy-input') ? select : null,
	};

	updatePolicy(policyForm, { code: 'fixture-provider', webhooks: false });
	assert.equal(automatic.disabled, true);
	assert.equal(select.value, 'manual');

	updatePolicy(policyForm, { code: 'gh', webhooks: true });
	assert.equal(automatic.disabled, false);
	assert.equal(select.value, 'manual');

	const updatePicker = loadFunction(
		source,
		'updateRepositoryPickerAvailability',
		{ $, __: (message) => message }
	);
	const attrs = new Map();
	const button = {
		disabled: false,
		hidden: false,
		title: '',
		setAttribute: (name, value) => attrs.set(name, value),
	};
	const pickerForm = {
		querySelector: (sel) =>
			sel === '.ran-booster-open-repository-picker' ? button : null,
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

test('repository filtering preserves bounded partial-results warnings and Core JS translations', () => {
	const status = loadFunction(source, 'repositoryResultStatus', {
		_n: (single, plural, count) => (count === 1 ? single : plural),
		sprintf,
	});
	const warning =
		'Some repositories are shown. The provider request limit was reached.';

	assert.equal(status(3, warning), `3 repositories. ${warning}`);
	assert.equal(status(1, warning), `1 repository. ${warning}`);
	assert.equal(status(0, ''), '0 repositories');

	const translated = loadFunction(source, 'repositoryResultStatus', {
		_n: (_s, _p, count) => (count > 1 ? '%d dépôts' : '%d dépôt'),
		sprintf,
	});
	assert.equal(translated(1, ''), '1 dépôt');
	assert.equal(translated(3, ''), '3 dépôts');

	assert.match(source, /repositoryResultStatus\(visible,/);
	assert.match(source, /__\(\s*'Checking repository…',\s*'ran-booster'\s*\)/);
	assert.match(source, /__\(\s*'Repository found\.',\s*'ran-booster'\s*\)/);
});
