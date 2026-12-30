/**
 * Golden Journey J02: Extensions Disclosure, Dialog & Geometry — PR Smoke Pilot (#1046).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Extensions & Settings).
 * - Desktop (1280x800) and mobile (390x844) geometry checks: zero horizontal
 *   overflow and title/icon/action non-overlap on Extensions cards scoped
 *   semantically by heading (no private data-* attributes).
 * - Required Install action vs Incompatible badge assertions on fixed-catalogue
 *   extension cards derived from Core's active API compatibility constants.
 * - Mounted disclosure keyboard interaction (Settings) and Details dialog
 *   keyboard dismissal + focus return on Extensions.
 * - forcedColors: 'active' + reducedMotion: 'reduce' rendering and scoped Axe scans.
 * - Strict javaScriptEnabled: false native fallback (@nojs-smoke / @nojs):
 *   Extensions :target details reveal, native <details> disclosure, and <noscript>.
 */

import path from 'node:path';
import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertInsideContainer,
	assertNoElementOverlap,
	assertNoHorizontalOverflow,
	assertNoscriptVisible,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertZeroBlockedOutbound,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
} from '../helpers/session.mjs';
import { REPO_ROOT } from '../helpers/wp-env.mjs';
import {
	loadListedExtensionCompatAllowlist,
	validateExtensionCardCompatibility,
} from '../unit/j02-extension-compat.mjs';

const EXPECTED_EXTENSION_NAMES = [
	'RAN Booster for Bitbucket Cloud',
	'RAN Booster Migrator for WP Pusher',
];
const COMPAT_ALLOWLIST_PATH = path.join(
	REPO_ROOT,
	'scripts/listed-extension-compat-allowlist.json'
);

function readExpectedExtensionCards() {
	const raw = wpEval(`
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$core_version = '';
		if ( defined( 'RAN_BOOSTER_VERSION' ) && is_string( constant( 'RAN_BOOSTER_VERSION' ) ) ) {
			$core_version = trim( constant( 'RAN_BOOSTER_VERSION' ) );
		} else {
			$booster_class = new ReflectionClass( RAN\\Booster::class );
			$booster_file  = $booster_class->getFileName();
			if ( is_string( $booster_file ) && '' !== $booster_file ) {
				$plugin_file = dirname( $booster_file, 2 ) . '/ran-booster.php';
				if ( is_readable( $plugin_file ) && function_exists( 'get_file_data' ) ) {
					$headers      = get_file_data( $plugin_file, array( 'version' => 'Version' ), 'plugin' );
					$core_version = is_string( $headers['version'] ?? null ) ? trim( $headers['version'] ) : '';
				}
			}
		}
		$installed = get_plugins();
		$cards     = array();
		foreach ( RAN\\Booster::extension_declarations( false ) as $declaration ) {
			$required_apis   = is_array( $declaration['required_apis'] ?? null ) ? $declaration['required_apis'] : array();
			$mismatched_apis = array();
			foreach ( $required_apis as $marker => $version ) {
				$live_value = defined( $marker ) ? constant( $marker ) : null;
				if ( ! is_int( $live_value ) || $live_value !== $version ) {
					$mismatched_apis[] = array(
						'apiConstant'     => (string) $marker,
						'requiredVersion' => $version,
						'coreVersion'     => is_int( $live_value ) && $live_value > 0 ? $live_value : null,
					);
				}
			}
			$compatible   = array() !== $required_apis && array() === $mismatched_apis;
			$is_installed = is_array( $installed ) && array_key_exists( $declaration['plugin'], $installed );
			$cards[]      = array(
				'id'                  => is_string( $declaration['id'] ?? null ) ? $declaration['id'] : '',
				'name'                => $declaration['title'] ?? $declaration['name'],
				'expectInstallButton' => $compatible && ! $is_installed,
				'requiredApisCount'   => count( $required_apis ),
				'mismatchedApis'      => $mismatched_apis,
			);
		}
		echo wp_json_encode(
			array(
				'coreVersion' => $core_version,
				'cards'       => $cards,
			)
		);
	`);
	const { coreVersion, cards } = JSON.parse(raw);
	expect(
		cards.map((card) => card.name),
		'Expected fixed extension catalogue to contain RAN Booster for Bitbucket Cloud and RAN Booster Migrator for WP Pusher.'
	).toEqual(EXPECTED_EXTENSION_NAMES);

	const allowlistIndex = loadListedExtensionCompatAllowlist(
		COMPAT_ALLOWLIST_PATH
	);
	const compatibility = validateExtensionCardCompatibility({
		coreVersion,
		cards,
		allowlistIndex,
	});
	expect(compatibility.ok, compatibility.message).toBe(true);
	return cards;
}

