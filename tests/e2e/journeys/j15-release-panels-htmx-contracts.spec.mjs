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
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertStableSwap, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	buildReleaseAssetDescriptor,
	buildStubRepository,
	cleanupDisposablePlugins,
	mutateDisposablePackageRow,
	seedDisposablePlugins,
} from '../helpers/journey-fixtures.mjs';
import {
	assertZeroBlockedOutbound,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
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

const INSTALL_SLUG = 'e2e-j15-install-release';
const INSTALL_NAME = 'E2E J15 Install Release';
const INSTALL_REPO = `e2e-fixtures/${INSTALL_SLUG}`;
const INSTALL_REPO_ID = '915104';

const J15_SLUG_PATTERN = '/\\Ae2e-j15-[a-z0-9-]+\\z/';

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
	const installZip = path.join(
		runtime.fixturesDir,
		`${INSTALL_SLUG}-2.0.0.zip`
	);

	seedDisposablePlugins({
		slugPattern: J15_SLUG_PATTERN,
		plugins: [
			// 1. Unmanaged installed plugin for Connect release test (C1 + S3).
			{
				slug: CONNECT_SLUG,
				name: CONNECT_NAME,
				repo: CONNECT_REPO,
				description: 'Seeded E2E J15 fixture',
			},
			// 2. Releases-managed plugin with passing readiness (Release track open by default for C2).
			{
				slug: MANAGED_SLUG,
				name: MANAGED_NAME,
				repo: MANAGED_REPO,
				description: 'Seeded E2E J15 fixture',
				managedRow: {
					repository: MANAGED_REPO,
					providerRepositoryId: MANAGED_REPO_ID,
					source: 'release_asset',
					sourceRevision: 2,
					releaseChannel: 'stable',
				},
			},
			// 3. Branch-managed plugin for Switch to releases, Direct branch switch, and S4 tests.
			{
				slug: BRANCH_SLUG,
				name: BRANCH_NAME,
				repo: BRANCH_REPO,
				description: 'Seeded E2E J15 fixture',
				managedRow: {
					repository: BRANCH_REPO,
					providerRepositoryId: BRANCH_REPO_ID,
				},
			},
		],
		zips: [
			{
				path: connectZip,
				entryPath: `${CONNECT_SLUG}/${CONNECT_SLUG}.php`,
				name: CONNECT_NAME,
				repo: CONNECT_REPO,
				version: '2.0.0',
				description: 'Built ZIP fixture',
			},
			{
				path: managedZip,
				entryPath: `${MANAGED_SLUG}/${MANAGED_SLUG}.php`,
				name: MANAGED_NAME,
				repo: MANAGED_REPO,
				version: '2.0.0',
				description: 'Built ZIP fixture',
			},
			{
				path: managedOlderZip,
				entryPath: `${MANAGED_SLUG}/${MANAGED_SLUG}.php`,
				name: MANAGED_NAME,
				repo: MANAGED_REPO,
				version: '0.9.0',
				description: 'Built ZIP fixture',
			},
			{
				path: managedBranchZip,
				entryPath: `${MANAGED_SLUG}-aaaaaaa/${MANAGED_SLUG}.php`,
				name: MANAGED_NAME,
				repo: MANAGED_REPO,
				version: '1.0.0',
				description: 'Built ZIP fixture',
			},
			{
				path: branchZip,
				entryPath: `${BRANCH_SLUG}/${BRANCH_SLUG}.php`,
				name: BRANCH_NAME,
				repo: BRANCH_REPO,
				version: '2.0.0',
				description: 'Built ZIP fixture',
			},
			{
				path: branchOlderZip,
				entryPath: `${BRANCH_SLUG}/${BRANCH_SLUG}.php`,
				name: BRANCH_NAME,
				repo: BRANCH_REPO,
				version: '0.9.0',
				description: 'Built ZIP fixture',
			},
			{
				path: branchDevZip,
				entryPath: `${BRANCH_SLUG}-bbbbbbb/${BRANCH_SLUG}.php`,
				name: BRANCH_NAME,
				repo: BRANCH_REPO,
				version: '2.1.0',
				description: 'Built ZIP fixture',
			},
			{
				path: installZip,
				entryPath: `${INSTALL_SLUG}/${INSTALL_SLUG}.php`,
				name: INSTALL_NAME,
				repo: INSTALL_REPO,
				version: '2.0.0',
				description: 'Built ZIP fixture',
			},
		],
	});

	const asset = (id, repo, zipPath, digest = null) =>
		buildReleaseAssetDescriptor({ id, repo, zipPath, digest });

	writeStubManifest({
		repositories: {
			[CONNECT_REPO]: buildStubRepository({
				id: CONNECT_REPO_ID,
				slug: CONNECT_SLUG,
				repo: CONNECT_REPO,
				branches: { main: { sha: '1'.repeat(40) } },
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
			}),
			[MANAGED_REPO]: buildStubRepository({
				id: MANAGED_REPO_ID,
				slug: MANAGED_SLUG,
				repo: MANAGED_REPO,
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
			}),
			[BRANCH_REPO]: buildStubRepository({
				id: BRANCH_REPO_ID,
				slug: BRANCH_SLUG,
				repo: BRANCH_REPO,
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
			}),
			[INSTALL_REPO]: buildStubRepository({
				id: INSTALL_REPO_ID,
				slug: INSTALL_SLUG,
				repo: INSTALL_REPO,
				branches: { main: { sha: '3'.repeat(40) } },
				releases: [
					{
						id: 507,
						tag_name: 'v2.0.0',
						commit_sha: '4'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-23T00:00:00Z',
						html_url: `https://github.com/${INSTALL_REPO}/releases/tag/v2.0.0`,
						assets: [asset(607, INSTALL_REPO, installZip)],
					},
				],
			}),
		},
		raw_downloads: {},
	});
}

