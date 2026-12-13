/**
 * Golden Journey J08: Plugin Settings — Branch, Subfolder, Policy & Dirty Guard (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants seed and remove disposable plugin fixtures, mutate Booster's
 * managed-packages table, and run a real commit-pinned branch switch against
 * the deterministic loopback provider stub, so both are strictly gated to a
 * fresh harness-owned self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Repository and provider immutability after install (disabled provider
 *   select, readonly repository input, shared `aria-describedby` fixed notice).
 * - Deployment policy (`Disabled` / `Manual` / `Automatic`) live interaction
 *   with the local-development safety notice, `Reinstall` eligibility, and
 *   branch-switch readiness preview.
 * - `Branch deployment settings` disclosure expansion, remote branch browsing
 *   (`List branches`, live filter, branch selection), single-branch `Look up`,
 *   live branch-change preview notice without page reload, and subfolder input.
 * - Dirty-form leave guard (`beforeunload` prompt blocks accidental navigation
 *   and preserves unsaved form edits when dismissed).
 * - Commit-pinned branch switch confirmation dialog (`Switch branch?`):
 *   single-`Escape` cancellation with trigger focus return, confirmed switch
 *   with consent checkbox verifying subdirectory `packages/plugin`, installing
 *   v2.1.0 from `develop` while resetting `Automatic` to `Manual`, followed by
 *   a direct policy update save and durable DB + disk readback.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`, including
 *   `forcedColors: 'active'`), desktop & mobile zero horizontal overflow, zero
 *   blocked outbound WordPress HTTP API calls, zero console/page/PHP errors,
 *   and strict `javaScriptEnabled: false` `@nojs` PRG parity.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	buildOwnedSiteCustodyEnv,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	readMaxActivityId,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const PLUGIN_SLUG = 'e2e-j08-settings-plugin';
const PLUGIN_NAME = 'E2E J08 Settings Plugin';
const PLUGIN_FILE = `${PLUGIN_SLUG}/${PLUGIN_SLUG}.php`;
const PLUGIN_REPO = `e2e-fixtures/${PLUGIN_SLUG}`;
const PLUGIN_REPO_ID = '908101';

const MAIN_SHA = '1'.repeat(40);
const DEVELOP_SHA = '2'.repeat(40);
const RELEASE_PREP_SHA = '3'.repeat(40);
const TARGET_BRANCH = 'develop';
const TARGET_SUBDIRECTORY = 'packages/plugin';

const SNAPSHOTTED_OPTIONS = ['ran_booster_repository_branch_check_evidence'];
const J08_SLUG_PATTERN = '/\\Ae2e-j08-[a-z0-9-]+\\z/';

function assertOwnedScratchFilePath(runtime, filePath, label) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalScratch}${path.sep}`)) {
		throw new Error(
			`Refusing J08 ${label}: target path escaped verified scratchDir.`
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				`Refusing J08 ${label}: target file path is a symlink.`
			);
		}
	} catch (error) {
		if (!error || error.code !== 'ENOENT') {
			throw error;
		}
	}
	return resolvedFile;
}

function snapshotStubManifest(runtime) {
	const manifestPath = assertOwnedScratchFilePath(
		runtime,
		runtime.stubManifestPath,
		'manifest snapshot'
	);
	if (!fs.existsSync(manifestPath)) {
		return { exists: false, raw: null };
	}
	return {
		exists: true,
		raw: fs.readFileSync(manifestPath, 'utf8'),
	};
}

function restoreStubManifest(runtime, snapshot) {
	const manifestPath = assertOwnedScratchFilePath(
		runtime,
		runtime.stubManifestPath,
		'manifest restore'
	);
	if (!snapshot || !snapshot.exists) {
		fs.rmSync(manifestPath, { force: true });
		return;
	}
	const tmpPath = `${manifestPath}.tmp`;
	fs.writeFileSync(tmpPath, snapshot.raw, 'utf8');
	fs.renameSync(tmpPath, manifestPath);
}

function snapshotDeploymentWakeupCron(runtime) {
	return wpEval(
		`
		$hook   = RAN\\Deployment\\WordPressWorkerWakeup::HOOK;
		$crons  = _get_cron_array();
		$events = array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $timestamp => $hooks ) {
				if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
					continue;
				}
				foreach ( $hooks[ $hook ] as $sig => $event ) {
					if ( ! is_array( $event ) ) {
						continue;
					}
					$events[] = array(
						'timestamp' => (int) $timestamp,
						'sig'       => (string) $sig,
						'event'     => $event,
					);
				}
			}
		}
		echo base64_encode( serialize( $events ) );
		`,
		{},
		{ runtime }
	);
}

function restoreDeploymentWakeupCron(runtime, serializedSnapshot) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$raw    = base64_decode( (string) getenv( 'E2E_J08_CRON_SNAPSHOT' ), true );
		$events = false !== $raw ? unserialize( $raw, array( 'allowed_classes' => false ) ) : array();
		if ( ! is_array( $events ) ) {
			$events = array();
		}
		$hook  = RAN\\Deployment\\WordPressWorkerWakeup::HOOK;
		$crons = _get_cron_array();
		if ( ! is_array( $crons ) ) {
			$crons = array();
		}
		foreach ( $crons as $timestamp => $hooks ) {
			if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
				unset( $crons[ $timestamp ][ $hook ] );
				if ( empty( $crons[ $timestamp ] ) ) {
					unset( $crons[ $timestamp ] );
				}
			}
		}
		foreach ( $events as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['timestamp'], $entry['sig'], $entry['event'] ) || ! is_array( $entry['event'] ) ) {
				continue;
			}
			$ts = (int) $entry['timestamp'];
			if ( ! isset( $crons[ $ts ] ) || ! is_array( $crons[ $ts ] ) ) {
				$crons[ $ts ] = array();
			}
			if ( ! isset( $crons[ $ts ][ $hook ] ) || ! is_array( $crons[ $ts ][ $hook ] ) ) {
				$crons[ $ts ][ $hook ] = array();
			}
			$crons[ $ts ][ $hook ][ (string) $entry['sig'] ] = $entry['event'];
		}
		_set_cron_array( $crons );
		`,
		{
			...custodyEnv,
			E2E_J08_CRON_SNAPSHOT: serializedSnapshot || '',
		},
		{ runtime }
	);
}

function assertOwnedFixtureFilePath(runtime, filePath) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const canonicalFixtures = fs.realpathSync(runtime.fixturesDir);
	if (
		!canonicalFixtures.startsWith(`${canonicalScratch}${path.sep}`) ||
		fs.lstatSync(runtime.fixturesDir).isSymbolicLink()
	) {
		throw new Error(
			'Refusing J08 fixture write: fixturesDir escaped verified scratchDir.'
		);
	}
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalFixtures}${path.sep}`)) {
		throw new Error(
			'Refusing J08 fixture write: target path escaped verified fixturesDir.'
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				'Refusing J08 fixture write: target file path is a symlink.'
			);
		}
	} catch (error) {
		if (!error || error.code !== 'ENOENT') {
			throw error;
		}
	}
	return resolvedFile;
}

function seedJ08Fixtures(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const mainZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-main.zip`)
	);
	const developZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-develop.zip`)
	);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		global $wpdb;
		$table        = ran_booster_table_name();
		$slug_pattern = '${J08_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J08_SLUG' );
		$name         = (string) getenv( 'E2E_J08_NAME' );
		$repo         = (string) getenv( 'E2E_J08_REPO' );
		$repo_id      = (string) getenv( 'E2E_J08_REPO_ID' );
		$subdir       = (string) getenv( 'E2E_J08_SUBDIR' );
		$file         = $slug . '/' . $slug . '.php';

		$remove_verified_fixture_dir( $slug, $slug_pattern );
		$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
		wp_mkdir_p( $dir );
		$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
		if ( null === $real_dir ) {
			throw new RuntimeException( 'Failed to create verified J08 fixture directory.' );
		}

		$php_open = chr( 60 ) . '?php';
		$header   = $php_open . "\\n/*\\nPlugin Name: " . $name
			. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
			. $repo . "\\nDescription: Seeded J08 main branch fixture\\n*/\\n";
		file_put_contents( $real_dir . DIRECTORY_SEPARATOR . $slug . '.php', $header );

		$wpdb->delete( $table, array( 'package' => $file ) );
		$wpdb->insert(
			$table,
			array(
				'package'                => $file,
				'repository'             => $repo,
				'branch'                 => 'main',
				'subdirectory'           => '',
				'package_type'           => 1,
				'deployment_policy'      => 'automatic',
				'source'                 => 'branch',
				'source_revision'        => 1,
				'provider'               => 'gh',
				'provider_repository_id' => $repo_id,
				'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', $repo_id ),
				'private'                => 0,
			)
		);

		$make_zip = static function ( string $zip_path, string $entry_path, string $version, string $desc ) use ( $name, $repo ): void {
			if ( is_link( $zip_path ) ) {
				throw new RuntimeException( 'Refusing to write symlinked J08 ZIP path.' );
			}
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create J08 fixture ZIP.' );
			}
			$php_open = chr( 60 ) . '?php';
			$php      = $php_open . "\\n/*\\nPlugin Name: " . $name
				. "\\nVersion: " . $version
				. "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $repo . "\\nDescription: " . $desc . "\\n*/\\n";
			$zip->addFromString( $entry_path, $php );
			$zip->close();
		};

		$make_zip(
			(string) getenv( 'E2E_J08_MAIN_ZIP' ),
			$slug . '-1111111/' . $slug . '.php',
			'1.0.0',
			'Main branch build'
		);
		$make_zip(
			(string) getenv( 'E2E_J08_DEVELOP_ZIP' ),
			$slug . '-2222222/' . $subdir . '/' . $slug . '.php',
			'2.1.0',
			'Develop branch subfolder build'
		);
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J08_SLUG: PLUGIN_SLUG,
			E2E_J08_NAME: PLUGIN_NAME,
			E2E_J08_REPO: PLUGIN_REPO,
			E2E_J08_REPO_ID: PLUGIN_REPO_ID,
			E2E_J08_SUBDIR: TARGET_SUBDIRECTORY,
			E2E_J08_MAIN_ZIP: mainZipPath,
			E2E_J08_DEVELOP_ZIP: developZipPath,
		},
		{ runtime }
	);

	expect(fs.existsSync(mainZipPath)).toBe(true);
	expect(fs.existsSync(developZipPath)).toBe(true);

	writeStubManifest(
		{
			repositories: {
				[PLUGIN_REPO]: {
					id: Number(PLUGIN_REPO_ID),
					name: PLUGIN_SLUG,
					full_name: PLUGIN_REPO,
					private: false,
					default_branch: 'main',
					html_url: `https://github.com/${PLUGIN_REPO}`,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: {
							sha: MAIN_SHA,
							zip_path: mainZipPath,
							directories: [],
						},
						[TARGET_BRANCH]: {
							sha: DEVELOP_SHA,
							zip_path: developZipPath,
							directories: [TARGET_SUBDIRECTORY],
						},
						'release-prep': {
							sha: RELEASE_PREP_SHA,
							directories: [],
						},
					},
					releases: [],
				},
			},
			raw_downloads: {},
		},
		runtime
	);
}