async function assertExtensionsCardGeometry(
	page,
	viewportLabel,
	extensionCards
) {
	await assertNoHorizontalOverflow(page, `J02 Extensions (${viewportLabel})`);

	for (const { name: extensionName, expectInstallButton } of extensionCards) {
		const heading = page.getByRole('heading', {
			name: extensionName,
			level: 3,
		});
		await expect(heading).toBeVisible();

		// Scope the full card (top + footer) via semantic descendants without private attributes.
		const card = heading
			.locator('xpath=ancestor::div[.//ul and .//p and .//img][1]')
			.locator('..');
		await expect(card).toBeVisible();

		const icon = card.locator('img').first();
		const moreDetailsLink = card
			.getByRole('link', {
				name: `More details about ${extensionName}`,
			})
			.last();

		await expect(icon).toBeVisible();
		await expect(moreDetailsLink).toBeVisible();

		await assertInsideContainer(
			heading,
			card,
			`${extensionName} title (${viewportLabel})`
		);
		await assertInsideContainer(
			moreDetailsLink,
			card,
			`${extensionName} details link (${viewportLabel})`
		);
		await assertNoElementOverlap(
			heading,
			icon,
			`${extensionName} title vs icon (${viewportLabel})`
		);
		await assertNoElementOverlap(
			heading,
			moreDetailsLink,
			`${extensionName} title vs More details link (${viewportLabel})`
		);
		await assertNoElementOverlap(
			icon,
			moreDetailsLink,
			`${extensionName} icon vs More details link (${viewportLabel})`
		);

		if (expectInstallButton) {
			const installButton = card.getByRole('button', {
				name: `Install ${extensionName}`,
			});
			await expect(installButton).toBeVisible();
			await assertInsideContainer(
				installButton,
				card,
				`${extensionName} install button (${viewportLabel})`
			);
			await assertNoElementOverlap(
				heading,
				installButton,
				`${extensionName} title vs Install button (${viewportLabel})`
			);
			await assertNoElementOverlap(
				icon,
				installButton,
				`${extensionName} icon vs Install button (${viewportLabel})`
			);
			await assertNoElementOverlap(
				installButton,
				moreDetailsLink,
				`${extensionName} Install button vs More details link (${viewportLabel})`
			);
		} else {
			const incompatibleBadge = card
				.locator('[data-ran-booster-badge-intent="high"]')
				.filter({ hasText: /^Incompatible$/ });
			await expect(incompatibleBadge).toHaveCount(1);
			await expect(incompatibleBadge).toBeVisible();
			await expect(
				card.getByText(/requires a different version of Booster/i)
			).toHaveCount(0);
		}
	}
}

