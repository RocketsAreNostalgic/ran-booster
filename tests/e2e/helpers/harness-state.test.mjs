/**
 * Focused unit checks for harness-state teardown custody verification,
 * leak-safe blank-secret assertions, and isolated rollback execution.
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {
	assertSecretInputEmpty,
	restoreVerifiedWpConfigBackup,
	runTeardownSteps,
} from './harness-state.mjs';

const DISPOSABLE_MARKER = '.ran-booster-disposable-test-site';
const DISPOSABLE_MARKER_CONTENT = 'RAN Booster disposable test site';

function createFixtureSite() {
	const root = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-harness-state-')
	);
	const scratchDir = path.join(root, 'scratch');
	const wpPath = path.join(scratchDir, 'wordpress');
	fs.mkdirSync(wpPath, { recursive: true });
	const markerPath = path.join(wpPath, DISPOSABLE_MARKER);
	const wpConfigPath = path.join(wpPath, 'wp-config.php');
	const wpConfigBackup = path.join(scratchDir, 'j05-wp-config.backup.php');
	fs.writeFileSync(markerPath, `${DISPOSABLE_MARKER_CONTENT}\n`, 'utf8');
	fs.writeFileSync(wpConfigPath, '/* mutated wp-config fixture */\n', 'utf8');
	fs.writeFileSync(
		wpConfigBackup,
		'/* original wp-config fixture */\n',
		'utf8'
	);

	return {
		root,
		scratchDir,
		wpPath,
		markerPath,
		wpConfigPath,
		wpConfigBackup,
		cleanup() {
			fs.rmSync(root, { recursive: true, force: true });
		},
	};
}

test('restoreVerifiedWpConfigBackup restores wp-config.php and removes backup inside a verified disposable scratch site', () => {
	const fixture = createFixtureSite();
	try {
		restoreVerifiedWpConfigBackup({
			wpPath: fixture.wpPath,
			wpConfigPath: fixture.wpConfigPath,
			wpConfigBackup: fixture.wpConfigBackup,
			scratchDir: fixture.scratchDir,
		});

		assert.equal(
			fs.readFileSync(fixture.wpConfigPath, 'utf8'),
			'/* original wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(fixture.wpConfigBackup), false);
	} finally {
		fixture.cleanup();
	}
});

test('restoreVerifiedWpConfigBackup rejects missing, symlinked, or invalid disposable-site marker before writing', () => {
	// 1. Missing marker.
	const missingFixture = createFixtureSite();
	try {
		fs.unlinkSync(missingFixture.markerPath);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: missingFixture.wpPath,
					wpConfigPath: missingFixture.wpConfigPath,
					wpConfigBackup: missingFixture.wpConfigBackup,
					scratchDir: missingFixture.scratchDir,
				}),
			/disposable-site marker/i
		);
		assert.equal(
			fs.readFileSync(missingFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(missingFixture.wpConfigBackup), true);
	} finally {
		missingFixture.cleanup();
	}

	// 2. Symlinked marker pointing to a valid marker file elsewhere.
	const symlinkMarkerFixture = createFixtureSite();
	try {
		const outsideMarker = path.join(
			symlinkMarkerFixture.root,
			'outside-marker'
		);
		fs.writeFileSync(
			outsideMarker,
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);
		fs.unlinkSync(symlinkMarkerFixture.markerPath);
		fs.symlinkSync(outsideMarker, symlinkMarkerFixture.markerPath);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: symlinkMarkerFixture.wpPath,
					wpConfigPath: symlinkMarkerFixture.wpConfigPath,
					wpConfigBackup: symlinkMarkerFixture.wpConfigBackup,
					scratchDir: symlinkMarkerFixture.scratchDir,
				}),
			/disposable-site marker/i
		);
		assert.equal(
			fs.readFileSync(symlinkMarkerFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		symlinkMarkerFixture.cleanup();
	}

	// 3. Wrong marker content.
	const badContentFixture = createFixtureSite();
	try {
		fs.writeFileSync(
			badContentFixture.markerPath,
			'not disposable',
			'utf8'
		);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: badContentFixture.wpPath,
					wpConfigPath: badContentFixture.wpConfigPath,
					wpConfigBackup: badContentFixture.wpConfigBackup,
					scratchDir: badContentFixture.scratchDir,
				}),
			/disposable-site marker content is invalid/i
		);
		assert.equal(
			fs.readFileSync(badContentFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		badContentFixture.cleanup();
	}
});

