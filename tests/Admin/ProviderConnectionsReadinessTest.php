<?php
/**
 * Tests provider repository rows, credential and webhook usage, and Push-to-Deploy readiness views.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMXPath;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

/** Contracts for provider repository tables, credential/webhook usage cells, and Push-to-Deploy readiness views. */
final class ProviderConnectionsReadinessTest extends TroubleshootingViewTestCase {

	use ProviderViewFixturesTrait;

	private const string CALLBACK_COM  = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh';
	private const string CALLBACK_TEST = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';
	private const string ROW_BASE      = '//ul[contains(@class,"ran-booster-push-readiness__list")]/li';

	#[Before]
	protected function reset_readiness_capabilities(): void {
		unset( $GLOBALS['ran_booster_package_view_multisite'] );
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$GLOBALS['ran_booster_test_capabilities']          = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
	}

	#[After]
	protected function restore_readiness_globals(): void {
		unset( $GLOBALS['ran_booster_package_view_multisite'] );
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

		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=pkg-1">Package 1</a>',
			$render_row( 'repo-1', 'owner/one', array( 'pkg-1/pkg.php' ), array( $make_summary( 1 ) ) )
		);

		$five_html = $render_row( 'repo-5', 'owner/five', array( 'pkg-1/pkg.php', 'pkg-2/pkg.php', 'pkg-3/pkg.php', 'pkg-4/pkg.php', 'pkg-5/pkg.php' ), array_map( $make_summary, range( 1, 5 ) ) );
		self::assert_contains_all( $five_html, array( 'Package 1', 'Package 3', '<a href="https://example.test/repo-5">2 more packages</a>' ) );
		self::assertStringNotContainsString( 'Package 4', $five_html );

		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$package        = self::createConfiguredStub(
			Package::class,
			array(
				'get_identifier'        => 'pkg-1/pkg.php',
				'get_display_name'      => 'Package 1',
				'get_source_revision'   => 1,
				'get_branch'            => 'main',
				'get_subdirectory'      => '',
				'get_deployment_policy' => DeploymentPolicy::MANUAL,
			)
		);
		$denied_summary = $this->inventory_presenter()->package_summary( $package, PackageSource::BRANCH, 'plugin' );
		self::assertSame( '', $denied_summary['settings_url'] );

