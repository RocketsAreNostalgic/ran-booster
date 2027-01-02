<?php
/**
 * Install subfolder validation, other-package-type mismatch links, escaping, and create-form tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Dashboard;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageRepositoryRequestResolver;
use RAN\Plugin;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\BuildsStubDashboard;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WordPress\WordPressUpdaterLock;
use ZipArchive;

final class InstallSubfolderValidationTest extends TestCase {
	use AssertsMarkupStrings;
	use BuildsStubDashboard;
	use DomXPathTrait;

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
		$diagnostics        = $this->createStub( ProviderDiagnostics::class );
		$diagnostics->method( 'diagnose' )->willReturn( array() );
		$prepared = $this->createStub( PreparedArchive::class );
		$prepared->method( 'get_url' )->willReturn( 'https://example.test/archive.zip' );
		$prepared->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );

		$cases = array(
			array( 'gh', 'GitHub', 'https://github.com/', 'Owner', '42', true ),
			array( 'bb', 'Bitbucket', 'https://bitbucket.org/', 'Workspace', '99', false ),
		);
		foreach ( $cases as [ $code, $label, $base_url, $owner_label, $repo_id, $implements_inspector ] ) {
			$provider = $implements_inspector
				? $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, RepositoryPathInspector::class ) )
				: $this->createStub( RepositoryProvider::class );
			$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( $code ), $label, $base_url, $owner_label ) );
			$provider->method( 'get_provider_diagnostics' )->willReturn( $diagnostics );
			$provider->method( 'resolve_repository' )->willReturnCallback(
				static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
					ProviderCode::parse( $code ),
					$request->locator,
					'example-repo',
					$repo_id,
					false,
					'main',
					null
				)
			);
			$provider->method( 'prepare_archive' )->willReturnCallback(
				static function () use ( $prepared, &$prepare_calls, $code ): PreparedArchive {
					++$prepare_calls[ $code ];

					return $prepared;
				}
			);
			if ( $implements_inspector ) {
				$provider->method( 'repository_path_exists' )->willReturnCallback(
					static function () use ( &$path_inspect_calls ): bool {
						++$path_inspect_calls;

						return false;
					}
				);
			}
			self::assertInstanceOf( RepositoryProvider::class, $provider );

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

			self::assertFalse( $result, $code );
			self::assertSame( 1, $prepare_calls[ $code ], $code );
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
		$run = $this->run_install( $type, $subdirectory, 'main', $entries );

		self::assertIsString( $run['result'] );
		self::assertSame( 1, $run['state']['downloads'] );
		self::assertSame( 1, $run['state']['installed_count'] );
		self::assertSame( array(), $run['messages'] );
		self::assertNull( self::presenter( $type )->take_install_subdirectory_error() );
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
		$run = $this->run_install( $type, $subdirectory, $branch, $entries );

		self::assertFalse( $run['result'] );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 1, $run['state']['downloads'] );
		self::assertSame( 0, $run['state']['installed_count'] );
		self::assertSame( $expected_outcome_code, $run['state']['last_outcome_code'] );
		self::assertSame( array(), $run['messages'] );

		$html = $this->render_create_form( $type, $subdirectory, $branch );

		self::assert_contains_all(
			$html,
			array(
				'open data-ran-booster-force-open',
				'data-ran-booster-ui-disclosure="package-branch-advanced"',
				'data-ran-booster-repository-found="1"',
				'data-ran-booster-install-summary',
				'<p id="ran-booster-repository-subdirectory-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="subdirectory">' . NoticeIcon::validity_error_markup() . '<span>' . esc_html( $expected_message ) . '</span></p>',
			)
		);
		self::assertMatchesRegularExpression(
			'/<input[^>]*id="ran-booster-repository-subdirectory"[^>]*aria-describedby="ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help"[^>]*aria-invalid="true"[^>]*autofocus/',
			$html
		);
		self::assert_omits_all( $html, array( 'The repository root contains:', 'It contains:' ) );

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
		self::assertStringContainsString( 'id="ran-booster-repository-subdirectory"', $clean_html );
		self::assert_omits_all( $clean_html, array( 'ran-booster-repository-subdirectory-error', 'aria-invalid', 'autofocus' ) );
	}

	/** @return iterable<string, array{string, string, array<string, string>, string}> */
	public static function other_package_type_cases(): iterable {
		$theme    = "/*\nTheme Name: Starter\nVersion: 1.0.0\n*/\n";
		$plugin   = "<?php\n/*\nPlugin Name: Forms\nVersion: 1.0.0\n*/\n";
		$mismatch = static fn ( string $other ): string => sprintf(
			'This repository holds a %1$s. Install it from <a href="https://example.test/wp-admin/admin.php?page=ran-booster-%1$ss-create&amp;provider=gh&amp;return_repository=owner%%2Fexample-repo">Install a %1$s</a>.',
			$other
		);
		yield 'theme repository on Install a plugin' => array( 'plugin', '', array( 'repo-main/style.css' => $theme ), $mismatch( 'theme' ) );
		yield 'theme subfolder on Install a plugin' => array( 'plugin', 'themes/starter', array( 'repo-main/themes/starter/style.css' => $theme ), $mismatch( 'theme' ) );
		yield 'plugin repository on Install a theme' => array( 'theme', '', array( 'repo-main/forms.php' => $plugin ), $mismatch( 'plugin' ) );
		yield 'plugin subfolder on Install a theme' => array( 'theme', 'plugins/forms', array( 'repo-main/plugins/forms/forms.php' => $plugin ), $mismatch( 'plugin' ) );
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
		$run = $this->run_install( $type, $subdirectory, 'main', $entries );

		self::assertFalse( $run['result'] );
		self::assertSame( 0, $run['state']['installed_count'] );
		self::assertSame( DeploymentOutcome::CODE_PACKAGE_TYPE_MISMATCH, $run['state']['last_outcome_code'] );
		self::assertNull( self::presenter( $type )->take_install_subdirectory_error() );
		self::assertCount( 1, $run['messages'] );
		self::assertIsArray( $run['messages'][0] );
		self::assertSame( 'ran_booster_deployment_failed', $run['messages'][0]['code'] ?? null );
		self::assertIsString( $run['messages'][0]['message'] ?? null );
		self::assertStringStartsWith( $expected . ' <a href="', $run['messages'][0]['message'] );
		self::assertMatchesRegularExpression( '/panel=activity&amp;activity_id=[a-f0-9]{32}">Activity ID<\/a>: <code>[a-f0-9]{32}<\/code>\./', $run['messages'][0]['message'] );
		self::assertStringNotContainsString( 'has no ' . $type . ' header', $run['messages'][0]['message'] );
	}

	public function test_typed_path_and_branch_with_html_characters_are_safely_escaped(): void {
		$path   = 'plugins/a&b\'quote/my-plugin';
		$branch = 'feat/<tag>&"main\'';
		$run    = $this->run_install( 'plugin', $path, $branch, array( 'repo-main/README.md' => "Readme\n" ) );

		self::assertFalse( $run['result'] );
		self::assertSame( 0, $run['state']['installed_count'] );

		$html = $this->render_subdirectory_field( 'plugin', $path, 'create' );
		self::assertStringNotContainsString( '<tag>', $html );
		self::assertStringContainsString(
			'No folder plugins/a&amp;b&#039;quote/my-plugin on feat/&lt;tag&gt;&amp;&quot;main&#039;.',
			$html
		);

		$script_path = 'plugins/<script>alert("x")</script>&\'quote/my-plugin';
		$message     = DeploymentOutcomeMessage::for_install_subdirectory(
			DeploymentOutcome::CODE_PACKAGE_SUBDIRECTORY_MISSING,
			'plugin',
			$script_path,
			$branch
		);
		self::assertIsString( $message );
		PackagePagePresenter::record_install_subdirectory_error( 'plugin', $message );
		$escaped_html = $this->render_subdirectory_field( 'plugin', $script_path, 'create' );
		self::assert_omits_all( $escaped_html, array( '<script>', '<tag>' ) );
		self::assertStringContainsString(
			'No folder plugins/&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;&amp;&#039;quote/my-plugin on feat/&lt;tag&gt;&amp;&quot;main&#039;.',
			$escaped_html
		);
	}

	public function test_edit_view_never_consumes_or_renders_install_subdirectory_error(): void {
		PackagePagePresenter::record_install_subdirectory_error( 'plugin', 'No folder plugins/missing on main.' );

		$edit_html = $this->render_subdirectory_field( 'plugin', 'plugins/missing', 'edit' );
		self::assertStringContainsString( 'id="ran-booster-repository-subdirectory"', $edit_html );
		self::assert_omits_all( $edit_html, array( 'ran-wp-ui-validity-indicator', 'aria-invalid' ) );

		// Still available for create view until cleared or consumed.
		$create_html = $this->render_subdirectory_field( 'plugin', 'plugins/missing', 'create' );
		self::assertStringContainsString( 'No folder plugins/missing on main.', $create_html );
	}

	public function test_update_failure_with_subdirectory_code_keeps_ordinary_deployment_notice(): void {
		$zip        = $this->create_zip( array( 'repo-main/README.md' => "Readme\n" ) );
		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $zip, $state, 'plugins/missing' ) );
		$messages   = array();

		$result = $controller->perform(
			$this->dashboard(),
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

	public function test_initial_create_form_renders_two_column_install_summary_and_gated_source_cards(): void {
		$html = $this->render_create_form( 'plugin' );

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-repository-found="0"',
				'<h3 id="ran-booster-package-configuration-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'repo', 'ran-booster-icon--muted', 16 ) . '<span>Repository</span></span></h3>',
				'<section id="ran-booster-advanced-source-settings" class="ran-booster-settings-section ran-booster-package-source-section ran-booster-card" data-ran-booster-card="package-create" aria-labelledby="ran-booster-package-source-heading">',
				'<h3 id="ran-booster-package-source-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'git-branch', 'ran-booster-icon--muted', 16 ) . '<span>Update source</span></span></h3>',
				'<h3 id="ran-booster-package-operation-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'sync', 'ran-booster-icon--muted', 16 ) . '<span>Updates</span></span></h3>',
				'aria-labelledby="ran-booster-package-operation-heading"',
				'<p class="ran-booster-package-source__guidance" data-ran-booster-source-repository-guidance>Choose a source once the repository is found.</p>',
				'Install from published releases.',
				'Follows the repository&#039;s default branch.',
				'Installs files as committed (no build steps).',
				'Installs verified release ZIPs (built assets).',
				'data-ran-booster-source-badge hidden',
				'data-ran-booster-ui-disclosure="package-branch-advanced"',
				'Advanced: branch and subdirectory',
				'data-ran-booster-branch-link-choice',
				'data-ran-booster-release-install-error',
				'<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone" aria-label="Install summary" data-ran-booster-install-summary>',
				'<div data-ran-booster-install-summary-repository hidden>',
				'<div data-ran-booster-install-summary-source hidden>',
				'data-ran-booster-install-summary-updates-badge><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-informational-intent" data-ran-booster-badge data-ran-booster-badge-intent="informational">Manual</span>',
				'data-ran-booster-install-summary-wordpress-badge><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Inactive</span>',
				'Activate it after installing.',
			)
		);
		self::assert_omits_all(
			$html,
			array( 'aria-pressed="true"', 'is-selected', 'ran-booster-source-choice__radio', ' title="', 'open data-ran-booster-force-open' )
		);

		// Branch card is ordered before Releases in create mode.
		$branch_pos   = strpos( $html, 'data-ran-booster-source-choice="branch"' );
		$releases_pos = strpos( $html, 'data-ran-booster-source-choice="release_asset"' );
		self::assertIsInt( $branch_pos );
		self::assertIsInt( $releases_pos );
		self::assertLessThan( $releases_pos, $branch_pos );

		$xpath = self::dom_xpath( $html );
		self::assert_xpath_count( 1, $xpath, '//fieldset[@data-ran-booster-source-controls and contains(@class,"is-disabled") and not(@disabled)]' );
		self::assert_xpath_count( 1, $xpath, '//fieldset[@data-ran-booster-source-panes and @disabled]' );
		self::assert_xpath_count( 2, $xpath, '//div[@data-ran-booster-source-card and contains(concat(" ", @class, " "), " ran-booster-choice-card ") and contains(concat(" ", @class, " "), " ran-booster-source-choice ")]' );
		self::assert_xpath_count( 0, $xpath, '//*[contains(@class,"ran-booster-source-choice__radio")]' );
		self::assert_xpath_count( 2, $xpath, '//input[@type="radio" and contains(@class,"ran-booster-source-choice__input") and @disabled]' );
		self::assert_xpath_count( 2, $xpath, '//label[contains(@class,"ran-booster-source-choice__trigger") and @for]' );
		self::assert_xpath_count( 0, $xpath, '//label//details[@data-ran-booster-popover]' );
		self::assert_xpath_count( 1, $xpath, '//div[@data-ran-booster-source-card="branch"]/div[@class="ran-booster-source-choice__content"]/div[contains(@class,"ran-booster-popover-anchor")]/span[@id="ran-booster-source-tab-branch-meta"]' );
		self::assert_xpath_count( 1, $xpath, '//div[@data-ran-booster-source-card="branch"]/div[@class="ran-booster-source-choice__content"]/div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
		self::assert_xpath_count( 1, $xpath, '//div[@data-ran-booster-source-card="release_asset"]/div[@class="ran-booster-source-choice__content"]/div[contains(@class,"ran-booster-popover-anchor")]/span[@id="ran-booster-source-tab-release_asset-note" and @data-ran-booster-source-note]' );
		self::assert_xpath_count( 1, $xpath, '//div[@data-ran-booster-source-card="release_asset"]/div[@class="ran-booster-source-choice__content"]/div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
		self::assert_xpath_count( 1, $xpath, '//div[@data-ran-booster-source-card="release_asset"]/div[@class="ran-booster-source-choice__content"]/span[@id="ran-booster-source-tab-release_asset-meta" and @data-ran-booster-source-meta and @hidden]' );
		self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-source-tab-release_asset" and @type="radio" and @aria-describedby="ran-booster-source-tab-release_asset-description ran-booster-source-tab-release_asset-note"]' );
		self::assert_xpath_count( 0, $xpath, '//fieldset[@disabled]//details[@data-ran-booster-popover] | //details[@data-ran-booster-popover]//*[@id="ran-booster-source-tab-branch-meta" or @id="ran-booster-source-tab-release_asset-note" or @id="ran-booster-source-tab-release_asset-meta"] | //span//details[@data-ran-booster-popover] | //p//details[@data-ran-booster-popover]' );
		self::assertSame( 'About branch installs', self::xpath_text( $xpath, '//div[@data-ran-booster-source-card="branch"]//details[@data-ran-booster-popover]/summary' ) );
		self::assertStringContainsString( 'without running build steps', self::xpath_text( $xpath, '//div[@data-ran-booster-source-card="branch"]//*[@data-ran-booster-popover-content]' ) );
		self::assertSame( 'About release installs', self::xpath_text( $xpath, '//div[@data-ran-booster-source-card="release_asset"]//details[@data-ran-booster-popover]/summary' ) );
		self::assertStringContainsString( 'built ZIP attached to a published release', self::xpath_text( $xpath, '//div[@data-ran-booster-source-card="release_asset"]//*[@data-ran-booster-popover-content]' ) );

		// Selected create-mode source cards omit both the retired radio ring and the redundant "Selected" pill.
		$package_view           = self::presenter( 'plugin' );
		$package_source_mode    = 'create';
		$package_source_view    = 'branch';
		$repository_found       = true;
		$branch_value           = 'main';
		$package_source_choices = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
		$selected_html  = (string) ob_get_clean();
		$selected_xpath = self::dom_xpath( $selected_html );
		self::assert_xpath_count( 1, $selected_xpath, '//div[@data-ran-booster-source-card="branch" and contains(concat(" ", @class, " "), " ran-booster-choice-card ") and contains(concat(" ", @class, " "), " is-selected ")]' );
		self::assert_xpath_count( 0, $selected_xpath, '//*[contains(@class,"ran-booster-source-choice__radio")]' );
		self::assert_xpath_count( 2, $selected_xpath, '//span[@data-ran-booster-source-badge and @hidden and normalize-space(.)=""]' );
		self::assertStringNotContainsString( '>Selected<', $selected_html );
	}

	private static function presenter( string $type ): PackagePagePresenter {
		return 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
	}

	/**
	 * @param array<string, string> $entries
	 * @return array{result: mixed, state: array{downloads: int, installed_count: int, last_outcome_code: string|null}, messages: list<mixed>}
	 */
	private function run_install( string $type, string $subdirectory, string $branch, array $entries ): array {
		$zip        = $this->create_zip( $entries );
		$state      = $this->coordinator_state();
		$controller = $this->controller_for( $this->validating_coordinator( $zip, $state ) );
		$messages   = array();

		$result = $controller->perform(
			$this->dashboard(),
			'install-' . $type,
			array(
				'action'                              => 'install-' . $type,
				'provider'                            => 'gh',
				'repository'                          => 'owner/example-repo',
				'provider_repository_id'              => '42',
				'provider_repository_identity_source' => 'resolved',
				'branch'                              => $branch,
				'subdirectory'                        => $subdirectory,
				'package_slug'                        => 'example-repo',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);

		return array(
			'result'   => $result,
			'state'    => $state,
			'messages' => $messages,
		);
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
				$target       = new BranchTarget(
					$operation->package_type,
					$slug,
					$operation->operation,
					$subdirectory,
					'update' === $operation->operation ? $operation->identifier : null
				);

				try {
					$validator->validate( $this->zip_path, $target, 10 * 1024 * 1024, 50 * 1024 * 1024, '7.0', '8.2' );
				} catch ( BranchFailure $failure ) {
					$reason                           = null !== $failure->reason ? $failure->reason->value : '';
					$code                             = BranchArchiveTransfer::REASON_OUTCOMES[ $reason ] ?? DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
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

	private function controller_for( DeploymentCoordinator $coordinator ): PackageAdminController {
		$plugin  = Plugin::from_wp_array(
			'example-plugin/example-plugin.php',
			array_fill_keys( array( 'PluginURI', 'Description', 'Author', 'AuthorURI', 'DomainPath', 'AuthorName' ), '' )
				+ array(
					'Name'       => 'Example Plugin',
					'Version'    => '1.2.3',
					'TextDomain' => 'example-plugin',
					'Network'    => false,
					'Title'      => 'Example Plugin',
				)
		);
		$theme   = new class( 'example-theme' ) extends Theme {
			public function __construct( string $stylesheet = 'example-theme' ) {
				$this->stylesheet = $stylesheet;
			}
		};
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'from_slug' )->willReturn( $plugin );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( mixed $file ): Plugin => $file === $plugin->get_identifier() ? $plugin : throw new PluginNotFound( 'Missing' )
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'from_slug' )->willReturn( $theme );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static fn ( mixed $stylesheet ): Theme => $stylesheet === $theme->get_identifier() ? $theme : throw new ThemeNotFound( 'Missing' )
		);
		$lock     = new WordPressUpdaterLock();
		$removals = new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock );
		$service  = new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock );

		return new PackageAdminController(
			operations: $service,
			plugins: $plugins,
			themes: $themes,
			deployments: new DeploymentAdminPresenter()
		);
	}

	private function render_create_form( string $type, ?string $subdirectory = null, ?string $branch = null ): string {
		$has_submission = null !== $subdirectory && null !== $branch;
		if ( $has_submission ) {
			$_POST['ran_booster'] = array(
				'action'       => 'install-' . $type,
				'provider'     => 'gh',
				'repository'   => 'owner/example-repo',
				'branch'       => $branch,
				'subdirectory' => $subdirectory,
			);
		}
		$package_view              = self::presenter( $type );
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
			'choices'           => $has_submission
				? $package_view->get_source_choice_defaults( 'https://example.test/wp-admin/admin.php' )
				: $package_view->get_source_choice_defaults( 'https://example.test/wp-admin/admin.php', false, 'create' ),
			'advanced_sections' => array(),
			'advanced_summary'  => $has_submission ? 'Branch · main' : 'Branch · repository default',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		return (string) ob_get_clean();
	}

	private function render_subdirectory_field( string $type, string $value, string $mode ): string {
		$package_view        = self::presenter( $type );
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
