import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-portability.js', import.meta.url),
	'utf8'
);

function loadChooser() {
	const signature = '\tfunction initPortabilityModeChooser() {';
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, 'The chooser function must exist.');

	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}

	assert.notEqual(end, -1, 'The chooser function must be complete.');

	return Function(`"use strict"; return (${source.slice(start, end)});`)();
}

function element(attributes = {}) {
	return {
		hidden: true,
		id: attributes.id || '',
		attributes: { ...attributes },
		addEventListener() {},
		focus() {},
		getAttribute(name) {
			return this.attributes[name] ?? null;
		},
		setAttribute(name, value) {
			this.attributes[name] = value;
		},
		querySelector() {
			return null;
		},
	};
}

// Opens the page at #ran-booster-portability-<mode> with one add-on pair for that mode.
function openFragment(mode) {
	const button = element({ 'data-portability-mode': mode });
	const flow = element({ id: `ran-booster-portability-${mode}` });
	const root = {
		querySelector() {
			return null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-portability-mode]') {
				return [button];
			}
			return selector === '.ran-booster-portability__flow' ? [flow] : [];
		},
	};

	globalThis.document = {
		querySelector(selector) {
			return selector === '.ran-booster-portability' ? root : null;
		},
	};
	globalThis.window = {
		location: { hash: `#ran-booster-portability-${mode}` },
	};

	try {
		loadChooser()();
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

// The same grammar the Transporter view enforces for an add-on mode name.
const modes = [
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
];

for (const [mode, opens] of modes) {
	test(`the ${JSON.stringify(mode)} fragment ${opens ? 'opens' : 'does not open'} its flow`, () => {
		assert.equal(openFragment(mode), opens);
	});
}
