/**
 * Shared Playwright E2E journey fixture, custody, stub-manifest, and PHP seed
 * bridge helpers used across `tests/e2e/journeys/j01`–`j17`.
 *
 * Ownership & invariants:
 * - Bridges to `tests/e2e/support/e2e-seed-helpers.php` via WP-CLI `wp eval`
 *   passing all payloads (including synthetic secret comparison needles) over
 *   `php://stdin` JSON rather than argv/env.
 * - Preserves full owned-site custody (`buildOwnedSiteCustodyEnv`) and
 *   canonical non-symlink scratch/fixture path verification before any write.
 * - Pure one-way helpers: inputs in, results out; never mutates caller arrays
 *   or relaxes fail-closed teardown verification.
 */

import { expect } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
	assertNonNegativeSafeInt,
	buildOwnedSiteCustodyEnv,
	readMaxActivityId,
	restoreDeploymentWakeupCron,
	restoreOptions,
	runTeardownSteps,
	snapshotDeploymentWakeupCron,
	snapshotOptions,
} from './harness-state.mjs';
import { navigateToBoosterSection, wpEval } from './session.mjs';
import { readRuntimeState } from './wp-env.mjs';

const HELPERS_DIR = path.dirname(fileURLToPath(import.meta.url));
export const SEED_HELPERS_PHP_PATH = path.resolve(
	HELPERS_DIR,
	'../support/e2e-seed-helpers.php'
);

/**
 * Invoke a named action in `e2e-seed-helpers.php` via `wp eval`, transmitting
 * `payload` strictly over `php://stdin`.
 *
 * @param {string}      action            Seed helper action name.
 * @param {Object}      [payload={}]      JSON-serializable action payload.
 * @param {Object}      [options={}]      Execution overrides.
 * @param {Object|null} [options.runtime] Optional pinned runtime descriptor.
 * @param {boolean}     [options.custody] Attach verified `E2E_CUSTODY_*` env bindings.
 * @return {any} Decoded JSON response from PHP.
 */
export function runSeedHelper(
	action,
	payload = {},
	{ runtime = null, custody = false } = {}
) {
	const targetRuntime = runtime ?? (custody ? readRuntimeState() : null);
	const envOverrides = {
		E2E_SEED_HELPERS_FILE: SEED_HELPERS_PHP_PATH,
		E2E_SEED_ACTION: action,
		...(custody ? buildOwnedSiteCustodyEnv(targetRuntime) : {}),
	};
	const raw = wpEval(
		"require_once (string) getenv( 'E2E_SEED_HELPERS_FILE' ); RAN\\Tests\\E2E\\Support\\dispatch_seed_action( (string) getenv( 'E2E_SEED_ACTION' ) );",
		envOverrides,
		{
			...(targetRuntime ? { runtime: targetRuntime } : {}),
			input: JSON.stringify(payload),
		}
	);
	return raw === '' ? null : JSON.parse(raw);
}

export function sha256File(filePath) {
	return crypto
		.createHash('sha256')
		.update(fs.readFileSync(filePath))
		.digest('hex');
}

export function switchCheckTransients(packageType, identifier) {
	const md5 = (value) => crypto.createHash('md5').update(value).digest('hex');
	return [
		`ran_booster_check_off_${md5(`${packageType}\0${identifier}`)}`,
		`ran_booster_switch_check_${md5(`${packageType}\0${identifier}\0stable`)}`,
		`ran_booster_switch_check_${md5(`${packageType}\0${identifier}\0prerelease`)}`,
	];
}

function lstatIfExists(filePath) {
	try {
		return fs.lstatSync(filePath);
	} catch (error) {
		if (error && error.code === 'ENOENT') {
			return null;
		}
		throw error;
	}
}

function normalizePath(targetPath) {
	return process.platform === 'darwin' || process.platform === 'win32'
		? targetPath.toLowerCase()
		: targetPath;
}

function isSamePath(left, right) {
	return normalizePath(left) === normalizePath(right);
}

function isStrictlyWithin(candidate, container) {
	const rel = path.relative(
		normalizePath(container),
		normalizePath(candidate)
	);
	return (
		rel !== '' &&
		rel !== '..' &&
		!rel.startsWith(`..${path.sep}`) &&
		!path.isAbsolute(rel)
	);
}

