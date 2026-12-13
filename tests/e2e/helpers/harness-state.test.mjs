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
	assertSecretInputEmpty,
	buildOwnedSiteCustodyEnv,
	cleanupActivityRows,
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

function createFixtureSite() {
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
	fs.writeFileSync(wpConfigPath, '/* mutated wp-config fixture */\n', 'utf8');
	fs.writeFileSync(
		wpConfigBackup,
		'/* original wp-config fixture */\n',
		'utf8'
	);

	return {
		root,
		scratchDir,
		wpPath,
		markerPath,
		wpConfigPath,
		wpConfigBackup,
		cleanup() {
			fs.rmSync(root, { recursive: true, force: true });
		},
	};
}

test('restoreVerifiedWpConfigBackup restores wp-config.php and removes backup inside a verified disposable scratch site', () => {
	const fixture = createFixtureSite();
	try {
		restoreVerifiedWpConfigBackup({
			wpPath: fixture.wpPath,
			wpConfigPath: fixture.wpConfigPath,
			wpConfigBackup: fixture.wpConfigBackup,
			scratchDir: fixture.scratchDir,
		});

		assert.equal(
			fs.readFileSync(fixture.wpConfigPath, 'utf8'),
			'/* original wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(fixture.wpConfigBackup), false);
	} finally {
		fixture.cleanup();
	}
});

test('restoreVerifiedWpConfigBackup rejects missing, symlinked, or invalid disposable-site marker before writing', () => {
	// 1. Missing marker.
	const missingFixture = createFixtureSite();
	try {
		fs.unlinkSync(missingFixture.markerPath);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: missingFixture.wpPath,
					wpConfigPath: missingFixture.wpConfigPath,
					wpConfigBackup: missingFixture.wpConfigBackup,
					scratchDir: missingFixture.scratchDir,
				}),
			/disposable-site marker/i
		);
		assert.equal(
			fs.readFileSync(missingFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(missingFixture.wpConfigBackup), true);
	} finally {
		missingFixture.cleanup();
	}

	// 2. Symlinked marker pointing to a valid marker file elsewhere.
	const symlinkMarkerFixture = createFixtureSite();
	try {
		const outsideMarker = path.join(
			symlinkMarkerFixture.root,
			'outside-marker'
		);
		fs.writeFileSync(
			outsideMarker,
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);
		fs.unlinkSync(symlinkMarkerFixture.markerPath);
		fs.symlinkSync(outsideMarker, symlinkMarkerFixture.markerPath);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: symlinkMarkerFixture.wpPath,
					wpConfigPath: symlinkMarkerFixture.wpConfigPath,
					wpConfigBackup: symlinkMarkerFixture.wpConfigBackup,
					scratchDir: symlinkMarkerFixture.scratchDir,
				}),
			/disposable-site marker/i
		);
		assert.equal(
			fs.readFileSync(symlinkMarkerFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		symlinkMarkerFixture.cleanup();
	}

	// 3. Wrong marker content.
	const badContentFixture = createFixtureSite();
	try {
		fs.writeFileSync(
			badContentFixture.markerPath,
			'not disposable',
			'utf8'
		);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: badContentFixture.wpPath,
					wpConfigPath: badContentFixture.wpConfigPath,
					wpConfigBackup: badContentFixture.wpConfigBackup,
					scratchDir: badContentFixture.scratchDir,
				}),
			/disposable-site marker content is invalid/i
		);
		assert.equal(
			fs.readFileSync(badContentFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		badContentFixture.cleanup();
	}
});

