<?php
/**
 * Unit tests for TroubleshootingService bounded sweeps, retention, and failure logging.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use Closure;
use RAN\Activity\ActivityStore;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Tests\Activity\ActivityConnection;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\Webhook\WebhookStateStore;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;

require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/DiagnosticRunMemory.php';
require_once __DIR__ . '/DiagnosticRunFixture.php';

final class TroubleshootingServiceTest extends TestCase {

	public function test_installation_context_is_one_passive_snapshot_shared_with_the_report(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$provider                  = new TroubleshootingProviderFixture( 'gh', static fn (): array => array() );
		$service                   = $this->service( $provider );
		$form                      = $service->form_payload();
		$provider->reject_metadata = true;
		$form['core_self_update']  = array(
			'requested_mode' => 'auto',
			'effective_mode' => 'disabled',
			'reason'         => 'source_installation',
			'last_check'     => 0,
			'next_check'     => 1,
			'marker_version' => '1.0.0-beta.1',
		);
		$payload                   = $service->with_installation_context( $form );
		self::assertSame( 0, $provider->runs );
		self::assertFalse( $payload['ran'] );
		self::assertSame( $form['core_self_update'], $payload['core_self_update'] );
		self::assertArrayNotHasKey( 'GitHub provider', $payload['installation_details'] );
		self::assertSame( '1970-01-01T00:00:00+00:00', $payload['installation_details']['Core updates']['Last check (UTC)'] );
		foreach ( $payload['installation_details'] as $heading => $rows ) {
			self::assertStringContainsString( "\n" . $heading . "\n", $payload['report'] );
			foreach ( $rows as $label => $value ) {
				self::assertStringContainsString( $label . ': ' . $value, $payload['report'] );
			}
		}
		self::assertStringContainsString( 'Local declarations only;', $payload['report'] );
		self::assertStringContainsString( "Diagnostic checks\nNot run", $payload['report'] );
		self::assertSame( $payload, $service->with_installation_context( $payload ) );
		$form['ran']            = true;
		$form['results']        = array( $this->diagnostic_result( 'local.snapshot' )->to_array() );
		$form['partial']        = true;
		$form['partial_reason'] = 'provider_unavailable';
		$ran                    = $service->with_installation_context( $form );
		self::assertStringContainsString( 'Partial: yes', $ran['report'] );
		self::assertStringContainsString( '[pass] local.snapshot | The check completed safely.', $ran['report'] );
		self::assertSame( $payload['installation_details'], $ran['installation_details'] );
	}

	public function test_the_real_bitbucket_and_github_provider_identities_and_core_update_values_are_shown(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		foreach ( array( array( 'bb', 'Bitbucket' ), array( 'gh', 'GitHub' ) ) as $identity ) {
			$provider                  = new TroubleshootingProviderFixture( $identity[0], static fn (): array => array() );
			$service                   = $this->service( $provider );
			$form                      = $service->form_payload();
			$form['selected_provider'] = $identity[0];
			$form['providers']         = array( $identity[0] => $identity[1] );
			$form['core_self_update']  = array(
				'installed_version' => '1.0.0-beta.45',
				'requested_mode'    => 'auto',
				'effective_mode'    => 'enabled',
				'reason'            => 'release_marker_missing_or_invalid',
				'updater_state'     => 'idle',
				'updater_code'      => 'check_failed',
				'offered_version'   => '1.0.0-beta.46',
				'marker_version'    => '1.0.0-beta.45+build.7',
				'marker_commit'     => str_repeat( 'ab', 20 ),
			);
			$rows                      = $service->with_installation_context( $form )['installation_details'];
			self::assertSame( $identity[1], $rows['Diagnostic Git provider']['Git provider'] );
			self::assertSame( $identity[0], $rows['Diagnostic Git provider']['Git provider code'] );
			self::assertSame( '1.0.0-beta.45', $rows['Core updates']['Installed version'] );
			self::assertSame( 'release_marker_missing_or_invalid', $rows['Core updates']['Policy reason'] );
			self::assertSame( '1.0.0-beta.46', $rows['Core updates']['Offered version'] );
			self::assertSame( '1.0.0-beta.45+build.7', $rows['Core updates']['Marker version'] );
			self::assertSame( str_repeat( 'ab', 20 ), $rows['Core updates']['Marker commit'] );
			foreach ( array(
				'Requested mode' => 'auto',
				'Effective mode' => 'enabled',
				'Updater state'  => 'idle',
				'Updater code'   => 'check_failed',
			) as $label => $value ) {
				self::assertSame( $value, $rows['Core updates'][ $label ] );
			}
		}
	}

	public function test_composer_dev_versions_follow_the_version_grammar(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$service = $this->service();
		foreach ( array(
			'dev-main'      => true,
			'1.0.x-dev'     => true,
			'2.1-dev'       => true,
			'dev-'          => false,
			'dev-feature/x' => false,
			'1.0.x'         => false,
		) as $version => $shown ) {
			$form                     = $service->form_payload();
			$form['core_self_update'] = array( 'installed_version' => $version );
			$rows                     = $service->with_installation_context( $form )['installation_details']['Core updates'];
			self::assertSame( $shown ? $version : 'Unavailable', $rows['Installed version'], (string) $version );
		}
	}

	/** @return array<string, array{string}> */
	public static function hostile_declared_values(): array {
		return array(
			'token prefix'      => array( 'ghp_abcdefghijklmnop1234' ),
			'fine grained'      => array( 'github_pat_abcdefghijklmnop1234' ),
			'url'               => array( 'https://example.test/x' ),
			'path'              => array( '/srv/private/config.php' ),
			'windows path'      => array( 'C:\\private\\config.php' ),
			'header'            => array( 'Authorization: Bearer Abcdefgh12345678' ),
			'markup'            => array( '<b>x</b>' ),
			'long opaque run'   => array( str_repeat( 'a', 41 ) ),
			'mixed case run'    => array( 'Ab3dEf9hIjKlMnOpQrStUvWxYz0123456789' ),
			'newline'           => array( "ok\nline" ),
			'foreign namespace' => array( 'Evil\\Thing' ),
			'token class'       => array( 'RAN\\ghp_abcdefghijklmnop1234' ),
			'empty'             => array( '' ),
			'oversized'         => array( str_repeat( 'a-', 100 ) ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'hostile_declared_values' )]
	public function test_hostile_declared_values_are_unavailable_in_every_installation_field( string $hostile ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$service                   = $this->service();
		$form                      = $service->form_payload();
		$form['core_self_update']  = array_fill_keys( array( 'installed_version', 'requested_mode', 'effective_mode', 'reason', 'updater_state', 'updater_code', 'offered_version', 'marker_version', 'marker_commit' ), $hostile );
		$form['selected_provider'] = $hostile;
		$form['providers']         = array( $hostile => $hostile );
		$payload                   = $service->with_installation_context( $form );
		$details                   = $payload['installation_details'];
		foreach ( array( 'Git provider', 'Git provider code' ) as $label ) {
			self::assertSame( 'Unavailable', $details['Diagnostic Git provider'][ $label ], $label );
		}
		foreach ( array( 'Installed version', 'Requested mode', 'Effective mode', 'Policy reason', 'Updater state', 'Updater code', 'Offered version', 'Marker version', 'Marker commit' ) as $label ) {
			self::assertSame( 'Unavailable', $details['Core updates'][ $label ], $label );
		}
	}

	public function test_operator_check_context_projects_only_safe_recorded_values(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$provider                 = new TroubleshootingProviderFixture( 'gh', static fn (): array => array() );
		$service                  = $this->service( $provider );
		$form                     = $service->form_payload();
		$form['core_self_update'] = array(
			'last_successful_check' => 1699999000,
			'last_check_outcome'    => 'failed',
			'last_check_code'       => 'check_failed',
			'check_cooldown_until'  => 1700000300,
			'next_check'            => 1700001000,
		);
		$rows                     = $service->with_installation_context( $form )['installation_details']['Core updates'];
		self::assertSame( gmdate( 'c', 1699999000 ), $rows['Last successful operator check (UTC)'] );
		self::assertSame( 'failed', $rows['Last operator check outcome'] );
		self::assertSame( 'check_failed', $rows['Last operator check code'] );
		self::assertSame( gmdate( 'c', 1700000300 ), $rows['Operator check cooldown until (UTC)'] );
		self::assertSame( gmdate( 'c', 1700001000 ), $rows['Next check (UTC)'] );
		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			$form['core_self_update']['last_check_outcome'] = $outcome;
			self::assertSame( $outcome, $service->with_installation_context( $form )['installation_details']['Core updates']['Last operator check outcome'] );
		}
		$form['core_self_update'] = array(
			'last_successful_check' => 0,
			'check_cooldown_until'  => 253402300800,
			'last_check_outcome'    => 'injected',
			'last_check_code'       => '/private/path',
		);
		$payload                  = $service->with_installation_context( $form );
		foreach ( array( 'Last successful operator check (UTC)', 'Operator check cooldown until (UTC)', 'Last operator check outcome', 'Last operator check code' ) as $label ) {
			self::assertSame( 'Unavailable', $payload['installation_details']['Core updates'][ $label ] );
		}
		self::assertStringNotContainsString( '/private/path', $payload['report'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_installation_context_rejects_unsafe_claims_and_never_serializes_raw_state(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$service               = $this->service();
		$form                  = $service->form_payload();
		$form['credential_id'] = 'credential-private-canary';
		$form['repository']    = 'private-owner/private-repository';
		$unsafe_values         = array( '/srv/private-path-canary/config.php', 'C:\\private-path-canary\\config.php', 'Authorization: Bearer Canary12345678', 'Cookie: private=canary', 'Bearer Private12token34canary', 'github_pat_privatecanary', '<b>html-canary</b>', "line\ncontrol-canary", str_repeat( 'oversize-canary', 40 ), new \stdClass(), array( 'raw-secret-canary' ) );
		foreach ( $unsafe_values as $unsafe ) {
			$form['core_self_update']  = array(
				'reason'     => $unsafe,
				'last_check' => '123456',
				'next_check' => -1,
				'secret'     => 'core-secret-canary',
			);
			$form['providers']['gh']   = 'Authorization: Bearer Canary12345678';
			$form['selected_provider'] = 'gh';
			$payload                   = $service->with_installation_context( $form );
			self::assertSame( 'Unavailable', $payload['installation_details']['Diagnostic Git provider']['Git provider'] );
			self::assertSame( 'Unavailable', $payload['installation_details']['Core updates']['Policy reason'] );
			self::assertStringNotContainsString( 'canary', $payload['report'] );
			self::assertStringNotContainsString( 'private-owner/private-repository', $payload['report'] );
			self::assertSame( $payload['report'], $service->with_installation_context( $payload )['report'] );
		}
	}

	public function test_missing_provider_remains_explicit_in_context(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$service = new TroubleshootingService( new TroubleshootingLocalFixture( array() ), new ProviderRegistry() );
		$payload = $service->with_installation_context( $service->form_payload() );
		self::assertSame( 'Unavailable', $payload['installation_details']['Diagnostic Git provider']['Git provider'] );
		self::assertFalse( $payload['ran'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_activity_captures_actor_before_provider_work(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$connection                                       = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options']          = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_package_operation_user_id'] = 17;
		$provider = new TroubleshootingProviderFixture(
			'gh',
			static function (): array {
				$GLOBALS['ran_booster_package_operation_user_id'] = 29;
				return array();
			}
		);
		$service  = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $provider ) ), activity: new ActivityStore( $connection ) );
		$service->diagnose( 'gh', null, null );
		self::assertSame( 17, $connection->inserted[0]['actor'] );
		self::assertSame( 29, get_current_user_id() );
	}

	public function test_activity_uses_registered_metadata_without_calling_provider_again(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection                              = new ActivityConnection();
		$provider                                = new TroubleshootingProviderFixture( 'gh', static fn (): array => array() );
		$registry                                = new ProviderRegistry( array( $provider ) );
		$provider->reject_metadata               = true;
		$service                                 = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), $registry, activity: new ActivityStore( $connection ) );
		$payload                                 = $service->diagnose( 'gh', null, null );
		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $provider->runs );
		self::assertSame( 'gh', $connection->inserted[0]['provider'] );
		self::assertSame( 'gh', $connection->inserted[0]['subject_identity'] );
		unset( $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_activity_records_status_counts_without_locator_credentials_or_exception(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$provider                                = new TroubleshootingProviderFixture(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'warning', 'gh.warning', 'Configuration needs attention.', 'Review configuration.' ),
				new ProviderDiagnosticResult( 'not_configured', 'gh.missing', 'Not configured.', 'Configure the provider.' ),
				new ProviderDiagnosticResult( 'fail', 'gh.failed', 'Remote check failed.', 'Try again.', new \RuntimeException( 'private-exception-canary' ) ),
			)
		);
		$service                                 = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $provider ) ), activity: new ActivityStore( $connection ) );
		$payload                                 = $service->diagnose( 'gh', 'credential-canary', 'private-owner/private-repository' );
		self::assertCount( 8, $payload['results'] );
		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $provider->runs );
		self::assertCount( 1, $connection->inserted );
		self::assertSame( 'provider', $connection->inserted[0]['subject_type'] );
		self::assertNull( $connection->inserted[0]['adoption_token'] );
		$writes = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE ' ) ) );
		self::assertCount( 1, $writes );
		self::assertSame( 'failed', $writes[0]['args'][0] );
		self::assertSame( 'diagnostics.failed', $writes[0]['args'][1] );
		self::assertSame(
			array(
				'diagnostic_failed'         => 1,
				'diagnostic_not_configured' => 1,
				'diagnostic_passed'         => 5,
				'diagnostic_warning'        => 1,
				'partial_reason'            => null,
			),
			json_decode( (string) $writes[0]['args'][4], true, flags: JSON_THROW_ON_ERROR )
		);
		$recorded = json_encode( array( $connection->prepared, $connection->inserted ), JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect every persisted scalar in a WordPress-free privacy regression.
		foreach ( array( 'private-exception-canary', 'credential-canary', 'private-owner/private-repository', 'Remote check failed.' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $recorded );
		}
		unset( $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_partial_and_failed_storage_leave_diagnostic_budget_and_payload_unchanged(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$provider                                = new TroubleshootingProviderFixture(
			'gh',
			static function ( ProviderDiagnosticRequest $request ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					$request->claim_remote_call();
				}
				return array();
			}
		);
		$service                                 = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $provider ) ), activity: new ActivityStore( $connection ) );
		$payload                                 = $service->diagnose( 'gh', null, null );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		$writes = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE ' ) ) );
		self::assertSame( 'diagnostics.partial', $writes[0]['args'][1] );
		self::assertStringContainsString( 'remote_calls_exhausted', (string) $writes[0]['args'][4] );
		$connection->fail_insert = true;
		self::assertSame( $payload, $service->diagnose( 'gh', null, null ) );
		self::assertSame( 2, $provider->runs );
		unset( $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_warning_and_not_configured_remain_distinct_from_passed(): void {
		foreach ( array(
			'pass'           => array( 'succeeded', 'diagnostics.passed' ),
			'warning'        => array( 'rejected', 'diagnostics.warning' ),
			'not_configured' => array( 'skipped', 'diagnostics.not_configured' ),
		) as $result_status => $expected ) {
			$connection                              = new ActivityConnection();
			$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
			$provider                                = new TroubleshootingProviderFixture( 'gh', static fn (): array => array( new ProviderDiagnosticResult( $result_status, 'gh.check', 'The check completed.', 'Review configuration.' ) ) );
			$service                                 = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $provider ) ), activity: new ActivityStore( $connection ) );
			$service->diagnose( 'gh', null, null );
			$writes = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE ' ) ) );
			self::assertSame( $expected, array_slice( $writes[0]['args'], 0, 2 ) );
			self::assertSame( '', $writes[0]['args'][2] );
		}
		unset( $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_passive_form_and_unexpected_failure_preserve_execution_boundary(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$exception                               = new \RuntimeException( 'unexpected-private-canary' );
		$local                                   = new TroubleshootingLocalFixture(
			$this->local_results(),
			on_run: static function () use ( $exception ): void {
				throw $exception;
			}
		);
		$provider                                = new TroubleshootingProviderFixture( 'gh', static fn (): array => array() );
		$service                                 = new TroubleshootingService( $local, new ProviderRegistry( array( $provider ) ), activity: new ActivityStore( $connection ) );
		self::assertFalse( $service->form_payload()['ran'] );
		self::assertCount( 0, $connection->inserted );
		try {
			$service->diagnose( 'gh', null, null );
			self::fail( 'Existing diagnostic exception must propagate.' );
		} catch ( \RuntimeException $caught ) {
			self::assertSame( $exception, $caught );
		}
		$writes = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE ' ) ) );
		self::assertSame( array(), $writes );
		self::assertSame( 'incomplete', $connection->inserted[0]['status'] );
		self::assertSame( 0, $provider->runs );
		unset( $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_missing_provider_with_activity_still_returns_local_diagnostics(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$service                                 = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry(), activity: new ActivityStore( $connection ) );
		$payload                                 = $service->diagnose( 'unknown-provider', null, null );
		self::assertSame( 'provider_unavailable', $payload['partial_reason'] );
		self::assertNotEmpty( $payload['results'] );
		self::assertSame( array(), $connection->inserted );
	}

	public function test_form_payload_uses_safe_credential_labels_without_running_local_or_provider_checks(): void {
		$local    = new TroubleshootingLocalFixture( $this->local_results() );
		$provider = new TroubleshootingProviderFixture( 'gh', static fn(): array => array() );
		$secrets  = new TroubleshootingSecretsFixture(
			array(
				'gh' => array(
					'id'            => 'site-private',
					'provider'      => 'gh',
					'kind'          => 'fixture',
					'source'        => 'file',
					'immutable'     => false,
					'configured'    => true,
					'self_destruct' => false,
					'destroy_on'    => null,
					'label'         => 'Site private access',
					'configuration' => array( 'account' => 'configuration-canary' ),
					'secret'        => 'secret-canary',
				),
			)
		);
		$payload  = ( new TroubleshootingService( $local, new ProviderRegistry( array( $provider ) ), null, $secrets ) )->form_payload();

		self::assertFalse( $payload['ran'] );
		self::assertSame( array( 'gh' => 'GitHub fixture' ), $payload['providers'] );
		self::assertSame(
			array(
				'gh' => array(
					array(
						'id'    => 'site-private',
						'label' => 'Site private access',
					),
				),
			),
			$payload['credentials']
		);
		self::assertArrayNotHasKey( 'configuration', $payload['credentials']['gh'][0] );
		self::assertArrayNotHasKey( 'secret', $payload['credentials']['gh'][0] );
		self::assertSame( 0, $local->runs );
		self::assertSame( 0, $provider->runs );
	}

	public function test_runs_only_the_selected_provider_and_preserves_deterministic_order(): void {
		$selected = new TroubleshootingProviderFixture(
			'gh',
			fn(): array => array( $this->diagnostic_result( 'gh.connectivity' ), $this->diagnostic_result( 'gh.credential' ) )
		);
		$idle     = new TroubleshootingProviderFixture( 'bb', static fn(): array => array() );
		$service  = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $selected, $idle ) )
		);

		$payload = $service->diagnose( 'gh', 'private-profile', 'owner/repository' );

		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $selected->runs );
		self::assertSame( 0, $idle->runs );
		self::assertSame(
			array( 'local.one', 'local.two', 'local.three', 'local.four', 'local.five', 'gh.connectivity', 'gh.credential' ),
			array_column( $payload['results'], 'code' )
		);
		self::assertStringNotContainsString( 'private-profile', $payload['report'] );
		self::assertStringNotContainsString( 'owner/repository', $payload['report'] );
	}

	public function test_invalid_provider_still_returns_all_local_rows_and_safe_partial_state(): void {
		$payload = $this->service()->diagnose( 'unknown-provider', null, null );

		self::assertTrue( $payload['partial'] );
		self::assertSame( 'provider_unavailable', $payload['partial_reason'] );
		self::assertCount( 5, $payload['results'] );
		self::assertSame( '', $payload['selected_provider'] );
	}

	public function test_malformed_bounded_input_returns_local_rows_and_does_not_run_provider(): void {
		$provider = new TroubleshootingProviderFixture( 'gh', static fn(): array => array() );
		$service  = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $provider ) )
		);

		$payload = $service->diagnose( 'gh', str_repeat( 'a', 129 ), null );

		self::assertSame( 'provider_results_invalid', $payload['partial_reason'] );
		self::assertCount( 5, $payload['results'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_local_partial_stops_before_provider_work(): void {
		$provider = new TroubleshootingProviderFixture( 'gh', static fn(): array => array() );
		$service  = new TroubleshootingService(
			new TroubleshootingLocalFixture( array( $this->diagnostic_result( 'local.multisite' ) ), true ),
			new ProviderRegistry( array( $provider ) )
		);

		$payload = $service->diagnose( 'gh', null, null );

		self::assertSame( 'local_incomplete', $payload['partial_reason'] );
		self::assertCount( 1, $payload['results'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_deadline_starts_before_local_checks_and_returns_explicit_partial_results(): void {
		$now      = 0.0;
		$provider = new TroubleshootingProviderFixture( 'gh', static fn(): array => array() );
		$local    = new TroubleshootingLocalFixture(
			$this->local_results(),
			false,
			static function () use ( &$now ): void {
				$now = 11.0;
			}
		);
		$service  = new TroubleshootingService(
			$local,
			new ProviderRegistry( array( $provider ) ),
			static function () use ( &$now ): float {
				return $now;
			}
		);

		$payload = $service->diagnose( 'gh', null, null );

		self::assertSame( 'deadline_exhausted', $payload['partial_reason'] );
		self::assertCount( 5, $payload['results'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_caught_sixth_claim_is_recorded_as_remote_budget_exhaustion(): void {
		$provider = new TroubleshootingProviderFixture(
			'gh',
			function ( ProviderDiagnosticRequest $request ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					try {
						$request->claim_remote_call();
					} catch ( \Throwable ) {
						// Provider deliberately translates its failed sixth claim into a result.
						self::assertSame( 5, $request->get_remote_calls() );
					}
				}

				return array( $this->diagnostic_result( 'gh.connectivity' ) );
			}
		);
		$payload  = $this->service( $provider )->diagnose( 'gh', null, null );

		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		self::assertCount( 6, $payload['results'] );
	}

	public function test_recorded_budget_failure_outranks_a_later_provider_exception(): void {
		$provider = new TroubleshootingProviderFixture(
			'gh',
			static function ( ProviderDiagnosticRequest $request ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					try {
						$request->claim_remote_call();
					} catch ( \Throwable ) {
						throw new \RuntimeException( 'provider exception canary' );
					}
				}

				return array();
			}
		);
		$payload  = $this->service( $provider )->diagnose( 'gh', null, null );

		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		self::assertStringNotContainsString( 'canary', $payload['report'] );
	}

	public function test_provider_output_is_clamped_without_displacing_local_rows(): void {
		$provider = new TroubleshootingProviderFixture(
			'gh',
			fn(): array => array(
				$this->diagnostic_result( 'gh.one' ),
				$this->diagnostic_result( 'gh.two' ),
				$this->diagnostic_result( 'gh.three' ),
				$this->diagnostic_result( 'gh.four' ),
			)
		);
		$payload  = $this->service( $provider )->diagnose( 'gh', null, null );

		self::assertSame( 'result_limit_exhausted', $payload['partial_reason'] );
		self::assertCount( 8, $payload['results'] );
		self::assertSame( $this->local_codes(), array_slice( array_column( $payload['results'], 'code' ), 0, 5 ) );
	}

	public function test_wrong_prefix_and_duplicate_provider_results_are_safely_rejected(): void {
		foreach (
			array(
				array( $this->diagnostic_result( 'bb.wrong' ) ),
				array( $this->diagnostic_result( 'gh.same' ), $this->diagnostic_result( 'gh.same' ) ),
				array( 'not-a-result' ),
			) as $provider_results
		) {
			$provider = new TroubleshootingProviderFixture( 'gh', static fn(): array => $provider_results );
			$payload  = $this->service( $provider )->diagnose( 'gh', null, null );

			self::assertSame( 'provider_results_invalid', $payload['partial_reason'] );
			self::assertSame( $this->local_codes(), array_slice( array_column( $payload['results'], 'code' ), 0, 5 ) );
		}
	}

	public function test_optional_webhook_readiness_uses_only_the_final_available_slot_and_shares_deadline(): void {
		$now      = 0.0;
		$provider = new TroubleshootingWebhookProviderFixture(
			'gh',
			fn(): array => array( $this->diagnostic_result( 'gh.connectivity' ), $this->diagnostic_result( 'gh.credential' ) ),
			function () use ( &$now ): ProviderDiagnosticResult {
				$now = 11.0;

				return $this->diagnostic_result( 'gh.webhook' );
			}
		);
		$service  = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $provider ) ),
			static function () use ( &$now ): float {
				return $now;
			}
		);

		$payload = $service->diagnose( 'gh', null, null );

		self::assertCount( 8, $payload['results'] );
		self::assertSame( 'gh.webhook', $payload['results'][7]['code'] );
		self::assertSame( 'deadline_exhausted', $payload['partial_reason'] );
		self::assertSame( 1, $provider->readiness_runs );
	}

	public function test_provider_rows_returned_after_deadline_are_discarded_but_local_rows_remain(): void {
		$now      = 0.0;
		$provider = new TroubleshootingProviderFixture(
			'gh',
			function () use ( &$now ): array {
				$now = 11.0;

				return array( $this->diagnostic_result( 'gh.late' ) );
			}
		);
		$service  = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $provider ) ),
			static function () use ( &$now ): float {
				return $now;
			}
		);

		$payload = $service->diagnose( 'gh', null, null );

		self::assertSame( 'deadline_exhausted', $payload['partial_reason'] );
		self::assertSame( $this->local_codes(), array_column( $payload['results'], 'code' ) );
	}

	public function test_webhook_readiness_is_not_called_when_provider_rows_fill_the_result_limit(): void {
		$provider = new TroubleshootingWebhookProviderFixture(
			'gh',
			fn(): array => array(
				$this->diagnostic_result( 'gh.one' ),
				$this->diagnostic_result( 'gh.two' ),
				$this->diagnostic_result( 'gh.three' ),
			),
			fn(): ProviderDiagnosticResult => $this->diagnostic_result( 'gh.webhook' )
		);

		$payload = $this->service( $provider )->diagnose( 'gh', null, null );

		self::assertFalse( $payload['partial'] );
		self::assertCount( 8, $payload['results'] );
		self::assertSame( 0, $provider->readiness_runs );
	}

	public function test_retained_webhook_rejection_does_not_crowd_out_webhook_readiness_or_bleed_across_providers(): void {
		$storage  = array(
			'exists' => false,
			'value'  => array(),
		);
		$store    = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;

				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
		$provider = new TroubleshootingWebhookProviderFixture(
			'gh',
			fn(): array => array( $this->diagnostic_result( 'gh.connectivity' ), $this->diagnostic_result( 'gh.credential' ) ),
			fn(): ProviderDiagnosticResult => $this->diagnostic_result( 'gh.webhook' )
		);
		$service  = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results(), webhook_state: $store ),
			new ProviderRegistry( array( $provider ) )
		);

		// A rejection recorded for another provider (bb) does not appear or consume a slot when diagnosing gh.
		$store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:00Z' );
		$other_provider_payload = $service->diagnose( 'gh', null, null );
		self::assertFalse( $other_provider_payload['partial'] );
		self::assertCount( 8, $other_provider_payload['results'] );
		self::assertSame( 1, $provider->readiness_runs );
		self::assertSame( 'gh.webhook', $other_provider_payload['results'][7]['code'] );
		self::assertNotContains( 'local.webhook_intake.rejected', array_column( $other_provider_payload['results'], 'code' ) );

		// A rejection recorded for gh itself still preserves the slot for diagnose_webhook_readiness().
		$store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:05:00Z' );
		$payload = $service->diagnose( 'gh', null, null );
		self::assertFalse( $payload['partial'] );
		self::assertSame( 2, $provider->readiness_runs );
		self::assertContains( 'gh.webhook', array_column( $payload['results'], 'code' ) );
		self::assertContains( 'local.webhook_intake.rejected', array_column( $payload['results'], 'code' ) );
		self::assertCount( 9, $payload['results'] );

		// A newer verified delivery clears the rejection so Diagnostics returns to the 8-row set.
		$store->record_verified( 'gh', '4001', '2026-09-03T10:06:00Z', 'owner_hook' );
		$cleared_payload = $service->diagnose( 'gh', null, null );
		self::assertFalse( $cleared_payload['partial'] );
		self::assertCount( 8, $cleared_payload['results'] );
		self::assertSame( 3, $provider->readiness_runs );
		self::assertNotContains( 'local.webhook_intake.rejected', array_column( $cleared_payload['results'], 'code' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_retained_server_results_survive_navigation_without_repeating_diagnostics(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$memory                                   = new DiagnosticRunMemory();
		$runs                                     = new DiagnosticRunFixture( $memory );
		$runs->time                               = microtime( true ) + 10.0;
		$provider                                 = new TroubleshootingProviderFixture(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'fail', 'gh.credential.invalid', 'Private project prose canary.', 'Contact the private person canary.' ),
				new ProviderDiagnosticResult( 'warning', 'gh.privatecanary', 'Private repository prose canary.', 'Review private ref canary.' ),
			)
		);
		$second                                   = new TroubleshootingProviderFixture(
			'bb',
			static function ( ProviderDiagnosticRequest $request ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					$request->claim_remote_call();
				}
				return array();
			}
		);
		$registry                                 = new ProviderRegistry( array( $provider, $second ) );
		$local                                    = new TroubleshootingLocalFixture( $this->local_results() );
		$service                                  = new TroubleshootingService( $local, $registry, retained_runs: $runs );
		$immediate                                = $service->diagnose( 'gh', 'credential-canary', 'private-owner/private-repository' );
		self::assertSame( true, $immediate['retention_available'] ?? null );
		self::assertSame( 'Private project prose canary.', $immediate['results'][5]['message'] );
		$partial = $service->diagnose( 'bb', null, null );
		self::assertSame( 'remote_calls_exhausted', $partial['partial_reason'] );
		self::assertSame( true, $partial['retention_available'] ?? null );
		self::assertCount( 2, $runs->available()['runs'] );
		self::assertSame( 'fail', $runs->available()['runs'][0]['results'][5]['status'] );
		self::assertSame( 'provider.check', $runs->available()['runs'][0]['results'][6]['code'] );
		$reloaded       = new DiagnosticRunFixture( $memory );
		$reloaded->time = $runs->time;
		$report         = new SupportReport( new InstallationFacts( $registry ), $reloaded );
		$navigation     = new TroubleshootingService( $local, $registry, retained_runs: $reloaded, support_report: $report );
		$captured       = $navigation->generate_support_report( array() );
		$data           = json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['retained'];
		self::assertSame( 'Included', $data['state'] );
		self::assertSame( 'gh.credential.invalid', $data['runs'][0]['results'][5]['code'] );
		self::assertTrue( $data['runs'][0]['credential_selected'] );
		self::assertTrue( $data['runs'][1]['partial'] );
		self::assertSame( 'remote_calls_exhausted', $data['runs'][1]['partial_reason'] );
		self::assertIsString( $memory->raw );
		foreach ( array( 'canary', 'private-owner/private-repository', 'gh.privatecanary' ) as $private ) {
			self::assertStringNotContainsString( $private, $memory->raw );
			self::assertStringNotContainsString( $private, $captured['text'] );
		}
		self::assertSame( 2, $provider->runs );
		self::assertSame( 2, $second->runs );
		self::assertSame( 2, $local->runs );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_support_capture_runs_each_admitted_provider_without_selection_or_retention(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$requests                                 = array();
		$first                                    = new TroubleshootingProviderFixture(
			'gh',
			function ( ProviderDiagnosticRequest $request ) use ( &$requests ): array {
				$requests[] = $request;
				return array( $this->diagnostic_result( 'gh.basic' ) );
			}
		);
		$second                                   = new TroubleshootingProviderFixture(
			'bb',
			function ( ProviderDiagnosticRequest $request ) use ( &$requests ): array {
				$requests[] = $request;
				return array( $this->diagnostic_result( 'bb.basic' ) );
			}
		);
		$memory                                   = new DiagnosticRunMemory();
		$runs                                     = new DiagnosticRunFixture( $memory );
		$local                                    = new TroubleshootingLocalFixture( $this->local_results() );
		$registry                                 = new ProviderRegistry( array( $first, $second ) );
		$service                                  = new TroubleshootingService( $local, $registry, retained_runs: $runs, support_report: new SupportReport( new InstallationFacts( $registry ), $runs ) );

		$report = $service->generate_support_report( array() )['text'];

		self::assertSame( 1, $local->support_runs );
		self::assertSame( 1, $first->runs );
		self::assertSame( 1, $second->runs );
		self::assertCount( 2, $requests );
		foreach ( $requests as $request ) {
			self::assertNull( $request->get_credential_id() );
			self::assertNull( $request->get_repository() );
		}
		self::assertNull( $memory->raw );
		$data = json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['fresh'];
		self::assertSame( 'completed', $data['state'] );
		self::assertEqualsCanonicalizing( array( 'GitHub', 'Bitbucket Cloud' ), array_column( $data['providers'], 'provider' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_support_capture_stops_after_local_partial_and_exports_provider_failure_states(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$provider                                 = new TroubleshootingProviderFixture( 'gh', static fn(): array => throw new \RuntimeException( 'provider-private-canary' ) );
		$registry                                 = new ProviderRegistry( array( $provider ) );
		$local                                    = new TroubleshootingLocalFixture( array( $this->diagnostic_result( 'local.partial' ) ), true );
		$service                                  = new TroubleshootingService( $local, $registry, support_report: new SupportReport( new InstallationFacts( $registry ) ) );
		$report                                   = $service->generate_support_report( array() )['text'];
		self::assertSame( 1, $local->support_runs );
		self::assertSame( 0, $provider->runs );
		self::assertSame( 'local_incomplete', json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['fresh']['state'] );
		self::assertSame( array(), json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['fresh']['providers'] );
		self::assertContains( 'local_incomplete', json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['coverage_reasons'] );

		$local   = new TroubleshootingLocalFixture( $this->local_results() );
		$service = new TroubleshootingService( $local, $registry, support_report: new SupportReport( new InstallationFacts( $registry ) ) );
		$report  = $service->generate_support_report( array() )['text'];
		self::assertSame( 'provider_unavailable', json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['fresh']['providers'][0]['state'] );
		self::assertContains( 'provider_unavailable', json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['coverage_reasons'] );
		self::assertStringNotContainsString( 'provider-private-canary', $report );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_fresh_support_diagnostics_logs_unexpected_throws_without_leaking_secrets(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$directory                                = sys_get_temp_dir() . '/ran-fresh-support-logs-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn(): int => 1700000000 );
		try {
			$capture->start();
			BoosterLogger::configure_capture( $capture );

			$throwing_local = new class( $this->local_results() ) extends TroubleshootingLocalFixture {
				public function diagnose_for_support_report(): array {
					++$this->support_runs;
					throw new \RuntimeException( 'local-secret-canary /var/www/wp-config.php ghp_secret1234567890', 77 );
				}
			};
			$provider       = new TroubleshootingProviderFixture(
				'gh',
				static fn(): array => throw new \RuntimeException( 'provider-secret-canary Authorization: Bearer token123', 88 )
			);
			$registry       = new ProviderRegistry( array( $provider ) );

			$local_service = new TroubleshootingService(
				$throwing_local,
				$registry,
				support_report: new SupportReport( new InstallationFacts( $registry ), capture: $capture, clock: static fn(): float => 1700000000.0 )
			);
			$local_report  = $local_service->generate_support_report( array() )['text'];
			$local_decoded = json_decode( $local_report, true, 512, JSON_THROW_ON_ERROR );
			self::assertSame( 'local_incomplete', $local_decoded['sections']['diagnostics']['data']['fresh']['state'] );
			self::assertSame( 0, $provider->runs );

			$local_entries = $local_decoded['sections']['logging']['data']['entries'];
			self::assertCount( 1, $local_entries );
			self::assertSame( 'local diagnostic operation failed', $local_entries[0]['message'] );
			self::assertSame( 'support_report_local_diagnostics', $local_entries[0]['step'] ?? null );
			self::assertSame( '77', $local_entries[0]['cause'] );

			$provider_service = new TroubleshootingService(
				new TroubleshootingLocalFixture( $this->local_results() ),
				$registry,
				support_report: new SupportReport( new InstallationFacts( $registry ), capture: $capture, clock: static fn(): float => 1700000000.0 )
			);
			$provider_report  = $provider_service->generate_support_report( array() )['text'];
			$provider_decoded = json_decode( $provider_report, true, 512, JSON_THROW_ON_ERROR );
			self::assertSame( 'provider_unavailable', $provider_decoded['sections']['diagnostics']['data']['fresh']['providers'][0]['state'] );

			$provider_entries = $provider_decoded['sections']['logging']['data']['entries'];
			self::assertCount( 2, $provider_entries );
			self::assertSame( 'provider diagnostic operation failed', $provider_entries[1]['message'] );
			self::assertSame( 'support_report_provider_diagnostics', $provider_entries[1]['step'] ?? null );
			self::assertSame( '88', $provider_entries[1]['cause'] );

			$raw_capture = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
			self::assertStringContainsString( '"provider":"gh"', $raw_capture );
			foreach ( array( 'local-secret-canary', 'provider-secret-canary', '/var/www/wp-config.php', 'ghp_secret1234567890', 'Authorization', 'token123' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $raw_capture );
				self::assertStringNotContainsString( $forbidden, $local_report );
				self::assertStringNotContainsString( $forbidden, $provider_report );
			}
			self::assertStringNotContainsString( 'RuntimeException', $provider_report );
		} finally {
			BoosterLogger::configure_capture( null );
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

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_fresh_support_diagnostics_emits_zero_warnings_when_capture_file_is_read_only(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$directory                                = sys_get_temp_dir() . '/ran-fresh-support-ro-path-canary-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture_path = $directory . '/ran-booster-debug.php';
		$capture      = new TemporaryDebugCapture( $directory . '/secrets.json', static fn(): int => 1700000000 );
		$warnings     = array();
		try {
			$capture->start();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the existing capture readable but unwritable to exercise write-failure silence.
			self::assertTrue( chmod( $capture_path, 0444 ) );
			BoosterLogger::configure_capture( $capture );

			$throwing_local = new class( $this->local_results() ) extends TroubleshootingLocalFixture {
				public function diagnose_for_support_report(): array {
					++$this->support_runs;
					throw new \RuntimeException( 'local-secret-canary ' . __FILE__, 77 );
				}
			};
			$registry       = new ProviderRegistry();
			$service        = new TroubleshootingService(
				$throwing_local,
				$registry,
				support_report: new SupportReport( new InstallationFacts( $registry ), capture: $capture, clock: static fn(): float => 1700000000.0 )
			);

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture any PHP warning that would otherwise leak the capture file path into responses.
			set_error_handler(
				static function ( int $severity, string $message ) use ( &$warnings ): bool {
					$warnings[] = $severity . ':' . $message;

					return true;
				}
			);
			try {
				$report = $service->generate_support_report( array() )['text'];
			} finally {
				restore_error_handler();
			}

			$decoded = json_decode( $report, true, 512, JSON_THROW_ON_ERROR );
			self::assertSame( 'local_incomplete', $decoded['sections']['diagnostics']['data']['fresh']['state'] );
			self::assertSame( array(), $warnings );
			self::assertStringNotContainsString( $directory, $report );
			self::assertStringNotContainsString( 'ran-fresh-support-ro-path-canary', $report );
			self::assertStringNotContainsString( 'local-secret-canary', $report );
		} finally {
			BoosterLogger::configure_capture( null );
			if ( is_file( $capture_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writability before removing the isolated capture fixture.
				chmod( $capture_path, 0600 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the isolated capture fixture file.
				unlink( $capture_path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture fixture directory.
			rmdir( $directory );
		}
	}

	public function test_retention_failure_preserves_immediate_diagnostics_and_invalid_provider_is_not_retained(): void {
		$memory         = new DiagnosticRunMemory();
		$memory->refuse = true;
		$runs           = new DiagnosticRunFixture( $memory );
		$runs->time     = microtime( true ) + 10.0;
		$provider       = new TroubleshootingProviderFixture( 'gh', fn (): array => array( $this->diagnostic_result( 'gh.check' ) ) );
		$service        = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $provider ) ), retained_runs: $runs );
		$result         = $service->diagnose( 'gh', null, null );
		self::assertSame( false, $result['retention_available'] ?? null );
		self::assertTrue( $result['ran'] );
		self::assertCount( 6, $result['results'] );
		self::assertSame( 'gh.check', $result['results'][5]['code'] );
		self::assertNull( $memory->raw );
		$writes = $memory->writes;
		$result = $service->diagnose( 'unknown-provider', null, null );
		self::assertSame( 'provider_unavailable', $result['partial_reason'] );
		self::assertSame( $writes, $memory->writes );
	}

	public function test_standing_installation_facts_never_enumerate_credentials_or_execute_operations(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$options_read                                    = array();
		$previous_option_read                            = $GLOBALS['ran_booster_storage_test_option_read'] ?? null;
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$options_read ): void {
			$options_read[] = $option;
		};
		try {
			$provider                  = new TroubleshootingProviderFixture( 'gh', static fn (): array => array() );
			$registry                  = new ProviderRegistry( array( $provider ) );
			$provider->reject_metadata = true;
			$local                     = new TroubleshootingLocalFixture( $this->local_results() );
			$secrets                   = new TroubleshootingSecretsFixture( array() );
			$service                   = new TroubleshootingService( $local, $registry, secrets: $secrets );
			$facts                     = $service->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) );
			self::assertSame( array(), $facts['credentials'] );
			self::assertSame( array( 'status' => 'not_checked' ), $facts['storage'] );
			self::assertArrayHasKey( 'PHP', $facts['environment'] );
			self::assertSame( 'Not set', $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
			self::assertArrayHasKey( 'RAN_BOOSTER_PROVIDER_API_VERSION', $facts['booster'] );
			self::assertArrayHasKey( 'RAN_BOOSTER_ADDON_API_VERSION', $facts['booster'] );
			self::assertArrayHasKey( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', $facts['booster'] );
			self::assertArrayHasKey( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $facts['booster'] );
			self::assertArrayHasKey( 'RAN_BOOSTER_RUNTIME_MODE', $facts['booster'] );
			self::assertNotContains( \RAN\Settings\GeneralPreferenceStore::OPTION_NAME, $options_read );
			self::assertFalse( $facts['ran'] );
			self::assertSame( 0, $local->runs );
			self::assertSame( 0, $provider->runs );
			self::assertSame( 0, $secrets->profile_reads );
			self::assertSame( 0, $secrets->maintenance_reads );
			self::assertNull( $facts['github_supplier'] );
			self::assertSame( 'GitHub is provided by Alpha.', $service->installation_payload( array( 'message' => 'GitHub is provided by Alpha.' ), array() )['github_supplier'] );
		} finally {
			if ( null === $previous_option_read ) {
				unset( $GLOBALS['ran_booster_storage_test_option_read'] );
			} else {
				$GLOBALS['ran_booster_storage_test_option_read'] = $previous_option_read;
			}
		}
	}

	/** @return array<string,array{bool,mixed,string}> */
	public static function installation_failure_email_constant_cases(): array {
		return array(
			'unset'          => array( false, null, 'Not set' ),
			'true constant'  => array( true, true, 'Enabled; source=code; locked' ),
			'false constant' => array( true, false, 'Disabled; source=code; locked' ),
			'invalid string' => array( true, 'yes', 'Invalid; effective default Enabled' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'installation_failure_email_constant_cases' )]
	public function test_installation_payload_reports_deployment_failure_emails_constant_without_reading_preferences_option( bool $define_constant, mixed $constant_value, string $expected ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		if ( $define_constant ) {
			define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		}
		$options_read                                    = array();
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$options_read ): void {
			$options_read[] = $option;
		};
		$service = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry()
		);
		$facts   = $service->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) );

		self::assertSame( $expected, $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertNotContains( \RAN\Settings\GeneralPreferenceStore::OPTION_NAME, $options_read );
	}

	public function test_diagnostics_preserve_immediate_results_if_the_initiating_scope_changes(): void {
		$memory     = new DiagnosticRunMemory();
		$runs       = new DiagnosticRunFixture( $memory );
		$runs->time = microtime( true ) + 10.0;
		$provider   = new TroubleshootingProviderFixture(
			'gh',
			function () use ( $runs ): array {
				$runs->identity = array(
					'site' => 1,
					'user' => 2,
				);
				return array( $this->diagnostic_result( 'gh.check' ) );
			}
		);
		$service    = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $provider ) ), retained_runs: $runs );
		$result     = $service->diagnose( 'gh', null, null );
		self::assertTrue( $result['ran'] );
		self::assertSame( false, $result['retention_available'] ?? null );
		self::assertCount( 6, $result['results'] );
		self::assertNull( $memory->raw );
	}

	public function test_retained_implementation_attribution_does_not_change_with_replacement_class(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$memory     = new DiagnosticRunMemory();
		$runs       = new DiagnosticRunFixture( $memory );
		$runs->time = microtime( true ) + 10.0;
		$registry   = new ProviderRegistry( array( new TroubleshootingProviderFixture( 'gh', static fn (): array => array() ) ) );
		$service    = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), $registry, retained_runs: $runs );
		$service->diagnose( 'gh', null, null );
		$attribution = $runs->available()['runs'][0]['implementation'];
		$replacement = new class( 'gh', static fn (): array => array() ) extends TroubleshootingProviderFixture {};
		$current     = new InstallationFacts( new ProviderRegistry( array( $replacement ) ) );
		self::assertNotSame( $attribution, $current->implementation( 'gh' ) );
		$report = ( new SupportReport( $current, $runs ) )->generate( array() );
		self::assertStringContainsString( 'Implementation 1', $report['text'] );
		self::assertSame( 'Implementation 2', json_decode( $report['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['diagnostics']['data']['retained']['runs'][0]['implementation'] );
		self::assertStringNotContainsString( $attribution, $report['text'] );
		self::assertSame( $attribution, $runs->available()['runs'][0]['implementation'] );
		self::assertSame( 0, $replacement->runs );
	}

	public function test_missing_report_collector_returns_valid_json_without_active_checks(): void {
		$provider = new TroubleshootingProviderFixture( 'gh', static fn(): array => array() );
		$local    = new TroubleshootingLocalFixture( $this->local_results() );
		$service  = new TroubleshootingService( $local, new ProviderRegistry( array( $provider ) ) );
		$report   = $service->generate_support_report( array() );
		$data     = json_decode( $report['text'], true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 2, $data['schema_version'] );
		self::assertSame( 'Unavailable', $data['coverage'] );
		self::assertSame( array(), $data['sections'] );
		self::assertMatchesRegularExpression( '/^ran-booster-support-\d{8}-\d{6}\.json$/', $report['filename'] );
		self::assertSame( 0, $local->support_runs );
		self::assertSame( 0, $provider->runs );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_omitted_provider_runs_core_and_all_registered_providers_with_retention_and_activity(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$GLOBALS['ran_booster_activity_options']  = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection                               = new ActivityConnection();
		$memory                                   = new DiagnosticRunMemory();
		$runs                                     = new DiagnosticRunFixture( $memory );
		$runs->time                               = microtime( true ) + 10.0;

		$gh_requests = array();
		$bb_requests = array();
		$github      = new TroubleshootingProviderFixture(
			'gh',
			function ( ProviderDiagnosticRequest $request ) use ( &$gh_requests ): array {
				$gh_requests[] = $request;
				return array( $this->diagnostic_result( 'gh.connectivity' ) );
			}
		);
		$bitbucket   = new TroubleshootingProviderFixture(
			'bb',
			function ( ProviderDiagnosticRequest $request ) use ( &$bb_requests ): array {
				$bb_requests[] = $request;
				return array( $this->diagnostic_result( 'bb.connectivity' ) );
			}
		);
		$local       = new TroubleshootingLocalFixture( $this->local_results() );
		$service     = new TroubleshootingService(
			$local,
			new ProviderRegistry( array( $github, $bitbucket ) ),
			activity: new ActivityStore( $connection ),
			retained_runs: $runs
		);

		self::assertSame( '', $service->form_payload()['selected_provider'], 'Multi-provider form defaults to all registered providers.' );

		// Submitting a credential or repository across multiple providers without picking a provider returns a validation error and preserves input.
		$invalid = $service->diagnose( null, 'cross-provider-cred', 'owner/typed-repo' );
		self::assertFalse( $invalid['ran'] );
		self::assertSame( '', $invalid['selected_provider'] );
		self::assertSame( 'cross-provider-cred', $invalid['credential_id'] );
		self::assertSame( 'owner/typed-repo', $invalid['repository'] );
		self::assertSame( 'Choose a Git provider before checking a saved credential or repository.', $invalid['validation_error'] ?? null );
		self::assertSame( 0, $local->runs );
		self::assertSame( 0, $github->runs );
		self::assertSame( 0, $bitbucket->runs );
		self::assertSame( array(), $connection->inserted );
		self::assertSame( array(), $runs->available()['runs'] );

		// Multi-provider sweep without optional inputs runs Core once and checks every registered provider.
		$payload = $service->diagnose( null, null, null );

		self::assertTrue( $payload['ran'] );
		self::assertFalse( $payload['partial'] );
		self::assertSame( '', $payload['selected_provider'] );
		self::assertSame( 1, $local->runs );
		self::assertSame( 1, $github->runs );
		self::assertSame( 1, $bitbucket->runs );
		self::assertNull( $gh_requests[0]->get_credential_id() );
		self::assertNull( $gh_requests[0]->get_repository() );
		self::assertNull( $bb_requests[0]->get_credential_id() );
		self::assertNull( $bb_requests[0]->get_repository() );
		self::assertSame(
			array( 'local.one', 'local.two', 'local.three', 'local.four', 'local.five', 'bb.connectivity', 'gh.connectivity' ),
			array_column( $payload['results'], 'code' )
		);
		self::assertSame( true, $payload['retention_available'] ?? null );
		self::assertCount( 2, $runs->available()['runs'] );
		self::assertSame( array( 'bb', 'gh' ), array_column( $connection->inserted, 'provider' ) );

		// Mid-sweep deadline exhaustion preserves an uncontacted provider's prior retained run and logs no false Activity failure for it.
		$now                 = 100.0;
		$deadline_connection = new ActivityConnection();
		$deadline_memory     = new DiagnosticRunMemory();
		$deadline_runs       = new DiagnosticRunFixture( $deadline_memory );
		$deadline_runs->time = microtime( true ) + 10.0;
		$seeded_gh_service   = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry(
				array(
					new TroubleshootingProviderFixture( 'gh', fn (): array => array( $this->diagnostic_result( 'gh.connectivity' ) ) ),
				)
			),
			retained_runs: $deadline_runs
		);
		$seeded_gh_payload   = $seeded_gh_service->diagnose( 'gh' );
		self::assertFalse( $seeded_gh_payload['partial'] );
		$runs_by_provider = static function ( DiagnosticRunFixture $store ): array {
			$indexed = array();
			foreach ( $store->available()['runs'] as $run ) {
				$indexed[ $run['provider'] ] = $run;
			}
			return $indexed;
		};
		$prior_gh_run     = $runs_by_provider( $deadline_runs )['gh'] ?? null;
		self::assertNotNull( $prior_gh_run );
		self::assertFalse( $prior_gh_run['partial'] );
		$slow_bitbucket     = new TroubleshootingProviderFixture(
			'bb',
			function () use ( &$now ): array {
				$now += ProviderDiagnosticRequest::MAX_SECONDS + 1.0;
				return array( $this->diagnostic_result( 'bb.connectivity' ) );
			}
		);
		$uncontacted_github = new TroubleshootingProviderFixture(
			'gh',
			fn (): array => array( $this->diagnostic_result( 'gh.connectivity' ) )
		);
		$deadline_service   = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $uncontacted_github, $slow_bitbucket ) ),
			clock: static function () use ( &$now ): float {
				return $now;
			},
			activity: new ActivityStore( $deadline_connection ),
			retained_runs: $deadline_runs
		);
		$deadline_payload   = $deadline_service->diagnose( null );
		self::assertTrue( $deadline_payload['ran'] );
		self::assertTrue( $deadline_payload['partial'] );
		self::assertSame( 'deadline_exhausted', $deadline_payload['partial_reason'] );
		self::assertSame( array( 'GitHub fixture' ), $deadline_payload['skipped_providers'] ?? null );
		self::assertSame( 1, $slow_bitbucket->runs );
		self::assertSame( 0, $uncontacted_github->runs );
		self::assertSame( array( 'bb' ), array_column( $deadline_connection->inserted, 'provider' ) );
		$after_sweep_runs = $runs_by_provider( $deadline_runs );
		self::assertArrayHasKey( 'bb', $after_sweep_runs );
		self::assertSame( $prior_gh_run, $after_sweep_runs['gh'] ?? null, 'Uncontacted provider must keep its prior good retained diagnostic run.' );

		// Early local_incomplete stops before any provider starts and leaves prior retained runs and Activity untouched.
		$local_fail_connection = new ActivityConnection();
		$local_fail_service    = new TroubleshootingService(
			new TroubleshootingLocalFixture( array( $this->diagnostic_result( 'local.one' ) ), partial: true ),
			new ProviderRegistry( array( $uncontacted_github, $slow_bitbucket ) ),
			activity: new ActivityStore( $local_fail_connection ),
			retained_runs: $deadline_runs
		);
		$local_fail_payload    = $local_fail_service->diagnose( null );
		self::assertSame( 'local_incomplete', $local_fail_payload['partial_reason'] );
		self::assertSame( array(), $local_fail_connection->inserted );
		self::assertSame( $prior_gh_run, $runs_by_provider( $deadline_runs )['gh'] );

		// Exhausting the shared 20-call sweep cap skips remaining providers without touching their retained runs or Activity.
		$cap_connection = new ActivityConnection();
		$cap_memory     = new DiagnosticRunMemory();
		$cap_runs       = new DiagnosticRunFixture( $cap_memory );
		$cap_runs->time = microtime( true ) + 10.0;
		$pe_fixture     = new TroubleshootingProviderFixture(
			'pe',
			fn (): array => array( $this->diagnostic_result( 'pe.connectivity' ) )
		);
		$seed_pe        = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $pe_fixture ) ),
			retained_runs: $cap_runs
		);
		self::assertFalse( $seed_pe->diagnose( 'pe' )['partial'] );
		$prior_pe_run = $runs_by_provider( $cap_runs )['pe'] ?? null;
		self::assertNotNull( $prior_pe_run );
		$pe_fixture->runs = 0;
		$call_burners     = array();
		foreach ( array( 'pa', 'pb', 'pc', 'pd' ) as $burner_code ) {
			$call_burners[] = new TroubleshootingProviderFixture(
				$burner_code,
				function ( ProviderDiagnosticRequest $request ) use ( $burner_code ): array {
					for ( $i = 0; $i < ProviderDiagnosticRequest::MAX_REMOTE_CALLS; ++$i ) {
						$request->claim_remote_call();
					}
					return array( $this->diagnostic_result( $burner_code . '.connectivity' ) );
				}
			);
		}
		$cap_service = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array_merge( $call_burners, array( $pe_fixture ) ) ),
			activity: new ActivityStore( $cap_connection ),
			retained_runs: $cap_runs
		);
		$cap_payload = $cap_service->diagnose( null );
		self::assertTrue( $cap_payload['ran'] );
		self::assertTrue( $cap_payload['partial'] );
		self::assertSame( 'remote_calls_exhausted', $cap_payload['partial_reason'] );
		self::assertSame( array( 'GitHub fixture' ), $cap_payload['skipped_providers'] ?? null );
		self::assertSame( 0, $pe_fixture->runs );
		self::assertSame( array( 'pa', 'pb', 'pc', 'pd' ), array_column( $cap_connection->inserted, 'provider' ) );
		self::assertSame( $prior_pe_run, $runs_by_provider( $cap_runs )['pe'] );

		// Single registered provider resolves cleanly when provider is omitted and preserves credential/repo targeting.
		$single_requests = array();
		$sole            = new TroubleshootingProviderFixture(
			'gh',
			function ( ProviderDiagnosticRequest $request ) use ( &$single_requests ): array {
				$single_requests[] = $request;
				return array( $this->diagnostic_result( 'gh.credential' ) );
			}
		);
		$single_service  = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( array( $sole ) ) );
		$single_payload  = $single_service->diagnose( null, 'sole-cred', 'owner/repo' );
		self::assertSame( 'gh', $single_payload['selected_provider'] );
		self::assertSame( 'sole-cred', $single_requests[0]->get_credential_id() );
		self::assertSame( 'owner/repo', $single_requests[0]->get_repository() );

		// Zero registered providers returns local results cleanly with provider_unavailable and zero Activity rows.
		$empty_connection = new ActivityConnection();
		$empty_service    = new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry(),
			activity: new ActivityStore( $empty_connection )
		);
		$empty_payload    = $empty_service->diagnose( null, null, null );
		self::assertSame( 'provider_unavailable', $empty_payload['partial_reason'] );
		self::assertCount( 5, $empty_payload['results'] );
		self::assertSame( array(), $empty_connection->inserted );
	}

	/** @return list<ProviderDiagnosticResult> */
	private function local_results(): array {
		return array_map( fn( string $code ): ProviderDiagnosticResult => $this->diagnostic_result( $code ), $this->local_codes() );
	}

	/** @return list<string> */
	private function local_codes(): array {
		return array( 'local.one', 'local.two', 'local.three', 'local.four', 'local.five' );
	}

	private function diagnostic_result( string $code ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, $code, 'The check completed safely.', 'No action is required.' );
	}

	private function service( ?TroubleshootingProviderFixture $provider = null ): TroubleshootingService {
		return new TroubleshootingService(
			new TroubleshootingLocalFixture( $this->local_results() ),
			new ProviderRegistry( array( $provider ?? new TroubleshootingProviderFixture( 'gh', static fn(): array => array() ) ) )
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
class TroubleshootingLocalFixture extends LocalTroubleshootingService {
	public int $runs         = 0;
	public int $support_runs = 0;

	/** @param list<ProviderDiagnosticResult> $results */
	public function __construct(
		private array $results,
		private bool $partial = false,
		private ?Closure $on_run = null,
		?WebhookStateStore $webhook_state = null
	) {
		parent::__construct( new SecretsFile( '/unused/ran-booster-troubleshooting.php', array() ), webhook_state: $webhook_state );
	}

	public function diagnose(): array {
		++$this->runs;
		if ( null !== $this->on_run ) {
			( $this->on_run )();
		}

		return array(
			'results' => $this->results,
			'partial' => $this->partial,
		);
	}

	public function diagnose_for_support_report(): array {
		++$this->support_runs;
		return array(
			'results' => $this->results,
			'partial' => $this->partial,
		);
	}
}

/**
 * Deliberately includes an unexpected secret to test the independent display projection.
 *
 * @phpstan-type ProfileWithUnexpectedSecret array{id:string,provider:string,label:string,kind:string,configuration:array<array-key,mixed>,source:'file',immutable:false,configured:true,self_destruct:false,destroy_on:null,secret:string}
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class TroubleshootingSecretsFixture extends SecretsFile {
	public int $profile_reads     = 0;
	public int $maintenance_reads = 0;
	/** @param array<string, ProfileWithUnexpectedSecret> $profiles */
	public function __construct( private array $profiles ) {
		parent::__construct( '/unused/ran-booster-troubleshooting-secrets.php', array() );
	}

	public function verify_and_secure(): bool {
		++$this->maintenance_reads;
		throw new \RuntimeException( 'Standing facts must not authenticate or secure storage.' );
	}

	public function recovery_credentials_fit_at( string $path ): bool {
		unset( $path );
		++$this->maintenance_reads;
		throw new \RuntimeException( 'Standing facts must not inspect recovery storage.' );
	}

	public function credential_profiles( ProviderCode|string $provider ): array {
		++$this->profile_reads;
		$provider_code = $provider instanceof ProviderCode ? $provider->value : $provider;

		return isset( $this->profiles[ $provider_code ] )
			? array( $this->profiles[ $provider_code ]['id'] => $this->profiles[ $provider_code ] )
			: array();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
class TroubleshootingProviderFixture implements RepositoryProvider {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;

	public int $runs             = 0;
	public bool $reject_metadata = false;

	public function __construct( protected string $code, private Closure $diagnose ) {
	}

	public function get_metadata(): ProviderMetadata {
		if ( $this->reject_metadata ) {
			throw new \RuntimeException( 'Metadata callback must not run after registration.' );
		}
		return new ProviderMetadata( ProviderCode::parse( $this->code ), 'GitHub fixture', 'https://example.test/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class( $this ) implements ProviderDiagnostics {
			public function __construct( private TroubleshootingProviderFixture $provider ) {
			}

			public function diagnose( ProviderDiagnosticRequest $request ): array {
				++$this->provider->runs;

				return $this->provider->run_diagnostics( $request );
			}
		};
	}

	/** @return list<mixed> Includes invalid provider results to exercise rejection. */
	public function run_diagnostics( ProviderDiagnosticRequest $request ): array {
		return ( $this->diagnose )( $request );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class TroubleshootingWebhookProviderFixture extends TroubleshootingProviderFixture implements WebhookNormalizer {
	public int $readiness_runs = 0;

	public function __construct( string $code, Closure $diagnose, private Closure $readiness ) {
		parent::__construct( $code, $diagnose );
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return new class( ProviderCode::parse( $this->code ) ) implements ProviderWebhookPolicy {
			public function __construct( private ProviderCode $provider ) {
			}

			public function get_provider(): ProviderCode {
				return $this->provider;
			}

			public function get_retained_headers(): array {
				return array();
			}

			public function get_signature_header(): string {
				return 'x-fixture-signature';
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of normalize_webhook retains the production method contract; these inputs do not affect this controlled result.
			public function normalize_webhook( array $metadata, mixed $secret ): array {
				return array(
					'label'        => 'Fixture',
					'scope'        => 'global',
					'target'       => '',
					'authority_id' => '',
					'secret'       => str_repeat( 'f', 32 ),
				);
			}

			public function authorize_webhook( \RAN\RepositoryProvider\SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
				return true;
			}

			public function repository_target_matches( string $target, string $repository_locator ): bool {
				return $target === $repository_locator;
			}

			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );
				return null;
			}
		};
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		++$this->readiness_runs;

		return ( $this->readiness )();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of normalize_webhook retains the production method contract; these inputs do not affect this controlled result.
	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		return WebhookEnvelope::ignored();
	}
}
