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

const buttons = stripCssComments(readAsset('ran-booster/10-buttons.css'));
const foundations = stripCssComments(
	readAsset('ran-booster/00-foundations.css')
);
const rule = findCssRule(
	parseTopLevelCssRules(buttons),
	'.ran-wp-ui-button:is(:disabled, [aria-disabled="true"]):not(.is-loading)'
);

test('every disabled or unavailable button variant shares one treatment', () => {
	assert.match(
		rule,
		/--wp-ui-button-background-color-disabled: var\(--ran-booster-surface-subtle\);/
	);
	assert.match(
		rule,
		/--wp-ui-button-border-color-disabled: var\(--ran-booster-control-border\);/
	);
	assert.match(
		rule,
		/--wp-ui-button-foreground-color-disabled: var\(--ran-booster-text-muted\);/
	);
	assert.match(rule, /cursor: not-allowed;/);
	assert.match(rule, /opacity: 1;/);
});

test('no tone or variant rule overrides the shared disabled colours', () => {
	assert.doesNotMatch(
		buttons.replace(rule, ''),
		/--wp-ui-button-[a-z-]+-disabled:/
	);
});

test('the disabled treatment uses tokens only and never dims', () => {
	assert.doesNotMatch(rule, /#[0-9a-f]{3,8}\b|rgba?\(|hsla?\(/i);
	assert.doesNotMatch(rule, /opacity: (0|0?\.\d+);/);
});

test('the disabled treatment meets 4.5:1 for text and 3:1 for the stroke', () => {
	const fill = resolveColorToken(foundations, '--ran-booster-surface-subtle');
	const text = resolveColorToken(foundations, '--ran-booster-text-muted');
	const stroke = resolveColorToken(
		foundations,
		'--ran-booster-control-border'
	);
	const white = resolveColorToken(foundations, '--ran-booster-surface');
	assert.notEqual(fill, white, 'the fill is distinct from white');
	assert.ok(contrastRatio(text, fill) >= 4.5, 'text on the pale-grey fill');
	assert.ok(
		contrastRatio(stroke, fill) >= 3,
		'stroke on the fill and grey page'
	);
	assert.ok(contrastRatio(stroke, white) >= 3, 'stroke on a white surface');
});

test('the static wp-ui stylesheet is not edited for the treatment', () => {
	assert.doesNotMatch(
		readAsset('lib/ran-booster-wp-ui-static.css'),
		/--ran-booster-control-border/
	);
});
