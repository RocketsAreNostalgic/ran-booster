import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import v8 from 'node:v8';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);

function loadFunction(name, scope = {}) {
	const signature = `\tfunction ${name}() {`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, 'The package source initializer must exist.');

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
		'The package source initializer must be complete.'
	);

	return Function(
		...Object.keys(scope),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(scope));
}

function simpleSprintf(format, ...args) {
	let positional = 0;
	return format.replace(/%(?:(\d+)\$)?s/g, (_, index) => {
		const value =
			index !== undefined ? args[Number(index) - 1] : args[positional++];
		return String(value ?? '');
	});
}

function loadInitializer() {
	return loadFunction('initPackageSourceControls', {
		__: (text) => text,
		_x: (text) => text,
		sprintf: simpleSprintf,
	});
}

function classListFixture(initial = []) {
	const classes = new Set(initial);

	return {
		contains(name) {
			return classes.has(name);
		},
		toggle(name, active) {
			if (active) {
				classes.add(name);
			} else {
				classes.delete(name);
			}
		},
	};
}

test('an explicit Advanced settings route is consumed after its first render', () => {
	let replaced = '';
	const window = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&source_view=release_asset&ran_booster_open_advanced=1#ran-booster-advanced-source-settings',
		},
		history: {
			state: { retained: true },
			replaceState(state, title, url) {
				assert.deepEqual(state, { retained: true });
				assert.equal(title, '');
				replaced = String(url);
			},
		},
	};

	loadFunction('consumeAdvancedSettingsOpenRequest', { URL, window })();

	assert.equal(
		replaced,
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&source_view=release_asset#ran-booster-advanced-source-settings'
	);
});

function tabFixture(sourceName, selected = false) {
	const listeners = new Map();
	const attributes = new Map([
		['data-ran-booster-source-choice', sourceName],
		['aria-pressed', selected ? 'true' : 'false'],
	]);
	const tab = {
		classList: classListFixture(selected ? ['is-selected'] : []),
		disabled: false,
		tagName: 'BUTTON',
		click() {
			listeners.get('click')?.();
		},
		focus() {},
		getAttribute(name) {
			return attributes.get(name) ?? null;
		},
		setAttribute(name, value) {
			attributes.set(name, value);
		},
		addEventListener(type, listener) {
			listeners.set(type, listener);
		},
	};

	return { attributes, listeners, tab };
}

function fixture(
	repositoryValue = '',
	paused = false,
	repositoryFound = repositoryValue.trim() !== ''
) {
	const repositoryListeners = new Map();
	const branchListeners = new Map();
	const subdirectoryListeners = new Map();
	const linkChoice = { checked: false };
	const formListeners = new Map();
	const formAttributes = new Map([
		['data-ran-booster-package-create', '1'],
		['data-ran-booster-package-mutation-available', '1'],
		['data-ran-booster-repository-found', repositoryFound ? '1' : '0'],
	]);
	const branch = tabFixture('branch', true);
	const release = tabFixture('release_asset');
	const branchPane = {
		hidden: false,
		getAttribute() {
			return 'branch';
		},
	};
	const releasePane = {
		hidden: true,
		getAttribute() {
			return 'release_asset';
		},
	};
	const sourceEvents = [];
	const sourceControls = {
		dataset: {},
		disabled: false,
		closest() {
			return form;
		},
		dispatchEvent(event) {
			sourceEvents.push(event);
			if (event.bubbles) {
				formListeners.get(event.type)?.(event);
			}
		},
		querySelectorAll(selector) {
			return selector === '[data-ran-booster-source-choice]'
				? [release.tab, branch.tab]
				: [branchPane, releasePane];
		},
	};
	const repository = {
		value: repositoryValue,
		checkValidity() {
			return this.value.length <= 512;
		},
		addEventListener(type, listener) {
			repositoryListeners.set(type, listener);
		},
	};
	const branchInput = {
		value: 'main',
		addEventListener(type, listener) {
			branchListeners.set(type, listener);
		},
	};
	const subdirectoryAttributes = new Map([
		[
			'aria-describedby',
			'ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help',
		],
		['aria-invalid', 'true'],
	]);
	const subdirectoryInput = {
		value: 'plugins/missing',
		customValidity: '',
		getAttribute(name) {
			return subdirectoryAttributes.get(name) ?? null;
		},
		setAttribute(name, value) {
			subdirectoryAttributes.set(name, value);
		},
		removeAttribute(name) {
			subdirectoryAttributes.delete(name);
		},
		setCustomValidity(message) {
			this.customValidity = message;
		},
		addEventListener(type, listener) {
			subdirectoryListeners.set(type, listener);
		},
	};
	const subdirectoryError = {
		id: 'ran-booster-repository-subdirectory-error',
		hidden: false,
	};
	const providerOptions = [
		{
			value: 'gh',
			textContent: 'GitHub',
			getAttribute: (name) => (name === 'data-label' ? 'GitHub' : null),
		},
		{
			value: 'bb',
			textContent: 'Bitbucket',
			getAttribute: (name) =>
				name === 'data-label' ? 'Bitbucket' : null,
		},
	];
	const providerSelect = {
		options: providerOptions,
		selectedIndex: 0,
		value: 'gh',
	};
	const credentialOptions = [
		{
			value: '',
			textContent: 'Default / public repository',
			getAttribute: () => null,
		},
		{
			value: 'cred_1',
			textContent: 'Deploy token — Personal access token · fine-grained',
			getAttribute: () => null,
		},
	];
	const credentialSelect = {
		options: credentialOptions,
		selectedIndex: 0,
		value: '',
		checkValidity: () => true,
	};
	const policySelect = {
		value: 'manual',
	};
	const summary = {
		repositoryValue: { textContent: '—' },
		repositoryMeta: { textContent: 'GitHub · Public' },
		sourceRow: { hidden: !repositoryFound },
		sourceValue: { textContent: 'Branch' },
		sourceMeta: {
			textContent: 'Installs the latest commit on main',
			hidden: false,
		},
		updatesValue: { textContent: 'Manual' },
		pausedBadge: { hidden: !paused },
		wordpressValue: { textContent: 'Inactive' },
		wordpressMeta: {
			textContent: 'Activate it after installing.',
			hidden: false,
		},
	};
	const summaryAside = {
		querySelector(selector) {
			return (
				{
					'[data-ran-booster-install-summary-repository-value]':
						summary.repositoryValue,
					'[data-ran-booster-install-summary-repository-meta]':
						summary.repositoryMeta,
					'[data-ran-booster-install-summary-source]':
						summary.sourceRow,
					'[data-ran-booster-install-summary-source-value]':
						summary.sourceValue,
					'[data-ran-booster-install-summary-source-meta]':
						summary.sourceMeta,
					'[data-ran-booster-install-summary-updates-value]':
						summary.updatesValue,
					'[data-ran-booster-install-summary-paused]': paused
						? summary.pausedBadge
						: null,
					'[data-ran-booster-install-summary-wordpress-value]':
						summary.wordpressValue,
					'[data-ran-booster-install-summary-wordpress-meta]':
						summary.wordpressMeta,
				}[selector] ?? null
			);
		},
	};
	const guidance = { hidden: false };
	const installButtons = [{ disabled: false }, { disabled: false }];
	const installActions = {
		hidden: false,
		querySelectorAll() {
			return installButtons;
		},
	};
	const branchLinkChoice = { hidden: false };
	const releaseInstallError = { hidden: true };
	const policyHints = [
		{
			hidden: false,
			getAttribute() {
				return 'branch';
			},
		},
		{
			hidden: true,
			getAttribute() {
				return 'release_asset';
			},
		},
	];
	const form = {
		dataset: {},
		closest() {
			return {
				querySelector: (selector) =>
					selector === '[data-ran-booster-install-summary]'
						? summaryAside
						: null,
			};
		},
		getAttribute(name) {
			return formAttributes.get(name) ?? null;
		},
		setAttribute(name, value) {
			formAttributes.set(name, value);
		},
		querySelectorAll(selector) {
			return selector === '[data-ran-booster-policy-source]'
				? policyHints
				: [];
		},
		querySelector(selector) {
			return {
				'.ran-booster-repository-input': repository,
				'.ran-booster-provider-input': providerSelect,
				'.ran-booster-credential-input': credentialSelect,
				'.ran-booster-branch-input': branchInput,
				'.ran-booster-subdirectory-input': subdirectoryInput,
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]':
					policySelect,
				'[data-ran-booster-field-error="subdirectory"]':
					subdirectoryError,
				'[data-ran-booster-source-controls]': sourceControls,
				'[data-ran-booster-source-repository-guidance]': guidance,
				'[data-ran-booster-branch-install-actions]': installActions,
				'[data-ran-booster-branch-link-choice]': branchLinkChoice,
				'[data-ran-booster-release-install-error]': releaseInstallError,
				'#ran-booster-branch-paused-warning': paused ? {} : null,
				'input[name="ran_booster[dry-run]"]:is([type="hidden"], :checked)':
					linkChoice.checked ? linkChoice : null,
			}[selector];
		},
		addEventListener(type, listener) {
			formListeners.set(type, listener);
		},
	};

	globalThis.document = {
		querySelector(selector) {
			return selector === '[data-ran-booster-install-summary]'
				? summaryAside
				: null;
		},
		querySelectorAll(selector) {
			return selector === '[data-ran-booster-package-create="1"]'
				? [form]
				: [sourceControls];
		},
	};
	globalThis.window = {
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.bubbles = Boolean(options?.bubbles);
				this.detail = options?.detail;
			}
		},
	};

	return {
		branch,
		branchInput,
		branchLinkChoice,
		branchListeners,
		branchPane,
		credentialSelect,
		form,
		formAttributes,
		formListeners,
		guidance,
		installActions,
		installButtons,
		linkChoice,
		policyHints,
		policySelect,
		providerSelect,
		release,
		releaseInstallError,
		releasePane,
		repository,
		repositoryListeners,
		sourceControls,
		sourceEvents,
		subdirectoryAttributes,
		subdirectoryError,
		subdirectoryInput,
		subdirectoryListeners,
		summary,
	};
}

