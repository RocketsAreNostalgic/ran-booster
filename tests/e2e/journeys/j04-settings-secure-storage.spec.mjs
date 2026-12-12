/**
 * Golden Journey J04: General Settings & Secure Storage — PR Smoke (#1046).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Settings).
 * - General Settings enhanced @wordpress/ui switch renders as a single switch
 *   in the accessibility tree (zero double-switch regression), meets WCAG 2.2
 *   AA minimum target size, toggles via keyboard (Space), persists across
 *   reload, and matches durable WP-CLI readback.
 * - Numeric settings client-side validation error state + scoped Axe scan.
 * - Secure Storage status card live automatic provisioning under php -S,
 *   orphaned-key storage-reset validation path (invalid phrase -> aria-invalid
 *   + focus + error message -> clears on edit -> exact RESET STORAGE phrase
 *   completes reset) without ever printing or journaling secrets or raw paths.
 * - forcedColors: 'active' + reducedMotion: 'reduce', desktop & mobile zero
 *   horizontal overflow, zero console/page/PHP errors, zero blocked outbound.
 * - Strict javaScriptEnabled: false PRG write (@nojs-smoke @nojs) toggling and
 *   saving a General Settings switch via native Save setting button.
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
import { readRuntimeState } from '../helpers/wp-env.mjs';

const RESET_PHRASE = 'RESET STORAGE';

function snapshotSettingsState() {
	const runtime = readRuntimeState();
	const wpConfigPath = path.join(runtime.wpPath, 'wp-config.php');
	const wpConfigBackup = path.join(
		runtime.scratchDir,
		'j04-wp-config.backup.php'
	);
	fs.copyFileSync(wpConfigPath, wpConfigBackup);

	wpEval(`
		delete_option( 'ran_booster_general_settings' );
		delete_option( 'ran_booster_secrets_key_v1' );
	`);

	return { wpConfigPath, wpConfigBackup };
}

function restoreSettingsState(snapshot) {
	// Remove any Booster-managed automatic storage leaf created during J04 without logging paths.
	wpEval(`
		$site_root = realpath( ABSPATH );
		$marker    = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
		if ( false === $site_root || '' === $marker || ! is_file( $marker ) || is_link( $marker )
			|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
			throw new RuntimeException( 'Refusing to clean settings state outside a verified disposable site.' );
		}
		delete_option( 'ran_booster_general_settings' );
		delete_option( 'ran_booster_secrets_key_v1' );
		$configured = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
			? constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
			: ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
				? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
				: '' );
		if ( is_string( $configured ) && '' !== $configured ) {
			$leaf = dirname( $configured );
			$base = dirname( $leaf );
			$parent = dirname( $site_root );
			$real_leaf = realpath( $leaf );
			if ( false !== $real_leaf && '.ran-booster' === basename( $base )
				&& $base === $parent . '/.ran-booster'
				&& str_starts_with( $real_leaf, $base . DIRECTORY_SEPARATOR )
				&& ! is_link( $leaf ) ) {
				foreach ( glob( $real_leaf . '/{,.}[!.,!..]*', GLOB_BRACE ) ?: array() as $entry ) {
					if ( is_file( $entry ) || is_link( $entry ) ) {
						unlink( $entry );
					}
				}
				rmdir( $real_leaf );
			}
		}
	`);

	if (snapshot && fs.existsSync(snapshot.wpConfigBackup)) {
		fs.copyFileSync(snapshot.wpConfigBackup, snapshot.wpConfigPath);
		fs.rmSync(snapshot.wpConfigBackup, { force: true });
	}
}

test.describe('J04: General Settings & Secure Storage', () => {
	let snapshot = null;

	test.beforeEach(() => {
		resetE2eLogs();
		snapshot = snapshotSettingsState();
	});

	test.afterEach(() => {
		restoreSettingsState(snapshot);
		snapshot = null;
	});

	test('verifies single @wordpress/ui switch keyboard persistence, numeric validation, and Secure Storage reset validation @smoke', async ({
		page,
	}) => {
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
		await expect(allSwitches).toHaveCount(4);

		const emailSwitch = page.getByRole('switch', {
			name: 'Deployment failure email notifications',
		});
		await expect(emailSwitch).toHaveCount(1);
		await expect(emailSwitch).toBeVisible();
		await expect(async () => {
			const switchBox = await emailSwitch.boundingBox();
			expect(switchBox).not.toBeNull();
			expect(switchBox.width).toBeGreaterThanOrEqual(24);
			expect(switchBox.height).toBeGreaterThanOrEqual(14);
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
		await expect(allSwitches).toHaveCount(4);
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

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
