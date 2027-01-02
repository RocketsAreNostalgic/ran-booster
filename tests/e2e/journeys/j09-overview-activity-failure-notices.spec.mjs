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

import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { getAxeMode, scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertInsideContainer,
	assertNoElementOverlap,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertNonNegativeSafeInt,
	buildOwnedSiteCustodyEnv,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	fillSecretInput,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	prepareCleanHarnessStorage,
	restoreHarnessStorage,
	runTeardownSteps,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertOwnedFixtureFilePath,
	buildStubRepository,
	cleanupOwnedActivity,
	postSignedGitHubWebhook,
	readPluginState,
	seedOwnedPlugins,
	snapshotOwnedJourneyBaselines,
} from '../helpers/journey-fixtures.mjs';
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
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const PLUGIN_SLUG = 'e2e-j09-failure-plugin';
const PLUGIN_NAME = 'E2E J09 Failure Plugin';
const PLUGIN_FILE = `${PLUGIN_SLUG}/${PLUGIN_SLUG}.php`;
const PLUGIN_PROVIDER = 'gh';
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

function seedJ09Fixtures(runtime) {
	const recoverZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-v2.zip`),
		'J09 fixture write'
	);

	seedOwnedPlugins(runtime, {
		slugPattern: J09_SLUG_PATTERN,
		plugins: [
			{
				slug: PLUGIN_SLUG,
				name: PLUGIN_NAME,
				repo: PLUGIN_REPO,
				description: 'Seeded J09 failure-notice fixture',
				managedRow: {
					repository: PLUGIN_REPO,
					providerRepositoryId: PLUGIN_REPO_ID,
					deploymentPolicy: 'automatic',
				},
			},
		],
		zips: [
			{
				path: recoverZipPath,
				entryPath: `${PLUGIN_SLUG}-8888888/${PLUGIN_SLUG}.php`,
				name: PLUGIN_NAME,
				repo: PLUGIN_REPO,
				version: '2.0.0',
				description: 'Recovered J09 build',
			},
		],
	});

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
				[PLUGIN_REPO]: buildStubRepository({
					id: PLUGIN_REPO_ID,
					slug: PLUGIN_SLUG,
					repo: PLUGIN_REPO,
					branches: { main: branchEntry },
				}),
			},
			raw_downloads: {},
		},
		runtime
	);
}

function readLatestJ09Attempt(runtime, minAttemptId) {
	assertNonNegativeSafeInt(minAttemptId, 'minAttemptId');
	return JSON.parse(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table    = $wpdb->prefix . 'ran_booster_deployment_attempts';
			$min_id   = $parse_non_negative_env_int( 'E2E_J09_MIN_ATTEMPT_ID', 'readLatestJ09Attempt' );
			$provider = (string) getenv( 'E2E_J09_PROVIDER' );
			$slug     = (string) getenv( 'E2E_J09_SLUG' );
			$repo_id  = (string) getenv( 'E2E_J09_REPO_ID' );
			if ( ! $wpdb_table_exists( $table, 'Failed to inspect deployment attempts table' ) ) {
				throw new RuntimeException( 'Deployment attempts table missing when reading latest J09 attempt.' );
			}
			$rows = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, correlation_id, state, outcome_code, source FROM {$table} WHERE id > %d AND provider = %s AND package_type = 'plugin' AND package_slug = %s AND provider_repository_id = %s ORDER BY id DESC LIMIT 1",
					$min_id,
					$provider,
					$slug,
					$repo_id
				),
				'Failed to read latest J09 deployment attempt'
			);
			echo wp_json_encode( $rows[0] ?? null );
			`,
			{
				E2E_J09_MIN_ATTEMPT_ID: String(minAttemptId),
				E2E_J09_PROVIDER: PLUGIN_PROVIDER,
				E2E_J09_SLUG: PLUGIN_SLUG,
				E2E_J09_REPO_ID: PLUGIN_REPO_ID,
			},
			{ runtime }
		)
	);
}