test('source and install controls wait for a found repository and re-mute on repository edits', () => {
	const state = fixture();

	try {
		loadInitializer()();

		assert.equal(state.sourceControls.disabled, true);
		assert.equal(state.guidance.hidden, false);
		assert.equal(state.summary.sourceRow.hidden, true);
		assert.equal(state.summary.repositoryValue.textContent, '—');
		assert.equal(
			state.installButtons.every((button) => button.disabled),
			true
		);

		// Typing an owner name or unverified owner/repo keeps source cards and Install disabled.
		state.repository.value = 'owner';
		state.repositoryListeners.get('input')();
		assert.equal(state.sourceControls.disabled, true);
		assert.equal(state.guidance.hidden, false);
		assert.equal(state.summary.sourceRow.hidden, true);
		assert.equal(
			state.installButtons.every((button) => button.disabled),
			true
		);

		state.repository.value = 'owner/package';
		state.repositoryListeners.get('input')();
		assert.equal(state.sourceControls.disabled, true);
		assert.equal(state.guidance.hidden, false);
		assert.equal(
			state.installButtons.every((button) => button.disabled),
			true
		);

		// Only once lookup reports Repository found. do source cards and Install unlock.
		state.form.setAttribute('data-ran-booster-repository-found', '1');
		state.formListeners.get('ran-booster:repository-context-changed')();

		assert.equal(state.sourceControls.disabled, false);
		assert.equal(state.guidance.hidden, true);
		assert.equal(state.summary.sourceRow.hidden, false);
		assert.equal(
			state.summary.repositoryValue.textContent,
			'owner/package'
		);
		assert.equal(
			state.installButtons.every((button) => !button.disabled),
			true
		);

		// Choose Releases and edit branch/subfolder, then edit repository: re-mutes while preserving selections.
		state.release.tab.click();
		state.branchInput.value = 'develop';
		state.subdirectoryInput.value = 'packages/demo';
		state.form.setAttribute('data-ran-booster-repository-found', '0');
		state.repository.value = 'owner/other';
		state.repositoryListeners.get('input')();

		assert.equal(state.sourceControls.disabled, true);
		assert.equal(state.guidance.hidden, false);
		assert.equal(state.summary.sourceRow.hidden, true);
		assert.equal(state.summary.repositoryValue.textContent, '—');
		assert.equal(
			state.installButtons.every((button) => button.disabled),
			true
		);
		assert.equal(state.release.attributes.get('aria-pressed'), 'false');
		assert.equal(state.branch.attributes.get('aria-pressed'), 'false');
		assert.equal(state.branchInput.value, 'develop');
		assert.equal(state.subdirectoryInput.value, 'packages/demo');
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('while branch sources are paused Install stays disabled on Branch even when linking a working copy, but stays enabled on Releases', () => {
	const state = fixture('', true, false);
	const allDisabled = (expected) =>
		assert.equal(
			state.installButtons.every(
				(button) => button.disabled === expected
			),
			true
		);

	try {
		loadInitializer()();
		allDisabled(true);

		// A found repository alone does not enable a paused Branch install.
		state.repository.value = 'owner/package';
		state.form.setAttribute('data-ran-booster-repository-found', '1');
		state.formListeners.get('ran-booster:repository-context-changed')();
		allDisabled(true);
		assert.equal(state.summary.pausedBadge.hidden, false);

		// Selecting a working-copy Connect target updates the summary but keeps submit disabled while Branch is paused.
		state.linkChoice.checked = true;
		state.formListeners.get('change')();
		allDisabled(true);
		assert.equal(state.summary.pausedBadge.hidden, false);
		assert.equal(state.summary.wordpressValue.textContent, 'Unchanged');
		assert.equal(state.summary.wordpressMeta.hidden, true);
		assert.equal(
			state.summary.sourceMeta.textContent,
			'Updates from the latest commit on main'
		);

		// Switching to Releases clears the branch pause refusal and hides the Paused badge.
		state.release.tab.click();
		allDisabled(false);
		assert.equal(state.summary.pausedBadge.hidden, true);

		// Switching back to Branch restores pause gating even with the working-copy Connect target selected.
		state.branch.tab.click();
		allDisabled(true);
		assert.equal(state.summary.pausedBadge.hidden, false);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('a paused form with a working-copy link target on load starts with Install disabled on Branch and enables on Releases', () => {
	const state = fixture('owner/package', true, true);
	state.linkChoice.checked = true;

	try {
		loadInitializer()();
		assert.equal(
			state.installButtons.every((button) => button.disabled === true),
			true
		);

		state.release.tab.click();
		allEnabled(state);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('without a pause the link choice does not gate Install', () => {
	const state = fixture('owner/package', false, true);

	try {
		loadInitializer()();
		allEnabled(state);
		state.formListeners.get('change')();
		allEnabled(state);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

function allEnabled(state) {
	assert.equal(
		state.installButtons.every((button) => !button.disabled),
		true
	);
}

test('package source choices reveal their matching panels, keep shared Install actions visible, and toggle only link choice', () => {
	const state = fixture('owner/package', false, true);

	try {
		loadInitializer()();
		state.release.tab.click();

		assert.equal(state.release.attributes.get('aria-pressed'), 'true');
		assert.equal(state.branch.attributes.get('aria-pressed'), 'false');
		assert.equal(state.branchPane.hidden, true);
		assert.equal(state.releasePane.hidden, false);
		assert.equal(state.installActions.hidden, false);
		assert.equal(state.branchLinkChoice.hidden, true);
		assert.deepEqual(
			state.policyHints.map((hint) => hint.hidden),
			[true, false]
		);
		state.branch.tab.click();
		assert.deepEqual(
			state.policyHints.map((hint) => hint.hidden),
			[false, true]
		);
		assert.equal(state.installActions.hidden, false);
		assert.equal(state.branchLinkChoice.hidden, false);
		state.release.tab.click();
		assert.equal(
			state.sourceEvents.at(-1).type,
			'ran-booster:package-source-changed'
		);
		assert.deepEqual(state.sourceEvents.at(-1).detail, {
			source: 'release_asset',
		});
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('install summary aside stays synchronized across provider, credential, branch, policy, release sync, and subfolder input', () => {
	const state = fixture('owner/package', false, true);

	try {
		loadInitializer()();

		assert.equal(
			state.summary.repositoryValue.textContent,
			'owner/package'
		);
		assert.equal(
			state.summary.repositoryMeta.textContent,
			'GitHub · Public'
		);
		assert.equal(state.summary.sourceValue.textContent, 'Branch');
		assert.equal(
			state.summary.sourceMeta.textContent,
			'Installs the latest commit on main'
		);
		assert.equal(state.summary.updatesValue.textContent, 'Manual');
		assert.equal(state.summary.wordpressValue.textContent, 'Inactive');
		assert.equal(
			state.summary.wordpressMeta.textContent,
			'Activate it after installing.'
		);

		state.providerSelect.selectedIndex = 1;
		state.providerSelect.value = 'bb';
		state.credentialSelect.selectedIndex = 1;
		state.credentialSelect.value = 'cred_1';
		state.policySelect.value = 'automatic';
		state.formListeners.get('change')();

		assert.equal(
			state.summary.repositoryMeta.textContent,
			'Bitbucket · Deploy token'
		);
		assert.equal(state.summary.updatesValue.textContent, 'Automatic');

		state.branchInput.value = 'release/2.0';
		state.branchListeners.get('input')();
		assert.equal(
			state.summary.sourceMeta.textContent,
			'Installs the latest commit on release/2.0'
		);

		state.release.tab.click();
		state.formListeners.get('ran-booster:install-summary-sync')({
			detail: { channel: 'prerelease', version: 'v2.4.0-rc.1' },
		});
		assert.equal(
			state.summary.sourceValue.textContent,
			'Releases · Preview track'
		);
		assert.equal(
			state.summary.sourceMeta.textContent,
			'Installs v2.4.0-rc.1'
		);
		assert.equal(state.summary.sourceMeta.hidden, false);

		// Typing in Subfolder clears aria-invalid and hides the field error indicator.
		state.subdirectoryListeners.get('input')();
		assert.equal(state.subdirectoryError.hidden, true);
		assert.equal(state.subdirectoryAttributes.has('aria-invalid'), false);
		assert.equal(
			state.subdirectoryAttributes.get('aria-describedby'),
			'ran-booster-repository-subdirectory-help'
		);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('an aria-disabled source choice remains unchanged when focused and activated', () => {
	const state = fixture('owner/package');
	state.release.attributes.set('aria-disabled', 'true');

	try {
		loadInitializer()();
		state.release.tab.click();

		assert.equal(state.release.attributes.get('aria-pressed'), 'false');
		assert.equal(state.branch.attributes.get('aria-pressed'), 'true');
		assert.deepEqual(state.sourceEvents, []);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('package source navigation waits for the authoritative response', () => {
	const state = fixture('owner/package');
	state.release.attributes.set(
		'href',
		'https://example.test/wp-admin/admin.php?source_view=release_asset'
	);
	state.release.tab.tagName = 'A';

	try {
		loadInitializer()();
		state.release.tab.click();

		assert.equal(state.release.attributes.get('aria-pressed'), 'false');
		assert.equal(state.branch.attributes.get('aria-pressed'), 'true');
		assert.equal(state.branchPane.hidden, false);
		assert.equal(state.releasePane.hidden, true);
		assert.equal(state.installActions.hidden, false);
		assert.deepEqual(state.sourceEvents, []);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('the current edit view remains route navigation when activated', () => {
	const state = fixture('owner/package');
	state.branch.tab.tagName = 'SPAN';
	state.branch.attributes.delete('aria-pressed');

	try {
		loadInitializer()();
		state.branch.tab.click();

		assert.equal(state.branch.attributes.has('aria-pressed'), false);
		assert.deepEqual(state.sourceEvents, []);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

function sourceUnsavedGuardFixture() {
	const listeners = new Map();
	const controlListeners = new Map();
	const trackableControl = function (name, control) {
		return {
			...control,
			addEventListener(type, listener) {
				controlListeners.set(`${name}:${type}`, listener);
			},
		};
	};
	const text = trackableControl('text', {
		checked: false,
		type: 'text',
		value: 'saved',
	});
	const policy = trackableControl('policy', {
		type: 'select-one',
		value: 'manual',
	});
	const nonce = { type: 'hidden', value: 'nonce' };
	const destination = { type: 'radio', checked: true, value: 'stable' };
	const form = {
		dataset: {},
		attempted: false,
		hasAttribute(name) {
			return name === 'data-ran-booster-attempted' && this.attempted;
		},
		elements: [text, policy, nonce, destination],
	};
	const notice = {
		hidden: true,
		textContent: 'Save or revert changes before switching source.',
	};
	const navigation = {
		dataset: {},
		addEventListener(type, listener) {
			listeners.set(`navigation:${type}`, listener);
		},
		getAttribute(name) {
			return name === 'href'
				? '/wp-admin/source_view=release_asset'
				: null;
		},
	};
	const transition = {
		dataset: {},
		addEventListener(type, listener) {
			listeners.set(`transition:${type}`, listener);
		},
		requestSubmit() {
			return eventThrough(listeners.get('transition:submit'));
		},
	};
	const sourceShell = {
		querySelector(selector) {
			return selector === '[data-ran-booster-source-unsaved-notice]'
				? notice
				: null;
		},
		querySelectorAll() {
			return [navigation];
		},
	};

	globalThis.document = {
		querySelector(selector) {
			return (
				{
					'#ran-booster-package-edit-form': form,
					'[data-ran-booster-source-controls]': sourceShell,
				}[selector] ?? null
			);
		},
		querySelectorAll(selector) {
			return selector === 'form[data-ran-booster-source-transition]'
				? [transition]
				: [];
		},
	};

	return {
		controlListeners,
		destination,
		form,
		listeners,
		navigation,
		notice,
		policy,
		text,
		transition,
	};
}

function eventThrough(listener) {
	const event = {
		defaultPrevented: false,
		propagationStopped: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
		stopImmediatePropagation() {
			this.propagationStopped = true;
		},
	};
	listener(event);
	return event;
}

test('dirty ordinary settings block source navigation and external source submits', () => {
	const state = sourceUnsavedGuardFixture();

	try {
		loadFunction('initPackageSourceUnsavedGuard')();
		state.text.value = 'changed';

		const navigation = eventThrough(
			state.listeners.get('navigation:click')
		);
		assert.equal(navigation.defaultPrevented, true);
		assert.equal(navigation.propagationStopped, true);
		assert.equal(state.transition.requestSubmit().defaultPrevented, true);
		assert.equal(
			eventThrough(state.listeners.get('transition:htmx:beforeRequest'))
				.defaultPrevented,
			true
		);
		assert.equal(state.notice.hidden, false);
		assert.equal(
			state.notice.textContent,
			'Save or revert changes before switching source.'
		);
	} finally {
		delete globalThis.document;
	}
});

test('reverted settings and transition-only fields do not block source changes', () => {
	const state = sourceUnsavedGuardFixture();

	try {
		loadFunction('initPackageSourceUnsavedGuard')();
		state.text.value = 'changed';
		state.text.value = 'saved';
		state.destination.checked = false;
		state.controlListeners.get('text:input')();

		const navigation = eventThrough(
			state.listeners.get('navigation:click')
		);
		assert.equal(navigation.defaultPrevented, false);
		assert.equal(navigation.propagationStopped, false);
		assert.equal(state.transition.requestSubmit().defaultPrevented, false);
		assert.equal(state.notice.hidden, true);
	} finally {
		delete globalThis.document;
	}
});

test('failed settings submission blocks source navigation and transitions', () => {
	const state = sourceUnsavedGuardFixture();
	state.form.attempted = true;
	try {
		loadFunction('initPackageSourceUnsavedGuard')();
		assert.equal(
			eventThrough(state.listeners.get('navigation:click'))
				.defaultPrevented,
			true
		);
		assert.equal(state.transition.requestSubmit().defaultPrevented, true);
		assert.equal(state.notice.hidden, false);
	} finally {
		delete globalThis.document;
	}
});

test('HTMX re-initialization keeps the original ordinary-settings baseline', () => {
	const state = sourceUnsavedGuardFixture();

	try {
		loadFunction('initPackageSourceUnsavedGuard')();
		state.policy.value = 'automatic';
		loadFunction('initPackageSourceUnsavedGuard')();

		assert.equal(state.transition.requestSubmit().defaultPrevented, true);
	} finally {
		delete globalThis.document;
	}
});

test('package leave warning follows edits, submissions, failed attempts and leaving the form', async () => {
	const documentListeners = new Map();
	const windowListeners = new Map();
	const formListeners = new Map();
	const text = {
		name: 'ran_booster[repository]',
		type: 'text',
		value: 'old',
		disabled: false,
	};
	const check = {
		name: 'ran_booster[dry-run]',
		type: 'checkbox',
		checked: false,
		disabled: false,
	};
	const radio = {
		name: 'ran_booster[source]',
		type: 'radio',
		checked: false,
		disabled: false,
	};
	let attempted = false;
	let form = {
		id: 'ran-booster-package-edit-form',
		dataset: {},
		elements: [text, check, radio],
		hasAttribute: () => attempted,
		addEventListener: (name, fn) => formListeners.set(name, fn),
	};
	const document = {
		readyState: 'loading',
		querySelector: (selector) =>
			selector ===
			'#ran-booster-package-edit-form, #ran-booster-package-create-form'
				? form
				: null,
		addEventListener: (name, fn) => documentListeners.set(name, fn),
	};
	const window = {
		addEventListener: (name, fn) => windowListeners.set(name, fn),
	};
	const instrumented = source.replace(
		/\}\)\(\);\s*$/,
		'globalThis.initializeLeaveGuard = initPackageLeaveGuard; })();'
	);
	const context = { document, window, wp: { i18n: {} }, queueMicrotask };
	vm.runInNewContext(instrumented, context);
	const warning = () => {
		const event = {
			prevented: false,
			preventDefault() {
				this.prevented = true;
			},
		};
		windowListeners.get('beforeunload')(event);
		return event.prevented;
	};
	context.initializeLeaveGuard();
	assert.equal(warning(), false);
	text.value = 'changed';
	assert.equal(warning(), true);
	text.value = 'old';
	assert.equal(warning(), false);
	check.checked = true;
	assert.equal(warning(), true);
	check.checked = false;
	radio.checked = true;
	assert.equal(warning(), true);
	formListeners.get('submit')({ defaultPrevented: true });
	await Promise.resolve();
	assert.equal(warning(), true);
	formListeners.get('submit')({ defaultPrevented: false });
	await Promise.resolve();
	assert.equal(warning(), false);
	windowListeners.get('pageshow')();
	assert.equal(warning(), true);
	attempted = true;
	form = { ...form, dataset: {} };
	radio.checked = false;
	context.initializeLeaveGuard();
	assert.equal(warning(), true);
	attempted = false;
	form = {
		...form,
		dataset: {
			ranBoosterLeaveGuardBound: 'true',
			ranBoosterSourceUnsavedGuardBound: 'true',
		},
	};
	documentListeners.get('htmx:historyRestore')();
	text.value = 'changed again';
	assert.equal(warning(), true);
	text.value = 'old';
	assert.equal(warning(), false);
	form = null;
	documentListeners.get('htmx:historyRestore')();
	assert.equal(warning(), false);
});

function useReleasesButton(ready) {
	const attributes = new Map();
	return {
		attributes,
		dataset: { ranBoosterUseReleasesReady: ready ? 'true' : 'false' },
		disabled: !ready,
		setAttribute(name, value) {
			attributes.set(name, value);
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
	};
}

test('Use releases is disabled with the existing unsaved notice as its reason while settings are dirty', () => {
	const state = sourceUnsavedGuardFixture();
	const button = useReleasesButton(true);
	const lookup = globalThis.document.querySelector;
	state.notice.id = 'ran-booster-source-unsaved-notice';
	globalThis.document.querySelector = (selector) =>
		selector === '[data-ran-booster-use-releases]'
			? button
			: lookup(selector);

	try {
		loadFunction('initPackageSourceUnsavedGuard')();
		assert.equal(button.disabled, false);

		state.text.value = 'changed';
		state.controlListeners.get('text:input')();
		assert.equal(button.disabled, true);
		assert.equal(button.attributes.get('aria-disabled'), 'true');
		assert.equal(
			button.attributes.get('aria-describedby'),
			'ran-booster-source-unsaved-notice'
		);
		assert.equal(state.notice.hidden, false);

		state.text.value = 'saved';
		state.controlListeners.get('text:input')();
		assert.equal(button.disabled, false);
		assert.equal(button.attributes.get('aria-disabled'), 'false');
		assert.equal(button.attributes.has('aria-describedby'), false);
		assert.equal(state.notice.hidden, true);
	} finally {
		delete globalThis.document;
	}
});

test('Use releases stays disabled for the readiness gate whatever the form state', () => {
	const state = sourceUnsavedGuardFixture();
	const button = useReleasesButton(false);
	const lookup = globalThis.document.querySelector;
	button.attributes.set(
		'aria-describedby',
		'ran-booster-release-readiness-status'
	);
	globalThis.document.querySelector = (selector) =>
		selector === '[data-ran-booster-use-releases]'
			? button
			: lookup(selector);

	try {
		loadFunction('initPackageSourceUnsavedGuard')();
		state.text.value = 'changed';
		state.controlListeners.get('text:input')();
		state.text.value = 'saved';
		state.controlListeners.get('text:input')();
		assert.equal(button.disabled, true);
		assert.equal(
			button.attributes.get('aria-describedby'),
			'ran-booster-release-readiness-status'
		);
	} finally {
		delete globalThis.document;
	}
});

function saveAndCheckFixture({
	attempted = false,
	buttonLabel = 'Check branch',
	buttonBusyLabel = 'Checking…',
	buttonBusyMessage = 'Checking the branch. This can take a few seconds.',
	buttonDisabled = false,
	saveDisabled = false,
	withHtmx = true,
	withRequestSubmit = true,
} = {}) {
	const documentListeners = new Map();
	const windowListeners = new Map();
	const formListeners = new Map();
	const controlListeners = new Map();
	const buttonListeners = new Map();
	const dispatchedEvents = [];
	const htmxTriggers = [];
	const requestSubmitCalls = [];
	let nativeSubmitCalls = 0;

	const addControlListener = (control, type, listener) => {
		const key = `${control.name}:${type}`;
		const list = controlListeners.get(key) || [];
		list.push(listener);
		controlListeners.set(key, list);
	};
	const emitControl = (control, type) => {
		(controlListeners.get(`${control.name}:${type}`) || []).forEach((fn) =>
			fn()
		);
	};

	const credential = {
		name: 'ran_booster[credential_id]',
		type: 'select-one',
		value: 'cred_1',
		disabled: false,
		addEventListener(type, listener) {
			addControlListener(this, type, listener);
		},
	};
	const branch = {
		name: 'ran_booster[branch]',
		type: 'text',
		value: 'main',
		disabled: false,
		addEventListener(type, listener) {
			addControlListener(this, type, listener);
		},
	};
	const subdirectory = {
		name: 'ran_booster[subdirectory]',
		type: 'text',
		value: 'foo',
		disabled: false,
		addEventListener(type, listener) {
			addControlListener(this, type, listener);
		},
	};
	const policy = {
		name: 'ran_booster[deployment_policy]',
		type: 'select-one',
		value: 'manual',
		disabled: false,
		addEventListener(type, listener) {
			addControlListener(this, type, listener);
		},
	};
	const nonce = {
		name: '_wpnonce',
		type: 'hidden',
		value: 'abc',
		disabled: false,
	};

	let form = {
		id: 'ran-booster-package-edit-form',
		dataset: {},
		elements: [credential, branch, subdirectory, policy, nonce],
		contains: (node) => node === credential,
		hasAttribute: (name) =>
			name === 'data-ran-booster-attempted' && attempted,
		addEventListener(type, listener) {
			const list = formListeners.get(type) || [];
			list.push(listener);
			formListeners.set(type, list);
		},
		submit() {
			nativeSubmitCalls += 1;
		},
	};
	if (withRequestSubmit) {
		form.requestSubmit = (submitter) => {
			requestSubmitCalls.push(submitter);
			const submitEvent = {
				defaultPrevented: false,
				submitter,
				preventDefault() {
					this.defaultPrevented = true;
				},
			};
			(formListeners.get('submit') || []).forEach((fn) =>
				fn(submitEvent)
			);
		};
	}

	const makeAttributes = (entries) => {
		const map = new Map(entries);
		return {
			map,
			getAttribute: (name) => map.get(name) ?? null,
			setAttribute: (name, value) => map.set(name, String(value)),
			removeAttribute: (name) => map.delete(name),
			hasAttribute: (name) => map.has(name),
		};
	};

	const saveAttrs = makeAttributes([
		['hx-post', '/wp-admin/admin.php?page=ran-booster-plugins&package=a'],
		['data-ran-booster-busy-label', 'Saving…'],
		[
			'data-ran-booster-busy-message',
			'Saving package settings. This can take a few seconds.',
		],
	]);
	const saveButton = {
		id: 'ran-booster-package-settings-save',
		disabled: saveDisabled,
		...saveAttrs,
	};

	const checkAttrs = makeAttributes([
		['data-ran-booster-busy-label', buttonBusyLabel],
		['data-ran-booster-busy-message', buttonBusyMessage],
		['aria-disabled', buttonDisabled ? 'true' : 'false'],
	]);
	let checkButton = {
		id: 'ran-booster-check-button',
		dataset: {},
		disabled: buttonDisabled,
		textContent: buttonLabel,
		...checkAttrs,
		addEventListener(type, listener) {
			const list = buttonListeners.get(type) || [];
			list.push(listener);
			buttonListeners.set(type, list);
		},
	};

	const document = {
		readyState: 'loading',
		querySelector(selector) {
			if (
				selector === '#ran-booster-package-edit-form' ||
				selector ===
					'#ran-booster-package-edit-form, #ran-booster-package-create-form'
			) {
				return form;
			}
			if (selector === '[data-ran-booster-package-settings-save]') {
				return saveButton;
			}
			return null;
		},
		querySelectorAll(selector) {
			return selector === '[data-ran-booster-save-and-check]'
				? [checkButton]
				: [];
		},
		addEventListener(name, fn) {
			documentListeners.set(name, fn);
		},
		dispatchEvent(event) {
			dispatchedEvents.push(event);
		},
	};
	const window = {
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.detail = options?.detail;
			}
		},
		addEventListener(name, fn) {
			windowListeners.set(name, fn);
		},
	};
	if (withHtmx) {
		window.htmx = {
			trigger(target, eventName) {
				htmxTriggers.push({
					target,
					eventName,
					pendingSubmitter:
						dispatchedEvents.at(-1)?.detail?.submitter ?? null,
				});
			},
		};
	}

	const instrumented = source.replace(
		/\}\)\(\);\s*$/,
		'globalThis.initializeLeaveGuard = initPackageLeaveGuard; globalThis.initializeSaveAndCheck = initPackageSaveAndCheck; })();'
	);
	const context = {
		document,
		window,
		wp: { i18n: { __: (text) => text } },
		queueMicrotask,
	};
	vm.runInNewContext(instrumented, context);

	const clickCheck = () => {
		const event = {
			defaultPrevented: false,
			propagationStopped: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopImmediatePropagation() {
				this.propagationStopped = true;
			},
		};
		(buttonListeners.get('click') || []).forEach((fn) => fn(event));
		return event;
	};
	const emitForm = (type) => {
		(formListeners.get(type) || []).forEach((fn) => fn());
	};
	const beforeUnloadPrevented = () => {
		const event = {
			prevented: false,
			preventDefault() {
				this.prevented = true;
			},
		};
		windowListeners.get('beforeunload')(event);
		return event.prevented;
	};

	return {
		beforeUnloadPrevented,
		branch,
		buttonListeners,
		checkAttrs,
		get checkButton() {
			return checkButton;
		},
		set checkButton(next) {
			checkButton = next;
		},
		clickCheck,
		context,
		credential,
		dispatchedEvents,
		documentListeners,
		emitControl,
		emitForm,
		get form() {
			return form;
		},
		set form(next) {
			form = next;
		},
		htmxTriggers,
		get nativeSubmitCalls() {
			return nativeSubmitCalls;
		},
		policy,
		requestSubmitCalls,
		saveButton,
		subdirectory,
	};
}

test('Check branch and Check releases morph to Save and check for inside and external form edits and revert cleanly', () => {
	for (const scenario of [
		{
			buttonLabel: 'Check branch',
			buttonBusyLabel: 'Checking…',
			buttonBusyMessage:
				'Checking the branch. This can take a few seconds.',
		},
		{
			buttonLabel: 'Check releases',
			buttonBusyLabel: 'Checking…',
			buttonBusyMessage:
				'Checking for published releases. This can take a few seconds.',
		},
	]) {
		const state = saveAndCheckFixture(scenario);
		state.context.initializeLeaveGuard();
		state.context.initializeSaveAndCheck();

		assert.equal(state.checkButton.textContent, scenario.buttonLabel);
		assert.equal(
			state.checkButton.getAttribute('data-ran-booster-busy-label'),
			scenario.buttonBusyLabel
		);
		assert.equal(
			state.checkButton.getAttribute('data-ran-booster-busy-message'),
			scenario.buttonBusyMessage
		);

		// External form-associated control (outside <form>) triggers morph.
		state.subdirectory.value = '';
		state.emitControl(state.subdirectory, 'input');
		assert.equal(state.checkButton.textContent, 'Save and check');
		assert.equal(
			state.checkButton.getAttribute('data-ran-booster-busy-label'),
			'Saving…'
		);
		assert.equal(
			state.checkButton.getAttribute('data-ran-booster-busy-message'),
			'Saving package settings. This can take a few seconds.'
		);

		// Repeated initialization while dirty preserves the original check label.
		state.context.initializeSaveAndCheck();
		state.subdirectory.value = 'foo';
		state.emitControl(state.subdirectory, 'input');
		assert.equal(state.checkButton.textContent, scenario.buttonLabel);
		assert.equal(
			state.checkButton.getAttribute('data-ran-booster-busy-label'),
			scenario.buttonBusyLabel
		);
		assert.equal(
			state.checkButton.getAttribute('data-ran-booster-busy-message'),
			scenario.buttonBusyMessage
		);

		// Control inside <form> and deployment_policy also trigger morph.
		state.credential.value = 'cred_2';
		state.emitForm('change');
		assert.equal(state.checkButton.textContent, 'Save and check');

		state.credential.value = 'cred_1';
		state.emitForm('ran-booster:repository-context-changed');
		assert.equal(state.checkButton.textContent, scenario.buttonLabel);

		state.policy.value = 'automatic';
		state.emitControl(state.policy, 'change');
		assert.equal(state.checkButton.textContent, 'Save and check');
	}
});

test('Save and check compares fingerprints only and ignores data-ran-booster-attempted', () => {
	const state = saveAndCheckFixture({ attempted: true });
	state.context.initializeLeaveGuard();
	state.context.initializeSaveAndCheck();

	// Attempted keeps the leave warning, but does not morph the check button with no new edit.
	assert.equal(state.beforeUnloadPrevented(), true);
	assert.equal(state.checkButton.textContent, 'Check branch');

	state.branch.value = 'develop';
	state.emitControl(state.branch, 'input');
	assert.equal(state.checkButton.textContent, 'Save and check');

	state.branch.value = 'main';
	state.emitControl(state.branch, 'input');
	assert.equal(state.checkButton.textContent, 'Check branch');
});

test('Save and check re-evaluates freshly on click, hands off HTMX save with clicked submitter and clears it', () => {
	const state = saveAndCheckFixture();
	state.context.initializeLeaveGuard();
	state.context.initializeSaveAndCheck();

	// Clean click lets the original check form proceed untouched.
	const cleanClick = state.clickCheck();
	assert.equal(cleanClick.defaultPrevented, false);
	assert.deepEqual(state.htmxTriggers, []);

	// Programmatic edit without firing input/change is still caught at click time.
	state.subdirectory.value = '';
	assert.equal(state.checkButton.textContent, 'Check branch');
	const dirtyClick = state.clickCheck();
	assert.equal(dirtyClick.defaultPrevented, true);
	assert.equal(dirtyClick.propagationStopped, true);
	assert.equal(state.checkButton.textContent, 'Save and check');
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);
	assert.equal(state.htmxTriggers.length, 1);
	assert.equal(state.htmxTriggers[0].target, state.saveButton);
	assert.equal(state.htmxTriggers[0].eventName, 'click');
	assert.equal(state.htmxTriggers[0].pendingSubmitter, state.checkButton);
	assert.equal(state.dispatchedEvents.length, 2);
	assert.equal(
		state.dispatchedEvents[0].type,
		'ran-booster:package-save-submitter'
	);
	assert.equal(state.dispatchedEvents[0].detail.submitter, state.checkButton);
	assert.equal(state.dispatchedEvents[1].detail.submitter, null);

	// Busy state blocks duplicate clicks and protects the busy label from input sync.
	state.checkButton.setAttribute('aria-busy', 'true');
	state.checkButton.textContent = 'Saving…';
	state.subdirectory.value = 'foo';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Saving…');
	const busyClick = state.clickCheck();
	assert.equal(busyClick.defaultPrevented, true);
	assert.equal(state.htmxTriggers.length, 1);

	// Releasing busy after a failed request resyncs a reverted form back to Check branch.
	state.checkButton.removeAttribute('aria-busy');
	state.checkButton.textContent = 'Save and check';
	state.documentListeners.get('ran-booster:enhanced-mutation-idle')({
		detail: { target: state.saveButton },
	});
	assert.equal(state.checkButton.textContent, 'Check branch');
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-label'),
		'Checking…'
	);
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-message'),
		'Checking the branch. This can take a few seconds.'
	);

	// Releasing busy on a standalone check form after editing while busy resyncs to Save and check.
	const checkForm = {};
	state.checkButton.form = checkForm;
	state.checkButton.setAttribute('aria-busy', 'true');
	state.checkButton.textContent = 'Checking…';
	state.subdirectory.value = 'edited-while-checking';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Checking…');
	state.checkButton.removeAttribute('aria-busy');
	state.checkButton.textContent = 'Check branch';
	state.documentListeners.get('ran-booster:enhanced-mutation-idle')({
		detail: { target: checkForm },
	});
	assert.equal(state.checkButton.textContent, 'Save and check');
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);
	state.subdirectory.value = 'foo';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Check branch');

	// Programmatic revert without firing an event restores Check branch at click time.
	state.subdirectory.value = 'changed';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Save and check');
	state.subdirectory.value = 'foo';
	const revertedClick = state.clickCheck();
	assert.equal(revertedClick.defaultPrevented, false);
	assert.equal(state.checkButton.textContent, 'Check branch');
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-label'),
		'Checking…'
	);
	assert.equal(state.htmxTriggers.length, 1);
});

test('Save and check respects disabled save and disabled check buttons', () => {
	const disabledSave = saveAndCheckFixture({ saveDisabled: true });
	disabledSave.context.initializeLeaveGuard();
	disabledSave.context.initializeSaveAndCheck();

	disabledSave.policy.value = 'automatic';
	disabledSave.emitControl(disabledSave.policy, 'change');
	assert.equal(disabledSave.checkButton.textContent, 'Check branch');
	assert.equal(disabledSave.clickCheck().defaultPrevented, false);

	disabledSave.saveButton.disabled = false;
	disabledSave.policy.value = 'disabled';
	disabledSave.emitControl(disabledSave.policy, 'change');
	assert.equal(disabledSave.checkButton.textContent, 'Save and check');

	const disabledCheck = saveAndCheckFixture({
		buttonLabel: 'Check releases',
		buttonDisabled: true,
	});
	disabledCheck.context.initializeLeaveGuard();
	disabledCheck.context.initializeSaveAndCheck();

	disabledCheck.policy.value = 'disabled';
	disabledCheck.emitControl(disabledCheck.policy, 'change');
	assert.equal(disabledCheck.checkButton.textContent, 'Check releases');
	assert.equal(disabledCheck.checkButton.disabled, true);
});

test('Save and check submits natively with shared busy handoff and without beforeunload when HTMX is absent', async () => {
	const withRequestSubmit = saveAndCheckFixture({ withHtmx: false });
	withRequestSubmit.context.initializeLeaveGuard();
	withRequestSubmit.context.initializeSaveAndCheck();

	withRequestSubmit.subdirectory.value = '';
	withRequestSubmit.emitControl(withRequestSubmit.subdirectory, 'input');
	assert.equal(withRequestSubmit.beforeUnloadPrevented(), true);

	const click = withRequestSubmit.clickCheck();
	await Promise.resolve();
	assert.equal(click.defaultPrevented, true);
	assert.deepEqual(withRequestSubmit.requestSubmitCalls, [
		withRequestSubmit.saveButton,
	]);
	assert.equal(withRequestSubmit.beforeUnloadPrevented(), false);
	assert.equal(withRequestSubmit.dispatchedEvents.length, 2);
	assert.equal(
		withRequestSubmit.dispatchedEvents[0].type,
		'ran-booster:native-submit-busy'
	);
	assert.equal(
		withRequestSubmit.dispatchedEvents[0].detail.form,
		withRequestSubmit.form
	);
	assert.equal(withRequestSubmit.dispatchedEvents[0].detail.mode, 'arm');
	assert.equal(
		withRequestSubmit.dispatchedEvents[0].detail.submitter,
		withRequestSubmit.checkButton
	);
	assert.equal(
		withRequestSubmit.dispatchedEvents[1].detail.form,
		withRequestSubmit.form
	);
	assert.equal(withRequestSubmit.dispatchedEvents[1].detail.mode, 'arm');
	assert.equal(withRequestSubmit.dispatchedEvents[1].detail.submitter, null);

	const withoutRequestSubmit = saveAndCheckFixture({
		withHtmx: false,
		withRequestSubmit: false,
	});
	let valid = false;
	withoutRequestSubmit.form.reportValidity = () => valid;
	withoutRequestSubmit.context.initializeLeaveGuard();
	withoutRequestSubmit.context.initializeSaveAndCheck();

	withoutRequestSubmit.subdirectory.value = '';
	withoutRequestSubmit.emitControl(
		withoutRequestSubmit.subdirectory,
		'input'
	);
	// Invalid native fallback cancels before applying busy feedback or suppressing beforeunload.
	const invalidClick = withoutRequestSubmit.clickCheck();
	assert.equal(invalidClick.defaultPrevented, true);
	assert.equal(withoutRequestSubmit.nativeSubmitCalls, 0);
	assert.deepEqual(withoutRequestSubmit.dispatchedEvents, []);
	assert.equal(withoutRequestSubmit.beforeUnloadPrevented(), true);

	valid = true;
	// A registered submit veto cancels the legacy fallback before native submit() runs.
	let veto = true;
	withoutRequestSubmit.form.dispatchEvent = (event) => {
		if (veto) {
			event.preventDefault();
			return false;
		}
		return true;
	};
	withoutRequestSubmit.context.window.Event = class {
		constructor(type, options) {
			this.type = type;
			this.bubbles = Boolean(options?.bubbles);
			this.cancelable = Boolean(options?.cancelable);
			this.defaultPrevented = false;
		}
		preventDefault() {
			this.defaultPrevented = true;
		}
	};
	const vetoedClick = withoutRequestSubmit.clickCheck();
	assert.equal(vetoedClick.defaultPrevented, true);
	assert.equal(withoutRequestSubmit.nativeSubmitCalls, 0);
	assert.equal(withoutRequestSubmit.beforeUnloadPrevented(), true);
	assert.equal(withoutRequestSubmit.dispatchedEvents.length, 2);
	assert.equal(withoutRequestSubmit.dispatchedEvents[0].detail.mode, 'arm');
	assert.equal(
		withoutRequestSubmit.dispatchedEvents[1].detail.submitter,
		null
	);

	veto = false;
	const fallbackClick = withoutRequestSubmit.clickCheck();
	assert.equal(fallbackClick.defaultPrevented, true);
	assert.equal(withoutRequestSubmit.nativeSubmitCalls, 1);
	assert.equal(withoutRequestSubmit.beforeUnloadPrevented(), false);
	assert.equal(withoutRequestSubmit.dispatchedEvents.length, 4);
	assert.equal(
		withoutRequestSubmit.dispatchedEvents[2].type,
		'ran-booster:native-submit-busy'
	);
	assert.equal(
		withoutRequestSubmit.dispatchedEvents[2].detail.form,
		withoutRequestSubmit.form
	);
	assert.equal(withoutRequestSubmit.dispatchedEvents[2].detail.mode, 'arm');
	assert.equal(
		withoutRequestSubmit.dispatchedEvents[2].detail.submitter,
		withoutRequestSubmit.checkButton
	);
	assert.equal(
		withoutRequestSubmit.dispatchedEvents[3].detail.submitter,
		null
	);
});

test('htmx:historyRestore recovers original check copy when a snapshot was taken while morphed', () => {
	const state = saveAndCheckFixture();
	state.context.initializeLeaveGuard();
	state.context.initializeSaveAndCheck();

	// Edit so the DOM is morphed when HTMX captures a history snapshot.
	state.subdirectory.value = '';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Save and check');
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);

	// Restore the snapshot back onto clean form values with surviving morphed text and dataset markers.
	state.subdirectory.value = 'foo';
	state.form = {
		...state.form,
		dataset: {
			ranBoosterLeaveGuardBound: 'true',
			ranBoosterSourceUnsavedGuardBound: 'true',
			ranBoosterSaveAndCheckBound: 'true',
		},
	};
	state.checkButton = {
		...state.checkButton,
		dataset: { ranBoosterSaveAndCheckBound: 'true' },
	};
	state.documentListeners.get('htmx:historyRestore')();

	assert.equal(state.checkButton.textContent, 'Check branch');
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-label'),
		'Checking…'
	);
	assert.equal(
		state.checkButton.getAttribute('data-ran-booster-busy-message'),
		'Checking the branch. This can take a few seconds.'
	);

	state.subdirectory.value = '';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Save and check');

	state.subdirectory.value = 'foo';
	state.emitControl(state.subdirectory, 'input');
	assert.equal(state.checkButton.textContent, 'Check branch');
});

test('switching to a source pane without an eligible check button releases the previous form, Save button, and check button', async () => {
	v8.setFlagsFromString('--expose_gc');
	const gc = vm.runInNewContext('gc');
	const documentListeners = new Map();
	let activeForm = null;
	let activeSaveButton = null;
	let activeCheckButtons = [];
	const document = {
		readyState: 'complete',
		addEventListener(name, fn) {
			const list = documentListeners.get(name) ?? [];
			list.push(fn);
			documentListeners.set(name, list);
		},
		dispatchEvent() {
			return true;
		},
		querySelector(selector) {
			if (
				selector ===
					'#ran-booster-package-edit-form, #ran-booster-package-create-form' ||
				selector === '#ran-booster-package-edit-form'
			) {
				return activeForm;
			}
			if (selector === '[data-ran-booster-package-settings-save]') {
				return activeSaveButton;
			}
			return null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-save-and-check]') {
				return activeCheckButtons;
			}
			return [];
		},
		getElementById() {
			return null;
		},
	};
	const window = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
		},
		addEventListener() {},
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.detail = options?.detail;
			}
		},
		wp: { i18n: { __: (text) => text } },
	};
	vm.runInNewContext(source, {
		document,
		window,
		wp: window.wp,
		URL,
		console,
	});

	const makePane = (withCheckButton) => {
		const formListeners = [];
		const form = {
			id: 'ran-booster-package-edit-form',
			dataset: {},
			elements: [
				{
					name: 'ran_booster[branch]',
					type: 'text',
					value: 'main',
					disabled: false,
					addEventListener() {},
				},
			],
			contains: () => false,
			hasAttribute: () => false,
			addEventListener(name, fn) {
				formListeners.push([name, fn]);
			},
			querySelectorAll: () => [],
		};
		const saveAttrs = new Map([
			['data-ran-booster-busy-label', 'Saving…'],
			[
				'data-ran-booster-busy-message',
				'Saving package settings. This can take a few seconds.',
			],
		]);
		const saveButton = {
			id: 'ran-booster-package-settings-save',
			disabled: false,
			getAttribute: (name) => saveAttrs.get(name) ?? null,
			setAttribute: (name, value) => saveAttrs.set(name, String(value)),
		};
		const checkButton = withCheckButton
			? (() => {
					const attrs = new Map([
						['data-ran-booster-save-and-check', ''],
						['data-ran-booster-busy-label', 'Checking…'],
						[
							'data-ran-booster-busy-message',
							'Checking the branch. This can take a few seconds.',
						],
					]);
					return {
						id: 'ran-booster-branch-readiness-check',
						dataset: {},
						disabled: false,
						textContent: 'Check branch',
						hasAttribute: (name) => attrs.has(name),
						getAttribute: (name) => attrs.get(name) ?? null,
						setAttribute: (name, value) =>
							attrs.set(name, String(value)),
						removeAttribute: (name) => attrs.delete(name),
						addEventListener() {},
						closest: () => null,
					};
				})()
			: null;
		return { form, saveButton, checkButton };
	};

	const refs = (() => {
		const branchPane = makePane(true);
		activeForm = branchPane.form;
		activeSaveButton = branchPane.saveButton;
		activeCheckButtons = [branchPane.checkButton];
		(documentListeners.get('htmx:afterSwap') ?? []).forEach((fn) =>
			fn({ detail: { target: { id: 'wpbody-content' } } })
		);
		return {
			formRef: new WeakRef(branchPane.form),
			saveRef: new WeakRef(branchPane.saveButton),
			checkRef: new WeakRef(branchPane.checkButton),
		};
	})();

	// Switch to a Releases preview pane whose edit form has no eligible check button.
	const previewPane = makePane(false);
	activeForm = previewPane.form;
	activeSaveButton = previewPane.saveButton;
	activeCheckButtons = [];
	(documentListeners.get('htmx:afterSwap') ?? []).forEach((fn) =>
		fn({ detail: { target: { id: 'wpbody-content' } } })
	);

	// Dispatching idle after the swap must not hold or call into the detached Branch pane.
	(documentListeners.get('ran-booster:enhanced-mutation-idle') ?? []).forEach(
		(fn) => fn({ detail: { target: previewPane.saveButton } })
	);

	await new Promise((resolve) => setTimeout(resolve, 0));
	gc();
	await new Promise((resolve) => setTimeout(resolve, 0));
	gc();

	assert.equal(
		refs.formRef.deref(),
		undefined,
		'Detached edit form must be collectible after switching to a pane without a check button.'
	);
	assert.equal(
		refs.saveRef.deref(),
		undefined,
		'Detached Save button must be collectible after switching to a pane without a check button.'
	);
	assert.equal(
		refs.checkRef.deref(),
		undefined,
		'Detached Check branch button must be collectible after switching to a pane without a check button.'
	);
});

test('recovery navigation after a successful Save and check bypasses beforeunload until another edit is made', () => {
	const documentListeners = new Map();
	const windowListeners = new Map();
	const formListeners = new Map();
	const branchInput = {
		name: 'ran_booster[branch]',
		type: 'text',
		value: 'main',
		disabled: false,
	};
	const formAttrs = new Map([['data-ran-booster-attempted', '1']]);
	const form = {
		id: 'ran-booster-package-edit-form',
		dataset: {},
		elements: [branchInput],
		contains: () => true,
		hasAttribute: (name) => formAttrs.has(name),
		getAttribute: (name) => formAttrs.get(name) ?? null,
		addEventListener(name, fn) {
			const list = formListeners.get(name) ?? [];
			list.push(fn);
			formListeners.set(name, list);
		},
	};
	const saveAttrs = new Map([
		['data-ran-booster-package-settings-save', ''],
		['hx-post', '/wp-admin/admin.php?page=ran-booster'],
		['data-ran-booster-busy-label', 'Saving…'],
		[
			'data-ran-booster-busy-message',
			'Saving package settings. This can take a few seconds.',
		],
	]);
	const saveButton = {
		id: 'ran-booster-package-settings-save',
		form,
		disabled: false,
		hasAttribute: (name) => saveAttrs.has(name),
		getAttribute: (name) => saveAttrs.get(name) ?? null,
		setAttribute: (name, value) => saveAttrs.set(name, String(value)),
	};
	const checkAttrs = new Map([
		['data-ran-booster-save-and-check', ''],
		['data-ran-booster-busy-label', 'Checking…'],
		[
			'data-ran-booster-busy-message',
			'Checking for published releases. This can take a few seconds.',
		],
	]);
	const checkButton = {
		id: 'ran-booster-release-readiness-check',
		dataset: {},
		disabled: false,
		textContent: 'Check releases',
		hasAttribute: (name) => checkAttrs.has(name),
		getAttribute: (name) => checkAttrs.get(name) ?? null,
		setAttribute: (name, value) => checkAttrs.set(name, String(value)),
		removeAttribute: (name) => checkAttrs.delete(name),
		addEventListener() {},
		closest: () => null,
	};

	const doc = {
		readyState: 'complete',
		addEventListener(name, fn) {
			const list = documentListeners.get(name) ?? [];
			list.push(fn);
			documentListeners.set(name, list);
		},
		dispatchEvent() {},
		querySelector: (selector) => {
			if (selector.includes('#ran-booster-package-edit-form')) {
				return form;
			}
			if (selector === '[data-ran-booster-package-settings-save]') {
				return saveButton;
			}
			return null;
		},
		querySelectorAll: (selector) => {
			if (selector === '[data-ran-booster-save-and-check]') {
				return [checkButton];
			}
			return [];
		},
	};
	const win = {
		location: { href: 'https://example.test/wp-admin/admin.php' },
		history: { replaceState() {}, state: null },
		addEventListener(name, fn) {
			const list = windowListeners.get(name) ?? [];
			list.push(fn);
			windowListeners.set(name, list);
		},
		CustomEvent: class CustomEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		},
	};

	vm.runInNewContext(source, {
		window: win,
		document: doc,
		URL,
		wp: { i18n: { __: (text) => text, _n: (s) => s, sprintf: (t) => t } },
	});

	const fireBeforeUnload = () => {
		const event = {
			defaultPrevented: false,
			returnValue: undefined,
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		(windowListeners.get('beforeunload') ?? []).forEach((fn) => fn(event));
		return event;
	};

	// 1. User edits a field -> Save and check morphs and beforeunload is active.
	branchInput.value = 'release';
	(formListeners.get('input') ?? []).forEach((fn) => fn());
	assert.equal(checkButton.textContent, 'Save and check');
	assert.equal(fireBeforeUnload().defaultPrevented, true);

	// 2. Enhanced Save starts: capture-phase htmx:beforeRequest records the submitted fingerprint before controls are disabled.
	const saveXhr = { id: 'save-xhr' };
	(documentListeners.get('htmx:beforeRequest') ?? []).forEach((fn) =>
		fn({ target: saveButton, detail: { elt: saveButton, xhr: saveXhr } })
	);
	branchInput.disabled = true;
	branchInput.hasAttribute = (name) =>
		name === 'data-ran-booster-busy-disabled';

	// 3. Save POST succeeds with HX-Location, dispatching package-settings-saved;
	// even while fields remain busy-locked waiting on a queued Check GET, beforeunload must not block.
	(documentListeners.get('ran-booster:package-settings-saved') ?? []).forEach(
		(fn) => fn({ detail: { target: saveButton, xhr: saveXhr } })
	);
	assert.equal(
		fireBeforeUnload().defaultPrevented,
		false,
		'Navigating away after server save acknowledgement while busy-locked must not trigger beforeunload.'
	);

	// Re-enabling controls after follow-up failure keeps beforeunload clear.
	branchInput.disabled = false;
	branchInput.hasAttribute = () => false;

	assert.equal(
		fireBeforeUnload().defaultPrevented,
		false,
		'Recovery navigation after a successful Save POST must not be blocked by beforeunload when values still match.'
	);

	// 4. Editing a field afterward must re-arm the leave guard.
	branchInput.value = 'hotfix';
	assert.equal(
		fireBeforeUnload().defaultPrevented,
		true,
		'beforeunload must still guard edits made after the successful Save submission.'
	);
});

test('a 409 conflict form with repopulated unsaved values keeps Save and check against persisted expected_* inputs', () => {
	const state = saveAndCheckFixture({ attempted: true });
	// Simulate a 409 conflict swap: persisted expected_branch is "main", repopulated branch is "submitted".
	state.branch.value = 'submitted';
	state.form.elements.push({
		name: 'ran_booster[expected_branch]',
		type: 'hidden',
		value: 'main',
		disabled: false,
	});
	state.form.elements.push({
		name: 'ran_booster[expected_subdirectory]',
		type: 'hidden',
		value: state.subdirectory.value,
		disabled: false,
	});
	state.form.elements.push({
		name: 'ran_booster[expected_deployment_policy]',
		type: 'hidden',
		value: state.policy.value,
		disabled: false,
	});
	state.context.initializeLeaveGuard();
	state.context.initializeSaveAndCheck();

	assert.equal(state.beforeUnloadPrevented(), true);
	assert.equal(
		state.checkButton.textContent,
		'Save and check',
		'A 409 conflict repopulating unsaved values must still offer Save and check.'
	);

	// Reverting back to the persisted expected_branch restores Check branch while attempted keeps beforeunload.
	state.branch.value = 'main';
	state.emitControl(state.branch, 'input');
	assert.equal(state.checkButton.textContent, 'Check branch');
	assert.equal(state.beforeUnloadPrevented(), true);
});

test('JS-rendered Install summary badges preserve StatusBadge typography classes', () => {
	assert.match(
		source,
		/pill\.className\s*=\s*`ran-wp-ui-text is-body-sm ran-wp-ui-badge is-\$\{intent\}-intent`/
	);
});

test('htmx:historyRestore clears cloned bound flags and re-binds removal, source tabs, branch disclosure and bulk controls without double-binding', () => {
	const documentListeners = new Map();
	const createNode = (dataset = {}, extra = {}) => {
		const listeners = new Map();
		const attributes = new Map();
		return {
			dataset: { ...dataset },
			listeners,
			attributes,
			addEventListener(type, fn) {
				if (!listeners.has(type)) {
					listeners.set(type, []);
				}
				listeners.get(type).push(fn);
			},
			getAttribute(name) {
				return attributes.get(name) ?? null;
			},
			setAttribute(name, value) {
				attributes.set(name, String(value));
			},
			removeAttribute(name) {
				attributes.delete(name);
			},
			hasAttribute(name) {
				return attributes.has(name);
			},
			querySelector() {
				return null;
			},
			querySelectorAll() {
				return [];
			},
			...extra,
		};
	};

	const confirmBox = createNode({}, { checked: false });
	const removeSubmit = createNode({}, { disabled: false });
	const removalForm = createNode(
		{ ranBoosterPackageRemovalBound: 'true' },
		{
			querySelector(selector) {
				if (selector === '[data-ran-booster-package-removal-confirm]') {
					return confirmBox;
				}
				if (selector === '[data-ran-booster-package-removal-submit]') {
					return removeSubmit;
				}
				return null;
			},
		}
	);

	const branchTab = createNode({}, { tagName: 'BUTTON' });
	branchTab.setAttribute('data-ran-booster-source-choice', 'branch');
	const branchPane = createNode();
	branchPane.setAttribute('data-ran-booster-source-pane', 'branch');
	const sourceControls = createNode(
		{ ranBoosterSourceTabsBound: 'true' },
		{
			querySelectorAll(selector) {
				if (selector === '[data-ran-booster-source-choice]') {
					return [branchTab];
				}
				if (selector === '[data-ran-booster-source-pane]') {
					return [branchPane];
				}
				return [];
			},
		}
	);

	const branchInput = createNode({}, { defaultValue: 'main', value: 'main' });
	const disclosureHost = createNode(
		{ ranBoosterBranchSettingsDisclosureBound: 'true' },
		{
			querySelectorAll(selector) {
				return selector.includes('.ran-booster-branch-input')
					? [branchInput]
					: [];
			},
		}
	);

	const bulkSelectAll = createNode({}, { checked: false });
	const bulkCheckbox = createNode({}, { checked: false, disabled: false });
	bulkCheckbox.setAttribute('form', 'ran-booster-bulk-form');
	const bulkStatus = createNode({}, { textContent: '' });
	const bulkApply = createNode({}, { disabled: false });
	const bulkAction = createNode({}, { value: 'check' });
	const bulkForm = createNode(
		{ ranBoosterBulkControlsBound: 'true' },
		{
			id: 'ran-booster-bulk-form',
			querySelector(selector) {
				if (selector === '[data-ran-booster-selection-status]') {
					return bulkStatus;
				}
				if (selector === '[data-ran-booster-bulk-apply]') {
					return bulkApply;
				}
				if (selector === 'select[name="ran_booster[bulk_action]"]') {
					return bulkAction;
				}
				return null;
			},
		}
	);

	const document = {
		readyState: 'loading',
		addEventListener(type, fn) {
			if (!documentListeners.has(type)) {
				documentListeners.set(type, []);
			}
			documentListeners.get(type).push(fn);
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-bulk-form]') {
				return bulkForm;
			}
			if (selector === '[data-ran-booster-select-all]') {
				return bulkSelectAll;
			}
			return null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-confirmed-package-removal]') {
				return [removalForm];
			}
			if (selector === '[data-ran-booster-source-controls]') {
				return [sourceControls];
			}
			if (
				selector ===
				'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			) {
				return [disclosureHost];
			}
			if (selector === '[data-ran-booster-bulk-form]') {
				return [bulkForm];
			}
			if (selector === '[data-ran-booster-package-checkbox]') {
				return [bulkCheckbox];
			}
			return [];
		},
	};
	const window = { addEventListener() {} };
	vm.runInNewContext(source, {
		document,
		window,
		wp: { i18n: { __: (text) => text, _n: (a) => a, sprintf: (a) => a } },
		queueMicrotask,
	});

	// Fire htmx:historyRestore with cloned DOM nodes (even without an edit/create form on the page).
	for (const fn of documentListeners.get('htmx:historyRestore') || []) {
		fn();
	}

	assert.equal(confirmBox.listeners.get('change')?.length, 1);
	assert.equal(removeSubmit.disabled, true);
	assert.equal(branchTab.listeners.get('click')?.length, 1);
	assert.equal(branchInput.listeners.get('input')?.length, 1);
	assert.equal(bulkSelectAll.listeners.get('change')?.length, 1);
	assert.equal(bulkForm.listeners.get('submit')?.length, 1);

	// Firing htmx:historyRestore again on the same live nodes must not double-bind listeners.
	for (const fn of documentListeners.get('htmx:historyRestore') || []) {
		fn();
	}

	assert.equal(confirmBox.listeners.get('change')?.length, 1);
	assert.equal(branchTab.listeners.get('click')?.length, 1);
	assert.equal(branchInput.listeners.get('input')?.length, 1);
	assert.equal(bulkSelectAll.listeners.get('change')?.length, 1);
	assert.equal(bulkForm.listeners.get('submit')?.length, 1);
});
