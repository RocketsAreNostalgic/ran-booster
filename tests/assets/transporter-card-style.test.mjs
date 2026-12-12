import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const primitives = fs.readFileSync(
	new URL(
		'../../assets/ran-booster/25-admin-primitives.css',
		import.meta.url
	),
	'utf8'
);
const onboarding = fs.readFileSync(
	new URL('../../assets/ran-booster-onboarding.css', import.meta.url),
	'utf8'
);

test('Transporter surface overrides are limited to static Core Card hosts', () => {
	assert.ok(
		primitives.includes(
			'.ran-booster-portability__flow[data-ran-booster-card="transporter"].ran-booster-card'
		)
	);
	assert.ok(
		/:is\(\s*\.ran-booster-portability__chooser,\s*\.ran-booster-portability__flow\s*\)\[data-ran-booster-card="transporter"\]\.ran-booster-card/.test(
			onboarding
		)
	);
	assert.ok(onboarding.includes('padding: var(--ran-booster-space-18);'));
	assert.ok(onboarding.includes('#ran-booster-portability-export:target'));
});

test('Transporter forced-colors expanded mode uses border so focus-visible keeps an outer outline', () => {
	const forcedColorsBlock = onboarding.match(
		/@media\s*\(\s*forced-colors:\s*active\s*\)\s*\{([\s\S]*?)\n\}/
	);
	assert.ok(
		forcedColorsBlock,
		'Expected a @media (forced-colors: active) block in ran-booster-onboarding.css.'
	);
	const expandedRule = forcedColorsBlock[1].match(
		/\.ran-booster-admin\s+\.ran-booster-portability__mode\[aria-expanded="true"\]\s*\{([^}]*)\}/
	);
	assert.ok(
		expandedRule,
		'Expected forced-colors rule for .ran-booster-portability__mode[aria-expanded="true"].'
	);
	assert.match(expandedRule[1], /\bborder-width:\s*2px;/);
	assert.match(expandedRule[1], /\bborder-color:\s*Highlight;/);
	assert.doesNotMatch(expandedRule[1], /\boutline\s*:/);
	assert.match(
		onboarding,
		/\.ran-booster-admin\s+\.ran-booster-portability__mode:focus-visible[^{]*\{[^}]*\boutline:/
	);
});

test('Skip onboarding button defines explicit forced-colors borders and Highlight focus ring', () => {
	const forcedColorsBlocks = [
		...onboarding.matchAll(
			/@media\s*\(\s*forced-colors:\s*active\s*\)\s*\{([\s\S]*?)\n\}/g
		),
	]
		.map((match) => match[1])
		.join('\n');
	assert.match(
		forcedColorsBlocks,
		/\.ran-booster-onboarding__welcome-skip[\s\S]*?\{[^}]*\bborder-width:\s*2px;[^}]*\bborder-color:\s*ButtonBorder;[^}]*\bbackground-color:\s*ButtonFace;[^}]*\bcolor:\s*ButtonText;/
	);
	assert.match(
		forcedColorsBlocks,
		/\.ran-booster-onboarding__welcome-skip[\s\S]*?:focus-visible\s*\{[^}]*\boutline-color:\s*Highlight;/
	);
});

test('Transporter no-JS rules expose hidden flows and toggle JS-only mode controls', () => {
	assert.match(
		onboarding,
		/\.no-js[\s\S]*?\.ran-booster-portability__flow\[hidden\][\s\S]*?display:\s*block;/
	);
	assert.match(
		onboarding,
		/\.no-js\s+\.ran-booster-admin\s+\.ran-booster-portability\s+\.hide-if-no-js,\s*\.js\s+\.ran-booster-admin\s+\.ran-booster-portability\s+\.hide-if-js\s*\{\s*display:\s*none;\s*\}/
	);
});
