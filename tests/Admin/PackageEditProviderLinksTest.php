<?php
/**
 * View and presenter tests for package edit header badges and provider/repository sidebar links.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Theme;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

final class PackageEditProviderLinksTest extends TestCase {

	private const ASIDE = '//aside[contains(@class, "ran-booster-package-summary")]';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET  = array();
		$_POST = array();
		$GLOBALS['ran_booster_package_view_multisite']           = false;
		$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_bulk_active_plugins']              = array();
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'         => true,
			'activate_plugins'       => true,
			'activate_plugin'        => true,
			'deactivate_plugin'      => true,
			'manage_network_plugins' => true,
			'switch_themes'          => true,
			'manage_network_themes'  => true,
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset(
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_bulk_active_plugins'],
			$GLOBALS['ran_booster_test_capabilities']
		);
	}

	/** @return iterable<string, array{string, string, string, string, bool}> */
	public static function edit_provider_badge_cases(): iterable {
		yield 'plugin on GitHub' => array( 'plugin', 'gh', 'GitHub', 'https://github.com/', false );
		yield 'theme on GitHub' => array( 'theme', 'gh', 'GitHub', 'https://github.com/', false );
		yield 'plugin on Bitbucket Cloud' => array( 'plugin', 'bb', 'Bitbucket Cloud', 'https://bitbucket.org/', false );
		yield 'theme on third-party provider with working copy' => array( 'theme', 'custom-git', 'Custom <Git>', 'https://git.example.test/', true );
		yield 'plugin on GitHub with working copy' => array( 'plugin', 'gh', 'GitHub', 'https://github.com/', true );
	}

	#[DataProvider( 'edit_provider_badge_cases' )]
	public function test_edit_heading_renders_provider_badge_before_working_copy_for_plugins_and_themes(
		string $type,
		string $provider_code,
		string $provider_label,
		string $repository_url_base,
		bool $working_copy
	): void {
		$html = $this->render_edit(
			'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme(),
			$this->make_package( $type, $provider_code, 'owner/example', 'repo-42' ),
			$this->provider_settings( $provider_code, $provider_label, $repository_url_base, true ),
			null,
			$working_copy
		);

		$xpath     = $this->xpath( $html );
		$heading   = '//header[contains(@class, "ran-booster-package-settings__heading") and contains(@class, "ran-booster-identity-header")]';
		$title_row = $heading . '/div[contains(@class, "ran-booster-identity-header__title-row")]';
		$meta_row  = $heading . '/div[contains(@class, "ran-booster-identity-header__meta")]';

		self::assert_xpath_count( 1.0, $xpath, $heading . '/span[contains(@class, "ran-booster-identity-mark")]' );
		self::assert_xpath_count( 1.0, $xpath, $title_row . '/h2[contains(@class, "ran-booster-page-heading__title")][normalize-space()="Edit Example Package"]' );
		self::assert_xpath_count( $working_copy ? 1.0 : 0.0, $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")]' );
		self::assertSame( $provider_label, self::xpath_text( $xpath, $meta_row . '//span[contains(@class, "screen-reader-text")][1]' ) );
		self::assertSame( 'owner/example', self::xpath_text( $xpath, $meta_row . '//code[1]' ) );
		self::assertStringNotContainsString( '<Git>', $html );

		if ( $working_copy ) {
			self::assertSame( 'Working copy', self::xpath_text( $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1]' ) );
			self::assertSame( 'medium', self::xpath_text( $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1]/@data-ran-booster-badge-intent' ) );
		}
	}

	public function test_edit_heading_renders_warning_provider_code_badge_when_provider_is_unavailable(): void {
		$html = $this->render_edit(
			PackagePagePresenter::plugin(),
			$this->make_package( 'plugin', 'temporarily-offline', 'owner/example', 'repo-42' ),
			$this->provider_settings( 'temporarily-offline', 'Offline Provider', '', false ),
			null,
			true
		);

		$xpath     = $this->xpath( $html );
		$title_row = '//header[contains(@class, "ran-booster-package-settings__heading")]/div[contains(@class, "ran-booster-identity-header__title-row")]';
		self::assert_xpath_count( 2.0, $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")]' );
		self::assertSame( 'temporarily-offline', self::xpath_text( $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1]' ) );
		self::assertSame( 'medium', self::xpath_text( $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1]/@data-ran-booster-badge-intent' ) );
		self::assertSame( 'Working copy', self::xpath_text( $xpath, $title_row . '/*[contains(@class, "ran-wp-ui-badge")][2]' ) );
	}

	/** @return iterable<string, array{string, bool, string, string, string}> */
	public static function sidebar_link_matrix(): iterable {
		yield 'single site plugin on GitHub' => array( 'plugin', false, 'gh', 'GitHub', 'https://github.com/' );
		yield 'multisite plugin on GitHub' => array( 'plugin', true, 'gh', 'GitHub', 'https://github.com/' );
		yield 'single site theme on Bitbucket Cloud' => array( 'theme', false, 'bb', 'Bitbucket Cloud', 'https://bitbucket.org/' );
		yield 'multisite theme on third-party provider' => array( 'theme', true, 'custom-git', 'Custom Git', 'https://git.example.test/' );
	}

	#[DataProvider( 'sidebar_link_matrix' )]
	public function test_sidebar_renders_external_repository_booster_detail_and_provider_settings_links(
		string $type,
		bool $multisite,
		string $provider_code,
		string $provider_label,
		string $repository_url_base
	): void {
		$GLOBALS['ran_booster_package_view_multisite']           = $multisite;
		$GLOBALS['ran_booster_dashboard_test_multisite']         = $multisite;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = $multisite;

		$html = $this->render_edit(
			'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme(),
			$this->make_package( $type, $provider_code, 'owner/example', 'repo-42', DeploymentPolicy::AUTOMATIC ),
			$this->provider_settings( $provider_code, $provider_label, $repository_url_base, true ),
			$this->ready_branch_readiness( $provider_code, 'repo-42', array() )
		);

		$base_admin  = $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php';
		$repo_detail = $base_admin . '?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&panel=repositories&repository=repo-42';
		$provider_pg = $base_admin . '?page=ran-booster&tab=' . rawurlencode( $provider_code );
		$push_setup  = $repo_detail . '#ran-booster-repository-webhook-heading';
		$xpath       = $this->xpath( $html );

		self::assert_xpath_count(
			1.0,
			$xpath,
			self::ASIDE . '//p[contains(@class, "ran-booster-package-summary__meta") and count(.//a)=1]/a[@class="ran-booster-repository-link" and @href="' . $repository_url_base . 'owner/example" and @target="_blank" and @rel="noopener noreferrer"]'
		);
		self::assert_standalone_link( $xpath, $repo_detail, 'Manage repository' );
		self::assert_standalone_link( $xpath, $provider_pg, 'Open ' . $provider_label . ' settings' );
		self::assert_xpath_count( 0.0, $xpath, self::ASIDE . '//*[contains(@class, "ran-booster-package-summary__meta")]/br' );
		self::assert_xpath_count( 1.0, $xpath, self::ASIDE . '//a[@href="' . $push_setup . '" and normalize-space()="No push received yet"]' );
		self::assert_xpath_count( 1.0, $xpath, self::ASIDE . '//a[normalize-space()="' . ( 'plugin' === $type ? 'Open WordPress Plugins' : 'Open WordPress Themes' ) . '"]' );
	}

	/** @return iterable<string, array{0: array<string, mixed>}> */
	public static function sidebar_edge_cases(): iterable {
		$admin = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=';
		yield 'identity conflict omits Manage repository but keeps provider link' => array(
			array(
				'readiness'     => array(
					'id'      => '',
					'reasons' => array( 'repository_identity_conflict' ),
				),
				'settings_href' => $admin . 'gh',
			),
		);
		yield 'missing repository id omits Manage repository but keeps provider link' => array(
			array(
				'type'          => 'theme',
				'repo_id'       => '',
				'settings_href' => $admin . 'gh',
			),
		);
		yield 'authoritative readiness id restores Manage repository when persisted id is empty' => array(
			array(
				'type'          => 'theme',
				'repo_id'       => '',
				'readiness'     => array(
					'id'      => 'resolved-99',
					'reasons' => array(),
				),
				'manage_href'   => $admin . 'gh&panel=repositories&repository=resolved-99',
				'settings_href' => $admin . 'gh',
			),
		);
		yield 'without manage_options hides internal Booster links but keeps external repo link' => array(
			array(
				'readiness'      => array(
					'id'      => 'repo-42',
					'reasons' => array(),
				),
				'manage_options' => false,
			),
		);
		yield 'unavailable provider falls back to code and omits all provider links' => array(
			array(
				'provider'       => 'temporarily-offline',
				'label'          => 'Offline Provider',
				'url_base'       => '',
				'available'      => false,
				'external_href'  => null,
				'settings_label' => 'Open Offline Provider settings',
			),
		);
		yield 'available provider without url base falls back to code while keeping Booster links' => array(
			array(
				'provider'       => 'custom-git',
				'label'          => 'Custom Git',
				'url_base'       => '',
				'external_href'  => null,
				'manage_href'    => $admin . 'custom-git&panel=repositories&repository=repo-42',
				'settings_href'  => $admin . 'custom-git',
				'settings_label' => 'Open Custom Git settings',
			),
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'sidebar_edge_cases' )]
	public function test_sidebar_enforces_identity_capability_availability_and_url_base_fallbacks( array $overrides ): void {
		$case = array_merge(
			array(
				'type'           => 'plugin',
				'provider'       => 'gh',
				'label'          => 'GitHub',
				'url_base'       => 'https://github.com/',
				'available'      => true,
				'repo_id'        => 'repo-42',
				'readiness'      => null,
				'manage_options' => true,
				'external_href'  => 'https://github.com/owner/example',
				'manage_href'    => null,
				'settings_href'  => null,
				'settings_label' => 'Open GitHub settings',
			),
			$overrides
		);

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = $case['manage_options'];
		$readiness = is_array( $case['readiness'] )
			? $this->ready_branch_readiness( $case['provider'], $case['readiness']['id'], $case['readiness']['reasons'] )
			: null;

		$html  = $this->render_edit(
			'plugin' === $case['type'] ? PackagePagePresenter::plugin() : PackagePagePresenter::theme(),
			$this->make_package( $case['type'], $case['provider'], 'owner/example', $case['repo_id'] ),
			$this->provider_settings( $case['provider'], $case['label'], $case['url_base'], $case['available'] ),
			$readiness
		);
		$xpath = $this->xpath( $html );

		self::assert_xpath_count( 0.0, $xpath, self::ASIDE . '//*[contains(@class, "ran-booster-package-summary__meta")]/br' );

		if ( null === $case['external_href'] ) {
			self::assert_xpath_count( 1.0, $xpath, self::ASIDE . '//code[normalize-space()="owner/example"]' );
			self::assert_xpath_count( 0.0, $xpath, self::ASIDE . '//a[@class="ran-booster-repository-link"]' );
		} else {
			self::assert_xpath_count( 1.0, $xpath, self::ASIDE . '//a[@class="ran-booster-repository-link" and @href="' . $case['external_href'] . '"]' );
		}

		if ( null === $case['manage_href'] ) {
			self::assert_xpath_count( 0.0, $xpath, self::ASIDE . '//a[normalize-space()="Manage repository"]' );
		} else {
			self::assert_xpath_count( 1.0, $xpath, self::ASIDE . '//a[@href="' . $case['manage_href'] . '" and normalize-space()="Manage repository"]' );
		}

		if ( null === $case['settings_href'] ) {
			self::assert_xpath_count( 0.0, $xpath, self::ASIDE . '//a[contains(normalize-space(), "settings")]' );
		} else {
			self::assert_xpath_count( 1.0, $xpath, self::ASIDE . '//a[@href="' . $case['settings_href'] . '" and normalize-space()="' . $case['settings_label'] . '"]' );
		}

		if ( ! $case['available'] ) {
			self::assertStringNotContainsString( 'tab=' . $case['provider'], $html );
		}
	}

	public function test_dashboard_edit_omits_manage_repository_on_identity_conflict_for_non_webhook_provider(): void {
		$first = $this->make_plugin( 'alpha/alpha.php', 'Alpha Plugin', 'fixture', 'owner/repo-a', 'repo-42' );
		$other = $this->make_plugin( 'beta/beta.php', 'Beta Plugin', 'fixture', 'owner/repo-b', 'repo-42' );

		$conflicting_xpath = $this->xpath( $this->render_dashboard_plugin_edit( array( $first, $other ), 'alpha/alpha.php' ) );
		self::assert_xpath_count(
			1.0,
			$conflicting_xpath,
			self::ASIDE . '//p[contains(@class, "ran-booster-package-summary__meta") and count(.//a)=1]/a[@class="ran-booster-repository-link" and @href="https://fixtures.example.test/owner/repo-a"]'
		);
		self::assert_xpath_count( 0.0, $conflicting_xpath, self::ASIDE . '//a[normalize-space()="Manage repository"]' );
		self::assert_standalone_link( $conflicting_xpath, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture', 'Open Fixture provider settings' );

		// Control: without a conflicting package, the same non-webhook provider renders Manage repository.
		$clean_xpath = $this->xpath( $this->render_dashboard_plugin_edit( array( $first ), 'alpha/alpha.php' ) );
		self::assert_standalone_link( $clean_xpath, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=repo-42', 'Manage repository' );
	}

	public function test_presenter_url_helpers_enforce_validity_availability_and_capability(): void {
		$admin_url = 'https://example.test/wp-admin/admin.php';

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
			PackagePagePresenter::provider_settings_url( $admin_url, 'gh', true )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42',
			PackagePagePresenter::repository_detail_url( $admin_url, 'gh', 'repo-42', true )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42#ran-booster-repository-webhook-heading',
			PackagePagePresenter::push_to_deploy_url( $admin_url, 'gh', 'repo-42', true )
		);

		self::assertNull( PackagePagePresenter::provider_settings_url( $admin_url, '', true ) );
		self::assertNull( PackagePagePresenter::provider_settings_url( $admin_url, 'gh', false ) );
		self::assertNull( PackagePagePresenter::repository_detail_url( $admin_url, 'gh', '', true ) );
		self::assertNull( PackagePagePresenter::repository_detail_url( $admin_url, 'gh', 'repo-42', false ) );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assertNull( PackagePagePresenter::provider_settings_url( $admin_url, 'gh', true ) );
		self::assertNull( PackagePagePresenter::repository_detail_url( $admin_url, 'gh', 'repo-42', true ) );
		self::assertNull( PackagePagePresenter::push_to_deploy_url( $admin_url, 'gh', 'repo-42', true ) );
	}

	/**
	 * @param array<string, mixed>      $providers
	 * @param array<string, mixed>|null $readiness
	 */
	private function render_edit(
		PackagePagePresenter $package_view,
		Plugin|Theme $package,
		array $providers,
		?array $readiness = null,
		bool $working_copy = false
	): string {
		$data = array(
			'package'              => $package,
			'package_view'         => $package_view,
			'package_working_copy' => $working_copy,
		) + $package_view->edit( $package, $providers, $readiness, $package->get_source()->value );

		return $this->render_edit_view( $data );
	}

	/** @param array<string, mixed> $data */
	private function render_edit_view( array $data ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed edit projection to its production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

		return (string) ob_get_clean();
	}

	private function make_package(
		string $type,
		string $provider_code,
		string $repository,
		string $repository_id,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL
	): Plugin|Theme {
		if ( 'plugin' === $type ) {
			$wp_data = self::wp_plugin_headers( 'Example Package' );
			$package = '' === $repository_id
				? ( new class() extends Plugin {
					public function get_provider_repository_id(): ?string {
						return null;
					}
				} )::from_wp_array( 'example/example.php', $wp_data )
				: Plugin::from_wp_array( 'example/example.php', $wp_data );
		} else {
			$package = new class( '' === $repository_id ) extends Theme {
				public function __construct( private readonly bool $omit_repository_id = false ) {
					$this->stylesheet = 'example-theme';
					$this->name       = 'Example Package';
					$this->version    = '1.0.0';
				}

				public function get_provider_repository_id(): ?string {
					return $this->omit_repository_id ? null : parent::get_provider_repository_id();
				}
			};
		}
		$package->set_repository( new ManagedRepository( $provider_code, $repository, '' === $repository_id ? 'placeholder-id' : $repository_id, 'main' ) );
		$package->set_deployment_policy( $policy );

		return $package;
	}

	/** @return array<string, mixed> */
	private static function wp_plugin_headers( string $name ): array {
		return array_fill_keys(
			array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ),
			''
		) + array(
			'Name'    => $name,
			'Network' => false,
		);
	}

	/** @return array<string, mixed> */
	private function provider_settings( string $code, string $label, string $repository_url_base, bool $available ): array {
		return array(
			'default_provider' => $code,
			'providers'        => array(
				array(
					'code'                       => $code,
					'label'                      => $label,
					'owner_label'                => 'Owner',
					'repository_url_base'        => $repository_url_base,
					'credentials_url'            => $available ? 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=' . rawurlencode( $code ) . '&view=credentials' : '',
					'available'                  => $available,
					'browse'                     => $available,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => $available,
					'webhooks'                   => $available,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
	}

	/**
	 * @param list<string> $reason_codes
	 * @return array<string, mixed>
	 */
	private function ready_branch_readiness( string $provider_code, string $repository_id, array $reason_codes ): array {
		return array(
			'provider_code'           => $provider_code,
			'retained'                => false,
			'site'                    => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://site.example/wp-json/ran-booster/v1/webhooks/' . $provider_code,
			),
			'repository'              => array(
				'repository_id'         => $repository_id,
				'repository'            => 'owner/example',
				'status'                => array() === $reason_codes ? 'ready' : 'blocked',
				'reason_codes'          => $reason_codes,
				'local_secret_coverage' => 'repository',
			),
			'webhook_settings_url'    => '',
			'verified_push_available' => true,
			'verified_push_at'        => null,
		);
	}

	/** @param list<Plugin> $managed_plugins */
	private function render_dashboard_plugin_edit( array $managed_plugins, string $package_file ): string {
		$provider  = new ExternalFixtureProvider( 'fixture' );
		$providers = new ProviderRegistry( array( $provider ) );
		$policies  = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'fixture' ), $provider->get_credential_policy(), null );

		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );

		$keyed = array();
		foreach ( $managed_plugins as $item ) {
			$keyed[ (string) $item->get_identifier() ] = $item;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( $managed_plugins );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $keyed );
		$plugins->method( 'unavailable_managed_records' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $file ) use ( $keyed ): Plugin {
				if ( isset( $keyed[ $file ] ) ) {
					return $keyed[ $file ];
				}
				throw new PluginNotFound( 'Missing fixture plugin.' );
			}
		);

		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_booster_themes' )->willReturn( array() );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$themes->method( 'unavailable_managed_records' )->willReturn( array() );

		$settings = new ProviderSettingsPresenter(
			$providers,
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			null,
			$plugins,
			$themes
		);
		self::assertNull(
			$settings->inventory()->build_package_branch_readiness( $managed_plugins[0] ),
			'Non-webhook providers must not emit webhook branch readiness.'
		);

		$dashboard = new class(
			$this->createStub( Database::class ),
			$plugins,
			new Booster(),
			$themes,
			$settings,
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			new AdminTabRegistry( $providers ),
			new ProviderDocumentationPresenter( $providers )
		) extends Dashboard {
			/** @var array<string, mixed>|null */
			public ?array $captured_data = null;

			/**
			 * @param array<string, mixed> $data
			 * @return array<string, mixed>
			 */
			protected function render( string $view, array $data = array() ): array {
				unset( $view );
				$this->captured_data = $data;

				return $this->captured_data;
			}
		};

		$_GET['package'] = $package_file;
		$dashboard->get_plugins();
		self::assertIsArray( $dashboard->captured_data );

		return $this->render_edit_view( $dashboard->captured_data );
	}

	private function make_plugin( string $file, string $name, string $provider_code, string $repository, string $repository_id ): Plugin {
		$plugin = Plugin::from_wp_array( $file, self::wp_plugin_headers( $name ) );
		$plugin->set_repository( new ManagedRepository( $provider_code, $repository, $repository_id, 'main' ) );
		$plugin->set_adoption_token( $provider_code . ':' . $repository_id . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $plugin;
	}

	private static function assert_xpath_count( float $expected, DOMXPath $xpath, string $query ): void {
		self::assertSame( $expected, $xpath->evaluate( 'count(' . $query . ')' ) );
	}

	private static function assert_standalone_link( DOMXPath $xpath, string $href, string $label ): void {
		self::assert_xpath_count(
			1.0,
			$xpath,
			self::ASIDE . '//*[contains(@class, "ran-booster-package-summary__meta") and contains(@class, "ran-booster-standalone-link-row") and count(.//a)=1]/a[@href="' . $href . '" and not(@target) and normalize-space()="' . $label . '"]'
		);
	}

	private static function xpath_text( DOMXPath $xpath, string $query ): string {
		return trim( (string) $xpath->evaluate( 'string(' . $query . ')' ) );
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $document );
	}
}