function readMaxDeploymentAttemptId(runtime) {
	return Number.parseInt(
		wpEval(
			`
			global $wpdb;
			$table = $wpdb->prefix . 'ran_booster_deployment_attempts';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				echo '0';
				return;
			}
			echo (string) (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$table}" );
		`,
			{},
			{ runtime }
		),
		10
	);
}

function cleanupJ08Fixtures(runtime, minAttemptId) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const mainZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-main.zip`)
	);
	const developZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-develop.zip`)
	);
	fs.rmSync(mainZipPath, { force: true });
	fs.rmSync(developZipPath, { force: true });

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		global $wpdb;
		$table        = ran_booster_table_name();
		$slug_pattern = '${J08_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J08_SLUG' );
		$wpdb->delete( $table, array( 'package' => $slug . '/' . $slug . '.php' ) );
		$remove_verified_fixture_dir( $slug, $slug_pattern );
		$attempts_table = $wpdb->prefix . 'ran_booster_deployment_attempts';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attempts_table ) ) === $attempts_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$attempts_table} WHERE id > %d AND package_slug = %s",
					(int) getenv( 'E2E_J08_MIN_ATTEMPT_ID' ),
					$slug
				)
			);
		}
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J08_SLUG: PLUGIN_SLUG,
			E2E_J08_MIN_ATTEMPT_ID: String(minAttemptId),
		},
		{ runtime }
	);
}

