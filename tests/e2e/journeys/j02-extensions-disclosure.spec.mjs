/**
 * Golden Journey J02: Extensions Disclosure, Dialog & Geometry — PR Smoke Pilot (#1046).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Extensions & Settings).
 * - Desktop (1280x800) and mobile (390x844) geometry checks: zero horizontal
 *   overflow and title/icon/action non-overlap on Extensions cards.
 * - Mounted disclosure keyboard interaction (Settings) and Details dialog
 *   keyboard dismissal + focus return on Extensions.
 * - forcedColors: 'active' + reducedMotion: 'reduce' rendering and scoped Axe scans.
 * - Strict javaScriptEnabled: false native fallback (@nojs-smoke / @nojs):
 *   Extensions :target details reveal, native <details> disclosure, and <noscript>.
 */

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
} from '../helpers/session.mjs';

async function assertExtensionsCardGeometry(page, viewportLabel) {
	await assertNoHorizontalOverflow(page, `J02 Extensions (${viewportLabel})`);

	for (const extensionName of ['Bitbucket Cloud', 'WP Pusher Migrator']) {
		const heading = page.getByRole('heading', {
			name: extensionName,
			level: 3,
		});
		await expect(heading).toBeVisible();

		const card = heading.locator('xpath=ancestor::*[@data-extension][1]');
		await expect(card).toBeVisible();

		const icon = card.locator('img').first();
		const moreDetailsLink = card
			.getByRole('link', {
				name: `More details about ${extensionName}`,
			})
			.last();
		const installButton = card.getByRole('button', {
			name: `Install ${extensionName}`,
		});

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
			icon,
			moreDetailsLink,
			`${extensionName} icon vs More details link (${viewportLabel})`
		);

		if ((await installButton.count()) > 0) {
			await expect(installButton).toBeVisible();
			await assertInsideContainer(
				installButton,
				card,
				`${extensionName} install button (${viewportLabel})`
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
		const errors = trackBrowserErrors(page);
		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Extensions');

		await expect(
			page.getByRole('heading', { name: 'Extensions', level: 2 })
		).toBeVisible();

		// Desktop (1280x800) geometry + Axe scan.
		await page.setViewportSize(VIEWPORTS.desktop);
		await assertExtensionsCardGeometry(page, 'desktop-1280x800');
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-desktop',
			media: 'default',
		});

		// Mobile (390x844) geometry + Axe scan.
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertExtensionsCardGeometry(page, 'mobile-390x844');
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-mobile',
			media: 'default',
		});

		// Return to desktop to verify Details dialog keyboard contract + focus return.
		await page.setViewportSize(VIEWPORTS.desktop);
		const detailsTrigger = page
			.getByRole('link', { name: 'More details about Bitbucket Cloud' })
			.last();
		await detailsTrigger.focus();
		await page.keyboard.press('Enter');

		const dialog = page.getByRole('dialog');
		await expect(dialog).toBeVisible();
		await expect(
			dialog.getByRole('heading', { name: 'Bitbucket Cloud' })
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J02',
			state: 'extensions-details-dialog',
			media: 'default',
		});

		// Single-Escape dismissal check (records live #1743 status if 2x Escape is needed on base).
		await page.keyboard.press('Escape');
		const closedOnFirstEscape = await dialog
			.waitFor({ state: 'hidden', timeout: 1000 })
			.then(() => true)
			.catch(() => false);
		if (!closedOnFirstEscape) {
			// Known pre-fix #1743 behavior on base commit before PR #1765 merges.
			process.stdout.write(
				'[ran-e2e][J02] Extensions Details dialog required 2nd Escape (pre-#1743 base behavior).\n'
			);
			await page.keyboard.press('Escape');
		}
		await expect(dialog).toBeHidden();
		await expect(detailsTrigger).toBeFocused();

		// Verify forced-colors + reduced-motion rendering on Extensions + open dialog.
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await assertExtensionsCardGeometry(page, 'forced-colors-desktop');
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
		const errors = trackBrowserErrors(page);
		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Extensions');

		await expect(
			page.getByRole('heading', { name: 'Extensions', level: 2 })
		).toBeVisible();

		await page.setViewportSize(VIEWPORTS.desktop);
		await assertExtensionsCardGeometry(page, 'nojs-desktop-1280x800');

		await page.setViewportSize(VIEWPORTS.mobile);
		await assertExtensionsCardGeometry(page, 'nojs-mobile-390x844');

		// Native :target anchor reveals the server-rendered details section in place.
		await page.setViewportSize(VIEWPORTS.desktop);
		const detailsLink = page
			.getByRole('link', { name: 'More details about Bitbucket Cloud' })
			.last();
		await detailsLink.click();
		await expect(page).toHaveURL(
			/#ran-booster-extension-details-ran-booster-bitbucket$/
		);
		await expect(
			page.getByRole('heading', { name: 'Requirements' }).first()
		).toBeVisible();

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
