import assert from 'node:assert/strict';
import test from 'node:test';
import { loadFunction, readAsset, sprintf } from './helpers.mjs';

const source = readAsset('ran-booster-repository-picker.js');
const __ = (text) => text;
const branchChangePreviewSummary = loadFunction(
	source,
	'branchChangePreviewSummary',
	{ __, sprintf }
);
const normalizePreviewSubdirectory = loadFunction(
	source,
	'normalizePreviewSubdirectory'
);
const subdirectoryChangePreviewSummary = loadFunction(
	source,
	'subdirectoryChangePreviewSummary',
	{ __, sprintf, normalizePreviewSubdirectory }
);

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

test('normalizePreviewSubdirectory and subdirectoryChangePreviewSummary mirror PackageDirectory normalization', () => {
	for (const [input, expected] of [
		['', ''],
		['   ', ''],
		['packages/app', 'packages/app'],
		['  packages/app/  ', 'packages/app'],
		['/', '/'],
		['/packages/app', '/packages/app'],
		['/packages/app/', '/packages/app/'],
		['packages/app//', 'packages/app/'],
	]) {
		assert.equal(normalizePreviewSubdirectory(input), expected);
	}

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
