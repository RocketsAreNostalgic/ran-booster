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
	parseLoopbackDbHost,
	REPO_ROOT,
	resolvePhpBin,
	resolveScratchParentDir,
	runWpCli,
	verifyDisposableExternalDatabase,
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

test('rejects state file paths whose parent or ancestor is a regular file with ENOTDIR', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-state-notdir-test-')
	);
	const regularFile = path.join(tmpDir, 'not-a-dir.json');
	fs.writeFileSync(regularFile, '{}', 'utf8');

	try {
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(regularFile, 'state.json'),
					DEFAULT_ARTIFACTS_DIR
				),
			{ code: 'ENOTDIR' }
		);
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(regularFile, 'nested', 'state.json'),
					DEFAULT_ARTIFACTS_DIR
				),
			{ code: 'ENOTDIR' }
		);
		assert.throws(
			() =>
				assertSafeStateFilePath(
					path.join(REPO_ROOT, 'package.json', 'state.json'),
					DEFAULT_ARTIFACTS_DIR
				),
			{ code: 'ENOTDIR' }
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

const TEST_IDENTITY = {
	uid: 501,
	euid: 501,
	egid: 20,
	groups: [20],
	getuid: () => 501,
	geteuid: () => 501,
	getegid: () => 20,
	getgroups: () => [20],
};

function makeFsError(code, message) {
	const error = new Error(message);
	error.code = code;
	return error;
}

function makeStat(entry) {
	return {
		mode: entry.mode,
		uid: entry.uid,
		gid: entry.gid,
		isDirectory: () => entry.type === 'dir',
		isFile: () => entry.type === 'file',
		isSymbolicLink: () => entry.type === 'symlink',
	};
}

function hasPosixPermission(entry, requestedMode, identity) {
	const perms = entry.mode % 0o1000;
	let triad = perms % 0o10;
	if (identity.euid === entry.uid) {
		triad = Math.floor(perms / 0o100);
	} else if (
		identity.egid === entry.gid ||
		identity.groups.includes(entry.gid)
	) {
		triad = Math.floor((perms % 0o100) / 0o10);
	}
	if (requestedMode === fs.constants.R_OK) {
		return Math.floor(triad / 4) % 2 === 1;
	}
	if (requestedMode === fs.constants.W_OK) {
		return Math.floor(triad / 2) % 2 === 1;
	}
	if (requestedMode === fs.constants.X_OK) {
		return triad % 2 === 1;
	}
	return true;
}

/**
 * Deterministic in-memory POSIX filesystem stub for scratch-path unit tests.
 * Keeps every test independent of os.homedir(), host permissions, and temp length.
 *
 * @param {Object}   [options]          Optional identity and fault-injection hooks.
 * @param {Object}   [options.identity] Simulated process UID/GID/groups.
 * @param {Function} [options.onMkdir]  Optional hook invoked on mkdirSync.
 * @param {Function} [options.onChmod]  Optional hook invoked on chmodSync.
 * @param {Function} [options.onAccess] Optional hook invoked on accessSync.
 * @return {Object} Virtual filesystem helpers, call recorder, and fsOps adapter.
 */
function createVirtualFs({
	identity = TEST_IDENTITY,
	onMkdir = null,
	onChmod = null,
	onAccess = null,
} = {}) {
	const entries = new Map([
		['/', { type: 'dir', mode: 0o755, uid: 0, gid: 0 }],
	]);
	const calls = {
		mkdir: [],
		chmod: [],
		access: [],
	};

	const normalize = (targetPath) => path.posix.resolve('/', targetPath);

	const resolveSegments = (targetPath, followFinalSymlink) => {
		const normalized = normalize(targetPath);
		if (normalized === '/') {
			return { realPath: '/', entry: entries.get('/') };
		}
		const parts = normalized.split('/').filter(Boolean);
		let current = '/';
		let symlinkDepth = 0;

		for (let i = 0; i < parts.length; i += 1) {
			const isFinal = i === parts.length - 1;
			const next =
				current === '/' ? `/${parts[i]}` : `${current}/${parts[i]}`;
			const entry = entries.get(next);
			if (!entry) {
				throw makeFsError(
					'ENOENT',
					`ENOENT: no such file or directory, '${next}'`
				);
			}
			if (entry.type === 'symlink' && (!isFinal || followFinalSymlink)) {
				symlinkDepth += 1;
				if (symlinkDepth > 20) {
					throw makeFsError(
						'ELOOP',
						`ELOOP: too many symbolic links, '${next}'`
					);
				}
				const target = path.posix.resolve(current, entry.target);
				const remaining = parts.slice(i + 1);
				const redirected =
					remaining.length > 0
						? path.posix.join(target, ...remaining)
						: target;
				const nextParts = normalize(redirected)
					.split('/')
					.filter(Boolean);
				parts.splice(0, parts.length, ...nextParts);
				current = '/';
				i = -1;
				continue;
			}
			if (!isFinal && entry.type !== 'dir') {
				throw makeFsError(
					'ENOTDIR',
					`ENOTDIR: not a directory, '${next}'`
				);
			}
			current = next;
		}
		return { realPath: current, entry: entries.get(current) };
	};

	const addDir = (
		dirPath,
		{ mode = 0o755, uid = identity.uid, gid = identity.egid } = {}
	) => {
		const normalized = normalize(dirPath);
		const parts = normalized.split('/').filter(Boolean);
		let cursor = '/';
		for (let i = 0; i < parts.length; i += 1) {
			cursor = cursor === '/' ? `/${parts[i]}` : `${cursor}/${parts[i]}`;
			if (!entries.has(cursor)) {
				entries.set(cursor, {
					type: 'dir',
					mode: i === parts.length - 1 ? mode : 0o755,
					uid: i === parts.length - 1 ? uid : 0,
					gid: i === parts.length - 1 ? gid : 0,
				});
			} else if (i === parts.length - 1) {
				entries.set(cursor, { type: 'dir', mode, uid, gid });
			}
		}
		return normalized;
	};

	const addFile = (
		filePath,
		{ mode = 0o644, uid = identity.uid, gid = identity.egid } = {}
	) => {
		const normalized = normalize(filePath);
		const parent = path.posix.dirname(normalized);
		if (!entries.has(parent)) {
			addDir(parent);
		}
		entries.set(normalized, { type: 'file', mode, uid, gid });
		return normalized;
	};

	const addSymlink = (
		linkPath,
		target,
		{ uid = identity.uid, gid = identity.egid } = {}
	) => {
		const normalized = normalize(linkPath);
		const parent = path.posix.dirname(normalized);
		if (!entries.has(parent)) {
			addDir(parent);
		}
		entries.set(normalized, {
			type: 'symlink',
			target,
			mode: 0o777,
			uid,
			gid,
		});
		return normalized;
	};

	const realpathSync = (targetPath) =>
		resolveSegments(targetPath, true).realPath;
	realpathSync.native = realpathSync;

	const fsOps = {
		constants: fs.constants,
		lstatSync: (targetPath) =>
			makeStat(resolveSegments(targetPath, false).entry),
		statSync: (targetPath) =>
			makeStat(resolveSegments(targetPath, true).entry),
		realpathSync,
		mkdirSync: (targetPath, options = {}) => {
			const normalized = normalize(targetPath);
			calls.mkdir.push({ path: normalized, options });
			if (onMkdir) {
				onMkdir(normalized, options);
			}
			const parent = path.posix.dirname(normalized);
			if (!options.recursive && !entries.has(parent)) {
				throw makeFsError(
					'ENOENT',
					`ENOENT: missing parent '${parent}'`
				);
			}
			addDir(normalized, {
				mode: options.mode ?? 0o755,
				uid: identity.uid,
				gid: identity.egid,
			});
		},
		chmodSync: (targetPath, mode) => {
			const normalized = normalize(targetPath);
			calls.chmod.push({ path: normalized, mode });
			if (onChmod) {
				onChmod(normalized, mode);
			}
			const { realPath, entry } = resolveSegments(normalized, true);
			entries.set(realPath, { ...entry, mode });
		},
		accessSync: (targetPath, mode = fs.constants.F_OK) => {
			const normalized = normalize(targetPath);
			calls.access.push({ path: normalized, mode });
			if (onAccess) {
				const handled = onAccess(normalized, mode);
				if (handled === true) {
					return;
				}
			}
			const { entry } = resolveSegments(normalized, true);
			if (!hasPosixPermission(entry, mode, identity)) {
				throw makeFsError(
					'EACCES',
					`EACCES: permission denied, access '${normalized}'`
				);
			}
		},
	};

	return {
		fsOps,
		entries,
		calls,
		identity,
		addDir,
		addFile,
		addSymlink,
		resetCalls() {
			calls.mkdir.length = 0;
			calls.chmod.length = 0;
			calls.access.length = 0;
		},
	};
}

test('resolveScratchParentDir prepares private 0700 default and override directories and fails early on invalid defaults without /tmp fallback', () => {
	const vfs = createVirtualFs();
	vfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	vfs.addDir('/u/dev', { mode: 0o755 });
	vfs.addDir('/tmp', { mode: 0o1777, uid: 0, gid: 0 });
	vfs.addDir('/tmp/u', { mode: 0o755 });
	vfs.addDir('/u/git-home', { mode: 0o755 });
	vfs.addDir('/u/git-home/.git', { mode: 0o755 });
	const longHome = `/u/${'a'.repeat(70)}`;
	vfs.addDir(longHome, { mode: 0o755 });

	const opts = {
		tmpDir: '/tmp',
		platform: 'linux',
		fsOps: vfs.fsOps,
		processIdentity: vfs.identity,
	};

	// 1. Valid default creation (0700) under /u/dev -> /u/dev/.ran-e2e.
	const chosen = resolveScratchParentDir({
		...opts,
		homeDir: '/u/dev',
		explicitRoot: '',
	});
	assert.equal(chosen, '/u/dev/.ran-e2e');
	assert.equal(vfs.entries.get('/u/dev/.ran-e2e').mode % 0o1000, 0o700);
	assert.equal(vfs.calls.mkdir.length, 1);
	assert.equal(vfs.calls.chmod.length, 1);
	assert.equal(vfs.calls.chmod[0].mode, 0o700);

	// Re-running against an already-created 0700 directory succeeds idempotently without extra mkdir/chmod.
	vfs.resetCalls();
	const chosenAgain = resolveScratchParentDir({
		...opts,
		homeDir: '/u/dev',
		explicitRoot: '',
	});
	assert.equal(chosenAgain, '/u/dev/.ran-e2e');
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);

	// 2. Honors explicit RAN_E2E_SCRATCH_ROOT override (0700) even when default home is invalid.
	vfs.resetCalls();
	const explicitChosen = resolveScratchParentDir({
		...opts,
		homeDir: longHome,
		explicitRoot: '/u/dev/custom',
	});
	assert.equal(explicitChosen, '/u/dev/custom');
	assert.equal(vfs.entries.get('/u/dev/custom').mode % 0o1000, 0o700);
	assert.equal(vfs.calls.mkdir.length, 1);
	assert.equal(vfs.calls.chmod.length, 1);

	// 3. Trusted host group-writable boundary (root:admin 0775, user not in group, W_OK denied) is allowed.
	vfs.addDir('/h', { mode: 0o775, uid: 0, gid: 80 });
	vfs.addDir('/h/dev', { mode: 0o755 });
	const trustedChosen = resolveScratchParentDir({
		...opts,
		homeDir: '/h/dev',
		explicitRoot: '',
	});
	assert.equal(trustedChosen, '/h/dev/.ran-e2e');
	assert.equal(vfs.entries.get('/h/dev/.ran-e2e').mode % 0o1000, 0o700);

	// 4. Fail-early default scratch rejection (no silent /tmp fallback).
	vfs.resetCalls();
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '',
				explicitRoot: '',
			}),
		/RAN_E2E_SCRATCH_ROOT/
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: 'relative/home',
				explicitRoot: '',
			}),
		/RAN_E2E_SCRATCH_ROOT/
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/missing-home',
				explicitRoot: '',
			}),
		/does not exist.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/tmp/u',
				explicitRoot: '',
			}),
		/(?:temporary directory|unsafe world-writable ancestor).*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.has('/tmp/u/.ran-e2e'), false);

	// Home inside a non-world-writable tmpDir still fails on the temporary-directory boundary.
	vfs.addDir('/var/tmp-priv', { mode: 0o755, uid: 0, gid: 0 });
	vfs.addDir('/var/tmp-priv/u', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				tmpDir: '/var/tmp-priv',
				homeDir: '/var/tmp-priv/u',
				explicitRoot: '',
			}),
		/temporary directory.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.has('/var/tmp-priv/u/.ran-e2e'), false);

	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/git-home',
				explicitRoot: '',
			}),
		/VCS working tree.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.has('/u/git-home/.ran-e2e'), false);

	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: longHome,
				explicitRoot: '',
			}),
		/Unix socket path length.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.has(`${longHome}/.ran-e2e`), false);
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);
});

