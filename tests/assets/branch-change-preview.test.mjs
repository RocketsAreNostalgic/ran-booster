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

function sprintf(template, ...args) {
	let positional = 0;
	return template.replace(/%(?:(\d+)\$)?s/g, (_, index) => {
		if (index) {
			return String(args[Number(index) - 1] ?? '');
		}
		const value = args[positional];
		positional += 1;
		return String(value ?? '');
	});
}

const __ = (text) => text;

const findFormControl = loadFunction('findFormControl');
const branchChangeBlockedReason = loadFunction('branchChangeBlockedReason', {
	findFormControl,
});
const branchChangePreviewSummary = loadFunction('branchChangePreviewSummary', {
	__,
	sprintf,
});
const normalizePreviewSubdirectory = loadFunction(
	'normalizePreviewSubdirectory'
);
const subdirectoryChangePreviewSummary = loadFunction(
	'subdirectoryChangePreviewSummary',
	{
		__,
		sprintf,
		normalizePreviewSubdirectory,
	}
);
const branchSaveButtonDefaults = new WeakMap();
const syncBranchChangeSaveButton = loadFunction('syncBranchChangeSaveButton', {
	__,
	branchSaveButtonDefaults,
});
const syncBranchChangePreview = loadFunction('syncBranchChangePreview', {
	findFormControl,
	branchChangeBlockedReason,
	branchChangePreviewSummary,
	normalizePreviewSubdirectory,
	subdirectoryChangePreviewSummary,
	syncBranchChangeSaveButton,
	document: {
		querySelector: () => null,
	},
});

function fieldFixture({
	value = 'main',
	savedBranch = 'main',
	subdirectoryValue = '',
	savedSubdirectory = '',
	deployedCommit = 'a1b2c3d',
	policyValue = 'manual',
	paused = false,
	workingCopy = false,
	includeSubdirectoryInput = true,
	includePolicySelect = true,
	includeSaveButton = true,
} = {}) {
	const summary = { textContent: '' };
	const warnings = [{ hidden: true }, { hidden: true }];
	const subdirectoryWarnings = [{ hidden: true }];
	const preview = {
		hidden: true,
		attributes: {
			'data-ran-booster-saved-branch': savedBranch,
			'data-ran-booster-saved-subdirectory': savedSubdirectory,
			'data-ran-booster-deployed-commit': deployedCommit,
			'data-ran-booster-branch-paused': paused ? '1' : '0',
			'data-ran-booster-branch-working-copy': workingCopy ? '1' : '0',
			'data-ran-booster-branch-policy-disabled':
				policyValue === 'disabled' ? '1' : '0',
		},
		getAttribute(name) {
			return this.attributes[name] ?? null;
		},
		querySelector(selector) {
			return selector === '[data-ran-booster-branch-change-summary]'
				? summary
				: null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-branch-change-warning]') {
				return warnings;
			}
			if (selector === '[data-ran-booster-subdirectory-change-warning]') {
				return subdirectoryWarnings;
			}
			return [];
		},
	};
	const subdirectoryInput = includeSubdirectoryInput
		? {
				value: subdirectoryValue,
				matches(selector) {
					return (
						selector.includes('.ran-booster-subdirectory-input') ||
						selector.includes(
							'input[name="ran_booster[subdirectory]"]'
						)
					);
				},
			}
		: null;
	const policySelect = includePolicySelect
		? {
				value: policyValue,
				matches(selector) {
					return (
						selector.includes(
							'.ran-booster-deployment-policy-input'
						) ||
						selector.includes(
							'select[name="ran_booster[deployment_policy]"]'
						)
					);
				},
			}
		: null;
	const saveButton = includeSaveButton
		? {
				attributes: {
					'hx-request': '{"timeout":30000}',
					'data-ran-booster-busy-label': 'Saving…',
					'data-ran-booster-busy-message':
						'Saving package settings. This can take a few seconds.',
				},
				getAttribute(name) {
					return Object.prototype.hasOwnProperty.call(
						this.attributes,
						name
					)
						? this.attributes[name]
						: null;
				},
				setAttribute(name, attrValue) {
					this.attributes[name] = attrValue;
				},
				removeAttribute(name) {
					delete this.attributes[name];
				},
				matches(selector) {
					return (
						selector === '[data-ran-booster-package-settings-save]'
					);
				},
			}
		: null;
	const elements = [subdirectoryInput, policySelect, saveButton].filter(
		Boolean
	);
	const form = {
		elements,
		querySelector() {
			return null;
		},
	};
	const container = {
		querySelector(selector) {
			return selector === '[data-ran-booster-branch-change-preview]'
				? preview
				: null;
		},
	};
	const input = {
		value,
		form,
		parentElement: container,
		closest(selector) {
			return selector.includes('.ran-booster-settings-field')
				? container
				: null;
		},
	};
	return {
		input,
		subdirectoryInput,
		preview,
		summary,
		warnings,
		subdirectoryWarnings,
		policySelect,
		saveButton,
	};
}

