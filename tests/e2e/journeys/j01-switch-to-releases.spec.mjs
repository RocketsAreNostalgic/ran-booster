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
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertCrossHostArchiveRedirect,
	assertSanitizedStubJournal,
	buildReleaseAssetDescriptor,
	buildStubRepository,
	cleanupDisposablePlugins,
	mutateDisposablePackageRow,
	readPluginState,
	seedDisposablePlugins,
	switchCheckTransients,
} from '../helpers/journey-fixtures.mjs';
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
const J01_SLUG_PATTERN = '/\\Ae2e-j01-[a-z0-9-]+\\z/';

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

	seedDisposablePlugins({
		slugPattern: J01_SLUG_PATTERN,
		plugins: [
			{
				slug: SWITCH_SLUG,
				name: SWITCH_NAME,
				repo: SWITCH_REPO,
				description: 'Seeded branch build',
				deleteTransients: switchCheckTransients(
					'plugin',
					`${SWITCH_SLUG}/${SWITCH_SLUG}.php`
				),
				managedRow: {
					repository: SWITCH_REPO,
					providerRepositoryId: SWITCH_REPO_ID,
				},
			},
			{
				slug: WORKING_COPY_SLUG,
				name: WORKING_COPY_NAME,
				repo: WORKING_COPY_REPO,
				description: 'Seeded branch build',
				gitHead: 'ref: refs/heads/main\n',
				deleteTransients: switchCheckTransients(
					'plugin',
					`${WORKING_COPY_SLUG}/${WORKING_COPY_SLUG}.php`
				),
				managedRow: {
					repository: WORKING_COPY_REPO,
					providerRepositoryId: WORKING_COPY_REPO_ID,
				},
			},
		],
		zips: [
			{
				path: releaseZipPath,
				entryPath: `${SWITCH_SLUG}/${SWITCH_SLUG}.php`,
				name: SWITCH_NAME,
				repo: SWITCH_REPO,
				version: '2.0.0',
				description: 'Published release 2.0.0',
			},
			{
				path: sameZipPath,
				entryPath: `${SWITCH_SLUG}/${SWITCH_SLUG}.php`,
				name: SWITCH_NAME,
				repo: SWITCH_REPO,
				version: '1.0.0',
				description: 'Published release 1.0.0',
			},
			{
				path: branchZipPath,
				entryPath: `${SWITCH_SLUG}-aaaaaaa/${SWITCH_SLUG}.php`,
				name: SWITCH_NAME,
				repo: SWITCH_REPO,
				version: '1.0.0',
				description: 'Branch zipball',
			},
		],
		deleteOptions: ['ran_booster_switch_to_releases_check'],
	});

	writeStubManifest({
		repositories: {
			[SWITCH_REPO]: buildStubRepository({
				id: SWITCH_REPO_ID,
				slug: SWITCH_SLUG,
				repo: SWITCH_REPO,
				branches: {
					main: { sha: 'a'.repeat(40), zip_path: branchZipPath },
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
							buildReleaseAssetDescriptor({
								id: 202,
								repo: SWITCH_REPO,
								zipPath: releaseZipPath,
							}),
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
							buildReleaseAssetDescriptor({
								id: 201,
								repo: SWITCH_REPO,
								zipPath: sameZipPath,
							}),
						],
					},
				],
			}),
			[WORKING_COPY_REPO]: buildStubRepository({
				id: WORKING_COPY_REPO_ID,
				slug: WORKING_COPY_SLUG,
				repo: WORKING_COPY_REPO,
				branches: { main: { sha: 'd'.repeat(40) } },
			}),
		},
		raw_downloads: {},
	});
}

function cleanupFixtures() {
	cleanupDisposablePlugins({
		slugPattern: J01_SLUG_PATTERN,
		slugs: [SWITCH_SLUG, WORKING_COPY_SLUG],
	});
}

async function assertUpdateSourceDisclosureParity(
	page,
	kinds,
	{ workingCopyTarget = null } = {}
) {
	const { compactDisclosures } = await assertShellComputedParity(
		page,
		`J01 Update source (${kinds.join(', ')})`
	);
	const expected = [
		...kinds,
		...(workingCopyTarget ? [`working-copy-${workingCopyTarget}`] : []),
	];
	const samples = compactDisclosures.filter((s) => expected.includes(s.kind));
	expect(samples).toHaveLength(expected.length);
	for (const sample of samples) {
		expect(sample.hasH4, sample.kind).toBe(true);
	}
	return samples;
}

