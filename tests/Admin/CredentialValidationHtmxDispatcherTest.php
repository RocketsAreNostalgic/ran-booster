<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Storage\CredentialUsageReader;
use RAN\WordPress\WordPressUpdaterLock;

final class CredentialValidationHtmxDispatcherTest extends TestCase {

	private const TAG = '0123456789abcdef0123456789abcdef';
	use \RAN\Tests\Support\CapturesBoosterLog;

	private HtmxCredentialValidationTestController $controller;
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
		$dispatcher = $this->dispatcher( $dashboard, CredentialValidationResult::valid() );

		$_POST['ran_booster'] = $this->request();
		$dispatcher->dispatch_post_requests();

		self::assertNull( $this->controller->response );
		$redirect = $this->controller->native_redirect;
		self::assertIsString( $redirect );
		self::assertStringContainsString( 'page=ran-booster', $redirect );
		self::assertStringContainsString( 'tab=bb', $redirect );
		self::assertStringContainsString( 'view=credentials', $redirect );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame(
			array( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', 'credential_1' ) ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
	}

	public function test_ordinary_rejection_is_associated_with_the_requested_credential(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'set_credential_validation_feedback' )->with(
			'bb',
			'credential_1',
			null,
			'The repository provider rejected this credential.'
		);
		$dispatcher           = $this->dispatcher( $dashboard, CredentialValidationResult::invalid() );
		$_POST['ran_booster'] = $this->request();
		$dispatcher->dispatch_post_requests();
	}

