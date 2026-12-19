/**
 * Browser regression contracts for PR #2000 release panels HTMX refactor (#1605, #1379).
 *
 * Verifies in real Chromium + WordPress + HTMX + @wordpress/ui + axe-core:
 * - C1 + S3: Connect release dialog opens outside the create form without wiping
 *   controls, displays actual package name, provider label, and version, keeps
 *   focus inside the dialog, and submits cleanly.
 * - C2: Managed release list loads automatically when Release track is already
 *   open on initial page load AND after an HTMX region swap (`htmx:afterSettle`).
 * - S1 + S2: Managed review, Switch to releases, Return to branch, and Direct
 *   branch switch dialogs skip hidden inputs on initial focus, keep focus inside
 *   the dialog across Managed review ready & HTTP-200 failure fragment swaps,
 *   block Escape dismissal while a submit is in flight, and clear `#wpwrap`
 *   `inert` on Direct branch switch HTTP 500.
 * - S4: Qualified saves (including action-link warning and unverified-save +
 *   branch-check warning) render strictly 1 amber Snackbar with zero duplicate
 *   static inline notices and clean sentence capitalization.
 */

import { expect, test } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { VIEWPORTS } from '../helpers/geometry.mjs';
import {
	assertZeroBlockedOutbound,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import { readRuntimeState } from '../helpers/wp-env.mjs';

const CONNECT_SLUG = 'e2e-j15-connect-plugin';
const CONNECT_NAME = 'E2E J15 Connect Plugin';
const CONNECT_REPO = `e2e-fixtures/${CONNECT_SLUG}`;
const CONNECT_REPO_ID = '915101';

const MANAGED_SLUG = 'e2e-j15-managed-release';
const MANAGED_NAME = 'E2E J15 Managed Release';
const MANAGED_REPO = `e2e-fixtures/${MANAGED_SLUG}`;
const MANAGED_REPO_ID = '915102';

const BRANCH_SLUG = 'e2e-j15-branch-plugin';
const BRANCH_NAME = 'E2E J15 Branch Plugin';
const BRANCH_REPO = `e2e-fixtures/${BRANCH_SLUG}`;
const BRANCH_REPO_ID = '915103';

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
		if ( 1 !== preg_match( '/\\Ae2e-j15-[a-z0-9-]+\\z/', $slug ) ) {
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

function sha256File(filePath) {
	return crypto
		.createHash('sha256')
		.update(fs.readFileSync(filePath))
		.digest('hex');
}

function seedFixtures() {
	const runtime = readRuntimeState();
	const connectZip = path.join(
		runtime.fixturesDir,
		`${CONNECT_SLUG}-2.0.0.zip`
	);
	const managedZip = path.join(
		runtime.fixturesDir,
		`${MANAGED_SLUG}-2.0.0.zip`
	);
	const managedOlderZip = path.join(
		runtime.fixturesDir,
		`${MANAGED_SLUG}-0.9.0.zip`
	);
	const managedBranchZip = path.join(
		runtime.fixturesDir,
		`${MANAGED_SLUG}-main.zip`
	);
	const branchZip = path.join(
		runtime.fixturesDir,
		`${BRANCH_SLUG}-2.0.0.zip`
	);
	const branchOlderZip = path.join(
		runtime.fixturesDir,
		`${BRANCH_SLUG}-0.9.0.zip`
	);
	const branchDevZip = path.join(
		runtime.fixturesDir,
		`${BRANCH_SLUG}-develop.zip`
	);

	wpEval(
		`
		${DISPOSABLE_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();

		$write_plugin = static function ( string $slug, string $name, string $repo, string $version ) use ( $plugin_root, $remove_fixture_dir ): void {
			$remove_fixture_dir( $slug );
			$dir = $plugin_root . '/' . $slug;
			wp_mkdir_p( $dir );
			$php_open = chr( 60 ) . '?php';
			$header   = $php_open . "\\n/*\\nPlugin Name: " . $name
				. "\\nVersion: " . $version . "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $repo . "\\nDescription: Seeded E2E J15 fixture\\n*/\\n";
			file_put_contents( $dir . '/' . $slug . '.php', $header );
		};

		$make_zip = static function ( string $zip_path, string $root_dir, string $slug, string $name, string $repo, string $version ): void {
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create fixture ZIP.' );
			}
			$php_open = chr( 60 ) . '?php';
			$php      = $php_open . "\\n/*\\nPlugin Name: " . $name
				. "\\nVersion: " . $version . "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $repo . "\\nDescription: Built ZIP fixture\\n*/\\n";
			$zip->addFromString( $root_dir . '/' . $slug . '.php', $php );
			$zip->close();
		};

		// 1. Unmanaged installed plugin for Connect release test (C1 + S3).
		$connect_slug = getenv( 'E2E_CONNECT_SLUG' );
		$connect_file = $connect_slug . '/' . $connect_slug . '.php';
		$write_plugin( $connect_slug, getenv( 'E2E_CONNECT_NAME' ), getenv( 'E2E_CONNECT_REPO' ), '1.0.0' );
		$wpdb->delete( $table, array( 'package' => $connect_file ) );

		// 2. Releases-managed plugin with passing readiness (Release track open by default for C2).
		$managed_slug = getenv( 'E2E_MANAGED_SLUG' );
		$managed_file = $managed_slug . '/' . $managed_slug . '.php';
		$write_plugin( $managed_slug, getenv( 'E2E_MANAGED_NAME' ), getenv( 'E2E_MANAGED_REPO' ), '1.0.0' );
		$wpdb->delete( $table, array( 'package' => $managed_file ) );
		$inserted = $wpdb->insert(
			$table,
			array(
				'package'                => $managed_file,
				'repository'             => getenv( 'E2E_MANAGED_REPO' ),
				'branch'                 => 'main',
				'package_type'           => 1,
				'deployment_policy'      => 'manual',
				'source'                 => 'release_asset',
				'source_revision'        => 2,
				'provider'               => 'gh',
				'provider_repository_id' => getenv( 'E2E_MANAGED_REPO_ID' ),
				'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', (string) getenv( 'E2E_MANAGED_REPO_ID' ) ),
				'private'                => 0,
				'release_configuration'  => ( new RAN\\WordPress\\ManagedReleaseConfiguration( $managed_slug, $managed_slug . '.php', 'stable' ) )->to_json(),
			)
		);
		if ( false === $inserted ) {
			throw new RuntimeException( 'Failed to seed managed release row: ' . $wpdb->last_error );
		}

		// 3. Branch-managed plugin for Switch to releases, Direct branch switch, and S4 tests.
		$branch_slug = getenv( 'E2E_BRANCH_SLUG' );
		$branch_file = $branch_slug . '/' . $branch_slug . '.php';
		$write_plugin( $branch_slug, getenv( 'E2E_BRANCH_NAME' ), getenv( 'E2E_BRANCH_REPO' ), '1.0.0' );
		$wpdb->delete( $table, array( 'package' => $branch_file ) );
		$wpdb->insert(
			$table,
			array(
				'package'                => $branch_file,
				'repository'             => getenv( 'E2E_BRANCH_REPO' ),
				'branch'                 => 'main',
				'package_type'           => 1,
				'deployment_policy'      => 'manual',
				'source'                 => 'branch',
				'source_revision'        => 1,
				'provider'               => 'gh',
				'provider_repository_id' => getenv( 'E2E_BRANCH_REPO_ID' ),
				'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', (string) getenv( 'E2E_BRANCH_REPO_ID' ) ),
				'private'                => 0,
			)
		);

		$make_zip( getenv( 'E2E_CONNECT_ZIP' ), $connect_slug, $connect_slug, getenv( 'E2E_CONNECT_NAME' ), getenv( 'E2E_CONNECT_REPO' ), '2.0.0' );
		$make_zip( getenv( 'E2E_MANAGED_ZIP' ), $managed_slug, $managed_slug, getenv( 'E2E_MANAGED_NAME' ), getenv( 'E2E_MANAGED_REPO' ), '2.0.0' );
		$make_zip( getenv( 'E2E_MANAGED_OLDER_ZIP' ), $managed_slug, $managed_slug, getenv( 'E2E_MANAGED_NAME' ), getenv( 'E2E_MANAGED_REPO' ), '0.9.0' );
		$make_zip( getenv( 'E2E_MANAGED_BRANCH_ZIP' ), $managed_slug . '-aaaaaaa', $managed_slug, getenv( 'E2E_MANAGED_NAME' ), getenv( 'E2E_MANAGED_REPO' ), '1.0.0' );
		$make_zip( getenv( 'E2E_BRANCH_ZIP' ), $branch_slug, $branch_slug, getenv( 'E2E_BRANCH_NAME' ), getenv( 'E2E_BRANCH_REPO' ), '2.0.0' );
		$make_zip( getenv( 'E2E_BRANCH_OLDER_ZIP' ), $branch_slug, $branch_slug, getenv( 'E2E_BRANCH_NAME' ), getenv( 'E2E_BRANCH_REPO' ), '0.9.0' );
		$make_zip( getenv( 'E2E_BRANCH_DEV_ZIP' ), $branch_slug . '-bbbbbbb', $branch_slug, getenv( 'E2E_BRANCH_NAME' ), getenv( 'E2E_BRANCH_REPO' ), '2.1.0' );

		wp_clean_plugins_cache( true );
		`,
		{
			E2E_CONNECT_SLUG: CONNECT_SLUG,
			E2E_CONNECT_NAME: CONNECT_NAME,
			E2E_CONNECT_REPO: CONNECT_REPO,
			E2E_CONNECT_ZIP: connectZip,
			E2E_MANAGED_SLUG: MANAGED_SLUG,
			E2E_MANAGED_NAME: MANAGED_NAME,
			E2E_MANAGED_REPO: MANAGED_REPO,
			E2E_MANAGED_REPO_ID: MANAGED_REPO_ID,
			E2E_MANAGED_ZIP: managedZip,
			E2E_MANAGED_OLDER_ZIP: managedOlderZip,
			E2E_MANAGED_BRANCH_ZIP: managedBranchZip,
			E2E_BRANCH_SLUG: BRANCH_SLUG,
			E2E_BRANCH_NAME: BRANCH_NAME,
			E2E_BRANCH_REPO: BRANCH_REPO,
			E2E_BRANCH_REPO_ID: BRANCH_REPO_ID,
			E2E_BRANCH_ZIP: branchZip,
			E2E_BRANCH_OLDER_ZIP: branchOlderZip,
			E2E_BRANCH_DEV_ZIP: branchDevZip,
		}
	);

	const asset = (id, repo, zipPath, digestOverride = null) => ({
		id,
		name: path.basename(zipPath),
		size: fs.statSync(zipPath).size,
		state: 'uploaded',
		digest: digestOverride || `sha256:${sha256File(zipPath)}`,
		browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/${id}`,
		file_path: zipPath,
	});

	writeStubManifest({
		repositories: {
			[CONNECT_REPO]: {
				id: Number(CONNECT_REPO_ID),
				name: CONNECT_SLUG,
				full_name: CONNECT_REPO,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${CONNECT_REPO}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '1'.repeat(40) },
				},
				releases: [
					{
						id: 501,
						tag_name: 'v2.0.0',
						commit_sha: '2'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-21T00:00:00Z',
						html_url: `https://github.com/${CONNECT_REPO}/releases/tag/v2.0.0`,
						assets: [asset(601, CONNECT_REPO, connectZip)],
					},
				],
			},
			[MANAGED_REPO]: {
				id: Number(MANAGED_REPO_ID),
				name: MANAGED_SLUG,
				full_name: MANAGED_REPO,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${MANAGED_REPO}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: 'a'.repeat(40), zip_path: managedBranchZip },
				},
				releases: [
					{
						id: 502,
						tag_name: 'v2.0.0',
						commit_sha: 'b'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-22T00:00:00Z',
						html_url: `https://github.com/${MANAGED_REPO}/releases/tag/v2.0.0`,
						assets: [asset(602, MANAGED_REPO, managedZip)],
					},
					{
						id: 503,
						tag_name: 'v1.5.0',
						commit_sha: 'c'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-21T00:00:00Z',
						html_url: `https://github.com/${MANAGED_REPO}/releases/tag/v1.5.0`,
						// Deliberately wrong SHA-256 digest so inspect returns an HTTP 200 failure fragment.
						assets: [
							asset(
								603,
								MANAGED_REPO,
								managedZip,
								`sha256:${'0'.repeat(64)}`
							),
						],
					},
					{
						id: 505,
						tag_name: 'v0.9.0',
						commit_sha: '9'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-19T00:00:00Z',
						html_url: `https://github.com/${MANAGED_REPO}/releases/tag/v0.9.0`,
						assets: [asset(605, MANAGED_REPO, managedOlderZip)],
					},
				],
			},
			[BRANCH_REPO]: {
				id: Number(BRANCH_REPO_ID),
				name: BRANCH_SLUG,
				full_name: BRANCH_REPO,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${BRANCH_REPO}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: 'd'.repeat(40), zip_path: branchDevZip },
					develop: { sha: 'e'.repeat(40), zip_path: branchDevZip },
				},
				releases: [
					{
						id: 504,
						tag_name: 'v2.0.0',
						commit_sha: 'f'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-22T00:00:00Z',
						html_url: `https://github.com/${BRANCH_REPO}/releases/tag/v2.0.0`,
						assets: [asset(604, BRANCH_REPO, branchZip)],
					},
					{
						id: 506,
						tag_name: 'v0.9.0',
						commit_sha: '8'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-18T00:00:00Z',
						html_url: `https://github.com/${BRANCH_REPO}/releases/tag/v0.9.0`,
						assets: [asset(606, BRANCH_REPO, branchOlderZip)],
					},
				],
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
		foreach ( array( getenv( 'E2E_CONNECT_SLUG' ), getenv( 'E2E_MANAGED_SLUG' ), getenv( 'E2E_BRANCH_SLUG' ) ) as $slug ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$wpdb->delete( $table, array( 'package' => $slug . '/' . $slug . '.php' ) );
			$remove_fixture_dir( $slug );
		}
		wp_clean_plugins_cache( true );
		`,
		{
			E2E_CONNECT_SLUG: CONNECT_SLUG,
			E2E_MANAGED_SLUG: MANAGED_SLUG,
			E2E_BRANCH_SLUG: BRANCH_SLUG,
		}
	);
}

async function assertFocusInsideDialog(page, label) {
	await expect
		.poll(
			() =>
				page.evaluate(() => {
					const doc = document.documentElement?.ownerDocument;
					const active = doc?.activeElement || null;
					const dialog = doc?.querySelector('[role="dialog"]');
					return {
						type: active?.getAttribute?.('type') || '',
						inDialog: Boolean(
							dialog && active && dialog.contains(active)
						),
						isBody: active === doc?.body,
					};
				}),
			{
				message: `${label}: focus must stay inside [role="dialog"], never <body> or hidden input`,
				timeout: 5_000,
			}
		)
		.toEqual({
			type: expect.not.stringMatching(/^hidden$/i),
			inDialog: true,
			isBody: false,
		});
}

async function routeDialogFormToHiddenFrame(page, formSelector) {
	await page.evaluate((selector) => {
		const doc = document.documentElement?.ownerDocument;
		let frame = doc?.querySelector('iframe[name="e2e-j15-post-sink"]');
		if (!frame && doc) {
			frame = doc.createElement('iframe');
			frame.name = 'e2e-j15-post-sink';
			frame.hidden = true;
			doc.body.append(frame);
		}
		const formEl = doc?.querySelector(selector);
		if (formEl) {
			formEl.setAttribute('target', 'e2e-j15-post-sink');
		}
	}, formSelector);
}

async function holdPostAndAssertEscapeLocked(
	page,
	{
		urlPattern,
		bodyMatch,
		trigger,
		dialog,
		formSelector = null,
		response = { status: 204, body: '' },
	}
) {
	let releasePost;
	let markDone;
	const postHeld = new Promise((resolve) => {
		releasePost = resolve;
	});
	const postDone = new Promise((resolve) => {
		markDone = resolve;
	});
	let sawPost = false;
	let capturedPostData = '';
	const handler = async (route) => {
		const req = route.request();
		const postData = req.postData() || '';
		if (req.method() === 'POST' && postData.includes(bodyMatch)) {
			sawPost = true;
			capturedPostData = postData;
			await postHeld;
			await route.fulfill(response);
			markDone();
			return;
		}
		await route.continue();
	};
	await page.route(urlPattern, handler);
	try {
		if (formSelector) {
			await routeDialogFormToHiddenFrame(page, formSelector);
		}
		await trigger.click();
		await expect.poll(() => sawPost, { timeout: 10_000 }).toBe(true);
		await page.keyboard.press('Escape');
		const closeButton = dialog.getByRole('button', { name: 'Close' });
		if (
			(await closeButton.isVisible()) &&
			(await closeButton.isEnabled())
		) {
			await closeButton.click();
		}
		// Wait past animation frames and close transitions so a disabled canClose
		// lock would finish unmounting the dialog before assertions run.
		await page.evaluate(
			() =>
				new Promise((resolve) =>
					globalThis.requestAnimationFrame(() =>
						globalThis.requestAnimationFrame(() =>
							setTimeout(resolve, 250)
						)
					)
				)
		);
		await expect(dialog).toBeVisible();
		await expect(page.locator('#wpwrap')).toHaveAttribute('inert', '');
		releasePost();
		await postDone;
	} finally {
		releasePost?.();
		await page.unroute(urlPattern, handler);
	}
	return capturedPostData;
}

test.describe('J15: Release Panels HTMX Regression Contracts', () => {
	test.beforeEach(() => {
		resetE2eLogs();
		seedFixtures();
	});

	test.afterEach(() => {
		cleanupFixtures();
	});

	test('C1 + S3: Connect release dialog preserves create form controls, renders real metadata, and connects cleanly', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		const createForm = page.locator(
			'form[data-ran-booster-package-create]'
		);
		await expect(createForm).toBeVisible();

		// Select unmanaged plugin to connect and look up repository.
		await page
			.locator('[data-ran-booster-connect-select]')
			.selectOption(`${CONNECT_SLUG}/${CONNECT_SLUG}.php`);
		await page
			.locator('[name="ran_booster[repository]"]')
			.fill(CONNECT_REPO);
		await page.getByRole('button', { name: /Look up/i }).click();

		// Choose Releases source and wait for v2.0.0 release candidate to load.
		const releaseChoice = page.locator(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		await expect(releaseChoice).toBeEnabled({ timeout: 15_000 });
		await releaseChoice.click();
		const primaryInstallBtn = page.locator(
			'[data-ran-booster-install-submit="primary"]'
		);
		await expect(primaryInstallBtn).toHaveText(
			/Replace files and connect/i,
			{ timeout: 15_000 }
		);
		await expect(primaryInstallBtn).toBeEnabled({ timeout: 15_000 });

		const controlCountBefore = await createForm.evaluate(
			(formEl) => formEl.elements.length
		);
		expect(controlCountBefore).toBeGreaterThan(5);

		// Open Connect confirmation dialog.
		await primaryInstallBtn.click();
		const dialog = page.getByRole('dialog');
		await expect(dialog).toBeVisible({ timeout: 15_000 });

		// C1: create form controls are completely intact and dialog host is outside the form.
		const controlCountAfter = await createForm.evaluate(
			(formEl) => formEl.elements.length
		);
		expect(controlCountAfter).toBe(controlCountBefore);
		const hostOutsideForm = await page.evaluate(() => {
			const formEl = document.querySelector(
				'form[data-ran-booster-package-create]'
			);
			const hostEl = document.querySelector(
				'[data-ran-booster-connect-release-dialog-host]'
			);
			return Boolean(hostEl && formEl && !formEl.contains(hostEl));
		});
		expect(hostOutsideForm).toBe(true);

		// S3: dialog renders actual package name, provider label, and version inside transition card with mist header band.
		await expect(dialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'mist'
		);
		await expect(
			dialog.locator('[data-ran-booster-transition-card]')
		).toBeVisible();
		await expect(dialog).toContainText(CONNECT_NAME);
		await expect(dialog).toContainText('GitHub');
		await expect(dialog).toContainText('v2.0.0');
		await expect(dialog).not.toContainText('the Git provider');

		// S2: initial focus is inside dialog.
		await assertFocusInsideDialog(page, 'Connect release dialog');
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'connect-release-dialog',
			media: 'reduced-motion',
		});

		// Confirm consent and submit cleanly.
		const consent = dialog
			.locator('[data-ran-booster-connect-release-consent]')
			.first();
		const confirmBtn = dialog.locator(
			'[data-ran-booster-connect-release-confirm]'
		);
		await expect(confirmBtn).toBeDisabled();
		await consent.check();
		await expect(confirmBtn).toBeEnabled();
		await confirmBtn.click();

		await expect(
			page.getByRole('heading', { name: CONNECT_NAME })
		).toBeVisible({ timeout: 20_000 });

		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('C2 + S1 + S2: Managed release list auto-loads on initial load and after HTMX swap; Managed review and Return to branch keep focus and lock Escape mid-submit', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		const editUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${MANAGED_SLUG}/${MANAGED_SLUG}.php`)}`;

		// C2 (initial page load): Release track is open by default; list auto-loads without clicking.
		await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
		const radios = page.locator(
			'input[name="ran_booster_managed_release_candidate"]'
		);
		await expect(radios.first()).toBeVisible({ timeout: 15_000 });
		await expect(
			page.locator('[data-ran-booster-managed-release-results]')
		).toContainText('2.0.0');

		// C2 (after HTMX region swap): navigate away via Plugins and back via HTMX Edit settings link.
		await navigateToBoosterSection(page, 'Plugins');
		await page
			.getByRole('link', {
				name: new RegExp(`Edit settings.*${MANAGED_NAME}`, 'i'),
			})
			.first()
			.click();
		await expect(
			page.getByRole('heading', { name: MANAGED_NAME })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page
				.locator('input[name="ran_booster_managed_release_candidate"]')
				.first()
		).toBeVisible({ timeout: 15_000 });

		// S2 (Managed review HTTP-200 failure fragment): expand earlier releases, select v1.5.0 (bad digest) -> review -> focus stays inside dialog.
		const earlierToggle = page.getByRole('button', {
			name: /Show \d+ earlier release/i,
		});
		if (await earlierToggle.isVisible()) {
			await earlierToggle.click();
		}
		await page
			.locator(
				'input[name="ran_booster_managed_release_candidate"][data-release-tag="v1.5.0"]'
			)
			.check();
		await page.locator('[data-ran-booster-managed-release-review]').click();
		const reviewDialog = page.getByRole('dialog');
		await expect(reviewDialog).toBeVisible({ timeout: 15_000 });
		await expect(reviewDialog).not.toContainText('Checking release…', {
			timeout: 15_000,
		});
		await assertFocusInsideDialog(
			page,
			'Managed review HTTP-200 failure fragment'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'managed-review-200-failure',
			media: 'reduced-motion',
		});
		await page.keyboard.press('Escape');
		await expect(reviewDialog).toBeHidden({ timeout: 10_000 });

		// S2 + S1 (Managed review ready fragment + non-closable mid-submit): select v0.9.0 (older install form) -> review.
		await page
			.locator(
				'input[name="ran_booster_managed_release_candidate"][data-release-tag="v0.9.0"]'
			)
			.check();
		await page.locator('[data-ran-booster-managed-release-review]').click();
		await expect(reviewDialog).toBeVisible({ timeout: 15_000 });
		const installSubmit = reviewDialog.locator('button[type="submit"]');
		await expect(installSubmit).toBeVisible({ timeout: 15_000 });
		await assertFocusInsideDialog(page, 'Managed review ready fragment');
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'managed-review-ready',
			media: 'reduced-motion',
		});
		const managedConsent = reviewDialog
			.locator('[data-ran-booster-switch-consent]')
			.first();
		await managedConsent.check();
		await expect(installSubmit).toBeEnabled();

		// Hold managed install POST in flight and prove Escape cannot dismiss dialog.
		await holdPostAndAssertEscapeLocked(page, {
			urlPattern: '**/wp-admin/admin-post.php',
			bodyMatch: 'ran_booster_release_install_chosen',
			formSelector:
				'[role="dialog"] form.ran-booster-switch-confirmation__form',
			trigger: installSubmit,
			dialog: reviewDialog,
		});

		// Reload cleanly to test Return to branch dialog focus (S2) & mid-submit lock (S1).
		await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
		const switchToBranchDisclosure = page
			.getByRole('button', { name: /Switch to branch/i })
			.or(page.locator('summary', { hasText: 'Switch to branch' }))
			.first();
		await switchToBranchDisclosure.click();
		await page.locator('#ran-booster-return-target-branch').fill('main');
		await page
			.getByRole('button', { name: 'Check branch' })
			.first()
			.click();
		const returnReviewBtn = page.locator(
			'[data-ran-booster-return-review]'
		);
		await expect(returnReviewBtn).toBeVisible({ timeout: 15_000 });
		await returnReviewBtn.click();

		const returnDialog = page.getByRole('dialog');
		await expect(returnDialog).toBeVisible({ timeout: 15_000 });
		await expect(returnDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			/^(mist|amber)$/
		);
		await expect(
			returnDialog.locator('[data-ran-booster-transition-card]')
		).toBeVisible();
		await assertFocusInsideDialog(page, 'Return to branch dialog');
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'return-to-branch-dialog',
			media: 'reduced-motion',
		});

		// Hold return-to-branch POST in flight and verify Escape cannot close it.
		const returnConsent = returnDialog
			.locator('[data-ran-booster-switch-consent]')
			.first();
		const returnConfirm = returnDialog
			.locator('button[type="submit"]')
			.first();
		await returnConsent.check();
		await expect(returnConfirm).toBeEnabled();

		await holdPostAndAssertEscapeLocked(page, {
			urlPattern: '**/wp-admin/admin-post.php',
			bodyMatch: 'ran_booster_release_return_to_branch',
			formSelector:
				'[role="dialog"] form.ran-booster-switch-confirmation__form',
			trigger: returnConfirm,
			dialog: returnDialog,
		});

		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('S1 + S2: Switch to releases and Direct branch switch skip hidden inputs, lock Escape mid-submit, and HTTP 503 clears #wpwrap inert', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		const editUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${BRANCH_SLUG}/${BRANCH_SLUG}.php`)}`;
		await page.goto(editUrl, { waitUntil: 'domcontentloaded' });

		// 1. Switch to releases dialog: initial focus skips hidden input & locks Escape mid-submit.
		const switchReleasesBtn = page
			.getByRole('button', { name: /Switch to releases/i })
			.or(page.locator('summary', { hasText: 'Switch to releases' }))
			.first();
		await switchReleasesBtn.click();
		await page.getByRole('button', { name: /^(Check|Recheck)$/ }).click();
		const useReleasesBtn = page.getByRole('button', {
			name: 'Use releases',
		});
		await expect(useReleasesBtn).toHaveAttribute('aria-disabled', 'false', {
			timeout: 15_000,
		});
		await useReleasesBtn.click();

		const releasesDialog = page.getByRole('dialog');
		await expect(releasesDialog).toBeVisible({ timeout: 15_000 });
		const transitionCard = releasesDialog.locator(
			'[data-ran-booster-transition-card]'
		);
		const noticeSlot = releasesDialog.locator(
			'[data-ran-booster-switch-notice-slot]'
		);
		const radioLatest = releasesDialog.locator(
			'[data-ran-booster-switch-target-radio="0"]'
		);
		const radioOlder = releasesDialog.locator(
			'[data-ran-booster-switch-target-radio="1"]'
		);
		const hiddenHost = releasesDialog.locator(
			'[data-ran-booster-switch-choice-hidden]'
		);
		const releasesConsent = releasesDialog
			.locator('[data-ran-booster-switch-consent]')
			.first();
		const releasesConfirm = releasesDialog
			.locator('[data-ran-booster-switch-confirm]')
			.first();

		// No toggle: starts on mist (latest v2.0.0) with mounted empty live region; consent enables CTA cleanly.
		await expect(releasesDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'mist'
		);
		await expect(transitionCard).toBeVisible();
		await expect(transitionCard).toHaveAttribute(
			'data-ran-booster-transition-tone',
			'mist'
		);
		await expect(noticeSlot).toHaveAttribute('aria-live', 'polite');
		await expect(radioLatest).toBeChecked();
		await expect(releasesConfirm).toBeDisabled();
		await expect(releasesConfirm).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);
		await assertFocusInsideDialog(page, 'Switch to releases dialog');
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'switch-to-releases-dialog',
			media: 'reduced-motion',
		});
		await releasesConsent.check();
		await expect(releasesConfirm).toBeEnabled();
		await expect(releasesConfirm).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);

		// Choose older release radio: amber tone, mounted warning notice, swapped hidden fields, and unblocked CTA after consent.
		await radioOlder.check();
		await expect(releasesDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'amber'
		);
		await expect(transitionCard).toHaveAttribute(
			'data-ran-booster-transition-tone',
			'amber'
		);
		await expect(
			noticeSlot.locator('[data-ran-booster-ui-notice-intent="warning"]')
		).toBeVisible();
		await expect(releasesConsent).not.toBeChecked();
		await expect(releasesConsent).toHaveAttribute(
			'name',
			'confirm_older_release'
		);
		await expect(releasesConsent).toHaveAttribute('value', '1');
		await expect(
			hiddenHost.locator('input[name="confirmed_release_tag"]')
		).toHaveValue('v0.9.0');
		await expect(
			hiddenHost.locator('input[name="confirmed_release_older"]')
		).toHaveValue('1');
		await expect(
			hiddenHost.locator('input[name="artifact_identity"]')
		).not.toHaveValue('');
		await expect(
			hiddenHost.locator('input[name="confirmed_release_nonce"]')
		).not.toHaveValue('');
		await expect(releasesConfirm).toHaveClass(
			/ran-booster-button--caution/
		);
		await expect(releasesConfirm).toBeDisabled();
		await expect(releasesConfirm).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);
		await releasesConsent.check();
		await expect(releasesConfirm).toBeEnabled();
		await expect(releasesConfirm).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);

		// Toggle older -> back to latest: restores mist, clears notice while keeping live slot mounted, and submits cleanly.
		await radioLatest.check();
		await expect(releasesDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'mist'
		);
		await expect(transitionCard).toHaveAttribute(
			'data-ran-booster-transition-tone',
			'mist'
		);
		await expect(noticeSlot).toHaveCount(1);
		await expect(noticeSlot.locator('> *')).toHaveCount(0);
		await expect(releasesConsent).not.toBeChecked();
		await expect(releasesConsent).not.toHaveAttribute('name');
		await expect(
			hiddenHost.locator('input[name="confirmed_release_tag"]')
		).toHaveValue('v2.0.0');
		await expect(
			hiddenHost.locator('input[name="confirmed_release_older"]')
		).toHaveValue('0');
		await expect(releasesConfirm).not.toHaveClass(
			/ran-booster-button--caution/
		);
		await expect(releasesConfirm).toBeDisabled();
		await expect(releasesConfirm).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);
		await releasesConsent.check();
		await expect(releasesConfirm).toBeEnabled();
		await expect(releasesConfirm).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);
		const submittedSwitchBody = await holdPostAndAssertEscapeLocked(page, {
			urlPattern: '**/wp-admin/admin-post.php',
			bodyMatch: 'ran_booster_release_enable',
			formSelector:
				'[role="dialog"] form.ran-booster-switch-confirmation__form',
			trigger: releasesConfirm,
			dialog: releasesDialog,
		});
		expect(submittedSwitchBody).toContain('confirmed_release_tag=v2.0.0');
		expect(submittedSwitchBody).not.toContain('confirm_older_release=1');

		// 2. Direct branch switch: locks Escape mid-submit and HTTP 503 closes dialog & clears #wpwrap inert.
		await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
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
		await branchInput.fill('develop');
		const switchBranchTrigger = page.locator(
			'[data-ran-booster-branch-switch-trigger]'
		);
		await expect(switchBranchTrigger).toBeVisible();
		await switchBranchTrigger.click();

		const branchDialog = page.getByRole('dialog');
		await expect(branchDialog).toBeVisible({ timeout: 15_000 });
		await expect(branchDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'mist'
		);
		await expect(
			branchDialog.locator('[data-ran-booster-transition-card]')
		).toBeVisible();
		await assertFocusInsideDialog(page, 'Direct branch switch dialog');
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'direct-branch-switch-dialog',
			media: 'reduced-motion',
		});

		await branchDialog
			.locator('[data-ran-booster-switch-consent]')
			.first()
			.check();
		const branchConfirm = branchDialog.locator(
			'[data-ran-booster-branch-switch-dialog-confirm]'
		);
		await expect(branchConfirm).toBeEnabled();

		await holdPostAndAssertEscapeLocked(page, {
			urlPattern: '**/wp-admin/admin.php**',
			bodyMatch: 'confirm_branch_switch',
			trigger: branchConfirm,
			dialog: branchDialog,
			response: {
				status: 503,
				contentType: 'text/plain',
				body: 'Service Unavailable',
			},
		});
		// After HTTP 503: dialog must close cleanly and clear #wpwrap inert.
		await expect(branchDialog).toBeHidden({ timeout: 10_000 });
		await expect(page.locator('#wpwrap')).not.toHaveAttribute(
			'inert',
			/.*/
		);

		assertZeroBlockedOutbound();
		expect(
			errors.pageErrors,
			'No uncaught page errors during simulated HTTP 503 test'
		).toEqual([]);
		const unexpectedConsoleErrors = errors.consoleErrors.filter(
			(line) => !/status of 503|Status Error Code 503/i.test(line)
		);
		expect(
			unexpectedConsoleErrors,
			'No unexpected console errors beyond the simulated HTTP 503'
		).toEqual([]);
	});

	test('S4: Qualified saves (including message with link and unverified-save + branch-check) show strictly 1 amber Snackbar with zero duplicate notices', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		const snackbars = page.locator('.components-snackbar');

		// Case 1: Qualified release save whose post-save check includes an Activity link (`refresh_rejected`)
		// renders strictly 1 amber Snackbar with the View activity action and 0 duplicate static inline notices.
		writeStubManifest({
			repositories: {
				[MANAGED_REPO]: {
					id: Number(MANAGED_REPO_ID),
					name: MANAGED_SLUG,
					full_name: MANAGED_REPO,
					private: false,
					default_branch: 'main',
					html_url: `https://github.com/${MANAGED_REPO}`,
					owner: { login: 'e2e-fixtures' },
					branches: { main: { sha: 'a'.repeat(40) } },
					releases: [
						{
							id: 599,
							tag_name: 'v2.0.0',
							commit_sha: 'b'.repeat(40),
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-22T00:00:00Z',
							html_url: `https://github.com/${MANAGED_REPO}/releases/tag/v2.0.0`,
							assets: [],
						},
					],
				},
			},
			raw_downloads: {},
		});
		const managedEditUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${MANAGED_SLUG}/${MANAGED_SLUG}.php`)}`;
		await page.goto(managedEditUrl, { waitUntil: 'domcontentloaded' });
		await page
			.locator('#ran-booster-deployment-policy')
			.selectOption('automatic');
		await page
			.getByRole('button', { name: 'Save plugin settings' })
			.click();

		await expect(snackbars).toHaveCount(1, { timeout: 15_000 });
		await expect(snackbars.first()).toContainText('Plugin saved.');
		await expect(snackbars.first()).not.toContainText('saved, but The');
		await expect(snackbars.first()).toContainText('View activity');
		await expect(
			page.locator(
				'[data-ran-booster-ui-notice][data-feedback-key="package_release_check"]'
			)
		).toHaveCount(0);
		await expect(page.locator('.ran-booster-feedback__item')).toHaveCount(
			0
		);
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'qualified-save-with-link-snackbar',
			media: 'reduced-motion',
		});

		// Case 2: Unverified save (provider lookup fails during save) + failing branch check
		// consolidates into strictly 1 amber Snackbar (never 2 amber toasts).
		wpEval(
			`
			global $wpdb;
			$table = ran_booster_table_name();
			$slug  = getenv( 'E2E_BRANCH_SLUG' );
			$file  = $slug . '/' . $slug . '.php';
			$wpdb->update(
				$table,
				array( 'branch' => 'missing-branch-j15' ),
				array( 'package' => $file )
			);
			`,
			{ E2E_BRANCH_SLUG: BRANCH_SLUG }
		);
		writeStubManifest({ repositories: {}, raw_downloads: {} });
		const branchEditUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${BRANCH_SLUG}/${BRANCH_SLUG}.php`)}`;
		await page.goto(branchEditUrl, { waitUntil: 'domcontentloaded' });
		await page
			.locator('#ran-booster-deployment-policy')
			.selectOption('disabled');
		await page
			.getByRole('button', { name: 'Save plugin settings' })
			.click();

		await expect(snackbars).toHaveCount(1, { timeout: 15_000 });
		await expect(snackbars.first()).toContainText('Plugin saved.');
		await expect(snackbars.first()).not.toContainText('saved, but The');
		await expect(
			page.locator(
				'[data-ran-booster-ui-notice][data-feedback-key="package_branch_check"]'
			)
		).toHaveCount(0);
		await expect(
			page.locator(
				'[data-ran-booster-ui-notice][data-feedback-key="package_edit_unverified"]'
			)
		).toHaveCount(0);
		await expect(page.locator('.ran-booster-feedback__item')).toHaveCount(
			0
		);

		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('N1: Failed Connect release POST (HTTP 503 and network abort) tears down dialog, announces uncertain outcome, focuses alert, and retries cleanly', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		await page
			.locator('[data-ran-booster-connect-select]')
			.selectOption(`${CONNECT_SLUG}/${CONNECT_SLUG}.php`);
		await page
			.locator('[name="ran_booster[repository]"]')
			.fill(CONNECT_REPO);
		await page.getByRole('button', { name: /Look up/i }).click();

		const releaseChoice = page.locator(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		await expect(releaseChoice).toBeEnabled({ timeout: 15_000 });
		await releaseChoice.click();

		const primaryInstallBtn = page.locator(
			'[data-ran-booster-install-submit="primary"]'
		);
		await expect(primaryInstallBtn).toHaveText(
			/Replace files and connect/i,
			{ timeout: 15_000 }
		);
		await expect(primaryInstallBtn).toBeEnabled({ timeout: 15_000 });

		let installAttempts = 0;
		const installHandler = async (route) => {
			const req = route.request();
			const postData = req.postData() || '';
			if (
				req.method() === 'POST' &&
				postData.includes('action=ran_booster_release_install')
			) {
				installAttempts += 1;
				if (installAttempts === 1) {
					await route.fulfill({
						status: 503,
						contentType: 'text/plain',
						body: 'Service Unavailable',
					});
					return;
				}
				if (installAttempts === 2) {
					await route.abort('failed');
					return;
				}
			}
			await route.continue();
		};
		await page.route('**/wp-admin/admin-post.php**', installHandler);

		const openAndConfirmConnect = async () => {
			await primaryInstallBtn.click();
			const dialog = page.getByRole('dialog');
			await expect(dialog).toBeVisible({ timeout: 15_000 });
			await dialog
				.locator('[data-ran-booster-connect-release-consent]')
				.first()
				.check();
			const confirmBtn = dialog.locator(
				'[data-ran-booster-connect-release-confirm]'
			);
			await expect(confirmBtn).toBeEnabled();
			await confirmBtn.click();
			return dialog;
		};

		const assertUncertainFailureState = async (dialog, label) => {
			await expect(dialog).toBeHidden({ timeout: 10_000 });
			await expect(page.locator('#wpwrap')).not.toHaveAttribute(
				'inert',
				/.*/
			);
			const alertNotice = page.locator(
				'[data-ran-booster-release-install-error][role="alert"]'
			);
			await expect(alertNotice).toBeVisible({ timeout: 10_000 });
			await expect(alertNotice).toContainText(/could not confirm/i);
			await expect(alertNotice).toContainText(
				/reload|installed packages/i
			);
			await expect(alertNotice).not.toContainText(
				/no files were changed/i
			);
			await expect(
				page.locator('[data-ran-booster-submit-busy-status]')
			).toHaveText('');
			await expect(page.locator('#a11y-speak-assertive')).toContainText(
				/could not confirm/i
			);
			await expect(primaryInstallBtn).toBeEnabled();
			await expect(primaryInstallBtn).toHaveText(
				/Replace files and connect/i
			);
			const focusState = await page.evaluate(() => {
				const doc = document.documentElement?.ownerDocument;
				const alert = doc?.querySelector(
					'[data-ran-booster-release-install-error][role="alert"]'
				);
				const active = doc?.activeElement || null;
				return {
					isBody: active === doc?.body,
					inAlert: Boolean(
						alert &&
						active &&
						(active === alert || alert.contains(active))
					),
				};
			});
			expect(
				focusState.isBody,
				`${label}: focus must not drop to document.body`
			).toBe(false);
			expect(
				focusState.inAlert,
				`${label}: focus must land on or inside the error alert`
			).toBe(true);
		};

		try {
			// Attempt 1: HTTP 503 Service Unavailable.
			const dialog503 = await openAndConfirmConnect();
			await assertUncertainFailureState(dialog503, 'Connect HTTP 503');
			await scanBoosterAccessibility(page, {
				journey: 'J15',
				state: 'connect-release-503-error',
				media: 'reduced-motion',
			});

			// Attempt 2: Dropped network connection (htmx:sendError).
			const dialogAbort = await openAndConfirmConnect();
			await assertUncertainFailureState(
				dialogAbort,
				'Connect network abort'
			);

			// Attempt 3: Retry succeeds cleanly.
			await openAndConfirmConnect();
			await expect(
				page.getByRole('heading', { name: CONNECT_NAME })
			).toBeVisible({ timeout: 20_000 });
			expect(installAttempts).toBe(3);
		} finally {
			await page.unroute('**/wp-admin/admin-post.php**', installHandler);
		}

		assertZeroBlockedOutbound();
		expect(
			errors.pageErrors,
			'No uncaught page errors during simulated Connect failure and retry'
		).toEqual([]);
		const unexpectedConsoleErrors = errors.consoleErrors.filter(
			(line) =>
				!/status of 503|Status Error Code 503|ERR_FAILED|Failed to load resource|htmx:(afterRequest|sendError),/i.test(
					line
				)
		);
		expect(
			unexpectedConsoleErrors,
			'No unexpected console errors beyond the simulated 503 and network abort'
		).toEqual([]);
	});
});
