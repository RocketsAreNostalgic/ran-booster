<?php
/**
 * Server-side validation, error isolation, and HTMX focus tests for package create and edit forms.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\AdoptionIdentity;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RuntimeException;

/** Verifies server-side package form validation rejection, error scoping, and HTMX failure signaling. */
final class PackageFormValidationTest extends TestCase {

	private const string SUBDIRECTORY_ERROR = 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.';
	private const string CREDENTIAL_ERROR   = 'This branch name resembles a credential and cannot be used. Rename the branch in the repository.';

	#[Before]
	#[After]
	public function reset_state(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			PackagePagePresenter::record_install_subdirectory_error( $type, null );
			PackagePagePresenter::record_install_lookup_result( $type, null );
			PackageAdminController::record_branch_field_result( 'create:' . $type, null );
			PackageAdminController::record_branch_field_result( 'edit:' . $type, null );
			PackageAdminController::record_form_field_errors( 'create:' . $type, array() );
			PackageAdminController::record_form_field_errors( 'edit:' . $type, array() );
		}
		unset(
			$GLOBALS['ran_booster_test_status_header'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid'],
			$_SERVER['HTTP_HX_REQUEST']
		);
		$_POST = array();
	}

	/** @return iterable<string, array{'plugin'|'theme', array<string, mixed>, array<string, string>}> */
	public static function invalid_install_cases(): iterable {
		yield 'empty plugin repository' => array(
			'plugin',
			array(
				'repository' => '',
				'branch'     => '',
			),
			array( 'repository' => 'Enter a repository in owner/repo format.' ),
		);
		yield 'whitespace plugin repository' => array(
			'plugin',
			array(
				'repository' => '   ',
				'branch'     => '',
			),
			array( 'repository' => 'Enter a repository in owner/repo format.' ),
		);
		yield 'control-character theme repository' => array(
			'theme',
			array(
				'repository' => "owner/repo\n",
				'branch'     => '',
			),
			array( 'repository' => 'Enter a repository in owner/repo format.' ),
		);
		yield 'overlength theme repository' => array(
			'theme',
			array(
				'repository' => str_repeat( 'a', 513 ),
				'branch'     => '',
			),
			array( 'repository' => 'Enter a repository in owner/repo format.' ),
		);
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield 'invalid branch and subdirectory ' . $type => array(
				$type,
				array(
					'branch'       => 'bad..branch',
					'subdirectory' => '../escape',
				),
				array(
					'branch'       => 'Enter a valid branch name.',
					'subdirectory' => self::SUBDIRECTORY_ERROR,
				),
			);
		}
	}

	/**
	 * @param 'plugin'|'theme'      $type
	 * @param array<string, mixed>  $overrides
	 * @param array<string, string> $expected_errors
	 */
	#[DataProvider( 'invalid_install_cases' )]
	public function test_invalid_install_submit_fails_before_provider_calls_and_records_field_errors(
		string $type,
		array $overrides,
		array $expected_errors
	): void {
		$request              = $this->install_request( $type, $overrides );
		$_POST['ran_booster'] = $request;

		$this->submit_invalid_request( $type, 'install-' . $type, $request );
		$errors = PackageAdminController::take_form_field_errors( 'create:' . $type );

		self::assertSame( $expected_errors, $errors );
	}

	/** @return iterable<string, array{'plugin'|'theme', array<string, mixed>, array<string, string>}> */
	public static function invalid_edit_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield 'invalid branch ' . $type => array(
				$type,
				array( 'branch' => 'invalid branch' ),
				array( 'branch' => 'Enter a valid branch name.' ),
			);
			yield 'invalid subdirectory ' . $type => array(
				$type,
				array( 'subdirectory' => '/leading/slash' ),
				array( 'subdirectory' => self::SUBDIRECTORY_ERROR ),
			);
			yield 'credential-like branch and subdirectory ' . $type => array(
				$type,
				array(
					'branch'       => 'ghp_' . str_repeat( 'a', 36 ),
					'subdirectory' => 'a//b',
				),
				array(
					'branch'       => self::CREDENTIAL_ERROR,
					'subdirectory' => self::SUBDIRECTORY_ERROR,
				),
			);
		}
	}

	/**
	 * @param 'plugin'|'theme'      $type
	 * @param array<string, mixed>  $overrides
	 * @param array<string, string> $expected_errors
	 */
	#[DataProvider( 'invalid_edit_cases' )]
	public function test_invalid_edit_submit_fails_before_provider_calls_and_isolates_install_errors(
		string $type,
		array $overrides,
		array $expected_errors
	): void {
		PackagePagePresenter::record_install_subdirectory_error( $type, 'Install-only error.' );

		$request = $this->edit_request( $type, $overrides );
		$this->submit_invalid_request( $type, 'edit-' . $type, $request );

		self::assertSame( $expected_errors, PackageAdminController::take_form_field_errors( 'edit:' . $type ) );
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		self::assertSame( 'Install-only error.', $presenter->take_install_subdirectory_error() );
	}

	/** @return iterable<string, array{'plugin'|'theme', array<string, mixed>, string}> */
	public static function valid_install_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield 'opaque locator ' . $type => array(
				$type,
				array(
					'repository' => 'repository-42',
					'branch'     => 'main',
				),
				'repository-42',
			);
			yield 'release asset ignores hidden branch ' . $type => array(
				$type,
				array(
					'source'     => PackageSource::RELEASE_ASSET->value,
					'repository' => 'owner/example',
					'branch'     => 'bad..branch',
				),
				'owner/example',
			);
		}
	}

	/**
	 * @param 'plugin'|'theme'     $type
	 * @param array<string, mixed> $overrides
	 */
	#[DataProvider( 'valid_install_cases' )]
	public function test_install_accepts_opaque_locator_and_ignores_hidden_branch_for_release_asset(
		string $type,
		array $overrides,
		string $expected_repository
	): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'install-' . $type,
				self::callback( static fn ( array $resolved ): bool => ( $resolved['repository'] ?? null ) === $expected_repository )
			)
			->willReturn( true );

		self::assertTrue( $controller->manage( $dashboard, 'install-' . $type, $this->install_request( $type, $overrides ), true ) );
		self::assertGreaterThan( 0, $calls );
		self::assertSame( array(), PackageAdminController::take_form_field_errors( 'create:' . $type ) );
	}

	/** @return iterable<string, array{'plugin'|'theme'}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	/** @param 'plugin'|'theme' $type */
	#[DataProvider( 'package_types' )]
	public function test_edit_htmx_validation_error_marks_form_and_omits_autofocus( string $type ): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$request                    = $this->edit_request( $type, array( 'branch' => 'ghp_' . str_repeat( 'a', 36 ) ) );
		$identifier                 = (string) ( $request[ 'plugin' === $type ? 'file' : 'stylesheet' ] ?? '' );
		$_POST['_wpnonce']          = wp_create_nonce( PackageAdminController::package_nonce_action( 'edit-' . $type, $identifier ) );

		$this->submit_invalid_request( $type, 'edit-' . $type, $request );
		$html = $this->render_edit_form( $type, $request );

		self::assertStringContainsString( 'data-ran-booster-package-form-validation-failed="1"', $html );
		self::assertStringContainsString( self::CREDENTIAL_ERROR, $html );
		self::assertMatchesRegularExpression( '/<input\b[^>]*id="ran-booster-repository-branch"[^>]*aria-invalid="true"(?![^>]*autofocus)/', $html );
	}

	/** @param array<string, mixed> $request */
	private function submit_invalid_request( string $type, string $action, array $request ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		self::assertFalse( $controller->manage( $dashboard, $action, $request, true ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );
	}

	private function controller( string $type, int &$provider_calls ): PackageAdminController {
		$package  = $this->stored_package( $type );
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( RepositoryLookupRequest $request ) use ( &$provider_calls ): RepositoryDescriptor {
				++$provider_calls;
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example-repo', '42', false, 'main', $request->credential_id );
			}
		);
		$provider->method( 'prepare_archive' )->willReturnCallback(
			function () use ( &$provider_calls ): PreparedArchive {
				++$provider_calls;
				$archive = $this->createStub( PreparedArchive::class );
				$archive->method( 'get_url' )->willReturn( 'https://example.test/archive.zip' );
				$archive->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );
				return $archive;
			}
		);
		$providers = new ProviderRegistry( array( $provider ) );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( string $file ): Plugin => $package instanceof Plugin && $file === $package->get_identifier()
				? $package
				: throw new RuntimeException( 'Not found.' )
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static fn ( string $stylesheet ): Theme => $package instanceof Theme && $stylesheet === $package->get_identifier()
				? $package
				: throw new RuntimeException( 'Not found.' )
		);

		return new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		);
	}

	private function stored_package( string $type ): Plugin|Theme {
		if ( 'plugin' === $type ) {
			$package = Plugin::from_wp_array(
				'example/example.php',
				array(
					'Name'    => 'Example Plugin',
					'Version' => '1.0.0',
				)
			);
		} else {
			$package = new class( 'example-theme' ) extends Theme {
				public function __construct( string $stylesheet = '' ) {
					$this->stylesheet = $stylesheet;
					$this->name       = 'Example Theme';
					$this->version    = '1.0.0';
				}
			};
		}

		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$package->set_subdirectory( null );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_adoption_token( AdoptionIdentity::create( 'gh', '42' ) );

		return $package;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function install_request( string $type, array $overrides = array() ): array {
		return array_merge(
			array(
				'action'            => 'install-' . $type,
				'provider'          => 'gh',
				'repository'        => 'owner/example',
				'branch'            => 'main',
				'subdirectory'      => '',
				'deployment_policy' => 'manual',
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function edit_request( string $type, array $overrides = array() ): array {
		$package = $this->stored_package( $type );

		return array_merge(
			array(
				'action'                                   => 'edit-' . $type,
				'plugin' === $type ? 'file' : 'stylesheet' => (string) $package->get_identifier(),
				'provider'                                 => 'gh',
				'repository'                               => 'owner/example',
				'provider_repository_id'                   => '42',
				'provider_repository_identity_source'      => 'stored',
				'branch'                                   => 'main',
				'subdirectory'                             => '',
				'credential_id'                            => '',
				'deployment_policy'                        => DeploymentPolicy::MANUAL->value,
			),
			PackagePagePresenter::expected_package_fields( $package ),
			$overrides
		);
	}

	/** @param array<string, mixed>|null $submitted_package */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included view reads $submitted_package as a local template binding.
	private function render_edit_form( string $type, ?array $submitted_package = null ): string {
		$package                   = $this->stored_package( $type );
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                  => 'gh',
					'label'                 => 'GitHub',
					'owner_label'           => 'Owner',
					'repository_url_base'   => 'https://github.com/',
					'credentials_url'       => 'admin.php?page=ran-booster&tab=gh&view=credentials',
					'default_credential_id' => '',
					'public_lookup'         => null,
					'credential_profiles'   => array(),
				) + array_fill_keys( array( 'available', 'browse', 'list_branches', 'deploy', 'webhooks' ), true )
					+ array_fill_keys( array( 'credentialed_public_browse', 'provider_default_public_lookup_profile' ), false ),
			),
		);
		$package_source            = array(
			'choices'           => array(),
			'advanced_sections' => array(),
			'deployed_commit'   => 'abcdef1',
		);
		$package_working_copy      = false;
		$package_confirm_action    = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}
}
