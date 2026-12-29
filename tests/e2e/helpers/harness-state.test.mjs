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

const DISPOSABLE_MARKER = '.ran-booster-disposable-test-site';
const DISPOSABLE_MARKER_CONTENT = 'RAN Booster disposable test site';
const MUTATED_CONFIG = '/* mutated wp-config fixture */\n';
const ORIGINAL_CONFIG = '/* original wp-config fixture */\n';

function withFixtureSite(fn) {
	const canonicalTmpDir =
		typeof fs.realpathSync?.native === 'function'
			? fs.realpathSync.native(os.tmpdir())
			: fs.realpathSync(os.tmpdir());
	const root = fs.mkdtempSync(
		path.join(canonicalTmpDir, 'ran-e2e-harness-state-')
	);
	const scratchDir = path.join(root, 'scratch');
	const wpPath = path.join(scratchDir, 'wordpress');
	fs.mkdirSync(wpPath, { recursive: true });
	const markerPath = path.join(wpPath, DISPOSABLE_MARKER);
	const wpConfigPath = path.join(wpPath, 'wp-config.php');
	const wpConfigBackup = path.join(scratchDir, 'j05-wp-config.backup.php');
	fs.writeFileSync(markerPath, `${DISPOSABLE_MARKER_CONTENT}\n`, 'utf8');
	fs.writeFileSync(wpConfigPath, MUTATED_CONFIG, 'utf8');
	fs.writeFileSync(wpConfigBackup, ORIGINAL_CONFIG, 'utf8');

	const fixture = {
		root,
		scratchDir,
		wpPath,
		markerPath,
		wpConfigPath,
		wpConfigBackup,
	};
	try {
		return fn(fixture);
	} finally {
		fs.rmSync(root, { recursive: true, force: true });
	}
}

function restoreArgs(fixture, overrides = {}) {
	return {
		wpPath: fixture.wpPath,
		wpConfigPath: fixture.wpConfigPath,
		wpConfigBackup: fixture.wpConfigBackup,
		scratchDir: fixture.scratchDir,
		...overrides,
	};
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
	fixture,
	filename,
	bodyPhp,
	{
		namespacesPhp = '',
		siteUrlExpr = "'http://127.0.0.1:41234'",
		homeUrlExpr = "'http://127.0.0.1:41234'",
		dynamicPaths = false,
	} = {}
) {
	const wpContentDir = path.join(fixture.wpPath, 'wp-content');
	const wpPluginsDir = path.join(wpContentDir, 'plugins');
	fs.mkdirSync(wpPluginsDir, { recursive: true });
	const fakeWpCli = path.join(fixture.root, filename);
	const abspathExpr = dynamicPaths
		? `getenv( 'FAKE_ABSPATH' ) ?: ${JSON.stringify(`${fixture.wpPath}/`)}`
		: JSON.stringify(`${fixture.wpPath}/`);
	const contentExpr = dynamicPaths
		? `getenv( 'FAKE_WP_CONTENT_DIR' ) ?: ${JSON.stringify(wpContentDir)}`
		: JSON.stringify(wpContentDir);
	const pluginExpr = dynamicPaths
		? `getenv( 'FAKE_WP_PLUGIN_DIR' ) ?: ${JSON.stringify(wpPluginsDir)}`
		: JSON.stringify(wpPluginsDir);
	const prelude = [
		`define( 'ABSPATH', ${abspathExpr} );`,
		`define( 'WP_CONTENT_DIR', ${contentExpr} );`,
		`define( 'WP_PLUGIN_DIR', ${pluginExpr} );`,
		`function site_url() { return ${siteUrlExpr}; }`,
		`function home_url() { return ${homeUrlExpr}; }`,
	].join('\n');
	const dispatch = [
		`if ( ( $argv[1] ?? '' ) !== 'eval' || ! is_string( $argv[2] ?? null ) ) { fwrite( STDERR, 'Unexpected fake wp args' ); exit( 2 ); }`,
		`eval( $argv[2] );`,
	].join('\n');
	const phpCode = namespacesPhp
		? `${String.fromCharCode(60)}?php\n${namespacesPhp}\nnamespace {\n${prelude}\n${bodyPhp}\n${dispatch}\n}\n`
		: `${String.fromCharCode(60)}?php\n${prelude}\n${bodyPhp}\n${dispatch}\n`;
	fs.writeFileSync(fakeWpCli, phpCode, 'utf8');
	return {
		mode: 'self-bootstrap',
		harnessOwned: true,
		dbOwned: true,
		scratchDir: fixture.scratchDir,
		wpPath: fixture.wpPath,
		baseUrl: 'http://127.0.0.1:41234',
		phpBin: resolvePhpBin(),
		wpCliBin: fakeWpCli,
	};
}

