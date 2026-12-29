/**
 * Focused unit checks for harness-state teardown custody verification,
 * leak-safe blank-secret assertions, and isolated rollback execution.
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import vm from 'node:vm';
import {
	assertNonNegativeSafeInt,
	assertSecretInputEmpty,
	buildOwnedSiteCustodyEnv,
	cleanupActivityRows,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	parseNonNegativeSafeInt,
	readMaxActivityId,
	restoreDeploymentWakeupCron,
	restoreOptions,
	restoreVerifiedWpConfigBackup,
	runTeardownSteps,
	snapshotDeploymentWakeupCron,
} from './harness-state.mjs';
import { wpEval } from './session.mjs';
import { resolvePhpBin } from './wp-env.mjs';

const MARKER = '.ran-booster-disposable-test-site';
const MARKER_LINE = 'RAN Booster disposable test site\n';
const MUTATED = '/* mutated wp-config fixture */\n';
const ORIGINAL = '/* original wp-config fixture */\n';
const read = (p) => fs.readFileSync(p, 'utf8');
const write = (p, text) => fs.writeFileSync(p, text, 'utf8');
const resymlink = (target, linkPath) => {
	fs.unlinkSync(linkPath);
	fs.symlinkSync(target, linkPath);
};

function withFixtureSite(fn) {
	const tmp =
		typeof fs.realpathSync?.native === 'function'
			? fs.realpathSync.native(os.tmpdir())
			: fs.realpathSync(os.tmpdir());
	const root = fs.mkdtempSync(path.join(tmp, 'ran-e2e-harness-state-'));
	const scratchDir = path.join(root, 'scratch');
	const wpPath = path.join(scratchDir, 'wordpress');
	fs.mkdirSync(wpPath, { recursive: true });
	const fixture = {
		root,
		scratchDir,
		wpPath,
		markerPath: path.join(wpPath, MARKER),
		wpConfigPath: path.join(wpPath, 'wp-config.php'),
		wpConfigBackup: path.join(scratchDir, 'j05-wp-config.backup.php'),
	};
	write(fixture.markerPath, MARKER_LINE);
	write(fixture.wpConfigPath, MUTATED);
	write(fixture.wpConfigBackup, ORIGINAL);
	try {
		return fn(fixture);
	} finally {
		fs.rmSync(root, { recursive: true, force: true });
	}
}

const restoreArgs = (f, overrides = {}) => ({
	wpPath: f.wpPath,
	wpConfigPath: f.wpConfigPath,
	wpConfigBackup: f.wpConfigBackup,
	scratchDir: f.scratchDir,
	...overrides,
});

function assertRestoreRejected(
	f,
	pattern,
	{
		args = restoreArgs(f),
		checkPath = f.wpConfigPath,
		expected = MUTATED,
		backupExists = false,
	} = {}
) {
	assert.throws(() => restoreVerifiedWpConfigBackup(args), pattern);
	if (checkPath) {
		assert.equal(read(checkPath), expected);
	}
	if (backupExists) {
		assert.equal(fs.existsSync(f.wpConfigBackup), true);
	}
}

function withEnvVar(name, value, fn) {
	const prev = process.env[name];
	process.env[name] = value;
	try {
		return fn();
	} finally {
		if (prev === undefined) {
			delete process.env[name];
		} else {
			process.env[name] = prev;
		}
	}
}

function createFakeWpRuntime(
	f,
	filename,
	bodyPhp,
	{ namespacesPhp = '', urlVars = false, dynamicPaths = false } = {}
) {
	const wpContentDir = path.join(f.wpPath, 'wp-content');
	const wpPluginsDir = path.join(wpContentDir, 'plugins');
	fs.mkdirSync(wpPluginsDir, { recursive: true });
	const fakeWpCli = path.join(f.root, filename);
	const def = (name, envKey, val) =>
		`define( '${name}', ${dynamicPaths ? `getenv( '${envKey}' ) ?: ` : ''}${JSON.stringify(val)} );`;
	const prelude = [
		def('ABSPATH', 'FAKE_ABSPATH', `${f.wpPath}/`),
		def('WP_CONTENT_DIR', 'FAKE_WP_CONTENT_DIR', wpContentDir),
		def('WP_PLUGIN_DIR', 'FAKE_WP_PLUGIN_DIR', wpPluginsDir),
		`function site_url() { return ${urlVars ? "getenv( 'FAKE_SITE_URL' ) ?: " : ''}'http://127.0.0.1:41234'; }`,
		`function home_url() { return ${urlVars ? "getenv( 'FAKE_HOME_URL' ) ?: " : ''}'http://127.0.0.1:41234'; }`,
	].join('\n');
	const dispatch = `if ( ( $argv[1] ?? '' ) !== 'eval' || ! is_string( $argv[2] ?? null ) ) { fwrite( STDERR, 'Unexpected fake wp args' ); exit( 2 ); }\neval( $argv[2] );`;
	const open = `${String.fromCharCode(60)}?php\n`;
	write(
		fakeWpCli,
		namespacesPhp
			? `${open}${namespacesPhp}\nnamespace {\n${prelude}\n${bodyPhp}\n${dispatch}\n}\n`
			: `${open}${prelude}\n${bodyPhp}\n${dispatch}\n`
	);
	return {
		mode: 'self-bootstrap',
		harnessOwned: true,
		dbOwned: true,
		scratchDir: f.scratchDir,
		wpPath: f.wpPath,
		baseUrl: 'http://127.0.0.1:41234',
		phpBin: resolvePhpBin(),
		wpCliBin: fakeWpCli,
	};
}

