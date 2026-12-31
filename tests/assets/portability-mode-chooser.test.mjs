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

function mountChooser({
	modes = ['export', 'import', 'wp-pusher'],
	hash = '',
	initiallyVisible = null,
} = {}) {
	const landing = makeEl({ hidden: initiallyVisible !== null });
	const buttons = {};
	const flows = {};
	const headings = {};

	for (const mode of modes) {
		buttons[mode] = makeEl(
			{},
			{ 'data-portability-mode': mode, 'aria-expanded': 'false' }
		);
		headings[mode] = makeEl();
		flows[mode] = makeEl(
			{
				hidden: initiallyVisible !== mode,
				id: `ran-booster-portability-${mode}`,
				selectors: { h3: headings[mode] },
			},
			{ id: `ran-booster-portability-${mode}` }
		);
	}

	const root = {
		querySelector: (selector) =>
			selector === '[data-portability-landing]' ? landing : null,
		querySelectorAll: (selector) =>
			({
				'[data-portability-mode]': Object.values(buttons),
				'.ran-booster-portability__flow': Object.values(flows),
			})[selector] ?? [],
	};

	globalThis.document = {
		querySelector: (selector) =>
			selector === '.ran-booster-portability' ? root : null,
	};
	globalThis.window = { location: { hash } };
	try {
		initPortabilityModeChooser();
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
	return { landing, buttons, flows, headings };
}

test('selecting a mode hides the neutral landing strip, switches cleanly across migrators, and restores neutral on second click', () => {
	const { landing, buttons, flows, headings } = mountChooser();

	assert.equal(landing.hidden, false);

	buttons.export.fire('click');
	assert.equal(landing.hidden, true);
	assert.equal(flows.export.hidden, false);
	assert.equal(buttons.export.getAttribute('aria-expanded'), 'true');
	assert.equal(headings.export.focusCount, 1);

	buttons['wp-pusher'].fire('click');
	assert.equal(landing.hidden, true);
	assert.equal(flows.export.hidden, true);
	assert.equal(flows['wp-pusher'].hidden, false);
	assert.equal(buttons.export.getAttribute('aria-expanded'), 'false');
	assert.equal(buttons['wp-pusher'].getAttribute('aria-expanded'), 'true');
	assert.equal(headings['wp-pusher'].focusCount, 1);

	// Clicking the active choice card again returns Transporter to the neutral landing state.
	buttons['wp-pusher'].fire('click');
	assert.equal(landing.hidden, false);
	assert.equal(flows['wp-pusher'].hidden, true);
	assert.equal(buttons['wp-pusher'].getAttribute('aria-expanded'), 'false');
});

test('server-rendered visible flow syncs active card state without moving focus', () => {
	const { landing, buttons, flows, headings } = mountChooser({
		initiallyVisible: 'import',
	});

	assert.equal(landing.hidden, true);
	assert.equal(flows.import.hidden, false);
	assert.equal(buttons.import.getAttribute('aria-expanded'), 'true');
	assert.equal(headings.import.focusCount, 0);
});
