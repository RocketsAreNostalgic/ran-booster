/**
 * Golden Journey J09: Overview Activity Geometry & Failure Notices (#1046 / #849 / #1133).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants provision encrypted Secure Storage, save a webhook signing
 * secret, seed a disposable plugin fixture, deliver real HMAC-SHA256 signed
 * GitHub webhooks, run WP-Cron (`ran_booster_run_deployment`), and mutate user
 * notice dismissal meta + General Settings preferences, so both are strictly
 * gated to a fresh harness-owned self-bootstrapped site
 * (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Genuine unattended failed webhook deployment (`zipball` 404 via loopback
 *   provider stub + `wp cron event run ran_booster_run_deployment`).
 * - `#849` + `#1133` `pre_wp_mail` failure-email capture (`e2e-http-intercept.php`
 *   mail journal) with `Deployment failure email notifications` ON (1 booster
 *   failure email captured) vs toggled OFF on Settings -> General (0 new emails
 *   captured on a second failing deployment), then restored ON.
 * - Overview dashboard persistent failure notice (`[data-ran-booster-background-failure-notice]`),
 *   `Needs attention` disclosure, and `Recent Activity` failed row geometry at
 *   both `1280x800` desktop and `390x844` mobile (zero horizontal overflow,
 *   row/child containment, and zero overlap between timestamp and status badge).
 * - Persistent failure notice dismissal in JS mode: click dismiss -> removed
 *   from DOM -> focus moves to `#ran-booster-onboarding-heading` -> user meta
 *   `_ran_booster_background_failure_notice_fingerprint` persisted -> stays
 *   dismissed across full Overview reload.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`, including
 *   `forcedColors: 'active'` + `reducedMotion: 'reduce'`), zero blocked
 *   outbound WordPress HTTP API calls, zero console/page/PHP errors, and
 *   strict `javaScriptEnabled: false` `@nojs` parity (failure notice renders
 *   actionable `Review deployment` link with JS-only `.notice-dismiss` kept
 *   hidden, native PRG Settings toggle controls `pre_wp_mail`, and a succeeding
 *   deployment clears the notice cleanly across reload).
 */

import { expect, test } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertInsideContainer,
	assertNoElementOverlap,
	assertNoHorizontalOverflow,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	buildOwnedSiteCustodyEnv,
	fillSecretInput,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	prepareCleanHarnessStorage,
	readMaxActivityId,
	restoreHarnessStorage,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	readE2eLogs,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import {
	isHarnessOwnedSite,
	readRuntimeState,
	runWpCli,
} from '../helpers/wp-env.mjs';

const PLUGIN_SLUG = 'e2e-j09-failure-plugin';
const PLUGIN_NAME = 'E2E J09 Failure Plugin';
const PLUGIN_FILE = `${PLUGIN_SLUG}/${PLUGIN_SLUG}.php`;
const PLUGIN_REPO = `e2e-fixtures/${PLUGIN_SLUG}`;
const PLUGIN_REPO_ID = '909101';

const WEBHOOK_SECRET_LABEL = 'E2E J09 Failure Webhook Secret';
const SYNTHETIC_WEBHOOK_SECRET_FULL = `${'e2e_j09_whfull_'}${'9a8b'.repeat(8)}`;
const SYNTHETIC_WEBHOOK_SECRET_NOJS = `${'e2e_j09_whnojs_'}${'7c6d'.repeat(8)}`;

const FAIL_SHA_1 = '6'.repeat(40);
const FAIL_SHA_2 = '7'.repeat(40);
const RECOVER_SHA = '8'.repeat(40);

const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_booster_overview_presentation',
	'ran_booster_repository_branch_check_evidence',
];
const J09_SLUG_PATTERN = '/\\Ae2e-j09-[a-z0-9-]+\\z/';