test('restoreVerifiedWpConfigBackup rejects symlinked, non-regular, or escaped wp-config.php, site root, and backup paths before writing', () => {
	// 1. Symlinked wp-config.php pointing outside scratchDir.
	const symlinkTargetFixture = createFixtureSite();
	try {
		const victimFile = path.join(symlinkTargetFixture.root, 'victim.php');
		fs.writeFileSync(victimFile, '/* untouched victim */\n', 'utf8');
		fs.unlinkSync(symlinkTargetFixture.wpConfigPath);
		fs.symlinkSync(victimFile, symlinkTargetFixture.wpConfigPath);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: symlinkTargetFixture.wpPath,
					wpConfigPath: symlinkTargetFixture.wpConfigPath,
					wpConfigBackup: symlinkTargetFixture.wpConfigBackup,
					scratchDir: symlinkTargetFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(
			fs.readFileSync(victimFile, 'utf8'),
			'/* untouched victim */\n'
		);
		assert.equal(fs.existsSync(symlinkTargetFixture.wpConfigBackup), true);
	} finally {
		symlinkTargetFixture.cleanup();
	}

	// 2. Dangling symlink at wp-config.php.
	const danglingFixture = createFixtureSite();
	try {
		const nonExistentVictim = path.join(
			danglingFixture.root,
			'would-be-created.php'
		);
		fs.unlinkSync(danglingFixture.wpConfigPath);
		fs.symlinkSync(nonExistentVictim, danglingFixture.wpConfigPath);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: danglingFixture.wpPath,
					wpConfigPath: danglingFixture.wpConfigPath,
					wpConfigBackup: danglingFixture.wpConfigBackup,
					scratchDir: danglingFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(fs.existsSync(nonExistentVictim), false);
	} finally {
		danglingFixture.cleanup();
	}

	// 3. Escaped wpConfigPath outside verified siteRoot / scratchDir.
	const escapedFixture = createFixtureSite();
	try {
		const outsideSite = path.join(escapedFixture.root, 'outside-site');
		fs.mkdirSync(outsideSite, { recursive: true });
		const outsideConfig = path.join(outsideSite, 'wp-config.php');
		fs.writeFileSync(outsideConfig, '/* outside config */\n', 'utf8');

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: escapedFixture.wpPath,
					wpConfigPath: outsideConfig,
					wpConfigBackup: escapedFixture.wpConfigBackup,
					scratchDir: escapedFixture.scratchDir,
				}),
			/descend from verified root|outside verified site root/i
		);
		assert.equal(
			fs.readFileSync(outsideConfig, 'utf8'),
			'/* outside config */\n'
		);

		// Also reject when wpPath itself points outside scratchDir (even with a marker).
		fs.writeFileSync(
			path.join(outsideSite, DISPOSABLE_MARKER),
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: outsideSite,
					wpConfigPath: outsideConfig,
					wpConfigBackup: escapedFixture.wpConfigBackup,
					scratchDir: escapedFixture.scratchDir,
				}),
			/descend from verified root|escapes verified scratch directory/i
		);
		assert.equal(
			fs.readFileSync(outsideConfig, 'utf8'),
			'/* outside config */\n'
		);
	} finally {
		escapedFixture.cleanup();
	}

	// 4. Symlinked site root inside scratchDir.
	const symlinkSiteFixture = createFixtureSite();
	try {
		const linkWpPath = path.join(
			symlinkSiteFixture.scratchDir,
			'wp-symlink'
		);
		fs.symlinkSync(symlinkSiteFixture.wpPath, linkWpPath);
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: linkWpPath,
					wpConfigPath: path.join(linkWpPath, 'wp-config.php'),
					wpConfigBackup: symlinkSiteFixture.wpConfigBackup,
					scratchDir: symlinkSiteFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(
			fs.readFileSync(symlinkSiteFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		symlinkSiteFixture.cleanup();
	}

	// 5. Symlinked backup file and non-wp-config.php target filename.
	const backupFixture = createFixtureSite();
	try {
		const outsidePayload = path.join(backupFixture.root, 'outside.php');
		fs.writeFileSync(outsidePayload, '/* untrusted backup */\n', 'utf8');
		fs.unlinkSync(backupFixture.wpConfigBackup);
		fs.symlinkSync(outsidePayload, backupFixture.wpConfigBackup);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: backupFixture.wpPath,
					wpConfigPath: backupFixture.wpConfigPath,
					wpConfigBackup: backupFixture.wpConfigBackup,
					scratchDir: backupFixture.scratchDir,
				}),
			/backup file/i
		);
		assert.equal(
			fs.readFileSync(backupFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: backupFixture.wpPath,
					wpConfigPath: path.join(backupFixture.wpPath, 'other.php'),
					wpConfigBackup: backupFixture.wpConfigBackup,
					scratchDir: backupFixture.scratchDir,
				}),
			/target filename must be wp-config\.php/i
		);
	} finally {
		backupFixture.cleanup();
	}
});