test('branchChangePreviewSummary formats exact copy with and without recorded commit', () => {
	assert.equal(
		branchChangePreviewSummary('develop', 'main', 'a1b2c3d', null),
		'Saving installs the develop branch now, replacing main @ a1b2c3d.'
	);
	assert.equal(
		branchChangePreviewSummary('develop', 'main', '', null),
		'Saving installs the develop branch now, replacing main.'
	);
	assert.equal(
		branchChangePreviewSummary('', 'main', 'a1b2c3d', null),
		"Saving installs the repository's default branch now, replacing main @ a1b2c3d."
	);
	assert.equal(
		branchChangePreviewSummary('', 'main', '', null),
		"Saving installs the repository's default branch now, replacing main."
	);
});

test('syncBranchChangePreview toggles visibility, save timeout, and busy copy', () => {
	const { input, preview, summary, warnings, saveButton } = fieldFixture({
		value: 'main',
		savedBranch: 'main',
		deployedCommit: 'a1b2c3d',
	});

	syncBranchChangePreview(input);
	assert.equal(preview.hidden, true);
	assert.equal(summary.textContent, '');
	assert.equal(saveButton.getAttribute('hx-request'), '{"timeout":30000}');
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);

	input.value = ' develop ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving installs the develop branch now, replacing main @ a1b2c3d.'
	);
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[false, false]
	);
	assert.equal(
		saveButton.getAttribute('hx-request'),
		null,
		'Long-running branch installs must drop the 30s quick-save HTMX timeout.'
	);
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving and installing…'
	);
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-message'),
		'Saving package settings and installing the new branch. This can take a few seconds.'
	);

	// Clearing the branch field previews the repository default branch.
	input.value = '   ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		"Saving installs the repository's default branch now, replacing main @ a1b2c3d."
	);
	assert.equal(saveButton.getAttribute('hx-request'), null);

	// Restoring the saved branch hides the preview and restores quick-save button state.
	input.value = ' main ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, true);
	assert.equal(summary.textContent, '');
	assert.equal(saveButton.getAttribute('hx-request'), '{"timeout":30000}');
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-message'),
		'Saving package settings. This can take a few seconds.'
	);

	// HTML-like branch names are written verbatim to textContent, never HTML.
	input.value = '<img src=x>';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving installs the <img src=x> branch now, replacing main @ a1b2c3d.'
	);
});

test('syncBranchChangePreview omits @ commit when no deployed commit is recorded', () => {
	const { input, preview, summary } = fieldFixture({
		value: 'release/next',
		savedBranch: 'main',
		deployedCommit: '',
	});

	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving installs the release/next branch now, replacing main.'
	);
});