test('restoreVerifiedWpConfigBackup rejects symlinked, non-regular, or escaped wp-config.php, site root, and backup paths before writing', () => {
	// 1. Symlinked wp-config.php pointing outside scratchDir.
	const symlinkTargetFixture = createFixtureSite();
	try {
		const victimFile = path.join(symlinkTargetFixture.root, 'victim.php');
		fs.writeFileSync(victimFile, '/* untouched victim */\n', 'utf8');
		fs.unlinkSync(symlinkTargetFixture.wpConfigPath);
		fs.symlinkSync(victimFile, symlinkTargetFixture.wpConfigPath);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: symlinkTargetFixture.wpPath,
					wpConfigPath: symlinkTargetFixture.wpConfigPath,
					wpConfigBackup: symlinkTargetFixture.wpConfigBackup,
					scratchDir: symlinkTargetFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(
			fs.readFileSync(victimFile, 'utf8'),
			'/* untouched victim */\n'
		);
		assert.equal(fs.existsSync(symlinkTargetFixture.wpConfigBackup), true);
	} finally {
		symlinkTargetFixture.cleanup();
	}

	// 2. Dangling symlink at wp-config.php.
	const danglingFixture = createFixtureSite();
	try {
		const nonExistentVictim = path.join(
			danglingFixture.root,
			'would-be-created.php'
		);
		fs.unlinkSync(danglingFixture.wpConfigPath);
		fs.symlinkSync(nonExistentVictim, danglingFixture.wpConfigPath);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: danglingFixture.wpPath,
					wpConfigPath: danglingFixture.wpConfigPath,
					wpConfigBackup: danglingFixture.wpConfigBackup,
					scratchDir: danglingFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(fs.existsSync(nonExistentVictim), false);
	} finally {
		danglingFixture.cleanup();
	}

	// 3. Escaped wpConfigPath outside verified siteRoot / scratchDir.
	const escapedFixture = createFixtureSite();
	try {
		const outsideSite = path.join(escapedFixture.root, 'outside-site');
		fs.mkdirSync(outsideSite, { recursive: true });
		const outsideConfig = path.join(outsideSite, 'wp-config.php');
		fs.writeFileSync(outsideConfig, '/* outside config */\n', 'utf8');

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: escapedFixture.wpPath,
					wpConfigPath: outsideConfig,
					wpConfigBackup: escapedFixture.wpConfigBackup,
					scratchDir: escapedFixture.scratchDir,
				}),
			/descend from verified root|outside verified site root/i
		);
		assert.equal(
			fs.readFileSync(outsideConfig, 'utf8'),
			'/* outside config */\n'
		);

		// Also reject when wpPath itself points outside scratchDir (even with a marker).
		fs.writeFileSync(
			path.join(outsideSite, DISPOSABLE_MARKER),
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: outsideSite,
					wpConfigPath: outsideConfig,
					wpConfigBackup: escapedFixture.wpConfigBackup,
					scratchDir: escapedFixture.scratchDir,
				}),
			/descend from verified root|escapes verified scratch directory/i
		);
		assert.equal(
			fs.readFileSync(outsideConfig, 'utf8'),
			'/* outside config */\n'
		);
	} finally {
		escapedFixture.cleanup();
	}

	// 4. Symlinked site root inside scratchDir.
	const symlinkSiteFixture = createFixtureSite();
	try {
		const linkWpPath = path.join(
			symlinkSiteFixture.scratchDir,
			'wp-symlink'
		);
		fs.symlinkSync(symlinkSiteFixture.wpPath, linkWpPath);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: linkWpPath,
					wpConfigPath: path.join(linkWpPath, 'wp-config.php'),
					wpConfigBackup: symlinkSiteFixture.wpConfigBackup,
					scratchDir: symlinkSiteFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(
			fs.readFileSync(symlinkSiteFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		symlinkSiteFixture.cleanup();
	}

	// 5. Symlinked backup file and non-wp-config.php target filename.
	const backupFixture = createFixtureSite();
	try {
		const outsidePayload = path.join(backupFixture.root, 'outside.php');
		fs.writeFileSync(outsidePayload, '/* untrusted backup */\n', 'utf8');
		fs.unlinkSync(backupFixture.wpConfigBackup);
		fs.symlinkSync(outsidePayload, backupFixture.wpConfigBackup);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: backupFixture.wpPath,
					wpConfigPath: backupFixture.wpConfigPath,
					wpConfigBackup: backupFixture.wpConfigBackup,
					scratchDir: backupFixture.scratchDir,
				}),
			/backup file/i
		);
		assert.equal(
			fs.readFileSync(backupFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: backupFixture.wpPath,
					wpConfigPath: path.join(backupFixture.wpPath, 'other.php'),
					wpConfigBackup: backupFixture.wpConfigBackup,
					scratchDir: backupFixture.scratchDir,
				}),
			/target filename must be wp-config\.php/i
		);
	} finally {
		backupFixture.cleanup();
	}
});

test('assertSecretInputEmpty passes on empty inputs and rejects prefilled inputs without printing the token', async () => {
	class FakeInputElement {
		constructor(value) {
			this.value = value;
			this.ownerDocument = {
				defaultView: {
					HTMLInputElement: FakeInputElement,
				},
			};
		}
	}

	const makeStubLocator = (value) => {
		const element = new FakeInputElement(value);
		return {
			async waitFor() {},
			async evaluate(pageFunction) {
				return pageFunction(element);
			},
		};
	};

	await assert.doesNotReject(() =>
		assertSecretInputEmpty(makeStubLocator(''), { timeout: 100 })
	);

	const canaryToken = `${'github_pat_'}${'canary99'.repeat(4)}`;
	let caughtError = null;
	try {
		await assertSecretInputEmpty(makeStubLocator(canaryToken), {
			timeout: 150,
		});
	} catch (error) {
		caughtError = error;
	}

	assert.ok(
		caughtError instanceof Error,
		'Expected assertSecretInputEmpty to reject on prefilled secret input.'
	);
	const serializedError = `${caughtError.message}\n${caughtError.stack || ''}`;
	assert.equal(
		serializedError.includes(canaryToken),
		false,
		'Rejection error output must never contain the prefilled secret token.'
	);
	assert.match(serializedError, /Expected secret input to be empty/i);
});

test('runTeardownSteps executes independent steps even when an earlier step throws', () => {
	const executed = [];
	assert.throws(
		() =>
			runTeardownSteps([
				[
					'first-step',
					() => {
						executed.push('first');
						throw new Error('first failure');
					},
				],
				[
					'second-step',
					() => {
						executed.push('second');
						throw new Error('second failure');
					},
				],
			]),
		(error) => {
			assert.ok(error instanceof AggregateError);
			assert.equal(error.errors.length, 2);
			return true;
		}
	);
	assert.deepEqual(executed, ['first', 'second']);
});
