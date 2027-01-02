/**
 * Disposable WordPress, MySQL, and loopback server lifecycle for Playwright E2E.
 *
 * Encapsulates all verified #1046 harness requirements:
 * 1. Isolated process-group spawning with error-listener attachment, -PGID
 *    teardown, exit confirmation (including socket-only mysqld), and TCP port
 *    release verification.
 * 2. Explicit PHP 8.3/8.4 selection and 512M memory_limit for WP-CLI invocations.
 * 3. Relative Unix socket (--socket=./mysql.sock) and MYSQLD_BIN override on macOS.
 * 4. Loopback wp-router.php (204 /favicon.ico + clean permalinks), provider stub,
 *    and fail-closed MU-plugin with monotonic heartbeat counter.
 * 5. Both verified existing-site reuse (with full wp-config.php + MU-plugin
 *    restore on teardown/failure) and self-bootstrap from the repository's
 *    verified release ZIP without overwriting or deleting pre-existing build/.
 * 6. Zero credentials persisted into runtime-state.json or artifact files.
 */

import { execFileSync, spawn } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HELPERS_DIR = path.dirname(fileURLToPath(import.meta.url));
export const REPO_ROOT = path.resolve(HELPERS_DIR, '../../..');

export const DEFAULT_ARTIFACTS_DIR = path.resolve(
	REPO_ROOT,
	process.env.RAN_E2E_ARTIFACTS_DIR || 'test-results'
);
const REPO_STATE_HASH = crypto
	.createHash('sha256')
	.update(REPO_ROOT)
	.digest('hex')
	.slice(0, 12);
export const STATE_FILE = process.env.RAN_E2E_STATE_FILE
	? path.resolve(process.env.RAN_E2E_STATE_FILE)
	: path.join(os.tmpdir(), `ran-booster-e2e-state-${REPO_STATE_HASH}.json`);

function realpathNative(targetPath, fsOps = fs) {
	if (typeof fsOps.realpathSync?.native === 'function') {
		return fsOps.realpathSync.native(targetPath);
	}
	return fsOps.realpathSync(targetPath);
}

/**
 * Resolve the canonical path by walking up to the nearest existing ancestor
 * using realpathSync.native so on-disk casing is preserved on macOS/Windows.
 *
 * @param {string} targetPath Path to canonicalize.
 * @param {Object} [fsOps=fs] Filesystem operations implementation.
 * @return {string} Canonicalized absolute path.
 */
export function resolveCanonicalPath(targetPath, fsOps = fs) {
	const resolved = path.resolve(targetPath);
	const missingSegments = [];
	let cursor = resolved;
	for (;;) {
		const stat = lstatIfExists(cursor, fsOps);
		if (stat) {
			const realBase = realpathNative(cursor, fsOps);
			return missingSegments.length > 0
				? path.join(realBase, ...missingSegments.reverse())
				: realBase;
		}
		const parent = path.dirname(cursor);
		if (parent === cursor) {
			return resolved;
		}
		missingSegments.push(path.basename(cursor));
		cursor = parent;
	}
}

/**
 * Return whether `candidate` equals or lies inside `container`.
 *
 * @param {string}  candidate                 Canonical candidate path.
 * @param {string}  container                 Canonical container directory.
 * @param {Object}  [options]                 Comparison options.
 * @param {boolean} [options.caseInsensitive] Use case-insensitive matching.
 * @return {boolean} True when `candidate` is the same path or within `container`.
 */
export function isSameOrWithin(
	candidate,
	container,
	{
		caseInsensitive = process.platform === 'darwin' ||
			process.platform === 'win32',
	} = {}
) {
	const normCandidate = caseInsensitive ? candidate.toLowerCase() : candidate;
	const normContainer = caseInsensitive ? container.toLowerCase() : container;
	const rel = path.relative(normContainer, normCandidate);
	const isOutside =
		rel === '..' || rel.startsWith(`..${path.sep}`) || path.isAbsolute(rel);
	return !isOutside;
}

function extractCliOutputDirs(argv = process.argv) {
	const dirs = [];
	for (let i = 0; i < argv.length; i += 1) {
		const arg = argv[i];
		if (arg === '--output' && i + 1 < argv.length) {
			dirs.push(path.resolve(argv[i + 1]));
			i += 1;
		} else if (arg.startsWith('--output=')) {
			const value = arg.slice('--output='.length);
			if (value) {
				dirs.push(path.resolve(value));
			}
		}
	}
	return dirs;
}

/**
 * Refuse state file paths that are symlinks, directories, or overlap Playwright's
 * auto-cleaned output directory (directly, via symlinked ancestors, via CLI
 * --output overrides, or via differing case on case-insensitive filesystems).
 *
 * @param {string}   [stateFilePath=STATE_FILE]        Candidate state file path.
 * @param {string}   [outputDir=DEFAULT_ARTIFACTS_DIR] Playwright output directory.
 * @param {Object}   [options]                         Optional validation overrides.
 * @param {string[]} [options.extraOutputDirs]         Additional forbidden output directories.
 * @param {boolean}  [options.caseInsensitive]         Force case-insensitive containment matching.
 */
export function assertSafeStateFilePath(
	stateFilePath = STATE_FILE,
	outputDir = DEFAULT_ARTIFACTS_DIR,
	{
		extraOutputDirs = extractCliOutputDirs(),
		caseInsensitive = process.platform === 'darwin' ||
			process.platform === 'win32',
	} = {}
) {
	const resolvedState = path.resolve(stateFilePath);
	const existing = lstatIfExists(resolvedState);
	if (existing && existing.isSymbolicLink()) {
		throw new Error(
			`Refusing symlinked E2E state file path: ${resolvedState}`
		);
	}
	if (existing && existing.isDirectory()) {
		throw new Error(
			`Refusing directory as E2E state file path: ${resolvedState}`
		);
	}

	const canonicalState = resolveCanonicalPath(resolvedState);
	const forbiddenDirs = [
		resolveCanonicalPath(outputDir),
		resolveCanonicalPath(path.resolve(REPO_ROOT, 'test-results')),
		...extraOutputDirs.map((dir) => resolveCanonicalPath(dir)),
	];
	for (const forbiddenDir of forbiddenDirs) {
		if (isSameOrWithin(canonicalState, forbiddenDir, { caseInsensitive })) {
			throw new Error(
				`Refusing E2E state file inside Playwright output directory (${forbiddenDir}): ${resolvedState}`
			);
		}
	}
}

/**
 * Atomically persist JSON to disk via an exclusive 0600 sibling temp file,
 * fsync, and rename so interruptions never leave a truncated state file.
 *
 * @param {string} filePath Target JSON file path.
 * @param {Object} data     Serializable JSON payload.
 */
export function writeJsonAtomic(filePath, data) {
	const resolved = path.resolve(filePath);
	const existing = lstatIfExists(resolved);
	if (existing && existing.isSymbolicLink()) {
		throw new Error(`Refusing atomic write to symlinked path: ${resolved}`);
	}
	const dir = path.dirname(resolved);
	fs.mkdirSync(dir, { recursive: true });
	const tmpPath = path.join(
		dir,
		`.${path.basename(resolved)}.${process.pid}.${crypto.randomBytes(6).toString('hex')}.tmp`
	);
	const payload = JSON.stringify(data, null, 2);
	let fd = null;
	try {
		fd = fs.openSync(tmpPath, 'wx', 0o600);
		fs.writeFileSync(fd, payload, 'utf8');
		fs.fsyncSync(fd);
		fs.closeSync(fd);
		fd = null;
		fs.renameSync(tmpPath, resolved);
	} catch (error) {
		if (fd !== null) {
			try {
				fs.closeSync(fd);
			} catch {
				// Best-effort close on failure.
			}
		}
		try {
			fs.unlinkSync(tmpPath);
		} catch {
			// Best-effort temp cleanup without disturbing existing target file.
		}
		throw error;
	}
}

const DISPOSABLE_MARKER = '.ran-booster-disposable-test-site';
const DISPOSABLE_MARKER_CONTENT = 'RAN Booster disposable test site';

/**
 * Resolve a clean PHP CLI binary, preferring PHP 8.3/8.4 over PHP 8.5+ locally
 * when WP-CLI 2.12 deprecation notices would otherwise pollute stdout.
 *
 * @return {string} Absolute or PATH-resolvable PHP binary path.
 */
