import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const secureInputsSource = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);
const pickerSource = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

test('inline repository lookup uses no modal dialog or custom focus trap', () => {
	assert.doesNotMatch(pickerSource, /function trapFocus\(/);
	assert.doesNotMatch(pickerSource, /ran-booster-repository-picker-modal/);
	assert.doesNotMatch(pickerSource, /ran-booster-repository-picker-open/);
	assert.doesNotMatch(pickerSource, /dialog\.Portal/);
});

test('provider credential, delete, and webhook dialogs delegate focus containment to the public Dialog', () => {
	assert.doesNotMatch(secureInputsSource, /function trapFocus\(/);
	assert.doesNotMatch(
		secureInputsSource,
		/ran-booster-repository-picker-open/
	);
	assert.match(
		secureInputsSource,
		/function initCredentialEditor\(\)[\s\S]+?window\.ranBoosterOpenDialog\(/
	);
	assert.match(
		secureInputsSource,
		/function initDeleteCredentialDialog\(\)[\s\S]+?window\.ranBoosterOpenDialog\(/
	);
	assert.match(
		secureInputsSource,
		/function initWebhookSecretDialog\(\)[\s\S]+?window\.ranBoosterOpenDialog\(/
	);
});
