<?php
/**
 * Contract tests for non-bundled Git provider trust notices across provider settings, modals, and Transporter reviews.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\{DevelopmentSafetyNoticeController, GitHubSupplierNotice, PortabilityController, ProviderSettingsPresenter};
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCoordinator, WordPressWorkerWakeup};
use RAN\PackageOperationService;
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\Portability\{BlueprintArchive, BlueprintCredential, BlueprintPackage, BlueprintRepositoryVerifier, BlueprintReviewer, ManagedPackageBlueprintExporter, PackageBlueprint, PortabilityApplicationService};
use RAN\RepositoryProvider\{AuthenticatedWebhookDeliveryEvidenceReader, ProviderCode, ProviderCredentialStore, ProviderMetadata, ProviderRegistrationContext, ProviderRegistry, RepositoryProvider};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\{OptionsLeaseDatabase, StubRepositoryProvider, TempDirectoryTrait};
use RAN\WordPress\WordPressUpdaterLock;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';

/** Contracts for provider trust notices on bundled, replacement, and external provider surfaces. */
final class ProviderTrustNoticeTest extends TroubleshootingViewTestCase {
	use TempDirectoryTrait;

	private const THIRD_PARTY_NOTICE = 'A separate plugin provides Third-Party Git and can read its saved credentials. Only use Git provider plugins you trust.';