test('resolveScratchParentDir rejects symlinks, non-directories, unsafe ancestors, and UTF-8 socket overflow before mkdir/chmod', () => {
	const vfs = createVirtualFs();
	vfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	vfs.addDir('/u/dev', { mode: 0o755 });
	vfs.addDir('/u/tmp', { mode: 0o755 });

	const opts = {
		homeDir: '/u/dev',
		tmpDir: '/u/tmp',
		platform: 'linux',
		fsOps: vfs.fsOps,
		processIdentity: vfs.identity,
	};

	// 1. Symlink rejection on default target, explicit target, and ancestors before mkdir/chmod.
	vfs.addDir('/u/target', { mode: 0o755 });
	vfs.addDir('/u/h-link', { mode: 0o755 });
	vfs.addSymlink('/u/h-link/.ran-e2e', '/u/target');
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/h-link',
				explicitRoot: '',
			}),
		/symlinked.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.get('/u/target').mode % 0o1000, 0o755);

	vfs.addSymlink('/u/home-sym', '/u/dev');
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/home-sym',
				explicitRoot: '',
			}),
		/symlinked.*RAN_E2E_SCRATCH_ROOT/i
	);

	vfs.addSymlink('/u/exp-link', '/u/target');
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/exp-link',
			}),
		/symlinked.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/exp-link/child',
			}),
		/symlinked.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.get('/u/target').mode % 0o1000, 0o755);

	// 2. Non-directory rejection on default target, default home, explicit target, and ancestor.
	vfs.addDir('/u/h-file', { mode: 0o755 });
	vfs.addFile('/u/h-file/.ran-e2e');
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/h-file',
				explicitRoot: '',
			}),
		/non-directory.*RAN_E2E_SCRATCH_ROOT/i
	);

	vfs.addFile('/u/file-home');
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/file-home',
				explicitRoot: '',
			}),
		/non-directory.*RAN_E2E_SCRATCH_ROOT/i
	);

	vfs.addFile('/u/exp-file');
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/exp-file',
			}),
		/non-directory.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/exp-file/child',
			}),
		/non-directory ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);

	// 3. Existing directory with unsafe 0755 permissions or foreign owner rejected before chmod.
	vfs.addDir('/u/h-755', { mode: 0o755 });
	vfs.addDir('/u/h-755/.ran-e2e', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/h-755',
				explicitRoot: '',
			}),
		/unsafe permissions.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.get('/u/h-755/.ran-e2e').mode % 0o1000, 0o755);

	vfs.addDir('/u/dev/exp-755', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/dev/exp-755',
			}),
		/unsafe permissions.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(vfs.entries.get('/u/dev/exp-755').mode % 0o1000, 0o755);

	vfs.addDir('/u/dev/foreign-700', { mode: 0o700, uid: 999, gid: 999 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/dev/foreign-700',
			}),
		/not owned by current user.*RAN_E2E_SCRATCH_ROOT/i
	);

	vfs.addDir('/u/foreign-parent', { mode: 0o755, uid: 999, gid: 999 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/foreign-parent/scratch',
			}),
		/parent not owned by current user.*RAN_E2E_SCRATCH_ROOT/i
	);

	// 4. Unsafe nearest parent (0777) and world-writable (0777), sticky world-writable (01777),
	//    and untrusted group-writable (0775) ancestors rejected before mkdir.
	vfs.addDir('/u/h-777', { mode: 0o777 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/h-777',
				explicitRoot: '',
			}),
		/unsafe group\/world-writable parent.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/h-777/scratch',
			}),
		/unsafe group\/world-writable parent.*RAN_E2E_SCRATCH_ROOT/i
	);

	vfs.addDir('/u/ww-anc', { mode: 0o777, uid: 0, gid: 0 });
	vfs.addDir('/u/ww-anc/safe', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/ww-anc/safe',
				explicitRoot: '',
			}),
		/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/ww-anc/safe/scratch',
			}),
		/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);

	vfs.addDir('/u/sticky', { mode: 0o1777, uid: 0, gid: 0 });
	vfs.addDir('/u/sticky/safe', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/sticky/safe',
				explicitRoot: '',
			}),
		/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/sticky/safe/scratch',
			}),
		/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);

	// Untrusted group-writable ancestor where current process belongs to the ancestor's group (gid 20).
	vfs.addDir('/u/gw-member', { mode: 0o775, uid: 0, gid: 20 });
	vfs.addDir('/u/gw-member/safe', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: '/u/gw-member/safe',
				explicitRoot: '',
			}),
		/unsafe group-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/gw-member/safe/scratch',
			}),
		/unsafe group-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);

	// Untrusted group-writable ancestor where uid/gid differ but W_OK still succeeds (e.g. ACL).
	const aclVfs = createVirtualFs({
		onAccess: (targetPath, mode) =>
			targetPath === '/u/gw-acl' && mode === fs.constants.W_OK,
	});
	aclVfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	aclVfs.addDir('/u/tmp', { mode: 0o755, uid: 0, gid: 0 });
	aclVfs.addDir('/u/gw-acl', { mode: 0o775, uid: 0, gid: 80 });
	aclVfs.addDir('/u/gw-acl/safe', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				homeDir: '/u/gw-acl/safe',
				tmpDir: '/u/tmp',
				explicitRoot: '',
				platform: 'linux',
				fsOps: aclVfs.fsOps,
				processIdentity: aclVfs.identity,
			}),
		/unsafe group-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(aclVfs.calls.mkdir.length, 0);

	// 5. Explicit override inside tmpDir or VCS tree rejected before mkdir.
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/tmp/nested',
			}),
		/temporary directory.*RAN_E2E_SCRATCH_ROOT/i
	);
	vfs.addDir('/u/repo', { mode: 0o755 });
	vfs.addDir('/u/repo/.git', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: '/u/repo/scratch',
			}),
		/VCS working tree.*RAN_E2E_SCRATCH_ROOT/i
	);

	// 6. Multi-byte UTF-8 socket-path byte ceiling (<= 95 JS code units, >= 96 UTF-8 bytes) rejected before mkdir.
	const multibyteExplicit = `/u/dev/${'中'.repeat(20)}`;
	const explicitSocketSample = `${multibyteExplicit}/run-123456/mysql-data/mysql.sock`;
	assert.ok(
		explicitSocketSample.length <= 95,
		`Expected UTF-16 length <= 95, got ${explicitSocketSample.length}`
	);
	assert.ok(
		Buffer.byteLength(explicitSocketSample, 'utf8') >= 96,
		`Expected UTF-8 byte length >= 96, got ${Buffer.byteLength(explicitSocketSample, 'utf8')}`
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				explicitRoot: multibyteExplicit,
			}),
		/Unix socket path length.*UTF-8 bytes.*RAN_E2E_SCRATCH_ROOT/i
	);

	const multibyteHome = `/u/${'中'.repeat(18)}`;
	vfs.addDir(multibyteHome, { mode: 0o755 });
	const defaultSocketSample = `${multibyteHome}/.ran-e2e/run-123456/mysql-data/mysql.sock`;
	assert.ok(
		defaultSocketSample.length <= 95,
		`Expected default UTF-16 length <= 95, got ${defaultSocketSample.length}`
	);
	assert.ok(
		Buffer.byteLength(defaultSocketSample, 'utf8') >= 96,
		`Expected default UTF-8 byte length >= 96, got ${Buffer.byteLength(defaultSocketSample, 'utf8')}`
	);
	assert.throws(
		() =>
			resolveScratchParentDir({
				...opts,
				homeDir: multibyteHome,
				explicitRoot: '',
			}),
		/Unix socket path length.*UTF-8 bytes.*RAN_E2E_SCRATCH_ROOT/i
	);

	// Confirm ZERO mkdir or chmod calls happened across all rejection cases above.
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);
});