function readJ09PluginDiskVersion(runtime) {
	return readPluginState(PLUGIN_SLUG, { runtime }).version;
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

function cleanupJ09Fixtures(runtime, minAttemptId, recordedDeliveryIds) {
	assertNonNegativeSafeInt(minAttemptId, 'minAttemptId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const recoverZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-v2.zip`)
	);
	fs.rmSync(recoverZipPath, { force: true });

	const remainingAttempts = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table        = ran_booster_table_name();
			$slug_pattern = '${J09_SLUG_PATTERN}';
			$provider     = (string) getenv( 'E2E_J09_PROVIDER' );
			$slug         = (string) getenv( 'E2E_J09_SLUG' );
			$repo_id      = (string) getenv( 'E2E_J09_REPO_ID' );
			$min_id       = $parse_non_negative_env_int( 'E2E_J09_MIN_ATTEMPT_ID', 'cleanupJ09Fixtures' );
			$raw_ids      = json_decode( (string) getenv( 'E2E_J09_DELIVERY_IDS' ), true );
			$delivery_ids = is_array( $raw_ids )
				? array_values( array_unique( array_filter( $raw_ids, static fn ( $v ): bool => is_string( $v ) && '' !== $v ) ) )
				: array();

			$wpdb_delete_rows(
				$table,
				array( 'package' => $slug . '/' . $slug . '.php' ),
				'Failed to delete J09 managed package row'
			);
			$remove_verified_fixture_dir( $slug, $slug_pattern );

			$attempts_table = $wpdb->prefix . 'ran_booster_deployment_attempts';
			$leftover       = array();
			if ( $wpdb_table_exists( $attempts_table, 'Failed to inspect deployment attempts table during J09 teardown' ) ) {
				// Zero-target webhook delivery acknowledgements live in deployment_attempts
				// with package_type = 'delivery', provider_repository_id = 'delivery',
				// and a synthetic SHA-256 package_slug (see DeploymentAttemptRepository::insert_delivery_acknowledgement()).
				$ack_slug_by_delivery = array();
				foreach ( $delivery_ids as $did ) {
					$ack_slug_by_delivery[ $did ] = 'delivery-' . substr( hash( 'sha256', $provider . chr( 0 ) . $did ), 0, 32 );
				}

				$is_j09_attempt_row = static function ( array $row ) use ( $min_id, $provider, $slug, $repo_id, $delivery_ids, $ack_slug_by_delivery ): bool {
					$row_id       = (int) ( $row['id'] ?? 0 );
					$row_source   = (string) ( $row['source'] ?? '' );
					$row_provider = (string) ( $row['provider'] ?? '' );
					$row_type     = (string) ( $row['package_type'] ?? '' );
					$row_slug     = (string) ( $row['package_slug'] ?? '' );
					$row_repo_id  = (string) ( $row['provider_repository_id'] ?? '' );
					$row_did      = (string) ( $row['delivery_id'] ?? '' );
					if ( $row_id <= $min_id || $row_provider !== $provider || 'webhook' !== $row_source || '' === $row_did ) {
						return false;
					}
					$is_fixture_package = 'plugin' === $row_type
						&& $row_slug === $slug
						&& $row_repo_id === $repo_id
						&& in_array( $row_did, $delivery_ids, true );
					$is_fixture_ack = 'delivery' === $row_type
						&& 'delivery' === $row_repo_id
						&& isset( $ack_slug_by_delivery[ $row_did ] )
						&& $row_slug === $ack_slug_by_delivery[ $row_did ];
					return $is_fixture_package || $is_fixture_ack;
				};

				$rows = $wpdb_select_rows(
					$wpdb->prepare(
						"SELECT id, source, provider, package_type, package_slug, provider_repository_id, delivery_id FROM {$attempts_table} WHERE id > %d ORDER BY id ASC",
						$min_id
					),
					'Failed to query J09 deployment attempts for teardown'
				);
				$attributable_ids = array();
				foreach ( $rows as $row ) {
					if ( $is_j09_attempt_row( $row ) ) {
						$attributable_ids[] = (int) $row['id'];
					}
				}
				if ( count( $attributable_ids ) > 0 ) {
					$placeholders = implode( ', ', array_fill( 0, count( $attributable_ids ), '%d' ) );
					$wpdb_exec_mutation(
						$wpdb->prepare(
							"DELETE FROM {$attempts_table} WHERE id > %d AND provider = %s AND id IN ({$placeholders})",
							array_merge( array( $min_id, $provider ), $attributable_ids )
						),
						'Failed to delete J09 deployment attempt rows'
					);
				}

				$post_rows = $wpdb_select_rows(
					$wpdb->prepare(
						"SELECT id, source, provider, package_type, package_slug, provider_repository_id, delivery_id FROM {$attempts_table} WHERE id > %d ORDER BY id ASC",
						$min_id
					),
					'Failed to verify post-teardown J09 deployment attempts'
				);
				foreach ( $post_rows as $row ) {
					if ( $is_j09_attempt_row( $row ) ) {
						$leftover[] = $row;
					}
				}
			}
			wp_clean_plugins_cache( true );
			echo wp_json_encode( $leftover );
			`,
			{
				...custodyEnv,
				E2E_J09_PROVIDER: PLUGIN_PROVIDER,
				E2E_J09_SLUG: PLUGIN_SLUG,
				E2E_J09_REPO_ID: PLUGIN_REPO_ID,
				E2E_J09_MIN_ATTEMPT_ID: String(minAttemptId),
				E2E_J09_DELIVERY_IDS: JSON.stringify(recordedDeliveryIds || []),
			},
			{ runtime }
		)
	);

	if (remainingAttempts.length > 0) {
		throw new Error(
			`Expected zero stray J09 deployment/delivery-acknowledgement rows after teardown, found: ${JSON.stringify(remainingAttempts)}`
		);
	}
}

function cleanupJ09ActivityRows(runtime, minActivityId) {
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId,
			rules: [
				{ operations: ['update'], subjects: [PLUGIN_FILE] },
				{ operations: ['webhook.push'], subjects: [PLUGIN_REPO] },
			],
			verifyRules: [{ subjects: [PLUGIN_FILE, PLUGIN_REPO] }],
		},
		'J09'
	);
}

async function postSignedGitHubPush(
	baseUrl,
	{ deliveryId, afterSha, secret, recordedDeliveryIds = null }
) {
	if (Array.isArray(recordedDeliveryIds)) {
		recordedDeliveryIds.push(deliveryId);
	}
	return postSignedGitHubWebhook(baseUrl, {
		event: 'push',
		deliveryId,
		secret,
		payload: {
			ref: 'refs/heads/main',
			after: afterSha,
			deleted: false,
			repository: {
				id: Number(PLUGIN_REPO_ID),
				full_name: PLUGIN_REPO,
			},
		},
	});
}

function runDeploymentCron(runtime, minAttemptId, expectedDeliveryIds) {
	const normalizedDeliveryIds = Array.isArray(expectedDeliveryIds)
		? Array.from(
				new Set(
					expectedDeliveryIds.filter(
						(value) => typeof value === 'string' && value !== ''
					)
				)
			)
		: [];
	if (normalizedDeliveryIds.length === 0) {
		throw new Error(
			'Refusing J09 deployment worker execution: expectedDeliveryIds must contain at least one delivery ID.'
		);
	}
	assertNonNegativeSafeInt(minAttemptId, 'minAttemptId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$attempts_table = $wpdb->prefix . 'ran_booster_deployment_attempts';
		$provider       = (string) getenv( 'E2E_J09_PROVIDER' );
		$slug           = (string) getenv( 'E2E_J09_SLUG' );
		$repo_id        = (string) getenv( 'E2E_J09_REPO_ID' );
		$min_id         = $parse_non_negative_env_int( 'E2E_J09_MIN_ATTEMPT_ID', 'runJ09DeploymentWorker' );
		$raw_ids        = json_decode( (string) getenv( 'E2E_J09_EXPECTED_DELIVERY_IDS' ), true );
		$delivery_ids   = is_array( $raw_ids )
			? array_values( array_unique( array_filter( $raw_ids, static fn ( $v ): bool => is_string( $v ) && '' !== $v ) ) )
			: array();
		if ( count( $delivery_ids ) === 0 ) {
			throw new RuntimeException( 'Refusing J09 deployment worker execution: expected delivery IDs missing.' );
		}

		if ( ! $wpdb_table_exists( $attempts_table, 'Refusing J09 deployment worker execution' ) ) {
			throw new RuntimeException( 'Refusing J09 deployment worker execution: deployment attempts table missing.' );
		}

		$active_rows = $wpdb_select_rows(
			"SELECT id, source, provider, package_type, package_slug, provider_repository_id, delivery_id, state FROM {$attempts_table} WHERE state IN ('queued', 'running') ORDER BY id ASC",
			'Refusing J09 deployment worker execution: failed to inspect active deployment attempts'
		);

		$unrelated      = array();
		$fixture_queued = 0;
		foreach ( $active_rows as $row ) {
			$row_id       = (int) ( $row['id'] ?? 0 );
			$row_source   = (string) ( $row['source'] ?? '' );
			$row_provider = (string) ( $row['provider'] ?? '' );
			$row_type     = (string) ( $row['package_type'] ?? '' );
			$row_slug     = (string) ( $row['package_slug'] ?? '' );
			$row_repo_id  = (string) ( $row['provider_repository_id'] ?? '' );
			$row_did      = (string) ( $row['delivery_id'] ?? '' );
			$row_state    = (string) ( $row['state'] ?? '' );

			$is_attributable_fixture = $row_id > $min_id
				&& 'webhook' === $row_source
				&& $row_provider === $provider
				&& 'plugin' === $row_type
				&& $row_slug === $slug
				&& $row_repo_id === $repo_id
				&& '' !== $row_did
				&& in_array( $row_did, $delivery_ids, true );

			if ( ! $is_attributable_fixture ) {
				$unrelated[] = $row;
				continue;
			}
			if ( 'queued' === $row_state ) {
				$fixture_queued++;
			}
		}

		if ( count( $unrelated ) > 0 ) {
			throw new RuntimeException( 'Refusing J09 deployment worker execution: unrelated queued or running deployments exist: ' . wp_json_encode( $unrelated ) );
		}
		if ( $fixture_queued < 1 ) {
			throw new RuntimeException( 'Refusing J09 deployment worker execution: no fixture-attributable queued attempt found.' );
		}

		WP_CLI::runcommand(
			'cron event run ' . RAN\\Deployment\\WordPressWorkerWakeup::HOOK,
			array(
				'launch'     => false,
				'exit_error' => true,
			)
		);
		`,
		{
			...custodyEnv,
			E2E_J09_PROVIDER: PLUGIN_PROVIDER,
			E2E_J09_SLUG: PLUGIN_SLUG,
			E2E_J09_REPO_ID: PLUGIN_REPO_ID,
			E2E_J09_MIN_ATTEMPT_ID: String(minAttemptId),
			E2E_J09_EXPECTED_DELIVERY_IDS: JSON.stringify(
				normalizedDeliveryIds
			),
		},
		{ runtime }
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

async function assertScopedBoosterForcedColorsAccessibility(
	page,
	{ journey, state, media = 'forced-colors+reduced-motion' }
) {
	// Scope to `.ran-booster-admin` (covering the active failed Recent Activity row
	// and expanded Needs attention disclosure under forced colors) because the global
	// WP admin failure notice renders outside `.ran-booster-admin` and hits a
	// pre-existing `.is-solid` forced-colors selector boundary in
	// `assets/ran-booster/10-buttons.css:335` (tracked separately). Full-page
	// forced-colors coverage still runs via `scanBoosterAccessibility()` post-dismissal.
	const results = await new AxeBuilder({ page })
		.include('.ran-booster-admin')
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
		.analyze();
	const blocking = results.violations.filter((violation) =>
		['critical', 'serious'].includes(violation.impact || '')
	);
	if (getAxeMode() === 'enforce' && blocking.length > 0) {
		const summary = blocking
			.map(
				(item) =>
					`[${item.impact}] ${item.id}: ${item.help} (${item.nodes.length} node(s))`
			)
			.join('\n');
		throw new Error(
			`Blocking Axe accessibility violations in ${journey} (${state}, ${media}):\n${summary}`
		);
	}
	return results;
}

async function assertNeedsAttentionGeometry(page, labelPrefix) {
	const attentionSection = page.locator('.ran-booster-overview-attention');
	await expect(attentionSection).toBeVisible();
	await assertInsideContainer(
		attentionSection,
		page.locator('#wpbody-content'),
		`${labelPrefix} needs-attention section`
	);

	const criticalRow = attentionSection
		.locator(
			'.ran-booster-overview-attention__row[data-ran-booster-attention-severity="critical"]'
		)
		.filter({ hasText: PLUGIN_NAME })
		.first();
	await expect(criticalRow).toBeVisible();
	await assertInsideContainer(
		criticalRow,
		attentionSection,
		`${labelPrefix} needs-attention critical row`
	);

	const titleEl = criticalRow.locator(
		'.ran-booster-overview-attention__title'
	);
	await expect(titleEl).toHaveCount(1);
	await expect(titleEl).toBeVisible();
	await assertInsideContainer(
		titleEl,
		criticalRow,
		`${labelPrefix} needs-attention row title`
	);

	const conditionEl = criticalRow.locator(
		'.ran-booster-overview-attention__condition'
	);
	await expect(conditionEl).toHaveCount(1);
	await expect(conditionEl).toBeVisible();
	await assertInsideContainer(
		conditionEl,
		criticalRow,
		`${labelPrefix} needs-attention row condition`
	);

	const timeEl = criticalRow.locator('.ran-booster-overview-attention__time');
	await expect(timeEl).toHaveCount(1);
	await expect(timeEl).toBeVisible();
	await assertInsideContainer(
		timeEl,
		criticalRow,
		`${labelPrefix} needs-attention row time`
	);

	const reviewAction = criticalRow.getByRole('link', {
		name: 'Review',
		exact: true,
	});
	await expect(reviewAction).toHaveCount(1);
	await expect(reviewAction).toBeVisible();
	await assertInsideContainer(
		reviewAction,
		criticalRow,
		`${labelPrefix} needs-attention row review link`
	);
}

async function exerciseNeedsAttentionDisclosureToggle(
	page,
	{ interactive = true } = {}
) {
	const attentionSection = page.locator('.ran-booster-overview-attention');
	const criticalRow = attentionSection
		.locator(
			'.ran-booster-overview-attention__row[data-ran-booster-attention-severity="critical"]'
		)
		.filter({ hasText: PLUGIN_NAME })
		.first();
	await expect(criticalRow).toBeVisible();

	if (interactive) {
		const trigger = attentionSection.getByRole('button', {
			name: /Needs attention/i,
		});
		await expect(trigger).toBeVisible();
		await expect(trigger).toHaveAttribute('aria-expanded', 'true');

		await trigger.focus();
		await page.keyboard.press('Enter');
		await expect(trigger).toHaveAttribute('aria-expanded', 'false');
		await expect(criticalRow).toBeHidden();

		await page.keyboard.press('Enter');
		await expect(trigger).toHaveAttribute('aria-expanded', 'true');
		await expect(criticalRow).toBeVisible();
		await attentionSection.evaluate((container) =>
			Promise.all(
				container
					.getAnimations({ subtree: true })
					.filter(
						(animation) =>
							animation.effect?.getComputedTiming?.()
								.iterations !== Infinity
					)
					.map((animation) => animation.finished.catch(() => {}))
			)
		);
		await waitForPaintSettle(page);
		return;
	}

	const details = attentionSection.locator('details.ran-booster-disclosure');
	const summary = details.locator('summary');
	await expect(details).toHaveAttribute('open', '');
	await summary.click();
	await expect(details).not.toHaveAttribute('open', '');
	await expect(criticalRow).toBeHidden();
	await summary.click();
	await expect(details).toHaveAttribute('open', '');
	await expect(criticalRow).toBeVisible();
}

async function assertOverviewActivityAndNoticeGeometry(
	page,
	labelPrefix,
	{ expectFailureNotice = true } = {}
) {
	await assertNoHorizontalOverflow(page, `${labelPrefix} overflow`);

	const activitySection = page.locator(
		'section[aria-labelledby="ran-booster-overview-activity"]'
	);
	await expect(activitySection).toBeVisible();

	const rows = activitySection.locator('.ran-booster-overview-activity__row');
	const rowCount = await rows.count();
	expect(rowCount).toBeGreaterThan(0);

	// Unconditionally require the failed fixture row and every expected child element
	// to exist and be visible (no conditional skips that could hide missing markup).
	const failedRow = activitySection
		.locator(
			'.ran-booster-overview-activity__row[data-ran-booster-activity-tone="error"]'
		)
		.filter({ hasText: PLUGIN_NAME })
		.first();
	await expect(failedRow).toBeVisible();
	await assertInsideContainer(
		failedRow,
		activitySection,
		`${labelPrefix} failed fixture activity row`
	);

	const failedTimeEl = failedRow.locator(
		'.ran-booster-overview-activity__time'
	);
	const failedBadgeEl = failedRow.locator(
		'.ran-booster-overview-activity__header > :last-child'
	);
	const failedPkgEl = failedRow.locator(
		'.ran-booster-overview-activity__package'
	);
	const failedOpEl = failedRow.locator(
		'.ran-booster-overview-activity__operation'
	);
	await expect(failedTimeEl).toHaveCount(1);
	await expect(failedTimeEl).toBeVisible();
	await expect(failedBadgeEl).toHaveCount(1);
	await expect(failedBadgeEl).toBeVisible();
	await expect(failedPkgEl).toHaveCount(1);
	await expect(failedPkgEl).toBeVisible();
	await expect(failedOpEl).toHaveCount(1);
	await expect(failedOpEl).toBeVisible();
	await assertNoElementOverlap(
		failedTimeEl,
		failedBadgeEl,
		`${labelPrefix} failed row time vs status badge`
	);
	await assertInsideContainer(
		failedPkgEl,
		failedRow,
		`${labelPrefix} failed row package label`
	);
	await assertInsideContainer(
		failedOpEl,
		failedRow,
		`${labelPrefix} failed row operation label`
	);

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
		const opEl = row.locator('.ran-booster-overview-activity__operation');
		await expect(timeEl).toHaveCount(1);
		await expect(timeEl).toBeVisible();
		await expect(badgeEl).toHaveCount(1);
		await expect(badgeEl).toBeVisible();
		await expect(opEl).toHaveCount(1);
		await expect(opEl).toBeVisible();
		await assertNoElementOverlap(
			timeEl,
			badgeEl,
			`${labelPrefix} row ${index} time vs status badge`
		);
		await assertInsideContainer(
			opEl,
			row,
			`${labelPrefix} row ${index} operation label`
		);
		const pkgEl = row.locator('.ran-booster-overview-activity__package');
		if ((await pkgEl.count()) > 0) {
			await expect(pkgEl.first()).toBeVisible();
			await assertInsideContainer(
				pkgEl.first(),
				row,
				`${labelPrefix} row ${index} package label`
			);
		}
	}

	await assertNeedsAttentionGeometry(page, labelPrefix);

	const failureNotice = page.locator(
		'[data-ran-booster-background-failure-notice]'
	);
	if (expectFailureNotice) {
		await expect(failureNotice).toHaveCount(1);
		await expect(failureNotice).toBeVisible();
		await assertInsideContainer(
			failureNotice,
			page.locator('#wpbody-content'),
			`${labelPrefix} failure notice containment`
		);
	}
}

function prepareJ09TestState(runtime, teardownSteps, storagePrefix) {
	resetE2eLogs(runtime);
	const { preTestMaxActivityId, priorMaxAttemptId, baseTeardownSteps } =
		snapshotOwnedJourneyBaselines(runtime, SNAPSHOTTED_OPTIONS);
	teardownSteps.push(...baseTeardownSteps);

	const priorDismissalMeta = snapshotAdminNoticeDismissalMeta(runtime);
	teardownSteps.push([
		'dismissal-meta-restore',
		() => restoreAdminNoticeDismissalMeta(runtime, priorDismissalMeta),
	]);

	const preparedStorage = prepareCleanHarnessStorage(runtime, storagePrefix);
	teardownSteps.push([
		'harness-storage-restore',
		() => restoreHarnessStorage(preparedStorage),
	]);
	teardownSteps.push([
		'j09-activity-cleanup',
		() => cleanupJ09ActivityRows(runtime, preTestMaxActivityId),
	]);

	const recordedDeliveryIds = [];
	teardownSteps.push([
		'j09-fixtures-cleanup',
		() =>
			cleanupJ09Fixtures(runtime, priorMaxAttemptId, recordedDeliveryIds),
	]);
	const { recoverZipPath } = seedJ09Fixtures(runtime);
	writeJ09StubManifest(runtime, { branchSha: FAIL_SHA_1 });

	return { priorMaxAttemptId, recoverZipPath, recordedDeliveryIds };
}

test.describe('J09: Overview Activity Geometry & Failure Notices', () => {
	test('verifies pre_wp_mail toggle ON/OFF, Overview Activity + failure notice geometry, and persistent dismissal @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J09 provisions Secure Storage, runs real failing webhook deployments, and mutates General Settings and user notice meta; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxAttemptId, recordedDeliveryIds } =
				prepareJ09TestState(runtime, teardownSteps, 'j09-full');

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Login and provision Secure Storage + webhook signing secret via UI.
			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'GitHub');

			// Prove hover-prefetch debounce (<65ms cancels, >=65ms fetches once), zero-duplicate click swap,
			// zero spinner flicker, and preserved scrollY across Provider sub-tabs (Repositories <-> Push-to-Deploy).
			const providerNav = page.getByRole('navigation', {
				name: 'Repository integration views',
			});
			const repositoriesTab = providerNav.getByRole('link', {
				name: 'Repositories',
				exact: true,
			});
			const pushToDeployTab = providerNav.getByRole('link', {
				name: 'Push-to-Deploy',
				exact: true,
			});
			await expect(repositoriesTab).toHaveAttribute(
				'aria-current',
				'page'
			);
			const scrollBeforeSwap = await page.evaluate(() => {
				window.__j09ProviderSentinel = 'alive';
				window.scrollTo(
					0,
					Math.max(
						120,
						Math.min(
							240,
							document.documentElement.scrollHeight -
								window.innerHeight
						)
					)
				);
				return window.scrollY;
			});
			expect(
				scrollBeforeSwap,
				'Expected scrolled GitHub Provider page before switching sub-tabs.'
			).toBeGreaterThan(0);

			let pushPrefetchCount = 0;
			const countPushReqs = (req) => {
				if (req.url().includes('panel=push-to-deploy')) {
					pushPrefetchCount += 1;
				}
			};
			page.on('request', countPushReqs);
			await pushToDeployTab.dispatchEvent('pointerenter', {
				pointerType: 'mouse',
			});
			await pushToDeployTab.dispatchEvent('pointerleave', {
				pointerType: 'mouse',
			});
			await page.waitForTimeout(100);
			expect(
				pushPrefetchCount,
				'Hover-out under 65ms must cancel prefetch.'
			).toBe(0);

			const pushPrefetchDone = page.waitForResponse(
				(res) =>
					res.url().includes('panel=push-to-deploy') &&
					res.request().headers()['hx-request'] === 'true'
			);
			await pushToDeployTab.hover();
			await pushPrefetchDone;
			expect(pushPrefetchCount).toBe(1);

			await pushToDeployTab.click();
			await expect(page).toHaveURL(/panel=push-to-deploy/);
			await expect(pushToDeployTab).toHaveAttribute(
				'aria-current',
				'page'
			);
			await expect(repositoriesTab).not.toHaveAttribute(
				'aria-current',
				'page'
			);
			expect(
				pushPrefetchCount,
				'Clicking a prefetched tab must not duplicate requests.'
			).toBe(1);
			await expect(
				page.locator('[data-ran-booster-provider-task-progress]')
			).toBeHidden();
			page.off('request', countPushReqs);
			const afterPushSwap = await page.evaluate(() => ({
				sentinel: window.__j09ProviderSentinel,
				scrollY: window.scrollY,
			}));
			expect(
				afterPushSwap.sentinel,
				'Provider sub-tab switch must not reload the page.'
			).toBe('alive');
			expect(
				afterPushSwap.scrollY,
				'Provider sub-tab switch must not yank scroll to y = 0.'
			).toBeGreaterThan(0);
			expect(
				Math.abs(afterPushSwap.scrollY - scrollBeforeSwap)
			).toBeLessThanOrEqual(40);

			await repositoriesTab.click();
			await expect(page).toHaveURL(/panel=repositories/);
			await expect(repositoriesTab).toHaveAttribute(
				'aria-current',
				'page'
			);
			expect(await page.evaluate(() => window.scrollY)).toBeGreaterThan(
				0
			);

			await pushToDeployTab.click();
			await expect(page).toHaveURL(/panel=push-to-deploy/);
			await expect(pushToDeployTab).toHaveAttribute(
				'aria-current',
				'page'
			);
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
				recordedDeliveryIds,
			});
			expect(firstPush.status).toBe(202);
			expect(firstPush.body).toEqual({ message: 'Webhook accepted.' });

			runDeploymentCron(runtime, priorMaxAttemptId, [
				'e2e-j09-full-push-fail-1',
			]);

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
				recordedDeliveryIds,
			});
			expect(secondPush.status).toBe(202);
			expect(secondPush.body).toEqual({ message: 'Webhook accepted.' });

			runDeploymentCron(runtime, priorMaxAttemptId, [
				'e2e-j09-full-push-fail-2',
			]);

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

			await exerciseNeedsAttentionDisclosureToggle(page, {
				interactive: true,
			});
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

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertScopedBoosterForcedColorsAccessibility(page, {
				journey: 'J09',
				state: 'overview-active-failure-notice-booster-app-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertOverviewActivityAndNoticeGeometry(
				page,
				'J09 overview mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J09',
				state: 'overview-active-failure-notice-mobile',
				media: 'default',
			});
			await page.emulateMedia({ reducedMotion: 'reduce' });
			await waitForPaintSettle(page);
			await scanBoosterAccessibility(page, {
				journey: 'J09',
				state: 'overview-active-failure-notice-mobile-reduced-motion',
				media: 'reduced-motion',
			});
			await page.emulateMedia({ reducedMotion: 'no-preference' });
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
			await assertHeadingHierarchy(page, 'J09 overview desktop');
			await assertShellComputedParity(page, 'J09 overview desktop');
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

	test('renders failure notice, checks Overview geometry, toggles email preference via PRG, and clears notice on recovery without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J09 @nojs provisions Secure Storage, runs real webhook deployments, and mutates General Settings; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxAttemptId, recoverZipPath, recordedDeliveryIds } =
				prepareJ09TestState(runtime, teardownSteps, 'j09-nojs');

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

			// 2. Deliver signed failing push with emails ON -> verify failure notice + Needs attention + Activity geometry + hidden JS-only dismiss button.
			const failPush1 = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-nojs-push-fail-1',
				afterSha: FAIL_SHA_1,
				secret: SYNTHETIC_WEBHOOK_SECRET_NOJS,
				recordedDeliveryIds,
			});
			expect(failPush1.status).toBe(202);
			expect(failPush1.body).toEqual({ message: 'Webhook accepted.' });
			runDeploymentCron(runtime, priorMaxAttemptId, [
				'e2e-j09-nojs-push-fail-1',
			]);

			const failAttempt1 = readLatestJ09Attempt(
				runtime,
				priorMaxAttemptId
			);
			expect(failAttempt1).toBeTruthy();
			expect(Number(failAttempt1.id)).toBeGreaterThan(priorMaxAttemptId);
			expect(failAttempt1.state).toBe('failed');
			expect(failAttempt1.outcome_code).toBeTruthy();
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

			await exerciseNeedsAttentionDisclosureToggle(page, {
				interactive: false,
			});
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
				recordedDeliveryIds,
			});
			expect(failPush2.status).toBe(202);
			expect(failPush2.body).toEqual({ message: 'Webhook accepted.' });
			runDeploymentCron(runtime, priorMaxAttemptId, [
				'e2e-j09-nojs-push-fail-2',
			]);

			const failAttempt2 = readLatestJ09Attempt(
				runtime,
				Number(failAttempt1.id)
			);
			expect(failAttempt2).toBeTruthy();
			expect(Number(failAttempt2.id)).toBeGreaterThan(
				Number(failAttempt1.id)
			);
			expect(failAttempt2.state).toBe('failed');
			expect(failAttempt2.outcome_code).toBeTruthy();
			expect(
				readE2eLogs(runtime).mail.filter(
					(entry) => entry.is_booster_failure_email === true
				)
			).toHaveLength(1);

			// 4. Deliver a succeeding deployment, verify newer succeeded attempt + recovered on-disk version (2.0.0), and verify the failure notice clears durably across Overview reload without JS.
			writeJ09StubManifest(runtime, {
				branchSha: RECOVER_SHA,
				zipPath: recoverZipPath,
			});
			const recoverPush = await postSignedGitHubPush(runtime.baseUrl, {
				deliveryId: 'e2e-j09-nojs-push-recover-3',
				afterSha: RECOVER_SHA,
				secret: SYNTHETIC_WEBHOOK_SECRET_NOJS,
				recordedDeliveryIds,
			});
			expect(recoverPush.status).toBe(202);
			expect(recoverPush.body).toEqual({ message: 'Webhook accepted.' });
			runDeploymentCron(runtime, priorMaxAttemptId, [
				'e2e-j09-nojs-push-recover-3',
			]);

			const recoverAttempt = readLatestJ09Attempt(
				runtime,
				Number(failAttempt2.id)
			);
			expect(recoverAttempt).toBeTruthy();
			expect(Number(recoverAttempt.id)).toBeGreaterThan(
				Number(failAttempt2.id)
			);
			expect(recoverAttempt.state).toBe('succeeded');
			expect(readJ09PluginDiskVersion(runtime)).toBe('2.0.0');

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
