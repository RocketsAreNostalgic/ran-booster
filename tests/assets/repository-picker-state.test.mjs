import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const signature = `\tfunction ${name}(`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, `The shared ${name} function must exist.`);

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

	assert.notEqual(end, -1, `The shared ${name} function must be complete.`);

	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

const emptyRepositoryPickerState = loadFunction('emptyRepositoryPickerState');
const normalizeRepositoryPickerState = loadFunction(
	'normalizeRepositoryPickerState',
	{ emptyRepositoryPickerState }
);
const readRepositoryPickerState = loadFunction('readRepositoryPickerState', {
	emptyRepositoryPickerState,
	normalizeRepositoryPickerState,
});
const writeRepositoryPickerState = loadFunction('writeRepositoryPickerState', {
	normalizeRepositoryPickerState,
});
const repositoryPickerProviderState = loadFunction(
	'repositoryPickerProviderState'
);
const repositoryPickerStorage = loadFunction('repositoryPickerStorage');
const restoreRepositoryPickerProvider = loadFunction(
	'restoreRepositoryPickerProvider'
);
const updateRepositoryPickerAvailability = loadFunction(
	'updateRepositoryPickerAvailability',
	{ __: (text) => text }
);
const normalizeInstallReturnState = loadFunction('normalizeInstallReturnState');
const normalizeTrailingSlashOwner = loadFunction('normalizeTrailingSlashOwner');
const buildCredentialActionUrl = loadFunction('buildCredentialActionUrl', {
	window: {
		location: {
			href: 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create',
		},
	},
});
const isValidRepositoryFormat = loadFunction('isValidRepositoryFormat');
const isBranchAutoFilled = loadFunction('isBranchAutoFilled');
const applyAutoFilledBranch = loadFunction('applyAutoFilledBranch', {
	isBranchAutoFilled,
});
const clearAutoFilledBranch = loadFunction('clearAutoFilledBranch', {
	isBranchAutoFilled,
});
const markBranchManuallyEdited = loadFunction('markBranchManuallyEdited');
const setFieldValidityError = loadFunction('setFieldValidityError');
const clearFieldValidityError = loadFunction('clearFieldValidityError');

function memoryStorage(initialValue = null) {
	const values = new Map();
	if (initialValue !== null) {
		values.set('ran-booster-repository-picker', initialValue);
	}

	return {
		getItem(key) {
			return values.has(key) ? values.get(key) : null;
		},
		setItem(key, value) {
			values.set(key, value);
		},
		removeItem(key) {
			values.delete(key);
		},
		value() {
			return values.get('ran-booster-repository-picker');
		},
	};
}

function formFixture(attributes, providerValue = 'gh') {
	const input = {
		options: [{ value: 'gh' }, { value: 'bb' }],
		value: providerValue,
	};
	const button = {
		disabled: false,
		hidden: false,
	};

	return {
		button,
		form: {
			getAttribute(name) {
				return attributes[name] ?? null;
			},
			querySelector(selector) {
				return selector === '.ran-booster-provider-input'
					? input
					: button;
			},
		},
		input,
	};
}

test('picker state round-trips only allowlisted current-tab context without credentials or secrets', () => {
	const storage = memoryStorage();
	const state = {
		version: 3,
		lastProvider: 'gh',
		providers: {
			gh: {
				filter: 'plugin',
				secret: 'must-not-survive',
				credentialId: 'must-not-survive',
				repositories: [{ locator: 'agency/private-plugin' }],
			},
		},
	};

	writeRepositoryPickerState(storage, state);

	const stored = JSON.parse(storage.value());
	assert.deepEqual(stored, {
		version: 3,
		lastProvider: 'gh',
		providers: {
			gh: {
				filter: 'plugin',
			},
		},
	});
	assert.deepEqual(readRepositoryPickerState(storage), stored);
	assert.doesNotMatch(
		storage.value(),
		/secret|repositories|credentialId|private-plugin/
	);
});

test('provider filter context remains independent per provider', () => {
	const state = emptyRepositoryPickerState();
	const github = repositoryPickerProviderState(state, 'gh');
	const bitbucket = repositoryPickerProviderState(state, 'bb');

	github.filter = 'docs';
	bitbucket.filter = 'theme';

	assert.equal(state.providers.gh.filter, 'docs');
	assert.equal(state.providers.bb.filter, 'theme');
});

