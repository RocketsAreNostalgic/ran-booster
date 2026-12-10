import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);

function loadInitializer() {
	const signature = '\tfunction initPackageOperationControls() {';
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, 'The package operation initializer must exist.');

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

	assert.notEqual(
		end,
		-1,
		'The package operation initializer must be complete.'
	);

	return Function(`"use strict"; return (${source.slice(start, end)});`)();
}

function createFieldFixture({
	policy = 'manual',
	initialDescribedBy = 'ran-booster-deployment-policy-description',
	withDevWarning = true,
	withImmutabilityWarning = true,
	standalone = false,
} = {}) {
	const changeListeners = [];
	const selectAttributes = new Map();
	if (initialDescribedBy !== null) {
		selectAttributes.set('aria-describedby', initialDescribedBy);
	}
	const select = {
		value: policy,
		getAttribute(name) {
			return selectAttributes.has(name)
				? selectAttributes.get(name)
				: null;
		},
		setAttribute(name, value) {
			selectAttributes.set(name, String(value));
		},
		removeAttribute(name) {
			selectAttributes.delete(name);
		},
		addEventListener(type, listener) {
			if (type === 'change') {
				changeListeners.push(listener);
			}
		},
	};
	const devWarning = withDevWarning ? { hidden: false } : null;
	const releaseWarning = withImmutabilityWarning
		? {
				id: 'ran-booster-release-not-immutable-warning',
				hidden: policy !== 'automatic',
			}
		: null;
	const operation = {
		querySelector(selector) {
			if (selector === '[data-ran-booster-local-development-warning]') {
				return devWarning;
			}
			if (
				selector === '[data-ran-booster-release-not-immutable-warning]'
			) {
				return releaseWarning;
			}
			return null;
		},
	};
	const field = {
		dataset: {},
		querySelector(selector) {
			if (selector === '.ran-booster-deployment-policy-input') {
				return select;
			}
			if (selector === '[data-ran-booster-local-development-warning]') {
				return devWarning;
			}
			if (
				selector === '[data-ran-booster-release-not-immutable-warning]'
			) {
				return releaseWarning;
			}
			return null;
		},
		closest(selector) {
			return !standalone &&
				selector === '.ran-booster-package-operation-settings'
				? operation
				: null;
		},
	};

	const triggerChange = (nextPolicy) => {
		select.value = nextPolicy;
		for (const listener of changeListeners) {
			listener();
		}
	};

	return {
		changeListeners,
		devWarning,
		field,
		releaseWarning,
		select,
		selectAttributes,
		triggerChange,
	};
}

