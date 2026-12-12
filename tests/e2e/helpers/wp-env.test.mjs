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
	isHarnessOwnedSite,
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

test('isHarnessOwnedSite returns true only for self-bootstrapped harness-owned state', () => {
	assert.equal(
		isHarnessOwnedSite({ mode: 'self-bootstrap', harnessOwned: true }),
		true
	);
	assert.equal(isHarnessOwnedSite({ mode: 'self-bootstrap' }), true);
	assert.equal(
		isHarnessOwnedSite({ mode: 'self-bootstrap', harnessOwned: false }),
		false
	);
	assert.equal(isHarnessOwnedSite({ mode: 'existing' }), false);
	assert.equal(isHarnessOwnedSite({}), false);
	assert.equal(isHarnessOwnedSite(null), false);
});

test('resolveScratchParentDir prefers a private 0700 home directory outside tmpdir and VCS roots and falls back when socket path is too long or inside .git', () => {
	const testBase =
		process.platform === 'darwin' && os.tmpdir().length > 40
			? '/tmp'
			: os.tmpdir();
	const tmpDir = fs.realpathSync.native(
		fs.mkdtempSync(path.join(testBase, 'ran-e2e-s-'))
	);
	const fakeHome = path.join(tmpDir, 'u');
	const fakeTmp = path.join(tmpDir, 'tmp');
	const gitHome = path.join(tmpDir, 'git-home');
	const longHome = path.join(tmpDir, 'a'.repeat(70));
	const explicitRoot = path.join(tmpDir, 'explicit');

	fs.mkdirSync(fakeHome, { recursive: true, mode: 0o755 });
	fs.chmodSync(fakeHome, 0o755);
	fs.mkdirSync(fakeTmp, { recursive: true, mode: 0o755 });
	fs.mkdirSync(path.join(gitHome, '.git'), { recursive: true });
	fs.mkdirSync(longHome, { recursive: true, mode: 0o755 });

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

		// Re-running against an already-created 0700 directory succeeds idempotently.
		const chosenAgain = resolveScratchParentDir({
			homeDir: fakeHome,
			tmpDir: fakeTmp,
			explicitRoot: '',
			platform: 'linux',
		});
		assert.equal(chosenAgain, chosen);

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

		// Honors explicit RAN_E2E_SCRATCH_ROOT / RAN_E2E_SCRATCH_DIR override when valid.
		const explicitChosen = resolveScratchParentDir({
			homeDir: longHome,
			tmpDir: fakeTmp,
			explicitRoot,
			platform: 'linux',
		});
		assert.equal(explicitChosen, fs.realpathSync.native(explicitRoot));
		assert.equal(fs.statSync(explicitChosen).mode % 0o1000, 0o700);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});

