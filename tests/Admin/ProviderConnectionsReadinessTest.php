<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookStateStore;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ProviderConnectionsReadinessTest extends TestCase {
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
		$make_summary = static fn ( int $n, string $type = 'plugin' ): array => array(
			'type'              => $type,
			'identifier'        => 'pkg-' . $n . ( 'plugin' === $type ? '/pkg.php' : '' ),
			'display_name'      => 'Package ' . $n,
			'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's&package=pkg-' . $n,
			'source'            => 'branch',
			'source_revision'   => 1,
			'branch'            => 'main',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);

		$renderer = new RepositoryTableRenderer();

		// 1 package: rendered as link.
		ob_start();
		$renderer->render(
			'heading',
			array(
				array(
					'key'                => 'repo-1',
					'repository'         => 'owner/one',
					'detail_url'         => 'https://example.test/repo-1',
					'package_references' => array( 'pkg-1/pkg.php' ),
					'package_summaries'  => array( $make_summary( 1 ) ),
				),
			)
		);
		$one_html = (string) ob_get_clean();
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=pkg-1">Package 1</a>', $one_html );
		self::assertStringNotContainsString( 'more package', $one_html );

		// 5 packages: bounded to first 3 + "2 more packages" linking to repository detail.
		ob_start();
		$renderer->render(
			'heading',
			array(
				array(
					'key'                => 'repo-5',
					'repository'         => 'owner/five',
					'detail_url'         => 'https://example.test/repo-5',
					'package_references' => array( 'pkg-1/pkg.php', 'pkg-2/pkg.php', 'pkg-3/pkg.php', 'pkg-4/pkg.php', 'pkg-5/pkg.php' ),
					'package_summaries'  => array(
						$make_summary( 1 ),
						$make_summary( 2 ),
						$make_summary( 3 ),
						$make_summary( 4 ),
						$make_summary( 5 ),
					),
				),
			)
		);
		$five_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Package 1', $five_html );
		self::assertStringContainsString( 'Package 3', $five_html );
		self::assertStringNotContainsString( 'Package 4', $five_html );
		self::assertStringContainsString( '<a href="https://example.test/repo-5">2 more packages</a>', $five_html );

		// Without update_plugins capability: presenter omits settings_url and renderer prints plain text.
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$inventory = new \RAN\Admin\ProviderRepositoryInventoryPresenter(
			new \RAN\RepositoryProvider\ProviderRegistry(),
			$this->createStub( \RAN\Secrets\SecretsFile::class )
		);
		$package   = $this->createStub( \RAN\Package::class );
		$package->method( 'get_identifier' )->willReturn( 'pkg-1/pkg.php' );
		$package->method( 'get_display_name' )->willReturn( 'Package 1' );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_subdirectory' )->willReturn( '' );
		$package->method( 'get_deployment_policy' )->willReturn( \RAN\Deployment\DeploymentPolicy::MANUAL );
		$denied_summary = $inventory->package_summary( $package, \RAN\PackageSource::BRANCH, 'plugin' );
		self::assertSame( '', $denied_summary['settings_url'] );

		ob_start();
		$renderer->render(
			'heading',
			array(
				array(
					'key'                => 'repo-1',
					'repository'         => 'owner/one',
					'detail_url'         => 'https://example.test/repo-1',
					'package_references' => array( 'pkg-1/pkg.php' ),
					'package_summaries'  => array( $denied_summary ),
				),
			)
		);
		$unlinked_html = (string) ob_get_clean();
		self::assertStringContainsString( '<li>Package 1</li>', $unlinked_html );
		self::assertStringNotContainsString( 'page=ran-booster-plugins', $unlinked_html );
	}

	public function test_automatic_rows_on_unready_site_show_automatic_unavailable_and_drop_red_disabled_status(): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$base_data  = array(
			'provider'                     => $this->provider(),
			'webhook_assistance_readiness' => array(
				'site'         => array(
					'status'       => 'blocked',
					'reason_codes' => array( 'callback_requires_public_https' ),
					'callback_url' => 'http://site.local/wp-json/ran-booster/v1/webhooks/gh',
				),
				'repositories' => array(),
			),
			'provider_repositories'        => array(
				'available'    => true,
				'owners'       => array( 'owner' ),
				'repositories' => array(
					array(
						'target'                        => 'owner/auto-only',
						'repository_id'                 => '101',
						'source'                        => 'branch',
						'package_references'            => array( 'auto/auto.php' ),
						'deployment_policies'           => array(
							'automatic' => 1,
							'manual'    => 0,
							'disabled'  => 0,
						),
						'automatic_count'               => 1,
						'has_automatic_branch_consumer' => true,
					),
					array(
						'target'                        => 'owner/mixed',
						'repository_id'                 => '102',
						'source'                        => 'branch',
						'package_references'            => array( 'auto/auto.php', 'manual/manual.php' ),
						'deployment_policies'           => array(
							'automatic' => 1,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'automatic_count'               => 1,
						'has_automatic_branch_consumer' => true,
					),
					array(
						'target'              => 'owner/manual-only',
						'repository_id'       => '103',
						'source'              => 'branch',
						'package_references'  => array( 'manual/manual.php' ),
						'deployment_policies' => array(
							'automatic' => 0,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'automatic_count'     => 0,
					),
					array(
						'target'              => 'owner/release-only',
						'repository_id'       => '104',
						'source'              => 'release_asset',
						'package_references'  => array( 'rel/rel.php' ),
						'deployment_policies' => array(
							'automatic' => 1,
							'manual'    => 0,
							'disabled'  => 0,
						),
						'automatic_count'     => 1,
					),
				),
			),
		);

		$projected = $normalizer->project_page( $base_data );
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
		$make_pkg = static fn ( int $n, ?string $display_name = null, bool $installed = true ): array => array(
			'type'         => 'plugin',
			'identifier'   => 'pkg-' . $n . '/pkg.php',
			'display_name' => $display_name ?? 'Package ' . $n,
			'installed'    => $installed,
			'edit_url'     => $installed ? 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=pkg-' . $n . '%2Fpkg.php' : null,
		);

		$html = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array(
					array(
						'id'            => 'cred_zero',
						'label'         => 'Zero',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
					array(
						'id'            => 'cred_one',
						'label'         => 'One',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $make_pkg( 1, 'RAN Duplicate Detector' ) ),
						),
					),
					array(
						'id'            => 'cred_five',
						'label'         => 'Five',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 5,
							'packages'  => array(
								$make_pkg( 1, 'Alpha Plugin' ),
								$make_pkg( 2, 'Beta Plugin' ),
								$make_pkg( 3, 'Gamma Plugin' ),
								$make_pkg( 4, 'Delta Plugin' ),
								$make_pkg( 5, '', false ),
							),
						),
					),
					array(
						'id'            => 'cred_capped',
						'label'         => 'Capped',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 22,
							'packages'  => array( $make_pkg( 1, 'First Listed' ), $make_pkg( 2, 'Second Listed' ) ),
						),
					),
				),
			)
		);

		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $dom );

		// 0 entries: "Not used" neutral pill with no disclosure (parity with Webhook secrets).
		self::assertSame(
			'Not used',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Zero"]/td[@data-label="Used by"]/*[@data-ran-booster-badge][@data-ran-booster-badge-intent="none"])' ) )
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[td/strong="Zero"]/td[@data-label="Used by"]//details)' ) );

		// 1 entry: inline plain link with display name only, no count prefix, no disclosure, no "Plugin:" prefix.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[td/strong="One"]/td[@data-label="Used by"]//details)' ) );
		self::assertSame(
			'RAN Duplicate Detector',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="One"]/td[@data-label="Used by"]/a)' ) )
		);
		self::assertStringNotContainsString( '1 package', trim( (string) $xpath->evaluate( 'string(//tr[td/strong="One"]/td[@data-label="Used by"])' ) ) );
		self::assertStringNotContainsString( 'Plugin:', trim( (string) $xpath->evaluate( 'string(//tr[td/strong="One"]/td[@data-label="Used by"])' ) ) );

		// 2+ entries: native in-cell <details> with localized count, display names, uninstalled identifier fallback, and no legacy "Show all N" overflow row.
		self::assertSame(
			'5 packages',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Five"]/td[@data-label="Used by"]/details[@class="ran-booster-usage-disclosure"]/summary)' ) )
		);
		self::assertSame(
			'Alpha Plugin',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Five"]/td[@data-label="Used by"]//ul[@class="ran-booster-usage-disclosure__list"]/li[1]/a)' ) )
		);
		self::assertSame(
			'pkg-5/pkg.php (not installed)',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Five"]/td[@data-label="Used by"]//ul[@class="ran-booster-usage-disclosure__list"]/li[5]/span)' ) )
		);
		self::assertStringNotContainsString( 'Show all 5', $html );
		self::assertStringNotContainsString( 'ran-booster-credential-usage-all-', $html );
		self::assertStringNotContainsString( 'Packages using Five (5)', $html );

		// Capped list preserves "N more packages" note inside the in-cell list.
		self::assertSame(
			'22 packages',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Capped"]/td[@data-label="Used by"]/details[@class="ran-booster-usage-disclosure"]/summary)' ) )
		);
		self::assertSame(
			'20 more packages',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Capped"]/td[@data-label="Used by"]//li[@class="ran-booster-usage-disclosure__omitted"])' ) )
		);

		// Without update_plugins capability, presenter omits edit_url and Used by renders plain text without "(not installed)" or "Plugin:".
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$inventory  = new \RAN\Admin\ProviderRepositoryInventoryPresenter(
			new \RAN\RepositoryProvider\ProviderRegistry(),
			$this->createStub( \RAN\Secrets\SecretsFile::class )
		);
		$denied_pkg = $inventory->package_usage_link(
			array(
				'type'       => 'plugin',
				'identifier' => 'pkg-1/pkg.php',
				'installed'  => true,
			),
			array(
				"plugin\0pkg-1/pkg.php" => 'RAN Duplicate Detector',
			)
		);
		self::assertArrayHasKey( 'edit_url', $denied_pkg );
		self::assertNull( $denied_pkg['edit_url'] );
		self::assertSame( 'RAN Duplicate Detector', $denied_pkg['display_name'] );

		$no_cap_html = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array(
					array(
						'id'            => 'cred_one',
						'label'         => 'One',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $denied_pkg ),
						),
					),
				),
			)
		);
		$no_cap_dom  = new \DOMDocument();
		$prev_err    = libxml_use_internal_errors( true );
		$no_cap_dom->loadHTML( '<?xml encoding="utf-8" ?>' . $no_cap_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev_err );
		$no_cap_xpath = new \DOMXPath( $no_cap_dom );
		$no_cap_cell  = trim( (string) $no_cap_xpath->evaluate( 'string(//tr[td/strong="One"]/td[@data-label="Used by"])' ) );

		self::assertSame( 'RAN Duplicate Detector', $no_cap_cell );
		self::assertStringContainsString( '<span>RAN Duplicate Detector</span>', $no_cap_html );
		self::assertStringNotContainsString( '(not installed)', $no_cap_cell );
		self::assertStringNotContainsString( 'Plugin:', $no_cap_cell );
		self::assertStringNotContainsString( 'page=ran-booster-plugins&amp;package=pkg-1', $no_cap_html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_package_usage_link_resolves_display_names_fallbacks_and_network_aware_urls(): void {
		$plugin = $this->createStub( Package::class );
		$plugin->method( 'get_provider_code' )->willReturn( 'gh' );
		$plugin->method( 'get_identifier' )->willReturn( 'dup/duplicate.php' );
		$plugin->method( 'get_display_name' )->willReturn( 'RAN Duplicate Detector' );
		$plugin->method( 'get_source' )->willReturn( PackageSource::BRANCH );

		$theme = $this->createStub( Package::class );
		$theme->method( 'get_provider_code' )->willReturn( 'gh' );
		$theme->method( 'get_identifier' )->willReturn( 'ran-theme' );
		$theme->method( 'get_display_name' )->willReturn( 'RAN Starter Theme' );
		$theme->method( 'get_source' )->willReturn( PackageSource::BRANCH );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'dup/duplicate.php' => $plugin ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'ran-theme' => $theme ) );

		$inventory = new \RAN\Admin\ProviderRepositoryInventoryPresenter(
			new \RAN\RepositoryProvider\ProviderRegistry(),
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			$plugins,
			$themes
		);

		$names = $inventory->package_display_names( 'gh' );

		$single_site = $inventory->package_usage_link(
			array(
				'type'       => 'plugin',
				'identifier' => 'dup/duplicate.php',
				'installed'  => true,
			),
			$names
		);
		self::assertSame( 'RAN Duplicate Detector', $single_site['display_name'] );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=dup%2Fduplicate.php',
			$single_site['edit_url']
		);

		$uninstalled = $inventory->package_usage_link(
			array(
				'type'       => 'theme',
				'identifier' => 'missing-theme',
				'installed'  => false,
			),
			$names
		);
		self::assertSame( 'missing-theme', $uninstalled['display_name'] );
		self::assertNull( $uninstalled['edit_url'] );

		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$multisite                                     = $inventory->package_usage_link(
			array(
				'type'       => 'theme',
				'identifier' => 'ran-theme',
				'installed'  => true,
			),
			$names
		);
		self::assertSame( 'RAN Starter Theme', $multisite['display_name'] );
		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&package=ran-theme',
			$multisite['edit_url']
		);
	}

	public function test_webhook_secrets_table_used_by_covers_zero_single_multiple_and_releases_only(): void {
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

		$html = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => array(
					array(
						'id'         => 'wh_zero',
						'label'      => 'Zero secret',
						'scope'      => 'repository',
						'target'     => 'acme/unused',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'usage'      => array(
							'available'    => true,
							'total'        => 0,
							'repositories' => array(),
						),
					),
					array(
						'id'           => 'wh_one',
						'label'        => 'Single secret',
						'scope'        => 'repository',
						'target'       => 'acme/solo-repo',
						'authority_id' => '101',
						'configured'   => true,
						'source'       => 'file',
						'editable'     => true,
						'usage'        => array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array( array( 'target' => 'acme/solo-repo' ) ),
						),
					),
					array(
						'id'         => 'wh_many',
						'label'      => 'Multi secret',
						'scope'      => 'owner',
						'target'     => 'acme',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'usage'      => array(
							'available'    => true,
							'total'        => 3,
							'repositories' => array(
								array( 'target' => 'acme/solo-repo' ),
								array( 'target' => 'acme/second-repo' ),
							),
						),
					),
					array(
						'id'         => 'wh_releases',
						'label'      => 'Releases secret',
						'scope'      => 'repository',
						'target'     => 'other/releases-only',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'usage'      => array(
							'available'    => true,
							'total'        => 2,
							'repositories' => array( array( 'target' => 'other/releases-only' ) ),
						),
					),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
						'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(
						array(
							'provider_code'         => 'gh',
							'repository'            => 'acme/solo-repo',
							'repository_id'         => '101',
							'local_secret_coverage' => 'shared',
						),
						array(
							'provider_code'         => 'gh',
							'repository'            => 'acme/second-repo',
							'repository_id'         => '102',
							'local_secret_coverage' => 'shared',
						),
					),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array( 'acme' ),
					'repositories' => array(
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
					),
				),
			)
		);

		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $dom );

		// 0 entries: "Not used" neutral pill.
		self::assertSame(
			'Not used',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Zero secret"]/td[@data-label="Used by"]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"])' ) )
		);

		// 1 Branch repository: inline plain link to #ran-booster-repository-webhook-heading, nowrap segments with <wbr> after /, no disclosure, no redundant package count.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[td/strong="Single secret"]/td[@data-label="Used by"]//details)' ) );
		self::assertSame(
			'acme/solo-repo',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Single secret"]/td[@data-label="Used by"]/a[@class="ran-booster-usage-list__locator"])' ) )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
			(string) $xpath->evaluate( 'string(//tr[td/strong="Single secret"]/td[@data-label="Used by"]/a/@href)' )
		);
		self::assertStringNotContainsString( '1 package', trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Single secret"]/td[@data-label="Used by"])' ) ) );
		self::assertStringContainsString(
			'<span class="ran-booster-usage-list__locator-part">acme/</span><wbr><span class="ran-booster-usage-list__locator-part">solo-repo</span>',
			$html
		);

		// 2+ Branch repositories: borderless <details> with "2 repositories", plain <ul> linking to #ran-booster-repository-webhook-heading, no redundant package count.
		self::assertSame(
			'2 repositories',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Multi secret"]/td[@data-label="Used by"]/details[contains(@class,"ran-booster-usage-disclosure")]/summary)' ) )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=102#ran-booster-repository-webhook-heading',
			(string) $xpath->evaluate( 'string(//tr[td/strong="Multi secret"]/td[@data-label="Used by"]//ul[@class="ran-booster-usage-disclosure__list"]/li[2]/a/@href)' )
		);
		self::assertStringNotContainsString( '3 packages', trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Multi secret"]/td[@data-label="Used by"])' ) ) );

		// Releases-only (0 Branch repositories): marked "Not used" per #1508 using WebhookReadiness::covered_repositories().
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[td/strong="Releases secret"]/td[@data-label="Used by"]//details)' ) );
		self::assertSame(
			'Not used',
			trim( (string) $xpath->evaluate( 'string(//tr[td/strong="Releases secret"]/td[@data-label="Used by"]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"])' ) )
		);
		self::assertSame(
			'Not used',
			trim( (string) $xpath->evaluate( 'string(//select[@id="ran-booster-secret-status-filter"]/option[@value="not_used"])' ) )
		);
	}

	public function test_webhook_secrets_not_used_status_filter_uses_branch_coverage_and_preserves_unavailable_usage(): void {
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
		$profiles                                      = array(
			array(
				'id'         => 'wh_zero',
				'label'      => 'Zero secret',
				'scope'      => 'repository',
				'target'     => 'acme/unused',
				'configured' => true,
				'source'     => 'file',
				'editable'   => true,
				'usage'      => array(
					'available'    => true,
					'total'        => 0,
					'repositories' => array(),
				),
			),
			array(
				'id'           => 'wh_one',
				'label'        => 'Single secret',
				'scope'        => 'repository',
				'target'       => 'acme/solo-repo',
				'authority_id' => '101',
				'configured'   => true,
				'source'       => 'file',
				'editable'     => true,
				'usage'        => array(
					'available'    => true,
					'total'        => 1,
					'repositories' => array( array( 'target' => 'acme/solo-repo' ) ),
				),
			),
			array(
				'id'         => 'wh_releases',
				'label'      => 'Releases secret',
				'scope'      => 'repository',
				'target'     => 'other/releases-only',
				'configured' => true,
				'source'     => 'file',
				'editable'   => true,
				'usage'      => array(
					'available'    => true,
					'total'        => 2,
					'repositories' => array( array( 'target' => 'other/releases-only' ) ),
				),
			),
		);
		$readiness                                     = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(
				array(
					'provider_code'         => 'gh',
					'repository'            => 'acme/solo-repo',
					'repository_id'         => '101',
					'local_secret_coverage' => 'repository',
				),
			),
		);
		$base_state                                    = array(
			'search'   => '',
			'kind'     => '',
			'scope'    => '',
			'status'   => 'not_used',
			'orderby'  => 'name',
			'order'    => 'asc',
			'paged'    => 1,
			'per_page' => 20,
		);

		$filtered_html = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => $profiles,
				'webhook_assistance_readiness' => $readiness,
				'provider_list_state'          => $base_state,
			)
		);
		$filtered_dom  = new \DOMDocument();
		$previous      = libxml_use_internal_errors( true );
		$filtered_dom->loadHTML( '<?xml encoding="utf-8" ?>' . $filtered_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$filtered_xpath = new \DOMXPath( $filtered_dom );

		self::assertSame( 1.0, $filtered_xpath->evaluate( 'count(//select[@id="ran-booster-secret-status-filter"]/option[@value="not_used" and @selected])' ) );
		self::assertSame( 1.0, $filtered_xpath->evaluate( 'count(//tr[td/strong="Zero secret"])' ) );
		self::assertSame( 1.0, $filtered_xpath->evaluate( 'count(//tr[td/strong="Releases secret"])' ) );
		self::assertSame( 0.0, $filtered_xpath->evaluate( 'count(//tr[td/strong="Single secret"])' ) );
		self::assertStringContainsString( 'status=not_used', $filtered_html );

		// Ready locally still includes configured secrets regardless of Branch coverage.
		$ready_html = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => $profiles,
				'webhook_assistance_readiness' => $readiness,
				'provider_list_state'          => array( 'status' => 'ready' ) + $base_state,
			)
		);
		self::assertStringContainsString( 'Zero secret', $ready_html );
		self::assertStringContainsString( 'Single secret', $ready_html );
		self::assertStringContainsString( 'Releases secret', $ready_html );

		// When managed package readiness is unavailable, secrets are never falsely marked Not used.
		$unavailable_profiles = array(
			array(
				'id'         => 'wh_unknown',
				'label'      => 'Unknown usage secret',
				'scope'      => 'repository',
				'target'     => 'acme/solo-repo',
				'configured' => true,
				'source'     => 'file',
				'editable'   => true,
				'usage'      => array(
					'available'    => false,
					'total'        => null,
					'repositories' => array(),
				),
			),
		);
		$unavailable_html     = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $provider,
				'webhook_profiles'             => $unavailable_profiles,
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'blocked',
						'reason_codes' => array( 'managed_packages_unavailable' ),
						'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(),
				),
				'provider_list_state'          => $base_state,
			)
		);
		self::assertStringNotContainsString( 'Unknown usage secret', $unavailable_html );
		self::assertStringContainsString( 'No webhook secrets match the current filters.', $unavailable_html );
	}

	public function test_repository_access_summary_replaces_ready_rollup_with_expiry_alerts_and_affected_packages(): void {
		$pkg = array(
			'type'       => 'plugin',
			'identifier' => 'affected/plugin.php',
			'installed'  => true,
			'edit_url'   => 'admin.php?page=ran-booster-plugins&package=affected%2Fplugin.php',
		);

		// Healthy credential: no "Ready" roll-up, shows "No expiry alerts".
		$healthy = $this->render_provider_view(
			array(
				'provider_view'       => 'overview',
				'credential_profiles' => array(
					array(
						'id'            => 'healthy',
						'label'         => 'Healthy token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $pkg ),
						),
					),
				),
			)
		);
		self::assertStringContainsString( 'No expiry alerts', $healthy );
		self::assertStringContainsString( 'No saved credentials are expired or expiring within 30 days.', $healthy );
		self::assertStringNotContainsString( '>Ready</span>', $healthy );

		// Expiring within 30 days: shows count and affected package link.
		$expiring = $this->render_provider_view(
			array(
				'provider_view'       => 'overview',
				'credential_profiles' => array(
					array(
						'id'            => 'soon',
						'label'         => 'Soon token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'warning',
							'badge_label' => 'Expires in 14 days',
							'badge_tone'  => 'warning',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $pkg ),
						),
					),
				),
			)
		);
		self::assertStringContainsString( '1 credential expiring within 30 days', $expiring );
		self::assertStringContainsString( 'Expiring soon', $expiring );
		self::assertStringContainsString( '1 managed package affected.', $expiring );
		self::assertStringContainsString( 'affected/plugin.php', $expiring );

		// Expired + expiring together.
		$both = $this->render_provider_view(
			array(
				'provider_view'       => 'overview',
				'credential_profiles' => array(
					array(
						'id'            => 'expired',
						'label'         => 'Old token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'expired',
							'badge_label' => 'Expired 2026-11-01',
							'badge_tone'  => 'error',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $pkg ),
						),
					),
					array(
						'id'            => 'soon',
						'label'         => 'Soon token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'urgent',
							'badge_label' => 'Expires in 3 days',
							'badge_tone'  => 'error',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
				),
			)
		);
		self::assertStringContainsString( '1 expired, 1 expiring within 30 days', $both );
		self::assertStringContainsString( '>Expired</span>', $both );
	}

	public function test_push_to_deploy_readiness_disclosure_rollup_order_badge_open_state_and_wording(): void {
		// 1. Blocked by webhook receiver first -> open, "Not ready", names receiver blocker without repeating the site reason.
		$receiver_blocked = WebhookReadiness::push_readiness_summary( true, false, false, 0, false, 2, 0 );
		self::assertSame( 'Webhook receiver is not ready', $receiver_blocked['summary'] );
		self::assertSame( 'Not ready', $receiver_blocked['badge'] );
		self::assertTrue( $receiver_blocked['open'] );

		// 2. Receiver passes, no webhook secret -> open, "Not ready", "No webhook secret yet".
		$no_secret = WebhookReadiness::push_readiness_summary( true, true, false, 0, false, 2, 0 );
		self::assertSame( 'No webhook secret yet', $no_secret['summary'] );
		self::assertSame( 'Not ready', $no_secret['badge'] );
		self::assertTrue( $no_secret['open'] );

		// 3. Receiver & secret pass, 1 of 4 Branch repositories verified -> open, "Not ready".
		$partial = WebhookReadiness::push_readiness_summary( true, true, false, 1, false, 4, 1 );
		self::assertSame( '1 of 4 Branch repositories verified', $partial['summary'] );
		self::assertSame( 'Not ready', $partial['badge'] );
		self::assertTrue( $partial['open'] );

		// 4. All counted rows pass -> closed, badge reads "Set up" (NOT "Ready").
		$all_pass = WebhookReadiness::push_readiness_summary( true, true, false, 1, false, 2, 2 );
		self::assertSame( '2 of 2 Branch repositories verified', $all_pass['summary'] );
		self::assertSame( 'Set up', $all_pass['badge'] );
		self::assertSame( 'stable', $all_pass['badge_intent'] );
		self::assertFalse( $all_pass['open'] );

		// 5. Ready receiver, no secret, 0 Branch repositories -> still "Not ready" & open (secrets check precedes empty-branch state).
		$no_secret_no_branch = WebhookReadiness::push_readiness_summary( true, true, false, 0, false, 0, 0 );
		self::assertSame( 'not_ready', $no_secret_no_branch['state'] );
		self::assertSame( 'No webhook secret yet', $no_secret_no_branch['summary'] );
		self::assertSame( 'Not ready', $no_secret_no_branch['badge'] );
		self::assertSame( 'medium', $no_secret_no_branch['badge_intent'] );
		self::assertTrue( $no_secret_no_branch['open'] );
		self::assertSame( 'No Branch repositories', $no_secret_no_branch['verified_label'] );

		// 6. Unready receiver, 0 secrets, 0 Branch repositories -> "Not ready" & open, receiver blocker first.
		$receiver_blocked_no_branch = WebhookReadiness::push_readiness_summary( true, false, false, 0, false, 0, 0 );
		self::assertSame( 'not_ready', $receiver_blocked_no_branch['state'] );
		self::assertSame( 'Webhook receiver is not ready', $receiver_blocked_no_branch['summary'] );
		self::assertSame( 'Not ready', $receiver_blocked_no_branch['badge'] );
		self::assertSame( 'medium', $receiver_blocked_no_branch['badge_intent'] );
		self::assertTrue( $receiver_blocked_no_branch['open'] );
		self::assertSame( 'No Branch repositories', $receiver_blocked_no_branch['verified_label'] );

		// 7. Over-limit secrets, ready receiver, 0 Branch repositories -> "Not ready" & open.
		$over_limit_no_branch = WebhookReadiness::push_readiness_summary( true, true, false, 51, true, 0, 0 );
		self::assertSame( 'not_ready', $over_limit_no_branch['state'] );
		self::assertSame( 'Webhook secrets exceed the limit', $over_limit_no_branch['summary'] );
		self::assertSame( 'Not ready', $over_limit_no_branch['badge'] );
		self::assertTrue( $over_limit_no_branch['open'] );
		self::assertSame( 'No Branch repositories', $over_limit_no_branch['verified_label'] );

		// 8. Ready receiver + ready secret, 0 Branch repositories -> neutral, closed.
		$no_branch = WebhookReadiness::push_readiness_summary( true, true, false, 1, false, 0, 0 );
		self::assertSame( 'neutral', $no_branch['state'] );
		self::assertSame( 'No Branch repositories yet', $no_branch['summary'] );
		self::assertSame( 'No Branch repositories', $no_branch['badge'] );
		self::assertSame( 'none', $no_branch['badge_intent'] );
		self::assertFalse( $no_branch['open'] );
		self::assertSame( 'No Branch repositories', $no_branch['verified_label'] );

		// Render the Status panel with passing receiver and 1 verified Manual Branch repo (no Automatic packages):
		// Packages set to Automatic is informational only -> still "Set up" and closed!
		$html = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_profiles'             => array(
					array(
						'id'         => 'wh_0123456789abcdef01234567',
						'label'      => 'Repo secret',
						'scope'      => 'repository',
						'target'     => 'owner/repo',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'retired'    => false,
						'usage'      => array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array(),
						),
					),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(
						array(
							'provider_code'         => 'gh',
							'repository_id'         => '101',
							'repository'            => 'owner/repo',
							'local_secret_coverage' => 'repository',
							'last_verified_at'      => '2026-12-04T12:00:00Z',
							'verified'              => true,
						),
					),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array( 'owner' ),
					'repositories' => array(
						array(
							'target'              => 'owner/repo',
							'repository_id'       => '101',
							'source'              => 'branch',
							'package_references'  => array( 'manual/manual.php' ),
							'deployment_policies' => array(
								'automatic' => 0,
								'manual'    => 1,
								'disabled'  => 0,
							),
							'automatic_count'     => 0,
						),
					),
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
			throw new \RuntimeException( 'Extension exploded.' );
		};
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][]         = $throw_extension;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_provider_repository_rows'][] = $throw_extension;
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$data       = array(
			'provider'              => $this->provider(),
			'provider_repositories' => array(
				'available'    => true,
				'owners'       => array( 'owner' ),
				'repositories' => array(
					array(
						'target'              => 'owner/repo',
						'repository_id'       => '101',
						'source'              => 'branch',
						'package_references'  => array( 'pkg/pkg.php' ),
						'deployment_policies' => array(
							'automatic' => 0,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'automatic_count'     => 0,
					),
				),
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
				'provider_view'         => 'overview',
				'provider_task'         => 'repositories',
				'provider_repositories' => $data['provider_repositories'],
			)
		);
		self::assertStringContainsString( 'data-ran-booster-repository-enrichment-warning="provider_repository_row_enrichment"', $html );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-repository-list' ), (int) strpos( $html, 'data-ran-booster-repository-enrichment-warning' ) );

		// Push-to-Deploy enrichment pass fallback reports exact approved sentence and Troubleshooting -> Logging link.
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$throwing_state                                    = new \RAN\Webhook\WebhookStateStore(
			static fn (): bool => true,
			static function (): array {
				throw new \RuntimeException( 'Webhook state read failed.' );
			}
		);
		$readiness               = new WebhookReadiness(
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			$this->createStub( \RAN\Storage\Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			$throwing_state
		);
		$broken_webhook_controls = new \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls(
			$readiness,
			$throwing_state,
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			$this->createStub( \RAN\Admin\Interaction\AdminInteractionFacade::class ),
			new \RAN\RepositoryProvider\ProviderRegistry(),
			dirname( __DIR__, 2 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new \RAN\Admin\ManagedPackageWebhookAuthorityResolver(
				$this->createStub( \RAN\Storage\PluginRepository::class ),
				$this->createStub( \RAN\Storage\ThemeRepository::class )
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
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_profiles'             => array(
					array(
						'id'         => 'wh_0123456789abcdef01234567',
						'label'      => 'Repo secret',
						'scope'      => 'repository',
						'target'     => 'owner/repo',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'retired'    => false,
						'usage'      => array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array(),
						),
					),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(
						array(
							'provider_code'         => 'gh',
							'repository_id'         => '101',
							'repository'            => 'owner/repo',
							'local_secret_coverage' => 'repository',
							'last_verified_at'      => '2026-12-04T12:00:00Z',
							'verified'              => true,
						),
					),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array( 'owner' ),
					'repositories' => array(
						array(
							'target'              => 'owner/repo',
							'repository_id'       => '101',
							'source'              => 'branch',
							'package_references'  => array( 'auto/plugin.php' ),
							'package_summaries'   => array(
								array(
									'type'              => 'plugin',
									'identifier'        => 'auto/plugin.php',
									'display_name'      => 'Auto Deploy Plugin',
									'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto%2Fplugin.php',
									'source'            => 'branch',
									'source_revision'   => 1,
									'branch'            => 'main',
									'subdirectory'      => '',
									'deployment_policy' => 'automatic',
								),
							),
							'deployment_policies' => array(
								'automatic' => 1,
								'manual'    => 0,
								'disabled'  => 0,
							),
							'automatic_count'     => 1,
						),
					),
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

	public function test_push_to_deploy_tab_aligns_heading_copy_single_reason_required_label_and_icon_rows(): void {
		$providers = array(
			'gh' => array(
				'code'  => 'gh',
				'label' => 'GitHub',
			),
			'bb' => array(
				'code'  => 'bb',
				'label' => 'Bitbucket',
			),
		);

		foreach ( $providers as $provider_meta ) {
			$provider           = $this->provider();
			$provider['code']   = $provider_meta['code'];
			$provider['label']  = $provider_meta['label'];
			$supported_code     = $provider_meta['code'];
			$webhook_management = new class( $supported_code ) {
				public function __construct( private readonly string $code ) {
				}

				public function supports_provider( string $provider_code ): bool {
					return $this->code === $provider_code;
				}
			};

			$html = $this->render_provider_view(
				array(
					'provider'                     => $provider,
					'provider_view'                => 'overview',
					'provider_task'                => 'push-to-deploy',
					'webhook_management'           => $webhook_management,
					'webhook_profiles'             => array(
						array(
							'id'         => 'wh_0123456789abcdef01234567',
							'label'      => 'Repo secret',
							'scope'      => 'repository',
							'target'     => 'owner/repo',
							'configured' => true,
							'source'     => 'file',
							'editable'   => true,
							'retired'    => false,
							'usage'      => array(
								'available'    => true,
								'total'        => 1,
								'repositories' => array(),
							),
						),
					),
					'webhook_assistance_readiness' => array(
						'site'         => array(
							'status'       => 'blocked',
							'reason_codes' => array( 'callback_requires_public_https' ),
							'callback_url' => 'http://localhost/wp-json/ran-booster/v1/webhooks/' . $provider_meta['code'],
						),
						'repositories' => array(
							array(
								'provider_code'         => $provider_meta['code'],
								'repository_id'         => '101',
								'repository'            => 'owner/repo',
								'local_secret_coverage' => 'repository',
								'last_verified_at'      => null,
								'verified'              => false,
							),
						),
					),
					'provider_repositories'        => array(
						'available'    => true,
						'owners'       => array( 'owner' ),
						'repositories' => array(
							array(
								'target'              => 'owner/repo',
								'repository_id'       => '101',
								'source'              => 'branch',
								'package_references'  => array( 'auto/plugin.php' ),
								'package_summaries'   => array(
									array(
										'type'            => 'plugin',
										'identifier'      => 'auto/plugin.php',
										'display_name'    => 'Auto Deploy Plugin',
										'settings_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto%2Fplugin.php',
										'source'          => 'branch',
										'source_revision' => 1,
										'branch'          => 'main',
										'subdirectory'    => '',
										'deployment_policy' => 'automatic',
									),
								),
								'deployment_policies' => array(
									'automatic' => 1,
									'manual'    => 0,
									'disabled'  => 0,
								),
								'automatic_count'     => 1,
							),
						),
					),
				)
			);

			$dom      = new \DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			$xpath = new \DOMXPath( $dom );

			// 1. No repeated Push-to-Deploy heading; panel aria-labelledby points to the tab link.
			self::assertSame(
				'ran-booster-provider-task-tab-push-to-deploy',
				(string) $xpath->evaluate( 'string(//section[@id="ran-booster-provider-task-panel"]/@aria-labelledby)' ),
				$provider_meta['label']
			);
			self::assertSame(
				'Push-to-Deploy',
				trim( (string) $xpath->evaluate( 'string(//a[@id="ran-booster-provider-task-tab-push-to-deploy"])' ) ),
				$provider_meta['label']
			);
			self::assertSame( 0.0, $xpath->evaluate( 'count(//section[@id="ran-booster-provider-task-panel"]//h4[normalize-space(.)="Push-to-Deploy"])' ), $provider_meta['label'] );
			self::assertStringNotContainsString( 'ran-booster-webhook-instructions-heading', $html, $provider_meta['label'] );

			// 2. Agreed provider-scoped description copy.
			self::assertStringContainsString(
				'Updates a Branch package on this site when you push to its branch on ' . $provider_meta['label'] . ', via a webhook trigger.',
				$html,
				$provider_meta['label']
			);
			self::assertStringNotContainsString( 'This Git provider uses one shared receiver on this site.', $html, $provider_meta['label'] );

			// 3. Site reason appears once (only in the Push-to-Deploy notice); receiver row and readiness summary do not repeat it.
			self::assertSame( 1, substr_count( $html, 'public HTTPS URL' ), $provider_meta['label'] );
			self::assertStringNotContainsString( 'public HTTPS address', $html, $provider_meta['label'] );
			self::assertSame(
				'Webhook receiver is not ready',
				trim( (string) $xpath->evaluate( 'string(//span[@class="ran-booster-push-readiness-disclosure__summary"])' ) ),
				$provider_meta['label']
			);

			// 5. Readiness rows with shared status icons, exact labels, values, and per-row actions (replacing the fact grid).
			self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="provider-push-readiness"]//dl)' ), $provider_meta['label'] );
			self::assertSame( 4.0, $xpath->evaluate( 'count(//ul[contains(@class,"ran-booster-push-readiness__list")]/li[contains(@class,"ran-booster-readiness-item")])' ), $provider_meta['label'] );
			self::assertSame(
				4.0,
				$xpath->evaluate( 'count(//ul[contains(@class,"ran-booster-push-readiness__list")]/li/svg[contains(@class,"ran-booster-status-icon") and @aria-hidden="true"])' ),
				$provider_meta['label']
			);

			$row_base = '//ul[contains(@class,"ran-booster-push-readiness__list")]/li';
			self::assertSame( 'Webhook receiver', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[1]/strong)' ) ), $provider_meta['label'] );
			self::assertSame( 'Not ready for Git provider delivery', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[1]/span[@class="ran-booster-push-readiness__value"])' ) ), $provider_meta['label'] );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row_base . '[1]/svg[contains(@class,"is-warning")])' ), $provider_meta['label'] );
			self::assertSame(
				1.0,
				$xpath->evaluate( 'count(//section[@id="ran-booster-receiver-setup"]//div[@data-ran-booster-receiver-panel="automated"]//div[@data-ran-booster-assistance-site-notice and contains(concat(" ", normalize-space(@class), " "), " notice-warning ") and contains(concat(" ", normalize-space(@class), " "), " is-warning ") and @data-ran-booster-ui-notice-intent="warning"])' ),
				$provider_meta['label']
			);
			self::assertSame(
				0.0,
				$xpath->evaluate( 'count(//div[@data-ran-booster-assistance-site-notice and (contains(concat(" ", normalize-space(@class), " "), " notice-info ") or contains(concat(" ", normalize-space(@class), " "), " is-info ") or @data-ran-booster-ui-notice-intent="info")])' ),
				$provider_meta['label']
			);
			self::assertGreaterThan(
				(int) strpos( $html, 'data-ran-booster-ui-disclosure="provider-push-readiness"' ),
				(int) strpos( $html, 'data-ran-booster-assistance-site-notice' ),
				$provider_meta['label']
			);

			self::assertSame( 'Webhook secrets', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[2]/strong)' ) ), $provider_meta['label'] );
			self::assertSame( '1 ready locally', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[2]/span[@class="ran-booster-push-readiness__value"])' ) ), $provider_meta['label'] );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row_base . '[2]/svg[contains(@class,"is-success")])' ), $provider_meta['label'] );
			self::assertSame( 'Manage webhook secrets', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[2]/div[@class="ran-booster-push-readiness__actions"]/a)' ) ), $provider_meta['label'] );
			self::assertStringContainsString( 'view=signing-secrets', (string) $xpath->evaluate( 'string(' . $row_base . '[2]/div[@class="ran-booster-push-readiness__actions"]/a/@href)' ), $provider_meta['label'] );

			self::assertSame( 'A webhook on each Branch repository', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[3]/strong)' ) ), $provider_meta['label'] );
			self::assertSame( '0 of 1 Branch repositories verified', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[3]/span[@class="ran-booster-push-readiness__value"])' ) ), $provider_meta['label'] );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row_base . '[3]/svg[contains(@class,"is-warning")])' ), $provider_meta['label'] );
			self::assertSame( 'Set up a webhook', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[3]/div[@class="ran-booster-push-readiness__actions"]/a)' ) ), $provider_meta['label'] );
			self::assertSame( '#ran-booster-receiver-setup', (string) $xpath->evaluate( 'string(' . $row_base . '[3]/div[@class="ran-booster-push-readiness__actions"]/a/@href)' ), $provider_meta['label'] );

			self::assertSame( 'Packages set to Automatic', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[4]/strong)' ) ), $provider_meta['label'] );
			self::assertSame( '1 package', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[4]/span[@class="ran-booster-push-readiness__value"])' ) ), $provider_meta['label'] );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row_base . '[4]/svg[contains(@class,"is-info")])' ), $provider_meta['label'] );
			self::assertSame( 'Auto Deploy Plugin', trim( (string) $xpath->evaluate( 'string(' . $row_base . '[4]/div[@class="ran-booster-push-readiness__actions"]//ul[@class="ran-booster-push-readiness__packages"]/li[1]/a)' ) ), $provider_meta['label'] );

			// 4. Automated setup Repository select is required and labelled "Repository (required)".
			self::assertSame(
				'Repository (required)',
				trim( (string) $xpath->evaluate( 'string(//label[@for="ran-booster-receiver-repository"])' ) ),
				$provider_meta['label']
			);
			self::assertSame(
				1.0,
				$xpath->evaluate( 'count(//select[@id="ran-booster-receiver-repository" and @name="repository" and @required])' ),
				$provider_meta['label']
			);
		}
	}

	public function test_push_to_deploy_readiness_rows_cover_ready_hard_failure_unassessed_over_limit_and_none_states(): void {
		$parse = static function ( string $html ): \DOMXPath {
			$dom      = new \DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			return new \DOMXPath( $dom );
		};

		// Ready receiver + zero automatic packages ("None" with no action list).
		$ready_html  = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
						'reason_codes' => array(),
					),
					'repositories' => array(),
				),
			)
		);
		$ready_xpath = $parse( $ready_html );
		$row_base    = '//ul[contains(@class,"ran-booster-push-readiness__list")]/li';
		self::assertSame( 'Ready for public HTTPS delivery', trim( (string) $ready_xpath->evaluate( 'string(' . $row_base . '[1]/span[@class="ran-booster-push-readiness__value"])' ) ) );
		self::assertSame( 1.0, $ready_xpath->evaluate( 'count(' . $row_base . '[1]/svg[contains(@class,"is-success")])' ) );
		self::assertStringNotContainsString( 'public HTTPS address', $ready_html );
		self::assertSame( 'Add webhook secret', trim( (string) $ready_xpath->evaluate( 'string(' . $row_base . '[2]/div[@class="ran-booster-push-readiness__actions"]/a)' ) ) );
		self::assertSame( 'webhook', (string) $ready_xpath->evaluate( 'string(' . $row_base . '[2]/div[@class="ran-booster-push-readiness__actions"]/a/@data-modal)' ) );
		self::assertSame( "None yet. Set a Branch package's Updates to Automatic.", trim( (string) $ready_xpath->evaluate( 'string(' . $row_base . '[4]/span[@class="ran-booster-push-readiness__value"])' ) ) );
		self::assertSame( 1.0, $ready_xpath->evaluate( 'count(' . $row_base . '[4]/svg[contains(@class,"is-not-applicable")])' ) );
		self::assertSame( 0.0, $ready_xpath->evaluate( 'count(' . $row_base . '[4]//div[@class="ran-booster-push-readiness__actions"])' ) );
		// With 0 Branch repositories and no secret, the disclosure still opens as "Not ready", keeps "No Branch repositories" on row 3, and hides "Set up a webhook".
		self::assertStringContainsString( 'ran-booster-push-readiness-disclosure" open>', $ready_html );
		self::assertSame( 'No webhook secret yet', trim( (string) $ready_xpath->evaluate( 'string(//span[@class="ran-booster-push-readiness-disclosure__summary"])' ) ) );
		self::assertSame( 'No Branch repositories', trim( (string) $ready_xpath->evaluate( 'string(' . $row_base . '[3]/span[@class="ran-booster-push-readiness__value"])' ) ) );
		self::assertSame( 0.0, $ready_xpath->evaluate( 'count(' . $row_base . '[3]//div[@class="ran-booster-push-readiness__actions"])' ) );

		// Ready receiver + ready secret + 0 Branch repositories -> neutral closed disclosure.
		$neutral_html = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_profiles'             => array(
					array(
						'id'         => 'wh_0123456789abcdef01234567',
						'label'      => 'Shared secret',
						'scope'      => 'provider',
						'target'     => '',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'retired'    => false,
						'usage'      => array(
							'available'    => true,
							'total'        => 0,
							'repositories' => array(),
						),
					),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
						'reason_codes' => array(),
					),
					'repositories' => array(),
				),
			)
		);
		self::assertStringNotContainsString( 'ran-booster-push-readiness-disclosure" open>', $neutral_html );
		self::assertStringContainsString( '>No Branch repositories</span>', $neutral_html );

		// Hard failure receiver uses warning icon and places the warning notice inside the manual setup panel when no Automated tabs render.
		$hard_html  = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'not_ready',
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
						'reason_codes' => array( 'database_unavailable' ),
					),
					'repositories' => array(),
				),
			)
		);
		$hard_xpath = $parse( $hard_html );
		self::assertSame( 1.0, $hard_xpath->evaluate( 'count(' . $row_base . '[1]/svg[contains(@class,"is-warning")])' ) );
		self::assertSame( 1.0, $hard_xpath->evaluate( 'count(//section[@id="ran-booster-receiver-setup"]//div[@data-ran-booster-assistance-site-notice and @data-ran-booster-ui-notice-intent="warning"])' ) );

		// Provider not capable + over-limit secrets (is-pending + is-error).
		$edge_profiles = array();
		for ( $i = 1; $i <= 51; ++$i ) {
			$edge_profiles[] = array(
				'id'         => 'wh-' . $i,
				'label'      => 'Secret ' . $i,
				'scope'      => 'repository',
				'target'     => 'owner/repo-' . $i,
				'configured' => true,
				'source'     => 'file',
				'editable'   => true,
			);
		}
		$edge_html  = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_assistance_readiness' => null,
				'webhook_profiles'             => $edge_profiles,
			)
		);
		$edge_xpath = $parse( $edge_html );
		self::assertSame( 'Readiness not assessed', trim( (string) $edge_xpath->evaluate( 'string(' . $row_base . '[1]/span[@class="ran-booster-push-readiness__value"])' ) ) );
		self::assertSame( 1.0, $edge_xpath->evaluate( 'count(' . $row_base . '[1]/svg[contains(@class,"is-not-checked")])' ) );
		self::assertSame( 'Deliveries refused: over the secret limit', trim( (string) $edge_xpath->evaluate( 'string(' . $row_base . '[2]/span[@class="ran-booster-push-readiness__value"])' ) ) );
		self::assertSame( 1.0, $edge_xpath->evaluate( 'count(' . $row_base . '[2]/svg[contains(@class,"is-error")])' ) );
	}

	public function test_webhook_secrets_card_header_uses_provider_section_header(): void {
		$html = $this->render_provider_view(
			array(
				'provider_view' => 'overview',
				'provider_task' => 'push-to-deploy',
			)
		);

		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $dom );

		self::assertSame(
			'ran-booster-provider-section__header',
			trim( (string) $xpath->evaluate( 'string(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//header[h4[@id="ran-booster-webhook-secrets-heading"]]/@class)' ) )
		);
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings-section__header ")])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-provider-section__body ")])' )
		);
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings-section__body ")])' )
		);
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
		$empty_html = $this->render_provider_view( array(), $store );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $empty_html );

		// Recording a rejection for another provider does not bleed onto GitHub.
		$store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:00Z' );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );

		// Recording signature_missing for GitHub renders a warning notice with reason code, explanation, and <time datetime>.
		$store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00.654321Z' );
		$missing_html = $this->render_provider_view( array(), $store );
		self::assertStringContainsString( 'data-ran-booster-webhook-last-rejected="signature_missing"', $missing_html );
		self::assertStringContainsString( 'Last rejected webhook intake: Signature header missing', $missing_html );
		self::assertStringContainsString( 'stripping the header', $missing_html );
		self::assertStringContainsString( '<code>signature_missing</code>', $missing_html );
		self::assertStringContainsString( '<time datetime="2026-09-03T10:00:00Z">2026-09-03 10:00:00 UTC</time>', $missing_html );

		// Distinct explanation for signature_mismatch after throttle window elapses.
		$store->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:02:00Z' );
		$mismatch_html = $this->render_provider_view( array(), $store );
		self::assertStringContainsString( 'data-ran-booster-webhook-last-rejected="signature_mismatch"', $mismatch_html );
		self::assertStringContainsString( 'Last rejected webhook intake: Signing secret mismatch', $mismatch_html );
		self::assertStringContainsString( '<code>signature_mismatch</code>', $mismatch_html );
		self::assertStringContainsString( '<time datetime="2026-09-03T10:02:00Z">2026-09-03 10:02:00 UTC</time>', $mismatch_html );

		// Actionable 512 KiB + Reinstall guidance for request_too_large after throttle window elapses.
		$store->record_rejected( 'gh', 'request_too_large', '2026-09-03T10:03:00Z' );
		$too_large_html = $this->render_provider_view( array(), $store );
		self::assertStringContainsString( 'data-ran-booster-webhook-last-rejected="request_too_large"', $too_large_html );
		self::assertStringContainsString( 'Last rejected webhook intake: Webhook payload too large', $too_large_html );
		self::assertStringContainsString( '512 KiB', $too_large_html );
		self::assertStringContainsString( 'Reinstall', $too_large_html );
		self::assertStringContainsString( '<code>request_too_large</code>', $too_large_html );
		self::assertStringContainsString( '<time datetime="2026-09-03T10:03:00Z">2026-09-03 10:03:00 UTC</time>', $too_large_html );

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

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider_view( array $overrides, ?WebhookStateStore $webhook_state = null ): string {
		$data = array_merge(
			array(
				'provider'                     => $this->provider(),
				'credential_profiles'          => array(),
				'webhook_profiles'             => array(),
				'managed_webhook_repositories' => array(
					'available'    => true,
					'owners'       => array(),
					'repositories' => array(),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array(),
					'repositories' => array(),
				),
				'public_lookup_profile'        => null,
				'secrets_storage_unavailable'  => false,
				'webhook_assistance_readiness' => null,
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'provider_list_state'          => array(
					'search'   => '',
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'orderby'  => 'name',
					'order'    => 'asc',
					'paged'    => 1,
					'per_page' => 20,
				),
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
