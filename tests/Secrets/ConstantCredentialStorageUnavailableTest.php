<?php
/**
 * Unit tests for read-only constant credential parity when encrypted storage is unavailable (#2086).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\CredentialExpiryReport;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsRuntimeAvailability;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\WordPress\WordPressUpdaterLock;

require_once __DIR__ . '/MaterialTagWordPressFunctions.php';

/** Proves constant credential readback, validation, and UI presentation when encrypted storage is unavailable. */
final class ConstantCredentialStorageUnavailableTest extends TestCase {

	/** @return array<string, array{bool, bool}> */
	public static function unavailable_runtime_states(): array {
		return array(
			'missing sodium' => array( false, false ),
			'multisite'      => array( true, true ),
		);
	}

	#[DataProvider( 'unavailable_runtime_states' )]
	public function test_constant_profile_and_null_id_material_work_when_runtime_is_unavailable( bool $sodium, bool $multisite ): void {
		$policies = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'gh' ), self::standardized_policy( 'gh', 'RAN_BOOSTER_GH_TOKEN' ), null );

		$secret  = 'ghp_UnavailableRuntimeConstantCanary123456';
		$secrets = new SecretsFile(
			path: '/nonexistent/ran-booster-store.json',
			constants: array( 'RAN_BOOSTER_GH_TOKEN' => $secret ),
			provider_policies: $policies,
			availability: new SecretsRuntimeAvailability( $sodium, $multisite )
		);

		self::assertTrue( $secrets->is_runtime_unavailable() );

		$profiles = $secrets->credential_profiles( 'gh' );
		self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), array_keys( $profiles ) );
		self::assertSame( 'constant', $profiles[ SecretsFile::CONSTANT_PROFILE ]['source'] );
		self::assertTrue( $profiles[ SecretsFile::CONSTANT_PROFILE ]['immutable'] );
		self::assertArrayNotHasKey( 'secret', $profiles[ SecretsFile::CONSTANT_PROFILE ] );
		self::assertSame( $profiles, $secrets->credential_profiles_including_temporary( 'gh' ) );
		self::assertSame( $profiles[ SecretsFile::CONSTANT_PROFILE ], $secrets->constant_credential_profile( 'gh' ) );

		// Null, empty, and explicit constant IDs all resolve the read-only constant without touching sidecar storage.
		foreach ( array( null, '', SecretsFile::CONSTANT_PROFILE ) as $id ) {
			self::assertTrue( $secrets->has_available_credential( 'gh', $id ) );
			$material = $secrets->credential_material( 'gh', $id );
			self::assertNotNull( $material );
			self::assertSame( $secret, $material['secret'] );
			self::assertSame( SecretsFile::CONSTANT_PROFILE, $material['id'] );
		}

		// Explicit file credential IDs and webhooks still fail closed when storage is unavailable.
		self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
		try {
			$secrets->credential_material( 'gh', 'cred_saved_in_file' );
			self::fail( 'File credential material must fail closed when runtime is unavailable.' );
		} catch ( SecretsStorageUnavailable ) {
			$this->addToAssertionCount( 1 );
		}
		try {
			$secrets->webhook_materials( 'gh' );
			self::fail( 'Webhook materials must fail closed when runtime is unavailable.' );
		} catch ( SecretsStorageUnavailable ) {
			$this->addToAssertionCount( 1 );
		}
	}

	public function test_null_id_material_fails_closed_without_constant_when_runtime_is_unavailable(): void {
		$policies = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'gh' ), self::standardized_policy( 'gh', 'RAN_BOOSTER_GH_TOKEN' ), null );
		$secrets = new SecretsFile(
			constants: array(),
			provider_policies: $policies,
			availability: new SecretsRuntimeAvailability( false, false )
		);

		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		self::assertNull( $secrets->constant_credential_profile( 'gh' ) );
		$this->expectException( SecretsStorageUnavailable::class );
		$secrets->credential_material( 'gh', null );
	}

	public function test_broken_sidecar_keeps_constant_material_and_readonly_validate_working_without_writes(): void {
		$directory = sys_get_temp_dir() . '/ran-const-broken-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated test directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$path = $directory . '/ran-booster-store.json';
		try {
			$policies = new ProviderSecretPolicyCatalog();
			$store    = null;
			$provider = self::provider_fixture(
				'gh',
				'RAN_BOOSTER_GH_TOKEN',
				static function () use ( &$store ): ?ProviderCredentialStore {
					return $store;
				}
			);
			$registry = new ProviderRegistry( array( $provider ), $policies );

			// Broken sidecar: file exists with unreadable mode 0000 and no matching site key.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable broken sidecar fixture.
			file_put_contents( $path, 'corrupted-ciphertext' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Force unreadable sidecar failure.
			chmod( $path, 0000 );

			$secret  = 'ghp_BrokenSidecarConstantCanary7890123';
			$secrets = SecretsFileTestFactory::create(
				$path,
				array( 'RAN_BOOSTER_GH_TOKEN' => $secret ),
				$policies
			);
			$store   = $secrets->credentials_for( 'gh' );

			// Direct constant material readback succeeds with both null and 'constant' IDs.
			self::assertSame( $secret, $secrets->credential_material( 'gh', null )['secret'] ?? null );
			self::assertSame( $secret, $secrets->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE )['secret'] ?? null );
			self::assertNotNull( $secrets->constant_credential_profile( 'gh' ) );

			// Validate action runs read-only with ZERO sidecar writes (lock file is never created, sidecar bytes untouched).
			$observations = new InMemoryCredentialExpiryObservationStore();
			$observations->read_material_tags_with( $secrets->credential_material_tag( ... ) );
			$service = new CredentialProfileService(
				$registry,
				$secrets,
				new WordPressUpdaterLock(),
				new CredentialUsageReader(),
				new PublicRepositoryLookupProfileStore(),
				$observations,
				new RepositoryBranchCheckEvidenceStore()
			);
			$result  = $service->check_credential( ProviderCode::parse( 'gh' ), SecretsFile::CONSTANT_PROFILE );

			self::assertNotNull( $result );
			self::assertTrue( $result->is_valid() );
			self::assertFileDoesNotExist( $path . '.lock' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions to inspect unchanged fixture bytes.
			chmod( $path, 0600 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify zero sidecar writes.
			self::assertSame( 'corrupted-ciphertext', file_get_contents( $path ) );
			self::assertSame( '2026-12-31T23:59:59Z', $observations->get( 'gh', SecretsFile::CONSTANT_PROFILE )['provider_expires_at'] ?? null );
		} finally {
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Cleanup permissions.
				chmod( $path, 0600 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture file.
				unlink( $path );
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup fixture directory.
				rmdir( $directory );
			}
		}
	}

	public function test_presenter_exposes_constant_profile_on_credentials_and_package_picker_while_gating_writes(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$policies = new ProviderSecretPolicyCatalog();
		$provider = self::provider_fixture( 'gh', 'RAN_BOOSTER_GH_TOKEN' );
		$registry = new ProviderRegistry( array( $provider ), $policies );
		$secrets  = new SecretsFile(
			path: '/nonexistent/ran-booster-store.json',
			constants: array( 'RAN_BOOSTER_GH_TOKEN' => 'ghp_UiConstantCanary1234567890' ),
			provider_policies: $policies,
			availability: new SecretsRuntimeAvailability( false, false )
		);

		$presenter = new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new CredentialUsageReader(),
			expiry_observations: new InMemoryCredentialExpiryObservationStore()
		);

		$presented = $presenter->build( 'gh' );
		self::assertTrue( $presented['secrets_storage_unavailable'] );
		self::assertCount( 1, $presented['credential_profiles'] );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $presented['credential_profiles'][0]['id'] );
		self::assertFalse( $presented['credential_profiles'][0]['editable'] );
		self::assertSame( array(), $presented['webhook_profiles'] );

		// Package connect/edit provider options include the read-only constant profile.
		$package_form    = $presenter->build_package_form( 'gh' );
		$package_options = $package_form['providers'];
		self::assertCount( 1, $package_options );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $package_options[0]['credential_profiles'][0]['id'] ?? null );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $package_options[0]['default_credential_id'] );

		// List presenter keeps write actions/forms gated while exposing the constant row.
		$projected = ( new ProviderProfileListPresenter() )->project(
			$presented + array(
				'provider_view'           => 'credentials',
				'provider_list_state'     => array(
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'search'   => '',
					'orderby'  => 'label',
					'order'    => 'asc',
					'paged'    => 1,
					'per_page' => 20,
				),
				'credential_form_request' => array( 'open' => true ),
			)
		);
		self::assertTrue( $projected['storage_unavailable'] );
		self::assertFalse( $projected['has_credential_settings'] );
		self::assertFalse( $projected['credential_form']['open'] );
		self::assertSame( 1, $projected['credential_row_count'] );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $projected['credential_list']['rows'][0]['id'] ?? null );
	}

	private static function standardized_policy( string $code, string $constant_name ): ProviderCredentialPolicy {
		return new StandardCredentialPolicy(
			ProviderCode::parse( $code ),
			array( new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', '', array(), 'Classic' ) ),
			constant_names: array( $constant_name ),
			from_constants: static function ( #[\SensitiveParameter] array $constants ) use ( $constant_name ): ?array {
				$value = $constants[ $constant_name ] ?? null;
				if ( ! is_string( $value ) || '' === trim( $value ) ) {
					return null;
				}

				return array(
					'label'         => 'Deployment configuration (' . $constant_name . ')',
					'kind'          => 'classic',
					'configuration' => array(),
					'secret'        => $value,
				);
			}
		);
	}

	/** @param (\Closure(): ?ProviderCredentialStore)|null $store_resolver */
	private static function provider_fixture( string $code, string $constant_name, ?\Closure $store_resolver = null ): RepositoryProvider {
		$policy = self::standardized_policy( $code, $constant_name );

		return new class( $code, $policy, $store_resolver ) implements RepositoryProvider, ProviderCredentialPolicySupplier, CredentialValidator {
			use SuppliesProviderManualCapabilities;

			/** @param (\Closure(): ?ProviderCredentialStore)|null $store_resolver */
			public function __construct(
				private readonly string $code,
				private readonly ProviderCredentialPolicy $policy,
				private readonly ?\Closure $store_resolver
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( $this->code ),
					'GitHub',
					'https://github.com/',
					'Owner',
					new ProviderAdminMetadata(
						array( new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', '', array(), 'Classic' ) ),
						array()
					)
				);
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return new class() implements ProviderDiagnostics {
					public function diagnose( ProviderDiagnosticRequest $request ): array {
						unset( $request );
						return array();
					}
				};
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}

			public function validate_credential( ?string $credential_id = null ): CredentialValidationResult {
				$store    = null === $this->store_resolver ? null : ( $this->store_resolver )();
				$material = $store?->credential_material( $credential_id );

				return null !== $material && is_string( $material['secret'] ?? null )
					? CredentialValidationResult::valid( CredentialExpiryReport::known( '2026-12-31T23:59:59Z' ) )
					: CredentialValidationResult::invalid();
			}
		};
	}
}
