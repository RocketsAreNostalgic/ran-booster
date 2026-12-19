<?php
/**
 * View contract tests for Activity outcomes, failure references, retry guidance, and attempt details.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use RAN\Deployment\DeploymentAttempt;

/** Contracts for Activity failure, outcome, and attempt detail rendering. */
final class TroubleshootingActivityFailuresViewTest extends TroubleshootingViewTestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_journal_outcomes_translate_when_rendered(): void {
		foreach ( array(
			'diagnostics.partial'                   => 'Diagnostics returned a partial report.',
			'diagnostics.passed'                    => 'Diagnostics passed.',
			'diagnostics.failed'                    => 'Diagnostics reported failures.',
			'diagnostics.warning'                   => 'Diagnostics reported warnings.',
			'diagnostics.not_configured'            => 'Diagnostics found missing configuration.',
			'webhook.operation_succeeded'           => 'Webhook operation completed.',
			'webhook.operation_failed'              => 'Webhook operation failed.',
			'webhook.remote_unconfirmed'            => 'The remote webhook outcome is unconfirmed.',
			'webhook.local_persistence_conflict'    => 'Remote webhook work completed; local persistence is unconfirmed.',
			'webhook.local_persistence_unconfirmed' => 'Remote webhook work completed; local persistence is unconfirmed.',
		) as $reason => $source ) {
			self::assertSame( $source, \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', $reason ) );
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source ] = 'Résultat traduit';
			self::assertSame( 'Résultat traduit', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', $reason ) );
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source ] );
		}
	}

	public function test_check_outcomes_have_domain_labels_instead_of_machine_codes(): void {
		self::assertSame( 'No newer release was found.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'succeeded', 'no_newer_candidate' ) );
		self::assertSame( 'Repository branch and archive verified.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'succeeded', 'verified' ) );
		self::assertSame( 'Completion not recorded', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'incomplete', '', 'Resolving revision.' ) );
		self::assertSame( 'Check could not complete.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'unknown_vendor_code' ) );
		self::assertStringContainsString( 'configured package subdirectory', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'subdirectory_unavailable' ) );
		self::assertSame( 'The configured repository subdirectory could not be verified.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'subdirectory_unverified' ) );
		self::assertSame( 'The saved branch could not be found. Check the branch name on the provider.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'rejected', 'ref_not_found' ) );
		self::assertSame( 'The repository or branch lookup was redirected. If the branch was renamed, update the branch in package settings; if the repository was renamed or moved, confirm the current name on the provider, stop managing the package (unlink without deleting), and adopt it again under the new repository name.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'rejected', 'redirect_blocked' ) );
		self::assertStringContainsString( 'Review the package settings', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'unable_to_check' ) );
		self::assertSame( \RAN\Deployment\DeploymentOutcome::message_for_code( 'provider_unavailable' ), \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unavailable' ) );
	}

	public function test_blueprint_export_counts_show_in_the_details_even_when_zero_and_only_inside_their_bounds(): void {
		self::assertSame( 'Blueprint exported.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'succeeded', 'blueprint.exported' ) );
		self::assertSame(
			array(
				'Plugins'     => '2',
				'Themes'      => '0',
				'Credentials' => '999999',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":999999,"plugin_count":2,"theme_count":0}' )
		);
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":-1,"plugin_count":1000000,"theme_count":"2"}' ) );
		self::assertSame(
			array(
				'Plugins'     => '3 (Alpha, Beta, and Gamma)',
				'Themes'      => '4 (Delta and 3 more)',
				'Credentials' => '1 (Work)',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":1,"exported_credentials":"Work\\u001fExtra","exported_plugins":"Alpha\\u001fBeta\\u001fGamma","exported_themes":"Delta","plugin_count":3,"theme_count":4}' )
		);
		self::assertSame(
			array(
				'Plugins'     => '1 (%l)',
				'Themes'      => '2 (%l and 0)',
				'Credentials' => '1 (0)',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":1,"exported_credentials":"0","exported_plugins":"%l","exported_themes":"%l\\u001f0","plugin_count":1,"theme_count":2}' )
		);
		$GLOBALS['ran_booster_list_item_separator'] = '、';
		try {
			self::assertSame( array( 'Plugins' => '3 (Alpha、Beta and 1 more)' ), array_slice( \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"exported_plugins":"Alpha\\u001fBeta","plugin_count":3}' ), 0, 1 ) );
		} finally {
			unset( $GLOBALS['ran_booster_list_item_separator'] );
		}
	}

	public function test_activity_outcomes_separate_status_from_wrapping_message(): void {
		foreach ( array(
			array( 'queued', 'Queued', 'pending', 'informational', 'activity' ),
			array( 'running', 'Running', 'pending', 'informational', 'activity' ),
			array( 'incomplete', 'Unconfirmed', 'neutral', 'none', 'activity' ),
			array( 'succeeded', 'Succeeded', 'ok', 'stable', 'activity' ),
			array( 'updated', 'Updated', 'ok', 'stable', 'activity' ),
			array( 'failed', 'Failed', 'error', 'high', 'activity' ),
			array( 'rejected', 'Rejected', 'neutral', 'none', 'activity' ),
			array( 'skipped', 'Skipped', 'neutral', 'none', 'activity' ),
			array( 'needs_attention', 'Needs attention', 'error', 'high', 'activity' ),
			array( 'other', 'Unknown', 'neutral', 'none', 'activity' ),
			array( 'other', 'other', 'neutral', 'none', 'deployment' ),
		) as [ $state, $expected_label, $tone, $intent, $source ] ) {
			$message = 'incomplete' === $state ? 'Completion not recorded' : 'A long <result> with an explanatory message.';
			if ( 'Queued' === $expected_label ) {
				$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Queued'] = 'Quoted "label" & <state>';
				$expected_label = 'Quoted "label" & <state>';
			}
			$deployment_activity  = array(
				'items' => array(
					array(
						'record_source'      => $source,
						'activity_record_id' => '42',
						'state'              => $state,
						'provider_label'     => 'A long source identifier',
						'package_type'       => 'succeeded' === $state ? 'plugin' : 'provider',
						'subject_identity'   => 'example/example.php',
						'provenance'         => 'provider',
						'operation'          => 'provider.check',
						'message'            => 'A long <result> with an explanatory message.',
						'reason'             => 'test.reason',
						'remediation'        => 'Try again.',
					),
				),
			);
			$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'data-ran-booster-activity-row="42"', $html );
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Queued'] );
			self::assertStringContainsString( 'data-label="Source">' . ( 'activity' === $source ? 'A long source identifier' : 'Branch deployment' ) . '</td>', $html );
			if ( 'succeeded' === $state ) {
				self::assertStringContainsString( 'Plugin: example/example.php', $html );
			}
			self::assertStringContainsString( 'is-' . $intent . '-intent ran-booster-deployment-state ran-booster-deployment-state--' . $state . '" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '">' . esc_html( $expected_label ) . '</span>', $html );
			if ( 'deployment' === $source ) {
				self::assertStringNotContainsString( 'ran-booster-attempt-row__message', $html );
			} else {
				self::assertStringContainsString( '<span class="ran-booster-attempt-row__message">' . esc_html( $message ) . '</span>', $html );
				self::assertStringContainsString( '<dt>Reported by</dt><dd>Reported by Git provider</dd>', $html );
				self::assertStringContainsString( '<dt>Reason</dt><dd>test.reason</dd>', $html );
				self::assertStringContainsString( '<dt>Remediation</dt><dd>Try again.</dd>', $html );
				self::assertStringNotContainsString( '<result>', $html );
			}

			$document        = new \DOMDocument();
			$previous_errors = libxml_use_internal_errors( true );
			try {
				$document->loadHTML( $html );
			} finally {
				libxml_clear_errors();
				libxml_use_internal_errors( $previous_errors );
			}
			$xpath = new \DOMXPath( $document );
			$hosts = $xpath->query( '//span[@class="ran-booster-attempt-row__outcome"]/span[@data-ran-booster-badge]' );
			self::assertInstanceOf( \DOMNodeList::class, $hosts );
			self::assertCount( 1, $hosts );
			$host = $hosts->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $host );
			self::assertSame( $expected_label, $xpath->evaluate( 'string(.)', $host ) );
			self::assertSame( $intent, $host->getAttribute( 'data-ran-booster-badge-intent' ) );
			self::assertSame( 'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $intent . '-intent ran-booster-deployment-state ran-booster-deployment-state--' . $state, $host->getAttribute( 'class' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(./*)', $host ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(.//*[@role or @aria-live])', $host ) );
			self::assertSame( 'activity' === $source ? 1.0 : 0.0, $xpath->evaluate( 'count(./following-sibling::span[@class="ran-booster-attempt-row__message"])', $host ) );
		}
	}

	public function test_activity_renders_only_closed_observation_facts(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source' => 'activity',
					'state'         => 'failed',
					'operation'     => 'core.diagnostics',
					'facts'         => '{"diagnostic_passed":3,"diagnostic_warning":1,"diagnostic_failed":2,"diagnostic_not_configured":0,"partial_reason":"deadline_exhausted","expiry_state":"unknown","expires_at":null,"webhook_state":"partial","webhook_delivery":"configured_pending_delivery","webhook_persistence":"not_confirmed","webhook_local_code":"write_failed","authorization":"Bearer private-token","message":"<script>private</script>"}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();
		foreach ( array(
			'Diagnostics passed'               => '3',
			'Diagnostic warnings'              => '1',
			'Diagnostics failed'               => '2',
			'Diagnostics not configured'       => '0',
			'Credential expiry'                => 'Unknown',
			'Webhook operation'                => 'Partially completed',
			'Webhook delivery'                 => 'Configured; delivery not yet verified',
			'Webhook local record'             => 'Not confirmed',
			'Diagnostic partial-result reason' => 'deadline_exhausted',
		) as $expected_key => $expected_value ) {
			self::assertStringContainsString( '<dt>' . $expected_key . '</dt><dd>' . $expected_value . '</dd>', $html );
		}
		self::assertStringNotContainsString( 'private-token', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( 'Credential expires (UTC)', $html );
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"diagnostic_failed":99,"expiry_state":"<script>","webhook_local_code":["private-token"]}' ) );
		self::assertSame( array( 'Webhook local result code' => '404' ), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"webhook_local_code":"404"}' ) );
		self::assertSame( array( 'Credential expiry' => 'Known' ), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"expiry_state":"known","expires_at":"2026-01-01T00:00:00Z\\u0000"}' ) );
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{invalid' ) );
		self::assertSame(
			array(
				'Credential expiry'        => 'Known',
				'Credential expires (UTC)' => '2026-11-01T12:00:00Z',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"expiry_state":"known","expires_at":"2026-11-01T12:00:00Z"}' )
		);
	}

	public function test_activity_distinguishes_provider_reports_from_core_records(): void {
		foreach ( array(
			'provider' => 'Reported by Git provider',
			'core'     => 'Recorded by Core',
		) as $provenance => $expected_label ) {
			$deployment_activity  = array(
				'items' => array(
					array(
						'record_source' => 'activity',
						'provenance'    => $provenance,
						'state'         => 'succeeded',
						'message'       => 'Repository inspected.',
						'operation'     => 'gh.inspect',
					),
				),
			);
			$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<dt>Reported by</dt><dd>' . $expected_label . '</dd>', $html );
			self::assertStringNotContainsString( 'Reconcile stopped worker', $html );
		}
	}

	public function test_a_stopped_attempt_never_offers_release_for_whoever_holds_the_lock_now(): void {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$journal->rows                           = array( self::attempt_row( 'worker_stopped' ) );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$token                                   = '1700000000.123456789123456789123456789';
		$previous_database                       = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = $journal;
		$_GET            = array(
			'attempt'   => '17',
			'reference' => str_repeat( 'a', 32 ),
		);
		$rendered        = array();
		try {
			// A later, unrelated Booster operation holds the lock with its own record, then a foreign lock row does.
			foreach ( array( $token, '1700000001' ) as $row ) {
				$journal->option_rows = array(
					'auto_updater.lock' => $row,
					\RAN\WordPress\WordPressUpdaterLock::OWNER_OPTION => $token . '|package_operation|1700000000',
				);
				$db->read_results     = array( array() );
				$deployment_activity  = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
				$rendered[] = (string) ob_get_clean();
			}
		} finally {
			$_GET = array();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
			$GLOBALS['wpdb'] = $previous_database;
		}

		// The attempt record holds no lock token, so nothing ties the current holder to this attempt.
		self::assertCount( 2, $rendered );
		foreach ( $rendered as $page ) {
			self::assertStringContainsString( 'Deployment activity details', $page );
			self::assertStringContainsString( '<dt>Activity ID</dt>', $page );
			self::assertStringContainsString( 'Copy activity ID', $page );
			self::assertStringContainsString( '<dt>Requested branch or commit</dt>', $page );
			self::assertStringNotContainsString( '<dt>Reference</dt>', $page );
			self::assertStringNotContainsString( '<dt>Requested reference</dt>', $page );
			self::assertStringNotContainsString( 'release-updater-lock', $page );
		}
	}

	public function test_a_run_the_pause_refused_shows_as_skipped_in_activity(): void {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$row                                     = self::attempt_row( 'source_paused' );
		$journal->rows                           = array( $row );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$facts                                   = array(
			'deployment_attempt_id'          => 17,
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'source_paused',
			'deployment_mutation_started_at' => null,
		);
		$record                                  = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => '<script>canary</script>',
			'status'           => 'failed',
			'reason'           => 'source_paused',
			'sort_at'          => '2026-11-17 00:00:00',
			'provider'         => 'gh',
			'facts'            => wp_json_encode( $facts ),
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		try {
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();

			self::assertSame( 'skipped', $deployment_activity['items'][0]['state'] );
			self::assertStringContainsString( '>Skipped</span>', $html );
			self::assertStringNotContainsString( '>Failed</span>', $html );

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$detail = (string) ob_get_clean();

			self::assertStringContainsString( '<dt>State</dt><dd><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent ran-booster-deployment-state ran-booster-deployment-state--skipped" data-ran-booster-badge data-ran-booster-badge-intent="none">Skipped</span></dd>', $detail );
			self::assertStringNotContainsString( 'Failure reason', $detail );
		} finally {
			$_GET = array();
		}
	}

	public function test_working_copy_list_and_detail_copy_requires_core_provenance_and_exact_tuple(): void {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$row                                     = self::attempt_row( 'policy_blocked' );
		$journal->rows                           = array( $row );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$facts                                   = array(
			'branch_refusal'                 => 'target_is_working_copy',
			'deployment_attempt_id'          => 17,
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'policy_blocked',
			'deployment_mutation_started_at' => null,
		);
		$record                                  = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => '<script>canary</script>',
			'status'           => 'failed',
			'reason'           => 'policy_blocked',
			'sort_at'          => '2026-11-17 00:00:00',
			'provider'         => 'gh',
			'facts'            => wp_json_encode( $facts ),
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		try {
			foreach ( array( 'core', 'provider' ) as $provenance ) {
				$record['provenance'] = $provenance;
				$_GET                 = array();
				$db->read_results     = array( array(), array(), array( $record ) );
				$deployment_activity  = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
				$index               = (string) ob_get_clean();
				$_GET                = array(
					'attempt'   => '17',
					'reference' => str_repeat( 'a', 32 ),
				);
				$db->read_results    = array( array( $record ) );
				$deployment_activity = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
				$detail = (string) ob_get_clean();
				foreach ( array( $index, $detail ) as $html ) {
					self::assertStringContainsString( 'core' === $provenance ? 'version-controlled working copy' : 'A package update policy blocked', $html );
					self::assertStringNotContainsString( '<script>canary</script>', $html );
				}
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_source_code_list_and_detail_use_screened_core_failure_references(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get                            = $_GET;
		$had_options                             = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$previous_options                        = $GLOBALS['ran_booster_activity_options'] ?? null;
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$row                                     = array(
			'id'                      => 17,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => null,
			'outcome_code'            => 'provider_request_invalid',
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800,"installed_identifier":"example/main.php","adoption_token":"gh:R_example:00000000-0000-4000-8000-000000000001"}',
			'created_at'              => '2026-11-17 00:00:00',
			'finished_at'             => '2026-11-17 00:00:01',
		);
		$journal->rows                           = array( $row );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$facts                                   = array(
			'source_code'                    => 'api.abuse_detected',
			'deployment_attempt_id'          => 17,
			'deployment_package_slug'        => 'example',
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'provider_request_invalid',
			'deployment_mutation_started_at' => null,
		);
		$record                                  = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/main.php',
			'adoption_token'   => 'gh:R_example:00000000-0000-4000-8000-000000000001',
			'status'           => 'failed',
			'reason'           => 'provider_request_invalid',
			'sort_at'          => '2026-11-17 00:00:00',
			'provider'         => 'gh',
			'facts'            => wp_json_encode( $facts ),
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		try {
			foreach ( array( 'core', 'provider' ) as $provenance ) {
				$record['provenance'] = $provenance;
				$_GET                 = array();
				$db->read_results     = array( array(), array(), array( $record ) );
				$deployment_activity  = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
				$index               = (string) ob_get_clean();
				$_GET                = array(
					'attempt'   => '17',
					'reference' => str_repeat( 'a', 32 ),
				);
				$db->read_results    = array( array( $record ) );
				$deployment_activity = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
				$detail = (string) ob_get_clean();
				foreach ( array( $index, $detail ) as $html ) {
					if ( 'core' === $provenance ) {
						self::assertSame( 1, substr_count( $html, '<dt>Failure reference</dt>' ) );
						self::assertStringNotContainsString( '<dt>Source code</dt>', $html );
						self::assertStringContainsString( 'api.abuse_detected', $html );
						self::assertStringContainsString( 'GitHub', $html );
					} else {
						self::assertStringNotContainsString( 'api.abuse_detected', $html );
					}
					self::assertStringNotContainsString( '<script>canary</script>', $html );
				}
			}
			$record['provenance'] = 'core';
			$valid_record         = $record;
			foreach ( array(
				array( 'status' => 'succeeded' ),
				array( 'status' => 'incomplete' ),
				array( 'status' => 'skipped' ),
				array( 'provenance' => 'provider' ),
				array( 'operation' => 'delete' ),
				array( 'operation' => 'credential.save' ),
			) as $change ) {
				$record           = array_replace( $valid_record, $change );
				$_GET             = array(
					'attempt'   => '17',
					'reference' => str_repeat( 'a', 32 ),
				);
				$db->read_results = array( array( $record ) );
				self::assertNull( $presenter->activity()['source_reference'] ?? null, implode( ', ', array_keys( $change ) ) );
				$_GET             = array();
				$db->read_results = array( array(), array(), array( $record ) );
				$listing          = $presenter->activity();
				self::assertNull( $listing['items'][0]['source_reference'] ?? null, implode( ', ', array_keys( $change ) ) );
			}
			$spaced           = array_replace( $valid_record, array( 'subject_identity' => 'example/My Plugin.php' ) );
			$_GET             = array();
			$db->read_results = array( array(), array(), array( $spaced ) );
			self::assertSame( 'api.abuse_detected', $presenter->activity()['items'][0]['source_reference'] );
			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$journal->rows       = array( array_replace( $row, array( 'request_json' => str_replace( 'example/main.php', 'example/My Plugin.php', $row['request_json'] ) ) ) );
			$db->read_results    = array( array( $spaced ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'GitHub: <code>api.abuse_detected</code>', (string) ob_get_clean() );
			$journal->rows       = array( $row );
			$record              = $valid_record;
			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $record, $record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringNotContainsString( 'api.abuse_detected', (string) ob_get_clean() );
			$db->read_results    = array( false );
			$deployment_activity = $presenter->activity();
			self::assertFalse( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'repository or credential configuration is invalid', (string) ob_get_clean() );
			foreach ( array(
				'failed'          => 'provider_request_invalid',
				'running'         => null,
				'needs_attention' => 'restoration_uncertain',
			) as $state => $outcome ) {
				$journal->rows = array(
					array_replace(
						$row,
						array(
							'state'        => $state,
							'outcome_code' => $outcome,
							'finished_at'  => null === $outcome ? null : $row['finished_at'],
						)
					),
				);
				if ( 'needs_attention' === $state ) {
					$journal->rows[] = array_replace(
						$row,
						array(
							'id'             => 18,
							'correlation_id' => str_repeat( 'b', 32 ),
							'state'          => 'succeeded',
							'outcome_code'   => 'deployed',
						)
					);
				}
				foreach ( array( false, true ) as $throwing ) {
					// WordPress query filters can throw through get_results(), rather than returning false.
					$db->read_failure    = $throwing ? new \RuntimeException( 'Optional Activity query filter failed.' ) : null;
					$db->read_results    = array( false );
					$deployment_activity = $presenter->activity();
					self::assertFalse( $deployment_activity['unavailable'] );
					self::assertNotNull( $deployment_activity['detail'] );
					self::assertNull( $deployment_activity['source_reference'] ?? null );
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
					$html     = (string) ob_get_clean();
					$expected = 'running' === $state ? 'Reconcile stopped worker' : ( 'needs_attention' === $state ? 'Booster verified a later deployment' : 'repository or credential configuration is invalid' );
					self::assertStringContainsString( $expected, $html );
					if ( 'needs_attention' === $state ) {
						self::assertSame( 18, $deployment_activity['later_verified_attempt']?->get_id() );
					}
				}
				$db->read_failure = null;
			}
			$journal->rows    = array( $row );
			$without_activity = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts );
			self::assertFalse( $without_activity->activity()['unavailable'] );
			$journal->fail_reads = true;
			$deployment_activity = $presenter->activity();
			self::assertTrue( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'Deployment activity is temporarily unavailable.', (string) ob_get_clean() );
			$journal->fail_reads        = false;
			$record['provider']         = 'bb';
			$record['operation']        = 'credential.validate';
			$record['subject_type']     = 'provider';
			$record['status']           = 'rejected';
			$record['subject_identity'] = 'bb';
			$record['reason']           = 'credential.invalid';
			$record['facts']            = wp_json_encode( array( 'source_code' => 'api.abuse_detected' ) );
			$_GET                       = array();
			$db->read_results           = array( array(), array(), array( $record ) );
			$deployment_activity        = $presenter->activity( array( 'bb' => '<provider>' ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '&lt;provider&gt;: <code>api.abuse_detected</code>', $html );
			self::assertStringNotContainsString( '<provider>', $html );
			$credential_record = $record;
			foreach ( array(
				'credential.invalid'          => 'rejected',
				'credential.unavailable'      => 'failed',
				'credential.rate_limited'     => 'failed',
				'credential.invalid_response' => 'failed',
			) as $reason => $status ) {
				$record           = array_replace(
					$credential_record,
					array(
						'reason' => $reason,
						'status' => $status,
					)
				);
				$db->read_results = array( array(), array(), array( $record ) );
				$listing          = $presenter->activity();
				self::assertSame( 'api.abuse_detected', $listing['items'][0]['source_reference'] );
				foreach ( array( array( 'status' => 'succeeded' ), array( 'provenance' => 'provider' ), array( 'operation' => 'credential.save' ) ) as $change ) {
					$db->read_results = array( array(), array(), array( array_replace( $record, $change ) ) );
					$listing          = $presenter->activity();
					self::assertNull( $listing['items'][0]['source_reference'] ?? null );
				}
			}
			$record                     = $credential_record;
			$record['provider']         = 'missing-provider';
			$record['subject_identity'] = 'missing-provider';
			$db->read_results           = array( array(), array(), array( $record ) );
			$deployment_activity        = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			self::assertStringContainsString( 'missing-provider: <code>api.abuse_detected</code>', (string) ob_get_clean() );
			$translations = $GLOBALS['ran_booster_admin_test_translations'];
			try {
				$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Failure reference'] = 'Same label';
				$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Credential expiry'] = 'Same label';
				foreach ( array( null, 'secret_orchid', "api.error\n", 'api%2eerror', 123, array( 'api.error' ), 'api.abuse_detected' ) as $value ) {
					$record['facts']     = wp_json_encode(
						array(
							'expiry_state' => 'not_reported',
							'source_code'  => $value,
						)
					);
					$db->read_results    = array( array(), array(), array( $record ) );
					$deployment_activity = $presenter->activity();
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
					$html = (string) ob_get_clean();
					self::assertStringContainsString( 'Not reported', $html );
					self::assertSame( 'api.abuse_detected' === $value, str_contains( $html, 'missing-provider: <code>' ) );
					$_GET                = array(
						'attempt'   => '17',
						'reference' => str_repeat( 'a', 32 ),
					);
					$detail_record       = array_replace(
						$valid_record,
						array(
							'facts' => wp_json_encode(
								array_replace(
									$facts,
									array(
										'source_code'  => $value,
										'expiry_state' => 'not_reported',
									)
								)
							),
						)
					);
					$db->read_results    = array( array( $detail_record ) );
					$deployment_activity = $presenter->activity();
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
					self::assertSame( 'api.abuse_detected' === $value, str_contains( (string) ob_get_clean(), 'GitHub: <code>' ) );
					$_GET = array();

				}
			} finally {
				$GLOBALS['ran_booster_admin_test_translations'] = $translations;
			}
		} finally {
			$_GET = $previous_get;
			if ( $had_options ) {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			} else {
				unset( $GLOBALS['ran_booster_activity_options'] );
			}
		}
	}

	public function test_activity_list_detail_and_notice_render_retry_at_and_bounded_cause_safely(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get                            = $_GET;
		$had_options                             = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$previous_options                        = $GLOBALS['ran_booster_activity_options'] ?? null;
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$future                                  = time() + 600;
		$past                                    = time() - 600;
		$base_record                             = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/main.php',
			'adoption_token'   => 'gh:R_example:00000000-0000-4000-8000-000000000001',
			'status'           => 'failed',
			'reason'           => 'provider_rate_limited',
			'sort_at'          => '2026-12-11 19:00:00',
			'provider'         => 'gh',
		);
		$base_facts                              = array(
			'deployment_attempt_id'          => 17,
			'deployment_package_slug'        => 'example',
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'provider_rate_limited',
			'deployment_mutation_started_at' => null,
		);

		try {
			// 1. Future retry_at renders <time data-ran-booster-rate-limit="GitHub"> in list, detail, retained detail, and failure notice.
			$journal->rows       = array( self::attempt_row( 'provider_rate_limited' ) );
			$rate_limit_record   = array_replace( $base_record, array( 'facts' => wp_json_encode( $base_facts + array( 'retry_at' => $future ) ) ) );
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $rate_limit_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$index = (string) ob_get_clean();

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $rate_limit_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$detail = (string) ob_get_clean();

			// Pruned attempt row falls back to retained detail and preserves <time> rendering.
			$journal->rows       = array();
			$db->read_results    = array( array( $rate_limit_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$retained_detail = (string) ob_get_clean();

			$db->read_results = array( array( $rate_limit_record ) );
			$notice           = $presenter->deployment_failure( 'provider_rate_limited', str_repeat( 'a', 32 ), 'update-plugin' );
			self::assertIsArray( $notice );
			$expected_time_tag = '<time datetime="' . gmdate( 'Y-m-d\TH:i:s\Z', $future ) . '" data-ran-booster-rate-limit="GitHub">';
			foreach ( array( $index, $detail, $retained_detail, $notice['message']['message'] ) as $html ) {
				self::assertStringContainsString( $expected_time_tag, $html );
				self::assertStringNotContainsString( '&lt;time', $html );
				self::assertStringNotContainsString( '<dt>Cause</dt>', $html );
			}

			// 2. Passed retry_at cleanly omits <time> and restores the unchanged base sentence.
			$journal->rows       = array( self::attempt_row( 'provider_rate_limited' ) );
			$past_record         = array_replace( $base_record, array( 'facts' => wp_json_encode( $base_facts + array( 'retry_at' => $past ) ) ) );
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $past_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$past_index = (string) ob_get_clean();
			self::assertStringContainsString( 'The Git provider rate limit was reached.', $past_index );
			self::assertStringNotContainsString( 'data-ran-booster-rate-limit', $past_index );

			// 3. Closed updater branch_reason renders as a <code> Cause row in list and detail; notice keeps the outcome sentence.
			$journal->rows       = array( self::attempt_row( 'upgrader_failed' ) );
			$reason_record       = array_replace(
				$base_record,
				array(
					'reason' => 'upgrader_failed',
					'facts'  => wp_json_encode(
						array_replace(
							$base_facts,
							array(
								'deployment_outcome' => 'upgrader_failed',
								'branch_reason'      => 'core_wordpress_failed',
							)
						)
					),
				)
			);
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $reason_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$reason_index = (string) ob_get_clean();

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $reason_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$reason_detail = (string) ob_get_clean();
			foreach ( array( $reason_index, $reason_detail ) as $html ) {
				self::assertSame( 1, substr_count( $html, '<dt>Cause</dt><dd><code>core_wordpress_failed</code></dd>' ) );
			}
			$db->read_results = array( array( $reason_record ) );
			$reason_notice    = $presenter->deployment_failure( 'upgrader_failed', str_repeat( 'a', 32 ), 'update-plugin' );
			self::assertIsArray( $reason_notice );
			self::assertStringContainsString( 'WordPress could not complete the package update', $reason_notice['message']['message'] );
			self::assertStringNotContainsString( 'core_wordpress_failed', $reason_notice['message']['message'] );

			// 4. Cleanup-replaced outcome renders the real outcome's existing sentence as Cause in list and detail.
			$journal->rows       = array( self::attempt_row( 'archive_cleanup_failed' ) );
			$replaced_record     = array_replace(
				$base_record,
				array(
					'reason' => 'archive_cleanup_failed',
					'facts'  => wp_json_encode(
						array_replace(
							$base_facts,
							array(
								'deployment_outcome' => 'archive_cleanup_failed',
								'branch_reason'      => 'cleanup_also_failed',
								'replaced_outcome'   => 'upgrader_failed',
							)
						)
					),
				)
			);
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $replaced_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$replaced_index = (string) ob_get_clean();

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $replaced_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$replaced_detail = (string) ob_get_clean();
			foreach ( array( $replaced_index, $replaced_detail ) as $html ) {
				self::assertStringContainsString( '<dt>Cause</dt><dd>WordPress could not complete the package update', $html );
				self::assertStringNotContainsString( '<code>cleanup_also_failed</code>', $html );
			}

			// 5. Untrusted/sentinel cause or non-core provenance omits the Cause row and leaks nothing.
			foreach ( array(
				array(
					'provenance' => 'provider',
					'facts'      => wp_json_encode( array_replace( $base_facts, array( 'branch_reason' => 'core_wordpress_failed' ) ) ),
				),
				array(
					'provenance' => 'core',
					'facts'      => wp_json_encode(
						array_replace(
							$base_facts,
							array(
								'branch_reason'    => '<script>sentinel-canary</script>',
								'replaced_outcome' => 'Authorization: Bearer secret-canary',
							)
						)
					),
				),
			) as $untrusted ) {
				$bad_record          = array_replace( $reason_record, $untrusted );
				$_GET                = array();
				$db->read_results    = array( array(), array(), array( $bad_record ) );
				$deployment_activity = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
				$bad_html = (string) ob_get_clean();
				self::assertStringNotContainsString( '<dt>Cause</dt>', $bad_html );
				self::assertStringNotContainsString( 'canary', $bad_html );
			}
		} finally {
			$_GET = $previous_get;
			if ( $had_options ) {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			} else {
				unset( $GLOBALS['ran_booster_activity_options'] );
			}
		}
	}

	public function test_deployment_activity_shows_the_recorded_failure_reason(): void {
		$attempt             = DeploymentAttempt::from_database(
			array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( 'a', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'release_identity'        => null,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-1',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'failed',
				'mutation_started_at'     => null,
				'outcome_code'            => 'provider_rate_limited',
				'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
			)
		);
		$deployment_activity = array(
			'items'                 => array( $attempt->safe_data() ),
			'unavailable'           => false,
			'has_cursor'            => false,
			'activity_filter_key'   => str_repeat( 'a', 64 ),
			'next_cursor'           => 'v1|cursor|2026-07-23 06:00:00|activity|1',
			'package_settings_urls' => array(
				'plugin' => array(
					'example' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
				),
			),
			'filter_options'        => array(
				'providers' => array(
					array(
						'value' => 'gh',
						'label' => 'GitHub',
					),
				),
				'packages'  => array(
					array(
						'value' => 'non-package',
						'label' => 'Non-package events',
					),
					array(
						'value' => '["gh","plugin","example/example.php"]',
						'label' => 'GitHub · Plugin: Example (example/example.php)',
					),
				),
			),
			'filter_state'          => array(
				'provider' => 'gh',
				'package'  => '["gh","plugin","example/example.php"]',
			),
		);
		$deployment_activity['items'][0]['activity_record_id'] = '9007199254740993';
		$troubleshooting_base                                  = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		// The Troubleshooting page supplies the single Card frame; Activity is a plain section within it.
		self::assertStringContainsString( '<section class="ran-booster-activity" aria-labelledby="ran-booster-activity-heading" data-ran-booster-activity', $html );
		self::assertStringNotContainsString( 'data-ran-booster-card="activity"', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-filter="' . str_repeat( 'a', 64 ) . '"', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-list', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-row="9007199254740993"', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-load-older', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-progress', $html );
		self::assertStringContainsString(
			'<p class="screen-reader-text" data-ran-booster-activity-announcement role="status" aria-live="polite"></p>',
			$html
		);
		self::assertStringContainsString( 'data-ran-booster-activity-error tabindex="-1" hidden', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__subject">Subject</th>', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__source">Source</th>', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__activity">Activity</th>', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__outcome">Outcome</th>', $html );
		self::assertStringNotContainsString( '>Details</th>', $html );
		self::assertStringContainsString( 'data-label="Subject"', $html );
		self::assertStringContainsString( '<select id="ran-booster-activity-provider" name="activity_provider">', $html );
		self::assertStringContainsString( '<option value="">All Git providers</option>', $html );
		self::assertStringContainsString( 'value="gh"  selected="selected">GitHub</option>', $html );
		self::assertStringContainsString( '<label class="screen-reader-text" for="ran-booster-activity-package">Activity subject</label>', $html );
		self::assertStringContainsString( '<option value="">All subjects</option>', $html );
		self::assertStringContainsString( '<option value="non-package" >Non-package events</option>', $html );
		self::assertStringContainsString( 'value="[&quot;gh&quot;,&quot;plugin&quot;,&quot;example/example.php&quot;]"  selected="selected">GitHub · Plugin: Example (example/example.php)</option>', $html );
		self::assertStringContainsString( '>Clear filters</a>', $html );
		self::assertStringContainsString( 'activity_provider=gh&amp;activity_package=%5B%22gh%22%2C%22plugin%22%2C%22example%2Fexample.php%22%5D&amp;before=v1%7Ccursor', $html );
		self::assertStringContainsString( 'data-label="Source"', $html );
		self::assertStringContainsString( 'data-label="Source">Branch deployment</td>', $html );
		self::assertStringContainsString( 'ran-booster-deployment-state--failed" data-ran-booster-badge data-ran-booster-badge-intent="high">Failed</span>', $html );
		self::assertStringContainsString( 'data-label="Activity"', $html );
		self::assertStringContainsString( 'data-label="Outcome"', $html );
		self::assertStringContainsString( 'Review recorded checks and deployments.', $html );
		self::assertStringNotContainsString( 'Published release', $html );
		self::assertStringContainsString( '<dl class="ran-booster-activity__details">', $html );
		self::assertStringContainsString( '<dt>Failure reason</dt><dd>The Git provider rate limit was reached.', $html );
		self::assertStringContainsString( 'Wait for its quota to reset', $html );
		self::assertStringContainsString( '<dt>Activity ID</dt>', $html );
		self::assertStringContainsString( '<dt>Requested branch or commit</dt>', $html );
		self::assertStringNotContainsString( '<dt>Reference</dt>', $html );
		self::assertStringNotContainsString( '<dt>Requested reference</dt>', $html );
		self::assertStringNotContainsString( 'Support reference', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins&amp;package=plugin%2Fexample.php', $html );
		self::assertStringContainsString( 'Open plugin settings', $html );
	}

	/** @return array<string, mixed> A failed manual Branch attempt with the given outcome. */
	private static function attempt_row( string $outcome ): array {
		return array(
			'id'                      => 17,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome,
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-11-17 00:00:00',
			'finished_at'             => '2026-11-17 00:00:01',
		);
	}
}