test('resolveScratchParentDir wraps injected EACCES and EPERM errors while preserving original cause and naming RAN_E2E_SCRATCH_ROOT', () => {
	// 1. EACCES on mkdirSync retains original cause and names RAN_E2E_SCRATCH_ROOT.
	const mkdirEacces = makeFsError(
		'EACCES',
		"EACCES: permission denied, mkdir '/u/ro/.ran-e2e'"
	);
	const mkdirVfs = createVirtualFs({
		onMkdir: () => {
			throw mkdirEacces;
		},
	});
	mkdirVfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	mkdirVfs.addDir('/u/tmp', { mode: 0o755, uid: 0, gid: 0 });
	mkdirVfs.addDir('/u/ro', { mode: 0o500 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				homeDir: '/u/ro',
				tmpDir: '/u/tmp',
				explicitRoot: '',
				platform: 'linux',
				fsOps: mkdirVfs.fsOps,
				processIdentity: mkdirVfs.identity,
			}),
		(error) => {
			assert.match(
				error.message,
				/Unable to create default E2E scratch directory.*RAN_E2E_SCRATCH_ROOT/i
			);
			assert.equal(error.cause, mkdirEacces);
			return true;
		}
	);
	assert.equal(mkdirVfs.entries.has('/u/ro/.ran-e2e'), false);

	// 2. EPERM on chmodSync retains original cause and names RAN_E2E_SCRATCH_ROOT.
	const chmodEperm = makeFsError(
		'EPERM',
		"EPERM: operation not permitted, chmod '/u/dev/custom'"
	);
	const chmodVfs = createVirtualFs({
		onChmod: () => {
			throw chmodEperm;
		},
	});
	chmodVfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	chmodVfs.addDir('/u/tmp', { mode: 0o755, uid: 0, gid: 0 });
	chmodVfs.addDir('/u/dev', { mode: 0o755 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				homeDir: '/u/dev',
				tmpDir: '/u/tmp',
				explicitRoot: '/u/dev/custom',
				platform: 'linux',
				fsOps: chmodVfs.fsOps,
				processIdentity: chmodVfs.identity,
			}),
		(error) => {
			assert.match(
				error.message,
				/Unable to secure permissions on explicit E2E scratch root.*RAN_E2E_SCRATCH_ROOT/i
			);
			assert.equal(error.cause, chmodEperm);
			return true;
		}
	);

	// 3. EACCES on final accessSync verification retains original cause and names RAN_E2E_SCRATCH_ROOT.
	const accessEacces = makeFsError(
		'EACCES',
		"EACCES: permission denied, access '/u/dev/.ran-e2e'"
	);
	const accessVfs = createVirtualFs({
		onAccess: (targetPath) => {
			if (targetPath === '/u/dev/.ran-e2e') {
				throw accessEacces;
			}
		},
	});
	accessVfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	accessVfs.addDir('/u/tmp', { mode: 0o755, uid: 0, gid: 0 });
	accessVfs.addDir('/u/dev', { mode: 0o755 });
	accessVfs.addDir('/u/dev/.ran-e2e', { mode: 0o700 });
	assert.throws(
		() =>
			resolveScratchParentDir({
				homeDir: '/u/dev',
				tmpDir: '/u/tmp',
				explicitRoot: '',
				platform: 'linux',
				fsOps: accessVfs.fsOps,
				processIdentity: accessVfs.identity,
			}),
		(error) => {
			assert.match(
				error.message,
				/Unable to access default E2E scratch directory.*RAN_E2E_SCRATCH_ROOT/i
			);
			assert.equal(error.cause, accessEacces);
			return true;
		}
	);
});

