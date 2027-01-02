/**
 * Playwright configuration for RAN Booster browser journey tests (#1046).
 *
 * Uses a single worker against one disposable WordPress + MySQL instance with
 * deterministic loopback provider stubbing. Supports four journey project tiers
 * (chromium-smoke, chromium-nojs-smoke, chromium-full, chromium-nojs) plus the
 * on-demand chromium-degraded-screens and chromium-visual-parity suites.
 */

import path from 'node:path';
import { defineConfig, devices } from '@playwright/test';
import {
	assertSafeStateFilePath,
	DEFAULT_ARTIFACTS_DIR,
	STATE_FILE,
} from './tests/e2e/helpers/wp-env.mjs';

const outputDir = DEFAULT_ARTIFACTS_DIR;

// Fail closed during config load BEFORE Playwright clears outputDir on startup.
assertSafeStateFilePath(STATE_FILE, outputDir);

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
	outputDir,
	reporter: process.env.CI
		? [
				['list'],
				['junit', { outputFile: path.join(outputDir, 'junit.xml') }],
			]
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
			grepInvert: /@nojs/,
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
			grepInvert: /@nojs/,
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
		{
			name: 'chromium-degraded-screens',
			testDir: './tests/e2e/degraded-screens',
			testMatch: /.*\.spec\.mjs$/,
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 800 },
				javaScriptEnabled: true,
			},
		},
		{
			name: 'chromium-visual-parity',
			testDir: './tests/e2e/visual-parity',
			testMatch: /.*\.spec\.mjs$/,
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 800 },
				javaScriptEnabled: true,
			},
		},
	],
});
