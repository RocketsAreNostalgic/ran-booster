// CSS layout and target-size contracts for the Troubleshooting -> Activity
// ID filter input (#ran-booster-activity-id / .ran-booster-activity__id-filter).
import assert from 'node:assert/strict';
import test from 'node:test';
import {
	findCssRule,
	parseTopLevelCssRules,
	readAsset,
	stripCssComments,
} from './helpers.mjs';

const activityCss = stripCssComments(
	readAsset('ran-booster/50-troubleshooting-and-activity.css')
);
const topLevelRules = parseTopLevelCssRules(activityCss);
const idFilterSelector =
	'.ran-booster-admin .ran-booster-activity .ran-booster-package-list-filters .ran-booster-activity__id-filter';

test('Activity ID filter input matches 40px sibling filter control height with logical sizing', () => {
	const body = findCssRule(topLevelRules, idFilterSelector);

	assert.match(body, /\bmin-block-size:[ \t]*40px;/);
	assert.doesNotMatch(body, /\bmin-block-size:[ \t]*32px\b/);
	assert.match(body, /\bflex:[ \t]*1 1 18rem;/);
	assert.match(body, /\bmin-inline-size:[ \t]*0;/);
	assert.match(body, /\bmax-inline-size:[ \t]*100%;/);
	assert.doesNotMatch(
		body,
		/(?:^|[;\s])(?:block-size|height)[ \t]*:/,
		'Use min-block-size rather than fixed height so 200% text resize never clips.'
	);
});

test('<= 782px media rule keeps full-width mobile flex without redundant min-block-size', () => {
	const mobileMatch = activityCss.match(
		/@media\s+screen\s+and\s+\(max-width:[ \t]*782px\)\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/
	);
	assert.ok(
		mobileMatch,
		'Missing @media screen and (max-width: 782px) block.'
	);

	const mobileBody = findCssRule(
		parseTopLevelCssRules(mobileMatch[1]),
		idFilterSelector
	);

	assert.match(mobileBody, /\bflex:[ \t]*1 1 100%;/);
	assert.doesNotMatch(
		mobileBody,
		/\bmin-block-size[ \t]*:/,
		'Mobile rule should inherit min-block-size: 40px from the base rule.'
	);
});