test('restoreVerifiedWpConfigBackup rejects symlink above scratchDir, hard-linked targets/backups, and self-backup before writing or deleting', () => {
	// 1. Symlink above scratchDir (ancestor symlink).
	const ancestorLinkFixture = createFixtureSite();
	try {
		const symlinkParent = path.join(
			ancestorLinkFixture.root,
			'symlink-parent'
		);
		fs.symlinkSync(ancestorLinkFixture.root, symlinkParent);
		const symlinkedScratchDir = path.join(symlinkParent, 'scratch');
		const symlinkedWpPath = path.join(symlinkedScratchDir, 'wordpress');
		const symlinkedWpConfig = path.join(symlinkedWpPath, 'wp-config.php');
		const symlinkedBackup = path.join(
			symlinkedScratchDir,
			'j05-wp-config.backup.php'
		);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: symlinkedWpPath,
					wpConfigPath: symlinkedWpConfig,
					wpConfigBackup: symlinkedBackup,
					scratchDir: symlinkedScratchDir,
				}),
			/symlink|not canonical/i
		);
		assert.equal(
			fs.readFileSync(ancestorLinkFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(ancestorLinkFixture.wpConfigBackup), true);

		// Also reject when scratchDir is canonical but wpPath/wpConfigPath traverse an ancestor symlink.
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: symlinkedWpPath,
					wpConfigPath: symlinkedWpConfig,
					wpConfigBackup: ancestorLinkFixture.wpConfigBackup,
					scratchDir: ancestorLinkFixture.scratchDir,
				}),
			/symlink/i
		);
		assert.equal(
			fs.readFileSync(ancestorLinkFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(ancestorLinkFixture.wpConfigBackup), true);
	} finally {
		ancestorLinkFixture.cleanup();
	}

	// 2. Hard-linked wp-config.php target pointing to a file outside scratchDir.
	const hardLinkTargetFixture = createFixtureSite();
	try {
		const outsideVictim = path.join(
			hardLinkTargetFixture.root,
			'outside-victim.php'
		);
		fs.writeFileSync(
			outsideVictim,
			'/* untouched hardlink victim */\n',
			'utf8'
		);
		fs.unlinkSync(hardLinkTargetFixture.wpConfigPath);
		fs.linkSync(outsideVictim, hardLinkTargetFixture.wpConfigPath);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: hardLinkTargetFixture.wpPath,
					wpConfigPath: hardLinkTargetFixture.wpConfigPath,
					wpConfigBackup: hardLinkTargetFixture.wpConfigBackup,
					scratchDir: hardLinkTargetFixture.scratchDir,
				}),
			/hard-linked/i
		);
		assert.equal(
			fs.readFileSync(outsideVictim, 'utf8'),
			'/* untouched hardlink victim */\n'
		);
		assert.equal(fs.existsSync(hardLinkTargetFixture.wpConfigBackup), true);
	} finally {
		hardLinkTargetFixture.cleanup();
	}

	// 3. Hard-linked backup file.
	const hardLinkBackupFixture = createFixtureSite();
	try {
		const backupExtraLink = path.join(
			hardLinkBackupFixture.root,
			'backup-extra-link.php'
		);
		fs.linkSync(hardLinkBackupFixture.wpConfigBackup, backupExtraLink);

		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: hardLinkBackupFixture.wpPath,
					wpConfigPath: hardLinkBackupFixture.wpConfigPath,
					wpConfigBackup: hardLinkBackupFixture.wpConfigBackup,
					scratchDir: hardLinkBackupFixture.scratchDir,
				}),
			/hard-linked/i
		);
		assert.equal(
			fs.readFileSync(hardLinkBackupFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
		assert.equal(fs.existsSync(hardLinkBackupFixture.wpConfigBackup), true);
	} finally {
		hardLinkBackupFixture.cleanup();
	}

	// 4. Self-backup: wp-config.php supplied as its own backup must never be overwritten or deleted.
	const selfBackupFixture = createFixtureSite();
	try {
		assert.throws(
			() =>
				restoreVerifiedWpConfigBackup({
					wpPath: selfBackupFixture.wpPath,
					wpConfigPath: selfBackupFixture.wpConfigPath,
					wpConfigBackup: selfBackupFixture.wpConfigPath,
					scratchDir: selfBackupFixture.scratchDir,
				}),
			/must not be the same file/i
		);
		assert.equal(fs.existsSync(selfBackupFixture.wpConfigPath), true);
		assert.equal(
			fs.readFileSync(selfBackupFixture.wpConfigPath, 'utf8'),
			'/* mutated wp-config fixture */\n'
		);
	} finally {
		selfBackupFixture.cleanup();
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
			this.value = value;
			this._attrValue = attrValue;
			this.type = type;
			this.hidden = hidden;
			this._ancestorHidden = ancestorHidden;
			this._style = { display, visibility, opacity, position };
			this._rect = { width, height };
			this.offsetParent = offsetParent;
			this._checkVisibilityResult = checkVisibilityResult;
			this.ownerDocument = {
				defaultView: {
					HTMLInputElement: FakeInputElement,
					getComputedStyle: (el) => el._style,
				},
			};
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
				document: {
					querySelectorAll: () => elements,
				},
			};
			sandbox.globalThis = sandbox;
			const compiled = vm.runInNewContext(
				`(${pageFunction.toString()})`,
				sandbox
			);
			return compiled(arg);
		},
	});

	await assert.doesNotReject(() =>
		assertSecretInputEmpty(
			makeStubPage([new FakeInputElement()]),
			'[role="dialog"] input#ran-booster-access-secret',
			{ timeout: 100 }
		)
	);

	const canaryToken = `${'github_pat_'}${'canary99'.repeat(4)}`;
	const rejectionCases = [
		{
			name: 'visible prefilled value property',
			elements: [new FakeInputElement({ value: canaryToken })],
			expectedStatus: 'non_empty',
		},
		{
			name: 'visible prefilled value attribute',
			elements: [new FakeInputElement({ attrValue: canaryToken })],
			expectedStatus: 'non_empty',
		},
		{
			name: 'hidden prefilled input',
			elements: [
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
			expectedStatus: 'hidden',
		},
		{
			name: 'missing input',
			elements: [],
			expectedStatus: 'missing',
		},
		{
			name: 'ambiguous multiple matches',
			elements: [new FakeInputElement(), new FakeInputElement()],
			expectedStatus: 'ambiguous',
		},
	];

	for (const testCase of rejectionCases) {
		let caughtError = null;
		try {
			await assertSecretInputEmpty(
				makeStubPage(testCase.elements),
				'[role="dialog"] input#ran-booster-access-secret',
				{ timeout: 120 }
			);
		} catch (error) {
			caughtError = error;
		}
		assert.ok(
			caughtError instanceof Error,
			`Expected assertSecretInputEmpty to reject for ${testCase.name}.`
		);
		const serializedError = `${caughtError.message}\n${caughtError.stack || ''}`;
		assert.equal(
			serializedError.includes(canaryToken),
			false,
			`Rejection error output for ${testCase.name} must never contain the prefilled secret token.`
		);
		assert.match(
			serializedError,
			/Expected secret input to be uniquely present, visible, and empty/i
		);
		assert.match(serializedError, new RegExp(testCase.expectedStatus));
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
		(error) => {
			assert.ok(error instanceof AggregateError);
			assert.equal(error.errors.length, 2);
			return true;
		}
	);
	assert.deepEqual(executed, ['first', 'second']);
});

