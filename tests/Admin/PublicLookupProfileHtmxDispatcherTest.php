<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Storage\CredentialUsageReader;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;

final class PublicLookupProfileHtmxDispatcherTest extends TestCase {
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
		$store     = new InMemoryPublicRepositoryLookupProfileStore();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher = $this->dispatcher( $dashboard, $store );

		$_POST['ran_booster'] = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'fixture',
			'profile_id' => '',
		);

		$dispatcher->dispatch_post_requests();

		self::assertSame( array(), $store->profiles );
		self::assertSame( 1, $this->evidence_records()['generation'] );
		self::assertNull( $this->controller->response );
		$redirect = $this->controller->native_redirect;
		self::assertIsString( $redirect );
		self::assertStringContainsString( 'page=ran-booster', $redirect );
		self::assertStringContainsString( 'tab=fixture', $redirect );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-save-public-lookup-profile|fixture' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_htmx_post_returns_the_named_region_and_safe_success_message(): void {
		$store     = new InMemoryPublicRepositoryLookupProfileStore();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, $store );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'fixture',
			'profile_id' => '',
		);

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX response must end the request after rendering its bounded fragment.' );
		} catch ( HtmxPublicLookupResponse $response ) {
			self::assertSame( 'fixture', $response->provider );
			self::assertSame( 'Public repository lookup will use anonymous access.', $response->toast_message );
			self::assertNull( $response->error );
			self::assertSame( 200, $response->status );
		}
	}

	public function test_htmx_validation_failure_is_scoped_and_does_not_claim_success(): void {
		$store     = new InMemoryPublicRepositoryLookupProfileStore();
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
		$dispatcher                 = $this->dispatcher( $dashboard, $store );
		$_SERVER['HTTP_HX_REQUEST'] = 'TRUE';
		$_POST['ran_booster']       = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'fixture',
			'profile_id' => 'not a saved profile',
		);

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX validation failure must return the local error fragment.' );
		} catch ( HtmxPublicLookupResponse $response ) {
			self::assertSame( 'fixture', $response->provider );
			self::assertNull( $response->toast_message );
			self::assertSame( 'Choose Anonymous or a saved repository credential.', $response->error );
			self::assertSame( 422, $response->status );
		}
	}

	public function test_htmx_invalid_provider_exits_with_bounded_error_instead_of_falling_through(): void {
		$store     = new InMemoryPublicRepositoryLookupProfileStore();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher                 = $this->dispatcher( $dashboard, $store );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( ProviderProfileAdminController::public_lookup_nonce_action( 'unknown' ) );
		$_POST['ran_booster']       = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'unknown',
			'profile_id' => '',
		);

		ob_start();
		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'An HTMX invalid provider request must terminate with a bounded error fragment.' );
		} catch ( HtmxPublicLookupErrorTerminated ) {
			$output = (string) ob_get_clean();
		} catch ( \Throwable $unexpected ) {
			ob_end_clean();
			throw $unexpected;
		}

		self::assertSame( 422, $this->controller->error_status );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-public-lookup-profile-error',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'outerHTML',
			),
			$this->controller->error_headers
		);
		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-error"', $output );
		self::assertStringContainsString( 'data-ran-booster-admin-mutation-error', $output );
		self::assertStringContainsString( 'role="alert"', $output );
		self::assertStringContainsString( 'tabindex="-1"', $output );
		self::assertStringContainsString( 'Choose a supported Git provider.', $output );
	}

	public function test_missing_database_does_not_change_the_public_lookup_preference(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated test-owned database connection for the real advisory lock.
		$GLOBALS['wpdb'] = null;
		$store           = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles = array( 'fixture' => 'saved-profile' );
		$dashboard       = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher           = $this->dispatcher( $dashboard, $store );
		$_POST['ran_booster'] = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'fixture',
			'profile_id' => '',
		);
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

		$gh_html = $render( 'gh' );
		$bb_html = $render( 'bb' );

		self::assertStringContainsString(
			'<input type="hidden" name="_wpnonce" value="ran-booster-save-public-lookup-profile|gh">',
			$gh_html
		);
		self::assertStringContainsString(
			'<input type="hidden" name="_wpnonce" value="ran-booster-save-public-lookup-profile|bb">',
			$bb_html
		);
		self::assertNotSame(
			wp_create_nonce( 'ran-booster-save-public-lookup-profile|gh' ),
			wp_create_nonce( 'ran-booster-save-public-lookup-profile|bb' )
		);
	}

	public function test_cross_provider_public_lookup_nonce_is_refused_while_same_provider_post_succeeds(): void {
		$store                = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles      = array(
			'fixture' => 'saved-fixture',
			'other'   => 'saved-other',
		);
		$dashboard            = $this->createMock( Dashboard::class );
		$dispatcher           = $this->dispatcher( $dashboard, $store, array( $this->provider( 'fixture' ), $this->provider( 'other' ) ) );
		$_POST['_wpnonce']    = wp_create_nonce( ProviderProfileAdminController::public_lookup_nonce_action( 'fixture' ) );
		$_POST['ran_booster'] = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'other',
			'profile_id' => '',
		);

		// 1. Cross-provider HTMX POST fails closed at nonce verification with zero writes.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		ob_start();
		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'A cross-provider public lookup nonce must be refused.' );
		} catch ( HtmxPublicLookupErrorTerminated ) {
			$output = (string) ob_get_clean();
		} catch ( \Throwable $unexpected ) {
			ob_end_clean();
			throw $unexpected;
		}
		self::assertSame( 422, $this->controller->error_status );
		self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $output );
		self::assertSame(
			array(
				'fixture' => 'saved-fixture',
				'other'   => 'saved-other',
			),
			$store->profiles
		);
		self::assertSame( array(), $this->evidence->records );

		// 2. Cross-provider native POST checks the target provider's bound nonce action.
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$GLOBALS['ran_booster_test_nonce_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_valid']  = false;
		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'A cross-provider native public lookup nonce must be refused.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Invalid nonce.', $failure->getMessage() );
		}
		self::assertSame( array( 'ran-booster-save-public-lookup-profile|other' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame(
			array(
				'fixture' => 'saved-fixture',
				'other'   => 'saved-other',
			),
			$store->profiles
		);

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
		$store           = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles = array( 'fixture' => 'saved-fixture' );
		$dashboard       = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dispatcher                = $this->dispatcher( $dashboard, $store );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$payload                   = array(
			'action'     => 'save-public-lookup-profile',
			'provider'   => 'fixture',
			'profile_id' => '',
		);
		$_POST['ran_booster']      = $payload;

		$dispatcher->dispatch_post_requests();
		self::assertSame( array( 'fixture' => 'saved-fixture' ), $store->profiles );
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		try {
			$this->controller->manage_public_lookup_profile( $payload, false );
			self::fail( 'Direct non-POST call to manage_public_lookup_profile() must fail closed.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Invalid request method.', $failure->getMessage() );
		}
		self::assertSame( array( 'fixture' => 'saved-fixture' ), $store->profiles );
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @param list<RepositoryProvider>|null $provider_instances */
	private function dispatcher( Dashboard $dashboard, InMemoryPublicRepositoryLookupProfileStore $store, ?array $provider_instances = null ): Dispatcher {
		$providers = new ProviderRegistry( $provider_instances ?? array( $this->provider() ) );
		$plugins   = new class() extends PluginRepository { public function __construct() {} };
		$themes    = new class() extends ThemeRepository { public function __construct() {} };
		$lock      = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$lock->expects( self::never() )->method( 'release' );

		$this->evidence   = new HtmxLookupEvidenceStore();
		$this->controller = new HtmxPublicLookupTestController(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$lock,
			new CredentialUsageReader(),
			$store,
			new InMemoryCredentialExpiryObservationStore(),
			branch_check_evidence: $this->evidence
		);

		return new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$lock,
			public_lookup_profiles: $store,
			provider_profile_interaction: $this->controller
		);
	}

	private function provider( string $code = 'fixture' ): RepositoryProvider&RepositoryBrowser {
		return new class( $code ) implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly string $code ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), ucfirst( $this->code ), 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract; these inputs do not affect this controlled result.
			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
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
final class HtmxPublicLookupResponse extends \RuntimeException {

	public function __construct(
		public readonly string $provider,
		public readonly ?string $toast_message,
		public readonly ?string $error,
		public readonly int $status
	) {
		parent::__construct( 'HTMX response sent.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused HTMX termination spy.
final class HtmxPublicLookupErrorTerminated extends \RuntimeException {}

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

		// The test spy captures its fixed method arguments without output.
		throw new HtmxPublicLookupResponse( $provider, $message, $error, $status );
	}

	protected function emit_htmx_status( int $status ): void {
		$this->error_status = $status;
	}

	protected function emit_htmx_header( string $name, string $value ): void {
		$this->error_headers[ $name ] = $value;
	}

	protected function terminate_htmx_response(): never {
		throw new HtmxPublicLookupErrorTerminated( 'HTMX error response sent.' );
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