export function resolvePhpBin() {
	if (process.env.RAN_E2E_PHP_BIN) {
		return process.env.RAN_E2E_PHP_BIN;
	}
	if (process.env.PHP_BIN) {
		return process.env.PHP_BIN;
	}

	const defaultPhp = which('php');
	if (defaultPhp) {
		const minor = readPhpMajorMinor(defaultPhp);
		if (minor === '8.3' || minor === '8.4') {
			return defaultPhp;
		}
	}

	const preferredCandidates = [
		'/opt/homebrew/opt/php@8.3/bin/php',
		'/usr/local/opt/php@8.3/bin/php',
		'/opt/homebrew/opt/php@8.4/bin/php',
		'/usr/local/opt/php@8.4/bin/php',
	];
	for (const candidate of preferredCandidates) {
		if (isExecutableFile(candidate)) {
			return candidate;
		}
	}

	if (defaultPhp) {
		return defaultPhp;
	}
	throw new Error('Could not find a PHP CLI binary.');
}

/**
 * Resolve the WP-CLI binary path.
 *
 * @return {string} Path to the wp executable.
 */
export function resolveWpCliBin() {
	const candidate = process.env.WP_CLI_BIN || 'wp';
	const resolved = which(candidate);
	if (!resolved) {
		throw new Error(`Could not find WP-CLI binary (${candidate}).`);
	}
	return resolved;
}

/**
 * Resolve a local mysqld binary for self-bootstrapped runs without an external DB.
 *
 * @return {string} Path to mysqld.
 */
export function resolveMysqldBin() {
	if (process.env.MYSQLD_BIN) {
		if (!isExecutableFile(process.env.MYSQLD_BIN)) {
			throw new Error(
				`MYSQLD_BIN is not executable: ${process.env.MYSQLD_BIN}`
			);
		}
		return process.env.MYSQLD_BIN;
	}

	const localServiceRoots = [
		'/Applications/Local.app/Contents/Resources/extraResources/lightning-services',
		path.join(
			os.homedir(),
			'Library/Application Support/Local/lightning-services'
		),
	];
	for (const root of localServiceRoots) {
		const detected = findLocalMysql84(root);
		if (detected) {
			return detected;
		}
	}

	const onPath = which('mysqld');
	if (onPath) {
		return onPath;
	}
	throw new Error(
		'Could not find mysqld. Set MYSQLD_BIN or provide RAN_E2E_DB_HOST for an existing MySQL service.'
	);
}

/**
 * Invoke WP-CLI through the resolved PHP binary with memory_limit=512M.
 *
 * @param {string}        wpPath             Target WordPress root directory.
 * @param {string[]}      args               WP-CLI arguments (without --path).
 * @param {Object}        [options]          Optional overrides (env, input, phpBin, wpCliBin).
 * @param {Object}        [options.env]      Extra non-sensitive environment variables.
 * @param {string|Buffer} [options.input]    Optional stdin payload (avoids env/argv exposure).
 * @param {string}        [options.phpBin]   Explicit PHP binary path override.
 * @param {string}        [options.wpCliBin] Explicit WP-CLI binary path override.
 * @return {string} Trimmed stdout from WP-CLI.
 */
export function runWpCli(wpPath, args, options = {}) {
	const phpBin = options.phpBin || resolvePhpBin();
	const wpCliBin = options.wpCliBin || resolveWpCliBin();
	const memoryLimit = process.env.RAN_E2E_WP_CLI_MEMORY_LIMIT || '512M';
	const fullArgs = [
		'-d',
		`memory_limit=${memoryLimit}`,
		wpCliBin,
		...args,
		`--path=${wpPath}`,
	];
	const hasInput = options.input !== undefined && options.input !== null;
	const execOptions = {
		encoding: 'utf8',
		env: { ...process.env, ...(options.env || {}) },
		stdio: [hasInput ? 'pipe' : 'ignore', 'pipe', 'pipe'],
	};
	if (hasInput) {
		execOptions.input = options.input;
	}
	return execFileSync(phpBin, fullArgs, execOptions).trim();
}

/**
 * Read the active runtime state written by globalSetup.
 *
 * @return {Object} Runtime environment descriptor.
 */
export function readRuntimeState() {
	if (!fs.existsSync(STATE_FILE)) {
		throw new Error(
			`E2E runtime state file is missing (${STATE_FILE}). Did globalSetup run?`
		);
	}
	return JSON.parse(fs.readFileSync(STATE_FILE, 'utf8'));
}

/**
 * Return whether the active E2E runtime is a fresh harness-owned WordPress
 * instance created by self-bootstrap with its own freshly initialized local
 * database (as opposed to an attached existing site or external DB).
 *
 * @param {Object} [state] Runtime environment descriptor.
 * @return {boolean} True only for harness-owned self-bootstrapped instances with a fresh local DB.
 */
export function isHarnessOwnedSite(state = readRuntimeState()) {
	return (
		state?.mode === 'self-bootstrap' &&
		state?.harnessOwned === true &&
		state?.dbOwned === true
	);
}

/**
 * Allocate an ephemeral free TCP port on 127.0.0.1.
 *
 * @return {Promise<number>} Available high port.
 */
export async function allocatePort() {
	return new Promise((resolve, reject) => {
		const server = net.createServer();
		server.unref();
		server.on('error', reject);
		server.listen(0, '127.0.0.1', () => {
			const address = server.address();
			const port =
				typeof address === 'object' && address ? address.port : 0;
			server.close((closeError) => {
				if (closeError) {
					reject(closeError);
					return;
				}
				resolve(port);
			});
		});
	});
}

/**
 * Spawn a child process in its own process group so teardown can signal -PGID.
 * Attaches an error handler before resolving on 'spawn' so missing binaries
 * reject cleanly without an unhandled Node error event.
 *
 * @param {string}   command Executable path.
 * @param {string[]} args    Command arguments.
 * @param {Object}   options Spawn options (cwd, env, logFile).
 * @return {Promise<{ pid: number }>} Spawned process handle.
 */
export async function spawnProcessGroup(command, args, options = {}) {
	const logFd = options.logFile
		? fs.openSync(options.logFile, 'a')
		: 'ignore';
	try {
		return await new Promise((resolve, reject) => {
			const child = spawn(command, args, {
				cwd: options.cwd || REPO_ROOT,
				env: { ...process.env, ...(options.env || {}) },
				detached: true,
				stdio: ['ignore', logFd, logFd],
			});
			const onError = (error) => {
				reject(
					new Error(
						`Failed to spawn process group for ${command}: ${error.message}`
					)
				);
			};
			child.once('error', onError);
			child.once('spawn', () => {
				child.off('error', onError);
				child.unref();
				if (!child.pid) {
					reject(
						new Error(
							`Spawned process for ${command} did not report a PID.`
						)
					);
					return;
				}
				resolve({ pid: child.pid });
			});
		});
	} finally {
		if (typeof logFd === 'number') {
			fs.closeSync(logFd);
		}
	}
}

/**
 * Terminate an entire process group (-PGID) and verify both process-group exit
 * (including socket-only daemons such as mysqld) and optional TCP port release.
 *
 * @param {number} pid    Process group leader PID.
 * @param {number} [port] Optional TCP port to confirm closed.
 * @return {Promise<void>} Resolves once the process group exits and port closes.
 */
export async function killProcessGroup(pid, port = 0) {
	if (!pid || pid <= 0) {
		return;
	}
	signalGroup(pid, 'SIGTERM');
	let exited = await waitForCondition(
		() => !isProcessGroupAlive(pid),
		5000,
		100
	);
	if (!exited) {
		signalGroup(pid, 'SIGKILL');
		exited = await waitForCondition(
			() => !isProcessGroupAlive(pid),
			3000,
			100
		);
	}
	if (!exited) {
		throw new Error(
			`Process group ${pid} remained alive after SIGTERM and SIGKILL.`
		);
	}
	if (port > 0) {
		const released = await waitForCondition(
			async () => !(await isTcpPortOpen(port)),
			5000,
			100
		);
		if (!released) {
			throw new Error(
				`Port 127.0.0.1:${port} remained open after killing process group ${pid}.`
			);
		}
	}
}

const MAX_MYSQL_SOCKET_PATH_LENGTH = 96;
const SCRATCH_ROOT_HINT =
	'Set RAN_E2E_SCRATCH_ROOT to a short, private 0700 directory outside temporary and VCS directories.';

function isDarwinSystemRootSymlink(
	cursor,
	{ platform = process.platform, fsOps = fs } = {}
) {
	if (platform !== 'darwin' || (cursor !== '/tmp' && cursor !== '/var')) {
		return false;
	}
	try {
		return realpathNative(cursor, fsOps) === `/private${cursor}`;
	} catch {
		return false;
	}
}

