<?php
/**
 * Unit tests for SupportReport closed-vocabulary projection, redaction, and output bounds.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\{After, Before, DataProvider, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCoordinator};
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\RepositoryProvider\{ProviderFailure, ProviderRegistry};
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\{Database, PluginRepository, ThemeRepository};
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\{CapturesBoosterLog, TempDirectoryTrait};
use RAN\Troubleshooting\{CoreSelfUpdateStatus, InstallationFacts, SupportReport};
use RAN\WordPress\{CoreSelfUpdateNativeTarget, CoreSelfUpdatePolicy};
use RAN\WPReleaseUpdater\V1\Runtime\{ReleaseFailure, RequestProtocolValidator};

require_once __DIR__ . '/SupportReportWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for bounded SupportReport JSON projection and privacy redaction. */
final class SupportReportTest extends TestCase {
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	#[Before]
	public function prime_activity_options(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	#[After]
	public function reset_state(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_support_header_failure'], $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'], $GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ] );
	}

	public function test_listing_context_and_source_codes_are_omitted_even_when_they_are_valid_display_values(): void {
		$this->environment();
		$canaries = array( 'release-1.2.3', 'tag_not_version', '9876543210123456789', 'wp_http.transport_other' );
		$listing  = TroubleshootingTestFixtures::assoc(
			search_exhausted: true,
			diagnostics: TroubleshootingTestFixtures::assoc( scanned_count: 4, dropped_count: 1, drops: array( TroubleshootingTestFixtures::assoc( tag: $canaries[0], reason: $canaries[1], release_identity: $canaries[2] ) ), truncated: false ),
			source_code: $canaries[3]
		);
		$row      = TroubleshootingTestFixtures::diagnostic_row( 'gh.repository.reachable', 'pass', $canaries[0], $canaries[1] ) + $listing;
		$text     = $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository(), storage: $listing, fresh_diagnostics: TroubleshootingTestFixtures::assoc( state: 'completed', local: array(), providers: array( 'gh' => array( $row ) ) ) )['text'];
		self::assertStringContainsString( 'gh.repository.reachable', $text, 'Positive control: the supplied fresh diagnostic was projected.' );
		TroubleshootingTestFixtures::assert_none_contained( array_merge( $canaries, array( 'release_identity', 'search_exhausted' ) ), $text );
	}

	public function test_core_projection_preserves_recorded_operator_history_and_rejects_untrusted_values(): void {
		$lines = self::core_update_lines( TroubleshootingTestFixtures::assoc( reason: 'preference_disabled', last_check: 1700000000, last_successful_check: 1699999000, last_check_outcome: 'failed', last_check_code: 'check_failed', check_cooldown_until: 1700000300 ) );
		TroubleshootingTestFixtures::assert_assoc( $lines, reason: 'preference_disabled', last_successful_check: gmdate( 'c', 1699999000 ), last_check_outcome: 'failed', last_check_code: 'check_failed', check_cooldown_until: gmdate( 'c', 1700000300 ), last_check: gmdate( 'c', 1700000000 ) );
		self::assertArrayNotHasKey( 'next_check', $lines );

		foreach ( array( 'download_digest_mismatch', 'download_size_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible', 'github_updater_installed_header_missing', 'acquisition_failed', 'outcome_uncertain' ) as $code ) {
			self::assertSame( $code, self::core_update_lines( array( 'updater_code' => $code ) )['updater_code'], $code );
		}
		foreach ( array( 'private_failure_details', 'github_updater_/etc/passwd' ) as $rejected_code ) {
			self::assertSame( 'Unknown', self::core_update_lines( array( 'updater_code' => $rejected_code ) )['updater_code'], $rejected_code );
		}
		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			self::assertSame( $outcome, self::core_update_lines( array( 'last_check_outcome' => $outcome ) )['last_check_outcome'], $outcome );
		}

		foreach ( array(
			'out-of-range and untrusted values' => TroubleshootingTestFixtures::assoc( last_check_outcome: 'private_outcome', last_check_code: '/private/path', last_successful_check: 0, check_cooldown_until: 253402300800 ),
			'empty payload'                     => array(),
			'null fields'                       => TroubleshootingTestFixtures::assoc( last_successful_check: null, check_cooldown_until: null, last_check_outcome: null, last_check_code: null ),
			'numeric strings and private code'  => TroubleshootingTestFixtures::assoc( last_successful_check: '1700000000', check_cooldown_until: '1700000300', last_check_outcome: null, last_check_code: 'private_token_canary' ),
		) as $label => $input ) {
			TroubleshootingTestFixtures::assert_fields( self::core_update_lines( $input ), array_fill_keys( array( 'last_check_outcome', 'last_check_code', 'last_successful_check', 'check_cooldown_until' ), 'Unknown' ), $label );
		}
	}

	public function test_real_generation_redacts_all_sections_and_uses_consistent_placeholders(): void {
		$this->environment();
		$memory = new DiagnosticRunMemory();
		$runs   = new DiagnosticRunFixture( $memory );
		self::assertTrue( $runs->save( 'gh', self::diagnostic_run() ) );

		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store(
			array( TroubleshootingTestFixtures::activity_row( '17', operation: 'diagnostics.run', status: 'failed', subject_identity: 'private-package-canary', provider: 'privateprovider', reason: 'diagnostics.partial', facts: '{"source_code":"abuse_detected"}', correlation: str_repeat( 'a', 32 ), extra: TroubleshootingTestFixtures::assoc( started_at: '2026-10-31 00:01:00', completed_at: '2026-10-31 00:01:10', actor: 'private-actor-canary', message: 'private-prose-canary' ) ) )
		);
		$plugins                   = TroubleshootingTestFixtures::plugin_repository( array( TroubleshootingTestFixtures::package_row( 'private-package-canary', 'private-owner/private-repository-canary', 'privateprovider', 'automatic', 'release_asset', 'private-ref-canary' ) ) );
		$captured                  = $this->generate_report( facts: self::registered_facts( new SupportReportProvider() ), runs: $runs, activity: $activity, plugins: $plugins, themes: TroubleshootingTestFixtures::theme_repository(), clock: 1100.0, storage: TroubleshootingTestFixtures::assoc( state: 'configured', source: 'constant', path: '/private/path-canary', token: 'private-token-canary' ) );
		$text                      = $captured['text'];
		$data                      = $captured['data'];

		self::assertSame( 'ran-booster-support-19700101-001820.json', $captured['filename'] );
		TroubleshootingTestFixtures::assert_assoc( $data, schema_version: 2, capture_started_at: '1970-01-01T00:18:20+00:00', capture_ended_at: '1970-01-01T00:18:20+00:00' );
		foreach ( array( 'environment', 'installation', 'storage', 'managed_packages', 'diagnostics', 'activity', 'logging' ) as $section ) {
			self::assertArrayHasKey( 'state', $data['sections'][ $section ], $section );
			self::assertSame( $data['capture_started_at'], $data['sections'][ $section ]['observed_at'], $section );
		}

		TroubleshootingTestFixtures::assert_assoc( $data['sections']['managed_packages']['data']['records'][0], policy: 'automatic', source: 'release_asset', package: 'Package 1', provider: 'Provider 1' );
		$run = $data['sections']['diagnostics']['data']['retained']['runs'][0];
		TroubleshootingTestFixtures::assert_assoc( $run, credential_selected: true, repository_selected: true, partial: true, partial_reason: 'provider_unavailable' );
		self::assertSame( 'gh.repository.denied', $run['results'][0]['code'] );
		TroubleshootingTestFixtures::assert_assoc( $data['sections']['activity']['data']['records'][0], subject: 'Package 1', provider: 'Provider 1', reason: 'diagnostics.partial' );

		TroubleshootingTestFixtures::assert_none_contained( array( 'abuse_detected', 'source_code', 'Private Component Canary' ), $text );
		$inspect = static function ( mixed $value ) use ( &$inspect ): void {
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $child ) {
					self::assertStringNotContainsString( 'private', strtolower( (string) $key ) );
					$inspect( $child );
				}
			} elseif ( is_string( $value ) ) {
				self::assertStringNotContainsString( 'private', strtolower( $value ) );
			}
		};
		$inspect( $data );
		self::assertStringNotContainsString( 'private', strtolower( $text ) );
		self::assertSame( array( array(), 1 ), array( $connection->inserted, $memory->writes ) );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $text ) );
	}

	public function test_frozen_capture_survives_diagnostic_expiry_and_inputs_are_not_refreshed(): void {
		$this->environment();
		$memory = new DiagnosticRunMemory();
		$runs   = new DiagnosticRunFixture( $memory );
		self::assertTrue( $runs->save( 'gh', self::diagnostic_run() ) );
		$report     = new SupportReport( new InstallationFacts( new ProviderRegistry() ), $runs, clock: static fn (): float => 1100.0 );
		$captured   = $report->generate( array() );
		$before     = $captured['text'];
		$runs->time = 4600.0;
		self::assertSame( array( array(), $before, 1 ), array( $runs->available()['runs'], $captured['text'], $memory->writes ) );
		self::assertStringContainsString( 'gh.repository.denied', $captured['text'] );
		self::assertSame( 'Not run', TroubleshootingTestFixtures::decode_json( $report->generate( array() )['text'] )['sections']['diagnostics']['data']['retained']['state'] );
	}

	public function test_collector_failures_are_local_and_exception_details_never_enter_report(): void {
		$this->environment(
			new class() {
				public function db_version(): never {
					throw new \RuntimeException( '/private/database-canary; Authorization: private-token-canary' );
				}
			}
		);
		$GLOBALS['ran_booster_support_header_failure'] = true;
		$memory                                        = new DiagnosticRunMemory();
		$memory->broken                                = true;

		$report   = $this->generate_report( runs: new DiagnosticRunFixture( $memory ) );
		$sections = $report['data']['sections'];
		self::assertSame( array( 'Included', 'Unknown', 'Unavailable', 'Included', 'Unavailable', 'Unavailable', 0 ), array( $sections['environment']['state'], $sections['environment']['data']['database'], $sections['installation']['state'], $sections['storage']['state'], $sections['diagnostics']['data']['retained']['state'], $sections['logging']['state'], $memory->writes ) );
		self::assertStringNotContainsString( 'canary', $report['text'] );
	}

	public function test_budget_is_checked_between_collectors_without_claiming_preemption(): void {
		$time = 1000.0;
		$wpdb = new class( $time ) {
			public function __construct( public float &$time ) {}
			public function db_version(): string {
				$this->time += 10.0;
				return '8.4.6';
			}
		};
		$this->environment( $wpdb );
		$GLOBALS['ran_booster_support_header_reads'] = array();
		$data                                        = $this->generate_report( clock: static fn (): float => $wpdb->time )['data'];
		self::assertSame( array( 'Included', array(), '1970-01-01T00:16:50+00:00' ), array( $data['sections']['environment']['state'], $GLOBALS['ran_booster_support_header_reads'], $data['capture_ended_at'] ) );
		foreach ( array( 'installation', 'storage', 'managed_packages', 'diagnostics', 'activity', 'logging' ) as $section ) {
			self::assertSame( array( 'Not included', 'collection_budget_exhausted' ), array( $data['sections'][ $section ]['state'], $data['sections'][ $section ]['data']['reason'] ), $section );
		}
	}

	public function test_diagnostic_export_does_not_trust_display_prose_or_known_prefixes(): void {
		$codes = array( 'local.runtime.ready', 'gh.repository.denied', 'gh.repository.denied.private-canary', 'privateprovider.private-canary', "gh.repository.denied\0private-canary", "gh.repository.denied\xff", 'gh.repository.ghp_' . str_repeat( 'canary', 4 ) );
		$rows  = array_map( static fn ( string $code ): array => TroubleshootingTestFixtures::diagnostic_row( $code, 'fail', 'private message canary', '/private/repair-canary' ), $codes );
		$safe  = SupportReport::safe_diagnostic_results( $rows );
		self::assertSame( array( 'local.runtime.ready', 'gh.repository.denied' ), array( $safe[0]['code'], $safe[1]['code'] ) );
		foreach ( array_slice( $safe, 2 ) as $index => $row ) {
			self::assertSame( 'provider.check', $row['code'], 'untrusted code #' . $index );
		}
		self::assertStringNotContainsString( 'canary', implode( ' ', array_merge( ...array_map( 'array_values', $safe ) ) ) );
		self::assertCount( 8, SupportReport::safe_diagnostic_results( array_fill( 0, 100, $rows[0] ) ) );
	}

	public function test_deployment_worker_diagnostic_codes_pass_through_and_redact_unallowlisted_codes_and_prose(): void {
		$this->environment();
		$allowed_cases = TroubleshootingTestFixtures::assoc( ready: 'pass', unavailable: 'fail', loopback_failed: 'warning', cron_lock_stuck: 'warning', cron_disabled: 'warning', wakeup_overdue: 'warning', wakeup_missing: 'warning', cron_backlog: 'warning' );
		$hostile       = static fn ( string $status, string $code ): array => TroubleshootingTestFixtures::diagnostic_row( $code, $status, 'Worker failed at /var/www/private/wp-cron.php for https://user:pass@private.example/wp-cron.php (Authorization: Bearer ghp_secretcanary1234567890)', 'Email admin@private.example after checking /srv/private-site/wp-config.php' );

		$safe = SupportReport::safe_diagnostic_results( array_map( static fn ( string $suffix, string $status ): array => $hostile( $status, 'local.deployment_worker.' . $suffix ), array_keys( $allowed_cases ), array_values( $allowed_cases ) ) );
		self::assertCount( 8, $safe );
		$index = 0;
		foreach ( $allowed_cases as $suffix => $status ) {
			$code = 'local.deployment_worker.' . $suffix;
			self::assertSame( TroubleshootingTestFixtures::diagnostic_row( $code, (string) $status, 'deployment worker: ' . str_replace( '_', ' ', $suffix ), 'pass' === $status ? 'No action indicated by this result.' : 'Review the immediate diagnostic results locally.' ), $safe[ $index++ ], $code );
		}

		$unallowlisted_codes  = array( 'local.deployment_worker.unknown_code', 'local.deployment_worker.loopback_failed.extra', 'local.deployment_worker./var/www/wp-cron.php', 'local.deployment_worker.https://private.example/wp-cron.php', 'local.deployment_worker.ghp_secretcanary1234567890', "local.deployment_worker.cron_backlog\0private" );
		$unallowlisted_rows   = array_map( static fn ( string $code ): array => $hostile( 'warning', $code ), $unallowlisted_codes );
		$unallowlisted_rows[] = $hostile( 'invalid_status_canary', 'local.deployment_worker.wakeup_overdue' );

		$safe_unallowlisted = SupportReport::safe_diagnostic_results( $unallowlisted_rows );
		self::assertCount( count( $unallowlisted_rows ), $safe_unallowlisted );
		$expected_omitted = TroubleshootingTestFixtures::diagnostic_row( 'provider.check', 'warning' );
		foreach ( array_slice( $safe_unallowlisted, 0, count( $unallowlisted_codes ) ) as $i => $row ) {
			self::assertSame( $expected_omitted, $row, 'unallowlisted #' . $i );
		}
		self::assertSame( TroubleshootingTestFixtures::diagnostic_row( 'local.deployment_worker.wakeup_overdue', 'Unknown', 'deployment worker: wakeup overdue' ), $safe_unallowlisted[ count( $unallowlisted_codes ) ] );

		$runs = new DiagnosticRunFixture( new DiagnosticRunMemory() );
		self::assertTrue( $runs->save( 'gh', self::diagnostic_run( array( $hostile( 'warning', 'local.deployment_worker.cron_backlog' ), $hostile( 'warning', 'local.deployment_worker.private_unlisted_canary' ) ) ) ) );
		$report = $this->generate_report( runs: $runs, themes: TroubleshootingTestFixtures::theme_repository(), clock: 1100.0, fresh_diagnostics: TroubleshootingTestFixtures::assoc( state: 'completed', local: array( $hostile( 'warning', 'local.deployment_worker.loopback_failed' ), $hostile( 'warning', 'local.deployment_worker.cron_disabled' ) ) ) );
		self::assertSame( array( 'local.deployment_worker.loopback_failed', 'local.deployment_worker.cron_disabled' ), array_column( $report['data']['sections']['diagnostics']['data']['fresh']['local'], 'code' ) );
		self::assertSame( array( 'local.deployment_worker.cron_backlog', 'provider.check' ), array_column( $report['data']['sections']['diagnostics']['data']['retained']['runs'][0]['results'], 'code' ) );
		TroubleshootingTestFixtures::assert_none_contained(
			array( '/var/www/', '/srv/private-site/', 'https://', 'private.example', 'Authorization', 'Bearer', 'ghp_secretcanary', 'admin@', 'canary', 'unknown_code' ),
			$report['text'],
			(string) wp_json_encode( $safe, JSON_UNESCAPED_SLASHES ),
			(string) wp_json_encode( $safe_unallowlisted, JSON_UNESCAPED_SLASHES )
		);
	}

	public function test_support_report_projects_active_queue_depth_and_cron_spawn_failure_logs_without_leaks(): void {
		$this->environment();
		$attempt_db = new AttemptRepositoryDatabase();
		foreach ( array( 'queued', 'queued', 'queued', 'running' ) as $index => $state ) {
			$id                      = $index + 1;
			$attempt_db->rows[ $id ] = TroubleshootingTestFixtures::assoc( id: $id, package_slug: 'private-queued-slug-canary-' . $id, provider_repository_id: 'R_private_' . $id, state: $state, request_json: '{"repository":"private-org/secret-repo","package_slug":"private-queued-slug-canary"}', resolved_at: null, resolved_by: null );
		}
		$attempts = new DeploymentAttemptRepository( $attempt_db, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$report   = $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository(), clock: 1100.0, deployment_attempts: $attempts, fresh_diagnostics: TroubleshootingTestFixtures::assoc( state: 'completed', local: array( TroubleshootingTestFixtures::diagnostic_row( 'local.deployment_worker.wakeup_overdue', 'warning', 'private-worker-message-canary', 'private-remediation-canary' ) ) ) );
		$worker   = $report['data']['sections']['diagnostics']['data']['deployment_worker'];

		TroubleshootingTestFixtures::assert_assoc( $worker, queue_state: 'Included', queued: 3, running: 1, needs_attention: 0, last_worker_wakeup_at: 'Unknown' );
		foreach ( array( 'disable_wp_cron', 'cron_array_available', 'doing_cron_stuck', 'auto_update_due' ) as $bool_key ) {
			self::assertIsBool( $worker[ $bool_key ], $bool_key );
		}
		self::assertIsInt( $worker['overdue_other_count'] );

		$summary = SupportReport::plain_text_summary( $report['text'] );
		self::assertStringContainsString( 'Worker health: warning (local.deployment_worker.wakeup_overdue); queue: 3 queued, 1 running', $summary );
		TroubleshootingTestFixtures::assert_none_contained( array( 'private-queued-slug-canary', 'private-org', 'secret-repo', 'private-worker-message-canary' ), $report['text'], $summary );
		TroubleshootingTestFixtures::assert_none_contained( array( 'ghp_secretCanary', 'queue:' ), SupportReport::plain_text_summary( '{"sections":{"diagnostics":{"data":{"deployment_worker":{"queue_state":"Included","queued":"ghp_secretCanary","running":-1}}}}}' ) );
		TroubleshootingTestFixtures::assert_assoc( $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository(), clock: 1100.0, fresh_diagnostics: array( 'state' => 'completed' ) )['data']['sections']['diagnostics']['data']['deployment_worker'], queue_state: 'Unavailable', queued: null, running: null );
		self::assertSame(
			TroubleshootingTestFixtures::assoc( message: 'deployment worker cron spawn failed', attempt: 'Unknown', correlation: 'Unknown', outcome: 'Unknown', cause: '91', reason: 'failed', step: 'deployment_worker' ),
			$this->project_log_entry( '[ran-booster] deployment worker cron spawn failed {"step":"deployment_worker","reason":"failed","exception_code":"91","message":"https://user:secret@private.example/wp-cron.php"}' )
		);
	}

	public function test_failure_log_lines_show_only_a_numeric_cause_code(): void {
		$line = '[ran-booster] branch archive preparation failed {"attempt_id":17,"correlation_id":"' . str_repeat( 'a', 32 ) . '","exception_class":"private-class-canary","exception_code":"1010"}';
		self::assertSame( TroubleshootingTestFixtures::assoc( message: 'branch archive preparation failed', attempt: '17', correlation: str_repeat( 'a', 32 ), outcome: 'Unknown', cause: '1010' ), $this->project_log_entry( $line ) );
		$leak = $this->project_log_entry( str_replace( '"1010"', '"/var/www/token=abc"', $line ) );
		self::assertIsArray( $leak );
		self::assertSame( 'Unknown', $leak['cause'] ?? null );
		$encoded = wp_json_encode( $leak );
		self::assertIsString( $encoded );
		TroubleshootingTestFixtures::assert_none_contained( array( 'token', 'private-class-canary' ), $encoded );
	}

	public function test_every_release_updater_failure_code_projects_verbatim_without_unknown(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/RequestProtocolValidator.php';
		$codes = ( new \ReflectionClass( RequestProtocolValidator::class ) )->getConstant( 'FAILURE_CODES' );
		self::assertIsArray( $codes );
		self::assertContains( 'policy_blocked', $codes );
		self::assertContains( 'target_is_working_copy', $codes );
		foreach ( $codes as $code ) {
			self::assertIsString( $code );
			self::assertSame( $code, self::core_update_lines( array( 'updater_code' => $code ) )['updater_code'], 'Upstream failure code must not project as Unknown: ' . $code );
		}
	}

	public function test_candidate_check_completion_reasons_project_in_core_update_lines_and_activity(): void {
		$this->environment();
		$this->assert_release_check_codes_project( array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer', 'not_modified', 'search_exhausted' ) );
	}

	public function test_all_release_failure_codes_project_in_core_update_lines_activity_and_messages(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/ReleaseFailure.php';
		$codes = ( new \ReflectionClass( ReleaseFailure::class ) )->getConstant( 'CODES' );
		self::assertIsArray( $codes );
		self::assertCount( 16, $codes );
		$string_codes = array();
		foreach ( $codes as $code ) {
			self::assertIsString( $code );
			$string_codes[] = $code;
		}
		$this->environment();
		$this->assert_release_check_codes_project( $string_codes, check_outcome_message: true );
	}

	public function test_allowlisted_failure_logs_project_screened_context_and_redact_unsafe_values(): void {
		$this->environment();
		$capture           = $this->start_debug_capture();
		$prefixes          = array(
			array( 'branch provider archive request failed', TroubleshootingTestFixtures::assoc( attempt_id: 19, correlation_id: str_repeat( 'b', 32 ), reason: 'rate_limited', http_status: 429, source_code: 'release_updater.rate_limited', step: 'prepare_archive', exception_code: '429', exception_class: 'RuntimeException', exception_message: 'raw-exception-canary', token: 'ghp_secretcanary123456' ) ),
			array( 'branch head verification failed', TroubleshootingTestFixtures::assoc( reason: 'ref_not_found', http_status: '404', step: 'verify_current_head' ) ),
			array( 'branch archive redirect refused', TroubleshootingTestFixtures::assoc( http_status: '302', step: 'prepare_archive' ) ),
			array( 'deployment execution threw', TroubleshootingTestFixtures::assoc( attempt_id: 21, step: 'execute_running', exception_code: '500' ) ),
			array( 'deployment attempt left running', TroubleshootingTestFixtures::assoc( attempt_id: 21, exception_code: '503' ) ),
			array( 'prospective release install failed', TroubleshootingTestFixtures::assoc( outcome_code: 'install_failed', step: 'prospective_release_install', exception_code: '7' ) ),
			array( 'release read failed', TroubleshootingTestFixtures::assoc( reason: 'http_5xx', http_status: 502, source_code: 'wp_http.http_request_failed' ) ),
			array( 'provider diagnostic operation failed', TroubleshootingTestFixtures::assoc( step: 'support_report_provider_diagnostics', exception_code: '42' ) ),
			array( 'local diagnostic operation failed', TroubleshootingTestFixtures::assoc( step: 'support_report_local_diagnostics', exception_code: '13' ) ),
			array( 'credential validation failed', TroubleshootingTestFixtures::assoc( reason: 'permission_denied', http_status: 403, source_code: 'github.sso_required' ) ),
		);
		$step_only_entries = array(
			array( 'provider registration credential store factory failed', 'provider_credential_store_factory' ),
			array( 'provider registration delivery evidence factory failed', 'provider_delivery_evidence_factory' ),
			array( 'provider registration provider factory failed', 'provider_factory' ),
			array( 'provider registration diagnostics unavailable', 'provider_diagnostics' ),
			array( 'provider registration credential policy unavailable', 'provider_credential_policy' ),
			array( 'provider registration webhook policy unavailable', 'provider_webhook_policy' ),
			array( 'provider registration metadata unavailable', 'provider_metadata' ),
			array( 'Repository provider registration failed.', 'provider_registration' ),
		);
		foreach ( $step_only_entries as [ $message, $step ] ) {
			$prefixes[] = array( $message, array( 'step' => $step ) );
		}
		$unsafe_cases = array(
			array( 'private_unlisted_reason_canary', 99, 'secret_orchid', 'private_unlisted_step_canary' ),
			array( '/var/www/wp-config.php', 600, '/etc/passwd', '/var/www/secret-step' ),
			array( 'https://user:pass@private.example/repo', '404; Authorization: Bearer secret-canary', 'https://private.example/code', 'https://private.example/step' ),
			array( 'ghp_1234567890abcdef1234', '099', 'ghp_1234567890abcdef1234', 'ghp_1234567890abcdef1234' ),
			array( 'user@private.example', -404, 'token_expired', 'user@private.example' ),
			array( 123, true, str_repeat( 'a', 65 ), array( 'prepare_archive' ) ),
			array( array( 'rate_limited' ), array( 404 ), 'Raw Exception Message Canary', 42 ),
			array( 'unlisted_reason', 999, 'acme_private_client_slug', 'unlisted_step' ),
			array( 'unlisted_reason', 999, 'wp_http.acme_private_client_slug', 'unlisted_step' ),
		);
		foreach ( $prefixes as $index => [ $message, $context ] ) {
			self::assertTrue( $capture->append( '[ran-booster] ' . $message . ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) ), 'prefix #' . $index );
		}
		foreach ( $unsafe_cases as $index => [ $reason, $http_status, $source_code, $step ] ) {
			self::assertTrue( $capture->append( '[ran-booster] release read failed ' . wp_json_encode( TroubleshootingTestFixtures::assoc( reason: $reason, http_status: $http_status, source_code: $source_code, step: $step ), JSON_UNESCAPED_SLASHES ) ), 'unsafe #' . $index );
		}
		self::assertSame( array( 'acme_private_client_slug', 'wp_http.acme_private_client_slug' ), array( ProviderFailure::normalize_source_code( 'acme_private_client_slug' ), ProviderFailure::normalize_source_code( 'wp_http.acme_private_client_slug' ) ) );

		$report  = $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository(), capture: $capture, clock: 1700000000.0 );
		$logging = $report['data']['sections']['logging'];
		self::assertSame( array( 'Included', 0 ), array( $logging['state'], $logging['data']['omitted_by_sharing_policy'] ) );
		self::assertCount( count( $prefixes ) + count( $unsafe_cases ), $logging['data']['entries'] );

		$first = $logging['data']['entries'][0];
		self::assertArrayHasKey( 'timestamp', $first );
		unset( $first['timestamp'] );
		self::assertSame( TroubleshootingTestFixtures::assoc( message: 'branch provider archive request failed', attempt: '19', correlation: str_repeat( 'b', 32 ), outcome: 'Unknown', cause: '429', reason: 'rate_limited', http_status: '429', source_code: 'release_updater.rate_limited', step: 'prepare_archive' ), $first );
		self::assertSame( array_column( $prefixes, 0 ), array_column( array_slice( $logging['data']['entries'], 0, count( $prefixes ) ), 'message' ) );
		self::assertSame( array( 'wp_http.http_request_failed', 'github.sso_required' ), array( $logging['data']['entries'][6]['source_code'] ?? null, $logging['data']['entries'][9]['source_code'] ?? null ) );
		foreach ( $step_only_entries as $index => [ , $expected_step ] ) {
			self::assertSame( $expected_step, $logging['data']['entries'][ 10 + $index ]['step'] ?? null, 'step-only #' . $index );
		}
		foreach ( array_slice( $logging['data']['entries'], count( $prefixes ) ) as $index => $entry ) {
			self::assertSame( array( 'timestamp', 'message', 'attempt', 'correlation', 'outcome', 'cause' ), array_keys( $entry ), 'unsafe entry #' . $index );
		}
		TroubleshootingTestFixtures::assert_none_contained( array( 'canary', 'RuntimeException', 'secret_orchid', 'token_expired', 'acme_private_client_slug', '/var/www/', '/etc/passwd', 'private.example', 'ghp_', 'Authorization', 'Raw Exception', str_repeat( 'a', 65 ) ), $report['text'] );
	}

	public function test_safe_log_templates_omit_raw_text_and_unreviewed_context(): void {
		$line = '[ran-booster] attempt finished {"attempt_id":17,"correlation_id":"' . str_repeat( 'a', 32 ) . '","outcome_code":"archive_download_failed","package_slug":"private-package-canary","resolved_by":"private-actor-canary","exception_class":"private-exception-canary","resolved_ref":"private-ref-canary","branch_refusal":"target_is_working_copy"}';
		$safe = $this->project_log_entry( $line );
		self::assertIsArray( $safe );
		TroubleshootingTestFixtures::assert_assoc( $safe, message: 'attempt finished', attempt: '17', correlation: str_repeat( 'a', 32 ) );
		$encoded = wp_json_encode( $safe );
		self::assertIsString( $encoded );
		TroubleshootingTestFixtures::assert_none_contained( array( 'canary', 'branch_refusal', 'target_is_working_copy' ), $encoded );

		foreach ( array(
			'raw prose'     => '[ran-booster] private-prose-canary',
			'trailing text' => '[ran-booster] attempt finished suffix-canary',
			'malformed'     => '[ran-booster] attempt finished {"attempt_id":"private-canary"',
			'invalid utf-8' => "[ran-booster] attempt finished\xff",
			'too deep json' => '[ran-booster] attempt finished {"nested":{"a":{"b":{"c":1}}}}',
			'oversized'     => str_repeat( 'x', 4097 ),
		) as $label => $candidate ) {
			self::assertNull( $this->project_log_entry( $candidate ), $label );
		}
	}

	public function test_report_distinguishes_attention_and_review_activity_stages(): void {
		$this->environment();
		$rows   = array_map( static fn ( int $i, string $stage ): object => TroubleshootingTestFixtures::activity_row( (string) ( $i + 1 ), status: 'incomplete', stage: $stage ), array( 0, 1, 2 ), array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'private-stage-canary' ) );
		$report = $this->activity_report( $rows );
		self::assertArrayNotHasKey( 'github_selection', $report['data']['sections']['installation']['data'] );
		self::assertSame( array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'Unknown' ), array_column( $report['records'], 'stage' ) );
		self::assertSame( array( 'incomplete', 'incomplete', 'incomplete' ), array_column( $report['records'], 'status' ) );
		self::assertStringNotContainsString( 'canary', $report['text'] );
	}

	public function test_real_capture_reports_safe_entries_omissions_expiry_and_never_starts_itself(): void {
		$this->environment();
		$directory = $this->make_temp_dir( 'ran-support-capture-' );
		$now       = 1000;
		$capture   = new TemporaryDebugCapture(
			$directory . '/credentials.php',
			static function () use ( &$now ): int {
				return $now;
			}
		);
		$report    = new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $capture, clock: static fn (): float => 1100.0 );
		$read_log  = static fn (): array => TroubleshootingTestFixtures::decode_json( $report->generate( array() )['text'] )['sections']['logging'];

		self::assertSame( 'Not captured', $read_log()['state'] );
		self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
		self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php.lock' );
		$capture->start();
		self::assertSame( 0, $read_log()['data']['entries_observed'] );
		self::assertTrue( $capture->append( '[ran-booster] attempt finished {"attempt_id":17,"package_slug":"private-package-canary"}' ) );
		self::assertTrue( $capture->append( '[ran-booster] private raw message canary' ) );
		$captured = $report->generate( array() );
		$logging  = TroubleshootingTestFixtures::decode_json( $captured['text'] )['sections']['logging'];
		self::assertSame( array( 'Truncated', '17' ), array( $logging['state'], $logging['data']['entries'][0]['attempt'] ) );
		TroubleshootingTestFixtures::assert_assoc( $logging['data'], entries_observed: 2, omitted_by_sharing_policy: 1 );
		self::assertStringNotContainsString( 'canary', $captured['text'] );
		$now = 1000 + 3600 + 86400;
		self::assertSame( 'Not captured', $read_log()['state'] );
		self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
		self::assertSame( '17', TroubleshootingTestFixtures::decode_json( $captured['text'] )['sections']['logging']['data']['entries'][0]['attempt'] );
	}

	public function test_package_detail_limit_is_shared_and_reports_omitted_type(): void {
		$this->environment();
		$plugins = TroubleshootingTestFixtures::plugin_repository( array_fill( 0, 105, TroubleshootingTestFixtures::package_row( 'package', policy: 'disabled' ) ), truncated: true );
		$themes  = new class() extends ThemeRepository {
			public ?int $observed_limit = null;
			public function support_snapshot( int $limit = 100 ): array {
				$this->observed_limit = $limit;
				return array(
					'available' => true,
					'truncated' => true,
					'records'   => array(),
				);
			}
		};
		$report  = $this->generate_report( plugins: $plugins, themes: $themes );
		$data    = $report['data']['sections']['managed_packages'];
		self::assertSame( array( 0, 'Truncated', 100, 0 ), array( $themes->observed_limit, $data['state'], $data['data']['types']['plugin']['included'], $data['data']['types']['theme']['included'] ) );
		self::assertCount( 100, $data['data']['records'] );
		TroubleshootingTestFixtures::assert_assoc( $data['data']['records'][0], type: 'plugin', provider: 'GitHub', policy: 'disabled' );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $report['text'] ) );
	}

	public function test_component_coverage_reports_omissions_without_exporting_addon_identities(): void {
		$this->environment();
		$tabs   = array_map( static fn ( int $i ) => TroubleshootingTestFixtures::addon_tab( 'addon' . $i, 'addon' . $i, 'Private Addon ' . $i ), range( 0, 34 ) );
		$report = $this->generate_report( facts: new InstallationFacts( new ProviderRegistry(), add_ons: TroubleshootingTestFixtures::addon_registry( ...$tabs ) ) );
		$data   = $report['data']['sections']['installation'];
		self::assertSame( 'Truncated', $data['state'] );
		self::assertCount( 32, $data['data']['components'] );
		TroubleshootingTestFixtures::assert_assoc( $data['data']['components'][31], name: 'Component 32', active: 'Yes', admission: 'Admitted', version: 'Unknown' );
		self::assertStringNotContainsString( 'Private Addon', $report['text'] );
	}

	public function test_the_github_component_exports_its_supplier_without_naming_the_plugin(): void {
		$this->environment();
		$export = function ( string $supplier, bool $registered ): array {
			$providers = $registered ? array( new SupportReportProvider( 'gh', 'GitHub' ) ) : array();
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( $providers ), $supplier, array( 'private-supplier-canary' ) );
			foreach ( $providers as $provider ) {
				$provider->registered = true;
			}
			$report = $this->generate_report( facts: new InstallationFacts( $registry ) );
			self::assertStringNotContainsString( 'private-supplier-canary', $report['text'] );
			return array_column( $report['data']['sections']['installation']['data']['components'], null, 'provider' )['GitHub'] ?? array();
		};
		self::assertSame( 'Included with Booster', $export( ProviderRegistry::GITHUB_BUNDLED, true )['supplier'] ?? null );
		$add_on = $export( 'private-supplier-canary', true );
		TroubleshootingTestFixtures::assert_assoc( $add_on, supplier: 'Add-on', admission: 'Admitted' );
		self::assertArrayHasKey( 'implementation', $add_on );
		self::assertSame( TroubleshootingTestFixtures::assoc( name: 'GitHub', admission: 'Not admitted', selection: 'Not applicable', availability: 'Unavailable', supplier: 'Add-on failed to load', provider: 'GitHub' ), $export( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, false ) );
		self::assertSame( 'More than one add-on', $export( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, false )['supplier'] ?? null );

		$bundled_failed = new ProviderRegistry( bundled_github_factory: static fn (): null => null );
		$bundled_failed->seal();
		$rows = array_column( $this->generate_report( facts: new InstallationFacts( $bundled_failed ) )['data']['sections']['installation']['data']['components'], null, 'provider' );
		self::assertSame( 'Included module failed to load', $rows['GitHub']['supplier'] ?? null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_storage_source_comes_from_exact_configuration_presence_without_exporting_value(): void {
		$this->environment();
		$report = new SupportReport( new InstallationFacts( new ProviderRegistry() ) );
		self::assertSame( 'none', TroubleshootingTestFixtures::decode_json( $report->generate( array( 'source' => 'constant' ) )['text'] )['sections']['storage']['data']['configuration_source'] );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured-path-canary' );
		$text = $report->generate( TroubleshootingTestFixtures::assoc( source: '/private/incorrect-source-canary', details: TroubleshootingTestFixtures::assoc( configured_location: '/private/directory-canary', storage_file: '/private/file-canary/secrets.json', path_source: 'source-canary' ) ) )['text'];
		self::assertSame( 'constant', TroubleshootingTestFixtures::decode_json( $text )['sections']['storage']['data']['configuration_source'] );
		self::assertStringNotContainsString( 'canary', $text );
	}

	public function test_activity_subjects_and_real_deployment_operations_keep_their_meaning(): void {
		$this->environment();
		$subject_report = $this->activity_report( array_map( static fn ( string $type ): object => TroubleshootingTestFixtures::activity_row( '2', subject_type: $type, subject_identity: 'private-subject-canary' ), array( 'plugin', 'theme', 'repository', 'provider', 'unrecognized' ) ) );
		self::assertSame( array( 'Package 1', 'Package 1', 'Repository 1', 'Provider 1', 'Subject 1' ), array_column( $subject_report['records'], 'subject' ) );
		self::assertSame( array_fill( 0, 5, 'update' ), array_column( $subject_report['records'], 'operation' ) );
		self::assertStringNotContainsString( 'canary', $subject_report['text'] );

		$rejected = array_map( static fn ( string $reason ): string => 'webhook.rejected.' . $reason, DeploymentCoordinator::REJECTED_DELIVERY_REASONS );
		$records  = $this->activity_report(
			array_merge(
				array(
					TroubleshootingTestFixtures::activity_row( '3', operation: 'webhook.push', subject_type: 'repository', reason: 'webhook.unmatched.branch_mismatch' ),
					TroubleshootingTestFixtures::activity_row( '31', operation: 'webhook.push', status: 'skipped', reason: 'webhook.skipped.needs_attention' ),
				),
				array_map( static fn ( string $reason ): object => TroubleshootingTestFixtures::activity_row( '4', operation: 'webhook.delivery', status: 'rejected', subject_type: 'provider', subject_identity: 'gh', reason: $reason ), $rejected )
			)
		)['records'];
		self::assertSame( array( 'webhook.push', 'webhook.unmatched.branch_mismatch', 'webhook.push', 'skipped', 'webhook.skipped.needs_attention' ), array( $records[0]['operation'], $records[0]['reason'], $records[1]['operation'], $records[1]['status'], $records[1]['reason'] ) );
		self::assertSame( array_fill( 0, count( $rejected ), 'webhook.delivery' ), array_column( array_slice( $records, 2 ), 'operation' ) );
		self::assertSame( array_fill( 0, count( $rejected ), 'rejected' ), array_column( array_slice( $records, 2 ), 'status' ) );
		self::assertSame( $rejected, array_column( array_slice( $records, 2 ), 'reason' ) );
	}

	#[TestWith( array( '5', 'blueprint.export', 'succeeded', 'blueprint.exported', '{"credential_count":0,"exported_plugins":"Private Plugin Name","plugin_count":2,"theme_count":1}', 'blueprint.exported', 'Private Plugin Name' ), 'blueprint export' )]
	#[TestWith( array( '6', 'addon.report', 'failed', 'addon.source_read_failed', '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}', 'addon.source_read_failed', 'wp-pusher-migrator' ), 'addon report closed reason' )]
	#[TestWith( array( '7', 'addon.report', 'failed', 'unlisted_free_text', '{}', 'Unknown', 'unlisted_free_text' ), 'addon report free text' )]
	public function test_site_activity_rows_project_only_closed_reasons_without_facts( string $id, string $operation, string $status, string $reason, string $facts, string $expected_reason, string $forbidden ): void {
		$this->environment();
		$report = $this->activity_report( array( TroubleshootingTestFixtures::activity_row( $id, operation: $operation, status: $status, subject_type: 'site', subject_identity: 'site', provider: '', reason: $reason, facts: $facts ) ) );
		$record = $report['records'][0];
		self::assertSame( array( 'Site', 'None', $operation, $status, $expected_reason ), array( $record['subject'], $record['provider'], $record['operation'], $record['status'], $record['reason'] ) );
		self::assertArrayNotHasKey( 'facts', $record );
		self::assertStringNotContainsString( $forbidden, $report['text'] );
	}

	public function test_live_webhook_operations_and_closed_core_activity_reasons_are_projected(): void {
		$this->environment();
		$live_webhook_ops   = array( 'webhook.upsert', 'webhook.check', 'webhook.remove', 'webhook.ping' );
		$retired_ops        = array( 'webhook.install', 'webhook.update', 'webhook.delete', 'webhook.reconcile' );
		$credential_reasons = array( 'credential.valid', 'credential.invalid', 'credential.unavailable', 'credential.rate_limited', 'credential.invalid_response', 'credential.validation_failed' );
		$branch_reasons     = array( 'verified', 'subdirectory_unavailable', 'subdirectory_unverified', 'unable_to_check', 'provider_unavailable', 'ref_not_found', 'redirect_blocked', 'credential_rejected', 'credential_expired', 'credential_store_unavailable', 'permission_denied', 'repository_not_found_or_no_access', 'repository_identity_changed', 'rate_limited', 'provider_unreachable' );
		$release_reasons    = array( 'update_available', 'newer_release_observed', 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible', 'policy_disabled', 'policy_forced_off', 'discovery_not_admitted', 'unexpected_failure', 'runtime_busy', 'runtime_identity_invalid', 'filesystem_unavailable', 'offer_token_unavailable', 'release_list_failed', 'candidate_invalid', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed', 'repository_identity_changed', 'rate_limited' );
		$lifecycle_by_op    = array(
			'package.update'           => array( 'release_updated' ),
			'package.switch'           => array( 'release_enabled' ),
			'package.switch_to_branch' => array( 'branch_restored', 'branch_switch_refused', 'branch_switch_failed' ),
			'package.unlink'           => array( 'package_unlinked', 'package_unlink_failed', 'package_recovery_failed' ),
			'package.delete'           => array( 'package_deleted', 'working_copy' ),
			'credential.delete'        => array( 'credential.deleted' ),
			'storage.provision'        => array( 'storage_configured' ),
			'storage.adopt'            => array( 'storage_adopted', 'storage_recovery_failed' ),
			'storage.reset'            => array( 'storage_reset' ),
		);

		$rows = array();
		$id   = 1;
		foreach ( array_merge( $live_webhook_ops, $retired_ops ) as $op ) {
			$rows[] = TroubleshootingTestFixtures::activity_row( (string) $id++, operation: $op, subject_type: 'repository', subject_identity: 'gh:101', reason: 'webhook.operation_succeeded' );
		}
		foreach ( $credential_reasons as $reason ) {
			$rows[] = TroubleshootingTestFixtures::activity_row( (string) $id++, operation: 'credential.validate', status: 'credential.valid' === $reason ? 'succeeded' : 'failed', subject_type: 'provider', subject_identity: 'gh', reason: $reason );
		}
		foreach ( $branch_reasons as $reason ) {
			$rows[] = TroubleshootingTestFixtures::activity_row( (string) $id++, operation: 'branch.check', status: 'verified' === $reason ? 'succeeded' : 'failed', reason: $reason );
		}
		foreach ( $release_reasons as $reason ) {
			$rows[] = TroubleshootingTestFixtures::activity_row( (string) $id++, operation: 'release.check', status: 'failed', reason: $reason );
		}
		$rows[]          = TroubleshootingTestFixtures::activity_row( (string) $id++, operation: 'branch.check', status: 'failed', reason: 'private_unbounded_canary_reason' );
		$expected_ops    = array();
		$expected_reason = array();
		foreach ( $lifecycle_by_op as $op => $reasons ) {
			$is_storage = str_starts_with( $op, 'storage.' );
			foreach ( $reasons as $reason ) {
				$rows[]            = TroubleshootingTestFixtures::activity_row( (string) $id++, operation: $op, subject_type: $is_storage ? 'site' : 'plugin', subject_identity: $is_storage ? 'site' : 'demo/demo.php', provider: $is_storage ? '' : 'gh', reason: $reason );
				$expected_ops[]    = $op;
				$expected_reason[] = $reason;
			}
		}

		$report  = $this->activity_report( $rows );
		$records = $report['records'];
		$offset  = 0;
		foreach ( array(
			'live webhook ops'   => array( $live_webhook_ops, 'operation' ),
			'retired ops'        => array( array_fill( 0, count( $retired_ops ), 'Unknown' ), 'operation' ),
			'credential reasons' => array( $credential_reasons, 'reason' ),
			'branch reasons'     => array( $branch_reasons, 'reason' ),
			'release reasons'    => array( $release_reasons, 'reason' ),
			'canary reason'      => array( array( 'Unknown' ), 'reason' ),
		) as $label => [ $expected, $field ] ) {
			self::assertSame( $expected, array_column( array_slice( $records, $offset, count( $expected ) ), $field ), $label );
			$offset += count( $expected );
		}
		$lifecycle_slice = array_slice( $records, $offset, count( $expected_ops ) );
		self::assertSame( array( $expected_ops, $expected_reason ), array( array_column( $lifecycle_slice, 'operation' ), array_column( $lifecycle_slice, 'reason' ) ) );
		self::assertStringNotContainsString( 'private_unbounded_canary_reason', $report['text'] );

		foreach ( array( 'authority_changed', 'unsupported_context', 'upgrader_failed', 'stale', 'unsafe_path', 'working_copy', 'shared_plugin_directory', 'active_dependents', 'deactivation_failed', 'files_still_present', 'deletion_failed', 'theme_active', 'theme_has_children', 'theme_parent_in_use', 'package_unlink_failed', 'package_recovery_failed', 'storage_recovery_failed' ) as $reason ) {
			self::assertNotSame( 'Check could not complete.', DeploymentOutcomeMessage::for_activity( 'failed', $reason ), 'failed:' . $reason );
			self::assertNotSame( 'Check rejected.', DeploymentOutcomeMessage::for_activity( 'rejected', $reason ), 'rejected:' . $reason );
		}
	}

	public function test_recorded_core_provenance_and_known_updater_code_are_exported_without_discovery(): void {
		$this->environment();
		$directory = $this->make_temp_dir( 'ran-support-provenance-' );
		$encoded   = wp_json_encode( TroubleshootingTestFixtures::assoc( schema: 'ran-booster-core-release', schema_version: 1, version: '1.0.0-beta.41', commit: str_repeat( 'a', 40 ) ) );
		self::assertIsString( $encoded );
		TroubleshootingTestFixtures::write_file( $directory . '/ran-booster-release.json', $encoded );
		$updater = new class() {
			public int $status_reads = 0;
			/** @return array{state:string,declaration_accepted:bool,hooks_registered:bool,code:string,native:array<never,never>} */
			public function status(): array {
				++$this->status_reads;
				return array(
					'state'                => 'inactive',
					'declaration_accepted' => false,
					'hooks_registered'     => false,
					'code'                 => 'runtime_environment_invalid',
					'native'               => array(),
				);
			}
		};
		$facts   = new InstallationFacts( new ProviderRegistry(), new CoreSelfUpdateStatus( static fn (): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.0.0-beta.41' ), new CoreSelfUpdateNativeTarget( $updater ) ) );
		$update  = $this->generate_report( facts: $facts )['data']['sections']['installation']['data']['update'];
		TroubleshootingTestFixtures::assert_assoc( $update, reason: 'verified_release', marker_commit: str_repeat( 'a', 40 ), updater_code: 'github_updater_runtime_environment_invalid' );
		self::assertSame( 1, $updater->status_reads );
	}

	public function test_encoded_output_ceiling_preserves_valid_json_and_reports_truncation(): void {
		$sections = TroubleshootingTestFixtures::assoc(
			environment: TroubleshootingTestFixtures::assoc( state: 'Included', observed_at: '1970-01-01T00:00:01+00:00', data: array( 'value' => str_repeat( "é\\\"\n", SupportReport::MAX_BYTES ) ) ),
			logging: TroubleshootingTestFixtures::assoc( state: 'Included', observed_at: '1970-01-01T00:00:01+00:00', data: array( 'value' => 'safe' ) )
		);
		$text     = ( new \ReflectionMethod( SupportReport::class, 'serialize' ) )->invoke( null, $sections, 1.0, 2.0 );
		self::assertIsString( $text );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $text ) );
		$data = TroubleshootingTestFixtures::decode_json( $text );
		TroubleshootingTestFixtures::assert_assoc( $data, schema_version: 2, coverage: 'Partial' );
		self::assertSame( array( 'Truncated', 'output_byte_limit_exhausted' ), array( $data['sections']['environment']['state'], $data['sections']['environment']['data']['reason'] ) );
	}

	public function test_unavailable_package_counts_are_not_reported_as_zero(): void {
		$this->environment();
		$types = $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository() )['data']['sections']['managed_packages']['data']['types'];
		TroubleshootingTestFixtures::assert_assoc( $types['plugin'], state: 'Unavailable', included: null );
		TroubleshootingTestFixtures::assert_assoc( $types['theme'], state: 'Included', included: 0 );
	}

	public function test_adoption_release_install_and_blueprint_apply_activity_codes_export_verbatim_without_unknown(): void {
		$this->environment();
		$cases = array();
		$rows  = array();
		foreach ( array(
			array( 'package.adopt', 'succeeded', '', array( 'package_adopted' ) ),
			array( 'package.adopt', 'skipped', '', array( 'package_already_managed' ) ),
			array( 'package.adopt', 'rejected', '', array( 'package_already_exists', 'package_folder_mismatch', 'package_not_found' ) ),
			array( 'package.adopt', 'failed', '', array( 'adoption_failed' ) ),
			array( 'package.adopt', 'incomplete', 'adoption.unconfirmed', array( '' ) ),
			array( 'package.install', 'succeeded', '', array( 'package_installed' ) ),
			array( 'package.install', 'rejected', '', array( 'release_invalid', 'release_changed', 'release_repository_conflict', 'install_rejected' ) ),
			array( 'package.install', 'failed', '', array( 'release_unavailable', 'operation_in_progress', 'install_failed' ) ),
			array( 'package.install', 'incomplete', 'release_install.unconfirmed', array( '' ) ),
			array( 'blueprint.apply', 'rejected', '', array( 'repository_unverified', 'unsupported_provider', 'review_changed', 'apply_rejected' ) ),
			array( 'blueprint.apply', 'failed', '', array( 'credential_import_failed', 'release_install_unavailable', 'release_adoption_unavailable', 'apply_failed' ) ),
			array( 'blueprint.apply', 'incomplete', 'blueprint.verification_unconfirmed', array( '' ) ),
		) as [ $operation, $status, $stage, $reasons ] ) {
			foreach ( $reasons as $reason ) {
				$index   = count( $cases );
				$cases[] = array( $operation, $status, $stage, $reason );
				$rows[]  = TroubleshootingTestFixtures::activity_row( (string) ( $index + 1 ), operation: $operation, status: $status, subject_identity: 'example/example.php', reason: $reason, stage: $stage, correlation: str_pad( dechex( $index + 1 ), 32, 'a', STR_PAD_LEFT ), extra: TroubleshootingTestFixtures::assoc( started_at: '2026-12-11 14:00:00', completed_at: 'incomplete' === $status ? null : '2026-12-11 14:00:01', effect: 'none' ) );
			}
		}
		$records = $this->activity_report( $rows, TroubleshootingTestFixtures::theme_repository() )['records'];
		self::assertCount( count( $cases ), $records );
		foreach ( $cases as $index => [ $operation, $status, $stage, $reason ] ) {
			$label = $operation . ':' . ( '' !== $reason ? $reason : $stage );
			self::assertSame( array( $operation, $status ), array( $records[ $index ]['operation'], $records[ $index ]['status'] ), $label );
			if ( '' !== $stage ) {
				self::assertSame( $stage, $records[ $index ]['stage'], $label );
			}
			if ( '' !== $reason ) {
				self::assertSame( $reason, $records[ $index ]['reason'], $label );
			}
		}
	}

	public function test_activity_records_export_closed_branch_cause_and_omit_untrusted_or_absent_values(): void {
		$this->environment();
		$rows    = array(
			TroubleshootingTestFixtures::activity_row( '10', status: 'failed', reason: 'upgrader_failed', facts: '{"branch_reason":"core_wordpress_failed","deployment_outcome":"upgrader_failed","deployment_state":"failed","detail":"Authorization: Bearer secret-canary"}', provenance: 'core' ),
			TroubleshootingTestFixtures::activity_row( '11', status: 'failed', reason: 'archive_cleanup_failed', facts: '{"branch_reason":"cleanup_also_failed","deployment_outcome":"archive_cleanup_failed","deployment_state":"failed","replaced_outcome":"upgrader_failed"}', provenance: 'core' ),
			TroubleshootingTestFixtures::activity_row( '12', operation: 'install', status: 'incomplete', subject_type: 'theme', stage: 'deployment.needs_attention', facts: '{"branch_reason":"adopt_failed","deployment_outcome":"persistence_uncertain","deployment_state":"needs_attention"}', provenance: 'core' ),
			TroubleshootingTestFixtures::activity_row( '13', status: 'succeeded', reason: 'deployed', facts: '{"branch_reason":"adopt_failed","deployment_outcome":"deployed","deployment_state":"succeeded"}', provenance: 'core' ),
			TroubleshootingTestFixtures::activity_row( '14', status: 'failed', reason: 'upgrader_failed', facts: '{"branch_reason":"core_wordpress_failed","deployment_state":"failed"}', provenance: 'provider' ),
			TroubleshootingTestFixtures::activity_row( '15', status: 'failed', reason: 'upgrader_failed', facts: '{"branch_reason":"https://user:pass@private.example/canary","replaced_outcome":"free text secret-canary","deployment_state":"failed"}', provenance: 'core' ),
		);
		$report  = $this->activity_report( $rows );
		$records = $report['records'];
		foreach ( array( 'core_wordpress_failed', 'upgrader_failed', 'adopt_failed' ) as $index => $expected_cause ) {
			self::assertSame( $expected_cause, $records[ $index ]['cause'] ?? null, 'record #' . $index );
		}
		foreach ( array( 3, 4, 5 ) as $index ) {
			self::assertArrayNotHasKey( 'cause', $records[ $index ], 'record #' . $index );
		}
		foreach ( $records as $index => $record ) {
			self::assertArrayNotHasKey( 'facts', $record, 'record #' . $index );
		}
		TroubleshootingTestFixtures::assert_none_contained( array( 'canary', 'Authorization', 'private.example' ), $report['text'] );
	}

	public function test_provider_and_component_projection_derives_catalogued_names_and_redacts_custom_providers(): void {
		$this->environment();
		$report          = $this->generate_report(
			facts: self::registered_facts( new SupportReportProvider( 'bb', 'Bitbucket Cloud' ), new SupportReportProvider( 'gl', 'GitLab Self-Managed' ) ),
			themes: TroubleshootingTestFixtures::theme_repository(),
			clock: 1100.0,
			fresh_diagnostics: TroubleshootingTestFixtures::assoc( state: 'completed', local: array(), providers: TroubleshootingTestFixtures::assoc( bb: array( TroubleshootingTestFixtures::diagnostic_row( 'bb.repository.reachable' ) ), gl: array( TroubleshootingTestFixtures::diagnostic_row( 'gl.repository.reachable' ) ) ) )
		);
		$components      = $report['data']['sections']['installation']['data']['components'];
		$fresh_providers = $report['data']['sections']['diagnostics']['data']['fresh']['providers'];
		TroubleshootingTestFixtures::assert_assoc( $components[0], name: 'Bitbucket Cloud', provider: 'Bitbucket Cloud' );
		TroubleshootingTestFixtures::assert_assoc( $components[1], name: 'Component 1', provider: 'Provider 1' );
		self::assertSame( array( 'Bitbucket Cloud', 'bb.repository.reachable', 'Provider 1', 'provider.check' ), array( $fresh_providers[0]['provider'], $fresh_providers[0]['results'][0]['code'], $fresh_providers[1]['provider'], $fresh_providers[1]['results'][0]['code'] ) );
		TroubleshootingTestFixtures::assert_none_contained( array( 'GitLab', 'gl.repository.reachable' ), $report['text'] );
	}

	public function test_package_operation_traces_alias_packages_distinguish_switches_and_drop_secrets(): void {
		$this->environment();
		$plugins    = TroubleshootingTestFixtures::plugin_repository(
			array(
				TroubleshootingTestFixtures::package_row( 'alpha-plugin/alpha.php', 'private-org/alpha-repo', source: 'release_asset' ),
				TroubleshootingTestFixtures::package_row( 'beta-plugin/beta.php', 'private-org/beta-repo', provider: 'gl' ),
				TroubleshootingTestFixtures::package_row( 'shared-dir/one.php', 'private-org/shared-one', policy: 'disabled' ),
				TroubleshootingTestFixtures::package_row( 'shared-dir/two.php', 'private-org/shared-two', policy: 'disabled' ),
				TroubleshootingTestFixtures::package_row( 'acme/acme.php', 'private-org/acme-plugin' ),
			)
		);
		$themes     = TroubleshootingTestFixtures::theme_repository(
			array(
				TroubleshootingTestFixtures::package_row( 'gamma-theme', 'private-org/gamma-theme' ),
				TroubleshootingTestFixtures::package_row( 'acme', 'private-org/acme-theme' ),
				TroubleshootingTestFixtures::package_row( '2024', 'private-org/theme-2024', source: 'release_asset' ),
			)
		);
		$activity   = TroubleshootingTestFixtures::activity_store(
			array(
				TroubleshootingTestFixtures::activity_row( '101', operation: 'package.switch', status: 'succeeded', subject_identity: 'alpha-plugin/alpha.php', reason: 'release_enabled', correlation: str_repeat( '1', 32 ) ),
				TroubleshootingTestFixtures::activity_row( '102', operation: 'package.install', status: 'failed', subject_identity: 'alpha-plugin/alpha.php', reason: 'installed_but_unmanaged', correlation: str_repeat( '2', 32 ) ),
				TroubleshootingTestFixtures::activity_row( '103', operation: 'package.install', status: 'incomplete', subject_type: 'theme', subject_identity: 'gamma-theme', reason: 'installation_cleanup_failed', stage: 'release_install.unconfirmed', correlation: str_repeat( '3', 32 ) ),
				TroubleshootingTestFixtures::activity_row( '104', operation: 'package.switch_to_branch', status: 'succeeded', subject_identity: 'beta-plugin/beta.php', provider: 'gl', reason: 'branch_restored', correlation: str_repeat( '4', 32 ) ),
				TroubleshootingTestFixtures::activity_row( '105', operation: 'package.switch_to_branch', status: 'incomplete', subject_identity: 'beta-plugin/beta.php', provider: 'gl', reason: '', stage: 'branch_switch.unconfirmed', correlation: str_repeat( '5', 32 ) ),
			)
		)[0];
		$capture    = $this->start_debug_capture();
		$lock_token = '1700000000.123456789012345678901234567';
		$traces     = array(
			array( 'Managed release mutation lock acquisition failed.', TroubleshootingTestFixtures::assoc( operation: 'plugin', step: 'return_to_branch_lock_acquire', exception_code: '17' ), TroubleshootingTestFixtures::assoc( step: 'return_to_branch_lock_acquire', operation: 'plugin' ) ),
			array( 'release adoption refused', TroubleshootingTestFixtures::assoc( package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_adoption', step: 'lock_acquire', outcome_code: 'lock_unavailable' ), TroubleshootingTestFixtures::assoc( outcome: 'lock_unavailable', package: 'Package 1', provider: 'GitHub' ) ),
			array( 'updater lock owner release', TroubleshootingTestFixtures::assoc( step: 'updater_lock_owner_release', operation: 'deployment_attempt_99', event: 'released' ), TroubleshootingTestFixtures::assoc( operation: 'deployment_attempt_99', event: 'released' ) ),
			array( 'switch readiness check', TroubleshootingTestFixtures::assoc( event: 'switch_readiness_check', operation: 'switch_readiness_check', outcome_code: 'missing_update_uri' ), TroubleshootingTestFixtures::assoc( outcome: 'missing_update_uri', operation: 'switch_readiness_check' ) ),
			array( 'native release download authorized', TroubleshootingTestFixtures::assoc( package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'authorize_native_download', outcome_code: 'switch_authorized' ), TroubleshootingTestFixtures::assoc( outcome: 'switch_authorized' ) ),
			array( 'native release mutation handoff', TroubleshootingTestFixtures::assoc( package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'fence_native_mutation', outcome_code: 'admitted' ), TroubleshootingTestFixtures::assoc( outcome: 'admitted' ) ),
			array( 'release switch completed', TroubleshootingTestFixtures::assoc( event: 'release_switch', package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'complete_provider_native_mutation', outcome_code: 'release_enabled' ), TroubleshootingTestFixtures::assoc( message: 'release switch completed', outcome: 'release_enabled', package: 'Package 1' ) ),
			array( 'release switch', TroubleshootingTestFixtures::assoc( event: 'release_switch', outcome_code: 'release_enabled', reason: 'installed' ), TroubleshootingTestFixtures::assoc( reason: 'installed' ) ),
			array( 'branch archive download failed', TroubleshootingTestFixtures::assoc( operation: 'return_to_branch', provider: 'gl', step: 'prepare_archive', outcome_code: 'archive_download_failed', reason: 'http_5xx', http_status: 502, source_code: 'wp_http.http_request_failed' ), TroubleshootingTestFixtures::assoc( operation: 'return_to_branch', provider: 'Provider 1' ) ),
			array( 'attempt finished', TroubleshootingTestFixtures::assoc( attempt_id: 42, correlation_id: str_repeat( 'c', 32 ), operation: 'update', transition: 'running->failed', outcome_code: 'upgrader_failed', branch_reason: 'core_wordpress_failed', package_slug: 'beta-plugin', provider: 'gl' ), TroubleshootingTestFixtures::assoc( package: 'Package 2', transition: 'running->failed', branch_reason: 'core_wordpress_failed' ) ),
			array( 'prospective release install refused', TroubleshootingTestFixtures::assoc( step: 'prospective_release_admission', operation: 'theme', outcome_code: 'release_invalid', event: 'archive_header_missing', package_slug: 'gamma-theme' ), TroubleshootingTestFixtures::assoc( event: 'archive_header_missing', package: 'Package 6' ) ),
			array( 'prospective release install failed', TroubleshootingTestFixtures::assoc( step: 'prospective_release_install', operation: 'plugin', outcome_code: 'installed_but_unmanaged', event: 'destination_exists', package_slug: 'unmanaged-prospective-canary' ), TroubleshootingTestFixtures::assoc( outcome: 'installed_but_unmanaged', package: 'Package 9' ) ),
			array( 'package connect completed', TroubleshootingTestFixtures::assoc( package_slug: 'shared-dir', provider: 'gh', operation: 'package_connect', step: 'link_working_copy', outcome_code: 'package_adopted' ), TroubleshootingTestFixtures::assoc( package: 'PackageSlug 1' ) ),
			array( 'repository branch check completed', TroubleshootingTestFixtures::assoc( event: 'repository_branch_checked', operation: 'repository_branch_check', outcome_code: 'verified', package_slug: 'acme', provider: 'gh', step: 'package_branch_check' ), TroubleshootingTestFixtures::assoc( package: 'PackageSlug 2', outcome: 'verified' ) ),
			array( 'release save check completed', TroubleshootingTestFixtures::assoc( event: 'release_save_checked', operation: 'release_save_check', outcome_code: 'release_current', package_slug: 'alpha-plugin', provider: 'gh', step: 'package_release_check' ), TroubleshootingTestFixtures::assoc( outcome: 'release_current' ) ),
			array( 'repository identity confirmed', TroubleshootingTestFixtures::assoc( event: 'repository_identity_confirmed', operation: 'repository_confirm', outcome_code: 'renamed', package_slug: 'beta-plugin', provider: 'gl', step: 'repository_confirm' ), TroubleshootingTestFixtures::assoc( outcome: 'renamed' ) ),
			array( 'return to branch refused', TroubleshootingTestFixtures::assoc( event: 'return_to_branch', operation: 'return_to_branch', outcome_code: 'version_comparison_unavailable', package_slug: '2024', provider: 'gh', step: 'return_to_branch_preflight' ), TroubleshootingTestFixtures::assoc( package: 'Package 8', outcome: 'version_comparison_unavailable' ) ),
		);
		foreach ( $traces as $index => [ $message, $context ] ) {
			self::assertTrue( BoosterLogger::log( $message, $context ), 'trace #' . $index );
		}
		self::assertTrue( $capture->append( '[ran-booster] release_adoption ' . wp_json_encode( TroubleshootingTestFixtures::assoc( operation: $lock_token, event: 'v9.9.9-secret-tag', transition: 'private->canary', outcome_code: 'uncertain', provider: 'ghp_secretcanary1234567890123456', package_slug: $lock_token, exception_class: 'PrivateCanaryException', branch_reason: '/var/www/wp-config.php' ), JSON_UNESCAPED_SLASHES ) ) );

		$report           = $this->generate_report( facts: self::registered_facts( new SupportReportProvider( 'gl', 'GitLab Self-Managed' ) ), activity: $activity, plugins: $plugins, themes: $themes, capture: $capture, clock: 1700000000.0 );
		$data             = $report['data'];
		$activity_records = $data['sections']['activity']['data']['records'];
		self::assertSame( array( 'package.switch', 'package.install', 'package.install', 'package.switch_to_branch', 'package.switch_to_branch' ), array_column( $activity_records, 'operation' ) );
		self::assertSame( array( 'release_enabled', 'installed_but_unmanaged', 'installation_cleanup_failed', 'branch_restored', 'Unknown' ), array_column( $activity_records, 'reason' ) );
		self::assertSame( 'branch_switch.unconfirmed', $activity_records[4]['stage'] ?? null );
		self::assertSame( array( 'Package 1', 'Package 1', 'Package 6', 'Package 2', 'Package 2' ), array_column( $activity_records, 'subject' ) );

		$entries = $data['sections']['logging']['data']['entries'];
		self::assertSame( array( 'Included', 0 ), array( $data['sections']['logging']['state'], $data['sections']['logging']['data']['omitted_by_sharing_policy'] ) );
		self::assertCount( count( $traces ) + 1, $entries );
		foreach ( $traces as $index => [ , , $expected_fields ] ) {
			TroubleshootingTestFixtures::assert_fields( $entries[ $index ], $expected_fields, 'entry[' . $index . ']' );
		}
		$adversarial = $entries[ count( $traces ) ];
		self::assertSame( 'uncertain', $adversarial['outcome'] );
		foreach ( array( 'operation', 'event', 'transition', 'provider', 'package', 'branch_reason' ) as $dropped ) {
			self::assertArrayNotHasKey( $dropped, $adversarial, $dropped );
		}
		TroubleshootingTestFixtures::assert_none_contained( array( 'alpha-plugin', 'beta-plugin', 'gamma-theme', 'shared-dir', 'acme', 'theme-2024', 'unmanaged-prospective-canary', 'private-org', 'GitLab', $lock_token, 'ghp_secretcanary', 'v9.9.9-secret-tag', 'PrivateCanaryException', '/var/www/wp-config.php' ), $report['text'] );
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: list<string>}> */
	public static function safe_log_operation_trace_cases(): array {
		$cases = array(
			'release switch completed'           => array( 'release switch completed', TroubleshootingTestFixtures::assoc( event: 'release_switch', operation: 'release_switch', step: 'complete_provider_native_mutation', outcome_code: 'outcome_uncertain', package_slug: 'private-slug-canary' ), TroubleshootingTestFixtures::assoc( outcome: 'outcome_uncertain', operation: 'release_switch', event: 'release_switch', step: 'complete_provider_native_mutation' ), array( 'private-slug-canary' ) ),
			'return to branch lock fail'         => array( 'Managed release mutation lock acquisition failed.', TroubleshootingTestFixtures::assoc( operation: 'theme', step: 'return_to_branch_lock_acquire', exception_code: '9' ), TroubleshootingTestFixtures::assoc( cause: '9', operation: 'theme', step: 'return_to_branch_lock_acquire' ), array( '"reason"' ) ),
			'branch deploy transition'           => array( 'attempt finished', TroubleshootingTestFixtures::assoc( attempt_id: 7, correlation_id: str_repeat( 'd', 32 ), operation: 'update', transition: 'running->needs_attention', outcome_code: 'persistence_uncertain', branch_reason: 'adopt_failed' ), TroubleshootingTestFixtures::assoc( attempt: '7', outcome: 'persistence_uncertain', operation: 'update', transition: 'running->needs_attention', branch_reason: 'adopt_failed' ), array() ),
			'unsafe fields fail closed'          => array( 'release switch', TroubleshootingTestFixtures::assoc( operation: 'https://private.example/op', event: 'private_event_canary', transition: 'a->b', outcome_code: 'ghp_token1234567890123456', reason: '/etc/passwd', branch_reason: 'private_branch_reason' ), TroubleshootingTestFixtures::assoc( outcome: 'Unknown' ), array( 'private.example', 'private_event_canary', 'a->b', 'ghp_', '/etc/passwd', 'private_branch_reason' ) ),
			'lock retained after failed restore' => array( 'branch update lock retained after failed backup restore', TroubleshootingTestFixtures::assoc( outcome_code: 'lock_retained', branch_reason: 'core_wordpress_uncertain' ), TroubleshootingTestFixtures::assoc( outcome: 'lock_retained', branch_reason: 'core_wordpress_uncertain' ), array() ),
		);
		foreach ( array( 'invalid_request', 'wordpress_refused', 'wordpress_failed', 'wordpress_uncertain', 'operation_mismatch' ) as $outcome ) {
			$cases[ 'core execution ' . $outcome ] = array( 'prospective release connect update failed', array( 'outcome_code' => $outcome ), array( 'outcome' => $outcome ), array() );
		}
		return $cases;
	}

	/**
	 * @param array<string, mixed> $context
	 * @param array<string, mixed> $expected_fields
	 * @param list<string>         $forbidden_substrings
	 */
	#[DataProvider( 'safe_log_operation_trace_cases' )]
	public function test_safe_log_projects_closed_operation_fields_and_drops_unsafe_values( string $message, array $context, array $expected_fields, array $forbidden_substrings ): void {
		$projected = $this->project_log_entry( '[ran-booster] ' . $message . ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) );
		self::assertIsArray( $projected );
		TroubleshootingTestFixtures::assert_fields( $projected, $expected_fields );
		$encoded = wp_json_encode( $projected );
		self::assertIsString( $encoded );
		TroubleshootingTestFixtures::assert_none_contained( $forbidden_substrings, $encoded );
	}

	#[TestWith( array( 'healthy', 'custom_dir', 'constant', 'Storage: healthy (source=constant, location=custom_dir)' ), 'source and custom_dir' )]
	#[TestWith( array( 'configured', 'auto_default', 'none', 'Storage: configured (source=none, location=auto_default)' ), 'source and auto_default' )]
	#[TestWith( array( 'not_configured', 'unconfigured', null, 'Storage: not_configured (location=unconfigured)' ), 'source absent valid kind' )]
	#[TestWith( array( 'healthy', '/srv/private-canary/.ran-booster/secrets', 'constant', 'Storage: healthy (source=constant)' ), 'path-bearing kind omitted' )]
	#[TestWith( array( 'healthy', 'custom_outside_wp_content', null, 'Storage: healthy' ), 'unknown enum omitted' )]
	#[TestWith( array( 'healthy', array( '/srv/private-canary' ), 'none', 'Storage: healthy (source=none)' ), 'non-string kind omitted' )]
	public function test_plain_text_summary_includes_closed_location_kind_and_fails_closed_on_untrusted_values( string $state, mixed $location_kind, ?string $source, string $expected_line ): void {
		$storage_data = TroubleshootingTestFixtures::assoc( state: $state, location_kind: $location_kind );
		if ( null !== $source ) {
			$storage_data['configuration_source'] = $source;
		}
		$summary = SupportReport::plain_text_summary( (string) wp_json_encode( array( 'sections' => array( 'storage' => TroubleshootingTestFixtures::assoc( state: 'Included', data: $storage_data ) ) ) ) );
		self::assertStringContainsString( $expected_line . "\n", $summary );
		TroubleshootingTestFixtures::assert_none_contained( array( 'private-canary', '/srv/' ), $summary );
	}

	public function test_installation_configuration_exports_effective_advisories_default(): void {
		$decoded = $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository(), storage: array( 'state' => 'healthy' ) )['data'];
		self::assertSame( 'Enabled; source=default', $decoded['sections']['installation']['data']['configuration']['RAN_BOOSTER_ADVISORIES'] ?? null );
	}

	/** @param list<string> $codes */
	private function assert_release_check_codes_project( array $codes, bool $check_outcome_message = false ): void {
		$rows = array();
		foreach ( $codes as $index => $code ) {
			self::assertSame( $code, self::core_update_lines( array( 'last_check_code' => $code ) )['last_check_code'], 'last_check_code must not project as Unknown: ' . $code );
			if ( $check_outcome_message ) {
				self::assertNotSame( 'Check could not complete.', DeploymentOutcomeMessage::for_activity( 'failed', $code ), 'Activity message must not fall back for: ' . $code );
			}
			$rows[] = TroubleshootingTestFixtures::activity_row( (string) ( $index + 1 ), operation: 'release.check', status: 'failed', reason: $code );
		}
		self::assertSame( $codes, array_column( $this->activity_report( $rows, TroubleshootingTestFixtures::theme_repository() )['records'], 'reason' ) );
	}

	/**
	 * Direct invocation preserves defense-in-depth coverage for invalid types and paths
	 * that CoreSelfUpdateCheck and RepositoryReleaseNativeTargetStatus filter upstream.
	 *
	 * @param array<string, mixed> $core
	 * @return array<string, string>
	 */
	private static function core_update_lines( array $core ): array {
		$lines = ( new \ReflectionMethod( SupportReport::class, 'core_update_lines' ) )->invoke( null, $core );
		self::assertIsArray( $lines );
		return $lines;
	}

	private static function registered_facts( SupportReportProvider ...$providers ): InstallationFacts {
		$registry = new ProviderRegistry( $providers );
		foreach ( $providers as $provider ) {
			$provider->registered = true;
		}
		return new InstallationFacts( $registry );
	}

	/**
	 * @param array<string, mixed> $storage
	 * @param array{state?:string,local?:list<array{status:string,code:string,message:string,remediation:string}>,providers?:array<string,list<array{status:string,code:string,message:string,remediation:string}>>,provider_states?:array<string,string>,omitted?:int} $fresh_diagnostics
	 * @return array{text: string, filename: string, data: array<string, mixed>}
	 */
	private function generate_report( ?InstallationFacts $facts = null, ?DiagnosticRunFixture $runs = null, ?ActivityStore $activity = null, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?TemporaryDebugCapture $capture = null, float|\Closure|null $clock = null, ?DeploymentAttemptRepository $deployment_attempts = null, array $storage = array(), array $fresh_diagnostics = array() ): array {
		$captured = ( new SupportReport( $facts ?? new InstallationFacts( new ProviderRegistry() ), $runs, $activity, $plugins, $themes, $capture, is_float( $clock ) ? static fn (): float => $clock : $clock, $deployment_attempts ) )->generate( $storage, $fresh_diagnostics );
		return array(
			'text'     => $captured['text'],
			'filename' => $captured['filename'],
			'data'     => TroubleshootingTestFixtures::decode_json( $captured['text'] ),
		);
	}

	/**
	 * @param list<object> $rows
	 * @return array{text: string, data: array<string, mixed>, records: list<array<string, mixed>>}
	 */
	private function activity_report( array $rows, ?ThemeRepository $themes = null ): array {
		$report = $this->generate_report( activity: TroubleshootingTestFixtures::activity_store( $rows )[0], themes: $themes );
		return array(
			'text'    => $report['text'],
			'data'    => $report['data'],
			'records' => $report['data']['sections']['activity']['data']['records'],
		);
	}

	/** @return array<string, string>|null */
	private function project_log_entry( string $line ): ?array {
		$capture = $this->start_debug_capture();
		try {
			$capture->append( $line );
			$entries = $this->generate_report( themes: TroubleshootingTestFixtures::theme_repository(), capture: $capture, clock: 1700000000.0 )['data']['sections']['logging']['data']['entries'];
			if ( array() === $entries ) {
				return null;
			}
			$entry = $entries[0];
			unset( $entry['timestamp'] );
			return $entry;
		} finally {
			$this->stop_log_capture();
		}
	}

	private function start_debug_capture(): TemporaryDebugCapture {
		$this->stop_log_capture();
		$this->start_log_capture();
		self::assertIsString( $this->log_directory );
		return new TemporaryDebugCapture( $this->log_directory . '/secrets.json', static fn (): int => strtotime( '2026-07-23T12:00:00Z' ) );
	}

	private function environment( ?object $wpdb = null ): void {
		unset( $GLOBALS['ran_booster_support_header_failure'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Selected runtime version fixture for the environment boundary.
		$GLOBALS['wp_version']                  = '7.0.1';
		$GLOBALS['ran_booster_support_version'] = '1.0.0-beta.41';
		$_SERVER['SERVER_SOFTWARE']             = 'Apache/2.4.66 private-host-canary';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Runtime-fact boundary fixture, never an actual WordPress connection.
		$GLOBALS['wpdb'] = $wpdb ?? TroubleshootingTestFixtures::db_wpdb();
	}

	/**
	 * @param list<array{status:string,code:string,message:string,remediation:string}>|null $results
	 * @return array{completed_at:float,implementation:string,credential_selected:bool,repository_selected:bool,partial:bool,partial_reason:?string,results:list<array{status:string,code:string,message:string,remediation:string}>}
	 */
	private static function diagnostic_run( ?array $results = null ): array {
		return TroubleshootingTestFixtures::diagnostic_run( 1000.0, $results ?? array( TroubleshootingTestFixtures::diagnostic_row( 'gh.repository.denied', 'fail', 'private-diagnostic-prose-canary', 'private-remediation-canary' ) ), true, 'provider_unavailable' );
	}
}
