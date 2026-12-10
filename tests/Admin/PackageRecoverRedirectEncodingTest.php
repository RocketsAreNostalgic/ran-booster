<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/DevelopmentEnvironmentDetectorWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/FeedbackWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/DocumentationHookWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderFailureWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Logging/LoggingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/CredentialUsageDatabase.php';
require_once dirname( __DIR__ ) . '/Support/InMemoryPublicRepositoryLookupProfileStore.php';
require_once dirname( __DIR__ ) . '/Support/InMemoryCredentialExpiryObservationStore.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;

final class PackageRecoverRedirectEncodingTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
		$GLOBALS['ran_booster_package_view_multisite']           = false;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_test_capability_checks']           = array();
		$GLOBALS['ran_booster_test_nonce_checks']                = array();
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'install_themes'  => true,
			'update_plugins'  => true,
			'update_themes'   => true,
		);
		$GLOBALS['ran_booster_test_nonce_valid']                 = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		unset(
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	public function test_query_builder_and_redirect_sanitizer_reproduce_wordpress_unencoded_corruption(): void {
		// Control check: verify our add_query_arg() + wp_sanitize_redirect() harness actually corrupts
		// unencoded values the same way WordPress does, so the regression tests below cannot pass vacuously.
		$unencoded_percent = $this->parse_sanitized_redirect_query(
			add_query_arg( array( 'relink' => 'my-plugin/m%20ain.php' ), 'https://example.test/wp-admin/admin.php' )
		);
		self::assertSame( 'my-plugin/m ain.php', $unencoded_percent['relink'] ?? null );

		$unencoded_amp = $this->parse_sanitized_redirect_query(
			add_query_arg( array( 'relink' => 'my-plugin/a&amp;b.php' ), 'https://example.test/wp-admin/admin.php' )
		);
		self::assertSame( 'my-plugin/a', $unencoded_amp['relink'] ?? null );

		$unencoded_bad_byte = $this->parse_sanitized_redirect_query(
			add_query_arg( array( 'relink' => "my-plugin/bad\x80.php" ), 'https://example.test/wp-admin/admin.php' )
		);
		self::assertSame( 'my-plugin/bad.php', $unencoded_bad_byte['relink'] ?? null );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function recovery_identifiers(): array {
		return array(
			'plugin literal percent-20'   => array( 'plugin', 'my-plugin/m%20ain.php', true ),
			'plugin raw ampersand'        => array( 'plugin', 'my-plugin/a&b.php', true ),
			'plugin html entity filename' => array( 'plugin', 'my-plugin/a&amp;b.php', true ),
			'plugin plus and hash'        => array( 'plugin', 'my-plugin/a+b#c.php', true ),
			'plugin malformed utf8 byte'  => array( 'plugin', "my-plugin/bad\x80.php", false ),
			'theme percent and ampersand' => array( 'theme', 'my-theme%20a&b', true ),
			'theme malformed utf8 byte'   => array( 'theme', "bad-theme\x80", false ),
		);
	}

	#[DataProvider( 'recovery_identifiers' )]
	public function test_registered_recovery_redirect_preserves_identifier_into_create_form( string $type, string $identifier, bool $valid_utf8 ): void {
		$controller = $this->controller_for_registered_recovery( $type, $identifier, $valid_utf8 );
		$dashboard  = $this->routing_dashboard();

		$redirect = $controller->manage(
			$dashboard,
			'recover-' . $type,
			array(
				'identifier'              => $identifier,
				'adoption_token'          => 'gh:repo-42:11111111-1111-4111-8111-111111111111',
				'digest'                  => 'row',
				'installed_digest'        => 'files',
				'confirm_package_removal' => '1',
			),
			true
		);

		self::assertIsString( $redirect );
		self::assertStringContainsString( 'connect=' . rawurlencode( $identifier ), $redirect );
		self::assertStringContainsString( 'ran_booster_package=' . rawurlencode( $identifier ), $redirect );
		self::assertStringNotContainsString( 'connect=' . rawurlencode( rawurlencode( $identifier ) ), $redirect, 'Identifier must not be double-encoded.' );

		$query = $this->parse_sanitized_redirect_query( $redirect );
		self::assertSame( 'ran-booster-' . $type . 's-create', $query['page'] ?? null );
		self::assertSame( 'unlink', $query['ran_booster_result'] ?? null );
		self::assertSame( $identifier, $query['connect'] ?? null );
		self::assertSame( $identifier, $query['ran_booster_package'] ?? null );

		// Follow the redirect into the create route and render the form template.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $query;

		$result = 'plugin' === $type ? $dashboard->get_plugins_create() : $dashboard->get_themes_create();
		self::assertIsArray( $result );
		self::assertSame( 'packages/create', $result['view'] );
		self::assertIsArray( $result['data'] );
		self::assertArrayNotHasKey( 'recovery_identifier', $result['data'] );
		if ( ! $valid_utf8 || ! \RAN\Admin\PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
			// Only an identifier Connect supports is preselected; the rest open a plain install form.
			self::assertArrayNotHasKey( 'connect_identifier', $result['data'] );
			return;
		}
		// The recovery link is an ordinary Connect link (#1424): the form preselects the exact package.
		self::assertSame( $identifier, $result['data']['connect_identifier'] ?? null );

		$data                    = $result['data'];
		$data['connect_choices'] = array(
			'choices' => array(
				array(
					'identifier'         => $identifier,
					'name'               => 'Recovered',
					'eligible'           => true,
					'reason'             => '',
					'provider'           => '',
					'repository'         => '',
					'suggest_provider'   => '',
					'suggest_repository' => '',
					'working_copy'       => '',
				),
			),
			'managed' => array(),
		);
		$html                    = $this->render_create_view( $type, $data );
		$expected_html           = htmlspecialchars( $identifier, ENT_QUOTES, 'UTF-8', true );
		self::assertStringContainsString( '<option value="' . $expected_html . '"', $html );
		self::assertMatchesRegularExpression( '/<option value="' . preg_quote( $expected_html, '/' ) . '"[^>]* selected="selected">Recovered<\/option>/', $html );
		self::assertSame( $identifier, html_entity_decode( $expected_html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		self::assertStringNotContainsString( 'name="ran_booster[exact_identifier]"', $html );
	}

	#[DataProvider( 'recovery_identifiers' )]
	public function test_unregistered_recovery_redirect_preserves_identifier_without_truncation_or_stripping( string $type, string $identifier, bool $valid_utf8 ): void {
		$folder_states = $valid_utf8 ? array( true, false ) : array( false );

		foreach ( $folder_states as $folder_absent ) {
			$controller = $this->controller_for_unregistered_recovery( $type, $identifier, $folder_absent, $valid_utf8 );
			$dashboard  = $this->routing_dashboard();

			$redirect = $controller->manage(
				$dashboard,
				'recover-' . $type,
				array(
					'recovery_mode'           => 'unregistered',
					'identifier'              => $identifier,
					'adoption_token'          => 'gh:repo-42:11111111-1111-4111-8111-111111111111',
					'digest'                  => 'row',
					'confirm_package_removal' => '1',
				),
				true
			);

			self::assertIsString( $redirect );
			self::assertStringContainsString( 'ran_booster_package=' . rawurlencode( $identifier ), $redirect );
			self::assertStringNotContainsString( 'ran_booster_package=' . rawurlencode( rawurlencode( $identifier ) ), $redirect, 'Identifier must not be double-encoded.' );

			$query = $this->parse_sanitized_redirect_query( $redirect );
			self::assertSame( 'ran-booster-' . $type . 's', $query['page'] ?? null );
			self::assertSame( $folder_absent ? 'unlink-absent' : 'unlink-on-disk', $query['ran_booster_result'] ?? null );
			self::assertSame( $identifier, $query['ran_booster_package'] ?? null );
			self::assertArrayNotHasKey( 'connect', $query );
		}
	}

	/**
	 * Applies WordPress's wp_sanitize_redirect() rules before parsing the query string,
	 * matching the Location header path browsers follow back to PHP's $_GET.
	 *
	 * @return array<string, mixed>
	 */
	private function parse_sanitized_redirect_query( string $location ): array {
		$sanitized = str_replace( ' ', '%20', $location );
		$utf8      = '/((?:[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|[\xEE-\xEF][\x80-\xBF]{2}|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}){1,40})/';
		$sanitized = (string) preg_replace_callback(
			$utf8,
			static fn ( array $matches ): string => rawurlencode( (string) $matches[0] ),
			$sanitized
		);
		$sanitized = (string) preg_replace( '|[^a-z0-9-~+_.?#=&;,/:%!*\[\]()@]|i', '', $sanitized );
		$sanitized = (string) preg_replace( '/\0+/', '', $sanitized );
		$sanitized = str_ireplace( array( '%0d', '%0a' ), '', $sanitized );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Local redirect URL fixture.
		$raw_query = (string) parse_url( $sanitized, PHP_URL_QUERY );
		$parsed    = array();
		parse_str( $raw_query, $parsed );

		/** @var array<string, mixed> $parsed */
		return $parsed;
	}

	private function controller_for_registered_recovery( string $type, string $identifier, bool $invoke_guard ): PackageAdminController {
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$repository = 'plugin' === $type ? $plugins : $themes;
		$repository->expects( self::once() )
			->method( 'recover_unlink' )
			->with( $identifier, 'gh:repo-42:11111111-1111-4111-8111-111111111111', 'row', self::isCallable() )
			->willReturnCallback(
				static function ( string $target, string $token, string $digest, callable $guard ) use ( $invoke_guard ): PackageMutationResult {
					unset( $target, $token, $digest );
					if ( $invoke_guard ) {
						$guard();
					}
					return PackageMutationResult::changed( PackageStorageOperation::DELETE );
				}
			);

		$gateway = $this->createMock( PackageRemovalGateway::class );
		if ( $invoke_guard ) {
			$gateway->expects( self::once() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'files' );
			$gateway->expects( self::once() )->method( 'invalidate_native_target' )->with( $type, $identifier );
		}

		return $this->controller_with_service( $plugins, $themes, $gateway );
	}

	private function controller_for_unregistered_recovery( string $type, string $identifier, bool $folder_absent, bool $invoke_guard ): PackageAdminController {
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$repository = 'plugin' === $type ? $plugins : $themes;
		$repository->expects( self::once() )
			->method( 'recover_unlink' )
			->with( $identifier, 'gh:repo-42:11111111-1111-4111-8111-111111111111', 'row', self::isCallable() )
			->willReturnCallback(
				static function ( string $target, string $token, string $digest, callable $guard ) use ( $invoke_guard ): PackageMutationResult {
					unset( $target, $token, $digest );
					if ( $invoke_guard ) {
						$guard();
					}
					return PackageMutationResult::changed( PackageStorageOperation::DELETE );
				}
			);

		$gateway = $this->createMock( PackageRemovalGateway::class );
		if ( $invoke_guard ) {
			$gateway->method( 'installed_targets' )->willReturn( array() );
			$gateway->expects( self::once() )
				->method( 'deletion_postcondition' )
				->with( $type, $identifier, true )
				->willReturn( static fn (): bool => $folder_absent );
			$gateway->expects( self::once() )->method( 'invalidate_native_target' )->with( $type, $identifier );
		}

		return $this->controller_with_service( $plugins, $themes, $gateway );
	}

	private function controller_with_service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		PackageRemovalGateway $gateway
	): PackageAdminController {
		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'try_acquire_without_reclaim' )->willReturn( 'fixture-lock' );
		$lock->method( 'current_token' )->willReturn( 'fixture-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'fixture-lock' )->willReturn( true );

		$attempts = new DeploymentAttemptRepository(
			new AttemptRepositoryDatabase(),
			'wp_ran_booster_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);

		return new PackageAdminController(
			removals: new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock )
		);
	}

	private function routing_dashboard(): Dashboard {
		$database  = new class() extends Database {
			public function require_ready(): void {
			}
		};
		$plugins   = new class() extends PluginRepository {
			public function __construct() {
			}

			/** @return array{} */
			public function all_booster_plugins(): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture retains production signature.
			public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
				return array();
			}
		};
		$themes    = new class() extends ThemeRepository {
			public function __construct() {
			}

			/** @return array{} */
			public function all_booster_themes(): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture retains production signature.
			public function all_deployment_themes( ?\RAN\PackageSource $source = null ): array {
				return array();
			}
		};
		$provider  = new ExternalFixtureProvider( 'gh' );
		$providers = new ProviderRegistry( array( $provider ) );
		$policies  = new ProviderSecretPolicyCatalog();
		$policies->register( $provider->get_metadata()->code, $provider->get_credential_policy(), null );
		$secrets = new SecretsFile( null, array(), $policies );

		return new class(
			$database,
			$plugins,
			new Booster(),
			$themes,
			new ProviderSettingsPresenter(
				$providers,
				$secrets,
				new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore(),
				null,
				$plugins,
				$themes
			),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			new AdminTabRegistry( $providers ),
			new ProviderDocumentationPresenter( $providers )
		) extends Dashboard {
			/**
			 * @param string               $view
			 * @param array<string, mixed> $data
			 * @return array{view: string, data: array<string, mixed>}
			 */
			protected function render( $view, $data = array() ) {
				return array(
					'view' => $view,
					'data' => $data,
				);
			}
		};
	}

	/** @param array<string, mixed> $data */
	private function render_create_view( string $type, array $data ): string {
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package_provider_settings = is_array( $data['package_provider_settings'] ?? null ) ? $data['package_provider_settings'] : array();
		$explicit_provider         = (bool) ( $data['explicit_provider'] ?? false );
		$open_repository_picker    = (bool) ( $data['open_repository_picker'] ?? false );
		$connect_choices           = is_array( $data['connect_choices'] ?? null ) ? $data['connect_choices'] : null;
		$connect_identifier        = is_string( $data['connect_identifier'] ?? null ) ? $data['connect_identifier'] : '';
		$connect_repository        = is_string( $data['connect_repository'] ?? null ) ? $data['connect_repository'] : '';

		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