function assertNoSymlinkInScratchPath(
	resolvedPath,
	label,
	{ platform = process.platform, fsOps = fs } = {}
) {
	let cursor = resolvedPath;
	for (;;) {
		const stat = lstatIfExists(cursor, fsOps, { ignoreNotDir: true });
		if (stat) {
			if (
				stat.isSymbolicLink() &&
				!isDarwinSystemRootSymlink(cursor, { platform, fsOps })
			) {
				throw new Error(
					`Refusing symlinked ${label}: ${cursor}. ${SCRATCH_ROOT_HINT}`
				);
			}
			if (
				cursor !== resolvedPath &&
				!stat.isDirectory() &&
				!stat.isSymbolicLink()
			) {
				throw new Error(
					`Refusing non-directory ancestor for ${label}: ${cursor}. ${SCRATCH_ROOT_HINT}`
				);
			}
		}
		const parent = path.dirname(cursor);
		if (parent === cursor) {
			return;
		}
		cursor = parent;
	}
}

function sampleMysqlSocketPath(scratchParentDir) {
	return path.join(
		scratchParentDir,
		'run-123456',
		'mysql-data',
		'mysql.sock'
	);
}

function mysqlSocketPathByteLength(scratchParentDir) {
	return Buffer.byteLength(sampleMysqlSocketPath(scratchParentDir), 'utf8');
}

function permissionBits(mode) {
	return mode % 0o1000;
}

function modeOctalString(mode) {
	return (mode % 0o10000).toString(8);
}

function hasGroupOrWorldPermissions(mode) {
	return permissionBits(mode) % 0o100 !== 0;
}

function isWorldWritable(mode) {
	const worldBits = permissionBits(mode) % 0o10;
	return Math.floor(worldBits / 2) % 2 === 1;
}

function isGroupWritable(mode) {
	const groupBits = Math.floor((permissionBits(mode) % 0o100) / 0o10);
	return Math.floor(groupBits / 2) % 2 === 1;
}

function isGroupOrWorldWritable(mode) {
	return isGroupWritable(mode) || isWorldWritable(mode);
}

function isTrustedHostGroupBoundary(
	dirPath,
	stat,
	{ fsOps = fs, processIdentity = null } = {}
) {
	const geteuid = processIdentity?.geteuid ?? process.geteuid;
	const getegid = processIdentity?.getegid ?? process.getegid;
	const getgroups = processIdentity?.getgroups ?? process.getgroups;
	if (
		typeof geteuid !== 'function' ||
		typeof getegid !== 'function' ||
		typeof getgroups !== 'function'
	) {
		return false;
	}
	const effectiveUid = geteuid();
	const effectiveGid = getegid();
	const processGroups = getgroups();
	if (
		effectiveUid === stat.uid ||
		effectiveGid === stat.gid ||
		processGroups.includes(stat.gid)
	) {
		return false;
	}
	try {
		const wOk = fsOps.constants?.W_OK ?? fs.constants.W_OK;
		fsOps.accessSync(dirPath, wOk);
		return false;
	} catch {
		return true;
	}
}

function validateScratchAncestorChain(
	resolvedTarget,
	{
		existing,
		currentUid,
		label,
		platform = process.platform,
		fsOps = fs,
		processIdentity = null,
	}
) {
	let cursor = path.dirname(resolvedTarget);
	let nearestParent = null;

	for (;;) {
		const stat = lstatIfExists(cursor, fsOps);
		if (stat) {
			if (
				stat.isSymbolicLink() &&
				!isDarwinSystemRootSymlink(cursor, { platform, fsOps })
			) {
				throw new Error(
					`Refusing ${label} inside symlinked ancestor: ${cursor}. ${SCRATCH_ROOT_HINT}`
				);
			}
			const dirStat = stat.isSymbolicLink()
				? fsOps.statSync(cursor)
				: stat;
			if (!dirStat.isDirectory()) {
				throw new Error(
					`Refusing ${label} with non-directory ancestor: ${cursor}. ${SCRATCH_ROOT_HINT}`
				);
			}
			if (!nearestParent) {
				nearestParent = { path: cursor, stat: dirStat };
				if (isGroupOrWorldWritable(dirStat.mode)) {
					throw new Error(
						`Refusing ${label} with unsafe group/world-writable parent (${modeOctalString(dirStat.mode)}): ${cursor}. ${SCRATCH_ROOT_HINT}`
					);
				}
				if (
					!existing &&
					currentUid !== null &&
					dirStat.uid !== currentUid
				) {
					throw new Error(
						`Refusing to create ${label} inside parent not owned by current user: ${cursor}. ${SCRATCH_ROOT_HINT}`
					);
				}
			} else if (isWorldWritable(dirStat.mode)) {
				throw new Error(
					`Refusing ${label} with unsafe world-writable ancestor (${modeOctalString(dirStat.mode)}): ${cursor}. ${SCRATCH_ROOT_HINT}`
				);
			} else if (
				isGroupWritable(dirStat.mode) &&
				!isTrustedHostGroupBoundary(cursor, dirStat, {
					fsOps,
					processIdentity,
				})
			) {
				throw new Error(
					`Refusing ${label} with unsafe group-writable ancestor (${modeOctalString(dirStat.mode)}): ${cursor}. ${SCRATCH_ROOT_HINT}`
				);
			}
		}

		const parent = path.dirname(cursor);
		if (parent === cursor) {
			break;
		}
		cursor = parent;
	}

	if (!nearestParent) {
		throw new Error(
			`Refusing ${label} with no resolvable parent directory: ${resolvedTarget}. ${SCRATCH_ROOT_HINT}`
		);
	}
}

/**
 * Validate and prepare a private scratch parent directory before any chmod or
 * run-directory creation. Enforces lstat symlink/non-directory rejection,
 * full ancestor-chain writability/ownership checks, strict 0700 privacy on
 * existing dirs, realpath containment, non-tmp/non-VCS boundaries, and Unix
 * socket UTF-8 byte-length ceiling.
 *
 * @param {string}      candidatePath             Candidate scratch parent path.
 * @param {Object}      options                   Validation bounds.
 * @param {string}      options.containerDir      Expected containing parent directory.
 * @param {string}      options.tmpDir            OS temporary directory to exclude.
 * @param {string}      options.label             Human-readable label for errors.
 * @param {string}      [options.platform]        Platform override for tests.
 * @param {Object}      [options.fsOps]           Filesystem implementation override for tests.
 * @param {Object|null} [options.processIdentity] UID/GID/groups override for tests.
 * @return {string} Canonical validated scratch parent directory.
 */
