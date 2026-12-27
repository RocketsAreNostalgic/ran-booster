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
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RAN\WordPress\CoreSelfUpdateNativeTarget;
use RAN\WordPress\CoreSelfUpdatePolicy;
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
	#[After]
	public function reset_state(): void {
		BoosterLogger::configure_capture( null );
		unset(
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_support_header_failure']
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
		$row      = array(
			'status'      => 'pass',
			'code'        => 'gh.repository.reachable',
			'message'     => $canaries[0],
			'remediation' => $canaries[1],
		) + $listing;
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

		foreach ( array( 'download_digest_mismatch', 'download_size_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) as $code ) {
			$core['updater_code'] = $code;
			self::assertSame( $code, self::core_update_lines( $core )['updater_code'] );
		}
		$core['updater_code'] = 'private_failure_details';
		self::assertSame( 'Unknown', self::core_update_lines( $core )['updater_code'] );

		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			$core['last_check_outcome'] = $outcome;
			self::assertSame( $outcome, self::core_update_lines( $core )['last_check_outcome'] );
		}

		$core['last_check_outcome']    = 'private_outcome';
		$core['last_check_code']       = '/private/path';
		$core['last_successful_check'] = 0;
		$core['check_cooldown_until']  = 253402300800;
		$rejected_inputs               = array(
			$core,
			array(),
			array(
				'last_successful_check' => null,
				'check_cooldown_until'  => null,
				'last_check_outcome'    => null,
				'last_check_code'       => null,
			),
			array(
				'last_successful_check' => '1700000000',
				'check_cooldown_until'  => '1700000300',
				'last_check_outcome'    => null,
				'last_check_code'       => 'private_token_canary',
			),
		);
		foreach ( $rejected_inputs as $input ) {
			$projection = self::core_update_lines( $input );
			foreach ( array( 'last_check_outcome', 'last_check_code', 'last_successful_check', 'check_cooldown_until' ) as $key ) {
				self::assertSame( 'Unknown', $projection[ $key ] );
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
				(object) array(
					'id'               => '17',
					'correlation'      => str_repeat( 'a', 32 ),
					'started_at'       => '2026-10-31 00:01:00',
					'completed_at'     => '2026-10-31 00:01:10',
					'provider'         => 'privateprovider',
					'subject_identity' => 'private-package-canary',
					'subject_type'     => 'plugin',
					'operation'        => 'diagnostics.run',
					'status'           => 'failed',
					'reason'           => 'diagnostics.partial',
					'message'          => 'private-prose-canary',
					'actor'            => 'private-actor-canary',
					'facts'            => '{"source_code":"abuse_detected"}',
				),
			),
			$connection
		);
		$plugins    = $this->plugin_repository(
			array(
				array(
					'package'           => 'private-package-canary',
					'repository'        => 'private-owner/private-repository-canary',
					'branch'            => 'private-ref-canary',
					'provider'          => 'privateprovider',
					'deployment_policy' => 'automatic',
					'source'            => 'release_asset',
				),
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
			self::assertArrayHasKey( 'state', $data['sections'][ $section ] );
			self::assertSame( $data['capture_started_at'], $data['sections'][ $section ]['observed_at'] );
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
		$this->environment();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fail a local fact read with a private exception canary.
		$GLOBALS['wpdb'] = new class() {
			public function db_version(): never {
				throw new \RuntimeException( '/private/database-canary; Authorization: private-token-canary' );
			}
		};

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
		$this->environment();
		$time = 1000.0;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The bounded read advances a logical clock without sleeping.
		$GLOBALS['wpdb'] = new class( $time ) {
			public function __construct( public float &$time ) {}
			public function db_version(): string {
				$this->time += 10.0;
				return '8.4.6';
			}
		};

		$GLOBALS['ran_booster_support_header_reads'] = array();
		$data                                        = $this->generate_report( clock: static fn (): float => $GLOBALS['wpdb']->time )['data'];
		self::assertSame( 'Included', $data['sections']['environment']['state'] );
		foreach ( array( 'installation', 'storage', 'managed_packages', 'diagnostics', 'activity', 'logging' ) as $section ) {
			self::assertSame( 'Not included', $data['sections'][ $section ]['state'] );
			self::assertSame( 'collection_budget_exhausted', $data['sections'][ $section ]['data']['reason'] );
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
			static fn ( string $code ): array => array(
				'status'      => 'fail',
				'code'        => $code,
				'message'     => 'private message canary',
				'remediation' => '/private/repair-canary',
			),
			$codes
		);
		$safe  = SupportReport::safe_diagnostic_results( $rows );
		self::assertSame( 'local.runtime.ready', $safe[0]['code'] );
		self::assertSame( 'gh.repository.denied', $safe[1]['code'] );
		foreach ( array_slice( $safe, 2 ) as $row ) {
			self::assertSame( 'provider.check', $row['code'] );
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
		$hostile_row   = static fn ( string $status, string $code ): array => array(
			'status'      => $status,
			'code'        => $code,
			'message'     => 'Worker failed at /var/www/private/wp-cron.php for https://user:pass@private.example/wp-cron.php (Authorization: Bearer ghp_secretcanary1234567890)',
			'remediation' => 'Email admin@private.example after checking /srv/private-site/wp-config.php',
		);

		$safe = SupportReport::safe_diagnostic_results( array_map( static fn ( array $entry ): array => $hostile_row( $entry[0], $entry[1] ), $allowed_cases ) );
		self::assertCount( 8, $safe );
		foreach ( $allowed_cases as $index => [$status, $code, $message, $remediation] ) {
			self::assertSame( compact( 'status', 'code', 'message', 'remediation' ), $safe[ $index ] );
		}

		$unallowlisted_codes  = array(
			'local.deployment_worker.unknown_code',
			'local.deployment_worker.loopback_failed.extra',
			'local.deployment_worker./var/www/wp-cron.php',
			'local.deployment_worker.https://private.example/wp-cron.php',
			'local.deployment_worker.ghp_secretcanary1234567890',
			"local.deployment_worker.cron_backlog\0private",
		);
		$unallowlisted_rows   = array_map( static fn ( string $code ): array => $hostile_row( 'warning', $code ), $unallowlisted_codes );
		$unallowlisted_rows[] = $hostile_row( 'invalid_status_canary', 'local.deployment_worker.wakeup_overdue' );

		$safe_unallowlisted = SupportReport::safe_diagnostic_results( $unallowlisted_rows );
		self::assertCount( count( $unallowlisted_rows ), $safe_unallowlisted );
		$expected_omitted = array(
			'status'      => 'warning',
			'code'        => 'provider.check',
			'message'     => 'Provider result details omitted by the sharing policy.',
			'remediation' => 'Review the immediate diagnostic results locally.',
		);
		foreach ( array_slice( $safe_unallowlisted, 0, count( $unallowlisted_codes ) ) as $row ) {
			self::assertSame( $expected_omitted, $row );
		}
		self::assertSame(
			array(
				'status'      => 'Unknown',
				'code'        => 'local.deployment_worker.wakeup_overdue',
				'message'     => 'deployment worker: wakeup overdue',
				'remediation' => 'Review the immediate diagnostic results locally.',
			),
			$safe_unallowlisted[ count( $unallowlisted_codes ) ]
		);

		$runs = new DiagnosticRunFixture( new DiagnosticRunMemory() );
		self::assertTrue(
			$runs->save(
				'gh',
				$this->diagnostic_run(
					array(
						$hostile_row( 'warning', 'local.deployment_worker.cron_backlog' ),
						$hostile_row( 'warning', 'local.deployment_worker.private_unlisted_canary' ),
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
					$hostile_row( 'warning', 'local.deployment_worker.loopback_failed' ),
					$hostile_row( 'warning', 'local.deployment_worker.cron_disabled' ),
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

		$serialized_outputs = implode(
			' ',
			array(
				$report['text'],
				(string) wp_json_encode( $safe, JSON_UNESCAPED_SLASHES ),
				(string) wp_json_encode( $safe_unallowlisted, JSON_UNESCAPED_SLASHES ),
			)
		);
		self::assert_none_contained(
			$serialized_outputs,
			array( '/var/www/', '/srv/private-site/', 'https://', 'private.example', 'Authorization', 'Bearer', 'ghp_secretcanary', 'admin@', 'canary', 'unknown_code' )
		);
	}

	public function test_support_report_projects_active_queue_depth_and_cron_spawn_failure_logs_without_leaks(): void {
		$this->environment();
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

		$attempt_db       = new AttemptRepositoryDatabase();
		$row              = static fn ( int $id, string $state ): array => array(
			'id'                      => $id,
			'correlation_id'          => str_pad( dechex( $id ), 32, 'a', STR_PAD_LEFT ),
			'source'                  => 'webhook',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'private-queued-slug-canary-' . $id,
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_private_' . $id,
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => 'delivery-' . $id,
			'delivery_digest'         => str_repeat( 'c', 64 ),
			'state'                   => $state,
			'mutation_started_at'     => 'running' === $state ? '2026-10-31 00:00:00' : null,
			'outcome_code'            => null,
			'request_json'            => '{"repository":"private-org/secret-repo","credential_id":null,"private":true,"configured_branch":"main","package_slug":"private-queued-slug-canary","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-10-31 00:00:00',
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$attempt_db->rows = array(
			1 => $row( 1, 'queued' ),
			2 => $row( 2, 'queued' ),
			3 => $row( 3, 'queued' ),
			4 => $row( 4, 'running' ),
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
					array(
						'status'      => 'warning',
						'code'        => 'local.deployment_worker.wakeup_overdue',
						'message'     => 'private-worker-message-canary',
						'remediation' => 'private-remediation-canary',
					),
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

	public function test_updater_codes_the_updaters_really_emit_are_not_reported_as_unknown(): void {
		foreach ( array( 'github_updater_installed_header_missing', 'acquisition_failed', 'outcome_uncertain' ) as $code ) {
			self::assertSame( $code, self::core_update_lines( array( 'updater_code' => $code ) )['updater_code'] );
		}
		self::assertSame( 'Unknown', self::core_update_lines( array( 'updater_code' => 'github_updater_/etc/passwd' ) )['updater_code'] );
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
		$reasons = array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer', 'not_modified', 'search_exhausted' );
		$rows    = array();
		foreach ( $reasons as $index => $reason ) {
			self::assertSame( $reason, self::core_update_lines( array( 'last_check_code' => $reason ) )['last_check_code'] );
			$rows[] = (object) array(
				'id'               => (string) ( $index + 1 ),
				'subject_type'     => 'plugin',
				'subject_identity' => 'demo/demo.php',
				'provider'         => 'gh',
				'operation'        => 'release.check',
				'status'           => 'failed',
				'reason'           => $reason,
			);
		}
		$records = $this->activity_report( $rows, $this->theme_repository() )['records'];
		self::assertSame( $reasons, array_column( $records, 'reason' ) );
	}

	public function test_all_release_failure_codes_project_in_core_update_lines_activity_and_messages(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/ReleaseFailure.php';
		$codes = ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure::class ) )->getConstant( 'CODES' );
		self::assertIsArray( $codes );
		self::assertCount( 16, $codes );

		$this->environment();
		$rows = array();
		foreach ( $codes as $index => $code ) {
			self::assertIsString( $code );
			self::assertSame( $code, self::core_update_lines( array( 'last_check_code' => $code ) )['last_check_code'], 'last_check_code must not project as Unknown: ' . $code );
			self::assertNotSame( 'Check could not complete.', DeploymentOutcomeMessage::for_activity( 'failed', $code ), 'Activity message must not fall back for: ' . $code );
			$rows[] = (object) array(
				'id'               => (string) ( $index + 1 ),
				'subject_type'     => 'plugin',
				'subject_identity' => 'demo/demo.php',
				'provider'         => 'gh',
				'operation'        => 'release.check',
				'status'           => 'failed',
				'reason'           => $code,
			);
		}
		$records = $this->activity_report( $rows, $this->theme_repository() )['records'];
		self::assertSame( $codes, array_column( $records, 'reason' ) );
	}

	public function test_allowlisted_failure_logs_project_screened_context_and_redact_unsafe_values(): void {
		$this->environment();
		$this->with_debug_capture(
			function ( TemporaryDebugCapture $capture ): void {
				$prefix = static fn (
					string $message,
					?string $reason = null,
					int|string|null $http_status = null,
					?string $source_code = null,
					?string $step = null,
					?int $attempt_id = null,
					?string $exception_code = null,
					?string $outcome_code = null
				): array => array(
					$message,
					array_filter(
						array(
							'attempt_id'     => $attempt_id,
							'outcome_code'   => $outcome_code,
							'reason'         => $reason,
							'http_status'    => $http_status,
							'source_code'    => $source_code,
							'step'           => $step,
							'exception_code' => $exception_code,
						),
						static fn ( mixed $value ): bool => null !== $value
					),
				);

				$prefixes     = array(
					array(
						'branch provider archive request failed',
						array(
							'attempt_id'        => 19,
							'correlation_id'    => str_repeat( 'b', 32 ),
							'reason'            => 'rate_limited',
							'http_status'       => 429,
							'source_code'       => 'release_updater.rate_limited',
							'step'              => 'prepare_archive',
							'exception_code'    => '429',
							'exception_class'   => 'RuntimeException',
							'exception_message' => 'raw-exception-canary',
							'token'             => 'ghp_secretcanary123456',
						),
					),
					$prefix( 'branch head verification failed', reason: 'ref_not_found', http_status: '404', step: 'verify_current_head' ),
					$prefix( 'branch archive redirect refused', http_status: '302', step: 'prepare_archive' ),
					$prefix( 'deployment execution threw', attempt_id: 21, step: 'execute_running', exception_code: '500' ),
					$prefix( 'deployment attempt left running', attempt_id: 21, exception_code: '503' ),
					$prefix( 'prospective release install failed', outcome_code: 'install_failed', step: 'prospective_release_install', exception_code: '7' ),
					$prefix( 'release read failed', reason: 'http_5xx', http_status: 502, source_code: 'wp_http.http_request_failed' ),
					$prefix( 'provider diagnostic operation failed', step: 'support_report_provider_diagnostics', exception_code: '42' ),
					$prefix( 'local diagnostic operation failed', step: 'support_report_local_diagnostics', exception_code: '13' ),
					$prefix( 'credential validation failed', reason: 'permission_denied', http_status: 403, source_code: 'github.sso_required' ),
					$prefix( 'provider registration credential store factory failed', step: 'provider_credential_store_factory' ),
					$prefix( 'provider registration delivery evidence factory failed', step: 'provider_delivery_evidence_factory' ),
					$prefix( 'provider registration provider factory failed', step: 'provider_factory' ),
					$prefix( 'provider registration diagnostics unavailable', step: 'provider_diagnostics' ),
					$prefix( 'provider registration credential policy unavailable', step: 'provider_credential_policy' ),
					$prefix( 'provider registration webhook policy unavailable', step: 'provider_webhook_policy' ),
					$prefix( 'provider registration metadata unavailable', step: 'provider_metadata' ),
					$prefix( 'Repository provider registration failed.', step: 'provider_registration' ),
				);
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
				foreach ( $prefixes as [$message, $context] ) {
					self::assertTrue( $capture->append( '[ran-booster] ' . $message . ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) ) );
				}
				foreach ( $unsafe_cases as [$reason, $http_status, $source_code, $step] ) {
					$payload = compact( 'reason', 'http_status', 'source_code', 'step' );
					self::assertTrue( $capture->append( '[ran-booster] release read failed ' . wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ) ) );
				}
				self::assertSame( 'acme_private_client_slug', ProviderFailure::normalize_source_code( 'acme_private_client_slug' ) );
				self::assertSame( 'wp_http.acme_private_client_slug', ProviderFailure::normalize_source_code( 'wp_http.acme_private_client_slug' ) );

				$report  = $this->generate_report( themes: $this->theme_repository(), capture: $capture, clock: static fn (): float => 1700000000.0 );
				$logging = $report['data']['sections']['logging'];
				self::assertSame( 'Included', $logging['state'] );
				self::assertSame( 0, $logging['data']['omitted_by_sharing_policy'] );
				self::assertCount( count( $prefixes ) + count( $unsafe_cases ), $logging['data']['entries'] );

				$first = $logging['data']['entries'][0];
				self::assertSame( 'branch provider archive request failed', $first['message'] );
				self::assertSame( '19', $first['attempt'] );
				self::assertSame( str_repeat( 'b', 32 ), $first['correlation'] );
				self::assertSame( '429', $first['cause'] );
				self::assertSame( 'rate_limited', $first['reason'] );
				self::assertSame( '429', $first['http_status'] );
				self::assertSame( 'release_updater.rate_limited', $first['source_code'] );
				self::assertSame( 'prepare_archive', $first['step'] );
				self::assertArrayNotHasKey( 'exception_class', $first );
				self::assertArrayNotHasKey( 'token', $first );

				self::assertSame( 'wp_http.http_request_failed', $logging['data']['entries'][6]['source_code'] ?? null );
				self::assertSame( 'github.sso_required', $logging['data']['entries'][9]['source_code'] ?? null );

				foreach ( array_slice( $logging['data']['entries'], count( $prefixes ) ) as $entry ) {
					self::assertSame( array( 'timestamp', 'message', 'attempt', 'correlation', 'outcome', 'cause' ), array_keys( $entry ) );
				}
				self::assert_none_contained(
					$report['text'],
					array( 'canary', 'RuntimeException', 'secret_orchid', 'token_expired', 'acme_private_client_slug', '/var/www/', '/etc/passwd', 'private.example', 'ghp_', 'Authorization', 'Raw Exception', str_repeat( 'a', 65 ) )
				);
			}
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
		foreach ( array( '[ran-booster] private-prose-canary', '[ran-booster] attempt finished suffix-canary', '[ran-booster] attempt finished {"attempt_id":"private-canary"', "[ran-booster] attempt finished\xff", '[ran-booster] attempt finished {"nested":{"a":{"b":{"c":1}}}}', str_repeat( 'x', 4097 ) ) as $unrecognized ) {
			self::assertNull( $this->project_log_entry( $unrecognized ) );
		}
	}

	public function test_report_distinguishes_attention_and_review_activity_stages(): void {
		$this->environment();
		$rows = array();
		foreach ( array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'private-stage-canary' ) as $index => $stage ) {
			$rows[] = (object) array(
				'id'     => (string) ( $index + 1 ),
				'status' => 'incomplete',
				'stage'  => $stage,
			);
		}
		$report = $this->activity_report( $rows );
		self::assertArrayNotHasKey( 'github_selection', $report['data']['sections']['installation']['data'] );
		self::assertSame( array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'Unknown' ), array_column( $report['records'], 'stage' ) );
		self::assertSame( array( 'incomplete', 'incomplete', 'incomplete' ), array_column( $report['records'], 'status' ) );
		self::assertStringNotContainsString( 'canary', $report['text'] );
	}

	public function test_real_capture_reports_safe_entries_omissions_expiry_and_never_starts_itself(): void {
		$this->environment();
		$this->with_temp_dir(
			'ran-support-report-',
			static function ( string $directory ): void {
				$now     = 1000;
				$capture = new TemporaryDebugCapture(
					$directory . '/credentials.php',
					static function () use ( &$now ): int {
						return $now;
					}
				);
				$report  = new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $capture, clock: static fn (): float => 1100.0 );

				self::assertSame( 'Not captured', self::decode_report( $report->generate( array() )['text'] )['sections']['logging']['state'] );
				self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
				self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php.lock' );
				$capture->start();
				self::assertSame( 0, self::decode_report( $report->generate( array() )['text'] )['sections']['logging']['data']['entries_observed'] );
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
				self::assertSame( 'Not captured', self::decode_report( $report->generate( array() )['text'] )['sections']['logging']['state'] );
				self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
				self::assertSame( '17', self::decode_report( $captured['text'] )['sections']['logging']['data']['entries'][0]['attempt'] );
			}
		);
	}

	public function test_package_detail_limit_is_shared_and_reports_omitted_type(): void {
		$this->environment();
		$plugins = $this->plugin_repository(
			array_fill(
				0,
				105,
				array(
					'package'           => 'package',
					'repository'        => 'owner/repository',
					'branch'            => 'main',
					'provider'          => 'gh',
					'deployment_policy' => 'disabled',
					'source'            => 'branch',
				)
			),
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
		self::assertSame( 'Component 32', $data['data']['components'][31]['name'] );
		self::assertSame( 'Yes', $data['data']['components'][31]['active'] );
		self::assertSame( 'Admitted', $data['data']['components'][31]['admission'] );
		self::assertSame( 'Unknown', $data['data']['components'][31]['version'] );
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
				static fn ( string $type ): object => (object) array(
					'id'               => '2',
					'subject_type'     => $type,
					'subject_identity' => 'private-subject-canary',
					'provider'         => 'gh',
					'operation'        => 'update',
				),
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
					(object) array(
						'id'           => '3',
						'subject_type' => 'repository',
						'operation'    => 'webhook.push',
						'reason'       => 'webhook.unmatched.branch_mismatch',
					),
					(object) array(
						'id'           => '31',
						'subject_type' => 'plugin',
						'operation'    => 'webhook.push',
						'status'       => 'skipped',
						'reason'       => 'webhook.skipped.needs_attention',
					),
				),
				array_map(
					static fn ( string $reason ): object => (object) array(
						'id'               => '4',
						'subject_type'     => 'provider',
						'subject_identity' => 'gh',
						'operation'        => 'webhook.delivery',
						'status'           => 'rejected',
						'reason'           => $reason,
					),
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

	public function test_a_blueprint_export_site_row_is_labelled_without_its_facts(): void {
		$this->environment();
		$report = $this->activity_report(
			array(
				(object) array(
					'id'               => '5',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'provider'         => '',
					'operation'        => 'blueprint.export',
					'status'           => 'succeeded',
					'reason'           => 'blueprint.exported',
					'facts'            => '{"credential_count":0,"exported_plugins":"Private Plugin Name","plugin_count":2,"theme_count":1}',
				),
			)
		);
		$record = $report['records'][0];
		self::assertSame( array( 'Site', 'None', 'blueprint.export', 'succeeded', 'blueprint.exported' ), array( $record['subject'], $record['provider'], $record['operation'], $record['status'], $record['reason'] ) );
		self::assertArrayNotHasKey( 'facts', $record );
		self::assertStringNotContainsString( 'Private Plugin Name', $report['text'] );
	}

	public function test_addon_report_site_rows_project_only_closed_reasons_without_facts(): void {
		$this->environment();
		$report  = $this->activity_report(
			array(
				(object) array(
					'id'               => '6',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'provider'         => '',
					'operation'        => 'addon.report',
					'status'           => 'failed',
					'reason'           => 'addon.source_read_failed',
					'facts'            => '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}',
				),
				(object) array(
					'id'               => '7',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'provider'         => '',
					'operation'        => 'addon.report',
					'status'           => 'failed',
					'reason'           => 'unlisted_free_text',
					'facts'            => '{}',
				),
			)
		);
		$records = $report['records'];
		self::assertSame( array( 'Site', 'None', 'addon.report', 'failed', 'addon.source_read_failed' ), array( $records[0]['subject'], $records[0]['provider'], $records[0]['operation'], $records[0]['status'], $records[0]['reason'] ) );
		self::assertSame( array( 'Site', 'None', 'addon.report', 'failed', 'Unknown' ), array( $records[1]['subject'], $records[1]['provider'], $records[1]['operation'], $records[1]['status'], $records[1]['reason'] ) );
		self::assertArrayNotHasKey( 'facts', $records[0] );
		self::assertStringNotContainsString( 'unlisted_free_text', $report['text'] );
	}

	public function test_live_webhook_operations_and_closed_core_activity_reasons_are_projected(): void {
		$this->environment();
		$live_webhook_ops   = array( 'webhook.upsert', 'webhook.check', 'webhook.remove', 'webhook.ping' );
		$retired_ops        = array( 'webhook.install', 'webhook.update', 'webhook.delete', 'webhook.reconcile' );
		$credential_reasons = array( 'credential.valid', 'credential.invalid', 'credential.unavailable', 'credential.rate_limited', 'credential.invalid_response', 'credential.validation_failed' );
		$branch_reasons     = array( 'verified', 'subdirectory_unavailable', 'subdirectory_unverified', 'unable_to_check', 'provider_unavailable', 'ref_not_found', 'redirect_blocked', 'credential_rejected', 'credential_expired', 'credential_store_unavailable', 'permission_denied', 'repository_not_found_or_no_access', 'repository_identity_changed', 'rate_limited', 'provider_unreachable' );
		$release_reasons    = array( 'update_available', 'newer_release_observed', 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible', 'policy_disabled', 'policy_forced_off', 'discovery_not_admitted', 'unexpected_failure', 'runtime_busy', 'runtime_identity_invalid', 'filesystem_unavailable', 'offer_token_unavailable', 'release_list_failed', 'candidate_invalid', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed', 'repository_identity_changed', 'rate_limited' );
		$lifecycle_rows     = array(
			array( 'package.update', 'release_updated' ),
			array( 'package.switch', 'release_enabled' ),
			array( 'package.switch_to_branch', 'branch_restored' ),
			array( 'package.switch_to_branch', 'branch_switch_refused' ),
			array( 'package.switch_to_branch', 'branch_switch_failed' ),
			array( 'package.unlink', 'package_unlinked' ),
			array( 'package.unlink', 'package_unlink_failed' ),
			array( 'package.unlink', 'package_recovery_failed' ),
			array( 'package.delete', 'package_deleted' ),
			array( 'package.delete', 'working_copy' ),
			array( 'credential.delete', 'credential.deleted' ),
			array( 'storage.provision', 'storage_configured' ),
			array( 'storage.adopt', 'storage_adopted' ),
			array( 'storage.adopt', 'storage_recovery_failed' ),
			array( 'storage.reset', 'storage_reset' ),
		);

		$rows = array();
		$id   = 1;
		$push = static function ( string $subject_type, string $subject_identity, string $provider, string $operation, string $status, string $reason ) use ( &$rows, &$id ): void {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => $subject_type,
				'subject_identity' => $subject_identity,
				'provider'         => $provider,
				'operation'        => $operation,
				'status'           => $status,
				'reason'           => $reason,
			);
		};
		foreach ( array_merge( $live_webhook_ops, $retired_ops ) as $op ) {
			$push( 'repository', 'gh:101', 'gh', $op, 'succeeded', 'webhook.operation_succeeded' );
		}
		foreach ( $credential_reasons as $reason ) {
			$push( 'provider', 'gh', 'gh', 'credential.validate', 'credential.valid' === $reason ? 'succeeded' : 'failed', $reason );
		}
		foreach ( $branch_reasons as $reason ) {
			$push( 'plugin', 'demo/demo.php', 'gh', 'branch.check', 'verified' === $reason ? 'succeeded' : 'failed', $reason );
		}
		foreach ( $release_reasons as $reason ) {
			$push( 'plugin', 'demo/demo.php', 'gh', 'release.check', 'failed', $reason );
		}
		$push( 'plugin', 'demo/demo.php', 'gh', 'branch.check', 'failed', 'private_unbounded_canary_reason' );
		foreach ( $lifecycle_rows as [$op, $reason] ) {
			$is_storage = str_starts_with( $op, 'storage.' );
			$push( $is_storage ? 'site' : 'plugin', $is_storage ? 'site' : 'demo/demo.php', $is_storage ? '' : 'gh', $op, 'succeeded', $reason );
		}

		$report  = $this->activity_report( $rows );
		$records = $report['records'];
		$offset  = 0;
		$slices  = array(
			array( $live_webhook_ops, 'operation' ),
			array( array_fill( 0, count( $retired_ops ), 'Unknown' ), 'operation' ),
			array( $credential_reasons, 'reason' ),
			array( $branch_reasons, 'reason' ),
			array( $release_reasons, 'reason' ),
			array( array( 'Unknown' ), 'reason' ),
		);
		foreach ( $slices as [$expected, $field] ) {
			self::assertSame( $expected, array_column( array_slice( $records, $offset, count( $expected ) ), $field ) );
			$offset += count( $expected );
		}
		$lifecycle_slice = array_slice( $records, $offset, count( $lifecycle_rows ) );
		self::assertSame( array_column( $lifecycle_rows, 0 ), array_column( $lifecycle_slice, 'operation' ) );
		self::assertSame( array_column( $lifecycle_rows, 1 ), array_column( $lifecycle_slice, 'reason' ) );
		self::assertStringNotContainsString( 'private_unbounded_canary_reason', $report['text'] );

		$message_reasons = array( 'authority_changed', 'unsupported_context', 'upgrader_failed', 'stale', 'unsafe_path', 'working_copy', 'shared_plugin_directory', 'active_dependents', 'deactivation_failed', 'files_still_present', 'deletion_failed', 'theme_active', 'theme_has_children', 'theme_parent_in_use', 'package_unlink_failed', 'package_recovery_failed', 'storage_recovery_failed' );
		foreach ( $message_reasons as $reason ) {
			self::assertNotSame( 'Check could not complete.', DeploymentOutcomeMessage::for_activity( 'failed', $reason ), $reason );
			self::assertNotSame( 'Check rejected.', DeploymentOutcomeMessage::for_activity( 'rejected', $reason ), $reason );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_recorded_core_provenance_and_known_updater_code_are_exported_without_discovery(): void {
		$this->environment();
		$this->with_temp_dir(
			'ran-report-provenance-',
			function ( string $directory ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the isolated reviewed provenance marker fixture.
				file_put_contents(
					$directory . '/ran-booster-release.json',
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
			}
		);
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
		$cases = array(
			array( 'package.adopt', 'succeeded', '', 'package_adopted' ),
			array( 'package.adopt', 'skipped', '', 'package_already_managed' ),
			array( 'package.adopt', 'rejected', '', 'package_already_exists' ),
			array( 'package.adopt', 'rejected', '', 'package_folder_mismatch' ),
			array( 'package.adopt', 'rejected', '', 'package_not_found' ),
			array( 'package.adopt', 'failed', '', 'adoption_failed' ),
			array( 'package.adopt', 'incomplete', 'adoption.unconfirmed', '' ),
			array( 'package.install', 'succeeded', '', 'package_installed' ),
			array( 'package.install', 'rejected', '', 'release_invalid' ),
			array( 'package.install', 'rejected', '', 'release_changed' ),
			array( 'package.install', 'failed', '', 'release_unavailable' ),
			array( 'package.install', 'rejected', '', 'release_repository_conflict' ),
			array( 'package.install', 'failed', '', 'operation_in_progress' ),
			array( 'package.install', 'rejected', '', 'install_rejected' ),
			array( 'package.install', 'failed', '', 'install_failed' ),
			array( 'package.install', 'incomplete', 'release_install.unconfirmed', '' ),
			array( 'blueprint.apply', 'failed', '', 'credential_import_failed' ),
			array( 'blueprint.apply', 'rejected', '', 'repository_unverified' ),
			array( 'blueprint.apply', 'failed', '', 'release_install_unavailable' ),
			array( 'blueprint.apply', 'failed', '', 'release_adoption_unavailable' ),
			array( 'blueprint.apply', 'rejected', '', 'unsupported_provider' ),
			array( 'blueprint.apply', 'rejected', '', 'review_changed' ),
			array( 'blueprint.apply', 'rejected', '', 'apply_rejected' ),
			array( 'blueprint.apply', 'failed', '', 'apply_failed' ),
			array( 'blueprint.apply', 'incomplete', 'blueprint.verification_unconfirmed', '' ),
		);
		$rows  = array();
		foreach ( $cases as $index => [$operation, $status, $stage, $reason] ) {
			$rows[] = (object) array(
				'id'               => (string) ( $index + 1 ),
				'correlation'      => str_pad( dechex( $index + 1 ), 32, 'a', STR_PAD_LEFT ),
				'started_at'       => '2026-12-11 14:00:00',
				'completed_at'     => 'incomplete' === $status ? null : '2026-12-11 14:00:01',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'example/example.php',
				'operation'        => $operation,
				'status'           => $status,
				'stage'            => $stage,
				'reason'           => $reason,
				'effect'           => 'none',
			);
		}
		$records = $this->activity_report( $rows, $this->theme_repository() )['records'];
		self::assertCount( count( $cases ), $records );
		foreach ( $cases as $index => [$operation, $status, $stage, $reason] ) {
			self::assertSame( $operation, $records[ $index ]['operation'] );
			self::assertSame( $status, $records[ $index ]['status'] );
			if ( '' !== $stage ) {
				self::assertSame( $stage, $records[ $index ]['stage'] );
			}
			if ( '' !== $reason ) {
				self::assertSame( $reason, $records[ $index ]['reason'] );
			}
		}
	}

	public function test_activity_records_export_closed_branch_cause_and_omit_untrusted_or_absent_values(): void {
		$this->environment();
		$make_row = static function ( string $id, string $operation, string $subject_type, string $provenance, string $status, string $facts, ?string $reason = null, ?string $stage = null ): object {
			$row = array(
				'id'           => $id,
				'operation'    => $operation,
				'subject_type' => $subject_type,
				'provenance'   => $provenance,
				'status'       => $status,
				'facts'        => $facts,
			);
			if ( null !== $reason ) {
				$row['reason'] = $reason;
			}
			if ( null !== $stage ) {
				$row['stage'] = $stage;
			}
			return (object) $row;
		};
		$rows     = array(
			$make_row( '10', 'update', 'plugin', 'core', 'failed', '{"branch_reason":"core_wordpress_failed","deployment_outcome":"upgrader_failed","deployment_state":"failed","detail":"Authorization: Bearer secret-canary"}', reason: 'upgrader_failed' ),
			$make_row( '11', 'update', 'plugin', 'core', 'failed', '{"branch_reason":"cleanup_also_failed","deployment_outcome":"archive_cleanup_failed","deployment_state":"failed","replaced_outcome":"upgrader_failed"}', reason: 'archive_cleanup_failed' ),
			$make_row( '12', 'install', 'theme', 'core', 'incomplete', '{"branch_reason":"adopt_failed","deployment_outcome":"persistence_uncertain","deployment_state":"needs_attention"}', stage: 'deployment.needs_attention' ),
			$make_row( '13', 'update', 'plugin', 'core', 'succeeded', '{"branch_reason":"adopt_failed","deployment_outcome":"deployed","deployment_state":"succeeded"}', reason: 'deployed' ),
			$make_row( '14', 'update', 'plugin', 'provider', 'failed', '{"branch_reason":"core_wordpress_failed","deployment_state":"failed"}', reason: 'upgrader_failed' ),
			$make_row( '15', 'update', 'plugin', 'core', 'failed', '{"branch_reason":"https://user:pass@private.example/canary","replaced_outcome":"free text secret-canary","deployment_state":"failed"}', reason: 'upgrader_failed' ),
		);
		$report   = $this->activity_report( $rows );
		$records  = $report['records'];
		self::assertSame( 'core_wordpress_failed', $records[0]['cause'] ?? null );
		self::assertSame( 'upgrader_failed', $records[1]['cause'] ?? null );
		self::assertSame( 'adopt_failed', $records[2]['cause'] ?? null );
		foreach ( array( 3, 4, 5 ) as $index ) {
			self::assertArrayNotHasKey( 'cause', $records[ $index ] );
		}
		foreach ( $records as $record ) {
			self::assertArrayNotHasKey( 'facts', $record );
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

		$diag_row   = static fn ( string $code ): array => array(
			'status'      => 'pass',
			'code'        => $code,
			'message'     => 'ignored',
			'remediation' => 'ignored',
		);
		$report     = $this->generate_report(
			facts: new InstallationFacts( $registry ),
			themes: $this->theme_repository(),
			clock: static fn (): float => 1100.0,
			fresh_diagnostics: array(
				'state'     => 'completed',
				'local'     => array(),
				'providers' => array(
					'bb' => array( $diag_row( 'bb.repository.reachable' ) ),
					'gl' => array( $diag_row( 'gl.repository.reachable' ) ),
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

		$package_row = static fn ( string $package, string $repository, string $provider, string $deployment_policy, string $source ): array => array(
			'package'           => $package,
			'repository'        => $repository,
			'branch'            => 'main',
			'provider'          => $provider,
			'deployment_policy' => $deployment_policy,
			'source'            => $source,
		);
		$plugins     = $this->plugin_repository(
			array(
				$package_row( 'alpha-plugin/alpha.php', 'private-org/alpha-repo', 'gh', 'manual', 'release_asset' ),
				$package_row( 'beta-plugin/beta.php', 'private-org/beta-repo', 'gl', 'manual', 'branch' ),
				$package_row( 'shared-dir/one.php', 'private-org/shared-one', 'gh', 'disabled', 'branch' ),
				$package_row( 'shared-dir/two.php', 'private-org/shared-two', 'gh', 'disabled', 'branch' ),
				$package_row( 'acme/acme.php', 'private-org/acme-plugin', 'gh', 'manual', 'branch' ),
			)
		);
		$themes      = $this->theme_repository(
			array(
				$package_row( 'gamma-theme', 'private-org/gamma-theme', 'gh', 'manual', 'branch' ),
				$package_row( 'acme', 'private-org/acme-theme', 'gh', 'manual', 'branch' ),
				$package_row( '2024', 'private-org/theme-2024', 'gh', 'manual', 'release_asset' ),
			)
		);
		$act_row     = static function ( string $id, string $corr, string $provider, string $subject_type, string $subject_identity, string $operation, string $status, string $reason, ?string $stage = null ): object {
			$row = array(
				'id'               => $id,
				'correlation'      => str_repeat( $corr, 32 ),
				'provider'         => $provider,
				'subject_type'     => $subject_type,
				'subject_identity' => $subject_identity,
				'operation'        => $operation,
				'status'           => $status,
				'reason'           => $reason,
			);
			if ( null !== $stage ) {
				$row['stage'] = $stage;
			}
			return (object) $row;
		};
		$activity    = $this->activity_store(
			array(
				$act_row( '101', '1', 'gh', 'plugin', 'alpha-plugin/alpha.php', 'package.switch', 'succeeded', 'release_enabled' ),
				$act_row( '102', '2', 'gh', 'plugin', 'alpha-plugin/alpha.php', 'package.install', 'failed', 'installed_but_unmanaged' ),
				$act_row( '103', '3', 'gh', 'theme', 'gamma-theme', 'package.install', 'incomplete', 'installation_cleanup_failed', 'release_install.unconfirmed' ),
				$act_row( '104', '4', 'gl', 'plugin', 'beta-plugin/beta.php', 'package.switch_to_branch', 'succeeded', 'branch_restored' ),
				$act_row( '105', '5', 'gl', 'plugin', 'beta-plugin/beta.php', 'package.switch_to_branch', 'incomplete', '', 'branch_switch.unconfirmed' ),
			)
		);

		$this->with_debug_capture(
			function ( TemporaryDebugCapture $capture ) use ( $registry, $activity, $plugins, $themes ): void {
				BoosterLogger::configure_capture( $capture );
				$lock_token = '1700000000.123456789012345678901234567';

				$trace = static fn (
					string $message,
					array $expected,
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
					?int $http_status = null,
					?string $source_code = null,
					?string $exception_code = null
				): array => array(
					$message,
					array_filter(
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
					),
					$expected,
				);

				$traces = array(
					$trace(
						'Managed release mutation lock acquisition failed.',
						array(
							'step'      => 'return_to_branch_lock_acquire',
							'operation' => 'plugin',
						),
						operation: 'plugin',
						step: 'return_to_branch_lock_acquire',
						exception_code: '17'
					),
					$trace(
						'release adoption refused',
						array(
							'outcome'  => 'lock_unavailable',
							'package'  => 'Package 1',
							'provider' => 'GitHub',
						),
						package_slug: 'alpha-plugin',
						provider: 'gh',
						operation: 'release_adoption',
						step: 'lock_acquire',
						outcome_code: 'lock_unavailable'
					),
					$trace(
						'updater lock owner release',
						array(
							'operation' => 'deployment_attempt_99',
							'event'     => 'released',
						),
						step: 'updater_lock_owner_release',
						operation: 'deployment_attempt_99',
						event: 'released'
					),
					$trace(
						'switch readiness check',
						array(
							'outcome'   => 'missing_update_uri',
							'operation' => 'switch_readiness_check',
						),
						event: 'switch_readiness_check',
						operation: 'switch_readiness_check',
						outcome_code: 'missing_update_uri'
					),
					$trace( 'native release download authorized', array( 'outcome' => 'switch_authorized' ), package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'authorize_native_download', outcome_code: 'switch_authorized' ),
					$trace( 'native release mutation handoff', array( 'outcome' => 'admitted' ), package_slug: 'alpha-plugin', provider: 'gh', operation: 'release_switch', step: 'fence_native_mutation', outcome_code: 'admitted' ),
					$trace(
						'release switch completed',
						array(
							'message' => 'release switch completed',
							'outcome' => 'release_enabled',
							'package' => 'Package 1',
						),
						event: 'release_switch',
						package_slug: 'alpha-plugin',
						provider: 'gh',
						operation: 'release_switch',
						step: 'complete_provider_native_mutation',
						outcome_code: 'release_enabled'
					),
					$trace( 'release switch', array( 'reason' => 'installed' ), event: 'release_switch', outcome_code: 'release_enabled', reason: 'installed' ),
					$trace(
						'branch archive download failed',
						array(
							'operation' => 'return_to_branch',
							'provider'  => 'Provider 1',
						),
						operation: 'return_to_branch',
						provider: 'gl',
						step: 'prepare_archive',
						outcome_code: 'archive_download_failed',
						reason: 'http_5xx',
						http_status: 502,
						source_code: 'wp_http.http_request_failed'
					),
					$trace(
						'attempt finished',
						array(
							'package'       => 'Package 2',
							'transition'    => 'running->failed',
							'branch_reason' => 'core_wordpress_failed',
						),
						attempt_id: 42,
						correlation_id: str_repeat( 'c', 32 ),
						operation: 'update',
						transition: 'running->failed',
						outcome_code: 'upgrader_failed',
						branch_reason: 'core_wordpress_failed',
						package_slug: 'beta-plugin',
						provider: 'gl'
					),
					$trace(
						'prospective release install refused',
						array(
							'event'   => 'archive_header_missing',
							'package' => 'Package 6',
						),
						step: 'prospective_release_admission',
						operation: 'theme',
						outcome_code: 'release_invalid',
						event: 'archive_header_missing',
						package_slug: 'gamma-theme'
					),
					$trace(
						'prospective release install failed',
						array(
							'outcome' => 'installed_but_unmanaged',
							'package' => 'Package 9',
						),
						step: 'prospective_release_install',
						operation: 'plugin',
						outcome_code: 'installed_but_unmanaged',
						event: 'destination_exists',
						package_slug: 'unmanaged-prospective-canary'
					),
					$trace( 'package connect completed', array( 'package' => 'PackageSlug 1' ), package_slug: 'shared-dir', provider: 'gh', operation: 'package_connect', step: 'link_working_copy', outcome_code: 'package_adopted' ),
					$trace(
						'repository branch check completed',
						array(
							'package' => 'PackageSlug 2',
							'outcome' => 'verified',
						),
						event: 'repository_branch_checked',
						operation: 'repository_branch_check',
						outcome_code: 'verified',
						package_slug: 'acme',
						provider: 'gh',
						step: 'package_branch_check'
					),
					$trace( 'release save check completed', array( 'outcome' => 'release_current' ), event: 'release_save_checked', operation: 'release_save_check', outcome_code: 'release_current', package_slug: 'alpha-plugin', provider: 'gh', step: 'package_release_check' ),
					$trace( 'repository identity confirmed', array( 'outcome' => 'renamed' ), event: 'repository_identity_confirmed', operation: 'repository_confirm', outcome_code: 'renamed', package_slug: 'beta-plugin', provider: 'gl', step: 'repository_confirm' ),
					$trace(
						'return to branch refused',
						array(
							'package' => 'Package 8',
							'outcome' => 'version_comparison_unavailable',
						),
						event: 'return_to_branch',
						operation: 'return_to_branch',
						outcome_code: 'version_comparison_unavailable',
						package_slug: '2024',
						provider: 'gh',
						step: 'return_to_branch_preflight'
					),
				);
				foreach ( $traces as [$message, $context] ) {
					self::assertTrue( BoosterLogger::log( $message, $context ) );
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
					self::assertArrayNotHasKey( $dropped, $adversarial );
				}
				self::assert_none_contained(
					$report['text'],
					array( 'alpha-plugin', 'beta-plugin', 'gamma-theme', 'shared-dir', 'acme', 'theme-2024', 'unmanaged-prospective-canary', 'private-org', 'GitLab', $lock_token, 'ghp_secretcanary', 'v9.9.9-secret-tag', 'PrivateCanaryException', '/var/www/wp-config.php' )
				);
			}
		);
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, string>, 3: list<string>}> */
	public static function safe_log_operation_trace_cases(): array {
		return array(
			'release switch completed'           => array(
				'release switch completed',
				array(
					'event'        => 'release_switch',
					'operation'    => 'release_switch',
					'step'         => 'complete_provider_native_mutation',
					'outcome_code' => 'outcome_uncertain',
					'package_slug' => 'private-slug-canary',
				),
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
				array(
					'operation'      => 'theme',
					'step'           => 'return_to_branch_lock_acquire',
					'exception_code' => '9',
				),
				array(
					'cause'     => '9',
					'operation' => 'theme',
					'step'      => 'return_to_branch_lock_acquire',
				),
				array( '"reason"' ),
			),
			'branch deploy transition'           => array(
				'attempt finished',
				array(
					'attempt_id'     => 7,
					'correlation_id' => str_repeat( 'd', 32 ),
					'operation'      => 'update',
					'transition'     => 'running->needs_attention',
					'outcome_code'   => 'persistence_uncertain',
					'branch_reason'  => 'adopt_failed',
				),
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
				array(
					'operation'     => 'https://private.example/op',
					'event'         => 'private_event_canary',
					'transition'    => 'a->b',
					'outcome_code'  => 'ghp_token1234567890123456',
					'reason'        => '/etc/passwd',
					'branch_reason' => 'private_branch_reason',
				),
				array( 'outcome' => 'Unknown' ),
				array( 'private.example', 'private_event_canary', 'a->b', 'ghp_', '/etc/passwd', 'private_branch_reason' ),
			),
			'core execution invalid_request'     => array(
				'prospective release connect update failed',
				array( 'outcome_code' => 'invalid_request' ),
				array( 'outcome' => 'invalid_request' ),
				array(),
			),
			'core execution wordpress_refused'   => array(
				'prospective release connect update failed',
				array( 'outcome_code' => 'wordpress_refused' ),
				array( 'outcome' => 'wordpress_refused' ),
				array(),
			),
			'core execution wordpress_failed'    => array(
				'prospective release connect update failed',
				array( 'outcome_code' => 'wordpress_failed' ),
				array( 'outcome' => 'wordpress_failed' ),
				array(),
			),
			'core execution wordpress_uncertain' => array(
				'prospective release connect update failed',
				array( 'outcome_code' => 'wordpress_uncertain' ),
				array( 'outcome' => 'wordpress_uncertain' ),
				array(),
			),
			'core execution operation_mismatch'  => array(
				'prospective release connect update failed',
				array( 'outcome_code' => 'operation_mismatch' ),
				array( 'outcome' => 'operation_mismatch' ),
				array(),
			),
			'lock retained after failed restore' => array(
				'branch update lock retained after failed backup restore',
				array(
					'outcome_code'  => 'lock_retained',
					'branch_reason' => 'core_wordpress_uncertain',
				),
				array(
					'outcome'       => 'lock_retained',
					'branch_reason' => 'core_wordpress_uncertain',
				),
				array(),
			),
		);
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
		unset(
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ]
		);
		$decoded = $this->generate_report( themes: $this->theme_repository(), storage: array( 'state' => 'healthy' ) )['data'];
		self::assertSame( 'Enabled; source=default', $decoded['sections']['installation']['data']['configuration']['RAN_BOOSTER_ADVISORIES'] ?? null );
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
		return $this->with_debug_capture(
			function ( TemporaryDebugCapture $capture ) use ( $line ): ?array {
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
			}
		);
	}

	/**
	 * @template T
	 * @param callable(string): T $callback
	 * @return T
	 */
	private function with_temp_dir( string $prefix, callable $callback ): mixed {
		$directory = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture or provenance fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			return $callback( $directory );
		} finally {
			foreach ( array( 'ran-booster-debug.php', 'ran-booster-debug.php.lock', 'ran-booster-release.json' ) as $file ) {
				$path = $directory . '/' . $file;
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated fixture files.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated fixture directory.
			rmdir( $directory );
		}
	}

	/**
	 * @template T
	 * @param callable(TemporaryDebugCapture): T $callback
	 * @return T
	 */
	private function with_debug_capture( callable $callback ): mixed {
		return $this->with_temp_dir(
			'ran-support-log-',
			static function ( string $directory ) use ( $callback ): mixed {
				$capture = new TemporaryDebugCapture( $directory . '/credentials.php', static fn (): int => 1700000000 );
				$capture->start();

				return $callback( $capture );
			}
		);
	}

	private function environment(): void {
		unset( $GLOBALS['ran_booster_support_header_failure'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Selected runtime version fixture for the environment boundary.
		$GLOBALS['wp_version']                  = '7.0.1';
		$GLOBALS['ran_booster_support_version'] = '1.0.0-beta.41';
		$_SERVER['SERVER_SOFTWARE']             = 'Apache/2.4.66 private-host-canary';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Runtime-fact boundary fixture, never an actual WordPress connection.
		$GLOBALS['wpdb'] = new class() {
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
				array(
					'status'      => 'fail',
					'code'        => 'gh.repository.denied',
					'message'     => 'private-diagnostic-prose-canary',
					'remediation' => 'private-remediation-canary',
				),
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
