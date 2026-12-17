<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\BoosterGitHubProvider\V1\WebhookNormalizer as GitHubWebhookNormalizer;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookProcessor;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionClass;


/** Which signed pushes match a package, and the reason recorded when none does. */
final class UnmatchedPushTest extends TestCase {

	private const SECRET = 'unmatched-push-test-webhook-secret-01';

	public function test_matched_packages_are_unchanged_and_the_closest_rejection_is_named(): void {
		$event = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', 'R_example', 'main', str_repeat( 'a', 40 ), 'delivery-one' );
		foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
			foreach ( DeploymentPolicy::cases() as $policy ) {
				foreach ( array( 'gh', 'bb' ) as $provider ) {
					foreach ( array( 'owner/example', 'owner/other' ) as $repository ) {
						foreach ( array( 'main', 'develop' ) as $branch ) {
							foreach ( array( 'R_example', 'R_other' ) as $repository_id ) {
								foreach ( array( 'example/example.php', PackageMutationGuard::BOOSTER_PLUGIN_FILE ) as $file ) {
									$package = $this->package( $file, $source, $policy, new ManagedRepository( $provider, $repository, $repository_id, $branch ) );
									// Candidates match on provider + immutable repository ID + normalized locator; ID-only drift reports repository_renamed, and locator-only drift rejects recreated-repo ID mismatches.
									$matched = PackageSource::BRANCH === $source && $policy->allows_webhook_mutation() && ! PackageMutationGuard::is_booster_plugin_file( $file )
										&& 'gh' === $provider && 'main' === $branch && 'R_example' === $repository_id && 'owner/example' === $repository;
									$reason  = match ( true ) {
										PackageMutationGuard::BOOSTER_PLUGIN_FILE === $file || 'gh' !== $provider || ( 'R_example' !== $repository_id && 'owner/example' !== $repository ) => 'no_candidate',
										PackageSource::BRANCH !== $source => 'release_source',
										! $policy->allows_webhook_mutation() => 'policy_not_automatic',
										'main' !== $branch => 'branch_mismatch',
										'R_example' !== $repository_id => 'repository_id_mismatch',
										default => 'repository_renamed',
									};
									list( $count, $actual ) = $this->match( array( $package ), $event );
									$case                   = implode( ' ', array( $source->value, $policy->value, $provider, $repository, $branch, $repository_id, $file ) );
									self::assertSame( $matched ? 1 : 0, $count, $case );
									if ( ! $matched ) {
										self::assertSame( $reason, $actual, $case );
									}
								}
							}
						}
					}
				}
			}
		}

		// Among several candidates the one that passed the most checks names the reason.
		$repository = new ManagedRepository( 'gh', 'owner/example', 'R_example', 'develop' );
		$candidates = array(
			$this->package( 'release/release.php', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, $repository ),
			$this->package( 'branch/branch.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, $repository ),
			$this->package( 'manual/manual.php', PackageSource::BRANCH, DeploymentPolicy::MANUAL, $repository ),
		);
		self::assertSame( array( 0, 'branch_mismatch' ), $this->match( $candidates, $event ) );
		self::assertSame( array( 0, 'no_candidate' ), $this->match( array(), $event ) );
	}