function assertOwnedFixtureFilePath(runtime, filePath) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const canonicalFixtures = fs.realpathSync(runtime.fixturesDir);
	if (
		!canonicalFixtures.startsWith(`${canonicalScratch}${path.sep}`) ||
		fs.lstatSync(runtime.fixturesDir).isSymbolicLink()
	) {
		throw new Error(
			'Refusing J09 fixture write: fixturesDir escaped verified scratchDir.'
		);
	}
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalFixtures}${path.sep}`)) {
		throw new Error(
			'Refusing J09 fixture write: target path escaped verified fixturesDir.'
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				'Refusing J09 fixture write: target file path is a symlink.'
			);
		}
	} catch (error) {
		if (!error || error.code !== 'ENOENT') {
			throw error;
		}
	}
	return resolvedFile;
}

function seedJ09Fixtures(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const recoverZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-v2.zip`)
	);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		global $wpdb;
		$table        = ran_booster_table_name();
		$slug_pattern = '${J09_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J09_SLUG' );
		$name         = (string) getenv( 'E2E_J09_NAME' );
		$repo         = (string) getenv( 'E2E_J09_REPO' );
		$repo_id      = (string) getenv( 'E2E_J09_REPO_ID' );
		$file         = $slug . '/' . $slug . '.php';

		$remove_verified_fixture_dir( $slug, $slug_pattern );
		$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
		wp_mkdir_p( $dir );
		$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
		if ( null === $real_dir ) {
			throw new RuntimeException( 'Failed to create verified J09 fixture directory.' );
		}

		$php_open = chr( 60 ) . '?php';
		$header   = $php_open . "\\n/*\\nPlugin Name: " . $name
			. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
			. $repo . "\\nDescription: Seeded J09 failure-notice fixture\\n*/\\n";
		file_put_contents( $real_dir . DIRECTORY_SEPARATOR . $slug . '.php', $header );

		$wpdb->delete( $table, array( 'package' => $file ) );
		$wpdb->insert(
			$table,
			array(
				'package'                => $file,
				'repository'             => $repo,
				'branch'                 => 'main',
				'package_type'           => 1,
				'deployment_policy'      => 'automatic',
				'source'                 => 'branch',
				'source_revision'        => 1,
				'provider'               => 'gh',
				'provider_repository_id' => $repo_id,
				'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', $repo_id ),
				'private'                => 0,
			)
		);

		$zip_path = (string) getenv( 'E2E_J09_RECOVER_ZIP' );
		if ( is_link( $zip_path ) ) {
			throw new RuntimeException( 'Refusing to write symlinked J09 ZIP path.' );
		}
		if ( file_exists( $zip_path ) ) {
			unlink( $zip_path );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Failed to create J09 recovery ZIP.' );
		}
		$v2_php = $php_open . "\\n/*\\nPlugin Name: " . $name
			. "\\nVersion: 2.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
			. $repo . "\\nDescription: Recovered J09 build\\n*/\\n";
		$zip->addFromString( $slug . '-8888888/' . $slug . '.php', $v2_php );
		$zip->close();

		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J09_SLUG: PLUGIN_SLUG,
			E2E_J09_NAME: PLUGIN_NAME,
			E2E_J09_REPO: PLUGIN_REPO,
			E2E_J09_REPO_ID: PLUGIN_REPO_ID,
			E2E_J09_RECOVER_ZIP: recoverZipPath,
		},
		{ runtime }
	);

	expect(fs.existsSync(recoverZipPath)).toBe(true);
	return { recoverZipPath };
}

function writeJ09StubManifest(runtime, { branchSha, zipPath = null }) {
	const branchEntry = { sha: branchSha };
	if (typeof zipPath === 'string' && zipPath !== '') {
		branchEntry.zip_path = zipPath;
	}
	writeStubManifest(
		{
			repositories: {
				[PLUGIN_REPO]: {
					id: Number(PLUGIN_REPO_ID),
					name: PLUGIN_SLUG,
					full_name: PLUGIN_REPO,
					private: false,
					default_branch: 'main',
					html_url: `https://github.com/${PLUGIN_REPO}`,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: branchEntry,
					},
					releases: [],
				},
			},
			raw_downloads: {},
		},
		runtime
	);
}

