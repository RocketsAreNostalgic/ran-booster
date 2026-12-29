/**
 * Focused unit checks for E2E runtime state-file path safety, atomic writes,
 * scratch-root POSIX permissions, and fail-closed Playwright config loading.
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

function withTempDir(prefix, fn) {
	const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), prefix));
	try {
		return fn(tmpDir);
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
}

test('rejects state file paths inside or equal to Playwright outputDir directly, via ..prefix names, via symlink, and across case', () => {
	withTempDir('ran-e2e-state-test-', (tmpDir) => {
		const outputDir = path.join(tmpDir, 'test-results');
		const missingOutputDir = path.join(tmpDir, 'future-results');
		fs.mkdirSync(outputDir, { recursive: true });

		const symlinkDir = path.join(tmpDir, 'link-to-output');
		fs.symlinkSync(outputDir, symlinkDir);
		const directSymlink = path.join(tmpDir, 'state-symlink.json');
		fs.symlinkSync(path.join(tmpDir, 'real-state.json'), directSymlink);

		const cases = [
			[
				outputDir,
				outputDir,
				undefined,
				/directory|Playwright output directory/i,
			],
			[path.join(outputDir, 'runtime-state.json'), outputDir],
			[path.join(outputDir, '..private', 'state.json'), outputDir],
			[
				path.join(REPO_ROOT, 'test-results', 'nested', 'state.json'),
				outputDir,
			],
			[
				path.join(tmpDir, 'TEST-RESULTS', 'state.json'),
				outputDir,
				{ caseInsensitive: true },
			],
			[
				path.join(tmpDir, 'FUTURE-RESULTS', 'state.json'),
				missingOutputDir,
				{ caseInsensitive: true },
			],
			...(process.platform === 'darwin' || process.platform === 'win32'
				? [
						[
							path.join(tmpDir, 'TEST-RESULTS', 'state.json'),
							outputDir,
						],
						[
							path.join(tmpDir, 'FUTURE-RESULTS', 'state.json'),
							missingOutputDir,
						],
					]
				: []),
			[path.join(symlinkDir, 'state.json'), outputDir],
			[directSymlink, outputDir, undefined, /symlinked/i],
		];
		for (const [
			candidate,
			outDir,
			opts,
			pattern = /Playwright output directory/i,
		] of cases) {
			assert.throws(
				() => assertSafeStateFilePath(candidate, outDir, opts),
				pattern
			);
		}
		assert.doesNotThrow(() =>
			assertSafeStateFilePath(
				path.join(tmpDir, 'safe-state.json'),
				DEFAULT_ARTIFACTS_DIR
			)
		);
	});
});

test('rejects state file paths whose parent or ancestor is a regular file with ENOTDIR', () => {
	withTempDir('ran-e2e-state-notdir-test-', (tmpDir) => {
		const regularFile = path.join(tmpDir, 'not-a-dir.json');
		fs.writeFileSync(regularFile, '{}', 'utf8');
		for (const candidate of [
			path.join(regularFile, 'state.json'),
			path.join(regularFile, 'nested', 'state.json'),
			path.join(REPO_ROOT, 'package.json', 'state.json'),
		]) {
			assert.throws(
				() => assertSafeStateFilePath(candidate, DEFAULT_ARTIFACTS_DIR),
				{ code: 'ENOTDIR' }
			);
		}
	});
});

test('Playwright config fails closed before clearing outputDir when RAN_E2E_STATE_FILE overlaps outputDir or --output', () => {
	withTempDir('ran-e2e-pw-config-test-', (tmpDir) => {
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
		for (const [args, stateFile] of [
			[['test', '--list'], sentinelInArtifacts],
			[['test', '--list', '--output', cliOutputDir], sentinelInCliOutput],
		]) {
			const res = spawnSync(process.execPath, [playwrightCli, ...args], {
				cwd: REPO_ROOT,
				encoding: 'utf8',
				env: {
					...process.env,
					RAN_E2E_ARTIFACTS_DIR: artifactsDir,
					RAN_E2E_STATE_FILE: stateFile,
				},
			});
			assert.notEqual(res.status, 0);
			assert.match(
				`${res.stdout}\n${res.stderr}`,
				/Playwright output directory/i
			);
			assert.equal(fs.readFileSync(stateFile, 'utf8'), '{"keep":true}');
		}
	});
});

test('writeJsonAtomic writes valid 0600 JSON, replaces atomically, and leaves zero stray .tmp files', () => {
	withTempDir('ran-e2e-atomic-test-', (tmpDir) => {
		const statePath = path.join(tmpDir, 'runtime-state.json');
		const readJson = () => JSON.parse(fs.readFileSync(statePath, 'utf8'));

		writeJsonAtomic(statePath, {
			step: 'pre-edit',
			existingRestore: { ok: true },
		});
		assert.equal(fs.statSync(statePath).mode % 0o1000, 0o600);
		assert.deepEqual(readJson(), {
			step: 'pre-edit',
			existingRestore: { ok: true },
		});

		writeJsonAtomic(statePath, { step: 'final', ok: true });
		assert.deepEqual(readJson(), { step: 'final', ok: true });

		const circular = {};
		circular.self = circular;
		assert.throws(() => writeJsonAtomic(statePath, circular));
		assert.deepEqual(readJson(), { step: 'final', ok: true });
		assert.deepEqual(fs.readdirSync(tmpDir), ['runtime-state.json']);
	});
});

test('isHarnessOwnedSite returns true only for self-bootstrapped state with a fresh local database', () => {
	for (const [state, expected] of [
		[{ mode: 'self-bootstrap', harnessOwned: true, dbOwned: true }, true],
		[
			{ mode: 'self-bootstrap', harnessOwned: false, dbOwned: false },
			false,
		],
		[{ mode: 'self-bootstrap', harnessOwned: true, dbOwned: false }, false],
		[{ mode: 'self-bootstrap', harnessOwned: true }, false],
		[{ mode: 'self-bootstrap' }, false],
		[{ mode: 'existing', harnessOwned: true, dbOwned: true }, false],
		[{ mode: 'existing' }, false],
		[{}, false],
		[null, false],
	]) {
		assert.equal(isHarnessOwnedSite(state), expected);
	}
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
	return Object.assign(new Error(message), { code });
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
	const calls = { mkdir: [], chmod: [], access: [] };
	const normalize = (p) => path.posix.resolve('/', p);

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
				if (++symlinkDepth > 20) {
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
				parts.splice(
					0,
					parts.length,
					...normalize(redirected).split('/').filter(Boolean)
				);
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
			const isLeaf = i === parts.length - 1;
			if (!entries.has(cursor) || isLeaf) {
				entries.set(cursor, {
					type: 'dir',
					mode: isLeaf ? mode : 0o755,
					uid: isLeaf ? uid : 0,
					gid: isLeaf ? gid : 0,
				});
			}
		}
		return normalized;
	};

	const addLeaf = (targetPath, entry) => {
		const normalized = normalize(targetPath);
		const parent = path.posix.dirname(normalized);
		if (!entries.has(parent)) {
			addDir(parent);
		}
		entries.set(normalized, entry);
		return normalized;
	};
	const addFile = (
		filePath,
		{ mode = 0o644, uid = identity.uid, gid = identity.egid } = {}
	) => addLeaf(filePath, { type: 'file', mode, uid, gid });
	const addSymlink = (
		linkPath,
		target,
		{ uid = identity.uid, gid = identity.egid } = {}
	) => addLeaf(linkPath, { type: 'symlink', target, mode: 0o777, uid, gid });

	const realpathSync = (p) => resolveSegments(p, true).realPath;
	realpathSync.native = realpathSync;

	const fsOps = {
		constants: fs.constants,
		lstatSync: (p) => makeStat(resolveSegments(p, false).entry),
		statSync: (p) => makeStat(resolveSegments(p, true).entry),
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
			if (onAccess && onAccess(normalized, mode) === true) {
				return;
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
	vfs.addDir('/u/git-home/.git', { mode: 0o755 });
	vfs.addDir('/u/git-home', { mode: 0o755 });
	const longHome = `/u/${'a'.repeat(70)}`;
	vfs.addDir(longHome, { mode: 0o755 });

	const opts = {
		tmpDir: '/tmp',
		platform: 'linux',
		fsOps: vfs.fsOps,
		processIdentity: vfs.identity,
	};

	// 1. Default 0700 creation and idempotent re-run.
	assert.equal(
		resolveScratchParentDir({
			...opts,
			homeDir: '/u/dev',
			explicitRoot: '',
		}),
		'/u/dev/.ran-e2e'
	);
	assert.equal(vfs.entries.get('/u/dev/.ran-e2e').mode % 0o1000, 0o700);
	assert.equal(vfs.calls.mkdir.length, 1);
	assert.equal(vfs.calls.chmod.length, 1);
	assert.equal(vfs.calls.chmod[0].mode, 0o700);

	vfs.resetCalls();
	assert.equal(
		resolveScratchParentDir({
			...opts,
			homeDir: '/u/dev',
			explicitRoot: '',
		}),
		'/u/dev/.ran-e2e'
	);
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);

	// 2. Explicit override succeeds even when default home is invalid.
	vfs.resetCalls();
	assert.equal(
		resolveScratchParentDir({
			...opts,
			homeDir: longHome,
			explicitRoot: '/u/dev/custom',
		}),
		'/u/dev/custom'
	);
	assert.equal(vfs.entries.get('/u/dev/custom').mode % 0o1000, 0o700);
	assert.equal(vfs.calls.mkdir.length, 1);
	assert.equal(vfs.calls.chmod.length, 1);

	// 3. Trusted host group-writable ancestor (root:admin 0775, W_OK denied) is allowed.
	vfs.addDir('/h', { mode: 0o775, uid: 0, gid: 80 });
	vfs.addDir('/h/dev', { mode: 0o755 });
	assert.equal(
		resolveScratchParentDir({
			...opts,
			homeDir: '/h/dev',
			explicitRoot: '',
		}),
		'/h/dev/.ran-e2e'
	);
	assert.equal(vfs.entries.get('/h/dev/.ran-e2e').mode % 0o1000, 0o700);

	// 4. Fail-early default scratch rejection (no silent /tmp fallback).
	vfs.addDir('/var/tmp-priv', { mode: 0o755, uid: 0, gid: 0 });
	vfs.addDir('/var/tmp-priv/u', { mode: 0o755 });
	vfs.resetCalls();

	for (const [overrides, pattern, forbiddenPath] of [
		[{ homeDir: '' }, /RAN_E2E_SCRATCH_ROOT/],
		[{ homeDir: 'relative/home' }, /RAN_E2E_SCRATCH_ROOT/],
		[
			{ homeDir: '/u/missing-home' },
			/does not exist.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: '/tmp/u' },
			/(?:temporary directory|unsafe world-writable ancestor).*RAN_E2E_SCRATCH_ROOT/i,
			'/tmp/u/.ran-e2e',
		],
		[
			{ tmpDir: '/var/tmp-priv', homeDir: '/var/tmp-priv/u' },
			/temporary directory.*RAN_E2E_SCRATCH_ROOT/i,
			'/var/tmp-priv/u/.ran-e2e',
		],
		[
			{ homeDir: '/u/git-home' },
			/VCS working tree.*RAN_E2E_SCRATCH_ROOT/i,
			'/u/git-home/.ran-e2e',
		],
		[
			{ homeDir: longHome },
			/Unix socket path length.*RAN_E2E_SCRATCH_ROOT/i,
			`${longHome}/.ran-e2e`,
		],
	]) {
		assert.throws(
			() =>
				resolveScratchParentDir({
					...opts,
					explicitRoot: '',
					...overrides,
				}),
			pattern
		);
		if (forbiddenPath) {
			assert.equal(vfs.entries.has(forbiddenPath), false);
		}
	}
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);
});

test('resolveScratchParentDir rejects symlinks, non-directories, unsafe ancestors, and UTF-8 socket overflow before mkdir/chmod', () => {
	const vfs = createVirtualFs();
	vfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
	vfs.addDir('/u/dev', { mode: 0o755 });
	vfs.addDir('/u/tmp', { mode: 0o755 });

	// Seed symlink, non-directory, unsafe permissions/owner, ancestor, VCS, and UTF-8 fixtures.
	vfs.addDir('/u/target', { mode: 0o755 });
	vfs.addDir('/u/h-link', { mode: 0o755 });
	vfs.addSymlink('/u/h-link/.ran-e2e', '/u/target');
	vfs.addSymlink('/u/home-sym', '/u/dev');
	vfs.addSymlink('/u/exp-link', '/u/target');

	vfs.addDir('/u/h-file', { mode: 0o755 });
	vfs.addFile('/u/h-file/.ran-e2e');
	vfs.addFile('/u/file-home');
	vfs.addFile('/u/exp-file');

	vfs.addDir('/u/h-755/.ran-e2e', { mode: 0o755 });
	vfs.addDir('/u/h-755', { mode: 0o755 });
	vfs.addDir('/u/dev/exp-755', { mode: 0o755 });
	vfs.addDir('/u/dev/foreign-700', { mode: 0o700, uid: 999, gid: 999 });
	vfs.addDir('/u/foreign-parent', { mode: 0o755, uid: 999, gid: 999 });

	vfs.addDir('/u/h-777', { mode: 0o777 });
	vfs.addDir('/u/ww-anc', { mode: 0o777, uid: 0, gid: 0 });
	vfs.addDir('/u/ww-anc/safe', { mode: 0o755 });
	vfs.addDir('/u/sticky', { mode: 0o1777, uid: 0, gid: 0 });
	vfs.addDir('/u/sticky/safe', { mode: 0o755 });
	vfs.addDir('/u/gw-member', { mode: 0o775, uid: 0, gid: 20 });
	vfs.addDir('/u/gw-member/safe', { mode: 0o755 });
	vfs.addDir('/u/repo/.git', { mode: 0o755 });
	vfs.addDir('/u/repo', { mode: 0o755 });

	const multibyteExplicit = `/u/dev/${'中'.repeat(20)}`;
	const multibyteHome = `/u/${'中'.repeat(18)}`;
	vfs.addDir(multibyteHome, { mode: 0o755 });
	for (const sample of [
		`${multibyteExplicit}/run-123456/mysql-data/mysql.sock`,
		`${multibyteHome}/.ran-e2e/run-123456/mysql-data/mysql.sock`,
	]) {
		assert.ok(sample.length <= 95);
		assert.ok(Buffer.byteLength(sample, 'utf8') >= 96);
	}

	const opts = {
		homeDir: '/u/dev',
		tmpDir: '/u/tmp',
		platform: 'linux',
		fsOps: vfs.fsOps,
		processIdentity: vfs.identity,
	};

	const rejectionCases = [
		// 1. Symlinks
		[
			{ homeDir: '/u/h-link', explicitRoot: '' },
			/symlinked.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: '/u/home-sym', explicitRoot: '' },
			/symlinked.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[{ explicitRoot: '/u/exp-link' }, /symlinked.*RAN_E2E_SCRATCH_ROOT/i],
		[
			{ explicitRoot: '/u/exp-link/child' },
			/symlinked.*RAN_E2E_SCRATCH_ROOT/i,
		],
		// 2. Non-directories
		[
			{ homeDir: '/u/h-file', explicitRoot: '' },
			/non-directory.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: '/u/file-home', explicitRoot: '' },
			/non-directory.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/exp-file' },
			/non-directory.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/exp-file/child' },
			/non-directory ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		// 3. Unsafe permissions & foreign ownership
		[
			{ homeDir: '/u/h-755', explicitRoot: '' },
			/unsafe permissions.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/dev/exp-755' },
			/unsafe permissions.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/dev/foreign-700' },
			/not owned by current user.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/foreign-parent/scratch' },
			/parent not owned by current user.*RAN_E2E_SCRATCH_ROOT/i,
		],
		// 4. Unsafe parents & ancestors
		[
			{ homeDir: '/u/h-777', explicitRoot: '' },
			/unsafe group\/world-writable parent.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/h-777/scratch' },
			/unsafe group\/world-writable parent.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: '/u/ww-anc/safe', explicitRoot: '' },
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/ww-anc/safe/scratch' },
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: '/u/sticky/safe', explicitRoot: '' },
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/sticky/safe/scratch' },
			/unsafe world-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: '/u/gw-member/safe', explicitRoot: '' },
			/unsafe group-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/gw-member/safe/scratch' },
			/unsafe group-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i,
		],
		// 5. Explicit override inside tmpDir or VCS tree
		[
			{ explicitRoot: '/u/tmp/nested' },
			/temporary directory.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ explicitRoot: '/u/repo/scratch' },
			/VCS working tree.*RAN_E2E_SCRATCH_ROOT/i,
		],
		// 6. UTF-8 socket-path overflow
		[
			{ explicitRoot: multibyteExplicit },
			/Unix socket path length.*UTF-8 bytes.*RAN_E2E_SCRATCH_ROOT/i,
		],
		[
			{ homeDir: multibyteHome, explicitRoot: '' },
			/Unix socket path length.*UTF-8 bytes.*RAN_E2E_SCRATCH_ROOT/i,
		],
	];

	for (const [overrides, pattern] of rejectionCases) {
		assert.throws(
			() => resolveScratchParentDir({ ...opts, ...overrides }),
			pattern
		);
	}

	// Untrusted group-writable ancestor where ACL grants W_OK despite different uid/gid.
	const aclVfs = createVirtualFs({
		onAccess: (p, mode) => p === '/u/gw-acl' && mode === fs.constants.W_OK,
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

	// Verify unchanged modes and ZERO mkdir/chmod calls across all rejection cases.
	for (const untouched of [
		'/u/target',
		'/u/h-755/.ran-e2e',
		'/u/dev/exp-755',
	]) {
		assert.equal(vfs.entries.get(untouched).mode % 0o1000, 0o755);
	}
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);
});

test('resolveScratchParentDir wraps injected EACCES and EPERM errors while preserving original cause and naming RAN_E2E_SCRATCH_ROOT', () => {
	const cases = [
		{
			cause: makeFsError(
				'EACCES',
				"EACCES: permission denied, mkdir '/u/ro/.ran-e2e'"
			),
			hookKey: 'onMkdir',
			setup: (vfs) => vfs.addDir('/u/ro', { mode: 0o500 }),
			args: { homeDir: '/u/ro', explicitRoot: '' },
			pattern:
				/Unable to create default E2E scratch directory.*RAN_E2E_SCRATCH_ROOT/i,
			verifyAfter: (vfs) =>
				assert.equal(vfs.entries.has('/u/ro/.ran-e2e'), false),
		},
		{
			cause: makeFsError(
				'EPERM',
				"EPERM: operation not permitted, chmod '/u/dev/custom'"
			),
			hookKey: 'onChmod',
			setup: (vfs) => vfs.addDir('/u/dev', { mode: 0o755 }),
			args: { homeDir: '/u/dev', explicitRoot: '/u/dev/custom' },
			pattern:
				/Unable to secure permissions on explicit E2E scratch root.*RAN_E2E_SCRATCH_ROOT/i,
		},
		{
			cause: makeFsError(
				'EACCES',
				"EACCES: permission denied, access '/u/dev/.ran-e2e'"
			),
			hookKey: 'onAccess',
			matchPath: '/u/dev/.ran-e2e',
			setup(vfs) {
				vfs.addDir('/u/dev', { mode: 0o755 });
				vfs.addDir('/u/dev/.ran-e2e', { mode: 0o700 });
			},
			args: { homeDir: '/u/dev', explicitRoot: '' },
			pattern:
				/Unable to access default E2E scratch directory.*RAN_E2E_SCRATCH_ROOT/i,
		},
	];

	for (const tc of cases) {
		const vfs = createVirtualFs({
			[tc.hookKey]: (targetPath) => {
				if (!tc.matchPath || targetPath === tc.matchPath) {
					throw tc.cause;
				}
			},
		});
		vfs.addDir('/u', { mode: 0o755, uid: 0, gid: 0 });
		vfs.addDir('/u/tmp', { mode: 0o755, uid: 0, gid: 0 });
		tc.setup(vfs);
		assert.throws(
			() =>
				resolveScratchParentDir({
					tmpDir: '/u/tmp',
					platform: 'linux',
					fsOps: vfs.fsOps,
					processIdentity: vfs.identity,
					...tc.args,
				}),
			(error) => {
				assert.match(error.message, tc.pattern);
				assert.equal(error.cause, tc.cause);
				return true;
			}
		);
		tc.verifyAfter?.(vfs);
	}
});

test('runWpCli forwards optional stdin payload via php://stdin without exposing it in env or argv', () => {
	withTempDir('ran-e2e-wpcli-stdin-', (tmpDir) => {
		const fakeWpCli = path.join(tmpDir, 'fake-wp.php');
		const canaryToken = 'synthetic-stdin-only-token-value';
		fs.writeFileSync(
			fakeWpCli,
			`${String.fromCharCode(60)}?php
$raw       = (string) file_get_contents( 'php://stdin' );
$decoded   = '' !== $raw ? json_decode( $raw, true ) : null;
$canary    = is_array( $decoded ) && is_string( $decoded['secretCanary'] ?? null ) ? $decoded['secretCanary'] : '';
$args      = isset( $argv ) && is_array( $argv ) ? $argv : array();
$env       = getenv();
$argv_blob = implode( "\\n", $args );
$env_blob  = implode( "\\n", is_array( $env ) ? array_merge( array_keys( $env ), array_values( $env ) ) : array() );
echo json_encode( array(
	'stdin'         => $raw,
	'canary'        => $canary,
	'payloadInArgv' => '' !== $raw && str_contains( $argv_blob, $raw ),
	'payloadInEnv'  => '' !== $raw && str_contains( $env_blob, $raw ),
	'canaryInArgv'  => '' !== $canary && str_contains( $argv_blob, $canary ),
	'canaryInEnv'   => '' !== $canary && str_contains( $env_blob, $canary ),
	'hasPath'       => in_array( '--path=' . ${JSON.stringify(tmpDir)}, $args, true ),
) );
`,
			'utf8'
		);

		const phpBin = resolvePhpBin();
		const payload = JSON.stringify({ secretCanary: canaryToken });
		assert.deepEqual(
			JSON.parse(
				runWpCli(tmpDir, ['eval', 'noop'], {
					phpBin,
					wpCliBin: fakeWpCli,
					input: payload,
				})
			),
			{
				stdin: payload,
				canary: canaryToken,
				payloadInArgv: false,
				payloadInEnv: false,
				canaryInArgv: false,
				canaryInEnv: false,
				hasPath: true,
			}
		);
		const withoutInput = JSON.parse(
			runWpCli(tmpDir, ['eval', 'noop'], { phpBin, wpCliBin: fakeWpCli })
		);
		assert.equal(withoutInput.stdin, '');
		assert.equal(withoutInput.canary, '');
		assert.equal(withoutInput.hasPath, true);
	});
});

test('parseLoopbackDbHost accepts loopback TCP/socket targets and rejects remote or malformed hosts', () => {
	for (const [input, expected] of [
		['127.0.0.1:3306', { host: '127.0.0.1', port: 3306, socket: '' }],
		['127.0.0.1', { host: '127.0.0.1', port: 3306, socket: '' }],
		['localhost:3307', { host: 'localhost', port: 3307, socket: '' }],
		[
			'localhost:/tmp/mysql.sock',
			{ host: 'localhost', port: 0, socket: '/tmp/mysql.sock' },
		],
		['[::1]:3306', { host: '::1', port: 3306, socket: '' }],
		['::1', { host: '::1', port: 3306, socket: '' }],
	]) {
		assert.deepEqual(parseLoopbackDbHost(input), expected);
	}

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
	const baseArgs = {
		phpBin: '/usr/bin/php',
		dbHost: '127.0.0.1:3306',
		dbName: 'wordpress_test',
		dbUser: 'root',
		dbPass: 'synthetic-db-secret',
	};
	const seenCalls = [];
	verifyDisposableExternalDatabase({
		...baseArgs,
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
				...baseArgs,
				execFile: () => '12\n',
			}),
		/already contains 12 table\(s\)/
	);

	// Non-loopback host is refused before invoking PHP.
	let invokedForRemote = false;
	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				...baseArgs,
				dbHost: 'db.internal:3306',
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
				...baseArgs,
				execFile: () => {
					throw Object.assign(new Error('exit 2'), {
						stderr: 'connect_error:2002\n',
					});
				},
			}),
		(error) => {
			assert.match(error.message, /connect_error:2002/);
			assert.equal(error.message.includes('synthetic-db-secret'), false);
			return true;
		}
	);
});
