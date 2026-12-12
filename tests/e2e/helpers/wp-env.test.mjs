/**
 * Focused unit checks for E2E runtime state-file path safety and atomic writes.
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {
	assertSafeStateFilePath,
	DEFAULT_ARTIFACTS_DIR,
	REPO_ROOT,
	writeJsonAtomic,
} from './wp-env.mjs';

test('rejects state file paths inside or equal to Playwright outputDir directly and via symlink', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-state-test-')
	);
	const outputDir = path.join(tmpDir, 'test-results');
	fs.mkdirSync(outputDir, { recursive: true });

	try {
		assert.throws(
			() => assertSafeStateFilePath(outputDir, outputDir),
			/directory|Playwright output directory/i
		);
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(outputDir, 'runtime-state.json'),
					outputDir
				),
			/Playwright output directory/i
		);
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(
						REPO_ROOT,
						'test-results',
						'nested',
						'state.json'
					),
					outputDir
				),
			/Playwright output directory/i
		);

		const symlinkDir = path.join(tmpDir, 'link-to-output');
		fs.symlinkSync(outputDir, symlinkDir);
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(symlinkDir, 'state.json'),
					outputDir
				),
			/Playwright output directory/i
		);

		const directSymlink = path.join(tmpDir, 'state-symlink.json');
		fs.symlinkSync(path.join(tmpDir, 'real-state.json'), directSymlink);
		assert.throws(
			() => assertSafeStateFilePath(directSymlink, outputDir),
			/symlinked/i
		);

		assert.doesNotThrow(() =>
			assertSafeStateFilePath(
				path.join(tmpDir, 'safe-state.json'),
				DEFAULT_ARTIFACTS_DIR
			)
		);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});

test('writeJsonAtomic writes valid 0600 JSON, replaces atomically, and leaves zero stray .tmp files', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-atomic-test-')
	);
	const statePath = path.join(tmpDir, 'runtime-state.json');

	try {
		writeJsonAtomic(statePath, {
			step: 'pre-edit',
			existingRestore: { ok: true },
		});
		const firstStat = fs.statSync(statePath);
		assert.equal(firstStat.mode % 0o1000, 0o600);
		assert.deepEqual(JSON.parse(fs.readFileSync(statePath, 'utf8')), {
			step: 'pre-edit',
			existingRestore: { ok: true },
		});

		writeJsonAtomic(statePath, { step: 'final', ok: true });
		assert.deepEqual(JSON.parse(fs.readFileSync(statePath, 'utf8')), {
			step: 'final',
			ok: true,
		});

		// Unserializable payload must fail without disturbing existing JSON or leaving .tmp files.
		const circular = {};
		circular.self = circular;
		assert.throws(() => writeJsonAtomic(statePath, circular));
		assert.deepEqual(JSON.parse(fs.readFileSync(statePath, 'utf8')), {
			step: 'final',
			ok: true,
		});

		const remaining = fs.readdirSync(tmpDir);
		assert.deepEqual(remaining, ['runtime-state.json']);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});
