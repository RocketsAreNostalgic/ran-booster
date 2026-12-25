<?php
/**
 * Regression tests for shared staging/live path warnings before storage reset, reconnect, or plugin deletion.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\WpConfigSecretsPathWriter;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

final class SharedStorageResetReconnectWarningTest extends TestCase {
	private const DOCUMENTATION_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage';
	private const ACTION_URL        = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
	private const SECRET_CANARY     = 'ghp_shared_path_warning_secret_canary_0000';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		parent::tearDown();
	}

	public function test_provisioner_warns_about_shared_paths_for_orphaned_ciphertext_reset_and_blocked_custom_paths(): void {
		$fixture = $this->create_storage_fixture();
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable ciphertext fixture for recovery_state().
			self::assertNotFalse( file_put_contents( $fixture['candidate'], self::SECRET_CANARY ) );
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'can_reset_orphaned_ciphertext_at' )->willReturn( true );
			$provisioner = $this->make_provisioner( $secrets, $fixture['wp_root'], array( $fixture['config'] ), $fixture['base'] );

			$auto_offer = $provisioner->recovery_state(
				SecretsStorageProvisioningResult::storage_needs_attention( $fixture['candidate'], SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_key_missing', 'Encrypted file exists without its database key.' )
			);
			self::assertIsArray( $auto_offer );
			self::assertSame( 'reset_available', $auto_offer['state'] );
			self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $auto_offer['confirmation'] );
			self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $auto_offer['message'] );
			self::assertStringContainsString( 'wp-config.php', $auto_offer['message'] );
			self::assertStringContainsString( 'staging', $auto_offer['message'] );
			self::assertStringContainsString( 'deleting Booster', $auto_offer['message'] );
			self::assertStringNotContainsString( self::SECRET_CANARY, $auto_offer['message'] );

			$manual_offer = $provisioner->recovery_state(
				SecretsStorageProvisioningResult::storage_needs_attention( $fixture['candidate'], SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, 'storage_key_missing', 'Encrypted file exists without its database key.' )
			);
			self::assertIsArray( $manual_offer );
			self::assertSame( 'blocked', $manual_offer['state'] );
			self::assertNull( $manual_offer['confirmation'] );
			self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $manual_offer['message'] );
			self::assertStringContainsString( 'wp-config.php', $manual_offer['message'] );
			self::assertStringContainsString( 'staging', $manual_offer['message'] );
			self::assertStringNotContainsString( self::SECRET_CANARY, $manual_offer['message'] );
		} finally {
			$this->cleanup_storage_fixture( $fixture );
		}
	}

	public function test_provisioner_warns_about_shared_paths_for_sibling_reconnect_offers(): void {
		$fixture = $this->create_storage_fixture( true );
		try {
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'can_recover_from_missing_ciphertext_at' )->willReturn( true );
			$secrets->method( 'recovery_credentials_fit_at' )->willReturn( true );

			$status     = SecretsStorageProvisioningResult::storage_needs_attention( $fixture['candidate'], SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_file_missing', 'Encrypted file missing at configured path.' );
			$auto_offer = $this->make_provisioner( $secrets, $fixture['wp_root'], array( $fixture['config'] ), $fixture['base'] )->recovery_state( $status );
			self::assertIsArray( $auto_offer );
			self::assertSame( 'available', $auto_offer['state'] );
			self::assertSame( $fixture['sibling_candidate'], $auto_offer['candidate_path'] );
			self::assertStringContainsString( 'not shared with another WordPress site', $auto_offer['message'] );
			self::assertStringContainsString( 'staging', $auto_offer['message'] );
			self::assertStringContainsString( 'reconnecting', $auto_offer['message'] );
			self::assertStringNotContainsStringIgnoringCase( 'adopt', $auto_offer['message'] );
			self::assertStringNotContainsString( self::SECRET_CANARY, $auto_offer['message'] );

			$manual_offer = $this->make_provisioner( $secrets, $fixture['wp_root'], array(), $fixture['base'] )->recovery_state( $status );
			self::assertIsArray( $manual_offer );
			self::assertSame( 'manual_required', $manual_offer['state'] );
			self::assertStringContainsString( 'not shared with another WordPress site', $manual_offer['message'] );
			self::assertStringContainsString( 'staging', $manual_offer['message'] );
			self::assertStringContainsString( 'reconnect', $manual_offer['message'] );
			self::assertStringNotContainsStringIgnoringCase( 'adopt', $manual_offer['message'] );
		} finally {
			$this->cleanup_storage_fixture( $fixture );
		}
	}

	public function test_reset_storage_panel_renders_accessible_shared_path_warning_and_omits_it_for_db_key_only_reset(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html    = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_key_missing', 'Encrypted file exists without its database key.' ),
			array(
				'state'          => 'reset_available',
				'message'        => 'Verify RAN_BOOSTER_ENCRYPTED_SECRETS_DIR is not shared before resetting.',
				'candidate_path' => null,
				'token'          => null,
				'confirmation'   => SecretsStorageProvisioner::RESET_CONFIRMATION,
			)
		);
		$xpath   = $this->xpath( $html );
		$warning = $this->first_element( $xpath, '//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @data-ran-booster-storage-shared-path-warning="reset"]' );
		self::assertFalse( $warning->hasAttribute( 'role' ) );
		$warning_text = trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $warning_text );
		self::assertStringContainsString( 'wp-config.php', $warning_text );
		self::assertStringContainsString( 'ran-booster-store.json', $warning_text );
		self::assertStringContainsString( 'staging', $warning_text );
		self::assertStringContainsString( 'deleting Booster', $warning_text );
		self::assertStringNotContainsStringIgnoringCase( 'adopt', $warning_text );
		self::assertStringNotContainsString( self::SECRET_CANARY, $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-shared-path-warning="delete"])' ) );

		self::assertSame( 'ran-booster-storage-shared-path-warning', $this->first_element( $xpath, '//form[@data-ran-booster-storage-reset-form]//button[@type="submit"]' )->getAttribute( 'aria-describedby' ) );
		self::assertSame( 'ran-booster-reset-confirmation-help', $this->first_element( $xpath, '//input[@id="ran-booster-reset-confirmation"]' )->getAttribute( 'aria-describedby' ) );

		// Database-key-only reset never touches files on disk, so it must not render the shared-file deletion warning.
		$key_provisioner = new class() extends SecretsStorageProvisioner {
			protected function configured_path(): string|false|null {
				return null;
			}

			protected function has_database_site_key(): bool {
				return true;
			}
		};
		$service         = new GeneralSettingsAdminService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), secrets_storage: $key_provisioner );
		$key_xpath       = $this->xpath( $this->render_view_payload( $service->storage_setup_payload( $key_provisioner->status(), self::ACTION_URL, (string) realpath( dirname( __DIR__, 2 ) ), true ) ) );
		self::assertSame( 0.0, $key_xpath->evaluate( 'count(//*[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertFalse( $this->first_element( $key_xpath, '//form[@data-ran-booster-storage-reset-form]//button[@type="submit"]' )->hasAttribute( 'aria-describedby' ) );
	}

	public function test_reconnect_existing_storage_panel_renders_accessible_shared_path_warning_for_auto_and_manual_paths(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$status    = SecretsStorageProvisioningResult::storage_needs_attention( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_file_missing', 'Encrypted file missing.' );
		$available = array(
			'state'          => 'available',
			'message'        => 'Authenticated prior storage found.',
			'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
			'token'          => str_repeat( 'a', 64 ),
		);
		$xpath     = $this->xpath( $this->render_storage( $status, $available ) );

		$warning = $this->first_element( $xpath, '//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @data-ran-booster-storage-shared-path-warning="reconnect"]' );
		self::assertFalse( $warning->hasAttribute( 'role' ) );
		$warning_text = trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertStringContainsString( 'live or sibling WordPress site', $warning_text );
		self::assertStringContainsString( 'ran-booster-store.json', $warning_text );
		self::assertStringContainsString( 'staging', $warning_text );
		self::assertStringContainsString( 'reconnecting', $warning_text );
		self::assertStringNotContainsStringIgnoringCase( 'adopt', $warning_text );

		$recovery_text = trim( (string) $xpath->evaluate( 'string(//div[contains(@class,"ran-booster-onboarding__storage-recovery")])' ) );
		self::assertStringNotContainsStringIgnoringCase( 'adopt', $recovery_text );
		self::assertSame( 'ran-booster-storage-shared-path-warning', $this->first_element( $xpath, '//form[input[@name="ran_booster[action]" and @value="adopt-secure-storage"]]//button[@type="submit"]' )->getAttribute( 'aria-describedby' ) );

		// DISALLOW_FILE_MODS disabled view keeps the warning while preserving file-mods button attribution.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled_xpath = $this->xpath( $this->render_storage( $status, $available ) );
		self::assertSame( 1.0, $disabled_xpath->evaluate( 'count(//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-storage-shared-path-warning="reconnect"])' ) );
		self::assertSame( 1.0, $disabled_xpath->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="Reconnect existing storage"])' ) );

		// Manual reconnect view also renders the shared-path warning above wp-config.php snippets.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$manual_xpath = $this->xpath(
			$this->render_storage(
				$status,
				array(
					'state'          => 'manual_required',
					'message'        => 'Update wp-config.php manually to reconnect.',
					'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
					'token'          => null,
				)
			)
		);
		self::assertSame( 1.0, $manual_xpath->evaluate( 'count(//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-storage-shared-path-warning="reconnect"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-shared-path-warning="delete"])' ) );
	}

	/** @return array<string, array{SecretsStorageProvisioningResult, bool}> */
	public static function pre_deletion_warning_states(): array {
		$path = '/private/canary-del/ran-booster-store.json';
		return array(
			'healthy automatic'      => array( SecretsStorageProvisioningResult::storage_healthy( $path, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ), true ),
			'healthy manual'         => array( SecretsStorageProvisioningResult::storage_healthy( $path, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL ), true ),
			'directory unusable'     => array( SecretsStorageProvisioningResult::storage_needs_attention( $path, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_directory_unusable', 'Directory permissions must be 0700.' ), true ),
			'configured path unsafe' => array( SecretsStorageProvisioningResult::storage_needs_attention( $path, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, 'configured_path_unsafe', 'Unsafe path.' ), false ),
			'path_configured'        => array( SecretsStorageProvisioningResult::path_configured( $path, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ), false ),
			'setup_available'        => array( SecretsStorageProvisioningResult::setup_available( $path ), false ),
			'manual_required'        => array( SecretsStorageProvisioningResult::manual_required( 'storage_key_present_without_path', 'Manual.' ), false ),
			'unsupported'            => array( SecretsStorageProvisioningResult::unsupported( 'unsupported', 'Unsupported.' ), false ),
			'pending_verification'   => array( SecretsStorageProvisioningResult::pending_verification( $path ), false ),
		);
	}

	#[DataProvider( 'pre_deletion_warning_states' )]
	public function test_pre_deletion_shared_path_warning_renders_only_for_healthy_or_unusable_directory_states( SecretsStorageProvisioningResult $result, bool $expect_warning ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$xpath = $this->xpath( $this->render_storage( $result, null ) );
		if ( ! $expect_warning ) {
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-storage-shared-path-warning"])' ) );
			return;
		}
		$warning = $this->first_element( $xpath, '//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @data-ran-booster-storage-shared-path-warning="delete"]' );
		self::assertFalse( $warning->hasAttribute( 'role' ) );
		self::assertSame( 'storage_needs_attention' === $result->status() ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' ) );
		$warning_text = trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertStringContainsString( 'Before you delete Booster, check that no other site on this server uses this storage folder.', $warning_text );
		self::assertStringContainsString( 'wp-config.php', $warning_text );
		self::assertStringContainsString( 'ran-booster-store.json', $warning_text );
		self::assertStringContainsString( 'If they share the folder, give this site its own first.', $warning_text );
		self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $warning_text );
		self::assertStringNotContainsString( 'canary-del', $warning_text );
	}

	public function test_site_origin_mismatch_auto_opens_card_renders_confirm_form_and_hides_generic_delete_reminder(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$mismatch = SecretsStorageProvisioningResult::storage_healthy( '/private/canary-origin/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, true );

		$xpath = $this->xpath( $this->render_storage( $mismatch, null ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' ) );
		$warning = $this->first_element( $xpath, '//div[@id="ran-booster-storage-site-origin-warning" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @data-ran-booster-storage-site-origin-warning="settings"]' );
		self::assertFalse( $warning->hasAttribute( 'role' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage-site-origin-warning"]//a[contains(@href,"#ran-booster-manual-storage-override")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-shared-path-warning="delete"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="confirm-storage-site-origin"] and input[@value="ran-booster-confirm-storage-site-origin"]]//button[@type="submit" and @aria-describedby="ran-booster-storage-site-origin-warning" and normalize-space(.)="This storage belongs to this site"])' ) );

		// Failed confirmation keeps the error alert, mismatch warning, and retry button visible without reload.
		foreach ( array(
			SecretsStorageProvisioningResult::site_origin_confirm_failed( '/private/canary-origin/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			SecretsStorageProvisioningResult::manual_required( 'site_origin_confirm_failed', 'Confirmation failed.', site_origin_mismatch: true ),
		) as $failed_result ) {
			$failed_payload = ( new SecretsStorageSetupPresenter() )->build( $failed_result, self::ACTION_URL, (string) realpath( dirname( __DIR__, 2 ) ), true );
			$failed_xpath   = $this->xpath(
				$this->render_view_payload(
					$failed_payload,
					array(
						'key'     => 'storage_site_origin_confirm_failed',
						'message' => $failed_result->message(),
					)
				)
			);
			self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]//*[@id="ran-booster-storage-error" and @role="alert"])' ) );
			self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//div[@id="ran-booster-storage-site-origin-warning"])' ) );
			self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//form[input[@value="confirm-storage-site-origin"]]//button[@type="submit" and normalize-space(.)="This storage belongs to this site"])' ) );
		}

		// DISALLOW_FILE_MODS keeps the warning and disables confirmation with file-mods attribution.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled = $this->xpath( $this->render_storage( $mismatch, null ) );
		self::assertSame( 1.0, $disabled->evaluate( 'count(//div[@id="ran-booster-storage-site-origin-warning"])' ) );
		self::assertSame( 0.0, $disabled->evaluate( 'count(//form[input[@value="confirm-storage-site-origin"]])' ) );
		self::assertSame( 1.0, $disabled->evaluate( 'count(//button[@disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="This storage belongs to this site"])' ) );

		// Without activate_plugins (include_sensitive_details=false), keeps the warning and omits the POST form.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$limited = $this->xpath( $this->render_view_payload( ( new SecretsStorageSetupPresenter() )->build( $mismatch, self::ACTION_URL, (string) realpath( dirname( __DIR__, 2 ) ), false ) ) );
		self::assertSame( 1.0, $limited->evaluate( 'count(//div[@id="ran-booster-storage-site-origin-warning"])' ) );
		self::assertSame( 0.0, $limited->evaluate( 'count(//form[input[@value="confirm-storage-site-origin"]])' ) );
	}

	public function test_envelope_version_remains_v1_without_schema_migration(): void {
		self::assertSame( 1, EncryptedSecretsEnvelopeCodec::VERSION );
	}

	/**
	 * @return array{root: string, wp_root: string, config: string, base: string, leaf: string, candidate: string, sibling_leaf: string, sibling_candidate: string}
	 */
	private function create_storage_fixture( bool $with_sibling = false ): array {
		$root = sys_get_temp_dir() . '/ran-booster-shared-warning-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable directories for provisioner fixture.
		self::assertTrue( mkdir( $root . '/.ran-booster/0123456789abcdef', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable WordPress root for wp-config fixture.
		self::assertTrue( mkdir( $root . '/wordpress', 0700, true ) );
		$canonical_root = realpath( $root );
		self::assertIsString( $canonical_root );

		$wp_root           = $canonical_root . '/wordpress';
		$config            = $wp_root . '/wp-config.php';
		$base              = $canonical_root . '/.ran-booster';
		$leaf              = $base . '/0123456789abcdef';
		$candidate         = $leaf . '/ran-booster-store.json';
		$sibling_leaf      = $base . '/abcdef0123456789';
		$sibling_candidate = $sibling_leaf . '/ran-booster-store.json';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0700 on disposable automatic base.
		self::assertTrue( chmod( $base, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable wp-config.php for owned definition verification.
		self::assertNotFalse( file_put_contents( $config, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on disposable wp-config.php.
		self::assertTrue( chmod( $config, 0600 ) );
		( new WpConfigSecretsPathWriter() )->write( $config, $candidate );

		if ( $with_sibling ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable sibling leaf directory for reconnect recovery tests.
			self::assertTrue( mkdir( $sibling_leaf, 0700, true ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create disposable sibling ciphertext fixture.
			self::assertNotFalse( file_put_contents( $sibling_candidate, self::SECRET_CANARY ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on disposable sibling ciphertext.
			self::assertTrue( chmod( $sibling_candidate, 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create disposable sibling lock fixture.
			self::assertNotFalse( file_put_contents( $sibling_candidate . '.lock', '' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce 0600 on disposable sibling lock file.
			self::assertTrue( chmod( $sibling_candidate . '.lock', 0600 ) );
		}

		return array(
			'root'              => $canonical_root,
			'wp_root'           => $wp_root,
			'config'            => $config,
			'base'              => $base,
			'leaf'              => $leaf,
			'candidate'         => $candidate,
			'sibling_leaf'      => $sibling_leaf,
			'sibling_candidate' => $sibling_candidate,
		);
	}

	/** @param array{root: string, wp_root: string, config: string, base: string, leaf: string, candidate: string, sibling_leaf: string, sibling_candidate: string} $fixture */
	private function cleanup_storage_fixture( array $fixture ): void {
		foreach ( array( $fixture['candidate'], $fixture['sibling_candidate'], $fixture['sibling_candidate'] . '.lock', $fixture['config'], $fixture['config'] . '.ran-booster.lock' ) as $file ) {
			if ( file_exists( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test fixture file.
				unlink( $file );
			}
		}
		foreach ( array( $fixture['leaf'], $fixture['sibling_leaf'], $fixture['base'], $fixture['wp_root'], $fixture['root'] ) as $directory ) {
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test fixture directory.
				rmdir( $directory );
			}
		}
	}

	/** @param list<string> $included */
	private function make_provisioner( SecretsFile $secrets, string $wp_root, array $included, string $auto_base ): SecretsStorageProvisioner {
		return new class( $secrets, $wp_root, $included, $auto_base ) extends SecretsStorageProvisioner {
			/** @param list<string> $included_files */
			public function __construct(
				SecretsFile $secrets,
				private readonly string $wp_root,
				private readonly array $included_files,
				private readonly string $auto_base
			) {
				parent::__construct( secrets: $secrets );
			}

			protected function wordpress_root(): string {
				return $this->wp_root;
			}

			protected function included_files(): array {
				return $this->included_files;
			}

			protected function expected_automatic_storage_base(): string {
				return $this->auto_base;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Disposable temp-dir fixture bypasses host-boundary candidate validation.
			protected function validate_configured_candidate( string $candidate, bool $operator_configured = false, bool $verified_automatic = false ): bool {
				return true;
			}
		};
	}

	/** @param array<string, mixed>|null $recovery */
	private function render_storage( SecretsStorageProvisioningResult $result, ?array $recovery ): string {
		$secrets_storage = ( new SecretsStorageSetupPresenter() )->build( $result, self::ACTION_URL, (string) realpath( dirname( __DIR__, 2 ) ), true, $recovery );

		return $this->render_view_payload( $secrets_storage );
	}

	/**
	 * @param array<string, mixed>                     $secrets_storage
	 * @param array{key: string, message: string}|null $secrets_storage_error
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass, Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Included view template reads $secrets_storage and $secrets_storage_error from caller scope.
	private function render_view_payload( array $secrets_storage, ?array $secrets_storage_error = null ): string {
		$credential_storage_documentation_url = self::DOCUMENTATION_URL;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';

		return (string) ob_get_clean();
	}

	private function first_element( DOMXPath $xpath, string $query ): DOMElement {
		$nodes = $xpath->query( $query );
		self::assertInstanceOf( DOMNodeList::class, $nodes );
		$element = $nodes->item( 0 );
		self::assertInstanceOf( DOMElement::class, $element );

		return $element;
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new DOMXPath( $document );
	}
}
