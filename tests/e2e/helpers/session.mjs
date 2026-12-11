/**
 * WordPress admin session, human click-path navigation, stub manifest, and
 * WP-CLI durable readback helpers for Playwright E2E journeys.
 */

import { expect } from '@playwright/test';
import fs from 'node:fs';
import { readRuntimeState, runWpCli } from './wp-env.mjs';

/**
 * Attach pageerror and console error listeners that fail fast on runtime bugs.
 *
 * Callers testing intentional 4xx/5xx error paths (such as an invalid branch
 * lookup returning HTTP 404 from admin-ajax.php) can register an expected
 * status via `expectHttpErrorStatus(404)` so Chromium's network resource error
 * for that exact intentional probe is accounted for while all other console
 * errors still fail.
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {{ pageErrors: string[], consoleErrors: string[], expectHttpErrorStatus: (status: number) => void, assertClean: () => void }} Browser error tracker handle.
 */
export function trackBrowserErrors(page) {
	const pageErrors = [];
	const consoleErrors = [];
	const expectedStatuses = new Map();

	page.on('pageerror', (error) => {
		pageErrors.push(error.message || String(error));
	});
	page.on('console', (message) => {
		if (message.type() !== 'error') {
			return;
		}
		const text = message.text();
		const statusMatch = text.match(/responded with a status of (\d{3})/);
		if (statusMatch) {
			const code = Number(statusMatch[1]);
			const remaining = expectedStatuses.get(code) || 0;
			if (remaining > 0) {
				expectedStatuses.set(code, remaining - 1);
				return;
			}
		}
		consoleErrors.push(text);
	});

	return {
		pageErrors,
		consoleErrors,
		expectHttpErrorStatus(status) {
			expectedStatuses.set(
				status,
				(expectedStatuses.get(status) || 0) + 1
			);
		},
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
 * locators only.
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {Promise<void>}
 */
export async function loginAsAdmin(page) {
	const { baseUrl, adminUser, adminPassword } = readRuntimeState();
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
 * Reset the stub, intercept, and mail JSONL journals ahead of a journey.
 */
export function resetE2eLogs() {
	const { stubLogPath, interceptLogPath, mailLogPath } = readRuntimeState();
	fs.writeFileSync(stubLogPath, '', 'utf8');
	fs.writeFileSync(interceptLogPath, '', 'utf8');
	fs.writeFileSync(mailLogPath, '', 'utf8');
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
 * Read parsed JSONL entries from stub, intercept, and mail logs.
 *
 * @return {{ stub: Object[], intercept: Object[], blockedOutbound: Object[], mail: Object[] }} Parsed E2E network and mail journals.
 */
export function readE2eLogs() {
	const { stubLogPath, interceptLogPath, mailLogPath } = readRuntimeState();
	const stub = parseJsonl(stubLogPath);
	const intercept = parseJsonl(interceptLogPath);
	const blockedOutbound = intercept.filter(
		(entry) => entry.kind === 'blocked_outbound'
	);
	const mail = parseJsonl(mailLogPath);
	return { stub, intercept, blockedOutbound, mail };
}

/**
 * Assert that zero unhandled outbound HTTP calls escaped or were blocked.
 *
 * @return {{ stub: Object[], intercept: Object[], blockedOutbound: Object[], mail: Object[] }} Verified E2E network and mail journals.
 */
export function assertZeroBlockedOutbound() {
	const logs = readE2eLogs();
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

function parseJsonl(filePath) {
	if (!filePath || !fs.existsSync(filePath)) {
		return [];
	}
	return fs
		.readFileSync(filePath, 'utf8')
		.split('\n')
		.map((line) => line.trim())
		.filter(Boolean)
		.map((line) => JSON.parse(line));
}