function cleanupFixtures() {
	cleanupDisposablePlugins({
		slugPattern: J15_SLUG_PATTERN,
		slugs: [CONNECT_SLUG, MANAGED_SLUG, BRANCH_SLUG, INSTALL_SLUG],
	});
}

async function runWithoutBeforeUnloadDialog(page, label, action) {
	const beforeUnloadDialogs = [];
	const recordDialog = async (dlg) => {
		if (dlg.type() === 'beforeunload') {
			beforeUnloadDialogs.push(dlg.message());
		}
		await dlg.accept();
	};
	page.on('dialog', recordDialog);
	try {
		await action();
	} finally {
		page.off('dialog', recordDialog);
	}
	expect(
		beforeUnloadDialogs,
		`${label}: HX-Redirect must not trigger a beforeunload dialog`
	).toEqual([]);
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

	test('C1 + S3: Connect release dialog preserves create form controls, renders real metadata, and connects cleanly @smoke', async ({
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
		await page
			.locator('label[for="ran-booster-source-tab-release_asset"]')
			.click();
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

		// Confirm consent and submit cleanly without triggering a beforeunload prompt.
		await runWithoutBeforeUnloadDialog(
			page,
			'Connect-to-Release',
			async () => {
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
			}
		);
		// Verify HX-Redirect full navigation loaded the Managed Edit script (not an inert HTMX swap).
		await page.getByRole('button', { name: /Release track/i }).click();
		await expect(
			page
				.locator('input[name="ran_booster_managed_release_candidate"]')
				.first()
		).toBeVisible({ timeout: 15_000 });

		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('C2 + S1 + S2: Managed release list auto-loads on initial load and after HTMX swap; Managed review and Return to branch keep focus and lock Escape mid-submit @smoke', async ({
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

		// #2861: Release readiness shows 4 metadata gates + 1 informational ZIP note + Review a release anchor.
		const readinessHost = page.locator(
			'[data-ran-booster-ui-disclosure="package-release-readiness"]'
		);
		const readinessTrigger = readinessHost
			.locator('.ran-booster-ui-disclosure__header > [role="button"]')
			.first();
		if ((await readinessTrigger.getAttribute('aria-expanded')) !== 'true') {
			await readinessTrigger.click();
		}
		const checkNowBtn = page.locator(
			'#ran-booster-release-readiness-check'
		);
		await expect(checkNowBtn).toBeVisible();
		await checkNowBtn.scrollIntoViewIfNeeded();
		await assertStableSwap(
			page,
			async () => {
				const [response] = await Promise.all([
					page.waitForResponse(
						(r) =>
							r.request().method() === 'POST' &&
							r.request().headers()['hx-request'] === 'true' &&
							r.url().includes('admin-post.php') &&
							(r.request().postData() || '').includes(
								'ran_booster_release_refresh'
							),
						{ timeout: 15_000 }
					),
					checkNowBtn.click(),
				]);
				expect(response.ok()).toBe(true);
				await expect(checkNowBtn).toBeEnabled({ timeout: 15_000 });
				await expect(
					page.locator('#ran-booster-release-readiness-status')
				).toContainText('4 of 4 ready', { timeout: 15_000 });
			},
			{ context: 'J15 readiness' }
		);
		if ((await readinessTrigger.getAttribute('aria-expanded')) !== 'true') {
			await readinessTrigger.click();
		}
		await expect(
			readinessHost.locator('[data-ran-booster-readiness-gate]')
		).toHaveCount(4);
		const zipNote = readinessHost.locator(
			'[data-ran-booster-readiness-zip-note]'
		);
		await expect(zipNote).toBeVisible();
		const reviewReleaseLink = zipNote.getByRole('link', {
			name: 'Review a release',
		});
		await expect(reviewReleaseLink).toHaveAttribute(
			'href',
			'#ran-booster-release-track-heading'
		);
		await expect(
			page.locator('#ran-booster-release-track-heading')
		).toHaveCount(1);

		// Pointer click AND keyboard Enter on Review a release both open closed Release track & move focus cleanly.
		const trackHost = page.locator(
			'[data-ran-booster-ui-disclosure="package-release-track"]'
		);
		const trackTrigger = trackHost
			.locator('.ran-booster-ui-disclosure__header > [role="button"]')
			.first();
		for (const mode of ['pointer', 'keyboard']) {
			if ((await trackTrigger.getAttribute('aria-expanded')) === 'true') {
				await trackTrigger.click();
			}
			await expect(trackTrigger).toHaveAttribute(
				'aria-expanded',
				'false'
			);
			if (mode === 'pointer') {
				await reviewReleaseLink.click();
			} else {
				await reviewReleaseLink.focus();
				await page.keyboard.press('Enter');
			}
			await expect(trackTrigger).toHaveAttribute('aria-expanded', 'true');
			await expect
				.poll(() =>
					page.evaluate(() => {
						const doc = document.documentElement?.ownerDocument;
						const active = doc?.activeElement || null;
						const browser = doc?.querySelector(
							'[data-ran-booster-managed-release-browser]'
						);
						return Boolean(
							browser &&
							active &&
							active !== doc?.body &&
							browser.contains(active)
						);
					})
				)
				.toBe(true);
		}
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'release-readiness-four-gates-review-link',
			media: 'reduced-motion',
		});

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
			/^(amber|danger)$/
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

	test('S1 + S2: Switch to releases and Direct branch switch skip hidden inputs, lock Escape mid-submit, and HTTP 503 clears #wpwrap inert @smoke', async ({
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

		// No toggle: starts on amber (latest v2.0.0) with mounted empty live region; consent enables CTA cleanly.
		await expect(releasesDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'amber'
		);
		await expect(transitionCard).toBeVisible();
		await expect(transitionCard).toHaveAttribute(
			'data-ran-booster-transition-tone',
			'amber'
		);
		await expect(releasesConfirm).toHaveClass(
			/ran-booster-button--caution/
		);
		await expect(releasesConfirm).not.toHaveClass(
			/ran-booster-button--danger/
		);
		await expect(noticeSlot).toHaveAttribute('aria-live', 'polite');
		await expect(noticeSlot.locator('> *')).toHaveCount(0);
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

		// Choose older release radio: danger tone, mounted error notice, swapped hidden fields, and unblocked CTA after consent.
		await radioOlder.check();
		await expect(releasesDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'danger'
		);
		await expect(transitionCard).toHaveAttribute(
			'data-ran-booster-transition-tone',
			'danger'
		);
		await expect(
			noticeSlot.locator('[data-ran-booster-ui-notice-intent="error"]')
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
		await expect(releasesConfirm).toHaveClass(/ran-booster-button--danger/);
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

		// Toggle older -> back to latest: restores amber, clears notice while keeping live slot mounted, and submits cleanly.
		await radioLatest.check();
		await expect(releasesDialog).toHaveAttribute(
			'data-ran-booster-dialog-tone',
			'amber'
		);
		await expect(transitionCard).toHaveAttribute(
			'data-ran-booster-transition-tone',
			'amber'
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
		await expect(releasesConfirm).toHaveClass(
			/ran-booster-button--caution/
		);
		await expect(releasesConfirm).not.toHaveClass(
			/ran-booster-button--danger/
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
			response: { status: 503, body: 'Service Unavailable' },
		});
		expect(submittedSwitchBody).toContain('confirmed_release_tag=v2.0.0');
		expect(submittedSwitchBody).not.toContain('confirm_older_release=1');
		const swErr = releasesDialog.locator(
			'#ran-booster-switch-dialog-error'
		);
		await expect(releasesDialog).toBeVisible();
		await expect(swErr).toBeVisible();
		await expect(swErr).toContainText(/may have finished/i);
		await expect(swErr).toBeFocused();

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

	test('S4: Qualified saves (including message with link and unverified-save + branch-check) show strictly 1 amber Snackbar with zero duplicate notices @smoke', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		const snackbars = page.locator('.ran-booster-snackbar');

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
		mutateDisposablePackageRow({
			package: `${BRANCH_SLUG}/${BRANCH_SLUG}.php`,
			updates: { branch: 'missing-branch-j15' },
		});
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

	test('N1: Failed Connect release POST (HTTP 503 and network abort) tears down dialog, announces uncertain outcome, focuses alert, and retries cleanly @smoke', async ({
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
		await page
			.locator('label[for="ran-booster-source-tab-release_asset"]')
			.click();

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

	test('R1 (#2868): Fresh Release install suppresses beforeunload on HX-Redirect and lands on post-install screen @smoke', async ({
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
			.locator('[name="ran_booster[repository]"]')
			.fill(INSTALL_REPO);
		await page.getByRole('button', { name: /Look up/i }).click();

		const releaseChoice = page.locator(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		await expect(releaseChoice).toBeEnabled({ timeout: 15_000 });
		await expect(releaseChoice).toBeChecked({
			timeout: 15_000,
		});

		const primaryInstallBtn = page.locator(
			'[data-ran-booster-install-submit="primary"]'
		);
		await expect(primaryInstallBtn).toBeEnabled({ timeout: 15_000 });

		await runWithoutBeforeUnloadDialog(
			page,
			'Fresh Release install',
			async () => {
				await primaryInstallBtn.click();
				await expect(
					page.getByRole('heading', { name: INSTALL_NAME })
				).toBeVisible({ timeout: 20_000 });
				expect(page.url()).toContain('page=ran-booster-plugins');
				expect(page.url()).toContain(
					encodeURIComponent(`${INSTALL_SLUG}/${INSTALL_SLUG}.php`)
				);
			}
		);
		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('R2 (#2865): Install choice-card green circular badge and Releases popover hold across desktop, mobile, LTR/RTL, and forced-colors @smoke', async ({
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
			.locator('[name="ran_booster[repository]"]')
			.fill(INSTALL_REPO);
		await page.getByRole('button', { name: /Look up/i }).click();

		const releaseCard = page.locator(
			'[data-ran-booster-source-card="release_asset"]'
		);
		const branchCard = page.locator(
			'[data-ran-booster-source-card="branch"]'
		);
		const releaseTab = page.locator(
			'#ran-booster-source-tab-release_asset'
		);
		const branchTab = page.locator('#ran-booster-source-tab-branch');
		const releaseLabel = page.locator(
			'label[for="ran-booster-source-tab-release_asset"]'
		);
		const branchLabel = page.locator(
			'label[for="ran-booster-source-tab-branch"]'
		);
		await expect(releaseTab).toBeChecked({
			timeout: 15_000,
		});
		await expect(
			releaseCard.locator('[data-ran-booster-source-note]')
		).toHaveText('Installs verified release ZIPs (built assets).');
		await expect(
			releaseCard.locator('[data-ran-booster-source-meta]')
		).toBeHidden();
		await expect(releaseTab).toHaveAttribute(
			'aria-describedby',
			'ran-booster-source-tab-release_asset-description ran-booster-source-tab-release_asset-note'
		);

		// Select Branch, then activate Releases [i] Popover via pointer and keyboard: Branch must stay selected.
		await branchLabel.click();
		await expect(branchTab).toBeChecked();
		await expect(releaseTab).not.toBeChecked();

		const releasePopoverBtn = releaseCard.getByRole('button', {
			name: 'About release installs',
		});
		await expect(releasePopoverBtn).toBeVisible();
		await releasePopoverBtn.click();
		const popoverPopup = page.locator('.ran-booster-popover__popup');
		await expect(popoverPopup).toBeVisible();
		await expect(popoverPopup).toContainText(
			'Booster downloads and verifies a built ZIP attached to a published release rather than raw repository files.'
		);
		await expect(branchTab).toBeChecked();
		await expect(releaseTab).not.toBeChecked();
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'install-releases-popover-open',
			media: 'reduced-motion',
		});
		await page.keyboard.press('Escape');
		await expect(popoverPopup).toBeHidden();
		await expect(releasePopoverBtn).toBeFocused();

		await page.keyboard.press('Enter');
		await expect(popoverPopup).toBeVisible();
		await expect(branchTab).toBeChecked();
		await expect(releaseTab).not.toBeChecked();
		await page.keyboard.press('Escape');
		await expect(popoverPopup).toBeHidden();

		// Switch back to Releases so the Available pill and circular green checkmark badge are both visible.
		await releaseLabel.click();
		await expect(releaseTab).toBeChecked();
		await expect(
			releaseCard.locator('[data-ran-booster-source-badge]')
		).toContainText('Available');

		const inspectSelectedBadge = () =>
			releaseCard.evaluate((card) => {
				const style = globalThis.getComputedStyle(card, '::after');
				const cardRect = card.getBoundingClientRect();
				const rtl =
					globalThis.getComputedStyle(card).direction === 'rtl';
				const width = parseFloat(style.width);
				const height = parseFloat(style.height);
				const insetEnd = parseFloat(rtl ? style.left : style.right);
				const insetTop = parseFloat(style.top);
				const badgeLeft = rtl
					? cardRect.left + insetEnd
					: cardRect.right - insetEnd - width;
				const badgeRight = badgeLeft + width;
				const badgeTop = cardRect.top + insetTop;
				const badgeBottom = badgeTop + height;
				const content = card.querySelector(
					'.ran-booster-source-choice__content'
				);
				const header = card.querySelector(
					'.ran-booster-source-choice__header'
				);
				const pill = card.querySelector('[data-ran-booster-badge]');
				const overlaps = (el) => {
					if (!el) {
						return false;
					}
					const r = el.getBoundingClientRect();
					return (
						r.width > 0 &&
						r.height > 0 &&
						r.left < badgeRight &&
						r.right > badgeLeft &&
						r.top < badgeBottom &&
						r.bottom > badgeTop
					);
				};
				const contentRect = content.getBoundingClientRect();
				const gap = rtl
					? contentRect.left - badgeRight
					: badgeLeft - contentRect.right;
				return {
					rtl,
					display: style.display,
					width,
					height,
					borderRadius: style.borderRadius,
					bgColor: style.backgroundColor,
					bgImage: style.backgroundImage,
					color: style.color,
					content: style.content,
					transform: style.transform,
					forcedColorAdjust: style.forcedColorAdjust,
					gap: Math.round(gap),
					overlapsHeader: overlaps(header),
					overlapsPill: overlaps(pill),
				};
			});

		for (const [label, viewport, dir] of [
			['desktop-ltr', VIEWPORTS.desktop, 'ltr'],
			['mobile-ltr', VIEWPORTS.mobile, 'ltr'],
			['desktop-rtl', VIEWPORTS.desktop, 'rtl'],
			['mobile-rtl', VIEWPORTS.mobile, 'rtl'],
		]) {
			await page.setViewportSize(viewport);
			await page.evaluate((nextDir) => {
				document.documentElement.dir = nextDir;
			}, dir);
			const metrics = await inspectSelectedBadge();
			expect(metrics.display, label).toBe('block');
			expect(metrics.width, label).toBe(20);
			expect(metrics.height, label).toBe(20);
			expect(metrics.borderRadius, label).toBe('50%');
			expect(metrics.bgColor, label).toBe('rgb(0, 124, 29)');
			expect(metrics.bgImage, label).toContain('data:image/svg+xml');
			expect(metrics.transform, label).toBe('none');
			expect(metrics.gap, label).toBeGreaterThanOrEqual(10);
			expect(metrics.overlapsHeader, label).toBe(false);
			expect(metrics.overlapsPill, label).toBe(false);
		}

		// Forced-colors active: Highlight circle with HighlightText checkmark and zero axe violations.
		await page.evaluate(() => {
			document.documentElement.dir = 'ltr';
		});
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		const fcMetrics = await inspectSelectedBadge();
		expect(fcMetrics.display).toBe('block');
		expect(fcMetrics.width).toBe(20);
		expect(fcMetrics.height).toBe(20);
		expect(fcMetrics.borderRadius).toBe('50%');
		expect(fcMetrics.bgImage).toBe('none');
		expect(fcMetrics.content).toContain('\u2713');
		expect(fcMetrics.forcedColorAdjust).toBe('none');
		expect(fcMetrics.bgColor).not.toBe('rgba(0, 0, 0, 0)');
		expect(fcMetrics.color).not.toBe(fcMetrics.bgColor);
		await expect(branchCard).not.toHaveClass(/is-selected/);
		await scanBoosterAccessibility(page, {
			journey: 'J15',
			state: 'install-choice-card-forced-colors',
			media: 'forced-colors',
		});

		assertZeroBlockedOutbound();
		errors.assertClean();
	});

	test('R3 (#2865): No-JS Install Releases card renders native details fallback popover cleanly @nojs-smoke @nojs', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page);

		const runtime = readRuntimeState();
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		const releaseCard = page.locator(
			'[data-ran-booster-source-card="release_asset"]'
		);
		await expect(
			releaseCard.locator('[data-ran-booster-source-note]')
		).toHaveText('Installs verified release ZIPs (built assets).');
		const details = releaseCard.locator(
			'details[data-ran-booster-popover]'
		);
		await expect(details).toBeVisible();
		const summary = details.locator(':scope > summary');
		await expect(summary).toHaveText('About release installs');
		await summary.click();
		await expect(details).toHaveAttribute('open', '');
		await expect(
			details.locator('[data-ran-booster-popover-content]')
		).toContainText(
			'Booster downloads and verifies a built ZIP attached to a published release rather than raw repository files.'
		);
		await expect(
			page.locator('#ran-booster-source-tab-release_asset')
		).toHaveAttribute(
			'aria-describedby',
			'ran-booster-source-tab-release_asset-description ran-booster-source-tab-release_asset-note'
		);

		assertZeroBlockedOutbound();
		errors.assertClean();
	});
});