test('restoreVerifiedWpConfigBackup restores wp-config.php and removes backup inside a verified disposable scratch site', () => {
	withFixtureSite((f) => {
		restoreVerifiedWpConfigBackup(restoreArgs(f));
		assert.equal(read(f.wpConfigPath), ORIGINAL);
		assert.equal(fs.existsSync(f.wpConfigBackup), false);
	});
});

test('restoreVerifiedWpConfigBackup rejects missing, symlinked, or invalid disposable-site marker before writing', () => {
	const cases = [
		[
			(f) => fs.unlinkSync(f.markerPath),
			/disposable-site marker/i,
			{ backupExists: true },
		],
		[
			(f) => {
				const outside = path.join(f.root, 'outside-marker');
				write(outside, MARKER_LINE);
				resymlink(outside, f.markerPath);
			},
			/disposable-site marker/i,
		],
		[
			(f) => write(f.markerPath, 'not disposable'),
			/disposable-site marker content is invalid/i,
		],
	];
	for (const [mutate, pattern, opts] of cases) {
		withFixtureSite((f) => {
			mutate(f);
			assertRestoreRejected(f, pattern, opts);
		});
	}
});

test('restoreVerifiedWpConfigBackup rejects symlinked, non-regular, or escaped wp-config.php, site root, and backup paths before writing', () => {
	const cases = [
		(f) => {
			const victim = path.join(f.root, 'victim.php');
			write(victim, '/* untouched victim */\n');
			resymlink(victim, f.wpConfigPath);
			assertRestoreRejected(f, /symlink/i, {
				checkPath: victim,
				expected: '/* untouched victim */\n',
				backupExists: true,
			});
		},
		(f) => {
			const missing = path.join(f.root, 'would-be-created.php');
			resymlink(missing, f.wpConfigPath);
			assertRestoreRejected(f, /symlink/i, { checkPath: null });
			assert.equal(fs.existsSync(missing), false);
		},
		(f) => {
			const outSite = path.join(f.root, 'outside-site');
			const outCfg = path.join(outSite, 'wp-config.php');
			fs.mkdirSync(outSite, { recursive: true });
			write(outCfg, '/* outside config */\n');
			assertRestoreRejected(
				f,
				/descend from verified root|outside verified site root/i,
				{
					args: restoreArgs(f, { wpConfigPath: outCfg }),
					checkPath: outCfg,
					expected: '/* outside config */\n',
				}
			);
			write(path.join(outSite, MARKER), MARKER_LINE);
			assertRestoreRejected(
				f,
				/descend from verified root|escapes verified scratch directory/i,
				{
					args: restoreArgs(f, {
						wpPath: outSite,
						wpConfigPath: outCfg,
					}),
					checkPath: outCfg,
					expected: '/* outside config */\n',
				}
			);
		},
		(f) => {
			const linkWp = path.join(f.scratchDir, 'wp-symlink');
			fs.symlinkSync(f.wpPath, linkWp);
			assertRestoreRejected(f, /symlink/i, {
				args: restoreArgs(f, {
					wpPath: linkWp,
					wpConfigPath: path.join(linkWp, 'wp-config.php'),
				}),
			});
		},
		(f) => {
			const outPayload = path.join(f.root, 'outside.php');
			write(outPayload, '/* untrusted backup */\n');
			resymlink(outPayload, f.wpConfigBackup);
			assertRestoreRejected(f, /backup file/i);
			assertRestoreRejected(
				f,
				/target filename must be wp-config\.php/i,
				{
					args: restoreArgs(f, {
						wpConfigPath: path.join(f.wpPath, 'other.php'),
					}),
				}
			);
		},
	];
	for (const run of cases) {
		withFixtureSite(run);
	}
});

