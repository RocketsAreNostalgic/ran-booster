import assert from 'node:assert/strict';
import test from 'node:test';
import { loadFunction, makeEl, readAsset } from './helpers.mjs';

const initPortabilityModeChooser = loadFunction(
	readAsset('ran-booster-portability.js'),
	'initPortabilityModeChooser'
);

function openFragment(mode) {
	const button = makeEl({ hidden: true }, { 'data-portability-mode': mode });
	const flow = makeEl(
		{ hidden: true, id: `ran-booster-portability-${mode}` },
		{ id: `ran-booster-portability-${mode}` }
	);
	const root = {
		querySelector: () => null,
		querySelectorAll: (selector) =>
			({
				'[data-portability-mode]': [button],
				'.ran-booster-portability__flow': [flow],
			})[selector] ?? [],
	};

	globalThis.document = {
		querySelector: (selector) =>
			selector === '.ran-booster-portability' ? root : null,
	};
	globalThis.window = {
		location: { hash: `#ran-booster-portability-${mode}` },
	};
	try {
		initPortabilityModeChooser();
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
	return (
		!flow.hidden &&
		button.getAttribute('aria-expanded') === 'true' &&
		button.getAttribute('aria-pressed') === null
	);
}

for (const [mode, opens] of [
	['a', true],
	['7', true],
	['wp-pusher', true],
	['a1-b2-c3', true],
	['a'.repeat(64), true],
	['-a', false],
	['another_mode', false],
	['Alpha', false],
	['a'.repeat(65), false],
	['foo\n', false],
	['a b', false],
]) {
	test(`the ${JSON.stringify(mode)} fragment ${opens ? 'opens' : 'does not open'} its flow`, () => {
		assert.equal(openFragment(mode), opens);
	});
}