function cleanupJ08ActivityRows(runtime, minActivityId) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const remaining = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			global $wpdb;
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) !== $activity_table ) {
				echo '[]';
				return;
			}
			$min_id  = (int) getenv( 'E2E_J08_MIN_ACTIVITY_ID' );
			$subject = (string) getenv( 'E2E_J08_PLUGIN_FILE' );
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND subject_identity = %s",
					$min_id,
					$subject
				)
			);
			$leftover = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d AND subject_identity = %s ORDER BY id ASC",
					$min_id,
					$subject
				),
				ARRAY_A
			);
			echo wp_json_encode( is_array( $leftover ) ? $leftover : array() );
			`,
			{
				...custodyEnv,
				E2E_J08_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J08_PLUGIN_FILE: PLUGIN_FILE,
			},
			{ runtime }
		)
	);
	if (remaining.length > 0) {
		throw new Error(
			`Expected zero stray J08 Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

function readJ08PluginState(runtime) {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$table       = ran_booster_table_name();
			$file        = (string) getenv( 'E2E_J08_PLUGIN_FILE' );
			$row         = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT package, repository, branch, subdirectory, source, deployment_policy FROM {$table} WHERE package = %s",
					$file
				),
				ARRAY_A
			);
			$plugin_path = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $file;
			$headers     = is_file( $plugin_path )
				? get_file_data( $plugin_path, array( 'Version' => 'Version' ), 'plugin' )
				: array();
			$version     = isset( $headers['Version'] ) && '' !== $headers['Version'] ? $headers['Version'] : null;
			echo wp_json_encode( array(
				'managedRow' => $row,
				'version'    => $version,
			) );
			`,
			{ E2E_J08_PLUGIN_FILE: PLUGIN_FILE },
			{ runtime }
		)
	);
}

function prepareJ08TestState(runtime, teardownSteps) {
	resetE2eLogs(runtime);

	const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, { runtime });
	teardownSteps.push([
		'options-restore',
		() => restoreOptions(priorOptions, { runtime }),
	]);

	const priorDeploymentCron = snapshotDeploymentWakeupCron(runtime);
	teardownSteps.push([
		'deployment-cron-restore',
		() => restoreDeploymentWakeupCron(runtime, priorDeploymentCron),
	]);

	const priorManifest = snapshotStubManifest(runtime);
	teardownSteps.push([
		'stub-manifest-restore',
		() => restoreStubManifest(runtime, priorManifest),
	]);

	const preTestMaxActivityId = readMaxActivityId({ runtime });
	teardownSteps.push([
		'j08-activity-cleanup',
		() => cleanupJ08ActivityRows(runtime, preTestMaxActivityId),
	]);

	const priorMaxAttemptId = readMaxDeploymentAttemptId(runtime);
	teardownSteps.push([
		'j08-fixtures-cleanup',
		() => cleanupJ08Fixtures(runtime, priorMaxAttemptId),
	]);
	seedJ08Fixtures(runtime);
}

test.describe('J08: Plugin Settings — Branch, Subfolder, Policy & Dirty Guard', () => {
	test('exercises branch browsing, preview, policy semantics, dirty guard, and confirmed branch/subfolder save', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J08 seeds plugin fixtures, mutates Booster package settings, and runs a real branch switch; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			prepareJ08TestState(runtime, teardownSteps);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible();

			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: PLUGIN_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible();

			// 1. Verify post-install repository & provider immutability semantics.
			const providerSelect = page.getByLabel('Git provider', {
				exact: true,
			});
			const repositoryInput = page.getByLabel('Plugin repository', {
				exact: true,
			});
			await expect(providerSelect).toBeDisabled();
			await expect(providerSelect).toHaveAttribute(
				'aria-describedby',
				'ran-booster-repository-fixed-description'
			);
			await expect(repositoryInput).toHaveAttribute('readonly', '');
			await expect(repositoryInput).toHaveValue(PLUGIN_REPO);
			await expect(repositoryInput).toHaveAttribute(
				'aria-describedby',
				'ran-booster-repository-fixed-description'
			);
			await expect(
				page.locator('#ran-booster-repository-fixed-description')
			).toContainText(
				"Provider and repository can't be changed after install."
			);

			await assertNoHorizontalOverflow(
				page,
				'J08 edit page initial desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-initial',
				media: 'default',
			});

			// 2. Exercise deployment policy live semantics (local-dev warning + semantic Reinstall eligibility).
			const policySelect = page.getByRole('combobox', {
				name: 'Updates',
				exact: true,
			});
			const localDevWarning = page.getByText(
				'Making local edits? Choose Disabled.',
				{ exact: true }
			);
			const reinstallButton = page.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(policySelect).toHaveValue('automatic');
			await expect(localDevWarning).toBeVisible();
			await expect(reinstallButton).toBeEnabled();
			await expect(reinstallButton).toHaveAttribute(
				'aria-disabled',
				'false'
			);
			await expect(reinstallButton).not.toHaveAttribute(
				'aria-describedby',
				'ran-booster-reinstall-reason'
			);

			await policySelect.selectOption('disabled');
			await expect(localDevWarning).toBeHidden();
			await expect(reinstallButton).toHaveAttribute(
				'aria-disabled',
				'true'
			);
			await expect(reinstallButton).toHaveAttribute(
				'aria-describedby',
				'ran-booster-reinstall-reason'
			);

			await policySelect.selectOption('manual');
			await expect(localDevWarning).toBeVisible();
			await expect(reinstallButton).toBeEnabled();
			await expect(reinstallButton).toHaveAttribute(
				'aria-disabled',
				'false'
			);
			await expect(reinstallButton).not.toHaveAttribute(
				'aria-describedby',
				'ran-booster-reinstall-reason'
			);

			await policySelect.selectOption('automatic');
			await expect(localDevWarning).toBeVisible();

			// 3. Expand Branch deployment settings disclosure and browse remote branches live without reload.
			const branchDisclosure = page
				.getByRole('button', { name: /Branch deployment settings/i })
				.or(
					page.locator('summary', {
						hasText: 'Branch deployment settings',
					})
				)
				.first();
			await branchDisclosure.click();

			const branchInput = page.getByLabel('Repository branch', {
				exact: true,
			});
			const subdirectoryInput = page.getByLabel(
				'Repository subdirectory',
				{ exact: true }
			);
			await expect(branchInput).toBeVisible();
			await expect(branchInput).toHaveValue('main');
			await expect(subdirectoryInput).toBeVisible();
			await page.evaluate(() =>
				Promise.all(
					document
						.getAnimations()
						.map((animation) => animation.finished.catch(() => {}))
				)
			);
			await waitForPaintSettle(page);

			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'branch-settings-disclosure-open',
				media: 'default',
			});

			// Stamp a continuity marker on window + document before List branches and Look up
			// so any full-page reload regression is caught deterministically.
			const continuityToken = 'j08-live-branch-continuity';
			await page.evaluate((token) => {
				window.__ranBoosterJ08Continuity = token;
				document.documentElement.dataset.ranBoosterJ08Continuity =
					token;
			}, continuityToken);

			const listBranchesButton = page.getByRole('button', {
				name: 'List branches',
				exact: true,
			});
			await listBranchesButton.click();

			const pickerPanel = page.locator(
				'[data-ran-booster-branch-picker-panel]'
			);
			await expect(pickerPanel).toBeVisible({ timeout: 15_000 });
			expect(
				await page.evaluate(() => ({
					win: window.__ranBoosterJ08Continuity,
					doc: document.documentElement.dataset
						.ranBoosterJ08Continuity,
				}))
			).toEqual({ win: continuityToken, doc: continuityToken });
			await expect(
				pickerPanel.locator('[data-ran-booster-branch-option="main"]')
			).toContainText('Default');
			await expect(
				pickerPanel.locator(
					`[data-ran-booster-branch-option="${TARGET_BRANCH}"]`
				)
			).toBeVisible();
			await expect(
				pickerPanel.locator(
					'[data-ran-booster-branch-option="release-prep"]'
				)
			).toBeVisible();

			// Filter branches live and select `develop`.
			const branchFilterInput = page.locator(
				'[data-ran-booster-branch-picker-filter]'
			);
			await branchFilterInput.fill('dev');
			await expect(
				pickerPanel.locator(
					`[data-ran-booster-branch-option="${TARGET_BRANCH}"]`
				)
			).toBeVisible();
			await expect(
				pickerPanel.locator(
					'[data-ran-booster-branch-option="release-prep"]'
				)
			).toBeHidden();

			await pickerPanel
				.locator(`[data-ran-booster-branch-option="${TARGET_BRANCH}"]`)
				.click();
			await expect(branchInput).toHaveValue(TARGET_BRANCH);

			// Live branch-change preview appears without page reload.
			const branchChangePreview = page.locator(
				'[data-ran-booster-branch-change-preview]'
			);
			await expect(branchChangePreview).toBeVisible();
			await expect(branchChangePreview).toContainText(
				`Saving installs the ${TARGET_BRANCH} branch now, replacing main.`
			);

			// Exercise live single-branch Look up without page reload.
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();
			const lookupStatus = page.locator(
				'[data-ran-booster-branch-lookup-status]'
			);
			await expect(lookupStatus).toBeVisible({ timeout: 15_000 });
			await expect(lookupStatus).toContainText(TARGET_BRANCH);
			await expect(lookupStatus).toContainText(DEVELOP_SHA.slice(0, 7));
			expect(
				await page.evaluate(() => ({
					win: window.__ranBoosterJ08Continuity,
					doc: document.documentElement.dataset
						.ranBoosterJ08Continuity,
				}))
			).toEqual({ win: continuityToken, doc: continuityToken });

			// Enter subdirectory and verify Disabled policy blocks branch switch live in preview.
			await subdirectoryInput.fill(TARGET_SUBDIRECTORY);
			const switchBranchTrigger = page.locator(
				'[data-ran-booster-branch-switch-trigger]'
			);
			await expect(switchBranchTrigger).toBeEnabled();

			await policySelect.selectOption('disabled');
			await expect(branchChangePreview).toContainText(
				'Updates are set to Disabled, so changing the branch cannot be saved or installed.'
			);
			await expect(switchBranchTrigger).toBeDisabled();

			await policySelect.selectOption('automatic');
			await expect(branchChangePreview).toContainText(
				`Saving installs the ${TARGET_BRANCH} branch now, replacing main.`
			);
			await expect(switchBranchTrigger).toBeEnabled();

			// 4. Exercise dirty-form leave guard (`beforeunload`): attempt navigation via Breadcrumbs, dismiss to stay, verify edits preserved.
			let leaveDialogType = null;
			page.once('dialog', async (dialog) => {
				leaveDialogType = dialog.type();
				await dialog.dismiss();
			});
			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'Plugins', exact: true })
				.click();
			await expect.poll(() => leaveDialogType).toBe('beforeunload');

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible();
			await expect(branchInput).toHaveValue(TARGET_BRANCH);
			await expect(subdirectoryInput).toHaveValue(TARGET_SUBDIRECTORY);

			// 5. Open branch-switch confirmation dialog: verify single-Escape cancel + trigger focus return, then confirm.
			await switchBranchTrigger.click();
			const switchDialog = page.getByRole('dialog', {
				name: 'Switch branch?',
			});
			await expect(switchDialog).toBeVisible({ timeout: 15_000 });
			await expect(switchDialog).toContainText(
				`Current branch main → Branch ${TARGET_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)}.`
			);
			await expect(switchDialog).toContainText(
				'Updates will be reset from Automatic to Manual so you can opt back in intentionally.'
			);
			await expect(switchDialog).not.toContainText(
				'could not verify the configured subdirectory'
			);

			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'branch-switch-confirmation-dialog',
				media: 'default',
			});

			await page.keyboard.press('Escape');
			await expect(switchDialog).toHaveCount(0);
			await expect(switchBranchTrigger).toBeFocused();

			// Re-open dialog, confirm consent, and switch to `develop` + `packages/plugin`.
			await switchBranchTrigger.click();
			await expect(switchDialog).toBeVisible({ timeout: 15_000 });
			const confirmButton = switchDialog.locator(
				'[data-ran-booster-branch-switch-dialog-confirm]'
			);
			await expect(confirmButton).toBeDisabled();
			await switchDialog.locator('input[type="checkbox"]').check();
			await expect(confirmButton).toBeEnabled();
			await confirmButton.click();

			await expect(switchDialog).toHaveCount(0, { timeout: 20_000 });
			await expect
				.poll(() => readJ08PluginState(runtime), { timeout: 20_000 })
				.toMatchObject({
					version: '2.1.0',
					managedRow: {
						branch: TARGET_BRANCH,
						subdirectory: TARGET_SUBDIRECTORY,
						deployment_policy: 'manual',
					},
				});

			// 6. Verify direct settings save (policy Manual -> Automatic) persists cleanly and clears dirty state.
			await expect(
				page.locator('#ran-booster-deployment-policy')
			).toHaveValue('manual');
			await page
				.locator('#ran-booster-deployment-policy')
				.selectOption('automatic');
			await page.locator('#ran-booster-package-settings-save').click();

			await expect
				.poll(
					() =>
						readJ08PluginState(runtime).managedRow
							?.deployment_policy,
					{ timeout: 15_000 }
				)
				.toBe('automatic');

			// 7. Post-save Axe (default + forced-colors/reduced-motion) and desktop/mobile geometry checks.
			await assertNoHorizontalOverflow(page, 'J08 post-save desktop');
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-post-save',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J08 post-save forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-post-save-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(page, 'J08 post-save mobile');
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-post-save-mobile',
				media: 'default',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('branches')).toBe(true);
			expect(stubEndpoints.has('commit_branch')).toBe(true);
			expect(stubEndpoints.has('commit_sha')).toBe(true);
			expect(stubEndpoints.has('contents_dir')).toBe(true);
			expect(stubEndpoints.has('zipball')).toBe(true);
			for (const entry of logs.stub) {
				expect(typeof entry.endpoint).toBe('string');
				expect(typeof entry.fixture).toBe('string');
				expect(typeof entry.has_auth_header).toBe('boolean');
				expect(entry).not.toHaveProperty('path');
				expect(entry).not.toHaveProperty('authorization');
			}

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('saves branch, subfolder, and deployment policy via native PRG forms without JavaScript @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J08 @nojs seeds plugin fixtures and submits real PRG branch/subfolder/policy changes; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			prepareJ08TestState(runtime, teardownSteps);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: PLUGIN_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible();
			await expect(
				page.getByLabel('Git provider', { exact: true })
			).toBeDisabled();
			await expect(
				page.getByLabel('Plugin repository', { exact: true })
			).toHaveAttribute('readonly', '');

			// Open native <details> disclosure, browse/select `develop` via PRG List branches, set subfolder, and run Switch branch preflight -> confirmation step.
			await page
				.locator('summary', { hasText: 'Branch deployment settings' })
				.click();
			await page
				.getByRole('button', { name: 'List branches', exact: true })
				.click();
			await page
				.locator(
					`button[name="ran_booster[select_branch]"][value="${TARGET_BRANCH}"]`
				)
				.click();
			await expect(
				page.getByLabel('Repository branch', { exact: true })
			).toHaveValue(TARGET_BRANCH);
			await page
				.getByLabel('Repository subdirectory', { exact: true })
				.fill(TARGET_SUBDIRECTORY);
			await page
				.locator('button[name="ran_booster[switch_branch]"]')
				.click();

			const inlineConfirm = page.locator(
				'[data-ran-booster-branch-switch-confirm]'
			);
			await expect(inlineConfirm).toBeVisible({ timeout: 15_000 });
			await expect(inlineConfirm).toContainText(
				`Current branch main → Branch ${TARGET_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)}.`
			);
			await inlineConfirm
				.locator('input[name="ran_booster[confirm_branch_switch]"]')
				.check();
			await inlineConfirm
				.locator(
					'button[name="ran_booster[confirm_branch_switch_submit]"]'
				)
				.click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible({ timeout: 20_000 });

			const afterSwitchState = readJ08PluginState(runtime);
			expect(afterSwitchState.version).toBe('2.1.0');
			expect(afterSwitchState.managedRow).toMatchObject({
				branch: TARGET_BRANCH,
				subdirectory: TARGET_SUBDIRECTORY,
				deployment_policy: 'manual',
			});

			// Follow up with a native PRG policy save (Manual -> Automatic) and verify durable DB readback.
			await page
				.locator('#ran-booster-deployment-policy')
				.selectOption('automatic');
			await page.locator('#ran-booster-package-settings-save').click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible({ timeout: 15_000 });
			expect(
				readJ08PluginState(runtime).managedRow?.deployment_policy
			).toBe('automatic');

			await assertNoHorizontalOverflow(page, 'J08 no-JS edit desktop');
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(page, 'J08 no-JS edit mobile');

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some((entry) => entry.endpoint === 'contents_dir')
			).toBe(true);
			expect(
				logs.stub.some((entry) => entry.endpoint === 'zipball')
			).toBe(true);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});
});
