import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const adminPrimitivesCss = fs
	.readFileSync(
		new URL(
			'../../assets/ran-booster/25-admin-primitives.css',
			import.meta.url
		),
		'utf8'
	)
	.replace(/\/\*[\s\S]*?\*\//g, '');

const packageSettingsCss = fs
	.readFileSync(
		new URL(
			'../../assets/ran-booster/65-package-settings.css',
			import.meta.url
		),
		'utf8'
	)
	.replace(/\/\*[\s\S]*?\*\//g, '');

const forcedColorsBlocks = [
	...packageSettingsCss.matchAll(
		/@media\s*\(\s*forced-colors:\s*active\s*\)\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/g
	),
]
	.map((match) => match[1])
	.join('\n');

test('enabled switch disclosures apply subtle fill callout in both mounted and fallback modes', () => {
	assert.match(
		adminPrimitivesCss,
		/\.ran-booster-admin\s+\[data-ran-booster-ui-disclosure-heading\]\s*>\s*\.ran-booster-inline-label:not\(\[hidden\]\)\s*\{[^}]*display:\s*flex;/
	);
	assert.match(
		packageSettingsCss,
		/:is\(\s*\[data-ran-booster-ui-disclosure="package-switch-to-branch"\],\s*\[data-ran-booster-ui-disclosure="package-switch-to-releases"\]\s*\):not\(\[data-ran-booster-disclosure-disabled="true"\]\)\s*>\s*\*\s*>\s*\.ran-booster-ui-disclosure\s*>\s*\.ran-booster-ui-disclosure__header\s*>\s*\[role="button"\],\s*\.ran-booster-admin\s*:is\(\s*\[data-ran-booster-ui-disclosure="package-switch-to-branch"\],\s*\[data-ran-booster-ui-disclosure="package-switch-to-releases"\]\s*\):not\(\[data-ran-booster-disclosure-disabled="true"\]\)\s*>\s*details\[data-ran-booster-ui-disclosure-fallback\]\s*>\s*summary\s*\{[^}]*padding-block:\s*var\(--ran-booster-space-12\);[^}]*background:\s*var\(--ran-booster-surface-subtle\);[^}]*color:\s*var\(--ran-booster-text\);[^}]*font-weight:\s*var\(--ran-booster-font-weight-semibold\);/
	);
	assert.match(
		packageSettingsCss,
		/border-end-start-radius:\s*0;\s*border-end-end-radius:\s*0;/
	);
});

test('disabled switch states retain distinct forced-colors rules and package settings omits duplicate danger-zone border/icon overrides', () => {
	assert.doesNotMatch(
		packageSettingsCss,
		/\.ran-booster-package-danger-zone\s+(?:\.ran-booster-ui-disclosure|>\s*details\[data-ran-booster-ui-disclosure-fallback\]|\.ran-booster-icon--danger)\b/
	);
	assert.match(
		forcedColorsBlocks,
		/\[data-ran-booster-disclosure-disabled="true"\][^{]*\{[^}]*border-color:\s*GrayText;/
	);
	assert.match(
		forcedColorsBlocks,
		/\.ran-booster-switch-disclosure__disabled-trigger\s+\.ran-booster-icon,[^{]*\[data-ran-booster-disclosure-disabled="true"\]\s+\.ran-booster-icon\s*\{[^}]*color:\s*GrayText;/
	);
});