	public function test_htmx_post_returns_only_the_safe_success_toast_payload(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::valid() );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = $this->request();

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX response must end the request after rendering its bounded fragment.' );
		} catch ( HtmxCredentialValidationResponse $response ) {
			self::assertSame( 'credential_1', $response->credential_id );
			self::assertSame( 'Repository credential validated successfully.', $response->toast_message );
			self::assertNull( $response->error );
			self::assertSame( 200, $response->status );
		}
	}

	public function test_htmx_success_toast_uses_the_translated_credential_validation_message(): void {
		$translations = array(
			'Repository credential validated successfully.' => 'Translated credential validation success.',
		);
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']       = $translations;
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'] = $translations;

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::valid() );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = $this->request();

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX response must end the request after rendering its bounded fragment.' );
		} catch ( HtmxCredentialValidationResponse $response ) {
			self::assertSame( 'credential_1', $response->credential_id );
			self::assertSame( 'Translated credential validation success.', $response->toast_message );
			self::assertNull( $response->error );
			self::assertSame( 200, $response->status );
		}
	}

	public function test_htmx_validation_failure_remains_local_and_does_not_claim_success(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::rate_limited() );
		$_SERVER['HTTP_HX_REQUEST'] = 'TRUE';
		$_POST['ran_booster']       = $this->request();

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX validation failure must return the local error fragment.' );
		} catch ( HtmxCredentialValidationResponse $response ) {
			self::assertSame( 'credential_1', $response->credential_id );
			self::assertNull( $response->toast_message );
			self::assertSame( 'The repository provider rate-limited credential validation. Try again later.', $response->error );
			self::assertSame( 422, $response->status );
		}
	}

	public function test_htmx_invalid_provider_or_profile_id_exits_with_bounded_error_instead_of_falling_through(): void {
		$cases = array(
			'invalid provider on validation'   => array(
				array(
					'action'   => 'validate-access-profile',
					'provider' => 'unknown',
					'id'       => 'credential_1',
				),
				'Choose a supported Git provider.',
				'ran-booster-credential-validation-error-credential_1',
				wp_create_nonce( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'unknown', 'credential_1' ) ),
				true,
			),
			'missing profile id on validation' => array(
				array(
					'action'   => 'validate-access-profile',
					'provider' => 'bb',
					'id'       => '',
				),
				'Choose a repository credential to validate.',
				null,
				wp_create_nonce( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb' ) ),
				true,
			),
			'invalid profile id on validation' => array(
				array(
					'action'   => 'validate-access-profile',
					'provider' => 'bb',
					'id'       => 'not valid!',
				),
				'Your session expired. Reload the page and try again.',
				null,
				wp_create_nonce( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', 'credential_1' ) ),
				false,
			),
			'invalid provider on profile save' => array(
				array(
					'action'   => 'save-access-profile',
					'provider' => 'unknown',
				),
				'Choose a supported Git provider.',
				'ran-booster-access-profile-error',
				wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-access-profile', 'unknown' ) ),
				true,
			),
		);

		foreach ( $cases as $label => $case ) {
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dashboard->expects( $case[4] ? self::once() : self::never() )->method( 'add_failure_message' );
			$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::valid() );
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_POST['_wpnonce']          = $case[3];
			$_POST['ran_booster']       = $case[0];

			ob_start();
			try {
				$dispatcher->dispatch_post_requests();
				self::fail( sprintf( 'HTMX case "%s" must terminate with a bounded error fragment.', $label ) );
			} catch ( HtmxCredentialValidationErrorTerminated ) {
				$output = (string) ob_get_clean();
			} catch ( \Throwable $unexpected ) {
				ob_end_clean();
				throw $unexpected;
			}

			self::assertSame( 422, $this->controller->error_status, $label );
			if ( is_string( $case[2] ) ) {
				self::assertSame(
					array(
						'HX-Retarget' => '#' . $case[2],
						'HX-Reselect' => 'unset',
						'HX-Reswap'   => 'outerHTML',
					),
					$this->controller->error_headers,
					$label
				);
				self::assertStringContainsString( 'id="' . $case[2] . '"', $output, $label );
				self::assertStringContainsString( 'data-ran-booster-admin-mutation-error', $output, $label );
				self::assertStringContainsString( 'role="alert"', $output, $label );
				self::assertStringContainsString( 'tabindex="-1"', $output, $label );
				self::assertStringContainsString( $case[1], $output, $label );
			} else {
				self::assertSame(
					array( 'HX-Reswap' => 'none' ),
					$this->controller->error_headers,
					$label
				);
				self::assertSame( '', $output, $label );
			}
		}

		// An unrecognized profile action has no trustworthy error region ID and must emit HX-Reswap: none.
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$this->dispatcher( $dashboard, CredentialValidationResult::valid() );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		ob_start();
		try {
			$this->controller->manage_credential_profiles(
				array(
					'action'   => 'unknown-profile-action',
					'provider' => 'unknown',
				)
			);
			self::fail( 'An unknown HTMX profile action must terminate with HX-Reswap: none.' );
		} catch ( HtmxCredentialValidationErrorTerminated ) {
			$output = (string) ob_get_clean();
		} catch ( \Throwable $unexpected ) {
			ob_end_clean();
			throw $unexpected;
		}
		self::assertSame( 422, $this->controller->error_status );
		self::assertSame( array( 'HX-Reswap' => 'none' ), $this->controller->error_headers );
		self::assertSame( '', $output );
	}

	public function test_credential_activity_records_only_the_safe_original_failure_code(): void {
		foreach ( array( 'abuse_detected', 'secret_orchid' ) as $code ) {
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$database                                = new \RAN\Tests\Activity\ActivityConnection();
			$activity                                = new \RAN\Activity\ActivityStore( $database, 'test_activity' );
			$evidence                                = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
				/** @return array<array-key, mixed> */
				protected function read_option(): array {
					return array( 'generation' => 1 );
				}
			};
			$failure                                 = new ProviderFailure( 'credential_rejected', source_code: $code );
			$result                                  = CredentialValidationResult::invalid( $failure );
			self::assertSame( $failure, $result->failure );
			$dispatcher           = $this->dispatcher( $this->createMock( Dashboard::class ), $result, $activity, $evidence );
			$_POST['ran_booster'] = $this->request();
			$dispatcher->dispatch_post_requests();
			$completion = end( $database->prepared );
			self::assertIsArray( $completion );
			self::assertSame( 'rejected', $completion['args'][0] );
			self::assertSame( 'credential.invalid', $completion['args'][1] );
			$facts = json_decode( (string) $completion['args'][4], true );
			self::assertSame( 'abuse_detected' === $code ? $code : null, $facts['source_code'] ?? null );
		}
	}

	/** @return array<string, array{CredentialValidationResult, string, string}> */
	public static function carried_failure_provider(): array {
		return array(
			'expired'     => array( CredentialValidationResult::invalid( new ProviderFailure( 'credential_expired', credential_expires_at: '2026-01-31T00:00:00Z' ) ), 'The credential expired on 2026-01-31.', 'credential_expired' ),
			'under scope' => array( CredentialValidationResult::invalid( new ProviderFailure( 'permission_denied', 403 ) ), 'The credential lacks permission for this request.', 'permission_denied' ),
			'store'       => array( CredentialValidationResult::unavailable( new ProviderFailure( 'credential_store_unavailable' ) ), 'Booster could not read the saved credential.', 'credential_store_unavailable' ),
			'absent'      => array( CredentialValidationResult::invalid( new ProviderFailure( 'credential_missing' ) ), 'No credential is saved for this request.', 'credential_missing' ),
			'rate limit'  => array( CredentialValidationResult::rate_limited( new ProviderFailure( 'rate_limited', 429, 180 ) ), 'The Git provider rate limit has been reached. Try again in about 3 minutes.', 'rate_limited' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'carried_failure_provider' )]
	public function test_a_carried_failure_gives_the_specific_core_copy_and_is_logged_by_reason( CredentialValidationResult $result, string $message, string $reason ): void {
		$expiry = new InMemoryCredentialExpiryObservationStore();
		$expiry->set_manual_expiry( 'bb', 'credential_1', '2027-01-01' );
		$before  = $expiry->document;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'record_credential_provider_expiry' );
		$dispatcher                 = $this->dispatcher( $this->createMock( Dashboard::class ), $result, secrets: $secrets, expiry: $expiry );
		$_SERVER['HTTP_HX_REQUEST'] = 'TRUE';
		$_POST['ran_booster']       = $this->request();

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX validation failure must return the local error fragment.' );
		} catch ( HtmxCredentialValidationResponse $response ) {
			self::assertSame( $message, $response->error );
			self::assertSame( 422, $response->status );
		}
		// A failed check, including absent or unreadable storage, keeps the profile's expiry untouched.
		self::assertSame( $before, $expiry->document );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"' . $reason . '"', $lines[0] );
		self::assertStringContainsString( '"operation":"credential_validation"', $lines[0] );
	}

	public function test_a_failure_without_a_carrier_logs_nothing_and_keeps_the_fixed_sentence(): void {
		$dashboard                  = $this->createMock( Dashboard::class );
		$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::invalid() );
		$_SERVER['HTTP_HX_REQUEST'] = 'TRUE';
		$_POST['ran_booster']       = $this->request();

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX validation failure must return the local error fragment.' );
		} catch ( HtmxCredentialValidationResponse $response ) {
			self::assertSame( 'The repository provider rejected this credential.', $response->error );
		}
		self::assertSame( array(), $this->captured_log_lines() );
	}

	public function test_htmx_unexpected_failure_returns_a_bounded_local_error(): void {
		$dashboard                  = $this->createMock( Dashboard::class );
		$dispatcher                 = $this->dispatcher(
			$dashboard,
			CredentialValidationResult::valid(),
			on_validate: static function (): void {
				throw new \RuntimeException( 'private-provider-payload' );
			}
		);
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = $this->request();
		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX response must end the request.' );
		} catch ( HtmxCredentialValidationResponse $response ) {
			self::assertSame( 'credential_1', $response->credential_id );
			self::assertNull( $response->toast_message );
			self::assertSame( 'Booster could not complete the credential request.', $response->error );
			self::assertSame( 500, $response->status );
		}
	}

	public function test_validation_history_preserves_expiry_distinctions_and_existing_authority(): void {
		foreach ( array(
			array( CredentialValidationResult::valid(), 'succeeded', 'not_reported', null ),
			array( CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::unknown() ), 'succeeded', 'unknown', null ),
			array( CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::known( '2027-04-30T12:34:56Z' ) ), 'succeeded', 'known', '2027-04-30T12:34:56Z' ),
			array( CredentialValidationResult::invalid(), 'rejected', 'not_reported', null ),
			array( CredentialValidationResult::rate_limited(), 'failed', 'not_reported', null ),
		) as [ $result, $status, $expiry_state, $expires_at ] ) {
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$database                                = new \RAN\Tests\Activity\ActivityConnection();
			$activity                                = new \RAN\Activity\ActivityStore( $database, 'test_activity' );
			$evidence                                = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
				public int $generation = 1;
				/** @return array<array-key, mixed> */
				protected function read_option(): array {
					return array( 'generation' => $this->generation ); }
			};
			$before                                  = $evidence->credential_context( 'bb', 'credential_1' );
			$expiry                                  = new InMemoryCredentialExpiryObservationStore();
			$expiry->read_material_tags_with( static fn (): string => self::TAG );
			$expiry->set_manual_expiry( 'bb', 'credential_1', '2027-01-01' );
			$expiry->record_provider_expiry( 'bb', 'credential_1', \RAN\RepositoryProvider\CredentialExpiryReport::known( '2027-02-01T00:00:00Z' ), '2026-10-12T00:00:00Z', self::TAG );
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->expects( null === $expires_at ? self::never() : self::once() )->method( 'record_credential_provider_expiry' )->with( self::callback( static fn ( mixed $provider ): bool => $provider instanceof \RAN\RepositoryProvider\ProviderCode && 'bb' === $provider->value ), 'credential_1', '2027-04-30', self::TAG )->willReturn( true );
			$dispatcher           = $this->dispatcher(
				$this->createMock( Dashboard::class ),
				$result,
				$activity,
				$evidence,
				$secrets,
				$expiry,
				static function () use ( $database, $evidence ): void {
					self::assertCount( 1, $database->inserted );
					++$evidence->generation;
				}
			);
			$_POST['ran_booster'] = $this->request();
			$dispatcher->dispatch_post_requests();
			self::assertSame( 'credential.validate', $database->inserted[0]['operation'] );
			self::assertSame( 'bb', $database->inserted[0]['provider'] );
			self::assertSame( $before, $database->inserted[0]['context'] );
			self::assertNotSame( $before, $evidence->credential_context( 'bb', 'credential_1' ) );
			self::assertNull( $database->inserted[0]['purpose'] );
			$completion = end( $database->prepared );
			self::assertIsArray( $completion );
			self::assertSame( $status, $completion['args'][0] );
			self::assertSame( 'credential.' . $result->reason, $completion['args'][1] );
			self::assertSame(
				array(
					'expires_at'   => $expires_at,
					'expiry_state' => $expiry_state,
				),
				json_decode( (string) $completion['args'][4], true )
			);
			self::assertSame( 'none', $completion['args'][5] );
			self::assertSame( '2027-01-01', ( $expiry->get( 'bb', 'credential_1' )['manual_expires_on'] ?? null ) );
			self::assertSame( 'not_reported' === $expiry_state ? '2027-02-01T00:00:00Z' : $expires_at, $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ?? null );
			self::assertStringNotContainsString( 'credential_1', (string) \RAN\Activity\wp_json_encode( array( $database->inserted, $database->prepared ) ) );
		}
	}

	public function test_optional_history_failure_does_not_change_validation_response(): void {
		foreach ( array( 'insert', 'complete' ) as $failure ) {
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$database                                = new \RAN\Tests\Activity\ActivityConnection();
			$database->fail_insert                   = 'insert' === $failure;
			$database->query_results                 = array( false );
			$evidence                                = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
				/** @return array<array-key, mixed> */
				protected function read_option(): array {
					return array( 'generation' => 1 ); }
			};
			$dashboard                               = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dispatcher           = $this->dispatcher( $dashboard, CredentialValidationResult::valid(), new \RAN\Activity\ActivityStore( $database, 'test_activity' ), $evidence );
			$_POST['ran_booster'] = $this->request();
			$dispatcher->dispatch_post_requests();
			$redirect = $this->controller->native_redirect;
			self::assertIsString( $redirect );
			self::assertStringContainsString( 'view=credentials', $redirect );
			self::assertCount( 'insert' === $failure ? 0 : 1, $database->inserted );
		}
	}

	public function test_provider_exception_closes_activity_as_failed_without_its_text(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$database                                = new \RAN\Tests\Activity\ActivityConnection();
		$evidence                                = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return array( 'generation' => 1 ); }
		};
		$dashboard                               = $this->createMock( Dashboard::class );
		// Row-scoped non-HTMX validation exceptions render once in the credential row instead of duplicating a top Dashboard notice.
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'set_credential_validation_feedback' )->with(
			'bb',
			'credential_1',
			null,
			'Booster could not complete the credential request.'
		);
		$dispatcher           = $this->dispatcher(
			$dashboard,
			CredentialValidationResult::valid(),
			new \RAN\Activity\ActivityStore( $database, 'test_activity' ),
			$evidence,
			on_validate: static function (): void {
				throw new \RuntimeException( 'Authorization: Bearer confidential-fixture-secret' );
			}
		);
		$_POST['ran_booster'] = $this->request();
		$dispatcher->dispatch_post_requests();
		$completions = array_values( array_filter( $database->prepared, static fn ( array $query ): bool => str_contains( $query['sql'], 'SET status = ' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'failed', 'credential.validation_failed' ), array_slice( $completions[0]['args'], 0, 2 ) );
		self::assertStringNotContainsString( 'confidential', (string) \RAN\Activity\wp_json_encode( array( $database->inserted, $database->prepared, $this->captured_log_lines() ) ) );
	}

	public function test_activity_listeners_run_after_the_expiry_observation_and_before_the_response(): void {
		$expires_at = '2027-04-30T12:34:56Z';
		foreach ( array( false, true ) as $htmx ) {
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$database                                = new \RAN\Tests\Activity\ActivityConnection();
			$database->read_results                  = array(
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
						'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
						'facts'            => '{"expires_at":"' . $expires_at . '","expiry_state":"known"}',
						'provenance'       => 'core',
					),
				),
			);
			$expiry                                  = new InMemoryCredentialExpiryObservationStore();
			$expiry->read_material_tags_with( static fn (): string => self::TAG );
			$feedback  = new \ArrayObject();
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->method( 'set_credential_validation_feedback' )->willReturnCallback( static fn () => $feedback->append( 'feedback' ) );
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'record_credential_provider_expiry' )->willReturn( true );
			$dispatcher                 = $this->dispatcher( $dashboard, CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::known( $expires_at ) ), new \RAN\Activity\ActivityStore( $database, 'test_activity' ), secrets: $secrets, expiry: $expiry );
			$_SERVER['HTTP_HX_REQUEST'] = $htmx ? 'true' : 'false';
			$_POST['ran_booster']       = $this->request();
			$heard                      = array();
			$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = function ( array $record ) use ( &$heard, $expiry, $feedback, $expires_at ): void {
				$heard[] = $record['reason'];
				self::assertSame( $expires_at, $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ?? null );
				self::assertSame( array(), $feedback->getArrayCopy() );
				self::assertNull( $this->controller->response );
				self::assertNull( $this->controller->native_redirect );
				throw new \DomainException( 'Listener failure.' );
			};
			try {
				$dispatcher->dispatch_post_requests();
				self::fail( 'The listener exception must reach the caller.' );
			} catch ( \DomainException ) {
				self::assertSame( array( 'credential.valid' ), $heard );
			} finally {
				unset( $GLOBALS['ran_booster_activity_listeners'] );
			}
		}
	}

	public function test_later_expiry_persistence_failure_does_not_rewrite_validation_observation(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$database                                = new \RAN\Tests\Activity\ActivityConnection();
		$evidence                                = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return array( 'generation' => 1 ); }
		};
		$secrets                                 = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'record_credential_provider_expiry' )->willThrowException( new \RuntimeException( 'Fixture persistence unavailable' ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'set_credential_validation_feedback' )->with(
			'bb',
			'credential_1',
			null,
			'Booster could not complete the credential request.'
		);
		$dispatcher           = $this->dispatcher( $dashboard, CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::known( '2027-04-30T12:34:56Z' ) ), new \RAN\Activity\ActivityStore( $database, 'test_activity' ), $evidence, $secrets );
		$_POST['ran_booster'] = $this->request();
		$dispatcher->dispatch_post_requests();
		$completions = array_values( array_filter( $database->prepared, static fn ( array $query ): bool => str_contains( $query['sql'], 'SET status =' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( 'credential.valid', $completions[0]['args'][1] );
	}

	public function test_validation_keeps_the_advisory_observation_but_never_writes_the_sidecar_while_file_changes_are_disallowed(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'record_credential_provider_expiry' );
		$expiry               = new InMemoryCredentialExpiryObservationStore();
		$_POST['ran_booster'] = $this->request();
		try {
			$this->dispatcher( $this->createMock( Dashboard::class ), CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::known( '2027-04-30T12:34:56Z' ) ), secrets: $secrets, expiry: $expiry )->dispatch_post_requests();
		} finally {
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		}
		self::assertSame( '2027-04-30T12:34:56Z', $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ?? null );
	}

	public function test_a_configured_constant_validates_with_advisory_expiry_and_no_storage_mutation(): void {
		foreach ( array( false, true ) as $htmx ) {
			$expiry  = new InMemoryCredentialExpiryObservationStore();
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->expects( self::never() )->method( 'record_credential_provider_expiry' );
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dispatcher           = $this->dispatcher( $dashboard, CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::known( '2027-04-30T12:34:56Z' ) ), secrets: $secrets, expiry: $expiry );
			$_POST['_wpnonce']    = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'bb', SecretsFile::CONSTANT_PROFILE ) );
			$_POST['ran_booster'] = array( 'id' => SecretsFile::CONSTANT_PROFILE ) + $this->request();
			if ( $htmx ) {
				$_SERVER['HTTP_HX_REQUEST'] = 'true';
			}
			try {
				$dispatcher->dispatch_post_requests();
			} catch ( HtmxCredentialValidationResponse ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The spy records the response below.
			}
			self::assertSame( $htmx ? 'Repository credential validated successfully.' : null, $this->controller->response['message'] ?? null );
			self::assertSame( '2027-04-30T12:34:56Z', $expiry->get( 'bb', SecretsFile::CONSTANT_PROFILE )['provider_expires_at'] ?? null );
		}
	}

	/** @return iterable<string, array{?string, bool, string}> */
	public static function unbound_validation_cases(): iterable {
		yield 'tag unreadable' => array( null, false, 'material_tag_unavailable' );
		yield 'credential replaced before the deadline write' => array( self::TAG, true, 'material_tag_changed' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'unbound_validation_cases' )]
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
		$expiry               = new InMemoryCredentialExpiryObservationStore();
		$_POST['ran_booster'] = $this->request();
		$this->start_log_capture();
		$this->dispatcher(
			$this->createMock( Dashboard::class ),
			CredentialValidationResult::valid( \RAN\RepositoryProvider\CredentialExpiryReport::known( '2027-04-30T12:34:56Z' ) ),
			secrets: $secrets,
			expiry: $expiry,
			on_validate: static function () use ( &$order ): void {
				$order[] = 'provider';
			}
		)->dispatch_post_requests();

		self::assertSame( array( 'tag', 'provider' ), array_slice( $order, 0, 2 ) );
		self::assertSame( $observed, isset( $expiry->get( 'bb', 'credential_1' )['provider_expires_at'] ) );
		self::assertSame( array( '[ran-booster] Credential validation result not recorded. {"operation":"credential_validation","outcome_code":"' . $code . '"}' ), $this->captured_log_lines() );
	}

	/** @return array{action:string,provider:string,id:string} */
	private function request(): array {
		return array(
			'action'   => 'validate-access-profile',
			'provider' => 'bb',
			'id'       => 'credential_1',
		);
	}

	private function dispatcher( Dashboard $dashboard, CredentialValidationResult $result, ?\RAN\Activity\ActivityStore $activity = null, ?\RAN\Deployment\RepositoryBranchCheckEvidenceStore $evidence = null, ?SecretsFile $secrets = null, ?InMemoryCredentialExpiryObservationStore $expiry = null, ?\Closure $on_validate = null ): Dispatcher {
		$provider  = new CredentialValidationProvider( $result, $on_validate );
		$providers = new ProviderRegistry( array( $provider ) );
		$plugins   = new class() extends PluginRepository { public function __construct() {} };
		$themes    = new class() extends ThemeRepository { public function __construct() {} };
		$lock      = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$lock->expects( self::never() )->method( 'release' );

		// Stores start unbound: the controller gives them its own secrets file's tags.
		if ( $secrets instanceof \PHPUnit\Framework\MockObject\MockObject ) {
			$secrets->method( 'credential_material_tag' )->willReturn( self::TAG );
		}
		$this->controller = new HtmxCredentialValidationTestController(
			$dashboard,
			$providers,
			$secrets ?? new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$lock,
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			$expiry ?? new InMemoryCredentialExpiryObservationStore(),
			branch_check_evidence: $evidence,
			activity: $activity
		);

		return new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$lock,
			provider_profile_interaction: $this->controller
		);
	}
}


// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused HTMX response spy.
final class HtmxCredentialValidationResponse extends \RuntimeException {

	public function __construct(
		public readonly string $credential_id,
		public readonly ?string $toast_message,
		public readonly ?string $error,
		public readonly int $status
	) {
		parent::__construct( 'HTMX response sent.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused HTMX termination spy.
final class HtmxCredentialValidationErrorTerminated extends \RuntimeException {}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused HTMX response spy.
final class HtmxCredentialValidationTestController extends ProviderProfileAdminController {

	/** @var array{id:string,message:?string,error:?string,status:int}|null */
	public ?array $response         = null;
	public ?string $native_redirect = null;
	public ?int $error_status       = null;
	/** @var array<string, string> */
	public array $error_headers = array();

	protected function redirect_native_success( string $url ): void {
		$this->native_redirect = $url;
	}

	protected function respond_to_htmx_credential_validation( string $credential_id, ?string $message, ?string $error, int $status ): never {
		$this->response = array(
			'id'      => $credential_id,
			'message' => $message,
			'error'   => $error,
			'status'  => $status,
		);

		// The test spy captures its fixed method arguments without output.
		throw new HtmxCredentialValidationResponse( $credential_id, $message, $error, $status );
	}

	protected function emit_htmx_status( int $status ): void {
		$this->error_status = $status;
	}

	protected function emit_htmx_header( string $name, string $value ): void {
		$this->error_headers[ $name ] = $value;
	}

	protected function terminate_htmx_response(): never {
		throw new HtmxCredentialValidationErrorTerminated( 'HTMX error response sent.' );
	}
}
