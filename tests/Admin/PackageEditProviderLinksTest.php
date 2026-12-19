<?php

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
use RAN\PackageSource;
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
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Theme;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

final class PackageEditProviderLinksTest extends TestCase {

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
		$package_view = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package      = $this->make_package( $type, $provider_code, 'owner/example', 'repo-42' );
		$html         = $this->render_edit(
			$package_view,
			$package,
			$this->provider_settings( $provider_code, $provider_label, $repository_url_base, true ),
			null,
			$working_copy
		);

		$xpath     = $this->xpath( $html );
		$heading   = '//header[contains(@class, "ran-booster-package-settings__heading") and contains(@class, "ran-booster-identity-header")]';
		$title_row = $heading . '/div[contains(@class, "ran-booster-identity-header__title-row")]';
		$meta_row  = $heading . '/div[contains(@class, "ran-booster-identity-header__meta")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $heading . '/span[contains(@class, "ran-booster-identity-mark")])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $title_row . '/h2[contains(@class, "ran-booster-page-heading__title")][normalize-space()="Edit Example Package"])' )
		);
		self::assertSame(
			$working_copy ? 1.0 : 0.0,
			$xpath->evaluate( 'count(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")])' )
		);
		self::assertSame(
			$provider_label,
			trim( (string) $xpath->evaluate( 'string(' . $meta_row . '//span[contains(@class, "screen-reader-text")][1])' ) )
		);
		self::assertSame(
			'owner/example',
			trim( (string) $xpath->evaluate( 'string(' . $meta_row . '//code[1])' ) )
		);
		self::assertStringNotContainsString( '<Git>', $html );

		if ( $working_copy ) {
			self::assertSame(
				'Working copy',
				trim( (string) $xpath->evaluate( 'string(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1])' ) )
			);
			self::assertSame(
				'medium',
				(string) $xpath->evaluate( 'string(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1]/@data-ran-booster-badge-intent)' )
			);
		}
	}

	public function test_edit_heading_renders_warning_provider_code_badge_when_provider_is_unavailable(): void {
		$package = $this->make_package( 'plugin', 'temporarily-offline', 'owner/example', 'repo-42' );
		$html    = $this->render_edit(
			PackagePagePresenter::plugin(),
			$package,
			$this->provider_settings( 'temporarily-offline', 'Offline Provider', '', false ),
			null,
			true
		);

		$xpath     = $this->xpath( $html );
		$title_row = '//header[contains(@class, "ran-booster-package-settings__heading")]/div[contains(@class, "ran-booster-identity-header__title-row")]';
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")])' ) );
		self::assertSame(
			'temporarily-offline',
			trim( (string) $xpath->evaluate( 'string(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1])' ) )
		);
		self::assertSame(
			'medium',
			(string) $xpath->evaluate( 'string(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")][1]/@data-ran-booster-badge-intent)' )
		);
		self::assertSame(
			'Working copy',
			trim( (string) $xpath->evaluate( 'string(' . $title_row . '/*[contains(@class, "ran-wp-ui-badge")][2])' ) )
		);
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
		$package_view = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package      = $this->make_package( $type, $provider_code, 'owner/example', 'repo-42', DeploymentPolicy::AUTOMATIC );
		$readiness    = $this->ready_branch_readiness( $provider_code, 'repo-42', array() );
		$html         = $this->render_edit(
			$package_view,
			$package,
			$this->provider_settings( $provider_code, $provider_label, $repository_url_base, true ),
			$readiness
		);

		$base_admin  = $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php';
		$repo_detail = $base_admin . '?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&panel=repositories&repository=repo-42';
		$provider_pg = $base_admin . '?page=ran-booster&tab=' . rawurlencode( $provider_code );
		$push_setup  = $repo_detail . '#ran-booster-repository-webhook-heading';

		$xpath = $this->xpath( $html );
		$aside = '//aside[contains(@class, "ran-booster-package-summary")]';

		// External repository link is the sole anchor in its own summary meta row with target="_blank" and rel="noopener noreferrer".
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(' . $aside . '//p[contains(@class, "ran-booster-package-summary__meta") and count(.//a)=1]/a[@class="ran-booster-repository-link" and @href="' . $repository_url_base . 'owner/example" and @target="_blank" and @rel="noopener noreferrer"])'
			)
		);

		// Internal Booster repository detail page link is the sole anchor in its own standalone 24px target row.
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(' . $aside . '//*[contains(@class, "ran-booster-package-summary__meta") and contains(@class, "ran-booster-standalone-link-row") and count(.//a)=1]/a[@href="' . $repo_detail . '" and not(@target) and normalize-space()="Manage repository"])'
			)
		);

		// Internal Booster provider settings page link is the sole anchor in its own standalone 24px target row.
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(' . $aside . '//*[contains(@class, "ran-booster-package-summary__meta") and contains(@class, "ran-booster-standalone-link-row") and count(.//a)=1]/a[@href="' . $provider_pg . '" and not(@target) and normalize-space()="Open ' . $provider_label . ' settings"])'
			)
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//*[contains(@class, "ran-booster-package-summary__meta")]/br)' ) );

		// Existing push-setup and WordPress screen links remain intact.
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(' . $aside . '//a[@href="' . $push_setup . '" and normalize-space()="No push received yet"])'
			)
		);
		$wp_link_label = 'plugin' === $type ? 'Open WordPress Plugins' : 'Open WordPress Themes';
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="' . $wp_link_label . '"])' )
		);
	}

	public function test_sidebar_omits_repository_detail_link_on_identity_conflict_or_missing_repository_id_but_keeps_provider_link(): void {
		$providers = $this->provider_settings( 'gh', 'GitHub', 'https://github.com/', true );

		// 1. Repository identity conflict without a readiness repository_id omits Manage repository.
		$conflict_package = $this->make_package( 'plugin', 'gh', 'owner/example', 'repo-42' );
		$conflict_html    = $this->render_edit(
			PackagePagePresenter::plugin(),
			$conflict_package,
			$providers,
			$this->ready_branch_readiness( 'gh', '', array( 'repository_identity_conflict' ) )
		);
		$conflict_xpath   = $this->xpath( $conflict_html );
		$aside            = '//aside[contains(@class, "ran-booster-package-summary")]';
		self::assertSame( 0.0, $conflict_xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="Manage repository"])' ) );
		self::assertSame(
			1.0,
			$conflict_xpath->evaluate(
				'count(' . $aside . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh" and normalize-space()="Open GitHub settings"])'
			)
		);
		self::assertSame( 0.0, $conflict_xpath->evaluate( 'count(' . $aside . '//*[contains(@class, "ran-booster-package-summary__meta")]/br)' ) );

		// 2. Missing repository ID omits Manage repository while keeping Open GitHub settings.
		$missing_id_package = $this->make_package( 'theme', 'gh', 'owner/example', '' );
		$missing_id_html    = $this->render_edit(
			PackagePagePresenter::theme(),
			$missing_id_package,
			$providers
		);
		$missing_id_xpath   = $this->xpath( $missing_id_html );
		self::assertSame( 0.0, $missing_id_xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="Manage repository"])' ) );
		self::assertSame(
			1.0,
			$missing_id_xpath->evaluate(
				'count(' . $aside . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh" and normalize-space()="Open GitHub settings"])'
			)
		);

		// 3. Authoritative readiness repository_id restores Manage repository when persisted ID is empty.
		$resolved_html  = $this->render_edit(
			PackagePagePresenter::theme(),
			$missing_id_package,
			$providers,
			$this->ready_branch_readiness( 'gh', 'resolved-99', array() )
		);
		$resolved_xpath = $this->xpath( $resolved_html );
		self::assertSame(
			1.0,
			$resolved_xpath->evaluate(
				'count(' . $aside . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=resolved-99" and normalize-space()="Manage repository"])'
			)
		);
	}

	public function test_sidebar_hides_internal_booster_links_without_manage_options_capability(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;

		$package = $this->make_package( 'plugin', 'gh', 'owner/example', 'repo-42' );
		$html    = $this->render_edit(
			PackagePagePresenter::plugin(),
			$package,
			$this->provider_settings( 'gh', 'GitHub', 'https://github.com/', true ),
			$this->ready_branch_readiness( 'gh', 'repo-42', array() )
		);

		$xpath = $this->xpath( $html );
		$aside = '//aside[contains(@class, "ran-booster-package-summary")]';
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $aside . '//a[@class="ran-booster-repository-link" and @href="https://github.com/owner/example"])' )
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="Manage repository"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="Open GitHub settings"])' ) );
	}

	public function test_sidebar_omits_all_provider_and_repository_links_when_provider_is_unavailable(): void {
		$package = $this->make_package( 'plugin', 'temporarily-offline', 'owner/example', 'repo-42' );
		$html    = $this->render_edit(
			PackagePagePresenter::plugin(),
			$package,
			$this->provider_settings( 'temporarily-offline', 'Offline Provider', '', false )
		);

		$xpath = $this->xpath( $html );
		$aside = '//aside[contains(@class, "ran-booster-package-summary")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $aside . '//code[normalize-space()="owner/example"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//a[@class="ran-booster-repository-link"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="Manage repository"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//a[contains(normalize-space(), "settings")])' ) );
		self::assertStringNotContainsString( 'tab=temporarily-offline', $html );
	}

	public function test_sidebar_falls_back_to_code_when_available_provider_lacks_repository_url_base_while_keeping_booster_links(): void {
		$package = $this->make_package( 'plugin', 'custom-git', 'owner/example', 'repo-42' );
		$html    = $this->render_edit(
			PackagePagePresenter::plugin(),
			$package,
			$this->provider_settings( 'custom-git', 'Custom Git', '', true )
		);

		$xpath = $this->xpath( $html );
		$aside = '//aside[contains(@class, "ran-booster-package-summary")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $aside . '//code[normalize-space()="owner/example"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $aside . '//a[@class="ran-booster-repository-link"])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(' . $aside . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=custom-git&panel=repositories&repository=repo-42" and normalize-space()="Manage repository"])'
			)
		);
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(' . $aside . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=custom-git" and normalize-space()="Open Custom Git settings"])'
			)
		);
	}

	public function test_dashboard_edit_omits_manage_repository_on_identity_conflict_for_non_webhook_provider(): void {
		$first = $this->make_plugin( 'alpha/alpha.php', 'Alpha Plugin', 'fixture', 'owner/repo-a', 'repo-42' );
		$other = $this->make_plugin( 'beta/beta.php', 'Beta Plugin', 'fixture', 'owner/repo-b', 'repo-42' );

		$conflicting_html  = $this->render_dashboard_plugin_edit( array( $first, $other ), 'alpha/alpha.php' );
		$conflicting_xpath = $this->xpath( $conflicting_html );
		$aside             = '//aside[contains(@class, "ran-booster-package-summary")]';

		// External repository link and provider settings link remain, while Manage repository is suppressed.
		self::assertSame(
			1.0,
			$conflicting_xpath->evaluate(
				'count(' . $aside . '//p[contains(@class, "ran-booster-package-summary__meta") and count(.//a)=1]/a[@class="ran-booster-repository-link" and @href="https://fixtures.example.test/owner/repo-a"])'
			)
		);
		self::assertSame( 0.0, $conflicting_xpath->evaluate( 'count(' . $aside . '//a[normalize-space()="Manage repository"])' ) );
		self::assertSame(
			1.0,
			$conflicting_xpath->evaluate(
				'count(' . $aside . '//*[contains(@class, "ran-booster-package-summary__meta") and contains(@class, "ran-booster-standalone-link-row") and count(.//a)=1]/a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture" and normalize-space()="Open Fixture provider settings"])'
			)
		);

		// Control: without a conflicting package, the same non-webhook provider renders Manage repository.
		$clean_html  = $this->render_dashboard_plugin_edit( array( $first ), 'alpha/alpha.php' );
		$clean_xpath = $this->xpath( $clean_html );
		self::assertSame(
			1.0,
			$clean_xpath->evaluate(
				'count(' . $aside . '//*[contains(@class, "ran-booster-package-summary__meta") and contains(@class, "ran-booster-standalone-link-row") and count(.//a)=1]/a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=repo-42" and normalize-space()="Manage repository"])'
			)
		);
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
		$edit                      = $package_view->edit( $package, $providers, $readiness, $package->get_source()->value );
		$package_provider_settings = $edit['package_provider_settings'];
		$package_branch_readiness  = $edit['package_branch_readiness'];
		$package_extension_panels  = $edit['package_extension_panels'];
		$package_source            = $edit['package_source'];
		$package_paused            = $edit['package_paused'];
		$package_edit_projection   = $edit['package_edit_projection'];
		$package_working_copy      = $working_copy;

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
			$wp_data = array_fill_keys(
				array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ),
				''
			) + array(
				'Name'    => 'Example Package',
				'Network' => false,
			);
			$package = '' === $repository_id
				? ( new class() extends Plugin {
					public function get_provider_repository_id(): ?string {
						return null;
					}
				} )::from_wp_array( 'example/example.php', $wp_data )
				: Plugin::from_wp_array( 'example/example.php', $wp_data );
		} else {
			$package = '' === $repository_id
				? new class() extends Theme {
					public function __construct() {
						$this->stylesheet = 'example-theme';
						$this->name       = 'Example Package';
						$this->version    = '1.0.0';
					}

					public function get_provider_repository_id(): ?string {
						return null;
					}
				}
				: new class() extends Theme {
					public function __construct() {
						$this->stylesheet = 'example-theme';
						$this->name       = 'Example Package';
						$this->version    = '1.0.0';
					}
				};
		}
		$resolved_id = '' === $repository_id ? 'placeholder-id' : $repository_id;
		$package->set_repository( new ManagedRepository( $provider_code, $repository, $resolved_id, 'main' ) );
		$package->set_deployment_policy( $policy );

		return $package;
	}

	/** @return array<string, mixed> */
	private function provider_settings(
		string $code,
		string $label,
		string $repository_url_base,
		bool $available
	): array {
		return array(
			'default_provider' => $code,
			'providers'        => array(
				array(
					'code'                       => $code,
					'label'                      => $label,
					'owner_label'                => 'Owner',
					'repository_url_base'        => $repository_url_base,
					'credentials_url'            => $available
						? 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=' . rawurlencode( $code ) . '&view=credentials'
						: '',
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

	/**
	 * @param list<Plugin> $managed_plugins
	 */
	private function render_dashboard_plugin_edit( array $managed_plugins, string $package_file ): string {
		$provider  = new ExternalFixtureProvider( 'fixture' );
		$providers = new ProviderRegistry( array( $provider ) );
		$policies  = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'fixture' ), $provider->get_credential_policy(), null );
		$secrets = new class( $policies ) extends SecretsFile {
			public function __construct( ProviderSecretPolicyCatalog $policies ) {
				parent::__construct( '/nonexistent/secrets.php', array(), $policies );
			}

			public function assert_managed_storage_ready(): void {
			}

			/** @return array<string, array<string, mixed>> */
			public function credential_profiles( ProviderCode|string $provider ): array {
				unset( $provider );

				return array();
			}

			/** @return array<string, array<string, mixed>> */
			public function webhook_profiles( ProviderCode|string $provider ): array {
				unset( $provider );

				return array();
			}
		};

		$database = new class() extends Database {
			public function __construct() {
			}

			public function require_ready(): void {
			}
		};

		$plugins = new class( $managed_plugins ) extends PluginRepository {
			/** @param list<Plugin> $items */
			public function __construct( private readonly array $items ) {
			}

			/** @return list<Plugin> */
			public function all_booster_plugins(): array {
				return $this->items;
			}

			/** @return array<string, Plugin> */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the repository contract.
			public function all_deployment_plugins( ?PackageSource $source = null ): array {
				$keyed = array();
				foreach ( $this->items as $item ) {
					$keyed[ (string) $item->get_identifier() ] = $item;
				}

				return $keyed;
			}

			public function booster_plugin_from_file( $file ): Plugin {
				foreach ( $this->items as $item ) {
					if ( $item->get_identifier() === $file ) {
						return $item;
					}
				}
				throw new PluginNotFound( 'Missing fixture plugin.' );
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}
		};

		$themes = new class() extends ThemeRepository {
			public function __construct() {
			}

			/** @return array{} */
			public function all_booster_themes(): array {
				return array();
			}

			/** @return array{} */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the repository contract.
			public function all_deployment_themes( ?PackageSource $source = null ): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}
		};

		$usage_db = new class() {
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );

				return $query;
			}

			/** @return array{} */
			public function get_results( string $query ): array {
				unset( $query );

				return array();
			}
		};

		$settings = new ProviderSettingsPresenter(
			$providers,
			$secrets,
			new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages' ),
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
			$database,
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
			 * @param string               $view
			 * @param array<string, mixed> $data
			 */
			protected function render( $view, $data = array() ) {
				unset( $view );
				$this->captured_data = is_array( $data ) ? $data : array();

				return $this->captured_data;
			}
		};

		$_GET['package'] = $package_file;
		$dashboard->get_plugins();
		$data = $dashboard->captured_data;
		self::assertIsArray( $data );

		$package                   = $data['package'];
		$package_view              = $data['package_view'];
		$package_provider_settings = $data['package_provider_settings'];
		$package_branch_readiness  = $data['package_branch_readiness'];
		$package_extension_panels  = $data['package_extension_panels'];
		$package_source            = $data['package_source'];
		$package_paused            = $data['package_paused'];
		$package_working_copy      = $data['package_working_copy'];
		$package_edit_projection   = $data['package_edit_projection'];

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

		return (string) ob_get_clean();
	}

	private function make_plugin(
		string $file,
		string $name,
		string $provider_code,
		string $repository,
		string $repository_id
	): Plugin {
		$plugin = Plugin::from_wp_array(
			$file,
			array_fill_keys(
				array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ),
				''
			) + array(
				'Name'    => $name,
				'Network' => false,
			)
		);
		$plugin->set_repository( new ManagedRepository( $provider_code, $repository, $repository_id, 'main' ) );
		$plugin->set_adoption_token( $provider_code . ':' . $repository_id . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $plugin;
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