function prepareValidatedScratchDir(
	candidatePath,
	{
		containerDir,
		tmpDir,
		label,
		platform = process.platform,
		fsOps = fs,
		processIdentity = null,
	}
) {
	const resolved = path.resolve(candidatePath);
	assertNoSymlinkInScratchPath(resolved, label, { platform, fsOps });

	const existing = lstatIfExists(resolved, fsOps);
	const getuid = processIdentity?.getuid ?? process.getuid;
	const currentUid = typeof getuid === 'function' ? getuid() : null;

	if (existing) {
		if (existing.isSymbolicLink()) {
			throw new Error(
				`Refusing symlinked ${label}: ${resolved}. ${SCRATCH_ROOT_HINT}`
			);
		}
		if (!existing.isDirectory()) {
			throw new Error(
				`Refusing non-directory ${label}: ${resolved}. ${SCRATCH_ROOT_HINT}`
			);
		}
		if (currentUid !== null && existing.uid !== currentUid) {
			throw new Error(
				`Refusing ${label} not owned by current user: ${resolved}. ${SCRATCH_ROOT_HINT}`
			);
		}
		if (hasGroupOrWorldPermissions(existing.mode)) {
			throw new Error(
				`Refusing ${label} with unsafe permissions (${permissionBits(existing.mode).toString(8)}; expected 0700): ${resolved}. ${SCRATCH_ROOT_HINT}`
			);
		}
	}

	validateScratchAncestorChain(resolved, {
		existing,
		currentUid,
		label,
		platform,
		fsOps,
		processIdentity,
	});

	const caseInsensitive = platform === 'darwin' || platform === 'win32';
	const canonicalContainer = resolveCanonicalPath(containerDir, fsOps);
	const canonicalCandidate = resolveCanonicalPath(resolved, fsOps);
	if (
		canonicalCandidate === canonicalContainer ||
		!isSameOrWithin(canonicalCandidate, canonicalContainer, {
			caseInsensitive,
		})
	) {
		throw new Error(
			`Refusing ${label} escaping expected parent (${canonicalContainer}): ${resolved}. ${SCRATCH_ROOT_HINT}`
		);
	}

	const canonicalTmp = resolveCanonicalPath(tmpDir, fsOps);
	if (isSameOrWithin(canonicalCandidate, canonicalTmp, { caseInsensitive })) {
		throw new Error(
			`Refusing ${label} inside temporary directory (${canonicalTmp}): ${resolved}. ${SCRATCH_ROOT_HINT}`
		);
	}
	if (hasVcsAncestor(canonicalCandidate, fsOps)) {
		throw new Error(
			`Refusing ${label} inside VCS working tree: ${resolved}. ${SCRATCH_ROOT_HINT}`
		);
	}

	const socketByteLength = mysqlSocketPathByteLength(canonicalCandidate);
	if (socketByteLength >= MAX_MYSQL_SOCKET_PATH_LENGTH) {
		throw new Error(
			`Refusing ${label}: Unix socket path length (${socketByteLength} UTF-8 bytes) reaches ${MAX_MYSQL_SOCKET_PATH_LENGTH}-byte ceiling. ${SCRATCH_ROOT_HINT}`
		);
	}

	if (!existing) {
		try {
			fsOps.mkdirSync(canonicalCandidate, {
				recursive: true,
				mode: 0o700,
			});
		} catch (error) {
			throw new Error(
				`Unable to create ${label} (${canonicalCandidate}): ${error.message}. ${SCRATCH_ROOT_HINT}`,
				{ cause: error }
			);
		}
		const created = lstatIfExists(canonicalCandidate, fsOps);
		if (!created || created.isSymbolicLink() || !created.isDirectory()) {
			throw new Error(
				`Refusing non-directory or symlinked ${label} after creation: ${canonicalCandidate}. ${SCRATCH_ROOT_HINT}`
			);
		}
		if (currentUid !== null && created.uid !== currentUid) {
			throw new Error(
				`Refusing ${label} not owned by current user after creation: ${canonicalCandidate}. ${SCRATCH_ROOT_HINT}`
			);
		}
		try {
			fsOps.chmodSync(canonicalCandidate, 0o700);
		} catch (error) {
			throw new Error(
				`Unable to secure permissions on ${label} (${canonicalCandidate}): ${error.message}. ${SCRATCH_ROOT_HINT}`,
				{ cause: error }
			);
		}
	}

	const verifiedStat = lstatIfExists(canonicalCandidate, fsOps);
	if (
		!verifiedStat ||
		verifiedStat.isSymbolicLink() ||
		!verifiedStat.isDirectory()
	) {
		throw new Error(
			`Refusing invalid ${label} after verification: ${canonicalCandidate}. ${SCRATCH_ROOT_HINT}`
		);
	}
	if (hasGroupOrWorldPermissions(verifiedStat.mode)) {
		throw new Error(
			`Refusing ${label} with unsafe final permissions (${permissionBits(verifiedStat.mode).toString(8)}): ${canonicalCandidate}. ${SCRATCH_ROOT_HINT}`
		);
	}
	const realCandidate = realpathNative(canonicalCandidate, fsOps);
	if (
		realCandidate !== canonicalCandidate ||
		!isSameOrWithin(realCandidate, canonicalContainer, { caseInsensitive })
	) {
		throw new Error(
			`Refusing ${label} whose realpath escaped expected parent (${canonicalContainer}): ${realCandidate}. ${SCRATCH_ROOT_HINT}`
		);
	}
	const constants = fsOps.constants ?? fs.constants;
	try {
		for (const mode of [constants.R_OK, constants.W_OK, constants.X_OK]) {
			fsOps.accessSync(realCandidate, mode);
		}
	} catch (error) {
		throw new Error(
			`Unable to access ${label} (${realCandidate}): ${error.message}. ${SCRATCH_ROOT_HINT}`,
			{ cause: error }
		);
	}
	return realCandidate;
}

/**
 * Resolve a private, non-temporary, non-VCS scratch parent directory whose
 * Unix socket path stays below the macOS/Linux sun_path ceiling (< 96 UTF-8 bytes).
 *
 * Placing self-bootstrapped WordPress roots outside os.tmpdir() and
 * world-writable /tmp lets Booster's automatic Secure Storage provisioner run
 * live under php -S without weakening any production path-safety checks.
 * Rejects invalid defaults early instead of silently falling back to a
 * temporary directory.
 *
 * @param {Object}      [options]                 Optional overrides for testing.
 * @param {string}      [options.homeDir]         Candidate user home directory.
 * @param {string}      [options.tmpDir]          OS temporary directory.
 * @param {string}      [options.explicitRoot]    Explicit scratch root override.
 * @param {Object}      [options.fsOps]           Filesystem implementation override.
 * @param {string}      [options.platform]        Platform override.
 * @param {Object|null} [options.processIdentity] UID/GID/groups override.
 * @return {string} Writable parent directory for mkdtempSync.
 */
export function resolveScratchParentDir({
	homeDir = os.homedir(),
	tmpDir = os.tmpdir(),
	explicitRoot = process.env.RAN_E2E_SCRATCH_ROOT ||
		process.env.RAN_E2E_SCRATCH_DIR ||
		'',
	fsOps = fs,
	platform = process.platform,
	processIdentity = null,
} = {}) {
	if (explicitRoot) {
		const resolvedExplicit = path.resolve(explicitRoot);
		return prepareValidatedScratchDir(resolvedExplicit, {
			containerDir: path.dirname(resolvedExplicit),
			tmpDir,
			label: 'explicit E2E scratch root',
			platform,
			fsOps,
			processIdentity,
		});
	}

	if (!homeDir || !path.isAbsolute(homeDir)) {
		throw new Error(
			`Refusing default E2E scratch directory (~/.ran-e2e): home directory is unavailable or not absolute (${homeDir || '(unset)'}). ${SCRATCH_ROOT_HINT}`
		);
	}

	const resolvedHome = path.resolve(homeDir);
	const homeStat = lstatIfExists(resolvedHome, fsOps);
	if (!homeStat) {
		throw new Error(
			`Refusing default E2E scratch directory (~/.ran-e2e): home directory does not exist (${resolvedHome}). ${SCRATCH_ROOT_HINT}`
		);
	}
	if (
		homeStat.isSymbolicLink() &&
		!isDarwinSystemRootSymlink(resolvedHome, { platform, fsOps })
	) {
		throw new Error(
			`Refusing symlinked home directory for default E2E scratch directory: ${resolvedHome}. ${SCRATCH_ROOT_HINT}`
		);
	}
	const resolvedHomeStat = homeStat.isSymbolicLink()
		? fsOps.statSync(resolvedHome)
		: homeStat;
	if (!resolvedHomeStat.isDirectory()) {
		throw new Error(
			`Refusing non-directory home directory for default E2E scratch directory: ${resolvedHome}. ${SCRATCH_ROOT_HINT}`
		);
	}

	assertNoSymlinkInScratchPath(resolvedHome, 'home directory', {
		platform,
		fsOps,
	});
	const canonicalHome = realpathNative(resolvedHome, fsOps);
	const candidate = path.join(canonicalHome, '.ran-e2e');

	return prepareValidatedScratchDir(candidate, {
		containerDir: canonicalHome,
		tmpDir,
		label: 'default E2E scratch directory',
		platform,
		fsOps,
		processIdentity,
	});
}

function hasVcsAncestor(dirPath, fsOps = fs) {
	let cursor = path.resolve(dirPath);
	for (;;) {
		for (const marker of ['.git', '.hg', '.svn']) {
			if (lstatIfExists(path.join(cursor, marker), fsOps)) {
				return true;
			}
		}
		const parent = path.dirname(cursor);
		if (parent === cursor) {
			return false;
		}
		cursor = parent;
	}
}

/**
 * Parse and strictly validate a loopback MySQL host specification for
 * disposable CI service containers (`RAN_E2E_DB_DISPOSABLE=1`).
 *
 * Accepts `127.0.0.1[:port]`, `localhost[:port|:/socket]`, `[::1][:port]`, or
 * `::1`. Refuses non-loopback hosts, invalid ports, and relative sockets.
 *
 * @param {string} rawDbHost WordPress-style DB_HOST string.
 * @return {{ host: string, port: number, socket: string }} Parsed loopback connection target.
 */