test('restoreVerifiedWpConfigBackup rejects symlink above scratchDir, hard-linked targets/backups, and self-backup before writing or deleting', () => {
	const cases = [
		(f) => {
			const symParent = path.join(f.root, 'symlink-parent');
			fs.symlinkSync(f.root, symParent);
			const symScratch = path.join(symParent, 'scratch');
			const symWp = path.join(symScratch, 'wordpress');
			const symCfg = path.join(symWp, 'wp-config.php');
			const symBak = path.join(symScratch, 'j05-wp-config.backup.php');
			assertRestoreRejected(f, /symlink|not canonical/i, {
				args: {
					wpPath: symWp,
					wpConfigPath: symCfg,
					wpConfigBackup: symBak,
					scratchDir: symScratch,
				},
				backupExists: true,
			});
			assertRestoreRejected(f, /symlink/i, {
				args: restoreArgs(f, { wpPath: symWp, wpConfigPath: symCfg }),
				backupExists: true,
			});
		},
		(f) => {
			const victim = path.join(f.root, 'outside-victim.php');
			write(victim, '/* untouched hardlink victim */\n');
			fs.unlinkSync(f.wpConfigPath);
			fs.linkSync(victim, f.wpConfigPath);
			assertRestoreRejected(f, /hard-linked/i, {
				checkPath: victim,
				expected: '/* untouched hardlink victim */\n',
				backupExists: true,
			});
		},
		(f) => {
			fs.linkSync(
				f.wpConfigBackup,
				path.join(f.root, 'backup-extra-link.php')
			);
			assertRestoreRejected(f, /hard-linked/i, { backupExists: true });
		},
		(f) => {
			assertRestoreRejected(f, /must not be the same file/i, {
				args: restoreArgs(f, { wpConfigBackup: f.wpConfigPath }),
			});
			assert.equal(fs.existsSync(f.wpConfigPath), true);
		},
	];
	for (const run of cases) {
		withFixtureSite(run);
	}
});

test('assertSecretInputEmpty evaluates lookup, visibility, and empty state strictly inside page.evaluate without printing prefilled tokens', async () => {
	class FakeInputElement {
		constructor(opts = {}) {
			Object.assign(this, {
				value: opts.value ?? '',
				type: opts.type ?? 'password',
				hidden: opts.hidden ?? false,
				offsetParent: 'offsetParent' in opts ? opts.offsetParent : {},
				_attrValue: opts.attrValue ?? null,
				_ancestorHidden: opts.ancestorHidden ?? false,
				_style: {
					display: opts.display ?? 'inline-block',
					visibility: opts.visibility ?? 'visible',
					opacity: opts.opacity ?? '1',
					position: opts.position ?? 'static',
				},
				_rect: { width: opts.width ?? 200, height: opts.height ?? 30 },
				_vis: opts.checkVisibilityResult ?? true,
				ownerDocument: {
					defaultView: {
						HTMLInputElement: FakeInputElement,
						getComputedStyle: (el) => el._style,
					},
				},
			});
		}
		closest(sel) {
			return sel === '[hidden]' && this._ancestorHidden ? {} : null;
		}
		checkVisibility() {
			return this._vis;
		}
		getBoundingClientRect() {
			return this._rect;
		}
		getClientRects() {
			return this._rect.width > 0 && this._rect.height > 0
				? [this._rect]
				: [];
		}
		getAttribute(name) {
			return name === 'value' ? this._attrValue : null;
		}
	}

	const makeStubPage = (elements) => ({
		async evaluate(fn, arg) {
			const box = {
				HTMLInputElement: FakeInputElement,
				document: { querySelectorAll: () => elements },
			};
			box.globalThis = box;
			return vm.runInNewContext(`(${fn.toString()})`, box)(arg);
		},
	});

	const selector = '[role="dialog"] input#ran-booster-access-secret';
	await assert.doesNotReject(() =>
		assertSecretInputEmpty(
			makeStubPage([new FakeInputElement()]),
			selector,
			{ timeout: 100 }
		)
	);

	const canary = `${'github_pat_'}${'canary99'.repeat(4)}`;
	const cases = [
		[
			'visible prefilled value property',
			[new FakeInputElement({ value: canary })],
			'non_empty',
		],
		[
			'visible prefilled value attribute',
			[new FakeInputElement({ attrValue: canary })],
			'non_empty',
		],
		[
			'hidden prefilled input',
			[
				new FakeInputElement({
					value: canary,
					attrValue: canary,
					display: 'none',
					offsetParent: null,
					width: 0,
					height: 0,
					checkVisibilityResult: false,
				}),
			],
			'hidden',
		],
		['missing input', [], 'missing'],
		[
			'ambiguous multiple matches',
			[new FakeInputElement(), new FakeInputElement()],
			'ambiguous',
		],
	];

	for (const [name, elements, expectedStatus] of cases) {
		await assert.rejects(
			() =>
				assertSecretInputEmpty(makeStubPage(elements), selector, {
					timeout: 120,
				}),
			(err) => {
				const out = `${err.message}\n${err.stack || ''}`;
				assert.equal(
					out.includes(canary),
					false,
					`Leak in ${name} error`
				);
				assert.match(
					out,
					/Expected secret input to be uniquely present, visible, and empty/i
				);
				assert.match(out, new RegExp(expectedStatus));
				return true;
			}
		);
	}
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
		(err) => err instanceof AggregateError && err.errors.length === 2
	);
	assert.deepEqual(executed, ['first', 'second']);
});