test('buildOwnedSiteCustodyEnv enforces harness ownership, canonical non-symlink paths, marker, and loopback URLs', () => {
	const fixture = createFixtureSite();
	try {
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

		// Non-owned runtime is rejected.
		assert.throws(
			() =>
				buildOwnedSiteCustodyEnv({
					...validRuntime,
					harnessOwned: false,
				}),
			/harness-owned/i
		);

		// Non-loopback URL is rejected.
		assert.throws(
			() =>
				buildOwnedSiteCustodyEnv({
					...validRuntime,
					baseUrl: 'https://example.com',
				}),
			/loopback/i
		);

		// Escaped wpPath is rejected even with a valid marker.
		const outsideWp = path.join(fixture.root, 'outside-wp');
		fs.mkdirSync(outsideWp, { recursive: true });
		fs.writeFileSync(
			path.join(outsideWp, DISPOSABLE_MARKER),
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);
		assert.throws(
			() =>
				buildOwnedSiteCustodyEnv({
					...validRuntime,
					wpPath: outsideWp,
				}),
			/escapes verified scratch directory/i
		);

		// Symlinked wpPath is rejected.
		const symlinkWp = path.join(fixture.scratchDir, 'wp-link');
		fs.symlinkSync(fixture.wpPath, symlinkWp);
		assert.throws(
			() =>
				buildOwnedSiteCustodyEnv({
					...validRuntime,
					wpPath: symlinkWp,
				}),
			/symlink/i
		);
	} finally {
		fixture.cleanup();
	}
});

