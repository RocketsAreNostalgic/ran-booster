<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionRenderer.php';

use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class UnavailableProviderPackageViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET                                       = array();
		$_POST                                      = array();
		$GLOBALS['ran_booster_bulk_active_plugins'] = array();
		$GLOBALS['ran_booster_test_capabilities']   = array( 'manage_options' => true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $GLOBALS['ran_booster_bulk_active_plugins'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_list_uses_presented_credentials_without_exposing_configuration_or_secrets(): void {
		$provider = new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'temporarily-offline' );
		$registry = new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) );
		foreach ( array(
			array( array(), '', 'Private; credential missing' ),
			array( array( 'file' ), '', 'Private; credential missing' ),
			array( array( 'file' ), 'profile_0', 'Private via Label &lt;0&gt;' ),
			array( array( 'file', 'file' ), '', 'Private; credential missing' ),
			array( array( 'file', 'file' ), 'profile_1', 'Private via Label &lt;1&gt;' ),
			array( array( 'file', 'constant' ), '', 'Private via Label &lt;1&gt;' ),
			array( array( 'constant' ), 'missing', 'Private; credential missing' ),
		) as list( $sources, $selected, $expected ) ) {
			$profiles = array();
			foreach ( $sources as $index => $source ) {
				$profiles[] = array(
					'id'            => 'profile_' . $index,
					'label'         => 'Label <' . $index . '>',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'configuration-canary' ),
					'source'        => $source,
					'configured'    => true,
				);
			}
			$secrets = $this->createMock( \RAN\Secrets\SecretsFile::class );
			$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'temporarily-offline' )->willReturn( $profiles );
			$secrets->expects( self::never() )->method( 'credential_material' );
			$settings          = new \RAN\Admin\ProviderSettingsPresenter(
				$registry,
				$secrets,
				new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
				new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
			);
			$package_providers = $settings->build_package_list();
			$packages          = array( $this->package( true, $selected ) );
			$package_view      = PackagePagePresenter::plugin();
			$captured          = array();
			foreach ( array( 'ran_booster_admin_package_management_rows', 'ran_booster_admin_package_management_actions' ) as $hook ) {
				$GLOBALS['ran_booster_admin_view_filters'][ $hook ] = array(
					static function ( array $value, mixed ...$arguments ) use ( &$captured ): array {
						$captured[] = array( $value, $arguments );
						return $value;
					},
				);
			}
			$package_view->index(
				$packages,
				$package_providers,
				array(
					'search'    => '',
					'provider'  => '',
					'source'    => '',
					'policy'    => '',
					'attention' => '',
				),
				new \RAN\Admin\DeploymentAdminPresenter()
			);
			self::assertCount( 2, $captured );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inspect all callback object properties for leakage; this test never deserializes data.
			self::assertStringNotContainsString( 'configuration-canary', serialize( $captured ) );
			unset( $GLOBALS['ran_booster_admin_view_filters']['ran_booster_admin_package_management_rows'], $GLOBALS['ran_booster_admin_view_filters']['ran_booster_admin_package_management_actions'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( $expected, $html );
			self::assertStringNotContainsString( 'configuration-canary', $html );
			self::assertStringNotContainsString( '<0>', $html );
		}
	}

	public function test_edit_view_preserves_unknown_provider_identity_and_keeps_confirmed_removal_available(): void {
		$package                   = $this->package();
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array(
				$this->provider_option( 'gh', true ),
				$this->provider_option( 'temporarily-offline', false ),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Git provider unavailable.</div>', $html );
		self::assertStringNotContainsString( '<strong>Git provider unavailable.</strong>', $html );
		self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Git provider unavailable\.</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>~', $html );
		self::assertStringContainsString( '<code>temporarily-offline</code>', $html );
		self::assertStringContainsString( '<code>owner/exact-repository</code>', $html );
		self::assertStringContainsString( '<code>stable-provider-id</code>', $html );
		self::assertStringContainsString( 'This package remains linked, but it cannot be deployed or changed except to turn updates off until its supplying plugin is reinstalled or reactivated in <a href="https://example.test/wp-admin/plugins.php">Plugins</a>.', $html );
		self::assertStringNotContainsString( 'page=ran-booster-extensions', $html );
		self::assertStringNotContainsString( 'tab=temporarily-offline', $html, 'No control may link to the not-found tab of an unregistered provider.' );
		self::assertStringContainsString( '<fieldset  disabled="disabled"', $html );
		self::assertStringContainsString( 'temporarily-offline — Git provider unavailable', $html );
		self::assertStringNotContainsString( 'href="https://github.com/owner/exact-repository"', $html );
		self::assertStringContainsString( 'id="ran-booster-package-edit-form"', $html );
		self::assertStringContainsString( 'form="ran-booster-package-edit-form"', $html );
		self::assertStringContainsString( 'name="ran_booster[credential_id]" value=""', $html );
		self::assertStringContainsString( 'name="ran_booster[branch]" value="release"', $html );
		self::assertStringContainsString( 'name="ran_booster[subdirectory]" value=""', $html );
		self::assertStringContainsString( 'Only Disabled can be saved while the Git provider is unavailable.', $html );
		self::assertMatchesRegularExpression( '/<option value="disabled"\s*>Disabled/', $html );
		self::assertMatchesRegularExpression( '/<option value="manual"[^>]*disabled="disabled"/', $html );
		self::assertMatchesRegularExpression( '/<option value="automatic"[^>]*disabled="disabled"/', $html );
		self::assertMatchesRegularExpression( '/<button[^>]*data-ran-booster-package-settings-save(?![^>]*disabled="disabled")[^>]*data-ran-booster-disable-updates-only="1"/', $html );
		self::assertStringContainsString( 'title="Restore the Git provider before reinstalling."', $html );
		self::assertStringContainsString( 'ran-booster-package-settings__save-actions', $html );
		self::assertStringContainsString( 'ran-booster-package-danger-zone', $html );
		self::assertStringContainsString( 'value="unlink-plugin"', $html );
		self::assertStringContainsString( 'value="unlink-delete-plugin"', $html );
		self::assertSame( 2, substr_count( $html, 'name="ran_booster[confirm_package_removal]" value="1" required' ) );
		self::assertSame( 3, substr_count( $html, 'name="ran_booster[expected_source_revision]" value="1"' ) );
		self::assertStringContainsString( 'name="_ran_booster_reinstall_nonce"', $html );

		// When Updates is already Disabled, Save stays disabled because nothing remains to turn off.
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$disabled_html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<button[^>]*data-ran-booster-package-settings-save[^>]*disabled="disabled"/', $disabled_html );
		self::assertStringNotContainsString( 'data-ran-booster-disable-updates-only="1"', $disabled_html );
	}

	/** @return array<string, array{bool, string}> */
	public static function install_form_without_a_provider_cases(): array {
		return array(
			'single site, Extensions'           => array( false, 'page=ran-booster-extensions' ),
			'multisite, Extensions'             => array( true, 'page=ran-booster-extensions' ),
			'single site, GitHub provider page' => array( false, 'page=ran-booster&tab=gh' ),
			'multisite, GitHub provider page'   => array( true, 'page=ran-booster&tab=gh' ),
		);
	}

	/** @return array<string, string> */
	private static function restore_args( string $target ): array {
		return 'page=ran-booster&tab=gh' === $target
			? array(
				'page' => 'ran-booster',
				'tab'  => 'gh',
			)
			: array( 'page' => 'ran-booster-extensions' );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'install_form_without_a_provider_cases' )]
	public function test_install_form_without_a_provider_says_so_with_one_link_and_no_form( bool $multisite, string $target ): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$package_view                                  = PackagePagePresenter::plugin();
		$package_provider_settings                     = array(
			'default_provider' => '',
			'providers'        => array(),
			'restore_args'     => self::restore_args( $target ),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();

		$base = $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php';
		self::assertStringContainsString( 'No Git provider is available. <a href="' . $base . '?' . str_replace( '&', '&amp;', $target ) . '">Restore one</a> before installing a package.', $html );
		self::assertSame( 1, substr_count( $html, '<a ' ) );
		self::assertStringContainsString( 'Install new plugin', $html );
		self::assertStringNotContainsString( '<form', $html );
	}

	public function test_install_form_without_a_provider_has_no_link_for_a_user_who_cannot_manage_options(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$package_view                             = PackagePagePresenter::plugin();
		$package_provider_settings                = array(
			'default_provider' => '',
			'providers'        => array(),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'No Git provider is available. Restore one before installing a package.', $html );
		self::assertStringNotContainsString( '<a ', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_install_form_without_a_provider_shows_bundled_github_recovery_guidance(): void {
		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $registry, true );
		$notice                    = new GitHubSupplierNotice( $registry );
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => '',
			'providers'        => array(),
			'restore_args'     => array( 'page' => 'ran-booster-extensions' ),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();

		self::assertNotNull( $notice->sentence() );
		self::assertTrue( GitHubSupplierNotice::bundled_failure_active() );
		self::assertStringContainsString( 'No Git provider is available because Booster&#039;s GitHub module could not load.', $html );
		self::assertStringContainsString( 'published release archive', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">WordPress → Plugins</a>', $html );
		self::assertStringContainsString( '<code>composer install</code>', $html );
		self::assertStringContainsString( '<code>vendor/</code>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Troubleshooting → Installation</a>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=support-report">Diagnostic report</a>', $html );
		self::assertStringNotContainsString( 'ran-booster-extensions', $html );
		self::assertStringNotContainsString( 'tab=gh', $html );
		self::assertStringNotContainsString( '<form', $html );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$restricted_html = (string) ob_get_clean();

		self::assertStringContainsString( '<code>composer install</code>', $restricted_html );
		self::assertStringNotContainsString( '<a ', $restricted_html );

		// Supersede failure and conflict surface direct Plugins links instead of the dead-end tab=gh Restore-one loop.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$conflict_registry                        = \RAN\Tests\Admin\Support\GitHubSupplierState::apply(
			new ProviderRegistry(),
			ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT,
			array( 'supplier-a', 'supplier-b' )
		);
		$conflict_registry->seal();
		$conflict_notice           = new GitHubSupplierNotice( $conflict_registry );
		$package_provider_settings = array(
			'default_provider' => '',
			'providers'        => array(),
			'restore_args'     => array(
				'page' => 'ran-booster',
				'tab'  => 'gh',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$conflict_html = (string) ob_get_clean();

		self::assertNotNull( $conflict_notice->sentence() );
		self::assertStringContainsString( 'supplier-a, supplier-b', $conflict_html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a>', $conflict_html );
		self::assertStringNotContainsString( 'Restore one', $conflict_html );
		self::assertStringNotContainsString( 'tab=gh', $conflict_html );
		self::assertStringNotContainsString( '<form', $conflict_html );
	}

	public function test_edit_view_explains_why_github_is_unavailable(): void {
		$package                   = $this->package();
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( array( 'unavailable_message' => 'GitHub is unavailable because <alpha> could not load.' ) + $this->provider_option( 'temporarily-offline', false ) ),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Git provider unavailable.</div>' ) );
		self::assertStringNotContainsString( '<strong>Git provider unavailable.</strong>', $html );
		self::assertStringContainsString( 'GitHub is unavailable because &lt;alpha&gt; could not load.', $html );
		self::assertStringNotContainsString( '<alpha>', $html );
		self::assertStringNotContainsString( 'until its Git provider is registered again', $html );
		self::assertStringNotContainsString( 'tab=temporarily-offline', $html );
	}

	/** @return array<string, array{bool, string}> */
	public static function restore_targets_by_site(): array {
		return array(
			'single site, GitHub provider page' => array( false, 'page=ran-booster&tab=gh' ),
			'multisite, GitHub provider page'   => array( true, 'page=ran-booster&tab=gh' ),
			'multisite, Extensions'             => array( true, 'page=ran-booster-extensions' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'restore_targets_by_site' )]
	public function test_the_edit_page_and_the_list_link_to_where_the_provider_is_restored( bool $multisite, string $target ): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$package                                       = $this->package();
		$package_view                                  = PackagePagePresenter::plugin();
		$package_provider_settings                     = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'temporarily-offline', false ) ),
			'restore_args'     => self::restore_args( $target ),
		);
		$base = $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php';
		$href = $base . '?' . str_replace( '&', '&amp;', $target );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit = (string) ob_get_clean();
		self::assertStringContainsString( 'until its Git provider is <a href="' . $href . '">registered again</a>.', $edit );

		$packages              = array( $package );
		$package_providers     = array();
		$provider_restore_args = array( 'temporarily-offline' => self::restore_args( $target ) );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$list = (string) ob_get_clean();
		self::assertStringContainsString( 'The saved Git provider is unavailable. <a href="' . $href . '">Restore it</a> before deploying this package.', $list );
	}

	public function test_unavailable_provider_notice_escapes_repository_identity(): void {
		$package = $this->package();
		$package->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/<script>', 'id<unsafe>', 'release' ) );
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'temporarily-offline', false ) ),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<code>owner/&lt;script&gt;</code>', $html );
		self::assertStringContainsString( '<code>id&lt;unsafe&gt;</code>', $html );
		self::assertStringNotContainsString( '<script>', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_detached_warning_link_uses_the_network_admin_on_multisite(): void {
		// Booster's pages exist only in the network admin on multisite; the row links share the presenter's base.
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$packages                                      = array( $this->package() );
		$package_view                                  = PackagePagePresenter::plugin();
		$package_providers                             = array();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<a href="https://example.test/wp-admin/network/plugins.php">Plugins</a>', $html );
		self::assertStringNotContainsString( 'https://example.test/wp-admin/plugins.php', $html );
		self::assertStringNotContainsString( 'page=ran-booster-extensions', $html );
	}

	public function test_list_view_labels_unavailable_provider_and_disables_only_deployment_action(): void {
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'exact/exact.php' );
		$packages                                   = array( $this->package() );
		$package_view                               = PackagePagePresenter::plugin();
		$package_providers                          = array(
			array(
				'code'      => 'gh',
				'label'     => 'GitHub',
				'available' => true,
				'deploy'    => true,
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'owner/exact-repository', $html );
		self::assertStringContainsString( 'temporarily-offline', $html );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="high">Git provider unavailable</span>', $html );
		self::assertStringNotContainsString( 'Recover package management', $html );
		self::assertStringNotContainsString( 'recovery=1', $html );
		self::assertStringNotContainsString( 'Review management removal', $html );
		self::assertStringContainsString( 'stable-provider-id', $html );
		self::assertStringContainsString( 'button-update-package"  disabled="disabled"', $html );
		self::assertStringContainsString( 'class="ran-booster-reason-tooltip" data-ran-booster-reason-tooltip', $html );
		self::assertStringContainsString( 'aria-disabled="true" title="Restore the Git provider before reinstalling." aria-describedby="ran-booster-reinstall-reason-1"', $html );
		self::assertStringContainsString( '<span id="ran-booster-reinstall-reason-1" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>Restore the Git provider before reinstalling.</span>', $html );
		self::assertStringContainsString( 'class="alignleft actions bulkactions ran-booster-bulk-actions hide-if-no-js"', $html );
		self::assertStringContainsString( 'class="manage-column column-cb check-column hide-if-no-js"', $html );
		self::assertStringContainsString( 'class="check-column hide-if-no-js"', $html );
		foreach ( array(
			'expected_provider'               => 'temporarily-offline',
			'expected_provider_repository_id' => 'stable-provider-id',
			'expected_repository'             => 'owner/exact-repository',
			'expected_branch'                 => 'release',
			'expected_credential_id'          => '',
			'expected_subdirectory'           => '',
			'expected_private'                => '0',
			'expected_package_slug'           => 'exact',
			'expected_deployment_policy'      => 'automatic',
			'expected_source'                 => 'branch',
			'expected_source_revision'        => '1',
		) as $field => $value ) {
			self::assertStringContainsString(
				'name="ran_booster[' . $field . ']" value="' . $value . '"',
				$html
			);
		}
		self::assertStringContainsString( '>Edit settings<span class="screen-reader-text">: ', $html );
		self::assertStringNotContainsString( '>Unlink plugin</button>', $html );
		self::assertStringNotContainsString( 'name="ran_booster[action]" value="unlink-plugin"', $html );
		self::assertStringContainsString( 'data-ran-booster-bulk-form', $html );
		self::assertStringContainsString( 'name="ran_booster[identifiers][]"', $html );
		self::assertStringContainsString( 'value="exact/exact.php"', $html );
		self::assertStringContainsString( 'form="ran-booster-plugin-bulk-form"', $html );
		self::assertStringContainsString( 'value="activate-plugins">Activate in WordPress</option>', $html );
		self::assertStringContainsString( 'value="deactivate-plugins">Deactivate in WordPress</option>', $html );
		self::assertStringContainsString( 'ran-booster-package-row__wordpress-state', $html );
		self::assertSame( 2, substr_count( $html, 'ran-booster-package-row--wordpress-active' ) );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__wordpress-state">\\s*<span class="ran-booster-package-row__state-label">WordPress<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Active<\\/span>/', $html );
		self::assertStringContainsString( '>WordPress</span>', $html );
		self::assertStringContainsString( '>Active</span>', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__update-state">\\s*<span class="ran-booster-package-row__state-label">Updates<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Automatic<\\/span>/', $html );
		self::assertStringContainsString( '>Automatic</span>', $html );
		self::assertStringContainsString( 'Branch · release', $html );
		self::assertStringNotContainsString( 'Branch · release · Push-to-Deploy', $html );
		self::assertStringContainsString( 'The saved Git provider is unavailable. Reinstall or reactivate its supplying plugin in <a href="https://example.test/wp-admin/plugins.php">Plugins</a> before deploying this package.', $html );
		self::assertStringNotContainsString( 'page=ran-booster-extensions', $html );
		self::assertSame( 1, $this->status_badge_count( $html ) );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-ui-badge' ) );
		self::assertStringContainsString( 'Review package health, deploy saved branches and hand published releases to WordPress.', $html );
		self::assertSame( 0, substr_count( $html, 'Manual deployments run only when an administrator requests one.' ) );
		self::assertStringContainsString( 'Deployment activity', $html );
	}

	public function test_list_view_shows_configured_private_credential_and_bounded_activity_truth(): void {
		$package           = $this->package( true, 'agency_profile' );
		$packages          = array( $package );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(
				(string) $package->get_identifier() => array(
					'latest'          => $this->attempt( 2, 'failed', null ),
					'last_successful' => $this->attempt( 1, 'succeeded', str_repeat( 'a', 40 ) ),
				),
			),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/data-ran-booster-badge-intent="high"[^>]*>Failed<\/span>/', $html );
		self::assertSame( 2, $this->status_badge_count( $html ) );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-ui-badge' ) );
		self::assertStringContainsString( 'Last activity', $html );
		self::assertStringContainsString( '>Failed</span>', $html );
		self::assertStringNotContainsString( str_repeat( 'a', 40 ), $html );
		self::assertStringContainsString( '<time datetime="2026-07-19T00:00:00Z">July 19, 2026 12:00 am</time>', $html );
		self::assertSame( 1, substr_count( $html, 'View details' ) );
		self::assertStringNotContainsString( 'button-update-package"  disabled="disabled"', $html );
	}

	public function test_list_view_disables_private_deployment_when_the_local_credential_identity_is_missing(): void {
		$packages          = array( $this->package( true, 'missing_profile' ) );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-badge-intent="high">Credential unavailable</span>', $html );
		self::assertSame( 1, $this->status_badge_count( $html ) );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-ui-badge' ) );
		self::assertMatchesRegularExpression( '#The saved repository <a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster&amp;tab=[a-z0-9_-]+&amp;view=credentials">credential</a> is unavailable; this private repository cannot be updated\.#', $html );
		self::assertStringContainsString( 'data-ran-booster-update-label>Reinstall</span>', $html );
		self::assertStringContainsString( 'button-update-package"  disabled="disabled"', $html );
		self::assertStringContainsString( 'title="Restore the repository credential before reinstalling."', $html );
		self::assertStringContainsString( 'role="tooltip" hidden>Restore the repository credential before reinstalling.</span>', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__wordpress-state">\\s*<span class="ran-booster-package-row__state-label">WordPress<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Inactive<\\/span>/', $html );
		self::assertStringContainsString( '>WordPress</span>', $html );
		self::assertStringContainsString( '>Inactive</span>', $html );
	}

	public function test_disabled_automation_suppresses_historical_deployment_status(): void {
		$package = $this->package();
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'exact/exact.php' );

		$packages          = array( $package );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(
				(string) $package->get_identifier() => array(
					'latest'          => $this->attempt( 2, 'failed', null ),
					'last_successful' => null,
				),
			),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Deployment: Failed', $html );
		self::assertSame( 2, substr_count( $html, 'ran-booster-package-row--wordpress-active' ) );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__update-state">\\s*<span class="ran-booster-package-row__state-label">Updates<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Disabled<\\/span>/', $html );
		self::assertStringContainsString( '>Updates</span>', $html );
		self::assertStringContainsString( '>Disabled</span>', $html );
		self::assertStringContainsString( 'Branch · release', $html );
		self::assertStringNotContainsString( 'Branch · release · Disabled', $html );
		self::assertStringContainsString( 'Updates are off for this plugin.', $html );
		self::assertStringNotContainsString( 'Booster will not overwrite this package', $html );
		self::assertStringContainsString( 'Git provider', $html );
		self::assertStringContainsString( 'Access', $html );
		self::assertStringContainsString( '>Version</dt>', $html );
		self::assertStringContainsString( 'Last activity', $html );
		self::assertStringContainsString( '>Failed</span>', $html );
		self::assertStringContainsString( 'View details', $html );
		self::assertStringNotContainsString( 'Last successful revision', $html );
		self::assertStringContainsString( 'Last succeeded', $html );
		self::assertStringContainsString( 'ran-booster-package-row__update-form', $html );
		self::assertStringContainsString( 'data-ran-booster-update-label>Reinstall</span>', $html );
		self::assertStringContainsString( 'button-update-package"  disabled="disabled"', $html );
		self::assertStringContainsString( 'title="Set Updates to Manual or Automatic before reinstalling."', $html );
		self::assertStringContainsString( 'role="tooltip" hidden>Set Updates to Manual or Automatic before reinstalling.</span>', $html );
		self::assertStringContainsString( 'data-update-can-run="0"', $html );
		self::assertStringContainsString( '>Edit settings<span class="screen-reader-text">: ', $html );
		self::assertMatchesRegularExpression(
			'/data-ran-booster-package-checkbox(?![^>]*disabled="disabled")[^>]*>/',
			$html
		);
		self::assertStringContainsString( 'data-package-type-label="plugins"', $html );
		self::assertStringContainsString( '0 plugins selected', $html );
	}

	public function test_list_reinstall_wires_its_disabled_reason_and_the_one_that_outlasts_a_run(): void {
		$in_progress = 'A reinstall is already in progress.';
		$disabled    = 'Set Updates to Manual or Automatic before reinstalling.';
		$review      = 'Review the prior deployment in Activity before reinstalling.';
		$offline     = 'Restore the Git provider before reinstalling.';
		$cases       = array(
			'enabled'                       => array( DeploymentPolicy::MANUAL, true, null, '', null ),
			'disabled policy'               => array( DeploymentPolicy::DISABLED, true, null, $disabled, null ),
			'running, enabled afterwards'   => array( DeploymentPolicy::MANUAL, true, 'running', $in_progress, $review ),
			'running with updates disabled' => array( DeploymentPolicy::DISABLED, true, 'running', $in_progress, $disabled ),
			'queued without a provider'     => array( DeploymentPolicy::MANUAL, false, 'queued', $in_progress, $offline ),
		);
		foreach ( $cases as $label => list( $policy, $registered, $state, $reason, $settled ) ) {
			$package = $this->package();
			$package->set_deployment_policy( $policy );
			$packages          = array( $package );
			$package_view      = PackagePagePresenter::plugin();
			$package_providers = $registered ? array( $this->package_list_provider() ) : array();
			$package_activity  = array(
				'items'       => array(
					(string) $package->get_identifier() => array(
						'latest'          => null === $state ? null : $this->attempt( 5, $state, null ),
						'last_successful' => null,
					),
				),
				'unavailable' => false,
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			$tag  = preg_match( '/<button\b[^>]*data-ran-booster-update-button[^>]*>/s', $html, $matches ) ? $matches[0] : '';

			self::assertNotSame( '', $tag, $label );
			self::assertSame( '' !== $reason, str_contains( $tag, 'aria-describedby="ran-booster-reinstall-reason-1"' ), $label );
			self::assertSame( '' !== $reason, str_contains( $html, 'class="ran-booster-reason-tooltip" data-ran-booster-reason-tooltip>' ), $label );
			self::assertStringContainsString( 'id="ran-booster-reinstall-reason-1" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>' . $reason . '</span>', $html, $label );
			if ( null === $settled ) {
				self::assertStringNotContainsString( 'data-ran-booster-settled-reason', $tag, $label );
			} else {
				self::assertStringContainsString( 'data-ran-booster-settled-reason="' . $settled . '"', $tag, $label );
			}
		}
	}

	public function test_manual_automation_remains_independent_from_word_press_activation(): void {
		$package = $this->package();
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$packages          = array( $package );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'ran-booster-package-row--wordpress-active', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__wordpress-state">\\s*<span class="ran-booster-package-row__state-label">WordPress<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Inactive<\\/span>/', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__update-state">\\s*<span class="ran-booster-package-row__state-label">Updates<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-informational-intent" data-ran-booster-badge data-ran-booster-badge-intent="informational">Manual<\\/span>/', $html );
		self::assertStringContainsString( '>Manual</span>', $html );
		self::assertStringContainsString( 'Branch · release', $html );
		self::assertStringNotContainsString( 'Branch · release · Manual', $html );
	}

	public function test_a_paused_package_shows_its_badge_status_and_settings_link(): void {
		// Whichever capability double loads first serves the suite; the shared explicit grant wins in each.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		try {
			$this->assert_paused_package_views();
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	private function assert_paused_package_views(): void {
		$package           = $this->package();
		$packages          = array( $package );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(),
			'unavailable' => false,
		);
		$package_paused    = array( $package->get_identifier() );

		$pill    = '/ran-booster-package-row__update-state">\s*<span class="ran-booster-package-row__state-label">Updates<\/span>\s*<span [^>]*>Automatic<\/span>\s*<span [^>]*data-ran-booster-badge-intent="medium">Paused<\/span>\s*<\/p>/';
		$summary = static fn ( string $html ): string => preg_match( '/ran-booster-package-row__summary">(.*?)<p class="ran-booster-package-row__management">/s', $html, $matches ) ? $matches[1] : '';
		// The package's own Activity filter: the current `activity_package` triple, never the legacy subject keys Activity clears with a notice.
		$package_filter = 'activity_package=' . rawurlencode( (string) wp_json_encode( array( (string) $package->get_provider_code(), $package_view->get_type(), (string) $package->get_identifier() ) ) );
		$paused         = '<p class="ran-booster-package-row__status-line">Updates are paused by a <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>.</p>';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		// The Paused pill sits beside the Updates mode, not in the status slot.
		self::assertMatchesRegularExpression( $pill, $html );
		self::assertSame( 1, substr_count( $html, '>Paused</span>' ) );
		self::assertStringNotContainsString( 'Paused', $summary( $html ) );
		self::assertStringContainsString( $paused, $html );

		// A failed deployment keeps its own badge and guidance; the pill stays.
		$package_activity['items'][ (string) $package->get_identifier() ] = array(
			'latest'          => $this->attempt( 2, 'failed', null ),
			'last_successful' => null,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( $pill, $html );
		self::assertStringContainsString( 'data-ran-booster-activity-badge>Failed</span>', $summary( $html ) );
		self::assertMatchesRegularExpression( '#The latest branch deployment failed\. Open <a href="[^"]*panel=activity[^"]*' . preg_quote( $package_filter, '#' ) . '">deployment activity</a> for details#', $html );
		self::assertStringNotContainsString( 'activity_subject', $html );

		// A deployment awaiting review keeps its own badge and guidance; the pill stays.
		$package_activity['items'][ (string) $package->get_identifier() ]['latest'] = $this->attempt( 2, 'needs_attention', null );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( $pill, $html );
		self::assertStringContainsString( 'data-ran-booster-activity-badge>', $summary( $html ) );
		self::assertMatchesRegularExpression( '#awaiting operator review\. It is not running\. Open <a href="[^"]*panel=activity[^"]*">deployment activity</a> and record#', $html );
		self::assertStringNotContainsString( $paused, $html );

		// A run the pause itself refused does not show Failed.
		$package_activity['items'][ (string) $package->get_identifier() ]['latest'] = $this->attempt( 2, 'failed', null, outcome_code: 'source_paused' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( $pill, $html );
		self::assertStringNotContainsString( 'Failed', $summary( $html ) );
		self::assertStringContainsString( $paused, $html );
		self::assertStringContainsString( 'data-attempt-state="skipped"', $html );
		self::assertStringContainsString( 'ran-booster-deployment-state--skipped" data-ran-booster-badge data-ran-booster-badge-intent="none" data-ran-booster-activity-state>Skipped</span>', $html );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-paused-status hidden>Updates are paused by a <a' ) );

		// After the pause is lifted the old run still reads Skipped, never Failed.
		$package_activity['items'][ (string) $package->get_identifier() ]['latest'] = $this->attempt( 2, 'failed', null, outcome_code: 'source_paused' );
		$lifted_paused  = $package_paused;
		$package_paused = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html           = (string) ob_get_clean();
		$package_paused = $lifted_paused;
		self::assertStringNotContainsString( 'Failed', $html );
		self::assertStringNotContainsString( 'data-ran-booster-paused-status', $html );
		self::assertStringContainsString( '>Skipped</span>', $html );

		// A queued deployment shows its badge, and the row still says why it will not run.
		$package_activity['items'][ (string) $package->get_identifier() ]['latest'] = $this->attempt( 3, 'queued', null );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( $pill, $html );
		self::assertStringContainsString( 'data-ran-booster-activity-badge>Queued</span>', $summary( $html ) );
		self::assertStringContainsString( $paused, $html );
		$package_activity['items'] = array();

		// A release badge keeps the status slot; a release failure also keeps its guidance.
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		foreach ( array(
			'error'   => array( 'Needs attention', '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=' . rawurlencode( (string) $package->get_identifier() ) . '&amp;ran_booster_open_advanced=1#ran-booster-advanced-source-settings">The release assets are invalid.</a>' ),
			'pending' => array( 'Update available', 'Updates are paused by a <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>.' ),
		) as $tone => [ $badge, $line ] ) {
			$package_extension_rows = array(
				(string) $package->get_identifier() => array(
					'badges' => array(
						array(
							'label' => $badge,
							'tone'  => $tone,
						),
					),
					'status' => 'error' === $tone ? 'The release assets are invalid.' : 'Version 1.0.0 is installed; version 1.1.0 is available.',
				),
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertMatchesRegularExpression( $pill, $html, $tone );
			self::assertStringContainsString( '>' . $badge . '</span>', $summary( $html ), $tone );
			self::assertStringNotContainsString( 'activity_subject', $html, $tone );
			self::assertStringContainsString( '<p class="ran-booster-package-row__status-line">' . $line . '</p>', $html, $tone );
		}
		$package->set_source( PackageSource::BRANCH, 3 );
		$package_extension_rows = array();
		$package_paused         = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( '>Paused</span>', $html, 'An unpaused row has no pill.' );

		$package_provider_settings        = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'temporarily-offline', true ) ),
		);
		$package_paused                   = true;
		$development_environment_detected = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html                             = (string) ob_get_clean();
		$development_environment_detected = false;

		// The sentence sits once, in Updates under the select and above the local edits notice; Reinstall sits in the Update source footer enabled so click refuses like the list (#1599, #1146).
		self::assertSame( 1, substr_count( $html, 'Updates are paused by a <a' ), 'The paused notice shows once.' );
		self::assertMatchesRegularExpression( '/id="ran-booster-package-operation-heading"[^>]*>Updates<\/h3>.*<\/p>\s*<\/div>\s*<div [^>]*data-ran-booster-ui-notice-intent="warning"><div [^>]*><p>Updates are paused by a <a href="[^"]*page=ran-booster-settings#ran-booster-general-branch_sources">site setting<\/a>\. Changes here are saved and apply only when re-enabled\.<\/p>.*Making local edits\? Choose Disabled\./s', $html );
		self::assertStringNotContainsString( 'ran-booster-package-operation-settings__actions', $html );
		self::assertStringContainsString( 'data-ran-booster-update-source-footer', $html );
		$reinstall_tag = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
		self::assertNotSame( '', $reinstall_tag );
		self::assertSame( 0, preg_match( '/\sdisabled(\s|>)/', $reinstall_tag ) );
		self::assertStringContainsString( 'aria-disabled="false"', $reinstall_tag );
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="1"', $reinstall_tag );
		self::assertStringContainsString( 'data-update-can-run="1"', $reinstall_tag );
		self::assertStringNotContainsString( 'title="Updates are paused by a site setting."', $reinstall_tag );
		self::assertStringNotContainsString( 'role="tooltip" hidden>Updates are paused by a site setting.</span>', $html );
		self::assertMatchesRegularExpression( '/summary-grid__label">\s*Updates\s*<span [^>]*data-ran-booster-badge-intent="medium">Paused<\/span>\s*<\/p>\s*<p class="ran-booster-package-summary__value">.*?<span>Automatic<\/span>.*?<\/p>/s', $html );

		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$package_source = array(
			'current'     => PackageSource::RELEASE_ASSET->value,
			'selected'    => PackageSource::RELEASE_ASSET->value,
			'unavailable' => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>.', $html, 'Paused sentence links to Branch sources.' );

		$package_paused = false;
		$package_source = null;
		$package->set_source( PackageSource::BRANCH, 3 );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Updates are paused', $html );
		self::assertMatchesRegularExpression( '/summary-grid__label">\s*Updates\s*<\/p>/', $html );
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="1"', $html );
	}

	public function test_theme_list_does_not_offer_or_display_plugin_activation_controls(): void {
		$packages          = array( $this->package() );
		$package_view      = PackagePagePresenter::theme();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'value="activate-plugins"', $html );
		self::assertStringNotContainsString( 'value="deactivate-plugins"', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__wordpress-state">\\s*<span class="ran-booster-package-row__state-label">WordPress<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Inactive<\\/span>/', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__update-state">\\s*<span class="ran-booster-package-row__state-label">Updates<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Automatic<\\/span>/', $html );
		self::assertStringContainsString( '>Updates</span>', $html );
		self::assertStringContainsString( '>Automatic</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-package-row--wordpress-active', $html );
		self::assertStringContainsString( 'Branch · release', $html );
	}

	public function test_release_managed_edit_view_keeps_core_and_add_on_forms_separate(): void {
		$package = $this->package();
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'temporarily-offline', true ) ),
		);
		$package_extension_panels  = array(
			'<section><h3>Published releases</h3><form method="POST"><input name="ran_booster_release_deployments[action]" value="return_to_branch"><button>Release to branch deploys</button></form></section>',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Update source unavailable', $html );
		self::assertStringNotContainsString( 'data-ran-booster-advanced-source-settings', $html );
		self::assertStringContainsString( 'Current source', $html );
		self::assertStringContainsString( 'Updates', $html );
		self::assertStringNotContainsString( 'id="ran-booster-package-edit-form"', $html );
		self::assertStringNotContainsString( 'id="ran-booster-provider"', $html );
		self::assertStringContainsString( 'Published releases', $html );
		self::assertStringNotContainsString( 'Release controls are unavailable', $html );
		self::assertStringContainsString( 'ran_booster_release_deployments[action]', $html );
		self::assertSame( 3, substr_count( $html, '<form' ) );
		self::assertStringContainsString( 'value="unlink-plugin"', $html );
		self::assertStringContainsString( 'value="unlink-delete-plugin"', $html );

		$package_extension_panels = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$without_add_on = (string) ob_get_clean();

		self::assertStringContainsString(
			'Update source unavailable',
			$without_add_on
		);
		self::assertStringNotContainsString( 'release deployments add-on', $without_add_on );
		self::assertSame( 2, substr_count( $without_add_on, '<form' ) );
		self::assertStringContainsString( 'value="unlink-plugin"', $without_add_on );
		self::assertStringContainsString( 'value="unlink-delete-plugin"', $without_add_on );
	}

	public function test_release_managed_edit_routes_webhook_management_to_the_repository_page(): void {
		$package = $this->package();
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'temporarily-offline', true ) ),
		);
		$package_source            = array(
			'current'           => PackageSource::RELEASE_ASSET->value,
			'selected'          => PackageSource::BRANCH->value,
			'unavailable'       => false,
			'advanced_sections' => array( '<div class="ran-booster-release-return"><ul class="ran-booster-readiness-list"><!-- ran-booster:return-branch-webhook-readiness --></ul></div>' ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		// Releases packages inject webhook readiness rows into Switch to branch Step 2 instead of a nested Step 1 disclosure (#894, #1639).
		self::assertStringNotContainsString( 'id="ran-booster-branch-readiness"', $html );
		self::assertStringContainsString( '<strong>Webhook secret</strong>', $html );
		self::assertStringContainsString( '<strong>Webhook receiver</strong>', $html );
		self::assertStringContainsString( 'panel=repositories&amp;repository=stable-provider-id"', $html );
		self::assertStringNotContainsString( 'repository_view', $html );
		self::assertStringNotContainsString( 'id="ran-booster-repository-branch"', $html );
		self::assertStringNotContainsString( 'ran-booster-branch-settings', $html );

		$package_source['selected']          = PackageSource::RELEASE_ASSET->value;
		$package_source['advanced_sections'] = array( '<div class="ran-booster-release-return">Step 1 choose</div>' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$release_view = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook setup', $release_view );
		self::assertStringNotContainsString( 'id="ran-booster-branch-readiness"', $release_view );
		self::assertStringNotContainsString( '>Manage webhooks</a>', $release_view );
	}

	public function test_release_managed_list_uses_the_existing_deployment_position_and_read_only_summary(): void {
		$package = $this->package();
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$packages                  = array( $package );
		$package_view              = PackagePagePresenter::plugin();
		$package_providers         = array( $this->package_list_provider() );
		$package_activity          = array(
			'items'       => array(
				'exact/exact.php' => array(
					'latest'          => $this->attempt( 4, 'queued', null ),
					'last_successful' => null,
				),
			),
			'unavailable' => false,
		);
		$package_extension_rows    = array(
			'exact/exact.php' => array(
				'badges' => array(
					array(
						'label' => 'Release available',
						'tone'  => 'ok',
					),
				),
				'status' => 'Installed 1.0.0; latest <1.1.0>.',
			),
		);
		$package_extension_actions = array(
			'exact/exact.php' => array(
				'fixture:manage'  => array(
					'key'           => 'fixture:manage',
					'label'         => 'Manage releases',
					'type'          => 'link',
					'url'           => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=exact%2Fexact.php',
					'hidden'        => array(),
					'disabled'      => false,
					'external'      => false,
					'described_by'  => '',
					'screen_reader' => '',
				),
				'fixture:refresh' => array(
					'key'           => 'fixture:refresh',
					'label'         => 'Check published releases',
					'type'          => 'post',
					'url'           => 'https://example.test/wp-admin/admin-post.php',
					'hidden'        => array(
						'action'                   => 'fixture_refresh_release',
						'_wpnonce'                 => 'release-nonce',
						'expected_type'            => 'plugin',
						'expected_identifier'      => 'exact/exact.php',
						'expected_source_revision' => '2',
					),
					'disabled'      => false,
					'external'      => false,
					'described_by'  => '',
					'screen_reader' => '',
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Releases', $html );
		self::assertStringContainsString( 'Filter by update source', $html );
		self::assertStringContainsString( 'All update sources', $html );
		self::assertMatchesRegularExpression( '/<option value="release_asset"\s*>Releases<\/option>/', $html );
		self::assertMatchesRegularExpression( '/ran-booster-package-row__update-state">\\s*<span class="ran-booster-package-row__state-label">Updates<\\/span>\\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Automatic<\\/span>/', $html );
		self::assertStringContainsString( '>Automatic</span>', $html );
		self::assertStringNotContainsString( 'Published releases · WordPress automatic updates', $html );
		self::assertStringContainsString( 'Release available', $html );
		self::assertStringContainsString( 'Installed 1.0.0; latest &lt;1.1.0&gt;.', $html );
		self::assertStringContainsString( 'Manage releases', $html );
		self::assertStringContainsString( 'action="https://example.test/wp-admin/admin-post.php"', $html );
		self::assertStringContainsString( 'name="action" value="fixture_refresh_release"', $html );
		self::assertStringContainsString( 'name="expected_source_revision" value="2"', $html );
		self::assertMatchesRegularExpression( '/Check published releases(?:<\/span>)?\s*<\/button>/', $html );
		self::assertStringNotContainsString( 'data-ran-booster-update-label>Reinstall queued</span>', $html );
		self::assertStringNotContainsString( 'update-core.php', $html );
		self::assertStringNotContainsString( 'ran-booster-package-row__update-form', $html );
		self::assertStringNotContainsString( 'data-update-can-run', $html );
		self::assertStringNotContainsString( 'data-ran-booster-package-progress', $html );
		self::assertStringNotContainsString( 'Deployment activity', $html );
		self::assertStringContainsString( 'Release details', $html );
		self::assertSame( 0, substr_count( $html, 'button-update-package' ) );
		self::assertSame( 1, $this->status_badge_count( $html ) );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-ui-badge' ) );
	}

	public function test_list_view_makes_active_and_needs_attention_attempts_explicit(): void {
		foreach ( array(
			'queued'          => array( 'Reinstall queued', true ),
			'running'         => array( 'Reinstall in progress…', true ),
			'needs_attention' => array( 'Needs attention', false ),
		) as $state => $expectation ) {
			list( , $spins )   = $expectation;
			$package           = $this->package( true, 'agency_profile' );
			$packages          = array( $package );
			$package_view      = PackagePagePresenter::plugin();
			$package_providers = array( $this->package_list_provider() );
			$package_activity  = array(
				'items'       => array(
					(string) $package->get_identifier() => array(
						'latest'          => $this->attempt( 3, $state, null ),
						'last_successful' => null,
					),
				),
				'unavailable' => false,
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();

			self::assertStringContainsString( 'disabled="disabled"', $html );
			self::assertStringContainsString( 'data-ran-booster-update-label>Reinstall</span>', $html );
			self::assertSame( $spins, str_contains( $html, 'ran-booster-update-is-active' ) );
		}
	}

	public function test_resolved_needs_attention_history_does_not_disable_abranch_retry(): void {
		$package           = $this->package( true, 'agency_profile' );
		$packages          = array( $package );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->package_list_provider() );
		$package_activity  = array(
			'items'       => array(
				(string) $package->get_identifier() => array(
					'latest'          => $this->attempt( 5, 'needs_attention', null, true ),
					'last_successful' => null,
				),
			),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( '>Deployment: Needs attention</span>', $html );
		self::assertStringContainsString( '>Needs attention</span>', $html );
		self::assertStringContainsString( 'data-ran-booster-update-label>Reinstall</span>', $html );
		self::assertStringNotContainsString( 'button-update-package"  disabled="disabled"', $html );
	}

	public function test_repository_field_omits_provider_locator_helper_text(): void {
		$package_view              = PackagePagePresenter::plugin();
		$repository_value          = 'group/subgroup/example-plugin';
		$provider_browse_available = false;
		$release_managed           = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/repository.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Repository locator supplied by', $html );
		self::assertStringNotContainsString( 'Repository account and name', $html );
		self::assertStringContainsString( 'name="ran_booster[repository]"', $html );
		self::assertStringContainsString( 'data-ran-booster-browse-available="0"', $html );
		self::assertStringContainsString( '>Look up</button>', $html );
	}

	public function test_repository_picker_remains_visible_for_browsing_providers(): void {
		$package_view              = PackagePagePresenter::plugin();
		$repository_value          = 'owner/example-plugin';
		$provider_browse_available = true;
		$release_managed           = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/repository.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="ran_booster[repository]"', $html );
		self::assertStringContainsString( 'data-ran-booster-browse-available="1"', $html );
		self::assertStringContainsString( '>Look up</button>', $html );
		self::assertStringNotContainsString( 'hidden disabled="disabled"', $html );
	}

	public function test_development_warning_envelope_and_link_conditions(): void {
		foreach ( array(
			array( 'manual', true, true, 'branch', false, true ),
			array( 'automatic', true, true, 'branch', false, true ),
			array( 'disabled', true, true, 'branch', true, true ),
			array( 'manual', true, false, 'branch', false, false ),
			array( 'automatic', true, true, 'release_asset', false, false ),
			array( 'manual', false, true, 'branch', false, false ),
		) as list( $deployment_policy, $development_environment_detected, $provider_webhook_available, $package_automation_source, $hidden, $links ) ) {
			$provider_code = 'gh';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
			$html = (string) ob_get_clean();
			if ( ! $development_environment_detected ) {
				self::assertStringNotContainsString( 'data-ran-booster-local-development-warning', $html );
				continue;
			}
			$actions_pattern = $links
				? '\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*panel=push-to-deploy#ran-booster-webhook-secrets-heading">Push-to-Deploy setting<\/a>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*tab=documentation#ran-booster-push-to-deploy">Docs<\/a>\s*<\/div>'
				: '';
			self::assertMatchesRegularExpression( '/<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-local-development-warning' . ( $hidden ? ' hidden' : '' ) . ' data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Making local edits\? Choose Disabled\.<\/div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>\s*Manual and Automatic can overwrite local changes when an update or reinstall runs\.\s*<\/p>\s*<\/div>' . $actions_pattern . '\s*<svg class="ran-wp-ui-notice__icon"[^>]*>.*?<\/svg>\s*<\/div>/s', $html );
			if ( ! $links ) {
				self::assertStringNotContainsString( 'ran-wp-ui-notice__actions', $html );
				self::assertStringNotContainsString( 'Push-to-Deploy setting</a>', $html );
			}
		}
	}

	/** @return iterable<string, array{string}> */
	public static function branch_readiness_link_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'branch_readiness_link_ids' )]
	public function test_branch_readiness_link_keeps_the_saved_repository_id( string $saved_id ): void {
		$provider_code              = 'gh';
		$provider_repository_id     = $saved_id;
		$provider_webhook_available = true;
		$repository_value           = 'owner/repo';
		$branch_value               = 'main';
		$saved_subdirectory_value   = '';
		$deployment_policy          = DeploymentPolicy::AUTOMATIC->value;
		$package_branch_readiness   = array( 'repository' => array( 'repository_id' => $saved_id ) );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();
		if ( 1 !== preg_match( '~href="([^"]+)">Manage webhooks</a>~', $html, $matches ) ) {
			self::fail( 'Branch readiness must link to the repository webhook settings.' );
		}
		$parts = wp_parse_url( html_entity_decode( $matches[1] ) );
		self::assertIsArray( $parts );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		self::assertSame( $saved_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
	}

	public function test_deployment_policy_disables_automatic_without_webhook_support(): void {
		$deployment_policy                = DeploymentPolicy::AUTOMATIC->value;
		$provider_webhook_available       = false;
		$provider_code                    = 'temporarily-offline';
		$development_environment_detected = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'class="ran-booster-deployment-policy-input"', $html );
		self::assertMatchesRegularExpression( '/value="automatic"[^>]*disabled="disabled"/', $html );
		self::assertStringContainsString( 'Automatic deployment is unavailable', $html );
		self::assertStringNotContainsString( 'data-ran-booster-local-development-warning', $html );
		self::assertStringNotContainsString( 'Making local edits? Choose Disabled.', $html );
	}

	public function test_deployment_policy_enables_automatic_for_webhook_providers(): void {
		$deployment_policy                = DeploymentPolicy::AUTOMATIC->value;
		$provider_webhook_available       = true;
		$provider_code                    = 'gh';
		$development_environment_detected = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/value="automatic"[^>]*selected="selected"/', $html );
		self::assertDoesNotMatchRegularExpression( '/value="automatic"[^>]*disabled="disabled"/', $html );
		self::assertStringContainsString( 'class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning"', $html );
		self::assertStringContainsString( 'data-ran-booster-local-development-warning', $html );
		self::assertStringContainsString( 'Making local edits? Choose Disabled.', $html );
		self::assertStringContainsString( 'Push-to-Deploy setting', $html );
		self::assertStringContainsString( 'Manual and Automatic can overwrite local changes when an update or reinstall runs.', $html );
		self::assertStringContainsString( 'tab=gh&amp;panel=push-to-deploy#ran-booster-webhook-secrets-heading', $html );
	}

	public function test_deployment_policy_hides_local_warning_when_automation_is_disabled(): void {
		$deployment_policy                = DeploymentPolicy::DISABLED->value;
		$provider_webhook_available       = true;
		$provider_code                    = 'gh';
		$development_environment_detected = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-local-development-warning hidden', $html );
		self::assertStringContainsString( 'Making local edits? Choose Disabled.', $html );
	}

	/**
	 * Renders the Updates field in the Package operation card layout.
	 *
	 * @return string The field HTML.
	 */
	private function render_operation_policy( bool $with_notice, string $source, string $policy = DeploymentPolicy::MANUAL->value ): string {
		$deployment_policy                = $policy;
		$provider_webhook_available       = true;
		$provider_code                    = 'gh';
		$package_automation_source        = $source;
		$development_environment_detected = $with_notice;
		$package_operation_layout         = true;
		$package_field_layout             = 'grid';
		$package_field_form               = 'ran-booster-package-edit-form';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param array<string,string> $needles
	 * @return array<string,int>
	 */
	private function positions_in_order( string $html, array $needles ): array {
		$positions = array();
		$previous  = -1;
		foreach ( $needles as $name => $needle ) {
			$position = strpos( $html, $needle, max( 0, $previous ) );
			if ( false === $position ) {
				self::fail( 'Missing or out of order: ' . $name );
			}
			self::assertGreaterThan( $previous, $position, $name );
			$positions[ $name ] = $position;
			$previous           = $position;
		}
		return $positions;
	}

	public function test_operation_layout_orders_label_select_description_then_notice_for_releases(): void {
		$html = $this->render_operation_policy( true, 'release_asset' );

		$this->positions_in_order(
			$html,
			array(
				'label'       => '<label for="ran-booster-deployment-policy">',
				'select'      => 'name="ran_booster[deployment_policy]"',
				'description' => 'Manual waits for an administrator. Automatic installs validated releases.',
				'notice'      => 'data-ran-booster-local-development-warning',
			)
		);
		// The description stays in the label/select group; the notice is a sibling after it and no inline action wrapper exists.
		self::assertMatchesRegularExpression( '/<\/select>\s*<\/div>\s*<p class="description">[^<]*<\/p>\s*<\/div>\s*<div class="notice notice-warning inline ran-wp-ui-notice/', $html );
		self::assertSame( 1, substr_count( $html, 'ran-booster-deployment-policy-group' ) );
		self::assertStringNotContainsString( 'deployment-policy-row--with-action', $html );
		self::assertStringNotContainsString( 'ran-booster-package-operation-settings__actions', $html );
	}

	public function test_operation_layout_shows_the_branch_description_under_the_select(): void {
		$html = $this->render_operation_policy( true, 'branch' );

		$this->positions_in_order(
			$html,
			array(
				'label'       => '<label for="ran-booster-deployment-policy">',
				'select'      => 'name="ran_booster[deployment_policy]"',
				'description' => 'Manual waits for an administrator. Automatic deploys on push.',
				'notice'      => 'data-ran-booster-local-development-warning',
			)
		);
		// With the notice present its links live in the notice, not the description.
		self::assertSame( 1, substr_count( $html, 'Push-to-Deploy setting' ) );
	}

	public function test_operation_layout_branch_description_keeps_push_to_deploy_links_without_the_notice(): void {
		$html = $this->render_operation_policy( false, 'branch' );

		self::assertStringNotContainsString( 'data-ran-booster-local-development-warning', $html );
		self::assertMatchesRegularExpression( '/Automatic deploys on push\.\s*<br\/><a [^>]*>Push-to-Deploy setting<\/a> \| <a [^>]*>Docs<\/a>\s*<\/p>/', $html );
	}

	public function test_operation_layout_hides_the_notice_when_disabled_and_keeps_the_description_first(): void {
		$html = $this->render_operation_policy( true, 'release_asset', DeploymentPolicy::DISABLED->value );

		self::assertMatchesRegularExpression( '/<div class="notice notice-warning inline[^>]* data-ran-booster-local-development-warning hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">/', $html );
		$this->positions_in_order(
			$html,
			array(
				'select'      => 'name="ran_booster[deployment_policy]"',
				'description' => 'Manual waits for an administrator',
				'notice'      => 'data-ran-booster-local-development-warning',
			)
		);
	}

	public function test_operation_layout_renders_no_action_wrapper(): void {
		$html = $this->render_operation_policy( true, 'release_asset' );

		self::assertStringNotContainsString( 'ran-booster-package-operation-settings__actions', $html );
		self::assertStringContainsString( 'class="ran-booster-deployment-policy-row"', $html );
		$this->positions_in_order(
			$html,
			array(
				'select'      => '<select',
				'description' => 'class="description"',
				'notice'      => 'data-ran-booster-local-development-warning',
			)
		);
	}

	public function test_operation_layout_without_notice_has_no_notice_markup(): void {
		$html = $this->render_operation_policy( false, 'release_asset' );

		self::assertStringNotContainsString( 'data-ran-booster-local-development-warning', $html );
		self::assertStringNotContainsString( 'class="notice', $html );
		self::assertStringContainsString( 'Manual waits for an administrator', $html );
	}

	public function test_non_operation_policy_field_has_no_branch_description(): void {
		$deployment_policy                = DeploymentPolicy::MANUAL->value;
		$provider_webhook_available       = true;
		$provider_code                    = 'gh';
		$package_automation_source        = 'branch';
		$development_environment_detected = false;
		$package_field_layout             = 'grid';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Automatic deploys on push.', $html );
		self::assertStringContainsString( 'Push-to-Deploy setting', $html );
	}

	public function test_deployment_policy_offers_automatic_word_press_updates_for_published_releases(): void {
		$deployment_policy                = DeploymentPolicy::AUTOMATIC->value;
		$provider_webhook_available       = false;
		$provider_code                    = 'gh';
		$package_automation_source        = 'release_asset';
		$development_environment_detected = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/value="automatic"[^>]*selected="selected"/', $html );
		self::assertDoesNotMatchRegularExpression( '/value="automatic"[^>]*disabled="disabled"/', $html );
		self::assertStringContainsString( 'Automatic — install published releases', $html );
		self::assertStringContainsString( 'Manual waits for an administrator. Automatic installs validated releases.', $html );
		self::assertStringNotContainsString( 'Automatic lets WordPress install validated published updates', $html );
		self::assertStringNotContainsString( 'NOTICE:', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy setting', $html );
	}

	public function test_credential_field_escapes_display_values_and_preserves_provider_selection(): void {
		$provider_code          = 'fixture';
		$selected_credential_id = 'profile"selected';
		$provider_options       = array(
			array(
				'code'                => 'fixture',
				'credential_profiles' => array(
					array(
						'id'         => $selected_credential_id,
						'label'      => '<script>credential-label</script>',
						'kind'       => 'api-key',
						'kind_label' => 'API "key"',
						'detail'     => 'tenant: <img src=x>',
						'source'     => 'file',
						'configured' => true,
					),
				),
			),
			array(
				'code'                => 'other"provider',
				'credential_profiles' => array(
					array(
						'id'         => 'other-profile',
						'label'      => 'Other credential',
						'kind'       => 'api-key',
						'kind_label' => 'API key',
						'detail'     => '',
						'source'     => 'file',
						'configured' => true,
					),
				),
			),
			array(
				'code'                => 'unavailable',
				'credential_profiles' => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/credential.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '&lt;script&gt;credential-label&lt;/script&gt; — API &quot;key&quot; · tenant: &lt;img src=x&gt;', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertMatchesRegularExpression( '/value="profile&quot;selected"[^>]*selected="selected"/', $html );
		self::assertMatchesRegularExpression( '/value="other-profile"[^>]*data-provider="other&quot;provider"[^>]*disabled="disabled"[^>]*hidden/', $html );
	}

	public function test_package_form_uses_neutral_credential_example_and_provider_setup_summary_verbatim(): void {
		$summary  = 'Provider-supplied permission summary for fixture.';
		$provider = new class( $summary ) implements \RAN\RepositoryProvider\RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly string $summary ) {
			}

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata(
					\RAN\RepositoryProvider\ProviderCode::parse( 'fixture' ),
					'Fixture provider',
					'https://fixtures.example.test/',
					'Owner',
					new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
						array(),
						array(),
						new \RAN\RepositoryProvider\Admin\ProviderSetupMetadata(
							$this->summary,
							array(
								array(
									'label' => 'Fixture docs',
									'url'   => 'https://fixtures.example.test/docs/tokens',
								),
							),
							'Repository settings',
							'Push events',
							'https://fixtures.example.test/docs/webhooks',
							'https://fixtures.example.test/docs/deliveries'
						)
					)
				);
			}
		};
		$registry = new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) );
		$secrets  = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );
		$presenter = new \RAN\Admin\ProviderSettingsPresenter(
			$registry,
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);
		$form      = $presenter->build_package_form( 'fixture' );

		self::assertSame( 'an access token', $form['providers'][0]['credential_example'] ?? null );
		self::assertSame( '', $form['providers'][0]['credential_permission_hint'] ?? null );

		$supplied_provider  = new class() implements \RAN\RepositoryProvider\RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata(
					\RAN\RepositoryProvider\ProviderCode::parse( 'supplied' ),
					'Supplied',
					'https://supplied.example.test/',
					'Owner',
					new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
						array(),
						array(),
						new \RAN\RepositoryProvider\Admin\ProviderSetupMetadata(
							'Long Provider Settings summary.',
							array(
								array(
									'label' => 'Supplied docs',
									'url'   => 'https://supplied.example.test/docs/tokens',
								),
							),
							'Repository settings',
							'Push events',
							'https://supplied.example.test/docs/webhooks',
							'https://supplied.example.test/docs/deliveries',
							'a personal access token',
							'Reads the repository. Needs Contents: read.'
						)
					)
				);
			}
		};
		$supplied_presenter = new \RAN\Admin\ProviderSettingsPresenter(
			new \RAN\RepositoryProvider\ProviderRegistry( array( $supplied_provider ) ),
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);
		$supplied_form      = $supplied_presenter->build_package_form( 'supplied' );

		self::assertSame( 'a personal access token', $supplied_form['providers'][0]['credential_example'] ?? null );
		self::assertSame( 'Reads the repository. Needs Contents: read.', $supplied_form['providers'][0]['credential_permission_hint'] ?? null );
	}

	/** @return array<string, mixed> */
	private function provider_option( string $code, bool $available ): array {
		return array(
			'code'                  => $code,
			'label'                 => $code,
			'owner_label'           => 'Owner',
			'repository_url_base'   => $available ? 'https://github.com/' : '',
			'available'             => $available,
			'browse'                => $available,
			'deploy'                => $available,
			'webhooks'              => $available,
			'default_credential_id' => '',
			'credential_profiles'   => array(),
		);
	}

	/** @return array<string, mixed> */
	private function package_list_provider(): array {
		return array(
			'code'                  => 'temporarily-offline',
			'label'                 => 'Fixture provider',
			'available'             => true,
			'deploy'                => true,
			'default_credential_id' => '',
			'credential_profiles'   => array(
				array(
					'id'     => 'agency_profile',
					'label'  => 'Agency deployment credential',
					'source' => 'file',
				),
			),
		);
	}

	private function attempt( int $id, string $state, ?string $resolved_ref, bool $resolved = false, ?string $outcome_code = null ): DeploymentAttempt {
		$terminal = in_array( $state, array( 'succeeded', 'failed', 'needs_attention' ), true );
		$outcome  = $outcome_code ?? match ( $state ) {
			'succeeded' => 'deployed',
			'failed' => 'preflight_failed',
			'needs_attention' => 'interrupted',
			default => null,
		};

		return DeploymentAttempt::from_database(
			array(
				'id'                      => $id,
				'correlation_id'          => str_pad( dechex( $id ), 32, '0', STR_PAD_LEFT ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'exact',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'release_identity'        => null,
				'provider'                => 'temporarily-offline',
				'provider_repository_id'  => 'stable-provider-id',
				'requested_ref'           => 'release',
				'resolved_ref'            => $resolved_ref,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => $state,
				'mutation_started_at'     => null,
				'outcome_code'            => $outcome,
				'request_json'            => '{"repository":"owner/exact-repository","credential_id":"agency_profile","private":true,"configured_branch":"release","package_slug":"exact","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-19 00:00:00',
				'finished_at'             => $terminal ? '2026-07-19 00:00:00' : null,
				'resolved_at'             => $resolved ? '2026-07-19 00:05:00' : null,
				'resolved_by'             => $resolved ? 7 : null,
			)
		);
	}

	private function package( bool $is_private = false, string $credential_id = '' ): UnavailableProviderPackage {
		$repository = new ManagedRepository(
			'temporarily-offline',
			'owner/exact-repository',
			'stable-provider-id',
			'release',
			$is_private,
			'' === $credential_id ? null : $credential_id
		);

		$package = new UnavailableProviderPackage();
		$package->set_repository( $repository );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		return $package;
	}

	/**
	 * Counts the status Badges outside each row's state labels, which are Badges
	 * too and would otherwise inflate every count.
	 */
	private function status_badge_count( string $html ): int {
		$without_states = preg_replace( '/<div class="ran-booster-package-row__states">.*?<\/div>/s', '', $html );

		return substr_count( null === $without_states ? $html : $without_states, 'data-ran-booster-badge data-ran-booster-badge-intent=' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused package fake stays beside its view tests.
final class UnavailableProviderPackage extends AbstractPackage {
	public string $name = 'Exact package';

	public function get_identifier(): string {
		return 'exact/exact.php';
	}

	protected function runtime_slug(): string {
		return 'exact';
	}
}
