<?php
/**
 * Unit tests for TroubleshootingService bounded sweeps, retention, and failure logging.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use Closure;
use PHPUnit\Framework\Attributes\{After, Before, DataProvider, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\{InvalidCredentialInput, ProviderCode, ProviderDiagnosticRequest, ProviderDiagnosticResult, ProviderDiagnostics, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, ProviderWebhookPolicy, RepositoryProvider, WebhookEnvelope, WebhookNormalizer, WebhookRequest};
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{AssertsExceptions, AssertsNoPhpWarnings, StubRepositoryProvider, TempDirectoryTrait};
use RAN\Troubleshooting\{InstallationFacts, LocalTroubleshootingService, SupportReport, TroubleshootingService};
use RAN\Webhook\WebhookStateStore;
use RuntimeException;
use stdClass;
use Throwable;

require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for TroubleshootingService sweeps, passive context, retention, activity, and failure redaction. */
final class TroubleshootingServiceTest extends TestCase {
	use AssertsExceptions;
	use AssertsNoPhpWarnings;
	use TempDirectoryTrait;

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

	#[Before]
	public function prime_activity_options(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	#[After]
	public function reset_state(): void {
		unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_package_operation_user_id'], $GLOBALS['ran_booster_feedback_test'], $GLOBALS['ran_booster_purger_test_can_manage'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
	}

	public function test_installation_context_is_one_passive_snapshot_shared_with_the_report(): void {
		$reject_metadata          = false;
		$service                  = $this->service( array( $this->provider( runs: $provider_runs, reject_metadata: $reject_metadata ) ) );
		$form                     = $service->form_payload();
		$reject_metadata          = true;
		$form['core_self_update'] = TroubleshootingTestFixtures::assoc( requested_mode: 'auto', effective_mode: 'disabled', reason: 'source_installation', last_check: 0, marker_version: '1.0.0-beta.1' );

		$payload = $service->with_installation_context( $form );
		self::assertSame( array( 0, false, $form['core_self_update'], '1970-01-01T00:00:00+00:00' ), array( $provider_runs, $payload['ran'], $payload['core_self_update'], $payload['installation_details']['Core updates']['Last check (UTC)'] ) );
		self::assertArrayNotHasKey( 'GitHub provider', $payload['installation_details'] );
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
		$form['results']        = array( self::diagnostic_result( 'local.snapshot' )->to_array() );
		$form['partial']        = true;
		$form['partial_reason'] = 'provider_unavailable';
		$ran                    = $service->with_installation_context( $form );
		self::assertStringContainsString( 'Partial: yes', $ran['report'] );
		self::assertStringContainsString( '[pass] local.snapshot | The check completed safely.', $ran['report'] );
		self::assertSame( array( $payload['installation_details'], 0 ), array( $ran['installation_details'], $provider_runs ) );

		$empty_service = $this->service( array(), $this->local_fixture( array() ) );
		$missing       = $empty_service->with_installation_context( $empty_service->form_payload() );
		self::assertSame( array( 'Unavailable', false ), array( $missing['installation_details']['Diagnostic Git provider']['Git provider'], $missing['ran'] ) );
	}

	public function test_valid_provider_identities_core_update_values_and_dev_versions_are_projected(): void {
		$core_self_update = array_map( static fn ( array $pair ): string => $pair[1], self::CORE_UPDATE_SAMPLES );
		$expected_core    = array_combine( array_column( self::CORE_UPDATE_SAMPLES, 0 ), array_column( self::CORE_UPDATE_SAMPLES, 1 ) );

		foreach ( array( array( 'bb', 'Bitbucket' ), array( 'gh', 'GitHub' ) ) as [ $code, $label ] ) {
			$service                   = $this->service( array( $this->provider( $code ) ) );
			$form                      = $service->form_payload();
			$form['selected_provider'] = $code;
			$form['providers']         = array( $code => $label );
			$form['core_self_update']  = $core_self_update;
			$rows                      = $service->with_installation_context( $form )['installation_details'];
			self::assertSame( array( $label, $code ), array( $rows['Diagnostic Git provider']['Git provider'], $rows['Diagnostic Git provider']['Git provider code'] ), $code );
			TroubleshootingTestFixtures::assert_fields( $rows['Core updates'], $expected_core, $code );
		}

		$service = $this->service();
		foreach ( array( array( 'dev-main', true ), array( '1.0.x-dev', true ), array( '2.1-dev', true ), array( 'dev-', false ), array( 'dev-feature/x', false ), array( '1.0.x', false ) ) as [ $version, $shown ] ) {
			$form                     = $service->form_payload();
			$form['core_self_update'] = array( 'installed_version' => $version );
			self::assertSame( $shown ? $version : 'Unavailable', $service->with_installation_context( $form )['installation_details']['Core updates']['Installed version'], $version );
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
		$form['core_self_update']  = array_fill_keys( array_keys( self::CORE_UPDATE_SAMPLES ), $hostile ) + TroubleshootingTestFixtures::assoc( last_check: '123456', secret: 'core-secret-canary' );
		$payload                   = $service->with_installation_context( $form );
		$details                   = $payload['installation_details'];

		self::assertSame( 'Unavailable', $details['Diagnostic Git provider']['Git provider'] );
		if ( is_string( $hostile ) ) {
			self::assertSame( 'Unavailable', $details['Diagnostic Git provider']['Git provider code'] );
		}
		TroubleshootingTestFixtures::assert_fields( $details['Core updates'], array_fill_keys( array_merge( array_column( self::CORE_UPDATE_SAMPLES, 0 ), array( 'Last check (UTC)' ) ), 'Unavailable' ) );
		TroubleshootingTestFixtures::assert_none_contained( is_string( $hostile ) && '' !== $hostile ? array( 'canary', 'private-owner/private-repository', $hostile ) : array( 'canary', 'private-owner/private-repository' ), $payload['report'] );
		self::assertSame( $payload['report'], $service->with_installation_context( $payload )['report'] );
	}

	public function test_operator_check_context_projects_only_safe_recorded_values(): void {
		$reject_metadata          = false;
		$service                  = $this->service( array( $this->provider( runs: $provider_runs, reject_metadata: $reject_metadata ) ) );
		$form                     = $service->form_payload();
		$reject_metadata          = true;
		$form['core_self_update'] = TroubleshootingTestFixtures::assoc( last_successful_check: 1699999000, last_check_outcome: 'failed', last_check_code: 'check_failed', check_cooldown_until: 1700000300 );
		$labels                   = array( 'Last successful operator check (UTC)', 'Last operator check outcome', 'Last operator check code', 'Operator check cooldown until (UTC)' );
		$rows                     = $service->with_installation_context( $form )['installation_details']['Core updates'];
		self::assert_fields( $rows, $labels, array( gmdate( 'c', 1699999000 ), 'failed', 'check_failed', gmdate( 'c', 1700000300 ) ) );
		self::assertArrayNotHasKey( 'Next check (UTC)', $rows );

		foreach ( array( 'success', 'skipped', 'unknown', 'rejected' ) as $outcome ) {
			$form['core_self_update']['last_check_outcome'] = $outcome;
			self::assertSame( $outcome, $service->with_installation_context( $form )['installation_details']['Core updates']['Last operator check outcome'], $outcome );
		}

		$form['core_self_update'] = TroubleshootingTestFixtures::assoc( last_successful_check: 0, check_cooldown_until: 253402300800, last_check_outcome: 'injected', last_check_code: '/private/path' );
		$payload                  = $service->with_installation_context( $form );
		TroubleshootingTestFixtures::assert_fields( $payload['installation_details']['Core updates'], array_fill_keys( $labels, 'Unavailable' ) );
		self::assertStringNotContainsString( '/private/path', $payload['report'] );
		self::assertSame( 0, $provider_runs );
	}

	public function test_activity_captures_actor_before_provider_work(): void {
		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();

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
		self::assertSame( array( 17, 29 ), array( $connection->inserted[0]['actor'], get_current_user_id() ) );
	}

	public function test_activity_records_status_counts_using_registered_metadata_without_leaking_secrets(): void {
		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();
		$reject_metadata           = false;
		$provider                  = $this->provider(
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
		self::assertSame( array( false, 1 ), array( $payload['partial'], $provider_runs ) );
		self::assertCount( 1, $connection->inserted );
		TroubleshootingTestFixtures::assert_assoc( $connection->inserted[0], provider: 'gh', subject_identity: 'gh', subject_type: 'provider', adoption_token: null );
		$writes = self::activity_updates( $connection );
		self::assertCount( 1, $writes );
		self::assertSame( array( 'failed', 'diagnostics.failed' ), array_slice( $writes[0]['args'], 0, 2 ) );
		$counts = TroubleshootingTestFixtures::decode_json( (string) $writes[0]['args'][4] );
		self::assertCount( 5, $counts );
		TroubleshootingTestFixtures::assert_assoc( $counts, diagnostic_failed: 1, diagnostic_not_configured: 1, diagnostic_passed: 5, diagnostic_warning: 1, partial_reason: null );
		$recorded = wp_json_encode( array( $connection->prepared, $connection->inserted ) );
		self::assertIsString( $recorded );
		TroubleshootingTestFixtures::assert_none_contained( array( 'private-exception-canary', 'credential-canary', 'private-owner/private-repository', 'Remote check failed.' ), $recorded );
	}

	public function test_partial_and_failed_storage_leave_diagnostic_budget_and_payload_unchanged(): void {
		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();
		$provider                  = $this->provider( 'gh', static fn ( ProviderDiagnosticRequest $request ): array => self::exhaust_remote_calls( $request ), runs: $provider_runs );
		$service                   = $this->service( array( $provider ), activity: $activity );
		$payload                   = $service->diagnose( 'gh', null, null );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		$writes = self::activity_updates( $connection );
		self::assertSame( 'diagnostics.partial', $writes[0]['args'][1] );
		self::assertStringContainsString( 'remote_calls_exhausted', (string) $writes[0]['args'][4] );
		$connection->fail_insert = true;
		self::assertSame( $payload, $service->diagnose( 'gh', null, null ) );
		self::assertSame( 2, $provider_runs );
	}

	public function test_warning_and_not_configured_remain_distinct_from_passed(): void {
		foreach ( array( array( 'pass', 'succeeded', 'diagnostics.passed' ), array( 'warning', 'rejected', 'diagnostics.warning' ), array( 'not_configured', 'skipped', 'diagnostics.not_configured' ) ) as [ $result_status, $status, $reason ] ) {
			[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();
			$provider                  = $this->provider( 'gh', static fn (): array => array( new ProviderDiagnosticResult( $result_status, 'gh.check', 'The check completed.', 'Review configuration.' ) ) );
			$this->service( array( $provider ), activity: $activity )->diagnose( 'gh', null, null );
			self::assertSame( array( $status, $reason, '' ), array_slice( self::activity_updates( $connection )[0]['args'], 0, 3 ), $result_status );
		}
	}

	public function test_passive_form_unexpected_failure_and_missing_provider_preserve_activity_boundaries(): void {
		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();
		$exception                 = new RuntimeException( 'unexpected-private-canary' );
		$provider                  = $this->provider( runs: $provider_runs );
		$service                   = $this->service( array( $provider ), $this->local_fixture( on_run: static fn () => throw $exception ), activity: $activity );

		self::assertFalse( $service->form_payload()['ran'] );
		self::assertCount( 0, $connection->inserted );
		self::assertSame( $exception, self::assert_throws( RuntimeException::class, static fn (): array => $service->diagnose( 'gh', null, null ) ) );
		self::assertSame( array( array(), 'incomplete', 0 ), array( self::activity_updates( $connection ), $connection->inserted[0]['status'], $provider_runs ) );

		[ $missing_activity, $missing_connection ] = TroubleshootingTestFixtures::activity_store();
		$missing_payload                           = $this->service( array(), activity: $missing_activity )->diagnose( 'unknown-provider', null, null );
		self::assertSame( array( 'provider_unavailable', array() ), array( $missing_payload['partial_reason'], $missing_connection->inserted ) );
		self::assertNotEmpty( $missing_payload['results'] );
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

		self::assertSame( array( false, array( 'gh' => 'GitHub fixture' ), array( 'gh' ), 0, 0 ), array( $payload['ran'], $payload['providers'], array_keys( $payload['credentials'] ), $local_runs, $provider_runs ) );
		self::assertCount( 1, $payload['credentials']['gh'] );
		self::assertSame( array( array( 'id', 'label' ), array( 'site-private', 'Site private access' ) ), array( array_keys( $payload['credentials']['gh'][0] ), array_values( $payload['credentials']['gh'][0] ) ) );
		self::assertArrayNotHasKey( 'configuration', $payload['credentials']['gh'][0] );
		self::assertArrayNotHasKey( 'secret', $payload['credentials']['gh'][0] );
	}

	public function test_runs_only_the_selected_provider_and_preserves_deterministic_order(): void {
		$selected = $this->provider( 'gh', array( 'gh.connectivity', 'gh.credential' ), runs: $selected_runs );
		$idle     = $this->provider( 'bb', runs: $idle_runs );
		$payload  = $this->service( array( $selected, $idle ) )->diagnose( 'gh', 'private-profile', 'owner/repository' );

		self::assertSame( array( false, 1, 0 ), array( $payload['partial'], $selected_runs, $idle_runs ) );
		self::assertSame( array_merge( self::LOCAL_CODES, array( 'gh.connectivity', 'gh.credential' ) ), array_column( $payload['results'], 'code' ) );
		TroubleshootingTestFixtures::assert_none_contained( array( 'private-profile', 'owner/repository' ), $payload['report'] );
	}

	#[TestWith( array( 'unknown-provider', null, 'provider_unavailable', 5, '', false, false ), 'invalid provider' )]
	#[TestWith( array( 'gh', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'provider_results_invalid', 5, 'gh', false, false ), 'malformed credential' )]
	#[TestWith( array( 'gh', null, 'local_incomplete', 1, 'gh', true, false ), 'local partial' )]
	#[TestWith( array( 'gh', null, 'deadline_exhausted', 5, 'gh', false, true ), 'deadline before local' )]
	public function test_pre_provider_guard_stops_before_provider_work_with_partial_state( string $provider_arg, ?string $credential_id, string $expected_reason, int $expected_count, string $expected_selected, bool $local_partial, bool $expire_during_local ): void {
		$now      = 0.0;
		$provider = $this->provider( runs: $provider_runs );
		$local    = $this->local_fixture(
			$local_partial ? self::diagnostic_results( 'local.multisite' ) : self::local_results(),
			$local_partial,
			$expire_during_local ? static function () use ( &$now ): void {
				$now = 11.0;
			} : null
		);
		$payload  = $this->service( array( $provider ), $local, $expire_during_local ? self::clock( $now ) : null )->diagnose( $provider_arg, $credential_id, null );
		self::assertSame( array( true, $expected_reason, $expected_selected, 0 ), array( $payload['partial'], $payload['partial_reason'], $payload['selected_provider'], $provider_runs ) );
		self::assertCount( $expected_count, $payload['results'] );
	}

	#[TestWith( array( false, 6 ), 'translated into result' )]
	#[TestWith( array( true, 5 ), 'followed by provider exception' )]
	public function test_caught_sixth_claim_records_remote_budget_exhaustion( bool $throw_after_catch, int $expected_count ): void {
		$observed_calls = null;
		$provider       = $this->provider(
			'gh',
			static function ( ProviderDiagnosticRequest $request ) use ( $throw_after_catch, &$observed_calls ): array {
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
				return self::diagnostic_results( 'gh.connectivity' );
			}
		);
		$payload        = $this->service( array( $provider ) )->diagnose( 'gh', null, null );
		self::assertSame( array( 5, 'remote_calls_exhausted' ), array( $observed_calls, $payload['partial_reason'] ) );
		self::assertCount( $expected_count, $payload['results'] );
		self::assertStringNotContainsString( 'canary', $payload['report'] );
	}

	/**
	 * @param list<string>                  $provider_codes
	 * @param 'none'|'diagnose'|'readiness' $expire_during
	 */
	#[TestWith( array( array( 'gh.one', 'gh.two', 'gh.three', 'gh.four' ), false, 'none', 'result_limit_exhausted', 8, null, 0 ), 'clamps provider output without displacing local rows' )]
	#[TestWith( array( array( 'gh.late' ), false, 'diagnose', 'deadline_exhausted', 5, null, 0 ), 'discards provider rows returned after deadline' )]
	#[TestWith( array( array( 'gh.connectivity', 'gh.credential' ), true, 'readiness', 'deadline_exhausted', 8, 'gh.webhook', 1 ), 'webhook readiness uses final slot and shares deadline' )]
	#[TestWith( array( array( 'gh.one', 'gh.two', 'gh.three' ), true, 'none', null, 8, null, 0 ), 'webhook readiness skipped when provider fills limit' )]
	public function test_provider_limits_deadlines_and_webhook_readiness_slots( array $provider_codes, bool $with_webhook, string $expire_during, ?string $expected_reason, int $expected_count, ?string $expected_last_code, int $expected_readiness_runs ): void {
		$now            = 0.0;
		$readiness_runs = 0;
		$diagnose       = 'diagnose' === $expire_during
			? static function () use ( &$now, $provider_codes ): array {
				$now = 11.0;
				return self::diagnostic_results( ...$provider_codes );
			}
			: $provider_codes;
		$readiness      = 'readiness' === $expire_during
			? static function () use ( &$now ): ProviderDiagnosticResult {
				$now = 11.0;
				return self::diagnostic_result( 'gh.webhook' );
			}
			: null;
		$provider       = $with_webhook ? $this->webhook_provider( $provider_codes, $readiness, $readiness_runs ) : $this->provider( 'gh', $diagnose );
		$payload        = $this->service( array( $provider ), clock: 'none' === $expire_during ? null : self::clock( $now ) )->diagnose( 'gh', null, null );
		$codes          = array_column( $payload['results'], 'code' );

		self::assertSame( array( null !== $expected_reason, $expected_reason, $expected_readiness_runs ), array( $payload['partial'], $payload['partial_reason'], $readiness_runs ) );
		self::assertCount( $expected_count, $payload['results'] );
		self::assertSame( self::LOCAL_CODES, array_slice( $codes, 0, 5 ) );
		if ( null !== $expected_last_code ) {
			self::assertSame( $expected_last_code, $codes[ $expected_count - 1 ] );
		}
	}

	public function test_wrong_prefix_and_duplicate_provider_results_are_safely_rejected(): void {
		foreach ( array( array( 'wrong prefix', self::diagnostic_results( 'bb.wrong' ) ), array( 'duplicate code', self::diagnostic_results( 'gh.same', 'gh.same' ) ), array( 'non-result item', array( 'not-a-result' ) ) ) as [ $case, $provider_results ] ) {
			$payload = $this->service( array( $this->provider( 'gh', static fn (): array => $provider_results ) ) )->diagnose( 'gh', null, null );
			self::assertSame( 'provider_results_invalid', $payload['partial_reason'], $case );
			self::assertSame( self::LOCAL_CODES, array_slice( array_column( $payload['results'], 'code' ), 0, 5 ), $case );
		}
	}

	public function test_retained_webhook_rejection_does_not_crowd_out_webhook_readiness_or_bleed_across_providers(): void {
		$store        = TroubleshootingTestFixtures::in_memory_webhook_store();
		$provider     = $this->webhook_provider( array( 'gh.connectivity', 'gh.credential' ), readiness_runs: $readiness_runs );
		$service      = $this->service( array( $provider ), $this->local_fixture( webhook_state: $store ) );
		$assert_phase = static function ( string $label, int $expected_count, int $expected_readiness, bool $expect_rejection ) use ( $service, &$readiness_runs ): void {
			$payload = $service->diagnose( 'gh', null, null );
			$codes   = array_column( $payload['results'], 'code' );
			self::assertSame( array( false, $expected_readiness ), array( $payload['partial'], $readiness_runs ), $label );
			self::assertCount( $expected_count, $payload['results'], $label );
			self::assertContains( 'gh.webhook', $codes, $label );
			self::assertSame( $expect_rejection, in_array( 'local.webhook_intake.rejected', $codes, true ), $label );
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
		$runs     = self::retained_runs( $memory );
		$provider = $this->provider(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'fail', 'gh.credential.invalid', 'Private project prose canary.', 'Contact the private person canary.' ),
				new ProviderDiagnosticResult( 'warning', 'gh.privatecanary', 'Private repository prose canary.', 'Review private ref canary.' ),
			),
			runs: $provider_runs
		);
		$second   = $this->provider( 'bb', static fn ( ProviderDiagnosticRequest $request ): array => self::exhaust_remote_calls( $request ), runs: $second_runs );
		$local    = $this->local_fixture( runs: $local_runs );
		$service  = $this->service( array( $provider, $second ), $local, retained_runs: $runs );

		$immediate = $service->diagnose( 'gh', 'credential-canary', 'private-owner/private-repository' );
		self::assertSame( array( true, 'Private project prose canary.' ), array( $immediate['retention_available'] ?? false, $immediate['results'][5]['message'] ) );

		$partial = $service->diagnose( 'bb', null, null );
		TroubleshootingTestFixtures::assert_assoc( $partial, partial_reason: 'remote_calls_exhausted', retention_available: true );
		self::assertCount( 2, $runs->available()['runs'] );
		self::assertSame( array( 'fail', 'provider.check' ), array( $runs->available()['runs'][0]['results'][5]['status'], $runs->available()['runs'][0]['results'][6]['code'] ) );

		$reloaded       = new DiagnosticRunFixture( $memory );
		$reloaded->time = $runs->time;
		$captured       = $this->support_service( array( $provider, $second ), $local, $reloaded )->generate_support_report( array() );
		$data           = self::report_diagnostics( $captured['text'] )['retained'];
		self::assertSame( array( 'Included', 'gh.credential.invalid', true, true, 'remote_calls_exhausted' ), array( $data['state'], $data['runs'][0]['results'][5]['code'], $data['runs'][0]['credential_selected'], $data['runs'][1]['partial'], $data['runs'][1]['partial_reason'] ) );
		self::assertIsString( $memory->raw );
		TroubleshootingTestFixtures::assert_none_contained( array( 'canary', 'private-owner/private-repository', 'gh.privatecanary' ), $memory->raw, $captured['text'] );
		self::assertSame( array( 2, 2, 2 ), array( $provider_runs, $second_runs, $local_runs ) );
	}

	public function test_support_capture_runs_each_admitted_provider_without_selection_or_retention(): void {
		$this->allow_active_support_capabilities();
		$requests = array();
		$first    = $this->recording_provider( 'gh', $requests, array( 'gh.basic' ), runs: $first_runs );
		$second   = $this->recording_provider( 'bb', $requests, array( 'bb.basic' ), runs: $second_runs );
		$runs     = self::retained_runs( $memory );
		$local    = $this->local_fixture( support_runs: $support_runs );
		$report   = $this->support_service( array( $first, $second ), $local, $runs )->generate_support_report( array() )['text'];

		self::assertSame( array( 1, 1, 1, null ), array( $support_runs, $first_runs, $second_runs, $memory->raw ) );
		self::assertCount( 2, $requests );
		foreach ( $requests as $index => $request ) {
			self::assertSame( array( null, null ), array( $request->get_credential_id(), $request->get_repository() ), 'request #' . $index );
		}
		$data = self::report_diagnostics( $report )['fresh'];
		self::assertSame( 'completed', $data['state'] );
		self::assertEqualsCanonicalizing( array( 'GitHub', 'Bitbucket Cloud' ), array_column( $data['providers'], 'provider' ) );
	}

	public function test_support_capture_stops_after_local_partial_and_exports_provider_failure_states(): void {
		$this->allow_active_support_capabilities();
		$provider = $this->provider( 'gh', static fn (): array => throw new RuntimeException( 'provider-private-canary' ), runs: $provider_runs );
		$local    = $this->local_fixture( self::diagnostic_results( 'local.partial' ), true, support_runs: $support_runs );
		$diag     = self::report_diagnostics( $this->support_service( array( $provider ), $local )->generate_support_report( array() )['text'] );
		self::assertSame( array( 1, 0, 'local_incomplete', array() ), array( $support_runs, $provider_runs, $diag['fresh']['state'], $diag['fresh']['providers'] ) );
		self::assertContains( 'local_incomplete', $diag['coverage_reasons'] );

		$report = $this->support_service( array( $provider ) )->generate_support_report( array() )['text'];
		$diag   = self::report_diagnostics( $report );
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
				$local_decoded = TroubleshootingTestFixtures::decode_json( $local_report );
				self::assertSame( array( 'local_incomplete', 0 ), array( $local_decoded['sections']['diagnostics']['data']['fresh']['state'], $provider_runs ) );
				self::assertCount( 1, $local_decoded['sections']['logging']['data']['entries'] );
				$entry = $local_decoded['sections']['logging']['data']['entries'][0];
				self::assertSame( array( 'local diagnostic operation failed', 'support_report_local_diagnostics', '77' ), array( $entry['message'], $entry['step'], $entry['cause'] ) );

				$provider_report  = $this->support_service( array( $provider ), capture: $capture, report_clock: $clock )->generate_support_report( array() )['text'];
				$provider_decoded = TroubleshootingTestFixtures::decode_json( $provider_report );
				self::assertSame( 'provider_unavailable', $provider_decoded['sections']['diagnostics']['data']['fresh']['providers'][0]['state'] );
				self::assertCount( 2, $provider_decoded['sections']['logging']['data']['entries'] );
				$entry = $provider_decoded['sections']['logging']['data']['entries'][1];
				self::assertSame( array( 'provider diagnostic operation failed', 'support_report_provider_diagnostics', '88' ), array( $entry['message'], $entry['step'], $entry['cause'] ) );

				$raw_capture = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
				self::assertStringContainsString( '"provider":"gh"', $raw_capture );
				TroubleshootingTestFixtures::assert_none_contained( array( 'local-secret-canary', 'provider-secret-canary', '/var/www/wp-config.php', 'ghp_secret1234567890', 'Authorization', 'token123' ), $raw_capture, $local_report, $provider_report );
				self::assertStringNotContainsString( 'RuntimeException', $provider_report );
			}
		);
	}

	public function test_fresh_support_diagnostics_emits_zero_warnings_when_capture_file_is_read_only(): void {
		$this->allow_active_support_capabilities();
		$this->with_temp_capture(
			'ran-fresh-support-ro-path-canary-',
			function ( TemporaryDebugCapture $capture, string $directory ): void {
				$service = $this->support_service( array(), $this->local_fixture( on_support_run: static fn () => throw new RuntimeException( 'local-secret-canary ' . __FILE__, 77 ) ), capture: $capture, report_clock: static fn (): float => 1700000000.0 );
				$report  = self::assert_no_php_warnings( static fn (): string => $service->generate_support_report( array() )['text'] );
				self::assertSame( 'local_incomplete', self::report_diagnostics( $report )['fresh']['state'] );
				TroubleshootingTestFixtures::assert_none_contained( array( $directory, 'ran-fresh-support-ro-path-canary', 'local-secret-canary' ), $report );
			},
			read_only: true
		);
	}

	public function test_retention_failure_or_scope_change_preserves_immediate_diagnostics(): void {
		foreach ( array( array( 'storage refuses write', true, false ), array( 'scope changes mid-run', false, true ) ) as [ $case, $refuse_storage, $mutate_scope ] ) {
			$runs     = self::retained_runs( $memory, refuse: $refuse_storage );
			$provider = $this->provider(
				'gh',
				static function () use ( $runs, $mutate_scope ): array {
					if ( $mutate_scope ) {
						$runs->identity = array(
							'site' => 1,
							'user' => 2,
						);
					}
					return self::diagnostic_results( 'gh.check' );
				}
			);
			$service  = $this->service( array( $provider ), retained_runs: $runs );
			$result   = $service->diagnose( 'gh', null, null );
			self::assertSame( array( false, true, 'gh.check', null ), array( $result['retention_available'] ?? null, $result['ran'], $result['results'][5]['code'], $memory->raw ), $case );
			self::assertCount( 6, $result['results'], $case );

			if ( $refuse_storage ) {
				$writes = $memory->writes;
				self::assertSame( 'provider_unavailable', $service->diagnose( 'unknown-provider', null, null )['partial_reason'] );
				self::assertSame( $writes, $memory->writes );
			}
		}
	}

	public function test_standing_installation_facts_never_enumerate_credentials_or_execute_operations(): void {
		$reject_metadata = false;
		$registry        = new ProviderRegistry( array( $this->provider( runs: $provider_runs, reject_metadata: $reject_metadata ) ) );
		$reject_metadata = true;
		$service         = new TroubleshootingService( $this->local_fixture( runs: $local_runs ), $registry, secrets: $this->secrets_fixture( array(), profile_reads: $profile_reads, maintenance_reads: $maintenance_reads ) );

		[ $facts, $options_read ] = self::record_option_reads( static fn (): array => $service->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) ) );
		self::assertSame( array( array(), array( 'status' => 'not_checked' ), 'Not set', false, null ), array( $facts['credentials'], $facts['storage'], $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'], $facts['ran'], $facts['github_supplier'] ) );
		self::assertArrayHasKey( 'PHP', $facts['environment'] );
		foreach ( array( 'RAN_BOOSTER_PROVIDER_API_VERSION', 'RAN_BOOSTER_ADDON_API_VERSION', 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 'RAN_BOOSTER_PORTABILITY_API_VERSION', 'RAN_BOOSTER_RUNTIME_MODE' ) as $constant ) {
			self::assertArrayHasKey( $constant, $facts['booster'], $constant );
		}
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );
		self::assertSame( array( 0, 0, 0, 0 ), array( $local_runs, $provider_runs, $profile_reads, $maintenance_reads ) );
		self::assertSame( 'GitHub is provided by Alpha.', $service->installation_payload( array( 'message' => 'GitHub is provided by Alpha.' ), array() )['github_supplier'] );
		self::assertSame( array( 0, 0 ), array( $provider_runs, $maintenance_reads ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestWith( array( true, 'Enabled; source=code; locked' ), 'true constant' )]
	#[TestWith( array( false, 'Disabled; source=code; locked' ), 'false constant' )]
	#[TestWith( array( 'yes', 'Invalid; effective default Enabled' ), 'invalid string' )]
	public function test_installation_payload_reports_deployment_failure_emails_constant_without_reading_preferences_option( mixed $constant_value, string $expected ): void {
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		[ $facts, $options_read ] = self::record_option_reads( fn (): array => $this->service( array() )->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) ) );
		self::assertSame( $expected, $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );
	}

