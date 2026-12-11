/**
 * Disposable WordPress, MySQL, and loopback server lifecycle for Playwright E2E.
 *
 * Encapsulates all verified #1046 harness requirements:
 * 1. Isolated process-group spawning and -PGID teardown with port-release checks.
 * 2. Explicit PHP 8.3/8.4 selection and 512M memory_limit for WP-CLI invocations.
 * 3. Relative Unix socket (--socket=./mysql.sock) and MYSQLD_BIN override on macOS.
 * 4. Loopback wp-router.php (204 /favicon.ico + clean permalinks) and provider stub.
 * 5. Both existing-site reuse (RAN_E2E_BASE_URL + RAN_E2E_WP_PATH) and full
 *    self-bootstrap from the repository's verified release ZIP.
 */

import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HELPERS_DIR = path.dirname(fileURLToPath(import.meta.url));
export const REPO_ROOT = path.resolve(HELPERS_DIR, '../../..');

const DEFAULT_ARTIFACTS_DIR = path.resolve(
	REPO_ROOT,
	process.env.RAN_E2E_ARTIFACTS_DIR || 'test-results'
);
export const STATE_FILE = path.join(
	DEFAULT_ARTIFACTS_DIR,
	'runtime-state.json'
);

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
 * @param {string}   wpPath    Target WordPress root directory.
 * @param {string[]} args      WP-CLI arguments (without --path).
 * @param {Object}   [options] Optional env overrides and phpBin.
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
	return execFileSync(phpBin, fullArgs, {
		encoding: 'utf8',
		env: { ...process.env, ...(options.env || {}) },
		stdio: ['ignore', 'pipe', 'pipe'],
	}).trim();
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
 *
 * @param {string}   command Executable path.
 * @param {string[]} args    Command arguments.
 * @param {Object}   options Spawn options (cwd, env, logFile).
 * @return {{ pid: number }} Spawned process handle.
 */
export function spawnProcessGroup(command, args, options = {}) {
	const logFd = options.logFile
		? fs.openSync(options.logFile, 'a')
		: 'ignore';
	const child = spawn(command, args, {
		cwd: options.cwd || REPO_ROOT,
		env: { ...process.env, ...(options.env || {}) },
		detached: true,
		stdio: ['ignore', logFd, logFd],
	});
	child.unref();
	if (typeof logFd === 'number') {
		fs.closeSync(logFd);
	}
	if (!child.pid) {
		throw new Error(`Failed to spawn process group for ${command}.`);
	}
	return { pid: child.pid };
}

/**
 * Terminate an entire process group (-PGID) and verify optional port release.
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
	const exited = await waitForCondition(
		() => !isProcessGroupAlive(pid),
		5000,
		100
	);
	if (!exited) {
		signalGroup(pid, 'SIGKILL');
		await waitForCondition(() => !isProcessGroupAlive(pid), 3000, 100);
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

/**
 * Bootstrap the full disposable E2E runtime (or attach to a verified existing site).
 *
 * @return {Promise<Object>} Persisted runtime state.
 */
export async function bootstrapE2eEnvironment() {
	const startedAt = Date.now();
	fs.mkdirSync(DEFAULT_ARTIFACTS_DIR, { recursive: true });

	const phpBin = resolvePhpBin();
	const wpCliBin = resolveWpCliBin();
	const tmpRoot =
		process.platform === 'darwin' && os.tmpdir().length > 40
			? '/tmp'
			: os.tmpdir();
	const scratchDir = fs.realpathSync(
		fs.mkdtempSync(path.join(tmpRoot, 'ran-e2e-'))
	);
	const logsDir = path.join(scratchDir, 'logs');
	fs.mkdirSync(logsDir, { recursive: true });

	const stubManifestPath = path.join(scratchDir, 'stub-manifest.json');
	const stubLogPath = path.join(logsDir, 'stub.jsonl');
	const interceptLogPath = path.join(logsDir, 'intercept.jsonl');
	const mailLogPath = path.join(logsDir, 'mail.jsonl');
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

	const processes = [];
	const timings = {};

	try {
		const stubPort = await allocatePort();
		const stubUrl = `http://127.0.0.1:${stubPort}`;
		const stubProc = spawnProcessGroup(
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
		let mode = 'existing';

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
				timings.mysqlMs = Date.now() - mysqlStart;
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
			});
			timings.provisionWpMs = Date.now() - wpStart;

			const serverStart = Date.now();
			const wpProc = spawnProcessGroup(
				phpBin,
				[
					'-d',
					'memory_limit=512M',
					'-S',
					`127.0.0.1:${wpPort}`,
					'-t',
					wpPath,
					path.join(REPO_ROOT, 'tests/e2e/support/wp-router.php'),
				],
				{
					cwd: wpPath,
					logFile: path.join(logsDir, 'wp-server.log'),
					env: {
						PHP_CLI_SERVER_WORKERS: '4',
						RAN_E2E_STUB_URL: stubUrl,
						RAN_E2E_INTERCEPT_LOG: interceptLogPath,
						RAN_E2E_MAIL_LOG: mailLogPath,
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
			assertDisposableSiteMarker(wpPath);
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
			});
		}

		timings.totalBootstrapMs = Date.now() - startedAt;

		const state = {
			mode,
			baseUrl,
			wpPath,
			phpBin,
			wpCliBin,
			adminUser,
			adminPassword,
			scratchDir,
			fixturesDir,
			artifactsDir: DEFAULT_ARTIFACTS_DIR,
			stubUrl,
			stubManifestPath,
			stubLogPath,
			interceptLogPath,
			mailLogPath,
			processes,
			timings,
		};
		fs.writeFileSync(STATE_FILE, JSON.stringify(state, null, 2), 'utf8');
		return state;
	} catch (error) {
		for (const proc of processes.reverse()) {
			await killProcessGroup(proc.pid, proc.port).catch(() => {});
		}
		fs.rmSync(scratchDir, { recursive: true, force: true });
		throw error;
	}
}

