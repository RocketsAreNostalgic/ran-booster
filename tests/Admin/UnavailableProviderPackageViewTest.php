<?php
/**
 * Behavioral, escaping, capability, and redaction view tests for unavailable Git providers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionRenderer.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;

final class UnavailableProviderPackageViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET                                       = array();
		$_POST                                      = array();
		$GLOBALS['ran_booster_bulk_active_plugins'] = array();
		$GLOBALS['ran_booster_test_capabilities']   = array( 'manage_options' => true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $GLOBALS['ran_booster_bulk_active_plugins'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_package_view_multisite'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_list_uses_presented_credentials_without_exposing_configuration_or_secrets(): void {
		$registry = new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'temporarily-offline' ) ) );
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
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'temporarily-offline' )->willReturn( $profiles );
			$secrets->expects( self::never() )->method( 'credential_material' );
			$package_providers = ( new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(), new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore() ) )->build_package_list();
			$packages          = array( $this->package( true, $selected ) );
			$packages[0]->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/exact-repository', 'stable-provider-id', 'release/<script>', true, $selected ) );
			$package_view = PackagePagePresenter::plugin();
			$captured     = array();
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
				new DeploymentAdminPresenter()
			);
			self::assertCount( 2, $captured );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inspect callback arguments for leakage; never deserialized.
			self::assertStringNotContainsString( 'configuration-canary', serialize( $captured ) );
			unset( $GLOBALS['ran_booster_admin_view_filters']['ran_booster_admin_package_management_rows'], $GLOBALS['ran_booster_admin_view_filters']['ran_booster_admin_package_management_actions'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( $expected, $html );
			self::assertStringContainsString( 'release/&lt;script&gt;', $html );
			self::assertStringNotContainsString( '<script>', $html );
			self::assertStringNotContainsString( 'configuration-canary', $html );
			self::assertStringNotContainsString( '<0>', $html );
		}
	}

	public function test_edit_view_preserves_unknown_provider_identity_escapes_fields_and_gates_save(): void {
		$package = $this->package();
		$package->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/<script>', 'id<unsafe>', 'release' ) );
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'gh', true ), $this->provider_option( 'temporarily-offline', false ) ),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<code>temporarily-offline</code>', $html );
		self::assertStringContainsString( '<code>owner/&lt;script&gt;</code>', $html );
		self::assertStringContainsString( '<code>id&lt;unsafe&gt;</code>', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/plugins.php">Plugins</a>', $html );
		self::assertStringNotContainsString( 'page=ran-booster-extensions', $html );
		self::assertStringNotContainsString( 'tab=temporarily-offline', $html );
		self::assertStringNotContainsString( 'href="https://github.com/owner/', $html );
		self::assertStringContainsString( '<fieldset  disabled="disabled"', $html );
		self::assertStringContainsString( 'name="ran_booster[credential_id]" value=""', $html );
		self::assertStringContainsString( 'name="ran_booster[branch]" value="release"', $html );
		self::assertMatchesRegularExpression( '/<option value="disabled"\s*>Disabled/', $html );
		self::assertMatchesRegularExpression( '/<option value="manual"[^>]*disabled="disabled"/', $html );
		self::assertMatchesRegularExpression( '/<option value="automatic"[^>]*disabled="disabled"/', $html );
		self::assertMatchesRegularExpression( '/<button[^>]*data-ran-booster-package-settings-save(?![^>]*disabled="disabled")[^>]*data-ran-booster-disable-updates-only="1"/', $html );
		self::assertStringContainsString( 'value="unlink-plugin"', $html );
		self::assertStringContainsString( 'value="unlink-delete-plugin"', $html );
		self::assertSame( 2, substr_count( $html, 'name="ran_booster[confirm_package_removal]" value="1" required' ) );
		self::assertSame( 3, substr_count( $html, 'name="ran_booster[expected_source_revision]" value="1"' ) );
		self::assertStringContainsString( 'name="_ran_booster_reinstall_nonce"', $html );

		// When Updates is already Disabled, Save stays disabled and omits disable-updates-only.
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$package_provider_settings['providers'][1]['unavailable_message'] = 'GitHub unavailable because <alpha> failed.';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$disabled_html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<button[^>]*data-ran-booster-package-settings-save[^>]*disabled="disabled"/', $disabled_html );
		self::assertStringNotContainsString( 'data-ran-booster-disable-updates-only="1"', $disabled_html );
		self::assertStringContainsString( 'GitHub unavailable because &lt;alpha&gt; failed.', $disabled_html );
		self::assertStringNotContainsString( '<alpha>', $disabled_html );
		self::assertStringNotContainsString( 'until its Git provider is registered again', $disabled_html );
	}

	/** @return array<string, array{bool, string}> */
	public static function restore_target_cases(): array {
		return array(
			'single site, Extensions'           => array( false, 'page=ran-booster-extensions' ),
			'multisite, Extensions'             => array( true, 'page=ran-booster-extensions' ),
			'single site, GitHub provider page' => array( false, 'page=ran-booster&tab=gh' ),
			'multisite, GitHub provider page'   => array( true, 'page=ran-booster&tab=gh' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'restore_target_cases' )]
	public function test_create_edit_and_list_use_restore_target_for_site_and_hide_links_without_manage_options( bool $multisite, string $target ): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$restore_args                                  = 'page=ran-booster&tab=gh' === $target ? array(
			'page' => 'ran-booster',
			'tab'  => 'gh',
		) : array( 'page' => 'ran-booster-extensions' );
		$href                      = ( $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php' ) . '?' . str_replace( '&', '&amp;', $target );
		$package                   = $this->package();
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => '',
			'providers'        => array(),
			'restore_args'     => $restore_args,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$create_html = (string) ob_get_clean();
		self::assertStringContainsString( '<a href="' . $href . '">Restore one</a>', $create_html );
		self::assertSame( 1, substr_count( $create_html, '<a ' ) );
		self::assertStringNotContainsString( '<form', $create_html );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		self::assertStringNotContainsString( '<a ', (string) ob_get_clean() );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->provider_option( 'temporarily-offline', false ) ),
			'restore_args'     => $restore_args,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		self::assertStringContainsString( '<a href="' . $href . '">registered again</a>', (string) ob_get_clean() );

		$packages              = array( $package );
		$package_providers     = array();
		$provider_restore_args = array( 'temporarily-offline' => $restore_args );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		self::assertStringContainsString( '<a href="' . $href . '">Restore it</a>', (string) ob_get_clean() );

		if ( $multisite && 'page=ran-booster-extensions' === $target ) {
			$provider_restore_args = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$detached_list = (string) ob_get_clean();
			self::assertStringContainsString( '<a href="https://example.test/wp-admin/network/plugins.php">Plugins</a>', $detached_list );
			self::assertStringNotContainsString( 'https://example.test/wp-admin/plugins.php', $detached_list );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_create_shows_bundled_github_and_conflict_recovery_with_isolated_capability_links(): void {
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

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$full_html = (string) ob_get_clean();
		self::assertNotNull( $notice->sentence() );
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster">WordPress → Plugins</a>', $full_html );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=installation">Troubleshooting → Installation</a>', $full_html );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=support-report">Diagnostic report</a>', $full_html );
		self::assertStringNotContainsString( 'ran-booster-extensions', $full_html );
		self::assertStringNotContainsString( '<form', $full_html );

		// Grant manage_options while denying activate_plugins.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$no_activate = (string) ob_get_clean();
		self::assertStringNotContainsString( 'plugins.php', $no_activate );
		self::assertStringContainsString( 'panel=installation', $no_activate );

		// Grant activate_plugins while denying manage_options.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => true,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$no_manage = (string) ob_get_clean();
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster', $no_manage );
		self::assertStringNotContainsString( 'panel=installation', $no_manage );

		// Conflict surfaces claimant names and direct Plugins link instead of tab=gh Restore-one loop.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$conflict_registry                        = \RAN\Tests\Admin\Support\GitHubSupplierState::apply( new ProviderRegistry(), ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'supplier-a', 'supplier-b' ) );
		$conflict_registry->seal();
		$conflict_notice                           = new GitHubSupplierNotice( $conflict_registry );
		$package_provider_settings['restore_args'] = array(
			'page' => 'ran-booster',
			'tab'  => 'gh',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$conflict_html = (string) ob_get_clean();
		self::assertNotNull( $conflict_notice->sentence() );
		self::assertStringContainsString( 'supplier-a, supplier-b', $conflict_html );
		self::assertStringContainsString( 'wp-admin/plugins.php">WordPress → Plugins</a>', $conflict_html );
		self::assertStringNotContainsString( 'tab=gh', $conflict_html );
		self::assertStringNotContainsString( '<form', $conflict_html );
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

	private function package( bool $is_private = false, string $credential_id = '' ): UnavailableProviderPackage {
		$package = new UnavailableProviderPackage();
		$package->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/exact-repository', 'stable-provider-id', 'release', $is_private, '' === $credential_id ? null : $credential_id ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		return $package;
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
