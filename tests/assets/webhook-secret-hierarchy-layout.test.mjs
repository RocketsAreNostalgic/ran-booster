// CSS hierarchy, framed active-secret inset, RTL logical properties, target size,
// contrast, responsive stacking, and forced-colors contracts for Push-to-Deploy (#2754).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	contrastRatio,
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	resolveColorToken,
	stripCssComments,
} from './helpers.mjs';

const foundations = stripCssComments(
	readAsset('ran-booster/00-foundations.css')
);
const wpdsTokens = stripCssComments(
	readAsset('lib/ran-booster-wpds-tokens.css')
);
const webhookCss = stripCssComments(
	readAsset('ran-booster-repository-webhook-management.css')
);
const webhookRules = parseTopLevelCssRules(webhookCss);

test('active secret inset keeps monotonic typography hierarchy and logical framing', () => {
	const insetRule = findCssRule(
		webhookRules,
		'.ran-booster-admin .ran-booster-repository-webhook-management__secret-identity'
	);
	for (const pattern of [
		/\bbackground:\s*var\(--ran-booster-surface-subtle\);/,
		/\bborder:\s*1px solid var\(--wpds-color-stroke-surface-neutral\);/,
		/\bborder-radius:\s*var\(--ran-booster-radius-inset\);/,
		/\bmargin-block:\s*0 var\(--ran-booster-space-16\);/,
		/\bpadding-block:\s*var\(--ran-booster-space-8\);/,
		/\bpadding-inline:\s*var\(--ran-booster-space-12\);/,
	]) {
		assert.match(insetRule, pattern);
	}
	assert.doesNotMatch(
		insetRule,
		/\b(?:margin|padding|border)-(?:left|right|top|bottom)\b/,
		'Framed secret inset must use logical properties for LTR/RTL parity.'
	);

	const fieldInsetRule = findCssRule(
		webhookRules,
		'.ran-booster-admin .ran-booster-repository-webhook-management__field .ran-booster-repository-webhook-management__secret-identity'
	);
	assert.match(
		fieldInsetRule,
		/\bmargin-block:\s*var\(--ran-booster-space-10\) 0;/
	);

	const cueRule = findCssRule(
		webhookRules,
		'.ran-booster-admin .ran-booster-repository-webhook-management__secret-cue'
	);
	assert.match(cueRule, /\bfont-size:\s*var\(--ran-booster-font-size-sm\);/);
	assert.match(
		cueRule,
		/\bfont-weight:\s*var\(--ran-booster-font-weight-medium\);/
	);

	const nameRule = findCssRule(
		webhookRules,
		'.ran-booster-admin .ran-booster-repository-webhook-management__secret-name'
	);
	assert.match(nameRule, /\bfont-size:\s*var\(--ran-booster-font-size-md\);/);
	assert.match(
		nameRule,
		/\bfont-weight:\s*var\(--ran-booster-font-weight-medium\);/
	);
	assert.match(nameRule, /\boverflow-wrap:\s*anywhere;/);

	assert.match(
		foundations,
		/--ran-booster-font-weight-semibold:\s*var\(\s*--wpds-typography-font-weight-emphasis\s*\);/
	);
	const emphasisWeightMatch = wpdsTokens.match(
		/--wpds-typography-font-weight-emphasis:\s*(\d+);/
	);
	assert.ok(emphasisWeightMatch, 'Missing WPDS emphasis font-weight token.');
	const labelWeight = Number(emphasisWeightMatch[1]);
	const secretWeight = Number(
		resolveColorToken(foundations, '--ran-booster-font-weight-medium')
	);
	assert.ok(
		labelWeight > secretWeight,
		`Field label weight (${labelWeight}) must strictly outrank active secret name weight (${secretWeight}).`
	);

	const fieldDescIndex = webhookRules.findIndex(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-repository-webhook-management__field .description'
	);
	const secretDescIndex = webhookRules.findIndex(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-repository-webhook-management__secret-identity .description'
	);
	assert.ok(
		fieldDescIndex !== -1 && secretDescIndex > fieldDescIndex,
		'Active-secret .description rule must follow __field .description in cascade order.'
	);
	assert.match(
		webhookRules[secretDescIndex].body,
		/\bdisplay:\s*inline;[\s\S]*\bmargin:\s*0;[\s\S]*\bcolor:\s*var\(--ran-booster-text-muted\);[\s\S]*\boverflow-wrap:\s*anywhere;/
	);
});

test('inline Edit secret action keeps SC 2.5.8 target floor, contrast, narrow stacking, and forced-colors parity', () => {
	const actionRule = findCssRule(
		webhookRules,
		'.ran-booster-admin .ran-booster-repository-webhook-management__secret-action'
	);
	assert.match(
		actionRule,
		/\bmin-block-size:\s*var\(--wp-ui-button-height,\s*var\(--ran-booster-space-24\)\);/
	);

	const surfaceSubtle = resolveColorToken(
		foundations,
		'--ran-booster-surface-subtle'
	);
	for (const [label, token] of [
		['secret name text on subtle inset', '--ran-booster-text'],
		['secret cue and detail on subtle inset', '--ran-booster-text-muted'],
		['brand link on subtle inset', '--ran-booster-link'],
		['admin accent blue on subtle inset', '--ran-booster-color-blue-300'],
	]) {
		const fg = resolveColorToken(foundations, token);
		assert.ok(
			contrastRatio(fg, surfaceSubtle) >= 4.5,
			`${label} (${fg} on ${surfaceSubtle}) must meet 4.5:1`
		);
	}

	assert.match(
		webhookCss,
		/@media screen and \(max-width:\s*782px\)[\s\S]*\.ran-booster-admin\s+\.ran-booster-repository-webhook-management__secret-identity\s*\{[^}]*align-items:\s*flex-start;[^}]*flex-direction:\s*column;/
	);
	assert.match(
		webhookCss,
		/@media\s*\(\s*forced-colors:\s*active\s*\)[\s\S]*\.ran-booster-admin\s+\.ran-booster-repository-webhook-management__secret-identity\s*\{[^}]*border-color:\s*CanvasText;[^}]*background:\s*Canvas;[^}]*color:\s*CanvasText;/
	);
	assert.match(
		webhookCss,
		/@media\s*\(\s*forced-colors:\s*active\s*\)[\s\S]*\.ran-booster-admin\s+\.ran-booster-repository-webhook-management__secret-action:not\(\s*:disabled,\s*\[aria-disabled="true"\]\s*\)\s*\{[^}]*border-color:\s*LinkText;[^}]*color:\s*LinkText;/
	);
});