/**
 * Tear down every spawned process group, verify port release, and clean scratch.
 *
 * @return {Promise<void>}
 */
export async function teardownE2eEnvironment() {
	if (!fs.existsSync(STATE_FILE)) {
		return;
	}
	const state = JSON.parse(fs.readFileSync(STATE_FILE, 'utf8'));
	const errors = [];

	for (const proc of [...(state.processes || [])].reverse()) {
		try {
			await killProcessGroup(proc.pid, proc.port || 0);
		} catch (error) {
			errors.push(error);
		}
	}

	if (state.scratchDir && fs.existsSync(state.scratchDir)) {
		fs.rmSync(state.scratchDir, { recursive: true, force: true });
	}
	fs.rmSync(STATE_FILE, { force: true });

	if (errors.length > 0) {
		throw errors[0];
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
	const mysqldProc = spawnProcessGroup(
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
	{ phpBin, wpCliBin, stubUrl, interceptLogPath, mailLogPath }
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
}

function acquireReleaseZip(scratchDir) {
	if (process.env.RAN_E2E_PLUGIN_ZIP) {
		const explicitZip = path.resolve(process.env.RAN_E2E_PLUGIN_ZIP);
		if (!fs.existsSync(explicitZip)) {
			throw new Error(`RAN_E2E_PLUGIN_ZIP not found: ${explicitZip}`);
		}
		return explicitZip;
	}

	const buildDir = path.join(REPO_ROOT, 'build');
	const hadBuildDir = fs.existsSync(buildDir);
	const manifest = JSON.parse(
		fs.readFileSync(
			path.join(REPO_ROOT, '.release-please-manifest.json'),
			'utf8'
		)
	);
	const version = manifest['.'];
	const builtZip = path.join(buildDir, `ran-booster-${version}.zip`);
	const builtSha = `${builtZip}.sha256`;

	execFileSync('bash', [path.join(REPO_ROOT, 'scripts/build-release.sh')], {
		cwd: REPO_ROOT,
		stdio: 'pipe',
	});

	const copiedZip = path.join(scratchDir, `ran-booster-${version}.zip`);
	fs.copyFileSync(builtZip, copiedZip);

	if (!hadBuildDir) {
		fs.rmSync(buildDir, { recursive: true, force: true });
	} else {
		fs.rmSync(builtZip, { force: true });
		fs.rmSync(builtSha, { force: true });
	}

	return copiedZip;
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

function assertDisposableSiteMarker(wpPath) {
	const markerPath = path.join(wpPath, DISPOSABLE_MARKER);
	if (
		!fs.existsSync(markerPath) ||
		fs.lstatSync(markerPath).isSymbolicLink()
	) {
		throw new Error(
			`Refusing to mutate non-disposable site without ${DISPOSABLE_MARKER}: ${wpPath}`
		);
	}
	const content = fs.readFileSync(markerPath, 'utf8').trim();
	if (content !== DISPOSABLE_MARKER_CONTENT) {
		throw new Error(
			`Invalid disposable site marker content in ${markerPath}.`
		);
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