test('syncBranchChangePreview shows blocked copy, hides warnings, and keeps 30s timeout when blocked', () => {
	// Live Updates select toggling between disabled and manual updates preview & save button.
	const disabledFixture = fieldFixture({
		value: 'develop',
		savedBranch: 'main',
		policyValue: 'disabled',
	});
	syncBranchChangePreview(disabledFixture.input);
	assert.equal(disabledFixture.preview.hidden, false);
	assert.match(
		disabledFixture.summary.textContent,
		/Updates are set to Disabled/
	);
	assert.doesNotMatch(disabledFixture.summary.textContent, /Saving installs/);
	assert.deepEqual(
		disabledFixture.warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.equal(
		disabledFixture.saveButton.getAttribute('hx-request'),
		'{"timeout":30000}'
	);
	assert.equal(
		disabledFixture.saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);

	// Switching Updates from disabled -> manual enables the install preview and drops timeout.
	disabledFixture.policySelect.value = 'manual';
	syncBranchChangePreview(disabledFixture.input);
	assert.equal(
		disabledFixture.summary.textContent,
		'Saving installs the develop branch now, replacing main @ a1b2c3d.'
	);
	assert.deepEqual(
		disabledFixture.warnings.map((w) => w.hidden),
		[false, false]
	);
	assert.equal(disabledFixture.saveButton.getAttribute('hx-request'), null);
	assert.equal(
		disabledFixture.saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving and installing…'
	);

	// Paused branch sources never claim "Saving installs".
	const pausedFixture = fieldFixture({
		value: 'develop',
		savedBranch: 'main',
		paused: true,
	});
	syncBranchChangePreview(pausedFixture.input);
	assert.match(
		pausedFixture.summary.textContent,
		/Branch updates are paused by a site setting/
	);
	assert.doesNotMatch(pausedFixture.summary.textContent, /Saving installs/);
	assert.deepEqual(
		pausedFixture.warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.equal(
		pausedFixture.saveButton.getAttribute('hx-request'),
		'{"timeout":30000}'
	);

	// Working copy never claims "Saving installs".
	const workingCopyFixture = fieldFixture({
		value: 'develop',
		savedBranch: 'main',
		workingCopy: true,
	});
	syncBranchChangePreview(workingCopyFixture.input);
	assert.match(
		workingCopyFixture.summary.textContent,
		/version-controlled working copy/
	);
	assert.doesNotMatch(
		workingCopyFixture.summary.textContent,
		/Saving installs/
	);
	assert.deepEqual(
		workingCopyFixture.warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.equal(
		workingCopyFixture.saveButton.getAttribute('hx-request'),
		'{"timeout":30000}'
	);
});

test('normalizePreviewSubdirectory and subdirectoryChangePreviewSummary mirror PackageDirectory normalization', () => {
	assert.equal(normalizePreviewSubdirectory(''), '');
	assert.equal(normalizePreviewSubdirectory('   '), '');
	assert.equal(normalizePreviewSubdirectory('packages/app'), 'packages/app');
	assert.equal(
		normalizePreviewSubdirectory('  packages/app/  '),
		'packages/app'
	);
	assert.equal(normalizePreviewSubdirectory('/'), '/');
	assert.equal(
		normalizePreviewSubdirectory('/packages/app'),
		'/packages/app'
	);
	assert.equal(
		normalizePreviewSubdirectory('/packages/app/'),
		'/packages/app/'
	);
	assert.equal(
		normalizePreviewSubdirectory('packages/app//'),
		'packages/app/'
	);

	assert.equal(
		subdirectoryChangePreviewSummary('packages/app'),
		'Saving updates the subdirectory to packages/app. It takes effect on the next deploy.'
	);
	assert.equal(
		subdirectoryChangePreviewSummary('  packages/app/  '),
		'Saving updates the subdirectory to packages/app. It takes effect on the next deploy.'
	);
	assert.equal(
		subdirectoryChangePreviewSummary(''),
		'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.'
	);
	assert.equal(
		subdirectoryChangePreviewSummary('   '),
		'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.'
	);
});

test('syncBranchChangePreview handles subdirectory-only changes, normalization, both changed, and reverting', () => {
	const {
		input,
		subdirectoryInput,
		preview,
		summary,
		warnings,
		subdirectoryWarnings,
		saveButton,
	} = fieldFixture({
		value: 'main',
		savedBranch: 'main',
		subdirectoryValue: 'packages/old',
		savedSubdirectory: 'packages/old',
		deployedCommit: 'a1b2c3d',
	});

	// Whitespace and single trailing slash normalize to the stored subdirectory -> hidden.
	subdirectoryInput.value = '  packages/old/  ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, true);
	assert.equal(summary.textContent, '');
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.deepEqual(
		subdirectoryWarnings.map((w) => w.hidden),
		[true]
	);
	assert.equal(saveButton.getAttribute('hx-request'), '{"timeout":30000}');

	// Leading slash or double trailing slash never falsely matches the stored subdirectory.
	subdirectoryInput.value = '/packages/old';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving updates the subdirectory to /packages/old. It takes effect on the next deploy.'
	);
	subdirectoryInput.value = 'packages/old//';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);

	// Subdirectory-only change: shows next-deploy copy and subdirectory warning, keeps quick-save button state.
	subdirectoryInput.value = '  packages/new/  ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.'
	);
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.deepEqual(
		subdirectoryWarnings.map((w) => w.hidden),
		[false]
	);
	assert.equal(saveButton.getAttribute('hx-request'), '{"timeout":30000}');
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-message'),
		'Saving package settings. This can take a few seconds.'
	);

	// Clearing subdirectory previews returning to repository root.
	subdirectoryInput.value = '   ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.'
	);
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.deepEqual(
		subdirectoryWarnings.map((w) => w.hidden),
		[false]
	);
	assert.equal(saveButton.getAttribute('hx-request'), '{"timeout":30000}');

	// Both branch and subdirectory changed: installs immediately, drops 30s timeout, hides duplicate subdirectory warning.
	input.value = 'develop';
	subdirectoryInput.value = 'packages/new';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving installs the develop branch now, replacing main @ a1b2c3d.'
	);
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[false, false]
	);
	assert.deepEqual(
		subdirectoryWarnings.map((w) => w.hidden),
		[true]
	);
	assert.equal(saveButton.getAttribute('hx-request'), null);
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving and installing…'
	);

	// Reverting branch back to saved while subdirectory remains changed transitions back to next-deploy preview.
	input.value = 'main';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.'
	);
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.deepEqual(
		subdirectoryWarnings.map((w) => w.hidden),
		[false]
	);
	assert.equal(saveButton.getAttribute('hx-request'), '{"timeout":30000}');
	assert.equal(
		saveButton.getAttribute('data-ran-booster-busy-label'),
		'Saving…'
	);

	// Reverting subdirectory back to stored value hides the preview.
	subdirectoryInput.value = 'packages/old';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, true);
	assert.equal(summary.textContent, '');
	assert.deepEqual(
		warnings.map((w) => w.hidden),
		[true, true]
	);
	assert.deepEqual(
		subdirectoryWarnings.map((w) => w.hidden),
		[true]
	);

	// HTML-like subdirectory values are written verbatim to textContent, never HTML.
	subdirectoryInput.value = '<img src=x>';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving updates the subdirectory to <img src=x>. It takes effect on the next deploy.'
	);
});

