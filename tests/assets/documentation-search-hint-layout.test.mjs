// CSS layout contracts for the Documentation "On this page" search hint
// (.ran-booster-documentation__search-hint) across desktop, <= 960px, and print.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	stripCssComments,
} from './helpers.mjs';

const documentationCss = stripCssComments(
	readAsset('ran-booster-documentation.css')
);
const topLevelRules = parseTopLevelCssRules(documentationCss);
const searchHintSelector =
	'.ran-booster-admin .ran-booster-documentation__search-hint';

test('desktop rail keeps Documentation search hint as wrapping inline-flex', () => {
	const body = findCssRule(topLevelRules, searchHintSelector);

	assert.match(body, /\bdisplay:[ \t]*inline-flex;/);
	assert.match(body, /\bflex-wrap:[ \t]*wrap;/);
});

test('<= 960px layout expands Documentation search hint to full card inline width', () => {
	const collapsedMatch = documentationCss.match(
		/@media\s+screen\s+and\s+\(max-width:[ \t]*960px\)\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/
	);
	assert.ok(
		collapsedMatch,
		'Missing @media screen and (max-width: 960px) block.'
	);

	const collapsedBody = findCssRule(
		parseTopLevelCssRules(collapsedMatch[1]),
		searchHintSelector
	);

	assert.match(collapsedBody, /\bdisplay:[ \t]*flex;/);
	assert.match(collapsedBody, /\bbox-sizing:[ \t]*border-box;/);
	assert.match(collapsedBody, /\binline-size:[ \t]*100%;/);
});

test('@media print continues to suppress Documentation search hint', () => {
	const printMatch = documentationCss.match(
		/@media\s+print\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/
	);
	assert.ok(printMatch, 'Missing @media print block.');

	const printRules = parseTopLevelCssRules(printMatch[1]);
	const hintPrintRule = printRules.find((rule) =>
		rule.selector
			.split(',')
			.some(
				(part) =>
					part.trim() === '.ran-booster-documentation__search-hint'
			)
	);
	assert.ok(
		hintPrintRule,
		'Missing @media print rule for .ran-booster-documentation__search-hint.'
	);
	assert.match(hintPrintRule.body, /\bdisplay:[ \t]*none\s*!important;/);
});
