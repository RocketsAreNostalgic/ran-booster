<?php
/**
 * Storage-origin recording, read-only mismatch detection, confirmation, and non-leakage tests (#2269).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
use RAN\Tests\Support\AssertsExceptions;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

/** Verifies storage site-origin normalization, read-only checks, confirmation, codec rules, and non-leakage. */
final class StorageSiteOriginTest extends TestCase {
	use AssertsExceptions;

	private const ORIGIN_CANARY = 'secret-live-origin-canary.example.test';

	private string $directory;
	private string $path;
	private InMemorySiteKeyStore $key_store;
	private EncryptedSecretsEnvelopeCodec $codec;
	private SecretsFile $secrets;

	#[Before]
	protected function set_up_storage_origin_fixture(): void {
		$this->directory = sys_get_temp_dir() . '/ran-booster-site-origin-' . bin2hex( random_bytes( 8 ) );
		$this->make_dir( $this->directory );
		$this->path = $this->directory . '/ran-booster-store.json';
		$this->reset_storage();
	}

	#[After]
	protected function tear_down_storage_origin_fixture(): void {
		unset( $GLOBALS['ran_booster_test_home_url'], $GLOBALS['ran_booster_test_capabilities'] );
		InMemorySiteKeyStore::reset();
		$this->remove_store_dir( $this->directory, $this->path );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_origin_recording_comparison_copy_confirmation_and_validation(): void {
		// Site address normalization and read-only comparison never mutate storage.
		$this->save_credential( 'cred_live', 'Live token' );
		$before            = hash_file( 'sha256', $this->path );
		$equivalence_cases = array(
			'same address'      => array( 'https://live.example.test/', false ),
			'http vs https'     => array( 'http://live.example.test', false ),
			'leading www added' => array( 'https://www.live.example.test/', false ),
			'uppercase and www' => array( 'http://WWW.LIVE.EXAMPLE.TEST', false ),
			'different host'    => array( 'https://staging.example.test', true ),
			'different subpath' => array( 'https://live.example.test/staging', true ),
			'different port'    => array( 'https://live.example.test:8443', true ),
		);
		foreach ( $equivalence_cases as $label => list( $current_home, $expect_mismatch ) ) {
			$GLOBALS['ran_booster_test_home_url'] = $current_home;
			$provisioner                          = $this->make_provisioner();
			$status                               = $provisioner->status();
			self::assertSame( SecretsStorageProvisioningResult::STORAGE_HEALTHY, $status->status(), $label );
			self::assertSame( $expect_mismatch, $status->site_origin_mismatch(), $label );
			self::assertSame( $expect_mismatch, $provisioner->has_site_origin_mismatch(), $label );
			self::assertSame( $before, hash_file( 'sha256', $this->path ), $label . ': read-only checks must never modify storage.' );
		}

		// Legacy unrecorded file opens quietly; passive housekeeping never stamps origin; explicit write stamps it.
		$this->reset_storage();
		$key = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
		$this->key_store->seed( $key );
		$legacy_entry    = static fn ( string $label, string $secret, string $destroy_on, string $tag_char ): array => array(
			'label'         => $label,
			'kind'          => 'token',
			'configuration' => array(),
			'secret'        => $secret,
			'self_destruct' => true,
			'destroy_on'    => $destroy_on,
			'material_tag'  => str_repeat( $tag_char, 32 ),
		);
		$legacy_document = array(
			'schema_version'         => SecretsFile::SCHEMA_VERSION,
			SecretsFile::CREDENTIALS => array(
				'gh' => array(
					'cred_active'  => $legacy_entry( 'Active legacy token', 'synthetic-legacy-active-secret', '2099-12-31', 'b' ),
					'cred_expired' => $legacy_entry( 'Expired legacy token', 'synthetic-legacy-secret', '2020-01-01', 'a' ),
				),
			),
			SecretsFile::WEBHOOKS    => array(),
		);
		$document_codec  = new SecretsDocumentCodec( array(), new ProviderSecretPolicyCatalog() );
		$this->write_store_files( $this->codec->encrypt( $document_codec->encode_canonical( $legacy_document ), $key ) );
		$before = hash_file( 'sha256', $this->path );

		$GLOBALS['ran_booster_test_home_url'] = 'https://staging.example.test/';
		self::assertFalse( $this->make_provisioner()->has_site_origin_mismatch() );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );

		self::assertSame( array( 'gh' => array( 'cred_expired' ) ), $this->secrets->purge_expired_credentials() );
		self::assertTrue( $this->secrets->record_credential_provider_expiry( 'gh', 'cred_active', '2099-06-01', str_repeat( 'b', 32 ) ) );
		self::assertArrayNotHasKey( SecretsFile::SITE_ORIGIN, $this->decoded_document() );

		$this->save_credential( 'cred_fresh', 'Fresh token' );
		self::assertSame( 'staging.example.test', $this->decoded_document()[ SecretsFile::SITE_ORIGIN ] ?? null );

		// Copied file in a separate folder warns until confirmed without mutating the source file.
		$this->reset_storage();
		$this->save_credential( 'cred_live', 'Live token' );
		$source_hash = hash_file( 'sha256', $this->path );
		$copy_dir    = $this->directory . '/copied-site';
		$copy_path   = $copy_dir . '/ran-booster-store.json';
		$this->make_dir( $copy_dir );
		try {
			$this->write_store_files( $this->read_file_contents( $this->path ), $copy_path );
			$copy_key_store = new InMemorySiteKeyStore( $copy_path );
			$copy_key_store->seed( (string) $this->key_store->load( false ) );
			$copy_secrets     = new SecretsFile( $copy_path, array(), new ProviderSecretPolicyCatalog(), $copy_key_store, $this->codec );
			$copy_provisioner = $this->make_provisioner( $copy_secrets, $copy_path );

			$GLOBALS['ran_booster_test_home_url'] = 'https://staging.example.test/';
			self::assertTrue( $copy_provisioner->has_site_origin_mismatch() );
			$this->save_credential( 'cred_copy', 'Copy', $copy_secrets );
			self::assertTrue( $copy_provisioner->has_site_origin_mismatch() );
			self::assertSame( 'site_origin_confirmed', $copy_provisioner->confirm_site_origin()->code() );
			self::assertFalse( $copy_provisioner->has_site_origin_mismatch() );
			self::assertSame( $source_hash, hash_file( 'sha256', $this->path ) );
			$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/';
			self::assertFalse( $this->make_provisioner()->has_site_origin_mismatch() );
		} finally {
			$this->remove_store_dir( $copy_dir, $copy_path );
		}

		// Ordinary writes stay warn-only and never overwrite mismatched origin until explicitly confirmed.
		$this->reset_storage();
		$this->save_credential( 'cred_live', 'Live token' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://staging.example.test/';

		$this->save_credential( 'cred_extra', 'Extra token' );
		self::assertTrue( $this->secrets->delete_credential( 'gh', 'cred_extra' ) );
		self::assertSame( 'live.example.test', $this->decoded_document()[ SecretsFile::SITE_ORIGIN ] ?? null );
		$provisioner = $this->make_provisioner();
		self::assertTrue( $provisioner->has_site_origin_mismatch() );

		$confirmed = $provisioner->confirm_site_origin();
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_HEALTHY, $confirmed->status() );
		self::assertSame( 'site_origin_confirmed', $confirmed->code() );
		self::assertFalse( $confirmed->site_origin_mismatch() );
		self::assertSame( 'staging.example.test', $this->decoded_document()[ SecretsFile::SITE_ORIGIN ] ?? null );
		self::assertFalse( $provisioner->has_site_origin_mismatch() );

		$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/';
		self::assertTrue( $provisioner->has_site_origin_mismatch() );

		// confirm_site_origin refuses to create empty storage.
		$this->reset_storage();
		$empty_result = $this->make_provisioner()->confirm_site_origin();
		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $empty_result->status() );
		self::assertSame( 'site_origin_confirm_unavailable', $empty_result->code() );
		self::assertFalse( file_exists( $this->path ) );
		self::assertNull( $this->key_store->load( false ) );