test('restoreVerifiedWpConfigBackup restores wp-config.php and removes backup inside a verified disposable scratch site', () => {
	withFixtureSite((fixture) => {
		restoreVerifiedWpConfigBackup(restoreArgs(fixture));
		assert.equal(
			fs.readFileSync(fixture.wpConfigPath, 'utf8'),
			ORIGINAL_CONFIG
		);
		assert.equal(fs.existsSync(fixture.wpConfigBackup), false);
	});
});

test('restoreVerifiedWpConfigBackup rejects missing, symlinked, or invalid disposable-site marker before writing', () => {
	const cases = [
		{
			mutate(f) {
				fs.unlinkSync(f.markerPath);
			},
			pattern: /disposable-site marker/i,
			checkBackup: true,
		},
		{
			mutate(f) {
				const outside = path.join(f.root, 'outside-marker');
				fs.writeFileSync(
					outside,
					`${DISPOSABLE_MARKER_CONTENT}\n`,
					'utf8'
				);
				fs.unlinkSync(f.markerPath);
				fs.symlinkSync(outside, f.markerPath);
			},
			pattern: /disposable-site marker/i,
		},
		{
			mutate(f) {
				fs.writeFileSync(f.markerPath, 'not disposable', 'utf8');
			},
			pattern: /disposable-site marker content is invalid/i,
		},
	];

	for (const tc of cases) {
		withFixtureSite((fixture) => {
			tc.mutate(fixture);
			assert.throws(
				() => restoreVerifiedWpConfigBackup(restoreArgs(fixture)),
				tc.pattern
			);
			assert.equal(
				fs.readFileSync(fixture.wpConfigPath, 'utf8'),
				MUTATED_CONFIG
			);
			if (tc.checkBackup) {
				assert.equal(fs.existsSync(fixture.wpConfigBackup), true);
			}
		});
	}
});

test('restoreVerifiedWpConfigBackup rejects symlinked, non-regular, or escaped wp-config.php, site root, and backup paths before writing', () => {
	const cases = [
		{
			run(f) {
				const victim = path.join(f.root, 'victim.php');
				fs.writeFileSync(victim, '/* untouched victim */\n', 'utf8');
				fs.unlinkSync(f.wpConfigPath);
				fs.symlinkSync(victim, f.wpConfigPath);
				assert.throws(
					() => restoreVerifiedWpConfigBackup(restoreArgs(f)),
					/symlink/i
				);
				assert.equal(
					fs.readFileSync(victim, 'utf8'),
					'/* untouched victim */\n'
				);
				assert.equal(fs.existsSync(f.wpConfigBackup), true);
			},
		},
		{
			run(f) {
				const missingVictim = path.join(f.root, 'would-be-created.php');
				fs.unlinkSync(f.wpConfigPath);
				fs.symlinkSync(missingVictim, f.wpConfigPath);
				assert.throws(
					() => restoreVerifiedWpConfigBackup(restoreArgs(f)),
					/symlink/i
				);
				assert.equal(fs.existsSync(missingVictim), false);
			},
		},
		{
			run(f) {
				const outsideSite = path.join(f.root, 'outside-site');
				fs.mkdirSync(outsideSite, { recursive: true });
				const outsideConfig = path.join(outsideSite, 'wp-config.php');
				fs.writeFileSync(
					outsideConfig,
					'/* outside config */\n',
					'utf8'
				);
				assert.throws(
					() =>
						restoreVerifiedWpConfigBackup(
							restoreArgs(f, { wpConfigPath: outsideConfig })
						),
					/descend from verified root|outside verified site root/i
				);
				assert.equal(
					fs.readFileSync(outsideConfig, 'utf8'),
					'/* outside config */\n'
				);

				fs.writeFileSync(
					path.join(outsideSite, DISPOSABLE_MARKER),
					`${DISPOSABLE_MARKER_CONTENT}\n`,
					'utf8'
				);
				assert.throws(
					() =>
						restoreVerifiedWpConfigBackup(
							restoreArgs(f, {
								wpPath: outsideSite,
								wpConfigPath: outsideConfig,
							})
						),
					/descend from verified root|escapes verified scratch directory/i
				);
				assert.equal(
					fs.readFileSync(outsideConfig, 'utf8'),
					'/* outside config */\n'
				);
			},
		},
		{
			run(f) {
				const linkWpPath = path.join(f.scratchDir, 'wp-symlink');
				fs.symlinkSync(f.wpPath, linkWpPath);
				assert.throws(
					() =>
						restoreVerifiedWpConfigBackup(
							restoreArgs(f, {
								wpPath: linkWpPath,
								wpConfigPath: path.join(
									linkWpPath,
									'wp-config.php'
								),
							})
						),
					/symlink/i
				);
				assert.equal(
					fs.readFileSync(f.wpConfigPath, 'utf8'),
					MUTATED_CONFIG
				);
			},
		},
		{
			run(f) {
				const outsidePayload = path.join(f.root, 'outside.php');
				fs.writeFileSync(
					outsidePayload,
					'/* untrusted backup */\n',
					'utf8'
				);
				fs.unlinkSync(f.wpConfigBackup);
				fs.symlinkSync(outsidePayload, f.wpConfigBackup);
				assert.throws(
					() => restoreVerifiedWpConfigBackup(restoreArgs(f)),
					/backup file/i
				);
				assert.equal(
					fs.readFileSync(f.wpConfigPath, 'utf8'),
					MUTATED_CONFIG
				);
				assert.throws(
					() =>
						restoreVerifiedWpConfigBackup(
							restoreArgs(f, {
								wpConfigPath: path.join(f.wpPath, 'other.php'),
							})
						),
					/target filename must be wp-config\.php/i
				);
			},
		},
	];

	for (const tc of cases) {
		withFixtureSite((fixture) => tc.run(fixture));
	}
});

