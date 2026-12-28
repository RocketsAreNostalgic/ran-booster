<?php
/**
 * Unit tests for SupportReport closed-vocabulary projection, redaction, and output bounds.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RAN\WordPress\CoreSelfUpdateNativeTarget;
use RAN\WordPress\CoreSelfUpdatePolicy;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

require_once __DIR__ . '/SupportReportWordPressFunctions.php';
require_once __DIR__ . '/SupportReportProvider.php';
require_once __DIR__ . '/DiagnosticRunMemory.php';
require_once __DIR__ . '/DiagnosticRunFixture.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for bounded SupportReport JSON projection and privacy redaction. */
final class SupportReportTest extends TestCase {
	use CapturesBoosterLog;

	#[After]
	public function reset_state(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_support_header_failure'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ]
		);
	}

	public function test_listing_context_and_source_codes_are_omitted_even_when_they_are_valid_display_values(): void {
		$this->environment();
		$canaries = array( 'release-1.2.3', 'tag_not_version', '9876543210123456789', 'wp_http.transport_other' );
		$listing  = array(
			'search_exhausted' => true,
			'diagnostics'      => array(
				'scanned_count' => 4,
				'dropped_count' => 1,
				'drops'         => array(
					array(
						'tag'              => $canaries[0],
						'reason'           => $canaries[1],
						'release_identity' => $canaries[2],
					),
				),
				'truncated'     => false,
			),
			'source_code'      => $canaries[3],
		);
		$row      = self::diagnostic_row( 'gh.repository.reachable', 'pass', $canaries[0], $canaries[1] ) + $listing;
		$text     = $this->generate_report(
			themes: $this->theme_repository(),
			storage: $listing,
			fresh_diagnostics: array(
				'state'     => 'completed',
				'local'     => array(),
				'providers' => array( 'gh' => array( $row ) ),
			)
		)['text'];
		self::assertStringContainsString( 'gh.repository.reachable', $text, 'Positive control: the supplied fresh diagnostic was projected.' );
		self::assert_none_contained( $text, array_merge( $canaries, array( 'release_identity', 'search_exhausted' ) ) );
	}

	public function test_core_projection_preserves_recorded_operator_history_and_rejects_untrusted_values(): void {
		$core  = array(
			'reason'                => 'preference_disabled',
			'last_check'            => 1700000000,
			'last_successful_check' => 1699999000,
			'last_check_outcome'    => 'failed',
			'last_check_code'       => 'check_failed',
			'check_cooldown_until'  => 1700000300,
		);
		$lines = self::core_update_lines( $core );
		self::assertSame( 'preference_disabled', $lines['reason'] );
		self::assertSame( gmdate( 'c', 1699999000 ), $lines['last_successful_check'] );
		self::assertSame( 'failed', $lines['last_check_outcome'] );
		self::assertSame( 'check_failed', $lines['last_check_code'] );
		self::assertSame( gmdate( 'c', 1700000300 ), $lines['check_cooldown_until'] );
		self::assertSame( gmdate( 'c', 1700000000 ), $lines['last_check'] );
		self::assertArrayNotHasKey( 'next_check', $lines );

		$allowed_updater_codes = array(
			'download_digest_mismatch',
			'download_size_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
			'github_updater_installed_header_missing',
			'acquisition_failed',
			'outcome_uncertain',
		);
		foreach ( $allowed_updater_codes as $code ) {
			self::assertSame( $code, self::core_update_lines( array( 'updater_code' => $code ) )['updater_code'], $code );
		}
		foreach ( array( 'private_failure_details', 'github_updater_/etc/passwd' ) as $rejected_code ) {
			self::assertSame( 'Unknown', self::core_update_lines( array( 'updater_code' => $rejected_code ) )['updater_code'], $rejected_code );
		}
		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			self::assertSame( $outcome, self::core_update_lines( array( 'last_check_outcome' => $outcome ) )['last_check_outcome'], $outcome );
		}

		$rejected_inputs = array(
			'out-of-range and untrusted values' => array(
				'last_check_outcome'    => 'private_outcome',
				'last_check_code'       => '/private/path',
				'last_successful_check' => 0,
				'check_cooldown_until'  => 253402300800,
			),
			'empty payload'                     => array(),
			'null fields'                       => array(
				'last_successful_check' => null,
				'check_cooldown_until'  => null,
				'last_check_outcome'    => null,
				'last_check_code'       => null,
			),
			'numeric strings and private code'  => array(
				'last_successful_check' => '1700000000',
				'check_cooldown_until'  => '1700000300',
				'last_check_outcome'    => null,
				'last_check_code'       => 'private_token_canary',
			),
		);
		foreach ( $rejected_inputs as $label => $input ) {
			$projection = self::core_update_lines( $input );
			foreach ( array( 'last_check_outcome', 'last_check_code', 'last_successful_check', 'check_cooldown_until' ) as $key ) {
				self::assertSame( 'Unknown', $projection[ $key ], $label . ':' . $key );
			}
		}
	}

	public function test_real_generation_redacts_all_sections_and_uses_consistent_placeholders(): void {
		$this->environment();
		$provider             = new SupportReportProvider();
		$registry             = new ProviderRegistry( array( $provider ) );
		$provider->registered = true;
		$memory               = new DiagnosticRunMemory();
		$runs                 = new DiagnosticRunFixture( $memory );
		self::assertTrue( $runs->save( 'gh', $this->diagnostic_run() ) );

		$connection = new ActivityConnection();
		$activity   = $this->activity_store(
			array(
				self::activity_row(
					'17',
					operation: 'diagnostics.run',
					status: 'failed',
					subject_identity: 'private-package-canary',
					provider: 'privateprovider',
					reason: 'diagnostics.partial',
					facts: '{"source_code":"abuse_detected"}',
					extra: array(
						'correlation'  => str_repeat( 'a', 32 ),
						'started_at'   => '2026-10-31 00:01:00',
						'completed_at' => '2026-10-31 00:01:10',
						'actor'        => 'private-actor-canary',
						'message'      => 'private-prose-canary',
					)
				),
			),
			$connection
		);
		$plugins    = $this->plugin_repository(
			array(
				self::package_row( 'private-package-canary', 'private-owner/private-repository-canary', 'privateprovider', 'automatic', 'release_asset', 'private-ref-canary' ),
			)
		);
		$captured   = $this->generate_report(
			facts: new InstallationFacts( $registry ),
			runs: $runs,
			activity: $activity,
			plugins: $plugins,
			themes: $this->theme_repository(),
			clock: static fn (): float => 1100.0,
			storage: array(
				'state'  => 'configured',
				'source' => 'constant',
				'path'   => '/private/path-canary',
				'token'  => 'private-token-canary',
			)
		);
		$text       = $captured['text'];
		$data       = $captured['data'];

		self::assertSame( 'ran-booster-support-19700101-001820.json', $captured['filename'] );
		self::assertSame( 2, $data['schema_version'] );
		self::assertSame( '1970-01-01T00:18:20+00:00', $data['capture_started_at'] );
		self::assertSame( '1970-01-01T00:18:20+00:00', $data['capture_ended_at'] );
		foreach ( array( 'environment', 'installation', 'storage', 'managed_packages', 'diagnostics', 'activity', 'logging' ) as $section ) {
			self::assertArrayHasKey( 'state', $data['sections'][ $section ], $section );
			self::assertSame( $data['capture_started_at'], $data['sections'][ $section ]['observed_at'], $section );
		}

		$package = $data['sections']['managed_packages']['data']['records'][0];
		self::assertSame( 'automatic', $package['policy'] );
		self::assertSame( 'release_asset', $package['source'] );
		self::assertSame( 'Package 1', $package['package'] );
		self::assertSame( 'Provider 1', $package['provider'] );
		$run = $data['sections']['diagnostics']['data']['retained']['runs'][0];
		self::assertTrue( $run['credential_selected'] );
		self::assertTrue( $run['repository_selected'] );
		self::assertTrue( $run['partial'] );
		self::assertSame( 'provider_unavailable', $run['partial_reason'] );
		self::assertSame( 'gh.repository.denied', $run['results'][0]['code'] );
		$activity_record = $data['sections']['activity']['data']['records'][0];
		self::assertSame( 'Package 1', $activity_record['subject'] );
		self::assertSame( 'Provider 1', $activity_record['provider'] );
		self::assertSame( 'diagnostics.partial', $activity_record['reason'] );

		self::assert_none_contained( $text, array( 'abuse_detected', 'source_code', 'Private Component Canary' ) );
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
		self::assertSame( array(), $connection->inserted );
		self::assertSame( 1, $memory->writes );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $text ) );
	}

	public function test_frozen_capture_survives_diagnostic_expiry_and_inputs_are_not_refreshed(): void {
		$this->environment();
		$memory = new DiagnosticRunMemory();
		$runs   = new DiagnosticRunFixture( $memory );
		self::assertTrue( $runs->save( 'gh', $this->diagnostic_run() ) );
		$report     = new SupportReport( new InstallationFacts( new ProviderRegistry() ), $runs, clock: static fn (): float => 1100.0 );
		$captured   = $report->generate( array() );
		$before     = $captured['text'];
		$runs->time = 4600.0;
		self::assertSame( array(), $runs->available()['runs'] );
		self::assertSame( $before, $captured['text'] );
		self::assertStringContainsString( 'gh.repository.denied', $captured['text'] );
		self::assertSame( 'Not run', self::decode_report( $report->generate( array() )['text'] )['sections']['diagnostics']['data']['retained']['state'] );
		self::assertSame( 1, $memory->writes );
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

		$report = $this->generate_report( runs: new DiagnosticRunFixture( $memory ) );
		$data   = $report['data'];
		self::assertSame( 'Included', $data['sections']['environment']['state'] );
		self::assertSame( 'Unknown', $data['sections']['environment']['data']['database'] );
		self::assertSame( 'Unavailable', $data['sections']['installation']['state'] );
		self::assertSame( 'Included', $data['sections']['storage']['state'] );
		self::assertSame( 'Unavailable', $data['sections']['diagnostics']['data']['retained']['state'] );
		self::assertSame( 'Unavailable', $data['sections']['logging']['state'] );
		self::assertStringNotContainsString( 'canary', $report['text'] );
		self::assertSame( 0, $memory->writes );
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
		self::assertSame( 'Included', $data['sections']['environment']['state'] );
		foreach ( array( 'installation', 'storage', 'managed_packages', 'diagnostics', 'activity', 'logging' ) as $section ) {
			self::assertSame( 'Not included', $data['sections'][ $section ]['state'], $section );
			self::assertSame( 'collection_budget_exhausted', $data['sections'][ $section ]['data']['reason'], $section );
		}
		self::assertSame( array(), $GLOBALS['ran_booster_support_header_reads'] );
		self::assertSame( '1970-01-01T00:16:50+00:00', $data['capture_ended_at'] );
	}

	public function test_diagnostic_export_does_not_trust_display_prose_or_known_prefixes(): void {
		$codes = array(
			'local.runtime.ready',
			'gh.repository.denied',
			'gh.repository.denied.private-canary',
			'privateprovider.private-canary',
			"gh.repository.denied\0private-canary",
			"gh.repository.denied\xff",
			'gh.repository.ghp_' . str_repeat( 'canary', 4 ),
		);
		$rows  = array_map(
			static fn ( string $code ): array => self::diagnostic_row( $code, 'fail', 'private message canary', '/private/repair-canary' ),
			$codes
		);
		$safe  = SupportReport::safe_diagnostic_results( $rows );
		self::assertSame( 'local.runtime.ready', $safe[0]['code'] );
		self::assertSame( 'gh.repository.denied', $safe[1]['code'] );
		foreach ( array_slice( $safe, 2 ) as $index => $row ) {
			self::assertSame( 'provider.check', $row['code'], 'untrusted code #' . $index );
		}
		self::assertStringNotContainsString( 'canary', implode( ' ', array_merge( ...array_map( 'array_values', $safe ) ) ) );
		self::assertCount( 8, SupportReport::safe_diagnostic_results( array_fill( 0, 100, $rows[0] ) ) );
	}

	public function test_deployment_worker_diagnostic_codes_pass_through_and_redact_unallowlisted_codes_and_prose(): void {
		$this->environment();
		$allowed_cases = array(
			array( 'pass', 'local.deployment_worker.ready', 'deployment worker: ready', 'No action indicated by this result.' ),
			array( 'fail', 'local.deployment_worker.unavailable', 'deployment worker: unavailable', 'Review the immediate diagnostic results locally.' ),
			array( 'warning', 'local.deployment_worker.loopback_failed', 'deployment worker: loopback failed', 'Review the immediate diagnostic results locally.' ),
			array( 'warning', 'local.deployment_worker.cron_lock_stuck', 'deployment worker: cron lock stuck', 'Review the immediate diagnostic results locally.' ),
			array( 'warning', 'local.deployment_worker.cron_disabled', 'deployment worker: cron disabled', 'Review the immediate diagnostic results locally.' ),
			array( 'warning', 'local.deployment_worker.wakeup_overdue', 'deployment worker: wakeup overdue', 'Review the immediate diagnostic results locally.' ),
			array( 'warning', 'local.deployment_worker.wakeup_missing', 'deployment worker: wakeup missing', 'Review the immediate diagnostic results locally.' ),
			array( 'warning', 'local.deployment_worker.cron_backlog', 'deployment worker: cron backlog', 'Review the immediate diagnostic results locally.' ),
		);
		$hostile       = static fn ( string $status, string $code ): array => self::diagnostic_row(
			$code,
			$status,
			'Worker failed at /var/www/private/wp-cron.php for https://user:pass@private.example/wp-cron.php (Authorization: Bearer ghp_secretcanary1234567890)',
			'Email admin@private.example after checking /srv/private-site/wp-config.php'
		);

		$safe = SupportReport::safe_diagnostic_results( array_map( static fn ( array $entry ): array => $hostile( $entry[0], $entry[1] ), $allowed_cases ) );
		self::assertCount( 8, $safe );
		foreach ( $allowed_cases as $index => [$status, $code, $message, $remediation] ) {
			self::assertSame( self::diagnostic_row( $code, $status, $message, $remediation ), $safe[ $index ], $code );
		}

		$unallowlisted_codes  = array(
			'local.deployment_worker.unknown_code',
			'local.deployment_worker.loopback_failed.extra',
			'local.deployment_worker./var/www/wp-cron.php',
			'local.deployment_worker.https://private.example/wp-cron.php',
			'local.deployment_worker.ghp_secretcanary1234567890',
			"local.deployment_worker.cron_backlog\0private",
		);
		$unallowlisted_rows   = array_map( static fn ( string $code ): array => $hostile( 'warning', $code ), $unallowlisted_codes );
		$unallowlisted_rows[] = $hostile( 'invalid_status_canary', 'local.deployment_worker.wakeup_overdue' );

		$safe_unallowlisted = SupportReport::safe_diagnostic_results( $unallowlisted_rows );
		self::assertCount( count( $unallowlisted_rows ), $safe_unallowlisted );
		$expected_omitted = self::diagnostic_row( 'provider.check', 'warning', 'Provider result details omitted by the sharing policy.', 'Review the immediate diagnostic results locally.' );
		foreach ( array_slice( $safe_unallowlisted, 0, count( $unallowlisted_codes ) ) as $index => $row ) {
			self::assertSame( $expected_omitted, $row, 'unallowlisted #' . $index );
		}
		self::assertSame(
			self::diagnostic_row( 'local.deployment_worker.wakeup_overdue', 'Unknown', 'deployment worker: wakeup overdue', 'Review the immediate diagnostic results locally.' ),
			$safe_unallowlisted[ count( $unallowlisted_codes ) ]
		);

		$runs = new DiagnosticRunFixture( new DiagnosticRunMemory() );
		self::assertTrue(
			$runs->save(
				'gh',
				$this->diagnostic_run(
					array(
						$hostile( 'warning', 'local.deployment_worker.cron_backlog' ),
						$hostile( 'warning', 'local.deployment_worker.private_unlisted_canary' ),
					)
				)
			)
		);
		$report = $this->generate_report(
			runs: $runs,
			themes: $this->theme_repository(),
			clock: static fn (): float => 1100.0,
			fresh_diagnostics: array(
				'state' => 'completed',
				'local' => array(
					$hostile( 'warning', 'local.deployment_worker.loopback_failed' ),
					$hostile( 'warning', 'local.deployment_worker.cron_disabled' ),
				),
			)
		);
		self::assertSame(
			array( 'local.deployment_worker.loopback_failed', 'local.deployment_worker.cron_disabled' ),
			array_column( $report['data']['sections']['diagnostics']['data']['fresh']['local'], 'code' )
		);
		self::assertSame(
			array( 'local.deployment_worker.cron_backlog', 'provider.check' ),
			array_column( $report['data']['sections']['diagnostics']['data']['retained']['runs'][0]['results'], 'code' )
		);
		self::assert_none_contained(
			implode( ' ', array( $report['text'], (string) wp_json_encode( $safe, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $safe_unallowlisted, JSON_UNESCAPED_SLASHES ) ) ),
			array( '/var/www/', '/srv/private-site/', 'https://', 'private.example', 'Authorization', 'Bearer', 'ghp_secretcanary', 'admin@', 'canary', 'unknown_code' )
		);
	}

	public function test_support_report_projects_active_queue_depth_and_cron_spawn_failure_logs_without_leaks(): void {
		$this->environment();
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

		$attempt_db       = new AttemptRepositoryDatabase();
		$attempt_row      = static fn ( int $id, string $state ): array => array(
			'id'                     => $id,
			'package_slug'           => 'private-queued-slug-canary-' . $id,
			'provider_repository_id' => 'R_private_' . $id,
			'state'                  => $state,
			'request_json'           => '{"repository":"private-org/secret-repo","package_slug":"private-queued-slug-canary"}',
			'resolved_at'            => null,
			'resolved_by'            => null,
		);
		$attempt_db->rows = array(
			1 => $attempt_row( 1, 'queued' ),
			2 => $attempt_row( 2, 'queued' ),
			3 => $attempt_row( 3, 'queued' ),
			4 => $attempt_row( 4, 'running' ),
		);
		$attempts         = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);

		$report = $this->generate_report(
			themes: $this->theme_repository(),
			clock: static fn (): float => 1100.0,
			deployment_attempts: $attempts,
			fresh_diagnostics: array(
				'state' => 'completed',
				'local' => array(
					self::diagnostic_row( 'local.deployment_worker.wakeup_overdue', 'warning', 'private-worker-message-canary', 'private-remediation-canary' ),
				),
			)
		);
		$worker = $report['data']['sections']['diagnostics']['data']['deployment_worker'];

		self::assertSame( 'Included', $worker['queue_state'] );
		self::assertSame( 3, $worker['queued'] );
		self::assertSame( 1, $worker['running'] );
		self::assertSame( 0, $worker['needs_attention'] );
		self::assertIsBool( $worker['disable_wp_cron'] );
		self::assertIsBool( $worker['cron_array_available'] );
		self::assertIsBool( $worker['doing_cron_stuck'] );
		self::assertIsInt( $worker['overdue_other_count'] );
		self::assertIsBool( $worker['auto_update_due'] );
		self::assertSame( 'Unknown', $worker['last_worker_wakeup_at'] );

		$summary  = SupportReport::plain_text_summary( $report['text'] );
		$canaries = array( 'private-queued-slug-canary', 'private-org', 'secret-repo', 'private-worker-message-canary' );
		self::assertStringContainsString( 'Worker health: warning (local.deployment_worker.wakeup_overdue); queue: 3 queued, 1 running', $summary );
		self::assert_none_contained( $report['text'], $canaries );
		self::assert_none_contained( $summary, $canaries );

		// Tampered queue counts in JSON fail closed in plain_text_summary().
		$tampered = SupportReport::plain_text_summary( '{"sections":{"diagnostics":{"data":{"deployment_worker":{"queue_state":"Included","queued":"ghp_secretCanary","running":-1}}}}}' );
		self::assert_none_contained( $tampered, array( 'ghp_secretCanary', 'queue:' ) );

		// Unavailable attempt repository degrades cleanly without polluting diagnostics coverage_reasons.
		$unavailable_worker = $this->generate_report(
			themes: $this->theme_repository(),
			clock: static fn (): float => 1100.0,
			fresh_diagnostics: array( 'state' => 'completed' )
		)['data']['sections']['diagnostics']['data']['deployment_worker'];
		self::assertSame( 'Unavailable', $unavailable_worker['queue_state'] );
		self::assertNull( $unavailable_worker['queued'] );
		self::assertNull( $unavailable_worker['running'] );

		// Allowlisted cron spawn failure log line projects closed fields and strips raw exception prose/URLs.
		self::assertSame(
			array(
				'message'     => 'deployment worker cron spawn failed',
				'attempt'     => 'Unknown',
				'correlation' => 'Unknown',
				'outcome'     => 'Unknown',
				'cause'       => '91',
				'reason'      => 'failed',
				'step'        => 'deployment_worker',
			),
			$this->project_log_entry( '[ran-booster] deployment worker cron spawn failed {"step":"deployment_worker","reason":"failed","exception_code":"91","message":"https://user:secret@private.example/wp-cron.php"}' )
		);
	}

	public function test_failure_log_lines_show_only_a_numeric_cause_code(): void {
		$line = '[ran-booster] branch archive preparation failed {"attempt_id":17,"correlation_id":"' . str_repeat( 'a', 32 ) . '","exception_class":"private-class-canary","exception_code":"1010"}';
		self::assertSame(
			array(
				'message'     => 'branch archive preparation failed',
				'attempt'     => '17',
				'correlation' => str_repeat( 'a', 32 ),
				'outcome'     => 'Unknown',
				'cause'       => '1010',
			),
			$this->project_log_entry( $line )
		);
		$leak = $this->project_log_entry( str_replace( '"1010"', '"/var/www/token=abc"', $line ) );
		self::assertIsArray( $leak );
		self::assertSame( 'Unknown', $leak['cause'] ?? null );
		$encoded = wp_json_encode( $leak );
		self::assertIsString( $encoded );
		self::assert_none_contained( $encoded, array( 'token', 'private-class-canary' ) );
	}

	public function test_every_release_updater_failure_code_projects_verbatim_without_unknown(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/RequestProtocolValidator.php';
		// Vendor FAILURE_CODES is private; reading it via reflection keeps upstream drift detection without hardcoding.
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
		$this->assert_release_check_codes_project(
			array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer', 'not_modified', 'search_exhausted' )
		);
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
			array(
				'branch provider archive request failed',
				self::log_context( attempt_id: 19, correlation_id: str_repeat( 'b', 32 ), reason: 'rate_limited', http_status: 429, source_code: 'release_updater.rate_limited', step: 'prepare_archive', exception_code: '429' ) + array(
					'exception_class'   => 'RuntimeException',
					'exception_message' => 'raw-exception-canary',
					'token'             => 'ghp_secretcanary123456',
				),
			),
			array( 'branch head verification failed', self::log_context( reason: 'ref_not_found', http_status: '404', step: 'verify_current_head' ) ),
			array( 'branch archive redirect refused', self::log_context( http_status: '302', step: 'prepare_archive' ) ),
			array( 'deployment execution threw', self::log_context( attempt_id: 21, step: 'execute_running', exception_code: '500' ) ),
			array( 'deployment attempt left running', self::log_context( attempt_id: 21, exception_code: '503' ) ),
			array( 'prospective release install failed', self::log_context( outcome_code: 'install_failed', step: 'prospective_release_install', exception_code: '7' ) ),
			array( 'release read failed', self::log_context( reason: 'http_5xx', http_status: 502, source_code: 'wp_http.http_request_failed' ) ),
			array( 'provider diagnostic operation failed', self::log_context( step: 'support_report_provider_diagnostics', exception_code: '42' ) ),
			array( 'local diagnostic operation failed', self::log_context( step: 'support_report_local_diagnostics', exception_code: '13' ) ),
			array( 'credential validation failed', self::log_context( reason: 'permission_denied', http_status: 403, source_code: 'github.sso_required' ) ),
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
		foreach ( $step_only_entries as [$message, $step] ) {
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
		foreach ( $prefixes as $index => [$message, $context] ) {
			self::assertTrue( $capture->append( '[ran-booster] ' . $message . ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) ), 'prefix #' . $index );
		}
		foreach ( $unsafe_cases as $index => [$reason, $http_status, $source_code, $step] ) {
			$payload = compact( 'reason', 'http_status', 'source_code', 'step' );
			self::assertTrue( $capture->append( '[ran-booster] release read failed ' . wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ) ), 'unsafe #' . $index );
		}
		self::assertSame( 'acme_private_client_slug', ProviderFailure::normalize_source_code( 'acme_private_client_slug' ) );
		self::assertSame( 'wp_http.acme_private_client_slug', ProviderFailure::normalize_source_code( 'wp_http.acme_private_client_slug' ) );

		$report  = $this->generate_report( themes: $this->theme_repository(), capture: $capture, clock: static fn (): float => 1700000000.0 );
		$logging = $report['data']['sections']['logging'];
		self::assertSame( 'Included', $logging['state'] );
		self::assertSame( 0, $logging['data']['omitted_by_sharing_policy'] );
		self::assertCount( count( $prefixes ) + count( $unsafe_cases ), $logging['data']['entries'] );

		$first = $logging['data']['entries'][0];
		self::assertArrayHasKey( 'timestamp', $first );
		unset( $first['timestamp'] );
		self::assertSame(
			array(
				'message'     => 'branch provider archive request failed',
				'attempt'     => '19',
				'correlation' => str_repeat( 'b', 32 ),
				'outcome'     => 'Unknown',
				'cause'       => '429',
				'reason'      => 'rate_limited',
				'http_status' => '429',
				'source_code' => 'release_updater.rate_limited',
				'step'        => 'prepare_archive',
			),
			$first
		);

		self::assertSame( array_column( $prefixes, 0 ), array_column( array_slice( $logging['data']['entries'], 0, count( $prefixes ) ), 'message' ) );
		self::assertSame( 'wp_http.http_request_failed', $logging['data']['entries'][6]['source_code'] ?? null );
		self::assertSame( 'github.sso_required', $logging['data']['entries'][9]['source_code'] ?? null );
		foreach ( $step_only_entries as $index => [, $expected_step] ) {
			self::assertSame( $expected_step, $logging['data']['entries'][ 10 + $index ]['step'] ?? null, 'step-only #' . $index );
		}

		foreach ( array_slice( $logging['data']['entries'], count( $prefixes ) ) as $index => $entry ) {
			self::assertSame( array( 'timestamp', 'message', 'attempt', 'correlation', 'outcome', 'cause' ), array_keys( $entry ), 'unsafe entry #' . $index );
		}
		self::assert_none_contained(
			$report['text'],
			array( 'canary', 'RuntimeException', 'secret_orchid', 'token_expired', 'acme_private_client_slug', '/var/www/', '/etc/passwd', 'private.example', 'ghp_', 'Authorization', 'Raw Exception', str_repeat( 'a', 65 ) )
		);
	}

	public function test_safe_log_templates_omit_raw_text_and_unreviewed_context(): void {
		$line = '[ran-booster] attempt finished {"attempt_id":17,"correlation_id":"' . str_repeat( 'a', 32 ) . '","outcome_code":"archive_download_failed","package_slug":"private-package-canary","resolved_by":"private-actor-canary","exception_class":"private-exception-canary","resolved_ref":"private-ref-canary","branch_refusal":"target_is_working_copy"}';
		$safe = $this->project_log_entry( $line );
		self::assertIsArray( $safe );
		self::assertSame( 'attempt finished', $safe['message'] ?? null );
		self::assertSame( '17', $safe['attempt'] ?? null );
		self::assertSame( str_repeat( 'a', 32 ), $safe['correlation'] ?? null );
		$encoded = wp_json_encode( $safe );
		self::assertIsString( $encoded );
		self::assert_none_contained( $encoded, array( 'canary', 'branch_refusal', 'target_is_working_copy' ) );

		$unrecognized = array(
			'raw prose'     => '[ran-booster] private-prose-canary',
			'trailing text' => '[ran-booster] attempt finished suffix-canary',
			'malformed'     => '[ran-booster] attempt finished {"attempt_id":"private-canary"',
			'invalid utf-8' => "[ran-booster] attempt finished\xff",
			'too deep json' => '[ran-booster] attempt finished {"nested":{"a":{"b":{"c":1}}}}',
			'oversized'     => str_repeat( 'x', 4097 ),
		);
		foreach ( $unrecognized as $label => $candidate ) {
			self::assertNull( $this->project_log_entry( $candidate ), $label );
		}
	}

	public function test_report_distinguishes_attention_and_review_activity_stages(): void {
		$this->environment();
		$rows = array();
		foreach ( array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'private-stage-canary' ) as $index => $stage ) {
			$rows[] = self::activity_row( (string) ( $index + 1 ), status: 'incomplete', stage: $stage );
		}
		$report = $this->activity_report( $rows );
		self::assertArrayNotHasKey( 'github_selection', $report['data']['sections']['installation']['data'] );
		self::assertSame( array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'Unknown' ), array_column( $report['records'], 'stage' ) );
		self::assertSame( array( 'incomplete', 'incomplete', 'incomplete' ), array_column( $report['records'], 'status' ) );
		self::assertStringNotContainsString( 'canary', $report['text'] );
	}

	public function test_real_capture_reports_safe_entries_omissions_expiry_and_never_starts_itself(): void {
		$this->environment();
		$directory = $this->empty_temp_dir();
		$now       = 1000;
		$capture   = new TemporaryDebugCapture(
			$directory . '/credentials.php',
			static function () use ( &$now ): int {
				return $now;
			}
		);
		$report    = new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $capture, clock: static fn (): float => 1100.0 );
		$read_log  = static fn (): array => self::decode_report( $report->generate( array() )['text'] )['sections']['logging'];

		self::assertSame( 'Not captured', $read_log()['state'] );
		self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
		self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php.lock' );
		$capture->start();
		self::assertSame( 0, $read_log()['data']['entries_observed'] );
		self::assertTrue( $capture->append( '[ran-booster] attempt finished {"attempt_id":17,"package_slug":"private-package-canary"}' ) );
		self::assertTrue( $capture->append( '[ran-booster] private raw message canary' ) );
		$captured = $report->generate( array() );
		$logging  = self::decode_report( $captured['text'] )['sections']['logging'];
		self::assertSame( 'Truncated', $logging['state'] );
		self::assertSame( 2, $logging['data']['entries_observed'] );
		self::assertSame( 1, $logging['data']['omitted_by_sharing_policy'] );
		self::assertSame( '17', $logging['data']['entries'][0]['attempt'] );
		self::assertStringNotContainsString( 'canary', $captured['text'] );
		$now = 1000 + 3600 + 86400;
		self::assertSame( 'Not captured', $read_log()['state'] );
		self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
		self::assertSame( '17', self::decode_report( $captured['text'] )['sections']['logging']['data']['entries'][0]['attempt'] );
	}

	public function test_package_detail_limit_is_shared_and_reports_omitted_type(): void {
		$this->environment();
		$plugins = $this->plugin_repository(
			array_fill( 0, 105, self::package_row( 'package', policy: 'disabled' ) ),
			truncated: true
		);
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
		self::assertSame( 0, $themes->observed_limit );
		$data = $report['data']['sections']['managed_packages'];
		self::assertSame( 'Truncated', $data['state'] );
		self::assertSame( 100, $data['data']['types']['plugin']['included'] );
		self::assertSame( 0, $data['data']['types']['theme']['included'] );
		self::assertCount( 100, $data['data']['records'] );
		self::assertSame( 'plugin', $data['data']['records'][0]['type'] );
		self::assertSame( 'GitHub', $data['data']['records'][0]['provider'] );
		self::assertSame( 'disabled', $data['data']['records'][0]['policy'] );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $report['text'] ) );
	}

	public function test_component_coverage_reports_omissions_without_exporting_addon_identities(): void {
		$this->environment();
		$addons = new AdminAddOnRegistry();
		for ( $index = 0; $index < 35; ++$index ) {
			$addons->register(
				new AdminAddOnTab(
					'addon' . $index,
					'addon' . $index,
					'Private Addon ' . $index,
					static function (): never {
						throw new \RuntimeException( 'A report may not render add-ons.' );
					}
				)
			);
		}
		$report = $this->generate_report( facts: new InstallationFacts( new ProviderRegistry(), add_ons: $addons ) );
		$data   = $report['data']['sections']['installation'];
		self::assertSame( 'Truncated', $data['state'] );
		self::assertCount( 32, $data['data']['components'] );
		$last = $data['data']['components'][31];
		self::assertSame( 'Component 32', $last['name'] );
		self::assertSame( 'Yes', $last['active'] );
		self::assertSame( 'Admitted', $last['admission'] );
		self::assertSame( 'Unknown', $last['version'] );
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
			$rows = array_column( $report['data']['sections']['installation']['data']['components'], null, 'provider' );
			return $rows['GitHub'] ?? array();
		};
		self::assertSame( 'Included with Booster', $export( ProviderRegistry::GITHUB_BUNDLED, true )['supplier'] ?? null );
		$add_on = $export( 'private-supplier-canary', true );
		self::assertSame( 'Add-on', $add_on['supplier'] ?? null );
		self::assertSame( 'Admitted', $add_on['admission'] ?? null );
		self::assertArrayHasKey( 'implementation', $add_on );
		self::assertSame(
			array(
				'name'         => 'GitHub',
				'admission'    => 'Not admitted',
				'selection'    => 'Not applicable',
				'availability' => 'Unavailable',
				'supplier'     => 'Add-on failed to load',
				'provider'     => 'GitHub',
			),
			$export( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, false )
		);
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
		self::assertSame( 'none', self::decode_report( $report->generate( array( 'source' => 'constant' ) )['text'] )['sections']['storage']['data']['configuration_source'] );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured-path-canary' );
		$text = $report->generate(
			array(
				'source'  => '/private/incorrect-source-canary',
				'details' => array(
					'configured_location' => '/private/directory-canary',
					'storage_file'        => '/private/file-canary/secrets.json',
					'path_source'         => 'source-canary',
				),
			)
		)['text'];
		self::assertSame( 'constant', self::decode_report( $text )['sections']['storage']['data']['configuration_source'] );
		self::assertStringNotContainsString( 'canary', $text );
	}

	public function test_activity_subjects_and_real_deployment_operations_keep_their_meaning(): void {
		$this->environment();
		$subject_report = $this->activity_report(
			array_map(
				static fn ( string $type ): object => self::activity_row( '2', subject_type: $type, subject_identity: 'private-subject-canary' ),
				array( 'plugin', 'theme', 'repository', 'provider', 'unrecognized' )
			)
		);
		self::assertSame( array( 'Package 1', 'Package 1', 'Repository 1', 'Provider 1', 'Subject 1' ), array_column( $subject_report['records'], 'subject' ) );
		self::assertSame( array_fill( 0, 5, 'update' ), array_column( $subject_report['records'], 'operation' ) );
		self::assertStringNotContainsString( 'canary', $subject_report['text'] );

		$rejected = array_map( static fn ( string $reason ): string => 'webhook.rejected.' . $reason, DeploymentCoordinator::REJECTED_DELIVERY_REASONS );
		$records  = $this->activity_report(
			array_merge(
				array(
					self::activity_row( '3', operation: 'webhook.push', subject_type: 'repository', reason: 'webhook.unmatched.branch_mismatch' ),
					self::activity_row( '31', operation: 'webhook.push', status: 'skipped', reason: 'webhook.skipped.needs_attention' ),
				),
				array_map(
					static fn ( string $reason ): object => self::activity_row( '4', operation: 'webhook.delivery', status: 'rejected', subject_type: 'provider', subject_identity: 'gh', reason: $reason ),
					$rejected
				)
			)
		)['records'];
		self::assertSame( array( 'webhook.push', 'webhook.unmatched.branch_mismatch' ), array( $records[0]['operation'], $records[0]['reason'] ) );
		self::assertSame( array( 'webhook.push', 'skipped', 'webhook.skipped.needs_attention' ), array( $records[1]['operation'], $records[1]['status'], $records[1]['reason'] ) );
		self::assertSame( array_fill( 0, count( $rejected ), 'webhook.delivery' ), array_column( array_slice( $records, 2 ), 'operation' ) );
		self::assertSame( array_fill( 0, count( $rejected ), 'rejected' ), array_column( array_slice( $records, 2 ), 'status' ) );
		self::assertSame( $rejected, array_column( array_slice( $records, 2 ), 'reason' ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string}> */
	public static function site_activity_row_cases(): array {
		return array(
			'blueprint export'           => array( '5', 'blueprint.export', 'succeeded', 'blueprint.exported', '{"credential_count":0,"exported_plugins":"Private Plugin Name","plugin_count":2,"theme_count":1}', 'blueprint.exported', 'Private Plugin Name' ),
			'addon report closed reason' => array( '6', 'addon.report', 'failed', 'addon.source_read_failed', '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}', 'addon.source_read_failed', 'wp-pusher-migrator' ),
			'addon report free text'     => array( '7', 'addon.report', 'failed', 'unlisted_free_text', '{}', 'Unknown', 'unlisted_free_text' ),
		);
	}

	#[DataProvider( 'site_activity_row_cases' )]
	public function test_site_activity_rows_project_only_closed_reasons_without_facts(
		string $id,
		string $operation,
		string $status,
		string $reason,
		string $facts,
		string $expected_reason,
		string $forbidden
	): void {
		$this->environment();
		$report = $this->activity_report(
			array(
				self::activity_row( $id, operation: $operation, status: $status, subject_type: 'site', subject_identity: 'site', provider: '', reason: $reason, facts: $facts ),
			)
		);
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
			$rows[] = self::activity_row( (string) $id++, operation: $op, subject_type: 'repository', subject_identity: 'gh:101', reason: 'webhook.operation_succeeded' );
		}
		foreach ( $credential_reasons as $reason ) {
			$rows[] = self::activity_row( (string) $id++, operation: 'credential.validate', status: 'credential.valid' === $reason ? 'succeeded' : 'failed', subject_type: 'provider', subject_identity: 'gh', reason: $reason );
		}
		foreach ( $branch_reasons as $reason ) {
			$rows[] = self::activity_row( (string) $id++, operation: 'branch.check', status: 'verified' === $reason ? 'succeeded' : 'failed', reason: $reason );
		}
		foreach ( $release_reasons as $reason ) {
			$rows[] = self::activity_row( (string) $id++, operation: 'release.check', status: 'failed', reason: $reason );
		}
		$rows[]          = self::activity_row( (string) $id++, operation: 'branch.check', status: 'failed', reason: 'private_unbounded_canary_reason' );
		$expected_ops    = array();
		$expected_reason = array();
		foreach ( $lifecycle_by_op as $op => $reasons ) {
			$is_storage = str_starts_with( $op, 'storage.' );
			foreach ( $reasons as $reason ) {
				$rows[]            = self::activity_row( (string) $id++, operation: $op, subject_type: $is_storage ? 'site' : 'plugin', subject_identity: $is_storage ? 'site' : 'demo/demo.php', provider: $is_storage ? '' : 'gh', reason: $reason );
				$expected_ops[]    = $op;
				$expected_reason[] = $reason;
			}
		}

		$report  = $this->activity_report( $rows );
		$records = $report['records'];
		$offset  = 0;
		$slices  = array(
			'live webhook ops'   => array( $live_webhook_ops, 'operation' ),
			'retired ops'        => array( array_fill( 0, count( $retired_ops ), 'Unknown' ), 'operation' ),
			'credential reasons' => array( $credential_reasons, 'reason' ),
			'branch reasons'     => array( $branch_reasons, 'reason' ),
			'release reasons'    => array( $release_reasons, 'reason' ),
			'canary reason'      => array( array( 'Unknown' ), 'reason' ),
		);
		foreach ( $slices as $label => [$expected, $field] ) {
			self::assertSame( $expected, array_column( array_slice( $records, $offset, count( $expected ) ), $field ), $label );
			$offset += count( $expected );
		}
		$lifecycle_slice = array_slice( $records, $offset, count( $expected_ops ) );
		self::assertSame( $expected_ops, array_column( $lifecycle_slice, 'operation' ) );
		self::assertSame( $expected_reason, array_column( $lifecycle_slice, 'reason' ) );
		self::assertStringNotContainsString( 'private_unbounded_canary_reason', $report['text'] );

		$message_reasons = array( 'authority_changed', 'unsupported_context', 'upgrader_failed', 'stale', 'unsafe_path', 'working_copy', 'shared_plugin_directory', 'active_dependents', 'deactivation_failed', 'files_still_present', 'deletion_failed', 'theme_active', 'theme_has_children', 'theme_parent_in_use', 'package_unlink_failed', 'package_recovery_failed', 'storage_recovery_failed' );
		foreach ( $message_reasons as $reason ) {
			self::assertNotSame( 'Check could not complete.', DeploymentOutcomeMessage::for_activity( 'failed', $reason ), 'failed:' . $reason );
			self::assertNotSame( 'Check rejected.', DeploymentOutcomeMessage::for_activity( 'rejected', $reason ), 'rejected:' . $reason );
		}
	}

	public function test_recorded_core_provenance_and_known_updater_code_are_exported_without_discovery(): void {
		$this->environment();
		$directory = $this->empty_temp_dir();
		$marker    = $directory . '/ran-booster-release.json';
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the isolated reviewed provenance marker fixture.
			file_put_contents(
				$marker,
				wp_json_encode(
					array(
						'schema'         => 'ran-booster-core-release',
						'schema_version' => 1,
						'version'        => '1.0.0-beta.41',
						'commit'         => str_repeat( 'a', 40 ),
					)
				)
			);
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
			$facts   = new InstallationFacts(
				new ProviderRegistry(),
				new CoreSelfUpdateStatus(
					static fn (): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.0.0-beta.41' ),
					new CoreSelfUpdateNativeTarget( $updater )
				)
			);
			$update  = $this->generate_report( facts: $facts )['data']['sections']['installation']['data']['update'];
			self::assertSame( 'verified_release', $update['reason'] );
			self::assertSame( str_repeat( 'a', 40 ), $update['marker_commit'] );
			self::assertSame( 'github_updater_runtime_environment_invalid', $update['updater_code'] );
			self::assertSame( 1, $updater->status_reads );
		} finally {
			if ( is_file( $marker ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the isolated provenance marker fixture.
				unlink( $marker );
			}
		}
	}

	public function test_encoded_output_ceiling_preserves_valid_json_and_reports_truncation(): void {
		// Bounded public collectors cannot emit a >1 MiB multi-byte/escaped payload into environment; invoke serialize() directly.
		$serialize = new \ReflectionMethod( SupportReport::class, 'serialize' );
		$sections  = array(
			'environment' => array(
				'state'       => 'Included',
				'observed_at' => '1970-01-01T00:00:01+00:00',
				'data'        => array( 'value' => str_repeat( "é\\\"\n", SupportReport::MAX_BYTES ) ),
			),
			'logging'     => array(
				'state'       => 'Included',
				'observed_at' => '1970-01-01T00:00:01+00:00',
				'data'        => array( 'value' => 'safe' ),
			),
		);
		$text      = $serialize->invoke( null, $sections, 1.0, 2.0 );
		self::assertIsString( $text );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $text ) );
		$data = self::decode_report( $text );
		self::assertSame( 2, $data['schema_version'] );
		self::assertSame( 'Partial', $data['coverage'] );
		self::assertSame( 'Truncated', $data['sections']['environment']['state'] );
		self::assertSame( 'output_byte_limit_exhausted', $data['sections']['environment']['data']['reason'] );
	}

	public function test_unavailable_package_counts_are_not_reported_as_zero(): void {
		$this->environment();
		$types = $this->generate_report( themes: $this->theme_repository() )['data']['sections']['managed_packages']['data']['types'];
		self::assertSame( 'Unavailable', $types['plugin']['state'] );
		self::assertNull( $types['plugin']['included'] );
		self::assertSame( 'Included', $types['theme']['state'] );
		self::assertSame( 0, $types['theme']['included'] );
	}

	public function test_adoption_release_install_and_blueprint_apply_activity_codes_export_verbatim_without_unknown(): void {
		$this->environment();
		$by_operation = array(
			'package.adopt'   => array(
				'succeeded' => array( 'package_adopted' ),
				'skipped'   => array( 'package_already_managed' ),
				'rejected'  => array( 'package_already_exists', 'package_folder_mismatch', 'package_not_found' ),
				'failed'    => array( 'adoption_failed' ),
			),
			'package.install' => array(
				'succeeded' => array( 'package_installed' ),
				'rejected'  => array( 'release_invalid', 'release_changed', 'release_repository_conflict', 'install_rejected' ),
				'failed'    => array( 'release_unavailable', 'operation_in_progress', 'install_failed' ),
			),
			'blueprint.apply' => array(
				'rejected' => array( 'repository_unverified', 'unsupported_provider', 'review_changed', 'apply_rejected' ),
				'failed'   => array( 'credential_import_failed', 'release_install_unavailable', 'release_adoption_unavailable', 'apply_failed' ),
			),
		);
		$unconfirmed  = array(
			'package.adopt'   => 'adoption.unconfirmed',
			'package.install' => 'release_install.unconfirmed',
			'blueprint.apply' => 'blueprint.verification_unconfirmed',
		);
		$cases        = array();
		foreach ( $by_operation as $operation => $statuses ) {
			foreach ( $statuses as $status => $reasons ) {
				foreach ( $reasons as $reason ) {
					$cases[] = array( $operation, $status, '', $reason );
				}
			}
			$cases[] = array( $operation, 'incomplete', $unconfirmed[ $operation ], '' );
		}
		$rows = array();
		foreach ( $cases as $index => [$operation, $status, $stage, $reason] ) {
			$rows[] = self::activity_row(
				(string) ( $index + 1 ),
				operation: $operation,
				status: $status,
				subject_identity: 'example/example.php',
				reason: $reason,
				stage: $stage,
				extra: array(
					'correlation'  => str_pad( dechex( $index + 1 ), 32, 'a', STR_PAD_LEFT ),
					'started_at'   => '2026-12-11 14:00:00',
					'completed_at' => 'incomplete' === $status ? null : '2026-12-11 14:00:01',
					'effect'       => 'none',
				)
			);
		}
		$records = $this->activity_report( $rows, $this->theme_repository() )['records'];
		self::assertCount( count( $cases ), $records );
		foreach ( $cases as $index => [$operation, $status, $stage, $reason] ) {
			$label = $operation . ':' . ( '' !== $reason ? $reason : $stage );
			self::assertSame( $operation, $records[ $index ]['operation'], $label );
			self::assertSame( $status, $records[ $index ]['status'], $label );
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
			self::activity_row( '10', status: 'failed', reason: 'upgrader_failed', facts: '{"branch_reason":"core_wordpress_failed","deployment_outcome":"upgrader_failed","deployment_state":"failed","detail":"Authorization: Bearer secret-canary"}', provenance: 'core' ),
			self::activity_row( '11', status: 'failed', reason: 'archive_cleanup_failed', facts: '{"branch_reason":"cleanup_also_failed","deployment_outcome":"archive_cleanup_failed","deployment_state":"failed","replaced_outcome":"upgrader_failed"}', provenance: 'core' ),
			self::activity_row( '12', operation: 'install', status: 'incomplete', subject_type: 'theme', stage: 'deployment.needs_attention', facts: '{"branch_reason":"adopt_failed","deployment_outcome":"persistence_uncertain","deployment_state":"needs_attention"}', provenance: 'core' ),
			self::activity_row( '13', status: 'succeeded', reason: 'deployed', facts: '{"branch_reason":"adopt_failed","deployment_outcome":"deployed","deployment_state":"succeeded"}', provenance: 'core' ),
			self::activity_row( '14', status: 'failed', reason: 'upgrader_failed', facts: '{"branch_reason":"core_wordpress_failed","deployment_state":"failed"}', provenance: 'provider' ),
			self::activity_row( '15', status: 'failed', reason: 'upgrader_failed', facts: '{"branch_reason":"https://user:pass@private.example/canary","replaced_outcome":"free text secret-canary","deployment_state":"failed"}', provenance: 'core' ),
		);
		$report  = $this->activity_report( $rows );
		$records = $report['records'];
		self::assertSame( 'core_wordpress_failed', $records[0]['cause'] ?? null );
		self::assertSame( 'upgrader_failed', $records[1]['cause'] ?? null );
		self::assertSame( 'adopt_failed', $records[2]['cause'] ?? null );
		foreach ( array( 3, 4, 5 ) as $index ) {
			self::assertArrayNotHasKey( 'cause', $records[ $index ], 'record #' . $index );
		}
		foreach ( $records as $index => $record ) {
			self::assertArrayNotHasKey( 'facts', $record, 'record #' . $index );
		}
		self::assert_none_contained( $report['text'], array( 'canary', 'Authorization', 'private.example' ) );
	}

	public function test_provider_and_component_projection_derives_catalogued_names_and_redacts_custom_providers(): void {
		$this->environment();
		$bitbucket             = new SupportReportProvider( 'bb', 'Bitbucket Cloud' );
		$custom                = new SupportReportProvider( 'gl', 'GitLab Self-Managed' );
		$registry              = new ProviderRegistry( array( $bitbucket, $custom ) );
		$bitbucket->registered = true;
		$custom->registered    = true;

		$report     = $this->generate_report(
			facts: new InstallationFacts( $registry ),
			themes: $this->theme_repository(),
			clock: static fn (): float => 1100.0,
			fresh_diagnostics: array(
				'state'     => 'completed',
				'local'     => array(),
				'providers' => array(
					'bb' => array( self::diagnostic_row( 'bb.repository.reachable' ) ),
					'gl' => array( self::diagnostic_row( 'gl.repository.reachable' ) ),
				),
			)
		);
		$components = $report['data']['sections']['installation']['data']['components'];
		self::assertSame( 'Bitbucket Cloud', $components[0]['name'] );
		self::assertSame( 'Bitbucket Cloud', $components[0]['provider'] );
		self::assertSame( 'Component 1', $components[1]['name'] );
		self::assertSame( 'Provider 1', $components[1]['provider'] );

		$fresh_providers = $report['data']['sections']['diagnostics']['data']['fresh']['providers'];
		self::assertSame( 'Bitbucket Cloud', $fresh_providers[0]['provider'] );
		self::assertSame( 'bb.repository.reachable', $fresh_providers[0]['results'][0]['code'] );
		self::assertSame( 'Provider 1', $fresh_providers[1]['provider'] );
		self::assertSame( 'provider.check', $fresh_providers[1]['results'][0]['code'] );
		self::assert_none_contained( $report['text'], array( 'GitLab', 'gl.repository.reachable' ) );
	}

	public function test_package_operation_traces_alias_packages_distinguish_switches_and_drop_secrets(): void {
		$this->environment();
		$custom             = new SupportReportProvider( 'gl', 'GitLab Self-Managed' );
		$registry           = new ProviderRegistry( array( $custom ) );
		$custom->registered = true;

		$plugins  = $this->plugin_repository(
			array(
				self::package_row( 'alpha-plugin/alpha.php', 'private-org/alpha-repo', source: 'release_asset' ),
				self::package_row( 'beta-plugin/beta.php', 'private-org/beta-repo', provider: 'gl' ),
				self::package_row( 'shared-dir/one.php', 'private-org/shared-one', policy: 'disabled' ),
				self::package_row( 'shared-dir/two.php', 'private-org/shared-two', policy: 'disabled' ),
				self::package_row( 'acme/acme.php', 'private-org/acme-plugin' ),
			)
		);
		$themes   = $this->theme_repository(
			array(
				self::package_row( 'gamma-theme', 'private-org/gamma-theme' ),
				self::package_row( 'acme', 'private-org/acme-theme' ),
				self::package_row( '2024', 'private-org/theme-2024', source: 'release_asset' ),
			)
		);
		$activity = $this->activity_store(
			array(
				self::activity_row( '101', operation: 'package.switch', status: 'succeeded', subject_identity: 'alpha-plugin/alpha.php', reason: 'release_enabled', correlation: str_repeat( '1', 32 ) ),
				self::activity_row( '102', operation: 'package.install', status: 'failed', subject_identity: 'alpha-plugin/alpha.php', reason: 'installed_but_unmanaged', correlation: str_repeat( '2', 32 ) ),
				self::activity_row( '103', operation: 'package.install', status: 'incomplete', subject_type: 'theme', subject_identity: 'gamma-theme', reason: 'installation_cleanup_failed', stage: 'release_install.unconfirmed', correlation: str_repeat( '3', 32 ) ),
				self::activity_row( '104', operation: 'package.switch_to_branch', status: 'succeeded', subject_identity: 'beta-plugin/beta.php', provider: 'gl', reason: 'branch_restored', correlation: str_repeat( '4', 32 ) ),
				self::activity_row( '105', operation: 'package.switch_to_branch', status: 'incomplete', subject_identity: 'beta-plugin/beta.php', provider: 'gl', reason: '', stage: 'branch_switch.unconfirmed', correlation: str_repeat( '5', 32 ) ),
			)
		);

		$capture    = $this->start_debug_capture();
		$lock_token = '1700000000.123456789012345678901234567';
		$traces     = array(
			array(
				'Managed release mutation lock acquisition failed.',
				self::log_context( operation: 'plugin', step: 'return_to_branch_lock_acquire', exception_code: '17' ),
				array(
					'step'      => 'return_to_branch_lock_acquire',
					'operation' => 'plugin',
				),
			),
			array(
				'release adoption refused',
				self::log_context( package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_adoption', step: 'lock_acquire', outcome_code: 'lock_unavailable' ),
				array(
					'outcome'  => 'lock_unavailable',
					'package'  => 'Package 1',
					'provider' => 'GitHub',
				),
			),
			array(
				'updater lock owner release',
				self::log_context( step: 'updater_lock_owner_release', operation: 'deployment_attempt_99', event: 'released' ),
				array(
					'operation' => 'deployment_attempt_99',
					'event'     => 'released',
				),
			),
			array(
				'switch readiness check',
				self::log_context( event: 'switch_readiness_check', operation: 'switch_readiness_check', outcome_code: 'missing_update_uri' ),
				array(
					'outcome'   => 'missing_update_uri',
					'operation' => 'switch_readiness_check',
				),
			),
			array( 'native release download authorized', self::log_context( package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'authorize_native_download', outcome_code: 'switch_authorized' ), array( 'outcome' => 'switch_authorized' ) ),
			array( 'native release mutation handoff', self::log_context( package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'fence_native_mutation', outcome_code: 'admitted' ), array( 'outcome' => 'admitted' ) ),
			array(
				'release switch completed',
				self::log_context( event: 'release_switch', package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'complete_provider_native_mutation', outcome_code: 'release_enabled' ),
				array(
					'message' => 'release switch completed',
					'outcome' => 'release_enabled',
					'package' => 'Package 1',
				),
			),
			array( 'release switch', self::log_context( event: 'release_switch', outcome_code: 'release_enabled', reason: 'installed' ), array( 'reason' => 'installed' ) ),
			array(
				'branch archive download failed',
				self::log_context( operation: 'return_to_branch', provider: 'gl', step: 'prepare_archive', outcome_code: 'archive_download_failed', reason: 'http_5xx', http_status: 502, source_code: 'wp_http.http_request_failed' ),
				array(
					'operation' => 'return_to_branch',
					'provider'  => 'Provider 1',
				),
			),
			array(
				'attempt finished',
				self::log_context( attempt_id: 42, correlation_id: str_repeat( 'c', 32 ), operation: 'update', transition: 'running->failed', outcome_code: 'upgrader_failed', branch_reason: 'core_wordpress_failed', package_slug: 'beta-plugin', provider: 'gl' ),
				array(
					'package'       => 'Package 2',
					'transition'    => 'running->failed',
					'branch_reason' => 'core_wordpress_failed',
				),
			),
			array(
				'prospective release install refused',
				self::log_context( step: 'prospective_release_admission', operation: 'theme', outcome_code: 'release_invalid', event: 'archive_header_missing', package_slug: 'gamma-theme' ),
				array(
					'event'   => 'archive_header_missing',
					'package' => 'Package 6',
				),
			),
			array(
				'prospective release install failed',
				self::log_context( step: 'prospective_release_install', operation: 'plugin', outcome_code: 'installed_but_unmanaged', event: 'destination_exists', package_slug: 'unmanaged-prospective-canary' ),
				array(
					'outcome' => 'installed_but_unmanaged',
					'package' => 'Package 9',
				),
			),
			array( 'package connect completed', self::log_context( package_slug: 'shared-dir', provider: 'gh', operation: 'package_connect', step: 'link_working_copy', outcome_code: 'package_adopted' ), array( 'package' => 'PackageSlug 1' ) ),
			array(
				'repository branch check completed',
				self::log_context( event: 'repository_branch_checked', operation: 'repository_branch_check', outcome_code: 'verified', package_slug: 'acme', provider: 'gh', step: 'package_branch_check' ),
				array(
					'package' => 'PackageSlug 2',
					'outcome' => 'verified',
				),
			),
			array( 'release save check completed', self::log_context( event: 'release_save_checked', operation: 'release_save_check', outcome_code: 'release_current', package_slug: 'alpha-plugin', provider: 'gh', step: 'package_release_check' ), array( 'outcome' => 'release_current' ) ),
			array( 'repository identity confirmed', self::log_context( event: 'repository_identity_confirmed', operation: 'repository_confirm', outcome_code: 'renamed', package_slug: 'beta-plugin', provider: 'gl', step: 'repository_confirm' ), array( 'outcome' => 'renamed' ) ),
			array(
				'return to branch refused',
				self::log_context( event: 'return_to_branch', operation: 'return_to_branch', outcome_code: 'version_comparison_unavailable', package_slug: '2024', provider: 'gh', step: 'return_to_branch_preflight' ),
				array(
					'package' => 'Package 8',
					'outcome' => 'version_comparison_unavailable',
				),
			),
		);
		foreach ( $traces as $index => [$message, $context] ) {
			self::assertTrue( BoosterLogger::log( $message, $context ), 'trace #' . $index );
		}
		// Also append one raw adversarial line directly to prove SupportReport drops unsafe values independently.
		self::assertTrue(
			$capture->append(
				'[ran-booster] release_adoption ' . wp_json_encode(
					array(
						'operation'       => $lock_token,
						'event'           => 'v9.9.9-secret-tag',
						'transition'      => 'private->canary',
						'outcome_code'    => 'uncertain',
						'provider'        => 'ghp_secretcanary1234567890123456',
						'package_slug'    => $lock_token,
						'exception_class' => 'PrivateCanaryException',
						'branch_reason'   => '/var/www/wp-config.php',
					),
					JSON_UNESCAPED_SLASHES
				)
			)
		);

		$report = $this->generate_report(
			facts: new InstallationFacts( $registry ),
			activity: $activity,
			plugins: $plugins,
			themes: $themes,
			capture: $capture,
			clock: static fn (): float => 1700000000.0
		);
		$data   = $report['data'];

		$activity_records = $data['sections']['activity']['data']['records'];
		self::assertSame( array( 'package.switch', 'package.install', 'package.install', 'package.switch_to_branch', 'package.switch_to_branch' ), array_column( $activity_records, 'operation' ) );
		self::assertSame( array( 'release_enabled', 'installed_but_unmanaged', 'installation_cleanup_failed', 'branch_restored', 'Unknown' ), array_column( $activity_records, 'reason' ) );
		self::assertSame( 'branch_switch.unconfirmed', $activity_records[4]['stage'] ?? null );
		self::assertSame( array( 'Package 1', 'Package 1', 'Package 6', 'Package 2', 'Package 2' ), array_column( $activity_records, 'subject' ) );

		self::assertSame( 'Included', $data['sections']['logging']['state'] );
		$entries = $data['sections']['logging']['data']['entries'];
		self::assertSame( 0, $data['sections']['logging']['data']['omitted_by_sharing_policy'] );
		self::assertCount( count( $traces ) + 1, $entries );

		foreach ( $traces as $index => [, , $expected_fields] ) {
			foreach ( $expected_fields as $field => $expected ) {
				self::assertSame( $expected, $entries[ $index ][ $field ] ?? null, sprintf( 'entry[%d][%s]', $index, $field ) );
			}
		}
		$adversarial = $entries[ count( $traces ) ];
		self::assertSame( 'uncertain', $adversarial['outcome'] );
		foreach ( array( 'operation', 'event', 'transition', 'provider', 'package', 'branch_reason' ) as $dropped ) {
			self::assertArrayNotHasKey( $dropped, $adversarial, $dropped );
		}
		self::assert_none_contained(
			$report['text'],
			array( 'alpha-plugin', 'beta-plugin', 'gamma-theme', 'shared-dir', 'acme', 'theme-2024', 'unmanaged-prospective-canary', 'private-org', 'GitLab', $lock_token, 'ghp_secretcanary', 'v9.9.9-secret-tag', 'PrivateCanaryException', '/var/www/wp-config.php' )
		);
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, string>, 3: list<string>}> */
	public static function safe_log_operation_trace_cases(): array {
		$cases = array(
			'release switch completed'           => array(
				'release switch completed',
				self::log_context( event: 'release_switch', operation: 'release_switch', step: 'complete_provider_native_mutation', outcome_code: 'outcome_uncertain', package_slug: 'private-slug-canary' ),
				array(
					'outcome'   => 'outcome_uncertain',
					'operation' => 'release_switch',
					'event'     => 'release_switch',
					'step'      => 'complete_provider_native_mutation',
				),
				array( 'private-slug-canary' ),
			),
			'return to branch lock fail'         => array(
				'Managed release mutation lock acquisition failed.',
				self::log_context( operation: 'theme', step: 'return_to_branch_lock_acquire', exception_code: '9' ),
				array(
					'cause'     => '9',
					'operation' => 'theme',
					'step'      => 'return_to_branch_lock_acquire',
				),
				array( '"reason"' ),
			),
			'branch deploy transition'           => array(
				'attempt finished',
				self::log_context( attempt_id: 7, correlation_id: str_repeat( 'd', 32 ), operation: 'update', transition: 'running->needs_attention', outcome_code: 'persistence_uncertain', branch_reason: 'adopt_failed' ),
				array(
					'attempt'       => '7',
					'outcome'       => 'persistence_uncertain',
					'operation'     => 'update',
					'transition'    => 'running->needs_attention',
					'branch_reason' => 'adopt_failed',
				),
				array(),
			),
			'unsafe fields fail closed'          => array(
				'release switch',
				self::log_context( operation: 'https://private.example/op', event: 'private_event_canary', transition: 'a->b', outcome_code: 'ghp_token1234567890123456', reason: '/etc/passwd', branch_reason: 'private_branch_reason' ),
				array( 'outcome' => 'Unknown' ),
				array( 'private.example', 'private_event_canary', 'a->b', 'ghp_', '/etc/passwd', 'private_branch_reason' ),
			),
			'lock retained after failed restore' => array(
				'branch update lock retained after failed backup restore',
				self::log_context( outcome_code: 'lock_retained', branch_reason: 'core_wordpress_uncertain' ),
				array(
					'outcome'       => 'lock_retained',
					'branch_reason' => 'core_wordpress_uncertain',
				),
				array(),
			),
		);
		foreach ( array( 'invalid_request', 'wordpress_refused', 'wordpress_failed', 'wordpress_uncertain', 'operation_mismatch' ) as $outcome ) {
			$cases[ 'core execution ' . $outcome ] = array(
				'prospective release connect update failed',
				array( 'outcome_code' => $outcome ),
				array( 'outcome' => $outcome ),
				array(),
			);
		}

		return $cases;
	}

	/**
	 * @param array<string, mixed>  $context
	 * @param array<string, string> $expected_fields
	 * @param list<string>          $forbidden_substrings
	 */
	#[DataProvider( 'safe_log_operation_trace_cases' )]
	public function test_safe_log_projects_closed_operation_fields_and_drops_unsafe_values(
		string $message,
		array $context,
		array $expected_fields,
		array $forbidden_substrings
	): void {
		$projected = $this->project_log_entry( '[ran-booster] ' . $message . ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) );
		self::assertIsArray( $projected );
		foreach ( $expected_fields as $key => $expected ) {
			self::assertSame( $expected, $projected[ $key ] ?? null, $key );
		}
		$encoded = wp_json_encode( $projected );
		self::assertIsString( $encoded );
		self::assert_none_contained( $encoded, $forbidden_substrings );
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string}> */
	public static function plain_text_summary_storage_cases(): array {
		$storage_case = static function ( string $state, mixed $location_kind, string $expected, ?string $configuration_source = null ): array {
			$data = array(
				'state'         => $state,
				'location_kind' => $location_kind,
			);
			if ( null !== $configuration_source ) {
				$data['configuration_source'] = $configuration_source;
			}
			return array( $data, $expected );
		};

		return array(
			'source and custom_dir'     => $storage_case( 'healthy', 'custom_dir', 'Storage: healthy (source=constant, location=custom_dir)', 'constant' ),
			'source and auto_default'   => $storage_case( 'configured', 'auto_default', 'Storage: configured (source=none, location=auto_default)', 'none' ),
			'source absent valid kind'  => $storage_case( 'not_configured', 'unconfigured', 'Storage: not_configured (location=unconfigured)' ),
			'path-bearing kind omitted' => $storage_case( 'healthy', '/srv/private-canary/.ran-booster/secrets', 'Storage: healthy (source=constant)', 'constant' ),
			'unknown enum omitted'      => $storage_case( 'healthy', 'custom_outside_wp_content', 'Storage: healthy' ),
			'non-string kind omitted'   => $storage_case( 'healthy', array( '/srv/private-canary' ), 'Storage: healthy (source=none)', 'none' ),
		);
	}

	/** @param array<string, mixed> $storage_data */
	#[DataProvider( 'plain_text_summary_storage_cases' )]
	public function test_plain_text_summary_includes_closed_location_kind_and_fails_closed_on_untrusted_values(
		array $storage_data,
		string $expected_line
	): void {
		$json    = wp_json_encode(
			array(
				'sections' => array(
					'storage' => array(
						'state' => 'Included',
						'data'  => $storage_data,
					),
				),
			)
		);
		$summary = SupportReport::plain_text_summary( (string) $json );
		self::assertStringContainsString( $expected_line . "\n", $summary );
		self::assert_none_contained( $summary, array( 'private-canary', '/srv/' ) );
	}

	public function test_installation_configuration_exports_effective_advisories_default(): void {
		$decoded = $this->generate_report( themes: $this->theme_repository(), storage: array( 'state' => 'healthy' ) )['data'];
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
			$rows[] = self::activity_row( (string) ( $index + 1 ), operation: 'release.check', status: 'failed', reason: $code );
		}
		self::assertSame( $codes, array_column( $this->activity_report( $rows, $this->theme_repository() )['records'], 'reason' ) );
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

	/** @return array<string, mixed> */
	private static function decode_report( string $text ): array {
		return json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
	}

	/** @param list<string> $needles */
	private static function assert_none_contained( string $haystack, array $needles ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack );
		}
	}

	/** @return array{status:string,code:string,message:string,remediation:string} */
	private static function diagnostic_row(
		string $code,
		string $status = 'pass',
		string $message = 'ignored',
		string $remediation = 'ignored'
	): array {
		return array(
			'status'      => $status,
			'code'        => $code,
			'message'     => $message,
			'remediation' => $remediation,
		);
	}

	/** @return array{package:string,repository:string,branch:string,provider:string,deployment_policy:string,source:string} */
	private static function package_row(
		string $package,
		string $repository = 'owner/repository',
		string $provider = 'gh',
		string $policy = 'manual',
		string $source = 'branch',
		string $branch = 'main'
	): array {
		return array(
			'package'           => $package,
			'repository'        => $repository,
			'branch'            => $branch,
			'provider'          => $provider,
			'deployment_policy' => $policy,
			'source'            => $source,
		);
	}

	/** @return array<string, int|string> */
	private static function log_context(
		?string $event = null,
		?string $operation = null,
		?string $step = null,
		?string $outcome_code = null,
		?string $package_slug = null,
		?string $provider = null,
		?string $reason = null,
		?string $transition = null,
		?string $branch_reason = null,
		?int $attempt_id = null,
		?string $correlation_id = null,
		int|string|null $http_status = null,
		?string $source_code = null,
		?string $exception_code = null
	): array {
		return array_filter(
			array(
				'attempt_id'     => $attempt_id,
				'correlation_id' => $correlation_id,
				'event'          => $event,
				'operation'      => $operation,
				'step'           => $step,
				'outcome_code'   => $outcome_code,
				'reason'         => $reason,
				'transition'     => $transition,
				'branch_reason'  => $branch_reason,
				'http_status'    => $http_status,
				'source_code'    => $source_code,
				'exception_code' => $exception_code,
				'package_slug'   => $package_slug,
				'provider'       => $provider,
			),
			static fn ( mixed $value ): bool => null !== $value
		);
	}

	/** @param array<string, mixed> $extra */
	private static function activity_row(
		string $id,
		string $operation = 'update',
		string $status = 'succeeded',
		string $subject_type = 'plugin',
		string $subject_identity = 'demo/demo.php',
		string $provider = 'gh',
		?string $reason = null,
		?string $stage = null,
		?string $facts = null,
		?string $provenance = null,
		?string $correlation = null,
		array $extra = array()
	): object {
		$row = array(
			'id'               => $id,
			'subject_type'     => $subject_type,
			'subject_identity' => $subject_identity,
			'provider'         => $provider,
			'operation'        => $operation,
			'status'           => $status,
		) + $extra;
		foreach ( array(
			'reason'      => $reason,
			'stage'       => $stage,
			'facts'       => $facts,
			'provenance'  => $provenance,
			'correlation' => $correlation,
		) as $key => $value ) {
			if ( null !== $value ) {
				$row[ $key ] = $value;
			}
		}

		return (object) $row;
	}

	/**
	 * @param array<string, mixed> $storage
	 * @param array{state?:string,local?:list<array{status:string,code:string,message:string,remediation:string}>,providers?:array<string,list<array{status:string,code:string,message:string,remediation:string}>>,provider_states?:array<string,string>,omitted?:int} $fresh_diagnostics
	 * @return array{text: string, filename: string, data: array<string, mixed>}
	 */
	private function generate_report(
		?InstallationFacts $facts = null,
		?DiagnosticRunFixture $runs = null,
		?ActivityStore $activity = null,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?TemporaryDebugCapture $capture = null,
		?\Closure $clock = null,
		?DeploymentAttemptRepository $deployment_attempts = null,
		array $storage = array(),
		array $fresh_diagnostics = array()
	): array {
		$report   = new SupportReport(
			$facts ?? new InstallationFacts( new ProviderRegistry() ),
			$runs,
			$activity,
			$plugins,
			$themes,
			$capture,
			$clock,
			$deployment_attempts
		);
		$captured = $report->generate( $storage, $fresh_diagnostics );

		return array(
			'text'     => $captured['text'],
			'filename' => $captured['filename'],
			'data'     => self::decode_report( $captured['text'] ),
		);
	}

	/** @param list<object> $rows */
	private function activity_store( array $rows, ?ActivityConnection $connection = null ): ActivityStore {
		$connection                            ??= new ActivityConnection();
		$connection->read_results                = array( $rows );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		return new ActivityStore( $connection );
	}

	/**
	 * @param list<object> $rows
	 * @return array{text: string, data: array<string, mixed>, records: list<array<string, mixed>>}
	 */
	private function activity_report( array $rows, ?ThemeRepository $themes = null ): array {
		$report = $this->generate_report( activity: $this->activity_store( $rows ), themes: $themes );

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
			$entries = $this->generate_report(
				themes: $this->theme_repository(),
				capture: $capture,
				clock: static fn (): float => 1700000000.0
			)['data']['sections']['logging']['data']['entries'];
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

		return new TemporaryDebugCapture(
			$this->log_directory . '/secrets.json',
			static fn (): int => strtotime( '2026-07-23T12:00:00Z' )
		);
	}

	private function empty_temp_dir(): string {
		$this->start_debug_capture()->delete();
		BoosterLogger::configure_capture( null );
		self::assertIsString( $this->log_directory );

		return $this->log_directory;
	}

	private function environment( ?object $wpdb = null ): void {
		unset( $GLOBALS['ran_booster_support_header_failure'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Selected runtime version fixture for the environment boundary.
		$GLOBALS['wp_version']                  = '7.0.1';
		$GLOBALS['ran_booster_support_version'] = '1.0.0-beta.41';
		$_SERVER['SERVER_SOFTWARE']             = 'Apache/2.4.66 private-host-canary';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Runtime-fact boundary fixture, never an actual WordPress connection.
		$GLOBALS['wpdb'] = $wpdb ?? new class() {
			public function db_version(): string {
				return '8.4.6';
			}
		};
	}

	/**
	 * @param list<array{status:string,code:string,message:string,remediation:string}>|null $results
	 * @return array{completed_at:float,implementation:string,credential_selected:bool,repository_selected:bool,partial:bool,partial_reason:?string,results:list<array{status:string,code:string,message:string,remediation:string}>}
	 */
	private function diagnostic_run( ?array $results = null ): array {
		return array(
			'completed_at'        => 1000.0,
			'implementation'      => str_repeat( 'a', 64 ),
			'credential_selected' => true,
			'repository_selected' => true,
			'partial'             => true,
			'partial_reason'      => 'provider_unavailable',
			'results'             => $results ?? array(
				self::diagnostic_row( 'gh.repository.denied', 'fail', 'private-diagnostic-prose-canary', 'private-remediation-canary' ),
			),
		);
	}

	/** @param list<array<string, mixed>> $records */
	private function plugin_repository( array $records, bool $truncated = false ): PluginRepository {
		return new class( $records, $truncated ) extends PluginRepository {
			/** @param list<array<string, mixed>> $records */
			public function __construct(
				private readonly array $records,
				private readonly bool $truncated
			) {
			}

			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => $this->truncated,
					'records'   => array_slice( $this->records, 0, $limit ),
				);
			}
		};
	}

	/** @param list<array<string, mixed>> $records */
	private function theme_repository( array $records = array() ): ThemeRepository {
		return new class( $records ) extends ThemeRepository {
			/** @param list<array<string, mixed>> $records */
			public function __construct( private readonly array $records ) {}

			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array_slice( $this->records, 0, $limit ),
				);
			}
		};
	}
}