		// Codec rejects malformed or non-canonical site_origin documents.
		$base              = array(
			'schema_version'         => SecretsFile::SCHEMA_VERSION,
			SecretsFile::CREDENTIALS => array(),
			SecretsFile::WEBHOOKS    => array(),
		);
		$invalid_documents = array(
			'empty string'            => $base + array( SecretsFile::SITE_ORIGIN => '' ),
			'whitespace padded'       => $base + array( SecretsFile::SITE_ORIGIN => ' live.example.test ' ),
			'overlong (> 2048 bytes)' => $base + array( SecretsFile::SITE_ORIGIN => 'live.example.test/' . str_repeat( 'a', 2031 ) ),
			'control char'            => $base + array( SecretsFile::SITE_ORIGIN => "live.example.test\n" ),
			'non-string'              => $base + array( SecretsFile::SITE_ORIGIN => 123 ),
			'non-canonical key order' => array(
				SecretsFile::SITE_ORIGIN => 'live.example.test',
				'schema_version'         => SecretsFile::SCHEMA_VERSION,
				SecretsFile::CREDENTIALS => array(),
				SecretsFile::WEBHOOKS    => array(),
			),
		);
		foreach ( $invalid_documents as $label => $raw ) {
			self::assert_throws( \RuntimeException::class, static fn () => $document_codec->validate_document( $raw ), $label );
		}