test('buildOwnedSiteCustodyEnv enforces harness ownership, canonical non-symlink paths, marker, and loopback URLs', () => {
	withFixtureSite((f) => {
		const valid = {
			mode: 'self-bootstrap',
			harnessOwned: true,
			dbOwned: true,
			scratchDir: f.scratchDir,
			wpPath: f.wpPath,
			baseUrl: 'http://127.0.0.1:41234/',
		};
		assert.deepEqual(buildOwnedSiteCustodyEnv(valid), {
			E2E_CUSTODY_WP_PATH: f.wpPath,
			E2E_CUSTODY_SCRATCH_DIR: f.scratchDir,
			E2E_CUSTODY_SITE_URL: 'http://127.0.0.1:41234',
			E2E_CUSTODY_HOME_URL: 'http://127.0.0.1:41234',
		});

		const outsideWp = path.join(f.root, 'outside-wp');
		fs.mkdirSync(outsideWp, { recursive: true });
		write(path.join(outsideWp, MARKER), MARKER_LINE);
		const symlinkWp = path.join(f.scratchDir, 'wp-link');
		fs.symlinkSync(f.wpPath, symlinkWp);

		for (const [overrides, pattern] of [
			[{ harnessOwned: false }, /harness-owned/i],
			[{ baseUrl: 'https://example.com' }, /loopback/i],
			[{ wpPath: outsideWp }, /escapes verified scratch directory/i],
			[{ wpPath: symlinkWp }, /symlink/i],
		]) {
			assert.throws(
				() => buildOwnedSiteCustodyEnv({ ...valid, ...overrides }),
				pattern
			);
		}
	});
});

test('wpEval pins an explicit runtime without reading the shared runtime state file', () => {
	withFixtureSite((f) => {
		const fakeWpCli = path.join(f.scratchDir, 'fake-wp.php');
		write(
			fakeWpCli,
			`${String.fromCharCode(60)}?php echo json_encode( array_slice( $argv, 1 ) );\n`
		);
		const args = JSON.parse(
			wpEval(
				'echo "ok";',
				{},
				{
					runtime: {
						wpPath: f.wpPath,
						phpBin: resolvePhpBin(),
						wpCliBin: fakeWpCli,
					},
				}
			)
		);
		assert.deepEqual(args, ['eval', 'echo "ok";', `--path=${f.wpPath}`]);
	});
});