test('resolveScratchParentDir rejects symlinks, non-directories, unsafe permissions, and long socket paths on both default and explicit override paths without mutating targets', () => {
	const testBase =
		process.platform === 'darwin' && os.tmpdir().length > 40
			? '/tmp'
			: os.tmpdir();
	const tmpDir = fs.realpathSync.native(
		fs.mkdtempSync(path.join(testBase, 'ran-e2e-s-'))
	);
	const fakeTmp = path.join(tmpDir, 'tmp');
	fs.mkdirSync(fakeTmp, { recursive: true, mode: 0o755 });

	try {
		// 1. Default ~/.ran-e2e is a symlink -> rejected before chmod; target mode untouched.
		const symlinkTarget = path.join(tmpDir, 'target');
		fs.mkdirSync(symlinkTarget, { mode: 0o755 });
		fs.chmodSync(symlinkTarget, 0o755);

		const homeWithSymlinkScratch = path.join(tmpDir, 'h1');
		fs.mkdirSync(homeWithSymlinkScratch, { mode: 0o755 });
		fs.chmodSync(homeWithSymlinkScratch, 0o755);
		fs.symlinkSync(
			symlinkTarget,
			path.join(homeWithSymlinkScratch, '.ran-e2e')
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: homeWithSymlinkScratch,
					tmpDir: fakeTmp,
					explicitRoot: '',
					platform: 'linux',
				}),
			/symlinked/i
		);
		assert.equal(fs.statSync(symlinkTarget).mode % 0o1000, 0o755);

		// 2. Default ~/.ran-e2e is a regular file -> rejected.
		const homeWithFileScratch = path.join(tmpDir, 'h2');
		fs.mkdirSync(homeWithFileScratch, { mode: 0o755 });
		fs.chmodSync(homeWithFileScratch, 0o755);
		fs.writeFileSync(
			path.join(homeWithFileScratch, '.ran-e2e'),
			'not-a-dir',
			'utf8'
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: homeWithFileScratch,
					tmpDir: fakeTmp,
					explicitRoot: '',
					platform: 'linux',
				}),
			/non-directory/i
		);

		// 3. Default ~/.ran-e2e exists with unsafe 0755 permissions -> rejected before chmod.
		const homeWithUnsafeScratch = path.join(tmpDir, 'h3');
		const unsafeDefaultScratch = path.join(
			homeWithUnsafeScratch,
			'.ran-e2e'
		);
		fs.mkdirSync(homeWithUnsafeScratch, { mode: 0o755 });
		fs.chmodSync(homeWithUnsafeScratch, 0o755);
		fs.mkdirSync(unsafeDefaultScratch, { mode: 0o755 });
		fs.chmodSync(unsafeDefaultScratch, 0o755);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: homeWithUnsafeScratch,
					tmpDir: fakeTmp,
					explicitRoot: '',
					platform: 'linux',
				}),
			/unsafe permissions/i
		);
		assert.equal(fs.statSync(unsafeDefaultScratch).mode % 0o1000, 0o755);

		// 4. Default home directory is group/world-writable -> rejected before creating ~/.ran-e2e.
		const writableHome = path.join(tmpDir, 'h4');
		fs.mkdirSync(writableHome, { mode: 0o777 });
		fs.chmodSync(writableHome, 0o777);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: writableHome,
					tmpDir: fakeTmp,
					explicitRoot: '',
					platform: 'linux',
				}),
			/unsafe group\/world-writable parent/i
		);
		assert.equal(fs.existsSync(path.join(writableHome, '.ran-e2e')), false);

		// 5. Explicit override is a symlink -> rejected before chmod; target mode untouched.
		const explicitSymlink = path.join(tmpDir, 'exp-link');
		fs.symlinkSync(symlinkTarget, explicitSymlink);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: explicitSymlink,
					platform: 'linux',
				}),
			/symlinked/i
		);
		assert.equal(fs.statSync(symlinkTarget).mode % 0o1000, 0o755);

		// 6. Explicit override has a symlinked parent -> rejected.
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: path.join(explicitSymlink, 'child'),
					platform: 'linux',
				}),
			/symlinked/i
		);

		// 7. Explicit override is a regular file -> rejected.
		const explicitFile = path.join(tmpDir, 'exp-file');
		fs.writeFileSync(explicitFile, 'file', 'utf8');
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: explicitFile,
					platform: 'linux',
				}),
			/non-directory/i
		);

		// 8. Explicit override exists with unsafe permissions -> rejected before chmod.
		const unsafeExplicit = path.join(tmpDir, 'exp-755');
		fs.mkdirSync(unsafeExplicit, { mode: 0o755 });
		fs.chmodSync(unsafeExplicit, 0o755);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: unsafeExplicit,
					platform: 'linux',
				}),
			/unsafe permissions/i
		);
		assert.equal(fs.statSync(unsafeExplicit).mode % 0o1000, 0o755);

		// 9. Explicit override has unsafe group/world-writable parent -> rejected before mkdir.
		const unsafeParent = path.join(tmpDir, 'exp-777-parent');
		fs.mkdirSync(unsafeParent, { mode: 0o777 });
		fs.chmodSync(unsafeParent, 0o777);
		const underUnsafeParent = path.join(unsafeParent, 'scratch');
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: underUnsafeParent,
					platform: 'linux',
				}),
			/unsafe group\/world-writable parent/i
		);
		assert.equal(fs.existsSync(underUnsafeParent), false);

		// 10. Explicit override exceeds Unix socket length ceiling -> rejected before mkdir.
		const longExplicit = path.join(tmpDir, 'x'.repeat(70));
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: longExplicit,
					platform: 'linux',
				}),
			/Unix socket path length/i
		);
		assert.equal(fs.existsSync(longExplicit), false);

		// 11. Explicit override inside tmpDir or VCS tree -> rejected.
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: path.join(fakeTmp, 'nested'),
					platform: 'linux',
				}),
			/temporary directory/i
		);
		const gitRoot = path.join(tmpDir, 'repo');
		fs.mkdirSync(path.join(gitRoot, '.git'), { recursive: true });
		fs.chmodSync(gitRoot, 0o755);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: path.join(gitRoot, 'scratch'),
					platform: 'linux',
				}),
			/VCS working tree/i
		);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});