test('malformed, stale-version, and unavailable storage degrade to defaults', () => {
	assert.deepEqual(
		readRepositoryPickerState(memoryStorage('{not-json')),
		emptyRepositoryPickerState()
	);
	assert.deepEqual(
		readRepositoryPickerState(
			memoryStorage(JSON.stringify({ version: 2, lastProvider: 'gh' }))
		),
		emptyRepositoryPickerState()
	);
	assert.deepEqual(
		readRepositoryPickerState({
			getItem() {
				throw new Error('Storage denied');
			},
		}),
		emptyRepositoryPickerState()
	);
	assert.doesNotThrow(() => {
		writeRepositoryPickerState(
			{
				setItem() {
					throw new Error('Storage denied');
				},
			},
			emptyRepositoryPickerState()
		);
	});
	assert.equal(
		repositoryPickerStorage({
			get sessionStorage() {
				throw new Error('Storage denied');
			},
		}),
		null
	);
});

test('remembered provider restores only on unpinned create forms', () => {
	const state = {
		lastProvider: 'bb',
	};
	const providers = {
		gh: { browse: true },
		bb: { browse: true },
	};
	const create = formFixture({
		'data-ran-booster-package-create': '1',
		'data-ran-booster-explicit-provider': '0',
	});

	assert.equal(
		restoreRepositoryPickerProvider(create.form, state, providers),
		true
	);
	assert.equal(create.input.value, 'bb');

	const explicit = formFixture({
		'data-ran-booster-package-create': '1',
		'data-ran-booster-explicit-provider': '1',
	});
	assert.equal(
		restoreRepositoryPickerProvider(explicit.form, state, providers),
		false
	);
	assert.equal(explicit.input.value, 'gh');

	const edit = formFixture({});
	assert.equal(
		restoreRepositoryPickerProvider(edit.form, state, providers),
		false
	);
	assert.equal(edit.input.value, 'gh');

	const removed = formFixture({
		'data-ran-booster-package-create': '1',
		'data-ran-booster-explicit-provider': '0',
	});
	assert.equal(
		restoreRepositoryPickerProvider(removed.form, state, {
			gh: providers.gh,
		}),
		false
	);
	assert.equal(removed.input.value, 'gh');
});

test('a fixed Edit provider is a hidden input without options and never throws', () => {
	const edit = formFixture({});
	delete edit.input.options;

	assert.equal(
		restoreRepositoryPickerProvider(
			edit.form,
			{ lastProvider: 'bb' },
			{ bb: { browse: true } }
		),
		false
	);
	assert.equal(edit.input.value, 'gh');
});

test('an Edit form without a Look up button is a clean no-op and any locked button stays disabled', () => {
	assert.doesNotThrow(() =>
		updateRepositoryPickerAvailability(
			{ querySelector: () => null },
			{ available: true, browse: true }
		)
	);

	const attributes = new Set(['data-ran-booster-repository-locked']);
	const button = {
		disabled: true,
		hidden: false,
		title: '',
		hasAttribute: (name) => attributes.has(name),
	};
	const form = { querySelector: () => button };

	updateRepositoryPickerAvailability(form, { available: true, browse: true });
	assert.equal(button.disabled, true);
	assert.equal(button.hidden, false);
	assert.equal(button.title, '');

	attributes.clear();
	updateRepositoryPickerAvailability(form, { available: true, browse: true });
	assert.equal(button.disabled, false);
});

test('install return state normalizes allowlisted non-secret fields for plugins and themes only', () => {
	assert.equal(
		normalizeInstallReturnState({
			version: 1,
			page: 'ran-booster-evil',
		}),
		null
	);
	assert.deepEqual(
		normalizeInstallReturnState({
			version: 1,
			page: 'ran-booster-themes-create',
			provider: 'bb',
			repository: 'workspace/private-theme',
			credentialId: 'bb_cred',
			branch: 'develop',
			subdirectory: 'themes/main',
			deploymentPolicy: 'manual',
			dryRun: true,
			focusField: 'credential',
			retryLookup: true,
			secret: 'never-persisted',
		}),
		{
			version: 1,
			page: 'ran-booster-themes-create',
			provider: 'bb',
			repository: 'workspace/private-theme',
			credentialId: 'bb_cred',
			branch: 'develop',
			subdirectory: 'themes/main',
			deploymentPolicy: 'manual',
			dryRun: true,
			focusField: 'credential',
			retryLookup: true,
		}
	);
});

