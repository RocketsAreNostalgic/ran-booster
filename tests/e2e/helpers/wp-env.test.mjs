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

test('isHarnessOwnedSite returns true only for self-bootstrapped state with a fresh local database', () => {
	assert.equal(
		isHarnessOwnedSite({
			mode: 'self-bootstrap',
			harnessOwned: true,
			dbOwned: true,
		}),
		true
	);
	// Self-bootstrap attached to an externally supplied DB (RAN_E2E_DB_*) is NOT harness-owned.
	assert.equal(
		isHarnessOwnedSite({
			mode: 'self-bootstrap',
			harnessOwned: false,
			dbOwned: false,
		}),
		false
	);
	assert.equal(
		isHarnessOwnedSite({
			mode: 'self-bootstrap',
			harnessOwned: true,
			dbOwned: false,
		}),
		false
	);
	assert.equal(
		isHarnessOwnedSite({ mode: 'self-bootstrap', harnessOwned: true }),
		false
	);
	assert.equal(isHarnessOwnedSite({ mode: 'self-bootstrap' }), false);
	assert.equal(
		isHarnessOwnedSite({
			mode: 'existing',
			harnessOwned: true,
			dbOwned: true,
		}),
		false
	);
	assert.equal(isHarnessOwnedSite({ mode: 'existing' }), false);
	assert.equal(isHarnessOwnedSite({}), false);
	assert.equal(isHarnessOwnedSite(null), false);
});

function createSafeScratchTestDir() {
	const homeDir = os.homedir();
	if (!homeDir || !path.isAbsolute(homeDir)) {
		throw new Error(
			'Expected an absolute user home directory for scratch-path unit tests.'
		);
	}
	const dir = fs.realpathSync.native(
		fs.mkdtempSync(path.join(homeDir, '.ran-t-'))
	);
	fs.chmodSync(dir, 0o700);
	return dir;
}

test('resolveScratchParentDir prepares a private 0700 home directory outside tmpdir and VCS roots and fails early on invalid defaults instead of falling back to /tmp', () => {
	const tmpDir = createSafeScratchTestDir();
	const fakeHome = path.join(tmpDir, 'u');
	const fakeTmp = path.join(tmpDir, 'tmp');
	const homeInsideTmp = path.join(fakeTmp, 'u');
	const gitHome = path.join(tmpDir, 'git-home');
	const longHome = path.join(tmpDir, 'a'.repeat(70));
	const explicitRoot = path.join(tmpDir, 'explicit');

	fs.mkdirSync(fakeHome, { recursive: true, mode: 0o755 });
	fs.chmodSync(fakeHome, 0o755);
	fs.mkdirSync(fakeTmp, { recursive: true, mode: 0o755 });
	fs.chmodSync(fakeTmp, 0o755);
	fs.mkdirSync(homeInsideTmp, { recursive: true, mode: 0o755 });
	fs.chmodSync(homeInsideTmp, 0o755);
	fs.mkdirSync(path.join(gitHome, '.git'), { recursive: true });
	fs.chmodSync(gitHome, 0o755);
	fs.mkdirSync(longHome, { recursive: true, mode: 0o755 });
	fs.chmodSync(longHome, 0o755);

	try {
		const chosen = resolveScratchParentDir({
			homeDir: fakeHome,
			tmpDir: fakeTmp,
			explicitRoot: '',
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
		});
		assert.equal(chosenAgain, chosen);

		// Rejects missing or relative home directories early instead of falling back to /tmp.
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: '',
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/RAN_E2E_SCRATCH_ROOT/
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: 'relative/home',
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/RAN_E2E_SCRATCH_ROOT/
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: path.join(tmpDir, 'missing-home'),
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/does not exist.*RAN_E2E_SCRATCH_ROOT/i
		);

		// Rejects a home directory inside tmpDir early rather than silently falling back to tmpDir.
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: homeInsideTmp,
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/temporary directory.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(
			fs.existsSync(path.join(homeInsideTmp, '.ran-e2e')),
			false
		);

		// Rejects a home directory inside a VCS repository early rather than silently falling back to /tmp.
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: gitHome,
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/VCS working tree.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(fs.existsSync(path.join(gitHome, '.ran-e2e')), false);

		// Rejects a home directory whose MySQL Unix socket path reaches sun_path ceiling early.
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: longHome,
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/Unix socket path length.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(fs.existsSync(path.join(longHome, '.ran-e2e')), false);

		// Honors explicit RAN_E2E_SCRATCH_ROOT / RAN_E2E_SCRATCH_DIR override when valid.
		const explicitChosen = resolveScratchParentDir({
			homeDir: longHome,
			tmpDir: fakeTmp,
			explicitRoot,
		});
		assert.equal(explicitChosen, fs.realpathSync.native(explicitRoot));
		assert.equal(fs.statSync(explicitChosen).mode % 0o1000, 0o700);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});

