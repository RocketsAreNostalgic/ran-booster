/**
 * Golden Journey J04: General Settings & Secure Storage — PR Smoke (#1046).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Settings).
 * - General Settings enhanced @wordpress/ui switch renders as a single switch
 *   in the accessibility tree (zero double-switch regression), exposes both
 *   its compact visual track and >= 24x24 CSS px ::before interactive hit
 *   target, toggles via keyboard (Space), persists across reload, and matches
 *   durable WP-CLI readback.
 * - Numeric settings client-side validation error state + scoped Axe scan.
 * - Secure Storage status card live automatic provisioning under php -S
 *   (strictly gated to a fresh harness-owned self-bootstrapped site with zero
 *   pre-existing credential storage/keys), orphaned-key storage-reset
 *   validation path (invalid phrase -> aria-invalid + focus + error message ->
 *   clears on edit -> exact RESET STORAGE phrase completes reset) without
 *   ever printing or journaling secrets or raw paths.
 * - forcedColors: 'active' + reducedMotion: 'reduce', desktop & mobile zero
 *   horizontal overflow, zero console/page/PHP errors, zero blocked outbound
 *   WordPress HTTP API calls intercepted by the MU stub.
 * - Strict javaScriptEnabled: false PRG write (@nojs-smoke @nojs) toggling and
 *   saving a General Settings switch via native Save setting button (snapshots
 *   and restores only the general preference option; never mutates keys or
 *   storage directories).
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertNoElementOverlap,
	assertNoHorizontalOverflow,
	assertNoscriptVisible,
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
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const RESET_PHRASE = 'RESET STORAGE';

function snapshotGeneralSettingsPreference() {
	return JSON.parse(
		wpEval(`
			$sentinel = '__ran_e2e_option_absent__';
			$prior    = get_option( 'ran_booster_general_settings', $sentinel );
			$exists   = $prior !== $sentinel;
			echo wp_json_encode( array(
				'exists'           => $exists,
				'isArray'          => $exists && is_array( $prior ),
				'serializedBase64' => $exists ? base64_encode( serialize( $prior ) ) : null,
				'locked'           => defined( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ),
			) );
		`)
	);
}

function setDeploymentFailureEmailsPreference(enabled) {
	wpEval(
		`
		$enabled  = '1' === (string) getenv( 'E2E_J04_EMAILS_ENABLED' );
		$sentinel = '__ran_e2e_option_absent__';
		$current  = get_option( 'ran_booster_general_settings', $sentinel );
		if ( $current === $sentinel ) {
			if ( ! $enabled ) {
				update_option( 'ran_booster_general_settings', array( 'deployment_failure_emails' => false ), false );
			}
			return;
		}
		if ( ! is_array( $current ) ) {
			throw new RuntimeException( 'Refusing to mutate non-array ran_booster_general_settings option.' );
		}
		if ( $enabled ) {
			if ( array_key_exists( 'deployment_failure_emails', $current ) ) {
				unset( $current['deployment_failure_emails'] );
				update_option( 'ran_booster_general_settings', $current, false );
			}
		} else {
			$current['deployment_failure_emails'] = false;
			update_option( 'ran_booster_general_settings', $current, false );
		}
		`,
		{
			E2E_J04_EMAILS_ENABLED: enabled ? '1' : '0',
		}
	);
}

function restoreGeneralSettingsPreference(snapshot) {
	wpEval(
		`
		$exists = '1' === (string) getenv( 'E2E_J04_PRIOR_EXISTS' );
		if ( $exists ) {
			$encoded = (string) getenv( 'E2E_J04_PRIOR_SERIALIZED_B64' );
			$raw     = base64_decode( $encoded, true );
			if ( false === $raw ) {
				throw new RuntimeException( 'Failed to decode snapshotted ran_booster_general_settings payload.' );
			}
			$value = unserialize( $raw, array( 'allowed_classes' => false ) );
			if ( false === $value && 'b:0;' !== $raw ) {
				throw new RuntimeException( 'Failed to unserialize snapshotted ran_booster_general_settings payload.' );
			}
			update_option( 'ran_booster_general_settings', $value, false );
		} else {
			delete_option( 'ran_booster_general_settings' );
		}
		`,
		{
			E2E_J04_PRIOR_EXISTS: snapshot?.exists ? '1' : '0',
			E2E_J04_PRIOR_SERIALIZED_B64: snapshot?.serializedBase64 || '',
		}
	);
}

function prepareCleanHarnessStorage(runtime) {
	if (!isHarnessOwnedSite(runtime)) {
		throw new Error(
			'Refusing destructive Secure Storage mutation outside a fresh harness-owned self-bootstrapped site.'
		);
	}

	const preState = JSON.parse(
		wpEval(
			`
			$site_root    = realpath( ABSPATH );
			$scratch_root = realpath( (string) getenv( 'E2E_J04_SCRATCH_DIR' ) );
			$marker       = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
			if ( false === $site_root || false === $scratch_root
				|| ! str_starts_with( $site_root, $scratch_root . DIRECTORY_SEPARATOR )
				|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
				|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup outside a verified harness-owned site.' );
			}
			if ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup: encrypted secrets path constant is already configured.' );
			}
			if ( false !== get_option( 'ran_booster_secrets_key_v1', false )
				|| null !== ( new RAN\\Secrets\\SiteKeyStore() )->load( false ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup: pre-existing encryption key detected.' );
			}
			$base = dirname( $site_root ) . '/.ran-booster';
			$base_existed = is_dir( $base ) && ! is_link( $base );
			$pre_entries  = array();
			if ( $base_existed ) {
				foreach ( scandir( $base ) ?: array() as $entry ) {
					if ( '.' !== $entry && '..' !== $entry ) {
						$pre_entries[] = $entry;
					}
				}
			}
			echo wp_json_encode( array(
				'baseExisted'        => $base_existed,
				'preExistingEntries' => $pre_entries,
			) );
			`,
			{ E2E_J04_SCRATCH_DIR: runtime.scratchDir }
		)
	);

	const wpConfigPath = path.join(runtime.wpPath, 'wp-config.php');
	const wpConfigBackup = path.join(
		runtime.scratchDir,
		'j04-wp-config.backup.php'
	);
	fs.copyFileSync(wpConfigPath, wpConfigBackup);

	return {
		wpConfigPath,
		wpConfigBackup,
		scratchDir: runtime.scratchDir,
		baseExisted: Boolean(preState.baseExisted),
		preExistingEntries: Array.isArray(preState.preExistingEntries)
			? preState.preExistingEntries
			: [],
	};
}

function restoreHarnessStorage(snapshot) {
	if (!snapshot) {
		return;
	}

	// Remove ONLY a storage leaf proven to have been created during J04 inside this run's owned scratchDir.
	wpEval(
		`
		$site_root    = realpath( ABSPATH );
		$scratch_root = realpath( (string) getenv( 'E2E_J04_SCRATCH_DIR' ) );
		$marker       = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
		if ( false === $site_root || false === $scratch_root
			|| ! str_starts_with( $site_root, $scratch_root . DIRECTORY_SEPARATOR )
			|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
			|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
			throw new RuntimeException( 'Refusing to clean Secure Storage state outside a verified harness-owned site.' );
		}
		delete_option( 'ran_booster_secrets_key_v1' );
		$pre_entries  = json_decode( (string) getenv( 'E2E_J04_PRE_ENTRIES' ), true );
		$pre_entries  = is_array( $pre_entries ) ? $pre_entries : array();
		$base_existed = '1' === (string) getenv( 'E2E_J04_BASE_EXISTED' );
		$configured   = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
			? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
			: '';
		if ( is_string( $configured ) && '' !== $configured ) {
			$leaf      = dirname( $configured );
			$leaf_name = basename( $leaf );
			$base      = dirname( $leaf );
			$parent    = dirname( $site_root );
			$real_leaf = realpath( $leaf );
			if ( false !== $real_leaf && '.ran-booster' === basename( $base )
				&& $base === $parent . '/.ran-booster'
				&& str_starts_with( $real_leaf, $base . DIRECTORY_SEPARATOR )
				&& str_starts_with( $real_leaf, $scratch_root . DIRECTORY_SEPARATOR )
				&& ! is_link( $leaf )
				&& ! in_array( $leaf_name, $pre_entries, true ) ) {
				foreach ( glob( $real_leaf . '/{,.}[!.,!..]*', GLOB_BRACE ) ?: array() as $entry ) {
					if ( is_file( $entry ) || is_link( $entry ) ) {
						unlink( $entry );
					}
				}
				rmdir( $real_leaf );
				if ( ! $base_existed && is_dir( $base ) && ! is_link( $base ) ) {
					$remaining = array_diff( scandir( $base ) ?: array(), array( '.', '..' ) );
					if ( array() === $remaining ) {
						rmdir( $base );
					}
				}
			}
		}
		`,
		{
			E2E_J04_SCRATCH_DIR: snapshot.scratchDir,
			E2E_J04_BASE_EXISTED: snapshot.baseExisted ? '1' : '0',
			E2E_J04_PRE_ENTRIES: JSON.stringify(snapshot.preExistingEntries),
		}
	);

	if (fs.existsSync(snapshot.wpConfigBackup)) {
		fs.copyFileSync(snapshot.wpConfigBackup, snapshot.wpConfigPath);
		fs.rmSync(snapshot.wpConfigBackup, { force: true });
	}
}

test.describe('J04: General Settings & Secure Storage', () => {
	let prefSnapshot = null;
	let storageSnapshot = null;

	test.beforeEach(() => {
		prefSnapshot = null;
		storageSnapshot = null;
	});

	test.afterEach(() => {
		try {
			if (storageSnapshot) {
				restoreHarnessStorage(storageSnapshot);
			}
		} finally {
			storageSnapshot = null;
			if (prefSnapshot) {
				restoreGeneralSettingsPreference(prefSnapshot);
				prefSnapshot = null;
			}
		}
	});

	test('verifies single @wordpress/ui switch keyboard persistence, numeric validation, and Secure Storage reset validation @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J04 Secure Storage provisioning and reset requires a fresh harness-owned self-bootstrapped site; refusing to mutate credential storage on an existing site.'
		);
		const priorPrefs = snapshotGeneralSettingsPreference();
		test.skip(
			priorPrefs.locked,
			'Deployment failure email notifications preference is locked by RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS.'
		);
		if (priorPrefs.exists && !priorPrefs.isArray) {
			throw new Error(
				'Expected array or absent ran_booster_general_settings option on harness-owned site.'
			);
		}
		resetE2eLogs();
		storageSnapshot = prepareCleanHarnessStorage(runtime);
		prefSnapshot = priorPrefs;
		setDeploymentFailureEmailsPreference(true);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		// Enter Settings via human click-path (WP admin sidebar -> Booster -> Settings).
		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Settings');

		await expect(
			page.getByRole('heading', { name: 'Settings', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'General preferences', level: 3 })
		).toBeVisible();
		await expect(
			page.getByRole('heading', {
				name: 'Secure credential storage',
				level: 3,
			})
		).toBeVisible();

		await assertNoHorizontalOverflow(page, 'J04 Settings desktop initial');
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'settings-initial',
			media: 'default',
		});

		// Verify zero double-switch regression: exactly 1 exposed switch per preference scope.
		const allSwitches = page.getByRole('switch');
		await expect(allSwitches).toHaveCount(6);

		const advisoriesSwitch = page.getByRole('switch', {
			name: 'Check for RAN Booster security advisories',
		});
		await expect(advisoriesSwitch).toHaveCount(1);
		await expect(advisoriesSwitch).toBeVisible();
		await expect(advisoriesSwitch).toHaveAttribute('aria-checked', 'true');

		const mutableReleasesSwitch = page.getByRole('switch', {
			name: 'Allow automatic updates from mutable releases',
		});
		await expect(mutableReleasesSwitch).toHaveCount(1);
		await expect(mutableReleasesSwitch).toBeVisible();
		await expect(mutableReleasesSwitch).toHaveAttribute(
			'aria-checked',
			'false'
		);

		const emailSwitch = page.getByRole('switch', {
			name: 'Deployment failure email notifications',
		});
		await expect(emailSwitch).toHaveCount(1);
		await expect(emailSwitch).toBeVisible();
		// @wordpress/ui renders a compact visual switch track (>= 24x14 CSS px)
		// whose ::before pseudo-element expands the interactive hit area to >= 24x24 CSS px.
		await expect(async () => {
			const switchMetrics = await emailSwitch.evaluate((node) => {
				const rect = node.getBoundingClientRect();
				const hitStyle = window.getComputedStyle(node, '::before');
				const hitWidth =
					Number.parseFloat(hitStyle.width) || rect.width;
				const hitHeight =
					Number.parseFloat(hitStyle.height) || rect.height;
				return {
					trackWidth: rect.width,
					trackHeight: rect.height,
					hitWidth,
					hitHeight,
				};
			});
			expect(switchMetrics.trackWidth).toBeGreaterThanOrEqual(24);
			expect(switchMetrics.trackHeight).toBeGreaterThanOrEqual(14);
			expect(switchMetrics.hitWidth).toBeGreaterThanOrEqual(24);
			expect(switchMetrics.hitHeight).toBeGreaterThanOrEqual(24);
		}).toPass();
		await expect(emailSwitch).toHaveAttribute('aria-checked', 'true');

		const notificationsGroup = page.getByRole('group', {
			name: 'Notifications',
		});
		const notificationsStatus = notificationsGroup
			.getByRole('status')
			.first();
		await expect(notificationsStatus).toHaveText('On');
		await assertNoElementOverlap(
			emailSwitch,
			notificationsStatus,
			'Deployment failure email switch vs status badge'
		);

		// Toggle via keyboard (Space) and verify HTMX save persists across full reload.
		await emailSwitch.focus();
		await page.keyboard.press('Space');
		await expect(emailSwitch).toHaveAttribute('aria-checked', 'false', {
			timeout: 15_000,
		});
		await expect(notificationsStatus).toHaveText('Off');

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(allSwitches).toHaveCount(6);
		await expect(emailSwitch).toHaveCount(1);
		await expect(emailSwitch).toHaveAttribute('aria-checked', 'false');
		await expect(notificationsStatus).toHaveText('Off');

		// 1 durable WP-CLI readback confirming saved General Settings preference.
		const savedEmailsFlag = wpEval(
			'echo ( new RAN\\Settings\\GeneralPreferenceStore() )->deployment_failure_emails( true ) ? "true" : "false";'
		);
		expect(savedEmailsFlag).toBe('false');

		// Toggle back ON via keyboard (Space) so preference returns to default.
		await emailSwitch.focus();
		await page.keyboard.press('Space');
		await expect(emailSwitch).toHaveAttribute('aria-checked', 'true', {
			timeout: 15_000,
		});
		await expect(notificationsStatus).toHaveText('On');

		// Exercise numeric settings validation error state and scoped Axe scan.
		const maxRecordsInput = page.getByLabel('Maximum records');
		await expect(maxRecordsInput).toBeVisible();
		await maxRecordsInput.fill('50');
		await page
			.getByRole('button', { name: 'Save changes', exact: true })
			.click();
		await expect(maxRecordsInput).toHaveAttribute('aria-invalid', 'true');
		await expect(
			page.getByText('Enter a whole number from 200 to 100,000.').first()
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'settings-numeric-validation-error',
			media: 'default',
		});

		// Restore valid default numeric value so form returns to a clean state.
		await maxRecordsInput.fill('2000');
		await expect(maxRecordsInput).not.toHaveAttribute(
			'aria-invalid',
			'true'
		);

		// Verify Secure Storage status card -> live automatic setup under php -S.
		const setupButton = page.getByRole('button', {
			name: 'Set up default storage',
			exact: true,
		});
		await expect(setupButton).toBeVisible();
		await setupButton.click();

		// Confirm wp-config.php constant is picked up on the post-setup request.
		const pathConfiguredText = page.getByText('Path configured').first();
		if (!(await pathConfiguredText.isVisible().catch(() => false))) {
			await page.reload({ waitUntil: 'domcontentloaded' });
		}
		await expect(pathConfiguredText).toBeVisible({ timeout: 15_000 });
		await expect(page.getByText('Booster default').first()).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'storage-path-configured',
			media: 'default',
		});

		// Seed an orphaned database key (no sidecar file) without ever printing secrets or paths.
		wpEval('( new RAN\\Secrets\\SiteKeyStore() )->load_or_create();');
		await page.reload({ waitUntil: 'domcontentloaded' });

		await expect(
			page.getByText('Storage needs attention').first()
		).toBeVisible();
		await expect(
			page.getByRole('heading', {
				name: 'Start over with empty credential storage',
			})
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'storage-reset-available',
			media: 'default',
		});

		// Exercise storage-reset validation path: wrong phrase -> aria-invalid + focus + message.
		const resetInput = page.getByLabel(
			`Type ${RESET_PHRASE} to confirm (required)`
		);
		const resetButton = page.getByRole('button', {
			name: 'Reset credential storage',
			exact: true,
		});
		await expect(resetInput).toBeVisible();
		await resetInput.fill('reset storage');
		await resetButton.click();

		await expect(resetInput).toHaveAttribute('aria-invalid', 'true');
		await expect(resetInput).toBeFocused();
		await expect(
			page
				.getByText(
					`Type ${RESET_PHRASE} exactly to confirm resetting credential storage.`
				)
				.first()
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'storage-reset-validation-error',
			media: 'default',
		});

		// Editing the input clears the inline validation error.
		await resetInput.fill('RESET');
		await expect(resetInput).not.toHaveAttribute('aria-invalid', 'true');

		// Submitting the exact confirmation phrase completes the reset cleanly.
		await resetInput.fill(RESET_PHRASE);
		await resetButton.click();

		await expect(page.getByText('Path configured').first()).toBeVisible({
			timeout: 15_000,
		});
		await expect(
			page.getByRole('heading', {
				name: 'Start over with empty credential storage',
			})
		).toHaveCount(0);

		// Durable boolean readback verifying orphaned key was cleared without printing key material.
		const keyAbsentAfterReset = wpEval(
			'echo null === ( new RAN\\Secrets\\SiteKeyStore() )->load( false ) ? "absent" : "present";'
		);
		expect(keyAbsentAfterReset).toBe('absent');

		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'storage-post-reset',
			media: 'default',
		});

		// Verify forced-colors + reduced-motion rendering and mobile layout containment.
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await assertNoHorizontalOverflow(page, 'J04 Settings forced-colors');
		await scanBoosterAccessibility(page, {
			journey: 'J04',
			state: 'settings-forced-colors',
			media: 'forced-colors+reduced-motion',
		});

		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J04 Settings mobile');

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});

	test('saves a General Settings switch via native PRG form without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const priorPrefs = snapshotGeneralSettingsPreference();
		test.skip(
			priorPrefs.locked,
			'Deployment failure email notifications preference is locked by RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS.'
		);
		test.skip(
			priorPrefs.exists && !priorPrefs.isArray,
			'Refusing to mutate malformed non-array ran_booster_general_settings option.'
		);
		resetE2eLogs();
		prefSnapshot = priorPrefs;
		setDeploymentFailureEmailsPreference(true);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Settings');

		await expect(
			page.getByRole('heading', { name: 'Settings', level: 2 })
		).toBeVisible();
		await assertNoscriptVisible(page, 'JavaScript is unavailable');

		const emailSwitch = page.getByRole('switch', {
			name: 'Deployment failure email notifications',
		});
		await expect(emailSwitch).toHaveCount(1);
		await expect(emailSwitch).toBeChecked();

		await emailSwitch.uncheck();
		await emailSwitch
			.locator('xpath=ancestor::form[1]')
			.getByRole('button', { name: 'Save setting', exact: true })
			.click();

		await expect(emailSwitch).not.toBeChecked();
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(emailSwitch).not.toBeChecked();

		const savedFlag = wpEval(
			'echo ( new RAN\\Settings\\GeneralPreferenceStore() )->deployment_failure_emails( true ) ? "true" : "false";'
		);
		expect(savedFlag).toBe('false');

		await assertNoHorizontalOverflow(page, 'J04 no-JS Settings desktop');
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J04 no-JS Settings mobile');

		// Verify JS-only icon buttons stay hidden under .no-js (Download JSON report & Copy JSON report).
		await page.setViewportSize(VIEWPORTS.desktop);
		await navigateToBoosterSection(page, 'Troubleshooting');
		await page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Diagnostic report', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Diagnostic report', level: 3 })
		).toBeVisible();
		for (const selector of [
			'button[data-support-report-download].hide-if-no-js',
			'button[data-copy-value-button].hide-if-no-js',
		]) {
			const button = page.locator(selector);
			await expect(button).toHaveCount(1);
			await expect(button).toBeHidden();
			await expect
				.poll(() =>
					button.evaluate((el) => window.getComputedStyle(el).display)
				)
				.toBe('none');
		}

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
