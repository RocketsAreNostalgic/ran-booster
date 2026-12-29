/**
 * Golden Journey J01: Switch to Releases (Plugin) — PR Smoke Pilot (#1046).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Plugins -> Edit).
 * - Invalid-branch validation error message text + aria-invalid + scoped Axe scan
 *   with zero console errors.
 * - Keyboard opening of Switch to releases (Enter / Shift+Tab), visible 8-of-8
 *   readiness check outcomes against deterministic loopback provider stub, and
 *   full release switch to 2.0.0.
 * - Post-reload Releases UI state, Check now round-trip, real rendered release
 *   action controls, and 1 durable WP-CLI readback (DB row + disk ZIP).
 * - #1537 .git working-copy block preventing source switching on Branch and
 *   disabling Switch to branch + Review release on Releases while keeping
 *   Check now enabled.
 * - Strict javaScriptEnabled: false native PRG journey (@nojs-smoke @nojs):
 *   Switch to releases Check, native confirmation chooser, post-switch settled
 *   state/notice, rendered no-JS release controls, and Check now PRG round-trip.
 * - Positive HTTP interceptor heartbeat, zero blocked outbound HTTP calls,
 *   sanitized stub journal contract, and zero console/page errors.
 */

import { expect, test } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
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
import { readRuntimeState } from '../helpers/wp-env.mjs';

const SWITCH_SLUG = 'e2e-j01-switch-plugin';
const SWITCH_NAME = 'E2E J01 Switch Plugin';
const SWITCH_REPO = `e2e-fixtures/${SWITCH_SLUG}`;
const SWITCH_REPO_ID = '903101';

const WORKING_COPY_SLUG = 'e2e-j01-working-copy';
const WORKING_COPY_NAME = 'E2E J01 Working Copy';
const WORKING_COPY_REPO = `e2e-fixtures/${WORKING_COPY_SLUG}`;
const WORKING_COPY_REPO_ID = '903102';

