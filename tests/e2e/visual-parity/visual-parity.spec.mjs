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
const SAVED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_e2e_webhook_public_origin',
];

const FIXTURE_PLUGINS = [
	{ slug: 'e2e-vp-branch', id: '928941', mode: 'branch' },
	{ slug: 'e2e-vp-release', id: '928942', mode: 'release' },
	{ slug: 'e2e-vp-connect', id: '928943', mode: 'unmanaged' },
];

const MANAGED_DEFAULTS = {
	branch: { deploymentPolicy: 'manual' },
	release: {
		source: 'release_asset',
		sourceRevision: 2,
		releaseChannel: 'stable',
	},
};

function prepareCaptureOutputDir(env = process.env) {
	const mode = (env.RAN_VISUAL_MODE || '').trim();
	if (mode !== 'baseline' && mode !== 'current') {
		throw new Error('RAN_VISUAL_MODE must be "baseline" or "current".');
	}
	const dirs = resolveVisualDirs(env);
	const canon = wpEnv.resolveCanonicalPath;
	const within = wpEnv.isSameOrWithin;
	const root = canon(dirs.outputRoot);
	const isBaseline = mode === 'baseline';
	const rawTarget = isBaseline ? dirs.baselineDir : dirs.currentDir;
	const sibling = isBaseline ? dirs.currentDir : dirs.baselineDir;
	const stat = fs.lstatSync(rawTarget, { throwIfNoEntry: false });
	if (stat && (stat.isSymbolicLink() || !stat.isDirectory())) {
		throw new Error('Refusing symlink or non-directory capture output.');
	}
	const target = canon(rawTarget);
	if (!within(target, root) || within(root, target)) {
		throw new Error('Capture output dir escapes visual-parity root.');
	}
	const others = [sibling, dirs.diffDir, path.join(dirs.diffDir, 'overlays')];
	for (const other of others.map((dir) => canon(dir))) {
		if (within(target, other) || within(other, target)) {
			throw new Error('Capture output dir overlaps another parity dir.');
		}
	}
	fs.mkdirSync(target, { recursive: true });
	for (const name of fs.readdirSync(target)) {
		if (!/\.png$/i.test(name)) {
			continue;
		}
		if (!SAFE_PNG_NAME.test(name) || name.includes('..')) {
			throw new Error(`Refusing unsafe PNG entry: ${name}`);
		}
		const entry = path.join(target, name);
		const st = fs.lstatSync(entry);
		if (st.isSymbolicLink() || !st.isFile() || st.nlink > 1) {
			throw new Error(`Refusing non-regular or linked PNG: ${name}`);
		}
		fs.unlinkSync(entry);
	}
	return target;
}

async function maskDynamicDomText() {
	await document.fonts?.ready;
	window.scrollTo({ top: 0, left: 0, behavior: 'instant' });

	const portRe = /\b(?:127\.0\.0\.1|localhost):\d+\b/g;
	const dateRe = new RegExp(
		[
			'\\b[A-Z][a-z]+\\s+\\d{1,2},\\s+\\d{4}(?:\\s+\\d{1,2}:\\d{2}\\s*(?:am|pm)?)?',
			'\\d{4}-\\d{2}-\\d{2}(?:[ T]\\d{2}:\\d{2}(?::\\d{2})?)?',
			'\\d{1,2}:\\d{2}\\s*(?:am|pm)',
			'\\d+\\s+(?:sec|min|hour|day)s?\\s+ago\\b',
		].join('|'),
		'gi'
	);
	const versionRe = /\b\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?\b/g;
	const saved = [];
	const replaceProp = (target, prop, fn) => {
		const original = target[prop] || '';
		const masked = fn(original);
		if (masked !== original) {
			saved.push([target, prop, original]);
			target[prop] = masked;
		}
	};
	const maskText = (s) =>
		s
			.replace(portRe, '127.0.0.1:00000')
			.replace(dateRe, '2026-01-01 00:00');

	// NodeFilter.SHOW_TEXT === 4.
	const walker = document.createTreeWalker(document.body, 4);
	for (let node = walker.nextNode(); node; node = walker.nextNode()) {
		replaceProp(node, 'nodeValue', maskText);
	}
	for (const input of document.querySelectorAll('input, textarea')) {
		if (!/^(password|hidden|file)$/.test(input.type)) {
			replaceProp(input, 'value', maskText);
		}
	}
	const footerSel = '.ran-admin-shell-footer__plugin';
	for (const el of document.querySelectorAll(footerSel)) {
		replaceProp(el, 'textContent', (v) => v.replace(versionRe, '0.0.0'));
	}
	window.__ranRestoreVisualParityDom = () => {
		for (const [target, prop, original] of saved.reverse()) {
			target[prop] = original;
		}
	};
}