test('restoreOptions and cleanupActivityRows reject bad/symlinked scratchDir or missing marker before invoking WP-CLI or calling update_option/delete_option', () => {
	withFixtureSite((f) => {
		const logPath = path.join(f.root, 'option-mutations.log');
		const runtime = createFakeWpRuntime(
			f,
			'fake-wp-custody.php',
			`$mutation_log = ${JSON.stringify(logPath)};
			function update_option( $n, $v, $a = null ) { global $mutation_log; file_put_contents( $mutation_log, json_encode( array( 'op' => 'update', 'name' => $n, 'value' => $v ) ) . "\\n", FILE_APPEND ); return true; }
			function delete_option( $n ) { global $mutation_log; file_put_contents( $mutation_log, json_encode( array( 'op' => 'delete', 'name' => $n ) ) . "\\n", FILE_APPEND ); return true; }`,
			{ urlVars: true, dynamicPaths: true }
		);
		const snapshots = {
			ran_e2e_test_existing: {
				exists: true,
				serializedBase64: Buffer.from('s:2:"ok";', 'utf8').toString(
					'base64'
				),
			},
			ran_e2e_test_absent: { exists: false, serializedBase64: null },
		};

		// 1. Symlinked and missing scratchDir rejected in Node before WP-CLI runs.
		const symScratch = path.join(f.root, 'scratch-link');
		fs.symlinkSync(f.scratchDir, symScratch);
		for (const [overrides, pattern] of [
			[
				{
					scratchDir: symScratch,
					wpPath: path.join(symScratch, 'wordpress'),
				},
				/symlink/i,
			],
			[
				{ scratchDir: path.join(f.root, 'missing-scratch') },
				/scratch directory/i,
			],
		]) {
			assert.throws(
				() =>
					restoreOptions(snapshots, {
						runtime: { ...runtime, ...overrides },
					}),
				pattern
			);
			assert.equal(fs.existsSync(logPath), false);
		}

		// 2. Missing disposable-site marker rejected before WP-CLI runs for both helpers.
		fs.unlinkSync(f.markerPath);
		assert.throws(
			() => restoreOptions(snapshots, { runtime }),
			/disposable-site marker/i
		);
		assert.throws(
			() =>
				cleanupActivityRows(0, 'credential.validate', 'gh', {
					runtime,
				}),
			/disposable-site marker/i
		);
		assert.equal(fs.existsSync(logPath), false);
		write(f.markerPath, MARKER_LINE);

		// 3. PHP-side OWNED_SITE_CUSTODY_GUARD_PHP rejects mismatched site_url() before mutations.
		withEnvVar('FAKE_SITE_URL', 'http://127.0.0.1:49999', () => {
			assert.throws(
				() => restoreOptions(snapshots, { runtime }),
				/WordPress runtime custody verification failed/i
			);
			assert.equal(fs.existsSync(logPath), false);
		});

		// 4. Verified owned site executes update_option and delete_option cleanly.
		restoreOptions(snapshots, { runtime });
		const mutations = read(logPath)
			.trim()
			.split('\n')
			.map((l) => JSON.parse(l));
		assert.deepEqual(mutations, [
			{ op: 'update', name: 'ran_e2e_test_existing', value: 'ok' },
			{ op: 'delete', name: 'ran_e2e_test_absent' },
		]);
	});
});