test('resolveScratchParentDir rejects symlinks, non-directories, unsafe permissions, and long socket paths on both default and explicit override paths without mutating targets', () => {
	const tmpDir = createSafeScratchTestDir();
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
				}),
			/VCS working tree/i
		);

		// 12. Multi-byte UTF-8 socket path (<= 95 JS code units, >= 96 UTF-8 bytes) -> rejected before mkdir on both default and explicit paths.
		const baseExplicitSocketBytes =
			Buffer.byteLength(
				path.join(tmpDir, 'run-123456', 'mysql-data', 'mysql.sock'),
				'utf8'
			) + 1;
		const explicitRepeat = Math.max(
			1,
			Math.ceil((96 - baseExplicitSocketBytes) / 3)
		);
		const multibyteExplicit = path.join(
			tmpDir,
			'中'.repeat(explicitRepeat)
		);
		const explicitSocketSample = path.join(
			multibyteExplicit,
			'run-123456',
			'mysql-data',
			'mysql.sock'
		);
		assert.ok(
			explicitSocketSample.length < 96,
			`Expected UTF-16 length < 96, got ${explicitSocketSample.length}`
		);
		assert.ok(
			Buffer.byteLength(explicitSocketSample, 'utf8') >= 96,
			`Expected UTF-8 byte length >= 96, got ${Buffer.byteLength(explicitSocketSample, 'utf8')}`
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: multibyteExplicit,
				}),
			/Unix socket path length.*UTF-8 bytes.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(fs.existsSync(multibyteExplicit), false);

		const baseDefaultSocketBytes =
			Buffer.byteLength(
				path.join(
					tmpDir,
					'.ran-e2e',
					'run-123456',
					'mysql-data',
					'mysql.sock'
				),
				'utf8'
			) + 1;
		const defaultRepeat = Math.max(
			1,
			Math.ceil((96 - baseDefaultSocketBytes) / 3)
		);
		const multibyteHome = path.join(tmpDir, '中'.repeat(defaultRepeat));
		fs.mkdirSync(multibyteHome, { mode: 0o755 });
		fs.chmodSync(multibyteHome, 0o755);
		const defaultSocketSample = path.join(
			multibyteHome,
			'.ran-e2e',
			'run-123456',
			'mysql-data',
			'mysql.sock'
		);
		assert.ok(
			defaultSocketSample.length < 96,
			`Expected default UTF-16 length < 96, got ${defaultSocketSample.length}`
		);
		assert.ok(
			Buffer.byteLength(defaultSocketSample, 'utf8') >= 96,
			`Expected default UTF-8 byte length >= 96, got ${Buffer.byteLength(defaultSocketSample, 'utf8')}`
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: multibyteHome,
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/Unix socket path length.*UTF-8 bytes.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(
			fs.existsSync(path.join(multibyteHome, '.ran-e2e')),
			false
		);

		// 13. World-writable non-sticky intermediate ancestor -> rejected before mkdir on both default and explicit paths.
		const unsafeAncestor = path.join(tmpDir, 'unsafe-anc');
		const safeIntermediateParent = path.join(unsafeAncestor, 'safe-parent');
		fs.mkdirSync(unsafeAncestor, { mode: 0o777 });
		fs.chmodSync(unsafeAncestor, 0o777);
		fs.mkdirSync(safeIntermediateParent, { mode: 0o755 });
		fs.chmodSync(safeIntermediateParent, 0o755);
		const explicitUnderUnsafeAncestor = path.join(
			safeIntermediateParent,
			'scratch'
		);
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: explicitUnderUnsafeAncestor,
				}),
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(fs.existsSync(explicitUnderUnsafeAncestor), false);

		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: safeIntermediateParent,
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(
			fs.existsSync(path.join(safeIntermediateParent, '.ran-e2e')),
			false
		);

		// 14. Sticky world-writable (01777) ancestor -> rejected before mkdir matching Core PrivateLocationCandidateResolver.
		const stickyAncestor = path.join(tmpDir, 'sticky-anc');
		const parentUnderSticky = path.join(stickyAncestor, 'safe-parent');
		fs.mkdirSync(stickyAncestor, { mode: 0o1777 });
		fs.chmodSync(stickyAncestor, 0o1777);
		fs.mkdirSync(parentUnderSticky, { mode: 0o755 });
		fs.chmodSync(parentUnderSticky, 0o755);
		const explicitUnderSticky = path.join(parentUnderSticky, 'scratch');
		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: tmpDir,
					tmpDir: fakeTmp,
					explicitRoot: explicitUnderSticky,
				}),
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(fs.existsSync(explicitUnderSticky), false);

		assert.throws(
			() =>
				resolveScratchParentDir({
					homeDir: parentUnderSticky,
					tmpDir: fakeTmp,
					explicitRoot: '',
				}),
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
		);
		assert.equal(
			fs.existsSync(path.join(parentUnderSticky, '.ran-e2e')),
			false
		);

		// 15. Non-writable (0500) default parent -> throws clear error naming RAN_E2E_SCRATCH_ROOT instead of bare EACCES.
		const readOnlyHome = path.join(tmpDir, 'ro-home');
		fs.mkdirSync(readOnlyHome, { mode: 0o700 });
		fs.chmodSync(readOnlyHome, 0o500);
		try {
			assert.throws(
				() =>
					resolveScratchParentDir({
						homeDir: readOnlyHome,
						tmpDir: fakeTmp,
						explicitRoot: '',
					}),
				/Unable to create default E2E scratch directory.*RAN_E2E_SCRATCH_ROOT/i
			);
			assert.equal(
				fs.existsSync(path.join(readOnlyHome, '.ran-e2e')),
				false
			);
		} finally {
			fs.chmodSync(readOnlyHome, 0o700);
		}
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});
