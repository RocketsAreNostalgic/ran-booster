/**
 * On-demand 38-state same-machine visual-parity capture suite (#2894).
 *
 * Captures 19 representative Booster admin states across desktop (1280x800)
 * and mobile (390x844) viewports into the git-ignored `build/visual-parity`
 * directory resolved by `diff.mjs`. Never runs in default CI smoke/full tiers.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { VIEWPORTS } from '../helpers/geometry.mjs';
import * as harness from '../helpers/harness-state.mjs';
import * as fixtures from '../helpers/journey-fixtures.mjs';
import * as session from '../helpers/session.mjs';
import * as wpEnv from '../helpers/wp-env.mjs';
import { resolveVisualDirs } from './diff.mjs';

const SLUG_PATTERN = '/\\Ae2e-vp-[a-z0-9-]+\\z/';
const SAFE_PNG_NAME = /^[A-Za-z0-9][A-Za-z0-9._-]*\.png$/;

const FIXTURE_PLUGINS = [
	{ slug: 'e2e-vp-branch', repositoryId: '928941', mode: 'branch' },
	{ slug: 'e2e-vp-release', repositoryId: '928942', mode: 'release' },
	{ slug: 'e2e-vp-connect', repositoryId: '928943', mode: 'unmanaged' },
];

const MANAGED_ROW_BY_MODE = {
	branch: { deploymentPolicy: 'manual' },
	release: {
		source: 'release_asset',
		sourceRevision: 2,
		releaseChannel: 'stable',
	},
};

function resolveCaptureOutputDir(env = process.env) {
	const rawMode = (env.RAN_VISUAL_MODE || 'current').trim();
	if (rawMode !== 'baseline' && rawMode !== 'current') {
		throw new Error(`Unsupported RAN_VISUAL_MODE "${rawMode}".`);
	}
	const dirs = resolveVisualDirs(env);
	const canonicalRoot = wpEnv.resolveCanonicalPath(dirs.outputRoot);
	const rawTarget =
		rawMode === 'baseline' ? dirs.baselineDir : dirs.currentDir;
	const stat = fs.lstatSync(rawTarget, { throwIfNoEntry: false });
	if (stat && (stat.isSymbolicLink() || !stat.isDirectory())) {
		throw new Error('Refusing symlink or non-directory capture output.');
	}
	const canonicalTarget = wpEnv.resolveCanonicalPath(rawTarget);
	const isStrictlyNested =
		wpEnv.isSameOrWithin(canonicalTarget, canonicalRoot) &&
		!wpEnv.isSameOrWithin(canonicalRoot, canonicalTarget);
	if (!isStrictlyNested) {
		throw new Error('Capture output dir escapes visual-parity root.');
	}
	return canonicalTarget;
}

async function maskDynamicDomText() {
	await document.fonts?.ready;
	window.scrollTo({ top: 0, left: 0, behavior: 'instant' });

	const portPattern = /\b(?:127\.0\.0\.1|localhost):\d+\b/g;
	const datePattern = new RegExp(
		[
			'\\b[A-Z][a-z]+\\s+\\d{1,2},\\s+\\d{4}' +
				'(?:\\s+\\d{1,2}:\\d{2}\\s*(?:am|pm)?)?',
			'\\d{4}-\\d{2}-\\d{2}(?:[ T]\\d{2}:\\d{2}(?::\\d{2})?)?',
			'\\d{1,2}:\\d{2}\\s*(?:am|pm)',
			'\\d+\\s+(?:sec|min|hour|day)s?\\s+ago\\b',
		].join('|'),
		'gi'
	);
	const restorers = [];
	const maskProperty = (target, prop) => {
		const original = target[prop] || '';
		const masked = original
			.replace(portPattern, '127.0.0.1:00000')
			.replace(datePattern, '2026-01-01 00:00');
		if (masked !== original) {
			restorers.push(() => {
				target[prop] = original;
			});
			target[prop] = masked;
		}
	};

	const walker = document.createTreeWalker(
		document.body,
		window.NodeFilter.SHOW_TEXT
	);
	for (let node = walker.nextNode(); node; node = walker.nextNode()) {
		maskProperty(node, 'nodeValue');
	}
	const skippedTypes = new Set(['password', 'hidden', 'file']);
	for (const input of document.querySelectorAll('input, textarea')) {
		if (!skippedTypes.has(input.type)) {
			maskProperty(input, 'value');
		}
	}
	window.__ranRestoreVisualParityDom = () => {
		restorers.forEach((restore) => restore());
	};
}

async function captureDesktopAndMobile(page, outputDir, stateId) {
	const options = {
		fullPage: true,
		animations: 'disabled',
		caret: 'hide',
		style: '#wpfooter{visibility:hidden!important}',
	};
	for (const [viewportName, viewportSize] of Object.entries(VIEWPORTS)) {
		const fileName = `${stateId}-${viewportName}.png`;
		if (!SAFE_PNG_NAME.test(fileName) || fileName.includes('..')) {
			throw new Error(`Unsafe visual-parity filename: ${fileName}`);
		}
		await page.setViewportSize(viewportSize);
		await page.evaluate(maskDynamicDomText);
		await harness.waitForPaintSettle(page);
		try {
			await page.screenshot({
				...options,
				path: path.join(outputDir, fileName),
			});
		} finally {
			await page.evaluate(() => window.__ranRestoreVisualParityDom?.());
		}
	}
	await page.setViewportSize(VIEWPORTS.desktop);
}

function seedVisualParityFixtures(runtime, zipPaths) {
	const description = 'Visual parity fixture';
	const plugins = [];
	const zips = [];
	const repositories = {};

	FIXTURE_PLUGINS.forEach(({ slug, repositoryId, mode }, index) => {
		const repo = `e2e-fixtures/${slug}`;
		const pluginSpec = { slug, name: slug, repo, description };
		if (MANAGED_ROW_BY_MODE[mode]) {
			pluginSpec.managedRow = {
				repository: repo,
				providerRepositoryId: repositoryId,
				...MANAGED_ROW_BY_MODE[mode],
			};
		}
		plugins.push(pluginSpec);
		zips.push({
			path: zipPaths[index],
			entryPath: `${slug}/${slug}.php`,
			name: slug,
			repo,
			version: '2.0.0',
			description,
		});
	});

	fixtures.seedDisposablePlugins(
		{ slugPattern: SLUG_PATTERN, plugins, zips },
		{ runtime }
	);

	FIXTURE_PLUGINS.forEach(({ slug, repositoryId }, index) => {
		const repo = `e2e-fixtures/${slug}`;
		const id = 801 + index;
		const zipPath = zipPaths[index];
		const asset = fixtures.buildReleaseAssetDescriptor({
			id,
			repo,
			zipPath,
		});
		repositories[repo] = fixtures.buildStubRepository({
			id: repositoryId,
			slug,
			repo,
			branches: { main: { sha: 'a'.repeat(40), zip_path: zipPath } },
			releases: [
				{
					id,
					tag_name: 'v2.0.0',
					commit_sha: 'b'.repeat(40),
					draft: false,
					prerelease: false,
					immutable: true,
					published_at: '2026-11-22T00:00:00Z',
					html_url: `https://github.com/${repo}/releases/tag/v2.0.0`,
					assets: [asset],
				},
			],
		});
	});

	session.writeStubManifest(
		{
			user: { login: 'e2e-bot', fixture: 'vp-user', status: 200 },
			repositories,
			raw_downloads: {},
		},
		runtime
	);
}

test('captures 38 desktop and mobile visual parity states', async ({
	page,
}) => {
	test.setTimeout(240_000);
	const runtime = wpEnv.readRuntimeState();
	test.skip(
		!wpEnv.isHarnessOwnedSite(runtime),
		'Requires harness-owned site.'
	);

	const outputDir = resolveCaptureOutputDir();
	fs.rmSync(outputDir, { recursive: true, force: true });
	fs.mkdirSync(outputDir, { recursive: true });

	const slugs = FIXTURE_PLUGINS.map((fixture) => fixture.slug);
	const zipPaths = slugs.map((slug) =>
		path.join(runtime.fixturesDir, `${slug}-2.0.0.zip`)
	);
	const blueprintZip = path.join(runtime.scratchDir, 'vp-blueprint.zip');
	const priorOptions = harness.snapshotOptions(
		['ran_booster_general_settings'],
		{ runtime }
	);
	const priorManifest = fixtures.snapshotStubManifest(runtime);

	const gotoAdmin = (query) =>
		page.goto(`${runtime.baseUrl}/wp-admin/admin.php?${query}`);
	const capture = (stateId) =>
		captureDesktopAndMobile(page, outputDir, stateId);
	const gotoAndCapture = async (query, stateId) => {
		await gotoAdmin(query);
		await capture(stateId);
	};
	const byCss = (selector) => page.locator(selector).first();
	const byRole = (role, name, opts = {}) =>
		page.getByRole(role, { name, ...opts }).first();
	const clickButton = (name) => byRole('button', name).click();
	const clickLink = (name) => byRole('link', name, { exact: true }).click();
	const expectVisible = (locator) => expect(locator).toBeVisible();
	const expectH3 = (name) =>
		expectVisible(byRole('heading', name, { level: 3 }));
	const clickIfVisible = async (locator) => {
		if (await locator.isVisible().catch(() => false)) {
			await locator.click();
		}
	};
	const dialog = byCss('[role="dialog"]');

	try {
		session.resetE2eLogs(runtime);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await session.loginAsAdmin(page, runtime);

		await gotoAndCapture('page=ran-booster', 'onboarding');

		seedVisualParityFixtures(runtime, zipPaths);

		await gotoAndCapture('page=ran-booster', 'overview');
		await gotoAndCapture('page=ran-booster-plugins', 'managed-plugins');

		await gotoAdmin('page=ran-booster-plugins-create');
		await byCss('[data-ran-booster-connect-select]').selectOption(
			'e2e-vp-connect/e2e-vp-connect.php'
		);
		await byCss('[name="ran_booster[repository]"]').fill(
			'e2e-fixtures/e2e-vp-connect'
		);
		await clickButton(/Look up/i);
		const releaseChoice = byCss(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		await expect(releaseChoice).toBeEnabled();
		await releaseChoice.click();
		const installSubmit = byCss(
			'[data-ran-booster-install-submit="primary"]'
		);
		await expect(installSubmit).toBeEnabled();
		await clickButton('About release installs');
		await capture('install-lookup-popover');

		await page.keyboard.press('Escape');
		await installSubmit.click();
		await expectVisible(dialog);
		await capture('install-connect-dialog');

		await gotoAndCapture(
			'page=ran-booster-plugins&package=e2e-vp-branch%2Fe2e-vp-branch.php',
			'edit-branch-mode'
		);

		await clickButton(/Switch to releases/i);
		await clickButton(/^(Check|Recheck)$/);
		const useReleases = byRole('button', 'Use releases');
		await expectVisible(useReleases);
		await expect(useReleases).toBeEnabled();
		await useReleases.click();
		await expectVisible(dialog);
		await capture('edit-switch-to-releases');

		await gotoAdmin(
			'page=ran-booster-plugins&package=e2e-vp-release%2Fe2e-vp-release.php'
		);
		const candidateRadio = byCss(
			'input[name="ran_booster_managed_release_candidate"]'
		);
		await expectVisible(candidateRadio);
		const readinessToggle = byCss(
			'[data-ran-booster-ui-disclosure="package-release-readiness"] ' +
				'.ran-booster-ui-disclosure__header>[role="button"]'
		);
		if ((await readinessToggle.getAttribute('aria-expanded')) !== 'true') {
			await readinessToggle.click();
		}
		await byCss('#ran-booster-release-readiness-check').click();
		await expectVisible(byCss('.ran-booster-snackbar'));
		await byCss('.ran-booster-snackbar__dismiss').click();
		await expect(byCss('.ran-booster-snackbar')).toBeHidden();
		await expect(
			byCss('#ran-booster-release-readiness-status')
		).toContainText('4 of 4 ready');
		await expectVisible(candidateRadio);
		const reviewButton = byCss('[data-ran-booster-managed-release-review]');
		await expect(reviewButton).toContainText('2.0.0');
		await capture('edit-release-track');

		await reviewButton.click();
		await expectVisible(dialog);
		await expect(dialog).not.toContainText('Checking release…');
		await capture('edit-review-release');

		await page.keyboard.press('Escape');
		await clickButton(/Switch to branch/i);
		await byCss('#ran-booster-return-target-branch').fill('main');
		await clickButton('Check branch');
		const returnReview = byCss('[data-ran-booster-return-review]');
		await expectVisible(returnReview);
		await returnReview.click();
		await expectVisible(dialog);
		await capture('edit-switch-to-branch');

		await gotoAndCapture(
			'page=ran-booster&tab=gh&view=credentials',
			'provider-credentials'
		);

		await clickLink('Add credential');
		await expectVisible(dialog);
		await clickButton('Save credential');
		await expectVisible(byCss('#ran-booster-access-label-error'));
		await capture('provider-add-credential-422');

		await gotoAndCapture('page=ran-booster&tab=gh', 'provider-webhooks');

		await gotoAdmin(
			'page=ran-booster&tab=gh&view=repository&repository=928941'
		);
		await clickIfVisible(byRole('button', /Manual setup/i));
		await capture('provider-manual-setup');

		await gotoAndCapture(
			'page=ran-booster&tab=portability',
			'transporter-chooser'
		);

		await clickButton(/Create a Blueprint/i);
		await expectH3('Create a Blueprint');
		await capture('transporter-export');

		const [download] = await Promise.all([
			page.waitForEvent('download'),
			clickButton('Download Blueprint'),
		]);
		await download.saveAs(blueprintZip);
		await clickButton(/Open a Blueprint/i);
		await page
			.getByLabel('Blueprint ZIP (required)')
			.setInputFiles(blueprintZip);
		await clickButton('Review Blueprint');
		await expectVisible(byCss('[data-portability-preview-message]'));
		await capture('transporter-review');

		await gotoAdmin('page=ran-booster-settings');
		await byRole(
			'switch',
			'Allow automatic updates from mutable releases'
		).click();
		await expectVisible(byCss('.ran-booster-snackbar'));
		await capture('settings-toast');

		await gotoAdmin('page=ran-booster&tab=troubleshooting');
		await clickLink('Diagnostics');
		await expectH3('Run diagnostics');
		await capture('troubleshooting-tabs');
	} finally {
		const rmFile = (filePath) => fs.rmSync(filePath, { force: true });
		const cleanupPlugins = () =>
			fixtures.cleanupDisposablePlugins(
				{ slugPattern: SLUG_PATTERN, slugs },
				{ runtime }
			);
		const restoreManifest = () =>
			fixtures.restoreStubManifest(runtime, priorManifest);
		const restoreOpts = () =>
			harness.restoreOptions(priorOptions, { runtime });
		harness.runTeardownSteps([
			['blueprint-zip', () => rmFile(blueprintZip)],
			['fixture-zips', () => zipPaths.forEach(rmFile)],
			['disposable-plugins', cleanupPlugins],
			['stub-manifest', restoreManifest],
			['options', restoreOpts],
		]);
	}
});
