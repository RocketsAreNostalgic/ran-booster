<?php

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\Portability\NativePortabilityFacade;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\Plugin;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use ReflectionClass;
use RAN\Tests\Portability\TemporaryCredentialProvider;

require_once __DIR__ . '/../Runtime/RuntimeSupportWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/InMemoryActivityConnection.php';
require_once __DIR__ . '/WeakTypePortabilityCaller.php';

final class NativePortabilityFacadeTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private ?TemporaryCredentialProvider $provider = null;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this method name.

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this method name.

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_multisite'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_core_publishes_the_exact_facade_after_provider_sealing_and_before_dashboard_binding(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static local bootstrap contract.
		$bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );

		self::assertIsString( $bootstrap );
		self::assertSame( 6, NativePortabilityFacade::API_VERSION );
		self::assertStringContainsString( "'RAN_BOOSTER_PORTABILITY_API_VERSION'", $bootstrap );
		self::assertStringContainsString(
			"do_action( 'ran_booster_portability_ready', \$portability )",
			$bootstrap
		);
		$runtime_gate = strpos( $bootstrap, 'if ( ! $ran_booster_runtime_support->allows_managed_operations() )' );
		$marker       = strpos( $bootstrap, "if ( ! defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' )" );
		self::assertIsInt( $runtime_gate );
		self::assertIsInt( $marker );
		self::assertStringContainsString( 'return;', substr( $bootstrap, $runtime_gate, $marker - $runtime_gate ) );
		self::assertLessThan(
			strpos( $bootstrap, "do_action( 'ran_booster_portability_ready'" ),
			strpos( $bootstrap, '$provider_registry->seal()' )
		);
		self::assertLessThan(
			strpos( $bootstrap, '$ran_booster_container->bind( Dashboard::class' ),
			strpos( $bootstrap, "do_action( 'ran_booster_portability_ready'" )
		);
	}

	public function test_review_uses_one_provider_resolution_and_never_returns_install(): void {
		$facade = $this->facade( true );
		$result = $facade->review( $this->candidate(), 'valid-nonce' );

		self::assertSame( PortabilityReviewResult::ADOPT, $result->action );
		self::assertSame( 1, count( $this->provider->credential_ids ?? array() ) );

		$missing = $this->facade( false )->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::BLOCKED, $missing->action );
		self::assertSame( 'destination_conflict', $missing->reason );

		// A candidate that is not installed and whose subfolder would install elsewhere is still a destination conflict, not a folder complaint.
		$elsewhere = $this->facade( false )->review( $this->candidate( array( 'subdirectory' => 'plugins/example-v2' ) ), 'valid-nonce' );
		self::assertSame( 'destination_conflict', $elsewhere->reason );
	}

	public function test_review_authorization_fails_before_provider_access(): void {
		$facade = $this->facade( true, false, null, false );
		$result = $facade->review( $this->candidate(), 'valid-nonce' );

		self::assertSame( PortabilityReviewResult::BLOCKED, $result->action );
		self::assertSame( 'forbidden', $result->reason );
		self::assertSame( array(), $this->provider->credential_ids ?? null );
	}

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'default_apply_capability_cases' )]
	public function test_default_apply_authorization_requires_install_and_update_capabilities( string $type, string $identifier, array $capabilities, bool $allowed ): void {
		$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
		$facade                                   = $this->facade( true, use_default_can_manage: true, type: $type );
		$candidate                                = $this->candidate(
			array(
				'type'       => $type,
				'identifier' => $identifier,
			)
		);

		self::assertSame( PortabilityReviewResult::ADOPT, $facade->review( $candidate, 'valid-nonce' )->action );
		$result = $facade->apply( $candidate, 'v1:' . str_repeat( 'a', 64 ), 'valid-nonce' );

		self::assertSame( $allowed ? PortabilityApplyResult::BLOCKED : PortabilityApplyResult::FAILED, $result->status );
		self::assertSame( $allowed ? 'review_changed' : 'forbidden', $result->reason );
		self::assertFalse( $result->target_verified );
		if ( ! $allowed ) {
			self::assertSame( 'You do not have permission to connect or update this package.', $result->message );
		}
		self::assertCount( $allowed ? 2 : 1, $this->provider->credential_ids ?? array() );
	}

	/** @return iterable<string, array{string, string, array<string, bool>, bool}> */
	public static function default_apply_capability_cases(): iterable {
		foreach ( array(
			array( 'plugin', 'example/example.php', 'install_plugins', 'update_plugins' ),
			array( 'theme', 'example-theme', 'install_themes', 'update_themes' ),
		) as [ $type, $identifier, $install_cap, $update_cap ] ) {
			yield $type . ' with install capability only' => array(
				$type,
				$identifier,
				array(
					'manage_options' => true,
					$install_cap     => true,
					$update_cap      => false,
				),
				false,
			);
			yield $type . ' with update capability only' => array(
				$type,
				$identifier,
				array(
					'manage_options' => true,
					$install_cap     => false,
					$update_cap      => true,
				),
				false,
			);
			yield $type . ' with install and update capabilities' => array(
				$type,
				$identifier,
				array(
					'manage_options' => true,
					$install_cap     => true,
					$update_cap      => true,
				),
				true,
			);
		}
	}

	public function test_a_saved_credential_needs_secret_authority_before_review_or_apply(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$saved                                    = $this->candidate( array( 'credential_id' => 'target' ) );
		$review                                   = $this->facade( true )->review( $saved, 'valid-nonce' );
		self::assertSame( 'forbidden', $review->reason );
		self::assertSame( array(), $this->provider->credential_ids ?? null );
		self::assertSame( 'forbidden', $this->facade( true )->apply( $saved, 'fingerprint', 'valid-nonce' )->reason );
		self::assertSame( PortabilityReviewResult::ADOPT, $this->facade( true )->review( $this->candidate(), 'valid-nonce' )->action );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = true;
		self::assertNotSame( 'forbidden', $this->facade( true )->review( $saved, 'valid-nonce' )->reason );
	}

	public function test_apply_treats_only_an_exact_disabled_managed_target_as_verified(): void {
		$exact  = $this->managed_plugin( false );
		$facade = $this->facade( true, true, $exact );
		$review = $facade->review( $this->candidate(), 'valid-nonce' );
		$result = $facade->apply( $this->candidate(), $review->fingerprint, 'valid-nonce' );

		self::assertSame( PortabilityReviewResult::MANAGED, $review->action );
		self::assertSame( PortabilityApplyResult::UNCHANGED, $result->status );
		self::assertTrue( $result->target_verified );

		$manual = $this->facade( true, true, $this->managed_plugin( false, DeploymentPolicy::MANUAL ) )
			->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::PROTECTED, $manual->action );
	}

	public function test_a_paused_site_blocks_branch_adoption_at_review_and_apply(): void {
		$facade = $this->facade( true );
		$review = $facade->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::ADOPT, $review->action );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$result = $facade->apply( $this->candidate(), $review->fingerprint, 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}
		self::assertSame(
			array( PortabilityApplyResult::BLOCKED, 'forbidden', 'Updates are paused by a site setting.', false ),
			array( $result->status, $result->reason, $result->message, $result->target_verified )
		);

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		try {
			$paused = $facade->review( $this->candidate(), 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'] );
		}
		self::assertSame( array( PortabilityReviewResult::BLOCKED, 'forbidden', 'Updates are paused by a site setting.' ), array( $paused->action, $paused->reason, $paused->message ) );
	}

	public function test_apply_recomputes_and_rejects_a_changed_review(): void {
		$facade = $this->facade( true, true, $this->managed_plugin( false ) );
		$review = $facade->review( $this->candidate(), 'valid-nonce' );
		$result = $facade->apply(
			$this->candidate( array( 'branch' => 'develop' ) ),
			$review->fingerprint,
			'valid-nonce'
		);

		self::assertSame( PortabilityApplyResult::BLOCKED, $result->status );
		self::assertSame( 'review_changed', $result->reason );
		self::assertFalse( $result->target_verified );
	}

	public function test_provider_privacy_drift_cannot_claim_managed_verification(): void {
		$public     = $this->facade( true, true, $this->managed_plugin( false ) )
			->review( $this->candidate(), 'valid-nonce' );
		$is_private = $this->facade( true, true, $this->managed_plugin( true ), true, true )
			->review( $this->candidate( array( 'credential_id' => null ) ), 'valid-nonce' );

		self::assertSame( PortabilityReviewResult::MANAGED, $public->action );
		self::assertSame( PortabilityReviewResult::BLOCKED, $is_private->action );
		self::assertNotSame( $public->fingerprint, $is_private->fingerprint );
	}

	public function test_facade_surface_contains_no_persistence_or_source_cleanup_authority(): void {
		$files  = glob( dirname( __DIR__, 2 ) . '/RAN/AddOn/Portability/*.php' );
		$source = implode(
			"\n",
			array_map(
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Focused local source contract inspection.
				static fn ( string $file ): string => (string) file_get_contents( $file ),
				is_array( $files ) ? $files : array()
			)
		);

		foreach ( array( 'update_option', 'add_option', 'file_put_contents', 'BlueprintArchive', 'prepare(', 'cancel(', 'cleanup' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $source );
		}
	}

	public function test_report_failure_records_closed_migrator_cases_and_fails_closed_for_invalid_or_unauthorized_calls(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$memory                                  = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$activity                                = new ActivityStore( $memory );

		$facade = $this->facade( true, activity: $activity );
		self::assertTrue( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_tables_missing' ) );
		self::assertTrue( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_schema_unsupported' ) );
		self::assertTrue( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_read_failed', 1146 ) );
		self::assertFalse( $facade->report_failure( 'wp-pusher-migrator', 'unknown_free_text_reason' ) );
		self::assertFalse( $facade->report_failure( 'Invalid Slug', 'addon.source_tables_missing' ) );
		self::assertFalse( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_read_failed', -5 ) );

		// Unauthorized callers and unsupported Multisite runtimes cannot write Activity rows.
		self::assertFalse( $this->facade( true, false, null, false, false, $activity )->report_failure( 'other-addon', 'addon.source_tables_missing' ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		self::assertFalse( $facade->report_failure( 'other-addon', 'addon.source_tables_missing' ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;

		self::assertCount( 3, $memory->rows );
		self::assertSame( '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}', $memory->rows[2]['facts'] );

		// Non-integer values (including coercible weak-mode caller values and raw SQL strings) fail closed with zero writes or logs.
		$this->start_log_capture();
		try {
			foreach ( array( '1146', false, true, 12.0, 'SELECT * FROM wp_wppusher', array() ) as $non_int ) {
				self::assertFalse( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_read_failed', $non_int ) );
				// Exercises default weak-mode PHP callers (strict_types=0) directly against report_failure().
				self::assertFalse( call_report_failure_weakly( $facade, 'wp-pusher-migrator', 'addon.source_read_failed', $non_int ) );
			}
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		self::assertCount( 3, $memory->rows );
		self::assertSame( array(), $lines );
	}

	public function test_is_package_managed_reads_local_repositories_with_zero_network_calls_and_enforces_capability_and_storage_boundaries(): void {
		$managed_plugin = $this->facade( true, true, type: 'plugin' );
		self::assertTrue( $managed_plugin->is_package_managed( 'plugin', 'example/example.php' ) );
		self::assertFalse( $managed_plugin->is_package_managed( 'theme', 'example-theme' ) );
		self::assertSame( array(), $this->provider->credential_ids ?? null );

		$unmanaged_plugin = $this->facade( true, false, type: 'plugin' );
		self::assertFalse( $unmanaged_plugin->is_package_managed( 'plugin', 'example/example.php' ) );
		self::assertSame( array(), $this->provider->credential_ids ?? null );

		$managed_theme = $this->facade( true, true, type: 'theme' );
		self::assertTrue( $managed_theme->is_package_managed( 'theme', 'example-theme' ) );
		self::assertFalse( $managed_theme->is_package_managed( 'plugin', 'example/example.php' ) );
		self::assertSame( array(), $this->provider->credential_ids ?? null );

		$unmanaged_theme = $this->facade( true, false, type: 'theme' );
		self::assertFalse( $unmanaged_theme->is_package_managed( 'theme', 'example-theme' ) );
		self::assertSame( array(), $this->provider->credential_ids ?? null );

		// Unauthorized actors (custom and default manage_options) and Multisite fail closed with null.
		self::assertNull( $this->facade( true, true, null, false )->is_package_managed( 'plugin', 'example/example.php' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( $this->facade( true, true, use_default_can_manage: true )->is_package_managed( 'plugin', 'example/example.php' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		self::assertTrue( $this->facade( true, true, use_default_can_manage: true )->is_package_managed( 'plugin', 'example/example.php' ) );

		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		self::assertNull( $managed_plugin->is_package_managed( 'plugin', 'example/example.php' ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;

		// Storage unavailability fails closed to null without leaking exceptions or logs.
		$this->start_log_capture();
		try {
			$unavailable = $this->facade( true, true, storage_failure: PackageStorageFailure::query_failed() );
			self::assertNull( $unavailable->is_package_managed( 'plugin', 'example/example.php' ) );
			self::assertNull( $unavailable->is_package_managed( 'theme', 'example-theme' ) );
			self::assertSame( array(), $this->provider->credential_ids ?? null );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		self::assertSame( array(), $lines );
	}

	#[DataProvider( 'invalid_is_package_managed_inputs' )]
	public function test_is_package_managed_fails_closed_for_invalid_inputs_and_weak_callers( mixed $type, mixed $identifier ): void {
		$facade = $this->facade( true, true );
		if ( is_string( $type ) && is_string( $identifier ) ) {
			self::assertNull( $facade->is_package_managed( $type, $identifier ) );
		}
		self::assertNull( call_is_package_managed_weakly( $facade, $type, $identifier ) );
		self::assertSame( array(), $this->provider->credential_ids ?? null );
	}

	/** @return iterable<string, array{mixed, mixed}> */
	public static function invalid_is_package_managed_inputs(): iterable {
		yield 'invalid type' => array( 'core', 'example/example.php' );
		yield 'uppercase type' => array( 'PLUGIN', 'example/example.php' );
		yield 'empty plugin identifier' => array( 'plugin', '' );
		yield 'whitespace plugin identifier' => array( 'plugin', ' example/example.php ' );
		yield 'plugin without folder' => array( 'plugin', 'example.php' );
		yield 'plugin without php extension' => array( 'plugin', 'example/example.txt' );
		yield 'plugin traversal' => array( 'plugin', '../evil/evil.php' );
		yield 'plugin nested path' => array( 'plugin', 'example/sub/example.php' );
		yield 'empty theme identifier' => array( 'theme', '' );
		yield 'theme with slash' => array( 'theme', 'example/example.php' );
		yield 'theme trailing dot' => array( 'theme', 'example.' );
		yield 'theme control char' => array( 'theme', "example\n" );
		yield 'weak numeric type' => array( 123, 'example/example.php' );
		yield 'weak false identifier' => array( 'plugin', false );
		yield 'weak numeric plugin identifier' => array( 'plugin', 123 );
	}

	private function facade(
		bool $installed,
		bool $managed = false,
		?Plugin $managed_package = null,
		bool $authorized = true,
		bool $provider_private = false,
		?ActivityStore $activity = null,
		bool $use_default_can_manage = false,
		string $type = 'plugin',
		?\Throwable $storage_failure = null
	): NativePortabilityFacade {
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'is_installed' )->willReturn( $installed && 'plugin' === $type );
		$themes->method( 'is_installed' )->willReturn( $installed && 'theme' === $type );
		if ( null !== $storage_failure ) {
			$plugins->method( 'has_management_record' )->willThrowException( $storage_failure );
			$themes->method( 'has_management_record' )->willThrowException( $storage_failure );
		} else {
			$plugins->method( 'has_management_record' )->willReturn( $managed && 'plugin' === $type );
			$themes->method( 'has_management_record' )->willReturn( $managed && 'theme' === $type );
		}
		if ( null !== $managed_package ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $managed_package );
		}

		$catalog        = new ProviderSecretPolicyCatalog();
		$secrets        = new SecretsFile( null, array(), $catalog );
		$this->provider = new TemporaryCredentialProvider(
			$secrets->credentials_for( 'gh' ),
			0,
			'repository-id',
			$provider_private
		);
		$registry       = new ProviderRegistry( array( $this->provider ), $catalog );
		$service        = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$secrets
		);

		return new NativePortabilityFacade(
			application: $service,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The Portability authorization callback retains its production callable signature while this fixture selects a controlled result.
			can_manage: $use_default_can_manage ? null : static fn ( string $type, bool $apply ): bool => $authorized,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The Portability authorization callback retains its production callable signature while this fixture selects a controlled result.
			verify_nonce: static fn ( string $nonce, string $action ): bool => 'valid-nonce' === $nonce,
			activity: $activity,
			plugins: $plugins,
			themes: $themes
		);
	}

	/** @param array<string, mixed> $overrides */
	private function candidate( array $overrides = array() ): PortabilityCandidate {
		return new PortabilityCandidate(
			...array_merge(
				array(
					'type'          => 'plugin',
					'identifier'    => 'example/example.php',
					'display_name'  => 'Example',
					'provider_code' => 'gh',
					'repository'    => 'owner/repository',
					'branch'        => 'main',
					'subdirectory'  => null,
					'credential_id' => null,
				),
				$overrides
			)
		);
	}

	private function managed_plugin(
		bool $is_private,
		DeploymentPolicy $policy = DeploymentPolicy::DISABLED
	): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', $is_private ) );
		$plugin->set_deployment_policy( $policy );

		return $plugin;
	}
}