test('syncBranchChangePreview treats bare slash differently from empty root and stays honest under blocked states', () => {
	const rootFixture = fieldFixture({
		value: 'main',
		savedBranch: 'main',
		subdirectoryValue: '   ',
		savedSubdirectory: '',
	});
	syncBranchChangePreview(rootFixture.input);
	assert.equal(rootFixture.preview.hidden, true);

	rootFixture.subdirectoryInput.value = '/';
	syncBranchChangePreview(rootFixture.input);
	assert.equal(rootFixture.preview.hidden, false);
	assert.equal(
		rootFixture.summary.textContent,
		'Saving updates the subdirectory to /. It takes effect on the next deploy.'
	);

	// Subdirectory-only edit is still saved (not refused) under Disabled, paused, or working copy.
	for (const blockedOverrides of [
		{ policyValue: 'disabled' },
		{ paused: true },
		{ workingCopy: true },
	]) {
		const fixture = fieldFixture({
			value: 'main',
			savedBranch: 'main',
			subdirectoryValue: 'packages/new',
			savedSubdirectory: '',
			...blockedOverrides,
		});
		syncBranchChangePreview(fixture.input);
		assert.equal(fixture.preview.hidden, false);
		assert.equal(
			fixture.summary.textContent,
			'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.'
		);
		assert.deepEqual(
			fixture.warnings.map((w) => w.hidden),
			[true, true]
		);
		assert.deepEqual(
			fixture.subdirectoryWarnings.map((w) => w.hidden),
			[false]
		);
		assert.equal(
			fixture.saveButton.getAttribute('hx-request'),
			'{"timeout":30000}'
		);

		// Adding a branch change while blocked switches to blocked copy and hides all warnings.
		fixture.input.value = 'develop';
		syncBranchChangePreview(fixture.input);
		assert.doesNotMatch(fixture.summary.textContent, /Saving installs/);
		assert.doesNotMatch(fixture.summary.textContent, /Saving updates/);
		assert.deepEqual(
			fixture.warnings.map((w) => w.hidden),
			[true, true]
		);
		assert.deepEqual(
			fixture.subdirectoryWarnings.map((w) => w.hidden),
			[true]
		);
		assert.equal(
			fixture.saveButton.getAttribute('hx-request'),
			'{"timeout":30000}'
		);
	}
});