function readMaxDeploymentAttemptId(runtime) {
	return Number.parseInt(
		wpEval(
			`
			global $wpdb;
			$table = $wpdb->prefix . 'ran_booster_deployment_attempts';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				echo '0';
				return;
			}
			echo (string) (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$table}" );
		`,
			{},
			{ runtime }
		),
		10
	);
}

function readLatestJ09Attempt(runtime, minAttemptId) {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$table  = $wpdb->prefix . 'ran_booster_deployment_attempts';
			$min_id = (int) getenv( 'E2E_J09_MIN_ATTEMPT_ID' );
			$slug   = (string) getenv( 'E2E_J09_SLUG' );
			$row    = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, correlation_id, state, outcome_code, source FROM {$table} WHERE id > %d AND package_slug = %s ORDER BY id DESC LIMIT 1",
					$min_id,
					$slug
				),
				ARRAY_A
			);
			echo wp_json_encode( $row );
			`,
			{
				E2E_J09_MIN_ATTEMPT_ID: String(minAttemptId),
				E2E_J09_SLUG: PLUGIN_SLUG,
			},
			{ runtime }
		)
	);
}

function snapshotAdminNoticeDismissalMeta(runtime) {
	const adminUser = process.env.RAN_E2E_ADMIN_USER || 'admin';
	return JSON.parse(
		wpEval(
			`
			$user = get_user_by( 'login', (string) getenv( 'E2E_J09_ADMIN_LOGIN' ) );
			if ( ! $user instanceof WP_User ) {
				echo wp_json_encode( array( 'userId' => 0, 'exists' => false, 'value' => '' ) );
				return;
			}
			$key    = RAN\\Admin\\DeploymentAdminPresenter::USER_META_KEY;
			$values = get_user_meta( $user->ID, $key, false );
			$exists = is_array( $values ) && count( $values ) > 0;
			echo wp_json_encode( array(
				'userId' => (int) $user->ID,
				'exists' => $exists,
				'value'  => $exists ? (string) $values[0] : '',
			) );
			`,
			{ E2E_J09_ADMIN_LOGIN: adminUser },
			{ runtime }
		)
	);
}

function restoreAdminNoticeDismissalMeta(runtime, snapshot) {
	if (!snapshot || !snapshot.userId) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$user_id = (int) getenv( 'E2E_J09_USER_ID' );
		$exists  = '1' === (string) getenv( 'E2E_J09_META_EXISTS' );
		$value   = (string) getenv( 'E2E_J09_META_VALUE' );
		$key     = RAN\\Admin\\DeploymentAdminPresenter::USER_META_KEY;
		if ( $user_id > 0 ) {
			if ( $exists ) {
				update_user_meta( $user_id, $key, $value );
			} else {
				delete_user_meta( $user_id, $key );
			}
		}
		`,
		{
			...custodyEnv,
			E2E_J09_USER_ID: String(snapshot.userId),
			E2E_J09_META_EXISTS: snapshot.exists ? '1' : '0',
			E2E_J09_META_VALUE: snapshot.value || '',
		},
		{ runtime }
	);
}

