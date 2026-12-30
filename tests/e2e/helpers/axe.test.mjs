/**
 * Unit tests for tests/e2e/helpers/axe.mjs rule configuration and blocking logic.
 */

import assert from 'node:assert/strict';
import test from 'node:test';
import {
	AXE_TAGS,
	BLOCKING_RULE_IDS,
	createBoosterAxeBuilder,
	isBlockingViolation,
} from './axe.mjs';

test('createBoosterAxeBuilder preserves runOnly tags and enforces heading/landmark rules', () => {
	const builder = createBoosterAxeBuilder(/** @type {any} */ ({}));
	assert.deepEqual(builder.option.runOnly, { type: 'tag', values: AXE_TAGS });
	assert.deepEqual(builder.option.rules, {
		'heading-order': { enabled: true },
		'landmark-banner-is-top-level': { enabled: true },
	});
	assert.deepEqual([...BLOCKING_RULE_IDS].sort(), [
		'heading-order',
		'landmark-banner-is-top-level',
	]);
	for (const [id, impact, expected] of [
		['button-name', 'critical', true],
		['color-contrast', 'serious', true],
		['heading-order', 'moderate', true],
		['landmark-banner-is-top-level', 'moderate', true],
		['region', 'moderate', false],
		['empty-heading', 'minor', false],
	]) {
		assert.equal(isBlockingViolation({ id, impact }), expected, id);
	}
});
