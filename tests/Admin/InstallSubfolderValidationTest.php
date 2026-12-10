<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderFailureWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalService;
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
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionClassConstant;
use ZipArchive;

final class InstallSubfolderValidationTest extends TestCase {

	/** @var list<string> */
	private array $temp_files = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		PackagePagePresenter::record_install_subdirectory_error( 'plugin', null );
		PackagePagePresenter::record_install_subdirectory_error( 'theme', null );
		unset( $GLOBALS['ran_booster_test_status_header'] );
		$_POST = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		PackagePagePresenter::record_install_subdirectory_error( 'plugin', null );
		PackagePagePresenter::record_install_subdirectory_error( 'theme', null );
		unset( $GLOBALS['ran_booster_test_status_header'] );
		$_POST = array();
		foreach ( $this->temp_files as $path ) {
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup in system temp directory.
				unlink( $path );
			}
		}
		$this->temp_files = array();
		parent::tearDown();
	}

	public function test_no_provider_path_lookup_is_made_before_install_on_any_provider(): void {
		$path_inspect_calls = 0;
		$prepare_calls      = array(
			'gh' => 0,
			'bb' => 0,
		);
		$diagnostics        = new class() implements ProviderDiagnostics {
			/** @return list<ProviderDiagnosticResult> */
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );

				return array();
			}
		};
		$prepared_archive   = static function (): PreparedArchive {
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
		};
		$inspecting         = new class( $diagnostics, $prepared_archive, $path_inspect_calls, $prepare_calls ) implements RepositoryProvider, RepositoryPathInspector {
			/**
			 * @param \Closure(): PreparedArchive $prepared_archive
			 * @param array<string, int>          $prepare_calls
			 */
			public function __construct(
				private readonly ProviderDiagnostics $diagnostics,
				private readonly \Closure $prepared_archive,
				private int &$path_inspect_calls,
				private array &$prepare_calls
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					$request->locator,
					'example-repo',
					'42',
					false,
					'main',
					null
				);
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				++$this->prepare_calls['gh'];

				return ( $this->prepared_archive )();
			}

			public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
				unset( $repository, $ref, $path );
				++$this->path_inspect_calls;

				return false;
			}
		};
		$minimal            = new class( $diagnostics, $prepared_archive, $prepare_calls ) implements RepositoryProvider {
			/**
			 * @param \Closure(): PreparedArchive $prepared_archive
			 * @param array<string, int>          $prepare_calls
			 */
			public function __construct(
				private readonly ProviderDiagnostics $diagnostics,
				private readonly \Closure $prepared_archive,
				private array &$prepare_calls
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor(
					ProviderCode::parse( 'bb' ),
					$request->locator,
					'example-repo',
					'99',
					false,
					'main',
					null
				);
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				++$this->prepare_calls['bb'];

				return ( $this->prepared_archive )();
			}
		};

		foreach ( array(
			'gh' => $inspecting,
			'bb' => $minimal,
		) as $code => $provider ) {
			$providers = new ProviderRegistry( array( $provider ) );
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_failure_message' );
			$dashboard->expects( self::once() )
				->method( 'post_package_operation' )
				->with(
					'install-plugin',
					self::callback(
						static fn ( array $resolved ): bool => 'plugins/my-plugn' === ( $resolved['subdirectory'] ?? null )
							&& 'main' === ( $resolved['branch'] ?? null )
					)
				)
				->willReturn( false );

			$controller = new PackageAdminController(
				repositories: new PackageRepositoryRequestResolver( $providers ),
				providers: $providers
			);
			$result     = $controller->manage(
				$dashboard,
				'install-plugin',
				array(
					'action'            => 'install-plugin',
					'provider'          => $code,
					'repository'        => 'owner/example-repo',
					'branch'            => 'main',
					'subdirectory'      => 'plugins/my-plugn',
					'deployment_policy' => 'manual',
				),
				true
			);

			self::assertFalse( $result );
			self::assertSame( 1, $prepare_calls[ $code ] );
		}

		self::assertSame( 0, $path_inspect_calls );
	}

	/** @return iterable<string, array{string, string, array<string, string>}> */
	public static function found_subfolder_archives(): iterable {
		yield 'plugin in subfolder' => array(
			'plugin',
			'plugins/example-plugin',
			array(
				'repo-main/README.md' => "Readme\n",
				'repo-main/plugins/example-plugin/example-plugin.php' => "<?php\n/*\nPlugin Name: Example Plugin\nVersion: 1.2.3\n*/\n",
			),
		);
		yield 'theme in subfolder' => array(
			'theme',
			'themes/example-theme',
			array(
				'repo-main/README.md'                      => "Readme\n",
				'repo-main/themes/example-theme/style.css' => "/*\nTheme Name: Example Theme\nVersion: 1.2.3\n*/\n",
			),
		);
	}

	/** @param array<string, string> $entries */
	#[DataProvider( 'found_subfolder_archives' )]
	public function test_found_subfolder_validates_on_one_archive_and_installs_cleanly(
		string $type,
		string $subdirectory,
		array $entries
	): void {
		$zip        = $this->create_zip( $entries );
		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $zip, $state ) );
		$dashboard  = $this->stub_dashboard();
		$messages   = array();

		$redirect = $controller->perform(
			$dashboard,
			'install-' . $type,
			$this->install_request( $type, $subdirectory, 'main' ),
			array(),
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);

		self::assertIsString( $redirect );
		self::assertSame( 1, $state['downloads'] );
		self::assertSame( 1, $state['installed_count'] );
		self::assertSame( array(), $messages );
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		self::assertNull( $presenter->take_install_subdirectory_error() );
	}

	/** @return iterable<string, array{string, string, string, array<string, string>, string, string}> */
	public static function failing_archive_cases(): iterable {
		yield 'plugin missing subfolder' => array(
			'plugin',
			'plugins/my-plugn',
			'main',
			array(
				'repo-main/README.md'     => "Readme\n",
				'repo-main/plugins/my-plugin/my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
				'repo-main/docs/guide.md' => "Docs\n",
			),
			DeploymentOutcome::CODE_PACKAGE_SUBDIRECTORY_MISSING,
			'No folder plugins/my-plugn on main.',
		);
		yield 'theme missing subfolder' => array(
			'theme',
			'themes/my-them',
			'release/2.0',
			array(
				'repo-main/themes/my-theme/style.css' => "/*\nTheme Name: My Theme\nVersion: 1.0.0\n*/\n",
			),
			DeploymentOutcome::CODE_PACKAGE_SUBDIRECTORY_MISSING,
			'No folder themes/my-them on release/2.0.',
		);
		yield 'plugin subfolder without header' => array(
			'plugin',
			'plugins/forms',
			'main',
			array(
				'repo-main/plugins/forms/README.md'  => "Not a plugin\n",
				'repo-main/plugins/forms/helper.php' => "<?php\n// No plugin header here.\n",
			),
			DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING,
			'plugins/forms has no plugin header. Enter the folder that holds the main plugin file.',
		);
		yield 'plugin root without header' => array(
			'plugin',
			'',
			'main',
			array(
				'repo-main/README.md'               => "Monorepo\n",
				'repo-main/plugins/forms/forms.php' => "<?php\n/*\nPlugin Name: Forms\nVersion: 1.0.0\n*/\n",
			),
			DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING,
			'The repository root has no plugin. Enter the folder that contains it.',
		);
		yield 'theme subfolder without style.css' => array(
			'theme',
			'themes/starter',
			'main',
			array(
				'repo-main/themes/starter/README.md' => "No stylesheet\n",
			),
			DeploymentOutcome::CODE_PACKAGE_THEME_MISSING,
			'themes/starter has no theme header. Enter the folder that holds the main stylesheet (style.css).',
		);
		yield 'theme subfolder with style.css lacking header' => array(
			'theme',
			'themes/starter',
			'main',
			array(
				'repo-main/themes/starter/style.css' => "/* Just CSS, no Theme Name header */\nbody { color: #000; }\n",
			),
			DeploymentOutcome::CODE_PACKAGE_HEADER_MISSING,
			'themes/starter has no theme header. Enter the folder that holds the main stylesheet (style.css).',
		);
		yield 'theme root without style.css' => array(
			'theme',
			'',
			'main',
			array(
				'repo-main/README.md'                => "Monorepo\n",
				'repo-main/themes/starter/style.css' => "/*\nTheme Name: Starter\nVersion: 1.0.0\n*/\n",
			),
			DeploymentOutcome::CODE_PACKAGE_THEME_MISSING,
			'The repository root has no theme. Enter the folder that contains it.',
		);
		yield 'theme root with style.css lacking header' => array(
			'theme',
			'',
			'main',
			array(
				'repo-main/style.css' => "/* Missing Theme Name */\n",
			),
			DeploymentOutcome::CODE_PACKAGE_HEADER_MISSING,
			'The repository root has no theme. Enter the folder that contains it.',
		);
	}

	/** @param array<string, string> $entries */
	#[DataProvider( 'failing_archive_cases' )]
	public function test_archive_validation_failure_installs_nothing_and_renders_validity_indicator_on_subfolder(
		string $type,
		string $subdirectory,
		string $branch,
		array $entries,
		string $expected_outcome_code,
		string $expected_message
	): void {
		$zip        = $this->create_zip( $entries );
		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $zip, $state ) );
		$dashboard  = $this->stub_dashboard();
		$messages   = array();

		$result = $controller->perform(
			$dashboard,
			'install-' . $type,
			$this->install_request( $type, $subdirectory, $branch ),
			array(),
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 1, $state['downloads'] );
		self::assertSame( 0, $state['installed_count'] );
		self::assertSame( $expected_outcome_code, $state['last_outcome_code'] );
		self::assertSame( array(), $messages );

		$html = $this->render_create_form( $type, $subdirectory, $branch );

		self::assertStringContainsString( 'open data-ran-booster-force-open', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-branch-advanced"', $html );
		self::assertStringContainsString( 'data-ran-booster-repository-found="1"', $html );
		self::assertStringContainsString( 'data-ran-booster-install-summary', $html );
		self::assertMatchesRegularExpression(
			'/<input[^>]*id="ran-booster-repository-subdirectory"[^>]*aria-describedby="ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help"[^>]*aria-invalid="true"[^>]*autofocus/',
			$html
		);
		self::assertStringContainsString(
			'<p id="ran-booster-repository-subdirectory-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="subdirectory">' . NoticeIcon::validity_error_markup() . '<span>' . esc_html( $expected_message ) . '</span></p>',
			$html
		);
		self::assertStringNotContainsString( 'The repository root contains:', $html );
		self::assertStringNotContainsString( 'It contains:', $html );

		// Indicator sits directly under the Subfolder input and above its help text, with no boxed notice wrapper.
		$input_pos = strpos( $html, 'id="ran-booster-repository-subdirectory"' );
		$error_pos = strpos( $html, 'id="ran-booster-repository-subdirectory-error"' );
		$help_pos  = strpos( $html, 'id="ran-booster-repository-subdirectory-help"' );
		self::assertIsInt( $input_pos );
		self::assertIsInt( $error_pos );
		self::assertIsInt( $help_pos );
		self::assertGreaterThan( $input_pos, $error_pos );
		self::assertLessThan( $help_pos, $error_pos );
		self::assertStringNotContainsString( 'notice-error', substr( $html, $input_pos, $help_pos - $input_pos ) );

		// One-shot field error does not leak onto a later clean render.
		$clean_html = $this->render_subdirectory_field( $type, $subdirectory, 'create' );
		self::assertStringNotContainsString( 'ran-booster-repository-subdirectory-error', $clean_html );
		self::assertStringNotContainsString( 'aria-invalid', $clean_html );
		self::assertStringNotContainsString( 'autofocus', $clean_html );
	}

	/** @return iterable<string, array{string, string, array<string, string>, string}> */
	public static function other_package_type_cases(): iterable {
		$theme  = "/*\nTheme Name: Starter\nVersion: 1.0.0\n*/\n";
		$plugin = "<?php\n/*\nPlugin Name: Forms\nVersion: 1.0.0\n*/\n";
		yield 'theme repository on Install a plugin' => array( 'plugin', '', array( 'repo-main/style.css' => $theme ), 'This repository holds a theme. Install it from <a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;provider=gh&amp;return_repository=owner%2Fexample-repo">Install a theme</a>.' );
		yield 'theme subfolder on Install a plugin' => array( 'plugin', 'themes/starter', array( 'repo-main/themes/starter/style.css' => $theme ), 'This repository holds a theme. Install it from <a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;provider=gh&amp;return_repository=owner%2Fexample-repo">Install a theme</a>.' );
		yield 'plugin repository on Install a theme' => array( 'theme', '', array( 'repo-main/forms.php' => $plugin ), 'This repository holds a plugin. Install it from <a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;provider=gh&amp;return_repository=owner%2Fexample-repo">Install a plugin</a>.' );
		yield 'plugin subfolder on Install a theme' => array( 'theme', 'plugins/forms', array( 'repo-main/plugins/forms/forms.php' => $plugin ), 'This repository holds a plugin. Install it from <a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;provider=gh&amp;return_repository=owner%2Fexample-repo">Install a plugin</a>.' );
	}

	/**
	 * #1534: the other type is named, with a link to its Install form, instead of the #928 subfolder field error.
	 *
	 * @param array<string, string> $entries
	 */
	#[DataProvider( 'other_package_type_cases' )]
	public function test_an_archive_of_the_other_package_type_links_its_install_form_instead_of_a_field_error(
		string $type,
		string $subdirectory,
		array $entries,
		string $expected
	): void {
		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $this->create_zip( $entries ), $state ) );
		$messages   = array();

		$result = $controller->perform(
			$this->stub_dashboard(),
			'install-' . $type,
			$this->install_request( $type, $subdirectory, 'main' ),
			array(),
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);

		self::assertFalse( $result );
		self::assertSame( 0, $state['installed_count'] );
		self::assertSame( DeploymentOutcome::CODE_PACKAGE_TYPE_MISMATCH, $state['last_outcome_code'] );
		self::assertNull( ( 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme() )->take_install_subdirectory_error() );
		self::assertCount( 1, $messages );
		self::assertIsArray( $messages[0] );
		self::assertSame( 'ran_booster_deployment_failed', $messages[0]['code'] ?? null );
		self::assertIsString( $messages[0]['message'] ?? null );
		self::assertStringStartsWith( $expected . ' Reference: <code>', $messages[0]['message'] );
		self::assertStringNotContainsString( 'has no ' . $type . ' header', $messages[0]['message'] );
	}

	public function test_typed_path_and_branch_with_html_characters_are_safely_escaped(): void {
		$path   = 'plugins/<script>alert("x")</script>&\'quote/my-plugin';
		$branch = 'feat/<tag>&"main\'';
		$zip    = $this->create_zip(
			array(
				'repo-main/README.md' => "Readme\n",
			)
		);

		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $zip, $state ) );
		$dashboard  = $this->stub_dashboard();

		$result = $controller->perform(
			$dashboard,
			'install-plugin',
			$this->install_request( 'plugin', $path, $branch ),
			array(),
			static function (): void {}
		);

		self::assertFalse( $result );
		self::assertSame( 0, $state['installed_count'] );

		$html = $this->render_subdirectory_field( 'plugin', $path, 'create' );

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<tag>', $html );
		self::assertStringContainsString(
			'No folder plugins/&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;&amp;&#039;quote/my-plugin on feat/&lt;tag&gt;&amp;&quot;main&#039;.',
			$html
		);
	}

	public function test_edit_view_never_consumes_or_renders_install_subdirectory_error(): void {
		PackagePagePresenter::record_install_subdirectory_error( 'plugin', 'No folder plugins/missing on main.' );

		$edit_html = $this->render_subdirectory_field( 'plugin', 'plugins/missing', 'edit' );
		self::assertStringNotContainsString( 'ran-wp-ui-validity-indicator', $edit_html );
		self::assertStringNotContainsString( 'aria-invalid', $edit_html );

		// Still available for create view until cleared or consumed.
		$create_html = $this->render_subdirectory_field( 'plugin', 'plugins/missing', 'create' );
		self::assertStringContainsString( 'No folder plugins/missing on main.', $create_html );
	}

	public function test_update_failure_with_subdirectory_code_keeps_ordinary_deployment_notice(): void {
		$zip        = $this->create_zip( array( 'repo-main/README.md' => "Readme\n" ) );
		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $zip, $state, 'plugins/missing' ) );
		$dashboard  = $this->stub_dashboard();
		$messages   = array();

		$result = $controller->perform(
			$dashboard,
			'update-plugin',
			array(
				'action'                          => 'update-plugin',
				'file'                            => 'example-plugin/example-plugin.php',
				'repository'                      => 'owner/example',
				'expected_provider'               => 'gh',
				'expected_provider_repository_id' => '42',
				'expected_repository'             => 'owner/example',
				'expected_branch'                 => 'main',
				'expected_credential_id'          => '',
				'expected_subdirectory'           => 'plugins/missing',
				'expected_private'                => '0',
				'expected_package_slug'           => 'example-plugin',
				'expected_deployment_policy'      => 'manual',
				'expected_source'                 => 'branch',
				'expected_adoption_token'         => str_repeat( 'a', 64 ),
				'expected_source_revision'        => '1',
			),
			array(),
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);

		self::assertFalse( $result );
		self::assertCount( 1, $messages );
		self::assertIsArray( $messages[0] );
		self::assertSame( 'ran_booster_deployment_failed', $messages[0]['code'] ?? null );
		self::assertNull( PackagePagePresenter::plugin()->take_install_subdirectory_error() );
	}

	public function test_static_validity_indicator_styles_use_extracted_wp_ui_sheet_and_scoped_border(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local repository stylesheet in test.
		$static_css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/lib/ran-booster-wp-ui-static.css' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local repository stylesheet in test.
		$primitives = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ran-booster/25-admin-primitives.css' );

		self::assertStringContainsString( 'p.ran-wp-ui-reset-p{', $static_css );
		self::assertStringContainsString( '.ran-wp-ui-validity-indicator{', $static_css );
		self::assertStringContainsString( '.ran-wp-ui-validity-indicator.is-invalid{color:var(--wpds-color-foreground-content-error-weak,#cc1818)}', $static_css );
		self::assertStringContainsString( '.ran-wp-ui-validity-indicator__icon{flex-shrink:0}', $static_css );

		self::assertStringNotContainsString( '.ran-booster-validity-indicator', $primitives );
		self::assertStringContainsString( 'margin-block: var(--wpds-dimension-gap-sm) 0;', $primitives );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin\s+\.ran-booster-settings-field\s+:is\(input, select, textarea\)\[aria-invalid="true"\]/', $primitives );
		self::assertStringContainsString( 'border-color: var(--wpds-color-stroke-interactive-error);', $primitives );
		self::assertStringContainsString( 'border-color: var(--wpds-color-stroke-interactive-error-active);', $primitives );
	}

	public function test_initial_create_form_renders_two_column_install_summary_and_gated_source_cards(): void {
		$package_view              = PackagePagePresenter::plugin();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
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
		$package_source            = array(
			'choices'           => $package_view->get_source_choice_defaults( 'https://example.test/wp-admin/admin.php', false, 'create' ),
			'advanced_sections' => array(),
			'advanced_summary'  => 'Branch · repository default',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-repository-found="0"', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-package-configuration-heading" class="ran-booster-section__title">Repository</h3>', $html );
		self::assertStringContainsString( '<section id="ran-booster-advanced-source-settings" class="ran-booster-settings-section ran-booster-package-source-section" aria-labelledby="ran-booster-package-source-heading">', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-package-operation-heading" class="ran-booster-section__title">Updates</h3>', $html );
		self::assertStringContainsString( 'aria-labelledby="ran-booster-package-operation-heading"', $html );
		self::assertStringContainsString( '<p class="ran-booster-package-source__guidance" data-ran-booster-source-repository-guidance>Choose a source once the repository is found.</p>', $html );
		self::assertStringContainsString( 'Install from published releases.', $html );
		self::assertStringContainsString( 'Follows the repository&#039;s default branch.', $html );
		self::assertStringContainsString( 'Installs the files as committed. Booster runs no build steps, so built assets must be committed, or you will need to trigger this process manually.', $html );
		self::assertStringNotContainsString( 'aria-pressed="true"', $html );
		self::assertStringNotContainsString( 'is-selected', $html );
		self::assertStringNotContainsString( ' title="', $html );
		self::assertStringContainsString( 'data-ran-booster-source-badge hidden', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-branch-advanced"', $html );
		self::assertStringContainsString( 'Advanced: branch and subfolder', $html );
		self::assertStringNotContainsString( 'open data-ran-booster-force-open', $html );
		self::assertStringContainsString( 'data-ran-booster-branch-link-choice', $html );
		self::assertStringContainsString( 'data-ran-booster-release-install-error', $html );
		self::assertStringContainsString( '<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone" aria-label="Install summary" data-ran-booster-install-summary>', $html );
		self::assertStringContainsString( '<div data-ran-booster-install-summary-repository hidden>', $html );
		self::assertStringContainsString( '<div data-ran-booster-install-summary-source hidden>', $html );
		self::assertStringContainsString( 'data-ran-booster-install-summary-updates-badge><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-informational-intent" data-ran-booster-badge data-ran-booster-badge-intent="informational">Manual</span>', $html );
		self::assertStringContainsString( 'data-ran-booster-install-summary-wordpress-badge><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Inactive</span>', $html );
		self::assertStringContainsString( 'Activate it after installing.', $html );

		// Branch card is ordered before Releases in create mode.
		$branch_pos   = strpos( $html, 'data-ran-booster-source-choice="branch"' );
		$releases_pos = strpos( $html, 'data-ran-booster-source-choice="release_asset"' );
		self::assertIsInt( $branch_pos );
		self::assertIsInt( $releases_pos );
		self::assertLessThan( $releases_pos, $branch_pos );
	}

	/** @return array{downloads: int, installed_count: int, last_outcome_code: string|null} */
	private function coordinator_state(): array {
		return array(
			'downloads'         => 0,
			'installed_count'   => 0,
			'last_outcome_code' => null,
		);
	}

	/** @param array{downloads: int, installed_count: int, last_outcome_code: string|null} $state */
	private function validating_coordinator( string $zip_path, array &$state, ?string $fallback_subdirectory = null ): DeploymentCoordinator {
		return new class( $zip_path, $state, $fallback_subdirectory ) extends DeploymentCoordinator {
			/** @param array{downloads: int, installed_count: int, last_outcome_code: string|null} $state */
			public function __construct(
				private readonly string $zip_path,
				private array &$state,
				private readonly ?string $fallback_subdirectory
			) {
			}

			/** @return array{status: string, correlation_id: string, outcome_code: string} */
			public function execute_manual( PackageOperation $operation ): array {
				++$this->state['downloads'];
				$validator    = new ArchiveValidator();
				$subdirectory = $operation->subdirectory ?? $this->fallback_subdirectory;
				$slug         = $operation->package_slug ?? ( 'plugin' === $operation->package_type ? 'example-plugin' : 'example-theme' );
				$declaration  = new BranchDeploymentDeclaration(
					'1',
					$operation->package_type,
					$slug,
					(string) $operation->repository,
					(string) ( $operation->provider_repository_id ?? '42' ),
					(string) ( $operation->branch ?? 'main' ),
					null,
					$operation->operation,
					$subdirectory,
					'update' === $operation->operation ? $operation->identifier : null
				);
				$outcomes     = ( new ReflectionClassConstant( AdmittedBranchHostAdapter::class, 'VALIDATOR_OUTCOMES' ) )->getValue();
				$map          = is_array( $outcomes ) ? $outcomes : array();

				try {
					$validator->validate( $this->zip_path, $declaration, 'update' === $operation->operation ? $operation->identifier : null, 10 * 1024 * 1024, 50 * 1024 * 1024, '7.0', '8.2' );
				} catch ( ReasonedFailure $failure ) {
					$code                             = is_string( $map[ $failure->getCode() ] ?? null ) ? $map[ $failure->getCode() ] : DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
					$this->state['last_outcome_code'] = $code;

					return array(
						'status'         => 'failed',
						'correlation_id' => str_repeat( 'c', 32 ),
						'outcome_code'   => $code,
					);
				}

				++$this->state['installed_count'];
				$this->state['last_outcome_code'] = DeploymentOutcome::CODE_DEPLOYED;

				return array(
					'status'         => 'succeeded',
					'correlation_id' => str_repeat( 'd', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
				);
			}
		};
	}

	/** @return array<string, mixed> */
	private function install_request( string $type, string $subdirectory, string $branch ): array {
		return array(
			'action'                              => 'install-' . $type,
			'provider'                            => 'gh',
			'repository'                          => 'owner/example-repo',
			'provider_repository_id'              => '42',
			'provider_repository_identity_source' => 'resolved',
			'branch'                              => $branch,
			'subdirectory'                        => $subdirectory,
			'package_slug'                        => 'example-repo',
			'deployment_policy'                   => 'manual',
		);
	}

	private function controller_for( DeploymentCoordinator $coordinator ): PackageAdminController {
		$plugin    = Plugin::from_wp_array(
			'example-plugin/example-plugin.php',
			array(
				'Name'        => 'Example Plugin',
				'PluginURI'   => '',
				'Version'     => '1.2.3',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => 'example-plugin',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example Plugin',
				'AuthorName'  => '',
			)
		);
		$theme     = new class( 'example-theme' ) extends Theme {
			public function __construct( string $stylesheet = 'example-theme' ) {
				$this->stylesheet = $stylesheet;
			}
		};
		$plugins   = new class( $plugin ) extends PluginRepository {
			public function __construct( private readonly Plugin $plugin ) {
			}

			public function from_slug( $slug ): Plugin {
				unset( $slug );

				return $this->plugin;
			}

			public function booster_plugin_from_file( $file ): Plugin {
				if ( $file === $this->plugin->get_identifier() ) {
					return $this->plugin;
				}

				throw new PluginNotFound( 'Missing' );
			}
		};
		$themes    = new class( $theme ) extends ThemeRepository {
			public function __construct( private readonly Theme $theme ) {
			}

			public function from_slug( $slug ): Theme {
				unset( $slug );

				return $this->theme;
			}

			public function booster_theme_from_stylesheet( $stylesheet ): Theme {
				if ( $stylesheet === $this->theme->get_identifier() ) {
					return $this->theme;
				}

				throw new ThemeNotFound( 'Missing' );
			}
		};
		$lock      = new class() extends WordPressUpdaterLock {
			public function __construct() {
			}
		};
		$removals  = ( new \ReflectionClass( PackageRemovalService::class ) )->newInstanceWithoutConstructor();
		$service   = new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			$removals,
			$lock
		);
		$presenter = new DeploymentAdminPresenter();

		return new PackageAdminController(
			operations: $service,
			plugins: $plugins,
			themes: $themes,
			deployments: $presenter
		);
	}

	private function stub_dashboard(): Dashboard {
		return new class() extends Dashboard {
			public function __construct() {}
		};
	}

	private function render_create_form( string $type, string $subdirectory, string $branch ): string {
		$_POST['ran_booster']      = array(
			'action'       => 'install-' . $type,
			'provider'     => 'gh',
			'repository'   => 'owner/example-repo',
			'branch'       => $branch,
			'subdirectory' => $subdirectory,
		);
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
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
		$package_source            = array(
			'choices'           => $package_view->get_source_choice_defaults( 'https://example.test/wp-admin/admin.php' ),
			'advanced_sections' => array(),
			'advanced_summary'  => 'Branch · main',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		return (string) ob_get_clean();
	}

	private function render_subdirectory_field( string $type, string $value, string $mode ): string {
		$package_view        = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$subdirectory_value  = $value;
		$package_source_mode = $mode;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/subdirectory.php';
		return (string) ob_get_clean();
	}

	/** @param array<string, string> $entries */
	private function create_zip( array $entries ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-928-' );
		self::assertIsString( $path );
		$this->temp_files[] = $path;
		$zip                = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::OVERWRITE ) );
		foreach ( $entries as $name => $contents ) {
			self::assertTrue( $zip->addFromString( $name, $contents ) );
		}
		self::assertTrue( $zip->close() );

		return $path;
	}
}