function cleanupJ09Fixtures(runtime, minAttemptId) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const recoverZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-v2.zip`)
	);
	fs.rmSync(recoverZipPath, { force: true });

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		global $wpdb;
		$table        = ran_booster_table_name();
		$slug_pattern = '${J09_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J09_SLUG' );
		$wpdb->delete( $table, array( 'package' => $slug . '/' . $slug . '.php' ) );
		$remove_verified_fixture_dir( $slug, $slug_pattern );
		$attempts_table = $wpdb->prefix . 'ran_booster_deployment_attempts';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attempts_table ) ) === $attempts_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$attempts_table} WHERE id > %d AND package_slug = %s",
					(int) getenv( 'E2E_J09_MIN_ATTEMPT_ID' ),
					$slug
				)
			);
		}
		$deliveries_table = $wpdb->prefix . 'ran_booster_webhook_deliveries';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $deliveries_table ) ) === $deliveries_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$deliveries_table} WHERE delivery_id LIKE %s",
					'e2e-j09-%'
				)
			);
		}
		wp_clear_scheduled_hook( RAN\\Deployment\\WordPressWorkerWakeup::HOOK, array() );
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J09_SLUG: PLUGIN_SLUG,
			E2E_J09_MIN_ATTEMPT_ID: String(minAttemptId),
		},
		{ runtime }
	);
}

function cleanupJ09ActivityRows(runtime, minActivityId) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const remaining = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			global $wpdb;
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) !== $activity_table ) {
				echo '[]';
				return;
			}
			$min_id      = (int) getenv( 'E2E_J09_MIN_ACTIVITY_ID' );
			$plugin_file = (string) getenv( 'E2E_J09_PLUGIN_FILE' );
			$repo_name   = (string) getenv( 'E2E_J09_REPO' );
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND operation = 'update' AND subject_identity = %s",
					$min_id,
					$plugin_file
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND operation = 'webhook.push' AND subject_identity = %s",
					$min_id,
					$repo_name
				)
			);
			$leftover = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d AND subject_identity IN (%s, %s) ORDER BY id ASC",
					$min_id,
					$plugin_file,
					$repo_name
				),
				ARRAY_A
			);
			echo wp_json_encode( is_array( $leftover ) ? $leftover : array() );
			`,
			{
				...custodyEnv,
				E2E_J09_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J09_PLUGIN_FILE: PLUGIN_FILE,
				E2E_J09_REPO: PLUGIN_REPO,
			},
			{ runtime }
		)
	);
	if (remaining.length > 0) {
		throw new Error(
			`Expected zero stray J09 Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

async function postSignedGitHubPush(baseUrl, { deliveryId, afterSha, secret }) {
	const rawBody = JSON.stringify({
		ref: 'refs/heads/main',
		after: afterSha,
		deleted: false,
		repository: {
			id: Number(PLUGIN_REPO_ID),
			full_name: PLUGIN_REPO,
		},
	});
	const signature = `sha256=${crypto.createHmac('sha256', secret).update(rawBody, 'utf8').digest('hex')}`;
	const response = await fetch(
		`${baseUrl}/?rest_route=/ran-booster/v1/webhooks/gh`,
		{
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-GitHub-Event': 'push',
				'X-GitHub-Delivery': deliveryId,
				'X-Hub-Signature-256': signature,
			},
			body: rawBody,
		}
	);
	const body = await response.json();
	return { status: response.status, body };
}

function runDeploymentCron(runtime) {
	runWpCli(
		runtime.wpPath,
		['cron', 'event', 'run', 'ran_booster_run_deployment'],
		{ phpBin: runtime.phpBin, wpCliBin: runtime.wpCliBin }
	);
}

function readFailureEmailsPreference(runtime) {
	return (
		wpEval(
			'echo ( new RAN\\Settings\\GeneralPreferenceStore() )->deployment_failure_emails( true ) ? "true" : "false";',
			{},
			{ runtime }
		) === 'true'
	);
}

async function assertOverviewActivityAndNoticeGeometry(page, labelPrefix) {
	await assertNoHorizontalOverflow(page, `${labelPrefix} overflow`);

	const activitySection = page.locator(
		'section[aria-labelledby="ran-booster-overview-activity"]'
	);
	await expect(activitySection).toBeVisible();

	const rows = activitySection.locator('.ran-booster-overview-activity__row');
	const rowCount = await rows.count();
	expect(rowCount).toBeGreaterThan(0);

	for (let index = 0; index < rowCount; index++) {
		const row = rows.nth(index);
		await assertInsideContainer(
			row,
			activitySection,
			`${labelPrefix} activity row ${index}`
		);
		const timeEl = row.locator('.ran-booster-overview-activity__time');
		const badgeEl = row.locator(
			'.ran-booster-overview-activity__header > :last-child'
		);
		if ((await timeEl.count()) > 0 && (await badgeEl.count()) > 0) {
			await assertNoElementOverlap(
				timeEl.first(),
				badgeEl.first(),
				`${labelPrefix} row ${index} time vs status badge`
			);
		}
		const pkgEl = row.locator('.ran-booster-overview-activity__package');
		if ((await pkgEl.count()) > 0) {
			await assertInsideContainer(
				pkgEl.first(),
				row,
				`${labelPrefix} row ${index} package label`
			);
		}
		const opEl = row.locator('.ran-booster-overview-activity__operation');
		if ((await opEl.count()) > 0) {
			await assertInsideContainer(
				opEl.first(),
				row,
				`${labelPrefix} row ${index} operation label`
			);
		}
	}

	const failureNotice = page.locator(
		'[data-ran-booster-background-failure-notice]'
	);
	if ((await failureNotice.count()) > 0) {
		await assertInsideContainer(
			failureNotice.first(),
			page.locator('#wpbody-content'),
			`${labelPrefix} failure notice containment`
		);
	}
}

function prepareJ09TestState(runtime, teardownSteps, storagePrefix) {
	resetE2eLogs(runtime);

	const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, { runtime });
	teardownSteps.push([
		'options-restore',
		() => restoreOptions(priorOptions, { runtime }),
	]);

	const priorDismissalMeta = snapshotAdminNoticeDismissalMeta(runtime);
	teardownSteps.push([
		'dismissal-meta-restore',
		() => restoreAdminNoticeDismissalMeta(runtime, priorDismissalMeta),
	]);

	const preTestMaxActivityId = readMaxActivityId({ runtime });
	const preparedStorage = prepareCleanHarnessStorage(runtime, storagePrefix);
	teardownSteps.push([
		'harness-storage-restore',
		() => restoreHarnessStorage(preparedStorage),
	]);
	teardownSteps.push([
		'j09-activity-cleanup',
		() => cleanupJ09ActivityRows(runtime, preTestMaxActivityId),
	]);

	const priorMaxAttemptId = readMaxDeploymentAttemptId(runtime);
	teardownSteps.push([
		'j09-fixtures-cleanup',
		() => cleanupJ09Fixtures(runtime, priorMaxAttemptId),
	]);
	const { recoverZipPath } = seedJ09Fixtures(runtime);
	writeJ09StubManifest(runtime, { branchSha: FAIL_SHA_1 });

	return { priorMaxAttemptId, recoverZipPath };
}

test.describe('J09: Overview Activity Geometry & Failure Notices', () => {
	test('verifies pre_wp_mail toggle ON/OFF, Overview Activity + failure notice geometry, and persistent dismissal', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J09 provisions Secure Storage, runs real failing webhook deployments, and mutates General Settings and user notice meta; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxAttemptId } = prepareJ09TestState(
				runtime,
				teardownSteps,
				'j09-full'
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Login and provision Secure Storage + webhook signing secret via UI.
			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'GitHub');
			await page
				.getByRole('navigation', {
					name: 'Repository integration views',
				})
				.getByRole('link', { name: 'Push-to-Deploy', exact: true })
				.click();
			await page
				.getByRole('link', { name: 'Add webhook secret', exact: true })
				.first()
				.click();

			const addWebhookDialog = page.getByRole('dialog', {
				name: 'Add webhook secret',
			});
			await expect(addWebhookDialog).toBeVisible();
			await addWebhookDialog
				.getByLabel('Label (required)')
				.fill(WEBHOOK_SECRET_LABEL);
			await addWebhookDialog
				.getByRole('combobox', { name: 'Scope' })
				.selectOption('repository');
			await addWebhookDialog
				.locator('#ran-booster-webhook-target')
				.selectOption(PLUGIN_REPO);
			await fillSecretInput(
				addWebhookDialog.locator('#ran-booster-webhook-secret'),
				SYNTHETIC_WEBHOOK_SECRET_FULL
			);
			await addWebhookDialog
				.getByRole('button', {
					name: 'Save webhook secret',
					exact: true,
				})
				.click();
			await expect(addWebhookDialog).toHaveCount(0, { timeout: 20_000 });

			// 2. With Deployment failure email notifications ON (default), deliver a signed failing push + run WP-Cron.
			expect(readFailureEmailsPreference(runtime)).toBe(true);
			const firstPush = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-full-push-fail-1',
				afterSha: FAIL_SHA_1,
				secret: SYNTHETIC_WEBHOOK_SECRET_FULL,
			});
			expect(firstPush.status).toBe(202);
			expect(firstPush.body.accepted_targets).toBe(1);

			runDeploymentCron(runtime);

			const firstAttempt = readLatestJ09Attempt(
				runtime,
				priorMaxAttemptId
			);
			expect(firstAttempt?.state).toBe('failed');
			expect(firstAttempt?.outcome_code).toBeTruthy();

			const logsAfterFirstFail = readE2eLogs(runtime);
			const failureEmailsAfterFirst = logsAfterFirstFail.mail.filter(
				(entry) => entry.is_booster_failure_email === true
			);
			expect(failureEmailsAfterFirst).toHaveLength(1);
			expect(failureEmailsAfterFirst[0]).toMatchObject({
				to_count: 1,
				has_subject: true,
				has_body: true,
			});

			// 3. Toggle Deployment failure email notifications OFF via Settings -> General, run a second failing push, verify 0 new emails.
			await navigateToBoosterSection(page, 'Settings');
			const emailSwitch = page.getByRole('switch', {
				name: 'Deployment failure email notifications',
			});
			await expect(emailSwitch).toHaveAttribute('aria-checked', 'true');
			await emailSwitch.focus();
			await page.keyboard.press('Space');
			await expect(emailSwitch).toHaveAttribute('aria-checked', 'false', {
				timeout: 15_000,
			});
			expect(readFailureEmailsPreference(runtime)).toBe(false);

			writeJ09StubManifest(runtime, { branchSha: FAIL_SHA_2 });
			const secondPush = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-full-push-fail-2',
				afterSha: FAIL_SHA_2,
				secret: SYNTHETIC_WEBHOOK_SECRET_FULL,
			});
			expect(secondPush.status).toBe(202);

			runDeploymentCron(runtime);

			const secondAttempt = readLatestJ09Attempt(
				runtime,
				Number(firstAttempt.id)
			);
			expect(secondAttempt?.state).toBe('failed');
			expect(Number(secondAttempt?.id)).toBeGreaterThan(
				Number(firstAttempt.id)
			);

			const failureEmailsAfterSecond = readE2eLogs(runtime).mail.filter(
				(entry) => entry.is_booster_failure_email === true
			);
			expect(failureEmailsAfterSecond).toHaveLength(1);

			// Restore email toggle back ON via Settings UI.
			await emailSwitch.focus();
			await page.keyboard.press('Space');
			await expect(emailSwitch).toHaveAttribute('aria-checked', 'true', {
				timeout: 15_000,
			});
			expect(readFailureEmailsPreference(runtime)).toBe(true);

			// 4. Open Overview: verify persistent failure notice, Needs attention, Recent Activity row, and desktop + mobile geometry.
			await navigateToBoosterSection(page, 'Overview');
			await expect(
				page.getByRole('heading', { name: 'Overview', level: 2 })
			).toBeVisible();

			const failureNotice = page.locator(
				'[data-ran-booster-background-failure-notice]'
			);
			await expect(failureNotice).toBeVisible();
			await expect(failureNotice).toContainText(
				'RAN Booster update failed'
			);
			await expect(failureNotice).toContainText(
				'1 managed package needs attention.'
			);
			await expect(failureNotice).toContainText(
				`${PLUGIN_SLUG} (GitHub):`
			);
			const reviewLink = failureNotice.getByRole('link', {
				name: 'Review deployment',
				exact: true,
			});
			await expect(reviewLink).toBeVisible();
			const reviewHref = await reviewLink.getAttribute('href');
			expect(reviewHref).toContain(`attempt=${secondAttempt.id}`);
			expect(reviewHref).toContain(
				`reference=${secondAttempt.correlation_id}`
			);

			const activitySection = page.locator(
				'section[aria-labelledby="ran-booster-overview-activity"]'
			);
			const failedActivityRow = activitySection
				.locator(
					'.ran-booster-overview-activity__row[data-ran-booster-activity-tone="error"]'
				)
				.filter({ hasText: PLUGIN_NAME })
				.first();
			await expect(failedActivityRow).toBeVisible();
			await expect(failedActivityRow).toContainText('Failed');

			await assertOverviewActivityAndNoticeGeometry(
				page,
				'J09 overview desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J09',
				state: 'overview-active-failure-notice',
				media: 'default',
			});

			await page.emulateMedia({ reducedMotion: 'reduce' });
			await waitForPaintSettle(page);
			await scanBoosterAccessibility(page, {
				journey: 'J09',
				state: 'overview-active-failure-notice-reduced-motion',
				media: 'reduced-motion',
			});
			await page.emulateMedia({ reducedMotion: 'no-preference' });

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertOverviewActivityAndNoticeGeometry(
				page,
				'J09 overview mobile'
			);
			await page.setViewportSize(VIEWPORTS.desktop);

			// 5. Dismiss the persistent failure notice -> verify removal, focus return to Overview heading, durable user meta, and reload persistence.
			const dismissButton = failureNotice.locator('.notice-dismiss');
			await expect(dismissButton).toBeVisible();
			await dismissButton.click();
			await expect(failureNotice).toHaveCount(0, { timeout: 15_000 });
			await expect(
				page.locator('#ran-booster-onboarding-heading')
			).toBeFocused();

			const postDismissMeta = snapshotAdminNoticeDismissalMeta(runtime);
			expect(postDismissMeta.exists).toBe(true);
			expect(postDismissMeta.value).toMatch(/^[a-f0-9]{64}$/);

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByRole('heading', { name: 'Overview', level: 2 })
			).toBeVisible();
			await expect(failureNotice).toHaveCount(0);

			await assertNoHorizontalOverflow(
				page,
				'J09 overview after dismissal desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J09',
				state: 'overview-after-failure-notice-dismissal',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await scanBoosterAccessibility(page, {
				journey: 'J09',
				state: 'overview-after-failure-notice-dismissal-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) => entry.endpoint === 'zipball_not_found'
				)
			).toBe(true);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('renders failure notice, checks Overview geometry, toggles email preference via PRG, and clears notice on recovery without JavaScript @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J09 @nojs provisions Secure Storage, runs real webhook deployments, and mutates General Settings; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxAttemptId, recoverZipPath } = prepareJ09TestState(
				runtime,
				teardownSteps,
				'j09-nojs'
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Provision Secure Storage + webhook secret via native PRG form without JS.
			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'GitHub');
			await page
				.getByRole('navigation', {
					name: 'Repository integration views',
				})
				.getByRole('link', { name: 'Push-to-Deploy', exact: true })
				.click();
			await page
				.getByRole('link', { name: 'Add webhook secret', exact: true })
				.first()
				.click();

			const webhookForm = page.locator(
				'#ran-booster-webhook-profile-form'
			);
			await expect(webhookForm).toBeVisible();
			await webhookForm
				.getByLabel('Label (required)')
				.fill(WEBHOOK_SECRET_LABEL);
			await webhookForm
				.getByRole('combobox', { name: 'Scope' })
				.selectOption('repository');
			await webhookForm
				.locator('#ran-booster-webhook-target')
				.selectOption(PLUGIN_REPO);
			await fillSecretInput(
				webhookForm.locator('#ran-booster-webhook-secret'),
				SYNTHETIC_WEBHOOK_SECRET_NOJS
			);
			await webhookForm
				.getByRole('button', {
					name: 'Save webhook secret',
					exact: true,
				})
				.click();
			await expect(
				page.getByRole('heading', { name: 'Webhook secrets', level: 2 })
			).toBeVisible();

			// 2. Deliver signed failing push with emails ON -> verify failure notice + Activity geometry + hidden JS-only dismiss button.
			const failPush1 = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-nojs-push-fail-1',
				afterSha: FAIL_SHA_1,
				secret: SYNTHETIC_WEBHOOK_SECRET_NOJS,
			});
			expect(failPush1.status).toBe(202);
			runDeploymentCron(runtime);

			const failAttempt1 = readLatestJ09Attempt(
				runtime,
				priorMaxAttemptId
			);
			expect(failAttempt1?.state).toBe('failed');
			expect(
				readE2eLogs(runtime).mail.filter(
					(entry) => entry.is_booster_failure_email === true
				)
			).toHaveLength(1);

			await navigateToBoosterSection(page, 'Overview');
			const failureNotice = page.locator(
				'[data-ran-booster-background-failure-notice]'
			);
			await expect(failureNotice).toBeVisible();
			await expect(failureNotice).toContainText(
				`${PLUGIN_SLUG} (GitHub):`
			);
			// Without JS, the JS-only AJAX .notice-dismiss control stays hidden rather than exposing a non-functional button.
			await expect(failureNotice.locator('.notice-dismiss')).toBeHidden();

			await assertOverviewActivityAndNoticeGeometry(
				page,
				'J09 no-JS overview desktop'
			);
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertOverviewActivityAndNoticeGeometry(
				page,
				'J09 no-JS overview mobile'
			);
			await page.setViewportSize(VIEWPORTS.desktop);

			// Review deployment link navigates natively to Activity detail for the failed attempt.
			await failureNotice
				.getByRole('link', { name: 'Review deployment', exact: true })
				.click();
			await expect(page).toHaveURL(
				new RegExp(`attempt=${failAttempt1.id}`)
			);
			await expect(
				page.getByText(failAttempt1.correlation_id).first()
			).toBeVisible();

			// 3. Toggle Deployment failure email notifications OFF via native PRG form and verify second failure sends 0 new emails.
			await navigateToBoosterSection(page, 'Settings');
			const emailCheckbox = page.locator(
				'#ran-booster-deployment-failure-emails'
			);
			await expect(emailCheckbox).toBeChecked();
			await emailCheckbox.uncheck();
			await page
				.locator('#ran-booster-save-deployment_failure_emails')
				.click();
			await expect(
				page.locator('#ran-booster-deployment-failure-emails')
			).not.toBeChecked();
			expect(readFailureEmailsPreference(runtime)).toBe(false);

			writeJ09StubManifest(runtime, { branchSha: FAIL_SHA_2 });
			const failPush2 = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-nojs-push-fail-2',
				afterSha: FAIL_SHA_2,
				secret: SYNTHETIC_WEBHOOK_SECRET_NOJS,
			});
			expect(failPush2.status).toBe(202);
			runDeploymentCron(runtime);
			expect(
				readE2eLogs(runtime).mail.filter(
					(entry) => entry.is_booster_failure_email === true
				)
			).toHaveLength(1);

			// 4. Deliver a succeeding deployment and verify the failure notice clears durably across Overview reload without JS.
			writeJ09StubManifest(runtime, {
				branchSha: RECOVER_SHA,
				zipPath: recoverZipPath,
			});
			const recoverPush = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-nojs-push-recover-3',
				afterSha: RECOVER_SHA,
				secret: SYNTHETIC_WEBHOOK_SECRET_NOJS,
			});
			expect(recoverPush.status).toBe(202);
			runDeploymentCron(runtime);

			await navigateToBoosterSection(page, 'Overview');
			await expect(
				page.getByRole('heading', { name: 'Overview', level: 2 })
			).toBeVisible();
			await expect(failureNotice).toHaveCount(0);

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(failureNotice).toHaveCount(0);

			assertZeroBlockedOutbound(runtime);
			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});
});
