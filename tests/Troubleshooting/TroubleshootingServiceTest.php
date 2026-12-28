<?php
/**
 * Unit tests for TroubleshootingService bounded sweeps, retention, and failure logging.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\SupportReport;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\Webhook\WebhookStateStore;
use RuntimeException;
use stdClass;
use Throwable;

require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/DiagnosticRunMemory.php';
require_once __DIR__ . '/DiagnosticRunFixture.php';
require_once __DIR__ . '/SupportReportProvider.php';

/** Contracts for TroubleshootingService sweeps, passive context, retention, activity, and failure redaction. */
final class TroubleshootingServiceTest extends TestCase {
	use AssertsExceptions;

	/** @var list<string> */
	private const LOCAL_CODES = array( 'local.one', 'local.two', 'local.three', 'local.four', 'local.five' );

	/** @var array<string, array{0: string, 1: string}> */
	private const CORE_UPDATE_SAMPLES = array(
		'installed_version' => array( 'Installed version', '1.0.0-beta.45' ),
		'requested_mode'    => array( 'Requested mode', 'auto' ),
		'effective_mode'    => array( 'Effective mode', 'enabled' ),
		'reason'            => array( 'Policy reason', 'release_marker_missing_or_invalid' ),
		'updater_state'     => array( 'Updater state', 'idle' ),
		'updater_code'      => array( 'Updater code', 'check_failed' ),
		'offered_version'   => array( 'Offered version', '1.0.0-beta.46' ),
		'marker_version'    => array( 'Marker version', '1.0.0-beta.45+build.7' ),
		'marker_commit'     => array( 'Marker commit', 'abababababababababababababababababababab' ),
	);

	#[After]
	public function reset_state(): void {
		unset(
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_package_operation_user_id'],
			$GLOBALS['ran_booster_feedback_test'],
			$GLOBALS['ran_booster_purger_test_can_manage'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks']
		);
	}

	public function test_installation_context_is_one_passive_snapshot_shared_with_the_report(): void {
		$reject_metadata          = false;
		$provider                 = $this->provider( runs: $provider_runs, reject_metadata: $reject_metadata );
		$service                  = $this->service( array( $provider ) );
		$form                     = $service->form_payload();
		$reject_metadata          = true;
		$form['core_self_update'] = array(
			'requested_mode' => 'auto',
			'effective_mode' => 'disabled',
			'reason'         => 'source_installation',
			'last_check'     => 0,
			'marker_version' => '1.0.0-beta.1',
		);

		$payload = $service->with_installation_context( $form );
		self::assertSame( 0, $provider_runs );
		self::assertFalse( $payload['ran'] );
		self::assertSame( $form['core_self_update'], $payload['core_self_update'] );
		self::assertArrayNotHasKey( 'GitHub provider', $payload['installation_details'] );
		self::assertSame( '1970-01-01T00:00:00+00:00', $payload['installation_details']['Core updates']['Last check (UTC)'] );
		self::assertArrayNotHasKey( 'Next check (UTC)', $payload['installation_details']['Core updates'] );
		foreach ( $payload['installation_details'] as $heading => $rows ) {
			self::assertStringContainsString( "\n" . $heading . "\n", $payload['report'], $heading );
			foreach ( $rows as $label => $value ) {
				self::assertStringContainsString( $label . ': ' . $value, $payload['report'], $heading . ':' . $label );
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
		self::assertSame( 0, $provider_runs );

		$empty_service = $this->service( array(), $this->local_fixture( array() ) );
		$missing       = $empty_service->with_installation_context( $empty_service->form_payload() );
		self::assertSame( 'Unavailable', $missing['installation_details']['Diagnostic Git provider']['Git provider'] );
		self::assertFalse( $missing['ran'] );
	}

	public function test_valid_provider_identities_core_update_values_and_dev_versions_are_projected(): void {
		$core_self_update = array();
		$expected_core    = array();
		foreach ( self::CORE_UPDATE_SAMPLES as $key => [ $label, $sample ] ) {
			$core_self_update[ $key ] = $sample;
			$expected_core[ $label ]  = $sample;
		}

		foreach ( array(
			'bb' => 'Bitbucket',
			'gh' => 'GitHub',
		) as $code => $label ) {
			$service                   = $this->service( array( $this->provider( $code ) ) );
			$form                      = $service->form_payload();
			$form['selected_provider'] = $code;
			$form['providers']         = array( $code => $label );
			$form['core_self_update']  = $core_self_update;
			$rows                      = $service->with_installation_context( $form )['installation_details'];
			$this->assert_rows_same(
				$rows['Diagnostic Git provider'],
				array(
					'Git provider'      => $label,
					'Git provider code' => $code,
				),
				$code
			);
			$this->assert_rows_same( $rows['Core updates'], $expected_core, $code );
		}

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
			self::assertSame( $shown ? $version : 'Unavailable', $service->with_installation_context( $form )['installation_details']['Core updates']['Installed version'], (string) $version );
		}
	}

	/** @return array<string, array{mixed}> */
	public static function hostile_installation_claim_cases(): array {
		return array(
			'token prefix'      => array( 'ghp_abcdefghijklmnop1234' ),
			'fine grained'      => array( 'github_pat_privatecanary1234' ),
			'url'               => array( 'https://example.test/x' ),
			'unix path'         => array( '/srv/private-path-canary/config.php' ),
			'windows path'      => array( 'C:\\private-path-canary\\config.php' ),
			'auth header'       => array( 'Authorization: Bearer Canary12345678' ),
			'cookie header'     => array( 'Cookie: private=canary' ),
			'bearer token'      => array( 'Bearer Private12token34canary' ),
			'markup'            => array( '<b>html-canary</b>' ),
			'long opaque run'   => array( str_repeat( 'a', 41 ) ),
			'mixed case run'    => array( 'Ab3dEf9hIjKlMnOpQrStUvWxYz0123456789' ),
			'newline'           => array( "line\ncontrol-canary" ),
			'foreign namespace' => array( 'Evil\\Thing' ),
			'token class'       => array( 'RAN\\ghp_abcdefghijklmnop1234' ),
			'empty'             => array( '' ),
			'oversized'         => array( str_repeat( 'oversize-canary-', 20 ) ),
			'object'            => array( new stdClass() ),
			'array'             => array( array( 'raw-secret-canary' ) ),
		);
	}

	#[DataProvider( 'hostile_installation_claim_cases' )]
	public function test_hostile_and_unsafe_installation_claims_are_unavailable_and_never_leak( mixed $hostile ): void {
		$service                   = $this->service();
		$form                      = $service->form_payload();
		$form['credential_id']     = 'credential-private-canary';
		$form['repository']        = 'private-owner/private-repository';
		$selected                  = is_string( $hostile ) ? $hostile : 'gh';
		$form['selected_provider'] = $selected;
		$form['providers']         = array( $selected => is_string( $hostile ) ? $hostile : 'Authorization: Bearer Canary12345678' );
		$form['core_self_update']  = array_fill_keys( array_keys( self::CORE_UPDATE_SAMPLES ), $hostile ) + array(
			'last_check' => '123456',
			'secret'     => 'core-secret-canary',
		);
		$payload                   = $service->with_installation_context( $form );
		$details                   = $payload['installation_details'];

		self::assertSame( 'Unavailable', $details['Diagnostic Git provider']['Git provider'] );
		if ( is_string( $hostile ) ) {
			self::assertSame( 'Unavailable', $details['Diagnostic Git provider']['Git provider code'] );
		}
		$this->assert_rows_same( $details['Core updates'], array_fill_keys( array_merge( array_column( self::CORE_UPDATE_SAMPLES, 0 ), array( 'Last check (UTC)' ) ), 'Unavailable' ) );
		$needles = array( 'canary', 'private-owner/private-repository' );
		if ( is_string( $hostile ) && '' !== $hostile ) {
			$needles[] = $hostile;
		}
		$this->assert_strings_absent( $needles, $payload['report'] );
		self::assertSame( $payload['report'], $service->with_installation_context( $payload )['report'] );
	}

	public function test_operator_check_context_projects_only_safe_recorded_values(): void {
		$reject_metadata          = false;
		$provider                 = $this->provider( runs: $provider_runs, reject_metadata: $reject_metadata );
		$service                  = $this->service( array( $provider ) );
		$form                     = $service->form_payload();
		$reject_metadata          = true;
		$form['core_self_update'] = array(
			'last_successful_check' => 1699999000,
			'last_check_outcome'    => 'failed',
			'last_check_code'       => 'check_failed',
			'check_cooldown_until'  => 1700000300,
		);
		$expected                 = array(
			'Last successful operator check (UTC)' => gmdate( 'c', 1699999000 ),
			'Last operator check outcome'          => 'failed',
			'Last operator check code'             => 'check_failed',
			'Operator check cooldown until (UTC)'  => gmdate( 'c', 1700000300 ),
		);
		$rows                     = $service->with_installation_context( $form )['installation_details']['Core updates'];
		$this->assert_rows_same( $rows, $expected );
		self::assertArrayNotHasKey( 'Next check (UTC)', $rows );

		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			$form['core_self_update']['last_check_outcome'] = $outcome;
			self::assertSame( $outcome, $service->with_installation_context( $form )['installation_details']['Core updates']['Last operator check outcome'], $outcome );
		}

		$form['core_self_update'] = array(
			'last_successful_check' => 0,
			'check_cooldown_until'  => 253402300800,
			'last_check_outcome'    => 'injected',
			'last_check_code'       => '/private/path',
		);
		$payload                  = $service->with_installation_context( $form );
		$this->assert_rows_same( $payload['installation_details']['Core updates'], array_fill_keys( array_keys( $expected ), 'Unavailable' ) );
		self::assertStringNotContainsString( '/private/path', $payload['report'] );
		self::assertSame( 0, $provider_runs );
	}

	public function test_activity_captures_actor_before_provider_work(): void {
		$activity = $this->activity_store( $connection );
		$GLOBALS['ran_booster_package_operation_user_id'] = 17;
		unset( $GLOBALS['ran_booster_feedback_test'] );

		$provider = $this->provider(
			'gh',
			static function (): array {
				$GLOBALS['ran_booster_package_operation_user_id'] = 29;
				return array();
			}
		);
		$this->service( array( $provider ), activity: $activity )->diagnose( 'gh', null, null );
		self::assertSame( 17, $connection->inserted[0]['actor'] );
		self::assertSame( 29, get_current_user_id() );
	}

	public function test_activity_records_status_counts_using_registered_metadata_without_leaking_secrets(): void {
		$activity        = $this->activity_store( $connection );
		$reject_metadata = false;
		$provider        = $this->provider(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'warning', 'gh.warning', 'Configuration needs attention.', 'Review configuration.' ),
				new ProviderDiagnosticResult( 'not_configured', 'gh.missing', 'Not configured.', 'Configure the provider.' ),
				new ProviderDiagnosticResult( 'fail', 'gh.failed', 'Remote check failed.', 'Try again.', new RuntimeException( 'private-exception-canary' ) ),
			),
			runs: $provider_runs,
			reject_metadata: $reject_metadata
		);
		$registry        = new ProviderRegistry( array( $provider ) );
		$reject_metadata = true;
		$payload         = ( new TroubleshootingService( $this->local_fixture(), $registry, activity: $activity ) )->diagnose( 'gh', 'credential-canary', 'private-owner/private-repository' );

