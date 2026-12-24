<?php
/**
 * Unit tests for SupportReport closed-vocabulary projection, redaction, and output bounds.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\WordPress\CoreSelfUpdateNativeTarget;
use RAN\WordPress\CoreSelfUpdatePolicy;

require_once __DIR__ . '/SupportReportWordPressFunctions.php';
require_once __DIR__ . '/SupportReportProvider.php';
require_once __DIR__ . '/DiagnosticRunMemory.php';
require_once __DIR__ . '/DiagnosticRunFixture.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for bounded SupportReport JSON projection and privacy redaction. */
final class SupportReportTest extends TestCase {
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
		$report   = new SupportReport( new InstallationFacts( new ProviderRegistry() ), themes: $this->empty_themes() );
		$text     = $report->generate(
			$listing,
			array(
				'state'     => 'completed',
				'local'     => array(),
				'providers' => array( 'gh' => array( $row ) ),
			)
		)['text'];
		self::assertStringContainsString( 'gh.repository.reachable', $text, 'Positive control: the supplied fresh diagnostic was projected.' );
		foreach ( $canaries as $canary ) {
			self::assertStringNotContainsString( $canary, $text );
		}
		self::assertStringNotContainsString( 'release_identity', $text );
		self::assertStringNotContainsString( 'search_exhausted', $text );
	}

	public function test_core_projection_preserves_recorded_operator_history_and_rejects_untrusted_values(): void {
		$method = new \ReflectionMethod( SupportReport::class, 'core_update_lines' );
		$core   = array(
			'reason'                => 'preference_disabled',
			'last_check'            => 1700000000,
			'last_successful_check' => 1699999000,
			'last_check_outcome'    => 'failed',
			'last_check_code'       => 'check_failed',
			'check_cooldown_until'  => 1700000300,
		);
		$lines  = $method->invoke( null, $core );
		self::assertIsArray( $lines );
		self::assertSame( 'preference_disabled', $lines['reason'] );
		self::assertSame( gmdate( 'c', 1699999000 ), $lines['last_successful_check'] );
		self::assertSame( 'failed', $lines['last_check_outcome'] );
		self::assertSame( 'check_failed', $lines['last_check_code'] );
		self::assertSame( gmdate( 'c', 1700000300 ), $lines['check_cooldown_until'] );
		self::assertSame( gmdate( 'c', 1700000000 ), $lines['last_check'] );
		self::assertArrayNotHasKey( 'next_check', $lines );
		foreach ( array( 'download_digest_mismatch', 'download_size_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) as $code ) {
			$core['updater_code'] = $code;
			self::assertSame( $code, $method->invoke( null, $core )['updater_code'] );
		}
		$core['updater_code'] = 'private_failure_details';
		self::assertSame( 'Unknown', $method->invoke( null, $core )['updater_code'] );
		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			$core['last_check_outcome'] = $outcome;
			self::assertSame( $outcome, $method->invoke( null, $core )['last_check_outcome'] );
		}
		$core['last_check_outcome']    = 'private_outcome';
		$core['last_check_code']       = '/private/path';
		$core['last_successful_check'] = 0;
		$core['check_cooldown_until']  = 253402300800;
		foreach ( array(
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
		) as $input ) {
			$projection = $method->invoke( null, $input );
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
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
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
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$plugins                                 = new class() extends PluginRepository {
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array_slice(
						array(
							array(
								'package'           => 'private-package-canary',
								'repository'        => 'private-owner/private-repository-canary',
								'branch'            => 'private-ref-canary',
								'provider'          => 'privateprovider',
								'deployment_policy' => 'automatic',
								'source'            => 'release_asset',
							),
						),
						0,
						$limit
					),
				);
			}
		};
		$report                                  = new SupportReport( new InstallationFacts( $registry ), $runs, new ActivityStore( $connection ), $plugins, $this->empty_themes(), clock: static fn(): float => 1100.0 );
		$captured                                = $report->generate(
			array(
				'state'  => 'configured',
				'source' => 'constant',
				'path'   => '/private/path-canary',
				'token'  => 'private-token-canary',
			)
		);
		$text                                    = $captured['text'];
		self::assertSame( 'ran-booster-support-19700101-001820.json', $captured['filename'] );
		$data = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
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
		$activity = $data['sections']['activity']['data']['records'][0];
		self::assertSame( 'Package 1', $activity['subject'] );
		self::assertSame( 'Provider 1', $activity['provider'] );
		self::assertSame( 'diagnostics.partial', $activity['reason'] );
		self::assertStringNotContainsString( 'abuse_detected', $text );
		self::assertStringNotContainsString( 'source_code', $text );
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
		self::assertStringNotContainsString( 'Private Component Canary', $text );
		self::assertSame( array(), $connection->inserted );
		self::assertSame( 1, $memory->writes );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $text ) );
	}

	public function test_frozen_capture_survives_diagnostic_expiry_and_inputs_are_not_refreshed(): void {
		$this->environment();
		$memory = new DiagnosticRunMemory();
		$runs   = new DiagnosticRunFixture( $memory );
		self::assertTrue( $runs->save( 'gh', $this->diagnostic_run() ) );
		$report     = new SupportReport( new InstallationFacts( new ProviderRegistry() ), $runs, clock: static fn(): float => 1100.0 );
		$captured   = $report->generate( array() );
		$before     = $captured['text'];
		$runs->time = 4600.0;
		self::assertSame( array(), $runs->available()['runs'] );
		self::assertSame( $before, $captured['text'] );
		self::assertStringContainsString( 'gh.repository.denied', $captured['text'] );
		self::assertSame( 'Not run', json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['retained']['state'] );
		self::assertSame( 1, $memory->writes );
	}

	public function test_collector_failures_are_local_and_exception_details_never_enter_report(): void {
		$this->environment();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fail a local fact read with a private exception canary.
		$GLOBALS['wpdb']                               = new class() {
			public function db_version(): never {
				throw new \RuntimeException( '/private/database-canary; Authorization: private-token-canary' );
			}
		};
		$GLOBALS['ran_booster_support_header_failure'] = true;
		$memory                                        = new DiagnosticRunMemory();
		$memory->broken                                = true;
		$report                                        = new SupportReport( new InstallationFacts( new ProviderRegistry() ), new DiagnosticRunFixture( $memory ) );
		$text = $report->generate( array() )['text'];
		$data = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'Included', $data['sections']['environment']['state'] );
		self::assertSame( 'Unknown', $data['sections']['environment']['data']['database'] );
		self::assertSame( 'Unavailable', $data['sections']['installation']['state'] );
		self::assertSame( 'Included', $data['sections']['storage']['state'] );
		self::assertSame( 'Unavailable', $data['sections']['diagnostics']['data']['retained']['state'] );
		self::assertSame( 'Unavailable', $data['sections']['logging']['state'] );
		self::assertStringNotContainsString( 'canary', $text );
		self::assertSame( 0, $memory->writes );
		unset( $GLOBALS['ran_booster_support_header_failure'] );
	}

	public function test_budget_is_checked_between_collectors_without_claiming_preemption(): void {
		$this->environment();
		$time = 1000.0;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The bounded read advances a logical clock without sleeping.
		$GLOBALS['wpdb']                             = new class( $time ) {
			public function __construct( public float &$time ) {}
			public function db_version(): string {
				$this->time += 10.0;
				return '8.4.6';
			}
		};
		$GLOBALS['ran_booster_support_header_reads'] = array();
		$text                                        = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), clock: static fn(): float => $GLOBALS['wpdb']->time ) )->generate( array() )['text'];
		$data                                        = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'Included', $data['sections']['environment']['state'] );
		foreach ( array( 'installation', 'storage', 'managed_packages', 'diagnostics', 'activity', 'logging' ) as $section ) {
			self::assertSame( 'Not included', $data['sections'][ $section ]['state'] );
			self::assertSame( 'collection_budget_exhausted', $data['sections'][ $section ]['data']['reason'] );
		}
		self::assertSame( array(), $GLOBALS['ran_booster_support_header_reads'] );
		self::assertSame( '1970-01-01T00:16:50+00:00', $data['capture_ended_at'] );
	}

	public function test_diagnostic_export_does_not_trust_display_prose_or_known_prefixes(): void {
		$rows = array();
		foreach ( array( 'local.runtime.ready', 'gh.repository.denied', 'gh.repository.denied.private-canary', 'privateprovider.private-canary', "gh.repository.denied\0private-canary", "gh.repository.denied\xff", 'gh.repository.ghp_' . str_repeat( 'canary', 4 ) ) as $code ) {
			$rows[] = array(
				'status'      => 'fail',
				'code'        => $code,
				'message'     => 'private message canary',
				'remediation' => '/private/repair-canary',
			);
		}
		$safe = SupportReport::safe_diagnostic_results( $rows );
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

		$hostile_row = static fn ( string $status, string $code ): array => array(
			'status'      => $status,
			'code'        => $code,
			'message'     => 'Worker failed at /var/www/private/wp-cron.php for https://user:pass@private.example/wp-cron.php (Authorization: Bearer ghp_secretcanary1234567890)',
			'remediation' => 'Email admin@private.example after checking /srv/private-site/wp-config.php',
		);

		$rows = array();
		foreach ( $allowed_cases as list( $status, $code ) ) {
			$rows[] = $hostile_row( $status, $code );
		}

		$safe = SupportReport::safe_diagnostic_results( $rows );
		self::assertCount( 8, $safe );
		foreach ( $allowed_cases as $index => list( $status, $code, $message, $remediation ) ) {
			self::assertSame(
				array(
					'status'      => $status,
					'code'        => $code,
					'message'     => $message,
					'remediation' => $remediation,
				),
				$safe[ $index ]
			);
		}

		$unallowlisted_codes = array(
			'local.deployment_worker.unknown_code',
			'local.deployment_worker.loopback_failed.extra',
			'local.deployment_worker./var/www/wp-cron.php',
			'local.deployment_worker.https://private.example/wp-cron.php',
			'local.deployment_worker.ghp_secretcanary1234567890',
			"local.deployment_worker.cron_backlog\0private",
		);
		$unallowlisted_rows  = array();
		foreach ( $unallowlisted_codes as $code ) {
			$unallowlisted_rows[] = $hostile_row( 'warning', $code );
		}
		$unallowlisted_rows[] = $hostile_row( 'invalid_status_canary', 'local.deployment_worker.wakeup_overdue' );

		$safe_unallowlisted = SupportReport::safe_diagnostic_results( $unallowlisted_rows );
		self::assertCount( count( $unallowlisted_rows ), $safe_unallowlisted );
		foreach ( array_slice( $safe_unallowlisted, 0, count( $unallowlisted_codes ) ) as $row ) {
			self::assertSame(
				array(
					'status'      => 'warning',
					'code'        => 'provider.check',
					'message'     => 'Provider result details omitted by the sharing policy.',
					'remediation' => 'Review the immediate diagnostic results locally.',
				),
				$row
			);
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

		$memory                  = new DiagnosticRunMemory();
		$runs                    = new DiagnosticRunFixture( $memory );
		$retained_run            = $this->diagnostic_run();
		$retained_run['results'] = array(
			$hostile_row( 'warning', 'local.deployment_worker.cron_backlog' ),
			$hostile_row( 'warning', 'local.deployment_worker.private_unlisted_canary' ),
		);
		self::assertTrue( $runs->save( 'gh', $retained_run ) );

		$report = new SupportReport( new InstallationFacts( new ProviderRegistry() ), $runs, themes: $this->empty_themes(), clock: static fn(): float => 1100.0 );
		$text   = $report->generate(
			array(),
			array(
				'state' => 'completed',
				'local' => array(
					$hostile_row( 'warning', 'local.deployment_worker.loopback_failed' ),
					$hostile_row( 'warning', 'local.deployment_worker.cron_disabled' ),
				),
			)
		)['text'];
		$data   = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );

		self::assertSame(
			array( 'local.deployment_worker.loopback_failed', 'local.deployment_worker.cron_disabled' ),
			array_column( $data['sections']['diagnostics']['data']['fresh']['local'], 'code' )
		);
		self::assertSame(
			array( 'local.deployment_worker.cron_backlog', 'provider.check' ),
			array_column( $data['sections']['diagnostics']['data']['retained']['runs'][0]['results'], 'code' )
		);

		$serialized_outputs = implode(
			' ',
			array(
				$text,
				(string) wp_json_encode( $safe, JSON_UNESCAPED_SLASHES ),
				(string) wp_json_encode( $safe_unallowlisted, JSON_UNESCAPED_SLASHES ),
			)
		);
		foreach ( array( '/var/www/', '/srv/private-site/', 'https://', 'private.example', 'Authorization', 'Bearer', 'ghp_secretcanary', 'admin@', 'canary', 'unknown_code' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $serialized_outputs );
		}
	}

	public function test_support_report_projects_active_queue_depth_and_cron_spawn_failure_logs_without_leaks(): void {
		$this->environment();
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

		$attempt_db       = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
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
		$attempts         = new \RAN\Deployment\DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $this->createStub( \RAN\Storage\Database::class )
		);

		$report = new SupportReport(
			new InstallationFacts( new ProviderRegistry() ),
			themes: $this->empty_themes(),
			clock: static fn (): float => 1100.0,
			deployment_attempts: $attempts
		);
		$text   = $report->generate(
			array(),
			array(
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
		)['text'];
		$data   = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
		$worker = $data['sections']['diagnostics']['data']['deployment_worker'];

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

		$summary = SupportReport::plain_text_summary( $text );
		self::assertStringContainsString( 'Worker health: warning (local.deployment_worker.wakeup_overdue); queue: 3 queued, 1 running', $summary );
		foreach ( array( 'private-queued-slug-canary', 'private-org', 'secret-repo', 'private-worker-message-canary' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $text );
			self::assertStringNotContainsString( $canary, $summary );
		}

		// Tampered queue counts in JSON fail closed in plain_text_summary().
		$tampered = SupportReport::plain_text_summary( '{"sections":{"diagnostics":{"data":{"deployment_worker":{"queue_state":"Included","queued":"ghp_secretCanary","running":-1}}}}}' );
		self::assertStringNotContainsString( 'ghp_secretCanary', $tampered );
		self::assertStringNotContainsString( 'queue:', $tampered );

		// Unavailable attempt repository degrades cleanly without polluting diagnostics coverage_reasons.
		$unavailable_text = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), themes: $this->empty_themes(), clock: static fn (): float => 1100.0 ) )->generate( array(), array( 'state' => 'completed' ) )['text'];
		$unavailable_data = json_decode( $unavailable_text, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'Unavailable', $unavailable_data['sections']['diagnostics']['data']['deployment_worker']['queue_state'] );
		self::assertNull( $unavailable_data['sections']['diagnostics']['data']['deployment_worker']['queued'] );
		self::assertNull( $unavailable_data['sections']['diagnostics']['data']['deployment_worker']['running'] );

		// Allowlisted cron spawn failure log line projects closed fields and strips raw exception prose/URLs.
		$safe_spawn_log = $this->project_log_entry( '[ran-booster] deployment worker cron spawn failed {"step":"deployment_worker","reason":"failed","exception_code":"91","message":"https://user:secret@private.example/wp-cron.php"}' );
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
			$safe_spawn_log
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
		self::assertStringNotContainsString( 'token', $encoded );
		self::assertStringNotContainsString( 'private-class-canary', $encoded );
	}

	public function test_updater_codes_the_updaters_really_emit_are_not_reported_as_unknown(): void {
		$method = new \ReflectionMethod( SupportReport::class, 'core_update_lines' );
		foreach ( array( 'github_updater_installed_header_missing', 'acquisition_failed', 'outcome_uncertain' ) as $code ) {
			$lines = $method->invoke( null, array( 'updater_code' => $code ) );
			self::assertIsArray( $lines );
			self::assertSame( $code, $lines['updater_code'] );
		}
		$lines = $method->invoke( null, array( 'updater_code' => 'github_updater_/etc/passwd' ) );
		self::assertIsArray( $lines );
		self::assertSame( 'Unknown', $lines['updater_code'] );
	}

	public function test_every_release_updater_failure_code_projects_verbatim_without_unknown(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Runtime/RequestProtocolValidator.php';
		$codes = ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class ) )->getConstant( 'FAILURE_CODES' );
		self::assertIsArray( $codes );
		self::assertContains( 'policy_blocked', $codes );
		self::assertContains( 'target_is_working_copy', $codes );

		$method = new \ReflectionMethod( SupportReport::class, 'core_update_lines' );
		foreach ( $codes as $code ) {
			self::assertIsString( $code );
			$lines = $method->invoke( null, array( 'updater_code' => $code ) );
			self::assertIsArray( $lines );
			self::assertSame( $code, $lines['updater_code'], 'Upstream failure code must not project as Unknown: ' . $code );
		}
	}

	public function test_candidate_check_completion_reasons_project_in_core_update_lines_and_activity(): void {
		$this->environment();
		$reasons = array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer' );
		$method  = new \ReflectionMethod( SupportReport::class, 'core_update_lines' );
		foreach ( $reasons as $reason ) {
			$lines = $method->invoke( null, array( 'last_check_code' => $reason ) );
			self::assertIsArray( $lines );
			self::assertSame( $reason, $lines['last_check_code'] );
		}

		$rows = array();
		foreach ( $reasons as $index => $reason ) {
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
		$connection                              = new ActivityConnection();
		$connection->read_results                = array( $rows );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$text    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ), themes: $this->empty_themes() ) )->generate( array() )['text'];
			$records = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];
			self::assertSame( $reasons, array_column( $records, 'reason' ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_allowlisted_failure_logs_project_screened_context_and_redact_unsafe_values(): void {
		$this->environment();
		$directory = sys_get_temp_dir() . '/ran-support-log-projection-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/credentials.php', static fn(): int => 1700000000 );
		$report  = new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $capture, themes: $this->empty_themes(), clock: static fn(): float => 1700000000.0 );
		try {
			$capture->start();
			$prefixes = array(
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
				array(
					'branch head verification failed',
					array(
						'reason'      => 'ref_not_found',
						'http_status' => '404',
						'step'        => 'verify_current_head',
					),
				),
				array(
					'branch archive redirect refused',
					array(
						'http_status' => '302',
						'step'        => 'prepare_archive',
					),
				),
				array(
					'deployment execution threw',
					array(
						'attempt_id'     => 21,
						'step'           => 'execute_running',
						'exception_code' => '500',
					),
				),
				array(
					'deployment attempt left running',
					array(
						'attempt_id'     => 21,
						'exception_code' => '503',
					),
				),
				array(
					'prospective release install failed',
					array(
						'outcome_code'   => 'install_failed',
						'step'           => 'prospective_release_install',
						'exception_code' => '7',
					),
				),
				array(
					'release read failed',
					array(
						'reason'      => 'http_5xx',
						'http_status' => 502,
						'source_code' => 'wp_http.http_request_failed',
					),
				),
				array(
					'provider diagnostic operation failed',
					array(
						'step'           => 'support_report_provider_diagnostics',
						'exception_code' => '42',
					),
				),
				array(
					'local diagnostic operation failed',
					array(
						'step'           => 'support_report_local_diagnostics',
						'exception_code' => '13',
					),
				),
				array(
					'credential validation failed',
					array(
						'reason'      => 'permission_denied',
						'http_status' => 403,
						'source_code' => 'github.sso_required',
					),
				),
				array(
					'provider registration credential store factory failed',
					array( 'step' => 'provider_credential_store_factory' ),
				),
				array(
					'provider registration delivery evidence factory failed',
					array( 'step' => 'provider_delivery_evidence_factory' ),
				),
				array(
					'provider registration provider factory failed',
					array( 'step' => 'provider_factory' ),
				),
				array(
					'provider registration diagnostics unavailable',
					array( 'step' => 'provider_diagnostics' ),
				),
				array(
					'provider registration credential policy unavailable',
					array( 'step' => 'provider_credential_policy' ),
				),
				array(
					'provider registration webhook policy unavailable',
					array( 'step' => 'provider_webhook_policy' ),
				),
				array(
					'provider registration metadata unavailable',
					array( 'step' => 'provider_metadata' ),
				),
				array(
					'Repository provider registration failed.',
					array( 'step' => 'provider_registration' ),
				),
			);
			foreach ( $prefixes as list( $message, $context ) ) {
				self::assertTrue( $capture->append( '[ran-booster] ' . $message . ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) ) );
			}

			$unsafe_cases = array(
				array(
					'reason'      => 'private_unlisted_reason_canary',
					'http_status' => 99,
					'source_code' => 'secret_orchid',
					'step'        => 'private_unlisted_step_canary',
				),
				array(
					'reason'      => '/var/www/wp-config.php',
					'http_status' => 600,
					'source_code' => '/etc/passwd',
					'step'        => '/var/www/secret-step',
				),
				array(
					'reason'      => 'https://user:pass@private.example/repo',
					'http_status' => '404; Authorization: Bearer secret-canary',
					'source_code' => 'https://private.example/code',
					'step'        => 'https://private.example/step',
				),
				array(
					'reason'      => 'ghp_1234567890abcdef1234',
					'http_status' => '099',
					'source_code' => 'ghp_1234567890abcdef1234',
					'step'        => 'ghp_1234567890abcdef1234',
				),
				array(
					'reason'      => 'user@private.example',
					'http_status' => -404,
					'source_code' => 'token_expired',
					'step'        => 'user@private.example',
				),
				array(
					'reason'      => 123,
					'http_status' => true,
					'source_code' => str_repeat( 'a', 65 ),
					'step'        => array( 'prepare_archive' ),
				),
				array(
					'reason'      => array( 'rate_limited' ),
					'http_status' => array( 404 ),
					'source_code' => 'Raw Exception Message Canary',
					'step'        => 42,
				),
				array(
					'reason'      => 'unlisted_reason',
					'http_status' => 999,
					'source_code' => 'acme_private_client_slug',
					'step'        => 'unlisted_step',
				),
				array(
					'reason'      => 'unlisted_reason',
					'http_status' => 999,
					'source_code' => 'wp_http.acme_private_client_slug',
					'step'        => 'unlisted_step',
				),
			);
			foreach ( $unsafe_cases as $unsafe ) {
				self::assertTrue( $capture->append( '[ran-booster] release read failed ' . wp_json_encode( $unsafe, JSON_UNESCAPED_SLASHES ) ) );
			}
			self::assertSame( 'acme_private_client_slug', \RAN\RepositoryProvider\ProviderFailure::normalize_source_code( 'acme_private_client_slug' ) );
			self::assertSame( 'wp_http.acme_private_client_slug', \RAN\RepositoryProvider\ProviderFailure::normalize_source_code( 'wp_http.acme_private_client_slug' ) );

			$text    = $report->generate( array() )['text'];
			$logging = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['logging'];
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

			$unsafe_entries = array_slice( $logging['data']['entries'], count( $prefixes ) );
			foreach ( $unsafe_entries as $entry ) {
				self::assertSame( array( 'timestamp', 'message', 'attempt', 'correlation', 'outcome', 'cause' ), array_keys( $entry ) );
			}

			foreach ( array( 'canary', 'RuntimeException', 'secret_orchid', 'token_expired', 'acme_private_client_slug', '/var/www/', '/etc/passwd', 'private.example', 'ghp_', 'Authorization', 'Raw Exception', str_repeat( 'a', 65 ) ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $text );
			}
		} finally {
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated capture fixture files.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture fixture directory.
			rmdir( $directory );
		}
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
		self::assertStringNotContainsString( 'canary', $encoded );
		self::assertStringNotContainsString( 'branch_refusal', $encoded );
		self::assertStringNotContainsString( 'target_is_working_copy', $encoded );
		foreach ( array( '[ran-booster] private-prose-canary', '[ran-booster] attempt finished suffix-canary', '[ran-booster] attempt finished {"attempt_id":"private-canary"', "[ran-booster] attempt finished\xff", '[ran-booster] attempt finished {"nested":{"a":{"b":{"c":1}}}}', str_repeat( 'x', 4097 ) ) as $unrecognized ) {
			self::assertNull( $this->project_log_entry( $unrecognized ) );
		}
	}

	public function test_report_distinguishes_attention_and_review_activity_stages(): void {
		$this->environment();
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
			array(
				(object) array(
					'id'     => '1',
					'status' => 'incomplete',
					'stage'  => 'deployment.needs_attention',
				),
				(object) array(
					'id'     => '2',
					'status' => 'incomplete',
					'stage'  => 'deployment.operator_reviewed',
				),
				(object) array(
					'id'     => '3',
					'status' => 'incomplete',
					'stage'  => 'private-stage-canary',
				),
			),
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$facts                                   = new InstallationFacts( new ProviderRegistry() );
		$text                                    = ( new SupportReport( $facts, activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
		$data                                    = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
		self::assertArrayNotHasKey( 'github_selection', $data['sections']['installation']['data'] );
		$records = $data['sections']['activity']['data']['records'];
		self::assertSame( array( 'deployment.needs_attention', 'deployment.operator_reviewed', 'Unknown' ), array_column( $records, 'stage' ) );
		self::assertSame( array( 'incomplete', 'incomplete', 'incomplete' ), array_column( $records, 'status' ) );
		self::assertStringNotContainsString( 'canary', $text );
	}

	public function test_real_capture_reports_safe_entries_omissions_expiry_and_never_starts_itself(): void {
		$this->environment();
		$directory = sys_get_temp_dir() . '/ran-support-report-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated native capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$now     = 1000;
		$capture = new TemporaryDebugCapture(
			$directory . '/credentials.php',
			static function () use ( &$now ): int {
				return $now;
			}
		);
		$report  = new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $capture, clock: static fn(): float => 1100.0 );
		try {
			self::assertSame( 'Not captured', json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['state'] );
			self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
			self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php.lock' );
			$capture->start();
			self::assertSame( 0, json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries_observed'] );
			self::assertTrue( $capture->append( '[ran-booster] attempt finished {"attempt_id":17,"package_slug":"private-package-canary"}' ) );
			self::assertTrue( $capture->append( '[ran-booster] private raw message canary' ) );
			$captured = $report->generate( array() );
			self::assertSame( 'Truncated', json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['state'] );
			self::assertSame( 2, json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries_observed'] );
			self::assertSame( 1, json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['omitted_by_sharing_policy'] );
			self::assertSame( '17', json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries'][0]['attempt'] );
			self::assertStringNotContainsString( 'canary', $captured['text'] );
			$now = 1000 + 3600 + 86400;
			self::assertSame( 'Not captured', json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['state'] );
			self::assertFileDoesNotExist( $directory . '/ran-booster-debug.php' );
			self::assertSame( '17', json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries'][0]['attempt'] );
		} finally {
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only exact isolated capture fixture files.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture fixture directory.
			rmdir( $directory );
		}
	}

	public function test_package_detail_limit_is_shared_and_reports_omitted_type(): void {
		$this->environment();
		$plugins = new class() extends PluginRepository {
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => true,
					'records'   => array_fill(
						0,
						$limit,
						array(
							'package'           => 'package',
							'repository'        => 'owner/repository',
							'branch'            => 'main',
							'provider'          => 'gh',
							'deployment_policy' => 'disabled',
							'source'            => 'branch',
						)
					),
				);
			}
		};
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
		$text    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), plugins: $plugins, themes: $themes ) )->generate( array() )['text'];
		self::assertSame( 0, $themes->observed_limit );
		$data = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['managed_packages'];
		self::assertSame( 'Truncated', $data['state'] );
		self::assertSame( 100, $data['data']['types']['plugin']['included'] );
		self::assertSame( 0, $data['data']['types']['theme']['included'] );
		self::assertCount( 100, $data['data']['records'] );
		self::assertSame( 'plugin', $data['data']['records'][0]['type'] );
		self::assertSame( 'GitHub', $data['data']['records'][0]['provider'] );
		self::assertSame( 'disabled', $data['data']['records'][0]['policy'] );
		self::assertLessThanOrEqual( SupportReport::MAX_BYTES, strlen( $text ) );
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
		$text = ( new SupportReport( new InstallationFacts( new ProviderRegistry(), add_ons: $addons ) ) )->generate( array() )['text'];
		$data = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['installation'];
		self::assertSame( 'Truncated', $data['state'] );
		self::assertCount( 32, $data['data']['components'] );
		self::assertSame( 'Component 32', $data['data']['components'][31]['name'] );
		self::assertSame( 'Yes', $data['data']['components'][31]['active'] );
		self::assertSame( 'Admitted', $data['data']['components'][31]['admission'] );
		self::assertSame( 'Unknown', $data['data']['components'][31]['version'] );
		self::assertStringNotContainsString( 'Private Addon', $text );
	}

	public function test_the_github_component_exports_its_supplier_without_naming_the_plugin(): void {
		$this->environment();
		$export = static function ( string $supplier, bool $registered ): array {
			$providers = $registered ? array( new SupportReportProvider( 'gh', 'GitHub' ) ) : array();
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( $providers ), $supplier, array( 'private-supplier-canary' ) );
			foreach ( $providers as $provider ) {
				$provider->registered = true;
			}
			$text = ( new SupportReport( new InstallationFacts( $registry ) ) )->generate( array() )['text'];
			self::assertStringNotContainsString( 'private-supplier-canary', $text );
			$rows = array_column( json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['installation']['data']['components'], null, 'provider' );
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
		$bundled_failed = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $bundled_failed, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $bundled_failed, true );
		$text = ( new SupportReport( new InstallationFacts( $bundled_failed ) ) )->generate( array() )['text'];
		$rows = array_column( json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['installation']['data']['components'], null, 'provider' );
		self::assertSame( 'Included module failed to load', $rows['GitHub']['supplier'] ?? null );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_storage_source_comes_from_exact_configuration_presence_without_exporting_value(): void {
		$this->environment();
		$report = new SupportReport( new InstallationFacts( new ProviderRegistry() ) );
		self::assertSame( 'none', json_decode( $report->generate( array( 'source' => 'constant' ) )['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['storage']['data']['configuration_source'] );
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
		self::assertSame( 'constant', json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['storage']['data']['configuration_source'] );
		self::assertStringNotContainsString( 'canary', $text );
	}

	public function test_activity_subjects_and_real_deployment_operations_keep_their_meaning(): void {
		$this->environment();
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
			array_map(
				static fn( string $type ): object => (object) array(
					'id'               => '2',
					'subject_type'     => $type,
					'subject_identity' => 'private-subject-canary',
					'provider'         => 'gh',
					'operation'        => 'update',
				),
				array( 'plugin', 'theme', 'repository', 'provider', 'unrecognized' )
			),
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$text                                    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
		$records                                 = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];
		self::assertSame( array( 'Package 1', 'Package 1', 'Repository 1', 'Provider 1', 'Subject 1' ), array_column( $records, 'subject' ) );
		self::assertSame( array_fill( 0, 5, 'update' ), array_column( $records, 'operation' ) );
		self::assertStringNotContainsString( 'canary', $text );

		$rejected                 = array_map( static fn ( string $reason ): string => 'webhook.rejected.' . $reason, \RAN\Deployment\DeploymentCoordinator::REJECTED_DELIVERY_REASONS );
		$connection->read_results = array(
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
			),
		);
		$text                     = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
		$records                  = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];
		self::assertSame( array( 'webhook.push', 'webhook.unmatched.branch_mismatch' ), array( $records[0]['operation'], $records[0]['reason'] ) );
		self::assertSame( array( 'webhook.push', 'skipped', 'webhook.skipped.needs_attention' ), array( $records[1]['operation'], $records[1]['status'], $records[1]['reason'] ) );
		self::assertSame( array_fill( 0, count( $rejected ), 'webhook.delivery' ), array_column( array_slice( $records, 2 ), 'operation' ) );
		self::assertSame( array_fill( 0, count( $rejected ), 'rejected' ), array_column( array_slice( $records, 2 ), 'status' ) );
		self::assertSame( $rejected, array_column( array_slice( $records, 2 ), 'reason' ) );
	}

	public function test_a_blueprint_export_site_row_is_labelled_without_its_facts(): void {
		$this->environment();
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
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
			),
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$text                                    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
		$record                                  = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'][0];
		self::assertSame( array( 'Site', 'None', 'blueprint.export', 'succeeded', 'blueprint.exported' ), array( $record['subject'], $record['provider'], $record['operation'], $record['status'], $record['reason'] ) );
		self::assertArrayNotHasKey( 'facts', $record );
		self::assertStringNotContainsString( 'Private Plugin Name', $text );
	}

	public function test_addon_report_site_rows_project_only_closed_reasons_without_facts(): void {
		$this->environment();
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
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
			),
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$text                                    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
		$records                                 = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];
		self::assertSame( array( 'Site', 'None', 'addon.report', 'failed', 'addon.source_read_failed' ), array( $records[0]['subject'], $records[0]['provider'], $records[0]['operation'], $records[0]['status'], $records[0]['reason'] ) );
		self::assertSame( array( 'Site', 'None', 'addon.report', 'failed', 'Unknown' ), array( $records[1]['subject'], $records[1]['provider'], $records[1]['operation'], $records[1]['status'], $records[1]['reason'] ) );
		self::assertArrayNotHasKey( 'facts', $records[0] );
		self::assertStringNotContainsString( 'unlisted_free_text', $text );
	}

	public function test_live_webhook_operations_and_closed_core_activity_reasons_are_projected(): void {
		$this->environment();
		$live_webhook_ops   = array( 'webhook.upsert', 'webhook.check', 'webhook.remove', 'webhook.ping' );
		$retired_ops        = array( 'webhook.install', 'webhook.update', 'webhook.delete', 'webhook.reconcile' );
		$credential_reasons = array(
			'credential.valid',
			'credential.invalid',
			'credential.unavailable',
			'credential.rate_limited',
			'credential.invalid_response',
			'credential.validation_failed',
		);
		$branch_reasons     = array(
			'verified',
			'subdirectory_unavailable',
			'subdirectory_unverified',
			'unable_to_check',
			'provider_unavailable',
			'ref_not_found',
			'redirect_blocked',
			'credential_rejected',
			'credential_expired',
			'credential_store_unavailable',
			'permission_denied',
			'repository_not_found_or_no_access',
			'repository_identity_changed',
			'rate_limited',
			'provider_unreachable',
		);
		$release_reasons    = array(
			'update_available',
			'newer_release_observed',
			'no_candidates',
			'no_newer_candidate',
			'candidate_rejected',
			'candidate_not_eligible',
			'policy_disabled',
			'policy_forced_off',
			'discovery_not_admitted',
			'unexpected_failure',
			'runtime_busy',
			'runtime_identity_invalid',
			'filesystem_unavailable',
			'offer_token_unavailable',
			'release_list_failed',
			'candidate_invalid',
			'candidate_inspection_failed',
			'candidate_descriptor_mismatch',
			'candidate_validation_failed',
			'repository_identity_changed',
			'rate_limited',
		);

		$rows = array();
		$id   = 1;
		foreach ( $live_webhook_ops as $op ) {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => 'repository',
				'subject_identity' => 'gh:101',
				'provider'         => 'gh',
				'operation'        => $op,
				'status'           => 'succeeded',
				'reason'           => 'webhook.operation_succeeded',
			);
		}
		foreach ( $retired_ops as $op ) {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => 'repository',
				'subject_identity' => 'gh:101',
				'provider'         => 'gh',
				'operation'        => $op,
				'status'           => 'succeeded',
				'reason'           => 'webhook.operation_succeeded',
			);
		}
		foreach ( $credential_reasons as $reason ) {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => 'provider',
				'subject_identity' => 'gh',
				'provider'         => 'gh',
				'operation'        => 'credential.validate',
				'status'           => 'credential.valid' === $reason ? 'succeeded' : 'failed',
				'reason'           => $reason,
			);
		}
		foreach ( $branch_reasons as $reason ) {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => 'plugin',
				'subject_identity' => 'demo/demo.php',
				'provider'         => 'gh',
				'operation'        => 'branch.check',
				'status'           => 'verified' === $reason ? 'succeeded' : 'failed',
				'reason'           => $reason,
			);
		}
		foreach ( $release_reasons as $reason ) {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => 'plugin',
				'subject_identity' => 'demo/demo.php',
				'provider'         => 'gh',
				'operation'        => 'release.check',
				'status'           => 'failed',
				'reason'           => $reason,
			);
		}
		$rows[]         = (object) array(
			'id'               => (string) $id++,
			'subject_type'     => 'plugin',
			'subject_identity' => 'demo/demo.php',
			'provider'         => 'gh',
			'operation'        => 'branch.check',
			'status'           => 'failed',
			'reason'           => 'private_unbounded_canary_reason',
		);
		$lifecycle_rows = array(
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
		foreach ( $lifecycle_rows as [$op, $reason] ) {
			$rows[] = (object) array(
				'id'               => (string) $id++,
				'subject_type'     => str_starts_with( $op, 'storage.' ) ? 'site' : 'plugin',
				'subject_identity' => str_starts_with( $op, 'storage.' ) ? 'site' : 'demo/demo.php',
				'provider'         => str_starts_with( $op, 'storage.' ) ? '' : 'gh',
				'operation'        => $op,
				'status'           => 'succeeded',
				'reason'           => $reason,
			);
		}

		$connection                              = new ActivityConnection();
		$connection->read_results                = array( $rows );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$text                                    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
		$records                                 = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];

		$offset = 0;
		self::assertSame( $live_webhook_ops, array_column( array_slice( $records, $offset, count( $live_webhook_ops ) ), 'operation' ) );
		$offset += count( $live_webhook_ops );
		self::assertSame( array_fill( 0, count( $retired_ops ), 'Unknown' ), array_column( array_slice( $records, $offset, count( $retired_ops ) ), 'operation' ) );
		$offset += count( $retired_ops );
		self::assertSame( $credential_reasons, array_column( array_slice( $records, $offset, count( $credential_reasons ) ), 'reason' ) );
		$offset += count( $credential_reasons );
		self::assertSame( $branch_reasons, array_column( array_slice( $records, $offset, count( $branch_reasons ) ), 'reason' ) );
		$offset += count( $branch_reasons );
		self::assertSame( $release_reasons, array_column( array_slice( $records, $offset, count( $release_reasons ) ), 'reason' ) );
		$offset += count( $release_reasons );
		self::assertSame( 'Unknown', $records[ $offset ]['reason'] );
		++$offset;
		self::assertSame( array_column( $lifecycle_rows, 0 ), array_column( array_slice( $records, $offset, count( $lifecycle_rows ) ), 'operation' ) );
		self::assertSame( array_column( $lifecycle_rows, 1 ), array_column( array_slice( $records, $offset, count( $lifecycle_rows ) ), 'reason' ) );
		self::assertStringNotContainsString( 'private_unbounded_canary_reason', $text );

		foreach ( array(
			'authority_changed',
			'unsupported_context',
			'upgrader_failed',
			'stale',
			'unsafe_path',
			'working_copy',
			'shared_plugin_directory',
			'active_dependents',
			'deactivation_failed',
			'files_still_present',
			'deletion_failed',
			'theme_active',
			'theme_has_children',
			'theme_parent_in_use',
			'package_unlink_failed',
			'package_recovery_failed',
			'storage_recovery_failed',
		) as $reason ) {
			$copy = \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', $reason );
			self::assertNotSame( 'Check could not complete.', $copy, $reason );
			self::assertNotSame( 'Check rejected.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'rejected', $reason ), $reason );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_recorded_core_provenance_and_known_updater_code_are_exported_without_discovery(): void {
		$this->environment();
		$directory = sys_get_temp_dir() . '/ran-report-provenance-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated release-provenance fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$marker = $directory . '/ran-booster-release.json';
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
		try {
			$facts = new InstallationFacts( new ProviderRegistry(), new CoreSelfUpdateStatus( static fn (): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.0.0-beta.41' ), new CoreSelfUpdateNativeTarget( $updater ) ) );
			$text  = ( new SupportReport( $facts ) )->generate( array() )['text'];
			self::assertSame( 'verified_release', json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['installation']['data']['update']['reason'] );
			self::assertSame( str_repeat( 'a', 40 ), json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['installation']['data']['update']['marker_commit'] );
			self::assertSame( 'github_updater_runtime_environment_invalid', json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['installation']['data']['update']['updater_code'] );
			self::assertSame( 1, $updater->status_reads );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the exact isolated marker fixture.
			unlink( $marker );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated provenance fixture directory.
			rmdir( $directory );
		}
	}

	public function test_encoded_output_ceiling_preserves_valid_json_and_reports_truncation(): void {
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
		$data = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 2, $data['schema_version'] );
		self::assertSame( 'Partial', $data['coverage'] );
		self::assertSame( 'Truncated', $data['sections']['environment']['state'] );
		self::assertSame( 'output_byte_limit_exhausted', $data['sections']['environment']['data']['reason'] );
	}

	public function test_unavailable_package_counts_are_not_reported_as_zero(): void {
		$this->environment();
		$report = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), themes: $this->empty_themes() ) )->generate( array() );
		$data   = json_decode( $report['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['managed_packages']['data']['types'];
		self::assertSame( 'Unavailable', $data['plugin']['state'] );
		self::assertNull( $data['plugin']['included'] );
		self::assertSame( 'Included', $data['theme']['state'] );
		self::assertSame( 0, $data['theme']['included'] );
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
		foreach ( $cases as $index => list( $operation, $status, $stage, $reason ) ) {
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
		$connection                              = new ActivityConnection();
		$connection->read_results                = array( $rows );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$report  = new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ), themes: $this->empty_themes() );
			$decoded = json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR );
			$records = $decoded['sections']['activity']['data']['records'];
			self::assertCount( count( $cases ), $records );
			foreach ( $cases as $index => list( $operation, $status, $stage, $reason ) ) {
				self::assertSame( $operation, $records[ $index ]['operation'] );
				self::assertSame( $status, $records[ $index ]['status'] );
				if ( '' !== $stage ) {
					self::assertSame( $stage, $records[ $index ]['stage'] );
				}
				if ( '' !== $reason ) {
					self::assertSame( $reason, $records[ $index ]['reason'] );
				}
			}
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_activity_records_export_closed_branch_cause_and_omit_untrusted_or_absent_values(): void {
		$this->environment();
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
			array(
				(object) array(
					'id'           => '10',
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'failed',
					'reason'       => 'upgrader_failed',
					'facts'        => '{"branch_reason":"core_wordpress_failed","deployment_outcome":"upgrader_failed","deployment_state":"failed","detail":"Authorization: Bearer secret-canary"}',
				),
				(object) array(
					'id'           => '11',
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'failed',
					'reason'       => 'archive_cleanup_failed',
					'facts'        => '{"branch_reason":"cleanup_also_failed","deployment_outcome":"archive_cleanup_failed","deployment_state":"failed","replaced_outcome":"upgrader_failed"}',
				),
				(object) array(
					'id'           => '12',
					'operation'    => 'install',
					'subject_type' => 'theme',
					'provenance'   => 'core',
					'status'       => 'incomplete',
					'stage'        => 'deployment.needs_attention',
					'facts'        => '{"branch_reason":"adopt_failed","deployment_outcome":"persistence_uncertain","deployment_state":"needs_attention"}',
				),
				(object) array(
					'id'           => '13',
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'succeeded',
					'reason'       => 'deployed',
					'facts'        => '{"branch_reason":"adopt_failed","deployment_outcome":"deployed","deployment_state":"succeeded"}',
				),
				(object) array(
					'id'           => '14',
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'provider',
					'status'       => 'failed',
					'reason'       => 'upgrader_failed',
					'facts'        => '{"branch_reason":"core_wordpress_failed","deployment_state":"failed"}',
				),
				(object) array(
					'id'           => '15',
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'failed',
					'reason'       => 'upgrader_failed',
					'facts'        => '{"branch_reason":"https://user:pass@private.example/canary","replaced_outcome":"free text secret-canary","deployment_state":"failed"}',
				),
			),
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$text    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ) ) )->generate( array() )['text'];
			$records = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];
			self::assertSame( 'core_wordpress_failed', $records[0]['cause'] ?? null );
			self::assertSame( 'upgrader_failed', $records[1]['cause'] ?? null );
			self::assertSame( 'adopt_failed', $records[2]['cause'] ?? null );
			self::assertArrayNotHasKey( 'cause', $records[3] );
			self::assertArrayNotHasKey( 'cause', $records[4] );
			self::assertArrayNotHasKey( 'cause', $records[5] );
			foreach ( $records as $record ) {
				self::assertArrayNotHasKey( 'facts', $record );
			}
			self::assertStringNotContainsString( 'canary', $text );
			self::assertStringNotContainsString( 'Authorization', $text );
			self::assertStringNotContainsString( 'private.example', $text );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_provider_and_component_projection_derives_catalogued_names_and_redacts_custom_providers(): void {
		$this->environment();
		$bitbucket             = new SupportReportProvider( 'bb', 'Bitbucket Cloud' );
		$custom                = new SupportReportProvider( 'gl', 'GitLab Self-Managed' );
		$registry              = new ProviderRegistry( array( $bitbucket, $custom ) );
		$bitbucket->registered = true;
		$custom->registered    = true;

		$report = new SupportReport( new InstallationFacts( $registry ), themes: $this->empty_themes(), clock: static fn (): float => 1100.0 );
		$text   = $report->generate(
			array(),
			array(
				'state'     => 'completed',
				'local'     => array(),
				'providers' => array(
					'bb' => array(
						array(
							'status'      => 'pass',
							'code'        => 'bb.repository.reachable',
							'message'     => 'ignored',
							'remediation' => 'ignored',
						),
					),
					'gl' => array(
						array(
							'status'      => 'pass',
							'code'        => 'gl.repository.reachable',
							'message'     => 'ignored',
							'remediation' => 'ignored',
						),
					),
				),
			)
		)['text'];
		$data   = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );

		self::assertSame( 'Bitbucket Cloud', $data['sections']['installation']['data']['components'][0]['name'] );
		self::assertSame( 'Bitbucket Cloud', $data['sections']['installation']['data']['components'][0]['provider'] );
		self::assertSame( 'Component 1', $data['sections']['installation']['data']['components'][1]['name'] );
		self::assertSame( 'Provider 1', $data['sections']['installation']['data']['components'][1]['provider'] );

		$fresh_providers = $data['sections']['diagnostics']['data']['fresh']['providers'];
		self::assertSame( 'Bitbucket Cloud', $fresh_providers[0]['provider'] );
		self::assertSame( 'bb.repository.reachable', $fresh_providers[0]['results'][0]['code'] );
		self::assertSame( 'Provider 1', $fresh_providers[1]['provider'] );
		self::assertSame( 'provider.check', $fresh_providers[1]['results'][0]['code'] );
		self::assertStringNotContainsString( 'GitLab', $text );
		self::assertStringNotContainsString( 'gl.repository.reachable', $text );
	}

	public function test_package_operation_traces_alias_packages_distinguish_switches_and_drop_secrets(): void {
		$this->environment();
		$custom                   = new SupportReportProvider( 'gl', 'GitLab Self-Managed' );
		$registry                 = new ProviderRegistry( array( $custom ) );
		$custom->registered       = true;
		$plugins                  = new class() extends PluginRepository {
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array_slice(
						array(
							array(
								'package'           => 'alpha-plugin/alpha.php',
								'repository'        => 'private-org/alpha-repo',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'manual',
								'source'            => 'release_asset',
							),
							array(
								'package'           => 'beta-plugin/beta.php',
								'repository'        => 'private-org/beta-repo',
								'branch'            => 'main',
								'provider'          => 'gl',
								'deployment_policy' => 'manual',
								'source'            => 'branch',
							),
							array(
								'package'           => 'shared-dir/one.php',
								'repository'        => 'private-org/shared-one',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'disabled',
								'source'            => 'branch',
							),
							array(
								'package'           => 'shared-dir/two.php',
								'repository'        => 'private-org/shared-two',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'disabled',
								'source'            => 'branch',
							),
							array(
								'package'           => 'acme/acme.php',
								'repository'        => 'private-org/acme-plugin',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'manual',
								'source'            => 'branch',
							),
						),
						0,
						$limit
					),
				);
			}
		};
		$themes                   = new class() extends ThemeRepository {
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array_slice(
						array(
							array(
								'package'           => 'gamma-theme',
								'repository'        => 'private-org/gamma-theme',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'manual',
								'source'            => 'branch',
							),
							array(
								'package'           => 'acme',
								'repository'        => 'private-org/acme-theme',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'manual',
								'source'            => 'branch',
							),
							array(
								'package'           => '2024',
								'repository'        => 'private-org/theme-2024',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'manual',
								'source'            => 'release_asset',
							),
						),
						0,
						$limit
					),
				);
			}
		};
		$connection               = new ActivityConnection();
		$connection->read_results = array(
			array(
				(object) array(
					'id'               => '101',
					'correlation'      => str_repeat( '1', 32 ),
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'alpha-plugin/alpha.php',
					'operation'        => 'package.switch',
					'status'           => 'succeeded',
					'reason'           => 'release_enabled',
				),
				(object) array(
					'id'               => '102',
					'correlation'      => str_repeat( '2', 32 ),
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'alpha-plugin/alpha.php',
					'operation'        => 'package.install',
					'status'           => 'failed',
					'reason'           => 'installed_but_unmanaged',
				),
				(object) array(
					'id'               => '103',
					'correlation'      => str_repeat( '3', 32 ),
					'provider'         => 'gh',
					'subject_type'     => 'theme',
					'subject_identity' => 'gamma-theme',
					'operation'        => 'package.install',
					'status'           => 'incomplete',
					'stage'            => 'release_install.unconfirmed',
					'reason'           => 'installation_cleanup_failed',
				),
				(object) array(
					'id'               => '104',
					'correlation'      => str_repeat( '4', 32 ),
					'provider'         => 'gl',
					'subject_type'     => 'plugin',
					'subject_identity' => 'beta-plugin/beta.php',
					'operation'        => 'package.switch_to_branch',
					'status'           => 'succeeded',
					'reason'           => 'branch_restored',
				),
				(object) array(
					'id'               => '105',
					'correlation'      => str_repeat( '5', 32 ),
					'provider'         => 'gl',
					'subject_type'     => 'plugin',
					'subject_identity' => 'beta-plugin/beta.php',
					'operation'        => 'package.switch_to_branch',
					'status'           => 'incomplete',
					'stage'            => 'branch_switch.unconfirmed',
					'reason'           => '',
				),
			),
		);
		$directory                = sys_get_temp_dir() . '/ran-support-op-trace-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture                                 = new TemporaryDebugCapture( $directory . '/credentials.php', static fn(): int => 1700000000 );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$capture->start();
			BoosterLogger::configure_capture( $capture );
			$lock_token = '1700000000.123456789012345678901234567';
			$lines      = array(
				array(
					'Managed release mutation lock acquisition failed.',
					array(
						'operation'      => 'plugin',
						'step'           => 'return_to_branch_lock_acquire',
						'exception_code' => '17',
					),
				),
				array(
					'release adoption refused',
					array(
						'package_slug' => 'alpha-plugin',
						'provider'     => 'gh',
						'operation'    => 'release_adoption',
						'step'         => 'lock_acquire',
						'outcome_code' => 'lock_unavailable',
					),
				),
				array(
					'updater lock owner release',
					array(
						'step'      => 'updater_lock_owner_release',
						'operation' => 'deployment_attempt_99',
						'event'     => 'released',
					),
				),
				array(
					'switch readiness check',
					array(
						'event'        => 'switch_readiness_check',
						'operation'    => 'switch_readiness_check',
						'outcome_code' => 'missing_update_uri',
					),
				),
				array(
					'native release download authorized',
					array(
						'package_slug' => 'alpha-plugin',
						'provider'     => 'gh',
						'operation'    => 'release_switch',
						'step'         => 'authorize_native_download',
						'outcome_code' => 'switch_authorized',
					),
				),
				array(
					'native release mutation handoff',
					array(
						'package_slug' => 'alpha-plugin',
						'provider'     => 'gh',
						'operation'    => 'release_switch',
						'step'         => 'fence_native_mutation',
						'outcome_code' => 'admitted',
					),
				),
				array(
					'release switch completed',
					array(
						'event'        => 'release_switch',
						'package_slug' => 'alpha-plugin',
						'provider'     => 'gh',
						'operation'    => 'release_switch',
						'step'         => 'complete_provider_native_mutation',
						'outcome_code' => 'release_enabled',
					),
				),
				array(
					'release switch',
					array(
						'event'        => 'release_switch',
						'outcome_code' => 'release_enabled',
						'reason'       => 'installed',
					),
				),
				array(
					'branch archive download failed',
					array(
						'operation'    => 'return_to_branch',
						'provider'     => 'gl',
						'step'         => 'prepare_archive',
						'outcome_code' => 'archive_download_failed',
						'reason'       => 'http_5xx',
						'http_status'  => 502,
						'source_code'  => 'wp_http.http_request_failed',
					),
				),
				array(
					'attempt finished',
					array(
						'attempt_id'     => 42,
						'correlation_id' => str_repeat( 'c', 32 ),
						'operation'      => 'update',
						'transition'     => 'running->failed',
						'outcome_code'   => 'upgrader_failed',
						'branch_reason'  => 'core_wordpress_failed',
						'package_slug'   => 'beta-plugin',
						'provider'       => 'gl',
					),
				),
				array(
					'prospective release install refused',
					array(
						'step'         => 'prospective_release_admission',
						'operation'    => 'theme',
						'outcome_code' => 'release_invalid',
						'event'        => 'archive_header_missing',
						'package_slug' => 'gamma-theme',
					),
				),
				array(
					'prospective release install failed',
					array(
						'step'         => 'prospective_release_install',
						'operation'    => 'plugin',
						'outcome_code' => 'installed_but_unmanaged',
						'event'        => 'destination_exists',
						'package_slug' => 'unmanaged-prospective-canary',
					),
				),
				array(
					'package connect completed',
					array(
						'package_slug' => 'shared-dir',
						'provider'     => 'gh',
						'operation'    => 'package_connect',
						'step'         => 'link_working_copy',
						'outcome_code' => 'package_adopted',
					),
				),
				array(
					'repository branch check completed',
					array(
						'event'        => 'repository_branch_checked',
						'operation'    => 'repository_branch_check',
						'outcome_code' => 'verified',
						'package_slug' => 'acme',
						'provider'     => 'gh',
						'step'         => 'package_branch_check',
					),
				),
				array(
					'release save check completed',
					array(
						'event'        => 'release_save_checked',
						'operation'    => 'release_save_check',
						'outcome_code' => 'release_current',
						'package_slug' => 'alpha-plugin',
						'provider'     => 'gh',
						'step'         => 'package_release_check',
					),
				),
				array(
					'repository identity confirmed',
					array(
						'event'        => 'repository_identity_confirmed',
						'operation'    => 'repository_confirm',
						'outcome_code' => 'renamed',
						'package_slug' => 'beta-plugin',
						'provider'     => 'gl',
						'step'         => 'repository_confirm',
					),
				),
				array(
					'return to branch refused',
					array(
						'event'        => 'return_to_branch',
						'operation'    => 'return_to_branch',
						'outcome_code' => 'version_comparison_unavailable',
						'package_slug' => '2024',
						'provider'     => 'gh',
						'step'         => 'return_to_branch_preflight',
					),
				),
			);
			foreach ( $lines as list( $message, $context ) ) {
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

			$report = new SupportReport( new InstallationFacts( $registry ), activity: new ActivityStore( $connection ), plugins: $plugins, themes: $themes, capture: $capture, clock: static fn(): float => 1700000000.0 );
			$text   = $report->generate( array() )['text'];
			$data   = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );

			$activity = $data['sections']['activity']['data']['records'];
			self::assertSame( array( 'package.switch', 'package.install', 'package.install', 'package.switch_to_branch', 'package.switch_to_branch' ), array_column( $activity, 'operation' ) );
			self::assertSame( array( 'release_enabled', 'installed_but_unmanaged', 'installation_cleanup_failed', 'branch_restored', 'Unknown' ), array_column( $activity, 'reason' ) );
			self::assertSame( 'branch_switch.unconfirmed', $activity[4]['stage'] ?? null );
			self::assertSame( array( 'Package 1', 'Package 1', 'Package 6', 'Package 2', 'Package 2' ), array_column( $activity, 'subject' ) );

			self::assertSame( 'Included', $data['sections']['logging']['state'] );
			$entries = $data['sections']['logging']['data']['entries'];
			self::assertSame( 0, $data['sections']['logging']['data']['omitted_by_sharing_policy'] );
			self::assertCount( count( $lines ) + 1, $entries );

			self::assertSame( 'return_to_branch_lock_acquire', $entries[0]['step'] ?? null );
			self::assertSame( 'plugin', $entries[0]['operation'] ?? null );
			self::assertSame( 'lock_unavailable', $entries[1]['outcome'] ?? null );
			self::assertSame( 'Package 1', $entries[1]['package'] ?? null );
			self::assertSame( 'GitHub', $entries[1]['provider'] ?? null );
			self::assertSame( 'deployment_attempt_99', $entries[2]['operation'] ?? null );
			self::assertSame( 'released', $entries[2]['event'] ?? null );
			self::assertSame( 'missing_update_uri', $entries[3]['outcome'] ?? null );
			self::assertSame( 'switch_readiness_check', $entries[3]['operation'] ?? null );
			self::assertSame( 'switch_authorized', $entries[4]['outcome'] ?? null );
			self::assertSame( 'admitted', $entries[5]['outcome'] ?? null );
			self::assertSame( 'release switch completed', $entries[6]['message'] );
			self::assertSame( 'release_enabled', $entries[6]['outcome'] );
			self::assertSame( 'Package 1', $entries[6]['package'] ?? null );
			self::assertSame( 'installed', $entries[7]['reason'] ?? null );
			self::assertSame( 'return_to_branch', $entries[8]['operation'] ?? null );
			self::assertSame( 'Provider 1', $entries[8]['provider'] ?? null );
			self::assertSame( 'Package 2', $entries[9]['package'] ?? null );
			self::assertSame( 'running->failed', $entries[9]['transition'] ?? null );
			self::assertSame( 'core_wordpress_failed', $entries[9]['branch_reason'] ?? null );
			self::assertSame( 'archive_header_missing', $entries[10]['event'] ?? null );
			self::assertSame( 'Package 6', $entries[10]['package'] ?? null );
			self::assertSame( 'installed_but_unmanaged', $entries[11]['outcome'] ?? null );
			self::assertSame( 'Package 9', $entries[11]['package'] ?? null );
			self::assertSame( 'PackageSlug 1', $entries[12]['package'] ?? null );
			self::assertSame( 'PackageSlug 2', $entries[13]['package'] ?? null );
			self::assertSame( 'verified', $entries[13]['outcome'] ?? null );
			self::assertSame( 'release_current', $entries[14]['outcome'] ?? null );
			self::assertSame( 'renamed', $entries[15]['outcome'] ?? null );
			self::assertSame( 'Package 8', $entries[16]['package'] ?? null );
			self::assertSame( 'version_comparison_unavailable', $entries[16]['outcome'] ?? null );
			self::assertSame( 'uncertain', $entries[17]['outcome'] );
			foreach ( array( 'operation', 'event', 'transition', 'provider', 'package', 'branch_reason' ) as $dropped ) {
				self::assertArrayNotHasKey( $dropped, $entries[17] );
			}

			foreach ( array( 'alpha-plugin', 'beta-plugin', 'gamma-theme', 'shared-dir', 'acme', 'theme-2024', 'unmanaged-prospective-canary', 'private-org', 'GitLab', $lock_token, 'ghp_secretcanary', 'v9.9.9-secret-tag', 'PrivateCanaryException', '/var/www/wp-config.php' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $text );
			}
		} finally {
			BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'] );
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated capture fixture files.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture fixture directory.
			rmdir( $directory );
		}
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, string>, 3: list<string>}> */
	public static function safe_log_operation_trace_cases(): array {
		return array(
			'release switch completed'   => array(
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
			'return to branch lock fail' => array(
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
			'branch deploy transition'   => array(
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
			'unsafe fields fail closed'  => array(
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
		foreach ( $forbidden_substrings as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $encoded );
		}
	}

	/** @return array<string, string>|null */
	private function project_log_entry( string $line ): ?array {
		$directory = sys_get_temp_dir() . '/ran-support-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => 1700000000 );
			$capture->start();
			$capture->append( $line );
			$report  = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), themes: $this->empty_themes(), capture: $capture, clock: static fn (): float => 1700000000.0 ) )->generate( array() )['text'];
			$entries = json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries'];
			if ( array() === $entries ) {
				return null;
			}
			$entry = $entries[0];
			unset( $entry['timestamp'] );

			return $entry;
		} finally {
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated capture fixture files.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture fixture directory.
			rmdir( $directory );
		}
	}

	public function test_plain_text_summary_includes_closed_location_kind_and_fails_closed_on_untrusted_values(): void {
		$cases = array(
			'source and custom_dir'     => array(
				array(
					'state'                => 'healthy',
					'configuration_source' => 'constant',
					'location_kind'        => 'custom_dir',
				),
				'Storage: healthy (source=constant, location=custom_dir)',
			),
			'source and auto_default'   => array(
				array(
					'state'                => 'configured',
					'configuration_source' => 'none',
					'location_kind'        => 'auto_default',
				),
				'Storage: configured (source=none, location=auto_default)',
			),
			'source absent valid kind'  => array(
				array(
					'state'         => 'not_configured',
					'location_kind' => 'unconfigured',
				),
				'Storage: not_configured (location=unconfigured)',
			),
			'path-bearing kind omitted' => array(
				array(
					'state'                => 'healthy',
					'configuration_source' => 'constant',
					'location_kind'        => '/srv/private-canary/.ran-booster/secrets',
				),
				'Storage: healthy (source=constant)',
			),
			'unknown enum omitted'      => array(
				array(
					'state'         => 'healthy',
					'location_kind' => 'custom_outside_wp_content',
				),
				'Storage: healthy',
			),
			'non-string kind omitted'   => array(
				array(
					'state'                => 'healthy',
					'configuration_source' => 'none',
					'location_kind'        => array( '/srv/private-canary' ),
				),
				'Storage: healthy (source=none)',
			),
		);

		foreach ( $cases as $label => [ $storage_data, $expected_line ] ) {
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
			self::assertStringContainsString( $expected_line . "\n", $summary, $label );
			self::assertStringNotContainsString( 'private-canary', $summary, $label );
			self::assertStringNotContainsString( '/srv/', $summary, $label );
		}

		// End-to-end SupportReport JSON also projects effective RAN_BOOSTER_ADVISORIES in installation configuration.
		unset(
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_storage_test_options'][ \RAN\Settings\GeneralPreferenceStore::OPTION_NAME ]
		);
		$report  = new SupportReport( new InstallationFacts( new ProviderRegistry() ), themes: $this->empty_themes() );
		$decoded = json_decode( $report->generate( array( 'state' => 'healthy' ) )['text'], true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'Enabled; source=default', $decoded['sections']['installation']['data']['configuration']['RAN_BOOSTER_ADVISORIES'] ?? null );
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
				return '8.4.6'; }
		};
	}

	/** @return array{completed_at:float,implementation:string,credential_selected:bool,repository_selected:bool,partial:bool,partial_reason:?string,results:list<array{status:string,code:string,message:string,remediation:string}>} */
	private function diagnostic_run(): array {
		return array(
			'completed_at'        => 1000.0,
			'implementation'      => str_repeat( 'a', 64 ),
			'credential_selected' => true,
			'repository_selected' => true,
			'partial'             => true,
			'partial_reason'      => 'provider_unavailable',
			'results'             => array(
				array(
					'status'      => 'fail',
					'code'        => 'gh.repository.denied',
					'message'     => 'private-diagnostic-prose-canary',
					'remediation' => 'private-remediation-canary',
				),
			),
		);
	}

	private function empty_themes(): ThemeRepository {
		return new class() extends ThemeRepository {
			/** @phpstan-pure */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- This empty source has no records regardless of the caller's remaining bound.
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array(),
				);
			}
		};
	}
}
