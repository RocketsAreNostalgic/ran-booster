/**
 * Focused unit checks for E2E runtime state-file path safety, atomic writes,
 * and fail-closed Playwright config loading before outputDir cleanup.
 */

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {
	assertSafeStateFilePath,
	DEFAULT_ARTIFACTS_DIR,
	REPO_ROOT,
	resolveScratchParentDir,
	writeJsonAtomic,
} from './wp-env.mjs';

test('rejects state file paths inside or equal to Playwright outputDir directly, via ..prefix names, via symlink, and across case', () => {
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
					path.join(outputDir, '..private', 'state.json'),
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

		// Existing outputDir with different casing (case-insensitive filesystems).
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(tmpDir, 'TEST-RESULTS', 'state.json'),
					outputDir,
					{ caseInsensitive: true }
				),
			/Playwright output directory/i
		);

		// Non-existent outputDir with different casing (case-insensitive filesystems).
		const missingOutputDir = path.join(tmpDir, 'future-results');
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(tmpDir, 'FUTURE-RESULTS', 'state.json'),
					missingOutputDir,
					{ caseInsensitive: true }
				),
			/Playwright output directory/i
		);

		if (process.platform === 'darwin' || process.platform === 'win32') {
			assert.throws(
				() =>
					assertSafeStateFilePath(
						path.join(tmpDir, 'TEST-RESULTS', 'state.json'),
						outputDir
					),
				/Playwright output directory/i
			);
			assert.throws(
				() =>
					assertSafeStateFilePath(
						path.join(tmpDir, 'FUTURE-RESULTS', 'state.json'),
						missingOutputDir
					),
				/Playwright output directory/i
			);
		}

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

test('Playwright config fails closed before clearing outputDir when RAN_E2E_STATE_FILE overlaps outputDir or --output', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-pw-config-test-')
	);
	const artifactsDir = path.join(tmpDir, 'test-results');
	const cliOutputDir = path.join(tmpDir, 'cli-output');
	fs.mkdirSync(artifactsDir, { recursive: true });
	fs.mkdirSync(cliOutputDir, { recursive: true });

	const sentinelInArtifacts = path.join(artifactsDir, 'sentinel.json');
	const sentinelInCliOutput = path.join(cliOutputDir, 'sentinel.json');
	fs.writeFileSync(sentinelInArtifacts, '{"keep":true}', 'utf8');
	fs.writeFileSync(sentinelInCliOutput, '{"keep":true}', 'utf8');

	const playwrightCli = path.join(
		REPO_ROOT,
		'node_modules/@playwright/test/cli.js'
	);

	try {
		const envOverlap = spawnSync(
			process.execPath,
			[playwrightCli, 'test', '--list'],
			{
				cwd: REPO_ROOT,
				encoding: 'utf8',
				env: {
					...process.env,
					RAN_E2E_ARTIFACTS_DIR: artifactsDir,
					RAN_E2E_STATE_FILE: sentinelInArtifacts,
				},
			}
		);
		assert.notEqual(envOverlap.status, 0);
		assert.match(
			`${envOverlap.stdout}\n${envOverlap.stderr}`,
			/Playwright output directory/i
		);
		assert.equal(
			fs.readFileSync(sentinelInArtifacts, 'utf8'),
			'{"keep":true}'
		);

		const cliOverlap = spawnSync(
			process.execPath,
			[playwrightCli, 'test', '--list', '--output', cliOutputDir],
			{
				cwd: REPO_ROOT,
				encoding: 'utf8',
				env: {
					...process.env,
					RAN_E2E_ARTIFACTS_DIR: artifactsDir,
					RAN_E2E_STATE_FILE: sentinelInCliOutput,
				},
			}
		);
		assert.notEqual(cliOverlap.status, 0);
		assert.match(
			`${cliOverlap.stdout}\n${cliOverlap.stderr}`,
			/Playwright output directory/i
		);
		assert.equal(
			fs.readFileSync(sentinelInCliOutput, 'utf8'),
			'{"keep":true}'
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

test('resolveScratchParentDir prefers a private 0700 home directory outside tmpdir and VCS roots and falls back when socket path is too long or inside .git', () => {
	const testBase =
		process.platform === 'darwin' && os.tmpdir().length > 40
			? '/tmp'
			: os.tmpdir();
	const tmpDir = fs.mkdtempSync(path.join(testBase, 'ran-e2e-s-'));
	const fakeHome = path.join(tmpDir, 'u');
	const fakeTmp = path.join(tmpDir, 'tmp');
	const gitHome = path.join(tmpDir, 'git-home');
	const longHome = path.join(tmpDir, 'a'.repeat(70));
	const explicitRoot = path.join(tmpDir, 'explicit');

	fs.mkdirSync(fakeHome, { recursive: true });
	fs.mkdirSync(fakeTmp, { recursive: true });
	fs.mkdirSync(path.join(gitHome, '.git'), { recursive: true });
	fs.mkdirSync(longHome, { recursive: true });

	try {
		const chosen = resolveScratchParentDir({
			homeDir: fakeHome,
			tmpDir: fakeTmp,
			explicitRoot: '',
			platform: 'linux',
		});
		assert.equal(
			chosen,
			path.join(fs.realpathSync.native(fakeHome), '.ran-e2e')
		);
		assert.equal(fs.statSync(chosen).mode % 0o1000, 0o700);

		// Rejects a home directory inside a VCS repository.
		const vcsFallback = resolveScratchParentDir({
			homeDir: gitHome,
			tmpDir: fakeTmp,
			explicitRoot: '',
			platform: 'linux',
		});
		assert.equal(vcsFallback, fakeTmp);

		// Rejects a home directory whose MySQL Unix socket path would approach sun_path limits.
		const longFallback = resolveScratchParentDir({
			homeDir: longHome,
			tmpDir: fakeTmp,
			explicitRoot: '',
			platform: 'linux',
		});
		assert.equal(longFallback, fakeTmp);

		// Honors explicit RAN_E2E_SCRATCH_ROOT override.
		const explicitChosen = resolveScratchParentDir({
			homeDir: longHome,
			tmpDir: fakeTmp,
			explicitRoot,
			platform: 'linux',
		});
		assert.equal(explicitChosen, path.resolve(explicitRoot));
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});
