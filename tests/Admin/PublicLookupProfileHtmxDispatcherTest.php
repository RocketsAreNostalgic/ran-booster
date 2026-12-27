<?php
/**
 * Unit tests for public lookup profile HTMX and native POST dispatch, nonces, and method guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/HtmxResponseCapture.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\{ManagedPackageWebhookAuthorityResolver, PackageAdminController, ProviderProfileAdminController};
use RAN\Dashboard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Dispatcher;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\{ProviderCode, ProviderMetadata, ProviderRegistry, PublicRepositoryBrowseMetadata, RepositoryBrowseRequest, RepositoryBrowseResult, RepositoryBrowser, RepositoryProvider};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, HtmxResponseCaptured, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

final class PublicLookupProfileHtmxDispatcherTest extends TestCase {

	use AssertsExceptions;
	use AssertsMarkupStrings;

	private HtmxPublicLookupTestController $controller;
	private mixed $original_database;
	private HtmxLookupEvidenceStore $evidence;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->original_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated test-owned database connection for real CAS writes.
		$GLOBALS['wpdb']           = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public ?string $stored    = null;

			/** @return array{string, list<mixed>} */
			public function prepare( string $query, mixed ...$args ): array {
				return array( $query, array_values( $args ) );
			}

			/** @param array{string, list<mixed>} $prepared */
			public function query( array $prepared ): int {
				[$sql, $args] = $prepared;
				if ( str_starts_with( $sql, 'INSERT IGNORE' ) && null === $this->stored ) {
					$this->stored = is_string( $args[2] ?? null ) ? $args[2] : null;
					return 1;
				}
				if ( str_starts_with( $sql, 'UPDATE' ) && ( $args[3] ?? null ) === $this->stored ) {
					$this->stored = is_string( $args[1] ?? null ) ? $args[1] : null;
					return 1;
				}
				return 0;
			}
		};
		$_POST                     = array(
			'_wpnonce' => wp_create_nonce( ProviderProfileAdminController::public_lookup_nonce_action( 'fixture' ) ),
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated test-owned database connection for the real advisory lock.
		$GLOBALS['wpdb'] = $this->original_database;
		$_POST           = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_SERVER['HTTP_HX_REQUEST'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	public function test_ordinary_post_redirects_with_flash_on_success(): void {
		$store      = new InMemoryPublicRepositoryLookupProfileStore();
		$dispatcher = $this->dispatcher( $this->dashboard_without_messages(), $store );

		$_POST['ran_booster'] = self::payload();
		$dispatcher->dispatch_post_requests();

		self::assertSame( array(), $store->profiles );
		self::assertSame( 1, $this->evidence_records()['generation'] );
		self::assertNull( $this->controller->response );
		$redirect = $this->controller->native_redirect;
		self::assertIsString( $redirect );
		self::assert_contains_all( $redirect, array( 'page=ran-booster', 'tab=fixture' ) );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-save-public-lookup-profile|fixture' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_htmx_post_returns_the_named_region_and_safe_success_message(): void {
		$dispatcher                 = $this->dispatcher( $this->dashboard_without_messages(), new InMemoryPublicRepositoryLookupProfileStore() );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = self::payload();

		self::assert_throws( HtmxResponseCaptured::class, static fn () => $dispatcher->dispatch_post_requests(), 'An HTMX response must end the request after rendering its bounded fragment.', 'HTMX response sent.' );
		self::assertSame(
			array(
				'provider' => 'fixture',
				'message'  => 'Public repository lookup will use anonymous access.',
				'error'    => null,
				'status'   => 200,
			),
			$this->controller->response
		);
	}

	public function test_htmx_validation_failure_is_scoped_and_does_not_claim_success(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $error ): bool => $error instanceof \WP_Error
						&& 'Choose Anonymous or a saved repository credential.' === $error->get_error_message()
				),
				self::isInstanceOf( \Throwable::class ),
				array(
					'operation' => 'save-public-lookup-profile',
					'step'      => 'public_lookup_profile',
				)
			);
		$dispatcher                 = $this->dispatcher( $dashboard, new InMemoryPublicRepositoryLookupProfileStore() );
		$_SERVER['HTTP_HX_REQUEST'] = 'TRUE';
		$_POST['ran_booster']       = self::payload( profile_id: 'not a saved profile' );

		self::assert_throws( HtmxResponseCaptured::class, static fn () => $dispatcher->dispatch_post_requests(), 'An HTMX validation failure must return the local error fragment.', 'HTMX response sent.' );
		self::assertSame(
			array(
				'provider' => 'fixture',
				'message'  => null,
				'error'    => 'Choose Anonymous or a saved repository credential.',
				'status'   => 422,
			),
			$this->controller->response
		);
	}

	public function test_htmx_invalid_provider_exits_with_bounded_error_instead_of_falling_through(): void {
		$dashboard = $this->dashboard_without_messages();
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, new InMemoryPublicRepositoryLookupProfileStore() );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( ProviderProfileAdminController::public_lookup_nonce_action( 'unknown' ) );
		$_POST['ran_booster']       = self::payload( provider: 'unknown' );

		$output = $this->capture_htmx_error( $dispatcher, 'An HTMX invalid provider request must terminate with a bounded error fragment.' );

		self::assertSame( 422, $this->controller->error_status );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-public-lookup-profile-error',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'outerHTML',
			),
			$this->controller->error_headers
		);
		self::assert_contains_all(
			$output,
			array(
				'id="ran-booster-public-lookup-profile-error"',
				'data-ran-booster-admin-mutation-error',
				'role="alert"',
				'tabindex="-1"',
				'Choose a supported Git provider.',
			)
		);
	}

	public function test_missing_database_does_not_change_the_public_lookup_preference(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated test-owned database connection for the real advisory lock.
		$GLOBALS['wpdb'] = null;
		$store           = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles = array( 'fixture' => 'saved-profile' );
		$dashboard       = $this->dashboard_without_messages();
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dispatcher           = $this->dispatcher( $dashboard, $store );
		$_POST['ran_booster'] = self::payload();
		$dispatcher->dispatch_post_requests();
		self::assertSame( array( 'fixture' => 'saved-profile' ), $store->profiles );
		self::assertSame( array(), $this->evidence->records );
	}

	public function test_rendered_public_lookup_form_emits_provider_bound_nonce(): void {
		$render = static function ( string $provider_code ): string {
			$provider                    = array( 'code' => $provider_code );
			$credential_profiles         = array();
			$public_lookup_profile       = array(
				'configured_id' => '',
				'stale'         => false,
			);
			$public_lookup_profile_error = null;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-public-lookup-profile.php';

			return (string) ob_get_clean();
		};

		foreach ( array( 'gh', 'bb' ) as $code ) {
			self::assertStringContainsString( '<input type="hidden" name="_wpnonce" value="ran-booster-save-public-lookup-profile|' . $code . '">', $render( $code ), $code );
		}
		self::assertNotSame( wp_create_nonce( 'ran-booster-save-public-lookup-profile|gh' ), wp_create_nonce( 'ran-booster-save-public-lookup-profile|bb' ) );
	}

	public function test_cross_provider_public_lookup_nonce_is_refused_while_same_provider_post_succeeds(): void {
		$initial              = array(
			'fixture' => 'saved-fixture',
			'other'   => 'saved-other',
		);
		$store                = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles      = $initial;
		$dashboard            = $this->createMock( Dashboard::class );
		$dispatcher           = $this->dispatcher( $dashboard, $store, array( $this->provider( 'fixture' ), $this->provider( 'other' ) ) );
		$_POST['_wpnonce']    = wp_create_nonce( ProviderProfileAdminController::public_lookup_nonce_action( 'fixture' ) );
		$_POST['ran_booster'] = self::payload( provider: 'other' );

		// 1. Cross-provider HTMX POST fails closed at nonce verification with zero writes.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$output                     = $this->capture_htmx_error( $dispatcher, 'A cross-provider public lookup nonce must be refused.' );
		self::assertSame( 422, $this->controller->error_status );
		self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $output );
		self::assertSame( $initial, $store->profiles );
		self::assertSame( array(), $this->evidence->records );

		// 2. Cross-provider native POST checks the target provider's bound nonce action.
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$GLOBALS['ran_booster_test_nonce_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_valid']  = false;
		self::assert_throws( RuntimeException::class, static fn () => $dispatcher->dispatch_post_requests(), 'A cross-provider native public lookup nonce must be refused.', 'Invalid nonce.' );
		self::assertSame( array( 'ran-booster-save-public-lookup-profile|other' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame( $initial, $store->profiles );

		// 3. Same-provider POST with its matching provider-bound nonce succeeds via PRG redirect.
		$GLOBALS['ran_booster_test_nonce_valid'] = true;
		$_POST['_wpnonce']                       = wp_create_nonce( ProviderProfileAdminController::public_lookup_nonce_action( 'other' ) );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher->dispatch_post_requests();
		self::assertSame( array( 'fixture' => 'saved-fixture' ), $store->profiles );
		self::assertSame( 1, $this->evidence_records()['generation'] );
		$redirect = $this->controller->native_redirect;
		self::assertIsString( $redirect );
		self::assertStringContainsString( 'tab=other', $redirect );
	}

	public function test_get_request_is_refused_for_public_lookup_profile_save(): void {
		$store                     = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles           = array( 'fixture' => 'saved-fixture' );
		$dispatcher                = $this->dispatcher( $this->dashboard_without_messages(), $store );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$payload                   = self::payload();
		$_POST['ran_booster']      = $payload;

		$dispatcher->dispatch_post_requests();
		self::assertSame( array( 'fixture' => 'saved-fixture' ), $store->profiles );
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		self::assert_throws( RuntimeException::class, fn () => $this->controller->manage_public_lookup_profile( $payload, false ), 'Direct non-POST call to manage_public_lookup_profile() must fail closed.', 'Invalid request method.' );
		self::assertSame( array( 'fixture' => 'saved-fixture' ), $store->profiles );
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @return array{action: string, provider: string, profile_id: string} */
	private static function payload( string $provider = 'fixture', string $profile_id = '' ): array {
		return array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => $provider,
			'profile_id' => $profile_id,
		);
	}

	private function dashboard_without_messages(): Dashboard&\PHPUnit\Framework\MockObject\MockObject {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );

		return $dashboard;
	}

	private function capture_htmx_error( Dispatcher $dispatcher, string $failure_message ): string {
		ob_start();
		try {
			self::assert_throws( HtmxResponseCaptured::class, static fn () => $dispatcher->dispatch_post_requests(), $failure_message, 'HTMX error response sent.' );

			return (string) ob_get_clean();
		} catch ( \Throwable $unexpected ) {
			ob_end_clean();
			throw $unexpected;
		}
	}

	/** @param list<RepositoryProvider>|null $provider_instances */
	private function dispatcher( Dashboard $dashboard, InMemoryPublicRepositoryLookupProfileStore $store, ?array $provider_instances = null ): Dispatcher {
		$providers = new ProviderRegistry( $provider_instances ?? array( $this->provider() ) );
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$secrets   = new SecretsFile( null, array() );
		$authority = new ManagedPackageWebhookAuthorityResolver( $plugins, $themes );
		$lock      = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$lock->expects( self::never() )->method( 'release' );

		$this->evidence   = new HtmxLookupEvidenceStore();
		$this->controller = new HtmxPublicLookupTestController(
			$dashboard,
			$providers,
			$secrets,
			$authority,
			$lock,
			new CredentialUsageReader(),
			$store,
			new InMemoryCredentialExpiryObservationStore(),
			branch_check_evidence: $this->evidence
		);

		return new Dispatcher(
			$dashboard,
			$providers,
			$secrets,
			$authority,
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$lock,
			public_lookup_profiles: $store,
			provider_profile_interaction: $this->controller
		);
	}

	private function provider( string $code = 'fixture' ): RepositoryProvider&RepositoryBrowser {
		return new class( $code ) implements RepositoryProvider, RepositoryBrowser {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly string $code ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), ucfirst( $this->code ), 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				return new RepositoryBrowseResult( array() );
			}
		};
	}

	/**
	 * Read the stored evidence again; dispatching a request can write it.
	 *
	 * @return array<string, mixed>
	 */
	private function evidence_records(): array {
		return $this->evidence->records;
	}
}


// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused HTMX response spy.
final class HtmxPublicLookupTestController extends ProviderProfileAdminController {

	/** @var array{provider:string,message:?string,error:?string,status:int}|null */
	public ?array $response         = null;
	public ?string $native_redirect = null;
	public ?int $error_status       = null;
	/** @var array<string, string> */
	public array $error_headers = array();

	protected function redirect_native_success( string $url ): void {
		$this->native_redirect = $url;
	}

	protected function respond_to_htmx_public_lookup_profile( string $provider, ?string $message, ?string $error, int $status ): never {
		$this->response = array(
			'provider' => $provider,
			'message'  => $message,
			'error'    => $error,
			'status'   => $status,
		);

		throw new HtmxResponseCaptured( 'HTMX response sent.' );
	}

	protected function emit_htmx_status( int $status ): void {
		$this->error_status = $status;
	}

	protected function emit_htmx_header( string $name, string $value ): void {
		$this->error_headers[ $name ] = $value;
	}

	protected function terminate_htmx_response(): never {
		throw new HtmxResponseCaptured( 'HTMX error response sent.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Explicit option seam exercises real wp_options CAS writes through the controller.
final class HtmxLookupEvidenceStore extends RepositoryBranchCheckEvidenceStore {
	/** @var array<string, mixed> */
	public array $records = array();

	protected function read_option(): mixed {
		$wpdb = $GLOBALS['wpdb'] ?? null;
		$raw  = is_object( $wpdb ) && property_exists( $wpdb, 'stored' ) ? $wpdb->stored : null;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decodes only this fixture-owned stored snapshot.
		return is_string( $raw ) ? unserialize( $raw, array( 'allowed_classes' => false ) ) : null;
	}

	protected function write_option( mixed $expected, array $records ): bool {
		if ( ! parent::write_option( $expected, $records ) ) {
			return false;
		}
		$this->records = $records;
		return true;
	}
}