test('syncBranchChangePreview opens a collapsed Branch deployment settings disclosure on change', () => {
	// Mounted CollapsibleCard disclosure (role="button" aria-expanded="false").
	let clicked = 0;
	const trigger = {
		getAttribute: (name) => (name === 'aria-expanded' ? 'false' : null),
		click: () => {
			clicked += 1;
		},
	};
	const mountedHost = {
		querySelector: (selector) =>
			selector === '[role="button"]' ? trigger : null,
	};
	const mountedFixture = fieldFixture({
		value: 'main',
		savedBranch: 'main',
	});
	const baseClosest = mountedFixture.input.closest;
	mountedFixture.input.closest = (selector) =>
		selector ===
		'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			? mountedHost
			: baseClosest(selector);

	syncBranchChangePreview(mountedFixture.input);
	assert.equal(clicked, 0, 'Unchanged fields keep the disclosure closed.');

	mountedFixture.input.value = 'develop';
	syncBranchChangePreview(mountedFixture.input);
	assert.equal(
		clicked,
		1,
		'Editing the branch opens the mounted CollapsibleCard disclosure.'
	);

	// Fallback native <details> disclosure before mount.
	const details = { open: false };
	const fallbackHost = {
		querySelector: (selector) =>
			selector === ':scope > details:not([open])' && !details.open
				? details
				: null,
	};
	const fallbackFixture = fieldFixture({
		value: 'main',
		savedBranch: 'main',
		subdirectoryValue: '',
		savedSubdirectory: '',
	});
	const fallbackClosest = fallbackFixture.input.closest;
	fallbackFixture.input.closest = (selector) =>
		selector ===
		'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			? fallbackHost
			: fallbackClosest(selector);

	fallbackFixture.subdirectoryInput.value = 'packages/sub';
	syncBranchChangePreview(fallbackFixture.input);
	assert.equal(
		details.open,
		true,
		'Editing the subdirectory opens the native fallback disclosure.'
	);
});

test('ran-booster-packages.js opens Branch deployment settings on input changes and invalid events', () => {
	const packagesSource = fs.readFileSync(
		new URL('../../assets/ran-booster-packages.js', import.meta.url),
		'utf8'
	);
	assert.match(
		packagesSource,
		/function revealBranchSettingsDisclosure\(element\)/
	);
	assert.match(
		packagesSource,
		/document\.addEventListener\(\s*'invalid',\s*\(event\)\s*=>\s*\{\s*revealBranchSettingsDisclosure\(event\.target\);\s*\},\s*true\s*\)/
	);
	assert.match(
		packagesSource,
		/\[data-ran-booster-ui-disclosure="package-branch-settings"\]/
	);
});
