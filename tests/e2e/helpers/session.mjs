/**
 * WordPress admin session, human click-path navigation, stub manifest, and
 * WP-CLI durable readback helpers for Playwright E2E journeys.
 */

import { expect } from '@playwright/test';
import fs from 'node:fs';
import { readRuntimeState, runWpCli } from './wp-env.mjs';

/**
 * Attach strict pageerror and console error listeners that fail on any runtime
 * or network console error.
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {{ pageErrors: string[], consoleErrors: string[], assertClean: () => void }} Browser error tracker handle.
 */
export function trackBrowserErrors(page) {
	const pageErrors = [];
	const consoleErrors = [];

	page.on('pageerror', (error) => {
		pageErrors.push(error.message || String(error));
	});
	page.on('console', (message) => {
		if (message.type() === 'error') {
			consoleErrors.push(message.text());
		}
	});

	return {
		pageErrors,
		consoleErrors,
		assertClean() {
			expect(
				pageErrors,
				`Unexpected uncaught page errors: ${pageErrors.join(' | ')}`
			).toEqual([]);
			expect(
				consoleErrors,
				`Unexpected console errors: ${consoleErrors.join(' | ')}`
			).toEqual([]);
		},
	};
}

/**
 * Authenticate into WordPress admin through the real login form using semantic
 * locators only. Credentials are read strictly from process environment
 * variables (never persisted into runtime-state.json).
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {Promise<void>} Resolves once the WordPress admin sidebar is visible.
 */
export async function loginAsAdmin(page) {
	const { baseUrl } = readRuntimeState();
	const adminUser = process.env.RAN_E2E_ADMIN_USER || 'admin';
	const adminPassword = process.env.RAN_E2E_ADMIN_PASSWORD || 'admin';

	await page.goto(`${baseUrl}/wp-login.php`, {
		waitUntil: 'domcontentloaded',
	});

	await page.getByLabel('Username or Email Address').fill(adminUser);
	await page.getByLabel('Password', { exact: true }).fill(adminPassword);
	await page.getByRole('button', { name: 'Log In' }).click();

	await page.waitForURL(/\/wp-admin\/?/);
	await expect(
		page
			.locator('#adminmenu')
			.getByRole('link', { name: 'Booster', exact: true })
			.first()
	).toBeVisible();
}

/**
 * Navigate from WordPress admin to a Booster section via human click-paths
 * (WordPress admin sidebar -> Booster's section navigation or submenu).
 *
 * @param {import('@playwright/test').Page} page        Authenticated admin page.
 * @param {string}                          sectionName Exact visible section link name.
 * @return {Promise<void>} Resolves once navigation click is issued.
 */
export async function navigateToBoosterSection(page, sectionName) {
	const adminMenu = page.locator('#adminmenu');
	const boosterMenuLink = adminMenu
		.getByRole('link', { name: 'Booster', exact: true })
		.first();

	const sectionNav = page.getByRole('navigation', {
		name: 'Booster sections',
	});
	if (!(await sectionNav.isVisible().catch(() => false))) {
		await boosterMenuLink.click();
		await expect(sectionNav).toBeVisible();
	}

	if (sectionName === 'Overview') {
		const overviewLink = sectionNav.getByRole('link', {
			name: 'Overview',
			exact: true,
		});
		if (await overviewLink.isVisible().catch(() => false)) {
			await overviewLink.click();
		}
		return;
	}

	const navLink = sectionNav.getByRole('link', {
		name: sectionName,
		exact: true,
	});
	if (await navLink.isVisible().catch(() => false)) {
		await navLink.click();
		return;
	}

	const boosterMenu = page.locator('#toplevel_page_ran-booster');
	const submenuLink = boosterMenu
		.getByRole('link', { name: sectionName, exact: true })
		.first();
	await submenuLink.click();
}

/**
 * Reset the stub, intercept, mail, and MU-plugin heartbeat journals ahead of a
 * journey so each test observes positive interceptor execution for itself.
 */
