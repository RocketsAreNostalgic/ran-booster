import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);

function loadFunction(name) {
	const signature = `\tfunction ${name}(`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, `The ${name} function must exist.`);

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

	assert.notEqual(end, -1, `The ${name} function must be complete.`);

	return Function(
		'document',
		`"use strict"; return (${source.slice(start, end)});`
	);
}

function removalForm() {
	const listeners = new Map();
	const attributes = new Map();
	const confirmation = {
		checked: false,
		focused: false,
		addEventListener(type, listener) {
			listeners.set(`confirmation:${type}`, listener);
		},
		focus() {
			this.focused = true;
		},
	};
	const submit = { disabled: false };
	const form = {
		dataset: {},
		addEventListener(type, listener) {
			listeners.set(`form:${type}`, listener);
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-package-removal-confirm]') {
				return confirmation;
			}
			if (selector === '[data-ran-booster-package-removal-submit]') {
				return submit;
			}
			return null;
		},
		setAttribute(name, value) {
			attributes.set(name, String(value));
		},
	};

	return { attributes, confirmation, form, listeners, submit };
}

function environment(forms) {
	return {
		querySelectorAll(selector) {
			assert.equal(
				selector,
				'[data-ran-booster-confirmed-package-removal]'
			);
			return forms.map((fixture) => fixture.form);
		},
	};
}

test('each package-removal submit follows only its own confirmation checkbox', () => {
	const first = removalForm();
	const second = removalForm();
	const initialize = loadFunction('initConfirmedPackageRemovals')(
		environment([first, second])
	);

	initialize();
	assert.equal(first.submit.disabled, true);
	assert.equal(second.submit.disabled, true);

	first.confirmation.checked = true;
	first.listeners.get('confirmation:change')();
	assert.equal(first.submit.disabled, false);
	assert.equal(second.submit.disabled, true);

	first.confirmation.checked = false;
	first.listeners.get('confirmation:change')();
	assert.equal(first.submit.disabled, true);
});

test('an unchecked package-removal submit is blocked and focuses confirmation', () => {
	const fixture = removalForm();
	const initialize = loadFunction('initConfirmedPackageRemovals')(
		environment([fixture])
	);
	initialize();

	let prevented = false;
	fixture.listeners.get('form:submit')({
		preventDefault() {
			prevented = true;
		},
	});

	assert.equal(prevented, true);
	assert.equal(fixture.confirmation.focused, true);
	assert.equal(fixture.submit.disabled, true);
	assert.equal(fixture.attributes.has('aria-busy'), false);
});

test('a confirmed package-removal submit leaves busy ownership to the shared runtime', () => {
	const fixture = removalForm();
	const initialize = loadFunction('initConfirmedPackageRemovals')(
		environment([fixture])
	);
	initialize();
	fixture.confirmation.checked = true;
	fixture.listeners.get('confirmation:change')();

	let prevented = false;
	fixture.listeners.get('form:submit')({
		preventDefault() {
			prevented = true;
		},
	});

	assert.equal(prevented, false);
	assert.equal(fixture.submit.disabled, false);
	assert.equal(fixture.attributes.has('aria-busy'), false);
});

test('package-removal initialization is idempotent', () => {
	const fixture = removalForm();
	const initialize = loadFunction('initConfirmedPackageRemovals')(
		environment([fixture])
	);
	initialize();
	const listenerCount = fixture.listeners.size;
	initialize();

	assert.equal(fixture.listeners.size, listenerCount);
	assert.equal(fixture.form.dataset.ranBoosterPackageRemovalBound, 'true');
});

test('danger-zone markup avoids hardcoded disabled on submit buttons while JS progressively gates unchecked forms', () => {
	const view = fs.readFileSync(
		new URL('../../views/packages/danger-zone.php', import.meta.url),
		'utf8'
	);
	const buttons =
		view.match(
			/<button\b(?:(?!<\/button>)[\s\S])*?data-ran-booster-package-removal-submit(?:(?!<\/button>)[\s\S])*?>/g
		) || [];
	assert.equal(buttons.length, 2);
	for (const tag of buttons) {
		assert.doesNotMatch(tag, /\sdisabled(?:\s|=|>)/);
	}

	const preChecked = removalForm();
	preChecked.confirmation.checked = true;
	const unchecked = removalForm();
	const initialize = loadFunction('initConfirmedPackageRemovals')(
		environment([preChecked, unchecked])
	);
	initialize();

	assert.equal(preChecked.submit.disabled, false);
	assert.equal(unchecked.submit.disabled, true);
});