test('restoreDeploymentWakeupCron sorts restored earlier timestamps ahead of later unrelated wakeups so wp_get_ready_cron_jobs() reaches them', () => {
	withFixtureSite((f) => {
		const cronPath = path.join(f.root, 'cron-state.ser');
		const runtime = createFakeWpRuntime(
			f,
			'fake-wp-cron.php',
			`$cron_state_path = ${JSON.stringify(cronPath)};
			function get_option( $n, $d = false ) { global $cron_state_path; if ( 'cron' !== $n || ! is_file( $cron_state_path ) ) { return $d; } $r = file_get_contents( $cron_state_path ); return false === $r ? $d : unserialize( $r, array( 'allowed_classes' => false ) ); }
			function update_option( $n, $v, $a = null ) { global $cron_state_path; if ( 'cron' !== $n ) { return false; } file_put_contents( $cron_state_path, serialize( $v ) ); return true; }
			function _get_cron_array() { $c = get_option( 'cron' ); if ( ! is_array( $c ) ) { return array(); } unset( $c['version'] ); return $c; }
			function _set_cron_array( $c ) { $c = is_array( $c ) ? $c : array(); $c['version'] = 2; return update_option( 'cron', $c, true ); }
			function wp_get_ready_cron_jobs() { $t = microtime( true ); $res = array(); foreach ( _get_cron_array() as $ts => $h ) { if ( $ts > $t ) { break; } $res[ $ts ] = $h; } return $res; }`,
			{
				namespacesPhp: `namespace RAN\\Deployment { final class WordPressWorkerWakeup { public const HOOK = 'ran_booster_run_deployment'; } }`,
			}
		);

		const nowSec = Math.floor(Date.now() / 1000);
		const earlierDueTs = nowSec - 120;
		const laterUnrelatedTs = nowSec + 3600;
		const tempTestTs = nowSec + 7200;
		const unrelated = `${laterUnrelatedTs} => array( 'wp_scheduled_delete' => array( 'sig_unrelated_future' => array( 'schedule' => 'daily', 'args' => array(), 'interval' => 86400 ) ) )`;

		wpEval(
			`_set_cron_array( array( ${earlierDueTs} => array( RAN\\Deployment\\WordPressWorkerWakeup::HOOK => array( 'sig_earlier_due' => array( 'schedule' => false, 'args' => array() ) ) ), ${unrelated} ) );`,
			{},
			{ runtime }
		);
		const snapshot = snapshotDeploymentWakeupCron(runtime);
		wpEval(
			`_set_cron_array( array( ${unrelated}, ${tempTestTs} => array( RAN\\Deployment\\WordPressWorkerWakeup::HOOK => array( 'sig_temp_test' => array( 'schedule' => false, 'args' => array() ) ) ) ) );`,
			{},
			{ runtime }
		);

		fs.unlinkSync(f.markerPath);
		assert.throws(
			() => restoreDeploymentWakeupCron(runtime, snapshot),
			/disposable-site marker/i
		);
		write(f.markerPath, MARKER_LINE);

		restoreDeploymentWakeupCron(runtime, snapshot);
		const inspection = JSON.parse(
			wpEval(
				`$raw = get_option( 'cron' ); $ready = wp_get_ready_cron_jobs();
				echo json_encode( array(
					'rawKeys' => array_keys( $raw ), 'version' => $raw['version'] ?? null,
					'hasEarlier' => isset( $raw[ ${earlierDueTs} ][ RAN\\Deployment\\WordPressWorkerWakeup::HOOK ]['sig_earlier_due'] ),
					'hasUnrelated' => isset( $raw[ ${laterUnrelatedTs} ]['wp_scheduled_delete']['sig_unrelated_future'] ),
					'hasTemp' => isset( $raw[ ${tempTestTs} ] ),
					'readyHasDue' => isset( $ready[ ${earlierDueTs} ][ RAN\\Deployment\\WordPressWorkerWakeup::HOOK ]['sig_earlier_due'] ),
					'readyKeys' => array_keys( $ready ),
				) );`,
				{},
				{ runtime }
			)
		);
		assert.deepEqual(inspection, {
			rawKeys: [earlierDueTs, laterUnrelatedTs, 'version'],
			version: 2,
			hasEarlier: true,
			hasUnrelated: true,
			hasTemp: false,
			readyHasDue: true,
			readyKeys: [earlierDueTs],
		});
	});
});

test('assertNonNegativeSafeInt and parseNonNegativeSafeInt reject invalid baselines without coercing to 0', () => {
	for (const ok of [0, 42, Number.MAX_SAFE_INTEGER]) {
		assert.equal(assertNonNegativeSafeInt(ok, 'baseline'), ok);
	}
	for (const bad of [
		-1,
		1.5,
		Number.NaN,
		Number.POSITIVE_INFINITY,
		Number.MAX_SAFE_INTEGER + 1,
		'0',
		null,
		undefined,
		false,
	]) {
		assert.throws(
			() => assertNonNegativeSafeInt(bad, 'baseline'),
			/invalid baseline/i
		);
	}
	assert.equal(parseNonNegativeSafeInt('0', 'maxId'), 0);
	assert.equal(parseNonNegativeSafeInt(' 73\n', 'maxId'), 73);
	for (const badRaw of [
		'',
		'   ',
		'-1',
		'1.5',
		'abc',
		'12abc',
		'9007199254740992',
		null,
		0,
	]) {
		assert.throws(
			() => parseNonNegativeSafeInt(badRaw, 'maxId'),
			/Failed to parse maxId|invalid maxId/i
		);
	}
});