test('runWpCli forwards optional stdin payload via php://stdin without exposing it in env or argv', () => {
	const tmpDir = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-wpcli-stdin-')
	);
	const fakeWpCli = path.join(tmpDir, 'fake-wp.php');
	const phpOpenTag = '<' + '?php';
	const canaryToken = 'synthetic-stdin-only-token-value';
	fs.writeFileSync(
		fakeWpCli,
		`${phpOpenTag}
$raw        = (string) file_get_contents( 'php://stdin' );
$decoded    = '' !== $raw ? json_decode( $raw, true ) : null;
$canary     = is_array( $decoded ) && is_string( $decoded['secretCanary'] ?? null ) ? $decoded['secretCanary'] : '';
$args       = isset( $argv ) && is_array( $argv ) ? $argv : array();
$env        = getenv();
$env_values = is_array( $env ) ? array_values( $env ) : array();
$env_keys   = is_array( $env ) ? array_keys( $env ) : array();
$argv_blob  = implode( "\\n", $args );
$env_blob   = implode( "\\n", array_merge( $env_keys, $env_values ) );
echo json_encode(
	array(
		'stdin'         => $raw,
		'canary'        => $canary,
		'payloadInArgv' => '' !== $raw && str_contains( $argv_blob, $raw ),
		'payloadInEnv'  => '' !== $raw && str_contains( $env_blob, $raw ),
		'canaryInArgv'  => '' !== $canary && str_contains( $argv_blob, $canary ),
		'canaryInEnv'   => '' !== $canary && str_contains( $env_blob, $canary ),
		'hasPath'       => in_array( '--path=' . ${JSON.stringify(tmpDir)}, $args, true ),
	)
);
`,
		'utf8'
	);

	try {
		const phpBin = resolvePhpBin();
		const payload = JSON.stringify({
			secretCanary: canaryToken,
		});
		const withInput = JSON.parse(
			runWpCli(tmpDir, ['eval', 'noop'], {
				phpBin,
				wpCliBin: fakeWpCli,
				input: payload,
			})
		);
		assert.equal(withInput.stdin, payload);
		assert.equal(withInput.canary, canaryToken);
		assert.equal(withInput.payloadInArgv, false);
		assert.equal(withInput.payloadInEnv, false);
		assert.equal(withInput.canaryInArgv, false);
		assert.equal(withInput.canaryInEnv, false);
		assert.equal(withInput.hasPath, true);

		const withoutInput = JSON.parse(
			runWpCli(tmpDir, ['eval', 'noop'], {
				phpBin,
				wpCliBin: fakeWpCli,
			})
		);
		assert.equal(withoutInput.stdin, '');
		assert.equal(withoutInput.canary, '');
		assert.equal(withoutInput.hasPath, true);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});