	public function test_provider_trust_notice_omits_bundled_github_and_names_non_bundled_suppliers(): void {
		$both = static fn (): ProviderRegistry => new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) );

		$bundled_presenter = $this->provider_presenter( GitHubSupplierState::apply( $both(), ProviderRegistry::GITHUB_BUNDLED ) );
		$expected_bb       = 'A separate plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';
		self::assertNull( $bundled_presenter->provider_trust_notice( 'gh' ) );
		self::assertSame( $expected_bb, $bundled_presenter->provider_trust_notice( 'bb' ) );

		$bundled_build = $bundled_presenter->build( 'gh' );
		self::assertIsArray( $bundled_build['provider'] );
		self::assertNull( $bundled_build['provider']['trust_notice'] );
		self::assertArrayNotHasKey( 'providerTrustDescription', $bundled_presenter->profile_list()->project( $bundled_build + array( 'provider_list_state' => $this->provider_list_state() ) ) );

		$package_providers = array_column( $bundled_presenter->build_package_form()['providers'], null, 'code' );
		self::assertNull( $package_providers['gh']['trust_notice'] ?? null );
		self::assertSame( $expected_bb, $package_providers['bb']['trust_notice'] ?? null );

		$replacement_presenter = $this->provider_presenter( GitHubSupplierState::apply( $both(), 'supplier-fixture-a', array( 'supplier-fixture-a' ) ) );
		$expected_replacement  = 'The supplier-fixture-a plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';
		self::assertSame( $expected_replacement, $replacement_presenter->provider_trust_notice( 'gh' ) );
		self::assertSame( 'The supplier-fixture-a plugin provides GitHub and can read its saved credentials. Only use Git provider plugins you trust.', $replacement_presenter->provider_trust_notice( 'gh', 'GitHub' ) );
		self::assertSame( $expected_replacement, $replacement_presenter->build( 'gh' )['provider']['trust_notice'] ?? null );
		self::assertSame( $expected_replacement, array_column( $replacement_presenter->build_package_form()['providers'], null, 'code' )['gh']['trust_notice'] ?? null );

		foreach ( array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ) as $unavailable_state ) {
			$unavailable_presenter = $this->provider_presenter( GitHubSupplierState::apply( new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ), $unavailable_state, array( 'supplier-fixture-a', 'supplier-fixture-b' ) ) );
			self::assertNull( $unavailable_presenter->provider_trust_notice( 'gh' ) );
			self::assertNull( $unavailable_presenter->build( 'gh' )['provider']['trust_notice'] ?? null );
		}
	}

	/** @return array<string, array{string, bool}> */
	public static function catalog_attribution_cases(): array {
		return array(
			'verified WP_PLUGIN_DIR extension' => array( 'wp_plugin', true ),
			'WPMU_PLUGIN_DIR spoof'            => array( 'wpmu_plugin', false ),
			'unattributed out-of-tree file'    => array( 'out_of_tree', false ),
		);
	}

	#[DataProvider( 'catalog_attribution_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_verified_first_party_catalog_extension_requires_positive_wp_plugin_dir_attribution( string $origin, bool $expect_exempt ): void {
		$root        = $this->make_temp_dir( 'ran-trust-notice-provider-' );
		$mu_root     = $this->make_temp_dir( 'ran-trust-notice-mu-' );
		$plugin_file = $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
		self::make_dir( $root . '/ran-booster-bitbucket' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Isolated catalogue fixture source.
		$fixture_source = (string) file_get_contents( dirname( __DIR__ ) . '/Troubleshooting/OfficialBitbucketProviderFixture.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Emulated active catalog plugin file.
		file_put_contents( $plugin_file, 'wp_plugin' === $origin ? $fixture_source : '<?php' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate WordPress plugin roots in a separate process.
		define( 'WP_PLUGIN_DIR', $root );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate WordPress MU-plugin root in a separate process.
		define( 'WPMU_PLUGIN_DIR', $mu_root );

		if ( 'wp_plugin' === $origin ) {
			require_once $plugin_file;
		} elseif ( 'wpmu_plugin' === $origin ) {
			$mu_file = $mu_root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
			self::make_dir( $mu_root . '/ran-booster-bitbucket' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Emulated MU-plugin spoof sharing catalog slug.
			file_put_contents( $mu_file, $fixture_source );
			require_once $mu_file;
		} else {
			require_once dirname( __DIR__ ) . '/Troubleshooting/OfficialBitbucketProviderFixture.php';
		}

		try {
			$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
			$registry                                   = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) );
			$presenter                                  = new ProviderSettingsPresenter( $registry, $this->createStub( SecretsFile::class ), new CredentialUsageReader() );

			if ( $expect_exempt ) {
				self::assertSame( 'extension', $presenter->overview_provider_facts()['bb']['source_kind'] );
				self::assertNull( $presenter->provider_trust_notice( 'bb' ) );
				self::assertNull( $presenter->provider_trust_notice_state( 'bb' ) );
				self::assertFalse( $presenter->should_show_provider_trust_banner( 'bb' ) );
				self::assertSame( array(), $presenter->provider_trust_notice_states() );

				// Mismatched class or out-of-tree factory registering the catalog code stays source_kind=null and retains the trust warning.
				$spoof_presenter = new ProviderSettingsPresenter( new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ), $this->createStub( SecretsFile::class ), new CredentialUsageReader() );
				self::assertNull( $spoof_presenter->overview_provider_facts()['bb']['source_kind'] );
				self::assertIsString( $spoof_presenter->provider_trust_notice( 'bb' ) );
				self::assertIsString( $spoof_presenter->provider_trust_notice_state( 'bb' ) );

				$split_registry = new ProviderRegistry( array(), null, fn (): ProviderCredentialStore => $this->createStub( ProviderCredentialStore::class ), fn (): AuthenticatedWebhookDeliveryEvidenceReader => $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class ) );
				$split_registry->register_with_credential_store(
					'bb',
					static function ( ProviderCredentialStore $c, AuthenticatedWebhookDeliveryEvidenceReader $d, ProviderRegistrationContext $x ): RepositoryProvider {
						unset( $c, $d, $x );
						return new \RAN\Booster\Bitbucket\BitbucketProvider();
					}
				);
				$split_presenter = new ProviderSettingsPresenter( $split_registry, $this->createStub( SecretsFile::class ), new CredentialUsageReader() );
				self::assertNull( $split_presenter->overview_provider_facts()['bb']['source_kind'] );
				self::assertIsString( $split_presenter->provider_trust_notice( 'bb' ) );
			} else {
				self::assertNull( $presenter->overview_provider_facts()['bb']['source_kind'], $origin );
				self::assertSame( 'A separate plugin provides Official Bitbucket and can read its saved credentials. Only use Git provider plugins you trust.', $presenter->provider_trust_notice( 'bb' ), $origin );
				self::assertIsString( $presenter->provider_trust_notice_state( 'bb' ), $origin );
				self::assertTrue( $presenter->should_show_provider_trust_banner( 'bb' ), $origin );
			}
		} finally {
			unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
		}
	}

	public function test_provider_page_and_modals_render_trust_notice_only_for_non_bundled_providers(): void {
		self::assert_omits_all( $this->render_trust_page( null, 'overview', open_credential_form: true ), array( 'data-ran-booster-provider-trust-notice', 'Only use Git provider plugins you trust' ) );

		$state = 'provider-trust-v1:' . str_repeat( 'a', 64 );
		foreach ( array( 'overview', 'credentials', 'signing-secrets' ) as $view ) {
			$addon_html = $this->render_trust_page( self::THIRD_PARTY_NOTICE, $view, trust_notice_state: $state );
			self::assertSame( 2, substr_count( $addon_html, 'data-ran-booster-provider-trust-notice' ), $view );
			self::assertSame( 2, substr_count( $addon_html, self::THIRD_PARTY_NOTICE ), $view );
			self::assertStringContainsString( 'is-dismissible', $addon_html, $view );
			self::assertStringContainsString( 'data-ran-booster-notice-preference="provider-trust"', $addon_html, $view );
			self::assertStringContainsString( 'data-ran-booster-notice-state="' . $state . '"', $addon_html, $view );
			self::assertStringContainsString( '<button type="button" class="notice-dismiss" hidden style="display:none">', $addon_html, $view );

			$dismissed_html = $this->render_trust_page( self::THIRD_PARTY_NOTICE, $view, trust_notice_state: $state, trust_banner_dismissed: true );
			self::assertStringNotContainsString( 'ran-booster-provider__trust-notice', $dismissed_html, $view );
			self::assertStringNotContainsString( 'data-ran-booster-notice-preference="provider-trust"', $dismissed_html, $view );
			// Point-of-action reminder inside the credential modal stays intact after dismissing the banner.
			self::assertSame( 1, substr_count( $dismissed_html, 'data-ran-booster-provider-trust-notice' ), $view );
			self::assertSame( 1, substr_count( $dismissed_html, self::THIRD_PARTY_NOTICE ), $view );
		}

		// Fail closed: omit dismiss button/preference attributes when no supplier-bound state token is present.
		$stateless_html = $this->render_trust_page( self::THIRD_PARTY_NOTICE, 'overview' );
		self::assertStringNotContainsString( 'data-ran-booster-notice-preference="provider-trust"', $stateless_html );
		self::assertStringNotContainsString( 'class="notice-dismiss"', $stateless_html );

		$open_modal_html = $this->render_trust_page( self::THIRD_PARTY_NOTICE, 'credentials', open_credential_form: true, trust_notice_state: $state, trust_banner_dismissed: true );
		self::assertSame( 1.0, $this->xpath( $open_modal_html )->evaluate( 'count(//div[@id="ran-booster-credential-editor" and not(@hidden)]//p[@data-ran-booster-provider-trust-notice])' ) );
		self::assertStringNotContainsString( 'ran-booster-provider__trust-notice', $this->render_trust_page( self::THIRD_PARTY_NOTICE, 'overview', 'repositories', 'repo-1', trust_notice_state: $state ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_trust_banner_dismissal_is_per_admin_and_reappears_on_supplier_or_provider_change(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb']                                     = new OptionsLeaseDatabase();
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;
		$GLOBALS['ran_booster_repository_admin_user_id']     = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']   = array();
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = false;

		$registry_a  = GitHubSupplierState::apply(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ), new ExternalFixtureProvider( 'gl' ) ) ),
			'supplier-fixture-a',
			array( 'supplier-fixture-a' )
		);
		$presenter_a = $this->provider_presenter( $registry_a );
		$gh_state_a  = $presenter_a->provider_trust_notice_state( 'gh' );
		$bb_state    = $presenter_a->provider_trust_notice_state( 'bb' );
		$gl_state    = $presenter_a->provider_trust_notice_state( 'gl' );

		self::assertIsString( $gh_state_a );
		self::assertIsString( $bb_state );
		self::assertIsString( $gl_state );
		self::assertMatchesRegularExpression( ProviderSettingsPresenter::TRUST_NOTICE_STATE_PATTERN, $gh_state_a );
		self::assertNotSame( $gh_state_a, $bb_state );
		self::assertNotSame( $bb_state, $gl_state );
		self::assertNull( $this->provider_presenter( GitHubSupplierState::apply( new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) ), ProviderRegistry::GITHUB_BUNDLED ) )->provider_trust_notice_state( 'gh' ) );

		// Dismissing gh (supplier-fixture-a) suppresses only gh for admin 17; bb, gl, and admin 18 remain visible.
		$_POST  = array(
			'mode'  => 'dismiss',
			'state' => $gh_state_a,
		);
		$result = ( new DevelopmentSafetyNoticeController( provider_settings: $presenter_a ) )->handle();
		self::assertTrue( $result['success'] ?? false );
		self::assertTrue( $presenter_a->is_provider_trust_banner_dismissed( 'gh', 17 ) );
		self::assertFalse( $presenter_a->should_show_provider_trust_banner( 'gh', 17 ) );
		self::assertTrue( $presenter_a->build( 'gh' )['provider']['trust_banner_dismissed'] ?? false );
		self::assertIsString( $presenter_a->build( 'gh' )['provider']['trust_notice'] ?? null );
		self::assertFalse( $presenter_a->is_provider_trust_banner_dismissed( 'gh', 18 ) );
		self::assertFalse( $presenter_a->is_provider_trust_banner_dismissed( 'bb', 17 ) );
		self::assertTrue( $presenter_a->should_show_provider_trust_banner( 'bb', 17 ) );
		self::assertFalse( $presenter_a->is_provider_trust_banner_dismissed( 'gl', 17 ) );

		// If another supplying plugin takes over gh, the state token changes and the banner automatically reappears.
		$registry_b  = GitHubSupplierState::apply(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) ),
			'supplier-fixture-b',
			array( 'supplier-fixture-b' )
		);
		$presenter_b = $this->provider_presenter( $registry_b );
		$gh_state_b  = $presenter_b->provider_trust_notice_state( 'gh' );
		self::assertIsString( $gh_state_b );
		self::assertNotSame( $gh_state_a, $gh_state_b );
		self::assertFalse( $presenter_b->is_provider_trust_banner_dismissed( 'gh', 17 ) );
		self::assertTrue( $presenter_b->should_show_provider_trust_banner( 'gh', 17 ) );
		self::assertFalse( $presenter_b->build( 'gh' )['provider']['trust_banner_dismissed'] ?? true );

		// Same display name on two gh replacement slugs still yields distinct supplier-bound tokens.
		$shared_fact = array(
			'admitted'    => true,
			'message'     => null,
			'source_kind' => 'replacement',
			'source_name' => 'Shared GitHub Plugin',
		);
		self::assertNotSame(
			$presenter_a->provider_trust_notice_state( 'gh', $shared_fact ),
			$presenter_b->provider_trust_notice_state( 'gh', $shared_fact )
		);

		// Swapping two distinct non-catalogue external implementations on the same code invalidates dismissal.
		$bb_impl_a       = new ExternalFixtureProvider( 'bb' );
		$bb_impl_b       = new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Fixture provider', 'https://example.test/', 'Owner' ) );
		$ext_presenter_a = $this->provider_presenter( new ProviderRegistry( array( $bb_impl_a ) ) );
		$ext_presenter_b = $this->provider_presenter( new ProviderRegistry( array( $bb_impl_b ) ) );
		$ext_state_a     = $ext_presenter_a->provider_trust_notice_state( 'bb' );
		$ext_state_b     = $ext_presenter_b->provider_trust_notice_state( 'bb' );
		self::assertIsString( $ext_state_a );
		self::assertIsString( $ext_state_b );
		self::assertNotSame( $ext_state_a, $ext_state_b );

		$_POST = array(
			'mode'  => 'dismiss',
			'state' => $ext_state_a,
		);
		self::assertTrue( ( new DevelopmentSafetyNoticeController( provider_settings: $ext_presenter_a ) )->handle()['success'] ?? false );
		self::assertTrue( $ext_presenter_a->is_provider_trust_banner_dismissed( 'bb', 17 ) );
		self::assertFalse( $ext_presenter_b->is_provider_trust_banner_dismissed( 'bb', 17 ) );
		self::assertTrue( $ext_presenter_b->should_show_provider_trust_banner( 'bb', 17 ) );

		// Same implementation class supplied by a different plugin directory slug also invalidates dismissal.
		$claimant_registry = new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) );
		( new \ReflectionProperty( ProviderRegistry::class, 'provider_claimants' ) )->setValue( $claimant_registry, array( 'bb' => array( 'other-bitbucket-plugin' ) ) );
		$claimant_presenter = $this->provider_presenter( $claimant_registry );
		self::assertSame( 'other-bitbucket-plugin', $claimant_registry->provider_supplier( 'bb' ) );
		self::assertNotSame( $ext_state_a, $claimant_presenter->provider_trust_notice_state( 'bb' ) );
		self::assertFalse( $claimant_presenter->is_provider_trust_banner_dismissed( 'bb', 17 ) );
	}

	public function test_portability_controller_propagates_trust_notice_only_for_non_bundled_providers(): void {
		$registry   = GitHubSupplierState::apply( new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) ), ProviderRegistry::GITHUB_BUNDLED );
		$controller = $this->portability_controller( $registry );

		$gh_package     = new BlueprintPackage( 'plugin', 'gh/example.php', 'GH Example', 'gh', 'gh-repo-id', 'owner/gh', 'main', null );
		$bb_package     = new BlueprintPackage( 'plugin', 'bb/example.php', 'BB Example', 'bb', 'bb-repo-id', 'owner/bb', 'main', null );
		$ref            = static fn ( string $id ): array => array(
			array(
				'type'       => 'plugin',
				'identifier' => $id,
			),
		);
		$gh_credential  = new BlueprintCredential( 'gh', 'GitHub Token', 'api-key', array(), 'secret-gh', $ref( 'gh/example.php' ) );
		$bb_credential  = new BlueprintCredential( 'bb', 'Bitbucket Token', 'api-key', array(), 'secret-bb', $ref( 'bb/example.php' ) );
		$bb_lookup_cred = new BlueprintCredential( 'bb', 'Bitbucket Lookup', 'api-key', array(), 'secret-bb-lookup', array(), true );
		$expected_bb    = 'A separate plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';

		self::assert_omits_all( $this->preview_blueprint_html( $controller, new PackageBlueprint( array( $gh_package ), array( $gh_credential ) ) ), array( 'data-ran-booster-provider-trust-notice', $expected_bb ) );

		foreach ( array(
			'mixed packages with bundled credential'   => new PackageBlueprint( array( $gh_package, $bb_package ), array( $gh_credential ) ),
			'non-bundled package without credentials'  => new PackageBlueprint( array( $bb_package ), array() ),
			'mixed packages with deduplicated notices' => new PackageBlueprint( array( $gh_package, $bb_package ), array( $gh_credential, $bb_credential ) ),
			'bundled package with non-bundled lookup'  => new PackageBlueprint( array( $gh_package ), array( $bb_lookup_cred ) ),
		) as $label => $blueprint ) {
			$html = $this->preview_blueprint_html( $controller, $blueprint );
			self::assertSame( 1, substr_count( $html, $expected_bb ), $label );
			self::assertSame( 1, substr_count( $html, 'data-ran-booster-provider-trust-notice' ), $label );
		}
	}

	private function provider_presenter( ProviderRegistry $registry, ?SecretsFile $secrets = null ): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter( $registry, $secrets ?? $this->createStub( SecretsFile::class ), new CredentialUsageReader(), github_supplier: new GitHubSupplierNotice( $registry ) );
	}

	private function portability_controller( ProviderRegistry $registry ): PortabilityController {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( false );
		$themes->method( 'has_management_record' )->willReturn( false );
		$secrets     = new SecretsFile( null, array() );
		$lock        = new WordPressUpdaterLock();
		$attempts    = new DeploymentAttemptRepository();
		$coordinator = new DeploymentCoordinator( $attempts, $plugins, $themes, $registry, new WordPressWorkerWakeup( $attempts ), sys_get_temp_dir() . '/ran-booster-trust-notice-maintenance', $lock );
		$operations  = new PackageOperationService( $plugins, $themes, $coordinator, new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), $attempts, $lock ), $lock );

		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $registry, $secrets ), $operations, $secrets ),
			$this->provider_presenter( $registry, $secrets )
		);
	}

	private function preview_blueprint_html( PortabilityController $controller, PackageBlueprint $blueprint ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-trust-blueprint-' );
		self::assertIsString( $path );
		$password = array() !== $blueprint->credentials ? 'CorrectHorseBattery9!' : null;
		( new BlueprintArchive() )->write_to( $path, $blueprint, $password );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned superglobal snapshot restored in finally.
		$previous_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned superglobal snapshot restored in finally.
		$previous_files    = $_FILES;
		$previous_uploaded = $GLOBALS['ran_booster_repository_admin_uploaded_files'] ?? null;

		$GLOBALS['ran_booster_repository_admin_uploaded_files'] = array( $path );
		$_FILES['blueprint']                                    = array(
			'error'    => UPLOAD_ERR_OK,
			'tmp_name' => $path,
			'name'     => 'ran-booster-blueprint.zip',
		);
		$_POST = array( 'nonce' => wp_create_nonce( PortabilityController::PREVIEW_NONCE_ACTION ) ) + ( null !== $password ? array( 'password' => $password ) : array() );

		try {
			$response = $controller->handle_preview();
		} finally {
			$_POST  = $previous_post;
			$_FILES = $previous_files;
			if ( null === $previous_uploaded ) {
				unset( $GLOBALS['ran_booster_repository_admin_uploaded_files'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_uploaded_files'] = $previous_uploaded;
			}
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporary blueprint fixture cleanup.
				unlink( $path );
			}
		}

		self::assertIsArray( $response );
		self::assertTrue( $response['success'] ?? false, is_string( $response['data']['message'] ?? null ) ? $response['data']['message'] : 'Expected preview success.' );
		self::assertIsString( $response['data']['html'] ?? null );
		return $response['data']['html'];
	}

	/** @return array<string, mixed> */
	private function provider_list_state(): array {
		return array_fill_keys( array( 'kind', 'scope', 'status', 'search' ), '' ) + array(
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => 20,
			'paged'    => 1,
		);
	}

	private function render_trust_page( ?string $trust_notice, string $provider_view, string $provider_task = 'repositories', string $requested_repository_id = '', bool $open_credential_form = false, ?string $trust_notice_state = null, bool $trust_banner_dismissed = false ): string {
		$provider = $this->provider(
			null === $trust_notice ? 'gh' : 'bb',
			null === $trust_notice ? 'GitHub' : 'Bitbucket Cloud',
			webhooks: true,
			extra: array(
				'trust_notice'           => $trust_notice,
				'trust_notice_state'     => $trust_notice_state,
				'trust_banner_dismissed' => $trust_banner_dismissed,
			),
			credentials: true,
			credential_kinds: array(
				array(
					'code'               => 'token',
					'label'              => 'Access token',
					'short_label'        => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			)
		);
		return $this->render_provider(
			$provider,
			$provider_task,
			array(
				'provider_view'           => $provider_view,
				'requested_repository_id' => $requested_repository_id,
				'credential_form_request' => $open_credential_form ? array( 'open' => true ) : array(),
			)
		);
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound -- Standalone controller preview tests supply a deterministic wp_salt double when WordPress is not loaded.
namespace RAN\Admin;

if ( ! function_exists( __NAMESPACE__ . '\\wp_salt' ) ) {
	// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Test double preserves the WordPress signature when WordPress is absent.
	function wp_salt( string $scheme = 'auth' ): string {
		return function_exists( '\\wp_salt' ) ? \wp_salt( $scheme ) : ( is_string( $GLOBALS['ran_booster_test_wp_salt'] ?? null ) ? $GLOBALS['ran_booster_test_wp_salt'] : 'fixture-nonce-salt' );
	}
}