test('fail-closed wpdb probes, Activity max-ID baselines, and delete checks reject DB faults without coercing to 0 or empty', () => {
	withFixtureSite((f) => {
		const logPath = path.join(f.root, 'wpdb-queries.log');
		const runtime = createFakeWpRuntime(
			f,
			'fake-wp-wpdb.php',
			`final class FakeFaultWpdb {
				public string $prefix = 'wp_'; public $last_error = ''; public $last_result = array();
				public function __construct( private string $logPath, private array $plan ) {}
				private function runSpec( string $key, bool $withRows ) {
					$spec = $this->plan[ $key ] ?? array();
					$this->last_error = array_key_exists( 'error', $spec ) ? $spec['error'] : '';
					if ( $withRows ) {
						$rows = $spec['rows'] ?? array();
						if ( ! empty( $spec['asObjects'] ) && is_array( $rows ) ) { $rows = array_map( static fn( $r ) => is_array( $r ) ? (object) $r : $r, $rows ); }
						$this->last_result = $rows;
					}
					return array_key_exists( 'return', $spec ) ? $spec['return'] : 0;
				}
				public function esc_like( string $t ): string { return addcslashes( $t, '_%\\\\' ); }
				public function prepare( string $q, ...$args ): string {
					$flat = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args; $i = 0;
					return (string) preg_replace_callback( '/%[ds]/', static function ( array $m ) use ( $flat, &$i ): string {
						$v = $flat[ $i++ ] ?? ''; return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace( "'", "\\\\'", (string) $v ) . "'";
					}, $q );
				}
				public function query( string $sql ) {
					file_put_contents( $this->logPath, $sql . "\\n", FILE_APPEND );
					if ( str_starts_with( $sql, 'SHOW TABLES LIKE ' ) ) { return $this->runSpec( 'probe', true ); }
					if ( str_starts_with( $sql, 'SELECT COALESCE(MAX(id), 0)' ) ) { return $this->runSpec( 'maxId', true ); }
					if ( str_starts_with( $sql, 'SELECT ' ) ) { return $this->runSpec( 'select', true ); }
					if ( str_starts_with( $sql, 'DELETE ' ) ) { return $this->runSpec( 'deleteQuery', false ); }
					throw new RuntimeException( 'Unexpected SQL in fake wpdb: ' . $sql );
				}
				public function delete( string $t, array $w, ?array $wf = null ) { file_put_contents( $this->logPath, 'WPDB_DELETE ' . $t . "\\n", FILE_APPEND ); return $this->runSpec( 'deleteMethod', false ); }
				public function insert( string $t, array $d, ?array $fmt = null ) { file_put_contents( $this->logPath, 'WPDB_INSERT ' . $t . "\\n", FILE_APPEND ); return $this->runSpec( 'insertMethod', false ); }
			}
			$plan_raw = getenv( 'FAKE_WPDB_PLAN' );
			$plan = is_string( $plan_raw ) && '' !== $plan_raw ? json_decode( $plan_raw, true ) : array();
			$wpdb = new FakeFaultWpdb( ${JSON.stringify(logPath)}, is_array( $plan ) ? $plan : array() );`,
			{
				namespacesPhp: `namespace RAN\\Activity { final class ActivityStore { public const TABLE_SUFFIX = 'ran_booster_activity'; } }`,
			}
		);

		const withPlan = (plan, fn) => {
			fs.rmSync(logPath, { force: true });
			return withEnvVar('FAKE_WPDB_PLAN', JSON.stringify(plan), fn);
		};
		const evalHelper = (plan, php) =>
			withPlan(plan, () =>
				wpEval(
					`${FAIL_CLOSED_WPDB_HELPERS_PHP}\n${php}`,
					{},
					{ runtime }
				)
			);
		const readMax = (plan) =>
			withPlan(plan, () => readMaxActivityId({ runtime }));
		const cleanup = (plan, minId = 10) =>
			withPlan(plan, () =>
				cleanupActivityRows(minId, 'credential.validate', 'gh', {
					runtime,
				})
			);

		const actRow = { Tables_in_test: 'wp_ran_booster_activity' };
		const otherRow = { Tables_in_test: 'wp_other_table' };
		const existsProbe = { return: 1, rows: [actRow], error: '' };
		const spec = (ret, error = '', rows = [], asObjects = false) => ({
			return: ret,
			error,
			rows,
			...(asObjects ? { asObjects: true } : {}),
		});
		const badErrs = (ret, rows = []) => [
			spec(ret, '  ', rows),
			spec(ret, null, rows),
		];
		const falsyRet = [spec(false), spec(null)];

		// 1. Genuine absent, empty ('0'), and populated ('73') tables succeed.
		for (const [plan, expected] of [
			[{ probe: spec(0) }, 0],
			[{ probe: existsProbe, maxId: spec(1, '', [{ max_id: '0' }]) }, 0],
			[
				{
					probe: { ...existsProbe, asObjects: true },
					maxId: spec(1, '', [{ max_id: '73' }]),
				},
				73,
			],
		]) {
			assert.equal(readMax(plan), expected);
		}

		// 2. All 22 faulty/malformed table probes fail closed and never proceed to DELETE.
		const faultyProbes = [
			...falsyRet,
			spec(0, 'Lost connection to MySQL server'),
			...badErrs(0),
			...badErrs(1, [actRow]),
			spec(1, '', []),
			...[null, ''].map((v) => spec(1, '', [{ Tables_in_test: v }])),
			spec(1, '', [{ Tables_in_test: null }], true),
			...['malformed-row', null, []].map((r) => spec(1, '', [r])),
			spec(1, '', [{}], true),
			spec(1, '', [{ ...actRow, Extra: null }]),
			spec(1, '', [{ ...actRow, Extra: 'wp_other_table' }], true),
			spec(1, '', [otherRow]),
			spec(1, '', [otherRow], true),
			...[actRow, otherRow, 'malformed-row'].map((r) =>
				spec(2, '', [actRow, r])
			),
		];
		for (const probe of faultyProbes) {
			assert.throws(() => readMax({ probe }), /table probe/i);
			assert.throws(
				() => cleanup({ probe, deleteQuery: spec(0) }),
				/table probe/i
			);
			assert.equal(
				fs.existsSync(logPath) && read(logPath).includes('DELETE '),
				false,
				'Failed table probe must never proceed to DELETE'
			);
		}

		// 3. All 15 faulty max-ID responses fail closed without coercing to 0.
		for (const maxId of [
			...falsyRet,
			...badErrs(0),
			spec(1, 'Query execution was interrupted', [{ max_id: '0' }]),
			spec(1, '  ', [{ max_id: '0' }]),
			spec(1, null, [{ max_id: '73' }]),
			spec(1, '', [{ max_id: '73', extra: null }]),
			spec(1, '', [{ max_id: '73', extra: '99' }], true),
			...['73\n', null, false, '', '-1', 'not-a-number'].map((v) =>
				spec(1, '', [{ max_id: v }])
			),
		]) {
			assert.throws(
				() => readMax({ probe: existsProbe, maxId }),
				/Failed to read max Activity ID/i
			);
		}

		// 4. Invalid JS minActivityId fails closed BEFORE invoking WP-CLI.
		for (const badMinId of [Number.NaN, -1, 1.5, '0', null]) {
			fs.rmSync(logPath, { force: true });
			assert.throws(
				() =>
					cleanupActivityRows(badMinId, 'credential.validate', 'gh', {
						runtime,
					}),
				/invalid minActivityId/i
			);
			assert.equal(fs.existsSync(logPath), false);
		}

		// 5. Genuine absent table returns cleanly without issuing DELETE.
		cleanup({ probe: spec(0) });
		assert.equal(read(logPath).includes('DELETE '), false);

		// 6. Faulty DELETE query results fail closed; valid counts [0, 3] succeed.
		for (const deleteQuery of [
			...falsyRet,
			spec(-1),
			spec('0'),
			spec(0, 'Deadlock found when trying to get lock'),
			...badErrs(0),
			...badErrs(2),
		]) {
			assert.throws(
				() => cleanup({ probe: existsProbe, deleteQuery }),
				/mutation failed/i
			);
		}
		for (const count of [0, 3]) {
			cleanup({ probe: existsProbe, deleteQuery: spec(count) });
		}

		// 7-9. Fail-closed checks for $wpdb_delete_rows, $wpdb_select_rows, and $wpdb_insert_row.
		const suites = [
			[
				'deleteMethod',
				`$wpdb_delete_rows( 'wp_ran_booster', array( 'package' => 'a/a.php' ), 'Test delete' );`,
				/delete failed/i,
				[
					...falsyRet,
					spec(-1),
					spec(0, 'Lock wait timeout exceeded'),
					...badErrs(0),
					...badErrs(2),
				],
				[0, 2],
			],
			[
				'select',
				`$wpdb_select_rows( 'SELECT id FROM wp_ran_booster_activity', 'Test select' );`,
				/query failed/i,
				[
					...falsyRet,
					spec(0, 'Server has gone away'),
					...badErrs(0),
					...badErrs(1, [{ id: 1 }]),
				],
				[],
			],
			[
				'insertMethod',
				`$wpdb_insert_row( 'wp_ran_booster', array( 'package' => 'a/a.php' ), 'Test insert' );`,
				/insert failed/i,
				[
					...falsyRet,
					spec(0),
					spec(1, 'Duplicate entry'),
					...badErrs(1),
				],
				[1],
			],
		];
		for (const [key, php, pattern, faults, validCounts] of suites) {
			for (const fault of faults) {
				assert.throws(() => evalHelper({ [key]: fault }, php), pattern);
			}
			for (const count of validCounts) {
				assert.equal(
					evalHelper({ [key]: spec(count) }, `echo (string) ${php}`),
					String(count)
				);
			}
		}
	});
});
