import assert from 'node:assert/strict';
import test from 'node:test';
import {
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	stripCssComments,
} from './helpers.mjs';

const packagesCss = stripCssComments(readAsset('ran-booster/60-packages.css'));
const rules = parseTopLevelCssRules(packagesCss);

test('unavailable managed packages identifier uses plain monospace without a grey code pill box', () => {
	const codeRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-unavailable-packages__name code'
	);
	assert.match(codeRule, /margin:\s*0;/);
	assert.match(codeRule, /padding:\s*0;/);
	assert.match(codeRule, /background:\s*transparent;/);
	assert.match(codeRule, /color:\s*inherit;/);
	assert.match(
		codeRule,
		/font-family:\s*var\(--wpds-typography-font-family-mono\);/
	);
	assert.match(codeRule, /font-size:\s*inherit;/);
	assert.match(codeRule, /font-weight:\s*inherit;/);
	assert.match(codeRule, /line-height:\s*inherit;/);
	assert.match(codeRule, /overflow-wrap:\s*anywhere;/);
	assert.doesNotMatch(
		packagesCss,
		/ran-booster-unavailable-packages__identifier/
	);
});

test('unavailable managed packages Review link removes wp-admin anchor underlines and preserves surface fill', () => {
	const linkRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-unavailable-packages__item > a.ran-wp-ui-button, .ran-booster-admin .ran-booster-unavailable-packages__item > a.ran-wp-ui-button:not([aria-disabled="true"]):is( :hover, :focus, :active )'
	);
	assert.match(linkRule, /text-decoration:\s*none;/);

	const outlineRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-unavailable-packages__item > .ran-wp-ui-button.is-outline:not(:hover, :active, :focus, :disabled)'
	);
	assert.match(
		outlineRule,
		/background-color:\s*var\(--ran-booster-surface\);/
	);
});

test('unavailable managed packages banner preserves logical spacing and forced-colors button contrast', () => {
	const itemRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-unavailable-packages__item'
	);
	assert.match(
		itemRule,
		/padding-block-start:\s*var\(--ran-booster-space-10\);/
	);
	assert.match(
		itemRule,
		/border-block-start:\s*1px solid var\(--ran-booster-border\);/
	);

	assert.match(
		packagesCss,
		/@media\s*\(forced-colors:\s*active\)\s*\{[\s\S]*\.ran-booster-unavailable-packages__item[\s\S]*>\s*a\.ran-wp-ui-button\.is-outline\s*\{[\s\S]*border-color:\s*LinkText;[\s\S]*background-color:\s*Canvas;[\s\S]*color:\s*LinkText;/
	);
});
