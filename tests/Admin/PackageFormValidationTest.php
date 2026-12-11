<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderFailureWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;

final class PackageFormValidationTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$this->reset_state();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->reset_state();
		parent::tearDown();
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
		self::assertMatchesRegularExpression( '/<button\b[^>]*name="ran_booster\[lookup\]"[^>]*\bformnovalidate\b/', $html );
		self::assertMatchesRegularExpression( '/<button\b[^>]*name="ran_booster\[branch_lookup\]"[^>]*\bformnovalidate\b/', $html );
		self::assertMatchesRegularExpression( '/<button\b[^>]*name="ran_booster\[branch_list\]"[^>]*\bformnovalidate\b/', $html );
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
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$request              = array(
			'action'            => 'install-' . $type,
			'provider'          => 'gh',
			'repository'        => $repository,
			'branch'            => '',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);
		$_POST['ran_booster'] = $request;

		$result = $controller->manage( $dashboard, 'install-' . $type, $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );

		$html = $this->render_create_form( $type );

		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="ran-booster-repository-name"[^>]*aria-describedby="ran-booster-repository-name-error ran-booster-repository-name-help"[^>]*aria-invalid="true"[^>]*autofocus/',
			$html
		);
		self::assertStringContainsString(
			'id="ran-booster-repository-name-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="repository">',
			$html
		);
		self::assertStringContainsString( 'Enter a repository in owner/repo format.', $html );
		self::assertLessThan(
			(int) strpos( $html, 'id="ran-booster-repository-name-help"' ),
			(int) strpos( $html, 'id="ran-booster-repository-name-error"' )
		);
		self::assertStringNotContainsString( 'ran-booster-package-error-summary', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_install_invalid_branch_and_subdirectory_submit_routes_to_validity_indicators_and_summary( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$request              = array(
			'action'            => 'install-' . $type,
			'provider'          => 'gh',
			'repository'        => 'owner/example',
			'branch'            => 'bad..branch',
			'subdirectory'      => '../escape',
			'deployment_policy' => 'manual',
		);
		$_POST['ran_booster'] = $request;

		$result = $controller->manage( $dashboard, 'install-' . $type, $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );

		$html = $this->render_create_form( $type );

		self::assertStringContainsString( 'open data-ran-booster-force-open', $html );
		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="ran-booster-repository-branch"[^>]*aria-describedby="ran-booster-repository-branch-error ran-booster-repository-branch-help"[^>]*aria-invalid="true"[^>]*autofocus/',
			$html
		);
		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="ran-booster-repository-subdirectory"[^>]*aria-describedby="ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help"[^>]*aria-invalid="true"(?![^>]*autofocus)/',
			$html
		);
		self::assertStringContainsString(
			'<p id="ran-booster-repository-branch-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="branch">' . NoticeIcon::validity_error_markup() . '<span>Enter a valid branch name.</span></p>',
			$html
		);
		self::assertStringContainsString(
			'<p id="ran-booster-repository-subdirectory-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="subdirectory">' . NoticeIcon::validity_error_markup() . '<span>Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.</span></p>',
			$html
		);
		self::assertLessThan(
			(int) strpos( $html, 'id="ran-booster-repository-branch-help"' ),
			(int) strpos( $html, 'id="ran-booster-repository-branch-error"' )
		);
		self::assertLessThan(
			(int) strpos( $html, 'id="ran-booster-repository-subdirectory-help"' ),
			(int) strpos( $html, 'id="ran-booster-repository-subdirectory-error"' )
		);
		self::assertStringContainsString( 'id="ran-booster-package-error-summary"', $html );
		self::assertStringContainsString( 'href="#ran-booster-repository-branch"', $html );
		self::assertStringContainsString( 'href="#ran-booster-repository-subdirectory"', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_invalid_branch_routes_to_branch_validity_indicator_and_opens_disclosure( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$request = $this->edit_request( $type, array( 'branch' => 'invalid branch' ) );
		$result  = $controller->manage( $dashboard, 'edit-' . $type, $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );

		$html = $this->render_edit_form( $type, $request );

		self::assertStringContainsString( 'open data-ran-booster-force-open', $html );
		self::assertStringContainsString( 'data-ran-booster-package-form-validation-failed="1"', $html );
		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="ran-booster-repository-branch"[^>]*aria-describedby="ran-booster-repository-branch-error ran-booster-repository-branch-help"[^>]*aria-invalid="true"[^>]*autofocus/',
			$html
		);
		self::assertStringContainsString(
			'<p id="ran-booster-repository-branch-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="branch">' . NoticeIcon::validity_error_markup() . '<span>Enter a valid branch name.</span></p>',
			$html
		);
		self::assertLessThan(
			(int) strpos( $html, 'id="ran-booster-repository-branch-help"' ),
			(int) strpos( $html, 'id="ran-booster-repository-branch-error"' )
		);
		self::assertStringNotContainsString( 'ran-booster-repository-subdirectory-error', $html );
		self::assertStringNotContainsString( 'ran-booster-package-error-summary', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_invalid_subdirectory_routes_to_subdirectory_validity_indicator_without_consuming_install_error( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		PackagePagePresenter::record_install_subdirectory_error( $type, 'Install-only error.' );

		$request = $this->edit_request( $type, array( 'subdirectory' => '/leading/slash' ) );
		$result  = $controller->manage( $dashboard, 'edit-' . $type, $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );

		$html = $this->render_edit_form( $type, $request );

		self::assertStringContainsString( 'open data-ran-booster-force-open', $html );
		self::assertStringContainsString( 'data-ran-booster-package-form-validation-failed="1"', $html );
		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="ran-booster-repository-subdirectory"[^>]*aria-describedby="ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help"[^>]*aria-invalid="true"[^>]*autofocus/',
			$html
		);
		self::assertStringContainsString(
			'<p id="ran-booster-repository-subdirectory-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="subdirectory">' . NoticeIcon::validity_error_markup() . '<span>Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.</span></p>',
			$html
		);
		self::assertLessThan(
			(int) strpos( $html, 'id="ran-booster-repository-subdirectory-help"' ),
			(int) strpos( $html, 'id="ran-booster-repository-subdirectory-error"' )
		);

		// Install-scoped subdirectory error remains intact and isolated from edit mode.
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		self::assertSame( 'Install-only error.', $presenter->take_install_subdirectory_error() );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_invalid_branch_and_subdirectory_renders_summary_and_focuses_first_invalid_field( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$request = $this->edit_request(
			$type,
			array(
				'branch'       => 'ghp_' . str_repeat( 'a', 36 ),
				'subdirectory' => 'a//b',
			)
		);
		$result  = $controller->manage( $dashboard, 'edit-' . $type, $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );

		$html = $this->render_edit_form( $type, $request );

		self::assertStringContainsString( 'id="ran-booster-package-error-summary"', $html );
		self::assertStringContainsString( 'href="#ran-booster-repository-branch"', $html );
		self::assertStringContainsString( 'href="#ran-booster-repository-subdirectory"', $html );
		self::assertStringContainsString( 'This branch name resembles a credential and cannot be used. Rename the branch in the repository.', $html );
		self::assertMatchesRegularExpression( '/<input\b[^>]*id="ran-booster-repository-branch"[^>]*aria-invalid="true"[^>]*autofocus/', $html );
		self::assertMatchesRegularExpression( '/<input\b[^>]*id="ran-booster-repository-subdirectory"[^>]*aria-invalid="true"(?![^>]*autofocus)/', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_install_allows_provider_neutral_opaque_repository_locator( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'install-' . $type,
				self::callback(
					static fn ( array $resolved ): bool => 'repository-42' === ( $resolved['repository'] ?? null )
				)
			)
			->willReturn( true );

		$request = array(
			'action'            => 'install-' . $type,
			'provider'          => 'gh',
			'repository'        => 'repository-42',
			'branch'            => 'main',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);

		$result = $controller->manage( $dashboard, 'install-' . $type, $request, true );

		self::assertTrue( $result );
		self::assertGreaterThan( 0, $calls );
		self::assertSame( array(), PackageAdminController::take_form_field_errors( 'create:' . $type ) );
	}

	#[DataProvider( 'package_types' )]
	public function test_install_with_release_asset_source_ignores_hidden_invalid_branch( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->willReturn( true );

		$request = array(
			'action'            => 'install-' . $type,
			'source'            => PackageSource::RELEASE_ASSET->value,
			'provider'          => 'gh',
			'repository'        => 'owner/example',
			'branch'            => 'bad..branch',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);

		$result = $controller->manage( $dashboard, 'install-' . $type, $request, true );

		self::assertTrue( $result );
		self::assertGreaterThan( 0, $calls );
		self::assertSame( array(), PackageAdminController::take_form_field_errors( 'create:' . $type ) );
	}

	#[DataProvider( 'package_types' )]
	public function test_edit_htmx_validation_error_marks_form_and_omits_autofocus( string $type ): void {
		$calls      = 0;
		$controller = $this->controller( $type, $calls );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'edit-' . $type );
		$request                    = $this->edit_request(
			$type,
			array( 'branch' => 'ghp_' . str_repeat( 'a', 36 ) )
		);
		$result                     = $controller->manage( $dashboard, 'edit-' . $type, $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame( 0, $calls );

		$html = $this->render_edit_form( $type, $request );

		self::assertStringContainsString( 'data-ran-booster-package-form-validation-failed="1"', $html );
		self::assertStringContainsString( 'open data-ran-booster-force-open', $html );
		self::assertMatchesRegularExpression(
			'/<input\b[^>]*id="ran-booster-repository-branch"[^>]*aria-invalid="true"(?![^>]*autofocus)/',
			$html
		);
		self::assertStringContainsString(
			'This branch name resembles a credential and cannot be used. Rename the branch in the repository.',
			$html
		);
	}

	private function controller( string $type, int &$provider_calls ): PackageAdminController {
		$package   = $this->stored_package( $type );
		$provider  = new class( $provider_calls ) implements RepositoryProvider {
			public function __construct( private int &$calls ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return new class() implements ProviderDiagnostics {
					/** @return list<ProviderDiagnosticResult> */
					public function diagnose( ProviderDiagnosticRequest $request ): array {
						unset( $request );
						return array();
					}
				};
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				++$this->calls;
				return new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					$request->locator,
					'example-repo',
					'42',
					false,
					'main',
					$request->credential_id
				);
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				++$this->calls;
				return new class() implements PreparedArchive {
					public function get_url(): string {
						return 'https://example.test/archive.zip';
					}

					public function get_resolved_ref(): string {
						return str_repeat( 'a', 40 );
					}

					public function verify_current_head(): void {
					}

					public function cleanup(): void {
					}
				};
			}
		};
		$providers = new ProviderRegistry( array( $provider ) );

		$plugins = new class( $package instanceof Plugin ? $package : null ) extends PluginRepository {
			public function __construct( private ?Plugin $stored ) {
			}

			public function booster_plugin_from_file( $file ): Plugin {
				if ( $this->stored instanceof Plugin && $file === $this->stored->get_identifier() ) {
					return $this->stored;
				}
				throw new \RuntimeException( 'Not found.' );
			}
		};
		$themes  = new class( $package instanceof Theme ? $package : null ) extends ThemeRepository {
			public function __construct( private ?Theme $stored ) {
			}

			public function booster_theme_from_stylesheet( $stylesheet ): Theme {
				if ( $this->stored instanceof Theme && $stylesheet === $this->stored->get_identifier() ) {
					return $this->stored;
				}
				throw new \RuntimeException( 'Not found.' );
			}
		};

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
					'Name'        => 'Example Plugin',
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Title'       => 'Example Plugin',
					'AuthorName'  => '',
					'Network'     => false,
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
