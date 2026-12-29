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
		const out = path.join(tmpDir, 'test-results');
		const missingOut = path.join(tmpDir, 'future-results');
		fs.mkdirSync(out, { recursive: true });
		const symlinkDir = path.join(tmpDir, 'link-to-output');
		const directSymlink = path.join(tmpDir, 'state-symlink.json');
		fs.symlinkSync(out, symlinkDir);
		fs.symlinkSync(path.join(tmpDir, 'real-state.json'), directSymlink);

		const caseInsensitive = { caseInsensitive: true };
		const cases = [
			[out, out, undefined, /directory|Playwright output directory/i],
			[path.join(out, 'runtime-state.json'), out],
			[path.join(out, '..private', 'state.json'), out],
			[path.join(REPO_ROOT, 'test-results', 'nested', 'state.json'), out],
			[
				path.join(tmpDir, 'TEST-RESULTS', 'state.json'),
				out,
				caseInsensitive,
			],
			[
				path.join(tmpDir, 'FUTURE-RESULTS', 'state.json'),
				missingOut,
				caseInsensitive,
			],
			...(process.platform === 'darwin' || process.platform === 'win32'
				? [
						[path.join(tmpDir, 'TEST-RESULTS', 'state.json'), out],
						[
							path.join(tmpDir, 'FUTURE-RESULTS', 'state.json'),
							missingOut,
						],
					]
				: []),
			[path.join(symlinkDir, 'state.json'), out],
			[directSymlink, out, undefined, /symlinked/i],
		];
		for (const [
			candidate,
			dir,
			opts,
			pat = /Playwright output directory/i,
		] of cases) {
			assert.throws(
				() => assertSafeStateFilePath(candidate, dir, opts),
				pat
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
		for (const dir of [artifactsDir, cliOutputDir]) {
			fs.mkdirSync(dir, { recursive: true });
			fs.writeFileSync(
				path.join(dir, 'sentinel.json'),
				'{"keep":true}',
				'utf8'
			);
		}
		const cli = path.join(
			REPO_ROOT,
			'node_modules/@playwright/test/cli.js'
		);
		for (const [args, stateFile] of [
			[['test', '--list'], path.join(artifactsDir, 'sentinel.json')],
			[
				['test', '--list', '--output', cliOutputDir],
				path.join(cliOutputDir, 'sentinel.json'),
			],
		]) {
			const res = spawnSync(process.execPath, [cli, ...args], {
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

const makeFsError = (code, msg) => Object.assign(new Error(msg), { code });
const makeStat = (e) => ({
	mode: e.mode,
	uid: e.uid,
	gid: e.gid,
	isDirectory: () => e.type === 'dir',
	isFile: () => e.type === 'file',
	isSymbolicLink: () => e.type === 'symlink',
});

function hasPosixPermission(entry, mode, id) {
	const perms = entry.mode % 0o1000;
	let triad = perms % 0o10;
	if (id.euid === entry.uid) {
		triad = Math.floor(perms / 0o100);
	} else if (id.egid === entry.gid || id.groups.includes(entry.gid)) {
		triad = Math.floor((perms % 0o100) / 0o10);
	}
	const bit = {
		[fs.constants.R_OK]: 4,
		[fs.constants.W_OK]: 2,
		[fs.constants.X_OK]: 1,
	}[mode];
	return bit ? Math.floor(triad / bit) % 2 === 1 : true;
}

// Deterministic in-memory POSIX filesystem stub for scratch-path unit tests.
function createVirtualFs({
	identity = TEST_IDENTITY,
	onMkdir,
	onChmod,
	onAccess,
} = {}) {
	const entries = new Map([
		['/', { type: 'dir', mode: 0o755, uid: 0, gid: 0 }],
	]);
	const calls = { mkdir: [], chmod: [], access: [] };
	const norm = (p) => path.posix.resolve('/', p);

	const resolve = (targetPath, followFinal) => {
		const normalized = norm(targetPath);
		if (normalized === '/') {
			return { realPath: '/', entry: entries.get('/') };
		}
		const parts = normalized.split('/').filter(Boolean);
		let cur = '/';
		let depth = 0;
		for (let i = 0; i < parts.length; i += 1) {
			const isFinal = i === parts.length - 1;
			const next = cur === '/' ? `/${parts[i]}` : `${cur}/${parts[i]}`;
			const entry = entries.get(next);
			if (!entry) {
				throw makeFsError(
					'ENOENT',
					`ENOENT: no such file or directory, '${next}'`
				);
			}
			if (entry.type === 'symlink' && (!isFinal || followFinal)) {
				if (++depth > 20) {
					throw makeFsError(
						'ELOOP',
						`ELOOP: too many symbolic links, '${next}'`
					);
				}
				const target = path.posix.resolve(cur, entry.target);
				const rest = parts.slice(i + 1);
				const redirected =
					rest.length > 0 ? path.posix.join(target, ...rest) : target;
				parts.splice(
					0,
					parts.length,
					...norm(redirected).split('/').filter(Boolean)
				);
				cur = '/';
				i = -1;
				continue;
			}
			if (!isFinal && entry.type !== 'dir') {
				throw makeFsError(
					'ENOTDIR',
					`ENOTDIR: not a directory, '${next}'`
				);
			}
			cur = next;
		}
		return { realPath: cur, entry: entries.get(cur) };
	};

	const addDir = (
		dirPath,
		{ mode = 0o755, uid = identity.uid, gid = identity.egid } = {}
	) => {
		const normalized = norm(dirPath);
		const parts = normalized.split('/').filter(Boolean);
		let cur = '/';
		for (let i = 0; i < parts.length; i += 1) {
			cur = cur === '/' ? `/${parts[i]}` : `${cur}/${parts[i]}`;
			const isLeaf = i === parts.length - 1;
			if (!entries.has(cur) || isLeaf) {
				entries.set(cur, {
					type: 'dir',
					mode: isLeaf ? mode : 0o755,
					uid: isLeaf ? uid : 0,
					gid: isLeaf ? gid : 0,
				});
			}
		}
		return normalized;
	};
	const addLeaf = (target, entry) => {
		const normalized = norm(target);
		const parent = path.posix.dirname(normalized);
		if (!entries.has(parent)) {
			addDir(parent);
		}
		entries.set(normalized, entry);
		return normalized;
	};
	const addFile = (p, opts = {}) =>
		addLeaf(p, {
			type: 'file',
			mode: opts.mode ?? 0o644,
			uid: opts.uid ?? identity.uid,
			gid: opts.gid ?? identity.egid,
		});
	const addSymlink = (p, target, opts = {}) =>
		addLeaf(p, {
			type: 'symlink',
			target,
			mode: 0o777,
			uid: opts.uid ?? identity.uid,
			gid: opts.gid ?? identity.egid,
		});

	const realpathSync = (p) => resolve(p, true).realPath;
	realpathSync.native = realpathSync;

	const fsOps = {
		constants: fs.constants,
		lstatSync: (p) => makeStat(resolve(p, false).entry),
		statSync: (p) => makeStat(resolve(p, true).entry),
		realpathSync,
		mkdirSync: (target, options = {}) => {
			const p = norm(target);
			calls.mkdir.push({ path: p, options });
			onMkdir?.(p, options);
			const parent = path.posix.dirname(p);
			if (!options.recursive && !entries.has(parent)) {
				throw makeFsError(
					'ENOENT',
					`ENOENT: missing parent '${parent}'`
				);
			}
			addDir(p, { mode: options.mode ?? 0o755 });
		},
		chmodSync: (target, mode) => {
			const p = norm(target);
			calls.chmod.push({ path: p, mode });
			onChmod?.(p, mode);
			const { realPath, entry } = resolve(p, true);
			entries.set(realPath, { ...entry, mode });
		},
		accessSync: (target, mode = fs.constants.F_OK) => {
			const p = norm(target);
			calls.access.push({ path: p, mode });
			if (onAccess?.(p, mode) === true) {
				return;
			}
			if (!hasPosixPermission(resolve(p, true).entry, mode, identity)) {
				throw makeFsError(
					'EACCES',
					`EACCES: permission denied, access '${p}'`
				);
			}
		},
	};
	const seedDirs = (specs) => {
		for (const s of specs) {
			if (typeof s === 'string') {
				addDir(s);
			} else {
				addDir(s[0], s[1]);
			}
		}
	};
	const runResolve = (overrides) =>
		resolveScratchParentDir({
			tmpDir: '/u/tmp',
			platform: 'linux',
			fsOps,
			processIdentity: identity,
			...overrides,
		});

	return {
		fsOps,
		entries,
		calls,
		identity,
		addDir,
		addFile,
		addSymlink,
		seedDirs,
		runResolve,
		resetCalls() {
			calls.mkdir.length = 0;
			calls.chmod.length = 0;
			calls.access.length = 0;
		},
	};
}

const ROOT_OWNED = { mode: 0o755, uid: 0, gid: 0 };

test('resolveScratchParentDir prepares private 0700 default and override directories and fails early on invalid defaults without /tmp fallback', () => {
	const vfs = createVirtualFs();
	const longHome = `/u/${'a'.repeat(70)}`;
	vfs.seedDirs([
		['/u', ROOT_OWNED],
		'/u/dev',
		['/tmp', { mode: 0o1777, uid: 0, gid: 0 }],
		'/tmp/u',
		'/u/git-home/.git',
		'/u/git-home',
		longHome,
	]);

	// 1. Default 0700 creation and idempotent re-run.
	assert.equal(
		vfs.runResolve({ tmpDir: '/tmp', homeDir: '/u/dev', explicitRoot: '' }),
		'/u/dev/.ran-e2e'
	);
	assert.equal(vfs.entries.get('/u/dev/.ran-e2e').mode % 0o1000, 0o700);
	assert.equal(vfs.calls.mkdir.length, 1);
	assert.equal(vfs.calls.chmod.length, 1);
	assert.equal(vfs.calls.chmod[0].mode, 0o700);

	vfs.resetCalls();
	assert.equal(
		vfs.runResolve({ tmpDir: '/tmp', homeDir: '/u/dev', explicitRoot: '' }),
		'/u/dev/.ran-e2e'
	);
	assert.equal(vfs.calls.mkdir.length, 0);
	assert.equal(vfs.calls.chmod.length, 0);

	// 2. Explicit override succeeds even when default home is invalid.
	vfs.resetCalls();
	assert.equal(
		vfs.runResolve({
			tmpDir: '/tmp',
			homeDir: longHome,
			explicitRoot: '/u/dev/custom',
		}),
		'/u/dev/custom'
	);
	assert.equal(vfs.entries.get('/u/dev/custom').mode % 0o1000, 0o700);
	assert.equal(vfs.calls.mkdir.length, 1);
	assert.equal(vfs.calls.chmod.length, 1);

	// 3. Trusted host group-writable ancestor (root:admin 0775, W_OK denied) is allowed.
	vfs.seedDirs([['/h', { mode: 0o775, uid: 0, gid: 80 }], '/h/dev']);
	assert.equal(
		vfs.runResolve({ tmpDir: '/tmp', homeDir: '/h/dev', explicitRoot: '' }),
		'/h/dev/.ran-e2e'
	);
	assert.equal(vfs.entries.get('/h/dev/.ran-e2e').mode % 0o1000, 0o700);

	// 4. Fail-early default scratch rejection (no silent /tmp fallback).
	vfs.seedDirs([['/var/tmp-priv', ROOT_OWNED], '/var/tmp-priv/u']);
	vfs.resetCalls();

	for (const [overrides, fragment, forbiddenPath] of [
		[{ homeDir: '' }, ''],
		[{ homeDir: 'relative/home' }, ''],
		[{ homeDir: '/u/missing-home' }, 'does not exist.*'],
		[
			{ homeDir: '/tmp/u' },
			'(?:temporary directory|unsafe world-writable ancestor).*',
			'/tmp/u/.ran-e2e',
		],
		[
			{ tmpDir: '/var/tmp-priv', homeDir: '/var/tmp-priv/u' },
			'temporary directory.*',
			'/var/tmp-priv/u/.ran-e2e',
		],
		[
			{ homeDir: '/u/git-home' },
			'VCS working tree.*',
			'/u/git-home/.ran-e2e',
		],
		[
			{ homeDir: longHome },
			'Unix socket path length.*',
			`${longHome}/.ran-e2e`,
		],
	]) {
		assert.throws(
			() =>
				vfs.runResolve({
					tmpDir: '/tmp',
					explicitRoot: '',
					...overrides,
				}),
			new RegExp(`${fragment}RAN_E2E_SCRATCH_ROOT`, 'i')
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
	const multibyteExplicit = `/u/dev/${'中'.repeat(20)}`;
	const multibyteHome = `/u/${'中'.repeat(18)}`;
	vfs.seedDirs([
		['/u', ROOT_OWNED],
		'/u/dev',
		'/u/tmp',
		'/u/target',
		'/u/h-link',
		'/u/h-file',
		'/u/h-755/.ran-e2e',
		'/u/h-755',
		'/u/dev/exp-755',
		['/u/dev/foreign-700', { mode: 0o700, uid: 999, gid: 999 }],
		['/u/foreign-parent', { mode: 0o755, uid: 999, gid: 999 }],
		['/u/h-777', { mode: 0o777 }],
		['/u/ww-anc', { mode: 0o777, uid: 0, gid: 0 }],
		'/u/ww-anc/safe',
		['/u/sticky', { mode: 0o1777, uid: 0, gid: 0 }],
		'/u/sticky/safe',
		['/u/gw-member', { mode: 0o775, uid: 0, gid: 20 }],
		'/u/gw-member/safe',
		'/u/repo/.git',
		'/u/repo',
		multibyteHome,
	]);
	vfs.addSymlink('/u/h-link/.ran-e2e', '/u/target');
	vfs.addSymlink('/u/home-sym', '/u/dev');
	vfs.addSymlink('/u/exp-link', '/u/target');
	vfs.addFile('/u/h-file/.ran-e2e');
	vfs.addFile('/u/file-home');
	vfs.addFile('/u/exp-file');

	for (const sample of [
		`${multibyteExplicit}/run-123456/mysql-data/mysql.sock`,
		`${multibyteHome}/.ran-e2e/run-123456/mysql-data/mysql.sock`,
	]) {
		assert.ok(sample.length <= 95);
		assert.ok(Buffer.byteLength(sample, 'utf8') >= 96);
	}

	const bothModes = (base, frag) => [
		[{ homeDir: base, explicitRoot: '' }, frag],
		[{ explicitRoot: `${base}/scratch` }, frag],
	];
	const cases = [
		// 1. Symlinks
		[{ homeDir: '/u/h-link', explicitRoot: '' }, 'symlinked'],
		[{ homeDir: '/u/home-sym', explicitRoot: '' }, 'symlinked'],
		[{ explicitRoot: '/u/exp-link' }, 'symlinked'],
		[{ explicitRoot: '/u/exp-link/child' }, 'symlinked'],
		// 2. Non-directories
		[{ homeDir: '/u/h-file', explicitRoot: '' }, 'non-directory'],
		[{ homeDir: '/u/file-home', explicitRoot: '' }, 'non-directory'],
		[{ explicitRoot: '/u/exp-file' }, 'non-directory'],
		[{ explicitRoot: '/u/exp-file/child' }, 'non-directory ancestor'],
		// 3. Unsafe permissions & foreign ownership
		[{ homeDir: '/u/h-755', explicitRoot: '' }, 'unsafe permissions'],
		[{ explicitRoot: '/u/dev/exp-755' }, 'unsafe permissions'],
		[{ explicitRoot: '/u/dev/foreign-700' }, 'not owned by current user'],
		[
			{ explicitRoot: '/u/foreign-parent/scratch' },
			'parent not owned by current user',
		],
		// 4. Unsafe parents & ancestors (both default home & explicit root)
		...bothModes('/u/h-777', 'unsafe group/world-writable parent'),
		...bothModes('/u/ww-anc/safe', 'unsafe world-writable ancestor'),
		...bothModes('/u/sticky/safe', 'unsafe world-writable ancestor'),
		...bothModes('/u/gw-member/safe', 'unsafe group-writable ancestor'),
		// 5. Explicit override inside tmpDir or VCS tree
		[{ explicitRoot: '/u/tmp/nested' }, 'temporary directory'],
		[{ explicitRoot: '/u/repo/scratch' }, 'VCS working tree'],
		// 6. UTF-8 socket-path overflow
		[
			{ explicitRoot: multibyteExplicit },
			'Unix socket path length.*UTF-8 bytes',
		],
		[
			{ homeDir: multibyteHome, explicitRoot: '' },
			'Unix socket path length.*UTF-8 bytes',
		],
	];
	for (const [overrides, frag] of cases) {
		assert.throws(
			() => vfs.runResolve({ homeDir: '/u/dev', ...overrides }),
			new RegExp(`${frag}.*RAN_E2E_SCRATCH_ROOT`, 'i')
		);
	}

	// Untrusted group-writable ancestor where ACL grants W_OK despite different uid/gid.
	const aclVfs = createVirtualFs({
		onAccess: (p, mode) => p === '/u/gw-acl' && mode === fs.constants.W_OK,
	});
	aclVfs.seedDirs([
		['/u', ROOT_OWNED],
		['/u/tmp', ROOT_OWNED],
		['/u/gw-acl', { mode: 0o775, uid: 0, gid: 80 }],
		'/u/gw-acl/safe',
	]);
	assert.throws(
		() =>
			aclVfs.runResolve({ homeDir: '/u/gw-acl/safe', explicitRoot: '' }),
		/unsafe group-writable ancestor.*RAN_E2E_SCRATCH_ROOT/i
	);
	assert.equal(aclVfs.calls.mkdir.length, 0);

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
			dirs: [['/u/ro', { mode: 0o500 }]],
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
			dirs: ['/u/dev'],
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
			dirs: ['/u/dev', ['/u/dev/.ran-e2e', { mode: 0o700 }]],
			args: { homeDir: '/u/dev', explicitRoot: '' },
			pattern:
				/Unable to access default E2E scratch directory.*RAN_E2E_SCRATCH_ROOT/i,
		},
	];
	for (const tc of cases) {
		const vfs = createVirtualFs({
			[tc.hookKey]: (target) => {
				if (!tc.matchPath || target === tc.matchPath) {
					throw tc.cause;
				}
			},
		});
		vfs.seedDirs([['/u', ROOT_OWNED], ['/u/tmp', ROOT_OWNED], ...tc.dirs]);
		assert.throws(
			() => vfs.runResolve(tc.args),
			(err) => {
				assert.match(err.message, tc.pattern);
				assert.equal(err.cause, tc.cause);
				return true;
			}
		);
		tc.verifyAfter?.(vfs);
	}
});

test('runWpCli forwards optional stdin payload via php://stdin without exposing it in env or argv', () => {
	withTempDir('ran-e2e-wpcli-stdin-', (tmpDir) => {
		const fakeWpCli = path.join(tmpDir, 'fake-wp.php');
		const canary = 'synthetic-stdin-only-token-value';
		fs.writeFileSync(
			fakeWpCli,
			`${String.fromCharCode(60)}?php
$raw = (string) file_get_contents( 'php://stdin' );
$dec = '' !== $raw ? json_decode( $raw, true ) : null;
$can = is_array( $dec ) && is_string( $dec['secretCanary'] ?? null ) ? $dec['secretCanary'] : '';
$args = isset( $argv ) && is_array( $argv ) ? $argv : array();
$env = getenv();
$argv_blob = implode( "\\n", $args );
$env_blob = implode( "\\n", is_array( $env ) ? array_merge( array_keys( $env ), array_values( $env ) ) : array() );
echo json_encode( array(
	'stdin' => $raw, 'canary' => $can,
	'payloadInArgv' => '' !== $raw && str_contains( $argv_blob, $raw ),
	'payloadInEnv' => '' !== $raw && str_contains( $env_blob, $raw ),
	'canaryInArgv' => '' !== $can && str_contains( $argv_blob, $can ),
	'canaryInEnv' => '' !== $can && str_contains( $env_blob, $can ),
	'hasPath' => in_array( '--path=' . ${JSON.stringify(tmpDir)}, $args, true ),
) );`,
			'utf8'
		);

		const phpBin = resolvePhpBin();
		const payload = JSON.stringify({ secretCanary: canary });
		const run = (input) =>
			JSON.parse(
				runWpCli(tmpDir, ['eval', 'noop'], {
					phpBin,
					wpCliBin: fakeWpCli,
					...(input ? { input } : {}),
				})
			);

		assert.deepEqual(run(payload), {
			stdin: payload,
			canary,
			payloadInArgv: false,
			payloadInEnv: false,
			canaryInArgv: false,
			canaryInEnv: false,
			hasPath: true,
		});
		const withoutInput = run();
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
	const base = {
		phpBin: '/usr/bin/php',
		dbHost: '127.0.0.1:3306',
		dbName: 'wordpress_test',
		dbUser: 'root',
		dbPass: 'synthetic-db-secret',
	};
	const calls = [];
	verifyDisposableExternalDatabase({
		...base,
		execFile: (bin, args, options) => {
			calls.push({ bin, args, options });
			return '0\n';
		},
	});
	assert.equal(calls.length, 1);
	assert.equal(calls[0].bin, '/usr/bin/php');
	assert.equal(
		calls[0].args.join(' ').includes('synthetic-db-secret'),
		false
	);
	assert.deepEqual(
		{
			host: calls[0].options.env.RAN_E2E_PROBE_DB_HOST,
			port: calls[0].options.env.RAN_E2E_PROBE_DB_PORT,
			name: calls[0].options.env.RAN_E2E_PROBE_DB_NAME,
			pass: calls[0].options.env.RAN_E2E_PROBE_DB_PASS,
		},
		{
			host: '127.0.0.1',
			port: '3306',
			name: 'wordpress_test',
			pass: 'synthetic-db-secret',
		}
	);

	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				...base,
				execFile: () => '12\n',
			}),
		/already contains 12 table\(s\)/
	);

	let invokedForRemote = false;
	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				...base,
				dbHost: 'db.internal:3306',
				execFile: () => {
					invokedForRemote = true;
					return '0';
				},
			}),
		/non-loopback/i
	);
	assert.equal(invokedForRemote, false);

	assert.throws(
		() =>
			verifyDisposableExternalDatabase({
				...base,
				execFile: () => {
					throw Object.assign(new Error('exit 2'), {
						stderr: 'connect_error:2002\n',
					});
				},
			}),
		(err) => {
			assert.match(err.message, /connect_error:2002/);
			assert.equal(err.message.includes('synthetic-db-secret'), false);
			return true;
		}
	);
});
