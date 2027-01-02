/**
 * Browser regression contracts for 1.0.0-beta.57 Step 3 (#1606, #954, #998, #1977, #1284)
 * and Phase 2 Transporter Playwright coverage (#1994).
 *
 * Verifies in real Chromium + WordPress + HTMX + @wordpress/ui + axe-core:
 * 1. #954 + #1606: Confirmed HTTP failures (422) vs unconfirmed outcomes (500, 503, dropped
 *    network), never blanking #wpbody-content on HTTP 500, clean focus movement (never
 *    document.body), and #wpwrap[inert] cleared cleanly after modal/overlay errors.
 * 2. #1977 + #1606: Enter-to-lookup in Install repository input (isComposing guard, in-flight
 *    dedupe, no outer form submit, focus preserved on input, polite live announcements,
 *    PHP-rendered HTMX fragment updates).
 * 3. #998: Real browser reload persistence — success PRG strips URL params and does NOT
 *    reappear after reload; failure PRG keeps URL params and STILL renders inline on reload.
 * 4. #1284 + #1994 (@smoke): Confirmed in-place Core successes (Logging Start/Stop capture)
 *    and Download Blueprint emit a 1-line success Snackbar with no duplicate inline notice,
 *    while Transporter HTMX review and inline apply render mapped intent notices cleanly.
 * 5. #1606 + #1994 (@nojs-smoke @nojs): Install lookup, native Transporter preview (missing
 *    upload inline error + valid upload HTML review form), and native review-to-apply work
 *    without JavaScript.
 * 6. Zero WCAG 2.2 AA axe-core violations across all scanned states.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { VIEWPORTS } from '../helpers/geometry.mjs';
import {
	prepareCleanHarnessStorage,
	restoreHarnessStorage,
} from '../helpers/harness-state.mjs';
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
	resetE2eLogs,
	trackBrowserErrors,
	writeStubManifest,
} from '../helpers/session.mjs';
import { readRuntimeState } from '../helpers/wp-env.mjs';

const PLUGIN_SLUG = 'e2e-j16-step3-plugin';
const PLUGIN_NAME = 'E2E J16 Step3 Plugin';
const PLUGIN_FILE = `${PLUGIN_SLUG}/${PLUGIN_SLUG}.php`;
const PLUGIN_REPO = `e2e-fixtures/${PLUGIN_SLUG}`;
const PLUGIN_REPO_ID = '916101';
const SECOND_REPO_SLUG = 'e2e-j16-alpha-helper';
const SECOND_REPO_NAME = 'E2E J16 Alpha Helper';
const SECOND_REPO = `e2e-fixtures/${SECOND_REPO_SLUG}`;
const SECOND_REPO_ID = '916102';
const BLUEPRINT_ZIP_NAME = 'j16-blueprint.zip';

const J16_SLUG_PATTERN = '/\\Ae2e-j16-[a-z0-9-]+\\z/';

function blueprintZipPath(runtime) {
	return path.join(runtime.fixturesDir, BLUEPRINT_ZIP_NAME);
}

const secondRepoZipPath = (runtime, suffix) =>
	path.join(runtime.fixturesDir, `${SECOND_REPO_SLUG}-${suffix}.zip`);

function unmanageSeededPlugin() {
	mutateDisposablePackageRow({ package: PLUGIN_FILE, delete: true });
}

async function assertAdoptedNotice(importSection) {
	const adoptedNotice = importSection.locator(
		'[data-portability-apply-results] [data-portability-apply-status="adopted"]'
	);
	await expect(adoptedNotice).toBeVisible({ timeout: 15_000 });
	await expect(adoptedNotice).toHaveClass(/is-success/);
	await expect(adoptedNotice).toContainText(PLUGIN_NAME);
	await expect(adoptedNotice).toContainText('Connected: deployment disabled');
}

function seedFixture() {
	const runtime = readRuntimeState();
	const releaseZipPath = secondRepoZipPath(runtime, '1.0.0');
	const branchZipPath = secondRepoZipPath(runtime, 'main');
	seedDisposablePlugins({
		slugPattern: J16_SLUG_PATTERN,
		plugins: [
			{
				slug: PLUGIN_SLUG,
				name: PLUGIN_NAME,
				minimalHeaders: true,
				managedRow: {
					repository: PLUGIN_REPO,
					providerRepositoryId: PLUGIN_REPO_ID,
				},
			},
			{
				slug: SECOND_REPO_SLUG,
				name: SECOND_REPO_NAME,
				minimalHeaders: true,
			},
		],
		zips: [
			['1.0.0', `${SECOND_REPO_SLUG}/${SECOND_REPO_SLUG}.php`],
			['main', `${SECOND_REPO_SLUG}-ccccccc/${SECOND_REPO_SLUG}.php`],
		].map(([suffix, entryPath]) => ({
			path: secondRepoZipPath(runtime, suffix),
			entryPath,
			name: SECOND_REPO_NAME,
			repo: SECOND_REPO,
			version: '1.0.0',
			description: `Fixture ${suffix}`,
		})),
		deleteOptions: ['ran_booster_debug_capture'],
		blueprintZip: {
			path: blueprintZipPath(runtime),
			packages: [
				{
					type: 'plugin',
					identifier: PLUGIN_FILE,
					name: PLUGIN_NAME,
					provider: 'gh',
					providerRepositoryId: PLUGIN_REPO_ID,
					repository: PLUGIN_REPO,
					branch: 'main',
					subdirectory: null,
				},
			],
		},
	});

	writeStubManifest({
		repositories: {
			[PLUGIN_REPO]: buildStubRepository({
				id: PLUGIN_REPO_ID,
				slug: PLUGIN_SLUG,
				repo: PLUGIN_REPO,
				branches: {
					main: { sha: 'a'.repeat(40) },
					develop: { sha: 'b'.repeat(40) },
				},
			}),
			[SECOND_REPO]: buildStubRepository({
				id: SECOND_REPO_ID,
				slug: SECOND_REPO_SLUG,
				repo: SECOND_REPO,
				branches: {
					main: { sha: 'c'.repeat(40), zip_path: branchZipPath },
				},
				releases: [
					{
						id: 161,
						tag_name: 'v1.0.0',
						commit_sha: 'd'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-11-21T00:00:00Z',
						html_url: `https://github.com/${SECOND_REPO}/releases/tag/v1.0.0`,
						assets: [
							buildReleaseAssetDescriptor({
								id: 261,
								repo: SECOND_REPO,
								zipPath: releaseZipPath,
							}),
						],
					},
				],
			}),
		},
		raw_downloads: {},
	});

	return runtime;
}

function cleanupFixture() {
	const runtime = readRuntimeState();
	cleanupDisposablePlugins({
		slugPattern: J16_SLUG_PATTERN,
		slugs: [PLUGIN_SLUG, SECOND_REPO_SLUG],
		deleteOptions: ['ran_booster_debug_capture'],
	});
	for (const zip of [
		blueprintZipPath(runtime),
		...['1.0.0', 'main'].map((s) => secondRepoZipPath(runtime, s)),
	]) {
		fs.rmSync(zip, { force: true });
	}
}

test.describe('J16: Step 3 HTMX fragments, #954/#998/#1977/#1284 & no-JS fallback', () => {
	test.describe.configure({ mode: 'serial' });

	test.beforeAll(() => {
		resetE2eLogs();
		seedFixture();
	});

	test.afterAll(() => {
		cleanupFixture();
	});

	test('1. #954 + #1606: HTTP 500/503/422 & dropped network never blank Booster and focus cleanly', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		// A. Package list & Settings: HTTP 500 MUST NOT blank #wpbody-content and MUST show unconfirmed copy.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins`,
			{ waitUntil: 'domcontentloaded' }
		);
		await expect(
			page.getByRole('heading', { name: 'Plugins' }).first()
		).toBeVisible();

		let mode = '500';
		await page.route(
			(url) =>
				url.pathname.endsWith('/wp-admin/admin-post.php') ||
				(url.pathname.endsWith('/wp-admin/admin.php') &&
					(url.searchParams.get('page') === 'ran-booster-settings' ||
						url.searchParams.get('page') ===
							'ran-booster-plugins')),
			async (route) => {
				if (route.request().method() !== 'POST') {
					await route.continue();
					return;
				}
				if (mode === '500') {
					await route.fulfill({
						status: 500,
						contentType: 'text/html',
						body: '<html><body><p>There has been a critical error on this website.</p></body></html>',
					});
					return;
				}
				if (mode === '503') {
					await route.fulfill({
						status: 503,
						contentType: 'text/html',
						body: 'Service unavailable',
					});
					return;
				}
				if (mode === '422') {
					await route.fulfill({
						status: 422,
						contentType: 'text/html',
						body: '<div id="ran-booster-general-self_update_discovery-error" class="notice notice-error inline ran-wp-ui-notice is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-admin-mutation-error><div class="ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>Rejected: invalid setting value.</p></div></div>',
					});
					return;
				}
				if (mode === 'drop') {
					await route.abort('failed');
					return;
				}
				await route.continue();
			}
		);

		// A. Package row Reinstall dialog + HTMX POST returning HTTP 500 MUST NOT blank #wpbody-content and MUST clear #wpwrap[inert].
		const rowMutationBtn = page
			.locator(
				'form[data-ran-booster-package-mutation] button[type="submit"]:not([disabled]):not([data-ran-booster-bulk-apply])'
			)
			.first();
		mode = '500';
		await rowMutationBtn.click();
		const confirmDialog = page.getByRole('alertdialog');
		if (await confirmDialog.isVisible().catch(() => false)) {
			await confirmDialog
				.getByRole('button', { name: 'Reinstall' })
				.click();
		}
		await expect(
			page.locator('#ran-booster-package-mutation-error')
		).toContainText(
			"Booster didn't get a reply, so this may have finished. Reload the page to check."
		);
		await expect(
			page.locator('#wpbody-content .wrap.ran-booster-admin')
		).toBeVisible();
		await expect(page.locator('#wpwrap')).not.toHaveAttribute('inert', '');

		// B. Navigate to Settings -> General to test 500, 503, 422, and network drop on a scoped HTMX mutation.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-settings`,
			{ waitUntil: 'domcontentloaded' }
		);
		const scopeForm = page
			.locator(
				'form[data-ran-booster-settings-scope="self_update_discovery"]'
			)
			.first();
		const toggleControl = scopeForm.getByRole('switch').first();
		const toggleBadge = scopeForm
			.locator('[data-ran-booster-toggle-status]')
			.first();
		const scopeError = page.locator(
			'#ran-booster-general-self_update_discovery-error'
		);
		const initialChecked =
			(await toggleControl.getAttribute('aria-checked')) === 'true';
		const initialAriaChecked = initialChecked ? 'true' : 'false';
		const initialBadge = initialChecked ? 'Active' : 'Inactive';

		// 422 -> confirmed server rejection copy (NOT unconfirmed warning), scope form stays intact and switch/badge revert.
		mode = '422';
		await toggleControl.click();
		await expect(scopeError).toBeVisible();
		await expect(scopeError).toContainText('The request was rejected.');
		await expect(scopeError).not.toContainText(
			"Booster didn't get a reply"
		);
		await expect(toggleControl).toBeVisible();
		await expect(toggleControl).toHaveAttribute(
			'aria-checked',
			initialAriaChecked
		);
		await expect(toggleBadge).toHaveText(initialBadge);

		// 500 -> unconfirmed warning copy, Booster content intact, switch/badge revert, focus not on body.
		mode = '500';
		await toggleControl.click();
		await expect(scopeError).toContainText(
			"Booster didn't get a reply, so this may have finished. Reload the page to check."
		);
		await expect(toggleControl).toHaveAttribute(
			'aria-checked',
			initialAriaChecked
		);
		await expect(toggleBadge).toHaveText(initialBadge);
		await expect(page.locator('#wpbody-content')).not.toBeEmpty();
		await expect(
			page.locator('#wpbody-content .wrap.ran-booster-admin')
		).toBeVisible();
		let activeTag = await scopeError.evaluate(
			(el) => el.ownerDocument.activeElement?.tagName || ''
		);
		expect(activeTag).not.toBe('BODY');

		// 503 -> unconfirmed warning copy and switch/badge revert.
		mode = '503';
		await toggleControl.click();
		await expect(scopeError).toContainText(
			"Booster didn't get a reply, so this may have finished. Reload the page to check."
		);
		await expect(toggleControl).toHaveAttribute(
			'aria-checked',
			initialAriaChecked
		);
		await expect(toggleBadge).toHaveText(initialBadge);

		// Dropped network -> unconfirmed warning copy and switch/badge revert.
		mode = 'drop';
		await toggleControl.click();
		await expect(scopeError).toContainText(
			"Booster didn't get a reply, so this may have finished. Reload the page to check."
		);
		await expect(toggleControl).toHaveAttribute(
			'aria-checked',
			initialAriaChecked
		);
		await expect(toggleBadge).toHaveText(initialBadge);
		activeTag = await scopeError.evaluate(
			(el) => el.ownerDocument.activeElement?.tagName || ''
		);
		expect(activeTag).not.toBe('BODY');
		await expect(page.locator('#wpwrap')).not.toHaveAttribute('inert', '');

		await scanBoosterAccessibility(page, {
			journey: 'J16',
			state: 'settings-unconfirmed-error-notice',
		});

		await page.unrouteAll({ behavior: 'ignoreErrors' });
		// Expected 500/503/422/abort browser console logs are intentional here; assert zero uncaught JS pageerrors.
		expect(errors.pageErrors).toEqual([]);
	});

	test('2. #1977 + #1606: Enter-to-lookup guards IME, dedupes in-flight, preserves focus & renders PHP HTMX fragment', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);
		const repoInput = page.locator('#ran-booster-repository-name');
		await expect(repoInput).toBeVisible();

		let lookupCalls = 0;
		let sawHtmxHeader = false;
		let formSubmitted = false;
		await page.evaluate(() => {
			const form = document.querySelector(
				'#ran-booster-repository-name'
			)?.form;
			form?.addEventListener('submit', () => {
				window.__j16FormSubmitted = true;
			});
		});

		await page.route('**/wp-admin/admin-ajax.php', async (route) => {
			const body = route.request().postData() || '';
			if (body.includes('action=ran_booster_list_repositories')) {
				lookupCalls += 1;
				sawHtmxHeader =
					route.request().headers()['hx-request'] === 'true';
				await new Promise((resolve) => setTimeout(resolve, 250));
			}
			await route.continue();
		});

		// 2a. IME composing Enter MUST NOT trigger lookup or form submit.
		await repoInput.fill(PLUGIN_REPO);
		await repoInput.focus();
		await repoInput.evaluate((el) => {
			el.dispatchEvent(
				new el.ownerDocument.defaultView.KeyboardEvent('keydown', {
					key: 'Enter',
					isComposing: true,
					bubbles: true,
					cancelable: true,
				})
			);
		});
		await page.waitForTimeout(100);
		expect(lookupCalls).toBe(0);

		// 2b. Rapid double Enter triggers strictly ONE HTMX lookup, never submits form, keeps focus on input.
		await repoInput.press('Enter');
		await repoInput.press('Enter');

		await expect(
			page.locator('#ran-booster-repository-lookup-status')
		).toContainText('Repository found.', { timeout: 10_000 });
		expect(lookupCalls).toBe(1);
		expect(sawHtmxHeader).toBe(true);
		formSubmitted = await page.evaluate(() =>
			Boolean(window.__j16FormSubmitted)
		);
		expect(formSubmitted).toBe(false);
		const focusedId = await repoInput.evaluate(
			(el) => el.ownerDocument.activeElement?.id || ''
		);
		expect(focusedId).toBe('ran-booster-repository-name');

		// 2b-ii. #1812: clicking the subfolder cue opens the real @wordpress/ui Advanced disclosure and focuses the subfolder input.
		const subfolderCue = page.locator(
			'[data-ran-booster-managed-match-subfolder]'
		);
		await expect(subfolderCue).toBeVisible();
		await subfolderCue.click();
		const subdirectoryInput = page.locator(
			'#ran-booster-repository-subdirectory'
		);
		await expect(subdirectoryInput).toBeVisible();
		await expect(subdirectoryInput).toBeFocused();
		await page.evaluate(() => window.scrollTo(0, 0));

		// 2c. Invalid repository + Enter shows validation error, keeps focus on input, never submits.
		await repoInput.fill('bad/repo/extra');
		await repoInput.press('Enter');
		await expect(
			page.locator('#ran-booster-repository-name-error')
		).toBeVisible();
		expect(
			await repoInput.evaluate(
				(el) => el.ownerDocument.activeElement?.id || ''
			)
		).toBe('ran-booster-repository-name');
		expect(
			await page.evaluate(() => Boolean(window.__j16FormSubmitted))
		).toBe(false);

		// 2d. Owner browse + filter hides non-matching rows, excludes them from Tab focus, ignores branch metadata ("main"), and announces politely (S1, Minor 1, S2).
		await repoInput.fill('e2e-fixtures');
		await repoInput.press('Enter');
		const pickerPanel = page.locator(
			'[data-ran-booster-repository-picker-panel]'
		);
		const step3Row = pickerPanel.locator(
			`button.ran-booster-repository-picker__repository[data-ran-booster-repo-locator="${PLUGIN_REPO}"]`
		);
		const alphaRow = pickerPanel.locator(
			`button.ran-booster-repository-picker__repository[data-ran-booster-repo-locator="${SECOND_REPO}"]`
		);
		await expect(step3Row).toBeVisible({ timeout: 10_000 });
		await expect(alphaRow).toBeVisible({ timeout: 10_000 });

		const filterInput = pickerPanel.locator(
			'.ran-booster-repository-picker__search'
		);
		await filterInput.fill('alpha');
		await expect(alphaRow).toBeVisible();
		await expect(step3Row).toBeHidden();
		await expect(page.locator('#a11y-speak-polite')).toContainText(
			'1 repository'
		);

		// Hidden filtered-out row MUST NOT take Tab focus; Tab reaches only Close and the visible row.
		await filterInput.focus();
		await page.keyboard.press('Tab');
		await expect(
			pickerPanel.locator('.ran-booster-repository-picker__close')
		).toBeFocused();
		await page.keyboard.press('Tab');
		await expect(alphaRow).toBeFocused();

		// Filtering by branch name "main" MUST NOT match repos whose identity/slug does not contain "main" (Minor 1).
		await filterInput.fill('main');
		await expect(step3Row).toBeHidden();
		await expect(alphaRow).toBeHidden();
		await expect(
			pickerPanel.locator(
				'button.ran-booster-repository-picker__repository:visible'
			)
		).toHaveCount(0);
		await expect(
			pickerPanel.locator('.ran-booster-repository-picker__empty')
		).toBeVisible();
		await expect(page.locator('#a11y-speak-polite')).toContainText(
			'No repositories were found for that filter.'
		);
		await pickerPanel
			.locator('.ran-booster-repository-picker__close')
			.click();

		// 2e. S3: 404 lookup renders "add a credential" link with a real provider credentials URL.
		await repoInput.fill('e2e-fixtures/does-not-exist-j16');
		await repoInput.press('Enter');
		const addCredentialLink = page.locator(
			'#ran-booster-repository-name-error a[data-ran-booster-credential-return-link="add"]'
		);
		await expect(addCredentialLink).toBeVisible({ timeout: 10_000 });
		await expect(addCredentialLink).toHaveText('add a credential');
		const addHref = await addCredentialLink.getAttribute('href');
		expect(addHref || '').toContain('tab=gh');
		expect(addHref || '').toContain('view=credentials');
		expect(addHref || '').toContain('add_credential=1');

		// 2f. S5: Close while loading must clear inFlight, and retyping B while A is pending must fire B on Enter.
		let markSlowBrowseStarted;
		const slowBrowseStarted = new Promise((resolve) => {
			markSlowBrowseStarted = resolve;
		});
		let releaseSlowBrowse;
		let slowBrowsePending = false;
		let markSlowRepoAStarted;
		const slowRepoAStarted = new Promise((resolve) => {
			markSlowRepoAStarted = resolve;
		});
		let releaseSlowRepoA;
		let slowRepoAPending = false;
		await page.unrouteAll({ behavior: 'ignoreErrors' });
		await page.route('**/wp-admin/admin-ajax.php', async (route) => {
			const body = route.request().postData() || '';
			if (
				body.includes('action=ran_booster_list_repositories') &&
				body.includes('mode=public') &&
				!slowBrowsePending
			) {
				slowBrowsePending = true;
				markSlowBrowseStarted();
				await new Promise((resolve) => {
					releaseSlowBrowse = resolve;
				});
			} else if (
				body.includes('action=ran_booster_list_repositories') &&
				body.includes(
					`repository=${encodeURIComponent(PLUGIN_REPO)}`
				) &&
				!slowRepoAPending
			) {
				slowRepoAPending = true;
				markSlowRepoAStarted();
				await new Promise((resolve) => {
					releaseSlowRepoA = resolve;
				});
			}
			await route.continue();
		});

		// (a) Enter on owner -> Close while loading -> type repo -> Enter fires cleanly.
		await repoInput.fill('e2e-fixtures');
		await repoInput.press('Enter');
		await slowBrowseStarted;
		await expect(pickerPanel).toBeVisible();
		await pickerPanel
			.locator('.ran-booster-repository-picker__close')
			.click();
		await expect(pickerPanel).toBeHidden();
		await repoInput.fill(SECOND_REPO);
		await repoInput.press('Enter');
		await expect(
			page.locator('#ran-booster-repository-lookup-status')
		).toContainText('Repository found.', { timeout: 10_000 });
		releaseSlowBrowse?.();

		// (b) Enter on A -> retype B while A is pending -> Enter fires B and renders cleanly.
		await repoInput.fill(PLUGIN_REPO);
		await repoInput.press('Enter');
		await slowRepoAStarted;
		await expect(
			page.locator('#ran-booster-repository-lookup-status')
		).toContainText('Checking repository');
		await repoInput.fill(SECOND_REPO);
		await repoInput.press('Enter');
		await expect(
			page.locator('#ran-booster-repository-lookup-status')
		).toContainText('Repository found.', { timeout: 10_000 });
		releaseSlowRepoA?.();

		await scanBoosterAccessibility(page, {
			journey: 'J16',
			state: 'install-after-enter-to-lookup',
			media: 'reduced-motion',
		});

		// 2g. S4: Non-Booster HTML (503 <meta>, 504 nginx, 500 WP critical error) routes to Booster error notices on both repo and branch lookups.
		await page.unrouteAll({ behavior: 'ignoreErrors' });
		let nonBoosterMode = '503';
		await page.route('**/wp-admin/admin-ajax.php', async (route) => {
			const body = route.request().postData() || '';
			if (
				body.includes('action=ran_booster_list_repositories') ||
				body.includes('action=ran_booster_lookup_branch')
			) {
				if (nonBoosterMode === '503') {
					await route.fulfill({
						status: 503,
						contentType: 'text/html',
						body: '<meta http-equiv="refresh" content="5">',
					});
					return;
				}
				if (nonBoosterMode === '504') {
					await route.fulfill({
						status: 504,
						contentType: 'text/html',
						body: '<html><body><h1>504 Gateway Time-out</h1></body></html>',
					});
					return;
				}
				if (nonBoosterMode === '500') {
					await route.fulfill({
						status: 500,
						contentType: 'text/html',
						body: '<html><body><p>There has been a critical error on this website.</p></body></html>',
					});
					return;
				}
			}
			await route.continue();
		});

		// Branch lookup non-Booster HTML must also fall back to Booster error copy instead of injecting raw HTML
		// (tested while SECOND_REPO is found and the Branch source controls are enabled).
		nonBoosterMode = '500';
		const branchLabel = page.locator(
			'label[for="ran-booster-source-tab-branch"]'
		);
		if (await branchLabel.isVisible().catch(() => false)) {
			await branchLabel.click();
		}
		const branchLookupBtn = page.locator(
			'[data-ran-booster-branch-lookup]'
		);
		if (!(await branchLookupBtn.isVisible().catch(() => false))) {
			await page
				.locator(
					'[data-ran-booster-ui-disclosure="package-branch-advanced"]'
				)
				.getByRole('button', {
					name: /Advanced: branch and subdirectory/i,
				})
				.click();
		}
		await expect(branchLookupBtn).toBeVisible({ timeout: 10_000 });
		await branchLookupBtn.click();
		const branchStatus = page.locator(
			'[data-ran-booster-branch-lookup-status]'
		);
		await expect(branchStatus).toBeVisible({ timeout: 10_000 });
		await expect(branchStatus).toContainText(
			'The branch could not be checked. Try again later.'
		);
		await expect(branchStatus).not.toContainText('critical error');

		for (const badStatus of ['503', '504', '500']) {
			nonBoosterMode = badStatus;
			await repoInput.fill(PLUGIN_REPO);
			await repoInput.press('Enter');
			const lookupErrorNotice = page.locator(
				'#ran-booster-repository-lookup-status .ran-booster-repository-lookup__error-notice'
			);
			await expect(lookupErrorNotice).toBeVisible({ timeout: 10_000 });
			await expect(lookupErrorNotice).toContainText(
				'Repository lookup failed. Please try again.'
			);
			await expect(lookupErrorNotice).not.toContainText(
				'504 Gateway Time-out'
			);
			await expect(lookupErrorNotice).not.toContainText('critical error');
		}

		await page.unrouteAll({ behavior: 'ignoreErrors' });
		// Expected 404/500/503/504 network console entries occur in 2e/2g; assert zero uncaught JS pageerrors.
		expect(errors.pageErrors).toEqual([]);
	});

	test('3. #998: Success PRG strips URL and does not replay on reload; failure PRG survives reload', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		// 3a. Success PRG via Package Edit Save (routes through HX-Redirect full PRG).
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(PLUGIN_FILE)}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page.locator('#ran-booster-package-settings-save').click();
		await expect(page.locator('.ran-booster-snackbar').first()).toBeVisible(
			{
				timeout: 15_000,
			}
		);
		await expect
			.poll(() =>
				new URL(page.url()).searchParams.has('ran_booster_result')
			)
			.toBe(false);

		// Reloading MUST NOT replay the success Snackbar.
		await page.reload({ waitUntil: 'domcontentloaded' });
		await page.waitForTimeout(400);
		await expect(page.locator('.ran-booster-snackbar')).toHaveCount(0);

		// 3b. Failure PRG (stale adoption token on Bulk Deactivate -> bulk_error) preserves URL params and STILL renders inline after reload.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page
			.locator(`input[type="checkbox"][value="${PLUGIN_FILE}"]`)
			.first()
			.check();
		await page
			.locator('input[name^="ran_booster[adoption_tokens]"]')
			.first()
			.evaluate((el) => {
				el.value = 'stale-token-j16';
			});
		await page
			.locator('#ran-booster-plugin-bulk-action')
			.selectOption('deactivate-plugins');
		await page.locator('[data-ran-booster-bulk-apply]').first().click();

		const inlineNotice = page.locator('[data-feedback-key="bulk_error"]');
		await expect(inlineNotice).toBeVisible({ timeout: 15_000 });
		expect(
			new URL(page.url()).searchParams.has('ran_booster_bulk_error')
		).toBe(true);

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(inlineNotice).toBeVisible({ timeout: 15_000 });
		expect(
			new URL(page.url()).searchParams.has('ran_booster_bulk_error')
		).toBe(true);

		await scanBoosterAccessibility(page, {
			journey: 'J16',
			state: 'failure-prg-persisted-across-reload',
			media: 'reduced-motion',
		});
		errors.assertClean();
	});

	test('4. #1284 + #1606 + #1994: In-place Logging capture & Download Blueprint toast; Transporter HTMX review and inline apply @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		const errors = trackBrowserErrors(page);
		const storageSnapshot = prepareCleanHarnessStorage(runtime, 'j16');
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		try {
			// 4a. Provision default storage so Logging Start/Stop capture is active, then verify 1-line success Snackbar.
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-settings`,
				{ waitUntil: 'domcontentloaded' }
			);
			const setupStorageButton = page.getByRole('button', {
				name: 'Set up default storage',
				exact: true,
			});
			if (await setupStorageButton.isVisible().catch(() => false)) {
				await setupStorageButton.click();
				await expect(
					page.getByText('Path configured').first()
				).toBeVisible({ timeout: 15_000 });
			}
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=troubleshooting`,
				{ waitUntil: 'domcontentloaded' }
			);
			await page
				.getByRole('link', { name: 'Logging', exact: true })
				.click();
			await expect(
				page.getByRole('heading', { name: 'Logging', level: 3 })
			).toBeVisible({ timeout: 15_000 });
			await page
				.getByRole('button', { name: /Start .*capture/i })
				.click();
			await expect(
				page
					.locator('.ran-booster-snackbar')
					.filter({ hasText: 'Temporary logging capture started.' })
			).toBeVisible({ timeout: 15_000 });

			await page.getByRole('button', { name: 'Stop capture' }).click();
			await expect(
				page
					.locator('.ran-booster-snackbar')
					.filter({ hasText: 'Temporary logging capture stopped.' })
			).toBeVisible({ timeout: 15_000 });

			await scanBoosterAccessibility(page, {
				journey: 'J16',
				state: 'logging-capture-snackbar',
				media: 'reduced-motion',
			});

			// 4b. Transporter hash deep-link safe fallback & expand/focus (#2879), Download Blueprint Snackbar, and HTMX review.
			const exportSection = page.locator(
				'#ran-booster-portability-export'
			);
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher`,
				{ waitUntil: 'domcontentloaded' }
			);
			await expect(
				page.locator('[data-portability-landing]')
			).toBeVisible();
			await expect(exportSection).toBeHidden();
			await expect(
				page.locator('#ran-booster-portability-import')
			).toBeHidden();

			await page.goto('about:blank');
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-export`,
				{ waitUntil: 'load' }
			);
			await expect(
				page.locator('[data-portability-landing]')
			).toBeHidden();
			await expect(exportSection).toBeVisible();
			await expect(
				page.locator('[data-portability-mode="export"]')
			).toHaveAttribute('aria-expanded', 'true');
			await expect(
				page.locator('#ran-booster-portability-export-heading')
			).toBeFocused();
			const [download] = await Promise.all([
				page.waitForEvent('download'),
				exportSection
					.getByRole('button', { name: 'Download Blueprint' })
					.click(),
			]);
			const zipPath = blueprintZipPath(runtime);
			await download.saveAs(zipPath);
			expect(fs.statSync(zipPath).size).toBeGreaterThan(0);

			await expect(
				page
					.locator('.ran-booster-snackbar')
					.filter({ hasText: /Blueprint download started\./ })
			).toBeVisible({ timeout: 15_000 });
			await expect(
				exportSection.locator('[data-portability-export-message]')
			).toBeHidden();

			// Switch to Open a Blueprint and verify HTMX review fragment renders the table.
			await page
				.getByRole('button', { name: /Open a Blueprint/i })
				.click();
			const importSection = page.locator(
				'#ran-booster-portability-import'
			);
			await importSection
				.locator('input[type="file"][name="blueprint"]')
				.setInputFiles(zipPath);
			await importSection
				.getByRole('button', { name: 'Review Blueprint' })
				.click();
			await expect(
				importSection.locator('[data-portability-review]')
			).toContainText(PLUGIN_NAME, { timeout: 15_000 });
			await expect(
				importSection.locator('[data-portability-row="0"]')
			).toHaveAttribute('data-portability-action', 'managed');

			await scanBoosterAccessibility(page, {
				journey: 'J16',
				state: 'transporter-htmx-review',
				media: 'reduced-motion',
			});
			errors.assertClean();

			// 4c. S6 (#954): Transporter Apply on HTTP 500 & dropped network preserves package name and reports 'unconfirmed' warning (never 'Package apply failed').
			unmanageSeededPlugin();
			await importSection
				.getByRole('button', { name: 'Review Blueprint' })
				.click();
			const rowCheckbox = importSection
				.locator('[data-portability-select]')
				.first();
			await expect(rowCheckbox).toBeVisible({ timeout: 15_000 });
			await expect(
				importSection.locator('[data-portability-row="0"]')
			).toHaveAttribute('data-portability-action', 'adopt');

			let applyFailMode = '500';
			await page.route('**/wp-admin/admin-ajax.php', async (route) => {
				const body = route.request().postData() || '';
				if (body.includes('ran_booster_apply_blueprint')) {
					if (applyFailMode === '500') {
						await route.fulfill({
							status: 500,
							contentType: 'text/html',
							body: '<html><body><p>There has been a critical error on this website.</p></body></html>',
						});
						return;
					}
					if (applyFailMode === 'drop') {
						await route.abort('failed');
						return;
					}
				}
				await route.continue();
			});

			const applyBtn = importSection.locator('[data-portability-apply]');
			for (const modeName of ['500', 'drop']) {
				applyFailMode = modeName;
				await expect(applyBtn).not.toHaveAttribute(
					'aria-busy',
					'true',
					{ timeout: 15_000 }
				);
				await expect(rowCheckbox).toBeVisible({ timeout: 15_000 });
				await rowCheckbox.check();
				await applyBtn.click();
				const unconfirmedNotice = importSection.locator(
					'[data-portability-apply-results] [data-portability-apply-status="unconfirmed"]'
				);
				await expect(unconfirmedNotice).toBeVisible({
					timeout: 15_000,
				});
				await expect(unconfirmedNotice).toContainText(PLUGIN_NAME);
				await expect(unconfirmedNotice).toContainText(
					'Booster could not confirm whether this package was applied.'
				);
				await expect(unconfirmedNotice).not.toContainText(
					'Package apply failed'
				);
			}

			await page.unrouteAll({ behavior: 'ignoreErrors' });

			// 4d. #1994: Real HTMX inline apply adopts the package, renders the mapped success notice, and refreshes the row to Already managed.
			await expect(applyBtn).not.toHaveAttribute('aria-busy', 'true', {
				timeout: 15_000,
			});
			await expect(rowCheckbox).toBeVisible({ timeout: 15_000 });
			await rowCheckbox.check();
			await applyBtn.click();
			await assertAdoptedNotice(importSection);
			await expect(
				importSection.locator('[data-portability-apply-results]')
			).toContainText('All selected changes were applied.', {
				timeout: 15_000,
			});
			await expect(
				importSection.locator('[data-portability-row="0"]')
			).toHaveAttribute('data-portability-action', 'managed', {
				timeout: 15_000,
			});

			expect(errors.pageErrors).toEqual([]);
			assertZeroBlockedOutbound();
		} finally {
			seedFixture();
			restoreHarnessStorage(storageSnapshot);
		}
	});

	test('5. #1606 + #1994: No-JS fallback for Install lookup and native Transporter preview and apply @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		try {
			await loginAsAdmin(page, runtime);

			// 5a. Install Plugin lookup without JS.
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
				{ waitUntil: 'domcontentloaded' }
			);
			await page
				.locator('#ran-booster-repository-name')
				.fill(PLUGIN_REPO);
			await page.locator('[data-ran-booster-repository-lookup]').click();
			await expect(
				page.locator('#ran-booster-repository-lookup-status')
			).toContainText('Repository found.', { timeout: 15_000 });

			// 5b. Native Transporter missing upload renders inline error without JS.
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-transporter`,
				{ waitUntil: 'domcontentloaded' }
			);
			const importSection = page.locator(
				'#ran-booster-portability-import'
			);
			const previewForm = importSection.locator(
				'form[data-portability-preview]'
			);
			await previewForm.evaluate((form) => {
				form.noValidate = true;
			});
			await previewForm
				.getByRole('button', { name: 'Review Blueprint' })
				.click();
			const previewNotice = importSection.locator(
				'#ran-booster-portability-import-preview-message'
			);
			await expect(previewNotice).toBeVisible({ timeout: 15_000 });
			await expect(previewNotice).toHaveAttribute('role', 'alert');
			await expect(previewNotice).toContainText(
				'Choose a valid Blueprint ZIP.'
			);

			// 5c. Native Transporter valid upload renders HTML review form and applies without JS.
			unmanageSeededPlugin();
			const zipPath = blueprintZipPath(runtime);
			expect(fs.existsSync(zipPath)).toBe(true);
			await previewForm
				.locator('input[type="file"][name="blueprint"]')
				.setInputFiles(zipPath);
			await previewForm
				.getByRole('button', { name: 'Review Blueprint' })
				.click();
			await expect(previewNotice).toContainText('Blueprint reviewed.', {
				timeout: 15_000,
			});

			const nativeApplyForm = importSection.locator(
				'form[data-portability-native-apply-form]'
			);
			await expect(nativeApplyForm).toBeVisible();
			await expect(
				nativeApplyForm.locator('[data-portability-row="0"]')
			).toHaveAttribute('data-portability-action', 'adopt');
			await expect(
				nativeApplyForm.locator('[data-portability-review]')
			).toContainText(PLUGIN_NAME);

			await nativeApplyForm
				.locator('input[name="selected_rows[]"][value="0"]')
				.check();
			await nativeApplyForm
				.locator('#ran-booster-portability-import-apply-file')
				.setInputFiles(zipPath);
			await nativeApplyForm
				.locator('[data-portability-native-apply-submit]')
				.click();
			await assertAdoptedNotice(importSection);

			errors.assertClean();
			assertZeroBlockedOutbound();
		} finally {
			seedFixture();
		}
	});

	test('6. #2706 + #998: Failed Release redirect keeps notice on GET reload, then failed Branch POST shows only Branch error and keeps Branch selected @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		const errors = trackBrowserErrors(page);
		const by = (s) => page.locator(s);
		const param = (k) => new URL(page.url()).searchParams.get(k);
		const badgeSel = (s) =>
			`[data-ran-booster-source-card="${s}"] [data-ran-booster-source-badge]`;
		const opts = { timeout: 15_000 };
		const createUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`;
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);
		await page.goto(createUrl, { waitUntil: 'domcontentloaded' });

		const form = by('#ran-booster-package-create-form');
		const statusEl = by('#ran-booster-repository-lookup-status');
		const releaseTab = by('#ran-booster-source-tab-release_asset');
		const branchTab = by('#ran-booster-source-tab-branch');
		const branchLabel = by('label[for="ran-booster-source-tab-branch"]');
		const installBtn = by('[data-ran-booster-install-submit="primary"]');
		const lookupReleases = async () => {
			await by('#ran-booster-repository-name').fill(SECOND_REPO);
			await by('[data-ran-booster-repository-lookup]').click();
			await expect(statusEl).toContainText('Repository found.', opts);
			await expect(releaseTab).toBeChecked();
		};

		// 6a. Fresh lookup auto-selects Releases; Release install fails (destination exists) and retains PRG params per #998.
		await lookupReleases();
		await installBtn.click();
		await expect(page).toHaveURL(/ran_booster_release_result=/, opts);
		const code = param('ran_booster_release_result');
		expect(Boolean(code) && param('ran_booster_release_success')).toBe('0');
		const releaseNotice = by(`[data-feedback-key="${code}"]`);
		await expect(releaseNotice).toBeVisible(opts);

		// 6b. #998: GET reload retains URL param & Release notice; form emits clean canonical action.
		await page.reload({ waitUntil: 'domcontentloaded' });
		expect(param('ran_booster_release_result')).toBe(code);
		await expect(releaseNotice).toBeVisible(opts);
		const action = (await form.getAttribute('action')) || '';
		expect(action).toContain('page=ran-booster-plugins-create');
		expect(action).not.toContain('ran_booster_release_');

		// 6c. Re-lookup, switch to Branch, submit failing Branch POST -> clean URL, only Branch error, Branch stays selected.
		await lookupReleases();
		await branchLabel.click();
		await Promise.all([
			page.waitForEvent('load', opts),
			installBtn.click(),
		]);

		await expect(form).toHaveAttribute('data-ran-booster-attempted', '');
		expect(param('ran_booster_release_result')).toBeNull();
		await expect(releaseNotice).toHaveCount(0);
		const errSel =
			'.wrap.ran-booster-admin .notice.notice-error:not([hidden])';
		await expect(by(errSel)).toHaveCount(1, opts);
		expect(await by('.ran-booster-snackbar').count()).toBeLessThanOrEqual(
			1
		);

		await expect(by(badgeSel('release_asset'))).toHaveText(
			'Available',
			opts
		);
		await expect(branchTab).toBeChecked();
		await expect(releaseTab).not.toBeChecked();
		await expect(by('[data-ran-booster-source-card="branch"]')).toHaveClass(
			/is-selected/
		);
		await expect(
			by('[data-ran-booster-source-card="release_asset"]')
		).not.toHaveClass(/is-selected/);
		await expect(by(badgeSel('branch'))).toBeHidden();

		await scanBoosterAccessibility(page, {
			journey: 'J16',
			state: 'branch-post-after-release-failure',
			media: 'reduced-motion',
		});
		// Intentional failing Branch POST returns HTTP 400; assert zero uncaught JS pageerrors.
		expect(errors.pageErrors).toEqual([]);
		assertZeroBlockedOutbound();
	});
});
