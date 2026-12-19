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

		// Pagination stays inside .ran-booster-collection within a .ran-booster-provider-table-navigation footer (#2163 handoff).
		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $next, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@class="ran-booster-collection"]/div[@class="ran-booster-provider-table-navigation"]//a[@data-ran-booster-activity-load-older])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@class="ran-booster-collection"]/div[@class="ran-booster-provider-table-navigation"]//a[normalize-space(.)="View latest activity"])' ) );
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
		self::assertStringContainsString( '<h3 class="ran-booster-section__title">Deployment activity details</h3>', $detail_html );
		self::assertStringContainsString( '<span aria-hidden="true"> · </span>', $detail_html );
		self::assertStringNotContainsString( '<span aria-hidden="true"> | </span>', $detail_html );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="high">Needs attention</span>', $detail_html );
		self::assertStringNotContainsString( '<dd>needs_attention</dd>', $detail_html );
	}

	public function test_activity_renders_passive_wp_cron_warning_beside_deployment_runner(): void {
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$deployment_activity  = array(
			'items'          => array( array( 'state' => 'queued' ) ),
			'unavailable'    => false,
			'wp_cron_status' => array(
				'disable_wp_cron'       => true,
				'cron_array_available'  => true,
				'overdue_other_count'   => 3,
				'auto_update_due'       => true,
				'auto_update_hooks'     => array( 'wp_maybe_auto_update' ),
				'last_worker_wakeup_at' => 1788429600,
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$warning_html = (string) ob_get_clean();

		self::assertStringContainsString( 'aria-describedby="ran-booster-activity-cron-status"', $warning_html );
		self::assertStringContainsString( 'id="ran-booster-activity-cron-status"', $warning_html );
		self::assertStringContainsString( 'data-ran-booster-activity-cron-status', $warning_html );
		self::assertStringContainsString( 'is-warning', $warning_html );
		self::assertStringContainsString( '<code>DISABLE_WP_CRON</code> is enabled.', $warning_html );
		self::assertStringContainsString( 'Last recorded deployment worker wake-up: <time datetime="2026-09-03T10:00:00Z">', $warning_html );
		self::assertStringContainsString( '3 overdue non-Booster WP-Cron tasks are also due', $warning_html );
		self::assertStringContainsString( '<code>wp_maybe_auto_update</code> is currently due', $warning_html );

		// Overdue wp_version_check accurately explains it can trigger wp_maybe_auto_update.
		$deployment_activity['wp_cron_status'] = array(
			'disable_wp_cron'      => false,
			'cron_array_available' => true,
			'overdue_other_count'  => 1,
			'auto_update_due'      => true,
			'auto_update_hooks'    => array( 'wp_version_check' ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$version_check_html = (string) ob_get_clean();

		self::assertStringContainsString( 'is-warning', $version_check_html );
		self::assertStringContainsString( '<code>wp_version_check</code> is currently due and can trigger <code>wp_maybe_auto_update</code>', $version_check_html );

		// Healthy WP-Cron state renders an informational summary without the auto-update warning.
		$deployment_activity['wp_cron_status'] = array(
			'disable_wp_cron'      => false,
			'cron_array_available' => true,
			'overdue_other_count'  => 0,
			'auto_update_due'      => false,
			'auto_update_hooks'    => array(),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$info_html = (string) ob_get_clean();

		self::assertStringContainsString( 'is-info', $info_html );
		self::assertStringContainsString( 'WP-Cron is enabled', $info_html );
		self::assertStringContainsString( 'No overdue non-Booster WP-Cron tasks are currently due.', $info_html );
		self::assertStringNotContainsString( 'wp_maybe_auto_update', $info_html );
		self::assertStringNotContainsString( 'Last recorded deployment worker wake-up:', $info_html );

		// Activity omits the runner WP-Cron notice when no rows are queued.
		$troubleshooting_panel = 'activity';
		$troubleshooting       = array();
		$deployment_activity   = array(
			'mode'        => 'list',
			'unavailable' => false,
			'items'       => array( array( 'state' => 'succeeded' ) ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$idle_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'data-ran-booster-activity-cron-status', $idle_html );
	}

	/**
	 * @return iterable<string, array{string, array<string, array<string, string>>, bool, ?array<string, bool>, bool, list<string>, list<string>}>
	 */
	public static function activity_inline_incident_guidance_provider(): iterable {
		yield 'real releases needs_attention plugin row shows guidance and links' => array(
			'releases_plugin',
			array( 'plugin' => array( 'release-plugin/release-plugin.php' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=release-plugin%2Frelease-plugin.php' ) ),
			false,
			null,
			true,
			array( 'Next steps', 'No Booster retry hold is blocking future checks or updates.', 'href="https://example.test/wp-admin/plugins.php">Open WordPress Plugins</a>', 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=release-plugin%2Frelease-plugin.php">Open plugin settings</a>' ),
			array( 'resolve-needs-attention', 'Allow retry' ),
		);
		yield 'multisite theme needs_attention links network themes screen without missing settings link' => array(
			'multisite_theme',
			array(),
			true,
			null,
			true,
			array( 'No Booster retry hold is blocking future checks or updates.', 'href="https://example.test/wp-admin/network/themes.php">Open WordPress Themes</a>' ),
			array( 'Open theme settings', 'resolve-needs-attention' ),
		);
		yield 'lacking plugins capability omits WordPress screen link and empty actions container' => array(
			'releases_plugin',
			array(),
			false,
			array( 'activate_plugins' => false ),
			true,
			array( 'No Booster retry hold is blocking future checks or updates.' ),
			array( 'plugins.php', 'Open WordPress Plugins', 'ran-wp-ui-notice__actions' ),
		);
		yield 'branch deployment needs_attention and non-incident activity rows omit incident guidance' => array(
			'non_incidents',
			array(),
			false,
			null,
			false,
			array(),
			array( 'No Booster retry hold is blocking future checks or updates.' ),
		);
	}

	/**
	 * @param array<string, array<string, string>> $settings_urls
	 * @param ?array<string, bool>                 $capabilities
	 * @param list<string>                         $expected
	 * @param list<string>                         $forbidden
	 */
	#[DataProvider( 'activity_inline_incident_guidance_provider' )]
	public function test_activity_inline_disclosure_renders_incident_guidance_for_non_branch_records( string $scenario, array $settings_urls, bool $multisite, ?array $capabilities, bool $expect_guidance, array $expected, array $forbidden ): void {
		require_once dirname( __DIR__ ) . '/Activity/InMemoryActivityConnection.php';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve isolated request fixture.
		$previous_get          = $_GET;
		$previous_options      = $GLOBALS['ran_booster_activity_options'] ?? null;
		$previous_multisite    = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$previous_capabilities = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$_GET                                    = array();
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
			if ( null !== $capabilities ) {
				$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
			}
			$writer = new \RAN\Tests\Activity\InMemoryActivityConnection();
			$store  = new \RAN\Activity\ActivityStore( $writer );
			$write  = static fn ( string $op, string $type, string $identity ): ?int => $store->begin( 'gh', new \RAN\Activity\ActivityRequest( $op, null, $type, $identity ), array_combine( array( 'subject_type', 'subject_identity', 'adoption_token', 'context', 'purpose', 'provenance', 'actor' ), array( $type, $identity, null, '', null, 'core', 1 ) ) );
			if ( 'non_incidents' === $scenario ) {
				$store->complete( $write( 'package.update', 'plugin', 'ok/ok.php' ), 'succeeded', 'release_updated', 'Installed.' );
				$store->complete( $write( 'package.update', 'plugin', 'err/err.php' ), 'failed', 'install_failed', 'Failed.' );
				$store->progress( $write( 'branch.check', 'plugin', 'chk/chk.php' ), 'checking', 'Working.' );
				$rows   = $writer->rows;
				$rows[] = array_replace( $rows[0], array_combine( array( 'id', 'operation', 'status', 'facts' ), array( 99, 'update', 'incomplete', '{"deployment_attempt_id":7,"deployment_state":"needs_attention","deployment_outcome":"interrupted"}' ) ) );
			} else {
				$type = 'multisite_theme' === $scenario ? 'theme' : 'plugin';
				$id   = $write( 'package.update', $type, 'theme' === $type ? 'release-theme' : 'release-plugin/release-plugin.php' );
				self::assertTrue( $store->needs_attention( $id, 'release_update.unconfirmed', 'Published release update could not be confirmed.' ) );
				$rows = $writer->rows;
				if ( 'multisite_theme' === $scenario ) {
					$rows[0]['status'] = 'needs_attention';
				}
			}
			$db               = new \RAN\Tests\Activity\ActivityConnection();
			$db->read_results = array( array(), array(), array_map( static fn ( array $row ): object => (object) $row, $rows ) );
			$attempts         = new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts' );
			$presenter        = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );

			$deployment_activity                          = $presenter->activity();
			$deployment_activity['package_settings_urls'] = $settings_urls;
			$troubleshooting_base                         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();

			self::assertSame( $expect_guidance, str_contains( $html, 'data-ran-booster-activity-incident-guidance' ) );
			foreach ( $expected as $needle ) {
				self::assertStringContainsString( $needle, $html );
			}
			foreach ( $forbidden as $needle ) {
				self::assertStringNotContainsString( $needle, $html );
			}
		} finally {
			$_GET                                    = $previous_get;
			$GLOBALS['ran_booster_activity_options'] = $previous_options;
			$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			$GLOBALS['ran_booster_test_capabilities']      = $previous_capabilities;
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_activity_options'] );
			}
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			}
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}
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

		// Diagnostics table places Check (<th scope="row">) in column 1 and offsets provider tbody striping when local rows are odd.
		$troubleshooting['results'] = array(
			array(
				'status'      => 'pass',
				'code'        => 'local.runtime',
				'message'     => 'Runtime ok.',
				'remediation' => '',
			),
			array(
				'status'      => 'pass',
				'code'        => 'gh.credential',
				'message'     => 'Provider ok.',
				'remediation' => '',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$diag_html = (string) ob_get_clean();
		$diag_doc  = new \DOMDocument();
		$diag_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $diag_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$diag_xpath = new \DOMXPath( $diag_doc );
		self::assertSame( 'Check', trim( (string) $diag_xpath->evaluate( 'string(//table[contains(@class,"ran-booster-troubleshooting__table")]/thead/tr/th[1])' ) ) );
		self::assertSame( 'Status', trim( (string) $diag_xpath->evaluate( 'string(//table[contains(@class,"ran-booster-troubleshooting__table")]/thead/tr/th[2])' ) ) );
		self::assertSame( 2.0, $diag_xpath->evaluate( 'count(//table[contains(@class,"ran-booster-troubleshooting__table")]/tbody/tr/th[1][@scope="row"])' ) );
		self::assertSame( 1.0, $diag_xpath->evaluate( 'count(//tbody[contains(@class,"ran-booster-troubleshooting__provider-results") and @data-stripe-start="even"])' ) );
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

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_diagnostics_view_replaces_empty_form_on_zero_providers_and_scopes_provider_picker_by_provider_count(): void {
		// 1. Zero providers with bundled GitHub failure: warning notice + recovery + Installation & Diagnostic report links, zero form/select.
		$failed_registry = new \RAN\RepositoryProvider\ProviderRegistry();
		( new \ReflectionProperty( \RAN\RepositoryProvider\ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $failed_registry, static fn (): null => null );
		( new \ReflectionProperty( \RAN\RepositoryProvider\ProviderRegistry::class, 'sealed' ) )->setValue( $failed_registry, true );
		$notice                = new \RAN\Admin\GitHubSupplierNotice( $failed_registry );
		$troubleshooting_panel = 'diagnostics';
		$troubleshooting       = array(
			'providers'         => array(),
			'credentials'       => array(),
			'selected_provider' => '',
			'credential_id'     => '',
			'repository'        => '',
			'ran'               => false,
			'results'           => array(),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$zero_html = (string) ob_get_clean();

		self::assertNotNull( $notice->sentence() );
		self::assertStringContainsString( 'data-ran-booster-diagnostics-no-providers', $zero_html );
		self::assertStringContainsString( 'No Git provider is loaded', $zero_html );
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster', $zero_html );
		self::assertStringContainsString( '<code>composer install</code>', $zero_html );
		self::assertStringContainsString( '<code>vendor/</code>', $zero_html );
		self::assertStringContainsString( 'panel=installation">Review Installation</a>', $zero_html );
		self::assertStringContainsString( 'panel=support-report">Generate Diagnostic report</a>', $zero_html );
		self::assertStringNotContainsString( '<form', $zero_html );
		self::assertStringNotContainsString( 'name="ran_booster[provider]"', $zero_html );

		// 2. Single provider: form renders without any provider selector (top-level or inside disclosure).
		$troubleshooting = array(
			'providers'         => array( 'gh' => 'GitHub' ),
			'credentials'       => array(
				'gh' => array(
					array(
						'id'    => 'gh-token',
						'label' => 'GitHub token',
					),
				),
			),
			'selected_provider' => 'gh',
			'credential_id'     => '',
			'repository'        => '',
			'ran'               => false,
			'results'           => array(),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$single_html = (string) ob_get_clean();

		self::assertStringContainsString( '<form', $single_html );
		self::assertStringNotContainsString( 'name="ran_booster[provider]"', $single_html );
		self::assertStringNotContainsString( 'ran-booster-troubleshooting__provider-field', $single_html );
		self::assertStringContainsString( 'value="gh-token" data-provider="gh"', $single_html );
		self::assertStringNotContainsString( 'data-provider="gh" disabled="disabled"', $single_html );

		// 3. Multiple providers: optional provider selector lives inside the disclosure without required attribute, credentials render enabled in <optgroup> for no-JS, and multi-provider partial notices name skipped providers truthfully.
		$troubleshooting = array(
			'providers'         => array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			),
			'credentials'       => array(
				'gh' => array(
					array(
						'id'    => 'gh-token',
						'label' => 'GitHub token',
					),
				),
				'bb' => array(
					array(
						'id'    => 'bb-token',
						'label' => 'Bitbucket token',
					),
				),
			),
			'selected_provider' => '',
			'credential_id'     => '',
			'repository'        => '',
			'ran'               => true,
			'partial'           => true,
			'partial_reason'    => 'remote_calls_exhausted',
			'skipped_providers' => array( 'Bitbucket' ),
			'results'           => array(
				array(
					'status'      => 'pass',
					'code'        => 'local.runtime',
					'message'     => 'Runtime ok.',
					'remediation' => 'None.',
				),
				array(
					'status'      => 'pass',
					'code'        => 'gh.credential',
					'message'     => 'GitHub ok.',
					'remediation' => 'None.',
				),
				array(
					'status'      => 'pass',
					'code'        => 'bb.credential',
					'message'     => 'Bitbucket ok.',
					'remediation' => 'None.',
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$multi_html = (string) ob_get_clean();
		$doc        = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $multi_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );

		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[provider]" and @required])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//details//select[@name="ran_booster[provider]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//details//select[@name="ran_booster[provider]"]/option[@value="" and normalize-space(.)="All registered providers"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//select[@name="ran_booster[credential_id]"]/optgroup[@data-provider])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[credential_id]"]//option[@disabled or @hidden])' ) );
		self::assertStringContainsString( '3 checks completed before diagnostics stopped early.', $multi_html );
		self::assertStringNotContainsString( 'all 2 registered Git providers', $multi_html );
		self::assertStringContainsString( 'The remote-request budget was reached across registered Git providers. Completed checks are shown below. Not checked: Bitbucket.', $multi_html );
		self::assertStringNotContainsString( 'five-request', $multi_html );
		self::assertStringContainsString( 'GitHub: Credential access', $multi_html );
		self::assertStringContainsString( 'Bitbucket: Credential access', $multi_html );

		// Non-partial multi-provider sweep names all registered providers in its summary.
		$troubleshooting['partial']           = false;
		$troubleshooting['partial_reason']    = null;
		$troubleshooting['skipped_providers'] = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$complete_multi_html = (string) ob_get_clean();
		self::assertStringContainsString( '3 checks run across Core and all 2 registered Git providers.', $complete_multi_html );

		// 4. Multi-provider validation error keeps optional disclosure open, renders inline ValidityIndicator with full-page autofocus (omitted on HTMX), no role=alert duplication, and preserves submitted inputs.
		$troubleshooting = array(
			'providers'         => array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			),
			'credentials'       => array(
				'gh' => array(
					array(
						'id'    => 'gh-token',
						'label' => 'GitHub token',
					),
				),
			),
			'selected_provider' => '',
			'credential_id'     => 'gh-token',
			'repository'        => 'owner/repo',
			'ran'               => false,
			'results'           => array(),
			'validation_error'  => 'Choose a Git provider before checking a saved credential or repository.',
		);
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$validation_html = (string) ob_get_clean();
		$validation_doc  = new \DOMDocument();
		$validation_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $validation_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$validation_xpath = new \DOMXPath( $validation_doc );

		self::assertSame( 1.0, $validation_xpath->evaluate( 'count(//details[@open])' ) );
		self::assertSame( 1.0, $validation_xpath->evaluate( 'count(//select[@id="ran-booster-troubleshooting-provider" and @aria-invalid="true" and @autofocus])' ) );
		self::assertSame( 0.0, $validation_xpath->evaluate( 'count(//p[@id="ran-booster-troubleshooting-provider-error" and @role="alert"])' ) );
		self::assertStringContainsString( 'aria-describedby="ran-booster-troubleshooting-provider-error ran-booster-troubleshooting-provider-hint"', $validation_html );
		self::assertStringContainsString( 'id="ran-booster-troubleshooting-provider-error"', $validation_html );
		self::assertStringContainsString( 'Choose a Git provider before checking a saved credential or repository.', $validation_html );
		self::assertStringContainsString( 'value="owner/repo"', $validation_html );
		self::assertSame( 1.0, $validation_xpath->evaluate( 'count(//select[@name="ran_booster[credential_id]"]//option[@value="gh-token" and @selected])' ) );

		// HTMX swaps omit autofocus so JS owns post-swap/post-settle focus movement cleanly.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$htmx_validation_html = (string) ob_get_clean();
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}
		$htmx_doc = new \DOMDocument();
		$htmx_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $htmx_validation_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$htmx_xpath = new \DOMXPath( $htmx_doc );
		self::assertSame( 1.0, $htmx_xpath->evaluate( 'count(//select[@id="ran-booster-troubleshooting-provider" and @aria-invalid="true" and not(@autofocus)])' ) );
	}
}
