<?php
/**
 * Dashboard GitHub supplier/visibility routing and portability export projection tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess};
use RAN\Admin\{AdminTabRegistry, BackgroundDeploymentFailureMonitor, DeploymentAdminPresenter, GitHubSupplierNotice, GitHubVisibility, ManagedPluginFailureRows, ProviderSettingsPresenter, ProviderTabLinks};
use RAN\{Dashboard, PackageSource};
use RAN\RepositoryProvider\{ProviderCode, ProviderRegistry};
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\Admin\DashboardRouting\DashboardIndexRoutingTestCase;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\{ExternalFixtureProvider, ShippedSecretPolicyCatalog};
use RAN\Tests\Support\{CredentialUsageDatabase, InMemoryPublicRepositoryLookupProfileStore};
use ReflectionMethod;
use ReflectionProperty;

final class DashboardGitHubAndPortabilityRoutingTest extends DashboardIndexRoutingTestCase {

	/** @return iterable<string,array{string,list<string>,string}> */
	public static function unavailable_github_suppliers(): iterable {
		yield 'failed claim' => array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( 'supplier-fixture-a' ), "GitHub is unavailable because supplier-fixture-a could not load. Deactivate or update it in WordPress → Plugins so Booster's built-in GitHub module can resume." );
		yield 'conflicting claims' => array( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'supplier-fixture-a', 'supplier-fixture-b' ), "GitHub is unavailable because more than one plugin provides it: supplier-fixture-a, supplier-fixture-b. Deactivate or update them in WordPress → Plugins so Booster's built-in GitHub module can resume." );
	}

	/** @param list<string> $claimants */
	#[DataProvider( 'unavailable_github_suppliers' )]
	public function test_unavailable_github_renders_supplier_warning_and_preserves_bitbucket( string $supplier, array $claimants, string $sentence ): void {
		$registry = GitHubSupplierState::apply( new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ), $supplier, $claimants );
		$registry->seal();
		$notice        = new GitHubSupplierNotice( $registry );
		$expected_html = (string) $notice->recovery_html();
		$dashboard     = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ), providers: $registry, github_supplier: $notice );

		$_GET['tab'] = 'gh';
		$data        = $dashboard->get_index()['data'];
		self::assertSame( 'gh', $data['selected_provider'] );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame( array_combine( array( 'message', 'available', 'message_html' ), array( $sentence, false, $expected_html ) ), $data['github_supplier'] );
		self::assertSame( array(), $data['credential_profiles'] );
		self::assertArrayNotHasKey( 'gh', $registry->all() );

		$html = $this->render_view( $data, 'provider.php' );
		self::assertMatchesRegularExpression( '/<div class="notice notice-warning inline ran-booster-provider__notice [^"]*"[^>]*><div [^>]*data-ran-booster-ui-notice-content>\s*<p>' . preg_quote( $expected_html, '/' ) . '<\/p>/', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a>', $html );
		self::assertStringNotContainsString( 'ran-booster-provider__supplier', $html );

		$_GET['tab'] = 'bb';
		self::assertSame( 'bb', $dashboard->get_index()['data']['selected_provider'] );

		$presenter = new ProviderSettingsPresenter( $registry, $this->throwing_secrets(), new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages', $this->createStub( \RAN\Storage\Database::class ) ), github_supplier: $notice );
		self::assertSame( array_combine( array( 'admitted', 'message', 'source_kind', 'source_name' ), array( false, $sentence, null, null ) ), $presenter->overview_provider_facts()['gh'] );
		self::assertSame( array_combine( array( 'page', 'tab' ), array( 'ran-booster', 'gh' ) ), $presenter->provider_restore_args( 'gh' ) );
		self::assertSame( array( 'page' => 'ran-booster-extensions' ), $presenter->provider_restore_args( 'bb' ) );

		$_GET        = array_combine( array( 'tab', 'panel' ), array( 'troubleshooting', 'diagnostics' ) );
		$diagnostics = $dashboard->get_index()['data'];
		self::assertSame( $sentence, $diagnostics['troubleshooting']['github_supplier'] );
		self::assertArrayNotHasKey( 'github_supplier', $diagnostics );
	}

	public function test_failed_bundled_github_and_addon_supplier_rendering(): void {
		$failed_registry = new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) );
		( new ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $failed_registry, static fn (): null => null );
		$failed_registry->seal();
		$sentence      = "GitHub is unavailable because Booster's GitHub module could not load. Reinstall RAN Booster from a published release archive in WordPress → Plugins, or run composer install to update vendor/ in a source checkout, so its bundled GitHub module matches this version of Booster.";
		$notice        = new GitHubSupplierNotice( $failed_registry );
		$secrets       = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) );
		$dashboard     = $this->dashboard( $secrets, providers: $failed_registry, github_supplier: $notice );
		$_GET['tab']   = 'gh';
		$data          = $dashboard->get_index()['data'];
		$provider_html = $this->render_view( $data, 'provider.php' );
		self::assertSame( array_combine( array( 'message', 'available', 'message_html' ), array( $sentence, false, (string) $notice->recovery_html() ) ), $data['github_supplier'] );
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster">Plugins</a>', $provider_html );
		self::assertStringNotContainsString( 'panel=installation', (string) $notice->recovery_html() );
		self::assertStringNotContainsString( 'panel=support-report', (string) $notice->recovery_html() );
		self::assertSame( array_combine( array( 'page', 'tab' ), array( 'ran-booster', 'gh' ) ), ( new ProviderSettingsPresenter( $failed_registry, $this->throwing_secrets(), new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages', $this->createStub( \RAN\Storage\Database::class ) ), github_supplier: $notice ) )->provider_restore_args( 'gh' ) );

		$_GET         = array_combine( array( 'tab', 'panel' ), array( 'troubleshooting', 'installation' ) );
		$installation = $dashboard->get_index()['data'];
		self::assertSame( 'Included module failed to load', array_column( $installation['troubleshooting']['components'], null, 'Provider' )['gh']['Supplier'] ?? null );
		self::assertStringContainsString( esc_html( $sentence ), $this->render_view( array_replace( $installation, array( 'core_self_update' => $installation['troubleshooting']['core_self_update'] ) ), 'troubleshooting-installation.php' ) );

		// Add-on supplier is named once with balanced markup; bundled and Bitbucket emit null.
		$addon_registry = GitHubSupplierState::apply( $this->providers( true ), 'supplier-fixture-a', array( 'supplier-fixture-a' ) );
		$addon_registry->seal();
		$addon_notice = new GitHubSupplierNotice( $addon_registry );
		$_GET         = array( 'tab' => 'gh' );
		$addon_data   = $this->dashboard( $secrets, providers: $addon_registry, github_supplier: $addon_notice )->get_index()['data'];
		self::assertSame( array_combine( array( 'message', 'available' ), array( 'GitHub is provided by supplier-fixture-a.', true ) ), $addon_data['github_supplier'] );
		$addon_html = $this->render_view( $addon_data, 'provider.php' );
		self::assertSame( 1, substr_count( $addon_html, '<p class="ran-booster-provider__supplier">GitHub is provided by supplier-fixture-a.</p>' ) );
		self::assertStringNotContainsString( 'ran-booster-provider__notice', $addon_html );
		$this->assert_balanced_containers( $addon_html );
		$addon_presenter = new ProviderSettingsPresenter( $addon_registry, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages', $this->createStub( \RAN\Storage\Database::class ) ), github_supplier: $addon_notice );
		self::assertSame( array_combine( array( 'admitted', 'message', 'source_kind', 'source_name' ), array( true, null, 'replacement', 'supplier-fixture-a' ) ), $addon_presenter->overview_provider_facts()['gh'] );
		self::assertSame( array( 'page' => 'ran-booster-extensions' ), $addon_presenter->provider_restore_args( 'gh' ) );
		$_GET['tab'] = 'bb';
		self::assertNull( $this->dashboard( $secrets, providers: $addon_registry, github_supplier: $addon_notice )->get_index()['data']['github_supplier'] );

		$bundled = GitHubSupplierState::apply( $this->providers( true ), ProviderRegistry::GITHUB_BUNDLED );
		$bundled->seal();
		$_GET['tab'] = 'gh';
		self::assertNull( $this->dashboard( $secrets, providers: $bundled, github_supplier: new GitHubSupplierNotice( $bundled ) )->get_index()['data']['github_supplier'] );
		self::assertSame( 'bundled', ( new ProviderSettingsPresenter( $bundled, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages', $this->createStub( \RAN\Storage\Database::class ) ) ) )->overview_provider_facts()['gh']['source_kind'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_hidden_github_stays_reachable_directly_and_via_failure_links(): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', true );
		require_once __DIR__ . '/GitHubVisibilityConnection.php';
		$providers  = GitHubSupplierState::apply( $this->providers( true ), ProviderRegistry::GITHUB_BUNDLED );
		$visibility = new GitHubVisibility( new GeneralPreferenceStore(), $providers, new GitHubVisibilityConnection() );
		$providers->seal();
		self::assertSame( 'gh', $visibility->hidden_navigation_key() );

		$links = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( $providers ) );
		$base  = 'https://example.test/wp-admin/admin.php';
		self::assertSame( $base . '?page=ran-booster&tab=gh&view=credentials', $links->url( $base, 'gh', '&view=credentials' ) );
		self::assertSame( $base . '?page=ran-booster&tab=overview', $links->url( $base, 'ghost', '&view=credentials' ) );
		self::assertSame( $base . '?page=ran-booster&tab=bb&view=credentials', $links->url( $base, 'bb', '&view=credentials' ) );

		$failure  = array_combine( array( 'provider', 'credential_id' ), array( 'gh', 'saved' ) );
		$plugins  = $this->createStub( PluginRepository::class );
		$monitor  = new BackgroundDeploymentFailureMonitor( $this->empty_activity_store(), $plugins, $this->createStub( ThemeRepository::class ), $providers );
		$emitters = array( new ManagedPluginFailureRows( $plugins, $monitor, $links ), new DeploymentAdminPresenter( links: $links ) );
		foreach ( $emitters as $instance ) {
			$credential_url = new ReflectionMethod( $instance, 'credential_url' );
			self::assertSame( $base . '?page=ran-booster&tab=gh&view=credentials&replace_credential=saved', $credential_url->invoke( $instance, $failure ) );
			self::assertSame( $base . '?page=ran-booster&tab=bb&view=credentials&replace_credential=saved', $credential_url->invoke( $instance, array_replace( $failure, array( 'provider' => 'bb' ) ) ) );
		}

		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array( 'saved' => array_combine( array( 'id', 'label', 'kind', 'configuration', 'source', 'configured' ), array( 'saved', 'Saved credential', 'api-key', array(), 'file', true ) ) ) );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		foreach ( array( 'gh', ' GH ' ) as $tab ) {
			$_GET = array( 'tab' => $tab );
			$data = $this->dashboard( $secrets, providers: $providers, github_visibility: $visibility )->get_index()['data'];
			self::assertSame( 'gh', $data['selected_provider'] );
			self::assertSame( 'provider.php', $data['tab_view'] );
			self::assertNotEmpty( $data['credential_profiles'] );
			self::assertNotContains( 'gh', array_column( $data['tabs'], 'key' ) );
		}
	}

	/** @param list<string> $claimants */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'unavailable_github_suppliers' )]
	public function test_unavailable_github_is_never_hidden_even_when_hide_constant_is_true( string $supplier, array $claimants ): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', true );
		require_once __DIR__ . '/GitHubVisibilityConnection.php';
		$providers = GitHubSupplierState::apply( new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ), $supplier, $claimants );
		$providers->seal();
		$visibility = new GitHubVisibility( new GeneralPreferenceStore(), $providers, new GitHubVisibilityConnection() );
		self::assertNull( $visibility->hidden_navigation_key() );
		self::assertSame( 'active_github_replacement', $visibility->projection()['reason'] );

		$_GET = array( 'tab' => 'gh' );
		$data = $this->dashboard( $this->throwing_secrets(), providers: $providers, github_supplier: new GitHubSupplierNotice( $providers ), github_visibility: $visibility )->get_index()['data'];
		self::assertArrayNotHasKey( 'route_not_found', $data );
		self::assertSame( 'gh', $data['selected_provider'] );
		self::assertContains( 'gh', array_column( $data['tabs'], 'key' ) );
	}

	public function test_portability_uses_non_cleaning_inventory_strips_secrets_and_applies_lookup_rules(): void {
		$_GET['tab'] = 'portability';
		$plugins     = $this->createMock( PluginRepository::class );
		$themes      = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'branch/branch.php', 'Branch Plugin', 'branch-repo' ),
				$this->managed_package( 'release/release.php', 'Release Plugin', 'release-repo', PackageSource::RELEASE_ASSET, credential_id: 'shared-profile' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willReturn(
			array( $this->managed_package( 'release-theme', 'Release Theme', 'theme-repo', PackageSource::RELEASE_ASSET, credential_id: 'shared-profile' ) )
		);

		$secrets = new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array() );
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Retains SecretsFile contract.
			public function non_canonical_credential_ids( ProviderCode|string $provider ): array {
				return array();
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Retains SecretsFile contract.
			public function credential_profiles( ProviderCode|string $provider ): array {
				return array(
					'shared-profile'              => $this->profile( 'shared-profile', 'Shared', array( 'secret_context' => 'config-canary' ), 'file', null, false ),
					'unassociated-profile'        => $this->profile( 'unassociated-profile', 'Unused', array( 'secret_context' => 'unused-canary' ), 'file', null, false ),
					'expiring-profile'            => $this->profile( 'expiring-profile', 'Expiring', array(), 'file', '2099-12-31', true ),
					SecretsFile::CONSTANT_PROFILE => $this->profile( SecretsFile::CONSTANT_PROFILE, 'Constant', array(), 'constant', null, false ),
				);
			}
			/**
			 * @param array<string, string>       $config
			 * @param 'constant'|'file'|'temporary' $source
			 * @return array{id: string, provider: string, label: string, kind: string, configuration: array<string, string>, source: 'constant'|'file'|'temporary', immutable: bool, destroy_on: ?string, configured: true, self_destruct: bool}
			 */
			private function profile( string $id, string $label, array $config, string $source, ?string $destroy_on, bool $self_destruct ): array {
				return array(
					'id'            => $id,
					'provider'      => 'gh',
					'label'         => $label,
					'kind'          => 'classic',
					'configuration' => $config,
					'source'        => $source,
					'immutable'     => 'constant' === $source,
					'destroy_on'    => $destroy_on,
					'configured'    => true,
					'self_destruct' => $self_destruct,
				);
			}
		};

		$data = $this->dashboard( $secrets, plugins: $plugins, themes: $themes )->get_index()['data'];
		self::assertFalse( $data['portability_export_unavailable'] );
		self::assertFalse( $data['portability_export_credentials_unavailable'] );
		self::assertSame( array( 'branch/branch.php', 'release/release.php', 'release-theme' ), array_column( $data['portability_export_rows'], 'identifier' ) );
		$creds = $data['portability_export_credential_groups'][0]['credentials'];
		self::assertSame( array( 'id', 'label', 'kind_label', 'available', 'reason', 'destroy_on', 'packages', 'public_lookup' ), array_keys( $creds[0] ) );
		self::assertSame( array( 'Release Plugin', 'Release Theme' ), array_column( $creds[0]['packages'], 'name' ) );
		self::assertFalse( $creds[1]['available'] );
		self::assertSame( 'unassociated', $creds[1]['reason'] );
		$encoded = (string) wp_json_encode( $data['portability_export_credential_groups'] );
		self::assertStringNotContainsString( 'config-canary', $encoded );
		self::assertStringNotContainsString( 'unused-canary', $encoded );

		foreach ( array(
			'unassociated-profile'        => array( 1, true, '' ),
			'shared-profile'              => array( 0, true, '' ),
			'expiring-profile'            => array( 2, false, 'self_destruct' ),
			SecretsFile::CONSTANT_PROFILE => array( 3, false, 'configuration' ),
		) as $lookup_id => list( $index, $available, $reason ) ) {
			$lookups           = new InMemoryPublicRepositoryLookupProfileStore();
			$lookups->profiles = array( 'gh' => $lookup_id );
			$row               = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, public_lookup_profiles: $lookups )->get_index()['data']['portability_export_credential_groups'][0]['credentials'][ $index ];
			self::assertSame( array( $lookup_id, $available, $reason, true ), array( $row['id'], $row['available'], $row['reason'], $row['public_lookup'] ) );
		}

		$fallback = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_index()['data'];
		self::assertFalse( $fallback['portability_export_unavailable'] );
		self::assertCount( 3, $fallback['portability_export_rows'] );
		self::assertTrue( $fallback['portability_export_credentials_unavailable'] );
	}

	/** @param array<string, mixed> $data */
	private function render_view( array $data, string $view ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind Dashboard view model.
		extract( $data );
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/' . $view;
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function assert_balanced_containers( string $html ): void {
		$depth = 0;
		self::assertGreaterThan( 0, preg_match_all( '#<(/?)(div|section|details)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER ) );
		foreach ( $tags as $tag ) {
			$depth += '' === $tag[1] ? 1 : -1;
			self::assertGreaterThanOrEqual( 0, $depth, 'Provider view closes an unopened container.' );
		}
		self::assertSame( 0, $depth, 'Provider view leaves a container open.' );
	}
}