test('wpEval pins an explicit runtime without reading the shared runtime state file', () => {
	const fixture = createFixtureSite();
	try {
		const fakeWpCli = path.join(fixture.scratchDir, 'fake-wp.php');
		fs.writeFileSync(
			fakeWpCli,
			`${String.fromCharCode(60)}?php echo json_encode( array_slice( $argv, 1 ) );\n`,
			'utf8'
		);
		const output = wpEval(
			'echo "ok";',
			{},
			{
				runtime: {
					wpPath: fixture.wpPath,
					phpBin: resolvePhpBin(),
					wpCliBin: fakeWpCli,
				},
			}
		);
		const args = JSON.parse(output);
		assert.equal(args[0], 'eval');
		assert.equal(args[1], 'echo "ok";');
		assert.equal(args[2], `--path=${fixture.wpPath}`);
	} finally {
		fixture.cleanup();
	}
});

test('restoreOptions and cleanupActivityRows reject bad/symlinked scratchDir or missing marker before invoking WP-CLI or calling update_option/delete_option', () => {
	const fixture = createFixtureSite();
	try {
		const wpContentDir = path.join(fixture.wpPath, 'wp-content');
		const wpPluginsDir = path.join(wpContentDir, 'plugins');
		fs.mkdirSync(wpPluginsDir, { recursive: true });

		const mutationLogPath = path.join(fixture.root, 'option-mutations.log');
		const fakeWpCli = path.join(fixture.root, 'fake-wp-custody.php');
		fs.writeFileSync(
			fakeWpCli,
			[
				`${String.fromCharCode(60)}?php`,
				`// Stub WP-CLI eval runner that executes the passed PHP code and records any option/DB mutation.`,
				`$mutation_log = ${JSON.stringify(mutationLogPath)};`,
				`define( 'ABSPATH', getenv( 'FAKE_ABSPATH' ) ?: ${JSON.stringify(`${fixture.wpPath}/`)} );`,
				`define( 'WP_CONTENT_DIR', getenv( 'FAKE_WP_CONTENT_DIR' ) ?: ${JSON.stringify(wpContentDir)} );`,
				`define( 'WP_PLUGIN_DIR', getenv( 'FAKE_WP_PLUGIN_DIR' ) ?: ${JSON.stringify(wpPluginsDir)} );`,
				`function site_url() { return getenv( 'FAKE_SITE_URL' ) ?: 'http://127.0.0.1:41234'; }`,
				`function home_url() { return getenv( 'FAKE_HOME_URL' ) ?: 'http://127.0.0.1:41234'; }`,
				`function update_option( $name, $value, $autoload = null ) {`,
				`	global $mutation_log;`,
				`	file_put_contents( $mutation_log, json_encode( array( 'op' => 'update', 'name' => $name, 'value' => $value ) ) . "\\n", FILE_APPEND );`,
				`	return true;`,
				`}`,
				`function delete_option( $name ) {`,
				`	global $mutation_log;`,
				`	file_put_contents( $mutation_log, json_encode( array( 'op' => 'delete', 'name' => $name ) ) . "\\n", FILE_APPEND );`,
				`	return true;`,
				`}`,
				`if ( ( $argv[1] ?? '' ) !== 'eval' || ! is_string( $argv[2] ?? null ) ) {`,
				`	fwrite( STDERR, 'Unexpected fake wp args' );`,
				`	exit( 2 );`,
				`}`,
				`eval( $argv[2] );`,
				``,
			].join('\n'),
			'utf8'
		);

		const validRuntime = {
			mode: 'self-bootstrap',
			harnessOwned: true,
			dbOwned: true,
			scratchDir: fixture.scratchDir,
			wpPath: fixture.wpPath,
			baseUrl: 'http://127.0.0.1:41234',
			phpBin: resolvePhpBin(),
			wpCliBin: fakeWpCli,
		};

		const snapshots = {
			ran_e2e_test_existing: {
				exists: true,
				serializedBase64: Buffer.from('s:2:"ok";', 'utf8').toString(
					'base64'
				),
			},
			ran_e2e_test_absent: {
				exists: false,
				serializedBase64: null,
			},
		};

		// 1. Symlinked scratchDir is rejected in Node before WP-CLI runs.
		const symlinkScratch = path.join(fixture.root, 'scratch-link');
		fs.symlinkSync(fixture.scratchDir, symlinkScratch);
		assert.throws(
			() =>
				restoreOptions(snapshots, {
					runtime: {
						...validRuntime,
						scratchDir: symlinkScratch,
						wpPath: path.join(symlinkScratch, 'wordpress'),
					},
				}),
			/symlink/i
		);
		assert.equal(fs.existsSync(mutationLogPath), false);

		// 2. Missing scratchDir is rejected in Node before WP-CLI runs.
		assert.throws(
			() =>
				restoreOptions(snapshots, {
					runtime: {
						...validRuntime,
						scratchDir: path.join(fixture.root, 'missing-scratch'),
					},
				}),
			/scratch directory/i
		);
		assert.equal(fs.existsSync(mutationLogPath), false);

		// 3. Missing disposable-site marker is rejected before WP-CLI runs (both restoreOptions and cleanupActivityRows).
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

		// Restore marker for PHP-side custody guard verification.
		fs.writeFileSync(
			fixture.markerPath,
			`${DISPOSABLE_MARKER_CONTENT}\n`,
			'utf8'
		);

		// 4. PHP-side OWNED_SITE_CUSTODY_GUARD_PHP rejects mismatched site_url() BEFORE update_option/delete_option.
		const prevFakeSiteUrl = process.env.FAKE_SITE_URL;
		process.env.FAKE_SITE_URL = 'http://127.0.0.1:49999';
		try {
			assert.throws(
				() => restoreOptions(snapshots, { runtime: validRuntime }),
				/WordPress runtime custody verification failed/i
			);
			assert.equal(fs.existsSync(mutationLogPath), false);
		} finally {
			if (prevFakeSiteUrl === undefined) {
				delete process.env.FAKE_SITE_URL;
			} else {
				process.env.FAKE_SITE_URL = prevFakeSiteUrl;
			}
		}

		// 5. Verified owned site executes update_option and delete_option cleanly.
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
	} finally {
		fixture.cleanup();
	}
});