test('restoreVerifiedWpConfigBackup rejects symlink above scratchDir, hard-linked targets/backups, and self-backup before writing or deleting', () => {
	const cases = [
		{
			run(f) {
				const symlinkParent = path.join(f.root, 'symlink-parent');
				fs.symlinkSync(f.root, symlinkParent);
				const symScratch = path.join(symlinkParent, 'scratch');
				const symWp = path.join(symScratch, 'wordpress');
				const symCfg = path.join(symWp, 'wp-config.php');
				const symBak = path.join(
					symScratch,
					'j05-wp-config.backup.php'
				);
				for (const [args, pattern] of [
					[
						{
							wpPath: symWp,
							wpConfigPath: symCfg,
							wpConfigBackup: symBak,
							scratchDir: symScratch,
						},
						/symlink|not canonical/i,
					],
					[
						restoreArgs(f, { wpPath: symWp, wpConfigPath: symCfg }),
						/symlink/i,
					],
				]) {
					assert.throws(
						() => restoreVerifiedWpConfigBackup(args),
						pattern
					);
					assert.equal(
						fs.readFileSync(f.wpConfigPath, 'utf8'),
						MUTATED_CONFIG
					);
					assert.equal(fs.existsSync(f.wpConfigBackup), true);
				}
			},
		},
		{
			run(f) {
				const outsideVictim = path.join(f.root, 'outside-victim.php');
				fs.writeFileSync(
					outsideVictim,
					'/* untouched hardlink victim */\n',
					'utf8'
				);
				fs.unlinkSync(f.wpConfigPath);
				fs.linkSync(outsideVictim, f.wpConfigPath);
				assert.throws(
					() => restoreVerifiedWpConfigBackup(restoreArgs(f)),
					/hard-linked/i
				);
				assert.equal(
					fs.readFileSync(outsideVictim, 'utf8'),
					'/* untouched hardlink victim */\n'
				);
				assert.equal(fs.existsSync(f.wpConfigBackup), true);
			},
		},
		{
			run(f) {
				fs.linkSync(
					f.wpConfigBackup,
					path.join(f.root, 'backup-extra-link.php')
				);
				assert.throws(
					() => restoreVerifiedWpConfigBackup(restoreArgs(f)),
					/hard-linked/i
				);
				assert.equal(
					fs.readFileSync(f.wpConfigPath, 'utf8'),
					MUTATED_CONFIG
				);
				assert.equal(fs.existsSync(f.wpConfigBackup), true);
			},
		},
		{
			run(f) {
				assert.throws(
					() =>
						restoreVerifiedWpConfigBackup(
							restoreArgs(f, { wpConfigBackup: f.wpConfigPath })
						),
					/must not be the same file/i
				);
				assert.equal(fs.existsSync(f.wpConfigPath), true);
				assert.equal(
					fs.readFileSync(f.wpConfigPath, 'utf8'),
					MUTATED_CONFIG
				);
			},
		},
	];

	for (const tc of cases) {
		withFixtureSite((fixture) => tc.run(fixture));
	}
});