	public function test_renamed_repository_reports_rename_guidance_while_unchanged_locator_matches_and_mismatched_id_is_rejected(): void {
		$event = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/renamed-repo', 'R_immutable_42', 'main', str_repeat( 'a', 40 ), 'delivery-rename' );

		// Same provider + unchanged immutable repository ID + changed locator refuses deployment with explicit rename guidance.
		$renamed = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/original-repo', 'R_immutable_42', 'main' ) );
		self::assertSame( array( 0, 'repository_renamed' ), $this->match( array( $renamed ), $event ) );

		// Same provider + unchanged immutable repository ID + matching locator continues to match.
		$unchanged = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/renamed-repo', 'R_immutable_42', 'main' ) );
		self::assertSame( 1, $this->match( array( $unchanged ), $event )[0] );

		// Renamed repository on another branch reports branch_mismatch instead of silent no_candidate.
		$renamed_other_branch = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/original-repo', 'R_immutable_42', 'develop' ) );
		self::assertSame( array( 0, 'branch_mismatch' ), $this->match( array( $renamed_other_branch ), $event ) );

		// Same immutable ID on a different provider never matches across provider boundaries.
		$other_provider = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'bb', 'owner/original-repo', 'R_immutable_42', 'main' ) );
		self::assertSame( array( 0, 'no_candidate' ), $this->match( array( $other_provider ), $event ) );

		// Repo-recreation hijack protection: matching repository name with a different immutable ID must be rejected.
		$recreated = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/renamed-repo', 'R_original_99', 'main' ) );
		self::assertSame( array( 0, 'repository_id_mismatch' ), $this->match( array( $recreated ), $event ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_id_matched_renamed_push_records_guidance_without_mutating_or_queuing_while_same_locator_queues(): void {
		require_once __DIR__ . '/AttemptRepositoryDatabase.php';
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';
		require_once __DIR__ . '/../Support/WordPressTestStubs.php';

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$capture_dir                             = sys_get_temp_dir() . '/ran-booster-rename-capture-' . bin2hex( random_bytes( 8 ) );
		$capture                                 = new TemporaryDebugCapture( $capture_dir );
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		try {
			$token   = 'gh:R_immutable_42:11111111-1111-4111-8111-111111111111';
			$package = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/original-repo', 'R_immutable_42', 'main' ) );
			$package->set_adoption_token( $token );

			$database                                    = new AttemptRepositoryDatabase();
			$database->management['example/example.php'] = $token;
			$database->management_rows['example/example.php'] = array(
				'provider'               => 'gh',
				'provider_repository_id' => 'R_immutable_42',
				'repository'             => 'owner/original-repo',
				'branch'                 => 'main',
				'private'                => 0,
				'credential_id'          => null,
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => 'branch',
				'source_revision'        => 1,
			);
			$activity = new ActivityConnection();
			$attempts = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ), activity: new ActivityStore( $activity, 'wp_ran_booster_activity' ) );
			$plugins  = $this->createMock( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
			$plugins->expects( self::never() )->method( 'edit_plugin' );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$normalizer = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
			$provider   = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
			self::assertInstanceOf( RepositoryProvider::class, $provider );
			$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
			$provider->method( 'get_webhook_policy' )->willReturn( $normalizer->get_webhook_policy() );
			$coordinator = new DeploymentCoordinator(
				$attempts,
				$plugins,
				$themes,
				new ProviderRegistry( array( $provider ) ),
				new WordPressWorkerWakeup( $attempts ),
				sys_get_temp_dir() . '/ran-booster-rename-maintenance',
				$this->createStub( WordPressUpdaterLock::class )
			);

			// 1. Verified push with matching immutable ID and changed locator skips without mutating or queuing.
			$renamed_event = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/renamed-private', 'R_immutable_42', 'main', str_repeat( 'a', 40 ), 'delivery-renamed-1' );
			$admission     = $coordinator->accept_webhook( array( $renamed_event ), hash( 'sha256', 'signed-renamed-push' ) );
			self::assertSame( 'accepted', $admission['status'] );
			self::assertSame( 0, $admission['accepted_targets'] );
			self::assertSame( 'not_required', $admission['runner_status'] );
			self::assertSame( 'owner/original-repo', (string) $package->get_repository() );
			self::assertCount( 1, $database->rows );
			self::assertSame( 'delivery', $database->rows[0]['package_type'] );
			self::assertSame( 'no_change', $database->rows[0]['outcome_code'] );
			self::assertCount( 1, $activity->inserted );
			self::assertSame( 'webhook.push', $activity->inserted[0]['operation'] );
			$complete = $activity->prepared[ count( $activity->prepared ) - 1 ];
			self::assertSame( array( 'skipped', 'webhook.unmatched.repository_renamed' ), array_slice( $complete['args'], 0, 2 ) );
			$log_lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertSame( array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"repository_renamed"}' ), $log_lines );
			self::assertStringNotContainsString( 'renamed-private', implode( "\n", $log_lines ) );

			// 2. Verified push with matching immutable ID and same normalized locator queues normally.
			$matching_event = new PushEvent( ProviderCode::parse( 'gh' ), 'Owner/Original-Repo', 'R_immutable_42', 'main', str_repeat( 'b', 40 ), 'delivery-same-2' );
			$queued         = $coordinator->accept_webhook( array( $matching_event ), hash( 'sha256', 'signed-same-push' ) );
			self::assertSame( 'accepted', $queued['status'] );
			self::assertSame( 1, $queued['accepted_targets'] );
			$claimed = $attempts->claim_next();
			self::assertNotNull( $claimed );
			self::assertSame( 'owner/original-repo', $claimed->get_request()->repository );
		} finally {
			BoosterLogger::configure_capture( null );
			$capture->delete();
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_mixed_delivery_queues_current_locator_package_and_records_rename_guidance_for_stale_package(): void {
		require_once __DIR__ . '/AttemptRepositoryDatabase.php';
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';
		require_once __DIR__ . '/../Support/WordPressTestStubs.php';

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$capture_dir                             = sys_get_temp_dir() . '/ran-booster-mixed-rename-capture-' . bin2hex( random_bytes( 8 ) );
		$capture                                 = new TemporaryDebugCapture( $capture_dir );
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		try {
			$current_token = 'gh:R_immutable_42:11111111-1111-4111-8111-111111111111';
			$stale_token   = 'gh:R_immutable_42:22222222-2222-4222-8222-222222222222';
			$current       = $this->package( 'current/current.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/renamed-repo', 'R_immutable_42', 'main' ) );
			$current->set_adoption_token( $current_token );
			$stale = $this->package( 'stale/stale.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/original-repo', 'R_immutable_42', 'main' ) );
			$stale->set_adoption_token( $stale_token );

			$database                                    = new AttemptRepositoryDatabase();
			$database->management['current/current.php'] = $current_token;
			$database->management_rows['current/current.php'] = array(
				'provider'               => 'gh',
				'provider_repository_id' => 'R_immutable_42',
				'repository'             => 'owner/renamed-repo',
				'branch'                 => 'main',
				'private'                => 0,
				'credential_id'          => null,
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => 'branch',
				'source_revision'        => 1,
			);
			$activity = new ActivityConnection();
			$attempts = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ), activity: new ActivityStore( $activity, 'wp_ran_booster_activity' ) );
			$plugins  = $this->createMock( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( $current, $stale ) );
			$plugins->expects( self::never() )->method( 'edit_plugin' );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$normalizer = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
			$provider   = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
			self::assertInstanceOf( RepositoryProvider::class, $provider );
			$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
			$provider->method( 'get_webhook_policy' )->willReturn( $normalizer->get_webhook_policy() );
			$coordinator = new DeploymentCoordinator(
				$attempts,
				$plugins,
				$themes,
				new ProviderRegistry( array( $provider ) ),
				new WordPressWorkerWakeup( $attempts ),
				sys_get_temp_dir() . '/ran-booster-mixed-rename-maintenance',
				$this->createStub( WordPressUpdaterLock::class )
			);

			$event     = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/renamed-repo', 'R_immutable_42', 'main', str_repeat( 'c', 40 ), 'delivery-mixed-1' );
			$digest    = hash( 'sha256', 'signed-mixed-push' );
			$admission = $coordinator->accept_webhook( array( $event ), $digest );
			self::assertSame( 'accepted', $admission['status'] );
			self::assertSame( 1, $admission['accepted_targets'] );
			self::assertSame( 'owner/original-repo', (string) $stale->get_repository() );

			$operations = array_column( $activity->inserted, 'operation' );
			self::assertSame( array( 'update', 'webhook.push' ), $operations );
			$complete = $activity->prepared[ count( $activity->prepared ) - 1 ];
			self::assertSame( array( 'skipped', 'webhook.unmatched.repository_renamed' ), array_slice( $complete['args'], 0, 2 ) );
			$skip_lines = array_values( array_filter( array_column( $capture->snapshot()['entries'], 'line' ), static fn ( string $line ): bool => str_contains( $line, 'repository_renamed' ) ) );
			self::assertSame( array( '[ran-booster] webhook target skipped (repository_renamed) {"provider":"gh","reason":"repository_renamed","source":"webhook"}' ), $skip_lines );
			self::assertStringNotContainsString( 'original-repo', implode( "\n", $skip_lines ) );
			self::assertStringNotContainsString( 'renamed-repo', implode( "\n", $skip_lines ) );

			$claimed = $attempts->claim_next();
			self::assertNotNull( $claimed );
			self::assertSame( 'current', $claimed->safe_data()['package_slug'] );
			self::assertSame( 'owner/renamed-repo', $claimed->get_request()->repository );

			// Replaying the same mixed delivery does not record a second rename observation.
			$inserted_before_replay = count( $activity->inserted );
			$replay                 = $coordinator->accept_webhook( array( $event ), $digest );
			self::assertSame( 'duplicate', $replay['status'] );
			self::assertCount( $inserted_before_replay, $activity->inserted );
		} finally {
			BoosterLogger::configure_capture( null );
			$capture->delete();
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_a_push_that_would_deploy_on_a_paused_site_is_recorded_as_paused(): void {
		$event                                        = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', 'R_example', 'main', str_repeat( 'a', 40 ), 'delivery-paused' );
		$matching                                     = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$elsewhere                                    = $this->package( 'other/other.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/example', 'R_example', 'develop' ) );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			self::assertSame( array( 0, 'paused' ), $this->match( array( $matching ), $event ) );
			self::assertSame( array( 0, 'branch_mismatch' ), $this->match( array( $elsewhere ), $event ), 'Paused is named only for a push that would otherwise deploy.' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}
		self::assertSame( 1, $this->match( array( $matching ), $event )[0], 'The same push deploys on a development site.' );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_push_for_a_working_copy_is_unmatched_without_admitting_an_attempt(): void {
		$root = sys_get_temp_dir() . '/ran-booster-push-wc-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable working-copy plugin directory.
		mkdir( $root . '/working/.git', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable clean plugin directory.
		mkdir( $root . '/clean', 0700, true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR for working-copy push test.
		define( 'WP_PLUGIN_DIR', $root );

		try {
			$event   = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', 'R_example', 'main', str_repeat( 'a', 40 ), 'delivery-wc' );
			$working = $this->package( 'working/working.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			$clean   = $this->package( 'clean/clean.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );

			self::assertSame( array( 0, 'working_copy' ), $this->match( array( $working ), $event ) );
			self::assertSame( 1, $this->match( array( $clean ), $event )[0] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable working-copy fixture directories.
			rmdir( $root . '/working/.git' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable working-copy fixture directories.
			rmdir( $root . '/working' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable clean fixture directory.
			rmdir( $root . '/clean' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable plugin root.
			rmdir( $root );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_push_under_disallow_file_mods_records_skipped_at_admission_and_queues_zero_attempts(): void {
		require_once __DIR__ . '/AttemptRepositoryDatabase.php';
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines DISALLOW_FILE_MODS for webhook admission guard test.
		define( 'DISALLOW_FILE_MODS', true );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		try {
			$event     = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', 'R_example', 'main', str_repeat( 'a', 40 ), 'delivery-file-mods' );
			$matching  = $this->package( 'example/example.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			$elsewhere = $this->package( 'other/other.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, new ManagedRepository( 'gh', 'owner/example', 'R_example', 'develop' ) );

			self::assertSame( array( 0, 'file_mods_disabled' ), $this->match( array( $matching ), $event ) );
			self::assertSame( array( 0, 'branch_mismatch' ), $this->match( array( $elsewhere ), $event ), 'file_mods_disabled is named only for a push that would otherwise deploy.' );

			$database = new AttemptRepositoryDatabase();
			$activity = new ActivityConnection();
			$attempts = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ), activity: new ActivityStore( $activity, 'wp_ran_booster_activity' ) );
			$plugins  = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( $matching ) );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
			self::assertInstanceOf( RepositoryProvider::class, $provider );
			$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
			$provider->method( 'get_webhook_policy' )->willReturn( new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-fixture-signature' ) ) );
			$coordinator = new DeploymentCoordinator(
				$attempts,
				$plugins,
				$themes,
				new ProviderRegistry( array( $provider ) ),
				new WordPressWorkerWakeup( $attempts ),
				sys_get_temp_dir() . '/ran-booster-file-mods-maintenance',
				$this->createStub( WordPressUpdaterLock::class )
			);
			$admission   = $coordinator->accept_webhook( array( $event ), hash( 'sha256', 'signed-push' ) );

			self::assertSame( 'accepted', $admission['status'] );
			self::assertSame( 0, $admission['accepted_targets'] );
			self::assertSame( 'not_required', $admission['runner_status'] );
			self::assertNull( $attempts->claim_next() );
			self::assertCount( 1, $database->rows );
			self::assertSame( 'delivery', $database->rows[0]['package_type'] );
			self::assertSame( 'no_change', $database->rows[0]['outcome_code'] );
			self::assertCount( 1, $activity->inserted );
			self::assertSame( 'webhook.push', $activity->inserted[0]['operation'] );
			$complete = $activity->prepared[ count( $activity->prepared ) - 1 ];
			self::assertSame( array( 'skipped', 'webhook.unmatched.file_mods_disabled' ), array_slice( $complete['args'], 0, 2 ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_tag_pushes_branch_deletions_and_other_events_never_reach_admission(): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_materials' )->willReturn(
			array(
				'unmatched-profile' => array(
					'scope'        => 'owner',
					'target'       => 'owner',
					'authority_id' => '',
					'secret'       => self::SECRET,
				),
			)
		);
		$normalizer = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
		$provider   = $this->createMockForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $normalizer->get_webhook_policy() );
		$provider->method( 'normalize_webhook' )->willReturnCallback( static fn ( WebhookRequest $request ) => $normalizer->normalize_webhook( $request ) );
		$registry    = new ProviderRegistry( array( $provider ) );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::once() )->method( 'accept_webhook' )->willReturn(
			array(
				'status'           => 'accepted',
				'correlation_id'   => str_repeat( 'c', 32 ),
				'accepted_targets' => 0,
				'runner_status'    => 'not_required',
			)
		);
		$processor = new WebhookProcessor( $registry, $coordinator, new SignedWebhookVerifier( $secrets ) );
		$push      = static fn ( string $ref, bool $deleted = false ): string => (string) wp_json_encode(
			array(
				'ref'        => $ref,
				'after'      => $deleted ? str_repeat( '0', 40 ) : str_repeat( 'a', 40 ),
				'deleted'    => $deleted,
				'repository' => array(
					'id'        => 4001,
					'full_name' => 'owner/example',
				),
			)
		);
		foreach ( array(
			'tag push'        => array( 'push', $push( 'refs/tags/v1.0.0' ), 202 ),
			'branch deletion' => array( 'push', $push( 'refs/heads/main', true ), 202 ),
			'other event'     => array( 'issues', '{"action":"opened"}', 202 ),
			'branch push'     => array( 'push', $push( 'refs/heads/main' ), 202 ),
		) as $case => list( $event, $body, $status ) ) {
			$headers  = array(
				'X-GitHub-Event'      => $event,
				'X-GitHub-Delivery'   => 'delivery-' . md5( $case ),
				'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, self::SECRET ),
			);
			$response = $processor->handle(
				'gh',
				static fn (): array => array(
					'body'    => $body,
					'headers' => $headers,
				)
			);
			self::assertSame( $status, $response->get_status(), $case );
			self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data(), $case );
		}
	}

	/**
	 * @param list<Plugin> $plugins
	 * @return array{0: int, 1: string} How many packages matched, and the reason when none did.
	 */
	private function match( array $plugins, PushEvent $event ): array {
		$plugin_repository = $this->createStub( PluginRepository::class );
		$plugin_repository->method( 'all_deployment_plugins' )->willReturn( $plugins );
		$theme_repository = $this->createStub( ThemeRepository::class );
		$theme_repository->method( 'all_deployment_themes' )->willReturn( array() );
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'get_webhook_policy' )->willReturn( new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-fixture-signature' ) ) );
		$registry = new ProviderRegistry( array( $provider ) );

		$reflection  = new ReflectionClass( DeploymentCoordinator::class );
		$coordinator = $reflection->newInstanceWithoutConstructor();
		foreach ( array(
			'plugins'   => $plugin_repository,
			'themes'    => $theme_repository,
			'providers' => $registry,
		) as $property => $value ) {
			$reflection->getProperty( $property )->setValue( $coordinator, $value );
		}
		$result  = $reflection->getMethod( 'matching_packages' )->invoke( $coordinator, $event );
		$matches = is_array( $result ) ? $result[0] ?? null : null;
		$reason  = is_array( $result ) ? $result[1] ?? null : null;
		self::assertIsArray( $matches );
		self::assertIsString( $reason );

		return array( count( $matches ), $reason );
	}

	private function package( string $file, PackageSource $source, DeploymentPolicy $policy, ManagedRepository $repository ): Plugin {
		$reflection = new ReflectionClass( Plugin::class );
		$package    = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'file' )->setValue( $package, $file );
		$package->set_repository( $repository );
		$package->set_source( $source, 1 );
		$package->set_deployment_policy( $policy );

		return $package;
	}
}