		self::assertCount( 8, $payload['results'] );
		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $provider_runs );
		self::assertCount( 1, $connection->inserted );
		$this->assert_rows_same(
			$connection->inserted[0],
			array(
				'provider'         => 'gh',
				'subject_identity' => 'gh',
				'subject_type'     => 'provider',
				'adoption_token'   => null,
			)
		);
		$writes = $this->activity_updates( $connection );
		self::assertCount( 1, $writes );
		self::assertSame( array( 'failed', 'diagnostics.failed' ), array_slice( $writes[0]['args'], 0, 2 ) );
		self::assertSame(
			array(
				'diagnostic_failed'         => 1,
				'diagnostic_not_configured' => 1,
				'diagnostic_passed'         => 5,
				'diagnostic_warning'        => 1,
				'partial_reason'            => null,
			),
			$this->decode_json( (string) $writes[0]['args'][4] )
		);
		$recorded = wp_json_encode( array( $connection->prepared, $connection->inserted ) );
		self::assertIsString( $recorded );
		$this->assert_strings_absent( array( 'private-exception-canary', 'credential-canary', 'private-owner/private-repository', 'Remote check failed.' ), $recorded );
	}

	public function test_partial_and_failed_storage_leave_diagnostic_budget_and_payload_unchanged(): void {
		$activity = $this->activity_store( $connection );
		$provider = $this->provider( 'gh', fn ( ProviderDiagnosticRequest $request ): array => $this->exhaust_remote_calls( $request ), runs: $provider_runs );
		$service  = $this->service( array( $provider ), activity: $activity );
		$payload  = $service->diagnose( 'gh', null, null );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		$writes = $this->activity_updates( $connection );
		self::assertSame( 'diagnostics.partial', $writes[0]['args'][1] );
		self::assertStringContainsString( 'remote_calls_exhausted', (string) $writes[0]['args'][4] );
		$connection->fail_insert = true;
		self::assertSame( $payload, $service->diagnose( 'gh', null, null ) );
		self::assertSame( 2, $provider_runs );
	}

	public function test_warning_and_not_configured_remain_distinct_from_passed(): void {
		foreach ( array(
			'pass'           => array( 'succeeded', 'diagnostics.passed' ),
			'warning'        => array( 'rejected', 'diagnostics.warning' ),
			'not_configured' => array( 'skipped', 'diagnostics.not_configured' ),
		) as $result_status => $expected ) {
			$activity = $this->activity_store( $connection );
			$provider = $this->provider( 'gh', static fn (): array => array( new ProviderDiagnosticResult( $result_status, 'gh.check', 'The check completed.', 'Review configuration.' ) ) );
			$this->service( array( $provider ), activity: $activity )->diagnose( 'gh', null, null );
			$writes = $this->activity_updates( $connection );
			self::assertSame( $expected, array_slice( $writes[0]['args'], 0, 2 ), $result_status );
			self::assertSame( '', $writes[0]['args'][2], $result_status );
		}
	}

	public function test_passive_form_unexpected_failure_and_missing_provider_preserve_activity_boundaries(): void {
		$activity  = $this->activity_store( $connection );
		$exception = new RuntimeException( 'unexpected-private-canary' );
		$provider  = $this->provider( runs: $provider_runs );
		$service   = $this->service( array( $provider ), $this->local_fixture( on_run: static fn () => throw $exception ), activity: $activity );

		self::assertFalse( $service->form_payload()['ran'] );
		self::assertCount( 0, $connection->inserted );
		self::assertSame( $exception, self::assert_throws( RuntimeException::class, static fn (): array => $service->diagnose( 'gh', null, null ) ) );
		self::assertSame( array(), $this->activity_updates( $connection ) );
		self::assertSame( 'incomplete', $connection->inserted[0]['status'] );
		self::assertSame( 0, $provider_runs );

		$missing_activity = $this->activity_store( $missing_connection );
		$missing_payload  = $this->service( array(), activity: $missing_activity )->diagnose( 'unknown-provider', null, null );
		self::assertSame( 'provider_unavailable', $missing_payload['partial_reason'] );
		self::assertNotEmpty( $missing_payload['results'] );
		self::assertSame( array(), $missing_connection->inserted );
	}

	public function test_form_payload_uses_safe_credential_labels_without_running_local_or_provider_checks(): void {
		$local    = $this->local_fixture( runs: $local_runs );
		$provider = $this->provider( runs: $provider_runs );
		$secrets  = $this->secrets_fixture(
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
		$payload  = $this->service( array( $provider ), $local, secrets: $secrets )->form_payload();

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
		self::assertSame( array( 0, 0 ), array( $local_runs, $provider_runs ) );
	}

	public function test_runs_only_the_selected_provider_and_preserves_deterministic_order(): void {
		$selected = $this->provider( 'gh', array( 'gh.connectivity', 'gh.credential' ), runs: $selected_runs );
		$idle     = $this->provider( 'bb', runs: $idle_runs );
		$payload  = $this->service( array( $selected, $idle ) )->diagnose( 'gh', 'private-profile', 'owner/repository' );

		self::assertFalse( $payload['partial'] );
		self::assertSame( array( 1, 0 ), array( $selected_runs, $idle_runs ) );
		self::assertSame( array_merge( self::LOCAL_CODES, array( 'gh.connectivity', 'gh.credential' ) ), array_column( $payload['results'], 'code' ) );
		$this->assert_strings_absent( array( 'private-profile', 'owner/repository' ), $payload['report'] );
	}

	/** @return array<string, array{string, ?string, string, int, string, bool, bool}> */
	public static function pre_provider_partial_cases(): array {
		return array(
			'invalid provider'      => array( 'unknown-provider', null, 'provider_unavailable', 5, '', false, false ),
			'malformed credential'  => array( 'gh', str_repeat( 'a', 129 ), 'provider_results_invalid', 5, 'gh', false, false ),
			'local partial'         => array( 'gh', null, 'local_incomplete', 1, 'gh', true, false ),
			'deadline before local' => array( 'gh', null, 'deadline_exhausted', 5, 'gh', false, true ),
		);
	}

	#[DataProvider( 'pre_provider_partial_cases' )]
	public function test_pre_provider_guard_stops_before_provider_work_with_partial_state( string $provider_arg, ?string $credential_id, string $expected_reason, int $expected_count, string $expected_selected, bool $local_partial, bool $expire_during_local ): void {
		$now      = 0.0;
		$provider = $this->provider( runs: $provider_runs );
		$local    = $this->local_fixture(
			$local_partial ? $this->diagnostic_results( 'local.multisite' ) : $this->local_results(),
			$local_partial,
			$expire_during_local ? static function () use ( &$now ): void {
				$now = 11.0;
			} : null
		);
		$payload  = $this->service( array( $provider ), $local, $expire_during_local ? $this->clock( $now ) : null )->diagnose( $provider_arg, $credential_id, null );

		self::assertTrue( $payload['partial'] );
		self::assertSame( $expected_reason, $payload['partial_reason'] );
		self::assertCount( $expected_count, $payload['results'] );
		self::assertSame( $expected_selected, $payload['selected_provider'] );
		self::assertSame( 0, $provider_runs );
	}

	/** @return array<string, array{bool, int}> */
	public static function caught_remote_budget_cases(): array {
		return array(
			'translated into result'         => array( false, 6 ),
			'followed by provider exception' => array( true, 5 ),
		);
	}

	#[DataProvider( 'caught_remote_budget_cases' )]
	public function test_caught_sixth_claim_records_remote_budget_exhaustion( bool $throw_after_catch, int $expected_count ): void {
		$observed_calls = null;
		$provider       = $this->provider(
			'gh',
			function ( ProviderDiagnosticRequest $request ) use ( $throw_after_catch, &$observed_calls ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					try {
						$request->claim_remote_call();
					} catch ( Throwable ) {
						$observed_calls = $request->get_remote_calls();
						if ( $throw_after_catch ) {
							throw new RuntimeException( 'provider exception canary' );
						}
					}
				}
				return $this->diagnostic_results( 'gh.connectivity' );
			}
		);
		$payload        = $this->service( array( $provider ) )->diagnose( 'gh', null, null );
		self::assertSame( 5, $observed_calls );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		self::assertCount( $expected_count, $payload['results'] );
		self::assertStringNotContainsString( 'canary', $payload['report'] );
	}

	/** @return array<string, array{list<string>, bool, 'none'|'diagnose'|'readiness', ?string, int, ?string, int}> */
	public static function provider_limit_and_webhook_slot_cases(): array {
		return array(
			'clamps provider output without displacing local rows'  => array( array( 'gh.one', 'gh.two', 'gh.three', 'gh.four' ), false, 'none', 'result_limit_exhausted', 8, null, 0 ),
			'discards provider rows returned after deadline'        => array( array( 'gh.late' ), false, 'diagnose', 'deadline_exhausted', 5, null, 0 ),
			'webhook readiness uses final slot and shares deadline' => array( array( 'gh.connectivity', 'gh.credential' ), true, 'readiness', 'deadline_exhausted', 8, 'gh.webhook', 1 ),
			'webhook readiness skipped when provider fills limit'   => array( array( 'gh.one', 'gh.two', 'gh.three' ), true, 'none', null, 8, null, 0 ),
		);
	}

	/**
	 * @param list<string>                  $provider_codes
	 * @param 'none'|'diagnose'|'readiness' $expire_during
	 */
	#[DataProvider( 'provider_limit_and_webhook_slot_cases' )]
	public function test_provider_limits_deadlines_and_webhook_readiness_slots( array $provider_codes, bool $with_webhook, string $expire_during, ?string $expected_reason, int $expected_count, ?string $expected_last_code, int $expected_readiness_runs ): void {
		$now            = 0.0;
		$readiness_runs = 0;
		$diagnose       = 'diagnose' === $expire_during
			? function () use ( &$now, $provider_codes ): array {
				$now = 11.0;
				return $this->diagnostic_results( ...$provider_codes );
			}
			: $provider_codes;
		$readiness      = 'readiness' === $expire_during
			? function () use ( &$now ): ProviderDiagnosticResult {
				$now = 11.0;
				return $this->diagnostic_result( 'gh.webhook' );
			}
			: null;
		$provider       = $with_webhook ? $this->webhook_provider( $provider_codes, $readiness, $readiness_runs ) : $this->provider( 'gh', $diagnose );
		$payload        = $this->service( array( $provider ), clock: 'none' === $expire_during ? null : $this->clock( $now ) )->diagnose( 'gh', null, null );
		$codes          = array_column( $payload['results'], 'code' );

		self::assertSame( null !== $expected_reason, $payload['partial'] );
		self::assertSame( $expected_reason, $payload['partial_reason'] );
		self::assertCount( $expected_count, $payload['results'] );
		self::assertSame( self::LOCAL_CODES, array_slice( $codes, 0, 5 ) );
		if ( null !== $expected_last_code ) {
			self::assertSame( $expected_last_code, $codes[ $expected_count - 1 ] );
		}
		self::assertSame( $expected_readiness_runs, $readiness_runs );
	}

	public function test_wrong_prefix_and_duplicate_provider_results_are_safely_rejected(): void {
		foreach ( array(
			'wrong prefix'    => $this->diagnostic_results( 'bb.wrong' ),
			'duplicate code'  => $this->diagnostic_results( 'gh.same', 'gh.same' ),
			'non-result item' => array( 'not-a-result' ),
		) as $case => $provider_results ) {
			$payload = $this->service( array( $this->provider( 'gh', static fn (): array => $provider_results ) ) )->diagnose( 'gh', null, null );
			self::assertSame( 'provider_results_invalid', $payload['partial_reason'], $case );
			self::assertSame( self::LOCAL_CODES, array_slice( array_column( $payload['results'], 'code' ), 0, 5 ), $case );
		}
	}

	public function test_retained_webhook_rejection_does_not_crowd_out_webhook_readiness_or_bleed_across_providers(): void {
		$storage      = array(
			'exists' => false,
			'value'  => array(),
		);
		$store        = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage = array(
					'exists' => true,
					'value'  => $replacement,
				);
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
		$provider     = $this->webhook_provider( array( 'gh.connectivity', 'gh.credential' ), readiness_runs: $readiness_runs );
		$service      = $this->service( array( $provider ), $this->local_fixture( webhook_state: $store ) );
		$assert_phase = static function ( string $label, int $expected_count, int $expected_readiness, bool $expect_rejection ) use ( $service, &$readiness_runs ): void {
			$payload = $service->diagnose( 'gh', null, null );
			$codes   = array_column( $payload['results'], 'code' );
			self::assertFalse( $payload['partial'], $label );
			self::assertCount( $expected_count, $payload['results'], $label );
			self::assertSame( $expected_readiness, $readiness_runs, $label );
			self::assertContains( 'gh.webhook', $codes, $label );
			if ( $expect_rejection ) {
				self::assertContains( 'local.webhook_intake.rejected', $codes, $label );
			} else {
				self::assertNotContains( 'local.webhook_intake.rejected', $codes, $label );
			}
		};

		$store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:00Z' );
		$assert_phase( 'other provider rejection', 8, 1, false );
		$store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:05:00Z' );
		$assert_phase( 'selected provider rejection', 9, 2, true );
		$store->record_verified( 'gh', '4001', '2026-09-03T10:06:00Z', 'owner_hook' );
		$assert_phase( 'verified delivery clears rejection', 8, 3, false );
	}

	public function test_retained_server_results_survive_navigation_without_repeating_diagnostics(): void {
		$this->allow_active_support_capabilities();
		$runs     = $this->retained_runs( $memory );
		$provider = $this->provider(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'fail', 'gh.credential.invalid', 'Private project prose canary.', 'Contact the private person canary.' ),
				new ProviderDiagnosticResult( 'warning', 'gh.privatecanary', 'Private repository prose canary.', 'Review private ref canary.' ),
			),
			runs: $provider_runs
		);
		$second   = $this->provider( 'bb', fn ( ProviderDiagnosticRequest $request ): array => $this->exhaust_remote_calls( $request ), runs: $second_runs );
		$local    = $this->local_fixture( runs: $local_runs );
		$service  = $this->service( array( $provider, $second ), $local, retained_runs: $runs );

		$immediate = $service->diagnose( 'gh', 'credential-canary', 'private-owner/private-repository' );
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
		$captured       = $this->support_service( array( $provider, $second ), $local, $reloaded )->generate_support_report( array() );
		$data           = $this->report_diagnostics( $captured['text'] )['retained'];
		self::assertSame( 'Included', $data['state'] );
		self::assertSame( 'gh.credential.invalid', $data['runs'][0]['results'][5]['code'] );
		self::assertTrue( $data['runs'][0]['credential_selected'] );
		self::assertTrue( $data['runs'][1]['partial'] );
		self::assertSame( 'remote_calls_exhausted', $data['runs'][1]['partial_reason'] );
		self::assertIsString( $memory->raw );
		$this->assert_strings_absent( array( 'canary', 'private-owner/private-repository', 'gh.privatecanary' ), $memory->raw, $captured['text'] );
		self::assertSame( array( 2, 2, 2 ), array( $provider_runs, $second_runs, $local_runs ) );
	}

	public function test_support_capture_runs_each_admitted_provider_without_selection_or_retention(): void {
		$this->allow_active_support_capabilities();
		$requests = array();
		$first    = $this->recording_provider( 'gh', $requests, array( 'gh.basic' ), runs: $first_runs );
		$second   = $this->recording_provider( 'bb', $requests, array( 'bb.basic' ), runs: $second_runs );
		$runs     = $this->retained_runs( $memory );
		$local    = $this->local_fixture( support_runs: $support_runs );
		$report   = $this->support_service( array( $first, $second ), $local, $runs )->generate_support_report( array() )['text'];

		self::assertSame( array( 1, 1, 1 ), array( $support_runs, $first_runs, $second_runs ) );
		self::assertCount( 2, $requests );
		foreach ( $requests as $index => $request ) {
			self::assertNull( $request->get_credential_id(), 'request #' . $index );
			self::assertNull( $request->get_repository(), 'request #' . $index );
		}
		self::assertNull( $memory->raw );
		$data = $this->report_diagnostics( $report )['fresh'];
		self::assertSame( 'completed', $data['state'] );
		self::assertEqualsCanonicalizing( array( 'GitHub', 'Bitbucket Cloud' ), array_column( $data['providers'], 'provider' ) );
	}

	public function test_support_capture_stops_after_local_partial_and_exports_provider_failure_states(): void {
		$this->allow_active_support_capabilities();
		$provider = $this->provider( 'gh', static fn (): array => throw new RuntimeException( 'provider-private-canary' ), runs: $provider_runs );
		$local    = $this->local_fixture( $this->diagnostic_results( 'local.partial' ), true, support_runs: $support_runs );
		$diag     = $this->report_diagnostics( $this->support_service( array( $provider ), $local )->generate_support_report( array() )['text'] );
		self::assertSame( array( 1, 0 ), array( $support_runs, $provider_runs ) );
		self::assertSame( 'local_incomplete', $diag['fresh']['state'] );
		self::assertSame( array(), $diag['fresh']['providers'] );
		self::assertContains( 'local_incomplete', $diag['coverage_reasons'] );

		$report = $this->support_service( array( $provider ) )->generate_support_report( array() )['text'];
		$diag   = $this->report_diagnostics( $report );
		self::assertSame( 'provider_unavailable', $diag['fresh']['providers'][0]['state'] );
		self::assertContains( 'provider_unavailable', $diag['coverage_reasons'] );
		self::assertStringNotContainsString( 'provider-private-canary', $report );
	}

	public function test_fresh_support_diagnostics_logs_unexpected_throws_without_leaking_secrets(): void {
		$this->allow_active_support_capabilities();
		$this->with_temp_capture(
			'ran-fresh-support-logs-',
			function ( TemporaryDebugCapture $capture ): void {
				$clock          = static fn (): float => 1700000000.0;
				$throwing_local = $this->local_fixture( on_support_run: static fn () => throw new RuntimeException( 'local-secret-canary /var/www/wp-config.php ghp_secret1234567890', 77 ) );
				$provider       = $this->provider( 'gh', static fn (): array => throw new RuntimeException( 'provider-secret-canary Authorization: Bearer token123', 88 ), runs: $provider_runs );

				$local_report  = $this->support_service( array( $provider ), $throwing_local, capture: $capture, report_clock: $clock )->generate_support_report( array() )['text'];
				$local_decoded = $this->decode_json( $local_report );
				self::assertSame( 'local_incomplete', $local_decoded['sections']['diagnostics']['data']['fresh']['state'] );
				self::assertSame( 0, $provider_runs );
				self::assertCount( 1, $local_decoded['sections']['logging']['data']['entries'] );
				$this->assert_rows_same(
					$local_decoded['sections']['logging']['data']['entries'][0],
					array(
						'message' => 'local diagnostic operation failed',
						'step'    => 'support_report_local_diagnostics',
						'cause'   => '77',
					)
				);

				$provider_report  = $this->support_service( array( $provider ), capture: $capture, report_clock: $clock )->generate_support_report( array() )['text'];
				$provider_decoded = $this->decode_json( $provider_report );
				self::assertSame( 'provider_unavailable', $provider_decoded['sections']['diagnostics']['data']['fresh']['providers'][0]['state'] );
				self::assertCount( 2, $provider_decoded['sections']['logging']['data']['entries'] );
				$this->assert_rows_same(
					$provider_decoded['sections']['logging']['data']['entries'][1],
					array(
						'message' => 'provider diagnostic operation failed',
						'step'    => 'support_report_provider_diagnostics',
						'cause'   => '88',
					)
				);

				$raw_capture = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
				self::assertStringContainsString( '"provider":"gh"', $raw_capture );
				$this->assert_strings_absent(
					array( 'local-secret-canary', 'provider-secret-canary', '/var/www/wp-config.php', 'ghp_secret1234567890', 'Authorization', 'token123' ),
					$raw_capture,
					$local_report,
					$provider_report
				);
				self::assertStringNotContainsString( 'RuntimeException', $provider_report );
			}
		);
	}

	public function test_fresh_support_diagnostics_emits_zero_warnings_when_capture_file_is_read_only(): void {
		$this->allow_active_support_capabilities();
		$this->with_temp_capture(
			'ran-fresh-support-ro-path-canary-',
			function ( TemporaryDebugCapture $capture, string $directory ): void {
				$throwing_local = $this->local_fixture( on_support_run: static fn () => throw new RuntimeException( 'local-secret-canary ' . __FILE__, 77 ) );
				$service        = $this->support_service( array(), $throwing_local, capture: $capture, report_clock: static fn (): float => 1700000000.0 );
				$warnings       = array();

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

				self::assertSame( 'local_incomplete', $this->report_diagnostics( $report )['fresh']['state'] );
				self::assertSame( array(), $warnings );
				$this->assert_strings_absent( array( $directory, 'ran-fresh-support-ro-path-canary', 'local-secret-canary' ), $report );
			},
			read_only: true
		);
	}

	public function test_retention_failure_or_scope_change_preserves_immediate_diagnostics(): void {
		foreach ( array(
			'storage refuses write' => array( true, false ),
			'scope changes mid-run' => array( false, true ),
		) as $case => [ $refuse_storage, $mutate_scope ] ) {
			$runs     = $this->retained_runs( $memory, refuse: $refuse_storage );
			$provider = $this->provider(
				'gh',
				function () use ( $runs, $mutate_scope ): array {
					if ( $mutate_scope ) {
						$runs->identity = array(
							'site' => 1,
							'user' => 2,
						);
					}
					return $this->diagnostic_results( 'gh.check' );
				}
			);
			$service  = $this->service( array( $provider ), retained_runs: $runs );
			$result   = $service->diagnose( 'gh', null, null );
			self::assertSame( false, $result['retention_available'] ?? null, $case );
			self::assertTrue( $result['ran'], $case );
			self::assertCount( 6, $result['results'], $case );
			self::assertSame( 'gh.check', $result['results'][5]['code'], $case );
			self::assertNull( $memory->raw, $case );

			if ( $refuse_storage ) {
				$writes = $memory->writes;
				self::assertSame( 'provider_unavailable', $service->diagnose( 'unknown-provider', null, null )['partial_reason'] );
				self::assertSame( $writes, $memory->writes );
			}
		}
	}

	public function test_standing_installation_facts_never_enumerate_credentials_or_execute_operations(): void {
		$reject_metadata = false;
		$provider        = $this->provider( runs: $provider_runs, reject_metadata: $reject_metadata );
		$registry        = new ProviderRegistry( array( $provider ) );
		$reject_metadata = true;
		$local           = $this->local_fixture( runs: $local_runs );
		$secrets         = $this->secrets_fixture( array(), profile_reads: $profile_reads, maintenance_reads: $maintenance_reads );
		$service         = new TroubleshootingService( $local, $registry, secrets: $secrets );

		[ $facts, $options_read ] = $this->record_option_reads(
			static fn (): array => $service->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) )
		);

		self::assertSame( array(), $facts['credentials'] );
		self::assertSame( array( 'status' => 'not_checked' ), $facts['storage'] );
		self::assertArrayHasKey( 'PHP', $facts['environment'] );
		self::assertSame( 'Not set', $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		foreach ( array( 'RAN_BOOSTER_PROVIDER_API_VERSION', 'RAN_BOOSTER_ADDON_API_VERSION', 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 'RAN_BOOSTER_PORTABILITY_API_VERSION', 'RAN_BOOSTER_RUNTIME_MODE' ) as $constant ) {
			self::assertArrayHasKey( $constant, $facts['booster'], $constant );
		}
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );
		self::assertFalse( $facts['ran'] );
		self::assertSame( 0, $local_runs );
		self::assertSame( 0, $provider_runs );
		self::assertSame( 0, $profile_reads );
		self::assertSame( 0, $maintenance_reads );
		self::assertNull( $facts['github_supplier'] );
		self::assertSame( 'GitHub is provided by Alpha.', $service->installation_payload( array( 'message' => 'GitHub is provided by Alpha.' ), array() )['github_supplier'] );
		self::assertSame( 0, $provider_runs );
		self::assertSame( 0, $maintenance_reads );
	}

	/** @return array<string, array{mixed, string}> */
	public static function installation_failure_email_constant_cases(): array {
		return array(
			'true constant'  => array( true, 'Enabled; source=code; locked' ),
			'false constant' => array( false, 'Disabled; source=code; locked' ),
			'invalid string' => array( 'yes', 'Invalid; effective default Enabled' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'installation_failure_email_constant_cases' )]
	public function test_installation_payload_reports_deployment_failure_emails_constant_without_reading_preferences_option( mixed $constant_value, string $expected ): void {
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		[ $facts, $options_read ] = $this->record_option_reads(
			fn (): array => $this->service( array() )->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) )
		);

		self::assertSame( $expected, $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );
	}

	public function test_retained_implementation_attribution_does_not_change_with_replacement_class(): void {
		$runs = $this->retained_runs();
		$this->service( array( $this->provider() ), retained_runs: $runs )->diagnose( 'gh', null, null );

		$attribution = $runs->available()['runs'][0]['implementation'];
		$current     = new InstallationFacts( new ProviderRegistry( array( new SupportReportProvider( 'gh', 'GitHub replacement' ) ) ) );
		self::assertNotSame( $attribution, $current->implementation( 'gh' ) );

		$report = ( new SupportReport( $current, $runs ) )->generate( array() );
		self::assertStringContainsString( 'Implementation 1', $report['text'] );
		self::assertSame( 'Implementation 2', $this->report_diagnostics( $report['text'] )['retained']['runs'][0]['implementation'] );
		self::assertStringNotContainsString( $attribution, $report['text'] );
		self::assertSame( $attribution, $runs->available()['runs'][0]['implementation'] );
	}

	public function test_missing_report_collector_returns_valid_json_without_active_checks(): void {
		$provider = $this->provider( runs: $provider_runs );
		$local    = $this->local_fixture( support_runs: $support_runs );
		$report   = $this->service( array( $provider ), $local )->generate_support_report( array() );
		$data     = $this->decode_json( $report['text'] );
		self::assertSame( 2, $data['schema_version'] );
		self::assertSame( 'Unavailable', $data['coverage'] );
		self::assertSame( array(), $data['sections'] );
		self::assertMatchesRegularExpression( '/^ran-booster-support-\d{8}-\d{6}\.json$/', $report['filename'] );
		self::assertSame( array( 0, 0 ), array( $support_runs, $provider_runs ) );
	}

	public function test_omitted_provider_runs_core_and_all_registered_providers_with_retention_and_activity(): void {
		$activity    = $this->activity_store( $connection );
		$runs        = $this->retained_runs();
		$gh_requests = array();
		$bb_requests = array();
		$github      = $this->recording_provider( 'gh', $gh_requests, array( 'gh.connectivity' ), runs: $github_runs );
		$bitbucket   = $this->recording_provider( 'bb', $bb_requests, array( 'bb.connectivity' ), runs: $bitbucket_runs );
		$local       = $this->local_fixture( runs: $local_runs );
		$service     = $this->service( array( $github, $bitbucket ), $local, activity: $activity, retained_runs: $runs );

		self::assertSame( '', $service->form_payload()['selected_provider'], 'Multi-provider form defaults to all registered providers.' );

		// Submitting a credential or repository across multiple providers without picking a provider returns a validation error and preserves input.
		$this->assert_rows_same(
			$service->diagnose( null, 'cross-provider-cred', 'owner/typed-repo' ),
			array(
				'ran'               => false,
				'selected_provider' => '',
				'credential_id'     => 'cross-provider-cred',
				'repository'        => 'owner/typed-repo',
				'validation_error'  => 'Choose a Git provider before checking a saved credential or repository.',
			)
		);
		self::assertSame( array( 0, 0, 0 ), array( $local_runs, $github_runs, $bitbucket_runs ) );
		self::assertSame( array(), $connection->inserted );
		self::assertSame( array(), $runs->available()['runs'] );

		// Multi-provider sweep without optional inputs runs Core once and checks every registered provider.
		$payload = $service->diagnose( null, null, null );
		$this->assert_rows_same(
			$payload,
			array(
				'ran'                 => true,
				'partial'             => false,
				'selected_provider'   => '',
				'retention_available' => true,
			)
		);
		self::assertSame( array( 1, 1, 1 ), array( $local_runs, $github_runs, $bitbucket_runs ) );
		foreach ( array(
			'gh' => $gh_requests[0],
			'bb' => $bb_requests[0],
		) as $code => $request ) {
			self::assertNull( $request->get_credential_id(), $code );
			self::assertNull( $request->get_repository(), $code );
		}
		self::assertSame( array_merge( self::LOCAL_CODES, array( 'bb.connectivity', 'gh.connectivity' ) ), array_column( $payload['results'], 'code' ) );
		self::assertCount( 2, $runs->available()['runs'] );
		self::assertSame( array( 'bb', 'gh' ), array_column( $connection->inserted, 'provider' ) );

		// Mid-sweep deadline exhaustion preserves an uncontacted provider's prior retained run and logs no false Activity failure for it.
		$now                              = 100.0;
		$slow_bitbucket                   = $this->provider(
			'bb',
			function () use ( &$now ): array {
				$now += ProviderDiagnosticRequest::MAX_SECONDS + 1.0;
				return $this->diagnostic_results( 'bb.connectivity' );
			},
			runs: $slow_bb_runs
		);
		$uncontacted_github               = $this->provider( 'gh', array( 'gh.connectivity' ), runs: $uncontacted_gh_runs );
		[ $deadline_runs, $prior_gh_run ] = $this->assert_sweep_budget_skips_uncontacted(
			'gh',
			$uncontacted_github,
			$uncontacted_gh_runs,
			array( $uncontacted_github, $slow_bitbucket ),
			'deadline_exhausted',
			array( 'bb' ),
			$this->clock( $now )
		);
		self::assertSame( 1, $slow_bb_runs );
		self::assertArrayHasKey( 'bb', $this->runs_by_provider( $deadline_runs ) );

		// Early local_incomplete stops before any provider starts and leaves prior retained runs and Activity untouched.
		$local_fail_activity = $this->activity_store( $local_fail_connection );
		$local_fail_payload  = $this->service( array( $uncontacted_github, $slow_bitbucket ), $this->local_fixture( $this->diagnostic_results( 'local.one' ), partial: true ), activity: $local_fail_activity, retained_runs: $deadline_runs )->diagnose( null );
		self::assertSame( 'local_incomplete', $local_fail_payload['partial_reason'] );
		self::assertSame( array(), $local_fail_connection->inserted );
		self::assertSame( $prior_gh_run, $this->runs_by_provider( $deadline_runs )['gh'] );

		// Exhausting the shared 20-call sweep cap skips remaining providers without touching their retained runs or Activity.
		$pe_fixture   = $this->provider( 'pe', array( 'pe.connectivity' ), runs: $pe_runs );
		$call_burners = array_map(
			fn ( string $code ): RepositoryProvider => $this->provider(
				$code,
				function ( ProviderDiagnosticRequest $request ) use ( $code ): array {
					$this->exhaust_remote_calls( $request, ProviderDiagnosticRequest::MAX_REMOTE_CALLS );
					return $this->diagnostic_results( $code . '.connectivity' );
				}
			),
			array( 'pa', 'pb', 'pc', 'pd' )
		);
		$this->assert_sweep_budget_skips_uncontacted( 'pe', $pe_fixture, $pe_runs, array_merge( $call_burners, array( $pe_fixture ) ), 'remote_calls_exhausted', array( 'pa', 'pb', 'pc', 'pd' ) );

		// Single registered provider resolves cleanly when provider is omitted and preserves credential/repo targeting.
		$single_requests = array();
		$single_payload  = $this->service( array( $this->recording_provider( 'gh', $single_requests, array( 'gh.credential' ) ) ) )->diagnose( null, 'sole-cred', 'owner/repo' );
		self::assertSame( 'gh', $single_payload['selected_provider'] );
		self::assertSame( 'sole-cred', $single_requests[0]->get_credential_id() );
		self::assertSame( 'owner/repo', $single_requests[0]->get_repository() );

		// Zero registered providers returns local results cleanly with provider_unavailable and zero Activity rows.
		$empty_activity = $this->activity_store( $empty_connection );
		$empty_payload  = $this->service( array(), activity: $empty_activity )->diagnose( null, null, null );
		self::assertSame( 'provider_unavailable', $empty_payload['partial_reason'] );
		self::assertCount( 5, $empty_payload['results'] );
		self::assertSame( array(), $empty_connection->inserted );
	}

	public function test_invalid_constant_surfaces_safe_warning_in_diagnostics_without_blocking_saved_credentials(): void {
		$leaked_token    = 'ghp_' . str_repeat( 'q', 36 );
		$gh_error        = 'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.';
		$gh_remediation  = 'Fix or remove RAN_BOOSTER_GH_TOKEN in wp-config.php, or use a saved credential instead.';
		$classic_kind    = array( new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', '', array(), 'Classic' ) );
		$catalog         = new ProviderSecretPolicyCatalog();
		$register_policy = static function ( string $code, string $constant, Closure $resolver ) use ( $catalog, $classic_kind ): void {
			$provider_code = ProviderCode::parse( $code );
			$catalog->register( $provider_code, new StandardCredentialPolicy( $provider_code, $classic_kind, constant_names: array( $constant ), from_constants: $resolver ), null );
		};
		$register_policy(
			'gh',
			'RAN_BOOSTER_GH_TOKEN',
			static fn ( #[\SensitiveParameter] array $constants ): ?array => null === ( $constants['RAN_BOOSTER_GH_TOKEN'] ?? null )
				? null
				: throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, $gh_error )
		);
		$register_policy(
			'bb',
			'RAN_BOOSTER_BB_TOKEN',
			static function ( #[\SensitiveParameter] array $constants ) use ( $leaked_token ): ?array {
				unset( $constants );
				throw new RuntimeException( esc_html( 'Hostile provider failure ' . $leaked_token ) );
			}
		);

		$this->with_temp_dir(
			'ran-booster-troubleshooting-invalid-const-',
			array( 'secrets.json', 'secrets.json.lock' ),
			function ( string $directory ) use ( $catalog, $leaked_token, $gh_error, $gh_remediation ): void {
				$path = $directory . '/secrets.json';
				try {
					$saved_id = SecretsFileTestFactory::create( $path, array(), $catalog )->save_credential(
						'gh',
						null,
						array(
							'label'         => 'Saved classic token',
							'kind'          => 'classic',
							'configuration' => array(),
						),
						'ghp_' . str_repeat( 'a', 36 ),
						true
					);
					$secrets  = SecretsFileTestFactory::create(
						$path,
						array(
							'RAN_BOOSTER_GH_TOKEN' => false,
							'RAN_BOOSTER_BB_TOKEN' => $leaked_token,
						),
						$catalog
					);
					$service  = $this->service(
						array(
							$this->provider( 'gh', array( 'gh.credential.not_configured' ) ),
							$this->provider( 'bb', array( 'bb.credential.not_configured' ) ),
						),
						secrets: $secrets
					);

					self::assertSame(
						array(
							array(
								'id'    => $saved_id,
								'label' => 'Saved classic token',
							),
						),
						$service->form_payload()['credentials']['gh'] ?? null
					);

					$constant_warnings = static fn ( array $payload ): array => array_values( array_filter( $payload['results'], static fn ( array $row ): bool => 'local.credential_constant.invalid' === $row['code'] ) );
					$warnings          = $constant_warnings( $service->diagnose( 'gh' ) );
					self::assertCount( 1, $warnings );
					$this->assert_rows_same(
						$warnings[0],
						array(
							'status'      => ProviderDiagnosticResult::WARNING,
							'message'     => $gh_error,
							'remediation' => $gh_remediation,
						)
					);

					$sweep          = $service->diagnose( null );
					$sweep_warnings = $constant_warnings( $sweep );
					self::assertCount( 2, $sweep_warnings );
					self::assertSame( array( 'Provider credential constants could not be validated.', $gh_error ), array_column( $sweep_warnings, 'message' ) );
					self::assertSame(
						array( 'Fix or remove RAN_BOOSTER_BB_TOKEN in wp-config.php, or use a saved credential instead.', $gh_remediation ),
						array_column( $sweep_warnings, 'remediation' )
					);
					$this->assert_strings_absent( array( $leaked_token, 'Hostile provider failure' ), $sweep['report'], $sweep_warnings[0]['message'] );
				} finally {
					InMemorySiteKeyStore::reset( $path );
				}
			}
		);
	}

	private function allow_active_support_capabilities(): void {
		unset( $GLOBALS['ran_booster_purger_test_can_manage'] );
		$GLOBALS['ran_booster_test_capabilities'] = array();
	}

	/** @return list<ProviderDiagnosticResult> */
	private function local_results(): array {
		return $this->diagnostic_results( ...self::LOCAL_CODES );
	}

	/** @return list<ProviderDiagnosticResult> */
	private function diagnostic_results( string ...$codes ): array {
		return array_map( fn ( string $code ): ProviderDiagnosticResult => $this->diagnostic_result( $code ), array_values( $codes ) );
	}

	private function diagnostic_result( string $code ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, $code, 'The check completed safely.', 'No action is required.' );
	}

	/**
	 * @param list<ProviderDiagnosticResult>|null $results
	 * @param-out int                             $runs
	 * @param-out int                             $support_runs
	 */
	private function local_fixture( ?array $results = null, bool $partial = false, ?Closure $on_run = null, ?WebhookStateStore $webhook_state = null, ?Closure $on_support_run = null, ?int &$runs = null, ?int &$support_runs = null ): LocalTroubleshootingService {
		$runs         = 0;
		$support_runs = 0;
		$on_call      = static function ( bool $support ) use ( &$runs, &$support_runs, $on_run, $on_support_run ): void {
			if ( $support ) {
				++$support_runs;
				if ( null !== $on_support_run ) {
					$on_support_run();
				}
				return;
			}
			++$runs;
			if ( null !== $on_run ) {
				$on_run();
			}
		};

		return new class( $results ?? $this->local_results(), $partial, $on_call, $webhook_state ) extends LocalTroubleshootingService {
			/** @param list<ProviderDiagnosticResult> $results */
			public function __construct( private readonly array $results, private readonly bool $partial, private readonly Closure $on_call, ?WebhookStateStore $webhook_state ) {
				parent::__construct( new SecretsFile( '/unused/ran-booster-troubleshooting.php', array() ), webhook_state: $webhook_state );
			}

			public function diagnose(): array {
				( $this->on_call )( false );
				return array(
					'results' => $this->results,
					'partial' => $this->partial,
				);
			}

			public function diagnose_for_support_report(): array {
				( $this->on_call )( true );
				return array(
					'results' => $this->results,
					'partial' => $this->partial,
				);
			}
		};
	}

	/**
	 * @param array<string, array{id:string,provider:string,label:string,kind:string,configuration:array<array-key,mixed>,source:'file',immutable:false,configured:true,self_destruct:false,destroy_on:null,secret:string}> $profiles
	 * @param-out int                                                                                                                                                                                                    $profile_reads
	 * @param-out int                                                                                                                                                                                                    $maintenance_reads
	 */
	private function secrets_fixture( array $profiles, ?int &$profile_reads = null, ?int &$maintenance_reads = null ): SecretsFile {
		$profile_reads     = 0;
		$maintenance_reads = 0;

		return new class(
			$profiles,
			static function () use ( &$profile_reads ): void {
				++$profile_reads;
			},
			static function () use ( &$maintenance_reads ): void {
				++$maintenance_reads;
			}
		) extends SecretsFile {
			/** @param array<string, array{id:string,provider:string,label:string,kind:string,configuration:array<array-key,mixed>,source:'file',immutable:false,configured:true,self_destruct:false,destroy_on:null,secret:string}> $profiles */
			public function __construct( private readonly array $profiles, private readonly Closure $on_profile, private readonly Closure $on_maintenance ) {
				parent::__construct( '/unused/ran-booster-troubleshooting-secrets.php', array() );
			}

			public function verify_and_secure(): bool {
				( $this->on_maintenance )();
				throw new RuntimeException( 'Standing facts must not authenticate or secure storage.' );
			}

			public function recovery_credentials_fit_at( string $path ): bool {
				unset( $path );
				( $this->on_maintenance )();
				throw new RuntimeException( 'Standing facts must not inspect recovery storage.' );
			}

			public function credential_profiles( ProviderCode|string $provider ): array {
				( $this->on_profile )();
				$code = $provider instanceof ProviderCode ? $provider->value : $provider;

				return isset( $this->profiles[ $code ] ) ? array( $this->profiles[ $code ]['id'] => $this->profiles[ $code ] ) : array();
			}
		};
	}

	/**
	 * @param Closure|list<string>|null $diagnose
	 * @param-out int                   $runs
	 */
	private function provider( string $code = 'gh', Closure|array|null $diagnose = null, ?int &$runs = null, bool &$reject_metadata = false ): RepositoryProvider {
		$runs     = 0;
		$callback = match ( true ) {
			$diagnose instanceof Closure => $diagnose,
			is_array( $diagnose )        => fn (): array => $this->diagnostic_results( ...$diagnose ),
			default                      => static fn (): array => array(),
		};

		return new class(
			$code,
			static function ( ProviderDiagnosticRequest $request ) use ( &$runs, $callback ): array {
				++$runs;
				return $callback( $request );
			},
			static function () use ( &$reject_metadata ): void {
				if ( $reject_metadata ) {
					throw new RuntimeException( 'Metadata callback must not run after registration.' );
				}
			}
		) implements RepositoryProvider, ProviderDiagnostics {
			use SuppliesProviderManualCapabilities;

			public function __construct( private readonly string $code, private readonly Closure $on_run, private readonly Closure $on_meta ) {}

			public function get_metadata(): ProviderMetadata {
				( $this->on_meta )();
				return new ProviderMetadata( ProviderCode::parse( $this->code ), 'GitHub fixture', 'https://example.test/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this;
			}

			public function diagnose( ProviderDiagnosticRequest $request ): array {
				return ( $this->on_run )( $request );
			}
		};
	}

	/**
	 * @param list<ProviderDiagnosticRequest> $requests
	 * @param list<string>                    $codes
	 * @param-out int                         $runs
	 */
	private function recording_provider( string $code, array &$requests, array $codes, ?int &$runs = null ): RepositoryProvider {
		return $this->provider(
			$code,
			function ( ProviderDiagnosticRequest $request ) use ( &$requests, $codes ): array {
				$requests[] = $request;
				return $this->diagnostic_results( ...$codes );
			},
			runs: $runs
		);
	}

	/**
	 * @param list<string> $codes
	 * @param-out int      $readiness_runs
	 */
	private function webhook_provider( array $codes, ?Closure $readiness = null, ?int &$readiness_runs = null ): RepositoryProvider {
		$readiness_runs = 0;
		$readiness_fn   = $readiness ?? fn (): ProviderDiagnosticResult => $this->diagnostic_result( 'gh.webhook' );

		return new class(
			fn (): array => $this->diagnostic_results( ...$codes ),
			static function () use ( &$readiness_runs, $readiness_fn ): ProviderDiagnosticResult {
				++$readiness_runs;
				return $readiness_fn();
			}
		) implements RepositoryProvider, ProviderDiagnostics, WebhookNormalizer {
			use SuppliesProviderManualCapabilities;

			public function __construct( private readonly Closure $diagnose, private readonly Closure $on_readiness ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub fixture', 'https://example.test/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this;
			}

			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );
				return ( $this->diagnose )();
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return ( $this->on_readiness )();
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				return WebhookEnvelope::ignored();
			}
		};
	}

	/** @return Closure(): float */
	private function clock( float &$now ): Closure {
		return static function () use ( &$now ): float {
			return $now;
		};
	}

	/** @param list<RepositoryProvider>|null $providers */
	private function service( ?array $providers = null, ?LocalTroubleshootingService $local = null, ?Closure $clock = null, ?SecretsFile $secrets = null, ?ActivityStore $activity = null, ?DiagnosticRunFixture $retained_runs = null ): TroubleshootingService {
		return new TroubleshootingService( $local ?? $this->local_fixture(), new ProviderRegistry( $providers ?? array( $this->provider() ) ), $clock, $secrets, activity: $activity, retained_runs: $retained_runs );
	}

	/** @param list<RepositoryProvider> $providers */
	private function support_service( array $providers, ?LocalTroubleshootingService $local = null, ?DiagnosticRunFixture $retained_runs = null, ?TemporaryDebugCapture $capture = null, ?Closure $report_clock = null ): TroubleshootingService {
		$registry = new ProviderRegistry( $providers );

		return new TroubleshootingService( $local ?? $this->local_fixture(), $registry, retained_runs: $retained_runs, support_report: new SupportReport( new InstallationFacts( $registry ), $retained_runs, capture: $capture, clock: $report_clock ) );
	}

	/** @param-out ActivityConnection $connection */
	private function activity_store( ?ActivityConnection &$connection = null ): ActivityStore {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection                              = new ActivityConnection();

		return new ActivityStore( $connection );
	}

	/** @return list<array{sql: string, args: list<mixed>}> */
	private function activity_updates( ActivityConnection $connection ): array {
		return array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE ' ) ) );
	}

	/** @param-out DiagnosticRunMemory $memory */
	private function retained_runs( ?DiagnosticRunMemory &$memory = null, bool $refuse = false ): DiagnosticRunFixture {
		$memory         = new DiagnosticRunMemory();
		$memory->refuse = $refuse;
		$runs           = new DiagnosticRunFixture( $memory );
		$runs->time     = microtime( true ) + 10.0;

		return $runs;
	}

	/**
	 * @param list<RepositoryProvider> $sweep_providers
	 * @param list<string>             $expected_inserted
	 * @return array{0: DiagnosticRunFixture, 1: array<string, mixed>}
	 */
	private function assert_sweep_budget_skips_uncontacted( string $skipped_code, RepositoryProvider $skipped_provider, int &$skipped_runs, array $sweep_providers, string $reason, array $expected_inserted, ?Closure $clock = null ): array {
		$activity = $this->activity_store( $connection );
		$runs     = $this->retained_runs();
		self::assertFalse( $this->service( array( $skipped_provider ), retained_runs: $runs )->diagnose( $skipped_code )['partial'] );
		$prior_run = $this->runs_by_provider( $runs )[ $skipped_code ] ?? null;
		self::assertNotNull( $prior_run );
		self::assertFalse( $prior_run['partial'] );
		$skipped_runs = 0;

		$payload = $this->service( $sweep_providers, clock: $clock, activity: $activity, retained_runs: $runs )->diagnose( null );
		$this->assert_rows_same(
			$payload,
			array(
				'ran'               => true,
				'partial'           => true,
				'partial_reason'    => $reason,
				'skipped_providers' => array( 'GitHub fixture' ),
			)
		);
		self::assertSame( 0, $skipped_runs );
		self::assertSame( $expected_inserted, array_column( $connection->inserted, 'provider' ) );
		self::assertSame( $prior_run, $this->runs_by_provider( $runs )[ $skipped_code ] ?? null, 'Uncontacted provider must keep its prior good retained diagnostic run.' );

		return array( $runs, $prior_run );
	}

	/** @return array<string, array<string, mixed>> */
	private function runs_by_provider( DiagnosticRunFixture $store ): array {
		return array_column( $store->available()['runs'], null, 'provider' );
	}

	/** @return list<ProviderDiagnosticResult> */
	private function exhaust_remote_calls( ProviderDiagnosticRequest $request, int $calls = 6 ): array {
		for ( $index = 0; $index < $calls; ++$index ) {
			$request->claim_remote_call();
		}

		return array();
	}

	/** @return array<string, mixed> */
	private function decode_json( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );

		return $decoded;
	}

	/** @return array<string, mixed> */
	private function report_diagnostics( string $json ): array {
		return $this->decode_json( $json )['sections']['diagnostics']['data'];
	}

	/**
	 * @param array<string, mixed> $actual
	 * @param array<string, mixed> $expected
	 */
	private function assert_rows_same( array $actual, array $expected, string $context = '' ): void {
		$prefix = '' === $context ? '' : $context . ': ';
		foreach ( $expected as $key => $value ) {
			self::assertSame( $value, $actual[ $key ] ?? null, $prefix . $key );
		}
	}

	/** @param list<string> $needles */
	private function assert_strings_absent( array $needles, string ...$haystacks ): void {
		foreach ( $needles as $needle ) {
			foreach ( $haystacks as $index => $haystack ) {
				self::assertStringNotContainsString( $needle, $haystack, 'haystack #' . $index . ': ' . $needle );
			}
		}
	}

	/**
	 * @template T
	 * @param callable(): T $action
	 * @return array{0: T, 1: list<string>}
	 */
	private function record_option_reads( callable $action ): array {
		$options_read                                    = array();
		$previous                                        = $GLOBALS['ran_booster_storage_test_option_read'] ?? null;
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$options_read ): void {
			$options_read[] = $option;
		};
		try {
			return array( $action(), $options_read );
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_storage_test_option_read'] );
			} else {
				$GLOBALS['ran_booster_storage_test_option_read'] = $previous;
			}
		}
	}

	/** @param list<string> $cleanup_files */
	private function with_temp_dir( string $prefix, array $cleanup_files, callable $callback, ?string $chmod_restore = null ): void {
		$directory = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$callback( $directory );
		} finally {
			foreach ( $cleanup_files as $name ) {
				$path = $directory . '/' . $name;
				if ( ! is_file( $path ) && ! is_link( $path ) ) {
					continue;
				}
				if ( null !== $chmod_restore && $name === $chmod_restore ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writability before removing the isolated fixture file.
					chmod( $path, 0600 );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated test fixture files.
				unlink( $path );
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated test fixture directory.
				rmdir( $directory );
			}
		}
	}

	private function with_temp_capture( string $prefix, callable $callback, bool $read_only = false ): void {
		$this->with_temp_dir(
			$prefix,
			array( 'ran-booster-debug.php', 'ran-booster-debug.php.lock' ),
			static function ( string $directory ) use ( $callback, $read_only ): void {
				$capture_path = $directory . '/ran-booster-debug.php';
				$capture      = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => 1700000000 );
				try {
					$capture->start();
					if ( $read_only ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the existing capture readable but unwritable to exercise write-failure silence.
						self::assertTrue( chmod( $capture_path, 0444 ) );
					}
					BoosterLogger::configure_capture( $capture );
					$callback( $capture, $directory );
				} finally {
					BoosterLogger::configure_capture( null );
				}
			},
			chmod_restore: $read_only ? 'ran-booster-debug.php' : null
		);
	}
}
