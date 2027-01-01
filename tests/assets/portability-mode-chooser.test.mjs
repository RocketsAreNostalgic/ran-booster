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
	readyState = 'complete',
	keepGlobals = false,
} = {}) {
	const landing = makeEl({ hidden: initiallyVisible !== null });
	const buttons = {};
	const flows = {};
	const headings = {};
	const body = makeEl();
	const loadListeners = [];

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

	const doc = {
		readyState,
		body,
		activeElement: body,
		querySelector: (selector) =>
			selector === '.ran-booster-portability' ? root : null,
	};
	root.ownerDocument = doc;
	globalThis.document = doc;
	globalThis.window = {
		location: { hash },
		addEventListener(type, fn) {
			if (type === 'load') {
				loadListeners.push(fn);
			}
		},
	};
	try {
		initPortabilityModeChooser();
	} finally {
		if (!keepGlobals) {
			delete globalThis.document;
			delete globalThis.window;
		}
	}
	const cleanup = () => {
		delete globalThis.document;
		delete globalThis.window;
	};
	const fireLoad = () => {
		while (loadListeners.length) {
			loadListeners.shift()();
		}
	};
	return {
		root,
		landing,
		buttons,
		flows,
		headings,
		doc,
		body,
		fireLoad,
		cleanup,
	};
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

test('hash deep-link opens the target migrator flow on load, hides the neutral landing strip, and moves focus to its heading', () => {
	const { landing, buttons, flows, headings } = mountChooser({
		modes: ['export', 'import', 'wp-pusher'],
		hash: '#ran-booster-portability-wp-pusher',
	});

	assert.equal(landing.hidden, true);
	assert.equal(flows['wp-pusher'].hidden, false);
	assert.equal(flows.export.hidden, true);
	assert.equal(flows.import.hidden, true);
	assert.equal(buttons['wp-pusher'].getAttribute('aria-expanded'), 'true');
	assert.equal(buttons.export.getAttribute('aria-expanded'), 'false');
	assert.equal(buttons.import.getAttribute('aria-expanded'), 'false');
	assert.equal(headings['wp-pusher'].focusCount, 1);
	assert.equal(headings.export.focusCount, 0);
	assert.equal(headings.import.focusCount, 0);
});

test('hash deep-link for an unavailable migrator mode falls back safely to the neutral chooser without stealing focus', () => {
	const { landing, buttons, flows, headings } = mountChooser({
		modes: ['export', 'import'],
		hash: '#ran-booster-portability-wp-pusher',
	});

	assert.equal(landing.hidden, false);
	assert.equal(flows.export.hidden, true);
	assert.equal(flows.import.hidden, true);
	assert.equal(buttons.export.getAttribute('aria-expanded'), 'false');
	assert.equal(buttons.import.getAttribute('aria-expanded'), 'false');
	assert.equal(headings.export.focusCount, 0);
	assert.equal(headings.import.focusCount, 0);
});

test('hash deep-link restores focus on window load only when fragment scrolling blurred focus back to body', () => {
	const first = mountChooser({
		modes: ['export', 'import', 'wp-pusher'],
		hash: '#ran-booster-portability-wp-pusher',
		readyState: 'interactive',
		keepGlobals: true,
	});
	try {
		assert.equal(first.headings['wp-pusher'].focusCount, 1);
		first.doc.activeElement = first.body;
		first.fireLoad();
		assert.equal(first.headings['wp-pusher'].focusCount, 2);
	} finally {
		first.cleanup();
	}

	// If the user focused another control before load, do not steal focus.
	const second = mountChooser({
		modes: ['export', 'import', 'wp-pusher'],
		hash: '#ran-booster-portability-wp-pusher',
		readyState: 'interactive',
		keepGlobals: true,
	});
	try {
		second.doc.activeElement = second.buttons.export;
		second.fireLoad();
		assert.equal(second.headings['wp-pusher'].focusCount, 1);
	} finally {
		second.cleanup();
	}

	// If the user switched modes before load, do not move focus back to the hash target.
	const third = mountChooser({
		modes: ['export', 'import', 'wp-pusher'],
		hash: '#ran-booster-portability-wp-pusher',
		readyState: 'interactive',
		keepGlobals: true,
	});
	try {
		third.buttons.export.fire('click');
		third.doc.activeElement = third.body;
		third.fireLoad();
		assert.equal(third.headings['wp-pusher'].focusCount, 1);
		assert.equal(third.headings.export.focusCount, 1);
	} finally {
		third.cleanup();
	}

	// If the root was detached before load, do not attempt to focus a stale heading.
	const fourth = mountChooser({
		modes: ['export', 'import', 'wp-pusher'],
		hash: '#ran-booster-portability-wp-pusher',
		readyState: 'interactive',
		keepGlobals: true,
	});
	try {
		fourth.root.isConnected = false;
		fourth.doc.activeElement = fourth.body;
		fourth.fireLoad();
		assert.equal(fourth.headings['wp-pusher'].focusCount, 1);
	} finally {
		fourth.cleanup();
	}
});