test('live Updates select switches manual -> automatic -> disabled -> automatic while keeping dev warning intact', () => {
	const state = createFieldFixture({ policy: 'manual' });
	globalThis.document = {
		addEventListener() {},
		querySelectorAll(selector) {
			return selector === '.ran-booster-deployment-policy-field'
				? [state.field]
				: [];
		},
	};
	globalThis.window = { ranBoosterReasonTooltipInitialized: true };

	try {
		loadInitializer()();

		// Initial state: manual hides release immutability warning and keeps local-dev warning visible.
		assert.equal(state.releaseWarning.hidden, true);
		assert.equal(state.devWarning.hidden, false);
		assert.equal(
			state.select.getAttribute('aria-describedby'),
			'ran-booster-deployment-policy-description'
		);

		// manual -> automatic reveals release immutability warning and adds its id to aria-describedby.
		state.triggerChange('automatic');
		assert.equal(state.releaseWarning.hidden, false);
		assert.equal(state.devWarning.hidden, false);
		assert.equal(
			state.select.getAttribute('aria-describedby'),
			'ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning'
		);

		// automatic -> disabled hides both warnings and restores aria-describedby.
		state.triggerChange('disabled');
		assert.equal(state.releaseWarning.hidden, true);
		assert.equal(state.devWarning.hidden, true);
		assert.equal(
			state.select.getAttribute('aria-describedby'),
			'ran-booster-deployment-policy-description'
		);

		// disabled -> automatic reveals both warnings again without duplicating aria-describedby tokens.
		state.triggerChange('automatic');
		assert.equal(state.releaseWarning.hidden, false);
		assert.equal(state.devWarning.hidden, false);
		assert.equal(
			state.select.getAttribute('aria-describedby'),
			'ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning'
		);

		// automatic -> manual hides release immutability warning while keeping local-dev warning visible.
		state.triggerChange('manual');
		assert.equal(state.releaseWarning.hidden, true);
		assert.equal(state.devWarning.hidden, false);
		assert.equal(
			state.select.getAttribute('aria-describedby'),
			'ran-booster-deployment-policy-description'
		);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('standalone field without initial aria-describedby adds and removes warning id cleanly', () => {
	const state = createFieldFixture({
		policy: 'automatic',
		initialDescribedBy: null,
		withDevWarning: false,
		standalone: true,
	});
	globalThis.document = {
		addEventListener() {},
		querySelectorAll(selector) {
			return selector === '.ran-booster-deployment-policy-field'
				? [state.field]
				: [];
		},
	};
	globalThis.window = { ranBoosterReasonTooltipInitialized: true };

	try {
		loadInitializer()();
		assert.equal(state.releaseWarning.hidden, false);
		assert.equal(
			state.select.getAttribute('aria-describedby'),
			'ran-booster-release-not-immutable-warning'
		);

		state.triggerChange('manual');
		assert.equal(state.releaseWarning.hidden, true);
		assert.equal(state.select.getAttribute('aria-describedby'), null);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('re-initialization does not double-bind listeners and HTMX swap/historyRestore re-sync cleanly', () => {
	const documentListeners = new Map();
	let activeField = createFieldFixture({ policy: 'manual' });
	let activeForm = {
		id: 'ran-booster-package-edit-form',
		dataset: {},
		elements: [],
		hasAttribute: () => false,
		addEventListener() {},
	};

	const document = {
		readyState: 'complete',
		addEventListener(type, listener) {
			if (!documentListeners.has(type)) {
				documentListeners.set(type, []);
			}
			documentListeners.get(type).push(listener);
		},
		querySelector(selector) {
			if (
				selector ===
				'#ran-booster-package-edit-form, #ran-booster-package-create-form'
			) {
				return activeForm;
			}
			return null;
		},
		querySelectorAll(selector) {
			if (selector === '.ran-booster-deployment-policy-field') {
				return [activeField.field];
			}
			return [];
		},
	};
	const window = {
		location: { href: 'https://example.test/wp-admin/admin.php' },
		history: { state: null, replaceState() {} },
		ranBoosterReasonTooltipInitialized: true,
		addEventListener() {},
	};

	vm.runInNewContext(source, {
		document,
		window,
		URL,
		wp: { i18n: {} },
		queueMicrotask,
	});

	assert.equal(activeField.changeListeners.length, 1);
	assert.equal(activeField.releaseWarning.hidden, true);

	// Re-firing htmx:afterSwap on the same bound DOM node does not add a duplicate listener.
	for (const listener of documentListeners.get('htmx:afterSwap') ?? []) {
		listener({
			detail: { target: { id: 'ran-booster-package-edit-region' } },
		});
	}
	assert.equal(activeField.changeListeners.length, 1);

	// Swapping in a fresh edit region binds the new field once and syncs its initial state.
	activeField = createFieldFixture({ policy: 'automatic' });
	for (const listener of documentListeners.get('htmx:afterSwap') ?? []) {
		listener({
			detail: { target: { id: 'ran-booster-package-edit-region' } },
		});
	}
	assert.equal(activeField.changeListeners.length, 1);
	assert.equal(activeField.releaseWarning.hidden, false);
	activeField.triggerChange('disabled');
	assert.equal(activeField.releaseWarning.hidden, true);

	// History restore replaces DOM nodes with clones that keep dataset flags but drop listeners.
	const restoredField = createFieldFixture({ policy: 'manual' });
	restoredField.field.dataset.ranBoosterOperationControlsBound = 'true';
	activeField = restoredField;
	activeForm = {
		id: 'ran-booster-package-edit-form',
		dataset: { ranBoosterLeaveGuardBound: 'true' },
		elements: [],
		hasAttribute: () => false,
		addEventListener() {},
	};
	for (const listener of documentListeners.get('htmx:historyRestore') ?? []) {
		listener();
	}
	assert.equal(restoredField.changeListeners.length, 1);
	assert.equal(restoredField.releaseWarning.hidden, true);
	restoredField.triggerChange('automatic');
	assert.equal(restoredField.releaseWarning.hidden, false);
});