		$unlinked_html = $render_row( 'repo-1', 'owner/one', array( 'pkg-1/pkg.php' ), array( $denied_summary ) );
		self::assertStringContainsString( '<li>Package 1</li>', $unlinked_html );
		self::assertStringNotContainsString( 'page=ran-booster-plugins', $unlinked_html );
	}

	public function test_automatic_rows_on_unready_site_show_automatic_unavailable_and_drop_red_disabled_status(): void {
		$projected = ( new ProviderRepositoryRowsNormalizer() )->project_page(
			array(
				'provider'                     => $this->readiness_provider(),
				'webhook_assistance_readiness' => self::webhook_readiness_fixture( 'blocked', 'http://localhost/wp-json/ran-booster/v1/webhooks/gh', array( 'callback_requires_public_https' ) ),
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

		self::assertSame( 'Automatic — unavailable', $rows['101']['management_label'] );
		self::assertSame( 'neutral', $rows['101']['management_label_tone'] );
		self::assertSame( 'Mixed policies', $rows['102']['management_label'] );
		self::assertSame( 'Automatic unavailable on this site', $rows['102']['policy_detail'] );
		self::assertSame( 'Manual', $rows['103']['management_label'] );
		self::assertSame( 'Releases', $rows['104']['management_label'] );
		foreach ( array( '101', '102', '103', '104' ) as $id ) {
			self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows[ $id ]['statuses'], 'label' ), $id );
		}
	}

	public function test_credentials_used_by_and_package_usage_links_respect_caps_capabilities_and_multisite(): void {
		$make_pkg = static fn ( int $n, string $display_name, bool $installed = true ): array => array(
			'type'         => 'plugin',
			'identifier'   => 'pkg-' . $n . '/pkg.php',
			'display_name' => $display_name,
			'installed'    => $installed,
			'edit_url'     => $installed ? 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=pkg-' . $n . '%2Fpkg.php' : null,
		);

		$xpath = $this->xpath(
			$this->render_provider_view(
				array(
					'provider_view'       => 'credentials',
					'credential_profiles' => array(
						self::readiness_credential( 'cred_zero', 'Zero', 0, array() ),
						self::readiness_credential( 'cred_one', 'One', 1, array( $make_pkg( 1, 'RAN Duplicate Detector' ) ) ),
						self::readiness_credential( 'cred_five', 'Five', 5, array( $make_pkg( 1, 'Alpha Plugin' ), $make_pkg( 2, 'Beta Plugin' ), $make_pkg( 3, 'Gamma Plugin' ), $make_pkg( 4, 'Delta Plugin' ), $make_pkg( 5, '', false ) ) ),
						self::readiness_credential( 'cred_capped', 'Capped', 22, array( $make_pkg( 1, 'First Listed' ), $make_pkg( 2, 'Second Listed' ) ) ),
					),
				)
			)
		);

		$this->assert_xpath_text( $xpath, 'Not used', '//tr[td/strong="Zero"]/td[@data-label="Used by"]/*[@data-ran-booster-badge][@data-ran-booster-badge-intent="none"]' );
		self::assert_xpath_count( 0, $xpath, '//tr[td/strong="One"]/td[@data-label="Used by"]//details' );
		$this->assert_xpath_text( $xpath, 'RAN Duplicate Detector', '//tr[td/strong="One"]/td[@data-label="Used by"]/a' );
		$this->assert_xpath_text( $xpath, '5 packages', '//tr[td/strong="Five"]/td[@data-label="Used by"]/details/summary' );
		$this->assert_xpath_text( $xpath, 'pkg-5/pkg.php (not installed)', '//tr[td/strong="Five"]/td[@data-label="Used by"]//ul/li[5]/span' );
		$this->assert_xpath_text( $xpath, '20 more packages', '//tr[td/strong="Capped"]/td[@data-label="Used by"]//li[@class="ran-booster-usage-disclosure__omitted"]' );

		$make_package = static fn ( string $id, string $name ): Package => self::createConfiguredStub(
			Package::class,
			array(
				'get_provider_code' => 'gh',
				'get_identifier'    => $id,
				'get_display_name'  => $name,
				'get_source'        => PackageSource::BRANCH,
			)
		);
		$inventory    = $this->inventory_presenter(
			self::createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => array( 'dup/duplicate.php' => $make_package( 'dup/duplicate.php', 'RAN Duplicate Detector' ) ) ) ),
			self::createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array( 'ran-theme' => $make_package( 'ran-theme', 'RAN Starter Theme' ) ) ) )
		);
		$names        = $inventory->package_display_names( 'gh' );
		$usage_link   = static fn ( string $type, string $id, bool $installed ): array => $inventory->package_usage_link(
			array(
				'type'       => $type,
				'identifier' => $id,
				'installed'  => $installed,
			),
			$names
		);

		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=dup%2Fduplicate.php', $usage_link( 'plugin', 'dup/duplicate.php', true )['edit_url'] );
		self::assertNull( $usage_link( 'theme', 'missing-theme', false )['edit_url'] );

		$GLOBALS['ran_booster_package_view_multisite'] = true;
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&package=ran-theme', $usage_link( 'theme', 'ran-theme', true )['edit_url'] );
		unset( $GLOBALS['ran_booster_package_view_multisite'] );

		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$denied_pkg = $usage_link( 'plugin', 'dup/duplicate.php', true );
		self::assertNull( $denied_pkg['edit_url'] );
		$no_cap_html = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array( self::readiness_credential( 'cred_one', 'One', 1, array( $denied_pkg ) ) ),
			)
		);
		self::assertStringContainsString( '<span>RAN Duplicate Detector</span>', $no_cap_html );
		self::assertStringNotContainsString( 'page=ran-booster-plugins&amp;package=dup', $no_cap_html );
	}

	public function test_webhook_secrets_used_by_and_not_used_filter_use_branch_coverage_and_preserve_unavailable_usage(): void {
		$profiles = array(
			self::webhook_profile_fixture( 'wh_zero', 'Zero secret', 'repository', 'acme/unused', usage: self::webhook_usage( 0 ) ),
			self::webhook_profile_fixture( 'wh_one', 'Single secret', 'repository', 'acme/solo-repo', authority_id: '101', usage: self::webhook_usage( 1, array( 'acme/solo-repo' ) ) ),
			self::webhook_profile_fixture( 'wh_releases', 'Releases secret', 'repository', 'other/releases-only', usage: self::webhook_usage( 2, array( 'other/releases-only' ) ) ),
			self::webhook_profile_fixture( 'wh_many', 'Multi secret', 'owner', 'acme', usage: self::webhook_usage( 3, array( 'acme/solo-repo', 'acme/second-repo' ) ) ),
		);
		$base     = array(
			'provider_view'                => 'signing-secrets',
			'provider'                     => $this->manual_owner_scope_provider(),
			'webhook_profiles'             => $profiles,
			'webhook_assistance_readiness' => self::webhook_readiness_fixture(
				'ready',
				self::CALLBACK_TEST,
				array(),
				array(
					self::readiness_repo_fixture( 'acme/solo-repo', '101', 'shared', 'gh' ),
					self::readiness_repo_fixture( 'acme/second-repo', '102', 'shared', 'gh' ),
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
		);

		$xpath = $this->xpath( $this->render_provider_view( $base ) );
		$this->assert_xpath_text( $xpath, 'Not used', '//tr[td/strong="Zero secret"]/td[@data-label="Used by"]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"]' );
		$this->assert_xpath_text( $xpath, 'acme/solo-repo', '//tr[td/strong="Single secret"]/td[@data-label="Used by"]/a' );
		$this->assert_xpath_text( $xpath, '2 repositories', '//tr[td/strong="Multi secret"]/td[@data-label="Used by"]/details/summary' );
		$this->assert_xpath_text( $xpath, 'Not used', '//tr[td/strong="Releases secret"]/td[@data-label="Used by"]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"]' );

		$filtered_xpath = $this->xpath( $this->render_provider_view( $base + array( 'provider_list_state' => array( 'status' => 'not_used' ) ) ) );
		self::assert_xpath_count( 1, $filtered_xpath, '//tr[td/strong="Zero secret"]' );
		self::assert_xpath_count( 1, $filtered_xpath, '//tr[td/strong="Releases secret"]' );
		self::assert_xpath_count( 0, $filtered_xpath, '//tr[td/strong="Single secret"]' );

		$unavailable_html = $this->render_provider_view(
			array(
				'provider_view'                => 'signing-secrets',
				'provider'                     => $base['provider'],
				'webhook_profiles'             => array(
					self::webhook_profile_fixture(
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
				'webhook_assistance_readiness' => self::webhook_readiness_fixture( 'blocked', self::CALLBACK_TEST, array( 'managed_packages_unavailable' ) ),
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
		self::assert_contains_all( $html, $expected_contains );
		self::assert_omits_all( $html, $expected_absent );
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
			array( self::readiness_credential( 'healthy', 'Healthy token', 1, array( $pkg ) ) ),
			array( 'No expiry alerts', 'No saved credentials are expired or expiring within 30 days.' ),
			array( '>Ready</span>' ),
		);
		yield 'expiring_within_30_days' => array(
			array( self::readiness_credential( 'soon', 'Soon token', 1, array( $pkg ), 'warning', 'Expires in 14 days', 'warning' ) ),
			array( '1 credential expiring within 30 days', 'Expiring soon', '1 managed package affected.', 'affected/plugin.php' ),
			array(),
		);
		yield 'expired_and_expiring' => array(
			array(
				self::readiness_credential( 'expired', 'Old token', 1, array( $pkg ), 'expired', 'Expired 2026-11-01', 'error' ),
				self::readiness_credential( 'soon', 'Soon token', 0, array(), 'urgent', 'Expires in 3 days', 'error' ),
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

	#[TestWith( array( 'gh', 'GitHub' ), 'github' )]
	#[TestWith( array( 'bb', 'Bitbucket' ), 'bitbucket' )]
	public function test_push_to_deploy_tab_reflects_blocked_receiver_warning_and_required_repository_select(
		string $provider_code,
		string $provider_label
	): void {
		$webhook_management = new class( $provider_code ) {
			public function __construct( private readonly string $code ) {}

			public function supports_provider( string $provider_code ): bool {
				return $this->code === $provider_code;
			}
		};

		$html  = $this->render_provider_view(
			array(
				'provider'                     => $this->readiness_provider( $provider_code, $provider_label ),
				'webhook_management'           => $webhook_management,
				'webhook_profiles'             => array( self::repo_secret_profile() ),
				'webhook_assistance_readiness' => self::webhook_readiness_fixture(
					'blocked',
					'http://localhost/wp-json/ran-booster/v1/webhooks/' . $provider_code,
					array( 'callback_requires_public_https' ),
					array( self::readiness_repo_fixture( 'owner/repo', '101', 'repository', $provider_code, verified: false ) )
				),
				'provider_repositories'        => self::auto_plugin_repositories(),
			)
		);
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( 'push to its branch on ' . $provider_label, $html );
		$this->assert_xpath_text( $xpath, 'Webhook receiver is not ready', '//span[@class="ran-booster-push-readiness-disclosure__summary"]' );
		self::assert_xpath_count( 1, $xpath, '//section[@id="ran-booster-receiver-setup"]//div[@data-ran-booster-assistance-site-notice and @data-ran-booster-ui-notice-intent="warning"]' );
		self::assert_xpath_count( 1, $xpath, '//select[@id="ran-booster-receiver-repository" and @name="repository" and @required]' );
		self::assertStringContainsString( 'Auto Deploy Plugin', $html );
	}

	public function test_push_to_deploy_readiness_view_covers_verified_ready_hard_failure_unassessed_and_over_limit_states(): void {
		$verified_html = $this->render_provider_view(
			array(
				'webhook_profiles'             => array( self::repo_secret_profile() ),
				'webhook_assistance_readiness' => self::webhook_readiness_fixture(
					'ready',
					self::CALLBACK_COM,
					array(),
					array( self::readiness_repo_fixture( 'owner/repo', '101', 'repository', 'gh', verified: true, last_verified_at: '2026-12-04T12:00:00Z' ) )
				),
				'provider_repositories'        => self::auto_plugin_repositories(),
			)
		);
		self::assert_contains_all( $verified_html, array( '1 of 1 Branch repositories verified', '>Set up</span>', 'Auto Deploy Plugin' ) );
		self::assertStringNotContainsString( 'ran-booster-push-readiness-disclosure" open>', $verified_html );

		$no_secret_html = $this->render_provider_view( array( 'webhook_assistance_readiness' => self::webhook_readiness_fixture( 'ready', self::CALLBACK_COM ) ) );
		self::assertStringContainsString( 'ran-booster-push-readiness-disclosure" open>', $no_secret_html );
		self::assertSame( 'webhook', self::xpath_string( $this->xpath( $no_secret_html ), self::ROW_BASE . '[2]//a/@data-modal' ) );

		$neutral_html = $this->render_provider_view(
			array(
				'webhook_profiles'             => array( self::webhook_profile_fixture( 'wh_0123456789abcdef01234567', 'Shared secret', 'provider', '', retired: false, usage: self::webhook_usage( 0 ) ) ),
				'webhook_assistance_readiness' => self::webhook_readiness_fixture( 'ready', self::CALLBACK_COM ),
			)
		);
		self::assertStringNotContainsString( 'ran-booster-push-readiness-disclosure" open>', $neutral_html );
		self::assertStringContainsString( '>No Branch repositories</span>', $neutral_html );

		$hard_xpath = $this->xpath(
			$this->render_provider_view( array( 'webhook_assistance_readiness' => self::webhook_readiness_fixture( 'not_ready', self::CALLBACK_COM, array( 'database_unavailable' ) ) ) )
		);
		self::assert_xpath_count( 1, $hard_xpath, '//section[@id="ran-booster-receiver-setup"]//div[@data-ran-booster-assistance-site-notice and @data-ran-booster-ui-notice-intent="warning"]' );

		$edge_xpath = $this->xpath(
			$this->render_provider_view(
				array(
					'webhook_assistance_readiness' => null,
					'webhook_profiles'             => array_map( static fn ( int $i ): array => self::webhook_profile_fixture( 'wh-' . $i, 'Secret ' . $i, 'repository', 'owner/repo-' . $i ), range( 1, 51 ) ),
				)
			)
		);
		$this->assert_xpath_text( $edge_xpath, 'Readiness not assessed', self::ROW_BASE . '[1]/span[@class="ran-booster-push-readiness__value"]' );
		$this->assert_xpath_text( $edge_xpath, 'Deliveries refused: over the secret limit', self::ROW_BASE . '[2]/span[@class="ran-booster-push-readiness__value"]' );
	}

	public function test_repository_row_enrichment_fallback_shows_exact_warnings_with_logging_link(): void {
		$throw_extension = static function (): array {
			throw new RuntimeException( 'Extension exploded.' );
		};
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][]         = $throw_extension;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_provider_repository_rows'][] = $throw_extension;
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$data       = array(
			'provider'              => $this->readiness_provider(),
			'provider_repositories' => self::provider_repositories( array( 'owner' ), array( self::repository_entry( 'owner/repo', '101', 'branch', array( 'pkg/pkg.php' ), 0, 1 ) ) ),
		);
		$projected  = $normalizer->project_page( $data );
		self::assertSame( 'provider_repository_row_enrichment', $projected['repository_enrichment_warnings'][0]['step'] ?? null );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a>', $projected['repository_enrichment_warnings'][0]['message_html'] );
		self::assert_in_order(
			$this->render_provider_view(
				array(
					'provider_task'         => 'repositories',
					'provider_repositories' => $data['provider_repositories'],
				)
			),
			array( 'data-ran-booster-repository-enrichment-warning="provider_repository_row_enrichment"', 'ran-booster-repository-list' )
		);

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
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) )
		);
		$webhook_projected       = $normalizer->project_page( $data, $broken_webhook_controls );
		self::assertSame( 'webhook_repository_row_enrichment', $webhook_projected['repository_enrichment_warnings'][0]['step'] ?? null );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a>', $webhook_projected['repository_enrichment_warnings'][0]['message_html'] );
	}

	public function test_push_to_deploy_overview_surfaces_last_rejected_intake_reason_and_utc_time(): void {
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$store   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage = array(
					'exists' => true,
					'value'  => $replacement,
				);
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);

		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );
		$store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:00Z' );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );

		$rejections = array(
			array( 'signature_missing', '2026-09-03T10:00:00.654321Z', 'Signature header missing', '2026-09-03T10:00:00Z', '2026-09-03 10:00:00 UTC', array( 'stripping the header' ) ),
			array( 'signature_mismatch', '2026-09-03T10:02:00Z', 'Signing secret mismatch', '2026-09-03T10:02:00Z', '2026-09-03 10:02:00 UTC', array() ),
			array( 'request_too_large', '2026-09-03T10:03:00Z', 'Webhook payload too large', '2026-09-03T10:03:00Z', '2026-09-03 10:03:00 UTC', array( '512 KiB', 'Reinstall' ) ),
		);
		foreach ( $rejections as $rejection ) {
			$store->record_rejected( 'gh', $rejection[0], $rejection[1] );
			self::assert_contains_all(
				$this->render_provider_view( array(), $store ),
				array_merge(
					array(
						'data-ran-booster-webhook-last-rejected="' . $rejection[0] . '"',
						'Last rejected webhook intake: ' . $rejection[2],
						'<code>' . $rejection[0] . '</code>',
						'<time datetime="' . $rejection[3] . '">' . $rejection[4] . '</time>',
					),
					$rejection[5]
				)
			);
		}

		$store->record_verified( 'gh', '4001', '2026-09-03T10:04:00Z', 'owner_hook' );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );

		$storage['value']['@rejected:gh'] = array(
			'schema_version' => WebhookStateStore::SCHEMA_VERSION,
			'reason'         => 'signature_mismatch',
			'rejected_at'    => '2026-09-03T10:04:00Z',
		);
		self::assertStringNotContainsString( 'data-ran-booster-webhook-last-rejected', $this->render_provider_view( array(), $store ) );
	}

	/** @return array<string, mixed> */
	private static function auto_plugin_repositories(): array {
		return self::provider_repositories(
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
		);
	}

	private function inventory_presenter( ?PluginRepository $plugins = null, ?ThemeRepository $themes = null ): ProviderRepositoryInventoryPresenter {
		return new ProviderRepositoryInventoryPresenter( new ProviderRegistry(), $this->createStub( SecretsFile::class ), $plugins, $themes );
	}

	private function assert_xpath_text( DOMXPath $xpath, string $expected, string $expr ): void {
		self::assertSame( $expected, self::xpath_text( $xpath, $expr ) );
	}

	/** @return array<string, mixed> */
	private static function plugin_package_summary( string $identifier, string $display_name, string $settings_url, string $deployment_policy ): array {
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
	private static function readiness_credential( string $id, string $label, int $usage_total, array $packages, string $stage = 'future', string $badge_label = 'Expires 2027-06-01', string $badge_tone = 'neutral' ): array {
		return self::credential_profile_fixture(
			$id,
			$label,
			usage: array(
				'available' => true,
				'total'     => $usage_total,
				'packages'  => $packages,
			),
			expiry_status: array(
				'stage'       => $stage,
				'badge_label' => $badge_label,
				'badge_tone'  => $badge_tone,
			)
		);
	}

	/** @return array<string, mixed> */
	private static function repo_secret_profile(): array {
		return self::webhook_profile_fixture( 'wh_0123456789abcdef01234567', 'Repo secret', 'repository', 'owner/repo', retired: false, usage: self::webhook_usage( 1 ) );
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
	private static function repository_entry( string $target, string $repository_id, string $source, array $package_references, int $automatic, int $manual, array $extra = array() ): array {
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
		$provider                                      = $this->readiness_provider();
		$provider['capabilities']['webhook_lifecycle'] = false;
		$provider['webhook_scopes'][]                  = self::webhook_scope_fixture( 'owner', array( 'description' => '' ) );
		return $provider;
	}

	/** @param array<string, mixed> $overrides */
	private function render_provider_view( array $overrides, ?WebhookStateStore $webhook_state = null ): string {
		if ( isset( $overrides['provider_list_state'] ) && is_array( $overrides['provider_list_state'] ) ) {
			$overrides['provider_list_state'] = self::default_list_state( $overrides['provider_list_state'] );
		}
		$provider = is_array( $overrides['provider'] ?? null ) ? $overrides['provider'] : $this->readiness_provider();
		unset( $overrides['provider'] );
		$input     = array_merge(
			array(
				'managed_webhook_repositories' => self::provider_repositories( array(), array() ),
				'provider_repositories'        => self::provider_repositories( array(), array() ),
				'public_lookup_profile'        => null,
				'secrets_storage_unavailable'  => false,
				'webhook_assistance_readiness' => null,
				'provider_view'                => 'overview',
				'provider_list_state'          => self::default_list_state(),
			),
			$overrides
		);
		$task      = is_string( $overrides['provider_task'] ?? null ) ? $overrides['provider_task'] : 'push-to-deploy';
		$view_data = $this->project_provider_view( $provider, $task, $input );
		$view_data = array_merge( $view_data, ( new ProviderProfileListPresenter( null, $webhook_state ) )->project( $view_data ) );
		if ( array_key_exists( 'webhook_management', $overrides ) ) {
			$view_data['webhook_management'] = $overrides['webhook_management'];
		}
		return $this->render_view_data( $view_data );
	}

	/** @return array<string, mixed> */
	private function readiness_provider( string $code = 'gh', string $label = 'GitHub' ): array {
		return array(
			'code'             => $code,
			'label'            => $label,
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
			'webhook_scopes'   => array( self::webhook_scope_fixture( 'repository', array( 'description' => '' ) ) ),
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
