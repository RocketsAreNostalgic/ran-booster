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
 * @param {import('@playwright/test').Page} page      Active Playwright page.
 * @param {Object|null}                     [runtime] Optional pinned runtime descriptor.
 * @return {Promise<void>} Resolves once the WordPress admin sidebar is visible.
 */
export async function loginAsAdmin(page, runtime = null) {
	const { baseUrl } = runtime ?? readRuntimeState();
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
 *
 * @param {Object|null} [runtime=null] Optional pinned runtime descriptor.
 */
export function resetE2eLogs(runtime = null) {
	const { stubLogPath, interceptLogPath, mailLogPath, heartbeatFilePath } =
		runtime ?? readRuntimeState();
	fs.writeFileSync(stubLogPath, '', 'utf8');
	fs.writeFileSync(interceptLogPath, '', 'utf8');
	fs.writeFileSync(mailLogPath, '', 'utf8');
	fs.writeFileSync(heartbeatFilePath, '0\n', 'utf8');
}

/**
 * Atomically replace the provider stub manifest JSON consumed by
 * provider-stub-router.php.
 *
 * @param {Object}      manifest       Repository and raw-download fixture map.
 * @param {Object|null} [runtime=null] Optional pinned runtime descriptor.
 */
export function writeStubManifest(manifest, runtime = null) {
	const { stubManifestPath } = runtime ?? readRuntimeState();
	const tmpPath = `${stubManifestPath}.tmp`;
	fs.writeFileSync(tmpPath, JSON.stringify(manifest, null, 2), 'utf8');
	fs.renameSync(tmpPath, stubManifestPath);
}

/**
 * Read parsed JSONL entries from stub, intercept, and mail logs alongside the
 * positive MU-plugin heartbeat count.
 *
 * @param {Object|null} [runtime=null] Optional pinned runtime descriptor.
 * @return {{ stub: Object[], intercept: Object[], blockedOutbound: Object[], mail: Object[], heartbeatCount: number }} Parsed E2E network, mail, and heartbeat state.
 */
export function readE2eLogs(runtime = null) {
	const { stubLogPath, interceptLogPath, mailLogPath, heartbeatFilePath } =
		runtime ?? readRuntimeState();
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
 * Assert that the fail-closed WordPress HTTP API interceptor MU-plugin
 * (e2e-http-intercept.php) actually ran during the journey (heartbeat > 0 and
 * journal files exist) and blocked zero outbound WordPress HTTP API calls.
 *
 * @param {Object|null} [runtime=null] Optional pinned runtime descriptor.
 * @return {{ stub: Object[], intercept: Object[], blockedOutbound: Object[], mail: Object[], heartbeatCount: number }} Verified E2E network and mail journals.
 */
export function assertZeroBlockedOutbound(runtime = null) {
	const logs = readE2eLogs(runtime);
	expect(
		logs.heartbeatCount,
		'Expected the fail-closed E2E HTTP interceptor MU-plugin to boot at least once during the journey.'
	).toBeGreaterThan(0);
	expect(
		logs.blockedOutbound,
		`Blocked outbound WordPress HTTP API requests detected: ${JSON.stringify(logs.blockedOutbound)}`
	).toEqual([]);
	return logs;
}

/**
 * Capture the current byte offset of the self-bootstrapped WordPress PHP server
 * log so a journey can verify zero new PHP errors or warnings were emitted.
 *
 * @param {Object|null} [runtime=null] Optional pinned runtime descriptor.
 * @return {number} Current byte size of wp-server.log, or 0 when unavailable.
 */
export function capturePhpLogOffset(runtime = null) {
	const { wpServerLogPath } = runtime ?? readRuntimeState();
	if (!wpServerLogPath || !fs.existsSync(wpServerLogPath)) {
		return 0;
	}
	return fs.statSync(wpServerLogPath).size;
}

const PHP_DIAGNOSTIC_PATTERN =
	/\bPHP\s+(Fatal error|Parse error|Warning|Notice|Deprecated|Recoverable fatal error):|Uncaught\s+(?:Error|Exception|TypeError|ValueError|RuntimeException)\b/i;

/**
 * Assert zero PHP errors/warnings in the active page DOM and in any new lines
 * written to wp-server.log since logOffset. Failure messages classify matches
 * by diagnostic kind without printing raw filesystem paths or secret payloads.
 *
 * @param {import('@playwright/test').Page} page                Active Playwright page.
 * @param {Object}                          [options]           Optional server-log window and pinned runtime.
 * @param {number}                          [options.logOffset] Byte offset captured before the journey.
 * @param {Object|null}                     [options.runtime]   Optional pinned runtime descriptor.
 * @return {Promise<void>} Resolves when no PHP diagnostics are found.
 */
export async function assertNoPhpErrors(
	page,
	{ logOffset = 0, runtime = null } = {}
) {
	const pageDiagnostics = await page.evaluate(() => {
		const text = document.body?.innerText || '';
		const patterns = [
			['fatal_error', /\bFatal error:/i],
			['parse_error', /\bParse error:/i],
			['php_warning', /\bWarning:\s+.*\sin\s+\S+\son\s+line\s+\d+/i],
			['php_notice', /\bNotice:\s+.*\sin\s+\S+\son\s+line\s+\d+/i],
			[
				'php_deprecated',
				/\bDeprecated:\s+.*\sin\s+\S+\son\s+line\s+\d+/i,
			],
			['wp_db_error', /\bWordPress database error\b/i],
		];
		return patterns
			.filter(([, pattern]) => pattern.test(text))
			.map(([kind]) => kind);
	});

	expect(
		pageDiagnostics,
		`Unexpected PHP diagnostic(s) rendered in page HTML: ${pageDiagnostics.join(', ')}`
	).toEqual([]);

	const { wpServerLogPath } = runtime ?? readRuntimeState();
	if (!wpServerLogPath || !fs.existsSync(wpServerLogPath)) {
		return;
	}

	const buf = fs.readFileSync(wpServerLogPath);
	const slice = buf
		.subarray(Math.min(logOffset, buf.length))
		.toString('utf8');
	const matchedKinds = slice
		.split('\n')
		.map((line) => line.match(PHP_DIAGNOSTIC_PATTERN))
		.filter(Boolean)
		.map((match) => match[0].trim());

	expect(
		matchedKinds,
		`Unexpected PHP server log diagnostic(s): ${matchedKinds.join(', ')}`
	).toEqual([]);
}

/**
 * Execute PHP code inside the disposable WordPress site via WP-CLI wp eval.
 *
 * Pass `options.runtime` to pin an already-verified runtime descriptor so
 * destructive setup/teardown calls can never silently redirect to a different
 * site if the shared runtime state file changes concurrently.
 *
 * @param {string}        phpCode           PHP source to evaluate.
 * @param {Object}        [envOverrides]    Optional non-sensitive environment variables for the eval process.
 * @param {Object}        [options]         Optional execution overrides.
 * @param {string|Buffer} [options.input]   Optional payload passed via stdin (`php://stdin`) instead of env/argv.
 * @param {Object|null}   [options.runtime] Optional pinned runtime descriptor (`wpPath`, `phpBin`, `wpCliBin`).
 * @return {string} Trimmed stdout.
 */
export function wpEval(phpCode, envOverrides = {}, options = {}) {
	const targetRuntime = options.runtime ?? readRuntimeState();
	if (
		!targetRuntime ||
		typeof targetRuntime.wpPath !== 'string' ||
		targetRuntime.wpPath.trim() === ''
	) {
		throw new Error('wpEval requires a valid runtime wpPath.');
	}
	const { wpPath, phpBin, wpCliBin } = targetRuntime;
	return runWpCli(wpPath, ['eval', phpCode], {
		phpBin,
		wpCliBin,
		env: envOverrides,
		...(options.input !== undefined && options.input !== null
			? { input: options.input }
			: {}),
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