export function resetE2eLogs() {
	const { stubLogPath, interceptLogPath, mailLogPath, heartbeatFilePath } =
		readRuntimeState();
	fs.writeFileSync(stubLogPath, '', 'utf8');
	fs.writeFileSync(interceptLogPath, '', 'utf8');
	fs.writeFileSync(mailLogPath, '', 'utf8');
	fs.writeFileSync(heartbeatFilePath, '0\n', 'utf8');
}

/**
 * Atomically replace the provider stub manifest JSON consumed by
 * provider-stub-router.php.
 *
 * @param {Object} manifest Repository and raw-download fixture map.
 */
export function writeStubManifest(manifest) {
	const { stubManifestPath } = readRuntimeState();
	const tmpPath = `${stubManifestPath}.tmp`;
	fs.writeFileSync(tmpPath, JSON.stringify(manifest, null, 2), 'utf8');
	fs.renameSync(tmpPath, stubManifestPath);
}

/**
 * Read parsed JSONL entries from stub, intercept, and mail logs alongside the
 * positive MU-plugin heartbeat count.
 *
 * @return {{ stub: Object[], intercept: Object[], blockedOutbound: Object[], mail: Object[], heartbeatCount: number }} Parsed E2E network, mail, and heartbeat state.
 */
export function readE2eLogs() {
	const { stubLogPath, interceptLogPath, mailLogPath, heartbeatFilePath } =
		readRuntimeState();
	const stub = parseRequiredJsonl(stubLogPath, 'stub');
	const intercept = parseRequiredJsonl(interceptLogPath, 'intercept');
	const blockedOutbound = intercept.filter(
		(entry) => entry.kind === 'blocked_outbound'
	);
	const mail = parseRequiredJsonl(mailLogPath, 'mail');

	expect(
		fs.existsSync(heartbeatFilePath),
		`E2E HTTP interceptor heartbeat file is missing: ${heartbeatFilePath}`
	).toBe(true);
	const heartbeatRaw = fs.readFileSync(heartbeatFilePath, 'utf8').trim();
	const heartbeatCount = /^\d+$/.test(heartbeatRaw)
		? Number.parseInt(heartbeatRaw, 10)
		: 0;

	return { stub, intercept, blockedOutbound, mail, heartbeatCount };
}

/**
 * Assert that the fail-closed HTTP interceptor actually ran during the journey
 * (heartbeat > 0 and journal files exist) and zero outbound calls were blocked.
 *
 * @return {{ stub: Object[], intercept: Object[], blockedOutbound: Object[], mail: Object[], heartbeatCount: number }} Verified E2E network and mail journals.
 */
export function assertZeroBlockedOutbound() {
	const logs = readE2eLogs();
	expect(
		logs.heartbeatCount,
		'Expected the fail-closed E2E HTTP interceptor MU-plugin to boot at least once during the journey.'
	).toBeGreaterThan(0);
	expect(
		logs.blockedOutbound,
		`Blocked outbound HTTP requests detected: ${JSON.stringify(logs.blockedOutbound)}`
	).toEqual([]);
	return logs;
}

/**
 * Execute PHP code inside the disposable WordPress site via WP-CLI wp eval.
 *
 * @param {string} phpCode        PHP source to evaluate.
 * @param {Object} [envOverrides] Optional environment variables for the eval process.
 * @return {string} Trimmed stdout.
 */
export function wpEval(phpCode, envOverrides = {}) {
	const { wpPath, phpBin, wpCliBin } = readRuntimeState();
	return runWpCli(wpPath, ['eval', phpCode], {
		phpBin,
		wpCliBin,
		env: envOverrides,
	});
}

function parseRequiredJsonl(filePath, label) {
	expect(
		Boolean(filePath && fs.existsSync(filePath)),
		`Expected E2E ${label} journal file to exist: ${filePath}`
	).toBe(true);
	return fs
		.readFileSync(filePath, 'utf8')
		.split('\n')
		.map((line) => line.trim())
		.filter(Boolean)
		.map((line) => JSON.parse(line));
}
