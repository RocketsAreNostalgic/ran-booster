import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const read = (name) =>
	fs.readFileSync(new URL(`../../assets/${name}`, import.meta.url), 'utf8');

// A script-made notice is the static Notice: it comes from
// ranBoosterNotice.create, never from hand-set classes, and nothing asks the
// retired React mount to redraw it.
const handBuilt =
	/'notice (?:notice-|inline)[^']*'|data-ran-booster-ui-notice(?:-intent)?[=',]|setAttribute\(\s*'data-ran-booster-ui-notice(?:-intent|-scope|-content)?'/;

test('portability scripts never hand-build notice markup', () => {
	const source = read('ran-booster-portability.js');
	assert.doesNotMatch(source, handBuilt);
	assert.doesNotMatch(source, /ui-notice-update/);
});

test('release management creates inline error notices via ranBoosterNotice without hand-built notice markup', () => {
	const source = read('ran-booster-release-management.js');
	assert.match(source, /window\.ranBoosterNotice\.create\('error'/);
	assert.doesNotMatch(source, handBuilt);
	assert.doesNotMatch(source, /ui-notice-update/);
	for (const name of [
		'ran-booster-release-management-shared.js',
		'ran-booster-release-management-create.js',
	]) {
		const splitSource = read(name);
		assert.doesNotMatch(splitSource, handBuilt);
		assert.doesNotMatch(splitSource, /ui-notice-update/);
	}
});

test('the lookup error notice is created as a static Notice', () => {
	const source = read('ran-booster-repository-picker.js');
	assert.match(
		source,
		/window\.ranBoosterNotice\.create\('error', \{\s*className: 'ran-booster-repository-lookup__error-notice',\s*\}\)/
	);
	assert.doesNotMatch(source, handBuilt);
	assert.doesNotMatch(source, /ui-notice-update/);
});

test('every script that builds a notice loads the notice helper first', () => {
	const booster = fs.readFileSync(
		new URL('../../RAN/Booster.php', import.meta.url),
		'utf8'
	);
	const picker = booster.match(
		/'assets\/ran-booster-repository-picker\.js',\s*array\(([^)]*)\)/
	);
	assert.ok(picker && picker[1].includes("'ran-booster-notice'"));
});