	public function test_retained_implementation_attribution_does_not_change_with_replacement_class(): void {
		$runs = self::retained_runs();
		$this->service( array( $this->provider() ), retained_runs: $runs )->diagnose( 'gh', null, null );
		$attribution = $runs->available()['runs'][0]['implementation'];
		$current     = new InstallationFacts( new ProviderRegistry( array( $this->webhook_provider( array( 'gh.connectivity' ) ) ) ) );
		self::assertNotSame( $attribution, $current->implementation( 'gh' ) );

		$report = ( new SupportReport( $current, $runs ) )->generate( array() );
		self::assertStringContainsString( 'Implementation 1', $report['text'] );
		self::assertSame( 'Implementation 2', self::report_diagnostics( $report['text'] )['retained']['runs'][0]['implementation'] );
		self::assertStringNotContainsString( $attribution, $report['text'] );
		self::assertSame( $attribution, $runs->available()['runs'][0]['implementation'] );
	}

	public function test_missing_report_collector_returns_valid_json_without_active_checks(): void {
		$report = $this->service( array( $this->provider( runs: $provider_runs ) ), $this->local_fixture( support_runs: $support_runs ) )->generate_support_report( array() );
		$data   = TroubleshootingTestFixtures::decode_json( $report['text'] );
		self::assertSame( array( 2, 'Unavailable', array(), 0, 0 ), array( $data['schema_version'], $data['coverage'], $data['sections'], $support_runs, $provider_runs ) );
		self::assertMatchesRegularExpression( '/^ran-booster-support-\d{8}-\d{6}\.json$/', $report['filename'] );
	}

