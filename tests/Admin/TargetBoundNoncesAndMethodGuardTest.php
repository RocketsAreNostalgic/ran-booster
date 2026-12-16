<?php
/**
 * Target-bound nonce rejection and HTTP method guard tests for Issue #1300.
 *
 * Covers credential/webhook cross-operation, cross-provider, and cross-profile-ID
 * nonce rejection, package cross-target/cross-operation nonce rejection, view
 * nonce binding, and explicit POST enforcement on run-troubleshooting.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NonceField;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\AdoptionIdentity;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Theme;
use RAN\WordPress\WordPressUpdaterLock;

final class TargetBoundNoncesAndMethodGuardTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST                     = array();
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_test_capability_checks']           = array();
		$GLOBALS['ran_booster_test_nonce_checks']                = array();
		$GLOBALS['ran_booster_test_capabilities']                = array();
		$GLOBALS['ran_booster_test_nonce_valid']                 = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_SERVER['HTTP_HX_REQUEST'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	/** @return array<string, array{array<string, mixed>, string, string}> */
	public static function credential_nonce_replay_cases(): array {
		return array(
			'create access nonce replayed on replace access' => array(
				array(
					'action'   => 'save-access-profile',
					'provider' => 'gh',
					'id'       => 'cred_a',
				),
				ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh' ),
				'ran-booster-access-profile-error',
			),
			'replace access nonce replayed on create access' => array(
				array(
					'action'   => 'save-access-profile',
					'provider' => 'gh',
					'id'       => '',
				),
				ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh', 'cred_a' ),
				'ran-booster-access-profile-error',
			),
			'replace access nonce replayed on other profile id' => array(
				array(
					'action'   => 'save-access-profile',
					'provider' => 'gh',
					'id'       => 'cred_b',
				),
				ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh', 'cred_a' ),
				'ran-booster-access-profile-error',
			),
			'replace access nonce replayed on other provider' => array(
				array(
					'action'   => 'save-access-profile',
					'provider' => 'bb',
					'id'       => 'cred_a',
				),
				ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh', 'cred_a' ),
				'ran-booster-access-profile-error',
			),
			'delete access nonce replayed on other profile id' => array(
				array(
					'action'    => 'delete-access-profile',
					'provider'  => 'gh',
					'id'        => 'cred_b',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_a' ),
				'ran-booster-delete-access-profile-error',
			),
			'delete access nonce replayed on other provider' => array(
				array(
					'action'    => 'delete-access-profile',
					'provider'  => 'bb',
					'id'        => 'cred_a',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_a' ),
				'ran-booster-delete-access-profile-error',
			),
			'replace access nonce replayed on delete access' => array(
				array(
					'action'    => 'delete-access-profile',
					'provider'  => 'gh',
					'id'        => 'cred_a',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh', 'cred_a' ),
				'ran-booster-delete-access-profile-error',
			),
			'swap access nonce replayed on other profile id' => array(
				array(
					'action'    => 'swap-access-profile',
					'provider'  => 'gh',
					'id'        => 'cred_b',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'swap-access-profile', 'gh', 'cred_a' ),
				'ran-booster-swap-access-profile-error',
			),
			'delete access nonce replayed on swap access' => array(
				array(
					'action'    => 'swap-access-profile',
					'provider'  => 'gh',
					'id'        => 'cred_a',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_a' ),
				'ran-booster-swap-access-profile-error',
			),
			'validate access nonce replayed on other profile id' => array(
				array(
					'action'   => 'validate-access-profile',
					'provider' => 'gh',
					'id'       => 'cred_b',
				),
				ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'gh', 'cred_a' ),
				'ran-booster-credential-validation-error-cred_b',
			),
			'validate access nonce replayed on other provider' => array(
				array(
					'action'   => 'validate-access-profile',
					'provider' => 'bb',
					'id'       => 'cred_a',
				),
				ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'gh', 'cred_a' ),
				'ran-booster-credential-validation-error-cred_a',
			),
			'validate access nonce replayed on delete access' => array(
				array(
					'action'    => 'delete-access-profile',
					'provider'  => 'gh',
					'id'        => 'cred_a',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'validate-access-profile', 'gh', 'cred_a' ),
				'ran-booster-delete-access-profile-error',
			),
			'create webhook nonce replayed on replace webhook' => array(
				array(
					'action'   => 'save-webhook-profile',
					'provider' => 'gh',
					'id'       => 'hook_a',
				),
				ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh' ),
				'ran-booster-webhook-profile-error',
			),
			'replace webhook nonce replayed on other profile id' => array(
				array(
					'action'   => 'save-webhook-profile',
					'provider' => 'gh',
					'id'       => 'hook_b',
				),
				ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh', 'hook_a' ),
				'ran-booster-webhook-profile-error',
			),
			'replace webhook nonce replayed on other provider' => array(
				array(
					'action'   => 'save-webhook-profile',
					'provider' => 'bb',
					'id'       => 'hook_a',
				),
				ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh', 'hook_a' ),
				'ran-booster-webhook-profile-error',
			),
			'delete webhook nonce replayed on other profile id' => array(
				array(
					'action'    => 'delete-webhook-profile',
					'provider'  => 'gh',
					'id'        => 'hook_b',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'delete-webhook-profile', 'gh', 'hook_a' ),
				'ran-booster-delete-webhook-profile-error',
			),
			'create access nonce replayed on create webhook' => array(
				array(
					'action'   => 'save-webhook-profile',
					'provider' => 'gh',
					'id'       => '',
				),
				ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh' ),
				'ran-booster-webhook-profile-error',
			),
			'pipe-injected provider cannot collide with target' => array(
				array(
					'action'    => 'delete-access-profile',
					'provider'  => 'gh|cred_a',
					'id'        => '',
					'confirmed' => '1',
				),
				ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_a' ),
				'ran-booster-delete-access-profile-error',
			),
			'legacy shared save-secrets nonce is always rejected' => array(
				array(
					'action'   => 'save-access-profile',
					'provider' => 'gh',
				),
				'ran-booster-save-secrets',
				'ran-booster-access-profile-error',
			),
		);
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'credential_nonce_replay_cases' )]
	public function test_credential_and_webhook_nonces_reject_cross_operation_provider_and_profile_replays(
		array $request,
		string $minted_for_action,
		string $expected_region
	): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'save_credential' );
		$secrets->expects( self::never() )->method( 'delete_credential' );
		$secrets->expects( self::never() )->method( 'save_webhook' );
		$secrets->expects( self::never() )->method( 'delete_webhook' );
		$secrets->expects( self::never() )->method( 'credential_profiles' );
		$secrets->expects( self::never() )->method( 'webhook_profiles' );

		$dashboard  = $this->createMock( Dashboard::class );
		$controller = new class(
			$dashboard,
			new ProviderRegistry(),
			$secrets,
			new ManagedPackageWebhookAuthorityResolver(
				$this->createStub( PluginRepository::class ),
				$this->createStub( ThemeRepository::class )
			),
			$this->createStub( WordPressUpdaterLock::class ),
			new \RAN\Storage\CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		) extends ProviderProfileAdminController {
			public ?string $expired_region = null;
			public ?string $expired_error  = null;

			protected function respond_to_htmx_error( int $status, string $message, ?string $error_region_id = null, ?string $error_field = null, ?string $feedback_key = null ): never {
				unset( $status, $error_field, $feedback_key );
				$this->expired_region = $error_region_id;
				$this->expired_error  = $message;
				throw new \RuntimeException( 'HTMX_NONCE_REJECTED' );
			}

			protected function respond_to_htmx_credential_validation_expired( string $credential_id, string $error ): never {
				$this->expired_region = 'ran-booster-credential-validation-error-' . $credential_id;
				$this->expired_error  = $error;
				throw new \RuntimeException( 'HTMX_NONCE_REJECTED' );
			}
		};

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( $minted_for_action );
		$_POST['ran_booster']       = $request;

		$dispatcher = $this->dispatcher( $dashboard, provider_profile_controller: $controller );
		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'A replayed credential/webhook nonce must be rejected before accessing secrets.' );
		} catch ( \RuntimeException $rejected ) {
			self::assertSame( 'HTMX_NONCE_REJECTED', $rejected->getMessage() );
		}

		self::assertSame( $expected_region, $controller->expired_region );
		self::assertSame( 'Your session expired. Reload the page and try again.', $controller->expired_error );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @return array<string, array{string, string, string, string, string}> */
	public static function package_nonce_replay_cases(): array {
		return array(
			'edit-plugin Package A nonce rejected for Package B' => array(
				'edit-plugin',
				'file',
				'plugin-a/plugin-a.php',
				'plugin-b/plugin-b.php',
				PackageAdminController::package_nonce_action( 'edit-plugin', 'plugin-a/plugin-a.php' ),
			),
			'edit-theme Theme A nonce rejected for Theme B' => array(
				'edit-theme',
				'stylesheet',
				'theme-a',
				'theme-b',
				PackageAdminController::package_nonce_action( 'edit-theme', 'theme-a' ),
			),
			'update-plugin Package A nonce rejected for Package B' => array(
				'update-plugin',
				'file',
				'plugin-a/plugin-a.php',
				'plugin-b/plugin-b.php',
				PackageAdminController::package_nonce_action( 'update-plugin', 'plugin-a/plugin-a.php' ),
			),
			'update-theme Theme A nonce rejected for Theme B' => array(
				'update-theme',
				'stylesheet',
				'theme-a',
				'theme-b',
				PackageAdminController::package_nonce_action( 'update-theme', 'theme-a' ),
			),
			'unlink-plugin Package A nonce rejected for Package B' => array(
				'unlink-plugin',
				'file',
				'plugin-a/plugin-a.php',
				'plugin-b/plugin-b.php',
				PackageAdminController::package_nonce_action( 'unlink-plugin', 'plugin-a/plugin-a.php' ),
			),
			'unlink-theme Theme A nonce rejected for Theme B' => array(
				'unlink-theme',
				'stylesheet',
				'theme-a',
				'theme-b',
				PackageAdminController::package_nonce_action( 'unlink-theme', 'theme-a' ),
			),
			'unlink-delete-plugin Package A nonce rejected for Package B' => array(
				'unlink-delete-plugin',
				'file',
				'plugin-a/plugin-a.php',
				'plugin-b/plugin-b.php',
				PackageAdminController::package_nonce_action( 'unlink-delete-plugin', 'plugin-a/plugin-a.php' ),
			),
			'unlink-delete-theme Theme A nonce rejected for Theme B' => array(
				'unlink-delete-theme',
				'stylesheet',
				'theme-a',
				'theme-b',
				PackageAdminController::package_nonce_action( 'unlink-delete-theme', 'theme-a' ),
			),
			'edit-plugin nonce rejected for update-plugin on same package' => array(
				'update-plugin',
				'file',
				'plugin-a/plugin-a.php',
				'plugin-a/plugin-a.php',
				PackageAdminController::package_nonce_action( 'edit-plugin', 'plugin-a/plugin-a.php' ),
			),
			'legacy unbound edit-plugin nonce rejected' => array(
				'edit-plugin',
				'file',
				'plugin-a/plugin-a.php',
				'plugin-a/plugin-a.php',
				'edit-plugin',
			),
		);
	}

	#[DataProvider( 'package_nonce_replay_cases' )]
	public function test_package_nonces_reject_cross_package_and_cross_operation_replays(
		string $action,
		string $identifier_field,
		string $original_target,
		string $submitted_target,
		string $minted_for_action
	): void {
		unset( $original_target );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( $minted_for_action );
		$_POST['ran_booster']       = array(
			'action'          => $action,
			$identifier_field => $submitted_target,
		);

		$captured = null;
		try {
			NonceField::with_htmx_expired_responder(
				static function ( string $message, ?string $region ) use ( &$captured ): never {
					$captured = array( $message, $region );
					throw new \RuntimeException( 'PACKAGE_NONCE_REJECTED' );
				},
				fn () => $this->dispatcher( $dashboard )->dispatch_post_requests()
			);
			self::fail( 'A replayed package nonce must be rejected before executing the package operation.' );
		} catch ( \RuntimeException $rejected ) {
			self::assertSame( 'PACKAGE_NONCE_REJECTED', $rejected->getMessage() );
		}

		self::assertSame(
			array( 'Your session expired. Reload the page and try again.', 'ran-booster-package-mutation-error' ),
			$captured
		);
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_reinstall_after_save_rejects_reinstall_nonce_minted_for_different_package(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$_SERVER['HTTP_HX_REQUEST']            = 'true';
		$_POST['_wpnonce']                     = wp_create_nonce( PackageAdminController::package_nonce_action( 'edit-plugin', 'plugin-b/plugin-b.php' ) );
		$_POST['_ran_booster_reinstall_nonce'] = wp_create_nonce( PackageAdminController::package_nonce_action( 'update-plugin', 'plugin-a/plugin-a.php' ) );
		$_POST['ran_booster']                  = array(
			'action'               => 'edit-plugin',
			'file'                 => 'plugin-b/plugin-b.php',
			'reinstall_after_save' => '1',
		);

		$captured = null;
		try {
			NonceField::with_htmx_expired_responder(
				static function ( string $message, ?string $region ) use ( &$captured ): never {
					$captured = array( $message, $region );
					throw new \RuntimeException( 'REINSTALL_NONCE_REJECTED' );
				},
				fn () => $this->dispatcher( $dashboard )->dispatch_post_requests()
			);
			self::fail( 'A reinstall nonce minted for Package A must be rejected when saving and reinstalling Package B.' );
		} catch ( \RuntimeException $rejected ) {
			self::assertSame( 'REINSTALL_NONCE_REJECTED', $rejected->getMessage() );
		}

		self::assertSame(
			array( 'Your session expired. Reload the page and try again.', 'ran-booster-package-mutation-error' ),
			$captured
		);
		self::assertSame(
			array( PackageAdminController::package_nonce_action( 'edit-plugin', 'plugin-b/plugin-b.php' ) ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
	}

	/** @return array<string, array{string, string, string, string, bool}> */
	public static function slashed_package_identifier_cases(): array {
		return array(
			'edit-plugin slashed apostrophe'               => array( 'edit-plugin', 'file', "my-plugin/it\\'s-plugin.php", "my-plugin/it's-plugin.php", false ),
			'edit-plugin slashed apostrophe with reinstall' => array( 'edit-plugin', 'file', "my-plugin/it\\'s-plugin.php", "my-plugin/it's-plugin.php", true ),
			'edit-plugin whitespace and slashed apostrophe' => array( 'edit-plugin', 'file', "  my-plugin/it\\'s-plugin.php  ", "my-plugin/it's-plugin.php", false ),
			'edit-theme slashed apostrophe'                => array( 'edit-theme', 'stylesheet', "my-theme\\'s", "my-theme's", false ),
			'edit-theme slashed apostrophe with reinstall' => array( 'edit-theme', 'stylesheet', "my-theme\\'s", "my-theme's", true ),
			'update-plugin slashed apostrophe'             => array( 'update-plugin', 'file', "my-plugin/it\\'s-plugin.php", "my-plugin/it's-plugin.php", false ),
			'update-theme slashed apostrophe'              => array( 'update-theme', 'stylesheet', "my-theme\\'s", "my-theme's", false ),
			'unlink-plugin slashed apostrophe'             => array( 'unlink-plugin', 'file', "my-plugin/it\\'s-plugin.php", "my-plugin/it's-plugin.php", false ),
			'unlink-theme slashed apostrophe'              => array( 'unlink-theme', 'stylesheet', "my-theme\\'s", "my-theme's", false ),
			'unlink-delete-plugin slashed apostrophe'      => array( 'unlink-delete-plugin', 'file', "my-plugin/it\\'s-plugin.php", "my-plugin/it's-plugin.php", false ),
			'unlink-delete-theme slashed apostrophe'       => array( 'unlink-delete-theme', 'stylesheet', "my-theme\\'s", "my-theme's", false ),
		);
	}

	#[DataProvider( 'slashed_package_identifier_cases' )]
	public function test_slashed_package_identifier_is_parsed_once_across_nonce_lookup_and_mutation(
		string $action,
		string $identifier_field,
		string $slashed_identifier,
		string $canonical_identifier,
		bool $reinstall
	): void {
		$is_plugin = 'file' === $identifier_field;
		$is_edit   = str_starts_with( $action, 'edit-' );
		$package   = $is_plugin
			? Plugin::from_wp_array(
				$canonical_identifier,
				array(
					'Name'        => "It's Plugin",
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => 'its-plugin',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => "It's Plugin",
					'AuthorName'  => '',
				)
			)
			: new class( $canonical_identifier ) extends Theme {
				public function __construct( string $stylesheet = '' ) {
					$this->stylesheet = $stylesheet;
					$this->name       = "It's Theme";
					$this->version    = '1.0.0';
				}
			};
		$package->set_repository( new ManagedRepository( 'gh', 'acme/repo', 'repo-1', 'main', false, null ) );
		$adoption_token = AdoptionIdentity::create( 'gh', 'repo-1' );
		$package->set_adoption_token( $adoption_token );
		$source_revision = (string) $package->get_source_revision();

		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: 2 )
		);
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static fn ( RepositoryLookupRequest $lookup ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$lookup->locator,
				'repo',
				'repo-1',
				false,
				'main',
				$lookup->credential_id
			)
		);
		$provider->method( 'prepare_archive' )->willReturn(
			new ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) )
		);
		$providers = new ProviderRegistry( array( $provider ) );

		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		if ( $is_edit && $is_plugin ) {
			$plugins->expects( self::once() )
				->method( 'booster_plugin_from_file' )
				->with( $canonical_identifier )
				->willReturn( $package );
			$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
		} elseif ( $is_edit ) {
			$themes->expects( self::once() )
				->method( 'booster_theme_from_stylesheet' )
				->with( $canonical_identifier )
				->willReturn( $package );
			$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		} else {
			$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
			$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
		}

		$captured_action  = null;
		$captured_request = null;
		$dashboard        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->willReturnCallback(
				static function ( string $dispatched_action, array $dispatched_request ) use ( &$captured_action, &$captured_request ): bool {
					$captured_action  = $dispatched_action;
					$captured_request = $dispatched_request;
					return false;
				}
			);

		$request = array(
			'action'          => $action,
			$identifier_field => $slashed_identifier,
		);
		if ( $is_edit ) {
			$request += array(
				'provider'                 => 'gh',
				'repository'               => 'acme/repo',
				'branch'                   => 'main',
				'provider_repository_id'   => 'repo-1',
				'deployment_policy'        => 'manual',
				'expected_adoption_token'  => $adoption_token,
				'expected_source_revision' => $source_revision,
			);
			if ( $reinstall ) {
				$request['reinstall_after_save'] = '1';
			}
		} elseif ( str_starts_with( $action, 'update-' ) ) {
			$request['repository'] = 'acme/repo';
		} else {
			$request += array(
				'confirm_package_removal'  => '1',
				'expected_adoption_token'  => $adoption_token,
				'expected_source_revision' => $source_revision,
			);
		}

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( PackageAdminController::package_nonce_action( $action, $canonical_identifier ) );
		if ( $reinstall ) {
			$_POST['_ran_booster_reinstall_nonce'] = wp_create_nonce(
				PackageAdminController::package_nonce_action( str_replace( 'edit-', 'update-', $action ), $canonical_identifier )
			);
		}
		$_POST['ran_booster'] = $request;

		$controller = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		);
		$dispatcher = new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$controller,
			$this->createStub( WordPressUpdaterLock::class )
		);

		$dispatcher->dispatch_post_requests();

		$expected_nonces = array( PackageAdminController::package_nonce_action( $action, $canonical_identifier ) );
		if ( $reinstall ) {
			$expected_nonces[] = PackageAdminController::package_nonce_action(
				str_replace( 'edit-', 'update-', $action ),
				$canonical_identifier
			);
		}
		self::assertSame( $expected_nonces, $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame( $action, $captured_action );
		self::assertIsArray( $captured_request );
		self::assertSame( $canonical_identifier, $captured_request[ $identifier_field ] );

		$operation = PackageOperation::from_input( $action, $captured_request );
		self::assertSame( $canonical_identifier, $operation->identifier );
		if ( $reinstall ) {
			$reinstall_operation = PackageOperation::update_from_saved_package( $operation, $package );
			self::assertSame( $canonical_identifier, $reinstall_operation->identifier );
		}
	}

	public function test_slashed_package_identifier_rejects_mismatched_or_slashed_nonce_before_lookup_or_mutation(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$providers  = new ProviderRegistry();
		$controller = new PackageAdminController( plugins: $plugins, themes: $themes, providers: $providers );
		$dispatcher = new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$controller,
			$this->createStub( WordPressUpdaterLock::class )
		);

		$cases = array(
			// Nonce minted against the still-slashed string must not verify the canonical target.
			array( 'edit-plugin', 'file', "my-plugin/it\\'s-plugin.php", PackageAdminController::package_nonce_action( 'edit-plugin', "my-plugin/it\\'s-plugin.php" ) ),
			// Nonce minted for another package must not verify the slashed apostrophe target.
			array( 'unlink-plugin', 'file', "my-plugin/it\\'s-plugin.php", PackageAdminController::package_nonce_action( 'unlink-plugin', 'other/other.php' ) ),
			array( 'edit-theme', 'stylesheet', "my-theme\\'s", PackageAdminController::package_nonce_action( 'edit-theme', "my-theme\\'s" ) ),
		);

		foreach ( $cases as [$action, $field, $submitted, $minted_for] ) {
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$_POST['_wpnonce']                        = wp_create_nonce( $minted_for );
			$_POST['ran_booster']                     = array(
				'action' => $action,
				$field   => $submitted,
			);

			$captured = null;
			try {
				NonceField::with_htmx_expired_responder(
					static function ( string $message, ?string $region ) use ( &$captured ): never {
						$captured = array( $message, $region );
						throw new \RuntimeException( 'SLASHED_NONCE_REJECTED' );
					},
					static fn () => $dispatcher->dispatch_post_requests()
				);
				self::fail( 'A mismatched nonce for a slashed package identifier must fail cleanly.' );
			} catch ( \RuntimeException $rejected ) {
				self::assertSame( 'SLASHED_NONCE_REJECTED', $rejected->getMessage() );
			}

			self::assertSame(
				array( 'Your session expired. Reload the page and try again.', 'ran-booster-package-mutation-error' ),
				$captured
			);
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
	}

	public function test_run_troubleshooting_refuses_get_and_missing_method_and_accepts_post(): void {
		$request = array(
			'action'   => 'run-troubleshooting',
			'provider' => 'gh',
		);

		foreach ( array( 'GET', null ) as $method ) {
			$GLOBALS['ran_booster_test_capability_checks'] = array();
			$GLOBALS['ran_booster_test_nonce_checks']      = array();
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
			$_POST['_wpnonce']    = wp_create_nonce( 'ran-booster-run-troubleshooting' );
			$_POST['ran_booster'] = $request;

			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'post_run_troubleshooting' );

			$this->dispatcher( $dashboard )->dispatch_post_requests();

			self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['_wpnonce']         = wp_create_nonce( 'ran-booster-run-troubleshooting' );
		$_POST['ran_booster']      = $request;
		$dashboard                 = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_run_troubleshooting' )
			->with(
				array(
					'provider'      => 'gh',
					'credential_id' => null,
					'repository'    => null,
				)
			);

		$this->dispatcher( $dashboard )->dispatch_post_requests();

		self::assertSame( array( 'ran-booster-run-troubleshooting' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_manual_setup_and_repository_detail_render_profile_bound_webhook_nonces(): void {
		$manual_setup = array(
			'provider_code'         => 'gh',
			'provider_label'        => 'GitHub',
			'repository'            => 'acme/plugin',
			'webhooks_url'          => 'https://github.com/acme/plugin/settings/hooks',
			'payload_url'           => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			'event'                 => 'Push events',
			'profiles'              => array(),
			'selected_profile_id'   => '',
			'repository_profile'    => array(
				'id'     => 'hook_repo_1',
				'label'  => 'Repo secret',
				'target' => 'acme/plugin',
			),
			'can_save_secret'       => true,
			'save_disabled_reason'  => '',
			'storage_setup_on_save' => false,
			'interaction_values'    => '{}',
			'field_prefix'          => 'ran-booster-manual-webhook',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$replace_html = (string) ob_get_clean();

		$expected_replace_action = ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh', 'hook_repo_1' );
		self::assertStringContainsString( 'name="_wpnonce" value="' . $expected_replace_action . '"', $replace_html );
		self::assertStringContainsString( 'data-profile-nonce="' . wp_create_nonce( $expected_replace_action ) . '"', $replace_html );
		self::assertStringNotContainsString( 'ran-booster-save-secrets', $replace_html );

		$manual_setup['repository_profile'] = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$create_html = (string) ob_get_clean();

		$expected_create_action = ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh' );
		self::assertStringContainsString( 'name="_wpnonce" value="' . $expected_create_action . '"', $create_html );
		self::assertStringContainsString( 'data-profile-nonce="' . wp_create_nonce( $expected_create_action ) . '"', $create_html );

		// RepositoryDetailRenderer derives the exact profile-bound webhook nonce from edit_url's tab when not explicitly supplied.
		ob_start();
		RepositoryDetailRenderer::render_active_webhook_secret(
			array(
				'id'          => 'hook_repo_1',
				'label'       => 'Repo secret',
				'scope'       => 'repository',
				'scope_label' => 'Repository',
				'target'      => 'acme/plugin',
				'can_edit'    => true,
				'edit_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-1&edit_webhook_secret=hook_repo_1#ran-booster-webhook-editor',
			),
			false
		);
		$secret_row_html = (string) ob_get_clean();

		self::assertStringContainsString(
			'data-nonce="' . wp_create_nonce( $expected_replace_action ) . '"',
			$secret_row_html
		);
	}

	public function test_package_danger_zone_and_provider_modals_render_target_bound_nonces(): void {
		$package_view     = \RAN\Admin\PackagePagePresenter::plugin();
		$package          = \RAN\Plugin::from_wp_array(
			'plugin-a/plugin-a.php',
			array(
				'Name'        => 'Plugin A',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => 'plugin-a',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Plugin A',
				'AuthorName'  => '',
			)
		);
		$identifier_value = 'plugin-a/plugin-a.php';
		$package_readopt  = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
		$danger_a = (string) ob_get_clean();

		$identifier_value = 'plugin-b/plugin-b.php';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
		$danger_b = (string) ob_get_clean();

		$unlink_a        = PackageAdminController::package_nonce_action( 'unlink-plugin', 'plugin-a/plugin-a.php' );
		$unlink_delete_a = PackageAdminController::package_nonce_action( 'unlink-delete-plugin', 'plugin-a/plugin-a.php' );
		$unlink_b        = PackageAdminController::package_nonce_action( 'unlink-plugin', 'plugin-b/plugin-b.php' );
		$unlink_delete_b = PackageAdminController::package_nonce_action( 'unlink-delete-plugin', 'plugin-b/plugin-b.php' );

		self::assertStringContainsString( 'name="_wpnonce" value="' . $unlink_a . '"', $danger_a );
		self::assertStringContainsString( 'name="_wpnonce" value="' . $unlink_delete_a . '"', $danger_a );
		self::assertStringNotContainsString( 'value="' . $unlink_b . '"', $danger_a );
		self::assertStringContainsString( 'name="_wpnonce" value="' . $unlink_b . '"', $danger_b );
		self::assertStringContainsString( 'name="_wpnonce" value="' . $unlink_delete_b . '"', $danger_b );

		$provider                = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'owner_label'      => 'Organization or user',
			'capabilities'     => array(
				'webhook_lifecycle' => true,
			),
			'credential_kinds' => array(
				array(
					'code'               => 'pat',
					'label'              => 'Personal access token',
					'description'        => 'GitHub personal access token.',
					'secret_label'       => 'Access token',
					'secret_placeholder' => 'ghp_…',
					'provider_max'       => 0,
					'fields'             => array(
						array(
							'key'         => 'token',
							'name'        => 'token',
							'label'       => 'Access token',
							'type'        => 'password',
							'placeholder' => 'ghp_…',
							'required'    => true,
						),
					),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'description'        => 'Repository scope',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
				),
			),
		);
		$credential_form         = array(
			'open'           => false,
			'id'             => '',
			'label'          => '',
			'kind'           => 'pat',
			'expires_on'     => '',
			'provider_max'   => '',
			'self_destruct'  => false,
			'require_secret' => false,
			'field_errors'   => array(),
			'values'         => array(),
		);
		$has_credential_settings = true;
		$has_webhook_settings    = true;
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh';
		$webhook_profiles        = array(
			array(
				'id'       => 'hook_edit_1',
				'label'    => 'Hook 1',
				'scope'    => 'repository',
				'target'   => 'acme/plugin',
				'source'   => 'file',
				'editable' => true,
			),
		);
		$pending_webhook_failure = array(
			'id'           => 'hook_edit_1',
			'label'        => 'Hook 1',
			'scope'        => 'repository',
			'target'       => 'acme/plugin',
			'error'        => 'Webhook secret must not be blank.',
			'field_errors' => array(),
		);
		$file_mods_disabled      = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$modals_html = (string) ob_get_clean();

		self::assertStringContainsString(
			'name="_wpnonce" value="' . ProviderProfileAdminController::nonce_action( 'save-access-profile', 'gh' ) . '"',
			$modals_html
		);
		self::assertStringContainsString(
			'name="_wpnonce" value="' . ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh', 'hook_edit_1' ) . '"',
			$modals_html
		);
		self::assertStringNotContainsString( 'ran-booster-save-secrets', $modals_html );
	}

	private function dispatcher(
		Dashboard $dashboard,
		?ProviderProfileAdminController $provider_profile_controller = null
	): Dispatcher {
		$providers = new ProviderRegistry();
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );

		return new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class ),
			provider_profile_interaction: $provider_profile_controller
		);
	}
}
