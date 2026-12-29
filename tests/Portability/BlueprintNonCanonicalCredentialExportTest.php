<?php
/**
 * Focused regression tests for non-canonical stored credential drift during Blueprint export (#2679).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use PHPUnit\Framework\Attributes\{After, Before, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, Package, PackageOperationService, PackageSource};
use RAN\Admin\{AdminTabRegistry, CredentialProfileService, PortabilityController, ProviderSettingsPresenter, ProviderTabLinks};
use RAN\Deployment\{DeploymentCoordinator, RepositoryBranchCheckEvidenceStore};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\Portability\{BlueprintArchive, BlueprintRepositoryVerifier, BlueprintReviewer, LocalSecretStoreUnavailable, ManagedPackageBlueprintExporter, PortabilityApplicationService};
use RAN\RepositoryProvider\{InvalidCredentialInput, ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog};
use RAN\RepositoryProvider\Admin\{CredentialFieldMetadata, CredentialKindMetadata, ProviderAdminMetadata};
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\{SecretsFile, SecretsRuntimeAvailability, SecretsStorageUnavailable};
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, CapturesBoosterLog, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore, StubRepositoryProvider, TempDirectoryTrait};
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

/**
 * Verifies non-canonical stored credential detection, exporter/controller error classification,
 * pre-export presenter/view surfacing, re-save canonicalization, and 4-layer secret non-leakage.
 */
final class BlueprintNonCanonicalCredentialExportTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	private const string PASSWORD      = 'correct-horse-battery-staple';
	private const string SECRET_CANARY = 'ghp_NonCanonicalDriftCanary1234567890abcd';

	/** @var list<string> */
	private array $store_paths = array();

	#[Before]
	protected function set_up_globals(): void {
		$_POST = array();
		unset(
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_capabilities'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_storage_test_options']
		);
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;
	}

	#[After]
	protected function tear_down_stores(): void {
		$this->stop_log_capture();
		foreach ( $this->store_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
		$this->store_paths = array();
		$_POST             = array();
		unset(
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_capabilities'],
			$GLOBALS['ran_booster_package_view_multisite']
		);
	}

	public function test_secrets_file_flags_only_active_non_canonical_credentials_for_the_requested_provider(): void {
		$path              = $this->seed_legacy_store();
		list( , $secrets ) = $this->github_registry_and_secrets( $path );

		self::assertTrue( $secrets->has_healthy_managed_storage() );
		$secrets->assert_managed_storage_ready();
		self::assertSame( array( 'legacy-classic' ), $secrets->non_canonical_credential_ids( 'gh' ) );
		self::assertSame( array(), $secrets->non_canonical_credential_ids( 'bb' ) );

		$unavailable = new SecretsFile( $path, array(), new ProviderSecretPolicyCatalog(), availability: new SecretsRuntimeAvailability( false, false ) );
		self::assertSame( array(), $unavailable->non_canonical_credential_ids( 'gh' ) );
	}

	public function test_exporter_distinguishes_non_canonical_drift_from_storage_unavailability_without_leaking_secrets(): void {
		$path              = $this->seed_legacy_store();
		list( , $secrets ) = $this->github_registry_and_secrets( $path );
		$exporter          = $this->exporter(
			$secrets,
			array(
				'plugin/legacy.php'    => $this->package( 'plugin/legacy.php', 'legacy-classic' ),
				'plugin/canonical.php' => $this->package( 'plugin/canonical.php', 'canonical-classic' ),
			)
		);

		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Enable exception frame args to prove secret non-leakage at runtime.
		$previous_ignore_args = ini_set( 'zend.exception_ignore_args', '0' );
		try {
			$drift = self::assert_throws(
				InvalidCredentialInput::class,
				static fn () => $exporter->export( array( 'gh' => array( 'legacy-classic' ) ) ),
				'Non-canonical stored credential must fail as InvalidCredentialInput, not LocalSecretStoreUnavailable.'
			);
			self::assertNotInstanceOf( LocalSecretStoreUnavailable::class, $drift );
			self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $drift->reason );
			self::assertStringContainsString( 'reviewed and re-saved', $drift->getMessage() );
			self::assertNull( $drift->getPrevious() );
			self::assertFalse( self::value_contains( $drift->getTrace(), self::SECRET_CANARY ) );
			self::assertStringNotContainsString( self::SECRET_CANARY, $drift->getTraceAsString() . $drift->getMessage() );
		} finally {
			if ( false !== $previous_ignore_args ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore process ini setting after trace check.
				ini_set( 'zend.exception_ignore_args', $previous_ignore_args );
			}
		}

		$blueprint = $exporter->export( array( 'gh' => array( 'canonical-classic' ) ) );
		self::assertCount( 1, $blueprint->credentials );
		self::assertSame( 'Canonical Classic', $blueprint->credentials[0]->label );

		// Mid-read SecretsStorageUnavailable from credential_material() still classifies as LocalSecretStoreUnavailable.
		$mid_read_failure = new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( null, array() );
			}
			public function assert_managed_storage_ready(): void {}
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
				unset( $provider, $id );
				throw new SecretsStorageUnavailable( 'Sidecar disappeared mid-read.', SecretsStorageUnavailable::REASON_FILE_MISSING );
			}
		};
		self::assert_throws(
			LocalSecretStoreUnavailable::class,
			fn () => $this->exporter(
				$mid_read_failure,
				array( 'plugin/legacy.php' => $this->package( 'plugin/legacy.php', 'legacy-classic' ) )
			)->export( array( 'gh' => array( 'legacy-classic' ) ) )
		);
	}

	public function test_controller_handle_export_surfaces_actionable_credentials_recovery_instead_of_storage_error(): void {
		$path                       = $this->seed_legacy_store();
		list( $registry, $secrets ) = $this->github_registry_and_secrets( $path );
		$plugins                    = array(
			'plugin/legacy.php' => $this->package( 'plugin/legacy.php', 'legacy-classic' ),
			'plugin/bb.php'     => $this->package( 'plugin/bb.php', 'bb-profile', 'bb' ),
		);
		$expected_message           = 'A selected repository credential needs to be reviewed and re-saved in Credentials settings before it can be exported.';
		$expected_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';

		$this->set_export_post( array( 'gh' => array( 'legacy-classic' ) ), true );
		$this->start_log_capture();
		$json  = $this->controller( $registry, $secrets, $plugins )->handle_export();
		$lines = $this->captured_log_lines();
		$this->stop_log_capture();

		self::assertSame(
			array( 409, $expected_message, $expected_url, 'Credentials settings' ),
			array( $json['status'] ?? null, $json['data']['message'] ?? null, $json['data']['link']['url'] ?? null, $json['data']['link']['label'] ?? null )
		);
		self::assert_omits_all( (string) wp_json_encode( array( $json, $lines ) ), array( 'Encrypted credential storage', 'ran-booster-storage', self::SECRET_CANARY ) );

		// Non-JSON (no-JS) export renders the same linked recovery guidance via wp_die().
		$this->set_export_post( array( 'gh' => array( 'legacy-classic' ) ), false );
		$die = self::assert_throws( RuntimeException::class, fn (): mixed => $this->controller( $registry, $secrets, $plugins )->handle_export() );
		self::assertStringContainsString( '<a href="' . esc_url( $expected_url ) . '">Credentials settings</a>', $die->getMessage() );
		self::assertStringNotContainsString( 'Encrypted credential storage', $die->getMessage() );

		// Multi-provider selection or unavailable provider tab omits the single-provider link.
		$this->set_export_post(
			array(
				'gh' => array( 'legacy-classic' ),
				'bb' => array( 'bb-profile' ),
			),
			true
		);
		$multi = $this->controller( $registry, $secrets, $plugins )->handle_export();
		self::assertSame( array( 409, $expected_message, false ), array( $multi['status'] ?? null, $multi['data']['message'] ?? null, array_key_exists( 'link', $multi['data'] ?? array() ) ) );

		$this->set_export_post( array( 'gh' => array( 'legacy-classic' ) ), true );
		$unavailable_links = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry() ) );
		$unlinked          = $this->controller( $registry, $secrets, $plugins, $unavailable_links )->handle_export();
		self::assertSame( array( 409, false ), array( $unlinked['status'] ?? null, array_key_exists( 'link', $unlinked['data'] ?? array() ) ) );
	}

	#[RunInSeparateProcess]
	public function test_presenter_and_view_flag_non_canonical_credentials_before_export_with_authority_gated_link(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$path                       = $this->seed_legacy_store();
		list( $registry, $secrets ) = $this->github_registry_and_secrets( $path );
		$lookups                    = new InMemoryPublicRepositoryLookupProfileStore();
		$presenter                  = new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader(), $lookups );

		$groups = $presenter->build_portability_credentials(
			array(
				'gh' => array(
					'legacy-classic'    => array(
						array(
							'index' => 0,
							'name'  => 'Legacy Plugin',
							'type'  => 'plugin',
						),
					),
					'canonical-classic' => array(
						array(
							'index' => 1,
							'name'  => 'Canonical Plugin',
							'type'  => 'plugin',
						),
					),
				),
			)
		);

		$by_id = array_column( $groups[0]['credentials'], null, 'id' );
		self::assertSame( array( 'id', 'label', 'kind_label', 'available', 'reason', 'destroy_on', 'packages', 'public_lookup' ), array_keys( $by_id['legacy-classic'] ) );
		self::assertSame( array( false, 'non_canonical', true, '' ), array( $by_id['legacy-classic']['available'], $by_id['legacy-classic']['reason'], $by_id['canonical-classic']['available'], $by_id['canonical-classic']['reason'] ) );
		self::assertStringNotContainsString( self::SECRET_CANARY, (string) wp_json_encode( $groups ) );

		// Unassociated drifted credentials stay 'unassociated' until designated as public lookup.
		$unassociated = array_column( $presenter->build_portability_credentials( array() )[0]['credentials'], null, 'id' );
		self::assertSame( 'unassociated', $unassociated['legacy-classic']['reason'] );
		$lookups->profiles = array( 'gh' => 'legacy-classic' );
		$as_lookup         = array_column( $presenter->build_portability_credentials( array() )[0]['credentials'], null, 'id' );
		self::assertSame( array( false, 'non_canonical', true ), array( $as_lookup['legacy-classic']['available'], $as_lookup['legacy-classic']['reason'], $as_lookup['legacy-classic']['public_lookup'] ) );

		// Rendered view disables the drifted credential, escapes labels, and gates the Credentials link on CredentialAuthority.
		$xss_groups             = $groups;
		$xss_groups[0]['label'] = 'Git<script>Hub';
		$authorized_html        = $this->render_portability_view( $xss_groups );
		self::assert_contains_all(
			$authorized_html,
			array(
				'name="credentials[gh][]" value="canonical-classic"',
				'Unavailable for transfer',
				'This saved credential needs to be reviewed and re-saved before it can be exported.',
				'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials"',
				'Review in Git&lt;script&gt;Hub Credentials',
			)
		);
		self::assert_omits_all( $authorized_html, array( 'value="legacy-classic"', '<script>', self::SECRET_CANARY ) );

		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$unauthorized_html                                    = $this->render_portability_view( $groups );
		self::assertStringContainsString( 'This saved credential needs to be reviewed and re-saved before it can be exported.', $unauthorized_html );
		self::assertStringNotContainsString( 'view=credentials', $unauthorized_html );
	}

	public function test_resaving_legacy_classic_credential_canonicalizes_storage_and_restores_blueprint_export(): void {
		$path                       = $this->seed_legacy_store();
		list( $registry, $secrets ) = $this->github_registry_and_secrets( $path );
		$lock                       = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( true );
		$service = new CredentialProfileService(
			$registry,
			$secrets,
			$lock,
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$this->createStub( RepositoryBranchCheckEvidenceStore::class )
		);

		self::assertSame( array( 'owner' => '' ), $secrets->credential_profiles( 'gh' )['legacy-classic']['configuration'] );
		self::assertSame( array( 'legacy-classic' ), $secrets->non_canonical_credential_ids( 'gh' ) );

		// Re-saving without re-entering the secret canonicalizes {"owner": ""} -> [] and retains the secret.
		$saved = $service->save( ProviderCode::parse( 'gh' ), 'legacy-classic', 'Legacy Classic', 'classic', array( 'owner' => '' ), '' );
		self::assertSame( 'legacy-classic', $saved['id'] );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' )['legacy-classic']['configuration'] );
		self::assertSame( array(), $secrets->non_canonical_credential_ids( 'gh' ) );
		self::assertSame( self::SECRET_CANARY, $secrets->credential_material( 'gh', 'legacy-classic' )['secret'] ?? null );

		$blueprint = $this->exporter(
			$secrets,
			array( 'plugin/legacy.php' => $this->package( 'plugin/legacy.php', 'legacy-classic' ) )
		)->export( array( 'gh' => array( 'legacy-classic' ) ) );
		self::assertCount( 1, $blueprint->credentials );
		self::assertSame( self::SECRET_CANARY, $blueprint->credentials[0]->reveal_secret() );
	}

	/** Seed a real encrypted sidecar containing legacy non-canonical and canonical records. */
	private function seed_legacy_store(): string {
		$path                = $this->make_temp_dir( 'ran-booster-non-canonical-' ) . '/secrets.php';
		$this->store_paths[] = $path;
		$unpolicied          = SecretsFileTestFactory::create( $path, array(), new ProviderSecretPolicyCatalog() );
		$records             = array(
			array( 'gh', 'legacy-classic', 'Legacy Classic', 'classic', array( 'owner' => '' ), array(), self::SECRET_CANARY ),
			array( 'gh', 'canonical-classic', 'Canonical Classic', 'classic', array(), array(), 'ghp_' . str_repeat( 'b', 36 ) ),
			array(
				'gh',
				'expired-legacy',
				'Expired Legacy',
				'classic',
				array( 'owner' => '' ),
				array(
					'self_destruct' => true,
					'destroy_on'    => '2020-01-01',
				),
				'ghp_' . str_repeat( 'c', 36 ),
			),
			array( 'bb', 'bb-profile', 'Bitbucket Token', 'token', array(), array(), 'bb-secret-' . str_repeat( 'd', 24 ) ),
		);
		foreach ( $records as list( $provider, $id, $label, $kind, $config, $extra, $secret ) ) {
			$unpolicied->save_credential(
				$provider,
				$id,
				array(
					'label'         => $label,
					'kind'          => $kind,
					'configuration' => $config,
				) + $extra,
				$secret
			);
		}

		return $path;
	}

	/** @return array{0: ProviderRegistry, 1: SecretsFile} */
	private function github_registry_and_secrets( string $path ): array {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$kinds    = array(
			new CredentialKindMetadata(
				'fine-grained',
				'Fine-grained personal access token',
				'Personal access token',
				'github_pat_...',
				array( new CredentialFieldMetadata( 'owner', 'Resource owner', 'text', true ) ),
				'Fine-grained PAT'
			),
			new CredentialKindMetadata( 'classic', 'Classic personal access token', 'Personal access token', 'ghp_...', array(), 'Classic PAT' ),
		);
		$policy   = new StandardCredentialPolicy(
			ProviderCode::parse( 'gh' ),
			$kinds,
			host_validator: static fn ( string $kind, #[\SensitiveParameter] array $configuration ): array => 'classic' === $kind ? array() : $configuration
		);
		$metadata = new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://github.com',
			'Owner',
			new ProviderAdminMetadata( $kinds, array() )
		);
		$registry->register(
			new class( $metadata, $policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier {
				public function __construct(
					ProviderMetadata $metadata,
					private readonly ProviderCredentialPolicy $policy
				) {
					parent::__construct( $metadata );
				}
				public function get_credential_policy(): ProviderCredentialPolicy {
					return $this->policy;
				}
			}
		);

		return array( $registry, SecretsFileTestFactory::create( $path, array(), $catalog ) );
	}

	/** @param array<string, Package> $plugins */
	private function exporter( SecretsFile $secrets, array $plugins ): ManagedPackageBlueprintExporter {
		$plugin_repo = $this->createStub( PluginRepository::class );
		$theme_repo  = $this->createStub( ThemeRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );

		return new ManagedPackageBlueprintExporter( $plugin_repo, $theme_repo, $secrets );
	}

	/** @param array<string, Package> $plugins */
	private function controller(
		ProviderRegistry $registry,
		SecretsFile $secrets,
		array $plugins,
		?ProviderTabLinks $links = null
	): PortabilityController {
		$plugin_repo = $this->createStub( PluginRepository::class );
		$theme_repo  = $this->createStub( ThemeRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$lock       = $this->createStub( WordPressUpdaterLock::class );
		$operations = new PackageOperationService(
			$plugin_repo,
			$theme_repo,
			$this->createStub( DeploymentCoordinator::class ),
			new PackageRemovalService( $plugin_repo, $theme_repo, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock
		);

		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugin_repo, $theme_repo, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugin_repo, $theme_repo ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				$operations,
				$secrets
			),
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			$links
		);
	}

	/** @param array<string, list<string>> $credentials */
	private function set_export_post( array $credentials, bool $json ): void {
		$_POST = array(
			'packages'              => array( 'plugin' => array( 'plugin/legacy.php', 'plugin/bb.php' ) ),
			'credentials'           => $credentials,
			'password'              => self::PASSWORD,
			'password_confirmation' => self::PASSWORD,
		);
		if ( $json ) {
			$_POST['response_format'] = 'json';
		}
	}

	/** @param list<array<string, mixed>> $groups */
	private function render_portability_view( array $groups ): string {
		$portability_export_rows              = array(
			array(
				'name'       => 'Legacy Plugin',
				'identifier' => 'plugin/legacy.php',
				'type'       => 'plugin',
			),
		);
		$portability_export_credential_groups = $groups;
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/portability.php';
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private static function value_contains( mixed $value, string $needle ): bool {
		if ( is_string( $value ) ) {
			return str_contains( $value, $needle );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $entry ) {
				if ( ( is_string( $key ) && str_contains( $key, $needle ) ) || self::value_contains( $entry, $needle ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function package( string $identifier, string $credential_id, string $provider = 'gh' ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_display_name' )->willReturn( 'Example Plugin' );
		$package->method( 'get_slug' )->willReturn( 'example' );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_provider_repository_id' )->willReturn( 'repo-id' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, 'owner/repository', 'repo-id', 'main', true, $credential_id ) );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'is_private' )->willReturn( true );
		$package->method( 'get_subdirectory' )->willReturn( null );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_source_revision' )->willReturn( 1 );

		return $package;
	}
}
