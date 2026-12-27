<?php
/**
 * Server-side validation, accessibility indicator, and HTMX focus tests for package create and edit forms.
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
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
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
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Theme;

final class PackageFormValidationTest extends TestCase {
	use AssertsMarkupStrings;

	private const string SUBDIRECTORY_ERROR = 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.';
	private const string CREDENTIAL_ERROR   = 'This branch name resembles a credential and cannot be used. Rename the branch in the repository.';

	#[Before]
	public function set_up_form_validation_state(): void {
		$this->reset_state();
	}

	#[After]
	public function tear_down_form_validation_state(): void {
		$this->reset_state();
	}

	private function reset_state(): void {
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

	/** @return array<string, array{'plugin'|'theme'}> */
	public static function package_types(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'theme'  => array( 'theme' ),
		);
	}

	#[DataProvider( 'package_types' )]
	public function test_create_form_marks_repository_required_and_uses_novalidate_with_formnovalidate_on_lookup_controls( string $type ): void {
		$html  = $this->render_create_form( $type );
		$label = 'plugin' === $type ? 'Plugin repository (required)' : 'Theme repository (required)';

		self::assertMatchesRegularExpression( '/<form\b[^>]*id="ran-booster-package-create-form"[^>]*\bnovalidate\b/', $html );
		self::assertStringContainsString( '<label for="ran-booster-repository-name">' . $label . '</label>', $html );
		self::assertMatchesRegularExpression( '/<input\b[^>]*id="ran-booster-repository-name"[^>]*\brequired\b/', $html );
		foreach ( array( 'lookup', 'branch_lookup', 'branch_list' ) as $control ) {
			self::assertMatchesRegularExpression( '/<button\b[^>]*name="ran_booster\[' . $control . '\]"[^>]*\bformnovalidate\b/', $html, $control );
		}
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_form_keeps_readonly_repository_label_without_required_marker( string $type ): void {
		$html  = $this->render_edit_form( $type );
		$label = 'plugin' === $type ? 'Plugin repository' : 'Theme repository';

		self::assertStringContainsString( '<label for="ran-booster-repository-name">' . $label . '</label>', $html );
		self::assertStringNotContainsString( $label . ' (required)', $html );
	}

	/** @return array<string, array{'plugin'|'theme', string}> */
	public static function invalid_install_repository_cases(): array {
		return array(
			'empty plugin repository'            => array( 'plugin', '' ),
			'whitespace plugin repository'       => array( 'plugin', '   ' ),
			'control-character theme repository' => array( 'theme', "owner/repo\n" ),
			'overlength theme repository'        => array( 'theme', str_repeat( 'a', 513 ) ),
		);
	}

	#[DataProvider( 'invalid_install_repository_cases' )]
	public function test_install_invalid_repository_submit_routes_to_repository_validity_indicator( string $type, string $repository ): void {
		$request              = $this->install_request(
			$type,
			array(
				'repository' => $repository,
				'branch'     => '',
			)
		);
		$_POST['ran_booster'] = $request;

		$this->submit_invalid_request( $type, 'install-' . $type, $request );
		$html = $this->render_create_form( $type );

		$this->assert_invalid_input( $html, 'ran-booster-repository-name', true );
		self::assert_contains_all(
			$html,
			array(
				'id="ran-booster-repository-name-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="repository">',
				'Enter a repository in owner/repo format.',
			)
		);
		$this->assert_error_precedes_help( $html, 'ran-booster-repository-name' );
		self::assertStringNotContainsString( 'ran-booster-package-error-summary', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_install_invalid_branch_and_subdirectory_submit_routes_to_validity_indicators_and_summary( string $type ): void {
		$request              = $this->install_request(
			$type,
			array(
				'branch'       => 'bad..branch',
				'subdirectory' => '../escape',
			)
		);
		$_POST['ran_booster'] = $request;

		$this->submit_invalid_request( $type, 'install-' . $type, $request );
		$html = $this->render_create_form( $type );

		self::assert_contains_all(
			$html,
			array(
				'open data-ran-booster-force-open',
				'id="ran-booster-package-error-summary"',
				'href="#ran-booster-repository-branch"',
				'href="#ran-booster-repository-subdirectory"',
			)
		);
		$this->assert_invalid_field_paragraph( $html, 'ran-booster-repository-branch', 'branch', 'Enter a valid branch name.', true );
		$this->assert_invalid_field_paragraph( $html, 'ran-booster-repository-subdirectory', 'subdirectory', self::SUBDIRECTORY_ERROR, false );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_invalid_branch_routes_to_branch_validity_indicator_and_opens_disclosure( string $type ): void {
		$request = $this->edit_request( $type, array( 'branch' => 'invalid branch' ) );
		$this->submit_invalid_request( $type, 'edit-' . $type, $request );

		$html = $this->render_edit_form( $type, $request );

		self::assert_contains_all( $html, array( 'open data-ran-booster-force-open', 'data-ran-booster-package-form-validation-failed="1"' ) );
		$this->assert_invalid_field_paragraph( $html, 'ran-booster-repository-branch', 'branch', 'Enter a valid branch name.', true );
		self::assert_omits_all( $html, array( 'ran-booster-repository-subdirectory-error', 'ran-booster-package-error-summary' ) );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_invalid_subdirectory_routes_to_subdirectory_validity_indicator_without_consuming_install_error( string $type ): void {
		PackagePagePresenter::record_install_subdirectory_error( $type, 'Install-only error.' );

		$request = $this->edit_request( $type, array( 'subdirectory' => '/leading/slash' ) );
		$this->submit_invalid_request( $type, 'edit-' . $type, $request );

		$html = $this->render_edit_form( $type, $request );

		self::assert_contains_all( $html, array( 'open data-ran-booster-force-open', 'data-ran-booster-package-form-validation-failed="1"' ) );
		$this->assert_invalid_field_paragraph( $html, 'ran-booster-repository-subdirectory', 'subdirectory', self::SUBDIRECTORY_ERROR, true );

		// Install-scoped subdirectory error remains intact and isolated from edit mode.
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		self::assertSame( 'Install-only error.', $presenter->take_install_subdirectory_error() );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_invalid_branch_and_subdirectory_renders_summary_and_focuses_first_invalid_field( string $type ): void {
		$request = $this->edit_request(
			$type,
			array(
				'branch'       => 'ghp_' . str_repeat( 'a', 36 ),
				'subdirectory' => 'a//b',
			)
		);
		$this->submit_invalid_request( $type, 'edit-' . $type, $request );

		$html = $this->render_edit_form( $type, $request );

		self::assert_contains_all(
			$html,
			array(
				'id="ran-booster-package-error-summary"',
				'href="#ran-booster-repository-branch"',
				'href="#ran-booster-repository-subdirectory"',
				self::CREDENTIAL_ERROR,
			)
		);
		self::assertMatchesRegularExpression( '/<input\b[^>]*id="ran-booster-repository-branch"[^>]*aria-invalid="true"[^>]*autofocus/', $html );
		self::assertMatchesRegularExpression( '/<input\b[^>]*id="ran-booster-repository-subdirectory"[^>]*aria-invalid="true"(?![^>]*autofocus)/', $html );
	}

	/** @return array<string, array{'plugin'|'theme', array<string, mixed>, string}> */
	public static function valid_install_cases(): array {
		$cases = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$cases[ 'opaque locator ' . $type ]        = array(
				$type,
				array(
					'repository' => 'repository-42',
					'branch'     => 'main',
				),
				'repository-42',
			);
			$cases[ 'release asset ignores ' . $type ] = array(
				$type,
				array(
					'source'     => PackageSource::RELEASE_ASSET->value,
					'repository' => 'owner/example',
					'branch'     => 'bad..branch',
				),
				'owner/example',
			);
		}

		return $cases;
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'valid_install_cases' )]
	public function test_install_accepts_opaque_locator_and_ignores_hidden_branch_for_release_asset( string $type, array $overrides, string $expected_repository ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'install-' . $type,
				self::callback(
					static fn ( array $resolved ): bool => ( $resolved['repository'] ?? null ) === $expected_repository
				)
			)
			->willReturn( true );

		$result = $controller->manage( $dashboard, 'install-' . $type, $this->install_request( $type, $overrides ), true );

		self::assertTrue( $result );
		self::assertGreaterThan( 0, $calls );
		self::assertSame( array(), PackageAdminController::take_form_field_errors( 'create:' . $type ) );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_htmx_validation_error_marks_form_and_omits_autofocus( string $type ): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$request                    = $this->edit_request( $type, array( 'branch' => 'ghp_' . str_repeat( 'a', 36 ) ) );
		$identifier                 = (string) ( $request[ 'plugin' === $type ? 'file' : 'stylesheet' ] ?? '' );
		$_POST['_wpnonce']          = wp_create_nonce( PackageAdminController::package_nonce_action( 'edit-' . $type, $identifier ) );

		$this->submit_invalid_request( $type, 'edit-' . $type, $request );
		$html = $this->render_edit_form( $type, $request );

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-package-form-validation-failed="1"',
				'open data-ran-booster-force-open',
				self::CREDENTIAL_ERROR,
			)
		);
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

	private function assert_invalid_input( string $html, string $input_id, bool $autofocus ): void {
		$focus = $autofocus ? '[^>]*autofocus' : '(?![^>]*autofocus)';
		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="' . preg_quote( $input_id, '/' ) . '"[^>]*aria-describedby="' . preg_quote( $input_id, '/' ) . '-error ' . preg_quote( $input_id, '/' ) . '-help"[^>]*aria-invalid="true"' . $focus . '/',
			$html
		);
	}

	private function assert_error_precedes_help( string $html, string $input_id ): void {
		$error_pos = strpos( $html, 'id="' . $input_id . '-error"' );
		$help_pos  = strpos( $html, 'id="' . $input_id . '-help"' );
		self::assertIsInt( $error_pos, $input_id . ' error element missing.' );
		self::assertIsInt( $help_pos, $input_id . ' help element missing.' );
		self::assertLessThan( $help_pos, $error_pos );
	}

	private function assert_invalid_field_paragraph( string $html, string $input_id, string $field, string $message, bool $autofocus ): void {
		$this->assert_invalid_input( $html, $input_id, $autofocus );
		self::assertStringContainsString(
			'<p id="' . $input_id . '-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="' . $field . '">' . NoticeIcon::validity_error_markup() . '<span>' . $message . '</span></p>',
			$html
		);
		$this->assert_error_precedes_help( $html, $input_id );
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
				: throw new \RuntimeException( 'Not found.' )
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static fn ( string $stylesheet ): Theme => $package instanceof Theme && $stylesheet === $package->get_identifier()
				? $package
				: throw new \RuntimeException( 'Not found.' )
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
		$package->set_adoption_token( \RAN\AdoptionIdentity::create( 'gh', '42' ) );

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

	/** @return array<string, mixed> */
	private function provider_settings(): array {
		return array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'admin.php?page=ran-booster&tab=gh&view=credentials',
					'available'                  => true,
					'browse'                     => true,
					'list_branches'              => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
	}

	private function render_create_form( string $type ): string {
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$package_provider_settings = $this->provider_settings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		return (string) ob_get_clean();
	}

	/** @param array<string, mixed>|null $submitted_package */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included view reads $submitted_package as a local template binding.
	private function render_edit_form( string $type, ?array $submitted_package = null ): string {
		$package                   = $this->stored_package( $type );
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package_provider_settings = $this->provider_settings();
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