function assertOwnedChildPath(rootDir, filePath, rootLabel, label) {
	const rootStat = lstatIfExists(rootDir);
	if (!rootStat || rootStat.isSymbolicLink() || !rootStat.isDirectory()) {
		throw new Error(
			`Refusing ${label}: ${rootLabel} is missing, symlinked, or not a directory.`
		);
	}
	const canonicalRoot = fs.realpathSync(rootDir);
	const resolvedFile = path.resolve(filePath);
	if (!isStrictlyWithin(resolvedFile, canonicalRoot)) {
		throw new Error(
			`Refusing ${label}: target path escaped verified ${rootLabel}.`
		);
	}
	let cursor = resolvedFile;
	let nearestExisting = null;
	for (;;) {
		const stat = lstatIfExists(cursor);
		if (stat) {
			if (stat.isSymbolicLink()) {
				throw new Error(
					`Refusing ${label}: symlink detected in target path.`
				);
			}
			if (nearestExisting === null) {
				nearestExisting = cursor;
			}
			if (isSamePath(cursor, canonicalRoot)) {
				break;
			}
		}
		const parent = path.dirname(cursor);
		if (parent === cursor) {
			throw new Error(
				`Refusing ${label}: path does not descend from verified ${rootLabel}.`
			);
		}
		cursor = parent;
	}
	const canonicalNearest = fs.realpathSync(nearestExisting);
	if (
		!isSamePath(canonicalNearest, canonicalRoot) &&
		!isStrictlyWithin(canonicalNearest, canonicalRoot)
	) {
		throw new Error(
			`Refusing ${label}: target path escaped verified ${rootLabel}.`
		);
	}
	return resolvedFile;
}

export function assertOwnedScratchFilePath(
	runtime,
	filePath,
	label = 'scratch write'
) {
	return assertOwnedChildPath(
		runtime.scratchDir,
		filePath,
		'scratchDir',
		label
	);
}

export function assertOwnedFixtureFilePath(
	runtime,
	filePath,
	label = 'fixture write'
) {
	assertOwnedChildPath(
		runtime.scratchDir,
		runtime.fixturesDir,
		'scratchDir',
		label
	);
	return assertOwnedChildPath(
		runtime.fixturesDir,
		filePath,
		'fixturesDir',
		label
	);
}

export function snapshotStubManifest(runtime) {
	const manifestPath = assertOwnedScratchFilePath(
		runtime,
		runtime.stubManifestPath,
		'manifest snapshot'
	);
	if (!fs.existsSync(manifestPath)) {
		return { exists: false, raw: null };
	}
	return { exists: true, raw: fs.readFileSync(manifestPath, 'utf8') };
}

export function restoreStubManifest(runtime, snapshot) {
	const manifestPath = assertOwnedScratchFilePath(
		runtime,
		runtime.stubManifestPath,
		'manifest restore'
	);
	if (!snapshot || !snapshot.exists) {
		fs.rmSync(manifestPath, { force: true });
		return;
	}
	const tmpPath = `${manifestPath}.tmp`;
	fs.writeFileSync(tmpPath, snapshot.raw, 'utf8');
	fs.renameSync(tmpPath, manifestPath);
}

export function readMaxPackageId(runtime) {
	const res = runSeedHelper(
		'read_max_id',
		{ table: 'packages' },
		{ runtime }
	);
	return assertNonNegativeSafeInt(res?.maxId, 'max managed package ID');
}

export function readMaxDeploymentAttemptId(runtime) {
	const res = runSeedHelper(
		'read_max_id',
		{ table: 'deployment_attempts' },
		{ runtime }
	);
	return assertNonNegativeSafeInt(res?.maxId, 'max deployment attempt ID');
}

export function seedDisposablePlugins(payload, { runtime = null } = {}) {
	return runSeedHelper('seed_disposable_plugins', payload, { runtime });
}

export function cleanupDisposablePlugins(payload, { runtime = null } = {}) {
	return runSeedHelper('cleanup_disposable_plugins', payload, { runtime });
}

