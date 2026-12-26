<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Webhook\WebhookStateStore;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class OverviewWebhookAttentionTest extends TestCase {
	public function test_automatic_branch_repository_without_signing_secret_raises_critical_attention(): void {
		$package = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$result  = $this->overview_attention(
			array( $package ),
			profiles: array(),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 1, $result['total'] );
		self::assertSame( 'GitHub: owner/auto-repo', $result['items'][0]['label'] );
		self::assertSame( 'No webhook secret', $result['items'][0]['badge'] );
		self::assertTrue( $result['items'][0]['critical'] );
		self::assertNull( $result['items'][0]['time'] );
		self::assertStringContainsString( 'panel=repositories', $result['items'][0]['url'] );
		self::assertStringContainsString( 'repository=101', $result['items'][0]['url'] );
		self::assertStringNotContainsString( 'repository_view', $result['items'][0]['url'] );
	}

	public function test_unavailable_secret_storage_raises_critical_attention_linking_to_settings(): void {
		$package = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$result  = $this->overview_attention(
			array( $package ),
			profiles: null,
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 1, $result['total'] );
		self::assertSame( 'Webhook secrets are unavailable', $result['items'][0]['label'] );
		self::assertSame( 'Webhook secret unavailable', $result['items'][0]['badge'] );
		self::assertTrue( $result['items'][0]['critical'] );
		self::assertNull( $result['items'][0]['time'] );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $result['items'][0]['url'] );
	}

	public function test_unconfigured_storage_with_disallow_file_mods_surfaces_storage_prerequisite_and_multisite_safe_settings_link(): void {
		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$previous_multisite = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = false;
			$GLOBALS['ran_booster_package_view_multisite']           = false;

			$packages = array(
				$this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
				$this->package( 'bb', 'workspace/auto-bb', '202', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
			);
			$plugins  = $this->plugins( $packages );
			$themes   = $this->themes( array() );
			$secrets  = $this->createStub( SecretsFile::class );
			$secrets->method( 'assert_managed_storage_ready' )->willThrowException(
				new SecretsStorageUnavailable(
					'The encrypted Booster secrets path is not configured.',
					SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED
				)
			);
			$secrets->method( 'webhook_profiles' )->willReturn( array() );
			$provisioner = new class() extends SecretsStorageProvisioner {
				public function status(): SecretsStorageProvisioningResult {
					return SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' );
				}
			};
			$readiness   = new WebhookReadiness(
				$plugins,
				$themes,
				$secrets,
				$this->createStub( Database::class ),
				static fn (): bool => true,
				static fn ( string $provider ): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/' . $provider,
				new WebhookStateStore(
					static fn (): bool => true,
					static fn (): array => array(
						'exists' => false,
						'value'  => array(),
					)
				),
				$provisioner
			);
			$tabs        = $this->tabs();
			array_splice(
				$tabs,
				1,
				0,
				array(
					array(
						'key'      => 'bb',
						'label'    => 'Bitbucket',
						'url'      => '/bb',
						'active'   => false,
						'provider' => true,
					),
				)
			);

			$single_site = ( new OnboardingPresenter( $readiness ) )->build_overview(
				$tabs,
				'/install-plugin',
				'/install-theme',
				$plugins,
				$themes,
				null
			)['attention'];

			// Deduplicated once across providers, distinct from State 3 unavailable, and never emits misleading "No webhook secret".
			self::assertSame( 1, $single_site['total'] );
			self::assertSame( 'Secure credential storage is not set up yet', $single_site['items'][0]['label'] );
			self::assertSame( 'Storage setup required', $single_site['items'][0]['badge'] );
			self::assertTrue( $single_site['items'][0]['critical'] );
			self::assertSame( 'webhook', $single_site['items'][0]['type'] );
			self::assertNull( $single_site['items'][0]['time'] );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $single_site['items'][0]['url'] );

			// Multisite links to the network-admin Settings storage anchor.
			$GLOBALS['ran_booster_package_view_multisite'] = true;
			$multisite                                     = ( new OnboardingPresenter( $readiness ) )->build_overview(
				$tabs,
				'/install-plugin',
				'/install-theme',
				$plugins,
				$themes,
				null
			)['attention'];
			self::assertSame( 1, $multisite['total'] );
			self::assertSame( 'Secure credential storage is not set up yet', $multisite['items'][0]['label'] );
			self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', $multisite['items'][0]['url'] );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			}
		}
	}

	public function test_unready_site_receiver_raises_non_critical_row_linking_to_push_readiness(): void {
		$packages = array(
			$this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
			$this->package( 'bb', 'workspace/auto-bb', '202', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
		);
		$plugins  = $this->plugins( $packages );
		$themes   = $this->themes( array() );
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturnCallback(
			static fn ( string $provider ): array => 'gh' === $provider
				? array(
					'wh_0123456789abcdef01234567' => array(
						'scope'        => 'repository',
						'authority_id' => '101',
						'target'       => 'owner/auto-repo',
						'configured'   => true,
					),
				)
				: array(
					'wh_fedcba9876543210fedcba98' => array(
						'scope'        => 'repository',
						'authority_id' => '202',
						'target'       => 'workspace/auto-bb',
						'configured'   => true,
					),
				)
		);
		$readiness = new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$this->createStub( Database::class ),
			static fn (): bool => true,
			static fn ( string $provider ): string => 'http://site.local/wp-json/ran-booster/v1/webhooks/' . $provider,
			new WebhookStateStore(
				static fn (): bool => true,
				static fn (): array => array(
					'exists' => false,
					'value'  => array(),
				)
			)
		);
		$tabs      = $this->tabs();
		array_splice(
			$tabs,
			1,
			0,
			array(
				array(
					'key'      => 'bb',
					'label'    => 'Bitbucket',
					'url'      => '/bb',
					'active'   => false,
					'provider' => true,
				),
			)
		);

		$result = ( new OnboardingPresenter( $readiness ) )->build_overview(
			$tabs,
			'/install-plugin',
			'/install-theme',
			$plugins,
			$themes,
			null,
			null,
			array(),
			null,
			array()
		)['attention'];

		// Site-wide receiver failure is mapped to concise Overview subject and condition copy, emitted once across providers.
		self::assertSame( 1, $result['total'] );
		self::assertSame( 'Webhook receiver', $result['items'][0]['label'] );
		self::assertSame( 'Not ready to receive webhooks', $result['items'][0]['badge'] );
		self::assertFalse( $result['items'][0]['critical'] );
		self::assertNull( $result['items'][0]['time'] );
		self::assertNull( $result['items'][0]['time_datetime'] );
		self::assertSame( '/gh?panel=push-to-deploy', $result['items'][0]['url'] );
	}

	public function test_multiple_repositories_missing_webhook_secret_group_into_repository_count_tile(): void {
		$packages = array();
		for ( $i = 1; $i <= 6; ++$i ) {
			$packages[] = $this->package( 'gh', 'owner/auto-repo-' . $i, (string) ( 100 + $i ), PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		}

		$result = $this->overview_attention(
			$packages,
			profiles: array(),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 1, $result['total'] );
		self::assertCount( 1, $result['items'] );
		self::assertSame( 'GitHub: 6 repositories', $result['items'][0]['label'] );
		self::assertSame( 'No webhook secret', $result['items'][0]['badge'] );
		self::assertTrue( $result['items'][0]['critical'] );
		self::assertNull( $result['items'][0]['time'] );
		self::assertSame( '/gh?panel=repositories', $result['items'][0]['url'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bootstrap_container_resolves_dashboard_with_webhook_readiness_for_overview(): void {
		require_once __DIR__ . '/DevelopmentEnvironmentDetectorWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		if ( ! defined( 'ABSPATH' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress ABSPATH constant in isolated bootstrap test.
			define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		}
		$_GET                                     = array(
			'page' => 'ran-booster',
			'tab'  => 'overview',
		);
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated bootstrap test supplies WordPress's global database prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		$container = new CoreContainer();
		$booster   = new Booster( $container );
		$database  = $this->createStub( Database::class );
		$package   = $this->package( 'gh', 'owner/bootstrap-auto', '501', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$plugins   = $this->plugins( array( $package ) );
		$themes    = $this->themes( array() );

		$secrets_path = sys_get_temp_dir() . '/ran-booster-overview-bootstrap-' . bin2hex( random_bytes( 8 ) ) . '.php';
		try {
			( new BoosterServiceProvider() )->register( $container, $booster, ( require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );
			$container->bind(
				SecretsFile::class,
				new SecretsFile(
					$secrets_path,
					array(),
					\RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create(),
					new \RAN\Tests\Secrets\InMemorySiteKeyStore( $secrets_path )
				)
			);
			$container->bind( Booster::class, $booster );
			$container->bind( Database::class, $database );
			$container->bind( PluginRepository::class, $plugins );
			$container->bind( ThemeRepository::class, $themes );
			$core_policy = \RAN\WordPress\CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '1.0.0-beta.52' );
			$container->bind(
				\RAN\Troubleshooting\CoreSelfUpdateStatus::class,
				new \RAN\Troubleshooting\CoreSelfUpdateStatus(
					static fn (): \RAN\WordPress\CoreSelfUpdatePolicy => $core_policy,
					null
				)
			);
			$add_on_registry = new \RAN\Admin\AdminAddOnRegistry( 17 );
			$add_on_registry->seal();
			$container->bind( \RAN\Admin\AdminAddOnRegistry::class, $add_on_registry );
			$container->bind( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class, new \RAN\Admin\CoreSelfUpdateDevelopmentNotice( $core_policy ) );
			$container->make( \RAN\RepositoryProvider\ProviderRegistry::class )->seal();

			// Resolve Dashboard strictly through CoreContainer reflection with zero manual injection.
			$dashboard = $container->make( Dashboard::class );
			self::assertInstanceOf( Dashboard::class, $dashboard );
			ob_start();
			$dashboard->get_index();
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'GitHub: owner/bootstrap-auto', $html );
			self::assertStringContainsString( 'No webhook secret', $html );
			self::assertStringContainsString( 'panel=repositories', $html );
			self::assertStringContainsString( 'repository=501', $html );
			self::assertStringNotContainsString( 'repository_view', $html );
		} finally {
			unset( $_GET['page'], $_GET['tab'], $GLOBALS['wpdb'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_silence_missing_verification_and_stale_timestamps_never_raise_attention(): void {
		$package  = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$profiles = array(
			'wh_0123456789abcdef01234567' => array(
				'scope'        => 'repository',
				'authority_id' => '101',
				'target'       => 'owner/auto-repo',
				'configured'   => true,
			),
		);

		// Readable secret, no push / no last_verified_at yet -> 0 attention items.
		$unverified = $this->overview_attention(
			array( $package ),
			profiles: $profiles,
			states: array(),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		self::assertSame( 0, $unverified['total'] );

		// Readable secret, very old last_verified_at -> still 0 attention items (no age rule).
		$stale = $this->overview_attention(
			array( $package ),
			profiles: $profiles,
			states: array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2020-01-01T00:00:00Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		self::assertSame( 0, $stale['total'] );
	}

	public function test_manual_disabled_and_release_packages_never_raise_webhook_attention(): void {
		$packages = array(
			$this->package( 'gh', 'owner/manual', '101', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
			$this->package( 'gh', 'owner/disabled', '102', PackageSource::BRANCH, DeploymentPolicy::DISABLED ),
			$this->package( 'gh', 'owner/release', '103', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC ),
		);

		// Even with broken storage AND local HTTP callback URL, non-Automatic-Branch packages raise nothing.
		$result = $this->overview_attention(
			$packages,
			profiles: null,
			callback_url: 'http://localhost/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 0, $result['total'] );
	}

	public function test_missing_and_conflicting_repository_ids_raise_derived_attention_by_shared_key_rule(): void {
		$packages = array(
			$this->package( 'gh', 'Owner/Conflict/', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
			$this->package( 'gh', 'owner/conflict', '202', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
			$this->package( 'gh', 'owner/missing-id', ' ', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
		);

		$result = $this->overview_attention(
			$packages,
			profiles: array(),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 2, $result['total'] );
		// Critical Automatic Branch conflict sorts first.
		self::assertSame( 'Repository ID conflict', $result['items'][0]['badge'] );
		self::assertTrue( $result['items'][0]['critical'] );
		self::assertStringContainsString( '#' . RepositoryTableRenderer::anchor( '101' ), $result['items'][0]['url'] );
		// Manual missing-ID is a non-critical warning linking to Repositories.
		self::assertSame( 'No repository ID', $result['items'][1]['badge'] );
		self::assertFalse( $result['items'][1]['critical'] );
		self::assertSame( '/gh?panel=repositories', $result['items'][1]['url'] );
	}

	public function test_connections_verified_count_and_overview_share_one_stateless_evaluator(): void {
		$package   = $this->package( 'gh', 'owner/shared', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$readiness = $this->readiness(
			array( $package ),
			profiles: array(
				'wh_0123456789abcdef01234567' => array(
					'scope'        => 'repository',
					'authority_id' => '101',
					'target'       => 'owner/shared',
					'configured'   => true,
				),
			),
			states: array(),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		$projection = $readiness->evaluate( 'gh' );
		// Secret exists without last_verified_at: Connections counts 0 verified, Overview raises 0 attention items.
		self::assertFalse( $projection['repositories'][0]['verified'] );
		$attention = WebhookReadiness::overview_attention_items( $projection, 'GitHub', '/gh', '/settings#ran-booster-storage' );
		self::assertSame( array(), $attention );

		// Same repository with last_verified_at recorded: Connections counts 1 verified, Overview still 0 attention items.
		$verified_readiness  = $this->readiness(
			array( $package ),
			profiles: array(
				'wh_0123456789abcdef01234567' => array(
					'scope'        => 'repository',
					'authority_id' => '101',
					'target'       => 'owner/shared',
					'configured'   => true,
				),
			),
			states: array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-12-04T12:00:00Z',
					'last_verified_secret_id' => 'wh_0123456789abcdef01234567',
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		$verified_projection = $verified_readiness->evaluate( 'gh' );
		self::assertTrue( $verified_projection['repositories'][0]['verified'] );
		self::assertSame( 'wh_0123456789abcdef01234567', $verified_projection['repositories'][0]['last_verified_secret_id'] );
		self::assertSame( array(), WebhookReadiness::overview_attention_items( $verified_projection, 'GitHub', '/gh', '/settings#ran-booster-storage' ) );

		// Same repository with last_verified_at recorded BUT no readable secret: NOT verified on Connections AND flagged on Overview!
		$secret_missing_readiness  = $this->readiness(
			array( $package ),
			profiles: array(),
			states: array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-12-04T12:00:00Z',
					'last_verified_secret_id' => 'wh_0123456789abcdef01234567',
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		$secret_missing_projection = $secret_missing_readiness->evaluate( 'gh' );
		self::assertFalse( $secret_missing_projection['repositories'][0]['verified'] );
		$missing_attention = WebhookReadiness::overview_attention_items( $secret_missing_projection, 'GitHub', '/gh', '/settings#ran-booster-storage' );
		self::assertCount( 1, $missing_attention );
		self::assertSame( 'No webhook secret', $missing_attention[0]['badge'] );
	}

	/**
	 * @param list<Package>                                   $packages
	 * @param array<string, array<string, mixed>>|null        $profiles Null simulates unavailable/unreadable secrets storage.
	 * @param array<string, array<string, mixed>>             $states
	 * @return array<string, mixed>
	 */
	private function overview_attention( array $packages, ?array $profiles, array $states = array(), string $callback_url = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh' ): array {
		$plugins   = $this->plugins( $packages );
		$themes    = $this->themes( array() );
		$readiness = $this->readiness( $packages, $profiles, $states, $callback_url, $plugins, $themes );

		return ( new OnboardingPresenter() )->build_overview(
			$this->tabs(),
			'/install-plugin',
			'/install-theme',
			$plugins,
			$themes,
			null,
			null,
			array(),
			null,
			array(),
			$readiness
		)['attention'];
	}

	/**
	 * @param list<Package>                            $packages
	 * @param array<string, array<string, mixed>>|null $profiles
	 * @param array<string, array<string, mixed>>      $states
	 */
	private function readiness(
		array $packages,
		?array $profiles,
		array $states,
		string $callback_url,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): WebhookReadiness {
		$plugins ??= $this->plugins( $packages );
		$themes  ??= $this->themes( array() );
		$secrets   = $this->createStub( SecretsFile::class );
		if ( null === $profiles ) {
			$secrets->method( 'assert_managed_storage_ready' )->willThrowException( new SecretsStorageUnavailable( 'Unavailable.' ) );
			$secrets->method( 'webhook_profiles' )->willThrowException( new SecretsStorageUnavailable( 'Unavailable.' ) );
		} else {
			$secrets->method( 'webhook_profiles' )->willReturn( $profiles );
		}
		$database = $this->createStub( Database::class );
		$store    = new WebhookStateStore(
			static fn (): bool => true,
			static fn (): array => array(
				'exists' => array() !== $states,
				'value'  => $states,
			)
		);

		return new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$database,
			static fn (): bool => true,
			static fn (): string => $callback_url,
			$store
		);
	}

	/** @param list<Package> $packages */
	private function plugins( array $packages ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( $packages );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );

		return $plugins;
	}

	/** @param list<Package> $packages */
	private function themes( array $packages ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_booster_themes' )->willReturn( $packages );
		$themes->method( 'all_deployment_themes' )->willReturn( $packages );

		return $themes;
	}

	private function package( string $provider, string $repository, string $id, PackageSource $source, DeploymentPolicy $policy ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_provider_repository_id' )->willReturn( $id );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $repository, $id, 'main', false, null ) );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_identifier' )->willReturn( 'slug/' . preg_replace( '/[^a-z0-9]+/i', '-', $repository ) . '.php' );
		$package->method( 'get_credential_id' )->willReturn( '' );

		return $package;
	}

	/** @return list<array{key: string, label: string, url: string, active: bool, provider: bool}> */
	private function tabs(): array {
		$tabs = array(
			array(
				'key'      => 'gh',
				'label'    => 'GitHub',
				'url'      => '/gh',
				'active'   => false,
				'provider' => true,
			),
		);
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}

		return $tabs;
	}
}
