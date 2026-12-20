import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `${name} must exist.`);
	const end = source.indexOf('\n\t}\n', start);
	assert.notEqual(end, -1, `${name} must be complete.`);
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end + 3)});`
	)(...Object.values(dependencies));
}

const hasUnsafeControlChar = loadFunction('hasUnsafeControlChar');
const isValidRepositorySubmitFormat = loadFunction(
	'isValidRepositorySubmitFormat',
	{ hasUnsafeControlChar }
);
const isValidBranchName = loadFunction('isValidBranchName', {
	hasUnsafeControlChar,
});
const isValidSubdirectory = loadFunction('isValidSubdirectory', {
	hasUnsafeControlChar,
});

test('isValidRepositorySubmitFormat accepts opaque provider locators and rejects empty, overlong, or control-char inputs', () => {
	for (const valid of [
		'owner/demo',
		'group/subgroup/demo',
		'opaque-provider-id:42',
		'a'.repeat(512),
	]) {
		assert.equal(isValidRepositorySubmitFormat(valid), true, valid);
	}
	for (const invalid of [
		'',
		'   ',
		'owner/repo\n',
		'owner/repo\x00',
		'owner/repo\x7f',
		'a'.repeat(513),
	]) {
		assert.equal(isValidRepositorySubmitFormat(invalid), false, invalid);
	}
});

test('isValidBranchName enforces git ref syntax and rejects traversal, lock, and control-char names', () => {
	for (const valid of ['', '   ', 'main', 'release/v1.0', 'feature/a_b-1']) {
		assert.equal(isValidBranchName(valid), true, valid);
	}
	for (const invalid of [
		'@',
		'-leading-dash',
		'/leading-slash',
		'trailing-slash/',
		'trailing-dot.',
		'bad..branch',
		'ref@{0}',
		'double//slash',
		'dir/.hidden',
		'branch.lock',
		'bad branch',
		'bad~1',
		'bad\nbranch',
		'a'.repeat(256),
	]) {
		assert.equal(isValidBranchName(invalid), false, invalid);
	}
});

test('isValidSubdirectory rejects absolute paths, Windows drives, backslashes, and raw or encoded traversal segments', () => {
	for (const valid of ['', '   ', 'packages/plugin', 'packages/plugin/']) {
		assert.equal(isValidSubdirectory(valid), true, valid);
	}
	for (const invalid of [
		'/',
		'/packages/plugin',
		'packages\\plugin',
		'C:packages/plugin',
		'../escape',
		'packages/../escape',
		'packages/./plugin',
		'packages//plugin',
		'packages/%2e%2e/escape',
		'packages/%252e%252e/escape',
		'packages/sub\n',
		'a'.repeat(256),
	]) {
		assert.equal(isValidSubdirectory(invalid), false, invalid);
	}
});