export function parseLoopbackDbHost(rawDbHost) {
	if (typeof rawDbHost !== 'string' || rawDbHost.trim() === '') {
		throw new Error(
			'Refusing RAN_E2E_DB_DISPOSABLE=1: database host is empty.'
		);
	}
	const trimmed = rawDbHost.trim();
	if (/\s/.test(trimmed)) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1 for malformed database host: ${trimmed}`
		);
	}

	if (trimmed === '::1') {
		return { host: '::1', port: 3306, socket: '' };
	}

	const match = trimmed.match(/^(?:\[([^\]]+)\]|([^:[\]]+))(?::(.+))?$/);
	if (!match) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1 for malformed database host: ${trimmed}`
		);
	}
	const normalizedHost = (match[1] ?? match[2]).toLowerCase();
	const remainder = match[3] ?? '';
	if (!['127.0.0.1', 'localhost', '::1'].includes(normalizedHost)) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1 for non-loopback database host: ${trimmed}`
		);
	}

	if (remainder === '') {
		return { host: normalizedHost, port: 3306, socket: '' };
	}
	if (remainder.startsWith('/')) {
		if (normalizedHost !== 'localhost') {
			throw new Error(
				`Refusing RAN_E2E_DB_DISPOSABLE=1: Unix socket path requires localhost host (${trimmed}).`
			);
		}
		return { host: 'localhost', port: 0, socket: remainder };
	}
	if (!/^\d+$/.test(remainder)) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1 for invalid database port in host: ${trimmed}`
		);
	}
	const port = Number.parseInt(remainder, 10);
	if (!Number.isSafeInteger(port) || port < 1 || port > 65535) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1 for out-of-range database port in host: ${trimmed}`
		);
	}
	return { host: normalizedHost, port, socket: '' };
}

/**
 * Verify that an externally provisioned loopback MySQL service opted into
 * `RAN_E2E_DB_DISPOSABLE=1` (such as a fresh GitHub Actions MySQL container)
 * is reachable and contains zero pre-existing tables before granting
 * harness-owned custody. Credentials stay strictly in child env, never argv.
 *
 * @param {Object}   options            Database probe configuration.
 * @param {string}   options.phpBin     PHP CLI binary with mysqli enabled.
 * @param {string}   options.dbHost     Loopback DB_HOST string.
 * @param {string}   options.dbName     Target database name.
 * @param {string}   options.dbUser     Database user name.
 * @param {string}   options.dbPass     Database password.
 * @param {Function} [options.execFile] Optional execFileSync override for tests.
 */
export function verifyDisposableExternalDatabase({
	phpBin,
	dbHost,
	dbName,
	dbUser,
	dbPass,
	execFile = execFileSync,
}) {
	if (typeof dbName !== 'string' || dbName.trim() === '') {
		throw new Error(
			'Refusing RAN_E2E_DB_DISPOSABLE=1: target database name is empty.'
		);
	}
	const target = parseLoopbackDbHost(dbHost);
	const probeScript = [
		'mysqli_report(MYSQLI_REPORT_OFF);',
		'$host = (string) getenv("RAN_E2E_PROBE_DB_HOST");',
		'$user = (string) getenv("RAN_E2E_PROBE_DB_USER");',
		'$pass = (string) getenv("RAN_E2E_PROBE_DB_PASS");',
		'$name = (string) getenv("RAN_E2E_PROBE_DB_NAME");',
		'$port = (int) getenv("RAN_E2E_PROBE_DB_PORT");',
		'$socket = (string) getenv("RAN_E2E_PROBE_DB_SOCKET");',
		'$mysqli = @new mysqli($host, $user, $pass, $name, $port, $socket !== "" ? $socket : null);',
		'if ($mysqli->connect_errno) { fwrite(STDERR, "connect_error:" . $mysqli->connect_errno . "\\n"); exit(2); }',
		'$result = $mysqli->query("SHOW TABLES");',
		'if (!($result instanceof mysqli_result)) { $errno = $mysqli->errno; $mysqli->close(); fwrite(STDERR, "query_error:" . $errno . "\\n"); exit(3); }',
		'$count = $result->num_rows;',
		'$result->free();',
		'$mysqli->close();',
		'echo (string) $count;',
	].join(' ');

	let rawCount;
	try {
		rawCount = String(
			execFile(phpBin, ['-r', probeScript], {
				encoding: 'utf8',
				stdio: ['ignore', 'pipe', 'pipe'],
				env: {
					...process.env,
					RAN_E2E_PROBE_DB_HOST: target.host,
					RAN_E2E_PROBE_DB_PORT: String(target.port),
					RAN_E2E_PROBE_DB_SOCKET: target.socket,
					RAN_E2E_PROBE_DB_NAME: dbName,
					RAN_E2E_PROBE_DB_USER: dbUser,
					RAN_E2E_PROBE_DB_PASS: dbPass,
				},
			})
		).trim();
	} catch (error) {
		const detail =
			typeof error?.stderr === 'string' && error.stderr.trim()
				? error.stderr.trim()
				: error?.message || 'probe failed';
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1: could not verify empty database "${dbName}" on ${dbHost} (${detail}).`,
			{ cause: error }
		);
	}

	if (!/^\d+$/.test(rawCount)) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1: unexpected table count probe output for "${dbName}" on ${dbHost}.`
		);
	}
	const tableCount = Number.parseInt(rawCount, 10);
	if (tableCount !== 0) {
		throw new Error(
			`Refusing RAN_E2E_DB_DISPOSABLE=1: target database "${dbName}" on ${dbHost} already contains ${tableCount} table(s).`
		);
	}
}

/**
 * Bootstrap the full disposable E2E runtime (or attach to a verified existing site).
 *
 * @return {Promise<Object>} Persisted non-sensitive runtime state.
 */
export async function bootstrapE2eEnvironment() {
	assertSafeStateFilePath(STATE_FILE, DEFAULT_ARTIFACTS_DIR);
	const startedAt = Date.now();
	fs.mkdirSync(DEFAULT_ARTIFACTS_DIR, { recursive: true });

	const phpBin = resolvePhpBin();
	const wpCliBin = resolveWpCliBin();
	const scratchParent = resolveScratchParentDir();
	const scratchDir = fs.realpathSync(
		fs.mkdtempSync(path.join(scratchParent, 'run-'))
	);
	fs.chmodSync(scratchDir, 0o700);
	const logsDir = path.join(scratchDir, 'logs');
	fs.mkdirSync(logsDir, { recursive: true });

	const stubManifestPath = path.join(scratchDir, 'stub-manifest.json');
	const stubLogPath = path.join(logsDir, 'stub.jsonl');
	const interceptLogPath = path.join(logsDir, 'intercept.jsonl');
	const mailLogPath = path.join(logsDir, 'mail.jsonl');
	const heartbeatFilePath = path.join(logsDir, 'intercept-heartbeat.txt');
	const fixturesDir = path.join(scratchDir, 'fixtures');
	fs.mkdirSync(fixturesDir, { recursive: true });
	fs.writeFileSync(
		stubManifestPath,
		JSON.stringify({ repositories: {}, raw_downloads: {} }),
		'utf8'
	);
	fs.writeFileSync(stubLogPath, '', 'utf8');
	fs.writeFileSync(interceptLogPath, '', 'utf8');
	fs.writeFileSync(mailLogPath, '', 'utf8');
	fs.writeFileSync(heartbeatFilePath, '0\n', 'utf8');

	const processes = [];
	const timings = {};
	let existingRestore = null;

	try {
		const stubPort = await allocatePort();
		const stubUrl = `http://127.0.0.1:${stubPort}`;
		const stubProc = await spawnProcessGroup(
			phpBin,
			[
				'-S',
				`127.0.0.1:${stubPort}`,
				path.join(
					REPO_ROOT,
					'tests/e2e/support/provider-stub-router.php'
				),
			],
			{
				cwd: REPO_ROOT,
				logFile: path.join(logsDir, 'provider-stub.log'),
				env: {
					PHP_CLI_SERVER_WORKERS: '2',
					RAN_E2E_STUB_MANIFEST: stubManifestPath,
					RAN_E2E_STUB_LOG: stubLogPath,
				},
			}
		);
		processes.push({
			name: 'provider-stub',
			pid: stubProc.pid,
			port: stubPort,
		});
		await waitForHttpReady(`${stubUrl}/__e2e/ready`, 10_000);

		const existingBaseUrl = process.env.RAN_E2E_BASE_URL || '';
		const existingWpPath = process.env.RAN_E2E_WP_PATH || '';
		const adminUser = process.env.RAN_E2E_ADMIN_USER || 'admin';
		const adminPassword = process.env.RAN_E2E_ADMIN_PASSWORD || 'admin';

		let baseUrl = existingBaseUrl.replace(/\/+$/, '');
		let wpPath = existingWpPath ? fs.realpathSync(existingWpPath) : '';
		let wpServerLogPath = null;
		let mode = 'existing';
		let dbOwned = false;

		if (!baseUrl || !wpPath) {
			mode = 'self-bootstrap';
			const wpPort = await allocatePort();
			baseUrl = `http://127.0.0.1:${wpPort}`;
			wpPath = path.join(scratchDir, 'wordpress');

			let dbHost = process.env.RAN_E2E_DB_HOST || '';
			let dbName = process.env.RAN_E2E_DB_NAME || 'wordpress_test';
			let dbUser = process.env.RAN_E2E_DB_USER || 'root';
			let dbPass =
				process.env.RAN_E2E_DB_PASS !== undefined
					? process.env.RAN_E2E_DB_PASS
					: 'root';

			if (!dbHost) {
				const mysqlStart = Date.now();
				const localDb = await startLocalMysql({
					scratchDir,
					logsDir,
					phpBin,
					processes,
				});
				dbUser = localDb.dbUser;
				dbPass = localDb.dbPass;
				dbName = localDb.dbName;
				dbHost = localDb.dbHost;
				dbOwned = true;
				timings.mysqlMs = Date.now() - mysqlStart;
			} else if (process.env.RAN_E2E_DB_DISPOSABLE === '1') {
				verifyDisposableExternalDatabase({
					phpBin,
					dbHost,
					dbName,
					dbUser,
					dbPass,
				});
				dbOwned = true;
			}

			const zipStart = Date.now();
			const pluginZip = acquireReleaseZip(scratchDir);
			timings.zipMs = Date.now() - zipStart;

			const wpStart = Date.now();
			const wpVersion = process.env.RAN_E2E_WP_VERSION || '7.2';
			execFileSync(
				'bash',
				[path.join(REPO_ROOT, 'scripts/ci/provision-wordpress.sh')],
				{
					cwd: REPO_ROOT,
					stdio: 'pipe',
					env: {
						...process.env,
						PHP_BIN: phpBin,
						WP_CLI_BIN: wpCliBin,
						RAN_PROVISION_WP_VERSION: wpVersion,
						RAN_PROVISION_WP_PATH: wpPath,
						RAN_PROVISION_DB_NAME: dbName,
						RAN_PROVISION_DB_USER: dbUser,
						RAN_PROVISION_DB_PASS: dbPass,
						RAN_PROVISION_DB_HOST: dbHost,
						RAN_PROVISION_SITE_URL: baseUrl,
						RAN_PROVISION_SITE_TITLE: 'RAN Booster E2E',
						RAN_PROVISION_ADMIN_USER: adminUser,
						RAN_PROVISION_ADMIN_PASSWORD: adminPassword,
						RAN_PROVISION_ADMIN_EMAIL: 'admin@example.com',
						RAN_PROVISION_PLUGIN_ZIP: pluginZip,
						RAN_PROVISION_ACTIVATE_PLUGIN: 'true',
						RAN_PROVISION_DISABLE_WP_CRON: 'true',
						RAN_PROVISION_MARK_DISPOSABLE: 'true',
						RAN_PROVISION_MU_PLUGIN_FILES: path.join(
							REPO_ROOT,
							'tests/e2e/support/e2e-http-intercept.php'
						),
					},
				}
			);
			configureInterceptConstants(wpPath, {
				phpBin,
				wpCliBin,
				stubUrl,
				interceptLogPath,
				mailLogPath,
				heartbeatFilePath,
			});
			timings.provisionWpMs = Date.now() - wpStart;

			const serverStart = Date.now();
			wpServerLogPath = path.join(logsDir, 'wp-server.log');
			const wpProc = await spawnProcessGroup(
				phpBin,
				[
					'-d',
					'memory_limit=512M',
					// wp-router.php supplies fixed provider DNS answers instead (#2242).
					'-d',
					'disable_functions=gethostbyname',
					'-S',
					`127.0.0.1:${wpPort}`,
					'-t',
					wpPath,
					path.join(REPO_ROOT, 'tests/e2e/support/wp-router.php'),
				],
				{
					cwd: wpPath,
					logFile: wpServerLogPath,
					env: {
						PHP_CLI_SERVER_WORKERS: '4',
						RAN_E2E_STUB_URL: stubUrl,
						RAN_E2E_INTERCEPT_LOG: interceptLogPath,
						RAN_E2E_MAIL_LOG: mailLogPath,
						RAN_E2E_HEARTBEAT_FILE: heartbeatFilePath,
					},
				}
			);
			processes.push({
				name: 'wp-server',
				pid: wpProc.pid,
				port: wpPort,
			});
			await waitForHttpReady(`${baseUrl}/wp-login.php`, 15_000);
			timings.wpServerMs = Date.now() - serverStart;
		} else {
			verifyExistingDisposableSite(
				existingWpPath,
				wpPath,
				baseUrl,
				phpBin,
				wpCliBin
			);
			existingRestore = snapshotExistingSiteState(wpPath, scratchDir);
			// Persist recovery metadata outside Playwright's test-results/ BEFORE mutating wp-config.php or mu-plugins.
			assertSafeStateFilePath(STATE_FILE, DEFAULT_ARTIFACTS_DIR);
			writeJsonAtomic(STATE_FILE, {
				mode,
				dbOwned: false,
				harnessOwned: false,
				baseUrl,
				wpPath,
				scratchDir,
				existingRestore,
				processes,
			});
			const muDir = path.join(wpPath, 'wp-content/mu-plugins');
			fs.mkdirSync(muDir, { recursive: true });
			fs.copyFileSync(
				path.join(
					REPO_ROOT,
					'tests/e2e/support/e2e-http-intercept.php'
				),
				path.join(muDir, 'e2e-http-intercept.php')
			);
			configureInterceptConstants(wpPath, {
				phpBin,
				wpCliBin,
				stubUrl,
				interceptLogPath,
				mailLogPath,
				heartbeatFilePath,
			});
		}

		timings.totalBootstrapMs = Date.now() - startedAt;

		// Credentials stay strictly in process env, never written to runtime state.
		const state = {
			mode,
			dbOwned,
			harnessOwned: mode === 'self-bootstrap' && dbOwned,
			baseUrl,
			wpPath,
			phpBin,
			wpCliBin,
			scratchDir,
			fixturesDir,
			artifactsDir: DEFAULT_ARTIFACTS_DIR,
			stubUrl,
			stubManifestPath,
			stubLogPath,
			interceptLogPath,
			mailLogPath,
			heartbeatFilePath,
			wpServerLogPath,
			existingRestore,
			processes,
			timings,
		};
		assertSafeStateFilePath(STATE_FILE, DEFAULT_ARTIFACTS_DIR);
		writeJsonAtomic(STATE_FILE, state);
		return state;
	} catch (error) {
		const cleanupErrors = [];
		let restoreSucceeded = true;
		if (existingRestore) {
			try {
				restoreExistingSiteState(existingRestore);
			} catch (restoreError) {
				restoreSucceeded = false;
				cleanupErrors.push(restoreError);
			}
		}
		for (const proc of [...processes].reverse()) {
			try {
				await killProcessGroup(proc.pid, proc.port || 0);
			} catch (killError) {
				cleanupErrors.push(killError);
			}
		}
		if (restoreSucceeded) {
			try {
				fs.rmSync(scratchDir, { recursive: true, force: true });
			} catch (rmError) {
				cleanupErrors.push(rmError);
			}
			try {
				fs.rmSync(STATE_FILE, { force: true });
			} catch (rmError) {
				cleanupErrors.push(rmError);
			}
		}
		if (cleanupErrors.length > 0) {
			throw new AggregateError(
				[error, ...cleanupErrors],
				`E2E bootstrap failed (${error.message}) with ${cleanupErrors.length} cleanup error(s).`
			);
		}
		throw error;
	}
}

