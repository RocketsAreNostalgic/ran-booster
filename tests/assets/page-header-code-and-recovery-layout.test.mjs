import assert from 'node:assert/strict';
import test from 'node:test';
import {
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	stripCssComments,
} from './helpers.mjs';

const primitives = stripCssComments(
	readAsset('ran-booster/25-admin-primitives.css')
);
const rules = parseTopLevelCssRules(primitives);
const packageSettingsRules = parseTopLevelCssRules(
	stripCssComments(readAsset('ran-booster/65-package-settings.css'))
);

test('PageHeader inline code inherits heading scale, uses monospace token, and wraps cleanly', () => {
	const codeRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-page-heading__title code'
	);
	assert.match(codeRule, /padding:\s*0;/);
	assert.match(codeRule, /background:\s*transparent;/);
	assert.match(
		codeRule,
		/font-family:\s*var\(--wpds-typography-font-family-mono\);/
	);
	assert.match(codeRule, /font-size:\s*inherit;/);
	assert.match(codeRule, /font-weight:\s*inherit;/);
	assert.match(codeRule, /line-height:\s*inherit;/);
	assert.match(codeRule, /overflow-wrap:\s*anywhere;/);
});

test('footed recovery card drops section-body bottom padding and separates its card footer', () => {
	const footedContentRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-card__content--footed'
	);
	assert.match(footedContentRule, /--ran-booster-card-pad-block-end:\s*0;/);

	const footedBodyRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-card__content--footed > .ran-booster-settings-section__body'
	);
	assert.match(footedBodyRule, /padding-block-end:\s*0;/);

	const recoveryFooterRule = findCssRule(
		rules,
		'.ran-booster-admin .ran-booster-package-recovery .ran-booster-card-footer'
	);
	assert.match(
		recoveryFooterRule,
		/--ran-booster-footer-margin-block-start:\s*var\(--ran-booster-space-20\);/
	);
});

test('package recovery shell inherits the standard 1050px admin width without a narrower cap', () => {
	const recoveryRule = findCssRule(
		packageSettingsRules,
		'.ran-booster-admin .ran-booster-package-recovery'
	);
	assert.match(recoveryRule, /min-inline-size:\s*0;/);
	assert.match(recoveryRule, /overflow-wrap:\s*anywhere;/);
	assert.doesNotMatch(recoveryRule, /\bmax-inline-size\s*:/);
});
