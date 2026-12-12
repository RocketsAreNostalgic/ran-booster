/**
 * Golden Journey J07: Managed Plugins Index & Working-Copy Guard (#1046 / #1537).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants install/remove disposable plugin directories, mutate Booster's
 * managed-packages table, and write deployment/removal Activity rows, so both
 * are strictly gated to a fresh harness-owned self-bootstrapped site
 * (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Managed Plugins index renders both a normal branch-tracked plugin and a
 *   `.git`-backed working-copy plugin.
 * - `#1537` `.git` working-copy guard: displays the `Working copy` badge and
 *   protective status line, disables row `Reinstall`, excludes the working copy
 *   from bulk `Reinstall selected branches` eligibility (keeping `Apply`
 *   disabled when only the working copy is selected), and keeps `Edit settings`
 *   and Danger zone `Stop managing plugin` accessible without overwriting files.
 * - Normal managed plugin real Reinstall flow: AlertDialog single-`Escape`
 *   cancellation with trigger focus return, confirmed reinstall against the
 *   deterministic loopback provider stub, and durable Version 2.0.0 disk +
 *   Activity readback.
 * - Bulk `Reinstall selected branches` AlertDialog single-`Escape` dismissal
 *   with trigger focus return when both rows are selected (1 eligible).
 * - Unlinking the `.git` working copy preserves its files and `.git/` folder
 *   on disk while removing its managed DB record; deleting the normal managed
 *   plugin removes both its DB record and plugin directory on disk.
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
	cleanupActivityRows,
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

const NORMAL_SLUG = 'e2e-j07-normal-plugin';
const NORMAL_NAME = 'E2E J07 Normal Plugin';
const NORMAL_REPO = `e2e-fixtures/${NORMAL_SLUG}`;
const NORMAL_REPO_ID = '907101';

const WORKING_COPY_SLUG = 'e2e-j07-working-copy';
const WORKING_COPY_NAME = 'E2E J07 Working Copy';
const WORKING_COPY_REPO = `e2e-fixtures/${WORKING_COPY_SLUG}`;
const WORKING_COPY_REPO_ID = '907102';

const UPDATED_SHA = '4'.repeat(40);
const WORKING_COPY_SHA = '5'.repeat(40);

const SNAPSHOTTED_OPTIONS = ['ran_booster_repository_branch_check_evidence'];

const DISPOSABLE_FIXTURE_GUARD_PHP = `
	$site_root   = realpath( ABSPATH );
	$plugin_root = realpath( WP_PLUGIN_DIR );
	$marker      = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
	if ( false === $site_root || false === $plugin_root || is_link( WP_PLUGIN_DIR )
		|| $plugin_root !== $site_root . '/wp-content/plugins'
		|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
		|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
		throw new RuntimeException( 'Refusing to modify J07 plugin fixtures outside a verified disposable site.' );
	}
	$remove_fixture_dir = static function ( string $slug ) use ( $plugin_root ): void {
		if ( 1 !== preg_match( '/\\Ae2e-j07-[a-z0-9-]+\\z/', $slug ) ) {
			throw new RuntimeException( 'Refusing to delete non-J07 fixture slug: ' . $slug );
		}
		$dir = $plugin_root . '/' . $slug;
		if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
			return;
		}
		if ( is_link( $dir ) ) {
			throw new RuntimeException( 'Refusing to delete symlinked J07 fixture directory.' );
		}
		$real_dir = realpath( $dir );
		if ( false === $real_dir || ! str_starts_with( $real_dir, $plugin_root . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'J07 fixture path escaped verified WP_PLUGIN_DIR.' );
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $entry ) {
			$entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $real_dir );
	};
`;

function seedJ07Fixtures(runtime) {
	const updatedZipPath = path.join(
		runtime.fixturesDir,
		`${NORMAL_SLUG}-v2.zip`
	);

	wpEval(
		`
		${DISPOSABLE_FIXTURE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		$fixtures = array(
			array(
				'slug'    => (string) getenv( 'E2E_J07_NORMAL_SLUG' ),
				'name'    => (string) getenv( 'E2E_J07_NORMAL_NAME' ),
				'repo'    => (string) getenv( 'E2E_J07_NORMAL_REPO' ),
				'repo_id' => (string) getenv( 'E2E_J07_NORMAL_REPO_ID' ),
				'git_dir' => false,
				'policy'  => 'manual',
			),
			array(
				'slug'    => (string) getenv( 'E2E_J07_WC_SLUG' ),
				'name'    => (string) getenv( 'E2E_J07_WC_NAME' ),
				'repo'    => (string) getenv( 'E2E_J07_WC_REPO' ),
				'repo_id' => (string) getenv( 'E2E_J07_WC_REPO_ID' ),
				'git_dir' => true,
				'policy'  => 'disabled',
			),
		);

		foreach ( $fixtures as $fixture ) {
			$slug = $fixture['slug'];
			$file = $slug . '/' . $slug . '.php';
			$remove_fixture_dir( $slug );
			$dir = $plugin_root . '/' . $slug;
			wp_mkdir_p( $dir );
			$php_open = chr( 60 ) . '?php';
			$header   = $php_open . "\\n/*\\nPlugin Name: " . $fixture['name']
				. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $fixture['repo'] . "\\nDescription: Seeded J07 fixture\\n*/\\n";
			file_put_contents( $dir . '/' . $slug . '.php', $header );
			if ( $fixture['git_dir'] ) {
				wp_mkdir_p( $dir . '/.git' );
				file_put_contents( $dir . '/.git/HEAD', "ref: refs/heads/main\\n" );
			}
			$wpdb->delete( $table, array( 'package' => $file ) );
			$wpdb->insert(
				$table,
				array(
					'package'                => $file,
					'repository'             => $fixture['repo'],
					'branch'                 => 'main',
					'package_type'           => 1,
					'deployment_policy'      => $fixture['policy'],
					'source'                 => 'branch',
					'source_revision'        => 1,
					'provider'               => 'gh',
					'provider_repository_id' => $fixture['repo_id'],
					'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', $fixture['repo_id'] ),
					'private'                => 0,
				)
			);
		}

		$zip_path = (string) getenv( 'E2E_J07_UPDATED_ZIP' );
		if ( file_exists( $zip_path ) ) {
			unlink( $zip_path );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Failed to create J07 updated ZIP.' );
		}
		$php_open    = chr( 60 ) . '?php';
		$normal_slug = (string) getenv( 'E2E_J07_NORMAL_SLUG' );
		$normal_name = (string) getenv( 'E2E_J07_NORMAL_NAME' );
		$normal_repo = (string) getenv( 'E2E_J07_NORMAL_REPO' );
		$php         = $php_open . "\\n/*\\nPlugin Name: " . $normal_name
			. "\\nVersion: 2.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
			. $normal_repo . "\\nDescription: Updated J07 branch build\\n*/\\n";
		$zip->addFromString( $normal_slug . '-4444444/' . $normal_slug . '.php', $php );
		$zip->close();
		wp_clean_plugins_cache( true );
		`,
		{
			E2E_J07_NORMAL_SLUG: NORMAL_SLUG,
			E2E_J07_NORMAL_NAME: NORMAL_NAME,
			E2E_J07_NORMAL_REPO: NORMAL_REPO,
			E2E_J07_NORMAL_REPO_ID: NORMAL_REPO_ID,
			E2E_J07_WC_SLUG: WORKING_COPY_SLUG,
			E2E_J07_WC_NAME: WORKING_COPY_NAME,
			E2E_J07_WC_REPO: WORKING_COPY_REPO,
			E2E_J07_WC_REPO_ID: WORKING_COPY_REPO_ID,
			E2E_J07_UPDATED_ZIP: updatedZipPath,
		}
	);

	expect(
		fs.existsSync(updatedZipPath),
		'Expected J07 updated ZIP fixture to exist before stub manifest write.'
	).toBe(true);

	writeStubManifest({
		repositories: {
			[NORMAL_REPO]: {
				id: Number(NORMAL_REPO_ID),
				name: NORMAL_SLUG,
				full_name: NORMAL_REPO,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${NORMAL_REPO}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: {
						sha: UPDATED_SHA,
						zip_path: updatedZipPath,
					},
				},
				releases: [],
			},
			[WORKING_COPY_REPO]: {
				id: Number(WORKING_COPY_REPO_ID),
				name: WORKING_COPY_SLUG,
				full_name: WORKING_COPY_REPO,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${WORKING_COPY_REPO}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: {
						sha: WORKING_COPY_SHA,
					},
				},
				releases: [],
			},
		},
		raw_downloads: {},
	});
}

function readMaxDeploymentAttemptId() {
	return Number.parseInt(
		wpEval(`
			global $wpdb;
			$table = $wpdb->prefix . 'ran_booster_deployment_attempts';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				echo '0';
				return;
			}
			echo (string) (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$table}" );
		`),
		10
	);
}

function cleanupJ07Fixtures(minAttemptId) {
	wpEval(
		`
		${DISPOSABLE_FIXTURE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		foreach ( array( (string) getenv( 'E2E_J07_NORMAL_SLUG' ), (string) getenv( 'E2E_J07_WC_SLUG' ) ) as $slug ) {
			if ( '' === $slug ) {
				continue;
			}
			$wpdb->delete( $table, array( 'package' => $slug . '/' . $slug . '.php' ) );
			$remove_fixture_dir( $slug );
		}
		$attempts_table = $wpdb->prefix . 'ran_booster_deployment_attempts';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attempts_table ) ) === $attempts_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$attempts_table} WHERE id > %d",
					(int) getenv( 'E2E_J07_MIN_ATTEMPT_ID' )
				)
			);
		}
		wp_clear_scheduled_hook( RAN\\Deployment\\WordPressWorkerWakeup::HOOK, array() );
		wp_clean_plugins_cache( true );
		`,
		{
			E2E_J07_NORMAL_SLUG: NORMAL_SLUG,
			E2E_J07_WC_SLUG: WORKING_COPY_SLUG,
			E2E_J07_MIN_ATTEMPT_ID: String(minAttemptId),
		}
	);
}

function readPluginState(slug) {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$table = ran_booster_table_name();
			$slug  = (string) getenv( 'E2E_J07_SLUG' );
			$file  = $slug . '/' . $slug . '.php';
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT package, repository, branch, source, deployment_policy FROM {$table} WHERE package = %s", $file ), ARRAY_A );
			$dir   = rtrim( (string) WP_PLUGIN_DIR, '/\\\\' ) . '/' . $slug;
			wp_clean_plugins_cache( true );
			$plugins = get_plugins();
			echo wp_json_encode( array(
				'managedRow'    => $row,
				'dirExists'     => is_dir( $dir ),
				'gitDirExists'  => is_dir( $dir . '/.git' ),
				'version'       => $plugins[ $file ]['Version'] ?? null,
			) );
			`,
			{ E2E_J07_SLUG: slug }
		)
	);
}