/**
 * Tear down every spawned process group, restore any existing-site edits,
 * verify port release, and clean scratch state.
 *
 * @return {Promise<void>} Resolves once all processes stop and state cleans up.
 */
export async function teardownE2eEnvironment() {
	if (!fs.existsSync(STATE_FILE)) {
		return;
	}
	const state = JSON.parse(fs.readFileSync(STATE_FILE, 'utf8'));
	const errors = [];
	let restoreSucceeded = true;

	if (state.existingRestore) {
		try {
			restoreExistingSiteState(state.existingRestore);
		} catch (error) {
			restoreSucceeded = false;
			errors.push(error);
		}
	}

	for (const proc of [...(state.processes || [])].reverse()) {
		try {
			await killProcessGroup(proc.pid, proc.port || 0);
		} catch (error) {
			errors.push(error);
		}
	}

	if (
		restoreSucceeded &&
		state.scratchDir &&
		fs.existsSync(state.scratchDir)
	) {
		try {
			fs.rmSync(state.scratchDir, { recursive: true, force: true });
		} catch (error) {
			errors.push(error);
		}
	}
	if (restoreSucceeded) {
		try {
			fs.rmSync(STATE_FILE, { force: true });
		} catch (error) {
			errors.push(error);
		}
	}

	if (errors.length === 1) {
		throw errors[0];
	}
	if (errors.length > 1) {
		throw new AggregateError(
			errors,
			`E2E teardown encountered ${errors.length} errors.`
		);
	}
}