const DISPOSABLE_GUARD_PHP = `
	$site_root   = realpath( ABSPATH );
	$plugin_root = realpath( WP_PLUGIN_DIR );
	$marker      = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
	if ( false === $site_root || false === $plugin_root || is_link( WP_PLUGIN_DIR )
		|| $plugin_root !== $site_root . '/wp-content/plugins'
		|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
		|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
		throw new RuntimeException( 'Refusing to modify plugin fixtures outside a verified disposable site.' );
	}
	$remove_fixture_dir = static function ( string $slug ) use ( $plugin_root ): void {
		if ( 1 !== preg_match( '/\\Ae2e-j01-[a-z0-9-]+\\z/', $slug ) ) {
			throw new RuntimeException( 'Refusing to delete non-fixture plugin slug: ' . $slug );
		}
		$dir = $plugin_root . '/' . $slug;
		if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
			return;
		}
		if ( is_link( $dir ) ) {
			throw new RuntimeException( 'Refusing to delete symlinked fixture path: ' . $dir );
		}
		$real_dir = realpath( $dir );
		if ( false === $real_dir || ! str_starts_with( $real_dir, $plugin_root . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Fixture path escaped verified WP_PLUGIN_DIR.' );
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

function seedFixtures() {
	const runtime = readRuntimeState();
	const releaseZipPath = path.join(
		runtime.fixturesDir,
		`${SWITCH_SLUG}-2.0.0.zip`
	);
	const sameZipPath = path.join(
		runtime.fixturesDir,
		`${SWITCH_SLUG}-1.0.0.zip`
	);
	const branchZipPath = path.join(
		runtime.fixturesDir,
		`${SWITCH_SLUG}-main.zip`
	);

	wpEval(
		`
		${DISPOSABLE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		$fixtures = array(
			array(
				'slug' => getenv( 'E2E_SWITCH_SLUG' ),
				'name' => getenv( 'E2E_SWITCH_NAME' ),
				'repo' => getenv( 'E2E_SWITCH_REPO' ),
				'repo_id' => getenv( 'E2E_SWITCH_REPO_ID' ),
				'git_dir' => false,
			),
			array(
				'slug' => getenv( 'E2E_WC_SLUG' ),
				'name' => getenv( 'E2E_WC_NAME' ),
				'repo' => getenv( 'E2E_WC_REPO' ),
				'repo_id' => getenv( 'E2E_WC_REPO_ID' ),
				'git_dir' => true,
			),
		);

		foreach ( $fixtures as $fixture ) {
			$slug = (string) $fixture['slug'];
			$plugin_file = $slug . '/' . $slug . '.php';
			$remove_fixture_dir( $slug );
			$dir = $plugin_root . '/' . $slug;
			wp_mkdir_p( $dir );
			$php_open = chr( 60 ) . '?php';
			$header = $php_open . "\\n/*\\nPlugin Name: " . $fixture['name']
				. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $fixture['repo'] . "\\nDescription: Seeded branch build\\n*/\\n";
			file_put_contents( $dir . '/' . $slug . '.php', $header );
			if ( $fixture['git_dir'] ) {
				wp_mkdir_p( $dir . '/.git' );
				file_put_contents( $dir . '/.git/HEAD', "ref: refs/heads/main\\n" );
			}
			$wpdb->delete( $table, array( 'package' => $plugin_file ) );
			delete_transient( 'ran_booster_switch_check_' . md5( "plugin\\0" . $plugin_file . "\\0stable" ) );
			delete_transient( 'ran_booster_switch_check_' . md5( "plugin\\0" . $plugin_file . "\\0prerelease" ) );
			$wpdb->insert(
				$table,
				array(
					'package'                => $plugin_file,
					'repository'             => $fixture['repo'],
					'branch'                 => 'main',
					'package_type'           => 1,
					'deployment_policy'      => 'manual',
					'source'                 => 'branch',
					'source_revision'        => 1,
					'provider'               => 'gh',
					'provider_repository_id' => $fixture['repo_id'],
					'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', (string) $fixture['repo_id'] ),
					'private'                => 0,
				)
			);
		}

		$make_zip = static function ( string $zip_path, string $root_dir, string $slug, string $name, string $repo, string $version, string $desc ): void {
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create fixture ZIP.' );
			}
			$php_open = chr( 60 ) . '?php';
			$php = $php_open . "\\n/*\\nPlugin Name: " . $name
				. "\\nVersion: " . $version
				. "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $repo . "\\nDescription: " . $desc . "\\n*/\\n";
			$zip->addFromString( $root_dir . '/' . $slug . '.php', $php );
			$zip->close();
		};

		$make_zip( getenv( 'E2E_REL_ZIP' ), getenv( 'E2E_SWITCH_SLUG' ), getenv( 'E2E_SWITCH_SLUG' ), getenv( 'E2E_SWITCH_NAME' ), getenv( 'E2E_SWITCH_REPO' ), '2.0.0', 'Published release 2.0.0' );
		$make_zip( getenv( 'E2E_SAME_ZIP' ), getenv( 'E2E_SWITCH_SLUG' ), getenv( 'E2E_SWITCH_SLUG' ), getenv( 'E2E_SWITCH_NAME' ), getenv( 'E2E_SWITCH_REPO' ), '1.0.0', 'Published release 1.0.0' );
		$make_zip( getenv( 'E2E_BRANCH_ZIP' ), getenv( 'E2E_SWITCH_SLUG' ) . '-aaaaaaa', getenv( 'E2E_SWITCH_SLUG' ), getenv( 'E2E_SWITCH_NAME' ), getenv( 'E2E_SWITCH_REPO' ), '1.0.0', 'Branch zipball' );

		delete_option( RAN\\WordPress\\SwitchToReleasesCheckStore::OPTION_NAME );
		wp_clean_plugins_cache( true );
		`,
		{
			E2E_SWITCH_SLUG: SWITCH_SLUG,
			E2E_SWITCH_NAME: SWITCH_NAME,
			E2E_SWITCH_REPO: SWITCH_REPO,
			E2E_SWITCH_REPO_ID: SWITCH_REPO_ID,
			E2E_WC_SLUG: WORKING_COPY_SLUG,
			E2E_WC_NAME: WORKING_COPY_NAME,
			E2E_WC_REPO: WORKING_COPY_REPO,
			E2E_WC_REPO_ID: WORKING_COPY_REPO_ID,
			E2E_REL_ZIP: releaseZipPath,
			E2E_SAME_ZIP: sameZipPath,
			E2E_BRANCH_ZIP: branchZipPath,
		}
	);

	const relStat = fs.statSync(releaseZipPath);
	const relSha = sha256File(releaseZipPath);
	const sameStat = fs.statSync(sameZipPath);
	const sameSha = sha256File(sameZipPath);

	writeStubManifest({
		repositories: {
			[SWITCH_REPO]: {
				id: Number(SWITCH_REPO_ID),
				name: SWITCH_SLUG,
				full_name: SWITCH_REPO,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${SWITCH_REPO}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: {
						sha: 'a'.repeat(40),
						zip_path: branchZipPath,
					},
				},
				releases: [
					{
						id: 102,
						tag_name: 'v2.0.0',
						commit_sha: 'b'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-21T00:00:00Z',
						html_url: `https://github.com/${SWITCH_REPO}/releases/tag/v2.0.0`,
						assets: [
							{
								id: 202,
								name: path.basename(releaseZipPath),
								size: relStat.size,
								state: 'uploaded',
								digest: `sha256:${relSha}`,
								browser_download_url: `https://api.github.com/repos/${SWITCH_REPO}/releases/assets/202`,
								file_path: releaseZipPath,
							},
						],
					},
					{
						id: 101,
						tag_name: 'v1.0.0',
						commit_sha: 'c'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-20T00:00:00Z',
						html_url: `https://github.com/${SWITCH_REPO}/releases/tag/v1.0.0`,
						assets: [
							{
								id: 201,
								name: path.basename(sameZipPath),
								size: sameStat.size,
								state: 'uploaded',
								digest: `sha256:${sameSha}`,
								browser_download_url: `https://api.github.com/repos/${SWITCH_REPO}/releases/assets/201`,
								file_path: sameZipPath,
							},
						],
					},
				],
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
						sha: 'd'.repeat(40),
					},
				},
				releases: [],
			},
		},
		raw_downloads: {},
	});
}