		// Optional site_origin recording skips invalid home_url without blocking credential writes.
		$this->reset_storage();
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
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

		foreach ( array(
			'status message'  => $status->message(),
			'storage summary' => (string) wp_json_encode( $summary ),
			'setup presenter' => (string) wp_json_encode( $setup ),
			'support report'  => $report['text'],
		) as $label => $surface ) {
			self::assertStringNotContainsString( self::ORIGIN_CANARY, $surface, $label );
		}
	}

	private function reset_storage(): void {
		$this->remove_store_dir( $this->directory, $this->path, false );
		InMemorySiteKeyStore::reset();
		$this->key_store                      = new InMemorySiteKeyStore( $this->path );
		$this->codec                          = new EncryptedSecretsEnvelopeCodec();
		$this->secrets                        = new SecretsFile( $this->path, array(), new ProviderSecretPolicyCatalog(), $this->key_store, $this->codec );
		$GLOBALS['ran_booster_test_home_url'] = 'https://live.example.test/';
	}

	private function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated test storage directory.
		self::assertTrue( mkdir( $path, 0700 ) );
	}

	private function remove_store_dir( string $directory, string $path, bool $remove_dir = true ): void {
		foreach ( array( $path, $path . '.lock' ) as $file ) {
			if ( file_exists( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test file.
				unlink( $file );
			}
		}
		if ( $remove_dir && is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test directory.
			rmdir( $directory );
		}
	}

	private function save_credential( string $id, string $label, ?SecretsFile $secrets = null ): void {
		( $secrets ?? $this->secrets )->save_credential(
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

	private function write_store_files( string $envelope, ?string $path = null ): void {
		$target = $path ?? $this->path;
		foreach ( array(
			$target           => $envelope,
			$target . '.lock' => '',
		) as $file => $contents ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable isolated storage fixture.
			self::assertNotFalse( file_put_contents( $file, $contents ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on disposable isolated storage fixture.
			self::assertTrue( chmod( $file, 0600 ) );
		}
	}

	private function read_file_contents( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read disposable isolated fixture file.
		return (string) file_get_contents( $path );
	}

	/** @return array<string, mixed> */
	private function decoded_document(): array {
		$key = $this->key_store->load( false );
		self::assertIsString( $key );
		$plaintext = $this->codec->decrypt( $this->read_file_contents( $this->path ), $key );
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