function assertCrossSourceDisclosureGeometry(
	samples,
	{ routineMaxSpread, checkBadged = false }
) {
	expect(new Set(samples.map((s) => s.fontSize)).size).toBe(1);
	const callouts = samples.filter((s) => s.isSwitchCallout);
	const routine = samples.filter((s) => !s.isSwitchCallout);
	expect(callouts.map((s) => s.kind)).toEqual([
		'package-switch-to-releases',
		'package-switch-to-branch',
	]);
	for (const callout of callouts) {
		expect(callout.fontWeight, callout.kind).toBe('600');
		expect(callout.backgroundColor, callout.kind).toBe(
			'rgb(240, 240, 241)'
		);
	}
	expect(
		Math.max(...callouts.map((s) => s.height)) -
			Math.min(...callouts.map((s) => s.height))
	).toBeLessThanOrEqual(2);
	expect(
		new Set(routine.map((s) => `${s.fontSize}/${s.fontWeight}`)).size
	).toBe(1);
	expect(routine[0]?.fontWeight).toBe('500');
	const routineHeights = routine.map((s) => s.height);
	expect(
		Math.max(...routineHeights) - Math.min(...routineHeights)
	).toBeLessThanOrEqual(routineMaxSpread);
	expect(Math.min(...callouts.map((s) => s.height))).toBeGreaterThan(
		Math.max(...routineHeights)
	);
	if (checkBadged) {
		const badgedHeights = routine
			.filter((s) =>
				['package-release-readiness', 'package-release-track'].includes(
					s.kind
				)
			)
			.map((s) => s.height);
		expect(
			Math.max(...badgedHeights) - Math.min(...badgedHeights)
		).toBeLessThanOrEqual(2);
	}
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
		const branchSamples = await assertUpdateSourceDisclosureParity(page, [
			'package-switch-to-releases',
			'package-branch-readiness',
			'package-branch-settings',
		]);
		await assertNoHorizontalOverflow(page, 'J01 package edit initial');
		await assertHeadingHierarchy(page, 'J01 package edit initial');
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

		// Verify Switch to releases preview toggle keeps @wordpress/ui Switch aria-checked and status pill in sync (#2866).
		const previewSwitch = page.locator(
			'[data-ran-booster-switch-to-releases-panel] [data-ran-booster-ui-switch="release-channel"][data-ran-booster-ui-mounted] button[role="switch"]'
		);
		const previewStatus = page.locator(
			'[data-ran-booster-switch-to-releases-panel] .ran-booster-settings__switch-row [data-ran-booster-toggle-status]'
		);
		const clearCooldown = () =>
			wpEval(
				switchCheckTransients(
					'plugin',
					`${SWITCH_SLUG}/${SWITCH_SLUG}.php`
				)
					.map((k) => `delete_transient(${JSON.stringify(k)});`)
					.join('')
			);
		await expect(previewSwitch).toHaveAttribute('aria-checked', 'false');
		await expect(previewStatus).toHaveText('Inactive');
		await previewSwitch.click();
		await expect(previewSwitch).toHaveAttribute('aria-checked', 'true');
		await expect(previewStatus).toHaveText('Active');
		await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
			timeout: 15_000,
		});
		clearCooldown();
		await previewSwitch.focus();
		await page.keyboard.press('Space');
		await expect(previewSwitch).toHaveAttribute('aria-checked', 'false');
		await expect(previewStatus).toHaveText('Inactive');
		await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
			timeout: 15_000,
		});
		clearCooldown();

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
		await assertHeadingHierarchy(page, 'J01 switch-to-releases confirm');

		const confirmButton = confirmDialog.getByRole('button', {
			name: /Upgrade to 2\.0\.0|Install.*2\.0\.0/i,
		});
		await expect(confirmButton).toBeVisible();
		await expect(confirmDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'amber'
		);
		await expect(confirmButton).toHaveClass(/ran-booster-button--caution/);
		const consentCheckbox = confirmDialog
			.getByRole('checkbox', {
				name: /I understand this immediately replaces the installed files\./i,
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
		const releaseSamples = await assertUpdateSourceDisclosureParity(page, [
			'package-switch-to-branch',
			'package-release-readiness',
			'package-release-track',
		]);
		assertCrossSourceDisclosureGeometry(
			[...branchSamples, ...releaseSamples],
			{ routineMaxSpread: 6, checkBadged: true }
		);

		// Exercise Check now on the settled Releases package.
		const checkNowBtn = await ensureReadinessOpen(page);
		await expect(checkNowBtn).toBeEnabled();
		await checkNowBtn.click();
		await expect(
			page.getByText(/Release check complete\./i).first()
		).toBeVisible({ timeout: 15_000 });

		// Verify Release Track switch track + adjacent On/Off pill scale together to 24px at <=782px (and stay compact at 1440px).
		const trackHost = page.locator(
			'[data-ran-booster-ui-disclosure="package-release-track"]'
		);
		const trackTrigger = trackHost
			.locator('.ran-booster-ui-disclosure__header > [role="button"]')
			.first();
		if ((await trackTrigger.getAttribute('aria-expanded')) !== 'true') {
			await trackTrigger.click();
		}
		for (const [vp, trackPx, matchBadge] of [
			[{ width: 1440, height: 900 }, 16, false],
			[VIEWPORTS.mobile, 24, true],
		]) {
			await page.setViewportSize(vp);
			const rowBox = await trackHost.evaluate((el) => {
				const track =
					el.querySelector(
						'[data-ran-booster-ui-switch-mount] button[role="switch"]'
					) ??
					el.querySelector('.ran-booster-settings__switch-control');
				const badge = el.querySelector(
					'.ran-booster-settings__switch-row [data-ran-booster-badge]'
				);
				return {
					track: track
						? Math.round(track.getBoundingClientRect().height)
						: 0,
					badge: badge
						? Math.round(badge.getBoundingClientRect().height)
						: 0,
				};
			});
			expect(rowBox.track).toBe(trackPx);
			if (matchBadge) {
				expect(rowBox.badge).toBe(trackPx);
			} else {
				expect(rowBox.badge).toBeLessThan(24);
			}
		}
		await page.setViewportSize(VIEWPORTS.desktop);

		await assertHeadingHierarchy(page, 'J01 post-switch releases');
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'post-switch-releases-reloaded',
			media: 'reduced-motion',
		});

		// 1 durable WP-CLI readback: DB row switched + installed ZIP version is 2.0.0.
		const durableReadback = readPluginState(SWITCH_SLUG);
		expect(durableReadback.managedRow?.source).toBe('release_asset');
		expect(
			Number(durableReadback.managedRow?.source_revision)
		).toBeGreaterThan(1);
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
		await assertUpdateSourceDisclosureParity(
			page,
			['package-branch-readiness', 'package-branch-settings'],
			{ workingCopyTarget: 'releases' }
		);
		await scanBoosterAccessibility(page, {
			journey: 'J01',
			state: 'working-copy-blocked',
			media: 'reduced-motion',
		});

		mutateDisposablePackageRow({
			package: `${WORKING_COPY_SLUG}/${WORKING_COPY_SLUG}.php`,
			updates: { source: 'release_asset' },
			releaseChannel: 'stable',
			releaseSlug: WORKING_COPY_SLUG,
		});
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
		assertCrossHostArchiveRedirect(logs, 'release_asset', SWITCH_REPO);
		assertSanitizedStubJournal(logs);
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
		const nojsBranch = await assertUpdateSourceDisclosureParity(page, [
			'package-switch-to-releases',
			'package-branch-readiness',
			'package-branch-settings',
		]);
		await assertHeadingHierarchy(page, 'J01 no-JS branch');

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
		const nojsReleases = await assertUpdateSourceDisclosureParity(page, [
			'package-switch-to-branch',
			'package-release-readiness',
			'package-release-track',
		]);
		await assertHeadingHierarchy(page, 'J01 no-JS releases');
		assertCrossSourceDisclosureGeometry([...nojsBranch, ...nojsReleases], {
			routineMaxSpread: 4,
		});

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

		// Verify no-JS Release Track switch track + adjacent On/Off pill match 24px at <=782px and stay compact at 1440px.
		const nojsTrackDetails = page.locator(
			'#ran-booster-release-track-settings'
		);
		if ((await nojsTrackDetails.getAttribute('open')) === null) {
			await nojsTrackDetails.locator(':scope > summary').click();
		}
		for (const [vp, trackPx, matchBadge] of [
			[{ width: 1440, height: 900 }, 16, false],
			[VIEWPORTS.mobile, 24, true],
		]) {
			await page.setViewportSize(vp);
			const rowBox = await nojsTrackDetails.evaluate((el) => {
				const track = el.querySelector(
					'.ran-booster-settings__switch-control'
				);
				const badge = el.querySelector(
					'.ran-booster-settings__switch-row [data-ran-booster-badge]'
				);
				return {
					track: track
						? Math.round(track.getBoundingClientRect().height)
						: 0,
					badge: badge
						? Math.round(badge.getBoundingClientRect().height)
						: 0,
				};
			});
			expect(rowBox.track).toBe(trackPx);
			if (matchBadge) {
				expect(rowBox.badge).toBe(trackPx);
			} else {
				expect(rowBox.badge).toBeLessThan(24);
			}
		}
		await page.setViewportSize(VIEWPORTS.desktop);

		const durableReadback = readPluginState(SWITCH_SLUG);
		expect(durableReadback.managedRow?.source).toBe('release_asset');
		expect(
			Number(durableReadback.managedRow?.source_revision)
		).toBeGreaterThan(1);
		expect(durableReadback.version).toBe('2.0.0');

		const logs = assertZeroBlockedOutbound();
		assertCrossHostArchiveRedirect(logs, 'release_asset', SWITCH_REPO);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