	public function test_omitted_provider_runs_core_and_all_registered_providers_with_retention_and_activity(): void {
		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();
		$runs                      = self::retained_runs();
		$gh_requests               = array();
		$bb_requests               = array();
		$github                    = $this->recording_provider( 'gh', $gh_requests, array( 'gh.connectivity' ), runs: $github_runs );
		$bitbucket                 = $this->recording_provider( 'bb', $bb_requests, array( 'bb.connectivity' ), runs: $bitbucket_runs );
		$service                   = $this->service( array( $github, $bitbucket ), $this->local_fixture( runs: $local_runs ), activity: $activity, retained_runs: $runs );

		self::assertSame( '', $service->form_payload()['selected_provider'], 'Multi-provider form defaults to all registered providers.' );
		TroubleshootingTestFixtures::assert_assoc( $service->diagnose( null, 'cross-provider-cred', 'owner/typed-repo' ), ran: false, selected_provider: '', credential_id: 'cross-provider-cred', repository: 'owner/typed-repo', validation_error: 'Choose a Git provider before checking a saved credential or repository.' );
		self::assertSame( array( 0, 0, 0, array(), array() ), array( $local_runs, $github_runs, $bitbucket_runs, $connection->inserted, $runs->available()['runs'] ) );

		$payload = $service->diagnose( null, null, null );
		TroubleshootingTestFixtures::assert_assoc( $payload, ran: true, partial: false, selected_provider: '', retention_available: true );
		self::assertSame( array( 1, 1, 1 ), array( $local_runs, $github_runs, $bitbucket_runs ) );
		foreach ( array( array( 'gh', $gh_requests[0] ), array( 'bb', $bb_requests[0] ) ) as [ $code, $request ] ) {
			self::assertSame( array( null, null ), array( $request->get_credential_id(), $request->get_repository() ), $code );
		}
		self::assertSame( array_merge( self::LOCAL_CODES, array( 'bb.connectivity', 'gh.connectivity' ) ), array_column( $payload['results'], 'code' ) );
		self::assertCount( 2, $runs->available()['runs'] );
		self::assertSame( array( 'bb', 'gh' ), array_column( $connection->inserted, 'provider' ) );

		$now                              = 100.0;
		$slow_bitbucket                   = $this->provider(
			'bb',
			static function () use ( &$now ): array {
				$now += ProviderDiagnosticRequest::MAX_SECONDS + 1.0;
				return self::diagnostic_results( 'bb.connectivity' );
			},
			runs: $slow_bb_runs
		);
		$uncontacted_github               = $this->provider( 'gh', array( 'gh.connectivity' ), runs: $uncontacted_gh_runs );
		[ $deadline_runs, $prior_gh_run ] = $this->assert_sweep_budget_skips_uncontacted( 'gh', $uncontacted_github, $uncontacted_gh_runs, array( $uncontacted_github, $slow_bitbucket ), 'deadline_exhausted', array( 'bb' ), self::clock( $now ) );
		self::assertSame( 1, $slow_bb_runs );
		self::assertArrayHasKey( 'bb', self::runs_by_provider( $deadline_runs ) );

		[ $local_fail_activity, $local_fail_connection ] = TroubleshootingTestFixtures::activity_store();
		$local_fail_payload                              = $this->service( array( $uncontacted_github, $slow_bitbucket ), $this->local_fixture( self::diagnostic_results( 'local.one' ), partial: true ), activity: $local_fail_activity, retained_runs: $deadline_runs )->diagnose( null );
		self::assertSame( array( 'local_incomplete', array(), $prior_gh_run ), array( $local_fail_payload['partial_reason'], $local_fail_connection->inserted, self::runs_by_provider( $deadline_runs )['gh'] ) );

		$pe_fixture   = $this->provider( 'pe', array( 'pe.connectivity' ), runs: $pe_runs );
		$call_burners = array_map(
			fn ( string $code ): RepositoryProvider => $this->provider(
				$code,
				static function ( ProviderDiagnosticRequest $request ) use ( $code ): array {
					self::exhaust_remote_calls( $request, ProviderDiagnosticRequest::MAX_REMOTE_CALLS );
					return self::diagnostic_results( $code . '.connectivity' );
				}
			),
			array( 'pa', 'pb', 'pc', 'pd' )
		);
		$this->assert_sweep_budget_skips_uncontacted( 'pe', $pe_fixture, $pe_runs, array_merge( $call_burners, array( $pe_fixture ) ), 'remote_calls_exhausted', array( 'pa', 'pb', 'pc', 'pd' ) );

		$single_requests = array();
		$single_payload  = $this->service( array( $this->recording_provider( 'gh', $single_requests, array( 'gh.credential' ) ) ) )->diagnose( null, 'sole-cred', 'owner/repo' );
		self::assertSame( array( 'gh', 'sole-cred', 'owner/repo' ), array( $single_payload['selected_provider'], $single_requests[0]->get_credential_id(), $single_requests[0]->get_repository() ) );

		[ $empty_activity, $empty_connection ] = TroubleshootingTestFixtures::activity_store();
		$empty_payload                         = $this->service( array(), activity: $empty_activity )->diagnose( null, null, null );
		self::assertSame( array( 'provider_unavailable', array() ), array( $empty_payload['partial_reason'], $empty_connection->inserted ) );
		self::assertCount( 5, $empty_payload['results'] );
	}

