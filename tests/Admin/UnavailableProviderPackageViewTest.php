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

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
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
	#[Before]
	protected function reset_view_globals(): void {
		$_GET                                       = array();
		$_POST                                      = array();
		$GLOBALS['ran_booster_bulk_active_plugins'] = array();
		$GLOBALS['ran_booster_test_capabilities']   = array( 'manage_options' => true );
	}

	#[After]
	protected function clear_view_globals(): void {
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
			$captured = array();
			foreach ( array( 'ran_booster_admin_package_management_rows', 'ran_booster_admin_package_management_actions' ) as $hook ) {
				$GLOBALS['ran_booster_admin_view_filters'][ $hook ] = array(
					static function ( array $value, mixed ...$arguments ) use ( &$captured ): array {
						$captured[] = array( $value, $arguments );
						return $value;
					},
				);
			}
			PackagePagePresenter::plugin()->index(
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
			self::assert_html( $this->render_index( $packages, $package_providers ), array( $expected, 'release/&lt;script&gt;' ), array( '<script>', 'configuration-canary', '<0>' ) );
		}
	}

	public function test_edit_view_preserves_unknown_provider_identity_escapes_fields_and_gates_save(): void {
		$package = $this->package();
		$package->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/<script>', 'id<unsafe>', 'release' ) );
		$providers = array( $this->provider_option( 'gh', true ), $this->provider_option( 'temporarily-offline', false ) );

		$html = $this->render_edit( $package, $providers );
		self::assert_html(
			$html,
			array( '<code>temporarily-offline</code>', '<code>owner/&lt;script&gt;</code>', '<code>id&lt;unsafe&gt;</code>', 'href="https://example.test/wp-admin/plugins.php">Plugins</a>', '<fieldset  disabled="disabled"', 'name="ran_booster[credential_id]" value=""', 'name="ran_booster[branch]" value="release"', 'value="unlink-plugin"', 'value="unlink-delete-plugin"', 'name="_ran_booster_reinstall_nonce"' ),
			array( '<script>', 'page=ran-booster-extensions', 'tab=temporarily-offline', 'href="https://github.com/owner/' )
		);
		foreach ( array( '/<option value="disabled"\s*>Disabled/', '/<option value="manual"[^>]*disabled="disabled"/', '/<option value="automatic"[^>]*disabled="disabled"/', '/<button[^>]*data-ran-booster-package-settings-save(?![^>]*disabled="disabled")[^>]*data-ran-booster-disable-updates-only="1"/' ) as $pattern ) {
			self::assertMatchesRegularExpression( $pattern, $html );
		}
		self::assertSame( 2, substr_count( $html, 'name="ran_booster[confirm_package_removal]" value="1" required' ) );
		self::assertSame( 3, substr_count( $html, 'name="ran_booster[expected_source_revision]" value="1"' ) );

		// When Updates is already Disabled, Save stays disabled and omits disable-updates-only.
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$providers[1]['unavailable_message'] = 'GitHub unavailable because <alpha> failed.';
		$disabled_html                       = $this->render_edit( $package, $providers );
		self::assertMatchesRegularExpression( '/<button[^>]*data-ran-booster-package-settings-save[^>]*disabled="disabled"/', $disabled_html );
		self::assert_html( $disabled_html, array( 'GitHub unavailable because &lt;alpha&gt; failed.' ), array( 'data-ran-booster-disable-updates-only="1"', '<alpha>', 'until its Git provider is registered again' ) );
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
		$href    = ( $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php' ) . '?' . str_replace( '&', '&amp;', $target );
		$package = $this->package();

		$create_html = $this->render_create( $restore_args );
		self::assert_html( $create_html, array( '<a href="' . $href . '">Restore one</a>' ), array( '<form' ) );
		self::assertSame( 1, substr_count( $create_html, '<a ' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertStringNotContainsString( '<a ', $this->render_create( $restore_args ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		self::assertStringContainsString( '<a href="' . $href . '">registered again</a>', $this->render_edit( $package, array( $this->provider_option( 'temporarily-offline', false ) ), $restore_args ) );
		self::assertStringContainsString( '<a href="' . $href . '">Restore it</a>', $this->render_index( array( $package ), array(), array( 'temporarily-offline' => $restore_args ) ) );

		if ( $multisite && 'page=ran-booster-extensions' === $target ) {
			self::assert_html( $this->render_index( array( $package ) ), array( '<a href="https://example.test/wp-admin/network/plugins.php">Plugins</a>' ), array( 'https://example.test/wp-admin/plugins.php' ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_create_shows_bundled_github_and_conflict_recovery_with_isolated_capability_links(): void {
		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $registry, true );
		$notice = new GitHubSupplierNotice( $registry );
		self::assertNotNull( $notice->sentence() );

		foreach ( array(
			array( true, true, array( 'plugins.php?s=RAN%20Booster">Plugins</a>' ), array( 'panel=installation', 'panel=support-report', 'ran-booster-extensions', '<form' ) ),
			array( true, false, array( 'in Plugins, or run' ), array( 'plugins.php' ) ),
			array( false, true, array( 'plugins.php?s=RAN%20Booster">Plugins</a>' ), array( 'panel=installation' ) ),
		) as list( $can_manage, $can_activate, $contains, $omits ) ) {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $can_manage,
				'activate_plugins' => $can_activate,
			);
			self::assert_html( $this->render_create( array( 'page' => 'ran-booster-extensions' ) ), $contains, $omits );
		}

		// Conflict surfaces claimant names and direct Plugins link instead of tab=gh Restore-one loop.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$conflict_registry                        = \RAN\Tests\Admin\Support\GitHubSupplierState::apply( new ProviderRegistry(), ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'supplier-a', 'supplier-b' ) );
		$conflict_registry->seal();
		$conflict_notice = new GitHubSupplierNotice( $conflict_registry );
		self::assertNotNull( $conflict_notice->sentence() );
		self::assert_html(
			$this->render_create(
				array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
				)
			),
			array( 'supplier-a, supplier-b', 'wp-admin/plugins.php">WordPress → Plugins</a>' ),
			array( 'tab=gh', '<form' )
		);
	}

	/** @param array<string, string> $restore_args */
	private function render_create( array $restore_args ): string {
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => '',
			'providers'        => array(),
			'restore_args'     => $restore_args,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<array<string, mixed>> $providers
	 * @param array<string, string>      $restore_args
	 */
	private function render_edit( AbstractPackage $target, array $providers, array $restore_args = array() ): string {
		$package                   = $target;
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => $providers,
		) + ( array() === $restore_args ? array() : array( 'restore_args' => $restore_args ) );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<AbstractPackage>                $items
	 * @param list<array<string, mixed>>           $providers
	 * @param array<string, array<string, string>> $restore_args
	 */
	private function render_index( array $items, array $providers = array(), array $restore_args = array() ): string {
		$packages              = $items;
		$package_providers     = $providers;
		$package_view          = PackagePagePresenter::plugin();
		$provider_restore_args = $restore_args;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<string> $contains
	 * @param list<string> $omits
	 */
	private static function assert_html( string $html, array $contains, array $omits = array() ): void {
		foreach ( $contains as $needle ) {
			self::assertStringContainsString( $needle, $html );
		}
		foreach ( $omits as $needle ) {
			self::assertStringNotContainsString( $needle, $html );
		}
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

	private function package( bool $is_private = false, string $credential_id = '' ): AbstractPackage {
		$package = new class() extends AbstractPackage {
			public string $name = 'Exact package';

			public function get_identifier(): string {
				return 'exact/exact.php';
			}

			protected function runtime_slug(): string {
				return 'exact';
			}
		};
		$package->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/exact-repository', 'stable-provider-id', 'release', $is_private, '' === $credential_id ? null : $credential_id ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		return $package;
	}
}
