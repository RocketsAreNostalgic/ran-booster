// CSS contract tests for shared inline copyable-value strips
// (views/copy-displayed-value.php) across admin screens and Dialog portals.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const readCss = (relativePath) =>
	fs.readFileSync(new URL(relativePath, import.meta.url), 'utf8');

const buttonsCss = readCss('../../assets/ran-booster/10-buttons.css');
const activityCss = readCss(
	'../../assets/ran-booster/50-troubleshooting-and-activity.css'
);
const settingsCss = readCss('../../assets/ran-booster/65-package-settings.css');
const tokensCss = readCss('../../assets/lib/ran-booster-wpds-tokens.css');

function extractRuleBody(css, selectorPattern) {
	const match = css.match(new RegExp(`${selectorPattern}\\s*\\{([^}]*)\\}`));
	assert.ok(match, `Missing CSS rule matching ${selectorPattern}`);
	return match[1];
}

test('copy button uses the 32px WPDS compact control token with border-box sizing and zero mobile margin', () => {
	assert.match(tokensCss, /--wpds-dimension-size-md:\s*32px;/);

	const body = extractRuleBody(
		buttonsCss,
		'\\.button\\.ran-booster-copy-value__button'
	);
	for (const pattern of [
		/\bbox-sizing:\s*border-box;/,
		/\bmin-inline-size:\s*var\(--wpds-dimension-size-md\);/,
		/\bmin-block-size:\s*var\(--wpds-dimension-size-md\);/,
		/\bmargin:\s*0;/,
	]) {
		assert.match(body, pattern);
	}
});

test('copyable code block matches adjacent 32px copy button height without breaking ellipsis, 200% zoom, or RTL', () => {
	const rowBody = extractRuleBody(
		activityCss,
		':is\\(\\.ran-booster-admin,\\s*\\.ran-booster-ui-dialog-portal\\)\\s+\\.ran-booster-copy-value'
	);
	for (const pattern of [
		/\bdisplay:\s*inline-flex;/,
		/\bflex-wrap:\s*wrap;/,
		/\balign-items:\s*center;/,
		/\binline-size:\s*100%;/,
		/\bmin-inline-size:\s*0;/,
		/\bcolumn-gap:\s*var\(--ran-booster-space-8\);/,
	]) {
		assert.match(rowBody, pattern);
	}

	const codeBody = extractRuleBody(
		activityCss,
		':is\\(\\.ran-booster-admin,\\s*\\.ran-booster-ui-dialog-portal\\)\\s+\\.ran-booster-copy-value\\s+>\\s+code\\[data-copy-value\\]'
	);
	for (const pattern of [
		/\bbox-sizing:\s*border-box;/,
		/\bflex:\s*1 1 0;/,
		/\bmin-inline-size:\s*0;/,
		/\bmin-block-size:\s*var\(--wpds-dimension-size-md\);/,
		/\bmargin:\s*0;/,
		/\bpadding-block:\s*var\(--ran-booster-space-6\);/,
		/\bpadding-inline:\s*var\(--ran-booster-space-8\);/,
		/\bborder-radius:\s*var\(--ran-booster-radius-control\);/,
		/\bline-height:\s*var\(--ran-booster-line-height-tight\);/,
		/\balign-content:\s*center;/,
		/\boverflow:\s*hidden;/,
		/\btext-overflow:\s*ellipsis;/,
		/\bwhite-space:\s*nowrap;/,
	]) {
		assert.match(codeBody, pattern);
	}

	assert.doesNotMatch(
		codeBody,
		/\bdisplay:\s*(?:inline-)?flex\b/,
		'code[data-copy-value] must stay a block container so text-overflow: ellipsis works.'
	);
	assert.doesNotMatch(
		codeBody,
		/(?:^|[;\s])(?:block-size|height)\s*:/,
		'code[data-copy-value] must use min-block-size rather than fixed height so 200% text resize and multi-line wrapping never clip.'
	);
	assert.doesNotMatch(
		codeBody,
		/\b(?:padding|margin)-(?:left|right|top|bottom)\s*:/,
		'code[data-copy-value] must use logical spacing properties for RTL parity.'
	);
});

test('no-JS wrapping, status row, forced-colors framing, and release remediation overrides stay intact', () => {
	const noJsBody = extractRuleBody(
		activityCss,
		'\\.no-js\\s+:is\\(\\.ran-booster-admin,\\s*\\.ran-booster-ui-dialog-portal\\)\\s+\\.ran-booster-copy-value\\s+>\\s+code\\[data-copy-value\\]'
	);
	for (const pattern of [
		/\boverflow:\s*visible;/,
		/\boverflow-wrap:\s*anywhere;/,
		/\bwhite-space:\s*normal;/,
	]) {
		assert.match(noJsBody, pattern);
	}

	const statusBody = extractRuleBody(
		activityCss,
		':is\\(\\.ran-booster-admin,\\s*\\.ran-booster-ui-dialog-portal\\)\\s+\\.ran-booster-copy-value__status'
	);
	assert.match(statusBody, /\bflex-basis:\s*100%;/);

	assert.match(
		activityCss,
		/@media\s*\(forced-colors:\s*active\)\s*\{\s*:is\(\.ran-booster-admin,\s*\.ran-booster-ui-dialog-portal\)\s+\.ran-booster-copy-value\s+>\s+code\[data-copy-value\]\s*\{\s*border:\s*1px solid CanvasText;\s*border-radius:\s*var\(--ran-booster-radius-control\);\s*\}\s*\}/
	);

	// Release remediation keeps its higher-specificity horizontal-scroll override.
	const remediationBody = extractRuleBody(
		settingsCss,
		'\\.ran-booster-admin\\s+\\.ran-booster-release-remediation\\s+\\.ran-booster-copy-value\\s+>\\s+code\\[data-copy-value\\]'
	);
	assert.match(remediationBody, /\boverflow-x:\s*auto;/);
	assert.match(remediationBody, /\btext-overflow:\s*clip;/);
});
