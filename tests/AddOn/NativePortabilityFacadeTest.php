<?php
/**
 * Behavioral tests for the Core NativePortabilityFacade add-on contract.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\Portability\NativePortabilityFacade;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Portability\TemporaryCredentialProvider;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\WordPress\WordPressUpdaterLock;

require_once __DIR__ . '/../Runtime/RuntimeSupportWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/InMemoryActivityConnection.php';
require_once __DIR__ . '/WeakTypePortabilityCaller.php';

final class NativePortabilityFacadeTest extends TestCase {
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	private ?TemporaryCredentialProvider $provider = null;
	/** @var list<string> */
	private array $key_store_paths = array();

	#[Before]
	protected function set_up(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
	}

	#[After]
	protected function tear_down(): void {
		foreach ( $this->key_store_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
		$this->key_store_paths = array();
		unset( $GLOBALS['ran_booster_package_mutation_guard_multisite'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_core_publishes_the_exact_facade_after_provider_sealing_and_before_dashboard_binding(): void {
		$bootstrap = TempFixtureFiles::read_file( dirname( __DIR__, 2 ) . '/ran-booster.php' );

		self::assertSame( 6, NativePortabilityFacade::API_VERSION );
		self::assertStringContainsString( "'RAN_BOOSTER_PORTABILITY_API_VERSION'", $bootstrap );
		self::assertStringContainsString( "do_action( 'ran_booster_portability_ready', \$portability )", $bootstrap );
		$ready        = strpos( $bootstrap, "do_action( 'ran_booster_portability_ready'" );
		$runtime_gate = strpos( $bootstrap, 'if ( ! $ran_booster_runtime_support->allows_managed_operations() )' );
		$marker       = strpos( $bootstrap, "if ( ! defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' )" );
		self::assertIsInt( $runtime_gate );
		self::assertIsInt( $marker );
		self::assertStringContainsString( 'return;', substr( $bootstrap, $runtime_gate, $marker - $runtime_gate ) );
		self::assertLessThan( $ready, strpos( $bootstrap, '$provider_registry->seal()' ) );
		self::assertLessThan( strpos( $bootstrap, '$ran_booster_container->bind( Dashboard::class' ), $ready );
	}

	public function test_review_uses_one_provider_resolution_and_never_returns_install(): void {
		$result = $this->facade()->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::ADOPT, $result->action );
		self::assertCount( 1, $this->provider->credential_ids ?? array() );

		$missing = $this->facade( installed: false )->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( array( PortabilityReviewResult::BLOCKED, 'destination_conflict' ), array( $missing->action, $missing->reason ) );

		// A candidate that is not installed and whose subfolder would install elsewhere is still a destination conflict, not a folder complaint.
		self::assertSame( 'destination_conflict', $this->facade( installed: false )->review( $this->candidate( subdirectory: 'plugins/example-v2' ), 'valid-nonce' )->reason );
	}

	public function test_review_authorization_fails_before_provider_access(): void {
		$result = $this->facade( authorized: false )->review( $this->candidate(), 'valid-nonce' );

		self::assertSame( array( PortabilityReviewResult::BLOCKED, 'forbidden' ), array( $result->action, $result->reason ) );
		self::assertSame( array(), $this->provider->credential_ids ?? null );
	}

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'default_apply_capability_cases' )]
	public function test_default_apply_authorization_requires_install_and_update_capabilities( string $type, string $identifier, array $capabilities, bool $allowed ): void {
		$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
		$facade                                   = $this->facade( authorized: null, type: $type );
		$candidate                                = $this->candidate( $type, $identifier );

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
			$both = array(
				'manage_options' => true,
				$install_cap     => true,
				$update_cap      => true,
			);
			yield $type . ' with install capability only' => array( $type, $identifier, array( $update_cap => false ) + $both, false );
			yield $type . ' with update capability only' => array( $type, $identifier, array( $install_cap => false ) + $both, false );
			yield $type . ' with install and update capabilities' => array( $type, $identifier, $both, true );
		}
	}

	public function test_a_saved_credential_needs_secret_authority_before_review_or_apply(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$saved                                    = $this->candidate( credential_id: 'target' );
		self::assertSame( 'forbidden', $this->facade()->review( $saved, 'valid-nonce' )->reason );
		self::assertSame( array(), $this->provider->credential_ids ?? null );
		self::assertSame( 'forbidden', $this->facade()->apply( $saved, 'fingerprint', 'valid-nonce' )->reason );
		self::assertSame( PortabilityReviewResult::ADOPT, $this->facade()->review( $this->candidate(), 'valid-nonce' )->action );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = true;
		self::assertNotSame( 'forbidden', $this->facade()->review( $saved, 'valid-nonce' )->reason );
	}

	public function test_apply_treats_only_an_exact_disabled_managed_target_as_verified(): void {
		$facade = $this->facade( managed_package: $this->managed_plugin( false ) );
		$review = $facade->review( $this->candidate(), 'valid-nonce' );
		$result = $facade->apply( $this->candidate(), $review->fingerprint, 'valid-nonce' );

		self::assertSame( PortabilityReviewResult::MANAGED, $review->action );
		self::assertSame( PortabilityApplyResult::UNCHANGED, $result->status );
		self::assertTrue( $result->target_verified );

		$manual = $this->facade( managed_package: $this->managed_plugin( false, DeploymentPolicy::MANUAL ) )->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::PROTECTED, $manual->action );
	}

	public function test_a_paused_site_blocks_branch_adoption_at_review_and_apply(): void {
		$facade = $this->facade();
		$review = $facade->review( $this->candidate(), 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::ADOPT, $review->action );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$result = $facade->apply( $this->candidate(), $review->fingerprint, 'valid-nonce' );
			unset( $GLOBALS['ran_booster_test_home_url'] );
			$paused = $facade->review( $this->candidate(), 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}
		self::assertSame(
			array( PortabilityApplyResult::BLOCKED, 'forbidden', 'Updates are paused by a site setting.', false ),
			array( $result->status, $result->reason, $result->message, $result->target_verified )
		);
		self::assertSame(
			array( PortabilityReviewResult::BLOCKED, 'forbidden', 'Updates are paused by a site setting.' ),
			array( $paused->action, $paused->reason, $paused->message )
		);
	}

	public function test_apply_recomputes_and_rejects_a_changed_review(): void {
		$facade = $this->facade( managed_package: $this->managed_plugin( false ) );
		$review = $facade->review( $this->candidate(), 'valid-nonce' );
		$result = $facade->apply( $this->candidate( branch: 'develop' ), $review->fingerprint, 'valid-nonce' );

		self::assertSame( array( PortabilityApplyResult::BLOCKED, 'review_changed', false ), array( $result->status, $result->reason, $result->target_verified ) );
	}

	public function test_provider_privacy_drift_cannot_claim_managed_verification(): void {
		$public     = $this->facade( managed_package: $this->managed_plugin( false ) )->review( $this->candidate(), 'valid-nonce' );
		$is_private = $this->facade( managed_package: $this->managed_plugin( true ), provider_private: true )->review( $this->candidate(), 'valid-nonce' );

		self::assertSame( PortabilityReviewResult::MANAGED, $public->action );
		self::assertSame( PortabilityReviewResult::BLOCKED, $is_private->action );
		self::assertNotSame( $public->fingerprint, $is_private->fingerprint );
	}

	public function test_facade_surface_contains_no_persistence_or_source_cleanup_authority(): void {
		$files = glob( dirname( __DIR__, 2 ) . '/RAN/AddOn/Portability/*.php' );
		self::assertIsArray( $files );
		self::assertNotEmpty( $files );
		$source = implode( "\n", array_map( static fn ( string $file ): string => TempFixtureFiles::read_file( $file ), $files ) );

		foreach ( array( 'update_option', 'add_option', 'file_put_contents', 'BlueprintArchive', 'prepare(', 'cancel(', 'cleanup' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $source );
		}
	}

	public function test_report_failure_records_closed_migrator_cases_and_fails_closed_for_invalid_or_unauthorized_calls(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$memory                                  = new InMemoryActivityConnection();
		$activity                                = new ActivityStore( $memory );
		$facade                                  = $this->facade( activity: $activity );

		self::assertTrue( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_tables_missing' ) );
		self::assertTrue( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_schema_unsupported' ) );
		self::assertTrue( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_read_failed', 1146 ) );
		self::assertFalse( $facade->report_failure( 'wp-pusher-migrator', 'unknown_free_text_reason' ) );
		self::assertFalse( $facade->report_failure( 'Invalid Slug', 'addon.source_tables_missing' ) );
		self::assertFalse( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_read_failed', -5 ) );

		self::assertFalse( $this->facade( authorized: false, activity: $activity )->report_failure( 'other-addon', 'addon.source_tables_missing' ) );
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
		foreach ( array(
			array( 'plugin', 'example/example.php', 'theme', 'example-theme' ),
			array( 'theme', 'example-theme', 'plugin', 'example/example.php' ),
		) as [ $type, $identifier, $other_type, $other_identifier ] ) {
			$managed = $this->facade( managed: true, type: $type );
			self::assertTrue( $managed->is_package_managed( $type, $identifier ) );
			self::assertFalse( $managed->is_package_managed( $other_type, $other_identifier ) );
			self::assertSame( array(), $this->provider->credential_ids ?? null );
			self::assertFalse( $this->facade( type: $type )->is_package_managed( $type, $identifier ) );
			self::assertSame( array(), $this->provider->credential_ids ?? null );
		}

		self::assertNull( $this->facade( managed: true, authorized: false )->is_package_managed( 'plugin', 'example/example.php' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( $this->facade( managed: true, authorized: null )->is_package_managed( 'plugin', 'example/example.php' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		self::assertTrue( $this->facade( managed: true, authorized: null )->is_package_managed( 'plugin', 'example/example.php' ) );

		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		self::assertNull( $this->facade( managed: true, type: 'plugin' )->is_package_managed( 'plugin', 'example/example.php' ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;

		$this->start_log_capture();
		try {
			$unavailable = $this->facade( managed: true, storage_failure: PackageStorageFailure::query_failed() );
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
		$facade = $this->facade( managed: true );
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

	public function test_available_credentials_returns_strictly_display_safe_choices_with_zero_secret_or_metadata_leakage(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$secret_dir                               = $this->make_temp_dir( 'ran-booster-portability-creds-' );
		$secrets_path                             = $secret_dir . '/secrets.json';
		$this->key_store_paths[]                  = $secrets_path;
		InMemorySiteKeyStore::reset( $secrets_path );

		$constant_secret = 'ghp_sentinelConstToken1234567890abcdef1234';
		$alpha_secret    = 'ghp_sentinelAlphaToken1234567890abcdef1234';
		$beta_secret     = 'ghp_sentinelBetaToken1234567890abcdef12345';
		$temp_secret     = 'ghp_sentinelTempToken1234567890abcdef12345';
		$expired_secret  = 'ghp_sentinelExpiredToken234567890abcdef123';
		$bb_secret       = 'ATBBsentinelBitbucketSecretValue1234567890';
		$catalog         = new ProviderSecretPolicyCatalog();
		$secrets         = new SecretsFile(
			$secrets_path,
			array( 'RAN_BOOSTER_GH_TOKEN' => $constant_secret ),
			$catalog,
			new InMemorySiteKeyStore( $secrets_path )
		);
		$gh_provider     = new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repository-id' );
		$bb_provider     = new TemporaryCredentialProvider( $secrets->credentials_for( 'bb' ), 0, 'bb-repo-id', false, 'bb', 'Bitbucket' );
		// Seed a Bitbucket profile before constructing a registry without Bitbucket (simulating a deactivated provider).
		new ProviderRegistry( array( $gh_provider, $bb_provider ), $catalog );
		$secrets->save_credential(
			'gh',
			'cred_alpha',
			array(
				'label'         => 'Release Bot',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => 'sentinel-private-org' ),
			),
			$alpha_secret
		);
		$secrets->save_credential(
			'gh',
			'cred_beta',
			array(
				'label'         => 'Temporary Deploy Key',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => 'sentinel-second-org' ),
				'self_destruct' => true,
				'destroy_on'    => '2099-12-31',
			),
			$beta_secret
		);
		$secrets->save_credential(
			'gh',
			'cred_expired',
			array(
				'label'         => 'Expired Key',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => 'sentinel-expired-org' ),
				'self_destruct' => true,
				'destroy_on'    => '2020-01-01',
			),
			$expired_secret
		);
		$secrets->save_credential(
			'bb',
			'cred_bb_only',
			array(
				'label'         => 'Deactivated Bitbucket Token',
				'kind'          => 'token',
				'configuration' => array( 'username' => 'sentinel-bb-user' ),
			),
			$bb_secret
		);

		$gh_only_catalog = new ProviderSecretPolicyCatalog();
		$gh_only_secrets = new SecretsFile(
			$secrets_path,
			array( 'RAN_BOOSTER_GH_TOKEN' => $constant_secret ),
			$gh_only_catalog,
			new InMemorySiteKeyStore( $secrets_path )
		);
		$facade          = $this->facade( secrets: $gh_only_secrets, catalog: $gh_only_catalog );

		$this->start_log_capture();
		try {
			$choices     = $gh_only_secrets->with_temporary_credential(
				'gh',
				array(
					'label'         => 'In-Memory Temporary',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => 'sentinel-temp-org' ),
				),
				$temp_secret,
				static fn (): array => $facade->available_credentials( 'gh' )
			);
			$deactivated = $facade->available_credentials( 'bb' );
			$lines       = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame(
			array(
				array(
					'id'    => 'constant',
					'label' => 'Deployment configuration',
				),
				array(
					'id'    => 'cred_alpha',
					'label' => 'Release Bot',
				),
				array(
					'id'    => 'cred_beta',
					'label' => 'Temporary Deploy Key',
				),
			),
			$choices
		);
		self::assertSame( array(), $deactivated );
		self::assertSame( array(), $this->provider->credential_ids ?? null );
		self::assertSame( array(), $lines );

		$serialized = wp_json_encode( $choices );
		self::assertIsString( $serialized );
		foreach ( array(
			$constant_secret,
			$alpha_secret,
			$beta_secret,
			$temp_secret,
			$expired_secret,
			$bb_secret,
			'sentinel-private-org',
			'sentinel-second-org',
			'sentinel-bb-user',
			'cred_expired',
			'cred_bb_only',
			'In-Memory Temporary',
			$secrets_path,
			'self_destruct',
			'destroy_on',
			'material_tag',
			'"configuration"',
			'"secret"',
			'"source"',
			'"kind"',
			'"provider"',
		) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $serialized );
		}
	}

	public function test_available_credentials_enforces_capability_runtime_provider_and_storage_boundaries(): void {
		$secret_dir              = $this->make_temp_dir( 'ran-booster-portability-bounds-' );
		$secrets_path            = $secret_dir . '/secrets.json';
		$this->key_store_paths[] = $secrets_path;
		InMemorySiteKeyStore::reset( $secrets_path );

		$constant_secret = 'ghp_sentinelBoundsToken1234567890abcdef123';
		$catalog         = new ProviderSecretPolicyCatalog();
		$key_store       = new InMemorySiteKeyStore( $secrets_path );
		$secrets         = new SecretsFile(
			$secrets_path,
			array( 'RAN_BOOSTER_GH_TOKEN' => $constant_secret ),
			$catalog,
			$key_store
		);
		$no_cred         = new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( 'publiconly' ), 'Public Only', 'https://public.example.test/', 'Owner' ) );
		$facade          = $this->facade( authorized: null, secrets: $secrets, catalog: $catalog, extra_providers: array( $no_cred ) );
		$secrets->save_credential(
			'gh',
			'cred_saved',
			array(
				'label'         => 'Saved Key',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'ghp_sentinelSavedToken1234567890abcdef1234'
		);

		// Missing manage_options or activate_plugins (CredentialAuthority::held()) fails closed.
		foreach ( array(
			array(
				'manage_options'   => false,
				'activate_plugins' => true,
			),
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
		) as $caps ) {
			$GLOBALS['ran_booster_test_capabilities'] = $caps;
			self::assertSame( array(), $facade->available_credentials( 'gh' ) );
		}
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$denied_catalog                           = new ProviderSecretPolicyCatalog();
		$denied_secrets                           = new SecretsFile(
			$secrets_path,
			array( 'RAN_BOOSTER_GH_TOKEN' => $constant_secret ),
			$denied_catalog,
			$key_store
		);
		self::assertSame( array(), $this->facade( authorized: false, secrets: $denied_secrets, catalog: $denied_catalog )->available_credentials( 'gh' ) );

		// Multisite runtime fails closed.
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		self::assertSame( array(), $facade->available_credentials( 'gh' ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;

		// Unknown, non-credential, reserved, malformed, and weak-type provider codes fail closed.
		foreach ( array( 'bb', 'gitlab', 'publiconly', 'portability', '', 'GH', '../evil', "gh\n" ) as $invalid_provider ) {
			self::assertSame( array(), $facade->available_credentials( $invalid_provider ) );
		}
		self::assertSame( array(), call_available_credentials_weakly( $facade, 123 ) );
		self::assertSame( array(), call_available_credentials_weakly( $facade, false ) );

		// Unwired facade (null providers/secrets) fails closed cleanly.
		$unwired = new NativePortabilityFacade(
			new PortabilityApplicationService(
				new BlueprintReviewer( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
				new BlueprintRepositoryVerifier( new ProviderRegistry( array(), $catalog ), $secrets ),
				new PackageOperationService(
					$this->createStub( PluginRepository::class ),
					$this->createStub( ThemeRepository::class ),
					$this->createStub( DeploymentCoordinator::class ),
					new PackageRemovalService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), $this->createStub( PackageRemovalGateway::class ), null, new WordPressUpdaterLock() ),
					new WordPressUpdaterLock()
				),
				$secrets
			)
		);
		self::assertSame( array(), $unwired->available_credentials( 'gh' ) );

		// Corrupted encrypted sidecar degrades to read-only deployment constant without throwing or logging.
		TempFixtureFiles::write_file( $secrets_path, 'corrupted-ciphertext' );
		$this->start_log_capture();
		try {
			$degraded = $facade->available_credentials( 'gh' );
			$lines    = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		self::assertSame(
			array(
				array(
					'id'    => 'constant',
					'label' => 'Deployment configuration',
				),
			),
			$degraded
		);
		self::assertSame( array(), $lines );
	}

	/**
	 * Pass null for authorization to exercise the default WordPress capability checks.
	 *
	 * @param list<RepositoryProvider> $extra_providers
	 */
	private function facade(
		bool $installed = true,
		bool $managed = false,
		?Plugin $managed_package = null,
		?bool $authorized = true,
		bool $provider_private = false,
		?ActivityStore $activity = null,
		string $type = 'plugin',
		?\Throwable $storage_failure = null,
		?SecretsFile $secrets = null,
		?ProviderSecretPolicyCatalog $catalog = null,
		array $extra_providers = array()
	): NativePortabilityFacade {
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		foreach ( array(
			'plugin' => $plugins,
			'theme'  => $themes,
		) as $kind => $repository ) {
			$repository->method( 'is_installed' )->willReturn( $installed && $kind === $type );
			$record = $repository->method( 'has_management_record' );
			if ( null !== $storage_failure ) {
				$record->willThrowException( $storage_failure );
			} else {
				$record->willReturn( ( $managed || null !== $managed_package ) && $kind === $type );
			}
		}
		if ( null !== $managed_package ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $managed_package );
		}

		$catalog      ??= new ProviderSecretPolicyCatalog();
		$secrets      ??= new SecretsFile( null, array(), $catalog );
		$this->provider = new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repository-id', $provider_private );
		$registry       = new ProviderRegistry( array_merge( array( $this->provider ), $extra_providers ), $catalog );
		$lock           = new WordPressUpdaterLock();
		$operations     = new PackageOperationService(
			$plugins,
			$themes,
			$this->createStub( DeploymentCoordinator::class ),
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock
		);

		return new NativePortabilityFacade(
			application: new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				$operations,
				$secrets
			),
			can_manage: null === $authorized ? null : static fn (): bool => $authorized,
			verify_nonce: static fn ( #[\SensitiveParameter] string $nonce ): bool => 'valid-nonce' === $nonce,
			activity: $activity,
			plugins: $plugins,
			themes: $themes,
			providers: $registry,
			secrets: $secrets
		);
	}

	private function candidate(
		string $type = 'plugin',
		string $identifier = 'example/example.php',
		string $branch = 'main',
		?string $subdirectory = null,
		#[\SensitiveParameter] ?string $credential_id = null
	): PortabilityCandidate {
		return new PortabilityCandidate( $type, $identifier, 'Example', 'gh', 'owner/repository', $branch, $subdirectory, $credential_id );
	}

	private function managed_plugin( bool $is_private, DeploymentPolicy $policy = DeploymentPolicy::DISABLED ): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', $is_private ) );
		$plugin->set_deployment_policy( $policy );

		return $plugin;
	}
}