test.describe('J02: Extensions Disclosure, Dialog & Geometry', () => {
	test.beforeEach(() => {
		resetE2eLogs();
	});

	test('verifies desktop/mobile geometry, mounted disclosures, Details dialog keyboard, and forced-colors @smoke', async ({
		page,
	}) => {
		const extensionCards = readExpectedExtensionCards();
		const errors = trackBrowserErrors(page);
		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Extensions');

		await expect(
			page.getByRole('heading', { name: 'Extensions', level: 2 })
		).toBeVisible();

		// Desktop (1280x800) geometry + Axe scan.
		await page.setViewportSize(VIEWPORTS.desktop);
		await assertExtensionsCardGeometry(
			page,
			'desktop-1280x800',
			extensionCards
		);
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-desktop',
			media: 'default',
		});

		// Mobile (390x844) geometry + Axe scan.
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertExtensionsCardGeometry(
			page,
			'mobile-390x844',
			extensionCards
		);
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-mobile',
			media: 'default',
		});

		// Return to desktop to verify Details dialog keyboard contract + focus return.
		await page.setViewportSize(VIEWPORTS.desktop);
		const detailsTrigger = page
			.getByRole('link', {
				name: 'More details about RAN Booster for Bitbucket Cloud',
			})
			.last();
		await detailsTrigger.focus();
		await page.keyboard.press('Enter');

		const dialog = page.getByRole('dialog');
		await expect(dialog).toBeVisible();
		await expect(
			dialog.getByRole('heading', {
				name: 'RAN Booster for Bitbucket Cloud',
			})
		).toBeVisible();
		const bitbucketCard = extensionCards.find(
			(card) => card.id === 'ran-booster-bitbucket'
		);
		if (bitbucketCard?.mismatchedApis?.length) {
			await expect(
				dialog.getByText(/requires a different version of Booster/i)
			).toBeVisible();
		}
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-details-dialog',
			media: 'default',
		});

		// Single-Escape dismissal contract: only allow 2nd Escape on the known
		// pre-#1743 1.0.0-beta.53 base (and never when RAN_E2E_STRICT_SINGLE_ESCAPE=1).
		const isKnownPre1743Base =
			process.env.RAN_E2E_STRICT_SINGLE_ESCAPE !== '1' &&
			(await page
				.getByText('Booster 1.0.0-beta.53')
				.first()
				.isVisible()
				.catch(() => false));

		await page.keyboard.press('Escape');
		if (isKnownPre1743Base) {
			const closedOnFirstEscape = await dialog
				.waitFor({ state: 'hidden', timeout: 1000 })
				.then(() => true)
				.catch(() => false);
			if (!closedOnFirstEscape) {
				process.stdout.write(
					'[ran-e2e][J02] Observed pre-#1743 2x-Escape on 1.0.0-beta.53 baseline.\n'
				);
				await page.keyboard.press('Escape');
			}
		}
		await expect(dialog).toBeHidden();
		await expect(detailsTrigger).toBeFocused();

		// Verify forced-colors + reduced-motion rendering on Extensions.
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await assertExtensionsCardGeometry(
			page,
			'forced-colors-desktop',
			extensionCards
		);
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-forced-colors',
			media: 'forced-colors+reduced-motion',
		});

		// Verify mounted disclosure keyboard toggle on Settings via human click-path.
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await navigateToBoosterSection(page, 'Settings');
		await expect(
			page
				.getByRole('heading', { name: /General preferences|Settings/i })
				.first()
		).toBeVisible();

		const disclosureTrigger = page
			.getByRole('button', { name: 'Configuration constants' })
			.first();
		await expect(disclosureTrigger).toBeVisible();
		await disclosureTrigger.focus();
		await page.keyboard.press('Enter');
		await expect(
			page.getByText('RAN_BOOSTER_HIDE_GITHUB_UI').first()
		).toBeVisible();
		await assertNoHorizontalOverflow(
			page,
			'J02 Settings disclosure desktop'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'settings-mounted-disclosure-open',
			media: 'default',
		});

		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(
			page,
			'J02 Settings disclosure mobile'
		);

		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('preserves native Extensions :target details, geometry, and <details> disclosure without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const extensionCards = readExpectedExtensionCards();
		const errors = trackBrowserErrors(page);
		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Extensions');

		await expect(
			page.getByRole('heading', { name: 'Extensions', level: 2 })
		).toBeVisible();

		await page.setViewportSize(VIEWPORTS.desktop);
		await assertExtensionsCardGeometry(
			page,
			'nojs-desktop-1280x800',
			extensionCards
		);

		await page.setViewportSize(VIEWPORTS.mobile);
		await assertExtensionsCardGeometry(
			page,
			'nojs-mobile-390x844',
			extensionCards
		);

		// Native :target anchor reveals the server-rendered details section in place.
		await page.setViewportSize(VIEWPORTS.desktop);
		const detailsLink = page
			.getByRole('link', {
				name: 'More details about RAN Booster for Bitbucket Cloud',
			})
			.last();
		await detailsLink.click();
		await expect(page).toHaveURL(
			/#ran-booster-extension-details-ran-booster-bitbucket$/
		);
		await expect(
			page.getByRole('heading', { name: 'Requirements' }).first()
		).toBeVisible();
		const bitbucketCard = extensionCards.find(
			(card) => card.id === 'ran-booster-bitbucket'
		);
		if (bitbucketCard?.mismatchedApis?.length) {
			await expect(
				page
					.locator(
						'#ran-booster-extension-details-ran-booster-bitbucket'
					)
					.getByText(/requires a different version of Booster/i)
			).toBeVisible();
		}

		// Verify native <details> disclosure and <noscript> notice on Settings without JS.
		await navigateToBoosterSection(page, 'Settings');
		await expect(
			page.getByRole('heading', { name: 'Settings', level: 2 })
		).toBeVisible();
		await assertNoscriptVisible(page, 'JavaScript is unavailable');

		const nativeSummary = page
			.locator('summary', { hasText: 'Configuration constants' })
			.first();
		await expect(nativeSummary).toBeVisible();
		await nativeSummary.click();
		await expect(
			page.getByText('RAN_BOOSTER_HIDE_GITHUB_UI').first()
		).toBeVisible();

		await assertNoHorizontalOverflow(page, 'J02 no-JS Settings desktop');
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J02 no-JS Settings mobile');

		// @axe-core/playwright injects scripts into the page context and runs in JS-enabled projects.
		assertZeroBlockedOutbound();
		errors.assertClean();
	});
});