async function startLocalMysql({ scratchDir, logsDir, phpBin, processes }) {
	const mysqldBin = resolveMysqldBin();
	const mysqlDataDir = path.join(scratchDir, 'mysql-data');
	fs.mkdirSync(mysqlDataDir, { recursive: true });
	execFileSync(
		mysqldBin,
		['--no-defaults', '--initialize-insecure', `--datadir=${mysqlDataDir}`],
		{
			cwd: scratchDir,
			stdio: 'pipe',
		}
	);
	const mysqldLogPath = path.join(logsDir, 'mysqld.log');
	const mysqldProc = await spawnProcessGroup(
		mysqldBin,
		[
			'--no-defaults',
			'--datadir=./mysql-data',
			'--socket=./mysql.sock',
			'--pid-file=./mysql.pid',
			'--port=0',
			'--skip-networking',
			'--mysqlx=0',
		],
		{
			cwd: scratchDir,
			logFile: mysqldLogPath,
		}
	);
	processes.push({
		name: 'mysqld',
		pid: mysqldProc.pid,
		port: 0,
	});

	// MySQL resolves relative --socket paths against --datadir (or cwd).
	const socketCandidates = [
		path.join(mysqlDataDir, 'mysql.sock'),
		path.join(scratchDir, 'mysql.sock'),
	];
	let socketPath = '';
	const ready = await waitForCondition(
		() => {
			const found = socketCandidates.find((candidate) =>
				fs.existsSync(candidate)
			);
			if (found) {
				socketPath = found;
				return true;
			}
			return false;
		},
		15_000,
		100
	);
	if (!ready) {
		const logTail = fs.existsSync(mysqldLogPath)
			? fs.readFileSync(mysqldLogPath, 'utf8').slice(-2000)
			: '(no log)';
		throw new Error(`Local mysqld did not create mysql.sock.\n${logTail}`);
	}

	const dbName = 'wordpress_test';
	await ensureMysqlDatabaseReady(phpBin, socketPath, dbName);
	return {
		dbUser: 'root',
		dbPass: '',
		dbName,
		dbHost: `localhost:${socketPath}`,
	};
}

function configureInterceptConstants(
	wpPath,
	{
		phpBin,
		wpCliBin,
		stubUrl,
		interceptLogPath,
		mailLogPath,
		heartbeatFilePath,
	}
) {
	runWpCli(wpPath, ['config', 'set', 'RAN_E2E_STUB_URL', stubUrl], {
		phpBin,
		wpCliBin,
	});
	runWpCli(
		wpPath,
		['config', 'set', 'RAN_E2E_INTERCEPT_LOG', interceptLogPath],
		{ phpBin, wpCliBin }
	);
	runWpCli(wpPath, ['config', 'set', 'RAN_E2E_MAIL_LOG', mailLogPath], {
		phpBin,
		wpCliBin,
	});
	runWpCli(
		wpPath,
		['config', 'set', 'RAN_E2E_HEARTBEAT_FILE', heartbeatFilePath],
		{ phpBin, wpCliBin }
	);
}

/**
 * Acquire a verified release ZIP without ever clobbering or deleting a
 * pre-existing repository build/ directory.
 *
 * @param {string} scratchDir Owned scratch directory for the copied ZIP.
 * @return {string} Path to the verified release ZIP.
 */
function acquireReleaseZip(scratchDir) {
	if (process.env.RAN_E2E_PLUGIN_ZIP) {
		const explicitZip = path.resolve(process.env.RAN_E2E_PLUGIN_ZIP);
		if (!fs.existsSync(explicitZip)) {
			throw new Error(`RAN_E2E_PLUGIN_ZIP not found: ${explicitZip}`);
		}
		return explicitZip;
	}

	const buildDir = path.join(REPO_ROOT, 'build');
	const stashDir = path.join(
		REPO_ROOT,
		`.build-e2e-stash-${crypto.randomBytes(6).toString('hex')}`
	);
	const manifest = JSON.parse(
		fs.readFileSync(
			path.join(REPO_ROOT, '.release-please-manifest.json'),
			'utf8'
		)
	);
	const version = manifest['.'];
	const builtZip = path.join(buildDir, `ran-booster-${version}.zip`);
	const copiedZip = path.join(scratchDir, `ran-booster-${version}.zip`);

	let stashedExisting = false;
	if (fs.existsSync(buildDir)) {
		fs.renameSync(buildDir, stashDir);
		stashedExisting = true;
	}

	try {
		execFileSync(
			'bash',
			[path.join(REPO_ROOT, 'scripts/build-release.sh')],
			{
				cwd: REPO_ROOT,
				stdio: 'pipe',
			}
		);
		fs.copyFileSync(builtZip, copiedZip);
		return copiedZip;
	} finally {
		fs.rmSync(buildDir, { recursive: true, force: true });
		if (stashedExisting && fs.existsSync(stashDir)) {
			fs.renameSync(stashDir, buildDir);
		}
	}
}

async function ensureMysqlDatabaseReady(phpBin, socketPath, dbName) {
	const ok = await waitForCondition(
		() => {
			try {
				execFileSync(
					phpBin,
					[
						'-r',
						'$m = new mysqli("localhost", "root", "", "", 0, $argv[1]); if ($m->connect_errno) { exit(1); } $m->query("CREATE DATABASE IF NOT EXISTS `" . $m->real_escape_string($argv[2]) . "`"); $m->close();',
						socketPath,
						dbName,
					],
					{ stdio: 'pipe' }
				);
				return true;
			} catch {
				return false;
			}
		},
		15_000,
		200
	);
	if (!ok) {
		throw new Error(
			`Could not connect to local mysqld via ${socketPath} to create ${dbName}.`
		);
	}
}

function verifyExistingDisposableSite(
	rawWpPath,
	realWpPath,
	expectedUrl,
	phpBin,
	wpCliBin
) {
	if (fs.lstatSync(rawWpPath).isSymbolicLink()) {
		throw new Error(
			`Refusing to mutate symlinked WordPress root: ${rawWpPath}`
		);
	}
	const markerPath = path.join(realWpPath, DISPOSABLE_MARKER);
	if (
		!fs.existsSync(markerPath) ||
		fs.lstatSync(markerPath).isSymbolicLink()
	) {
		throw new Error(
			`Refusing to mutate non-disposable site without ${DISPOSABLE_MARKER}: ${realWpPath}`
		);
	}
	const content = fs.readFileSync(markerPath, 'utf8').trim();
	if (content !== DISPOSABLE_MARKER_CONTENT) {
		throw new Error(
			`Invalid disposable site marker content in ${markerPath}.`
		);
	}
	runWpCli(
		realWpPath,
		[
			'eval',
			`
			$site = getenv( 'RAN_E2E_EXPECTED_SITE' );
			$url  = rtrim( (string) getenv( 'RAN_E2E_EXPECTED_URL' ), '/' );
			if ( ! is_string( $site ) || '' === $site
				|| realpath( ABSPATH ) !== $site
				|| is_link( WP_CONTENT_DIR )
				|| is_link( WP_PLUGIN_DIR )
				|| realpath( WP_CONTENT_DIR ) !== $site . '/wp-content'
				|| realpath( WP_PLUGIN_DIR ) !== $site . '/wp-content/plugins'
				|| rtrim( (string) get_option( 'siteurl' ), '/' ) !== $url
				|| rtrim( (string) get_option( 'home' ), '/' ) !== $url ) {
				throw new RuntimeException( 'Existing disposable site boundaries do not match expected root or URL.' );
			}
			`,
		],
		{
			phpBin,
			wpCliBin,
			env: {
				RAN_E2E_EXPECTED_SITE: realWpPath,
				RAN_E2E_EXPECTED_URL: expectedUrl,
			},
		}
	);
}

function lstatIfExists(filePath, fsOps = fs, { ignoreNotDir = false } = {}) {
	try {
		return fsOps.lstatSync(filePath);
	} catch (error) {
		if (
			error &&
			(error.code === 'ENOENT' ||
				(ignoreNotDir && error.code === 'ENOTDIR'))
		) {
			return null;
		}
		throw error;
	}
}