	public function test_invalid_constant_surfaces_safe_warning_in_diagnostics_without_blocking_saved_credentials(): void {
		$leaked_token   = 'ghp_' . str_repeat( 'q', 36 );
		$gh_error       = 'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.';
		$gh_remediation = 'Fix or remove RAN_BOOSTER_GH_TOKEN in wp-config.php, or use a saved credential instead.';
		$classic_kind   = array( new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', '', array(), 'Classic' ) );
		$catalog        = new ProviderSecretPolicyCatalog();
		foreach ( array(
			array( 'gh', 'RAN_BOOSTER_GH_TOKEN', static fn ( #[\SensitiveParameter] array $constants ): ?array => null === ( $constants['RAN_BOOSTER_GH_TOKEN'] ?? null ) ? null : throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, $gh_error ) ),
			array(
				'bb',
				'RAN_BOOSTER_BB_TOKEN',
				static function ( #[\SensitiveParameter] array $constants ) use ( $leaked_token ): ?array {
					unset( $constants );
					throw new RuntimeException( esc_html( 'Hostile provider failure ' . $leaked_token ) );
				},
			),
		) as [ $code, $constant, $resolver ] ) {
			$provider_code = ProviderCode::parse( $code );
			$catalog->register( $provider_code, new StandardCredentialPolicy( $provider_code, $classic_kind, constant_names: array( $constant ), from_constants: $resolver ), null );
		}

		$path = $this->make_temp_dir( 'ran-booster-troubleshooting-invalid-const-' ) . '/secrets.json';
		try {
			$saved_id = SecretsFileTestFactory::create( $path, array(), $catalog )->save_credential( 'gh', null, TroubleshootingTestFixtures::assoc( label: 'Saved classic token', kind: 'classic', configuration: array() ), 'ghp_' . str_repeat( 'a', 36 ), true );
			$secrets  = SecretsFileTestFactory::create(
				$path,
				array(
					'RAN_BOOSTER_GH_TOKEN' => false,
					'RAN_BOOSTER_BB_TOKEN' => $leaked_token,
				),
				$catalog
			);
			$service  = $this->service( array( $this->provider( 'gh', array( 'gh.credential.not_configured' ) ), $this->provider( 'bb', array( 'bb.credential.not_configured' ) ) ), secrets: $secrets );
			$gh_creds = $service->form_payload()['credentials']['gh'] ?? null;
			self::assertIsArray( $gh_creds );
			self::assertCount( 1, $gh_creds );
			self::assertSame( array( array( 'id', 'label' ), array( $saved_id, 'Saved classic token' ) ), array( array_keys( $gh_creds[0] ), array_values( $gh_creds[0] ) ) );

			$constant_warnings = static fn ( array $payload ): array => array_values( array_filter( $payload['results'], static fn ( array $row ): bool => 'local.credential_constant.invalid' === $row['code'] ) );
			$warnings          = $constant_warnings( $service->diagnose( 'gh' ) );
			self::assertCount( 1, $warnings );
			self::assertSame( array( ProviderDiagnosticResult::WARNING, $gh_error, $gh_remediation ), array( $warnings[0]['status'], $warnings[0]['message'], $warnings[0]['remediation'] ) );

			$sweep          = $service->diagnose( null );
			$sweep_warnings = $constant_warnings( $sweep );
			self::assertCount( 2, $sweep_warnings );
			self::assertSame( array( 'Provider credential constants could not be validated.', $gh_error ), array_column( $sweep_warnings, 'message' ) );
			self::assertSame( array( 'Fix or remove RAN_BOOSTER_BB_TOKEN in wp-config.php, or use a saved credential instead.', $gh_remediation ), array_column( $sweep_warnings, 'remediation' ) );
			TroubleshootingTestFixtures::assert_none_contained( array( $leaked_token, 'Hostile provider failure' ), $sweep['report'], $sweep_warnings[0]['message'] );
		} finally {
			InMemorySiteKeyStore::reset( $path );
		}
	}

	private function allow_active_support_capabilities(): void {
		unset( $GLOBALS['ran_booster_purger_test_can_manage'] );
		$GLOBALS['ran_booster_test_capabilities'] = array();
	}

	/** @return list<ProviderDiagnosticResult> */
	private static function local_results(): array {
		return self::diagnostic_results( ...self::LOCAL_CODES );
	}

	/** @return list<ProviderDiagnosticResult> */
	private static function diagnostic_results( string ...$codes ): array {
		return array_map( static fn ( string $code ): ProviderDiagnosticResult => self::diagnostic_result( $code ), array_values( $codes ) );
	}

	private static function diagnostic_result( string $code ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, $code, 'The check completed safely.', 'No action is required.' );
	}

	/** @param Closure(ProviderDiagnosticRequest): array<int, mixed> $on_run */
	private static function diagnostics_stub( Closure $on_run ): ProviderDiagnostics {
		return new class( $on_run ) implements ProviderDiagnostics {
			/** @param Closure(ProviderDiagnosticRequest): array<int, mixed> $on_run */
			public function __construct( private readonly Closure $on_run ) {}
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				/** @var list<ProviderDiagnosticResult> $results */
				$results = ( $this->on_run )( $request );
				return $results;
			}
		};
	}

	/**
	 * @param list<ProviderDiagnosticResult>|null $results
	 * @param-out int                             $runs
	 * @param-out int                             $support_runs
	 */
	private function local_fixture( ?array $results = null, bool $partial = false, ?Closure $on_run = null, ?WebhookStateStore $webhook_state = null, ?Closure $on_support_run = null, ?int &$runs = null, ?int &$support_runs = null ): LocalTroubleshootingService {
		$runs         = 0;
		$support_runs = 0;
		$response     = array(
			'results' => $results ?? self::local_results(),
			'partial' => $partial,
		);
		$hook         = static function ( int &$counter, ?Closure $callback ): Closure {
			return static function () use ( &$counter, $callback ): void {
				++$counter;
				if ( null !== $callback ) {
					$callback();
				}
			};
		};

		return new class( $response, $hook( $runs, $on_run ), $hook( $support_runs, $on_support_run ), $webhook_state ) extends LocalTroubleshootingService {
			/** @param array{results: list<ProviderDiagnosticResult>, partial: bool} $response */
			public function __construct( private readonly array $response, private readonly Closure $run_hook, private readonly Closure $support_hook, ?WebhookStateStore $webhook_state ) {
				parent::__construct( new SecretsFile( '/unused/ran-booster-troubleshooting.php', array() ), webhook_state: $webhook_state );
			}
			public function diagnose(): array {
				( $this->run_hook )();
				return $this->response;
			}
			public function diagnose_for_support_report(): array {
				( $this->support_hook )();
				return $this->response;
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
			is_array( $diagnose )        => static fn (): array => self::diagnostic_results( ...$diagnose ),
			default                      => static fn (): array => array(),
		};

		return new StubRepositoryProvider(
			static function () use ( $code, &$reject_metadata ): ProviderMetadata {
				if ( $reject_metadata ) {
					throw new RuntimeException( 'Metadata callback must not run after registration.' );
				}
				return new ProviderMetadata( ProviderCode::parse( $code ), 'GitHub fixture', 'https://example.test/', 'Owner' );
			},
			self::diagnostics_stub(
				static function ( ProviderDiagnosticRequest $request ) use ( &$runs, $callback ): array {
					++$runs;
					return $callback( $request );
				}
			)
		);
	}

	/**
	 * @param list<ProviderDiagnosticRequest> $requests
	 * @param list<string>                    $codes
	 * @param-out int                         $runs
	 */
	private function recording_provider( string $code, array &$requests, array $codes, ?int &$runs = null ): RepositoryProvider {
		return $this->provider(
			$code,
			static function ( ProviderDiagnosticRequest $request ) use ( &$requests, $codes ): array {
				$requests[] = $request;
				return self::diagnostic_results( ...$codes );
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
		$readiness_fn   = $readiness ?? static fn (): ProviderDiagnosticResult => self::diagnostic_result( 'gh.webhook' );

		return new class(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub fixture', 'https://example.test/', 'Owner' ),
			self::diagnostics_stub( static fn (): array => self::diagnostic_results( ...$codes ) ),
			static function () use ( &$readiness_runs, $readiness_fn ): ProviderDiagnosticResult {
				++$readiness_runs;
				return $readiness_fn();
			}
		) extends StubRepositoryProvider implements WebhookNormalizer {
			public function __construct( ProviderMetadata $metadata, ProviderDiagnostics $diagnostics, private readonly Closure $on_readiness ) {
				parent::__construct( $metadata, $diagnostics );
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
	private static function clock( float &$now ): Closure {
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

	/** @return list<array{sql: string, args: list<mixed>}> */
	private static function activity_updates( ActivityConnection $connection ): array {
		return array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE ' ) ) );
	}

	/** @param-out DiagnosticRunMemory $memory */
	private static function retained_runs( ?DiagnosticRunMemory &$memory = null, bool $refuse = false ): DiagnosticRunFixture {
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
		[ $activity, $connection ] = TroubleshootingTestFixtures::activity_store();
		$runs                      = self::retained_runs();
		self::assertFalse( $this->service( array( $skipped_provider ), retained_runs: $runs )->diagnose( $skipped_code )['partial'] );
		$prior_run = self::runs_by_provider( $runs )[ $skipped_code ] ?? null;
		self::assertNotNull( $prior_run );
		self::assertFalse( $prior_run['partial'] );
		$skipped_runs = 0;

		$payload = $this->service( $sweep_providers, clock: $clock, activity: $activity, retained_runs: $runs )->diagnose( null );
		TroubleshootingTestFixtures::assert_assoc( $payload, ran: true, partial: true, partial_reason: $reason, skipped_providers: array( 'GitHub fixture' ) );
		self::assertSame( array( 0, $expected_inserted ), array( $skipped_runs, array_column( $connection->inserted, 'provider' ) ) );
		self::assertSame( $prior_run, self::runs_by_provider( $runs )[ $skipped_code ] ?? null, 'Uncontacted provider must keep its prior good retained diagnostic run.' );

		return array( $runs, $prior_run );
	}

	/** @return array<string, array<string, mixed>> */
	private static function runs_by_provider( DiagnosticRunFixture $store ): array {
		return array_column( $store->available()['runs'], null, 'provider' );
	}

	/** @return list<ProviderDiagnosticResult> */
	private static function exhaust_remote_calls( ProviderDiagnosticRequest $request, int $calls = 6 ): array {
		for ( $index = 0; $index < $calls; ++$index ) {
			$request->claim_remote_call();
		}
		return array();
	}

	/** @return array<string, mixed> */
	private static function report_diagnostics( string $json ): array {
		return TroubleshootingTestFixtures::decode_json( $json )['sections']['diagnostics']['data'];
	}

	/**
	 * @param array<string, mixed> $actual
	 * @param list<string>         $keys
	 * @param list<mixed>          $expected
	 */
	private static function assert_fields( array $actual, array $keys, array $expected, string $context = '' ): void {
		TroubleshootingTestFixtures::assert_fields( $actual, array_combine( $keys, $expected ), $context );
	}

	/**
	 * @template T
	 * @param callable(): T $action
	 * @return array{0: T, 1: list<string>}
	 */
	private static function record_option_reads( callable $action ): array {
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

	private function with_temp_capture( string $prefix, callable $callback, bool $read_only = false ): void {
		$directory = $this->make_temp_dir( $prefix );
		$capture   = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => 1700000000 );
		try {
			$capture->start();
			if ( $read_only ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the existing capture readable but unwritable to exercise write-failure silence.
				self::assertTrue( chmod( $directory . '/ran-booster-debug.php', 0444 ) );
			}
			BoosterLogger::configure_capture( $capture );
			$callback( $capture, $directory );
		} finally {
			BoosterLogger::configure_capture( null );
		}
	}
}
