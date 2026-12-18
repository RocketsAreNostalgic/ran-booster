<?php
/**
 * Compact security, escaping, nonce, URL-encoding, and retained-record view tests for Activity and Diagnostics.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Deployment\DeploymentAttempt;

/** Security and contract proofs for Activity forms, retained-detail lookup, pagination encoding, and Diagnostics escaping. */
final class TroubleshootingActivityTableAndDiagnosticsViewTest extends TroubleshootingViewTestCase {
	public function test_addon_failure_reports_screen_invalid_slugs_and_unlisted_reasons(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '21',
					'created_at'         => '2026-11-10 22:51:10',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_tables_missing',
					'facts'              => '{"addon_slug":"wp-pusher-migrator","reason":"addon.source_tables_missing"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '22',
					'created_at'         => '2026-11-10 22:51:42',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_read_failed',
					'facts'              => '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '24',
					'created_at'         => '2026-11-10 22:51:55',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'unlisted_raw_reason',
					'facts'              => '{"addon_slug":"Bad <Slug>"}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		$count = preg_match_all( '/<summary aria-label="([^"]*)">View details<\/summary>/', $html, $matches );
		self::assertSame( 3, $count );
		self::assertCount( 3, array_unique( $matches[1] ) );
		self::assertSame( 'View details: This site, Add-on report, November 10, 2026 10:51 pm', $matches[1][2] );
		self::assertStringContainsString( 'Add-on: wp-pusher-migrator', $html );
		self::assertStringNotContainsString( 'Bad &lt;Slug&gt;', $html );
		self::assertStringNotContainsString( 'Bad <Slug>', $html );
	}

	public function test_unconfirmed_activity_row_omits_completed_timestamp_while_completed_row_renders_it(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '101',
					'created_at'         => '2026-11-11 08:14:00',
					'completed_at'       => '2026-11-11 08:15:00',
					'state'              => 'succeeded',
					'package_type'       => 'plugin',
					'subject_identity'   => 'completed/plugin.php',
					'operation'          => 'branch.check',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '102',
					'created_at'         => '2026-11-11 09:29:00',
					'completed_at'       => '2026-11-11 09:30:00',
					'state'              => 'incomplete',
					'package_type'       => 'plugin',
					'subject_identity'   => 'unconfirmed/plugin.php',
					'operation'          => 'branch.check',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//tbody[@data-ran-booster-activity-row="101"]//dt[normalize-space(.)="Completed (UTC)"]/following-sibling::dd[normalize-space(.)="2026-11-11 08:15:00"])' )
		);
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//tbody[@data-ran-booster-activity-row="102"]//dt[normalize-space(.)="Completed (UTC)"])' )
		);
		self::assertStringContainsString( 'Unconfirmed', $html );
		self::assertStringNotContainsString( '2026-11-11 09:30:00', $html );
	}

	public function test_activity_pagination_encodes_selected_package_json_before_escaping_urls(): void {
		$package              = '["gh","plugin","example/a&b=1?x#quote\\".php"]';
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$render               = static function ( array $activity ) use ( $troubleshooting_base ): string {
			$deployment_activity = $activity;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			return (string) ob_get_clean();
		};
		$filters              = array(
			'filter_state' => array(
				'provider' => 'gh',
				'package'  => $package,
			),
			'unavailable'  => false,
		);
		$next                 = $render(
			array_merge(
				$filters,
				array(
					'items'       => array(
						array(
							'record_source' => 'activity',
							'state'         => 'succeeded',
						),
					),
					'has_cursor'  => true,
					'next_cursor' => 'v1|fingerprint|2026-10-12 17:00:00|activity|7',
				)
			)
		);
		$latest               = $render(
			array_merge(
				$filters,
				array(
					'items'      => array(),
					'has_cursor' => true,
				)
			)
		);
		$encoded_package      = '%5B%22gh%22%2C%22plugin%22%2C%22example%2Fa%26b%3D1%3Fx%23quote%5C%22.php%22%5D';
		$selected_url         = 'page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_provider=gh&amp;activity_package=' . $encoded_package;

		self::assertStringContainsString( $selected_url . '&amp;before=v1%7Cfingerprint%7C2026-10-12%2017%3A00%3A00%7Cactivity%7C7', $next );
		self::assertStringContainsString( $selected_url . '">View latest activity</a>', $latest );
		self::assertStringNotContainsString( '&amp;before=', $latest );
	}

	public function test_activity_runner_and_resolution_forms_require_nonces_and_explicit_confirmation(): void {
		$deployment_activity  = array(
			'items'       => array( array( 'state' => 'queued' ) ),
			'unavailable' => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$index_html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="_wpnonce"', $index_html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="request-deployment-runner"', $index_html );

		$attempt             = DeploymentAttempt::from_database(
			array(
				'id'                      => 7,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'webhook',
				'operation'               => 'update',
				'package_type'            => 'theme',
				'package_slug'            => 'example-theme',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => 'delivery-7',
				'delivery_digest'         => str_repeat( 'c', 64 ),
				'state'                   => 'needs_attention',
				'mutation_started_at'     => '2026-07-23 06:00:00',
				'outcome_code'            => 'interrupted',
				'request_json'            => '{"repository":"org/example-theme","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example-theme","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":null,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);
		$deployment_activity = array(
			'detail'                => $attempt,
			'unavailable'           => false,
			'package_settings_urls' => array(
				'theme' => array(
					'example-theme' => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$detail_html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-resolve-needs-attention"', $detail_html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="resolve-needs-attention"', $detail_html );
		self::assertStringContainsString( 'name="ran_booster[attempt_id]" value="7"', $detail_html );
		self::assertStringContainsString( 'name="ran_booster[correlation_id]" value="' . str_repeat( 'b', 32 ) . '"', $detail_html );
		self::assertStringContainsString( 'name="ran_booster[confirm_reviewed]" value="1" required', $detail_html );
	}

	/**
	 * @return iterable<string, array{activity: array<string, mixed>, expect_guidance: bool, expect_retry_form: bool, expected_strings: list<string>, forbidden_strings: list<string>}>
	 */
	public static function activity_detail_needs_attention_guidance_provider(): iterable {
		$reference   = str_repeat( 'd', 32 );
		$base_record = array(
			'id'                  => 91,
			'correlation_id'      => $reference,
			'state'               => 'needs_attention',
			'source'              => 'manual',
			'delivery_id'         => null,
			'package_type'        => 'plugin',
			'package_slug'        => 'release-plugin',
			'provider'            => 'gh',
			'requested_ref'       => 'v1.2.0',
			'resolved_ref'        => 'v1.2.0',
			'mutation_started_at' => '2026-10-12 17:00:00',
			'finished_at'         => '2026-10-12 17:00:05',
			'outcome_code'        => 'release_update.unconfirmed',
			'resolved_at'         => null,
			'resolved_by'         => null,
		);

		yield 'releases plugin needs attention shows incident guidance and links without allow retry' => array(
			'activity'          => array(
				'detail'                => null,
				'detail_record'         => $base_record,
				'unavailable'           => false,
				'package_settings_urls' => array(
					'plugin' => array(
						'release-plugin' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=release-plugin',
					),
				),
			),
			'expect_guidance'   => true,
			'expect_retry_form' => false,
			'expected_strings'  => array(
				'<section aria-labelledby="ran-booster-activity-incident-guidance-heading">',
				'<h4 id="ran-booster-activity-incident-guidance-heading" class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Next steps</h4>',
				'data-ran-booster-ui-notice-intent="info"',
				'This entry is a recorded incident. No Booster retry hold is blocking future checks or updates.',
				'Check the installed plugin state on WordPress&#039;s Plugins screen or review its plugin settings.',
				'href="https://example.test/wp-admin/plugins.php">Open WordPress Plugins</a>',
				'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=release-plugin">Open plugin settings</a>',
			),
			'forbidden_strings' => array(
				'ran-booster-resolve-needs-attention',
				'Allow retry',
			),
		);

		yield 'releases theme needs attention shows themes link and omits missing settings link' => array(
			'activity'          => array(
				'detail'                => null,
				'detail_record'         => array_merge(
					$base_record,
					array(
						'package_type' => 'theme',
						'package_slug' => 'release-theme',
					)
				),
				'unavailable'           => false,
				'package_settings_urls' => array(),
			),
			'expect_guidance'   => true,
			'expect_retry_form' => false,
			'expected_strings'  => array(
				'This entry is a recorded incident. No Booster retry hold is blocking future checks or updates.',
				'Check the installed theme state on WordPress&#039;s Themes screen or review its theme settings.',
				'href="https://example.test/wp-admin/themes.php">Open WordPress Themes</a>',
			),
			'forbidden_strings' => array(
				'Open theme settings',
				'ran-booster-resolve-needs-attention',
			),
		);

		yield 'non-package needs attention omits action links container' => array(
			'activity'          => array(
				'detail'                => null,
				'detail_record'         => array_merge(
					$base_record,
					array(
						'package_type' => 'site',
						'package_slug' => 'site',
					)
				),
				'unavailable'           => false,
				'package_settings_urls' => array(),
			),
			'expect_guidance'   => true,
			'expect_retry_form' => false,
			'expected_strings'  => array(
				'Check the installed package state on WordPress&#039;s Plugins or Themes screen, or review its package settings.',
			),
			'forbidden_strings' => array(
				'ran-wp-ui-notice__actions',
				'ran-booster-resolve-needs-attention',
			),
		);

		yield 'branch deployment attempt needs attention keeps allow retry and omits incident guidance' => array(
			'activity'          => array(
				'detail'                => DeploymentAttempt::from_database(
					array(
						'id'                      => 92,
						'correlation_id'          => $reference,
						'source'                  => 'manual',
						'operation'               => 'update',
						'package_type'            => 'plugin',
						'package_slug'            => 'branch-plugin',
						'package_source'          => 'branch',
						'package_source_revision' => 1,
						'provider'                => 'gh',
						'provider_repository_id'  => 'repository-92',
						'requested_ref'           => 'main',
						'resolved_ref'            => 'deadbeef',
						'delivery_id'             => null,
						'delivery_digest'         => null,
						'state'                   => 'needs_attention',
						'mutation_started_at'     => '2026-10-12 17:00:00',
						'outcome_code'            => 'interrupted',
						'request_json'            => '{"repository":"org/branch-plugin","credential_id":null,"private":false,"configured_branch":"main","package_slug":"branch-plugin","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
						'created_at'              => '2026-10-12 17:00:00',
						'finished_at'             => '2026-10-12 17:00:05',
						'resolved_at'             => null,
						'resolved_by'             => null,
					)
				),
				'unavailable'           => false,
				'package_settings_urls' => array(),
			),
			'expect_guidance'   => false,
			'expect_retry_form' => true,
			'expected_strings'  => array(
				'name="ran_booster[action]" value="resolve-needs-attention"',
				'Allow retry',
			),
			'forbidden_strings' => array(
				'No Booster retry hold is blocking future checks or updates.',
			),
		);

		foreach ( array( 'succeeded', 'failed' ) as $state ) {
			yield 'non-needs-attention activity record (' . $state . ') omits incident guidance' => array(
				'activity'          => array(
					'detail'                => null,
					'detail_record'         => array_merge(
						$base_record,
						array(
							'state'        => $state,
							'outcome_code' => 'succeeded' === $state ? 'release_updated' : 'install_failed',
						)
					),
					'unavailable'           => false,
					'package_settings_urls' => array(),
				),
				'expect_guidance'   => false,
				'expect_retry_form' => false,
				'expected_strings'  => array(
					'Deployment activity details',
				),
				'forbidden_strings' => array(
					'No Booster retry hold is blocking future checks or updates.',
					'ran-booster-resolve-needs-attention',
				),
			);
		}
	}

	/**
	 * @param array<string, mixed> $activity
	 * @param list<string>         $expected_strings
	 * @param list<string>         $forbidden_strings
	 */
	#[DataProvider( 'activity_detail_needs_attention_guidance_provider' )]
	public function test_activity_detail_needs_attention_guidance_contract(
		array $activity,
		bool $expect_guidance,
		bool $expect_retry_form,
		array $expected_strings,
		array $forbidden_strings
	): void {
		$deployment_activity  = $activity;
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$html = (string) ob_get_clean();

		if ( $expect_guidance ) {
			self::assertStringContainsString( 'data-ran-booster-activity-incident-guidance', $html );
		} else {
			self::assertStringNotContainsString( 'data-ran-booster-activity-incident-guidance', $html );
		}

		if ( $expect_retry_form ) {
			self::assertStringContainsString( 'name="ran_booster[action]" value="resolve-needs-attention"', $html );
		} else {
			self::assertStringNotContainsString( 'name="ran_booster[action]" value="resolve-needs-attention"', $html );
		}

		foreach ( $expected_strings as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}
		foreach ( $forbidden_strings as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
	}

	public function test_activity_detail_renders_retained_activity_after_attempt_journal_pruning_and_refuses_mismatch(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get         = $_GET;
		$previous_options     = $GLOBALS['ran_booster_activity_options'] ?? null;
		$reference            = str_repeat( 'c', 32 );
		$journal              = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempts             = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts' );
		$db                   = new \RAN\Tests\Activity\ActivityConnection();
		$presenter            = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$retained_record      = (object) array(
			'id'               => 51,
			'correlation'      => $reference,
			'sort_at'          => '2026-09-01 10:00:05',
			'started_at'       => '2026-09-01 10:00:00',
			'completed_at'     => '2026-09-01 10:00:05',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'pruned-plugin/pruned-plugin.php',
			'adoption_token'   => 'gh:R_pruned:00000000-0000-4000-8000-000000000001',
			'context'          => '',
			'context_key'      => hash( 'sha256', "plugin\0pruned-plugin/pruned-plugin.php\0gh:R_pruned:00000000-0000-4000-8000-000000000001\0" ),
			'operation'        => 'update',
			'purpose'          => null,
			'provenance'       => 'core',
			'actor'            => 0,
			'status'           => 'failed',
			'stage'            => 'completed',
			'reason'           => 'provider_credential_rejected',
			'message'          => '',
			'remediation'      => '',
			'facts'            => (string) wp_json_encode(
				array(
					'deployment_attempt_id'          => 88,
					'deployment_package_slug'        => 'pruned-plugin',
					'deployment_source'              => 'webhook',
					'deployment_state'               => 'failed',
					'deployment_requested_ref'       => 'main',
					'deployment_resolved_ref'        => 'deadbeef',
					'deployment_mutation_started_at' => null,
					'deployment_finished_at'         => '2026-09-01 10:00:05',
					'deployment_outcome'             => 'provider_credential_rejected',
					'deployment_resolved_at'         => null,
					'deployment_resolved_by'         => null,
				)
			),
			'effect'           => 'none',
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		try {
			$GLOBALS['ran_booster_activity_options'] = array(
				\RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION,
			);
			$_GET                                    = array(
				'attempt'   => '88',
				'reference' => $reference,
			);
			$db->read_results                        = array( array( $retained_record ) );
			$deployment_activity                     = $presenter->activity();

			self::assertSame( 'detail', $deployment_activity['mode'] );
			self::assertNull( $deployment_activity['detail'] ?? null );
			self::assertSame( 'pruned-plugin', $deployment_activity['detail_record']['package_slug'] ?? null );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( $reference, $html );
			self::assertStringNotContainsString( 'ran-booster-resolve-needs-attention', $html );
			self::assertStringNotContainsString( 'ran-booster-reconcile-deployment-worker', $html );

			// A mismatched attempt ID must not disclose the retained Activity record.
			$_GET                = array(
				'attempt'   => '89',
				'reference' => $reference,
			);
			$db->read_results    = array( array( $retained_record ) );
			$deployment_activity = $presenter->activity();
			self::assertArrayNotHasKey( 'detail_record', $deployment_activity );
			self::assertFalse( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'That deployment record was not found.', (string) ob_get_clean() );

			// When Activity is unavailable, report unavailability rather than not found.
			$_GET                = array(
				'attempt'   => '88',
				'reference' => $reference,
			);
			$db->read_results    = array( false );
			$deployment_activity = $presenter->activity();
			self::assertTrue( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'Deployment activity is temporarily unavailable.', (string) ob_get_clean() );
		} finally {
			$_GET = $previous_get;
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_activity_options'] );
			} else {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			}
		}
	}

	public function test_diagnostics_enforces_nonce_provider_scoped_credentials_and_sanitized_json_round_trip(): void {
		$troubleshooting_panel = 'diagnostics';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exercise a deterministic frozen JSON fixture with strict encoding errors.
		$report_json     = json_encode(
			array(
				'schema_version' => 2,
				'sections'       => array(
					'environment' => array(
						'state' => 'Included',
						'data'  => array( 'example' => '<tag> & \"quoted\"' ),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
		);
		$troubleshooting = array(
			'providers'         => array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			),
			'credentials'       => array(
				'gh' => array(
					array(
						'id'    => 'github-private',
						'label' => 'GitHub private access',
					),
				),
				'bb' => array(
					array(
						'id'    => 'bitbucket-private',
						'label' => 'Bitbucket private access',
					),
				),
			),
			'selected_provider' => 'bb',
			'credential_id'     => 'bitbucket-private',
			'repository'        => 'workspace/repository',
			'ran'               => true,
			'report'            => $report_json,
			'results'           => array(),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="ran_booster[action]" value="run-troubleshooting"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-run-troubleshooting"', $html );
		self::assertStringContainsString( 'data-provider="gh" disabled="disabled" hidden', $html );
		self::assertStringNotContainsString( 'type="text" name="ran_booster[credential_id]"', $html );

		$troubleshooting_panel               = 'support-report';
		$troubleshooting['report_generated'] = true;
		$troubleshooting['report_filename']  = 'ran-booster-support-20261031-120000.json';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$report_html = (string) ob_get_clean();

		self::assertSame( 1, preg_match( '/<textarea[^>]*readonly[^>]*>(.*?)<\/textarea>/s', $report_html, $matches ) );
		self::assertArrayHasKey( 1, $matches );
		if ( ! isset( $matches[1] ) ) {
			self::fail( 'Report textarea capture is missing.' );
		}
		$preview = html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		self::assertSame( $report_json, $preview );
		self::assertSame( '<tag> & \"quoted\"', json_decode( $preview, true, 512, JSON_THROW_ON_ERROR )['sections']['environment']['data']['example'] );
	}

	public function test_escapes_every_submitted_and_result_field(): void {
		$troubleshooting_panel = 'diagnostics';
		$canary                = '<img src=x onerror=alert(1)>';
		$troubleshooting       = array(
			'providers'         => array( 'gh" onclick="alert(1)' => $canary ),
			'credentials'       => array(
				'gh" onclick="alert(1)' => array(
					array(
						'id'    => $canary,
						'label' => $canary,
					),
				),
			),
			'selected_provider' => 'gh" onclick="alert(1)',
			'credential_id'     => $canary,
			'repository'        => $canary,
			'ran'               => true,
			'partial'           => false,
			'partial_reason'    => null,
			'report'            => $canary,
			'results'           => array(
				array(
					'status'      => 'pass',
					'code'        => $canary,
					'message'     => $canary,
					'remediation' => $canary,
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( $canary, $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		self::assertStringContainsString( 'gh&quot; onclick=&quot;alert(1)', $html );
	}

	public function test_base_routes_logging_and_activity_failures_inline_beside_matching_controls(): void {
		$render_base = static function ( string $panel, array $messages, array $extra ): string {
			$view                  = 'index';
			$tab_view              = 'troubleshooting.php';
			$troubleshooting_panel = $panel;
			$troubleshooting       = array();
			$tabs                  = array();
			$plugin_headers        = array(
				'author'     => 'RAN',
				'author_uri' => '',
				'version'    => '1.0.0',
			);
			$messages              = array_values( $messages );
			foreach ( $extra as $name => $value ) {
				${$name} = $value;
			}
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/base.php';
			return (string) ob_get_clean();
		};

		$logging_html = $render_base(
			'logging',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_debug_capture_unavailable',
					'feedback' => 'debug_capture_failed',
					'message'  => 'Capture delete failed.',
				),
			),
			array( 'debug_capture' => array( 'state' => 'retained' ) )
		);
		self::assertSame( 1, substr_count( $logging_html, 'Capture delete failed.' ) );
		self::assertStringContainsString( 'id="ran-booster-debug-capture-error"', $logging_html );
		self::assertStringContainsString( 'data-feedback-key="debug_capture_failed"', $logging_html );

		$activity_html = $render_base(
			'activity',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_deployment_action_unavailable',
					'feedback' => 'deployment_reconcile_failed',
					'data'     => array(
						'action'     => 'reconcile-deployment-worker',
						'attempt_id' => 12,
					),
					'message'  => 'Reconcile failed.',
				),
			),
			array(
				'deployment_activity' => array(
					'mode'        => 'list',
					'unavailable' => false,
					'items'       => array(
						array(
							'id'             => 12,
							'state'          => 'running',
							'correlation_id' => str_repeat( 'b', 32 ),
							'package_type'   => 'plugin',
							'package_slug'   => 'example',
							'source'         => 'manual',
							'requested_ref'  => 'main',
							'created_at'     => '2026-07-26 09:00:00',
						),
					),
				),
			)
		);
		self::assertSame( 1, substr_count( $activity_html, 'Reconcile failed.' ) );
		self::assertStringContainsString( 'id="ran-booster-reconcile-worker-error-12"', $activity_html );
		self::assertStringContainsString( 'data-feedback-key="deployment_reconcile_failed"', $activity_html );

		$fallback_html = $render_base(
			'activity',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_deployment_action_unavailable',
					'feedback' => 'deployment_reconcile_failed',
					'data'     => array(
						'action'     => 'reconcile-deployment-worker',
						'attempt_id' => 99,
					),
					'message'  => 'Reconcile stale.',
				),
			),
			array(
				'deployment_activity' => array(
					'mode'        => 'list',
					'unavailable' => false,
					'items'       => array(),
				),
			)
		);
		self::assertSame( 1, substr_count( $fallback_html, 'Reconcile stale.' ) );
		self::assertStringContainsString( 'data-feedback-key="deployment_reconcile_failed"', $fallback_html );
	}
}