test.describe('J07: Managed Plugins Index & Working-Copy Guard', () => {
	let optionSnapshots = null;
	let preTestMaxActivityId = 0;
	let preTestMaxAttemptId = 0;
	let didArmFixtureCleanup = false;
	let didArmActivityCleanup = false;

	test.beforeEach(() => {
		optionSnapshots = null;
		preTestMaxActivityId = 0;
		preTestMaxAttemptId = 0;
		didArmFixtureCleanup = false;
		didArmActivityCleanup = false;
	});

	test.afterEach(() => {
		const activityId = preTestMaxActivityId;
		const attemptId = preTestMaxAttemptId;
		const shouldCleanFixtures = didArmFixtureCleanup;
		const shouldCleanActivity = didArmActivityCleanup;
		const currentOptionSnapshots = optionSnapshots;

		optionSnapshots = null;
		preTestMaxActivityId = 0;
		preTestMaxAttemptId = 0;
		didArmFixtureCleanup = false;
		didArmActivityCleanup = false;

		const steps = [];
		if (shouldCleanFixtures) {
			steps.push([
				'j07-fixtures-cleanup',
				() => cleanupJ07Fixtures(attemptId),
			]);
		}
		if (shouldCleanActivity) {
			for (const operation of ['update', 'unlink', 'unlink-and-delete']) {
				steps.push([
					`activity-cleanup-${operation}`,
					() => cleanupActivityRows(activityId, operation),
				]);
			}
		}
		if (currentOptionSnapshots) {
			steps.push([
				'options-restore',
				() => restoreOptions(currentOptionSnapshots),
			]);
		}

		runTeardownSteps(steps);
	});

	test('enforces .git working-copy guard, runs Reinstall with Escape cancel + confirmed update, and removes/unlinks cleanly', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J07 seeds and removes plugin fixtures, mutates Booster packages, and runs real plugin reinstalls; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		resetE2eLogs();
		const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS);
		const priorMaxActivityId = readMaxActivityId();
		const priorMaxAttemptId = readMaxDeploymentAttemptId();
		seedJ07Fixtures(runtime);

		optionSnapshots = priorOptions;
		preTestMaxActivityId = priorMaxActivityId;
		preTestMaxAttemptId = priorMaxAttemptId;
		didArmFixtureCleanup = true;
		didArmActivityCleanup = true;

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Plugins');

		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible();

		const normalRow = page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: NORMAL_NAME });
		const workingCopyRow = page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: WORKING_COPY_NAME });
		await expect(normalRow).toHaveCount(1);
		await expect(workingCopyRow).toHaveCount(1);

		// 1. Verify #1537 .git working-copy badge, disabled Reinstall, and accessible Edit settings link.
		await expect(
			workingCopyRow.getByText('Working copy', { exact: true })
		).toBeVisible();
		await expect(workingCopyRow).toContainText(
			'Working copy: Booster never overwrites these files. Updates are off.'
		);
		const workingCopyReinstall = workingCopyRow.getByRole('button', {
			name: 'Reinstall',
			exact: true,
		});
		await expect(workingCopyReinstall).toBeDisabled();
		await expect(workingCopyReinstall).toHaveAttribute(
			'aria-disabled',
			'true'
		);
		const workingCopyEditLink = workingCopyRow.getByRole('link', {
			name: /Edit settings/i,
		});
		await expect(workingCopyEditLink).toBeVisible();

		await assertNoHorizontalOverflow(page, 'J07 managed plugins desktop');
		await scanBoosterAccessibility(page, {
			journey: 'J07',
			state: 'managed-plugins-index-initial',
			media: 'default',
		});

		// 2. Verify bulk Reinstall excludes the .git working copy while keeping Apply disabled when only it is selected.
		const bulkActionSelect = page.getByLabel('Select bulk action');
		const bulkApplyButton = page.getByRole('button', {
			name: 'Apply',
			exact: true,
		});
		const workingCopyCheckbox = workingCopyRow.getByRole('checkbox', {
			name: `Select ${WORKING_COPY_NAME}`,
		});
		const normalCheckbox = normalRow.getByRole('checkbox', {
			name: `Select ${NORMAL_NAME}`,
		});

		await workingCopyCheckbox.check();
		await bulkActionSelect.selectOption('queue-update');
		await expect(
			page.getByText(
				'1 plugin selected. 0 eligible for branch Reinstall.'
			)
		).toBeVisible();
		await expect(bulkApplyButton).toBeDisabled();

		// Selecting both shows 1 eligible; opening bulk Reinstall AlertDialog and pressing Escape returns focus to Apply.
		await normalCheckbox.check();
		await expect(
			page.getByText(
				'2 plugins selected. 1 eligible for branch Reinstall.'
			)
		).toBeVisible();
		await expect(bulkApplyButton).toBeEnabled();
		await bulkApplyButton.click();
		const bulkConfirmDialog = page.getByRole('alertdialog', {
			name: 'Reinstall selected branches',
		});
		await expect(bulkConfirmDialog).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J07',
			state: 'bulk-reinstall-alertdialog',
			media: 'default',
		});
		await page.keyboard.press('Escape');
		await expect(bulkConfirmDialog).toHaveCount(0);
		await expect(bulkApplyButton).toBeFocused();

		await workingCopyCheckbox.uncheck();
		await normalCheckbox.uncheck();

		// 3. Exercise normal plugin Reinstall dialog: single-Escape cancel + focus return, then confirmed real update.
		const normalReinstallButton = normalRow.getByRole('button', {
			name: 'Reinstall',
			exact: true,
		});
		await expect(normalReinstallButton).toBeEnabled();
		await normalReinstallButton.click();
		const reinstallDialog = page.getByRole('alertdialog', {
			name: `Reinstall ${NORMAL_NAME}?`,
		});
		await expect(reinstallDialog).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J07',
			state: 'row-reinstall-alertdialog',
			media: 'default',
		});
		await page.keyboard.press('Escape');
		await expect(reinstallDialog).toHaveCount(0);
		await expect(normalReinstallButton).toBeFocused();

		await normalReinstallButton.click();
		await expect(reinstallDialog).toBeVisible();
		await reinstallDialog
			.getByRole('button', { name: 'Reinstall', exact: true })
			.click();
		await expect(reinstallDialog).toHaveCount(0, { timeout: 20_000 });

		await expect
			.poll(() => readPluginState(NORMAL_SLUG).version, {
				timeout: 20_000,
			})
			.toBe('2.0.0');

		// Verify Activity recorded a succeeded update for the normal plugin.
		const updateActivity = JSON.parse(
			wpEval(
				`
				global $wpdb;
				$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
				$slug           = (string) getenv( 'E2E_J07_NORMAL_SLUG' );
				$file           = $slug . '/' . $slug . '.php';
				$min_id         = (int) getenv( 'E2E_J07_MIN_ACTIVITY_ID' );
				$row            = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, operation, status FROM {$activity_table} WHERE id > %d AND subject_identity = %s AND operation = 'update' ORDER BY id DESC LIMIT 1",
						$min_id,
						$file
					),
					ARRAY_A
				);
				echo wp_json_encode( $row );
				`,
				{
					E2E_J07_NORMAL_SLUG: NORMAL_SLUG,
					E2E_J07_MIN_ACTIVITY_ID: String(preTestMaxActivityId),
				}
			)
		);
		expect(Number(updateActivity?.id)).toBeGreaterThan(
			preTestMaxActivityId
		);
		expect(updateActivity?.status).toBe('succeeded');

		// Forced-colors + reduced-motion scan and mobile containment on Managed Plugins index.
		await page.reload({ waitUntil: 'domcontentloaded' });
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(
			page,
			'J07 managed plugins forced-colors desktop'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J07',
			state: 'managed-plugins-forced-colors',
			media: 'forced-colors+reduced-motion',
		});
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J07 managed plugins mobile');
		await page.setViewportSize(VIEWPORTS.desktop);

		// 4. Open .git working copy Edit settings -> verify guard & unlink cleanly without touching files on disk.
		await page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: WORKING_COPY_NAME })
			.getByRole('link', { name: /Edit settings/i })
			.click();
		await expect(
			page.getByRole('heading', { name: `Edit ${WORKING_COPY_NAME}` })
		).toBeVisible();
		await expect(
			page.getByText('Working copy', { exact: true }).first()
		).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Reinstall', exact: true })
		).toBeDisabled();

		const dangerDisclosure = page
			.getByRole('button', { name: /Danger zone/i })
			.or(page.locator('summary', { hasText: 'Danger zone' }))
			.first();
		await dangerDisclosure.click();
		await scanBoosterAccessibility(page, {
			journey: 'J07',
			state: 'working-copy-edit-danger-zone',
			media: 'default',
		});

		const unlinkCheckbox = page.getByLabel(
			'I understand Booster will stop managing this plugin.'
		);
		const stopManagingButton = page.getByRole('button', {
			name: 'Stop managing plugin',
			exact: true,
		});
		await expect(stopManagingButton).toBeDisabled();
		await unlinkCheckbox.check();
		await expect(stopManagingButton).toBeEnabled();
		await stopManagingButton.click();

		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: WORKING_COPY_NAME })
		).toHaveCount(0);

		const wcAfterUnlink = readPluginState(WORKING_COPY_SLUG);
		expect(wcAfterUnlink.managedRow).toBeNull();
		expect(wcAfterUnlink.dirExists).toBe(true);
		expect(wcAfterUnlink.gitDirExists).toBe(true);

		// 5. Stop managing and delete the normal plugin -> verify both DB row and plugin directory removed.
		await page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: NORMAL_NAME })
			.getByRole('link', { name: /Edit settings/i })
			.click();
		await expect(
			page.getByRole('heading', { name: `Edit ${NORMAL_NAME}` })
		).toBeVisible();
		await page
			.getByRole('button', { name: /Danger zone/i })
			.or(page.locator('summary', { hasText: 'Danger zone' }))
			.first()
			.click();
		const deleteCheckbox = page.getByLabel(
			'I understand this will remove the plugin from this WordPress site.'
		);
		const deleteButton = page.getByRole('button', {
			name: 'Stop managing and delete plugin',
			exact: true,
		});
		await expect(deleteButton).toBeDisabled();
		await deleteCheckbox.check();
		await expect(deleteButton).toBeEnabled();
		await deleteButton.click();

		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: NORMAL_NAME })
		).toHaveCount(0);

		const normalAfterDelete = readPluginState(NORMAL_SLUG);
		expect(normalAfterDelete.managedRow).toBeNull();
		expect(normalAfterDelete.dirExists).toBe(false);

		const logs = assertZeroBlockedOutbound();
		expect(logs.stub.some((entry) => entry.endpoint === 'zipball')).toBe(
			true
		);
		for (const entry of logs.stub) {
			expect(typeof entry.endpoint).toBe('string');
			expect(typeof entry.fixture).toBe('string');
			expect(typeof entry.has_auth_header).toBe('boolean');
			expect(entry).not.toHaveProperty('path');
			expect(entry).not.toHaveProperty('authorization');
		}

		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});

	test('enforces .git working-copy guard and executes native PRG Reinstall and unlink without JavaScript @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J07 @nojs seeds and mutates plugin fixtures and runs real PRG reinstall/unlink; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		resetE2eLogs();
		const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS);
		const priorMaxActivityId = readMaxActivityId();
		const priorMaxAttemptId = readMaxDeploymentAttemptId();
		seedJ07Fixtures(runtime);

		optionSnapshots = priorOptions;
		preTestMaxActivityId = priorMaxActivityId;
		preTestMaxAttemptId = priorMaxAttemptId;
		didArmFixtureCleanup = true;
		didArmActivityCleanup = true;

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Plugins');

		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible();

		const normalRow = page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: NORMAL_NAME });
		const workingCopyRow = page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: WORKING_COPY_NAME });
		await expect(normalRow).toHaveCount(1);
		await expect(workingCopyRow).toHaveCount(1);

		// Verify .git working copy badge and disabled Reinstall button without JS.
		await expect(
			workingCopyRow.getByText('Working copy', { exact: true })
		).toBeVisible();
		const wcReinstall = workingCopyRow.getByRole('button', {
			name: 'Reinstall',
			exact: true,
		});
		await expect(wcReinstall).toBeDisabled();
		await expect(wcReinstall).toHaveAttribute('aria-disabled', 'true');

		// Submit native PRG Reinstall for normal managed plugin and confirm v2.0.0 installed on disk.
		await normalRow
			.getByRole('button', { name: 'Reinstall', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible({ timeout: 20_000 });
		expect(readPluginState(NORMAL_SLUG).version).toBe('2.0.0');

		// Open working copy Edit settings and unlink via native PRG form without touching .git files.
		await page
			.locator('tr.ran-booster-package-row--primary')
			.filter({ hasText: WORKING_COPY_NAME })
			.getByRole('link', { name: /Edit settings/i })
			.click();
		await expect(
			page.getByRole('heading', { name: `Edit ${WORKING_COPY_NAME}` })
		).toBeVisible();
		await page.locator('summary', { hasText: 'Danger zone' }).click();
		await page
			.getByLabel('I understand Booster will stop managing this plugin.')
			.check();
		await page
			.getByRole('button', { name: 'Stop managing plugin', exact: true })
			.click();

		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: WORKING_COPY_NAME })
		).toHaveCount(0);

		const wcAfterUnlink = readPluginState(WORKING_COPY_SLUG);
		expect(wcAfterUnlink.managedRow).toBeNull();
		expect(wcAfterUnlink.dirExists).toBe(true);
		expect(wcAfterUnlink.gitDirExists).toBe(true);

		await assertNoHorizontalOverflow(page, 'J07 no-JS plugins desktop');
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J07 no-JS plugins mobile');

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
