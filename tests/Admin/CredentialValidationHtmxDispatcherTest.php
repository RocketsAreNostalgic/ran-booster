<?php
/**
 * Dispatcher, HTMX response, activity-recording, and expiry-observation tests for credential validation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/HtmxResponseCapture.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Dashboard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Dispatcher;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\CredentialExpiryReport;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\HtmxResponseCaptured;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;

final class CredentialValidationHtmxDispatcherTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	private const TAG                        = '0123456789abcdef0123456789abcdef';
	private const KNOWN_EXPIRES_AT           = '2027-04-30T12:34:56Z';
	private const HTMX_VALIDATION_TERMINATED = 'HTMX response sent.';
	private const HTMX_ERROR_TERMINATED      = 'HTMX error response sent.';

	private ProviderProfileAdminController $controller;
	/** @var array{id: string, message: ?string, error: ?string, status: int}|null */
	private ?array $htmx_response    = null;
	private ?string $native_redirect = null;
	private ?int $htmx_error_status  = null;
	/** @var array<string, string> */
	private array $htmx_error_headers = array();
	private mixed $previous_activity_options;
	private bool $had_activity_options;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->had_activity_options      = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$this->previous_activity_options = $GLOBALS['ran_booster_activity_options'] ?? null;
		$this->start_log_capture();
		$_POST                     = array(
			'_wpnonce' => wp_create_nonce( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', 'credential_1' ) ),
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_test_capability_checks']        = array();
		$GLOBALS['ran_booster_test_nonce_checks']             = array();
		$GLOBALS['ran_booster_test_capabilities']             = array();
		$GLOBALS['ran_booster_test_nonce_valid']              = true;
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		if ( $this->had_activity_options ) {
			$GLOBALS['ran_booster_activity_options'] = $this->previous_activity_options;
		} else {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
		$this->stop_log_capture();
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_SERVER['HTTP_HX_REQUEST'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid'],
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_repository_admin_translations']
		);
	}

	public function test_ordinary_post_redirects_with_flash_and_avoids_duplicate_notices(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::never() )->method( 'set_credential_validation_feedback' );
		$this->dispatch_post( $this->dispatcher( $dashboard, CredentialValidationResult::valid() ) );

		self::assertNull( $this->htmx_response );
		self::assertIsString( $this->native_redirect );
		self::assert_contains_all( $this->native_redirect, array( 'page=ran-booster', 'tab=bb', 'view=credentials' ) );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame(
			array( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', 'credential_1' ) ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
	}

	public function test_ordinary_rejection_is_associated_with_the_requested_credential(): void {
		$dashboard = $this->dashboard_expecting_feedback( 'The repository provider rejected this credential.' );
		$this->dispatch_post( $this->dispatcher( $dashboard, CredentialValidationResult::invalid() ) );
	}

	/** @return iterable<string, array{0: CredentialValidationResult, 1: ?string, 2: ?string, 3: int, 4?: string, 5?: array<string, string>, 6?: ?\Closure}> */
	public static function htmx_validation_responses(): iterable {
		yield 'safe success toast' => array( CredentialValidationResult::valid(), 'Repository credential validated successfully.', null, 200 );
		yield 'translated success toast' => array(
			CredentialValidationResult::valid(),
			'Translated credential validation success.',
			null,
			200,
			'true',
			array( 'Repository credential validated successfully.' => 'Translated credential validation success.' ),
		);
		yield 'local rate-limited failure' => array(
			CredentialValidationResult::rate_limited(),
			null,
			'The repository provider rate-limited credential validation. Try again later.',
			422,
			'TRUE',
		);
		yield 'bounded unexpected failure' => array(
			CredentialValidationResult::valid(),
			null,
			'Booster could not complete the credential request.',
			500,
			'true',
			array(),
			static function (): void {
				throw new \RuntimeException( 'private-provider-payload' );
			},
		);
	}

	/** @param array<string, string> $translations */
	#[DataProvider( 'htmx_validation_responses' )]
	public function test_htmx_post_returns_bounded_local_validation_response(
		CredentialValidationResult $result,
		?string $expected_toast,
		?string $expected_error,
		int $expected_status,
		string $hx_header = 'true',
		array $translations = array(),
		?\Closure $on_validate = null
	): void {
		if ( array() !== $translations ) {
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster']       = $translations;
			$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'] = $translations;
		}
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$response = $this->dispatch_htmx( $this->dispatcher( $dashboard, $result, on_validate: $on_validate ), $hx_header );

		self::assertSame(
			array(
				'id'      => 'credential_1',
				'message' => $expected_toast,
				'error'   => $expected_error,
				'status'  => $expected_status,
			),
			$response
		);
	}

	/** @return iterable<string, array{array<string, string>, string, ?string, ?string, bool}> */
	public static function invalid_htmx_request_cases(): iterable {
		yield 'invalid provider on validation' => array(
			self::request_payload( 'unknown', 'credential_1' ),
			'Choose a supported Git provider.',
			'ran-booster-credential-validation-error-credential_1',
			ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'unknown', 'credential_1' ),
			true,
		);
		yield 'missing profile id on validation' => array(
			self::request_payload( 'bb', '' ),
			'Choose a repository credential to validate.',
			null,
			ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb' ),
			true,
		);
		yield 'invalid profile id on validation' => array(
			self::request_payload( 'bb', 'not valid!' ),
			'Your session expired. Reload the page and try again.',
			null,
			ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', 'credential_1' ),
			false,
		);
		yield 'invalid provider on profile save' => array(
			self::request_payload( 'unknown', null, 'save-access-profile' ),
			'Choose a supported Git provider.',
			'ran-booster-access-profile-error',
			ProviderProfileAdminController::nonce_action( 'save-access-profile', 'unknown' ),
			true,
		);
		yield 'unknown profile action' => array(
			self::request_payload( 'unknown', null, 'unknown-profile-action' ),
			'',
			null,
			null,
			false,
		);
	}

	/** @param array<string, string> $request */
	#[DataProvider( 'invalid_htmx_request_cases' )]
	public function test_htmx_invalid_provider_or_profile_id_exits_with_bounded_error_instead_of_falling_through(
		array $request,
		string $message,
		?string $region_id,
		?string $nonce_action,
		bool $expects_failure_notice
	): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( $expects_failure_notice ? self::once() : self::never() )->method( 'add_failure_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::valid() );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		if ( null !== $nonce_action ) {
			$_POST['_wpnonce'] = wp_create_nonce( $nonce_action );
		}
		$_POST['ran_booster'] = $request;

		$output = $this->capture_htmx_error(
			null !== $nonce_action
				? static fn () => $dispatcher->dispatch_post_requests()
				: fn () => $this->controller->manage_credential_profiles( $request ),
			'Invalid HTMX request must terminate with a bounded error fragment.'
		);

		self::assertSame( 422, $this->htmx_error_status );
		if ( is_string( $region_id ) ) {
			self::assertSame(
				array(
					'HX-Retarget' => '#' . $region_id,
					'HX-Reselect' => 'unset',
					'HX-Reswap'   => 'outerHTML',
				),
				$this->htmx_error_headers
			);
			self::assert_contains_all(
				$output,
				array( 'id="' . $region_id . '"', 'data-ran-booster-admin-mutation-error', 'role="alert"', 'tabindex="-1"', $message )
			);
		} else {
			self::assertSame( array( 'HX-Reswap' => 'none' ), $this->htmx_error_headers );
			self::assertSame( '', $output );
		}
	}

	public function test_credential_activity_records_only_the_safe_original_failure_code(): void {
		foreach ( array( 'abuse_detected', 'secret_orchid' ) as $code ) {
			[ $database, $activity, $evidence ] = $this->activity_fixture();
			$failure                            = new ProviderFailure( 'credential_rejected', source_code: $code );
			$result                             = CredentialValidationResult::invalid( $failure );
			self::assertSame( $failure, $result->failure, $code );
			$this->dispatch_post( $this->dispatcher( $this->createMock( Dashboard::class ), $result, $activity, $evidence ) );
			$completion = end( $database->prepared );
			self::assertIsArray( $completion, $code );
			self::assertSame( 'rejected', $completion['args'][0], $code );
			self::assertSame( 'credential.invalid', $completion['args'][1], $code );
			$facts = json_decode( (string) $completion['args'][4], true );
			self::assertSame( 'abuse_detected' === $code ? $code : null, $facts['source_code'] ?? null, $code );
		}
	}

	/** @return array<string, array{CredentialValidationResult, string, ?string}> */
	public static function carried_failure_provider(): array {
		return array(
			'expired'     => array( CredentialValidationResult::invalid( new ProviderFailure( 'credential_expired', credential_expires_at: '2026-01-31T00:00:00Z' ) ), 'The credential expired on 2026-01-31.', 'credential_expired' ),
			'under scope' => array( CredentialValidationResult::invalid( new ProviderFailure( 'permission_denied', 403 ) ), 'The credential lacks permission for this request.', 'permission_denied' ),
			'store'       => array( CredentialValidationResult::unavailable( new ProviderFailure( 'credential_store_unavailable' ) ), 'Booster could not read the saved credential.', 'credential_store_unavailable' ),
			'absent'      => array( CredentialValidationResult::invalid( new ProviderFailure( 'credential_missing' ) ), 'No credential is saved for this request.', 'credential_missing' ),
			'rate limit'  => array( CredentialValidationResult::rate_limited( new ProviderFailure( 'rate_limited', 429, 180 ) ), 'The Git provider rate limit has been reached. Try again in about 3 minutes.', 'rate_limited' ),
			'no carrier'  => array( CredentialValidationResult::invalid(), 'The repository provider rejected this credential.', null ),
		);
	}

	#[DataProvider( 'carried_failure_provider' )]
	public function test_a_carried_failure_gives_the_specific_core_copy_and_is_logged_by_reason(
		CredentialValidationResult $result,
		string $message,
		?string $reason
	): void {
		$expiry = new InMemoryCredentialExpiryObservationStore();
		$expiry->set_manual_expiry( 'bb', 'credential_1', '2027-01-01' );
		$before  = $expiry->document;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'record_credential_provider_expiry' );
		$response = $this->dispatch_htmx(
			$this->dispatcher( $this->createMock( Dashboard::class ), $result, secrets: $secrets, expiry: $expiry ),
			'TRUE'
		);

		self::assertSame( $message, $response['error'] );
		self::assertSame( 422, $response['status'] );
		// A failed check, including absent or unreadable storage, keeps the profile's expiry untouched.
		self::assertSame( $before, $expiry->document );
		$lines = $this->captured_log_lines();
		if ( null === $reason ) {
			self::assertSame( array(), $lines );
		} else {
			self::assertCount( 1, $lines );
			self::assert_contains_all( $lines[0], array( '"reason":"' . $reason . '"', '"operation":"credential_validation"' ) );
		}
	}

	public function test_validation_history_preserves_expiry_distinctions_and_existing_authority(): void {
		foreach ( array(
			'valid not reported' => array( CredentialValidationResult::valid(), 'succeeded', 'not_reported', null ),
			'valid unknown'      => array( CredentialValidationResult::valid( CredentialExpiryReport::unknown() ), 'succeeded', 'unknown', null ),
			'valid known'        => array( CredentialValidationResult::valid( CredentialExpiryReport::known( self::KNOWN_EXPIRES_AT ) ), 'succeeded', 'known', self::KNOWN_EXPIRES_AT ),
			'invalid'            => array( CredentialValidationResult::invalid(), 'rejected', 'not_reported', null ),
			'rate limited'       => array( CredentialValidationResult::rate_limited(), 'failed', 'not_reported', null ),
		) as $label => [ $result, $status, $expiry_state, $expires_at ] ) {
			$generation                         = 1;
			[ $database, $activity, $evidence ] = $this->activity_fixture( $generation );
			$before                             = $evidence->credential_context( 'bb', 'credential_1' );
			$expiry                             = new InMemoryCredentialExpiryObservationStore();
			$expiry->read_material_tags_with( static fn (): string => self::TAG );
			$expiry->set_manual_expiry( 'bb', 'credential_1', '2027-01-01' );
			$expiry->record_provider_expiry( 'bb', 'credential_1', CredentialExpiryReport::known( '2027-02-01T00:00:00Z' ), '2026-10-12T00:00:00Z', self::TAG );
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->expects( null === $expires_at ? self::never() : self::once() )->method( 'record_credential_provider_expiry' )->with(
				self::callback( static fn ( mixed $provider ): bool => $provider instanceof ProviderCode && 'bb' === $provider->value ),
				'credential_1',
				'2027-04-30',
				self::TAG
			)->willReturn( true );

			$inserted_during_validate = null;
			$this->dispatch_post(
				$this->dispatcher(
					$this->createMock( Dashboard::class ),
					$result,
					$activity,
					$evidence,
					$secrets,
					$expiry,
					static function () use ( $database, &$generation, &$inserted_during_validate ): void {
						$inserted_during_validate = count( $database->inserted );
						++$generation;
					}
				)
			);

			self::assertSame( 1, $inserted_during_validate, $label );
			self::assertSame( 'credential.validate', $database->inserted[0]['operation'], $label );
			self::assertSame( 'bb', $database->inserted[0]['provider'], $label );
			self::assertSame( $before, $database->inserted[0]['context'], $label );
			self::assertNotSame( $before, $evidence->credential_context( 'bb', 'credential_1' ), $label );
			self::assertNull( $database->inserted[0]['purpose'], $label );
			$completion = end( $database->prepared );
			self::assertIsArray( $completion, $label );
			self::assertSame( $status, $completion['args'][0], $label );
			self::assertSame( 'credential.' . $result->reason, $completion['args'][1], $label );
			self::assertSame(
				array(
					'expires_at'   => $expires_at,
					'expiry_state' => $expiry_state,
				),
				json_decode( (string) $completion['args'][4], true ),
				$label
			);
			self::assertSame( 'none', $completion['args'][5], $label );
			self::assertSame( '2027-01-01', ( $expiry->get( 'bb', 'credential_1' )['manual_expires_on'] ?? null ), $label );
			self::assertSame(
				'not_reported' === $expiry_state ? '2027-02-01T00:00:00Z' : $expires_at,
				$expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ?? null,
				$label
			);
			self::assertStringNotContainsString( 'credential_1', (string) \RAN\Activity\wp_json_encode( array( $database->inserted, $database->prepared ) ), $label );
		}
	}

	public function test_optional_history_failure_does_not_change_validation_response(): void {
		foreach ( array( 'insert', 'complete' ) as $failure ) {
			[ $database, $activity, $evidence ] = $this->activity_fixture();
			$database->fail_insert              = 'insert' === $failure;
			$database->query_results            = array( false );
			$dashboard                          = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$this->dispatch_post( $this->dispatcher( $dashboard, CredentialValidationResult::valid(), $activity, $evidence ) );
			self::assertIsString( $this->native_redirect, $failure );
			self::assertStringContainsString( 'view=credentials', $this->native_redirect, $failure );
			self::assertCount( 'insert' === $failure ? 0 : 1, $database->inserted, $failure );
		}
	}

	public function test_provider_exception_closes_activity_as_failed_without_its_text(): void {
		[ $database, $activity, $evidence ] = $this->activity_fixture();
		// Row-scoped non-HTMX validation exceptions render once in the credential row instead of duplicating a top Dashboard notice.
		$dashboard = $this->dashboard_expecting_feedback( 'Booster could not complete the credential request.', true );
		$this->dispatch_post(
			$this->dispatcher(
				$dashboard,
				CredentialValidationResult::valid(),
				$activity,
				$evidence,
				on_validate: static function (): void {
					throw new \RuntimeException( 'Authorization: Bearer confidential-fixture-secret' );
				}
			)
		);
		$completions = $this->status_completions( $database );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'failed', 'credential.validation_failed' ), array_slice( $completions[0]['args'], 0, 2 ) );
		self::assertStringNotContainsString( 'confidential', (string) \RAN\Activity\wp_json_encode( array( $database->inserted, $database->prepared, $this->captured_log_lines() ) ) );
	}

	public function test_activity_listeners_run_after_the_expiry_observation_and_before_the_response(): void {
		$expires_at = self::KNOWN_EXPIRES_AT;
		foreach ( array(
			'native POST' => false,
			'HTMX POST'   => true,
		) as $label => $htmx ) {
			[ $database, $activity ] = $this->activity_fixture();
			$database->read_results  = array(
				array(
					(object) array(
						'correlation'      => str_repeat( 'c', 32 ),
						'operation'        => 'credential.validate',
						'provider'         => 'bb',
						'subject_type'     => 'provider',
						'subject_identity' => 'bb',
						'status'           => 'succeeded',
						'stage'            => '',
						'reason'           => 'credential.valid',
						'actor'            => '0',
						'started_at'       => '2026-12-03 10:00:00',
						'completed_at'     => ActivityConnection::WRITTEN,
						'facts'            => '{"expires_at":"' . $expires_at . '","expiry_state":"known"}',
						'provenance'       => 'core',
					),
				),
			);
			$expiry                  = new InMemoryCredentialExpiryObservationStore();
			$expiry->read_material_tags_with( static fn (): string => self::TAG );
			$feedback  = new \ArrayObject();
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->method( 'set_credential_validation_feedback' )->willReturnCallback( static fn () => $feedback->append( 'feedback' ) );
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'record_credential_provider_expiry' )->willReturn( true );
			$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::valid( CredentialExpiryReport::known( $expires_at ) ), $activity, secrets: $secrets, expiry: $expiry );
			$_SERVER['HTTP_HX_REQUEST'] = $htmx ? 'true' : 'false';
			$_POST['ran_booster']       = $this->request();
			$heard                      = array();
			$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = function ( array $record ) use ( &$heard, $expiry, $feedback, $expires_at, $label ): void {
				$heard[] = $record['reason'];
				self::assertSame( $expires_at, $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ?? null, $label );
				self::assertSame( array(), $feedback->getArrayCopy(), $label );
				self::assertNull( $this->htmx_response, $label );
				self::assertNull( $this->native_redirect, $label );
				throw new \DomainException( 'Listener failure.' );
			};
			try {
				self::assert_throws( \DomainException::class, static fn () => $dispatcher->dispatch_post_requests(), 'The listener exception must reach the caller (' . $label . ').' );
				self::assertSame( array( 'credential.valid' ), $heard, $label );
			} finally {
				unset( $GLOBALS['ran_booster_activity_listeners'] );
			}
		}
	}

	public function test_later_expiry_persistence_failure_does_not_rewrite_validation_observation(): void {
		[ $database, $activity, $evidence ] = $this->activity_fixture();
		$secrets                            = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'record_credential_provider_expiry' )->willThrowException( new \RuntimeException( 'Fixture persistence unavailable' ) );
		$dashboard = $this->dashboard_expecting_feedback( 'Booster could not complete the credential request.', true );
		$this->dispatch_post( $this->dispatcher( $dashboard, CredentialValidationResult::valid( CredentialExpiryReport::known( self::KNOWN_EXPIRES_AT ) ), $activity, $evidence, $secrets ) );
		$completions = $this->status_completions( $database );
		self::assertCount( 1, $completions );
		self::assertSame( 'credential.valid', $completions[0]['args'][1] );
	}

	public function test_validation_keeps_the_advisory_observation_but_never_writes_the_sidecar_while_file_changes_are_disallowed(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'record_credential_provider_expiry' );
		$expiry = new InMemoryCredentialExpiryObservationStore();
		try {
			$this->dispatch_post( $this->dispatcher( $this->createMock( Dashboard::class ), CredentialValidationResult::valid( CredentialExpiryReport::known( self::KNOWN_EXPIRES_AT ) ), secrets: $secrets, expiry: $expiry ) );
		} finally {
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		}
		self::assertSame( self::KNOWN_EXPIRES_AT, $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ?? null );
	}

	public function test_a_configured_constant_validates_with_advisory_expiry_and_no_storage_mutation(): void {
		foreach ( array(
			'native POST' => false,
			'HTMX POST'   => true,
		) as $label => $htmx ) {
			$expiry  = new InMemoryCredentialExpiryObservationStore();
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->expects( self::never() )->method( 'record_credential_provider_expiry' );
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dispatcher        = $this->dispatcher( $dashboard, CredentialValidationResult::valid( CredentialExpiryReport::known( self::KNOWN_EXPIRES_AT ) ), secrets: $secrets, expiry: $expiry );
			$payload           = self::request_payload( 'bb', SecretsFile::CONSTANT_PROFILE );
			$_POST['_wpnonce'] = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', SecretsFile::CONSTANT_PROFILE ) );
			if ( $htmx ) {
				$response = $this->dispatch_htmx( $dispatcher, 'true', $payload );
				self::assertSame( 'Repository credential validated successfully.', $response['message'], $label );
			} else {
				unset( $_SERVER['HTTP_HX_REQUEST'] );
				$this->dispatch_post( $dispatcher, $payload );
				self::assertNull( $this->htmx_response, $label );
			}
			self::assertSame( self::KNOWN_EXPIRES_AT, $expiry->get( 'bb', SecretsFile::CONSTANT_PROFILE )['provider_expires_at'] ?? null, $label );
		}
	}

	/** @return iterable<string, array{?string, bool, string}> */
	public static function unbound_validation_cases(): iterable {
		yield 'tag unreadable' => array( null, false, 'material_tag_unavailable' );
		yield 'credential replaced before the deadline write' => array( self::TAG, true, 'material_tag_changed' );
	}

	#[DataProvider( 'unbound_validation_cases' )]
	public function test_a_result_is_recorded_only_against_the_tag_read_before_the_provider_call( ?string $tag, bool $observed, string $code ): void {
		$order   = array();
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_material_tag' )->willReturnCallback(
			static function () use ( &$order, $tag ): ?string {
				$order[] = 'tag';
				return $tag;
			}
		);
		$secrets->expects( null === $tag ? self::never() : self::once() )->method( 'record_credential_provider_expiry' )->with( self::anything(), 'credential_1', '2027-04-30', self::TAG )->willReturn( false );
		$expiry = new InMemoryCredentialExpiryObservationStore();
		$this->start_log_capture();
		$this->dispatch_post(
			$this->dispatcher(
				$this->createMock( Dashboard::class ),
				CredentialValidationResult::valid( CredentialExpiryReport::known( self::KNOWN_EXPIRES_AT ) ),
				secrets: $secrets,
				expiry: $expiry,
				on_validate: static function () use ( &$order ): void {
					$order[] = 'provider';
				}
			)
		);

		self::assertSame( array( 'tag', 'provider' ), array_slice( $order, 0, 2 ) );
		self::assertSame( $observed, isset( $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ) );
		self::assertSame( array( '[ran-booster] Credential validation result not recorded. {"operation":"credential_validation","outcome_code":"' . $code . '"}' ), $this->captured_log_lines() );
	}

	private function dashboard_expecting_feedback( string $error, bool $forbid_failure_notice = false ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		if ( $forbid_failure_notice ) {
			$dashboard->expects( self::never() )->method( 'add_failure_message' );
		}
		$dashboard->expects( self::once() )->method( 'set_credential_validation_feedback' )->with( 'bb', 'credential_1', null, $error );

		return $dashboard;
	}

	/** @return list<array{sql: string, args: array<int, mixed>}> */
	private function status_completions( ActivityConnection $database ): array {
		return array_values( array_filter( $database->prepared, static fn ( array $query ): bool => str_contains( $query['sql'], 'SET status =' ) ) );
	}

	/** @param array<string, mixed>|null $payload */
	private function dispatch_post( Dispatcher $dispatcher, ?array $payload = null ): void {
		$_POST['ran_booster'] = $payload ?? $this->request();
		$dispatcher->dispatch_post_requests();
	}

	/**
	 * @param array<string, mixed>|null $payload
	 * @return array{id: string, message: ?string, error: ?string, status: int}
	 */
	private function dispatch_htmx( Dispatcher $dispatcher, string $hx_header = 'true', ?array $payload = null ): array {
		$_SERVER['HTTP_HX_REQUEST'] = $hx_header;
		self::assert_throws(
			HtmxResponseCaptured::class,
			fn () => $this->dispatch_post( $dispatcher, $payload ),
			'An HTMX response must end the request after rendering its bounded fragment.',
			self::HTMX_VALIDATION_TERMINATED
		);
		self::assertIsArray( $this->htmx_response );

		return $this->htmx_response;
	}

	/** @param callable(): mixed $action */
	private function capture_htmx_error( callable $action, string $failure_message ): string {
		ob_start();
		try {
			self::assert_throws( HtmxResponseCaptured::class, $action, $failure_message, self::HTMX_ERROR_TERMINATED );
			return (string) ob_get_clean();
		} catch ( \Throwable $unexpected ) {
			ob_end_clean();
			throw $unexpected;
		}
	}

	/** @return array{0: ActivityConnection, 1: ActivityStore, 2: RepositoryBranchCheckEvidenceStore} */
	private function activity_fixture( int &$generation = 1 ): array {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new ActivityConnection();
		$activity                                = new ActivityStore( $database, 'test_activity' );
		$evidence                                = new class( $generation ) extends RepositoryBranchCheckEvidenceStore {
			public function __construct( private int &$generation ) {
			}

			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return array( 'generation' => $this->generation );
			}
		};

		return array( $database, $activity, $evidence );
	}

	/** @return array<string, string> */
	private static function request_payload( string $provider = 'bb', ?string $id = 'credential_1', string $action = 'validate-access-profile' ): array {
		$payload = array(
			'action'   => $action,
			'provider' => $provider,
		);
		if ( null !== $id ) {
			$payload['id'] = $id;
		}

		return $payload;
	}

	/** @return array<string, string> */
	private function request(): array {
		return self::request_payload();
	}

	private function dispatcher(
		Dashboard $dashboard,
		CredentialValidationResult $result,
		?ActivityStore $activity = null,
		?RepositoryBranchCheckEvidenceStore $evidence = null,
		?SecretsFile $secrets = null,
		?InMemoryCredentialExpiryObservationStore $expiry = null,
		?\Closure $on_validate = null
	): Dispatcher {
		$this->htmx_response      = null;
		$this->native_redirect    = null;
		$this->htmx_error_status  = null;
		$this->htmx_error_headers = array();

		$providers = new ProviderRegistry( array( new CredentialValidationProvider( $result, $on_validate ) ) );
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$lock      = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$lock->expects( self::never() )->method( 'release' );

		// Stores start unbound: the controller gives them its own secrets file's tags.
		if ( $secrets instanceof \PHPUnit\Framework\MockObject\MockObject ) {
			$secrets->method( 'credential_material_tag' )->willReturn( self::TAG );
		}
		$authority  = new ManagedPackageWebhookAuthorityResolver( $plugins, $themes );
		$controller = $this->getMockBuilder( ProviderProfileAdminController::class )
			->setConstructorArgs(
				array(
					$dashboard,
					$providers,
					$secrets ?? new SecretsFile( null, array() ),
					$authority,
					$lock,
					new CredentialUsageReader(),
					new InMemoryPublicRepositoryLookupProfileStore(),
					$expiry ?? new InMemoryCredentialExpiryObservationStore(),
					null,
					$evidence,
					$activity,
				)
			)
			->onlyMethods( array( 'redirect_native_success', 'respond_to_htmx_credential_validation', 'emit_htmx_status', 'emit_htmx_header', 'terminate_htmx_response' ) )
			->getMock();
		$controller->method( 'redirect_native_success' )->willReturnCallback(
			function ( string $url ): void {
				$this->native_redirect = $url;
			}
		);
		$controller->method( 'emit_htmx_status' )->willReturnCallback(
			function ( int $status ): void {
				$this->htmx_error_status = $status;
			}
		);
		$controller->method( 'emit_htmx_header' )->willReturnCallback(
			function ( string $name, string $value ): void {
				$this->htmx_error_headers[ $name ] = $value;
			}
		);
		$controller->method( 'respond_to_htmx_credential_validation' )->willReturnCallback(
			function ( string $credential_id, ?string $message, ?string $error, int $status ): never {
				$this->htmx_response = array(
					'id'      => $credential_id,
					'message' => $message,
					'error'   => $error,
					'status'  => $status,
				);

				throw new HtmxResponseCaptured( self::HTMX_VALIDATION_TERMINATED );
			}
		);
		$controller->method( 'terminate_htmx_response' )->willReturnCallback(
			static function (): never {
				throw new HtmxResponseCaptured( self::HTMX_ERROR_TERMINATED );
			}
		);
		$this->controller = $controller;

		return new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			$authority,
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$lock,
			provider_profile_interaction: $this->controller
		);
	}
}
