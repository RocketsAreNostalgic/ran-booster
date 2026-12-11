/**
 * Playwright configuration for RAN Booster browser journey tests (#1046).
 *
 * Uses a single worker against one disposable WordPress + MySQL instance with
 * deterministic loopback provider stubbing. Supports four project tiers:
 * chromium-smoke, chromium-nojs-smoke, chromium-full, and chromium-nojs.
 */

import { defineConfig, devices } from '@playwright/test';

const artifactsDir = process.env.RAN_E2E_ARTIFACTS_DIR || 'test-results';

export default defineConfig({
	testDir: './tests/e2e/journeys',
	fullyParallel: false,
	forbidOnly: Boolean(process.env.CI),
	retries: process.env.CI ? 1 : 0,
	workers: 1,
	timeout: 60_000,
	expect: {
		timeout: 10_000,
	},
	outputDir: artifactsDir,
	reporter: process.env.CI
		? [['list'], ['junit', { outputFile: `${artifactsDir}/junit.xml` }]]
		: [['list']],
	globalSetup: './tests/e2e/helpers/global-setup.mjs',
	globalTeardown: './tests/e2e/helpers/global-teardown.mjs',
	use: {
		viewport: { width: 1280, height: 800 },
		// Never persist raw Playwright traces containing auth cookies, nonces, or headers.
		trace: 'off',
		screenshot: 'only-on-failure',
		video: 'off',
	},
	projects: [
		{
			name: 'chromium-smoke',
			grep: /@smoke/,
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 800 },
				javaScriptEnabled: true,
			},
		},
		{
			name: 'chromium-nojs-smoke',
			grep: /@nojs-smoke/,
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 800 },
				javaScriptEnabled: false,
			},
		},
		{
			name: 'chromium-full',
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 800 },
				javaScriptEnabled: true,
			},
		},
		{
			name: 'chromium-nojs',
			grep: /@nojs/,
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 800 },
				javaScriptEnabled: false,
			},
		},
	],
});
