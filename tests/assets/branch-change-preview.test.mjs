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

const branchChangePreviewSummary = loadFunction('branchChangePreviewSummary', {
	__,
	sprintf,
});
const syncBranchChangePreview = loadFunction('syncBranchChangePreview', {
	branchChangePreviewSummary,
});

function fieldFixture({
	value = 'main',
	savedBranch = 'main',
	deployedCommit = 'a1b2c3d',
} = {}) {
	const summary = { textContent: '' };
	const preview = {
		hidden: true,
		attributes: {
			'data-ran-booster-saved-branch': savedBranch,
			'data-ran-booster-deployed-commit': deployedCommit,
		},
		getAttribute(name) {
			return this.attributes[name] ?? null;
		},
		querySelector(selector) {
			return selector === '[data-ran-booster-branch-change-summary]'
				? summary
				: null;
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
		parentElement: container,
		closest(selector) {
			return selector.includes('.ran-booster-settings-field')
				? container
				: null;
		},
	};
	return { input, preview, summary };
}

test('branchChangePreviewSummary formats exact copy with and without recorded commit', () => {
	assert.equal(
		branchChangePreviewSummary('develop', 'main', 'a1b2c3d'),
		'Saving installs the develop branch now, replacing main @ a1b2c3d.'
	);
	assert.equal(
		branchChangePreviewSummary('develop', 'main', ''),
		'Saving installs the develop branch now, replacing main.'
	);
	assert.equal(
		branchChangePreviewSummary('', 'main', 'a1b2c3d'),
		"Saving installs the repository's default branch now, replacing main @ a1b2c3d."
	);
	assert.equal(
		branchChangePreviewSummary('', 'main', ''),
		"Saving installs the repository's default branch now, replacing main."
	);
});

test('syncBranchChangePreview toggles visibility and updates summary via textContent', () => {
	const { input, preview, summary } = fieldFixture({
		value: 'main',
		savedBranch: 'main',
		deployedCommit: 'a1b2c3d',
	});

	syncBranchChangePreview(input);
	assert.equal(preview.hidden, true);
	assert.equal(summary.textContent, '');

	input.value = ' develop ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		'Saving installs the develop branch now, replacing main @ a1b2c3d.'
	);

	// Clearing the branch field previews the repository default branch.
	input.value = '   ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, false);
	assert.equal(
		summary.textContent,
		"Saving installs the repository's default branch now, replacing main @ a1b2c3d."
	);

	// Restoring the saved branch hides the preview again.
	input.value = ' main ';
	syncBranchChangePreview(input);
	assert.equal(preview.hidden, true);
	assert.equal(summary.textContent, '');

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