test('restoreDeploymentWakeupCron sorts restored earlier timestamps ahead of later unrelated wakeups so wp_get_ready_cron_jobs() reaches them', () => {
	const fixture = createFixtureSite();
	try {
		const wpContentDir = path.join(fixture.wpPath, 'wp-content');
		const wpPluginsDir = path.join(wpContentDir, 'plugins');
		fs.mkdirSync(wpPluginsDir, { recursive: true });

		const cronStatePath = path.join(fixture.root, 'cron-state.ser');
		const fakeWpCli = path.join(fixture.root, 'fake-wp-cron.php');
		fs.writeFileSync(
			fakeWpCli,
			[
				`${String.fromCharCode(60)}?php`,
				`namespace RAN\\Deployment {`,
				`	final class WordPressWorkerWakeup {`,
				`		public const HOOK = 'ran_booster_run_deployment';`,
				`	}`,
				`}`,
				`namespace {`,
				`	$cron_state_path = ${JSON.stringify(cronStatePath)};`,
				`	define( 'ABSPATH', ${JSON.stringify(`${fixture.wpPath}/`)} );`,
				`	define( 'WP_CONTENT_DIR', ${JSON.stringify(wpContentDir)} );`,
				`	define( 'WP_PLUGIN_DIR', ${JSON.stringify(wpPluginsDir)} );`,
				`	function site_url() { return 'http://127.0.0.1:41234'; }`,
				`	function home_url() { return 'http://127.0.0.1:41234'; }`,
				`	function get_option( $name, $default = false ) {`,
				`		global $cron_state_path;`,
				`		if ( 'cron' !== $name || ! is_file( $cron_state_path ) ) {`,
				`			return $default;`,
				`		}`,
				`		$raw = file_get_contents( $cron_state_path );`,
				`		return false === $raw ? $default : unserialize( $raw, array( 'allowed_classes' => false ) );`,
				`	}`,
				`	function update_option( $name, $value, $autoload = null ) {`,
				`		global $cron_state_path;`,
				`		if ( 'cron' !== $name ) {`,
				`			return false;`,
				`		}`,
				`		file_put_contents( $cron_state_path, serialize( $value ) );`,
				`		return true;`,
				`	}`,
				`	function _get_cron_array() {`,
				`		$cron = get_option( 'cron' );`,
				`		if ( ! is_array( $cron ) ) {`,
				`			return array();`,
				`		}`,
				`		unset( $cron['version'] );`,
				`		return $cron;`,
				`	}`,
				`	function _set_cron_array( $cron ) {`,
				`		if ( ! is_array( $cron ) ) {`,
				`			$cron = array();`,
				`		}`,
				`		$cron['version'] = 2;`,
				`		return update_option( 'cron', $cron, true );`,
				`	}`,
				`	// Faithful WordPress Core wp_get_ready_cron_jobs() stops scanning at the first future timestamp.`,
				`	function wp_get_ready_cron_jobs() {`,
				`		$crons    = _get_cron_array();`,
				`		$gmt_time = microtime( true );`,
				`		$results  = array();`,
				`		foreach ( $crons as $timestamp => $cronhooks ) {`,
				`			if ( $timestamp > $gmt_time ) {`,
				`				break;`,
				`			}`,
				`			$results[ $timestamp ] = $cronhooks;`,
				`		}`,
				`		return $results;`,
				`	}`,
				`	if ( ( $argv[1] ?? '' ) !== 'eval' || ! is_string( $argv[2] ?? null ) ) {`,
				`		fwrite( STDERR, 'Unexpected fake wp args' );`,
				`		exit( 2 );`,
				`	}`,
				`	eval( $argv[2] );`,
				`}`,
				``,
			].join('\n'),
			'utf8'
		);

		const validRuntime = {
			mode: 'self-bootstrap',
			harnessOwned: true,
			dbOwned: true,
			scratchDir: fixture.scratchDir,
			wpPath: fixture.wpPath,
			baseUrl: 'http://127.0.0.1:41234',
			phpBin: resolvePhpBin(),
			wpCliBin: fakeWpCli,
		};

		const nowSec = Math.floor(Date.now() / 1000);
		const earlierDueTs = nowSec - 120;
		const laterUnrelatedTs = nowSec + 3600;
		const tempTestTs = nowSec + 7200;

		// 1. Seed initial cron with an earlier due deployment wakeup and a later unrelated wakeup.
		wpEval(
			`
			_set_cron_array(
				array(
					${earlierDueTs} => array(
						RAN\\Deployment\\WordPressWorkerWakeup::HOOK => array(
							'sig_earlier_due' => array(
								'schedule' => false,
								'args'     => array(),
							),
						),
					),
					${laterUnrelatedTs} => array(
						'wp_scheduled_delete' => array(
							'sig_unrelated_future' => array(
								'schedule' => 'daily',
								'args'     => array(),
								'interval' => 86400,
							),
						),
					),
				)
			);
			`,
			{},
			{ runtime: validRuntime }
		);

		const snapshot = snapshotDeploymentWakeupCron(validRuntime);

		// 2. Simulate the test consuming the earlier deployment wakeup and scheduling a later temporary wakeup,
		// leaving the unrelated future wakeup as the first key in the cron array.
		wpEval(
			`
			_set_cron_array(
				array(
					${laterUnrelatedTs} => array(
						'wp_scheduled_delete' => array(
							'sig_unrelated_future' => array(
								'schedule' => 'daily',
								'args'     => array(),
								'interval' => 86400,
							),
						),
					),
					${tempTestTs} => array(
						RAN\\Deployment\\WordPressWorkerWakeup::HOOK => array(
							'sig_temp_test' => array(
								'schedule' => false,
								'args'     => array(),
							),
						),
					),
				)
			);
			`,
			{},
			{ runtime: validRuntime }
		);

		// 3. Custody guard rejects missing disposable marker before mutating cron.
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

		// 4. Restore deployment wakeup cron and verify ascending key order, preserved version,
		// removed temporary wakeup, preserved unrelated wakeup, and reachability in wp_get_ready_cron_jobs().
		restoreDeploymentWakeupCron(validRuntime, snapshot);

		const inspection = JSON.parse(
			wpEval(
				`
				$raw_option = get_option( 'cron' );
				$ready      = wp_get_ready_cron_jobs();
				echo json_encode(
					array(
						'rawKeys'       => array_keys( $raw_option ),
						'version'       => $raw_option['version'] ?? null,
						'hasEarlier'    => isset( $raw_option[ ${earlierDueTs} ][ RAN\\Deployment\\WordPressWorkerWakeup::HOOK ]['sig_earlier_due'] ),
						'hasUnrelated'  => isset( $raw_option[ ${laterUnrelatedTs} ]['wp_scheduled_delete']['sig_unrelated_future'] ),
						'hasTemp'       => isset( $raw_option[ ${tempTestTs} ] ),
						'readyHasDue'   => isset( $ready[ ${earlierDueTs} ][ RAN\\Deployment\\WordPressWorkerWakeup::HOOK ]['sig_earlier_due'] ),
						'readyKeys'     => array_keys( $ready ),
					)
				);
				`,
				{},
				{ runtime: validRuntime }
			)
		);

		assert.deepEqual(inspection.rawKeys, [
			earlierDueTs,
			laterUnrelatedTs,
			'version',
		]);
		assert.equal(inspection.version, 2);
		assert.equal(inspection.hasEarlier, true);
		assert.equal(inspection.hasUnrelated, true);
		assert.equal(inspection.hasTemp, false);
		assert.equal(inspection.readyHasDue, true);
		assert.deepEqual(inspection.readyKeys, [earlierDueTs]);
	} finally {
		fixture.cleanup();
	}
});