async function captureDesktopAndMobile(page, outputDir, stateId) {
	const options = {
		fullPage: true,
		animations: 'disabled',
		caret: 'hide',
		style: '#wpfooter,#wpadminbar .avatar{visibility:hidden!important}',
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
	FIXTURE_PLUGINS.forEach(({ slug, id, mode }, index) => {
		const repo = `e2e-fixtures/${slug}`;
		const extra = MANAGED_DEFAULTS[mode];
		const managedRow = extra
			? { repository: repo, providerRepositoryId: id, ...extra }
			: undefined;
		plugins.push({ slug, name: slug, repo, description, managedRow });
		zips.push({
			path: zipPaths[index],
			entryPath: `${slug}/${slug}.php`,
			name: slug,
			repo,
			version: '2.0.0',
			description,
		});
	});
	const seedPayload = { slugPattern: SLUG_PATTERN, plugins, zips };
	fixtures.seedDisposablePlugins(seedPayload, { runtime });
	const origin = 'https://webhook-vp.example.com';
	fixtures.mutateOwnedState(runtime, {
		setOptions: { ran_e2e_webhook_public_origin: origin },
	});

	const repositories = {};
	FIXTURE_PLUGINS.forEach(({ slug, id }, index) => {
		const repo = `e2e-fixtures/${slug}`;
		const relId = 801 + index;
		const zipPath = zipPaths[index];
		const asset = fixtures.buildReleaseAssetDescriptor({
			id: relId,
			repo,
			zipPath,
		});
		repositories[repo] = fixtures.buildStubRepository({
			id,
			slug,
			repo,
			branches: { main: { sha: 'a'.repeat(40), zip_path: zipPath } },
			releases: [
				{
					id: relId,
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
	const user = { login: 'e2e-bot', fixture: 'vp-user', status: 200 };
	const manifest = { user, repositories, raw_downloads: {} };
	session.writeStubManifest(manifest, runtime);
}

test('captures 38 desktop and mobile visual parity states', async ({
	page,
}) => {
	test.setTimeout(240_000);
	const runtime = wpEnv.readRuntimeState();
	expect(
		wpEnv.isHarnessOwnedSite(runtime),
		'Visual-parity suite requires a harness-owned site (refusing silent skip).'
	).toBe(true);

	const outputDir = prepareCaptureOutputDir();
	const slugs = FIXTURE_PLUGINS.map((f) => f.slug);
	const zipPaths = slugs.map((s) =>
		path.join(runtime.fixturesDir, `${s}-2.0.0.zip`)
	);
	const blueprintZip = path.join(runtime.scratchDir, 'vp-blueprint.zip');
	const rtOpts = { runtime };
	const priorOptions = harness.snapshotOptions(SAVED_OPTIONS, rtOpts);
	const priorManifest = fixtures.snapshotStubManifest(runtime);

	const gotoBooster = (s = '') =>
		page.goto(`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster${s}`);
	const editPkg = (slug) => `-plugins&package=${slug}%2F${slug}.php`;
	const capture = (id) => captureDesktopAndMobile(page, outputDir, id);
	const shot = async (suffix, stateId) => {
		await gotoBooster(suffix);
		await capture(stateId);
	};
	const byCss = (selector) => page.locator(selector).first();
	const loc = (t) => (typeof t === 'string' ? byCss(t) : t);
	const byRole = (role, name, opts = {}) =>
		page.getByRole(role, { name, ...opts }).first();
	const clickButton = (name) => byRole('button', name).click();
	const clickLink = (name) => byRole('link', name, { exact: true }).click();
	const see = (target) => expect(loc(target)).toBeVisible();
	const hidden = (target) => expect(loc(target)).toBeHidden();
	const hasText = (t, text, opts) => expect(loc(t)).toContainText(text, opts);
	const expectH3 = (name) => see(byRole('heading', name, { level: 3 }));
	const closeOverlay = async (target) => {
		await page.keyboard.press('Escape');
		await hidden(target);
	};
	const dialog = byCss('[role="dialog"]');

	try {
		session.resetE2eLogs(runtime);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await session.loginAsAdmin(page, runtime);

		await shot('', 'onboarding');
		seedVisualParityFixtures(runtime, zipPaths);
		await shot('', 'overview');
		await shot('-plugins', 'managed-plugins');

		await gotoBooster('-plugins-create');
		await byCss('[data-ran-booster-connect-select]').selectOption(
			'e2e-vp-connect/e2e-vp-connect.php'
		);
		await byCss('[name="ran_booster[repository]"]').fill(
			'e2e-fixtures/e2e-vp-connect'
		);
		await clickButton(/Look up/i);
		const choice = byCss(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		await expect(choice).toBeEnabled();
		await byCss(
			'label[for="ran-booster-source-tab-release_asset"]'
		).click();
		const submit = byCss('[data-ran-booster-install-submit="primary"]');
		await expect(submit).toBeEnabled();
		await clickButton('About release installs');
		await see('.ran-booster-popover__popup');
		await capture('install-lookup-popover');

		await closeOverlay('.ran-booster-popover__popup');
		await submit.click();
		await see(dialog);
		await capture('install-connect-dialog');

		await shot(editPkg('e2e-vp-branch'), 'edit-branch-mode');

		await clickButton(/Switch to releases/i);
		await clickButton(/^(Check|Recheck)$/);
		const useReleases = byRole('button', 'Use releases');
		await see(useReleases);
		await expect(useReleases).toBeEnabled();
		await useReleases.click();
		await see(dialog);
		await capture('edit-switch-to-releases');

		await gotoBooster(editPkg('e2e-vp-release'));
		const candidateSel =
			'input[name="ran_booster_managed_release_candidate"]';
		await see(candidateSel);
		const toggle = byCss(
			'[data-ran-booster-ui-disclosure="package-release-readiness"] [role="button"]'
		);
		if ((await toggle.getAttribute('aria-expanded')) !== 'true') {
			await toggle.click();
		}
		await byCss('#ran-booster-release-readiness-check').click();
		await see('.ran-booster-snackbar');
		await byCss('.ran-booster-snackbar__dismiss').click();
		await hidden('.ran-booster-snackbar');
		await hasText('#ran-booster-release-readiness-status', '4 of 4 ready');
		await see(candidateSel);
		const reviewBtn = byCss('[data-ran-booster-managed-release-review]');
		await hasText(reviewBtn, '2.0.0');
		await capture('edit-release-track');

		await reviewBtn.click();
		await see(dialog);
		await expect(dialog).not.toContainText('Checking release…');
		await capture('edit-review-release');

		await closeOverlay(dialog);
		await clickButton(/Switch to branch/i);
		await byCss('#ran-booster-return-target-branch').fill('main');
		await clickButton('Check branch');
		const returnReview = byCss('[data-ran-booster-return-review]');
		await see(returnReview);
		await returnReview.click();
		await see(dialog);
		await capture('edit-switch-to-branch');

		await shot('&tab=gh&view=credentials', 'provider-credentials');

		await clickLink('Add credential');
		await see(dialog);
		await clickButton('Save credential');
		await see('#ran-booster-access-label-error');
		await capture('provider-add-credential-422');

		await shot('&tab=gh', 'provider-webhooks');

		await gotoBooster(
			'&tab=gh&view=overview&panel=repositories&repository=928941'
		);
		await byCss('[data-ran-booster-manual-setup-open]').click();
		await see(dialog);
		await see('[data-ran-booster-manual-setup-content]');
		await capture('provider-manual-setup');

		await shot('&tab=portability', 'transporter-chooser');

		await clickButton(/Create a Blueprint/i);
		await expectH3('Create a Blueprint');
		await capture('transporter-export');

		const [download] = await Promise.all([
			page.waitForEvent('download'),
			clickButton('Download Blueprint'),
		]);
		await download.saveAs(blueprintZip);
		await see('.ran-booster-snackbar');
		await byCss('.ran-booster-snackbar__dismiss').click();
		await hidden('.ran-booster-snackbar');
		await clickButton(/Open a Blueprint/i);
		const bpInput = page.getByLabel('Blueprint ZIP (required)');
		await bpInput.setInputFiles(blueprintZip);
		await clickButton('Review Blueprint');
		const previewMsg = '[data-portability-preview-message]';
		await hasText(previewMsg, 'Blueprint reviewed.', { timeout: 15_000 });
		await see('[data-portability-review] [data-portability-row]');
		await capture('transporter-review');

		await gotoBooster('-settings');
		await byRole('switch', /mutable releases/i).click();
		await see('.ran-booster-snackbar');
		await capture('settings-toast');

		await gotoBooster('&tab=troubleshooting');
		await clickLink('Diagnostics');
		await expectH3('Run diagnostics');
		await capture('troubleshooting-tabs');
	} finally {
		const rm = (fp) => fs.rmSync(fp, { force: true });
		const plugSpec = { slugPattern: SLUG_PATTERN, slugs };
		const cleanPlugs = () =>
			fixtures.cleanupDisposablePlugins(plugSpec, rtOpts);
		const restoreMf = () =>
			fixtures.restoreStubManifest(runtime, priorManifest);
		harness.runTeardownSteps([
			['blueprint-zip', () => rm(blueprintZip)],
			['fixture-zips', () => zipPaths.forEach(rm)],
			['disposable-plugins', cleanPlugs],
			['manifest', restoreMf],
			['options', () => harness.restoreOptions(priorOptions, rtOpts)],
		]);
	}
});