test('credential action URLs preserve multisite network-admin base and set require_secret for Replace it', () => {
	const replaceUrl = buildCredentialActionUrl(
		'admin.php?page=ran-booster&tab=gh&view=credentials',
		'replace',
		{
			credentialId: 'cred_42',
			returnPage: 'ran-booster-plugins-create',
			returnRepository: 'acme/private-plugin',
		}
	);
	assert.equal(
		replaceUrl,
		'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_42&require_secret=1&return_page=ran-booster-plugins-create&return_repository=acme%2Fprivate-plugin#ran-booster-credential-editor'
	);

	const addUrl = buildCredentialActionUrl(
		'admin.php?page=ran-booster&tab=bb&view=credentials',
		'add',
		{
			returnPage: 'ran-booster-themes-create',
			returnRepository: 'workspace/private-theme',
		}
	);
	assert.equal(
		addUrl,
		'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=bb&view=credentials&add_credential=1&return_page=ran-booster-themes-create&return_repository=workspace%2Fprivate-theme#ran-booster-credential-editor'
	);

	const connectUrl = buildCredentialActionUrl(
		'admin.php?page=ran-booster&tab=gh&view=credentials',
		'replace',
		{
			credentialId: 'cred_42',
			returnPage: 'ran-booster-plugins-create',
			returnRepository: 'acme/private-plugin',
			baseHref:
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&connect=acme-plugin%2Facme-plugin.php',
		}
	);
	assert.match(connectUrl, /return_connect=acme-plugin%2Facme-plugin\.php/);

	const relinkUrl = buildCredentialActionUrl(
		'admin.php?page=ran-booster&tab=gh&view=credentials',
		'add',
		{
			returnPage: 'ran-booster-themes-create',
			returnRepository: 'acme/private-theme',
			baseHref:
				'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&relink=acme-theme&connect=ignored',
		}
	);
	assert.match(relinkUrl, /return_relink=acme-theme/);
	assert.doesNotMatch(relinkUrl, /return_connect=/);
});

