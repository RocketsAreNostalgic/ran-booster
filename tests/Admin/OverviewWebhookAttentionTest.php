<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once __DIR__ . '/AdminViewWordPressFunctions.php';

final class OverviewWebhookAttentionTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle hook.
	protected function tearDown(): void {
		OnboardingPresenter::use_webhook_readiness( null );
	}

	public function test_automatic_branch_repository_without_signing_secret_raises_critical_attention(): void {
		$package = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$result  = $this->overview_attention(
			array( $package ),
			profiles: array(),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 1, $result['total'] );
		self::assertSame( 'GitHub: owner/auto-repo', $result['items'][0]['label'] );
		self::assertSame( 'No signing secret', $result['items'][0]['badge'] );
		self::assertTrue( $result['items'][0]['critical'] );
		self::assertStringContainsString( 'panel=repositories', $result['items'][0]['url'] );
		self::assertStringContainsString( 'repository=101', $result['items'][0]['url'] );
		self::assertStringContainsString( 'repository_view=branch', $result['items'][0]['url'] );
	}

	public function test_unavailable_secret_storage_raises_critical_attention_linking_to_settings(): void {
		$package = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$result  = $this->overview_attention(
			array( $package ),
			profiles: null,
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 1, $result['total'] );
		self::assertSame( 'Webhook signing secrets are unavailable', $result['items'][0]['label'] );
		self::assertSame( 'Signing secret unavailable', $result['items'][0]['badge'] );
		self::assertTrue( $result['items'][0]['critical'] );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $result['items'][0]['url'] );
	}

	public function test_unready_site_receiver_raises_non_critical_row_linking_to_push_readiness(): void {
		$package = $this->package( 'gh', 'owner/auto-repo', '101', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$result  = $this->overview_attention(
			array( $package ),
			profiles: array(
				'wh_0123456789abcdef01234567' => array(
					'scope'        => 'repository',
					'authority_id' => '101',
					'target'       => 'owner/auto-repo',
					'configured'   => true,
				),
			),
			callback_url: 'http://site.local/wp-json/ran-booster/v1/webhooks/gh'
		);

		self::assertSame( 1, $result['total'] );
		self::assertSame( 'GitHub: Webhook receiver needs a public HTTPS address', $result['items'][0]['label'] );
		self::assertSame( 'Not ready', $result['items'][0]['badge'] );
		self::assertFalse( $result['items'][0]['critical'] );
		self::assertSame( '/gh?panel=status', $result['items'][0]['url'] );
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
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			callback_url: 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		$verified_projection = $verified_readiness->evaluate( 'gh' );
		self::assertTrue( $verified_projection['repositories'][0]['verified'] );
		self::assertSame( array(), WebhookReadiness::overview_attention_items( $verified_projection, 'GitHub', '/gh', '/settings#ran-booster-storage' ) );

		// Same repository with last_verified_at recorded BUT no readable secret: NOT verified on Connections AND flagged on Overview!
		$secret_missing_readiness  = $this->readiness(
			array( $package ),
			profiles: array(),
			states: array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-12-04T12:00:00Z',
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
		self::assertSame( 'No signing secret', $missing_attention[0]['badge'] );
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