export function seedOwnedPlugins(runtime, payload) {
	return runSeedHelper('seed_owned_plugins', payload, {
		runtime,
		custody: true,
	});
}

function assertZeroLeftoverRows(verification, label) {
	const errors = [];
	if (verification?.remainingPackages?.length > 0) {
		errors.push(
			`stray ${label} package rows: ${JSON.stringify(verification.remainingPackages)}`
		);
	}
	if (verification?.remainingAttempts?.length > 0) {
		errors.push(
			`stray ${label} deployment attempt rows: ${JSON.stringify(verification.remainingAttempts)}`
		);
	}
	if (errors.length > 0) {
		throw new Error(
			`Expected zero stray ${label} rows after teardown, found ${errors.join('; ')}`
		);
	}
}

function unlinkOwnedFixturePaths(runtime, zipPaths, label) {
	for (const zipPath of zipPaths) {
		const safePath = assertOwnedFixtureFilePath(
			runtime,
			zipPath,
			`${label} fixture cleanup`
		);
		fs.rmSync(safePath, { force: true });
	}
}

export function cleanupOwnedPlugins(
	runtime,
	payload,
	{ zipPaths = [], label = 'owned plugin' } = {}
) {
	if (payload.minPackageId !== undefined && payload.minPackageId !== null) {
		assertNonNegativeSafeInt(payload.minPackageId, 'minPackageId');
	}
	if (payload.minAttemptId !== undefined && payload.minAttemptId !== null) {
		assertNonNegativeSafeInt(payload.minAttemptId, 'minAttemptId');
	}
	unlinkOwnedFixturePaths(runtime, zipPaths, label);
	const verification = runSeedHelper('cleanup_owned_plugins', payload, {
		runtime,
		custody: true,
	});
	assertZeroLeftoverRows(verification, label);
}

export function assertNoThemeCollisions(runtime, slugPattern, slugs) {
	return runSeedHelper(
		'assert_no_theme_collisions',
		{ slugPattern, slugs },
		{ runtime, custody: true }
	);
}

export function seedOwnedThemes(runtime, payload) {
	return runSeedHelper('seed_owned_themes', payload, {
		runtime,
		custody: true,
	});
}

export function cleanupOwnedThemes(
	runtime,
	payload,
	{ zipPaths = [], label = 'owned theme' } = {}
) {
	assertNonNegativeSafeInt(payload.minPackageId, 'minPackageId');
	assertNonNegativeSafeInt(payload.minAttemptId, 'minAttemptId');
	unlinkOwnedFixturePaths(runtime, zipPaths, label);
	const verification = runSeedHelper('cleanup_owned_themes', payload, {
		runtime,
		custody: true,
	});
	assertZeroLeftoverRows(verification, label);
}

