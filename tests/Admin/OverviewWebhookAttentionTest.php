<?php
/**
 * Unit and isolated bootstrap tests for Overview webhook attention and stateless readiness projection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Webhook\WebhookStateStore;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class OverviewWebhookAttentionTest extends TestCase {
	use AssertsMarkupStrings;

	private const string CALLBACK_GH = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh';
	private const string SECRET_GH   = 'wh_0123456789abcdef01234567';
	private const string SECRET_BB   = 'wh_fedcba9876543210fedcba98';

	public function test_webhook_attention_projection_rules_grouping_and_non_triggering_states(): void {
		$auto = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );

		// Missing signing secret -> critical attention linking to repository detail without repository_view.
		$missing = $this->assert_single_attention_item( $this->overview_attention( array( $auto ), profiles: array() ), 'GitHub: owner/auto-repo', 'No webhook secret', true );
		self::assert_contains_all( $missing['url'], array( 'panel=repositories', 'repository=101' ) );
		self::assertStringNotContainsString( 'repository_view', $missing['url'] );

		// Unavailable secret storage -> critical attention linking to Settings storage anchor.
		$unavail = $this->assert_single_attention_item( $this->overview_attention( array( $auto ), profiles: null ), 'Webhook secrets are unavailable', 'Webhook secret unavailable', true );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $unavail['url'] );

		// Multiple repositories missing secret -> grouped count tile linking to Repositories panel.
		$six     = array_map( fn ( int $i ): Package => $this->package( 'gh', 'owner/auto-repo-' . $i, (string) ( 100 + $i ), PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ), range( 1, 6 ) );
		$grouped = $this->assert_single_attention_item( $this->overview_attention( $six, profiles: array() ), 'GitHub: 6 repositories', 'No webhook secret', true );
		self::assertSame( '/gh?panel=repositories', $grouped['url'] );

		// Silence, missing verification, and stale timestamps never raise attention.
		$profiles = array( self::SECRET_GH => $this->webhook_profile( '101', 'owner/auto-repo' ) );
		self::assertSame( 0, $this->overview_attention( array( $auto ), profiles: $profiles )['total'] );
		self::assertSame( 0, $this->overview_attention( array( $auto ), profiles: $profiles, states: array( 'gh:101' => $this->webhook_state( '2020-01-01T00:00:00Z' ) ) )['total'] );

		// Manual, disabled, and release packages never raise webhook attention even with broken storage and local HTTP callback.
		$non_auto = array(
			$this->package( 'gh', 'owner/manual', '101', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
			$this->package( 'gh', 'owner/disabled', '102', PackageSource::BRANCH, DeploymentPolicy::DISABLED ),
			$this->package( 'gh', 'owner/release', '103', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC ),
		);
		self::assertSame( 0, $this->overview_attention( $non_auto, profiles: null, callback_url: 'http://localhost/wp-json/ran-booster/v1/webhooks/gh' )['total'] );

		// Conflicting and missing repository IDs sort critical Automatic Branch conflicts first.
		$id_result = $this->overview_attention(
			array(
				$this->package( 'gh', 'Owner/Conflict/', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
				$this->package( 'gh', 'owner/conflict', '202', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
				$this->package( 'gh', 'owner/missing-id', ' ', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
			),
			profiles: array()
		);
		self::assertSame( 2, $id_result['total'] );
		self::assertSame( 'Repository ID conflict', $id_result['items'][0]['badge'] );
		self::assertTrue( $id_result['items'][0]['critical'] );
		self::assertStringContainsString( '#' . RepositoryTableRenderer::anchor( '101' ), $id_result['items'][0]['url'] );
		self::assertSame( 'No repository ID', $id_result['items'][1]['badge'] );
		self::assertFalse( $id_result['items'][1]['critical'] );
		self::assertSame( '/gh?panel=repositories', $id_result['items'][1]['url'] );
	}

	public function test_unconfigured_storage_and_unready_receiver_deduplicate_across_providers_and_respect_multisite(): void {
		$packages = array(
			$this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
			$this->package( 'bb', 'workspace/auto-bb', '202', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
		);
		$plugins  = $this->plugins( $packages );
		$themes   = $this->themes( array() );
		$tabs     = $this->tabs( include_bitbucket: true );

		// Unready site receiver deduplicates once across providers as non-critical linking to push-to-deploy.
		$receiver = $this->assert_single_attention_item(
			$this->build_overview_attention(
				$this->readiness(
					$packages,
					profiles: fn ( string $provider ): array => 'gh' === $provider
						? array( self::SECRET_GH => $this->webhook_profile( '101', 'owner/auto-repo' ) )
						: array( self::SECRET_BB => $this->webhook_profile( '202', 'workspace/auto-bb' ) ),
					states: array(),
					callback_url: static fn ( string $provider ): string => 'http://site.local/wp-json/ran-booster/v1/webhooks/' . $provider,
					plugins: $plugins,
					themes: $themes
				),
				$tabs,
				$plugins,
				$themes
			),
			'Webhook receiver',
			'Not ready to receive webhooks',
			false
		);
		self::assertNull( $receiver['time_datetime'] );
		self::assertSame( '/gh?panel=push-to-deploy', $receiver['url'] );

		// Unconfigured storage with DISALLOW_FILE_MODS deduplicates and switches URL for multisite.
		$prev_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$prev_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$prev_multisite = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = false;
			$GLOBALS['ran_booster_package_view_multisite']           = false;

			$provisioner = new class() extends SecretsStorageProvisioner {
				public function status(): SecretsStorageProvisioningResult {
					return SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' );
				}
			};
			$readiness   = $this->readiness(
				$packages,
				profiles: array(),
				states: array(),
				callback_url: static fn ( string $provider ): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/' . $provider,
				plugins: $plugins,
				themes: $themes,
				provisioner: $provisioner,
				storage_error: new SecretsStorageUnavailable( 'Path not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED )
			);

			$single = $this->assert_single_attention_item( $this->build_overview_attention( $readiness, $tabs, $plugins, $themes ), 'Secure credential storage is not set up yet', 'Storage setup required', true );
			self::assertSame( 'webhook', $single['type'] );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $single['url'] );

			$GLOBALS['ran_booster_package_view_multisite'] = true;
			$multi = $this->assert_single_attention_item( $this->build_overview_attention( $readiness, $tabs, $plugins, $themes ), 'Secure credential storage is not set up yet', 'Storage setup required', true );
			self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', $multi['url'] );
		} finally {
			if ( null === $prev_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $prev_file_mods;
			}
			if ( null === $prev_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $prev_diag;
			}
			if ( null === $prev_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $prev_multisite;
			}
		}
	}

	public function test_connections_verified_count_and_overview_share_one_stateless_evaluator(): void {
		$package        = $this->package( 'gh', 'owner/shared', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$profiles       = array( self::SECRET_GH => $this->webhook_profile( '101', 'owner/shared' ) );
		$verified_state = array( 'gh:101' => $this->webhook_state( '2026-12-04T12:00:00Z', self::SECRET_GH ) );

		foreach ( array(
			'secret without verification' => array( $profiles, array(), false, null, null ),
			'secret with verification'    => array( $profiles, $verified_state, true, self::SECRET_GH, null ),
			'verified without secret'     => array( array(), $verified_state, false, null, 'No webhook secret' ),
		) as $case => list( $case_profiles, $case_states, $expected_verified, $expected_secret_id, $expected_badge ) ) {
			$projection = $this->readiness( array( $package ), $case_profiles, $case_states, self::CALLBACK_GH )->evaluate( 'gh' );
			self::assertSame( $expected_verified, $projection['repositories'][0]['verified'], $case );
			if ( null !== $expected_secret_id ) {
				self::assertSame( $expected_secret_id, $projection['repositories'][0]['last_verified_secret_id'], $case );
			}
			$attention = WebhookReadiness::overview_attention_items( $projection, 'GitHub', '/gh', '/settings#ran-booster-storage' );
			self::assertSame( null === $expected_badge ? array() : array( $expected_badge ), array_column( $attention, 'badge' ), $case );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bootstrap_container_resolves_dashboard_with_webhook_readiness_for_overview(): void {
		require_once __DIR__ . '/DevelopmentEnvironmentDetectorWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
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

		$container    = new CoreContainer();
		$booster      = new Booster( $container );
		$package      = $this->package( 'gh', 'owner/bootstrap-auto', '501', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$secrets_path = sys_get_temp_dir() . '/ran-booster-overview-bootstrap-' . bin2hex( random_bytes( 8 ) ) . '.php';
		try {
			( new BoosterServiceProvider() )->register( $container, $booster, ( require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );
			$container->bind( SecretsFile::class, new SecretsFile( $secrets_path, array(), \RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( $secrets_path ) ) );
			$container->bind( Booster::class, $booster );
			$container->bind( Database::class, $this->createStub( Database::class ) );
			$container->bind( PluginRepository::class, $this->plugins( array( $package ) ) );
			$container->bind( ThemeRepository::class, $this->themes( array() ) );
			$core_policy = \RAN\WordPress\CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '1.0.0-beta.52' );
			$container->bind( \RAN\Troubleshooting\CoreSelfUpdateStatus::class, new \RAN\Troubleshooting\CoreSelfUpdateStatus( static fn (): \RAN\WordPress\CoreSelfUpdatePolicy => $core_policy, null ) );
			$add_on_registry = new \RAN\Admin\AdminAddOnRegistry( 17 );
			$add_on_registry->seal();
			$container->bind( \RAN\Admin\AdminAddOnRegistry::class, $add_on_registry );
			$container->bind( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class, new \RAN\Admin\CoreSelfUpdateDevelopmentNotice( $core_policy ) );
			$container->make( \RAN\RepositoryProvider\ProviderRegistry::class )->seal();

			$dashboard = $container->make( Dashboard::class );
			self::assertInstanceOf( Dashboard::class, $dashboard );
			ob_start();
			$dashboard->get_index();
			$html = (string) ob_get_clean();
			self::assert_contains_all( $html, array( 'GitHub: owner/bootstrap-auto', 'No webhook secret', 'panel=repositories', 'repository=501' ) );
			self::assertStringNotContainsString( 'repository_view', $html );
		} finally {
			unset( $_GET['page'], $_GET['tab'], $GLOBALS['wpdb'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	/**
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private function assert_single_attention_item( array $result, string $label, string $badge, bool $critical ): array {
		self::assertSame( 1, $result['total'] );
		$item = $result['items'][0];
		self::assertSame( $label, $item['label'] );
		self::assertSame( $badge, $item['badge'] );
		self::assertSame( $critical, $item['critical'] );
		self::assertNull( $item['time'] );
		return $item;
	}

	/**
	 * @param list<Package>                            $packages
	 * @param array<string, array<string, mixed>>|null $profiles
	 * @param array<string, array<string, mixed>>      $states
	 * @return array<string, mixed>
	 */
	private function overview_attention( array $packages, ?array $profiles, array $states = array(), string $callback_url = self::CALLBACK_GH ): array {
		$plugins   = $this->plugins( $packages );
		$themes    = $this->themes( array() );
		$readiness = $this->readiness( $packages, $profiles, $states, $callback_url, $plugins, $themes );
		return $this->build_overview_attention( $readiness, $this->tabs(), $plugins, $themes );
	}

	/**
	 * @param list<array{key: string, label: string, url: string, active: bool, provider: bool}> $tabs
	 * @return array<string, mixed>
	 */
	private function build_overview_attention( WebhookReadiness $readiness, array $tabs, PluginRepository $plugins, ThemeRepository $themes ): array {
		return ( new OnboardingPresenter( $readiness ) )->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins, $themes, null )['attention'];
	}

	/**
	 * @param list<Package>                                                                                  $packages
	 * @param callable(string): array<string, array<string, mixed>>|array<string, array<string, mixed>>|null $profiles
	 * @param array<string, array<string, mixed>>                                                            $states
	 * @param callable(string): string|string                                                                $callback_url
	 */
	private function readiness(
		array $packages,
		callable|array|null $profiles,
		array $states,
		callable|string $callback_url,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?SecretsStorageProvisioner $provisioner = null,
		?SecretsStorageUnavailable $storage_error = null
	): WebhookReadiness {
		$plugins ??= $this->plugins( $packages );
		$themes  ??= $this->themes( array() );
		$secrets   = $this->createStub( SecretsFile::class );
		if ( null !== $storage_error ) {
			$secrets->method( 'assert_managed_storage_ready' )->willThrowException( $storage_error );
		}
		if ( null === $profiles ) {
			$secrets->method( 'assert_managed_storage_ready' )->willThrowException( new SecretsStorageUnavailable( 'Unavailable.' ) );
			$secrets->method( 'webhook_profiles' )->willThrowException( new SecretsStorageUnavailable( 'Unavailable.' ) );
		} elseif ( is_callable( $profiles ) ) {
			$secrets->method( 'webhook_profiles' )->willReturnCallback( $profiles );
		} else {
			$secrets->method( 'webhook_profiles' )->willReturn( $profiles );
		}

		return new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$this->createStub( Database::class ),
			static fn (): bool => true,
			is_callable( $callback_url ) ? $callback_url : static fn (): string => $callback_url,
			new WebhookStateStore(
				static fn (): bool => true,
				static fn (): array => array(
					'exists' => array() !== $states,
					'value'  => $states,
				)
			),
			$provisioner
		);
	}

	/** @return array<string, mixed> */
	private function webhook_profile( string $authority_id, string $target ): array {
		return array(
			'scope'        => 'repository',
			'authority_id' => $authority_id,
			'target'       => $target,
			'configured'   => true,
		);
	}

	/** @return array<string, mixed> */
	private function webhook_state( string $last_verified_at, ?string $secret_id = null ): array {
		return array(
			'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
			'last_verified_at'        => $last_verified_at,
			'last_verified_secret_id' => $secret_id,
			'created_secret_id'       => null,
			'created_secret_revision' => null,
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
	private function tabs( bool $include_bitbucket = false ): array {
		$keys = array_merge( array( 'gh' ), $include_bitbucket ? array( 'bb' ) : array(), array( 'portability', 'documentation', 'troubleshooting' ) );
		return array_map(
			static fn ( string $key ): array => array(
				'key'      => $key,
				'label'    => 'gh' === $key ? 'GitHub' : ( 'bb' === $key ? 'Bitbucket' : $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => in_array( $key, array( 'gh', 'bb' ), true ),
			),
			$keys
		);
	}
}
