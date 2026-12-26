<?php
/**
 * Unit tests for TroubleshootingService bounded sweeps, retention, and failure logging.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use Closure;
use PHPUnit\Framework\AssertionFailedError;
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
use RAN\RepositoryProvider\ProviderCredentialPolicy;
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
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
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

final class TroubleshootingServiceTest extends TestCase {

	/** @var list<string> */
	private const LOCAL_CODES = array( 'local.one', 'local.two', 'local.three', 'local.four', 'local.five' );

	/** @var list<string> */
	private const CORE_UPDATE_KEYS = array( 'installed_version', 'requested_mode', 'effective_mode', 'reason', 'updater_state', 'updater_code', 'offered_version', 'marker_version', 'marker_commit' );

	/** @var list<string> */
	private const CORE_UPDATE_LABELS = array( 'Installed version', 'Requested mode', 'Effective mode', 'Policy reason', 'Updater state', 'Updater code', 'Offered version', 'Marker version', 'Marker commit' );

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_activity_options'] );
		parent::tearDown();
	}

	public function test_installation_context_is_one_passive_snapshot_shared_with_the_report(): void {
		$provider                  = $this->provider();
		$service                   = $this->service( array( $provider ) );
		$form                      = $service->form_payload();
		$provider->reject_metadata = true;
		$form['core_self_update']  = array(
			'requested_mode' => 'auto',
			'effective_mode' => 'disabled',
			'reason'         => 'source_installation',
			'last_check'     => 0,
			'marker_version' => '1.0.0-beta.1',
		);

		$payload = $service->with_installation_context( $form );
		self::assertSame( 0, $provider->runs );
		self::assertFalse( $payload['ran'] );
		self::assertSame( $form['core_self_update'], $payload['core_self_update'] );
		self::assertArrayNotHasKey( 'GitHub provider', $payload['installation_details'] );
		self::assertSame( '1970-01-01T00:00:00+00:00', $payload['installation_details']['Core updates']['Last check (UTC)'] );
		self::assertArrayNotHasKey( 'Next check (UTC)', $payload['installation_details']['Core updates'] );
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
		$core_values = array( '1.0.0-beta.45', 'auto', 'enabled', 'release_marker_missing_or_invalid', 'idle', 'check_failed', '1.0.0-beta.46', '1.0.0-beta.45+build.7', str_repeat( 'ab', 20 ) );
		foreach ( array(
			'bb' => 'Bitbucket',
			'gh' => 'GitHub',
		) as $code => $label ) {
			$service                   = $this->service( array( $this->provider( $code ) ) );
			$form                      = $service->form_payload();
			$form['selected_provider'] = $code;
			$form['providers']         = array( $code => $label );
			$form['core_self_update']  = array_combine( self::CORE_UPDATE_KEYS, $core_values );
			$rows                      = $service->with_installation_context( $form )['installation_details'];
			$this->assert_rows_same(
				$rows['Diagnostic Git provider'],
				array(
					'Git provider'      => $label,
					'Git provider code' => $code,
				)
			);
			$this->assert_rows_same( $rows['Core updates'], array_combine( self::CORE_UPDATE_LABELS, $core_values ) );
		}
	}

	public function test_composer_dev_versions_follow_the_version_grammar(): void {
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

	#[DataProvider( 'hostile_declared_values' )]
	public function test_hostile_declared_values_are_unavailable_in_every_installation_field( string $hostile ): void {
		$service                   = $this->service();
		$form                      = $service->form_payload();
		$form['core_self_update']  = array_fill_keys( self::CORE_UPDATE_KEYS, $hostile );
		$form['selected_provider'] = $hostile;
		$form['providers']         = array( $hostile => $hostile );
		$details                   = $service->with_installation_context( $form )['installation_details'];

		$this->assert_rows_same( $details['Diagnostic Git provider'], array_fill_keys( array( 'Git provider', 'Git provider code' ), 'Unavailable' ) );
		$this->assert_rows_same( $details['Core updates'], array_fill_keys( self::CORE_UPDATE_LABELS, 'Unavailable' ) );
	}

	public function test_operator_check_context_projects_only_safe_recorded_values(): void {
		$provider                 = $this->provider();
		$service                  = $this->service( array( $provider ) );
		$form                     = $service->form_payload();
		$form['core_self_update'] = array(
			'last_successful_check' => 1699999000,
			'last_check_outcome'    => 'failed',
			'last_check_code'       => 'check_failed',
			'check_cooldown_until'  => 1700000300,
		);
		$rows                     = $service->with_installation_context( $form )['installation_details']['Core updates'];
		$this->assert_rows_same(
			$rows,
			array(
				'Last successful operator check (UTC)' => gmdate( 'c', 1699999000 ),
				'Last operator check outcome'          => 'failed',
				'Last operator check code'             => 'check_failed',
				'Operator check cooldown until (UTC)'  => gmdate( 'c', 1700000300 ),
			)
		);
		self::assertArrayNotHasKey( 'Next check (UTC)', $rows );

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
		$this->assert_rows_same(
			$payload['installation_details']['Core updates'],
			array_fill_keys( array( 'Last successful operator check (UTC)', 'Operator check cooldown until (UTC)', 'Last operator check outcome', 'Last operator check code' ), 'Unavailable' )
		);
		self::assertStringNotContainsString( '/private/path', $payload['report'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_installation_context_rejects_unsafe_claims_and_never_serializes_raw_state(): void {
		$service               = $this->service();
		$form                  = $service->form_payload();
		$form['credential_id'] = 'credential-private-canary';
		$form['repository']    = 'private-owner/private-repository';
		$unsafe_values         = array( '/srv/private-path-canary/config.php', 'C:\\private-path-canary\\config.php', 'Authorization: Bearer Canary12345678', 'Cookie: private=canary', 'Bearer Private12token34canary', 'github_pat_privatecanary', '<b>html-canary</b>', "line\ncontrol-canary", str_repeat( 'oversize-canary', 40 ), new stdClass(), array( 'raw-secret-canary' ) );
		foreach ( $unsafe_values as $unsafe ) {
			$form['core_self_update']  = array(
				'reason'     => $unsafe,
				'last_check' => '123456',
				'secret'     => 'core-secret-canary',
			);
			$form['providers']['gh']   = 'Authorization: Bearer Canary12345678';
			$form['selected_provider'] = 'gh';
			$payload                   = $service->with_installation_context( $form );
			self::assertSame( 'Unavailable', $payload['installation_details']['Diagnostic Git provider']['Git provider'] );
			self::assertSame( 'Unavailable', $payload['installation_details']['Core updates']['Policy reason'] );
			$this->assert_strings_absent( array( 'canary', 'private-owner/private-repository' ), $payload['report'] );
			self::assertSame( $payload['report'], $service->with_installation_context( $payload )['report'] );
		}
	}

	public function test_missing_provider_remains_explicit_in_context(): void {
		$service = $this->service( array(), new TroubleshootingLocalFixture( array() ) );
		$payload = $service->with_installation_context( $service->form_payload() );
		self::assertSame( 'Unavailable', $payload['installation_details']['Diagnostic Git provider']['Git provider'] );
		self::assertFalse( $payload['ran'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_activity_captures_actor_before_provider_work(): void {
		$activity = $this->activity_store( $connection );

		$GLOBALS['ran_booster_package_operation_user_id'] = 17;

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

	public function test_activity_uses_registered_metadata_without_calling_provider_again(): void {
		$activity                  = $this->activity_store( $connection );
		$provider                  = $this->provider();
		$registry                  = new ProviderRegistry( array( $provider ) );
		$provider->reject_metadata = true;
		$service                   = new TroubleshootingService( new TroubleshootingLocalFixture( $this->local_results() ), $registry, activity: $activity );
		$payload                   = $service->diagnose( 'gh', null, null );
		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $provider->runs );
		self::assertSame( 'gh', $connection->inserted[0]['provider'] );
		self::assertSame( 'gh', $connection->inserted[0]['subject_identity'] );
	}

	public function test_activity_records_status_counts_without_locator_credentials_or_exception(): void {
		$activity = $this->activity_store( $connection );
		$provider = $this->provider(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'warning', 'gh.warning', 'Configuration needs attention.', 'Review configuration.' ),
				new ProviderDiagnosticResult( 'not_configured', 'gh.missing', 'Not configured.', 'Configure the provider.' ),
				new ProviderDiagnosticResult( 'fail', 'gh.failed', 'Remote check failed.', 'Try again.', new RuntimeException( 'private-exception-canary' ) ),
			)
		);
		$payload  = $this->service( array( $provider ), activity: $activity )->diagnose( 'gh', 'credential-canary', 'private-owner/private-repository' );
		self::assertCount( 8, $payload['results'] );
		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $provider->runs );
		self::assertCount( 1, $connection->inserted );
		self::assertSame( 'provider', $connection->inserted[0]['subject_type'] );
		self::assertNull( $connection->inserted[0]['adoption_token'] );

		$writes = $this->activity_updates( $connection );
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
			$this->decode_json( (string) $writes[0]['args'][4] )
		);
		$recorded = json_encode( array( $connection->prepared, $connection->inserted ), JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect every persisted scalar in a WordPress-free privacy regression.
		$this->assert_strings_absent( array( 'private-exception-canary', 'credential-canary', 'private-owner/private-repository', 'Remote check failed.' ), $recorded );
	}

	public function test_partial_and_failed_storage_leave_diagnostic_budget_and_payload_unchanged(): void {
		$activity = $this->activity_store( $connection );
		$provider = $this->provider( 'gh', fn ( ProviderDiagnosticRequest $request ): array => $this->exhaust_remote_calls( $request ) );
		$service  = $this->service( array( $provider ), activity: $activity );
		$payload  = $service->diagnose( 'gh', null, null );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		$writes = $this->activity_updates( $connection );
		self::assertSame( 'diagnostics.partial', $writes[0]['args'][1] );
		self::assertStringContainsString( 'remote_calls_exhausted', (string) $writes[0]['args'][4] );
		$connection->fail_insert = true;
		self::assertSame( $payload, $service->diagnose( 'gh', null, null ) );
		self::assertSame( 2, $provider->runs );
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
			self::assertSame( $expected, array_slice( $writes[0]['args'], 0, 2 ) );
			self::assertSame( '', $writes[0]['args'][2] );
		}
	}

	public function test_passive_form_and_unexpected_failure_preserve_execution_boundary(): void {
		$activity  = $this->activity_store( $connection );
		$exception = new RuntimeException( 'unexpected-private-canary' );
		$local     = new TroubleshootingLocalFixture( $this->local_results(), on_run: static fn () => throw $exception );
		$provider  = $this->provider();
		$service   = $this->service( array( $provider ), $local, activity: $activity );

		self::assertFalse( $service->form_payload()['ran'] );
		self::assertCount( 0, $connection->inserted );
		$this->assert_throws_same( RuntimeException::class, $exception, static fn (): array => $service->diagnose( 'gh', null, null ) );
		self::assertSame( array(), $this->activity_updates( $connection ) );
		self::assertSame( 'incomplete', $connection->inserted[0]['status'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_missing_provider_with_activity_still_returns_local_diagnostics(): void {
		$activity = $this->activity_store( $connection );
		$payload  = $this->service( array(), activity: $activity )->diagnose( 'unknown-provider', null, null );
		self::assertSame( 'provider_unavailable', $payload['partial_reason'] );
		self::assertNotEmpty( $payload['results'] );
		self::assertSame( array(), $connection->inserted );
	}

	public function test_form_payload_uses_safe_credential_labels_without_running_local_or_provider_checks(): void {
		$local    = new TroubleshootingLocalFixture( $this->local_results() );
		$provider = $this->provider();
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
		self::assertSame( 0, $local->runs );
		self::assertSame( 0, $provider->runs );
	}

	public function test_runs_only_the_selected_provider_and_preserves_deterministic_order(): void {
		$selected = $this->provider( 'gh', array( 'gh.connectivity', 'gh.credential' ) );
		$idle     = $this->provider( 'bb' );
		$payload  = $this->service( array( $selected, $idle ) )->diagnose( 'gh', 'private-profile', 'owner/repository' );

		self::assertFalse( $payload['partial'] );
		self::assertSame( 1, $selected->runs );
		self::assertSame( 0, $idle->runs );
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
		$provider = $this->provider();
		$local    = new TroubleshootingLocalFixture(
			$local_partial ? $this->diagnostic_results( 'local.multisite' ) : $this->local_results(),
			$local_partial,
			$expire_during_local ? static function () use ( &$now ): void {
				$now = 11.0;
			} : null
		);
		$clock    = $expire_during_local ? $this->clock( $now ) : null;
		$payload  = $this->service( array( $provider ), $local, $clock )->diagnose( $provider_arg, $credential_id, null );

		self::assertTrue( $payload['partial'] );
		self::assertSame( $expected_reason, $payload['partial_reason'] );
		self::assertCount( $expected_count, $payload['results'] );
		self::assertSame( $expected_selected, $payload['selected_provider'] );
		self::assertSame( 0, $provider->runs );
	}

	public function test_caught_sixth_claim_is_recorded_as_remote_budget_exhaustion(): void {
		$provider = $this->provider(
			'gh',
			function ( ProviderDiagnosticRequest $request ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					try {
						$request->claim_remote_call();
					} catch ( Throwable ) {
						// Provider deliberately translates its failed sixth claim into a result.
						self::assertSame( 5, $request->get_remote_calls() );
					}
				}
				return $this->diagnostic_results( 'gh.connectivity' );
			}
		);
		$payload  = $this->service( array( $provider ) )->diagnose( 'gh', null, null );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		self::assertCount( 6, $payload['results'] );
	}

	public function test_recorded_budget_failure_outranks_a_later_provider_exception(): void {
		$provider = $this->provider(
			'gh',
			static function ( ProviderDiagnosticRequest $request ): array {
				for ( $index = 0; $index < 6; ++$index ) {
					try {
						$request->claim_remote_call();
					} catch ( Throwable ) {
						throw new RuntimeException( 'provider exception canary' );
					}
				}
				return array();
			}
		);
		$payload  = $this->service( array( $provider ) )->diagnose( 'gh', null, null );
		self::assertSame( 'remote_calls_exhausted', $payload['partial_reason'] );
		self::assertStringNotContainsString( 'canary', $payload['report'] );
	}

	public function test_provider_output_is_clamped_without_displacing_local_rows(): void {
		$payload = $this->service( array( $this->provider( 'gh', array( 'gh.one', 'gh.two', 'gh.three', 'gh.four' ) ) ) )->diagnose( 'gh', null, null );
		self::assertSame( 'result_limit_exhausted', $payload['partial_reason'] );
		self::assertCount( 8, $payload['results'] );
		self::assertSame( self::LOCAL_CODES, array_slice( array_column( $payload['results'], 'code' ), 0, 5 ) );
	}

	public function test_wrong_prefix_and_duplicate_provider_results_are_safely_rejected(): void {
		foreach ( array(
			$this->diagnostic_results( 'bb.wrong' ),
			$this->diagnostic_results( 'gh.same', 'gh.same' ),
			array( 'not-a-result' ),
		) as $provider_results ) {
			$payload = $this->service( array( $this->provider( 'gh', static fn (): array => $provider_results ) ) )->diagnose( 'gh', null, null );
			self::assertSame( 'provider_results_invalid', $payload['partial_reason'] );
			self::assertSame( self::LOCAL_CODES, array_slice( array_column( $payload['results'], 'code' ), 0, 5 ) );
		}
	}

	public function test_optional_webhook_readiness_uses_only_the_final_available_slot_and_shares_deadline(): void {
		$now      = 0.0;
		$provider = $this->webhook_provider(
			array( 'gh.connectivity', 'gh.credential' ),
			function () use ( &$now ): ProviderDiagnosticResult {
				$now = 11.0;
				return $this->diagnostic_result( 'gh.webhook' );
			}
		);
		$payload  = $this->service( array( $provider ), clock: $this->clock( $now ) )->diagnose( 'gh', null, null );
		self::assertCount( 8, $payload['results'] );
		self::assertSame( 'gh.webhook', $payload['results'][7]['code'] );
		self::assertSame( 'deadline_exhausted', $payload['partial_reason'] );
		self::assertSame( 1, $provider->readiness_runs );
	}

	public function test_provider_rows_returned_after_deadline_are_discarded_but_local_rows_remain(): void {
		$now      = 0.0;
		$provider = $this->provider(
			'gh',
			function () use ( &$now ): array {
				$now = 11.0;
				return $this->diagnostic_results( 'gh.late' );
			}
		);
		$payload  = $this->service( array( $provider ), clock: $this->clock( $now ) )->diagnose( 'gh', null, null );
		self::assertSame( 'deadline_exhausted', $payload['partial_reason'] );
		self::assertSame( self::LOCAL_CODES, array_column( $payload['results'], 'code' ) );
	}

	public function test_webhook_readiness_is_not_called_when_provider_rows_fill_the_result_limit(): void {
		$provider = $this->webhook_provider( array( 'gh.one', 'gh.two', 'gh.three' ) );
		$payload  = $this->service( array( $provider ) )->diagnose( 'gh', null, null );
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
		$provider = $this->webhook_provider( array( 'gh.connectivity', 'gh.credential' ) );
		$service  = $this->service( array( $provider ), new TroubleshootingLocalFixture( $this->local_results(), webhook_state: $store ) );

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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_retained_server_results_survive_navigation_without_repeating_diagnostics(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$runs                                     = $this->retained_runs( $memory );
		$provider                                 = $this->provider(
			'gh',
			static fn (): array => array(
				new ProviderDiagnosticResult( 'fail', 'gh.credential.invalid', 'Private project prose canary.', 'Contact the private person canary.' ),
				new ProviderDiagnosticResult( 'warning', 'gh.privatecanary', 'Private repository prose canary.', 'Review private ref canary.' ),
			)
		);
		$second                                   = $this->provider( 'bb', fn ( ProviderDiagnosticRequest $request ): array => $this->exhaust_remote_calls( $request ) );
		$local                                    = new TroubleshootingLocalFixture( $this->local_results() );
		$service                                  = $this->service( array( $provider, $second ), $local, retained_runs: $runs );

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
		$data           = $this->decode_json( $captured['text'] )['sections']['diagnostics']['data']['retained'];
		self::assertSame( 'Included', $data['state'] );
		self::assertSame( 'gh.credential.invalid', $data['runs'][0]['results'][5]['code'] );
		self::assertTrue( $data['runs'][0]['credential_selected'] );
		self::assertTrue( $data['runs'][1]['partial'] );
		self::assertSame( 'remote_calls_exhausted', $data['runs'][1]['partial_reason'] );
		self::assertIsString( $memory->raw );
		$this->assert_strings_absent( array( 'canary', 'private-owner/private-repository', 'gh.privatecanary' ), $memory->raw, $captured['text'] );
		self::assertSame( 2, $provider->runs );
		self::assertSame( 2, $second->runs );
		self::assertSame( 2, $local->runs );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_support_capture_runs_each_admitted_provider_without_selection_or_retention(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$requests                                 = array();
		$first                                    = $this->recording_provider( 'gh', $requests, 'gh.basic' );
		$second                                   = $this->recording_provider( 'bb', $requests, 'bb.basic' );
		$runs                                     = $this->retained_runs( $memory );
		$local                                    = new TroubleshootingLocalFixture( $this->local_results() );
		$report                                   = $this->support_service( array( $first, $second ), $local, $runs )->generate_support_report( array() )['text'];

		self::assertSame( 1, $local->support_runs );
		self::assertSame( 1, $first->runs );
		self::assertSame( 1, $second->runs );
		self::assertCount( 2, $requests );
		foreach ( $requests as $request ) {
			self::assertNull( $request->get_credential_id() );
			self::assertNull( $request->get_repository() );
		}
		self::assertNull( $memory->raw );
		$data = $this->decode_json( $report )['sections']['diagnostics']['data']['fresh'];
		self::assertSame( 'completed', $data['state'] );
		self::assertEqualsCanonicalizing( array( 'GitHub', 'Bitbucket Cloud' ), array_column( $data['providers'], 'provider' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_support_capture_stops_after_local_partial_and_exports_provider_failure_states(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$provider                                 = $this->provider( 'gh', static fn (): array => throw new RuntimeException( 'provider-private-canary' ) );
		$local                                    = new TroubleshootingLocalFixture( $this->diagnostic_results( 'local.partial' ), true );
		$report                                   = $this->support_service( array( $provider ), $local )->generate_support_report( array() )['text'];
		$diag                                     = $this->decode_json( $report )['sections']['diagnostics']['data'];
		self::assertSame( 1, $local->support_runs );
		self::assertSame( 0, $provider->runs );
		self::assertSame( 'local_incomplete', $diag['fresh']['state'] );
		self::assertSame( array(), $diag['fresh']['providers'] );
		self::assertContains( 'local_incomplete', $diag['coverage_reasons'] );

		$report = $this->support_service( array( $provider ) )->generate_support_report( array() )['text'];
		$diag   = $this->decode_json( $report )['sections']['diagnostics']['data'];
		self::assertSame( 'provider_unavailable', $diag['fresh']['providers'][0]['state'] );
		self::assertContains( 'provider_unavailable', $diag['coverage_reasons'] );
		self::assertStringNotContainsString( 'provider-private-canary', $report );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fresh_support_diagnostics_logs_unexpected_throws_without_leaking_secrets(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$this->with_temp_capture(
			'ran-fresh-support-logs-',
			function ( TemporaryDebugCapture $capture ): void {
				$clock          = static fn (): float => 1700000000.0;
				$throwing_local = new TroubleshootingLocalFixture( $this->local_results(), on_support_run: static fn () => throw new RuntimeException( 'local-secret-canary /var/www/wp-config.php ghp_secret1234567890', 77 ) );
				$provider       = $this->provider( 'gh', static fn (): array => throw new RuntimeException( 'provider-secret-canary Authorization: Bearer token123', 88 ) );

				$local_report  = $this->support_service( array( $provider ), $throwing_local, capture: $capture, report_clock: $clock )->generate_support_report( array() )['text'];
				$local_decoded = $this->decode_json( $local_report );
				self::assertSame( 'local_incomplete', $local_decoded['sections']['diagnostics']['data']['fresh']['state'] );
				self::assertSame( 0, $provider->runs );
				$local_entries = $local_decoded['sections']['logging']['data']['entries'];
				self::assertCount( 1, $local_entries );
				$this->assert_rows_same(
					$local_entries[0],
					array(
						'message' => 'local diagnostic operation failed',
						'step'    => 'support_report_local_diagnostics',
						'cause'   => '77',
					)
				);

				$provider_report  = $this->support_service( array( $provider ), capture: $capture, report_clock: $clock )->generate_support_report( array() )['text'];
				$provider_decoded = $this->decode_json( $provider_report );
				self::assertSame( 'provider_unavailable', $provider_decoded['sections']['diagnostics']['data']['fresh']['providers'][0]['state'] );
				$provider_entries = $provider_decoded['sections']['logging']['data']['entries'];
				self::assertCount( 2, $provider_entries );
				$this->assert_rows_same(
					$provider_entries[1],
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fresh_support_diagnostics_emits_zero_warnings_when_capture_file_is_read_only(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$this->with_temp_capture(
			'ran-fresh-support-ro-path-canary-',
			function ( TemporaryDebugCapture $capture, string $directory ): void {
				$throwing_local = new TroubleshootingLocalFixture( $this->local_results(), on_support_run: static fn () => throw new RuntimeException( 'local-secret-canary ' . __FILE__, 77 ) );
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

				self::assertSame( 'local_incomplete', $this->decode_json( $report )['sections']['diagnostics']['data']['fresh']['state'] );
				self::assertSame( array(), $warnings );
				$this->assert_strings_absent( array( $directory, 'ran-fresh-support-ro-path-canary', 'local-secret-canary' ), $report );
			},
			read_only: true
		);
	}

	public function test_retention_failure_preserves_immediate_diagnostics_and_invalid_provider_is_not_retained(): void {
		$runs    = $this->retained_runs( $memory, refuse: true );
		$service = $this->service( array( $this->provider( 'gh', array( 'gh.check' ) ) ), retained_runs: $runs );

		$result = $service->diagnose( 'gh', null, null );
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
		[ $snapshot, $options_read ] = $this->record_option_reads(
			function (): array {
				$provider                  = $this->provider();
				$registry                  = new ProviderRegistry( array( $provider ) );
				$provider->reject_metadata = true;
				$local                     = new TroubleshootingLocalFixture( $this->local_results() );
				$secrets                   = new TroubleshootingSecretsFixture( array() );
				$service                   = new TroubleshootingService( $local, $registry, secrets: $secrets );
				$facts                     = $service->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) );

				return array( $facts, $service, $local, $provider, $secrets );
			}
		);

		[ $facts, $service, $local, $provider, $secrets ] = $snapshot;

		self::assertSame( array(), $facts['credentials'] );
		self::assertSame( array( 'status' => 'not_checked' ), $facts['storage'] );
		self::assertArrayHasKey( 'PHP', $facts['environment'] );
		self::assertSame( 'Not set', $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		foreach ( array( 'RAN_BOOSTER_PROVIDER_API_VERSION', 'RAN_BOOSTER_ADDON_API_VERSION', 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 'RAN_BOOSTER_PORTABILITY_API_VERSION', 'RAN_BOOSTER_RUNTIME_MODE' ) as $constant ) {
			self::assertArrayHasKey( $constant, $facts['booster'] );
		}
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );
		self::assertFalse( $facts['ran'] );
		self::assertSame( 0, $local->runs );
		self::assertSame( 0, $provider->runs );
		self::assertSame( 0, $secrets->profile_reads );
		self::assertSame( 0, $secrets->maintenance_reads );
		self::assertNull( $facts['github_supplier'] );
		self::assertSame( 'GitHub is provided by Alpha.', $service->installation_payload( array( 'message' => 'GitHub is provided by Alpha.' ), array() )['github_supplier'] );
	}

	/** @return array<string, array{bool, mixed, string}> */
	public static function installation_failure_email_constant_cases(): array {
		return array(
			'unset'          => array( false, null, 'Not set' ),
			'true constant'  => array( true, true, 'Enabled; source=code; locked' ),
			'false constant' => array( true, false, 'Disabled; source=code; locked' ),
			'invalid string' => array( true, 'yes', 'Invalid; effective default Enabled' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'installation_failure_email_constant_cases' )]
	public function test_installation_payload_reports_deployment_failure_emails_constant_without_reading_preferences_option( bool $define_constant, mixed $constant_value, string $expected ): void {
		if ( $define_constant ) {
			define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		}
		[ $facts, $options_read ] = $this->record_option_reads(
			fn (): array => $this->service( array() )->installation_payload( array( 'message' => null ), array( 'status' => 'not_checked' ) )
		);

		self::assertSame( $expected, $facts['environment']['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );
	}

	public function test_diagnostics_preserve_immediate_results_if_the_initiating_scope_changes(): void {
		$runs     = $this->retained_runs( $memory );
		$provider = $this->provider(
			'gh',
			function () use ( $runs ): array {
				$runs->identity = array(
					'site' => 1,
					'user' => 2,
				);
				return $this->diagnostic_results( 'gh.check' );
			}
		);
		$result   = $this->service( array( $provider ), retained_runs: $runs )->diagnose( 'gh', null, null );
		self::assertTrue( $result['ran'] );
		self::assertSame( false, $result['retention_available'] ?? null );
		self::assertCount( 6, $result['results'] );
		self::assertNull( $memory->raw );
	}

	public function test_retained_implementation_attribution_does_not_change_with_replacement_class(): void {
		$runs = $this->retained_runs();
		$this->service( array( $this->provider() ), retained_runs: $runs )->diagnose( 'gh', null, null );

		$attribution = $runs->available()['runs'][0]['implementation'];
		$replacement = new class( 'gh', static fn (): array => array() ) extends TroubleshootingProviderFixture {};
		$current     = new InstallationFacts( new ProviderRegistry( array( $replacement ) ) );
		self::assertNotSame( $attribution, $current->implementation( 'gh' ) );

		$report = ( new SupportReport( $current, $runs ) )->generate( array() );
		self::assertStringContainsString( 'Implementation 1', $report['text'] );
		self::assertSame( 'Implementation 2', $this->decode_json( $report['text'] )['sections']['diagnostics']['data']['retained']['runs'][0]['implementation'] );
		self::assertStringNotContainsString( $attribution, $report['text'] );
		self::assertSame( $attribution, $runs->available()['runs'][0]['implementation'] );
		self::assertSame( 0, $replacement->runs );
	}

	public function test_missing_report_collector_returns_valid_json_without_active_checks(): void {
		$provider = $this->provider();
		$local    = new TroubleshootingLocalFixture( $this->local_results() );
		$report   = $this->service( array( $provider ), $local )->generate_support_report( array() );
		$data     = $this->decode_json( $report['text'] );
		self::assertSame( 2, $data['schema_version'] );
		self::assertSame( 'Unavailable', $data['coverage'] );
		self::assertSame( array(), $data['sections'] );
		self::assertMatchesRegularExpression( '/^ran-booster-support-\d{8}-\d{6}\.json$/', $report['filename'] );
		self::assertSame( 0, $local->support_runs );
		self::assertSame( 0, $provider->runs );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_omitted_provider_runs_core_and_all_registered_providers_with_retention_and_activity(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$activity                                 = $this->activity_store( $connection );
		$runs                                     = $this->retained_runs();
		$gh_requests                              = array();
		$bb_requests                              = array();
		$github                                   = $this->recording_provider( 'gh', $gh_requests, 'gh.connectivity' );
		$bitbucket                                = $this->recording_provider( 'bb', $bb_requests, 'bb.connectivity' );
		$local                                    = new TroubleshootingLocalFixture( $this->local_results() );
		$service                                  = $this->service( array( $github, $bitbucket ), $local, activity: $activity, retained_runs: $runs );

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
		self::assertSame( array_merge( self::LOCAL_CODES, array( 'bb.connectivity', 'gh.connectivity' ) ), array_column( $payload['results'], 'code' ) );
		self::assertSame( true, $payload['retention_available'] ?? null );
		self::assertCount( 2, $runs->available()['runs'] );
		self::assertSame( array( 'bb', 'gh' ), array_column( $connection->inserted, 'provider' ) );

		// Mid-sweep deadline exhaustion preserves an uncontacted provider's prior retained run and logs no false Activity failure for it.
		$now               = 100.0;
		$deadline_activity = $this->activity_store( $deadline_connection );
		$deadline_runs     = $this->retained_runs();
		self::assertFalse( $this->service( array( $this->provider( 'gh', array( 'gh.connectivity' ) ) ), retained_runs: $deadline_runs )->diagnose( 'gh' )['partial'] );
		$prior_gh_run = $this->runs_by_provider( $deadline_runs )['gh'] ?? null;
		self::assertNotNull( $prior_gh_run );
		self::assertFalse( $prior_gh_run['partial'] );

		$slow_bitbucket     = $this->provider(
			'bb',
			function () use ( &$now ): array {
				$now += ProviderDiagnosticRequest::MAX_SECONDS + 1.0;
				return $this->diagnostic_results( 'bb.connectivity' );
			}
		);
		$uncontacted_github = $this->provider( 'gh', array( 'gh.connectivity' ) );
		$deadline_payload   = $this->service( array( $uncontacted_github, $slow_bitbucket ), clock: $this->clock( $now ), activity: $deadline_activity, retained_runs: $deadline_runs )->diagnose( null );
		self::assertTrue( $deadline_payload['ran'] );
		self::assertTrue( $deadline_payload['partial'] );
		self::assertSame( 'deadline_exhausted', $deadline_payload['partial_reason'] );
		self::assertSame( array( 'GitHub fixture' ), $deadline_payload['skipped_providers'] ?? null );
		self::assertSame( 1, $slow_bitbucket->runs );
		self::assertSame( 0, $uncontacted_github->runs );
		self::assertSame( array( 'bb' ), array_column( $deadline_connection->inserted, 'provider' ) );
		$after_sweep_runs = $this->runs_by_provider( $deadline_runs );
		self::assertArrayHasKey( 'bb', $after_sweep_runs );
		self::assertSame( $prior_gh_run, $after_sweep_runs['gh'] ?? null, 'Uncontacted provider must keep its prior good retained diagnostic run.' );

		// Early local_incomplete stops before any provider starts and leaves prior retained runs and Activity untouched.
		$local_fail_activity = $this->activity_store( $local_fail_connection );
		$local_fail_payload  = $this->service( array( $uncontacted_github, $slow_bitbucket ), new TroubleshootingLocalFixture( $this->diagnostic_results( 'local.one' ), partial: true ), activity: $local_fail_activity, retained_runs: $deadline_runs )->diagnose( null );
		self::assertSame( 'local_incomplete', $local_fail_payload['partial_reason'] );
		self::assertSame( array(), $local_fail_connection->inserted );
		self::assertSame( $prior_gh_run, $this->runs_by_provider( $deadline_runs )['gh'] );

		// Exhausting the shared 20-call sweep cap skips remaining providers without touching their retained runs or Activity.
		$cap_activity = $this->activity_store( $cap_connection );
		$cap_runs     = $this->retained_runs();
		$pe_fixture   = $this->provider( 'pe', array( 'pe.connectivity' ) );
		self::assertFalse( $this->service( array( $pe_fixture ), retained_runs: $cap_runs )->diagnose( 'pe' )['partial'] );
		$prior_pe_run = $this->runs_by_provider( $cap_runs )['pe'] ?? null;
		self::assertNotNull( $prior_pe_run );
		$pe_fixture->runs = 0;
		$call_burners     = array_map(
			fn ( string $code ): TroubleshootingProviderFixture => $this->provider(
				$code,
				function ( ProviderDiagnosticRequest $request ) use ( $code ): array {
					$this->exhaust_remote_calls( $request, ProviderDiagnosticRequest::MAX_REMOTE_CALLS );
					return $this->diagnostic_results( $code . '.connectivity' );
				}
			),
			array( 'pa', 'pb', 'pc', 'pd' )
		);
		$cap_payload      = $this->service( array_merge( $call_burners, array( $pe_fixture ) ), activity: $cap_activity, retained_runs: $cap_runs )->diagnose( null );
		self::assertTrue( $cap_payload['ran'] );
		self::assertTrue( $cap_payload['partial'] );
		self::assertSame( 'remote_calls_exhausted', $cap_payload['partial_reason'] );
		self::assertSame( array( 'GitHub fixture' ), $cap_payload['skipped_providers'] ?? null );
		self::assertSame( 0, $pe_fixture->runs );
		self::assertSame( array( 'pa', 'pb', 'pc', 'pd' ), array_column( $cap_connection->inserted, 'provider' ) );
		self::assertSame( $prior_pe_run, $this->runs_by_provider( $cap_runs )['pe'] );

		// Single registered provider resolves cleanly when provider is omitted and preserves credential/repo targeting.
		$single_requests = array();
		$single_payload  = $this->service( array( $this->recording_provider( 'gh', $single_requests, 'gh.credential' ) ) )->diagnose( null, 'sole-cred', 'owner/repo' );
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
		$directory = sys_get_temp_dir() . '/ran-booster-troubleshooting-invalid-const-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );

		$leaked_token = 'ghp_' . str_repeat( 'q', 36 );
		$catalog      = new ProviderSecretPolicyCatalog();
		$catalog->register(
			ProviderCode::parse( 'gh' ),
			new StandardCredentialPolicy(
				ProviderCode::parse( 'gh' ),
				array( new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', '', array(), 'Classic' ) ),
				constant_names: array( 'RAN_BOOSTER_GH_TOKEN' ),
				from_constants: static function ( #[\SensitiveParameter] array $constants ): ?array {
					if ( null === ( $constants['RAN_BOOSTER_GH_TOKEN'] ?? null ) ) {
						return null;
					}

					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_CONFIGURATION,
						'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.'
					);
				}
			),
			null
		);
		$catalog->register(
			ProviderCode::parse( 'bb' ),
			new class( $leaked_token ) implements ProviderCredentialPolicy {
				public function __construct( private readonly string $leaked_token ) {}

				public function get_provider(): ProviderCode {
					return ProviderCode::parse( 'bb' );
				}

				public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
					unset( $metadata );

					return array(
						'label'         => 'Fixture',
						'kind'          => 'classic',
						'configuration' => array(),
						'secret'        => is_string( $secret ) ? $secret : '',
					);
				}

				public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
					unset( $metadata, $secret );
				}

				public function get_constant_names(): array {
					return array( 'RAN_BOOSTER_BB_TOKEN' );
				}

				public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
					unset( $constants );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic hostile provider message used to verify boundary redaction.
					throw new RuntimeException( 'Hostile provider failure ' . $this->leaked_token );
				}
			},
			null
		);

		try {
			$writer   = SecretsFileTestFactory::create( $path, array(), $catalog );
			$saved_id = $writer->save_credential(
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

			$service = $this->service(
				array(
					$this->provider( 'gh', array( 'gh.credential.not_configured' ) ),
					$this->provider( 'bb', array( 'bb.credential.not_configured' ) ),
				),
				secrets: $secrets
			);

			$form = $service->form_payload();
			self::assertSame(
				array(
					array(
						'id'    => $saved_id,
						'label' => 'Saved classic token',
					),
				),
				$form['credentials']['gh'] ?? null
			);

			$single   = $service->diagnose( 'gh' );
			$warnings = array_values( array_filter( $single['results'], static fn ( array $row ): bool => 'local.credential_constant.invalid' === $row['code'] ) );
			self::assertCount( 1, $warnings );
			self::assertSame( ProviderDiagnosticResult::WARNING, $warnings[0]['status'] );
			self::assertSame( 'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.', $warnings[0]['message'] );
			self::assertSame( 'Fix or remove RAN_BOOSTER_GH_TOKEN in wp-config.php, or use a saved credential instead.', $warnings[0]['remediation'] );

			$sweep          = $service->diagnose( null );
			$sweep_warnings = array_values( array_filter( $sweep['results'], static fn ( array $row ): bool => 'local.credential_constant.invalid' === $row['code'] ) );
			self::assertCount( 2, $sweep_warnings );
			self::assertSame(
				array(
					'Provider credential constants could not be validated.',
					'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.',
				),
				array_column( $sweep_warnings, 'message' )
			);
			self::assertSame(
				array(
					'Fix or remove RAN_BOOSTER_BB_TOKEN in wp-config.php, or use a saved credential instead.',
					'Fix or remove RAN_BOOSTER_GH_TOKEN in wp-config.php, or use a saved credential instead.',
				),
				array_column( $sweep_warnings, 'remediation' )
			);
			$this->assert_strings_absent( array( $leaked_token, 'Hostile provider failure' ), $sweep['report'], $sweep_warnings[0]['message'] );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture file.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup fixture directory.
				rmdir( $directory );
			}
		}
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

	/** @param Closure|list<string>|null $diagnose */
	private function provider( string $code = 'gh', Closure|array|null $diagnose = null ): TroubleshootingProviderFixture {
		$callback = match ( true ) {
			$diagnose instanceof Closure => $diagnose,
			is_array( $diagnose )        => fn (): array => $this->diagnostic_results( ...$diagnose ),
			default                      => static fn (): array => array(),
		};

		return new TroubleshootingProviderFixture( $code, $callback );
	}

	/** @param list<ProviderDiagnosticRequest> $requests */
	private function recording_provider( string $code, array &$requests, string ...$codes ): TroubleshootingProviderFixture {
		return $this->provider(
			$code,
			function ( ProviderDiagnosticRequest $request ) use ( &$requests, $codes ): array {
				$requests[] = $request;
				return $this->diagnostic_results( ...$codes );
			}
		);
	}

	/** @param list<string> $codes */
	private function webhook_provider( array $codes, ?Closure $readiness = null ): TroubleshootingWebhookProviderFixture {
		return new TroubleshootingWebhookProviderFixture(
			'gh',
			fn (): array => $this->diagnostic_results( ...$codes ),
			$readiness ?? fn (): ProviderDiagnosticResult => $this->diagnostic_result( 'gh.webhook' )
		);
	}

	/** @return Closure(): float */
	private function clock( float &$now ): Closure {
		return static function () use ( &$now ): float {
			return $now;
		};
	}

	/** @param list<RepositoryProvider>|null $providers */
	private function service( ?array $providers = null, ?TroubleshootingLocalFixture $local = null, ?Closure $clock = null, ?SecretsFile $secrets = null, ?ActivityStore $activity = null, ?DiagnosticRunFixture $retained_runs = null ): TroubleshootingService {
		return new TroubleshootingService( $local ?? new TroubleshootingLocalFixture( $this->local_results() ), new ProviderRegistry( $providers ?? array( $this->provider() ) ), $clock, $secrets, activity: $activity, retained_runs: $retained_runs );
	}

	/** @param list<RepositoryProvider> $providers */
	private function support_service( array $providers, ?TroubleshootingLocalFixture $local = null, ?DiagnosticRunFixture $retained_runs = null, ?TemporaryDebugCapture $capture = null, ?Closure $report_clock = null ): TroubleshootingService {
		$registry = new ProviderRegistry( $providers );

		return new TroubleshootingService(
			$local ?? new TroubleshootingLocalFixture( $this->local_results() ),
			$registry,
			retained_runs: $retained_runs,
			support_report: new SupportReport( new InstallationFacts( $registry ), $retained_runs, capture: $capture, clock: $report_clock )
		);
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

	/**
	 * @param array<string, mixed> $actual
	 * @param array<string, mixed> $expected
	 */
	private function assert_rows_same( array $actual, array $expected ): void {
		foreach ( $expected as $key => $value ) {
			self::assertSame( $value, $actual[ $key ] ?? null, $key );
		}
	}

	/** @param list<string> $needles */
	private function assert_strings_absent( array $needles, string ...$haystacks ): void {
		foreach ( $needles as $needle ) {
			foreach ( $haystacks as $haystack ) {
				self::assertStringNotContainsString( $needle, $haystack );
			}
		}
	}

	/** @param class-string<Throwable> $expected_class */
	private function assert_throws_same( string $expected_class, Throwable $expected, callable $action ): void {
		$caught = null;
		try {
			$action();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}
		self::assertInstanceOf( $expected_class, $caught );
		self::assertSame( $expected, $caught );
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

	private function with_temp_capture( string $prefix, callable $callback, bool $read_only = false ): void {
		$directory = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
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
			foreach ( array( $capture_path, $capture_path . '.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					if ( $read_only && $path === $capture_path ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writability before removing the isolated capture fixture.
						chmod( $path, 0600 );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated capture fixture files.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture fixture directory.
			rmdir( $directory );
		}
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
		?WebhookStateStore $webhook_state = null,
		private ?Closure $on_support_run = null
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
		if ( null !== $this->on_support_run ) {
			( $this->on_support_run )();
		}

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
		throw new RuntimeException( 'Standing facts must not authenticate or secure storage.' );
	}

	public function recovery_credentials_fit_at( string $path ): bool {
		unset( $path );
		++$this->maintenance_reads;
		throw new RuntimeException( 'Standing facts must not inspect recovery storage.' );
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
class TroubleshootingProviderFixture implements RepositoryProvider, ProviderDiagnostics {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;

	public int $runs             = 0;
	public bool $reject_metadata = false;

	public function __construct( protected string $code, private Closure $diagnose ) {
	}

	public function get_metadata(): ProviderMetadata {
		if ( $this->reject_metadata ) {
			throw new RuntimeException( 'Metadata callback must not run after registration.' );
		}
		return new ProviderMetadata( ProviderCode::parse( $this->code ), 'GitHub fixture', 'https://example.test/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this;
	}

	public function diagnose( ProviderDiagnosticRequest $request ): array {
		++$this->runs;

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
		return new InertWebhookPolicy( ProviderCode::parse( $this->code ) );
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