test('parseLoopbackDbHost accepts loopback TCP/socket targets and rejects remote or malformed hosts', () => {
	assert.deepEqual(parseLoopbackDbHost('127.0.0.1:3306'), {
		host: '127.0.0.1',
		port: 3306,
		socket: '',
	});
	assert.deepEqual(parseLoopbackDbHost('127.0.0.1'), {
		host: '127.0.0.1',
		port: 3306,
		socket: '',
	});
	assert.deepEqual(parseLoopbackDbHost('localhost:3307'), {
		host: 'localhost',
		port: 3307,
		socket: '',
	});
	assert.deepEqual(parseLoopbackDbHost('localhost:/tmp/mysql.sock'), {
		host: 'localhost',
		port: 0,
		socket: '/tmp/mysql.sock',
	});
	assert.deepEqual(parseLoopbackDbHost('[::1]:3306'), {
		host: '::1',
		port: 3306,
		socket: '',
	});
	assert.deepEqual(parseLoopbackDbHost('::1'), {
		host: '::1',
		port: 3306,
		socket: '',
	});

	for (const invalid of [
		'',
		'   ',
		'db.example.com:3306',
		'10.0.0.5:3306',
		'0.0.0.0:3306',
		'127.0.0.1:0',
		'127.0.0.1:65536',
		'127.0.0.1:abc',
		'127.0.0.1:',
		'127.0.0.1:/tmp/mysql.sock',
		'[::1',
		'localhost mysql',
	]) {
		assert.throws(
			() => parseLoopbackDbHost(invalid),
			/RAN_E2E_DB_DISPOSABLE=1/
		);
	}
});

