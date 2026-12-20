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
