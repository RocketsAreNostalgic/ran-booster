/**
 * Golden Journey J03: Onboarding + Live Overview + Install — PR Smoke (#1046).
 *
 * Verifies:
 * - Clean install enters First-Run Onboarding via WordPress admin sidebar
 *   (ran_booster_overview_presentation = 'automatic', zero managed packages).
 * - Skip onboarding visibility, WCAG 2.2 AA target size, forcedColors: 'active'
 *   contrast/visibility (#1742/#1788), keyboard activation (Enter), and
 *   persistence across reload.
 * - Real human click-path from Onboarding -> Install a plugin -> offline
 *   provider stub lookup & install -> return to Overview via Booster section
 *   navigation to confirm live Managed packages (Plugins 1) and Recent Activity
 *   row automatically replace onboarding.
 * - Durable WP-CLI readback (DB row + installed plugin on disk), zero blocked
 *   outbound HTTP calls, sanitized stub journal, zero console/page/PHP errors,
 *   zero horizontal overflow (desktop & mobile), and scoped Axe WCAG 2.2 AA.
 * - Strict javaScriptEnabled: false PRG write (@nojs-smoke @nojs) toggling
 *   Skip onboarding and Return to onboarding across reload.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertMinimumTargetSize,
	assertNoHorizontalOverflow,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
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

const PLUGIN_SLUG = 'e2e-j03-onboarding-plugin';
const PLUGIN_NAME = 'E2E J03 Onboarding Plugin';
const PLUGIN_REPO = `e2e-fixtures/${PLUGIN_SLUG}`;
const PLUGIN_REPO_ID = '903301';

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
		if ( 1 !== preg_match( '/\\Ae2e-j03-[a-z0-9-]+\\z/', $slug ) ) {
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

function seedCleanOnboardingAndStub() {
	const runtime = readRuntimeState();
	const branchZipPath = path.join(
		runtime.fixturesDir,
		`${PLUGIN_SLUG}-main.zip`
	);

	wpEval(
		`
		${DISPOSABLE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		$slug  = (string) getenv( 'E2E_J03_SLUG' );
		$name  = (string) getenv( 'E2E_J03_NAME' );
		$repo  = (string) getenv( 'E2E_J03_REPO' );
		$zip_path = (string) getenv( 'E2E_J03_ZIP' );

		// Ensure clean managed-package state so Overview automatic mode shows First-Run Onboarding.
		$wpdb->query( "DELETE FROM {$table}" );
		$remove_fixture_dir( $slug );
		update_option( 'ran_booster_overview_presentation', 'automatic', false );

		if ( file_exists( $zip_path ) ) {
			unlink( $zip_path );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Failed to create J03 fixture ZIP.' );
		}
		$php_open = chr( 60 ) . '?php';
		$header   = $php_open . "\\n/*\\nPlugin Name: " . $name
			. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
			. $repo . "\\nDescription: Seeded J03 onboarding install fixture\\n*/\\n";
		$zip->addFromString( $slug . '-1111111/' . $slug . '.php', $header );
		$zip->close();

		wp_clean_plugins_cache( true );
		`,
		{
			E2E_J03_SLUG: PLUGIN_SLUG,
			E2E_J03_NAME: PLUGIN_NAME,
			E2E_J03_REPO: PLUGIN_REPO,
			E2E_J03_ZIP: branchZipPath,
		}
	);

	expect(
		fs.existsSync(branchZipPath),
		'Expected J03 fixture ZIP to exist before stub manifest write.'
	).toBe(true);

	writeStubManifest({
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
						sha: '1'.repeat(40),
						zip_path: branchZipPath,
					},
				},
				releases: [],
			},
		},
		raw_downloads: {},
	});
}

function cleanupJ03Fixtures() {
	wpEval(
		`
		${DISPOSABLE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		$slug  = (string) getenv( 'E2E_J03_SLUG' );
		$file  = $slug . '/' . $slug . '.php';
		$wpdb->delete( $table, array( 'package' => $file ) );
		$remove_fixture_dir( $slug );
		delete_option( 'ran_booster_overview_presentation' );
		wp_clean_plugins_cache( true );
		`,
		{ E2E_J03_SLUG: PLUGIN_SLUG }
	);
}

test.describe('J03: Onboarding + Live Overview + Install', () => {
	test.beforeEach(() => {
		resetE2eLogs();
		seedCleanOnboardingAndStub();
	});

	test.afterEach(() => {
		cleanupJ03Fixtures();
	});

	test('verifies onboarding skip + forced-colors, installs plugin via UI nav, and transitions Overview to live dashboard @smoke', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		// Enter Booster via WordPress admin sidebar (human click-path).
		await loginAsAdmin(page);
		await page
			.locator('#adminmenu')
			.getByRole('link', { name: 'Booster', exact: true })
			.first()
			.click();

		// Confirm First-Run Onboarding renders on a clean site.
		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Get started', level: 3 })
		).toBeVisible();

		const skipButton = page.getByRole('button', {
			name: 'Skip onboarding',
			exact: true,
		});
		await expect(skipButton).toBeVisible();
		await expect(async () => {
			await assertMinimumTargetSize(
				skipButton,
				'Skip onboarding button',
				24
			);
		}).toPass();
		await assertNoHorizontalOverflow(page, 'J03 onboarding desktop');
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'onboarding-initial',
			media: 'default',
		});

		// Verify Skip onboarding contrast/visibility under forcedColors: 'active' (#1742/#1788).
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await expect(skipButton).toBeVisible();
		const forcedColorStyles = await skipButton.evaluate((node) => {
			const style = window.getComputedStyle(node);
			return {
				borderWidth: Number.parseFloat(style.borderTopWidth) || 0,
				color: style.color,
				backgroundColor: style.backgroundColor,
			};
		});
		expect(
			forcedColorStyles.borderWidth,
			'Skip onboarding button must retain a visible border in forced-colors mode.'
		).toBeGreaterThanOrEqual(1);
		expect(
			forcedColorStyles.color,
			'Skip onboarding foreground and background must remain distinguishable in forced-colors mode.'
		).not.toBe(forcedColorStyles.backgroundColor);
		await assertNoHorizontalOverflow(
			page,
			'J03 onboarding forced-colors desktop'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'onboarding-forced-colors',
			media: 'forced-colors+reduced-motion',
		});

		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});

		// Activate Skip onboarding via keyboard (Enter) and confirm persistence across reload.
		await skipButton.focus();
		await page.keyboard.press('Enter');

		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Return to onboarding' })
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Managed packages', level: 3 })
		).toBeVisible();

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Return to onboarding' })
		).toBeVisible();
		await assertNoHorizontalOverflow(
			page,
			'J03 skipped overview dashboard'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'overview-skipped-dashboard',
			media: 'default',
		});

		// Reset to automatic first-run onboarding and walk Onboarding -> Install a plugin via UI nav.
		wpEval(
			"update_option( 'ran_booster_overview_presentation', 'automatic', false );"
		);
		await navigateToBoosterSection(page, 'Overview');
		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();

		await page
			.getByRole('link', { name: 'Install a plugin', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Install New Plugin', level: 2 })
		).toBeVisible();
		await assertNoHorizontalOverflow(page, 'J03 install plugin initial');
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'install-plugin-initial',
			media: 'default',
		});

		// Look up and install the deterministic offline fixture plugin.
		const repoInput = page.getByLabel('Plugin repository (required)');
		await expect(repoInput).toBeVisible();
		await repoInput.fill(PLUGIN_REPO);

		await page
			.getByRole('button', { name: 'Look up', exact: true })
			.first()
			.click();
		await expect(page.getByText('Repository found.').first()).toBeVisible({
			timeout: 15_000,
		});

		const installButton = page.getByRole('button', {
			name: 'Install plugin',
			exact: true,
		});
		await expect(installButton).toBeEnabled();
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'install-plugin-found',
			media: 'default',
		});

		await installButton.click();
		await expect(
			page.getByRole('heading', {
				name: `Edit ${PLUGIN_NAME}`,
				level: 2,
			})
		).toBeVisible({ timeout: 20_000 });
		await expect(page.getByText('v1.0.0 installed').first()).toBeVisible();
		await assertNoHorizontalOverflow(page, 'J03 post-install screen');
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'install-plugin-complete',
			media: 'default',
		});

		// Return to Overview via Booster's section navigation and verify live dashboard replaced onboarding.
		await navigateToBoosterSection(page, 'Overview');
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Managed packages', level: 3 })
		).toBeVisible();
		await expect(
			page.getByRole('group', { name: 'Plugins' })
		).toContainText('1');
		await expect(
			page.getByRole('heading', { name: 'Recent Activity', level: 3 })
		).toBeVisible();
		await expect(
			page.getByRole('link', { name: PLUGIN_NAME }).first()
		).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Skip onboarding' })
		).toHaveCount(0);

		await assertNoHorizontalOverflow(page, 'J03 live overview desktop');
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'overview-live-after-install',
			media: 'default',
		});

		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J03 live overview mobile');

		// 1 durable WP-CLI readback: DB row + installed plugin on disk.
		const durableReadback = JSON.parse(
			wpEval(
				`
				global $wpdb;
				$table = ran_booster_table_name();
				$slug  = (string) getenv( 'E2E_J03_SLUG' );
				$file  = $slug . '/' . $slug . '.php';
				$row   = $wpdb->get_row( $wpdb->prepare( "SELECT package, repository, branch, source, provider FROM {$table} WHERE package = %s", $file ), ARRAY_A );
				wp_clean_plugins_cache( true );
				$plugins = get_plugins();
				echo wp_json_encode( array(
					'row'     => $row,
					'version' => $plugins[ $file ]['Version'] ?? null,
					'name'    => $plugins[ $file ]['Name'] ?? null,
				) );
				`,
				{ E2E_J03_SLUG: PLUGIN_SLUG }
			)
		);
		expect(durableReadback.row?.repository).toBe(PLUGIN_REPO);
		expect(durableReadback.row?.provider).toBe('gh');
		expect(durableReadback.row?.source).toBe('branch');
		expect(durableReadback.name).toBe(PLUGIN_NAME);
		expect(durableReadback.version).toBe('1.0.0');

		// Verify offline provider stub was exercised with sanitized journals and zero blocked outbound calls.
		const logs = assertZeroBlockedOutbound();
		expect(logs.stub.length).toBeGreaterThan(0);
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

	test('preserves Skip onboarding and Return to onboarding PRG writes without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await page
			.locator('#adminmenu')
			.getByRole('link', { name: 'Booster', exact: true })
			.first()
			.click();

		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();

		await page
			.getByRole('button', { name: 'Skip onboarding', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();

		await page
			.getByRole('button', { name: 'Return to onboarding', exact: true })
			.click();
		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();

		await assertNoHorizontalOverflow(page, 'J03 no-JS onboarding desktop');
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J03 no-JS onboarding mobile');

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