test('assertSecretInputEmpty evaluates lookup, visibility, and empty state strictly inside page.evaluate without printing prefilled tokens', async () => {
	class FakeInputElement {
		constructor({
			value = '',
			attrValue = null,
			type = 'password',
			hidden = false,
			ancestorHidden = false,
			display = 'inline-block',
			visibility = 'visible',
			opacity = '1',
			position = 'static',
			width = 200,
			height = 30,
			offsetParent = {},
			checkVisibilityResult = true,
		} = {}) {
			Object.assign(this, {
				value,
				type,
				hidden,
				offsetParent,
				_attrValue: attrValue,
				_ancestorHidden: ancestorHidden,
				_style: { display, visibility, opacity, position },
				_rect: { width, height },
				_checkVisibilityResult: checkVisibilityResult,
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
			return this._checkVisibilityResult;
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
		async evaluate(pageFunction, arg) {
			const sandbox = {
				HTMLInputElement: FakeInputElement,
				document: { querySelectorAll: () => elements },
			};
			sandbox.globalThis = sandbox;
			return vm.runInNewContext(
				`(${pageFunction.toString()})`,
				sandbox
			)(arg);
		},
	});

	const selector = '[role="dialog"] input#ran-booster-access-secret';
	await assert.doesNotReject(() =>
		assertSecretInputEmpty(
			makeStubPage([new FakeInputElement()]),
			selector,
			{
				timeout: 100,
			}
		)
	);

	const canaryToken = `${'github_pat_'}${'canary99'.repeat(4)}`;
	const rejectionCases = [
		[
			'visible prefilled value property',
			[new FakeInputElement({ value: canaryToken })],
			'non_empty',
		],
		[
			'visible prefilled value attribute',
			[new FakeInputElement({ attrValue: canaryToken })],
			'non_empty',
		],
		[
			'hidden prefilled input',
			[
				new FakeInputElement({
					value: canaryToken,
					attrValue: canaryToken,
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

	for (const [name, elements, expectedStatus] of rejectionCases) {
		let caughtError = null;
		try {
			await assertSecretInputEmpty(makeStubPage(elements), selector, {
				timeout: 120,
			});
		} catch (error) {
			caughtError = error;
		}
		assert.ok(
			caughtError instanceof Error,
			`Expected assertSecretInputEmpty to reject for ${name}.`
		);
		const serializedError = `${caughtError.message}\n${caughtError.stack || ''}`;
		assert.equal(
			serializedError.includes(canaryToken),
			false,
			`Rejection error output for ${name} must never contain the prefilled secret token.`
		);
		assert.match(
			serializedError,
			/Expected secret input to be uniquely present, visible, and empty/i
		);
		assert.match(serializedError, new RegExp(expectedStatus));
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
		(error) => error instanceof AggregateError && error.errors.length === 2
	);
	assert.deepEqual(executed, ['first', 'second']);
});

test('buildOwnedSiteCustodyEnv enforces harness ownership, canonical non-symlink paths, marker, and loopback URLs', () => {
	withFixtureSite((fixture) => {
		const validRuntime = {
			mode: 'self-bootstrap',
			harnessOwned: true,
			dbOwned: true,
			scratchDir: fixture.scratchDir,
			wpPath: fixture.wpPath,
			baseUrl: 'http://127.0.0.1:41234/',
		};
		const env = buildOwnedSiteCustodyEnv(validRuntime);
		assert.equal(env.E2E_CUSTODY_WP_PATH, fixture.wpPath);
		assert.equal(env.E2E_CUSTODY_SCRATCH_DIR, fixture.scratchDir);
		assert.equal(env.E2E_CUSTODY_SITE_URL, 'http://127.0.0.1:41234');
		assert.equal(env.E2E_CUSTODY_HOME_URL, 'http://127.0.0.1:41234');

		const outsideWp = path.join(fixture.root, 'outside-wp');
		fs.mkdirSync(outsideWp, { recursive: true });
		fs.writeFileSync(
			path.join(outsideWp, DISPOSABLE_MARKER),
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);
		const symlinkWp = path.join(fixture.scratchDir, 'wp-link');
		fs.symlinkSync(fixture.wpPath, symlinkWp);

		for (const [overrides, pattern] of [
			[{ harnessOwned: false }, /harness-owned/i],
			[{ baseUrl: 'https://example.com' }, /loopback/i],
			[{ wpPath: outsideWp }, /escapes verified scratch directory/i],
			[{ wpPath: symlinkWp }, /symlink/i],
		]) {
			assert.throws(
				() =>
					buildOwnedSiteCustodyEnv({ ...validRuntime, ...overrides }),
				pattern
			);
		}
	});
});

test('wpEval pins an explicit runtime without reading the shared runtime state file', () => {
	withFixtureSite((fixture) => {
		const fakeWpCli = path.join(fixture.scratchDir, 'fake-wp.php');
		fs.writeFileSync(
			fakeWpCli,
			`${String.fromCharCode(60)}?php echo json_encode( array_slice( $argv, 1 ) );\n`,
			'utf8'
		);
		const args = JSON.parse(
			wpEval(
				'echo "ok";',
				{},
				{
					runtime: {
						wpPath: fixture.wpPath,
						phpBin: resolvePhpBin(),
						wpCliBin: fakeWpCli,
					},
				}
			)
		);
		assert.deepEqual(args, [
			'eval',
			'echo "ok";',
			`--path=${fixture.wpPath}`,
		]);
	});
});

test('restoreOptions and cleanupActivityRows reject bad/symlinked scratchDir or missing marker before invoking WP-CLI or calling update_option/delete_option', () => {
	withFixtureSite((fixture) => {
		const mutationLogPath = path.join(fixture.root, 'option-mutations.log');
		const validRuntime = createFakeWpRuntime(
			fixture,
			'fake-wp-custody.php',
			`
			$mutation_log = ${JSON.stringify(mutationLogPath)};
			function update_option( $name, $value, $autoload = null ) {
				global $mutation_log;
				file_put_contents( $mutation_log, json_encode( array( 'op' => 'update', 'name' => $name, 'value' => $value ) ) . "\\n", FILE_APPEND );
				return true;
			}
			function delete_option( $name ) {
				global $mutation_log;
				file_put_contents( $mutation_log, json_encode( array( 'op' => 'delete', 'name' => $name ) ) . "\\n", FILE_APPEND );
				return true;
			}
			`,
			{
				siteUrlExpr:
					"getenv( 'FAKE_SITE_URL' ) ?: 'http://127.0.0.1:41234'",
				homeUrlExpr:
					"getenv( 'FAKE_HOME_URL' ) ?: 'http://127.0.0.1:41234'",
				dynamicPaths: true,
			}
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
		const symlinkScratch = path.join(fixture.root, 'scratch-link');
		fs.symlinkSync(fixture.scratchDir, symlinkScratch);
		for (const [runtimeOverrides, pattern] of [
			[
				{
					scratchDir: symlinkScratch,
					wpPath: path.join(symlinkScratch, 'wordpress'),
				},
				/symlink/i,
			],
			[
				{ scratchDir: path.join(fixture.root, 'missing-scratch') },
				/scratch directory/i,
			],
		]) {
			assert.throws(
				() =>
					restoreOptions(snapshots, {
						runtime: { ...validRuntime, ...runtimeOverrides },
					}),
				pattern
			);
			assert.equal(fs.existsSync(mutationLogPath), false);
		}

		// 2. Missing disposable-site marker rejected before WP-CLI runs for both helpers.
		fs.unlinkSync(fixture.markerPath);
		assert.throws(
			() => restoreOptions(snapshots, { runtime: validRuntime }),
			/disposable-site marker/i
		);
		assert.throws(
			() =>
				cleanupActivityRows(0, 'credential.validate', 'gh', {
					runtime: validRuntime,
				}),
			/disposable-site marker/i
		);
		assert.equal(fs.existsSync(mutationLogPath), false);
		fs.writeFileSync(
			fixture.markerPath,
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);

		// 3. PHP-side OWNED_SITE_CUSTODY_GUARD_PHP rejects mismatched site_url() before mutations.
		withEnvVar('FAKE_SITE_URL', 'http://127.0.0.1:49999', () => {
			assert.throws(
				() => restoreOptions(snapshots, { runtime: validRuntime }),
				/WordPress runtime custody verification failed/i
			);
			assert.equal(fs.existsSync(mutationLogPath), false);
		});

		// 4. Verified owned site executes update_option and delete_option cleanly.
		restoreOptions(snapshots, { runtime: validRuntime });
		const mutations = fs
			.readFileSync(mutationLogPath, 'utf8')
			.trim()
			.split('\n')
			.map((line) => JSON.parse(line));
		assert.deepEqual(mutations, [
			{ op: 'update', name: 'ran_e2e_test_existing', value: 'ok' },
			{ op: 'delete', name: 'ran_e2e_test_absent' },
		]);
	});
});

test('restoreDeploymentWakeupCron sorts restored earlier timestamps ahead of later unrelated wakeups so wp_get_ready_cron_jobs() reaches them', () => {
	withFixtureSite((fixture) => {
		const cronStatePath = path.join(fixture.root, 'cron-state.ser');
		const validRuntime = createFakeWpRuntime(
			fixture,
			'fake-wp-cron.php',
			`
			$cron_state_path = ${JSON.stringify(cronStatePath)};
			function get_option( $name, $default = false ) {
				global $cron_state_path;
				if ( 'cron' !== $name || ! is_file( $cron_state_path ) ) { return $default; }
				$raw = file_get_contents( $cron_state_path );
				return false === $raw ? $default : unserialize( $raw, array( 'allowed_classes' => false ) );
			}
			function update_option( $name, $value, $autoload = null ) {
				global $cron_state_path;
				if ( 'cron' !== $name ) { return false; }
				file_put_contents( $cron_state_path, serialize( $value ) );
				return true;
			}
			function _get_cron_array() {
				$cron = get_option( 'cron' );
				if ( ! is_array( $cron ) ) { return array(); }
				unset( $cron['version'] );
				return $cron;
			}
			function _set_cron_array( $cron ) {
				$cron = is_array( $cron ) ? $cron : array();
				$cron['version'] = 2;
				return update_option( 'cron', $cron, true );
			}
			function wp_get_ready_cron_jobs() {
				$gmt_time = microtime( true ); $results = array();
				foreach ( _get_cron_array() as $ts => $hooks ) {
					if ( $ts > $gmt_time ) { break; }
					$results[ $ts ] = $hooks;
				}
				return $results;
			}
			`,
			{
				namespacesPhp: `namespace RAN\\Deployment { final class WordPressWorkerWakeup { public const HOOK = 'ran_booster_run_deployment'; } }`,
			}
		);

		const nowSec = Math.floor(Date.now() / 1000);
		const earlierDueTs = nowSec - 120;
		const laterUnrelatedTs = nowSec + 3600;
		const tempTestTs = nowSec + 7200;
		const unrelatedEntry = `${laterUnrelatedTs} => array( 'wp_scheduled_delete' => array( 'sig_unrelated_future' => array( 'schedule' => 'daily', 'args' => array(), 'interval' => 86400 ) ) )`;

		wpEval(
			`_set_cron_array( array( ${earlierDueTs} => array( RAN\\Deployment\\WordPressWorkerWakeup::HOOK => array( 'sig_earlier_due' => array( 'schedule' => false, 'args' => array() ) ) ), ${unrelatedEntry} ) );`,
			{},
			{ runtime: validRuntime }
		);
		const snapshot = snapshotDeploymentWakeupCron(validRuntime);

		wpEval(
			`_set_cron_array( array( ${unrelatedEntry}, ${tempTestTs} => array( RAN\\Deployment\\WordPressWorkerWakeup::HOOK => array( 'sig_temp_test' => array( 'schedule' => false, 'args' => array() ) ) ) ) );`,
			{},
			{ runtime: validRuntime }
		);

		// Custody guard rejects missing disposable marker before mutating cron.
		fs.unlinkSync(fixture.markerPath);
		assert.throws(
			() => restoreDeploymentWakeupCron(validRuntime, snapshot),
			/disposable-site marker/i
		);
		fs.writeFileSync(
			fixture.markerPath,
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);

		restoreDeploymentWakeupCron(validRuntime, snapshot);
		const inspection = JSON.parse(
			wpEval(
				`
				$raw = get_option( 'cron' ); $ready = wp_get_ready_cron_jobs();
				echo json_encode( array(
					'rawKeys'      => array_keys( $raw ),
					'version'      => $raw['version'] ?? null,
					'hasEarlier'   => isset( $raw[ ${earlierDueTs} ][ RAN\\Deployment\\WordPressWorkerWakeup::HOOK ]['sig_earlier_due'] ),
					'hasUnrelated' => isset( $raw[ ${laterUnrelatedTs} ]['wp_scheduled_delete']['sig_unrelated_future'] ),
					'hasTemp'      => isset( $raw[ ${tempTestTs} ] ),
					'readyHasDue'  => isset( $ready[ ${earlierDueTs} ][ RAN\\Deployment\\WordPressWorkerWakeup::HOOK ]['sig_earlier_due'] ),
					'readyKeys'    => array_keys( $ready ),
				) );
				`,
				{},
				{ runtime: validRuntime }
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
	withFixtureSite((fixture) => {
		const queryLogPath = path.join(fixture.root, 'wpdb-queries.log');
		const validRuntime = createFakeWpRuntime(
			fixture,
			'fake-wp-wpdb.php',
			`
			final class FakeFaultWpdb {
				public string $prefix = 'wp_';
				public $last_error = '';
				public $last_result = array();
				public function __construct( private string $logPath, private array $plan ) {}
				private function runSpec( string $key, bool $withRows ) {
					$spec = $this->plan[ $key ] ?? array();
					$this->last_error = array_key_exists( 'error', $spec ) ? $spec['error'] : '';
					if ( $withRows ) {
						$rows = $spec['rows'] ?? array();
						if ( ! empty( $spec['asObjects'] ) && is_array( $rows ) ) {
							$rows = array_map( static fn( $r ) => is_array( $r ) ? (object) $r : $r, $rows );
						}
						$this->last_result = $rows;
					}
					return array_key_exists( 'return', $spec ) ? $spec['return'] : 0;
				}
				public function esc_like( string $text ): string { return addcslashes( $text, '_%\\\\' ); }
				public function prepare( string $query, ...$args ): string {
					$flat = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args;
					$idx  = 0;
					return (string) preg_replace_callback( '/%[ds]/', static function ( array $m ) use ( $flat, &$idx ): string {
						$val = $flat[ $idx++ ] ?? '';
						return '%d' === $m[0] ? (string) (int) $val : "'" . str_replace( "'", "\\\\'", (string) $val ) . "'";
					}, $query );
				}
				public function query( string $sql ) {
					file_put_contents( $this->logPath, $sql . "\\n", FILE_APPEND );
					if ( str_starts_with( $sql, 'SHOW TABLES LIKE ' ) ) { return $this->runSpec( 'probe', true ); }
					if ( str_starts_with( $sql, 'SELECT COALESCE(MAX(id), 0)' ) ) { return $this->runSpec( 'maxId', true ); }
					if ( str_starts_with( $sql, 'SELECT ' ) ) { return $this->runSpec( 'select', true ); }
					if ( str_starts_with( $sql, 'DELETE ' ) ) { return $this->runSpec( 'deleteQuery', false ); }
					throw new RuntimeException( 'Unexpected SQL in fake wpdb: ' . $sql );
				}
				public function delete( string $table, array $where, ?array $where_format = null ) {
					file_put_contents( $this->logPath, 'WPDB_DELETE ' . $table . "\\n", FILE_APPEND );
					return $this->runSpec( 'deleteMethod', false );
				}
				public function insert( string $table, array $data, ?array $format = null ) {
					file_put_contents( $this->logPath, 'WPDB_INSERT ' . $table . "\\n", FILE_APPEND );
					return $this->runSpec( 'insertMethod', false );
				}
			}
			$plan_raw = getenv( 'FAKE_WPDB_PLAN' );
			$plan     = is_string( $plan_raw ) && '' !== $plan_raw ? json_decode( $plan_raw, true ) : array();
			$wpdb     = new FakeFaultWpdb( ${JSON.stringify(queryLogPath)}, is_array( $plan ) ? $plan : array() );
			`,
			{
				namespacesPhp: `namespace RAN\\Activity { final class ActivityStore { public const TABLE_SUFFIX = 'ran_booster_activity'; } }`,
			}
		);

		const withWpdbPlan = (plan, fn) => {
			fs.rmSync(queryLogPath, { force: true });
			return withEnvVar('FAKE_WPDB_PLAN', JSON.stringify(plan), fn);
		};
		const evalHelper = (plan, php) =>
			withWpdbPlan(plan, () =>
				wpEval(
					`${FAIL_CLOSED_WPDB_HELPERS_PHP}\n${php}`,
					{},
					{ runtime: validRuntime }
				)
			);

		const activityRow = { Tables_in_test: 'wp_ran_booster_activity' };
		const otherRow = { Tables_in_test: 'wp_other_table' };
		const tableExistsProbe = { return: 1, rows: [activityRow], error: '' };
		const f = (ret, error = '', rows = [], asObjects = false) => ({
			return: ret,
			error,
			rows,
			...(asObjects ? { asObjects: true } : {}),
		});

		// 1. Genuine absent, empty ('0'), and populated ('73') tables succeed.
		for (const [plan, expected] of [
			[{ probe: f(0) }, 0],
			[
				{ probe: tableExistsProbe, maxId: f(1, '', [{ max_id: '0' }]) },
				0,
			],
			[
				{
					probe: { ...tableExistsProbe, asObjects: true },
					maxId: f(1, '', [{ max_id: '73' }]),
				},
				73,
			],
		]) {
			assert.equal(
				withWpdbPlan(plan, () =>
					readMaxActivityId({ runtime: validRuntime })
				),
				expected
			);
		}

		// 2. All 22 faulty/malformed table probes fail closed and never proceed to DELETE.
		const faultyProbes = [
			f(false),
			f(null),
			f(0, 'Lost connection to MySQL server'),
			f(0, '  '),
			f(0, null),
			f(1, '  ', [activityRow]),
			f(1, null, [activityRow]),
			f(1, '', []),
			f(1, '', [{ Tables_in_test: null }]),
			f(1, '', [{ Tables_in_test: null }], true),
			f(1, '', [{ Tables_in_test: '' }]),
			f(1, '', ['malformed-row']),
			f(1, '', [null]),
			f(1, '', [[]]),
			f(1, '', [{}], true),
			f(1, '', [{ ...activityRow, Extra: null }]),
			f(1, '', [{ ...activityRow, Extra: 'wp_other_table' }], true),
			f(1, '', [otherRow]),
			f(1, '', [otherRow], true),
			f(2, '', [activityRow, activityRow]),
			f(2, '', [activityRow, otherRow]),
			f(2, '', [activityRow, 'malformed-row']),
		];
		for (const faultyProbe of faultyProbes) {
			assert.throws(
				() =>
					withWpdbPlan({ probe: faultyProbe }, () =>
						readMaxActivityId({ runtime: validRuntime })
					),
				/table probe/i
			);
			assert.throws(
				() =>
					withWpdbPlan(
						{ probe: faultyProbe, deleteQuery: f(0) },
						() =>
							cleanupActivityRows(
								10,
								'credential.validate',
								'gh',
								{ runtime: validRuntime }
							)
					),
				/table probe/i
			);
			const logged = fs.existsSync(queryLogPath)
				? fs.readFileSync(queryLogPath, 'utf8')
				: '';
			assert.equal(
				logged.includes('DELETE '),
				false,
				'Failed table probe must never proceed to DELETE'
			);
		}

		// 3. All 15 faulty max-ID responses fail closed without coercing to 0.
		const faultyMaxIds = [
			f(false),
			f(null),
			f(0, '  '),
			f(0, null),
			f(1, 'Query execution was interrupted', [{ max_id: '0' }]),
			f(1, '  ', [{ max_id: '0' }]),
			f(1, null, [{ max_id: '73' }]),
			f(1, '', [{ max_id: '73', extra: null }]),
			f(1, '', [{ max_id: '73', extra: '99' }], true),
			f(1, '', [{ max_id: '73\n' }]),
			f(1, '', [{ max_id: null }]),
			f(1, '', [{ max_id: false }]),
			f(1, '', [{ max_id: '' }]),
			f(1, '', [{ max_id: '-1' }]),
			f(1, '', [{ max_id: 'not-a-number' }]),
		];
		for (const maxId of faultyMaxIds) {
			assert.throws(
				() =>
					withWpdbPlan({ probe: tableExistsProbe, maxId }, () =>
						readMaxActivityId({ runtime: validRuntime })
					),
				/Failed to read max Activity ID/i
			);
		}

		// 4. Invalid JS minActivityId fails closed BEFORE invoking WP-CLI.
		for (const badMinId of [Number.NaN, -1, 1.5, '0', null]) {
			fs.rmSync(queryLogPath, { force: true });
			assert.throws(
				() =>
					cleanupActivityRows(badMinId, 'credential.validate', 'gh', {
						runtime: validRuntime,
					}),
				/invalid minActivityId/i
			);
			assert.equal(fs.existsSync(queryLogPath), false);
		}

		// 5. Genuine absent table returns cleanly without issuing DELETE.
		withWpdbPlan({ probe: f(0) }, () =>
			cleanupActivityRows(10, 'credential.validate', 'gh', {
				runtime: validRuntime,
			})
		);
		assert.equal(
			fs.readFileSync(queryLogPath, 'utf8').includes('DELETE '),
			false
		);

		// 6. Faulty DELETE query results fail closed; valid counts [0, 3] succeed.
		for (const deleteQuery of [
			f(null),
			f(false),
			f(-1),
			f('0'),
			f(0, 'Deadlock found when trying to get lock'),
			f(0, '  '),
			f(0, null),
			f(2, '  '),
			f(2, null),
		]) {
			assert.throws(
				() =>
					withWpdbPlan({ probe: tableExistsProbe, deleteQuery }, () =>
						cleanupActivityRows(10, 'credential.validate', 'gh', {
							runtime: validRuntime,
						})
					),
				/mutation failed/i
			);
		}
		for (const count of [0, 3]) {
			withWpdbPlan(
				{ probe: tableExistsProbe, deleteQuery: f(count) },
				() =>
					cleanupActivityRows(10, 'credential.validate', 'gh', {
						runtime: validRuntime,
					})
			);
		}

		// 7-9. Fail-closed checks for $wpdb_delete_rows, $wpdb_select_rows, and $wpdb_insert_row.
		const helperFaultSuites = [
			{
				planKey: 'deleteMethod',
				php: `$wpdb_delete_rows( 'wp_ran_booster', array( 'package' => 'a/a.php' ), 'Test delete' );`,
				pattern: /delete failed/i,
				faults: [
					f(null),
					f(false),
					f(-1),
					f(0, 'Lock wait timeout exceeded'),
					f(0, '  '),
					f(0, null),
					f(2, '  '),
					f(2, null),
				],
				validCounts: [0, 2],
			},
			{
				planKey: 'select',
				php: `$wpdb_select_rows( 'SELECT id FROM wp_ran_booster_activity', 'Test select' );`,
				pattern: /query failed/i,
				faults: [
					f(false),
					f(null),
					f(0, 'Server has gone away'),
					f(0, '  '),
					f(0, null),
					f(1, '  ', [{ id: 1 }]),
					f(1, null, [{ id: 1 }]),
				],
				validCounts: [],
			},
			{
				planKey: 'insertMethod',
				php: `$wpdb_insert_row( 'wp_ran_booster', array( 'package' => 'a/a.php' ), 'Test insert' );`,
				pattern: /insert failed/i,
				faults: [
					f(null),
					f(false),
					f(0),
					f(1, 'Duplicate entry'),
					f(1, '  '),
					f(1, null),
				],
				validCounts: [1],
			},
		];
		for (const suite of helperFaultSuites) {
			for (const fault of suite.faults) {
				assert.throws(
					() => evalHelper({ [suite.planKey]: fault }, suite.php),
					suite.pattern
				);
			}
			for (const count of suite.validCounts) {
				assert.equal(
					evalHelper(
						{ [suite.planKey]: f(count) },
						`echo (string) ${suite.php}`
					),
					String(count)
				);
			}
		}
	});
});
