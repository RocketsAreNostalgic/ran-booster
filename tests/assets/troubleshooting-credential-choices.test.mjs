import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

test('diagnostic region replacements bind credential choices once per new form', () => {
	const listeners = new Map();
	let region;
	const document = {
		readyState: 'loading',
		addEventListener(name, callback) {
			listeners.set(name, callback);
		},
		querySelector(selector) {
			return selector ===
				'#ran-booster-troubleshooting-diagnostics-region'
				? region
				: null;
		},
	};
	const wp = {
		domReady(callback) {
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', callback, {
					once: true,
				});
				return;
			}
			callback();
		},
	};
	vm.runInNewContext(source, { document, window: { wp }, wp });
	const swap = listeners.get('htmx:afterSwap');
	for (let i = 0; i < 3; i += 1) {
		let change;
		let binds = 0;
		const provider = {
			value: 'gh',
			addEventListener(name, callback) {
				assert.equal(name, 'change');
				binds += 1;
				change = callback;
			},
		};
		const options = [
			{ dataset: { provider: 'gh' } },
			{ dataset: { provider: 'bb' } },
		];
		const credential = {
			options,
			selectedIndex: 0,
			value: 'gh-secret',
			querySelectorAll: () => options,
		};
		const form = {
			dataset: {},
			querySelector: (selector) =>
				selector.endsWith('__provider') ? provider : credential,
		};
		region = { querySelector: () => form };
		const event = {
			detail: {
				target: {
					id: 'ran-booster-troubleshooting-diagnostics-region',
				},
			},
		};
		swap(event);
		swap(event);
		assert.equal(binds, 1);
		assert.equal(options[0].disabled, false);
		assert.equal(options[1].hidden, true);
		provider.value = 'bb';
		change();
		assert.equal(options[0].disabled, true);
		assert.equal(options[1].hidden, false);
		assert.equal(credential.value, '');

		// Empty provider ("All registered providers") leaves grouped credentials enabled for no-JS/validation parity.
		credential.selectedIndex = 1;
		credential.value = 'bb-secret';
		provider.value = '';
		change();
		assert.equal(options[0].disabled, false);
		assert.equal(options[0].hidden, false);
		assert.equal(options[1].disabled, false);
		assert.equal(options[1].hidden, false);
		assert.equal(credential.value, 'bb-secret');
	}

	// Single-provider forms omit the provider selector and skip binding without error.
	const singleForm = {
		dataset: {},
		querySelector: (selector) =>
			selector.endsWith('__provider') ? null : { options: [] },
	};
	region = { querySelector: () => singleForm };
	swap({
		detail: {
			target: { id: 'ran-booster-troubleshooting-diagnostics-region' },
		},
	});
	assert.equal(
		singleForm.dataset.ranBoosterCredentialChoicesBound,
		undefined
	);
});

test('diagnostics validation error focuses provider select and announces once across swap and settle', () => {
	const listeners = new Map();
	const announcements = [];
	const body = {};
	const doc = {
		readyState: 'loading',
		body,
		activeElement: body,
		addEventListener(name, callback) {
			listeners.set(name, callback);
		},
		querySelector(selector) {
			return selector ===
				'#ran-booster-troubleshooting-diagnostics-region'
				? region
				: null;
		},
	};
	const focusCalls = [];
	let scrolled = 0;
	const details = { open: false };
	const invalidProvider = {
		ownerDocument: doc,
		closest: (selector) => (selector === 'details' ? details : null),
		focus(options) {
			focusCalls.push(options);
			doc.activeElement = invalidProvider;
		},
		scrollIntoView() {
			scrolled += 1;
		},
	};
	const errorEl = {
		textContent:
			'Choose a Git provider before checking a saved credential or repository.',
	};
	const region = {
		contains: () => false,
		querySelector(selector) {
			if (
				selector ===
				'#ran-booster-troubleshooting-provider[aria-invalid="true"]'
			) {
				return invalidProvider;
			}
			if (selector === '#ran-booster-troubleshooting-provider-error') {
				return errorEl;
			}
			return null;
		},
	};
	const wp = { domReady() {} };
	const window = {
		wp,
		ranBoosterAnnounce(message, politeness, host) {
			announcements.push({ message, politeness, host });
		},
	};
	vm.runInNewContext(source, { document: doc, window, wp });
	const event = {
		detail: {
			target: { id: 'ran-booster-troubleshooting-diagnostics-region' },
		},
	};
	listeners.get('htmx:afterSwap')(event);
	assert.equal(details.open, true);
	assert.equal(focusCalls.length, 1);
	assert.equal(focusCalls[0].preventScroll, true);
	assert.equal(scrolled, 1);
	assert.equal(announcements.length, 1);
	assert.deepEqual(announcements[0], {
		message:
			'Choose a Git provider before checking a saved credential or repository.',
		politeness: 'assertive',
		host: errorEl,
	});

	// If disclosure hydration drops focus back to body before settle, settle restores focus without re-announcing.
	doc.activeElement = body;
	listeners.get('htmx:afterSettle')(event);
	assert.equal(focusCalls.length, 2);
	assert.equal(doc.activeElement, invalidProvider);
	assert.equal(announcements.length, 1);
});
