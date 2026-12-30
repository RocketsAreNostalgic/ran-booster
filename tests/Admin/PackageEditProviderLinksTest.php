<?php
/**
 * Security, escaping, capability, and URL-safety tests for package edit provider and repository links.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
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
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Theme;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

final class PackageEditProviderLinksTest extends TestCase {
	use DomXPathTrait;

	private const ASIDE = '//aside[contains(@class, "ran-booster-package-summary")]';

	#[Before]
	public function reset_provider_link_globals(): void {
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

	#[After]
	public function cleanup_provider_link_globals(): void {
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

	/** @return iterable<string, array{0: array<string, mixed>}> */
	public static function sidebar_security_cases(): iterable {
		$admin   = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=';
		$network = 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=';

		yield 'single site plugin escapes provider label and enforces external target safety' => array(
			array(
				'provider'       => 'custom-git',
				'label'          => 'Custom <Git>',
				'url_base'       => 'https://git.example.test/',
				'external_href'  => 'https://git.example.test/owner/example',
				'manage_href'    => $admin . 'custom-git&panel=repositories&repository=repo-42',
				'settings_href'  => $admin . 'custom-git',
				'settings_label' => 'Open Custom <Git> settings',
			),
		);
		yield 'multisite theme routes internal Booster links through network admin' => array(
			array(
				'type'           => 'theme',
				'multisite'      => true,
				'provider'       => 'bb',
				'label'          => 'Bitbucket Cloud',
				'url_base'       => 'https://bitbucket.org/',
				'external_href'  => 'https://bitbucket.org/owner/example',
				'manage_href'    => $network . 'bb&panel=repositories&repository=repo-42',
				'settings_href'  => $network . 'bb',
				'settings_label' => 'Open Bitbucket Cloud settings',
			),
		);
		yield 'identity conflict omits Manage repository but keeps provider link' => array(
			array(
				'readiness'     => array(
					'id'      => '',
					'reasons' => array( 'repository_identity_conflict' ),
				),
				'manage_href'   => null,
				'settings_href' => $admin . 'gh',
			),
		);
		yield 'missing repository id omits Manage repository but keeps provider link' => array(
			array(
				'type'          => 'theme',
				'repo_id'       => '',
				'manage_href'   => null,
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
				'manage_href'    => null,
				'settings_href'  => null,
			),
		);
		yield 'unavailable provider omits all provider and external links' => array(
			array(
				'provider'       => 'temporarily-offline',
				'label'          => 'Offline Provider',
				'url_base'       => '',
				'available'      => false,
				'external_href'  => null,
				'manage_href'    => null,
				'settings_href'  => null,
				'settings_label' => 'Open Offline Provider settings',
			),
		);
		yield 'available provider without url base omits external link while keeping Booster links' => array(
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
	#[DataProvider( 'sidebar_security_cases' )]
	public function test_sidebar_enforces_escaping_target_safety_capability_identity_and_multisite_links( array $overrides ): void {
		$case = array_merge(
			array(
				'type'           => 'plugin',
				'multisite'      => false,
				'provider'       => 'gh',
				'label'          => 'GitHub',
				'url_base'       => 'https://github.com/',
				'available'      => true,
				'repo_id'        => 'repo-42',
				'readiness'      => null,
				'manage_options' => true,
				'external_href'  => 'https://github.com/owner/example',
				'manage_href'    => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42',
				'settings_href'  => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				'settings_label' => 'Open GitHub settings',
			),
			$overrides
		);

		$GLOBALS['ran_booster_package_view_multisite']              = (bool) $case['multisite'];
		$GLOBALS['ran_booster_dashboard_test_multisite']            = (bool) $case['multisite'];
		$GLOBALS['ran_booster_package_mutation_guard_multisite']    = (bool) $case['multisite'];
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = (bool) $case['manage_options'];

		$readiness = is_array( $case['readiness'] )
			? $this->ready_branch_readiness( $case['provider'], $case['readiness']['id'], $case['readiness']['reasons'] )
			: null;
		$presenter = 'plugin' === $case['type'] ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package   = $this->make_package( $case['type'], $case['provider'], 'owner/example', $case['repo_id'] );
		$html      = $this->render_edit_view(
			array(
				'package'      => $package,
				'package_view' => $presenter,
			) + $presenter->edit(
				$package,
				$this->provider_settings( $case['provider'], $case['label'], $case['url_base'], $case['available'] ),
				$readiness,
				$package->get_source()->value
			)
		);
		$xpath     = self::dom_xpath( $html );

		self::assertStringNotContainsString( '<Git>', $html );

		if ( null === $case['external_href'] ) {
			self::assert_xpath_count( 0, $xpath, self::ASIDE . '//a[@class="ran-booster-repository-link"]' );
		} else {
			self::assert_xpath_count(
				1,
				$xpath,
				self::ASIDE . '//a[@class="ran-booster-repository-link" and @href="' . $case['external_href'] . '" and @target="_blank" and @rel="noopener noreferrer"]'
			);
		}

		if ( null === $case['manage_href'] ) {
			self::assert_xpath_count( 0, $xpath, self::ASIDE . '//a[normalize-space()="Manage repository"]' );
		} else {
			self::assert_xpath_count(
				1,
				$xpath,
				self::ASIDE . '//a[@href="' . $case['manage_href'] . '" and not(@target) and normalize-space()="Manage repository"]'
			);
		}

		if ( null === $case['settings_href'] ) {
			self::assert_xpath_count( 0, $xpath, self::ASIDE . '//a[contains(normalize-space(), "settings")]' );
		} else {
			self::assert_xpath_count(
				1,
				$xpath,
				self::ASIDE . '//a[@href="' . $case['settings_href'] . '" and not(@target) and normalize-space()="' . $case['settings_label'] . '"]'
			);
		}

		if ( ! $case['available'] ) {
			self::assertStringNotContainsString( 'tab=' . $case['provider'], $html );
		}

		self::assert_xpath_count(
			0,
			$xpath,
			'//*[local-name()="svg" and contains(@class, "ran-booster-icon") and (@width="14" or @width="15" or @height="14" or @height="15")]'
		);
	}

	public function test_dashboard_edit_omits_manage_repository_on_identity_conflict_for_non_webhook_provider(): void {
		$first = $this->make_package( 'plugin', 'fixture', 'owner/repo-a', 'repo-42', 'alpha/alpha.php', 'Alpha Plugin', true );
		$other = $this->make_package( 'plugin', 'fixture', 'owner/repo-b', 'repo-42', 'beta/beta.php', 'Beta Plugin', true );
		self::assertInstanceOf( Plugin::class, $first );
		self::assertInstanceOf( Plugin::class, $other );

		$conflicting_xpath = self::dom_xpath( $this->render_dashboard_plugin_edit( array( $first, $other ), 'alpha/alpha.php' ) );
		self::assert_xpath_count(
			1,
			$conflicting_xpath,
			self::ASIDE . '//a[@class="ran-booster-repository-link" and @href="https://fixtures.example.test/owner/repo-a" and @target="_blank" and @rel="noopener noreferrer"]'
		);
		self::assert_xpath_count( 0, $conflicting_xpath, self::ASIDE . '//a[normalize-space()="Manage repository"]' );
		self::assert_xpath_count(
			1,
			$conflicting_xpath,
			self::ASIDE . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture" and not(@target)]'
		);

		$clean_xpath = self::dom_xpath( $this->render_dashboard_plugin_edit( array( $first ), 'alpha/alpha.php' ) );
		self::assert_xpath_count(
			1,
			$clean_xpath,
			self::ASIDE . '//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=repo-42" and not(@target) and normalize-space()="Manage repository"]'
		);
	}

	/** @param array<string, mixed> $data */
	private function render_edit_view( array $data ): string {
		$package                              = $data['package'];
		$package_view                         = $data['package_view'];
		$package_provider_settings            = $data['package_provider_settings'];
		$package_branch_readiness             = $data['package_branch_readiness'] ?? null;
		$package_extension_panels             = $data['package_extension_panels'] ?? array();
		$package_source                       = $data['package_source'] ?? array();
		$package_paused                       = $data['package_paused'] ?? false;
		$package_working_copy                 = $data['package_working_copy'] ?? false;
		$package_repository_identity_conflict = $data['package_repository_identity_conflict'] ?? false;
		$package_edit_projection              = $data['package_edit_projection'] ?? null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

		return (string) ob_get_clean();
	}

	private function make_package(
		string $type,
		string $provider_code,
		string $repository,
		string $repository_id,
		string $file = 'example/example.php',
		string $name = 'Example Package',
		bool $with_adoption_token = false
	): Plugin|Theme {
		if ( 'plugin' === $type ) {
			$wp_data = array_fill_keys(
				array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ),
				''
			) + array(
				'Name'    => $name,
				'Network' => false,
			);
			$package = '' === $repository_id
				? ( new class() extends Plugin {
					public function get_provider_repository_id(): ?string {
						return null;
					}
				} )::from_wp_array( $file, $wp_data )
				: Plugin::from_wp_array( $file, $wp_data );
		} else {
			$package = new class( '' === $repository_id, $name ) extends Theme {
				public function __construct( private readonly bool $omit_repository_id = false, string $name = 'Example Package' ) {
					$this->stylesheet = 'example-theme';
					$this->name       = $name;
					$this->version    = '1.0.0';
				}

				public function get_provider_repository_id(): ?string {
					return $this->omit_repository_id ? null : parent::get_provider_repository_id();
				}
			};
		}
		$package->set_repository( new ManagedRepository( $provider_code, $repository, '' === $repository_id ? 'placeholder-id' : $repository_id, 'main' ) );
		if ( $with_adoption_token ) {
			$package->set_adoption_token( $provider_code . ':' . $repository_id . ':11111111-1111-4111-8111-111111111111' );
		}
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $package;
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
		$providers = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ) );
		$secrets   = $this->createStub( SecretsFile::class );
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
			static fn ( string $file ): Plugin => $keyed[ $file ] ?? throw new PluginNotFound( 'Missing fixture plugin.' )
		);

		$themes = $this->createStub( ThemeRepository::class );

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
		self::assertNull( $settings->inventory()->build_package_branch_readiness( $managed_plugins[0] ) );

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
}