function assertContainedNonSymlink(
	targetPath,
	rootDir,
	{ mustExist = false, expectType = null } = {}
) {
	const canonicalRoot = fs.realpathSync(rootDir);
	const resolvedTarget = path.resolve(targetPath);
	const rel = path.relative(canonicalRoot, resolvedTarget);
	if (rel === '' || rel.startsWith('..') || path.isAbsolute(rel)) {
		throw new Error(
			`Refusing existing-site path outside verified root ${canonicalRoot}: ${targetPath}`
		);
	}

	const segments = rel.split(path.sep);
	let current = canonicalRoot;
	for (let i = 0; i < segments.length; i += 1) {
		current = path.join(current, segments[i]);
		const isFinal = i === segments.length - 1;
		const stat = lstatIfExists(current);
		if (!stat) {
			if (isFinal && mustExist) {
				throw new Error(
					`Required existing-site path is missing: ${current}`
				);
			}
			return null;
		}
		if (stat.isSymbolicLink()) {
			throw new Error(
				`Refusing symlinked existing-site path: ${current}`
			);
		}
		const realCurrent = fs.realpathSync(current);
		if (
			realCurrent !== current ||
			!realCurrent.startsWith(`${canonicalRoot}${path.sep}`)
		) {
			throw new Error(
				`Existing-site path escaped verified root ${canonicalRoot}: ${current}`
			);
		}
		if (!isFinal && !stat.isDirectory()) {
			throw new Error(
				`Expected existing-site parent directory: ${current}`
			);
		}
		if (isFinal) {
			if (expectType === 'file' && !stat.isFile()) {
				throw new Error(`Expected regular file at: ${current}`);
			}
			if (expectType === 'dir' && !stat.isDirectory()) {
				throw new Error(`Expected directory at: ${current}`);
			}
			return stat;
		}
	}
	return null;
}

function snapshotExistingSiteState(wpPath, scratchDir) {
	const wpConfigPath = path.join(wpPath, 'wp-config.php');
	const wpContentDir = path.join(wpPath, 'wp-content');
	const wpConfigBackupPath = path.join(scratchDir, 'wp-config.backup.php');
	const muDir = path.join(wpContentDir, 'mu-plugins');
	const muPluginPath = path.join(muDir, 'e2e-http-intercept.php');
	const muPluginBackupPath = path.join(
		scratchDir,
		'e2e-http-intercept.backup.php'
	);

	assertContainedNonSymlink(wpConfigPath, wpPath, {
		mustExist: true,
		expectType: 'file',
	});
	assertContainedNonSymlink(wpContentDir, wpPath, {
		mustExist: true,
		expectType: 'dir',
	});
	const muDirStat = assertContainedNonSymlink(muDir, wpPath, {
		mustExist: false,
		expectType: 'dir',
	});
	const muPluginStat = assertContainedNonSymlink(muPluginPath, wpPath, {
		mustExist: false,
		expectType: 'file',
	});

	fs.copyFileSync(wpConfigPath, wpConfigBackupPath);

	const muDirExisted = muDirStat !== null;
	const muPluginExisted = muPluginStat !== null;
	if (muPluginExisted) {
		fs.copyFileSync(muPluginPath, muPluginBackupPath);
	}

	return {
		wpPath,
		wpConfigPath,
		wpConfigBackupPath,
		muDir,
		muDirExisted,
		muPluginPath,
		muPluginExisted,
		muPluginBackupPath,
	};
}

function restoreExistingSiteState(snapshot) {
	const restoreErrors = [];

	try {
		assertContainedNonSymlink(snapshot.wpConfigPath, snapshot.wpPath, {
			mustExist: false,
			expectType: 'file',
		});
		if (
			!snapshot.wpConfigBackupPath ||
			!fs.existsSync(snapshot.wpConfigBackupPath)
		) {
			throw new Error(
				`Missing wp-config.php backup at ${snapshot.wpConfigBackupPath || '(unset)'}.`
			);
		}
		fs.copyFileSync(snapshot.wpConfigBackupPath, snapshot.wpConfigPath);
	} catch (error) {
		restoreErrors.push(error);
	}

	try {
		assertContainedNonSymlink(snapshot.muDir, snapshot.wpPath, {
			mustExist: false,
			expectType: 'dir',
		});
		assertContainedNonSymlink(snapshot.muPluginPath, snapshot.wpPath, {
			mustExist: false,
			expectType: 'file',
		});
		if (snapshot.muPluginExisted) {
			if (
				!snapshot.muPluginBackupPath ||
				!fs.existsSync(snapshot.muPluginBackupPath)
			) {
				throw new Error(
					`Missing MU-plugin backup at ${snapshot.muPluginBackupPath || '(unset)'}.`
				);
			}
			fs.copyFileSync(snapshot.muPluginBackupPath, snapshot.muPluginPath);
		} else if (lstatIfExists(snapshot.muPluginPath)) {
			fs.rmSync(snapshot.muPluginPath, { force: true });
		}
		if (!snapshot.muDirExisted && lstatIfExists(snapshot.muDir)) {
			const remaining = fs.readdirSync(snapshot.muDir);
			if (remaining.length === 0) {
				fs.rmdirSync(snapshot.muDir);
			}
		}
	} catch (error) {
		restoreErrors.push(error);
	}

	if (restoreErrors.length > 0) {
		const retainedBackups = [
			snapshot.wpConfigBackupPath,
			snapshot.muPluginExisted ? snapshot.muPluginBackupPath : null,
		].filter((backupPath) => backupPath && fs.existsSync(backupPath));
		throw new AggregateError(
			restoreErrors,
			`Failed to restore existing disposable site cleanly; retained backup file(s): ${retainedBackups.join(', ') || '(none)'}`
		);
	}

	// Delete backups only after BOTH wp-config.php and MU-plugin restored cleanly.
	if (snapshot.wpConfigBackupPath) {
		fs.rmSync(snapshot.wpConfigBackupPath, { force: true });
	}
	if (snapshot.muPluginBackupPath) {
		fs.rmSync(snapshot.muPluginBackupPath, { force: true });
	}
}

function findLocalMysql84(rootDir) {
	if (!fs.existsSync(rootDir)) {
		return null;
	}
	const entries = fs
		.readdirSync(rootDir)
		.filter(
			(name) =>
				name.startsWith('mysql-8.4') || name.startsWith('mysql-8.0')
		)
		.sort((left, right) => {
			const leftIs84 = left.startsWith('mysql-8.4') ? 1 : 0;
			const rightIs84 = right.startsWith('mysql-8.4') ? 1 : 0;
			if (leftIs84 !== rightIs84) {
				return rightIs84 - leftIs84;
			}
			return right.localeCompare(left);
		});
	for (const entry of entries) {
		for (const arch of ['darwin-arm64', 'darwin']) {
			for (const candidate of [
				path.join(rootDir, entry, 'bin', arch, 'bin', 'mysqld'),
				path.join(rootDir, entry, 'bin', arch, 'mysqld'),
			]) {
				if (isExecutableFile(candidate)) {
					return candidate;
				}
			}
		}
	}
	return null;
}

function which(binary) {
	if (binary.includes(path.sep)) {
		return isExecutableFile(binary) ? binary : null;
	}
	const pathDirs = (process.env.PATH || '')
		.split(path.delimiter)
		.filter(Boolean);
	for (const dir of pathDirs) {
		const candidate = path.join(dir, binary);
		if (isExecutableFile(candidate)) {
			return candidate;
		}
	}
	return null;
}

function isExecutableFile(filePath) {
	try {
		fs.accessSync(filePath, fs.constants.X_OK);
		return fs.statSync(filePath).isFile();
	} catch {
		return false;
	}
}

function readPhpMajorMinor(phpBin) {
	try {
		return execFileSync(
			phpBin,
			['-r', 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;'],
			{ encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }
		).trim();
	} catch {
		return '';
	}
}

function signalGroup(pid, signal) {
	try {
		process.kill(-pid, signal);
	} catch {
		try {
			process.kill(pid, signal);
		} catch {
			// Process already exited.
		}
	}
}

function isProcessGroupAlive(pid) {
	try {
		process.kill(-pid, 0);
		return true;
	} catch {
		return false;
	}
}

function isTcpPortOpen(port) {
	return new Promise((resolve) => {
		const socket = net.createConnection({ host: '127.0.0.1', port });
		socket.setTimeout(300);
		socket.on('connect', () => {
			socket.destroy();
			resolve(true);
		});
		socket.on('timeout', () => {
			socket.destroy();
			resolve(false);
		});
		socket.on('error', () => {
			socket.destroy();
			resolve(false);
		});
	});
}

async function waitForHttpReady(url, timeoutMs) {
	const ok = await waitForCondition(
		async () => {
			try {
				const response = await fetch(url, { redirect: 'manual' });
				return response.status >= 200 && response.status < 400;
			} catch {
				return false;
			}
		},
		timeoutMs,
		200
	);
	if (!ok) {
		throw new Error(`HTTP endpoint did not become ready: ${url}`);
	}
}

async function waitForCondition(predicate, timeoutMs, intervalMs) {
	const deadline = Date.now() + timeoutMs;
	while (Date.now() < deadline) {
		if (await predicate()) {
			return true;
		}
		await new Promise((resolve) => setTimeout(resolve, intervalMs));
	}
	return false;
}