function cleanupFixtures() {
	wpEval(
		`
		${DISPOSABLE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		foreach ( array( getenv( 'E2E_SWITCH_SLUG' ), getenv( 'E2E_WC_SLUG' ) ) as $slug ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$wpdb->delete( $table, array( 'package' => $slug . '/' . $slug . '.php' ) );
			$remove_fixture_dir( $slug );
		}
		wp_clean_plugins_cache( true );
		`,
		{
			E2E_SWITCH_SLUG: SWITCH_SLUG,
			E2E_WC_SLUG: WORKING_COPY_SLUG,
		}
	);
}

function sha256File(filePath) {
	const hash = crypto.createHash('sha256');
	hash.update(fs.readFileSync(filePath));
	return hash.digest('hex');
}

function readDurablePluginState(slug) {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$table = ran_booster_table_name();
			$slug = getenv( 'E2E_SWITCH_SLUG' );
			$file = $slug . '/' . $slug . '.php';
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT source, source_revision, deployment_policy FROM {$table} WHERE package = %s", $file ), ARRAY_A );
			wp_clean_plugins_cache( true );
			$plugins = get_plugins();
			echo wp_json_encode( array(
				'row' => $row,
				'version' => $plugins[ $file ]['Version'] ?? null,
			) );
			`,
			{ E2E_SWITCH_SLUG: slug }
		)
	);
}

async function expectWorkingCopySwitchDisabled(page, target) {
	const trigger = page.locator(
		`[data-ran-booster-working-copy-switch="${target}"] button[data-ran-booster-working-copy="1"]`
	);
	await expect(trigger).toBeDisabled();
	await expect(trigger).toHaveAttribute('aria-disabled', 'true');
}

async function ensureReadinessOpen(page) {
	const checkNowBtn = page.locator('#ran-booster-release-readiness-check');
	if (!(await checkNowBtn.isVisible())) {
		await page
			.getByRole('button', { name: /Release readiness/i })
			.or(page.locator('#ran-booster-release-readiness > summary'))
			.first()
			.click();
	}
	await expect(checkNowBtn).toBeVisible();
	return checkNowBtn;
}

test.describe('J01: Switch to Releases (Plugin)', () => {
	test.beforeEach(() => {
		resetE2eLogs();
		seedFixtures();
	});

	test.afterEach(() => {
		cleanupFixtures();
	});

	test('checks readiness, handles invalid-branch error, switches to releases, and blocks .git working copy @smoke', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Plugins');

		// Enter Package Edit via the Plugins table (human click-path).
		await page.getByRole('link', { name: SWITCH_NAME }).first().click();
		await expect(
			page.getByRole('heading', { name: SWITCH_NAME })
		).toBeVisible();
		await assertNoHorizontalOverflow(page, 'J01 package edit initial');
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'package-edit-initial',
			media: 'reduced-motion',
		});

		// Exercise invalid-branch validation error message with zero console errors.
		const branchDisclosure = page
			.getByRole('button', { name: /Branch deployment settings/i })
			.or(
				page.locator('summary', {
					hasText: 'Branch deployment settings',
				})
			)
			.first();
		await branchDisclosure.click();

		const branchInput = page.getByLabel('Repository branch');
		await expect(branchInput).toBeVisible();
		await branchInput.fill('bad..branch');
		await page
			.getByRole('button', { name: 'Save plugin settings' })
			.click();

		await expect(branchInput).toHaveAttribute('aria-invalid', 'true');
		await expect(
			page.getByText('Enter a valid branch name.').first()
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'invalid-branch-validation-error',
			media: 'reduced-motion',
		});

		// Restore saved branch before switching so unsaved-changes guard stays clean.
		await branchInput.fill('main');
		await branchDisclosure.click();

		// Open Switch to releases via keyboard (Enter) and confirm Shift+Tab stays inside WP body.
		const switchDisclosure = page
			.getByRole('button', { name: /Switch to releases/i })
			.or(page.locator('summary', { hasText: 'Switch to releases' }))
			.first();
		await switchDisclosure.focus();
		await page.keyboard.press('Enter');

		const checkButton = page.getByRole('button', {
			name: /^(Check|Recheck)$/,
		});
		await expect(checkButton).toBeVisible();

		await page.keyboard.press('Shift+Tab');
		const focusedInWpBody = await page.evaluate(() =>
			Boolean(
				document.documentElement?.ownerDocument?.activeElement?.closest(
					'#wpbody-content'
				)
			)
		);
		expect(
			focusedInWpBody,
			'Shift+Tab from Switch to releases kept focus inside #wpbody-content.'
		).toBe(true);

		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'switch-to-releases-open',
			media: 'reduced-motion',
		});

		// Run readiness check against our deterministic loopback stub and assert visible gate outcome.
		const useReleasesButton = page.getByRole('button', {
			name: 'Use releases',
		});
		await checkButton.click();
		await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
			timeout: 15_000,
		});
		await expect(useReleasesButton).toHaveAttribute(
			'aria-disabled',
			'false'
		);

		// Wait for the 2.0.0 release option to populate in the Release picker before selecting it.
		const releaseSelect = page.getByLabel('Release', { exact: true });
		await expect(releaseSelect).toBeVisible();
		const upgradeOption = releaseSelect
			.locator('option', { hasText: '2.0.0' })
			.first();
		await expect(
			upgradeOption,
			'Expected 2.0.0 release option to populate in Release picker.'
		).toBeAttached({ timeout: 15_000 });
		await expect(
			upgradeOption,
			'Expected non-empty value on 2.0.0 release option.'
		).toHaveAttribute('value', /.+/, { timeout: 15_000 });
		const upgradeOptionValue = await upgradeOption.getAttribute('value');
		await releaseSelect.selectOption(upgradeOptionValue);
		await expect(releaseSelect).toHaveValue(upgradeOptionValue);
		await expect(useReleasesButton).toHaveAttribute(
			'aria-disabled',
			'false'
		);

		// Proceed to confirmation dialog and complete the release switch.
		await useReleasesButton.click();
		const confirmDialog = page.getByRole('dialog', {
			name: /Switch to releases/i,
		});
		await expect(confirmDialog).toBeVisible({ timeout: 15_000 });
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'switch-to-releases-confirm',
			media: 'reduced-motion',
		});

		const confirmButton = confirmDialog.getByRole('button', {
			name: /Upgrade to 2\.0\.0|Install.*2\.0\.0/i,
		});
		await expect(confirmButton).toBeVisible();
		const consentCheckbox = confirmDialog
			.getByRole('checkbox', {
				name: /I understand this will immediately replace/i,
			})
			.first();
		await expect(consentCheckbox).toBeVisible();
		await expect(confirmButton).toBeDisabled();
		await consentCheckbox.check();
		await expect(confirmButton).toBeEnabled();
		await confirmButton.click();
		await expect(
			page
				.getByRole('button', { name: /Switch to branch/i })
				.or(page.locator('summary', { hasText: 'Switch to branch' }))
				.first()
		).toBeVisible({ timeout: 20_000 });

		// Reload and confirm visible post-switch Releases UI state & action controls persist.
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page
				.getByRole('button', { name: /Switch to branch/i })
				.or(page.locator('summary', { hasText: 'Switch to branch' }))
				.first()
		).toBeVisible();
		await expect(page.getByText(/Releases/).first()).toBeVisible();
		await expect(page.getByText(/2\.0\.0/).first()).toBeVisible();
		await expect(
			page.locator('[data-ran-booster-managed-release-review]')
		).toBeVisible();
		await expect(
			page.getByRole('link', { name: 'Open WordPress updates' })
		).toBeVisible();

		// Exercise Check now on the settled Releases package.
		const checkNowBtn = await ensureReadinessOpen(page);
		await expect(checkNowBtn).toBeEnabled();
		await checkNowBtn.click();
		await expect(
			page.getByText(/Release check complete\./i).first()
		).toBeVisible({ timeout: 15_000 });
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'post-switch-releases-reloaded',
			media: 'reduced-motion',
		});

		// 1 durable WP-CLI readback: DB row switched + installed ZIP version is 2.0.0.
		const durableReadback = readDurablePluginState(SWITCH_SLUG);
		expect(durableReadback.row?.source).toBe('release_asset');
		expect(Number(durableReadback.row?.source_revision)).toBeGreaterThan(1);
		expect(durableReadback.version).toBe('2.0.0');

		// Verify #1537 .git working-copy protection blocks Switch to releases on Branch,
		// and disables Switch to branch + Review release on Releases while keeping Check now enabled.
		await navigateToBoosterSection(page, 'Plugins');
		await page
			.getByRole('link', { name: WORKING_COPY_NAME })
			.first()
			.click();
		await expect(
			page.getByRole('heading', { name: WORKING_COPY_NAME })
		).toBeVisible();
		await expect(
			page.getByText(/\.git|working copy|local copy/i).first()
		).toBeVisible();
		await expectWorkingCopySwitchDisabled(page, 'releases');
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'working-copy-blocked',
			media: 'reduced-motion',
		});

		wpEval(
			`
			global $wpdb;
			$table = ran_booster_table_name();
			$slug  = getenv( 'E2E_WC_SLUG' );
			$wpdb->update(
				$table,
				array(
					'source'                => 'release_asset',
					'release_configuration' => ( new RAN\\WordPress\\ManagedReleaseConfiguration( $slug, $slug . '.php', 'stable' ) )->to_json(),
				),
				array( 'package' => $slug . '/' . $slug . '.php' )
			);
			`,
			{ E2E_WC_SLUG: WORKING_COPY_SLUG }
		);
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expectWorkingCopySwitchDisabled(page, 'branch');
		const blockedReviewBtn = page.locator(
			'[data-ran-booster-managed-release-review]'
		);
		await expect(blockedReviewBtn).toBeDisabled();
		await expect(blockedReviewBtn).toHaveAttribute(
			'data-ran-booster-working-copy',
			'1'
		);
		const wcCheckNowBtn = await ensureReadinessOpen(page);
		await expect(wcCheckNowBtn).toBeEnabled();
		await expect(wcCheckNowBtn).toHaveAttribute('aria-disabled', 'false');

		const logs = assertZeroBlockedOutbound();
		expect(logs.stub.length).toBeGreaterThan(0);
		for (const entry of logs.stub) {
			expect(typeof entry.endpoint).toBe('string');
			expect(typeof entry.fixture).toBe('string');
			expect(typeof entry.has_auth_header).toBe('boolean');
			expect(entry).not.toHaveProperty('path');
			expect(entry).not.toHaveProperty('authorization');
		}
		errors.assertClean();
	});

	test('completes native no-JS switch-to-releases chooser, post-switch notice, and Check now PRG round-trip @nojs-smoke @nojs', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Plugins');
		await page.getByRole('link', { name: SWITCH_NAME }).first().click();
		await expect(
			page.getByRole('heading', { name: SWITCH_NAME })
		).toBeVisible();

		// Native <details> starts closed; open and run native PRG Check.
		const switchDetails = page.locator('#ran-booster-switch-to-releases');
		await expect(switchDetails).not.toHaveAttribute('open', /.*/);
		await switchDetails.locator('> summary').click();
		await expect(switchDetails).toHaveAttribute('open', '');
		await page.locator('[data-ran-booster-switch-recheck]').click();

		await expect(switchDetails).toHaveAttribute('open', '');
		await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible();
		const useReleasesBtn = page.locator('[data-ran-booster-use-releases]');
		await expect(useReleasesBtn).toHaveAttribute('aria-disabled', 'false');

		// Native PRG Use releases -> server-rendered confirmation chooser with both 2.0.0 & 1.0.0 options.
		await useReleasesBtn.click();
		const confirmation = page.locator(
			'[data-ran-booster-switch-confirmation]'
		);
		await expect(confirmation).toBeVisible();
		const upgradeBtn = confirmation.getByRole('button', {
			name: 'Upgrade to 2.0.0 (latest)',
		});
		await expect(upgradeBtn).toBeVisible();
		await expect(
			confirmation.getByRole('button', {
				name: 'Install the 1.0.0 release',
			})
		).toBeVisible();

		// Check required consent checkbox for the primary form and submit upgrade.
		const consent = confirmation
			.locator(
				'input[data-ran-booster-switch-consent][form="ran-booster-switch-confirmation-form-0"]'
			)
			.first();
		await expect(consent).toBeVisible();
		await consent.check();
		await upgradeBtn.click();

		// Settled post-switch Releases UI state, top-of-page notice, and rendered no-JS action controls.
		await expect(
			page
				.getByText(
					'Switched to releases. Version 2.0.0 is installed. Updates are set to Manual.'
				)
				.first()
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-switch-to-branch')
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-switch-to-releases')
		).toHaveCount(0);
		const reviewBtn = page.locator(
			'[data-ran-booster-managed-release-review]'
		);
		await expect(reviewBtn).toBeVisible();
		await expect(reviewBtn).toHaveAttribute('aria-disabled', 'true');
		await expect(
			page.getByRole('link', { name: 'Open WordPress updates' })
		).toBeVisible();

		// Native PRG Check now round-trip signs identity-check query args and renders completion notice.
		const checkNowBtn = await ensureReadinessOpen(page);
		await expect(checkNowBtn).toBeEnabled();
		await checkNowBtn.click();

		await expect(page).toHaveURL(
			/ran_booster_release_identity_check=[a-f0-9]{16}/
		);
		await expect(page).toHaveURL(/_ran_booster_release_identity_nonce=/);
		await expect(
			page
				.getByText(
					'Release check complete. No newer eligible release was found.'
				)
				.first()
		).toBeVisible();

		const durableReadback = readDurablePluginState(SWITCH_SLUG);
		expect(durableReadback.row?.source).toBe('release_asset');
		expect(Number(durableReadback.row?.source_revision)).toBeGreaterThan(1);
		expect(durableReadback.version).toBe('2.0.0');

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
