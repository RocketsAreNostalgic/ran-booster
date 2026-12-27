<?php
/**
 * Regression tests for package recovery redirect query encoding and round-trip form preselection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/DevelopmentEnvironmentDetectorWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/CredentialUsageDatabase.php';
require_once dirname( __DIR__ ) . '/Support/InMemoryPublicRepositoryLookupProfileStore.php';
require_once dirname( __DIR__ ) . '/Support/InMemoryCredentialExpiryObservationStore.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\PackageConnectionEligibility;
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

	private const ADOPTION_TOKEN = 'gh:repo-42:11111111-1111-4111-8111-111111111111';

	#[Before]
	public function set_up_recovery_globals(): void {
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

	#[After]
	public function tear_down_recovery_globals(): void {
		$_GET  = array();
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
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
		$cases = array(
			'percent-20' => array( 'my-plugin/m%20ain.php', 'my-plugin/m ain.php' ),
			'entity amp' => array( 'my-plugin/a&amp;b.php', 'my-plugin/a' ),
			'bad utf8'   => array( "my-plugin/bad\x80.php", 'my-plugin/bad.php' ),
		);
		foreach ( $cases as $label => [$raw, $corrupted] ) {
			$parsed = $this->parse_sanitized_redirect_query( add_query_arg( array( 'relink' => $raw ), 'https://example.test/wp-admin/admin.php' ) );
			self::assertSame( $corrupted, $parsed['relink'] ?? null, $label );
		}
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
		$controller = $this->recovery_controller( $type, $identifier, $valid_utf8 );
		$dashboard  = $this->routing_dashboard();

		$redirect = $controller->manage(
			$dashboard,
			'recover-' . $type,
			array(
				'identifier'              => $identifier,
				'adoption_token'          => self::ADOPTION_TOKEN,
				'digest'                  => 'row',
				'installed_digest'        => 'files',
				'confirm_package_removal' => '1',
			),
			true
		);

		$query = $this->assert_redirect_query( $redirect, $type, $identifier, 's-create', 'unlink', true );

		// Follow the redirect into the create route and render the form template.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $query;

		$result = 'plugin' === $type ? $dashboard->get_plugins_create() : $dashboard->get_themes_create();
		self::assertIsArray( $result );
		self::assertSame( 'packages/create', $result['view'] );
		self::assertIsArray( $result['data'] );
		self::assertArrayNotHasKey( 'recovery_identifier', $result['data'] );
		if ( ! $valid_utf8 || ! PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
			// Only an identifier Connect supports is preselected; the rest open a plain install form.
			self::assertArrayNotHasKey( 'connect_identifier', $result['data'] );
			return;
		}
		// The recovery link is an ordinary Connect link (#1424): the form preselects the exact package.
		self::assertSame( $identifier, $result['data']['connect_identifier'] ?? null );

		$data                    = $result['data'];
		$data['connect_choices'] = array(
			'choices' => array(
				array_fill_keys( array( 'reason', 'provider', 'repository', 'suggest_provider', 'suggest_repository', 'working_copy' ), '' ) + array(
					'identifier' => $identifier,
					'name'       => 'Recovered',
					'eligible'   => true,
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
		foreach ( $valid_utf8 ? array( true, false ) : array( false ) as $folder_absent ) {
			$redirect = $this->recovery_controller( $type, $identifier, $valid_utf8, $folder_absent )->manage(
				$this->routing_dashboard(),
				'recover-' . $type,
				array(
					'recovery_mode'           => 'unregistered',
					'identifier'              => $identifier,
					'adoption_token'          => self::ADOPTION_TOKEN,
					'digest'                  => 'row',
					'confirm_package_removal' => '1',
				),
				true
			);

			$this->assert_redirect_query( $redirect, $type, $identifier, 's', $folder_absent ? 'unlink-absent' : 'unlink-on-disk', false );
		}
	}

	/** @return array<string, mixed> */
	private function assert_redirect_query( mixed $redirect, string $type, string $identifier, string $page_suffix, string $expected_result, bool $expect_connect ): array {
		self::assertIsString( $redirect );
		$encoded = rawurlencode( $identifier );
		$double  = rawurlencode( $encoded );
		self::assertStringContainsString( 'ran_booster_package=' . $encoded, $redirect );
		self::assertStringNotContainsString( 'ran_booster_package=' . $double, $redirect, 'Identifier must not be double-encoded.' );
		if ( $expect_connect ) {
			self::assertStringContainsString( 'connect=' . $encoded, $redirect );
			self::assertStringNotContainsString( 'connect=' . $double, $redirect, 'Identifier must not be double-encoded.' );
		}

		$query = $this->parse_sanitized_redirect_query( $redirect );
		self::assertSame( 'ran-booster-' . $type . $page_suffix, $query['page'] ?? null );
		self::assertSame( $expected_result, $query['ran_booster_result'] ?? null );
		self::assertSame( $identifier, $query['ran_booster_package'] ?? null );
		if ( $expect_connect ) {
			self::assertSame( $identifier, $query['connect'] ?? null );
		} else {
			self::assertArrayNotHasKey( 'connect', $query );
		}

		return $query;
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

	private function recovery_controller( string $type, string $identifier, bool $invoke_guard, ?bool $unregistered_folder_absent = null ): PackageAdminController {
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$repository = 'plugin' === $type ? $plugins : $themes;
		$repository->expects( self::once() )
			->method( 'recover_unlink' )
			->with( $identifier, self::ADOPTION_TOKEN, 'row', self::isCallable() )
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
			if ( null === $unregistered_folder_absent ) {
				$gateway->expects( self::once() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'files' );
			} else {
				$gateway->method( 'installed_targets' )->willReturn( array() );
				$gateway->expects( self::once() )->method( 'deletion_postcondition' )->with( $type, $identifier, true )->willReturn( static fn (): bool => $unregistered_folder_absent );
			}
			$gateway->expects( self::once() )->method( 'invalidate_native_target' )->with( $type, $identifier );
		}

		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'fixture-lock' );
		$lock->method( 'current_token' )->willReturn( 'fixture-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'fixture-lock' )->willReturn( true );

		$attempts = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );

		return new PackageAdminController( removals: new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock ) );
	}

	private function routing_dashboard(): RoutingDashboard {
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$provider  = new ExternalFixtureProvider( 'gh' );
		$providers = new ProviderRegistry( array( $provider ) );
		$policies  = new ProviderSecretPolicyCatalog();
		$policies->register( $provider->get_metadata()->code, $provider->get_credential_policy(), null );
		$secrets = new SecretsFile( null, array(), $policies );

		return new RoutingDashboard(
			$this->createStub( Database::class ),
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
		);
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