function readoptFixture({ hydrated = true } = {}) {
	const linkListeners = [];
	const link = {
		dataset: {},
		addEventListener(type, listener) {
			if (type === 'click') {
				linkListeners.push(listener);
			}
		},
	};
	const readoptInput = {
		disabled: true,
		removedAttributes: [],
		value: '0',
		removeAttribute(name) {
			this.removedAttributes.push(name);
		},
	};
	const confirmation = {
		focused: false,
		focus() {
			this.focused = true;
		},
	};
	const unlinkForm = {
		querySelector(selector) {
			if (selector === '[data-ran-booster-package-removal-confirm]') {
				return confirmation;
			}
			if (
				selector ===
				'[data-ran-booster-readopt-input], input[name="ran_booster[readopt]"]'
			) {
				return readoptInput;
			}
			return null;
		},
	};
	const trigger = hydrated
		? {
				expanded: 'false',
				clicked: 0,
				getAttribute(name) {
					return name === 'aria-expanded' ? this.expanded : null;
				},
				click() {
					this.clicked += 1;
					this.expanded = 'true';
				},
			}
		: null;
	const details = { open: false };
	const scrollCalls = [];
	const host = {
		scrollIntoView(options) {
			scrollCalls.push(options);
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-unlink-form]') {
				return unlinkForm;
			}
			if (
				selector ===
				'[role="button"][aria-expanded], button[aria-expanded]'
			) {
				return trigger;
			}
			if (
				selector === ':scope > details:not([open]), details:not([open])'
			) {
				return details.open ? null : details;
			}
			return null;
		},
	};
	const doc = {
		activeElement: null,
		querySelector(selector) {
			return selector ===
				'[data-ran-booster-ui-disclosure="package-danger-zone"]'
				? host
				: null;
		},
		querySelectorAll(selector) {
			return selector === '[data-ran-booster-readopt-shortcut]'
				? [link]
				: [];
		},
	};

	return {
		confirmation,
		details,
		doc,
		link,
		linkListeners,
		readoptInput,
		scrollCalls,
		trigger,
	};
}

test('clicking the re-adopt shortcut opens hydrated Danger zone, enables readopt, scrolls smoothly, and focuses confirmation', () => {
	const fixture = readoptFixture({ hydrated: true });
	const initialize = loadFunction('initReadoptShortcuts')(fixture.doc);
	initialize();

	assert.equal(fixture.linkListeners.length, 1);
	let prevented = false;
	fixture.linkListeners[0]({
		preventDefault() {
			prevented = true;
		},
	});

	assert.equal(prevented, true);
	assert.equal(fixture.trigger.clicked, 1);
	assert.equal(fixture.trigger.expanded, 'true');
	assert.equal(fixture.readoptInput.disabled, false);
	assert.deepEqual(fixture.readoptInput.removedAttributes, ['disabled']);
	assert.equal(fixture.readoptInput.value, '1');
	assert.deepEqual(fixture.scrollCalls, [
		{ behavior: 'smooth', block: 'nearest' },
	]);
	assert.equal(fixture.confirmation.focused, true);
});

test('clicking the re-adopt shortcut opens native details fallback and initializes idempotently', () => {
	const fixture = readoptFixture({ hydrated: false });
	const initialize = loadFunction('initReadoptShortcuts')(fixture.doc);
	initialize();
	initialize();

	assert.equal(fixture.linkListeners.length, 1);
	assert.equal(fixture.link.dataset.ranBoosterReadoptShortcutBound, 'true');

	let prevented = false;
	fixture.linkListeners[0]({
		preventDefault() {
			prevented = true;
		},
	});

	assert.equal(prevented, true);
	assert.equal(fixture.details.open, true);
	assert.equal(fixture.readoptInput.disabled, false);
	assert.equal(fixture.readoptInput.value, '1');
	assert.equal(fixture.confirmation.focused, true);
});