export function cleanupOwnedActivity(runtime, payload, label = 'journey') {
	assertNonNegativeSafeInt(payload.minActivityId, 'minActivityId');
	const remaining = runSeedHelper('cleanup_owned_activity', payload, {
		runtime,
		custody: true,
	});
	if (Array.isArray(remaining) && remaining.length > 0) {
		throw new Error(
			`Expected zero stray ${label} Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

export function readPluginState(
	slug,
	{ runtime = null, activityQuery = null } = {}
) {
	return runSeedHelper(
		'read_plugin_state',
		{ slug, ...(activityQuery ? { activityQuery } : {}) },
		{ runtime }
	);
}

export function readThemeState(runtime, slug) {
	return runSeedHelper('read_theme_state', { slug }, { runtime });
}

export function mutateDisposablePackageRow(payload, { runtime = null } = {}) {
	return runSeedHelper('mutate_disposable_package_row', payload, { runtime });
}

export function mutateOwnedState(runtime, payload) {
	return runSeedHelper('mutate_owned_state', payload, {
		runtime,
		custody: true,
	});
}

export function inspectEncryptedStorePosture(
	scratchDir,
	forbiddenTokens,
	{ runtime = null } = {}
) {
	if (
		!Array.isArray(forbiddenTokens) ||
		forbiddenTokens.length === 0 ||
		forbiddenTokens.some(
			(token) => typeof token !== 'string' || token === ''
		)
	) {
		throw new TypeError(
			'inspectEncryptedStorePosture requires a non-empty list of non-empty forbidden token strings.'
		);
	}
	return runSeedHelper(
		'inspect_encrypted_store_posture',
		{ scratchDir, forbiddenTokens },
		{ runtime }
	);
}

export function verifyStoredSecret(
	kind,
	profileId,
	expectedSecret,
	previousSecret = null,
	{ runtime = null } = {}
) {
	return runSeedHelper(
		'verify_stored_secret',
		{
			kind,
			profileId,
			expectedSecret,
			previousSecret: previousSecret || '',
		},
		{ runtime }
	);
}

export function restoreOptionSnapshot(snapshot, { runtime = null } = {}) {
	return runSeedHelper('restore_option_snapshot', snapshot, { runtime });
}

export function buildReleaseAssetDescriptor({
	id,
	repo,
	zipPath,
	digest = null,
}) {
	return {
		id,
		name: path.basename(zipPath),
		size: fs.statSync(zipPath).size,
		state: 'uploaded',
		digest: digest || `sha256:${sha256File(zipPath)}`,
		browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/${id}`,
		file_path: zipPath,
	};
}

export function buildStubRepository({
	id,
	slug,
	repo,
	privateRepo = false,
	defaultBranch = 'main',
	owner = 'e2e-fixtures',
	htmlUrl = null,
	branches = {},
	releases = [],
}) {
	return {
		id: Number(id),
		name: slug,
		full_name: repo,
		private: Boolean(privateRepo),
		default_branch: defaultBranch,
		html_url: htmlUrl || `https://github.com/${repo}`,
		owner: { login: owner },
		branches,
		releases,
	};
}

export async function postSignedGitHubWebhook(
	baseUrl,
	{ event, deliveryId, payload, secret }
) {
	const rawBody = JSON.stringify(payload);
	const signature = `sha256=${crypto.createHmac('sha256', secret).update(rawBody, 'utf8').digest('hex')}`;
	const response = await fetch(
		`${baseUrl}/?rest_route=/ran-booster/v1/webhooks/gh`,
		{
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-GitHub-Event': event,
				'X-GitHub-Delivery': deliveryId,
				'X-Hub-Signature-256': signature,
			},
			body: rawBody,
		}
	);
	return { status: response.status, body: await response.json() };
}

export async function navigateFromThemesToInstallTheme(page) {
	await navigateToBoosterSection(page, 'Themes');
	await expect(
		page.getByRole('heading', { name: 'Managed Themes', level: 2 })
	).toBeVisible();
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes'
	);

	const addThemeLink = page
		.getByRole('link', { name: 'Add your first theme', exact: true })
		.or(
			page.getByRole('link', {
				name: 'Install another theme',
				exact: true,
			})
		)
		.first();
	await expect(addThemeLink).toBeVisible();
	await addThemeLink.click();

	await expect(
		page.getByRole('heading', { name: 'Install new theme', level: 2 })
	).toBeVisible();
	await page.waitForLoadState('load');
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes-create'
	);
}

export function assertSanitizedStubJournal(logs) {
	expect(logs.stub.length).toBeGreaterThan(0);
	for (const entry of logs.stub) {
		expect(typeof entry.host).toBe('string');
		expect(typeof entry.endpoint).toBe('string');
		expect(typeof entry.fixture).toBe('string');
		expect(typeof entry.has_auth_header).toBe('boolean');
		expect(entry).not.toHaveProperty('path');
		expect(entry).not.toHaveProperty('authorization');
		expect(entry).not.toHaveProperty('secret');
	}
}

const ARCHIVE_REDIRECT_HOSTS = {
	release_asset: 'release-assets.githubusercontent.com',
	zipball: 'codeload.github.com',
};

/**
 * Assert that archive downloads traversed a realistic cross-host `302` redirect
 * (`api.github.com` -> separate download host) rather than a direct `200`,
 * sent credentials on Hop 1 only when expected, and never forwarded any
 * credential header to the redirected download host.
 *
 * @param {{ stub: Object[], intercept: Object[] }} logs                              Parsed E2E stub & intercept journals.
 * @param {'release_asset'|'zipball'}               kind                              Archive route family to verify.
 * @param {string|null}                             [fixture=null]                    Optional manifest fixture (`owner/repo`) filter.
 * @param {Object}                                  [options]                         Optional auth assertion override.
 * @param {boolean|null}                            [options.expectInitialAuth=false] Required `has_auth_header` value on Hop 1 (`null` skips).
 */
