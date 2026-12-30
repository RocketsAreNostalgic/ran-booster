<?php
/**
 * Security, provenance, redaction, lock-safety, and failure-reference view tests for Activity.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

/** Security and screening contracts for Activity failure, provenance, and attempt detail rendering. */
final class TroubleshootingActivityFailuresViewTest extends TroubleshootingViewTestCase {
	private const BASE_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

	public function test_activity_screens_observation_facts_escapes_labels_and_isolates_provenance(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Queued'] = 'Quoted "label" & <state>';
		try {
			$html = self::render_view(
				'index',
				array(
					'items' => array(
						self::json_row( '{"record_source":"activity","state":"failed","operation":"core.diagnostics","facts":"{\"diagnostic_failed\":2,\"expiry_state\":\"unknown\",\"expires_at\":null,\"webhook_state\":\"partial\",\"authorization\":\"Bearer private-token\",\"message\":\"<script>private</script>\"}"}' ),
						self::json_row( '{"record_source":"activity","activity_record_id":"42","state":"queued","provider_label":"GitHub","package_type":"provider","subject_identity":"example/example.php","provenance":"provider","operation":"provider.check","message":"A long <result> message.","reason":"test.<reason>"}' ),
					),
				)
			);
		} finally {
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Queued'] );
		}

		self::assert_contains_all( $html, array( '<dt>Diagnostics failed</dt><dd>2</dd>', esc_html( 'Quoted "label" & <state>' ), esc_html( 'A long <result> message.' ), '<dt>Reported by</dt><dd>Reported by Git provider</dd>' ) );
		self::assert_omits_all( $html, array( 'private-token', '<script>', 'Credential expires (UTC)', '<state>', '<result>', '<reason>' ) );

		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"diagnostic_failed":99,"expiry_state":"<script>","webhook_local_code":["private-token"]}' ) );
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":-1,"plugin_count":1000000,"theme_count":"2"}' ) );
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{invalid' ) );
		self::assertSame( array( 'Credential expiry' => 'Known' ), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"expiry_state":"known","expires_at":"2026-01-01T00:00:00Z\\u0000"}' ) );
		self::assertSame( array_combine( array( 'Plugins', 'Themes', 'Credentials' ), array( '2', '0', '999999' ) ), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":999999,"plugin_count":2,"theme_count":0}' ) );
	}

	public function test_stopped_attempt_lock_release_source_paused_and_working_copy_provenance(): void {
		[ $presenter, $db, $journal ] = $this->presenter_fixture( array( self::attempt_row( 'worker_stopped' ) ) );
		$token                        = '1700000000.123456789123456789123456789';
		$previous_database            = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated updater lock double.
		$GLOBALS['wpdb'] = $journal;
		$_GET            = array_combine( array( 'attempt', 'reference' ), array( '17', str_repeat( 'a', 32 ) ) );
		try {
			foreach ( array( $token, '1700000001' ) as $lock_row ) {
				$journal->option_rows = array(
					'auto_updater.lock' => $lock_row,
					\RAN\WordPress\WordPressUpdaterLock::OWNER_OPTION => $token . '|package_operation|1700000000',
				);
				$db->read_results     = array( array() );
				self::assertStringNotContainsString( 'release-updater-lock', self::render_view( 'detail', $presenter->activity() ) );
			}

			$journal->rows    = array( self::attempt_row( 'source_paused' ) );
			$_GET             = array();
			$db->read_results = array( array(), array(), array( self::activity_record( 'source_paused', array( 'subject_identity' => '<script>canary</script>' ) ) ) );
			$list             = $presenter->activity();
			self::assertSame( 'skipped', $list['items'][0]['state'] );
			self::assertStringNotContainsString( '<script>canary</script>', self::render_view( 'index', $list ) );

			$journal->rows = array( self::attempt_row( 'policy_blocked' ) );
			foreach ( array( 'core', 'provider' ) as $provenance ) {
				$wc               = self::activity_record( 'policy_blocked', array_combine( array( 'provenance', 'subject_identity' ), array( $provenance, '<script>canary</script>' ) ), array( 'branch_refusal' => 'target_is_working_copy' ) );
				$_GET             = array();
				$db->read_results = array( array(), array(), array( $wc ) );
				$index            = self::render_view( 'index', $presenter->activity() );
				$_GET             = array_combine( array( 'attempt', 'reference' ), array( '17', str_repeat( 'a', 32 ) ) );
				$db->read_results = array( array( $wc ) );
				foreach ( array( $index, self::render_view( 'detail', $presenter->activity() ) ) as $html ) {
					self::assertStringContainsString( 'core' === $provenance ? 'version-controlled working copy' : 'A package update policy blocked', $html );
					self::assertStringNotContainsString( '<script>canary</script>', $html );
				}
			}
		} finally {
			$_GET = array();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore database boundary.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	public function test_source_code_requires_core_provenance_screening_and_survives_activity_read_failures(): void {
		$row                          = self::attempt_row( 'provider_request_invalid', array( 'request_json' => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800,"installed_identifier":"example/main.php","adoption_token":"gh:R_example:00000000-0000-4000-8000-000000000001"}' ) );
		[ $presenter, $db, $journal ] = $this->presenter_fixture( array( $row ) );
		$valid                        = self::activity_record( 'provider_request_invalid', array(), array( 'source_code' => 'api.abuse_detected' ) );

		try {
			foreach ( array( 'core', 'provider' ) as $provenance ) {
				$rec              = array_replace( $valid, array( 'provenance' => $provenance ) );
				$_GET             = array();
				$db->read_results = array( array(), array(), array( $rec ) );
				$index            = self::render_view( 'index', $presenter->activity() );
				$_GET             = array_combine( array( 'attempt', 'reference' ), array( '17', str_repeat( 'a', 32 ) ) );
				$db->read_results = array( array( $rec ) );
				foreach ( array( $index, self::render_view( 'detail', $presenter->activity() ) ) as $html ) {
					self::assertSame( 'core' === $provenance, str_contains( $html, 'api.abuse_detected' ), $provenance );
				}
			}

			$_GET = array_combine( array( 'attempt', 'reference' ), array( '17', str_repeat( 'a', 32 ) ) );
			foreach ( array( array( 'status' => 'succeeded' ), array( 'status' => 'incomplete' ), array( 'status' => 'skipped' ), array( 'provenance' => 'provider' ), array( 'operation' => 'delete' ), array( 'operation' => 'credential.save' ) ) as $mutation ) {
				$db->read_results = array( array( array_replace( $valid, $mutation ) ) );
				self::assertNull( $presenter->activity()['source_reference'] ?? null );
			}

			$db->read_results = array( array( $valid, $valid ) );
			self::assertStringNotContainsString( 'api.abuse_detected', self::render_view( 'detail', $presenter->activity() ) );

			foreach ( array( false, true ) as $throwing ) {
				$db->read_failure = $throwing ? new \RuntimeException( 'Activity filter failed.' ) : null;
				$db->read_results = array( false );
				$activity         = $presenter->activity();
				self::assertFalse( $activity['unavailable'] );
				self::assertNull( $activity['source_reference'] ?? null );
			}
			$db->read_failure    = null;
			$journal->fail_reads = true;
			self::assertTrue( $presenter->activity()['unavailable'] );
			$journal->fail_reads = false;

			$cred_rec = array_replace( $valid, self::json_row( '{"provider":"bb","operation":"credential.validate","subject_type":"provider","subject_identity":"bb","status":"rejected","reason":"credential.invalid"}' ) );
			$_GET     = array();
			foreach ( array( null, 'secret_orchid', "api.error\n", 'api%2eerror', 123, array( 'api.error' ), 'api.abuse_detected' ) as $value ) {
				$cred_rec['facts'] = wp_json_encode( array( 'source_code' => $value ) );
				$db->read_results  = array( array(), array(), array( $cred_rec ) );
				$html              = self::render_view( 'index', $presenter->activity( array( 'bb' => '<provider>' ) ) );
				self::assertStringNotContainsString( '<provider>', $html );
				self::assertSame( 'api.abuse_detected' === $value, str_contains( $html, '&lt;provider&gt;: <code>api.abuse_detected</code>' ) );
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_activity_list_detail_and_notice_render_retry_at_and_bounded_cause_safely(): void {
		[ $presenter, $db, $journal ] = $this->presenter_fixture( array( self::attempt_row( 'provider_rate_limited' ) ) );
		$future                       = time() + 600;
		$past                         = time() - 600;

		try {
			$future_rec       = self::activity_record( 'provider_rate_limited', array(), array( 'retry_at' => $future ) );
			$_GET             = array();
			$db->read_results = array( array(), array(), array( $future_rec ) );
			$index            = self::render_view( 'index', $presenter->activity() );
			$_GET             = array_combine( array( 'attempt', 'reference' ), array( '17', str_repeat( 'a', 32 ) ) );
			$db->read_results = array( array( $future_rec ) );
			$detail           = self::render_view( 'detail', $presenter->activity() );
			$journal->rows    = array();
			$db->read_results = array( array( $future_rec ) );
			$retained         = self::render_view( 'detail', $presenter->activity() );
			$db->read_results = array( array( $future_rec ) );
			$notice           = $presenter->deployment_failure( 'provider_rate_limited', str_repeat( 'a', 32 ), 'update-plugin' );
			self::assertIsArray( $notice );
			$tag = '<time datetime="' . gmdate( 'Y-m-d\TH:i:s\Z', $future ) . '" data-ran-booster-rate-limit="GitHub">';
			foreach ( array( $index, $detail, $retained, $notice['message']['message'] ) as $html ) {
				self::assertStringContainsString( $tag, $html );
				self::assertStringNotContainsString( '&lt;time', $html );
			}

			$_GET             = array();
			$journal->rows    = array( self::attempt_row( 'provider_rate_limited' ) );
			$db->read_results = array( array(), array(), array( self::activity_record( 'provider_rate_limited', array(), array( 'retry_at' => $past ) ) ) );
			self::assertStringNotContainsString( 'data-ran-booster-rate-limit', self::render_view( 'index', $presenter->activity() ) );

			$journal->rows    = array( self::attempt_row( 'upgrader_failed' ) );
			$db->read_results = array( array(), array(), array( self::activity_record( 'upgrader_failed', array(), array( 'branch_reason' => 'core_wordpress_failed' ) ) ) );
			self::assertStringContainsString( '<dt>Cause</dt><dd><code>core_wordpress_failed</code></dd>', self::render_view( 'index', $presenter->activity() ) );

			$journal->rows    = array( self::attempt_row( 'archive_cleanup_failed' ) );
			$db->read_results = array( array(), array(), array( self::activity_record( 'archive_cleanup_failed', array(), array_combine( array( 'branch_reason', 'replaced_outcome' ), array( 'cleanup_also_failed', 'upgrader_failed' ) ) ) ) );
			$replaced         = self::render_view( 'index', $presenter->activity() );
			self::assertStringContainsString( '<dt>Cause</dt><dd>WordPress could not complete the package update', $replaced );
			self::assertStringNotContainsString( '<code>cleanup_also_failed</code>', $replaced );

			foreach ( array(
				array( 'provider', array( 'branch_reason' => 'core_wordpress_failed' ) ),
				array( 'core', array_combine( array( 'branch_reason', 'replaced_outcome' ), array( '<script>sentinel-canary</script>', 'Authorization: Bearer secret-canary' ) ) ),
			) as [ $prov, $facts ] ) {
				$db->read_results = array( array(), array(), array( self::activity_record( 'upgrader_failed', array( 'provenance' => $prov ), $facts ) ) );
				$bad_html         = self::render_view( 'index', $presenter->activity() );
				self::assert_omits_all( $bad_html, array( '<dt>Cause</dt>', 'canary' ) );
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_branch_deployment_rows_render_screened_branch_detail_and_drop_hostile_corpus(): void {
		[ $presenter, $db, $journal ] = $this->presenter_fixture( array( self::attempt_row( 'upgrader_failed' ) ) );
		try {
			$_GET = array();
			foreach ( array( 'temp_backup_restore_failed', 'Requires PHP' ) as $safe_detail ) {
				$db->read_results = array( array(), array(), array( self::activity_record( 'upgrader_failed', array(), array_combine( array( 'branch_reason', 'branch_detail' ), array( 'core_wordpress_failed', $safe_detail ) ) ) ) );
				$html             = self::render_view( 'index', $presenter->activity() );
				self::assert_contains_all( $html, array( '<dt>Cause</dt><dd><code>core_wordpress_failed</code></dd>', '<div><dt>Branch detail</dt><dd>' . esc_html( $safe_detail ) . '</dd></div>' ) );
			}

			$journal->rows    = array( self::attempt_row( 'restoration_uncertain', array( 'state' => 'needs_attention' ) ) );
			$db->read_results = array( array(), array(), array( self::activity_record( 'restoration_uncertain', array( 'status' => 'incomplete' ), array_combine( array( 'deployment_state', 'branch_reason', 'branch_detail' ), array( 'needs_attention', 'core_wordpress_uncertain', 'temp_backup_restore_failed' ) ) ) ) );
			self::assertStringContainsString( '<div><dt>Branch detail</dt><dd>temp_backup_restore_failed</dd></div>', self::render_view( 'index', $presenter->activity() ) );

			$journal->rows = array( self::attempt_row( 'upgrader_failed' ) );
			foreach ( self::hostile_branch_detail_corpus() as [ $hostile_detail, $canary ] ) {
				$db->read_results = array( array(), array(), array( self::activity_record( 'upgrader_failed', array(), array_combine( array( 'branch_reason', 'branch_detail' ), array( 'core_wordpress_failed', $hostile_detail ) ) ) ) );
				self::assert_omits_all( self::render_view( 'index', $presenter->activity() ), array( '<dt>Branch detail</dt>', $canary ) );
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_attempt_detail_view_renders_screened_branch_detail_and_drops_hostile_or_non_core_facts(): void {
		[ $presenter, $db, $journal ] = $this->presenter_fixture( array( self::attempt_row( 'upgrader_failed' ) ) );
		$reference                    = str_repeat( 'a', 32 );
		$_GET                         = array_combine( array( 'attempt', 'reference' ), array( '17', $reference ) );
		try {
			foreach ( array( 'temp_backup_restore_failed', 'Requires PHP' ) as $safe_detail ) {
				$db->read_results = array( array( self::activity_record( 'upgrader_failed', array(), array_combine( array( 'branch_reason', 'branch_detail' ), array( 'core_wordpress_failed', $safe_detail ) ) ) ) );
				$html             = self::render_view( 'detail', $presenter->activity() );
				self::assert_contains_all( $html, array( '<dt>Cause</dt><dd><code>core_wordpress_failed</code></dd>', '<div><dt>Branch detail</dt><dd>' . esc_html( $safe_detail ) . '</dd></div>' ) );
			}

			$journal->rows    = array( self::attempt_row( 'restoration_uncertain', array( 'state' => 'needs_attention' ) ) );
			$needs_attention  = self::activity_record( 'restoration_uncertain', array( 'status' => 'incomplete' ), array_combine( array( 'deployment_state', 'branch_reason', 'branch_detail' ), array( 'needs_attention', 'core_wordpress_uncertain', 'temp_backup_restore_failed' ) ) );
			$db->read_results = array( array( $needs_attention ) );
			self::assert_contains_all(
				self::render_view( 'detail', $presenter->activity() ),
				array(
					'<dt>Cause</dt><dd><code>core_wordpress_uncertain</code></dd>',
					'<div><dt>Branch detail</dt><dd>temp_backup_restore_failed</dd></div>',
				)
			);

			// Pruned attempt detail (retained Activity record) preserves screened branch_detail for needs_attention rows.
			$journal->rows    = array();
			$db->read_results = array( array( $needs_attention ) );
			self::assertStringContainsString( '<div><dt>Branch detail</dt><dd>temp_backup_restore_failed</dd></div>', self::render_view( 'detail', $presenter->activity() ) );

			// Absent or empty branch_detail renders cleanly without an empty Branch detail row.
			$journal->rows = array( self::attempt_row( 'upgrader_failed' ) );
			foreach ( array( array(), array( 'branch_detail' => '' ), array( 'branch_detail' => null ) ) as $absent_facts ) {
				$db->read_results = array( array( self::activity_record( 'upgrader_failed', array(), $absent_facts ) ) );
				self::assertStringNotContainsString( '<dt>Branch detail</dt>', self::render_view( 'detail', $presenter->activity() ) );
			}
			$db->read_results = array( array() );
			self::assertStringNotContainsString( '<dt>Branch detail</dt>', self::render_view( 'detail', $presenter->activity() ) );

			// Non-Core provenance, mismatched attempt ID, ambiguous correlation, and succeeded rows must not project branch_detail.
			foreach ( array(
				array( array( 'provenance' => 'provider' ), array( 'branch_detail' => 'temp_backup_restore_failed' ) ),
				array(
					array(),
					array(
						'deployment_attempt_id' => 99,
						'branch_detail'         => 'temp_backup_restore_failed',
					),
				),
				array(
					array( 'status' => 'succeeded' ),
					array(
						'deployment_state' => 'succeeded',
						'branch_detail'    => 'temp_backup_restore_failed',
					),
				),
			) as [ $overrides, $extra_facts ] ) {
				$db->read_results = array( array( self::activity_record( 'upgrader_failed', $overrides, $extra_facts ) ) );
				self::assertStringNotContainsString( '<dt>Branch detail</dt>', self::render_view( 'detail', $presenter->activity() ) );
			}
			$ambiguous        = self::activity_record( 'upgrader_failed', array(), array( 'branch_detail' => 'temp_backup_restore_failed' ) );
			$db->read_results = array( array( $ambiguous, $ambiguous ) );
			self::assertStringNotContainsString( '<dt>Branch detail</dt>', self::render_view( 'detail', $presenter->activity() ) );

			// Secret-bearing and hostile branch_detail strings are dropped across both presenter and direct view boundaries.
			$detail_record = self::attempt_row(
				'upgrader_failed',
				array(
					'resolved_at' => null,
					'resolved_by' => null,
				)
			);
			foreach ( self::hostile_branch_detail_corpus() as [ $hostile_detail, $canary ] ) {
				$db->read_results = array( array( self::activity_record( 'upgrader_failed', array(), array_combine( array( 'branch_reason', 'branch_detail' ), array( 'core_wordpress_failed', $hostile_detail ) ) ) ) );
				self::assert_omits_all( self::render_view( 'detail', $presenter->activity() ), array( '<dt>Branch detail</dt>', $canary ) );

				$direct = self::render_view(
					'detail',
					array(
						'detail_record' => $detail_record,
						'facts'         => wp_json_encode( array( 'branch_detail' => $hostile_detail ) ),
					)
				);
				self::assert_omits_all( $direct, array( '<dt>Branch detail</dt>', $canary ) );
			}

			// Translated fact labels are escaped at the view boundary.
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Branch detail'] = 'Branch <detail> & "label"';
			try {
				$db->read_results = array( array( self::activity_record( 'upgrader_failed', array(), array( 'branch_detail' => 'Requires PHP' ) ) ) );
				$escaped_html     = self::render_view( 'detail', $presenter->activity() );
				self::assertStringContainsString( '<div><dt>' . esc_html( 'Branch <detail> & "label"' ) . '</dt><dd>Requires PHP</dd></div>', $escaped_html );
				self::assertStringNotContainsString( 'Branch <detail>', $escaped_html );
			} finally {
				unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Branch detail'] );
			}
		} finally {
			$_GET = array();
		}
	}

	/** @return list<array{string, string}> */
	private static function hostile_branch_detail_corpus(): array {
		return array(
			array( 'ghp_' . str_repeat( 'a', 36 ), 'ghp_aaaaaaaa' ),
			array( 'github_pat_' . str_repeat( 'a', 12 ) . '_' . str_repeat( 'b', 16 ), 'github_pat_aaaa' ),
			array( 'ATBB' . str_repeat( 'a', 24 ), 'ATBBaaaaaaaa' ),
			array( 'ATCTT3' . str_repeat( 'a', 24 ), 'ATCTT3aaaaaa' ),
			array( 'Authorization: Bearer secret-bearer-canary', 'secret-bearer-canary' ),
			array( 'Authorization: Basic ' . str_repeat( 'QUJD', 4 ), 'QUJDQUJD' ),
			array( 'whsec_' . str_repeat( 'Ab12', 8 ), 'whsec_Ab12' ),
			array( 'webhook_secret_canary', 'webhook_secret_canary' ),
			array( 'https://codeload.github.com/org/repo/zip/main?token=signed-url-canary', 'signed-url-canary' ),
			array( '<script>alert(1)</script>', '<script>' ),
		);
	}

	/**
	 * @param list<array<string, mixed>> $attempt_rows
	 * @return array{\RAN\Admin\DeploymentAdminPresenter, \RAN\Tests\Activity\ActivityConnection, \RAN\Tests\Deployment\AttemptRepositoryDatabase}
	 */
	private function presenter_fixture( array $attempt_rows ): array {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$journal->rows                           = $attempt_rows;
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		return array( new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) ), $db, $journal );
	}

	/** @param array<string, mixed> $deployment_activity */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Consumed by required view template.
	private static function render_view( string $view, array $deployment_activity ): string {
		$troubleshooting_base = self::BASE_URL;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/' . $view . '.php';
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private static function json_row( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function attempt_row( string $outcome, array $overrides = array() ): array {
		$base = self::json_row( '{"id":17,"source":"manual","operation":"update","package_type":"plugin","package_slug":"example","package_source":"branch","package_source_revision":1,"release_identity":null,"provider":"gh","provider_repository_id":"R_example","requested_ref":"main","resolved_ref":null,"delivery_id":null,"delivery_digest":null,"state":"failed","mutation_started_at":null,"request_json":"{\"repository\":\"org/example\",\"credential_id\":null,\"private\":false,\"configured_branch\":\"main\",\"package_slug\":\"example\",\"subdirectory\":null,\"deployment_policy\":\"manual\",\"initiating_user_id\":1,\"maximum_artifact_bytes\":52428800}","created_at":"2026-11-17 00:00:00","finished_at":"2026-11-17 00:00:01"}' );
		return array_replace(
			$base,
			array(
				'correlation_id' => str_repeat( 'a', 32 ),
				'outcome_code'   => $outcome,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @param array<string, mixed> $extra_facts
	 * @return array<string, mixed>
	 */
	private static function activity_record( string $outcome, array $overrides = array(), array $extra_facts = array() ): array {
		$facts = array_replace(
			self::json_row( '{"deployment_attempt_id":17,"deployment_package_slug":"example","deployment_source":"manual","deployment_state":"failed","deployment_mutation_started_at":null}' ),
			array( 'deployment_outcome' => $outcome ),
			$extra_facts
		);
		$base  = self::json_row( '{"id":1,"provenance":"core","operation":"update","subject_type":"plugin","subject_identity":"example/main.php","adoption_token":"gh:R_example:00000000-0000-4000-8000-000000000001","status":"failed","sort_at":"2026-11-17 00:00:00","provider":"gh"}' );
		return array_replace(
			$base,
			array(
				'correlation' => str_repeat( 'a', 32 ),
				'reason'      => $outcome,
				'facts'       => wp_json_encode( $facts ),
			),
			$overrides
		);
	}
}