test('editing repository input invalidates in-flight single-repository lookups without cancelling browse requests', () => {
	assert.match(
		source,
		/\.querySelectorAll\('\.ran-booster-repository-input'\)[\s\S]*addEventListener\(\s*'input',[\s\S]*\+\+singleLookupSequence;/
	);
	assert.doesNotMatch(
		source,
		/\.querySelectorAll\('\.ran-booster-repository-input'\)[\s\S]*addEventListener\(\s*'input',[\s\S]*\+\+requestSequence;/
	);
	assert.match(
		source,
		/const currentRepository = els\.repositoryInput[\s\S]*sequence !== requestSequence \|\|\s*lookupSequence !== singleLookupSequence \|\|\s*currentRepository !== rawValue/
	);
});

test('repository format validator accepts owner/repo and rejects malformed inputs', () => {
	assert.equal(
		isValidRepositoryFormat('RocketsAreNostalgic/ran-booster'),
		true
	);
	assert.equal(isValidRepositoryFormat('my.org/my_repo-1'), true);
	assert.equal(isValidRepositoryFormat(''), false);
	assert.equal(isValidRepositoryFormat('owner-only'), false);
	assert.equal(isValidRepositoryFormat('owner/repo/extra'), false);
	assert.equal(isValidRepositoryFormat('../repo'), false);
	assert.equal(isValidRepositoryFormat('owner/repo with space'), false);
});

test('ValidityIndicator field error helper manages aria-invalid, aria-describedby, customValidity, focus, and cleanup', () => {
	let focused = null;
	let customValidity = '';
	const attrs = new Map([
		['aria-describedby', 'ran-booster-repository-name-help'],
	]);
	const repoControl = {
		getAttribute: (name) => attrs.get(name) ?? null,
		setAttribute: (name, value) => attrs.set(name, value),
		removeAttribute: (name) => attrs.delete(name),
		setCustomValidity(message) {
			customValidity = message;
		},
		checkValidity() {
			return customValidity === '';
		},
		focus() {
			focused = 'repository';
		},
	};
	const credControl = {
		focus() {
			focused = 'credential';
		},
	};
	let spanText = '';
	const span = {
		replaceChildren() {
			spanText = '';
		},
	};
	const errorEl = {
		id: 'ran-booster-repository-name-error',
		hidden: true,
		querySelector: (selector) => (selector === 'span' ? span : null),
	};

	setFieldValidityError(
		repoControl,
		errorEl,
		() => {
			spanText = 'Not found, or private.';
		},
		credControl,
		'Not found, or private.'
	);

	assert.equal(errorEl.hidden, false);
	assert.equal(spanText, 'Not found, or private.');
	assert.equal(attrs.get('aria-invalid'), 'true');
	assert.equal(repoControl.checkValidity(), false);
	assert.equal(customValidity, 'Not found, or private.');
	assert.equal(
		attrs.get('aria-describedby'),
		'ran-booster-repository-name-error ran-booster-repository-name-help'
	);
	assert.equal(focused, 'credential');

	clearFieldValidityError(repoControl, errorEl);

	assert.equal(errorEl.hidden, true);
	assert.equal(spanText, '');
	assert.equal(attrs.has('aria-invalid'), false);
	assert.equal(repoControl.checkValidity(), true);
	assert.equal(customValidity, '');
	assert.equal(
		attrs.get('aria-describedby'),
		'ran-booster-repository-name-help'
	);

	// Credential field error (401/expired) marks the select invalid so Install disables until credential changes.
	let credValidity = '';
	const credAttrs = new Map();
	const credSelect = {
		getAttribute: (name) => credAttrs.get(name) ?? null,
		setAttribute: (name, value) => credAttrs.set(name, value),
		removeAttribute: (name) => credAttrs.delete(name),
		setCustomValidity(message) {
			credValidity = message;
		},
		checkValidity() {
			return credValidity === '';
		},
		focus() {
			focused = 'credential-select';
		},
	};
	setFieldValidityError(
		credSelect,
		errorEl,
		() => {
			spanText = 'Team key was rejected.';
		},
		credSelect,
		'Team key was rejected.'
	);
	assert.equal(credAttrs.get('aria-invalid'), 'true');
	assert.equal(credSelect.checkValidity(), false);
	assert.equal(credValidity, 'Team key was rejected.');

	clearFieldValidityError(credSelect, errorEl);
	assert.equal(credAttrs.has('aria-invalid'), false);
	assert.equal(credSelect.checkValidity(), true);
	assert.equal(credValidity, '');

	const packagesSource = fs.readFileSync(
		new URL('../../assets/ran-booster-packages.js', import.meta.url),
		'utf8'
	);
	assert.match(
		packagesSource,
		/const credential = form\.querySelector\(\s*'\.ran-booster-credential-input'\s*\);[\s\S]*const repositoryReady =\s*repositoryFound && repositoryValid && credentialValid;[\s\S]*guidance\.hidden = repositoryReady;/
	);
});

test('auto-filled default branch is replaced on next lookup, cleared on failure/edit, and never overwrites a typed branch', () => {
	const branchInput = { value: '', dataset: {} };
	const autoFilledInput = { value: '' };

	// First lookup fills default branch and marks it auto-filled.
	assert.equal(
		applyAutoFilledBranch(branchInput, 'main', autoFilledInput),
		true
	);
	assert.equal(branchInput.value, 'main');
	assert.equal(branchInput.dataset.ranBoosterAutoBranch, '1');
	assert.equal(autoFilledInput.value, 'main');

	// Next lookup replaces the auto-filled branch with the new repository default.
	assert.equal(
		applyAutoFilledBranch(branchInput, 'trunk', autoFilledInput),
		true
	);
	assert.equal(branchInput.value, 'trunk');
	assert.equal(autoFilledInput.value, 'trunk');

	// Failure or repository edit clears an auto-filled branch.
	assert.equal(clearAutoFilledBranch(branchInput, autoFilledInput), true);
	assert.equal(branchInput.value, '');
	assert.equal(branchInput.dataset.ranBoosterAutoBranch, '');
	assert.equal(autoFilledInput.value, '');

	// User-typed branch survives both subsequent lookups and failures.
	branchInput.value = 'release/2.0';
	markBranchManuallyEdited(branchInput, autoFilledInput);
	assert.equal(
		applyAutoFilledBranch(branchInput, 'main', autoFilledInput),
		false
	);
	assert.equal(branchInput.value, 'release/2.0');
	assert.equal(clearAutoFilledBranch(branchInput, autoFilledInput), false);
	assert.equal(branchInput.value, 'release/2.0');
});

function loadNestedFunction(name, dependencies = {}) {
	const signature = `\t\tfunction ${name}(`;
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
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

test('owner query with a credential chosen routes to accessible mode with owner, while anonymous owner stays public and blank credential stays accessible with empty owner', () => {
	const loadCalls = [];
	const lookupCalls = [];
	const invalidCalls = [];
	let currentRepo = '';
	let currentCredential = '';
	const state = { hasRunForValue: null, lastMode: null, lastProvider: '' };

	const triggerLookupAction = loadNestedFunction('triggerLookupAction', {
		getFormProvider: () => ({ code: 'gh', browse: true }),
		formLookupElements: () => ({
			repositoryInput: { value: currentRepo },
			credentialInput: { value: currentCredential },
		}),
		normalizeTrailingSlashOwner,
		runRepositoryLookup: (form) => lookupCalls.push(form),
		loadRepositories: (form, mode, owner, credentialId, initialFilter) =>
			loadCalls.push({ mode, owner, credentialId, initialFilter }),
		getLookupState: () => state,
		clearLookupStatus: () => {},
		hideInlinePanel: () => {},
		showInvalidFormatError: () => invalidCalls.push(true),
	});

	const form = { setAttribute() {} };

	// 1. Owner + chosen credential -> accessible with owner.
	currentRepo = 'acme';
	currentCredential = 'team_cred';
	triggerLookupAction(form);

	// 2. Owner without credential -> public with owner and empty credential.
	currentRepo = 'acme';
	currentCredential = '';
	triggerLookupAction(form);

	// 3. Blank field + chosen credential -> accessible with empty owner.
	currentRepo = '';
	currentCredential = 'team_cred';
	triggerLookupAction(form);

	// 4. owner/repo -> single-repository lookup.
	currentRepo = 'acme/private-plugin';
	currentCredential = 'team_cred';
	triggerLookupAction(form);

	assert.deepEqual(loadCalls, [
		{
			mode: 'accessible',
			owner: 'acme',
			credentialId: 'team_cred',
			initialFilter: '',
		},
		{
			mode: 'public',
			owner: 'acme',
			credentialId: '',
			initialFilter: '',
		},
		{
			mode: 'accessible',
			owner: '',
			credentialId: 'team_cred',
			initialFilter: '',
		},
	]);
	assert.equal(lookupCalls.length, 1);
	assert.equal(invalidCalls.length, 0);
});

test('loadRepositories posts owner for accessible mode and renderRepositories shows owner-scoped empty copy', () => {
	const requests = [];
	const announced = [];
	const state = {
		hasRunForValue: null,
		lastMode: null,
		lastOwner: '',
		lastProvider: '',
		loadedRepositories: null,
		partialResultMessage: '',
	};
	const els = {
		repositoryInput: { value: 'acme' },
		credentialInput: { value: 'team_cred' },
		repositoryError: null,
		credentialError: null,
		panel: { hidden: true },
		closeButton: { hidden: true },
		panelStatus: { textContent: '' },
		search: { value: '', disabled: false },
		list: {
			replaceChildren() {},
		},
	};
	const provider = { code: 'gh', browse: true, owner_label: 'Owner' };
	const windowMock = {
		ranBoosterAnnounce(text) {
			announced.push(text);
		},
	};
	const renderRepositories = loadNestedFunction('renderRepositories', {
		__: (text) => text,
		sprintf: (format, ...args) => {
			let index = 0;
			return format.replace(/%s/g, () => String(args[index++] ?? ''));
		},
		getLookupState: () => state,
		repositoryResultStatus: (count) => `${count} repositories`,
		window: windowMock,
		document: {},
		selectRepository: () => {},
	});
	const loadRepositories = loadNestedFunction('loadRepositories', {
		__: (text) => text,
		settings: { action: 'ran_booster_list_repositories', nonce: 'n1' },
		requestSequence: 0,
		getFormProvider: () => provider,
		formLookupElements: () => els,
		getLookupState: () => state,
		showLookupNoticeError: () => {},
		clearLookupStatus: () => {},
		clearFieldValidityError: () => {},
		setRepositoryPickerLoading: () => {},
		hideInlinePanel: () => {},
		handleLookupFailure: () => {},
		renderRepositories,
		window: windowMock,
		requestRepositoryList: (payload, onSuccess) => {
			requests.push(payload);
			onSuccess({ success: true, data: { repositories: [] } });
		},
	});

	loadRepositories({}, 'accessible', ' acme ', 'team_cred', '');

	assert.deepEqual(requests, [
		{
			action: 'ran_booster_list_repositories',
			nonce: 'n1',
			mode: 'accessible',
			owner: 'acme',
			credential_id: 'team_cred',
			provider: 'gh',
		},
	]);
	assert.equal(state.lastOwner, 'acme');
	assert.equal(
		els.panelStatus.textContent,
		'No repositories were found for this owner.'
	);

	// Blank accessible browse keeps the profile-scoped empty message.
	loadRepositories({}, 'accessible', '', 'team_cred', '');
	assert.equal(requests[1].owner, '');
	assert.equal(
		els.panelStatus.textContent,
		'No repositories are available to the selected access profile.'
	);
});

test('Repository access change triggers live re-lookup only when a lookup has already run for the current value', () => {
	assert.match(
		source,
		/state\.hasRunForValue !== null &&[\s\S]*state\.hasRunForValue === currentRepo &&[\s\S]*state\.lastProvider === currentProvider\.code[\s\S]*triggerLookupAction\(form\)/
	);
	assert.doesNotMatch(source, /window\.localStorage|localStorage\./);
});

test('replace return never overwrites Repository access and JS upgrades Look up from submit to button', () => {
	assert.match(
		source,
		/const returnMode = url\.searchParams\.get\('return_mode'\) \|\| '';/
	);
	assert.match(source, /const isReplaceReturn = returnMode === 'replace';/);
	assert.match(
		source,
		/const savedCredentialId = isReplaceReturn[\s\S]*\?\s*''[\s\S]*:\s*url\.searchParams\.get\('credential_saved'\) \|\| '';/
	);
	assert.match(source, /\[data-ran-booster-default-submit\]/);
	assert.match(source, /lookupButton\.type = 'button';/);
});

test('a rate-limited lookup error uses the shared sentence on the browser clock', () => {
	const calls = [];
	const window = {
		ranBoosterRateLimit: {
			message: (rateLimit) => {
				calls.push(rateLimit);
				return 'GitHub is limiting lookups from this site. Try again after 2:14 AM.';
			},
		},
	};
	const getErrorMessage = loadFunction('getErrorMessage', {
		__: (text) => text,
		window,
	});
	const rateLimit = { provider: 'GitHub', retry_at: 1800003540 };

	assert.equal(
		getErrorMessage(
			{
				data: {
					message:
						'GitHub is limiting lookups from this site. Try again in about 59 minutes.',
					rate_limit: rateLimit,
				},
			},
			'lookup'
		),
		'GitHub is limiting lookups from this site. Try again after 2:14 AM.'
	);
	assert.deepEqual(calls, [rateLimit]);
	assert.equal(
		getErrorMessage(
			{
				data: {
					message:
						'The credential lacks permission for this request.',
				},
			},
			'lookup'
		),
		'The credential lacks permission for this request.'
	);
});

test('trailing-slash owner input routes to owner browse while malformed slash inputs stay in single-repository validation', () => {
	assert.equal(
		normalizeTrailingSlashOwner('RocketsAreNostalgic/'),
		'RocketsAreNostalgic'
	);
	assert.equal(normalizeTrailingSlashOwner(' acme.org_1/ '), 'acme.org_1');
	for (const nonTrailingOwner of [
		'',
		'acme',
		'acme/plugin',
		'/',
		'/repo',
		'owner//',
		'a/b/c',
		'owner/repo/',
		'./',
		'../',
		'bad owner/',
		'owner?x=1/',
	]) {
		assert.equal(
			normalizeTrailingSlashOwner(nonTrailingOwner),
			'',
			nonTrailingOwner
		);
	}

	const loadCalls = [];
	const lookupCalls = [];
	let currentRepo = '';
	let currentCredential = '';
	const state = { hasRunForValue: null, lastMode: null, lastProvider: '' };

	const triggerLookupAction = loadNestedFunction('triggerLookupAction', {
		getFormProvider: () => ({ code: 'gh', browse: true }),
		formLookupElements: () => ({
			repositoryInput: { value: currentRepo },
			credentialInput: { value: currentCredential },
		}),
		normalizeTrailingSlashOwner,
		runRepositoryLookup: () => lookupCalls.push(currentRepo),
		loadRepositories: (form, mode, owner, credentialId, initialFilter) =>
			loadCalls.push({ mode, owner, credentialId, initialFilter }),
		getLookupState: () => state,
		clearLookupStatus: () => {},
		hideInlinePanel: () => {},
		showInvalidFormatError: () => {},
	});

	const form = { setAttribute() {} };

	currentRepo = 'RocketsAreNostalgic/';
	currentCredential = '';
	triggerLookupAction(form);

	currentRepo = 'RocketsAreNostalgic/';
	currentCredential = 'team_cred';
	triggerLookupAction(form);

	for (const malformed of [
		'/',
		'/repo',
		'owner//',
		'a/b/c',
		'owner/repo/',
		'./',
		'../',
		'bad owner/',
	]) {
		currentRepo = malformed;
		currentCredential = '';
		triggerLookupAction(form);
		assert.equal(isValidRepositoryFormat(malformed), false, malformed);
	}

	assert.deepEqual(loadCalls, [
		{
			mode: 'public',
			owner: 'RocketsAreNostalgic',
			credentialId: '',
			initialFilter: '',
		},
		{
			mode: 'accessible',
			owner: 'RocketsAreNostalgic',
			credentialId: 'team_cred',
			initialFilter: '',
		},
	]);
	assert.deepEqual(lookupCalls, [
		'/',
		'/repo',
		'owner//',
		'a/b/c',
		'owner/repo/',
		'./',
		'../',
		'bad owner/',
	]);
});

test('runRepositoryLookup forwards credential_id for public and private org/repo lookups and handles 404 failures', () => {
	const requests = [];
	const foundCalls = [];
	const contextCalls = [];
	const failureCalls = [];
	const state = { hasRunForValue: null, lastMode: null, lastProvider: '' };
	const identityInput = { value: '' };
	const identitySourceInput = { value: 'manual' };
	const branchInput = { value: '', dataset: {} };
	const autoFilledInput = { value: '' };
	const repositoryInput = { value: 'RocketsAreNostalgic/example-public' };
	const credentialInput = { value: '' };
	let nextResponse = null;
	let nextOk = true;

	const runRepositoryLookup = loadNestedFunction('runRepositoryLookup', {
		__: (text) => text,
		settings: { action: 'ran_booster_list_repositories', nonce: 'n1' },
		requestSequence: 0,
		singleLookupSequence: 0,
		getFormProvider: () => ({ code: 'gh', browse: true }),
		formLookupElements: () => ({
			repositoryInput,
			credentialInput,
			repositoryError: null,
			credentialError: null,
		}),
		getLookupState: () => state,
		clearFieldValidityError: () => {},
		hideInlinePanel: () => {},
		isValidRepositoryFormat,
		clearLookupStatus: () => {},
		showInvalidFormatError: () => {},
		showLookupBusy: () => {},
		requestRepositoryList: (payload, onSuccess, onFailure) => {
			requests.push(payload);
			if (nextOk) {
				onSuccess(nextResponse);
			} else {
				onFailure(nextResponse);
			}
		},
		handleLookupFailure: (_form, _els, _provider, response) =>
			failureCalls.push(response),
		showLookupNoticeError: () => {},
		dispatchRepositoryContextChanged: (_form, reason, extra) =>
			contextCalls.push({ reason, extra }),
		findFormControl: (_form, selector) => {
			if (selector === '.ran-booster-provider-repository-id-input') {
				return identityInput;
			}
			if (
				selector ===
				'.ran-booster-provider-repository-identity-source-input'
			) {
				return identitySourceInput;
			}
			if (selector === '.ran-booster-branch-input') {
				return branchInput;
			}
			if (selector === '.ran-booster-branch-auto-filled-input') {
				return autoFilledInput;
			}
			return null;
		},
		applyAutoFilledBranch: (input, branch, autoInput) => {
			input.value = branch;
			autoInput.value = branch;
			return true;
		},
		notifyBranchAutoChange: () => {},
		showLookupFound: () => foundCalls.push(repositoryInput.value),
	});

	const form = { setAttribute() {} };

	// 1. Public lookup with Default / public repository (empty credential_id).
	nextOk = true;
	nextResponse = {
		success: true,
		data: {
			mode: 'lookup',
			repository: {
				provider: 'gh',
				locator: 'RocketsAreNostalgic/example-public',
				provider_repository_id: '100',
				default_branch: 'main',
				private: false,
			},
		},
	};
	runRepositoryLookup(form);

	// 2. Private lookup with an explicit selected credential.
	repositoryInput.value = 'RocketsAreNostalgic/example-private';
	credentialInput.value = 'team_cred';
	nextOk = true;
	nextResponse = {
		success: true,
		data: {
			mode: 'lookup',
			repository: {
				provider: 'gh',
				locator: 'RocketsAreNostalgic/example-private',
				provider_repository_id: '200',
				default_branch: 'develop',
				private: true,
			},
		},
	};
	runRepositoryLookup(form);

	// 3. Private lookup under Default / public repository fails with 404.
	credentialInput.value = '';
	nextOk = false;
	nextResponse = {
		success: false,
		data: {
			reason: 'repository_not_found_or_no_access',
			field: 'repository',
			message: 'Not found, or private.',
		},
	};
	runRepositoryLookup(form);

	assert.deepEqual(requests, [
		{
			action: 'ran_booster_list_repositories',
			nonce: 'n1',
			mode: 'lookup',
			repository: 'RocketsAreNostalgic/example-public',
			credential_id: '',
			provider: 'gh',
		},
		{
			action: 'ran_booster_list_repositories',
			nonce: 'n1',
			mode: 'lookup',
			repository: 'RocketsAreNostalgic/example-private',
			credential_id: 'team_cred',
			provider: 'gh',
		},
		{
			action: 'ran_booster_list_repositories',
			nonce: 'n1',
			mode: 'lookup',
			repository: 'RocketsAreNostalgic/example-private',
			credential_id: '',
			provider: 'gh',
		},
	]);
	assert.deepEqual(foundCalls, [
		'RocketsAreNostalgic/example-public',
		'RocketsAreNostalgic/example-private',
	]);
	assert.equal(identityInput.value, '200');
	assert.equal(identitySourceInput.value, 'picker');
	assert.equal(branchInput.value, 'develop');
	assert.equal(contextCalls.length, 2);
	assert.equal(failureCalls.length, 1);
	assert.equal(
		failureCalls[0].data.reason,
		'repository_not_found_or_no_access'
	);
});

test('server-rendered lookup errors seed lookup state so changing Repository access re-runs lookup', () => {
	assert.match(
		source,
		/if\s*\(\s*hasServerRepoError\s*\|\|\s*hasServerCredError\s*\|\|\s*hasServerFound\s*\)\s*\{[\s\S]*initialState\.hasRunForValue =[\s\S]*initialState\.lastMode = 'lookup';[\s\S]*initialState\.lastProvider = initialProvider\.code;/
	);
});
