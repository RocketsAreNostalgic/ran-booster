<?php
/**
 * Tests provider repository rows, credential and webhook usage, and Push-to-Deploy readiness views.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Admin\ProviderRepositoryInventoryPresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookStateStore;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ProviderConnectionsReadinessTest extends TestCase {
	private const string CALLBACK_COM  = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh';
	private const string CALLBACK_TEST = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';
	private const string ROW_BASE      = '//ul[contains(@class,"ran-booster-push-readiness__list")]/li';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle hook.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$GLOBALS['ran_booster_test_capabilities']          = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		$GLOBALS['ran_booster_admin_view_actions']         = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle hook.
	protected function tearDown(): void {
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$GLOBALS['ran_booster_test_capabilities']          = array();
	}

	public function test_repositories_list_links_packages_bounded_and_respects_capabilities(): void {
		$make_summary = static fn ( int $n ): array => self::plugin_package_summary(
			'pkg-' . $n . '/pkg.php',
			'Package ' . $n,
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=pkg-' . $n,
			'manual'
		);
		$renderer     = new RepositoryTableRenderer();
		$render_row   = static function ( string $key, string $repository, array $references, array $summaries ) use ( $renderer ): string {
			ob_start();
			$renderer->render(
				'heading',
				array(
					array(
						'key'                => $key,
						'repository'         => $repository,
						'detail_url'         => 'https://example.test/' . $key,
						'package_references' => $references,
						'package_summaries'  => $summaries,
					),
				)
			);

			return (string) ob_get_clean();
		};

		// 1 package: rendered as link.
		$one_html = $render_row( 'repo-1', 'owner/one', array( 'pkg-1/pkg.php' ), array( $make_summary( 1 ) ) );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=pkg-1">Package 1</a>', $one_html );
		self::assertStringNotContainsString( 'more package', $one_html );

		// 5 packages: bounded to first 3 + "2 more packages" linking to repository detail.
		$five_html = $render_row(
			'repo-5',
			'owner/five',
			array( 'pkg-1/pkg.php', 'pkg-2/pkg.php', 'pkg-3/pkg.php', 'pkg-4/pkg.php', 'pkg-5/pkg.php' ),
			array_map( $make_summary, range( 1, 5 ) )
		);
		self::assertStringContainsString( 'Package 1', $five_html );
		self::assertStringContainsString( 'Package 3', $five_html );
		self::assertStringNotContainsString( 'Package 4', $five_html );
		self::assertStringContainsString( '<a href="https://example.test/repo-5">2 more packages</a>', $five_html );

		// Without update_plugins capability: presenter omits settings_url and renderer prints plain text.
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( 'pkg-1/pkg.php' );
		$package->method( 'get_display_name' )->willReturn( 'Package 1' );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_subdirectory' )->willReturn( '' );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$denied_summary = $this->inventory_presenter()->package_summary( $package, PackageSource::BRANCH, 'plugin' );
		self::assertSame( '', $denied_summary['settings_url'] );

		$unlinked_html = $render_row( 'repo-1', 'owner/one', array( 'pkg-1/pkg.php' ), array( $denied_summary ) );
		self::assertStringContainsString( '<li>Package 1</li>', $unlinked_html );
		self::assertStringNotContainsString( 'page=ran-booster-plugins', $unlinked_html );
	}

	public function test_automatic_rows_on_unready_site_show_automatic_unavailable_and_drop_red_disabled_status(): void {
		$projected = ( new ProviderRepositoryRowsNormalizer() )->project_page(
			array(
				'provider'                     => $this->provider(),
				'webhook_assistance_readiness' => self::webhook_readiness( 'blocked', 'http://site.local/wp-json/ran-booster/v1/webhooks/gh', array( 'callback_requires_public_https' ) ),
				'provider_repositories'        => self::provider_repositories(
					array( 'owner' ),
					array(
						self::repository_entry( 'owner/auto-only', '101', 'branch', array( 'auto/auto.php' ), 1, 0, array( 'has_automatic_branch_consumer' => true ) ),
						self::repository_entry( 'owner/mixed', '102', 'branch', array( 'auto/auto.php', 'manual/manual.php' ), 1, 1, array( 'has_automatic_branch_consumer' => true ) ),
						self::repository_entry( 'owner/manual-only', '103', 'branch', array( 'manual/manual.php' ), 0, 1 ),
						self::repository_entry( 'owner/release-only', '104', 'release_asset', array( 'rel/rel.php' ), 1, 0 ),
					)
				),
			)
		);
		$rows      = array_column( $projected['repository_table_rows'], null, 'repository_id' );

		// All-Automatic Branch row: "Automatic — unavailable", neutral, no red "Push-to-Deploy disabled".
		self::assertSame( 'Automatic — unavailable', $rows['101']['management_label'] );
		self::assertSame( 'neutral', $rows['101']['management_label_tone'] );
		self::assertSame( 'Automatic — unavailable', $rows['101']['policies'][0]['label'] );
		self::assertSame( 'neutral', $rows['101']['policies'][0]['tone'] );
		self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows['101']['statuses'], 'label' ) );

		// Mixed policies with Automatic: keeps "Mixed policies" and adds muted detail "Automatic unavailable on this site".
		self::assertSame( 'Mixed policies', $rows['102']['management_label'] );
		self::assertSame( 'Automatic unavailable on this site', $rows['102']['policy_detail'] );
		self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows['102']['statuses'], 'label' ) );

		// Manual and Releases rows unchanged, with no red "Push-to-Deploy disabled".
		self::assertSame( 'Manual', $rows['103']['management_label'] );
		self::assertSame( '', $rows['103']['policy_detail'] );
		self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows['103']['statuses'], 'label' ) );
		self::assertSame( 'Releases', $rows['104']['management_label'] );
		self::assertSame( '', $rows['104']['policy_detail'] );
	}

	public function test_credentials_table_used_by_covers_empty_single_multiple_capped_and_capabilities(): void {
		$make_pkg = static fn ( int $n, string $display_name, bool $installed = true ): array => array(
			'type'         => 'plugin',
			'identifier'   => 'pkg-' . $n . '/pkg.php',
			'display_name' => $display_name,
			'installed'    => $installed,
			'edit_url'     => $installed ? 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=pkg-' . $n . '%2Fpkg.php' : null,
		);

		$html  = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array(
					self::credential_profile( 'cred_zero', 'Zero', 0, array() ),
					self::credential_profile( 'cred_one', 'One', 1, array( $make_pkg( 1, 'RAN Duplicate Detector' ) ) ),
					self::credential_profile(
						'cred_five',
						'Five',
						5,
						array(
							$make_pkg( 1, 'Alpha Plugin' ),
							$make_pkg( 2, 'Beta Plugin' ),
							$make_pkg( 3, 'Gamma Plugin' ),
							$make_pkg( 4, 'Delta Plugin' ),
							$make_pkg( 5, '', false ),
						)
					),
					self::credential_profile( 'cred_capped', 'Capped', 22, array( $make_pkg( 1, 'First Listed' ), $make_pkg( 2, 'Second Listed' ) ) ),
				),
			)
		);
		$xpath = $this->parse_xpath( $html );

		// 0 entries: "Not used" neutral pill with no disclosure (parity with Webhook secrets).
		$this->assert_xpath_text( $xpath, 'Not used', '//tr[td/strong="Zero"]/td[@data-label="Used by"]/*[@data-ran-booster-badge][@data-ran-booster-badge-intent="none"]' );
		$this->assert_xpath_count( $xpath, 0.0, '//tr[td/strong="Zero"]/td[@data-label="Used by"]//details' );

		// 1 entry: inline plain link with display name only, no count prefix, no disclosure, no "Plugin:" prefix.
		$this->assert_xpath_count( $xpath, 0.0, '//tr[td/strong="One"]/td[@data-label="Used by"]//details' );
		$this->assert_xpath_text( $xpath, 'RAN Duplicate Detector', '//tr[td/strong="One"]/td[@data-label="Used by"]/a' );
		$one_cell = $this->xpath_text( $xpath, '//tr[td/strong="One"]/td[@data-label="Used by"]' );
		self::assertStringNotContainsString( '1 package', $one_cell );
		self::assertStringNotContainsString( 'Plugin:', $one_cell );

		// 2+ entries: native in-cell <details> with localized count, display names, uninstalled identifier fallback, and no legacy "Show all N" overflow row.
		$this->assert_xpath_text( $xpath, '5 packages', '//tr[td/strong="Five"]/td[@data-label="Used by"]/details[@class="ran-booster-usage-disclosure"]/summary' );
		$this->assert_xpath_text( $xpath, 'Alpha Plugin', '//tr[td/strong="Five"]/td[@data-label="Used by"]//ul[@class="ran-booster-usage-disclosure__list"]/li[1]/a' );
		$this->assert_xpath_text( $xpath, 'pkg-5/pkg.php (not installed)', '//tr[td/strong="Five"]/td[@data-label="Used by"]//ul[@class="ran-booster-usage-disclosure__list"]/li[5]/span' );
		self::assertStringNotContainsString( 'Show all 5', $html );
		self::assertStringNotContainsString( 'ran-booster-credential-usage-all-', $html );
		self::assertStringNotContainsString( 'Packages using Five (5)', $html );

		// Capped list preserves "N more packages" note inside the in-cell list.
		$this->assert_xpath_text( $xpath, '22 packages', '//tr[td/strong="Capped"]/td[@data-label="Used by"]/details[@class="ran-booster-usage-disclosure"]/summary' );
		$this->assert_xpath_text( $xpath, '20 more packages', '//tr[td/strong="Capped"]/td[@data-label="Used by"]//li[@class="ran-booster-usage-disclosure__omitted"]' );

		// Without update_plugins capability, presenter omits edit_url and Used by renders plain text without "(not installed)" or "Plugin:".
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$denied_pkg = $this->inventory_presenter()->package_usage_link(
			array(
				'type'       => 'plugin',
				'identifier' => 'pkg-1/pkg.php',
				'installed'  => true,
			),
			array( "plugin\0pkg-1/pkg.php" => 'RAN Duplicate Detector' )
		);
		self::assertArrayHasKey( 'edit_url', $denied_pkg );
		self::assertNull( $denied_pkg['edit_url'] );
		self::assertSame( 'RAN Duplicate Detector', $denied_pkg['display_name'] );

		$no_cap_html = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array( self::credential_profile( 'cred_one', 'One', 1, array( $denied_pkg ) ) ),
			)
		);
		$no_cap_cell = $this->xpath_text( $this->parse_xpath( $no_cap_html ), '//tr[td/strong="One"]/td[@data-label="Used by"]' );
		self::assertSame( 'RAN Duplicate Detector', $no_cap_cell );
		self::assertStringContainsString( '<span>RAN Duplicate Detector</span>', $no_cap_html );
		self::assertStringNotContainsString( '(not installed)', $no_cap_cell );
		self::assertStringNotContainsString( 'Plugin:', $no_cap_cell );
		self::assertStringNotContainsString( 'page=ran-booster-plugins&amp;package=pkg-1', $no_cap_html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_package_usage_link_resolves_display_names_fallbacks_and_network_aware_urls(): void {
		$make_package = function ( string $identifier, string $display_name ): Package {
			$package = $this->createStub( Package::class );
			$package->method( 'get_provider_code' )->willReturn( 'gh' );
			$package->method( 'get_identifier' )->willReturn( $identifier );
			$package->method( 'get_display_name' )->willReturn( $display_name );
			$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );

			return $package;
		};

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'dup/duplicate.php' => $make_package( 'dup/duplicate.php', 'RAN Duplicate Detector' ) ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'ran-theme' => $make_package( 'ran-theme', 'RAN Starter Theme' ) ) );

		$inventory  = $this->inventory_presenter( $plugins, $themes );
		$names      = $inventory->package_display_names( 'gh' );
		$usage_link = static fn ( string $type, string $identifier, bool $installed ): array => $inventory->package_usage_link(
			array(
				'type'       => $type,
				'identifier' => $identifier,
				'installed'  => $installed,
			),
			$names
		);

		$single_site = $usage_link( 'plugin', 'dup/duplicate.php', true );
		self::assertSame( 'RAN Duplicate Detector', $single_site['display_name'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=dup%2Fduplicate.php', $single_site['edit_url'] );

		$uninstalled = $usage_link( 'theme', 'missing-theme', false );
		self::assertSame( 'missing-theme', $uninstalled['display_name'] );
		self::assertNull( $uninstalled['edit_url'] );

		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$multisite                                     = $usage_link( 'theme', 'ran-theme', true );
		self::assertSame( 'RAN Starter Theme', $multisite['display_name'] );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&package=ran-theme', $multisite['edit_url'] );
	}

	public function test_webhook_secrets_table_used_by_covers_zero_single_multiple_and_releases_only(): void {
		$html  = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $this->manual_owner_scope_provider(),
				'webhook_profiles'             => array(
					self::webhook_profile( 'wh_zero', 'Zero secret', 'repository', 'acme/unused', usage: self::webhook_usage( 0 ) ),
					self::webhook_profile( 'wh_one', 'Single secret', 'repository', 'acme/solo-repo', usage: self::webhook_usage( 1, array( 'acme/solo-repo' ) ), authority_id: '101' ),
					self::webhook_profile( 'wh_many', 'Multi secret', 'owner', 'acme', usage: self::webhook_usage( 3, array( 'acme/solo-repo', 'acme/second-repo' ) ) ),
					self::webhook_profile( 'wh_releases', 'Releases secret', 'repository', 'other/releases-only', usage: self::webhook_usage( 2, array( 'other/releases-only' ) ) ),
				),
				'webhook_assistance_readiness' => self::webhook_readiness(
					'ready',
					self::CALLBACK_TEST,
					array(),
					array(
						self::readiness_repo( 'acme/solo-repo', '101', 'shared' ),
						self::readiness_repo( 'acme/second-repo', '102', 'shared' ),
					)
				),
				'provider_repositories'        => self::provider_repositories(
					array( 'acme' ),
					array(
						array(
							'target'        => 'acme/solo-repo',
							'repository_id' => '101',
							'source'        => 'branch',
						),
						array(
							'target'        => 'acme/second-repo',
							'repository_id' => '102',
							'source'        => 'branch',
						),
					)
				),
			)
		);
		$xpath = $this->parse_xpath( $html );

		// 0 entries: "Not used" neutral pill.
		$this->assert_xpath_text( $xpath, 'Not used', '//tr[td/strong="Zero secret"]/td[@data-label="Used by"]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"]' );

		// 1 Branch repository: inline plain link to #ran-booster-repository-webhook-heading, nowrap segments with <wbr> after /, no disclosure, no redundant package count.
		$this->assert_xpath_count( $xpath, 0.0, '//tr[td/strong="Single secret"]/td[@data-label="Used by"]//details' );
		$this->assert_xpath_text( $xpath, 'acme/solo-repo', '//tr[td/strong="Single secret"]/td[@data-label="Used by"]/a[@class="ran-booster-usage-list__locator"]' );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
			$this->xpath_raw( $xpath, '//tr[td/strong="Single secret"]/td[@data-label="Used by"]/a/@href' )
		);
		self::assertStringNotContainsString( '1 package', $this->xpath_text( $xpath, '//tr[td/strong="Single secret"]/td[@data-label="Used by"]' ) );
		self::assertStringContainsString(
			'<span class="ran-booster-usage-list__locator-part">acme/</span><wbr><span class="ran-booster-usage-list__locator-part">solo-repo</span>',
			$html
		);

		// 2+ Branch repositories: borderless <details> with "2 repositories", plain <ul> linking to #ran-booster-repository-webhook-heading, no redundant package count.
		$this->assert_xpath_text( $xpath, '2 repositories', '//tr[td/strong="Multi secret"]/td[@data-label="Used by"]/details[contains(@class,"ran-booster-usage-disclosure")]/summary' );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=102#ran-booster-repository-webhook-heading',
			$this->xpath_raw( $xpath, '//tr[td/strong="Multi secret"]/td[@data-label="Used by"]//ul[@class="ran-booster-usage-disclosure__list"]/li[2]/a/@href' )
		);
		self::assertStringNotContainsString( '3 packages', $this->xpath_text( $xpath, '//tr[td/strong="Multi secret"]/td[@data-label="Used by"]' ) );

		// Releases-only (0 Branch repositories): marked "Not used" per #1508 using WebhookReadiness::covered_repositories().
		$this->assert_xpath_count( $xpath, 0.0, '//tr[td/strong="Releases secret"]/td[@data-label="Used by"]//details' );
		$this->assert_xpath_text( $xpath, 'Not used', '//tr[td/strong="Releases secret"]/td[@data-label="Used by"]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"]' );
		$this->assert_xpath_text( $xpath, 'Not used', '//select[@id="ran-booster-secret-status-filter"]/option[@value="not_used"]' );
	}

	public function test_webhook_secrets_not_used_status_filter_uses_branch_coverage_and_preserves_unavailable_usage(): void {
		$provider  = $this->manual_owner_scope_provider();
		$profiles  = array(
			self::webhook_profile( 'wh_zero', 'Zero secret', 'repository', 'acme/unused', usage: self::webhook_usage( 0 ) ),
			self::webhook_profile( 'wh_one', 'Single secret', 'repository', 'acme/solo-repo', usage: self::webhook_usage( 1, array( 'acme/solo-repo' ) ), authority_id: '101' ),
			self::webhook_profile( 'wh_releases', 'Releases secret', 'repository', 'other/releases-only', usage: self::webhook_usage( 2, array( 'other/releases-only' ) ) ),
		);
		$readiness = self::webhook_readiness( 'ready', self::CALLBACK_TEST, array(), array( self::readiness_repo( 'acme/solo-repo', '101', 'repository' ) ) );

		$filtered_html  = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => $profiles,
				'webhook_assistance_readiness' => $readiness,
				'provider_list_state'          => array( 'status' => 'not_used' ),
			)
		);
		$filtered_xpath = $this->parse_xpath( $filtered_html );
		$this->assert_xpath_count( $filtered_xpath, 1.0, '//select[@id="ran-booster-secret-status-filter"]/option[@value="not_used" and @selected]' );
		$this->assert_xpath_count( $filtered_xpath, 1.0, '//tr[td/strong="Zero secret"]' );
		$this->assert_xpath_count( $filtered_xpath, 1.0, '//tr[td/strong="Releases secret"]' );
		$this->assert_xpath_count( $filtered_xpath, 0.0, '//tr[td/strong="Single secret"]' );
		self::assertStringContainsString( 'status=not_used', $filtered_html );

		// Ready locally still includes configured secrets regardless of Branch coverage.
		$ready_html = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => $profiles,
				'webhook_assistance_readiness' => $readiness,
				'provider_list_state'          => array( 'status' => 'ready' ),
			)
		);
		self::assertStringContainsString( 'Zero secret', $ready_html );
		self::assertStringContainsString( 'Single secret', $ready_html );
		self::assertStringContainsString( 'Releases secret', $ready_html );

		// When managed package readiness is unavailable, secrets are never falsely marked Not used.
		$unavailable_html = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => array(
					self::webhook_profile(
						'wh_unknown',
						'Unknown usage secret',
						'repository',
						'acme/solo-repo',
						usage: array(
							'available'    => false,
							'total'        => null,
							'repositories' => array(),
						)
					),
				),
				'webhook_assistance_readiness' => self::webhook_readiness( 'blocked', self::CALLBACK_TEST, array( 'managed_packages_unavailable' ) ),
				'provider_list_state'          => array( 'status' => 'not_used' ),
			)
		);
		self::assertStringNotContainsString( 'Unknown usage secret', $unavailable_html );
		self::assertStringContainsString( 'No webhook secrets match the current filters.', $unavailable_html );
	}

	/**
	 * @param list<array<string, mixed>> $profiles
	 * @param list<string>               $expected_contains
	 * @param list<string>               $expected_absent
	 */
	#[DataProvider( 'repository_access_summary_cases' )]
	public function test_repository_access_summary_replaces_ready_rollup_with_expiry_alerts_and_affected_packages(
		array $profiles,
		array $expected_contains,
		array $expected_absent
	): void {
		$html = $this->render_provider_view( array( 'credential_profiles' => $profiles ) );

		foreach ( $expected_contains as $fragment ) {
			self::assertStringContainsString( $fragment, $html );
		}
		foreach ( $expected_absent as $fragment ) {
			self::assertStringNotContainsString( $fragment, $html );
		}
	}

	/** @return iterable<string, array{0: list<array<string, mixed>>, 1: list<string>, 2: list<string>}> */
	public static function repository_access_summary_cases(): iterable {
		$pkg = array(
			'type'       => 'plugin',
			'identifier' => 'affected/plugin.php',
			'installed'  => true,
			'edit_url'   => 'admin.php?page=ran-booster-plugins&package=affected%2Fplugin.php',
		);

		yield 'healthy_no_ready_rollup' => array(
			array( self::credential_profile( 'healthy', 'Healthy token', 1, array( $pkg ) ) ),
			array( 'No expiry alerts', 'No saved credentials are expired or expiring within 30 days.' ),
			array( '>Ready</span>' ),
		);
		yield 'expiring_within_30_days' => array(
			array( self::credential_profile( 'soon', 'Soon token', 1, array( $pkg ), 'warning', 'Expires in 14 days', 'warning' ) ),
			array( '1 credential expiring within 30 days', 'Expiring soon', '1 managed package affected.', 'affected/plugin.php' ),
			array(),
		);
		yield 'expired_and_expiring' => array(
			array(
				self::credential_profile( 'expired', 'Old token', 1, array( $pkg ), 'expired', 'Expired 2026-11-01', 'error' ),
				self::credential_profile( 'soon', 'Soon token', 0, array(), 'urgent', 'Expires in 3 days', 'error' ),
			),
			array( '1 expired, 1 expiring within 30 days', '>Expired</span>' ),
			array(),
		);
	}

	#[DataProvider( 'push_readiness_summary_cases' )]
	public function test_push_to_deploy_readiness_disclosure_rollup_order_badge_open_state_and_wording(
		bool $site_ready,
		int $secret_count,
		bool $over_secret_limit,
		int $branch_total,
		int $branch_verified,
		string $expected_summary,
		string $expected_badge,
		bool $expected_open,
		?string $expected_state,
		?string $expected_badge_intent,
		?string $expected_verified_label
	): void {
		$summary = WebhookReadiness::push_readiness_summary( true, $site_ready, false, $secret_count, $over_secret_limit, $branch_total, $branch_verified );

		self::assertSame( $expected_summary, $summary['summary'] );
		self::assertSame( $expected_badge, $summary['badge'] );
		self::assertSame( $expected_open, $summary['open'] );
		if ( null !== $expected_state ) {
			self::assertSame( $expected_state, $summary['state'] );
		}
		if ( null !== $expected_badge_intent ) {
			self::assertSame( $expected_badge_intent, $summary['badge_intent'] );
		}
		if ( null !== $expected_verified_label ) {
			self::assertSame( $expected_verified_label, $summary['verified_label'] );
		}
	}

	/** @return iterable<string, array{bool, int, bool, int, int, string, string, bool, ?string, ?string, ?string}> */
	public static function push_readiness_summary_cases(): iterable {
		yield 'receiver_blocked_first' => array( false, 0, false, 2, 0, 'Webhook receiver is not ready', 'Not ready', true, null, null, null );
		yield 'no_secret_with_branch_repos' => array( true, 0, false, 2, 0, 'No webhook secret yet', 'Not ready', true, null, null, null );
		yield 'partially_verified_repos' => array( true, 1, false, 4, 1, '1 of 4 Branch repositories verified', 'Not ready', true, null, null, null );
		yield 'all_verified_set_up_closed' => array( true, 1, false, 2, 2, '2 of 2 Branch repositories verified', 'Set up', false, null, 'stable', null );
		yield 'no_secret_no_branch_repos' => array( true, 0, false, 0, 0, 'No webhook secret yet', 'Not ready', true, 'not_ready', 'medium', 'No Branch repositories' );
		yield 'receiver_blocked_no_branch' => array( false, 0, false, 0, 0, 'Webhook receiver is not ready', 'Not ready', true, 'not_ready', 'medium', 'No Branch repositories' );
		yield 'over_limit_secrets_no_branch' => array( true, 51, true, 0, 0, 'Webhook secrets exceed the limit', 'Not ready', true, 'not_ready', null, 'No Branch repositories' );
		yield 'ready_secret_no_branch_repos' => array( true, 1, false, 0, 0, 'No Branch repositories yet', 'No Branch repositories', false, 'neutral', 'none', 'No Branch repositories' );
	}

	public function test_push_to_deploy_readiness_disclosure_renders_verified_manual_repo_as_set_up_and_closed(): void {
		// Packages set to Automatic is informational only -> still "Set up" and closed.
		$html = $this->render_provider_view(
			array(
				'webhook_profiles'             => array( self::repo_secret_profile() ),
				'webhook_assistance_readiness' => self::webhook_readiness(
					'ready',
					self::CALLBACK_COM,
					array(),
					array( self::readiness_repo( 'owner/repo', '101', 'repository', verified: true, last_verified_at: '2026-12-04T12:00:00Z' ) )
				),
				'provider_repositories'        => self::provider_repositories(
					array( 'owner' ),
					array( self::repository_entry( 'owner/repo', '101', 'branch', array( 'manual/manual.php' ), 0, 1 ) )
				),
			)
		);
		self::assertStringContainsString( 'Ready for public HTTPS delivery', $html );
		self::assertStringContainsString( '1 of 1 Branch repositories verified', $html );
		self::assertStringContainsString( '>Set up</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-push-readiness-disclosure" open>', $html );
		self::assertSame( 1, substr_count( $html, 'View activity' ) );
		self::assertLessThan( (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ), (int) strpos( $html, 'data-ran-booster-receiver-setup' ) );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-standalone-link-row' ), (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ) );
	}

	public function test_repository_row_enrichment_fallback_shows_exact_warnings_with_logging_link(): void {
		$throw_extension = static function (): array {
			throw new RuntimeException( 'Extension exploded.' );
		};
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][]         = $throw_extension;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_provider_repository_rows'][] = $throw_extension;
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$data       = array(
			'provider'              => $this->provider(),
			'provider_repositories' => self::provider_repositories(
				array( 'owner' ),
				array( self::repository_entry( 'owner/repo', '101', 'branch', array( 'pkg/pkg.php' ), 0, 1 ) )
			),
		);
		$projected  = $normalizer->project_page( $data );
		self::assertCount( 1, $projected['repository_enrichment_warnings'] );
		self::assertSame( 'provider_repository_row_enrichment', $projected['repository_enrichment_warnings'][0]['step'] );
		self::assertStringContainsString( 'An extension&#039;s repository details couldn&#039;t be added, so rows show Booster&#039;s own details only. Turn on ', $projected['repository_enrichment_warnings'][0]['message_html'] );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a> to record why.', $projected['repository_enrichment_warnings'][0]['message_html'] );

		// Render repositories panel to verify the warning renders above the rows.
		$html = $this->render_provider_view(
			array(
				'provider_task'         => 'repositories',
				'provider_repositories' => $data['provider_repositories'],
			)
		);
		self::assertStringContainsString( 'data-ran-booster-repository-enrichment-warning="provider_repository_row_enrichment"', $html );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-repository-list' ), (int) strpos( $html, 'data-ran-booster-repository-enrichment-warning' ) );

		// Push-to-Deploy enrichment pass fallback reports exact approved sentence and Troubleshooting -> Logging link.
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$throwing_state                                    = new WebhookStateStore(
			static fn (): bool => true,
			static function (): array {
				throw new RuntimeException( 'Webhook state read failed.' );
			}
		);
		$readiness               = new WebhookReadiness(
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$this->createStub( SecretsFile::class ),
			$this->createStub( Database::class ),
			static fn (): bool => true,
			static fn (): string => self::CALLBACK_COM,
			$throwing_state
		);
		$broken_webhook_controls = new RepositoryWebhookManagementControls(
			$readiness,
			$throwing_state,
			$this->createStub( SecretsFile::class ),
			$this->createStub( AdminInteractionFacade::class ),
			new ProviderRegistry(),
			dirname( __DIR__, 2 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new ManagedPackageWebhookAuthorityResolver(
				$this->createStub( PluginRepository::class ),
				$this->createStub( ThemeRepository::class )
			)
		);
		$webhook_projected       = $normalizer->project_page( $data, $broken_webhook_controls );
		self::assertCount( 1, $webhook_projected['repository_enrichment_warnings'] );
		self::assertSame( 'webhook_repository_row_enrichment', $webhook_projected['repository_enrichment_warnings'][0]['step'] );
		self::assertStringContainsString( 'Push-to-Deploy details couldn&#039;t be loaded, so no repository on this page shows its webhook status. Reload to try again, or turn on ', $webhook_projected['repository_enrichment_warnings'][0]['message_html'] );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a> to record why.', $webhook_projected['repository_enrichment_warnings'][0]['message_html'] );
	}

	public function test_push_to_deploy_readiness_lists_automatic_branch_packages_by_name_as_informational(): void {
		$html = $this->render_provider_view(
			array(
				'webhook_profiles'             => array( self::repo_secret_profile() ),
				'webhook_assistance_readiness' => self::webhook_readiness(
					'ready',
					self::CALLBACK_COM,
					array(),
					array( self::readiness_repo( 'owner/repo', '101', 'repository', verified: true, last_verified_at: '2026-12-04T12:00:00Z' ) )
				),
				'provider_repositories'        => self::provider_repositories(
					array( 'owner' ),
					array(
						self::repository_entry(
							'owner/repo',
							'101',
							'branch',
							array( 'auto/plugin.php' ),
							1,
							0,
							array( 'package_summaries' => array( self::plugin_package_summary( 'auto/plugin.php', 'Auto Deploy Plugin', 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto%2Fplugin.php', 'automatic' ) ) )
						),
					)
				),
			)
		);
		self::assertStringContainsString( '<strong>Packages set to Automatic</strong>', $html );
		self::assertStringContainsString( '<span class="ran-booster-push-readiness__value">1 package</span>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=auto%2Fplugin.php">Auto Deploy Plugin</a>', $html );
		self::assertMatchesRegularExpression(
			'/<li class="ran-booster-readiness-item ran-booster-push-readiness__item is-info">\s*<svg class="ran-booster-status-icon is-info"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Packages set to Automatic<\/strong>/s',
			$html
		);
	}

	#[DataProvider( 'push_to_deploy_providers' )]
	public function test_push_to_deploy_tab_aligns_heading_copy_single_reason_required_label_and_icon_rows(
		string $provider_code,
		string $provider_label
	): void {
		$provider           = $this->provider();
		$provider['code']   = $provider_code;
		$provider['label']  = $provider_label;
		$webhook_management = new class( $provider_code ) {
			public function __construct( private readonly string $code ) {
			}

			public function supports_provider( string $provider_code ): bool {
				return $this->code === $provider_code;
			}
		};

		$html  = $this->render_provider_view(
			array(
				'provider'                     => $provider,
				'webhook_management'           => $webhook_management,
				'webhook_profiles'             => array( self::repo_secret_profile() ),
				'webhook_assistance_readiness' => self::webhook_readiness(
					'blocked',
					'http://localhost/wp-json/ran-booster/v1/webhooks/' . $provider_code,
					array( 'callback_requires_public_https' ),
					array( self::readiness_repo( 'owner/repo', '101', 'repository', $provider_code, verified: false ) )
				),
				'provider_repositories'        => self::provider_repositories(
					array( 'owner' ),
					array(
						self::repository_entry(
							'owner/repo',
							'101',
							'branch',
							array( 'auto/plugin.php' ),
							1,
							0,
							array( 'package_summaries' => array( self::plugin_package_summary( 'auto/plugin.php', 'Auto Deploy Plugin', 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto%2Fplugin.php', 'automatic' ) ) )
						),
					)
				),
			)
		);
		$xpath = $this->parse_xpath( $html );

		// 1. No repeated Push-to-Deploy heading; panel aria-labelledby points to the tab link.
		self::assertSame( 'ran-booster-provider-task-tab-push-to-deploy', $this->xpath_raw( $xpath, '//section[@id="ran-booster-provider-task-panel"]/@aria-labelledby' ), $provider_label );
		$this->assert_xpath_text( $xpath, 'Push-to-Deploy', '//a[@id="ran-booster-provider-task-tab-push-to-deploy"]', $provider_label );
		$this->assert_xpath_count( $xpath, 0.0, '//section[@id="ran-booster-provider-task-panel"]//h4[normalize-space(.)="Push-to-Deploy"]', $provider_label );
		self::assertStringNotContainsString( 'ran-booster-webhook-instructions-heading', $html, $provider_label );

		// 2. Agreed provider-scoped description copy.
		self::assertStringContainsString( 'Updates a Branch package on this site when you push to its branch on ' . $provider_label . ', via a webhook trigger.', $html, $provider_label );
		self::assertStringNotContainsString( 'This Git provider uses one shared receiver on this site.', $html, $provider_label );

		// 3. Site reason appears once (only in the Push-to-Deploy notice); receiver row and readiness summary do not repeat it.
		self::assertSame( 1, substr_count( $html, 'public HTTPS URL' ), $provider_label );
		self::assertStringNotContainsString( 'public HTTPS address', $html, $provider_label );
		$this->assert_xpath_text( $xpath, 'Webhook receiver is not ready', '//span[@class="ran-booster-push-readiness-disclosure__summary"]', $provider_label );

		// 5. Readiness rows with shared status icons, exact labels, values, and per-row actions (replacing the fact grid).
		$this->assert_xpath_count( $xpath, 0.0, '//div[@data-ran-booster-ui-disclosure="provider-push-readiness"]//dl', $provider_label );
		$this->assert_xpath_count( $xpath, 4.0, self::ROW_BASE . '[contains(@class,"ran-booster-readiness-item")]', $provider_label );
		$this->assert_xpath_count( $xpath, 4.0, self::ROW_BASE . '/svg[contains(@class,"ran-booster-status-icon") and @aria-hidden="true"]', $provider_label );

		$expected_rows = array(
			1 => array( 'Webhook receiver', 'Not ready for Git provider delivery', 'is-warning' ),
			2 => array( 'Webhook secrets', '1 ready locally', 'is-success' ),
			3 => array( 'A webhook on each Branch repository', '0 of 1 Branch repositories verified', 'is-warning' ),
			4 => array( 'Packages set to Automatic', '1 package', 'is-info' ),
		);
		foreach ( $expected_rows as $index => $row_spec ) {
			$this->assert_xpath_text( $xpath, $row_spec[0], self::ROW_BASE . '[' . $index . ']/strong', $provider_label );
			$this->assert_xpath_text( $xpath, $row_spec[1], self::ROW_BASE . '[' . $index . ']/span[@class="ran-booster-push-readiness__value"]', $provider_label );
			$this->assert_xpath_count( $xpath, 1.0, self::ROW_BASE . '[' . $index . ']/svg[contains(@class,"' . $row_spec[2] . '")]', $provider_label );
		}

		$this->assert_xpath_count(
			$xpath,
			1.0,
			'//section[@id="ran-booster-receiver-setup"]//div[@data-ran-booster-receiver-panel="automated"]//div[@data-ran-booster-assistance-site-notice and contains(concat(" ", normalize-space(@class), " "), " notice-warning ") and contains(concat(" ", normalize-space(@class), " "), " is-warning ") and @data-ran-booster-ui-notice-intent="warning"]',
			$provider_label
		);
		$this->assert_xpath_count(
			$xpath,
			0.0,
			'//div[@data-ran-booster-assistance-site-notice and (contains(concat(" ", normalize-space(@class), " "), " notice-info ") or contains(concat(" ", normalize-space(@class), " "), " is-info ") or @data-ran-booster-ui-notice-intent="info")]',
			$provider_label
		);
		self::assertGreaterThan(
			(int) strpos( $html, 'data-ran-booster-ui-disclosure="provider-push-readiness"' ),
			(int) strpos( $html, 'data-ran-booster-assistance-site-notice' ),
			$provider_label
		);

		$this->assert_xpath_text( $xpath, 'Manage webhook secrets', self::ROW_BASE . '[2]/div[@class="ran-booster-push-readiness__actions"]/a', $provider_label );
		self::assertStringContainsString( 'view=signing-secrets', $this->xpath_raw( $xpath, self::ROW_BASE . '[2]/div[@class="ran-booster-push-readiness__actions"]/a/@href' ), $provider_label );
		$this->assert_xpath_text( $xpath, 'Set up a webhook', self::ROW_BASE . '[3]/div[@class="ran-booster-push-readiness__actions"]/a', $provider_label );
		self::assertSame( '#ran-booster-receiver-setup', $this->xpath_raw( $xpath, self::ROW_BASE . '[3]/div[@class="ran-booster-push-readiness__actions"]/a/@href' ), $provider_label );
		$this->assert_xpath_text( $xpath, 'Auto Deploy Plugin', self::ROW_BASE . '[4]/div[@class="ran-booster-push-readiness__actions"]//ul[@class="ran-booster-push-readiness__packages"]/li[1]/a', $provider_label );

		// 4. Automated setup Repository select is required and labelled "Repository (required)".
		$this->assert_xpath_text( $xpath, 'Repository (required)', '//label[@for="ran-booster-receiver-repository"]', $provider_label );
		$this->assert_xpath_count( $xpath, 1.0, '//select[@id="ran-booster-receiver-repository" and @name="repository" and @required]', $provider_label );
	}

	/** @return iterable<string, array{0: string, 1: string}> */
	public static function push_to_deploy_providers(): iterable {
		yield 'github' => array( 'gh', 'GitHub' );
		yield 'bitbucket' => array( 'bb', 'Bitbucket' );
	}

	public function test_push_to_deploy_readiness_rows_cover_ready_hard_failure_unassessed_over_limit_and_none_states(): void {
		// Ready receiver + zero automatic packages ("None" with no action list).
		$ready_html  = $this->render_provider_view( array( 'webhook_assistance_readiness' => self::webhook_readiness( 'ready', self::CALLBACK_COM ) ) );
		$ready_xpath = $this->parse_xpath( $ready_html );
		$this->assert_xpath_text( $ready_xpath, 'Ready for public HTTPS delivery', self::ROW_BASE . '[1]/span[@class="ran-booster-push-readiness__value"]' );
		$this->assert_xpath_count( $ready_xpath, 1.0, self::ROW_BASE . '[1]/svg[contains(@class,"is-success")]' );
		self::assertStringNotContainsString( 'public HTTPS address', $ready_html );
		$this->assert_xpath_text( $ready_xpath, 'Add webhook secret', self::ROW_BASE . '[2]/div[@class="ran-booster-push-readiness__actions"]/a' );
		self::assertSame( 'webhook', $this->xpath_raw( $ready_xpath, self::ROW_BASE . '[2]/div[@class="ran-booster-push-readiness__actions"]/a/@data-modal' ) );
		$this->assert_xpath_text( $ready_xpath, "None yet. Set a Branch package's Updates to Automatic.", self::ROW_BASE . '[4]/span[@class="ran-booster-push-readiness__value"]' );
		$this->assert_xpath_count( $ready_xpath, 1.0, self::ROW_BASE . '[4]/svg[contains(@class,"is-not-applicable")]' );
		$this->assert_xpath_count( $ready_xpath, 0.0, self::ROW_BASE . '[4]//div[@class="ran-booster-push-readiness__actions"]' );
		// With 0 Branch repositories and no secret, the disclosure still opens as "Not ready", keeps "No Branch repositories" on row 3, and hides "Set up a webhook".
		self::assertStringContainsString( 'ran-booster-push-readiness-disclosure" open>', $ready_html );
		$this->assert_xpath_text( $ready_xpath, 'No webhook secret yet', '//span[@class="ran-booster-push-readiness-disclosure__summary"]' );
		$this->assert_xpath_text( $ready_xpath, 'No Branch repositories', self::ROW_BASE . '[3]/span[@class="ran-booster-push-readiness__value"]' );
		$this->assert_xpath_count( $ready_xpath, 0.0, self::ROW_BASE . '[3]//div[@class="ran-booster-push-readiness__actions"]' );

		// Ready receiver + ready secret + 0 Branch repositories -> neutral closed disclosure.
		$neutral_html = $this->render_provider_view(
			array(
				'webhook_profiles'             => array(
					self::webhook_profile( 'wh_0123456789abcdef01234567', 'Shared secret', 'provider', '', usage: self::webhook_usage( 0 ), retired: false ),
				),
				'webhook_assistance_readiness' => self::webhook_readiness( 'ready', self::CALLBACK_COM ),
			)
		);
		self::assertStringNotContainsString( 'ran-booster-push-readiness-disclosure" open>', $neutral_html );
		self::assertStringContainsString( '>No Branch repositories</span>', $neutral_html );

		// Hard failure receiver uses warning icon and places the warning notice inside the manual setup panel when no Automated tabs render.
		$hard_xpath = $this->parse_xpath(
			$this->render_provider_view(
				array( 'webhook_assistance_readiness' => self::webhook_readiness( 'not_ready', self::CALLBACK_COM, array( 'database_unavailable' ) ) )
			)
		);
		$this->assert_xpath_count( $hard_xpath, 1.0, self::ROW_BASE . '[1]/svg[contains(@class,"is-warning")]' );
		$this->assert_xpath_count( $hard_xpath, 1.0, '//section[@id="ran-booster-receiver-setup"]//div[@data-ran-booster-assistance-site-notice and @data-ran-booster-ui-notice-intent="warning"]' );

		// Provider not capable + over-limit secrets (is-pending + is-error).
		$edge_profiles = array();
		for ( $i = 1; $i <= 51; ++$i ) {
			$edge_profiles[] = self::webhook_profile( 'wh-' . $i, 'Secret ' . $i, 'repository', 'owner/repo-' . $i );
		}
		$edge_xpath = $this->parse_xpath(
			$this->render_provider_view(
				array(
					'webhook_assistance_readiness' => null,
					'webhook_profiles'             => $edge_profiles,
				)
			)
		);
		$this->assert_xpath_text( $edge_xpath, 'Readiness not assessed', self::ROW_BASE . '[1]/span[@class="ran-booster-push-readiness__value"]' );
		$this->assert_xpath_count( $edge_xpath, 1.0, self::ROW_BASE . '[1]/svg[contains(@class,"is-not-checked")]' );
		$this->assert_xpath_text( $edge_xpath, 'Deliveries refused: over the secret limit', self::ROW_BASE . '[2]/span[@class="ran-booster-push-readiness__value"]' );
		$this->assert_xpath_count( $edge_xpath, 1.0, self::ROW_BASE . '[2]/svg[contains(@class,"is-error")]' );
	}

	public function test_webhook_secrets_card_header_uses_provider_section_header(): void {
		$xpath = $this->parse_xpath( $this->render_provider_view( array() ) );

		$this->assert_xpath_text( $xpath, 'ran-booster-provider-section__header', '//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//header[h4[@id="ran-booster-webhook-secrets-heading"]]/@class' );
		$this->assert_xpath_count( $xpath, 0.0, '//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings-section__header ")]' );
		$this->assert_xpath_count( $xpath, 1.0, '//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-provider-section__body ")]' );
		$this->assert_xpath_count( $xpath, 0.0, '//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings-section__body ")]' );
	}

	public function test_push_to_deploy_overview_surfaces_last_rejected_intake_reason_and_utc_time(): void {
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$store   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;

				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);

		// Absent when no rejection has been recorded for this provider.
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );

		// Recording a rejection for another provider does not bleed onto GitHub.
		$store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:00Z' );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );

		// Sequential rejections across throttle windows render distinct titles, guidance, reason codes, and UTC <time>.
		$rejections = array(
			array( 'signature_missing', '2026-09-03T10:00:00.654321Z', 'Signature header missing', '2026-09-03T10:00:00Z', '2026-09-03 10:00:00 UTC', array( 'stripping the header' ) ),
			array( 'signature_mismatch', '2026-09-03T10:02:00Z', 'Signing secret mismatch', '2026-09-03T10:02:00Z', '2026-09-03 10:02:00 UTC', array() ),
			array( 'request_too_large', '2026-09-03T10:03:00Z', 'Webhook payload too large', '2026-09-03T10:03:00Z', '2026-09-03 10:03:00 UTC', array( '512 KiB', 'Reinstall' ) ),
		);
		foreach ( $rejections as $rejection ) {
			$store->record_rejected( 'gh', $rejection[0], $rejection[1] );
			$html = $this->render_provider_view( array(), $store );
			self::assertStringContainsString( 'data-ran-booster-webhook-last-rejected="' . $rejection[0] . '"', $html );
			self::assertStringContainsString( 'Last rejected webhook intake: ' . $rejection[2], $html );
			foreach ( $rejection[5] as $detail ) {
				self::assertStringContainsString( $detail, $html );
			}
			self::assertStringContainsString( '<code>' . $rejection[0] . '</code>', $html );
			self::assertStringContainsString( '<time datetime="' . $rejection[3] . '">' . $rejection[4] . '</time>', $html );
		}

		// A subsequent verified delivery clears the rejection warning on Push-to-Deploy.
		$store->record_verified( 'gh', '4001', '2026-09-03T10:04:00Z', 'owner_hook' );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );

		// Belt-and-suspenders: a stale stored rejection older than or equal to last_verified_at is suppressed at read time.
		$storage['value']['@rejected:gh'] = array(
			'schema_version' => WebhookStateStore::SCHEMA_VERSION,
			'reason'         => 'signature_mismatch',
			'rejected_at'    => '2026-09-03T10:04:00Z',
		);
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );
	}

	private function inventory_presenter(
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): ProviderRepositoryInventoryPresenter {
		return new ProviderRepositoryInventoryPresenter( new ProviderRegistry(), $this->createStub( SecretsFile::class ), $plugins, $themes );
	}

	private function parse_xpath( string $html ): DOMXPath {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $dom );
	}

	private function xpath_raw( DOMXPath $xpath, string $expr ): string {
		return (string) $xpath->evaluate( 'string(' . $expr . ')' );
	}

	private function xpath_text( DOMXPath $xpath, string $expr ): string {
		return trim( $this->xpath_raw( $xpath, $expr ) );
	}

	private function assert_xpath_text( DOMXPath $xpath, string $expected, string $expr, string $message = '' ): void {
		self::assertSame( $expected, $this->xpath_text( $xpath, $expr ), $message );
	}

	private function assert_xpath_count( DOMXPath $xpath, float $expected, string $expr, string $message = '' ): void {
		self::assertSame( $expected, $xpath->evaluate( 'count(' . $expr . ')' ), $message );
	}

	/** @return array<string, mixed> */
	private static function plugin_package_summary(
		string $identifier,
		string $display_name,
		string $settings_url,
		string $deployment_policy
	): array {
		return array(
			'type'              => 'plugin',
			'identifier'        => $identifier,
			'display_name'      => $display_name,
			'settings_url'      => $settings_url,
			'source'            => 'branch',
			'source_revision'   => 1,
			'branch'            => 'main',
			'subdirectory'      => '',
			'deployment_policy' => $deployment_policy,
		);
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @return array<string, mixed>
	 */
	private static function credential_profile(
		string $id,
		string $label,
		int $usage_total,
		array $packages,
		string $stage = 'future',
		string $badge_label = 'Expires 2027-06-01',
		string $badge_tone = 'neutral'
	): array {
		return array(
			'id'            => $id,
			'label'         => $label,
			'kind'          => 'token',
			'configured'    => true,
			'source'        => 'file',
			'editable'      => true,
			'expiry_status' => array(
				'stage'       => $stage,
				'badge_label' => $badge_label,
				'badge_tone'  => $badge_tone,
			),
			'usage'         => array(
				'available' => true,
				'total'     => $usage_total,
				'packages'  => $packages,
			),
		);
	}

	/**
	 * @param array<string, mixed>|null $usage
	 * @return array<string, mixed>
	 */
	private static function webhook_profile(
		string $id,
		string $label,
		string $scope,
		string $target,
		?array $usage = null,
		?string $authority_id = null,
		?bool $retired = null
	): array {
		$profile = array(
			'id'         => $id,
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'configured' => true,
			'source'     => 'file',
			'editable'   => true,
		);
		if ( null !== $authority_id ) {
			$profile['authority_id'] = $authority_id;
		}
		if ( null !== $retired ) {
			$profile['retired'] = $retired;
		}
		if ( null !== $usage ) {
			$profile['usage'] = $usage;
		}

		return $profile;
	}

	/** @return array<string, mixed> */
	private static function repo_secret_profile(): array {
		return self::webhook_profile( 'wh_0123456789abcdef01234567', 'Repo secret', 'repository', 'owner/repo', usage: self::webhook_usage( 1 ), retired: false );
	}

	/**
	 * @param list<string> $targets
	 * @return array<string, mixed>
	 */
	private static function webhook_usage( int $total, array $targets = array() ): array {
		return array(
			'available'    => true,
			'total'        => $total,
			'repositories' => array_map( static fn ( string $target ): array => array( 'target' => $target ), $targets ),
		);
	}

	/**
	 * @param list<string>               $reason_codes
	 * @param list<array<string, mixed>> $repositories
	 * @return array<string, mixed>
	 */
	private static function webhook_readiness(
		string $status,
		string $callback_url,
		array $reason_codes = array(),
		array $repositories = array()
	): array {
		return array(
			'site'         => array(
				'status'       => $status,
				'reason_codes' => $reason_codes,
				'callback_url' => $callback_url,
			),
			'repositories' => $repositories,
		);
	}

	/** @return array<string, mixed> */
	private static function readiness_repo(
		string $repository,
		string $repository_id,
		string $local_secret_coverage,
		string $provider_code = 'gh',
		?bool $verified = null,
		?string $last_verified_at = null
	): array {
		$repo = array(
			'provider_code'         => $provider_code,
			'repository'            => $repository,
			'repository_id'         => $repository_id,
			'local_secret_coverage' => $local_secret_coverage,
		);
		if ( null !== $verified ) {
			$repo['last_verified_at'] = $last_verified_at;
			$repo['verified']         = $verified;
		}

		return $repo;
	}

	/**
	 * @param list<string>               $owners
	 * @param list<array<string, mixed>> $repositories
	 * @return array<string, mixed>
	 */
	private static function provider_repositories( array $owners, array $repositories ): array {
		return array(
			'available'    => true,
			'owners'       => $owners,
			'repositories' => $repositories,
		);
	}

	/**
	 * @param list<string>         $package_references
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function repository_entry(
		string $target,
		string $repository_id,
		string $source,
		array $package_references,
		int $automatic,
		int $manual,
		array $extra = array()
	): array {
		return array_merge(
			array(
				'target'              => $target,
				'repository_id'       => $repository_id,
				'source'              => $source,
				'package_references'  => $package_references,
				'deployment_policies' => array(
					'automatic' => $automatic,
					'manual'    => $manual,
					'disabled'  => 0,
				),
				'automatic_count'     => $automatic,
			),
			$extra
		);
	}

	/** @return array<string, mixed> */
	private function manual_owner_scope_provider(): array {
		$provider                                      = $this->provider();
		$provider['capabilities']['webhook_lifecycle'] = false;
		$provider['webhook_scopes'][]                  = array(
			'code'               => 'owner',
			'label'              => 'Owner',
			'requires_target'    => true,
			'target_label'       => 'Owner',
			'target_placeholder' => 'owner',
			'description'        => '',
		);

		return $provider;
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider_view( array $overrides, ?WebhookStateStore $webhook_state = null ): string {
		$default_list_state = array(
			'search'   => '',
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'orderby'  => 'name',
			'order'    => 'asc',
			'paged'    => 1,
			'per_page' => 20,
		);
		if ( isset( $overrides['provider_list_state'] ) && is_array( $overrides['provider_list_state'] ) ) {
			$overrides['provider_list_state'] = array_merge( $default_list_state, $overrides['provider_list_state'] );
		}

		$data = array_merge(
			array(
				'provider'                     => $this->provider(),
				'credential_profiles'          => array(),
				'webhook_profiles'             => array(),
				'managed_webhook_repositories' => self::provider_repositories( array(), array() ),
				'provider_repositories'        => self::provider_repositories( array(), array() ),
				'public_lookup_profile'        => null,
				'secrets_storage_unavailable'  => false,
				'webhook_assistance_readiness' => null,
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'provider_list_state'          => $default_list_state,
			),
			$overrides
		);

		$data      = array_merge( $data, ( new ProviderRepositoryRowsNormalizer() )->project_page( $data ) );
		$projected = array_merge(
			$data,
			( new ProviderProfileListPresenter( null, $webhook_state ) )->project( $data ),
			array(
				'webhook_management'                 => $overrides['webhook_management'] ?? null,
				'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
				'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
				'repository_detail_renderer'         => new RepositoryDetailRenderer(),
				'repository_table_renderer'          => new RepositoryTableRenderer(),
			)
		);

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed view projection to its production template.
		extract( $projected );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';

		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function provider(): array {
		return array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'owner_label'      => 'Owner',
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'short_label'        => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
					'description'        => '',
				),
			),
			'webhook_setup'    => null,
			'capabilities'     => array(
				'browse'            => true,
				'archive'           => true,
				'webhooks'          => true,
				'webhook_lifecycle' => true,
				'package'           => true,
				'credentials'       => true,
			),
		);
	}
}
