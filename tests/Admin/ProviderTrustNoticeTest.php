<?php
/**
 * Contract tests for non-bundled Git provider trust notices across provider settings, modals, and Transporter reviews.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\WordPress\WordPressUpdaterLock;
use ZipArchive;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';

/** Contracts for provider trust notices on bundled, replacement, and external provider surfaces. */
final class ProviderTrustNoticeTest extends TroubleshootingViewTestCase {
	private const BITBUCKET_NOTICE       = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';
	private const SEPARATE_PLUGIN_NOTICE = 'A separate plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';
	private const BLUEPRINT_PASSWORD     = 'CorrectHorseBattery9!';

	public function test_provider_trust_notice_omits_bundled_github_and_names_non_bundled_suppliers(): void {
		$both = static fn (): ProviderRegistry => new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) );

		$bundled_presenter = $this->provider_presenter( GitHubSupplierState::apply( $both(), ProviderRegistry::GITHUB_BUNDLED ) );
		self::assertNull( $bundled_presenter->provider_trust_notice( 'gh' ) );
		self::assertSame( self::SEPARATE_PLUGIN_NOTICE, $bundled_presenter->provider_trust_notice( 'bb' ) );

		$bundled_build = $bundled_presenter->build( 'gh' );
		self::assertIsArray( $bundled_build['provider'] );
		self::assertNull( $bundled_build['provider']['trust_notice'] );

		$bundled_projection = $bundled_presenter->profile_list()->project(
			$bundled_build + array(
				'provider_list_state' => array(
					'orderby'  => 'name',
					'order'    => 'asc',
					'per_page' => 20,
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'search'   => '',
					'paged'    => 1,
				),
			)
		);
		self::assertArrayNotHasKey( 'providerTrustDescription', $bundled_projection );

		$package_providers = array_column( $bundled_presenter->build_package_form()['providers'], null, 'code' );
		self::assertNull( $package_providers['gh']['trust_notice'] ?? null );
		self::assertSame( self::SEPARATE_PLUGIN_NOTICE, $package_providers['bb']['trust_notice'] ?? null );

		$replacement_presenter = $this->provider_presenter( GitHubSupplierState::apply( $both(), 'supplier-fixture-a', array( 'supplier-fixture-a' ) ) );
		$expected_replacement  = 'The supplier-fixture-a plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';
		self::assertSame( $expected_replacement, $replacement_presenter->provider_trust_notice( 'gh' ) );
		self::assertSame(
			'The supplier-fixture-a plugin provides GitHub and can read its saved credentials. Only use Git provider plugins you trust.',
			$replacement_presenter->provider_trust_notice( 'gh', 'GitHub' )
		);
		$replacement_build = $replacement_presenter->build( 'gh' );
		self::assertIsArray( $replacement_build['provider'] );
		self::assertSame( $expected_replacement, $replacement_build['provider']['trust_notice'] );
		$replacement_package_providers = array_column( $replacement_presenter->build_package_form()['providers'], null, 'code' );
		self::assertSame( $expected_replacement, $replacement_package_providers['gh']['trust_notice'] ?? null );

		foreach ( array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ) as $unavailable_state ) {
			$unavailable_registry  = GitHubSupplierState::apply(
				new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ),
				$unavailable_state,
				array( 'supplier-fixture-a', 'supplier-fixture-b' )
			);
			$unavailable_presenter = $this->provider_presenter( $unavailable_registry );
			self::assertNull( $unavailable_presenter->provider_trust_notice( 'gh' ), $unavailable_state );
			$unavailable_build = $unavailable_presenter->build( 'gh' );
			self::assertIsArray( $unavailable_build['provider'], $unavailable_state );
			self::assertNull( $unavailable_build['provider']['trust_notice'], $unavailable_state );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_active_declared_extension_names_the_extension_plugin_in_its_trust_notice(): void {
		require_once dirname( __DIR__ ) . '/Troubleshooting/OfficialBitbucketProviderFixture.php';
		$root = sys_get_temp_dir() . '/ran-trust-notice-provider-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated plugin fixture.
		mkdir( $root . '/ran-booster-bitbucket', 0700, true );
		$file = $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated catalogue file fixture.
		file_put_contents( $file, '<?php' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate the WordPress-owned path in a separate process.
		define( 'WP_PLUGIN_DIR', $root );
		try {
			$registry                                   = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) );
			$presenter                                  = new ProviderSettingsPresenter( $registry, $this->createStub( SecretsFile::class ), new CredentialUsageReader() );
			$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );

			self::assertSame(
				'The Bitbucket Cloud plugin provides Official Bitbucket and can read its saved credentials. Only use Git provider plugins you trust.',
				$presenter->provider_trust_notice( 'bb' )
			);
			self::assertSame( self::BITBUCKET_NOTICE, $presenter->provider_trust_notice( 'bb', 'Bitbucket Cloud' ) );
		} finally {
			unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated plugin fixture cleanup.
			unlink( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated plugin fixture cleanup.
			rmdir( dirname( $file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated plugin fixture cleanup.
			rmdir( $root );
		}
	}

	public function test_provider_page_and_modals_render_trust_notice_only_for_non_bundled_providers(): void {
		$bundled_html = $this->render_trust_page( null, 'overview', open_credential_form: true );
		self::assert_omits_all(
			$bundled_html,
			array( 'data-ran-booster-provider-trust-notice', 'Only use Git provider plugins you trust', 'does not authenticate a third-party publisher', 'Git provider code' )
		);

		$banner_markup = '<div class="notice notice-info inline ran-booster-provider__trust-notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-provider-trust-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>' . self::BITBUCKET_NOTICE . '</p></div>';
		$modal_markup  = '<p class="description" data-ran-booster-provider-trust-notice>' . self::BITBUCKET_NOTICE . '</p>';

		foreach ( array( 'overview', 'credentials', 'signing-secrets' ) as $view ) {
			$addon_html = $this->render_trust_page( self::BITBUCKET_NOTICE, $view );
			self::assertSame( 1, substr_count( $addon_html, $banner_markup ), $view );
			self::assertSame( 1, substr_count( $addon_html, $modal_markup ), $view . ' modal' );
			self::assertSame( 2, substr_count( $addon_html, self::BITBUCKET_NOTICE ), $view . ' total notice count' );
			self::assert_omits_all( $addon_html, array( 'does not authenticate a third-party publisher', 'Git provider code' ), $view );
		}

		$open_modal_html  = $this->render_trust_page( self::BITBUCKET_NOTICE, 'credentials', open_credential_form: true );
		$open_modal_xpath = $this->xpath( $open_modal_html );
		self::assertSame(
			1.0,
			$open_modal_xpath->evaluate(
				'count(//div[@id="ran-booster-credential-editor" and not(@hidden)]//p[@class="description" and @data-ran-booster-provider-trust-notice and normalize-space(.)="' . self::BITBUCKET_NOTICE . '"])'
			)
		);
		self::assertSame( 2, substr_count( $open_modal_html, self::BITBUCKET_NOTICE ), 'open credential modal total notice count' );

		$detail_html = $this->render_trust_page( self::BITBUCKET_NOTICE, 'overview', 'repositories', 'repo-1' );
		self::assertStringNotContainsString( 'ran-booster-provider__trust-notice', $detail_html );
	}

	public function test_portability_controller_propagates_trust_notice_only_for_non_bundled_providers(): void {
		$registry   = GitHubSupplierState::apply(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) ),
			ProviderRegistry::GITHUB_BUNDLED
		);
		$controller = $this->portability_controller( $registry );

		$gh_package     = new BlueprintPackage( 'plugin', 'gh/example.php', 'GH Example', 'gh', 'gh-repo-id', 'owner/gh', 'main', null );
		$bb_package     = new BlueprintPackage( 'plugin', 'bb/example.php', 'BB Example', 'bb', 'bb-repo-id', 'owner/bb', 'main', null );
		$package_ref    = static fn ( string $identifier ): array => array(
			array(
				'type'       => 'plugin',
				'identifier' => $identifier,
			),
		);
		$gh_credential  = new BlueprintCredential( 'gh', 'GitHub Token', 'api-key', array(), 'secret-gh', $package_ref( 'gh/example.php' ) );
		$bb_credential  = new BlueprintCredential( 'bb', 'Bitbucket Token', 'api-key', array(), 'secret-bb', $package_ref( 'bb/example.php' ) );
		$bb_lookup_cred = new BlueprintCredential( 'bb', 'Bitbucket Lookup', 'api-key', array(), 'secret-bb-lookup', array(), true );
		$paragraph_mark = '<p class="description" data-ran-booster-provider-trust-notice>' . self::SEPARATE_PLUGIN_NOTICE . '</p>';
		$inline_mark    = '<span data-ran-booster-provider-trust-notice>' . self::SEPARATE_PLUGIN_NOTICE . '</span>';

		// Derive the Argon2id sealing key once so writing multiple sealed blueprints skips redundant write-side KDFs while handle_preview() still unseals every ZIP through BlueprintArchive.
		$salt        = random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES );
		$sealing_key = sodium_crypto_pwhash(
			SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
			self::BLUEPRINT_PASSWORD,
			$salt,
			SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
			SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
			SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
		);
		try {
			$gh_only_html = $this->preview_blueprint_html( $controller, new PackageBlueprint( array( $gh_package ), array( $gh_credential ) ), $salt, $sealing_key );
			self::assert_omits_all( $gh_only_html, array( 'data-ran-booster-provider-trust-notice', self::SEPARATE_PLUGIN_NOTICE ) );

			$non_bundled_cases = array(
				'mixed packages with bundled credential'   => array( new PackageBlueprint( array( $gh_package, $bb_package ), array( $gh_credential ) ), $inline_mark ),
				'non-bundled package without credentials'  => array( new PackageBlueprint( array( $bb_package ), array() ), $paragraph_mark ),
				'mixed packages with deduplicated notices' => array( new PackageBlueprint( array( $gh_package, $bb_package ), array( $gh_credential, $bb_credential ) ), $inline_mark ),
				'bundled package with non-bundled lookup'  => array( new PackageBlueprint( array( $gh_package ), array( $bb_lookup_cred ) ), $paragraph_mark ),
			);

			foreach ( $non_bundled_cases as $label => list( $blueprint, $expected_markup ) ) {
				$html = $this->preview_blueprint_html( $controller, $blueprint, $salt, $sealing_key );
				self::assertSame( 1, substr_count( $html, $expected_markup ), $label );
				self::assertSame( 1, substr_count( $html, self::SEPARATE_PLUGIN_NOTICE ), $label );
				self::assertSame( 1, substr_count( $html, 'data-ran-booster-provider-trust-notice' ), $label );
			}
		} finally {
			sodium_memzero( $sealing_key );
		}
	}

	private function provider_presenter( ProviderRegistry $registry, ?SecretsFile $secrets = null ): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter(
			$registry,
			$secrets ?? $this->createStub( SecretsFile::class ),
			new CredentialUsageReader(),
			github_supplier: new GitHubSupplierNotice( $registry )
		);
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
		$removals    = new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), $attempts, $lock );
		$operations  = new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock );

		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $registry, $secrets ), $operations, $secrets ),
			$this->provider_presenter( $registry, $secrets )
		);
	}

	private function preview_blueprint_html( PortabilityController $controller, PackageBlueprint $blueprint, string $salt, string $sealing_key ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-trust-blueprint-' );
		self::assertIsString( $path );
		$sealed = array() !== $blueprint->credentials;
		if ( $sealed ) {
			$this->write_sealed_blueprint( $path, $blueprint, $salt, $sealing_key );
		} else {
			( new BlueprintArchive() )->write_to( $path, $blueprint, null );
		}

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
		$_POST = array( 'nonce' => wp_create_nonce( PortabilityController::PREVIEW_NONCE_ACTION ) )
			+ ( $sealed ? array( 'password' => self::BLUEPRINT_PASSWORD ) : array() );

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

	private function write_sealed_blueprint( string $path, PackageBlueprint $blueprint, string $salt, string $sealing_key ): void {
		$nonce  = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$header = array(
			'format'   => BlueprintArchive::SEAL_FORMAT,
			'version'  => BlueprintArchive::SEAL_VERSION,
			'kdf'      => 'argon2id13',
			'opslimit' => SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
			'memlimit' => SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
			'salt'     => sodium_bin2base64( $salt, SODIUM_BASE64_VARIANT_ORIGINAL ),
			'nonce'    => sodium_bin2base64( $nonce, SODIUM_BASE64_VARIANT_ORIGINAL ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical authenticated envelope bytes matching BlueprintArchive.
		$aad        = json_encode( $header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $blueprint->canonical_json(), $aad, $nonce, $sealing_key );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical sealed envelope matching BlueprintArchive.
		$envelope = json_encode( $header + array( 'ciphertext' => sodium_bin2base64( $ciphertext, SODIUM_BASE64_VARIANT_ORIGINAL ) ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );

		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( BlueprintArchive::SEALED_ENTRY, $envelope ) );
		self::assertTrue( $zip->close() );
	}

	private function render_trust_page( ?string $trust_notice, string $provider_view, string $provider_task = 'repositories', string $requested_repository_id = '', bool $open_credential_form = false ): string {
		$provider = $this->provider(
			null === $trust_notice ? 'gh' : 'bb',
			null === $trust_notice ? 'GitHub' : 'Bitbucket Cloud',
			webhooks: true,
			extra: array( 'trust_notice' => $trust_notice ),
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
		if ( function_exists( '\\wp_salt' ) ) {
			return \wp_salt( $scheme );
		}

		return is_string( $GLOBALS['ran_booster_test_wp_salt'] ?? null ) ? $GLOBALS['ran_booster_test_wp_salt'] : 'fixture-nonce-salt';
	}
}