test('verifyDisposableExternalDatabase requires loopback empty DB and keeps credentials out of argv', () => {
	const seenCalls = [];
	verifyDisposableExternalDatabase({
		phpBin: '/usr/bin/php',
		dbHost: '127.0.0.1:3306',
		dbName: 'wordpress_test',
		dbUser: 'root',
		dbPass: 'synthetic-db-secret',
		execFile: (bin, args, options) => {
			seenCalls.push({ bin, args, options });
			return '0\n';
		},
	});
	assert.equal(seenCalls.length, 1);
	assert.equal(seenCalls[0].bin, '/usr/bin/php');
	assert.equal(
		seenCalls[0].args.join(' ').includes('synthetic-db-secret'),
		false
	);
	assert.equal(seenCalls[0].options.env.RAN_E2E_PROBE_DB_HOST, '127.0.0.1');
	assert.equal(seenCalls[0].options.env.RAN_E2E_PROBE_DB_PORT, '3306');
	assert.equal(
		seenCalls[0].options.env.RAN_E2E_PROBE_DB_NAME,
		'wordpress_test'
	);
	assert.equal(
		seenCalls[0].options.env.RAN_E2E_PROBE_DB_PASS,
		'synthetic-db-secret'
	);

	// Populated database fails closed.
	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				phpBin: '/usr/bin/php',
				dbHost: '127.0.0.1:3306',
				dbName: 'wordpress_test',
				dbUser: 'root',
				dbPass: 'synthetic-db-secret',
				execFile: () => '12\n',
			}),
		/already contains 12 table\(s\)/
	);

	// Non-loopback host is refused before invoking PHP.
	let invokedForRemote = false;
	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				phpBin: '/usr/bin/php',
				dbHost: 'db.internal:3306',
				dbName: 'wordpress_test',
				dbUser: 'root',
				dbPass: 'synthetic-db-secret',
				execFile: () => {
					invokedForRemote = true;
					return '0';
				},
			}),
		/non-loopback/i
	);
	assert.equal(invokedForRemote, false);

	// Connection error fails closed without leaking credentials.
	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				phpBin: '/usr/bin/php',
				dbHost: '127.0.0.1:3306',
				dbName: 'wordpress_test',
				dbUser: 'root',
				dbPass: 'synthetic-db-secret',
				execFile: () => {
					const err = new Error('exit 2');
					err.stderr = 'connect_error:2002\n';
					throw err;
				},
			}),
		(error) => {
			assert.match(error.message, /connect_error:2002/);
			assert.equal(error.message.includes('synthetic-db-secret'), false);
			return true;
		}
	);
});
