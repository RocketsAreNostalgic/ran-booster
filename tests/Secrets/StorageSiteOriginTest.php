<?php
/**
 * Storage-origin recording, read-only mismatch detection, confirmation, and non-leakage tests (#2269).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsDocumentCodec;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class StorageSiteOriginTest extends TestCase {
	private const ORIGIN_CANARY = 'secret-live-origin-canary.example.test';

	private string $directory;
	private string $path;
	private InMemorySiteKeyStore $key_store;
	private EncryptedSecretsEnvelopeCodec $codec;
	private SecretsFile $secrets;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		parent::setUp();
		$this->directory = sys_get_temp_dir() . '/ran-booster-site-origin-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated test storage directory.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->path                           = $this->directory . '/ran-booster-store.json';
		$this->key_store                      = new InMemorySiteKeyStore( $this->path );
		$this->codec                          = new EncryptedSecretsEnvelopeCodec();
		$this->secrets                        = new SecretsFile( $this->path, array(), new ProviderSecretPolicyCatalog(), $this->key_store, $this->codec );
		$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/';
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_test_home_url'], $GLOBALS['ran_booster_test_capabilities'] );
		foreach ( array( $this->path, $this->path . '.lock' ) as $file ) {
			if ( file_exists( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test file.
				unlink( $file );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test directory.
			rmdir( $this->directory );
		}
		parent::tearDown();
	}

	/** @return iterable<string, array{string, bool}> */
	public static function site_address_equivalence_cases(): iterable {
		yield 'same address' => array( 'https://live.example.test/', false );
		yield 'http vs https' => array( 'http://live.example.test', false );
		yield 'leading www added' => array( 'https://www.live.example.test/', false );
		yield 'uppercase and www' => array( 'http://WWW.LIVE.EXAMPLE.TEST', false );
		yield 'different host' => array( 'https://staging.example.test', true );
		yield 'different subpath' => array( 'https://live.example.test/staging', true );
		yield 'different port' => array( 'https://live.example.test:8443', true );
	}

	#[DataProvider( 'site_address_equivalence_cases' )]
	public function test_site_origin_comparison_normalizes_and_checks_read_only( string $current_home, bool $expect_mismatch ): void {
		$this->save_credential( 'cred_live', 'Live token' );
		$before                               = hash_file( 'sha256', $this->path );
		$GLOBALS['ran_booster_test_home_url'] = $current_home;

		$provisioner = $this->make_provisioner();
		$status      = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_HEALTHY, $status->status() );
		self::assertSame( $expect_mismatch, $status->site_origin_mismatch() );
		self::assertSame( $expect_mismatch, $provisioner->has_site_origin_mismatch() );
		self::assertSame( $before, hash_file( 'sha256', $this->path ), 'Read-only status checks must never modify the credentials file.' );
	}

	public function test_legacy_unrecorded_file_opens_quietly_and_passive_housekeeping_never_stamps_origin(): void {
		$key = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
		$this->key_store->seed( $key );
		$legacy_document = array(
			'schema_version'         => SecretsFile::SCHEMA_VERSION,
			SecretsFile::CREDENTIALS => array(
				'gh' => array(
					'cred_active'  => array(
						'label'         => 'Active legacy token',
						'kind'          => 'token',
						'configuration' => array(),
						'secret'        => 'synthetic-legacy-active-secret',
						'self_destruct' => true,
						'destroy_on'    => '2099-12-31',
						'material_tag'  => str_repeat( 'b', 32 ),
					),
					'cred_expired' => array(
						'label'         => 'Expired legacy token',
						'kind'          => 'token',
						'configuration' => array(),
						'secret'        => 'synthetic-legacy-secret',
						'self_destruct' => true,
						'destroy_on'    => '2020-01-01',
						'material_tag'  => str_repeat( 'a', 32 ),
					),
				),
			),
			SecretsFile::WEBHOOKS    => array(),
		);
		$codec           = new SecretsDocumentCodec( array(), new ProviderSecretPolicyCatalog() );
		$this->write_store_files( $this->codec->encrypt( $codec->encode_canonical( $legacy_document ), $key ) );
		$before = hash_file( 'sha256', $this->path );

		$GLOBALS['ran_booster_test_home_url'] = 'https://staging.example.test/';
		self::assertFalse( $this->make_provisioner()->has_site_origin_mismatch() );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );

		// Passive admin_init expiry purge and provider-expiry observations must not stamp site_origin on a legacy file.
		self::assertSame( array( 'gh' => array( 'cred_expired' ) ), $this->secrets->purge_expired_credentials() );
		self::assertTrue( $this->secrets->record_credential_provider_expiry( 'gh', 'cred_active', '2099-06-01', str_repeat( 'b', 32 ) ) );
		self::assertArrayNotHasKey( SecretsFile::SITE_ORIGIN, $this->decoded_document() );

		// Explicit authenticated write stamps current site_origin when previously unrecorded.
		$this->save_credential( 'cred_fresh', 'Fresh token' );
		self::assertSame( 'staging.example.test', $this->decoded_document()[ SecretsFile::SITE_ORIGIN ] ?? null );
	}

	public function test_copied_file_in_separate_folder_warns_until_confirmed_without_mutating_source(): void {
		$this->save_credential( 'cred_live', 'Live token' );
		$source_hash = hash_file( 'sha256', $this->path );
		$copy_dir    = $this->directory . '/copied-site';
		$copy_path   = $copy_dir . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated copy folder fixture.
		self::assertTrue( mkdir( $copy_dir, 0700 ) );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Copy ciphertext into separate folder.
			self::assertNotFalse( file_put_contents( $copy_path, (string) file_get_contents( $this->path ) ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on copied ciphertext.
			self::assertTrue( chmod( $copy_path, 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Create copied lock file.
			self::assertNotFalse( file_put_contents( $copy_path . '.lock', '' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on copied lock file.
			self::assertTrue( chmod( $copy_path . '.lock', 0600 ) );

			$copy_key_store = new InMemorySiteKeyStore( $copy_path );
			$copy_key_store->seed( (string) $this->key_store->load( false ) );
			$copy_secrets     = new SecretsFile( $copy_path, array(), new ProviderSecretPolicyCatalog(), $copy_key_store, $this->codec );
			$copy_provisioner = $this->make_provisioner( $copy_secrets, $copy_path );

			$GLOBALS['ran_booster_test_home_url'] = 'https://staging.example.test/';
			self::assertTrue( $copy_provisioner->has_site_origin_mismatch() );
			$copy_secrets->save_credential(
				'gh',
				'cred_copy',
				array(
					'label'         => 'Copy',
					'kind'          => 'token',
					'configuration' => array(),
				),
				'synthetic-copy-token'
			);
			self::assertTrue( $copy_provisioner->has_site_origin_mismatch() );
			self::assertSame( 'site_origin_confirmed', $copy_provisioner->confirm_site_origin()->code() );
			self::assertFalse( $copy_provisioner->has_site_origin_mismatch() );
			self::assertSame( $source_hash, hash_file( 'sha256', $this->path ) );
			$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/';
			self::assertFalse( $this->make_provisioner()->has_site_origin_mismatch() );
		} finally {
			foreach ( array( $copy_path, $copy_path . '.lock' ) as $file ) {
				if ( file_exists( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up copied fixture file.
					unlink( $file );
				}
			}
			if ( is_dir( $copy_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up copied fixture directory.
				rmdir( $copy_dir );
			}
		}
	}

	public function test_ordinary_writes_stay_warn_only_and_never_overwrite_mismatched_origin_until_confirmed(): void {
		$this->save_credential( 'cred_live', 'Live token' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://staging.example.test/';

		// Warn-only: saving, updating, and deleting credentials still succeed, and site_origin stays live.example.test.
		$this->save_credential( 'cred_extra', 'Extra token' );
		self::assertTrue( $this->secrets->delete_credential( 'gh', 'cred_extra' ) );
		self::assertSame( 'live.example.test', $this->decoded_document()[ SecretsFile::SITE_ORIGIN ] ?? null );
		$provisioner = $this->make_provisioner();
		self::assertTrue( $provisioner->has_site_origin_mismatch() );

		// Explicit confirmation updates site_origin, clears mismatch here, and flips mismatch onto live.
		$confirmed = $provisioner->confirm_site_origin();
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_HEALTHY, $confirmed->status() );
		self::assertSame( 'site_origin_confirmed', $confirmed->code() );
		self::assertFalse( $confirmed->site_origin_mismatch() );
		self::assertSame( 'staging.example.test', $this->decoded_document()[ SecretsFile::SITE_ORIGIN ] ?? null );
		self::assertFalse( $provisioner->has_site_origin_mismatch() );

		$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/';
		self::assertTrue( $provisioner->has_site_origin_mismatch() );
	}

	public function test_confirm_site_origin_refuses_to_create_empty_storage(): void {
		$provisioner = $this->make_provisioner();
		$result      = $provisioner->confirm_site_origin();
		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'site_origin_confirm_unavailable', $result->code() );
		self::assertFalse( file_exists( $this->path ) );
		self::assertNull( $this->key_store->load( false ) );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function invalid_site_origin_documents(): iterable {
		$base = array(
			'schema_version'         => SecretsFile::SCHEMA_VERSION,
			SecretsFile::CREDENTIALS => array(),
			SecretsFile::WEBHOOKS    => array(),
		);
		yield 'empty string' => array( $base + array( SecretsFile::SITE_ORIGIN => '' ) );
		yield 'whitespace padded' => array( $base + array( SecretsFile::SITE_ORIGIN => ' live.example.test ' ) );
		yield 'overlong (> 2048 bytes)' => array( $base + array( SecretsFile::SITE_ORIGIN => 'live.example.test/' . str_repeat( 'a', 2031 ) ) );
		yield 'control char' => array( $base + array( SecretsFile::SITE_ORIGIN => "live.example.test\n" ) );
		yield 'non-string' => array( $base + array( SecretsFile::SITE_ORIGIN => 123 ) );
		yield 'non-canonical key order' => array(
			array(
				SecretsFile::SITE_ORIGIN => 'live.example.test',
				'schema_version'         => SecretsFile::SCHEMA_VERSION,
				SecretsFile::CREDENTIALS => array(),
				SecretsFile::WEBHOOKS    => array(),
			),
		);
	}

	/** @param array<string, mixed> $raw */
	#[DataProvider( 'invalid_site_origin_documents' )]
	public function test_codec_rejects_malformed_or_non_canonical_site_origin( array $raw ): void {
		$codec = new SecretsDocumentCodec( array(), new ProviderSecretPolicyCatalog() );
		$this->expectException( \RuntimeException::class );
		$codec->validate_document( $raw );
	}

	public function test_optional_site_origin_recording_skips_invalid_home_url_without_blocking_credential_writes(): void {
		self::assertTrue( SecretsDocumentCodec::is_valid_site_origin( 'live.example.test/' . str_repeat( 'a', 2030 ) ) );
		self::assertFalse( SecretsDocumentCodec::is_valid_site_origin( 'live.example.test/' . str_repeat( 'a', 2031 ) ) );
		self::assertFalse( SecretsDocumentCodec::is_valid_site_origin( "live.example.test/sub\x1Fpath" ) );
		self::assertFalse( SecretsDocumentCodec::is_valid_site_origin( "live.example.test/sub\x7Fpath" ) );

		$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/' . str_repeat( 'a', 2048 );
		$this->save_credential( 'cred_overlong', 'Overlong origin token' );
		self::assertArrayNotHasKey( SecretsFile::SITE_ORIGIN, $this->decoded_document() );
		self::assertSame( 'site_origin_confirm_failed', $this->make_provisioner()->confirm_site_origin()->code() );

		$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/sub ';
		$this->save_credential( 'cred_padded', 'Padded origin token' );
		$decoded = $this->decoded_document();
		self::assertArrayNotHasKey( SecretsFile::SITE_ORIGIN, $decoded );
		self::assertSame( array( 'cred_overlong', 'cred_padded' ), array_keys( $decoded[ SecretsFile::CREDENTIALS ]['gh'] ?? array() ) );
	}

	public function test_foreign_site_origin_never_leaks_and_site_health_registers_only_on_mismatch(): void {
		$GLOBALS['ran_booster_test_home_url'] = 'https://' . self::ORIGIN_CANARY . '/';
		$this->save_credential( 'cred_live', 'Live token' );
		$provisioner = $this->make_provisioner();
		$container   = new CoreContainer();
		$container->bind( SecretsStorageProvisioner::class, $provisioner );
		$booster = new Booster( $container );

		// Same site, unrecorded, and unavailable storage: Site Health registers nothing.
		$same_site_tests = $booster->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $same_site_tests );
		self::assertArrayNotHasKey( 'ran_booster_storage_site_origin', $same_site_tests['direct'] );
		$unavailable_tests = ( new Booster( new CoreContainer() ) )->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $unavailable_tests );
		self::assertArrayNotHasKey( 'ran_booster_storage_site_origin', $unavailable_tests['direct'] );

		// Hook registration runs even on non-admin WP-Cron requests without eagerly resolving storage.
		$GLOBALS['ran_booster_runtime_actions'] = array();
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies non-admin cron predicates.
		eval( 'function is_admin(): bool { return false; } function wp_doing_cron(): bool { return true; }' );
		$booster->init();
		self::assertContains( 'site_status_tests', array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' ) );
		unset( $GLOBALS['ran_booster_runtime_actions'] );

		// Different site: Site Health registers one direct recommendation, and foreign address never leaks anywhere.
		$GLOBALS['ran_booster_test_home_url']     = 'https://staging.example.test/';
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		$mismatch_tests                           = $booster->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $mismatch_tests );
		self::assertArrayHasKey( 'ran_booster_storage_site_origin', $mismatch_tests['direct'] );

		$health = $booster->site_health_storage_site_origin_test();
		self::assertSame( 'recommended', $health['status'] );
		self::assertSame( 'Security', $health['badge']['label'] );
		self::assertSame( 'blue', $health['badge']['color'] );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $health['actions'] );
		self::assertStringNotContainsString( self::ORIGIN_CANARY, (string) wp_json_encode( $health ) );

		// Without manage_options, Site Health omits the Settings action link.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertSame( '', $booster->site_health_storage_site_origin_test()['actions'] );

		$status  = $provisioner->status();
		$service = new GeneralSettingsAdminService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), secrets_storage: $provisioner );
		$summary = $service->storage_summary( $status, 'https://staging.example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage' );
		$setup   = ( new SecretsStorageSetupPresenter() )->build( $status, '/admin', $this->directory, true );
		$report  = ( new SupportReport( new InstallationFacts( new ProviderRegistry(), secrets_storage: $provisioner ) ) )->generate( array() );

		foreach ( array( $status->message(), (string) wp_json_encode( $summary ), (string) wp_json_encode( $setup ), $report['text'] ) as $surface ) {
			self::assertStringNotContainsString( self::ORIGIN_CANARY, $surface );
		}
	}

	private function save_credential( string $id, string $label ): void {
		$this->secrets->save_credential(
			'gh',
			$id,
			array(
				'label'         => $label,
				'kind'          => 'token',
				'configuration' => array(),
			),
			'synthetic-token-' . $id
		);
	}

	private function write_store_files( string $envelope ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Seed disposable encrypted fixture.
		self::assertNotFalse( file_put_contents( $this->path, $envelope ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on disposable fixture.
		self::assertTrue( chmod( $this->path, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable lock fixture.
		self::assertNotFalse( file_put_contents( $this->path . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on disposable lock fixture.
		self::assertTrue( chmod( $this->path . '.lock', 0600 ) );
	}

	/** @return array<string, mixed> */
	private function decoded_document(): array {
		$key = $this->key_store->load( false );
		self::assertIsString( $key );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect disposable fixture plaintext.
		$raw       = (string) file_get_contents( $this->path );
		$plaintext = $this->codec->decrypt( $raw, $key );
		$decoded   = json_decode( $plaintext, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );

		return $decoded;
	}

	private function make_provisioner( ?SecretsFile $secrets = null, ?string $configured_file = null ): SecretsStorageProvisioner {
		return new class( $secrets ?? $this->secrets, $configured_file ?? $this->path ) extends SecretsStorageProvisioner {
			public function __construct(
				SecretsFile $secrets,
				private readonly string $configured_file
			) {
				parent::__construct( secrets: $secrets );
			}

			protected function configured_path(): string {
				return $this->configured_file;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Disposable temp-dir fixture bypasses host-boundary validation.
			protected function validate_configured_candidate( string $candidate, bool $operator_configured = false, bool $verified_automatic = false ): bool {
				return true;
			}
		};
	}
}