export function assertCrossHostArchiveRedirect(
	logs,
	kind,
	fixture = null,
	{ expectInitialAuth = false } = {}
) {
	const downloadHost = ARCHIVE_REDIRECT_HOSTS[kind];
	if (!downloadHost) {
		throw new TypeError(`Unsupported archive redirect kind: ${kind}`);
	}
	const hop2Endpoint = `${kind}_download`;
	const match = (ep) =>
		logs.stub.filter(
			(e) =>
				e.endpoint === ep && (fixture === null || e.fixture === fixture)
		);
	const hop1 = match(kind);
	const hop2 = match(hop2Endpoint);
	expect(hop1.length, `Expected Hop-1 ${kind} 302.`).toBeGreaterThan(0);
	expect(hop2.length, `Expected Hop-2 ${hop2Endpoint}.`).toBeGreaterThan(0);
	expect(
		logs.stub.filter((e) => e.endpoint === `${hop2Endpoint}_auth_leaked`)
	).toEqual([]);
	expect(
		logs.stub.filter((e) => e.endpoint === `${hop2Endpoint}_wrong_host`)
	).toEqual([]);
	for (const e of hop1) {
		expect(e.status).toBe(302);
		expect(e.host).toBe('api.github.com');
		if (expectInitialAuth !== null) {
			expect(e.has_auth_header).toBe(expectInitialAuth);
		}
	}
	for (const e of hop2) {
		expect(e.status).toBe(200);
		expect(e.host).toBe(downloadHost);
		expect(e.has_auth_header).toBe(false);
	}
	const intercepted = logs.intercept.filter(
		(e) => e.kind === 'intercepted' && e.host === downloadHost
	);
	expect(
		intercepted.length,
		`Expected intercepted ${downloadHost}.`
	).toBeGreaterThan(0);
	for (const e of intercepted) {
		expect(e.has_auth_header).toBe(false);
	}
}

/**
 * Capture owned-journey baselines (options, deployment wakeup cron, stub
 * manifest, and max Activity/Package/Attempt IDs) with automatic rollback on
 * partial failure.
 *
 * @param {Object}   runtime     Pinned owned runtime descriptor.
 * @param {string[]} optionNames Option names to snapshot losslessly.
 * @return {{ preTestMaxActivityId: number, priorMaxPackageId: number, priorMaxAttemptId: number, baseTeardownSteps: Array<[string, () => void]> }} Captured baselines and ordered teardown steps.
 */
export function snapshotOwnedJourneyBaselines(runtime, optionNames) {
	const baseTeardownSteps = [];
	try {
		const priorOptions = snapshotOptions(optionNames, { runtime });
		baseTeardownSteps.push([
			'options-restore',
			() => restoreOptions(priorOptions, { runtime }),
		]);

		const priorDeploymentCron = snapshotDeploymentWakeupCron(runtime);
		baseTeardownSteps.push([
			'deployment-cron-restore',
			() => restoreDeploymentWakeupCron(runtime, priorDeploymentCron),
		]);

		const priorManifest = snapshotStubManifest(runtime);
		baseTeardownSteps.push([
			'stub-manifest-restore',
			() => restoreStubManifest(runtime, priorManifest),
		]);

		return {
			preTestMaxActivityId: assertNonNegativeSafeInt(
				readMaxActivityId({ runtime }),
				'preTestMaxActivityId'
			),
			priorMaxPackageId: assertNonNegativeSafeInt(
				readMaxPackageId(runtime),
				'priorMaxPackageId'
			),
			priorMaxAttemptId: assertNonNegativeSafeInt(
				readMaxDeploymentAttemptId(runtime),
				'priorMaxAttemptId'
			),
			baseTeardownSteps,
		};
	} catch (error) {
		if (baseTeardownSteps.length > 0) {
			try {
				runTeardownSteps(baseTeardownSteps);
			} catch {
				// Preserve original snapshot error.
			}
		}
		throw error;
	}
}
