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
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

final class SharedStorageResetReconnectWarningTest extends TestCase {
	use AssertsMarkupStrings;

	private const DOCUMENTATION_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage';
	private const ACTION_URL        = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';

	#[After]
	public function tear_down_guard_globals(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
	}

	public function test_provisioner_warns_about_shared_paths_for_orphaned_ciphertext_reset_and_blocked_custom_paths(): void {
		$fixture = $this->create_storage_fixture();
		$canary  = self::secret_canary();
		try {
			$this->write_file( $fixture['candidate'], $canary );
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'can_reset_orphaned_ciphertext_at' )->willReturn( true );
			$provisioner = $this->make_provisioner( $secrets, $fixture['wp_root'], array( $fixture['config'] ), $fixture['base'] );

			$cases = array(
				'automatic reset' => array( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'reset_available', SecretsStorageProvisioner::RESET_CONFIRMATION, array( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php', 'staging', 'deleting Booster' ) ),
				'manual blocked'  => array( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, 'blocked', null, array( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php', 'staging' ) ),
			);
			foreach ( $cases as $label => [$path_source, $state, $confirmation, $expected_text] ) {
				$offer = $provisioner->recovery_state( SecretsStorageProvisioningResult::storage_needs_attention( $fixture['candidate'], $path_source, 'storage_key_missing', 'Encrypted file exists without its database key.' ) );
				self::assertIsArray( $offer, $label );
				self::assertSame( $state, $offer['state'], $label );
				self::assertSame( $confirmation, $offer['confirmation'], $label );
				self::assert_contains_all( $offer['message'], $expected_text, $label );
				self::assertStringNotContainsString( $canary, $offer['message'], $label );
			}
		} finally {
			$this->cleanup_storage_fixture( $fixture );
		}
	}

	public function test_provisioner_warns_about_shared_paths_for_sibling_reconnect_offers(): void {
		$fixture = $this->create_storage_fixture( true );
		$canary  = self::secret_canary();
		try {
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'can_recover_from_missing_ciphertext_at' )->willReturn( true );
			$secrets->method( 'recovery_credentials_fit_at' )->willReturn( true );

			$status = SecretsStorageProvisioningResult::storage_needs_attention( $fixture['candidate'], SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_file_missing', 'Encrypted file missing at configured path.' );
			$cases  = array(
				'automatic reconnect' => array( array( $fixture['config'] ), 'available', $fixture['sibling_candidate'], 'reconnecting' ),
				'manual reconnect'    => array( array(), 'manual_required', null, 'reconnect' ),
			);
			foreach ( $cases as $label => [$included, $state, $expected_candidate, $verb] ) {
				$offer = $this->make_provisioner( $secrets, $fixture['wp_root'], $included, $fixture['base'] )->recovery_state( $status );
				self::assertIsArray( $offer, $label );
				self::assertSame( $state, $offer['state'], $label );
				if ( null !== $expected_candidate ) {
					self::assertSame( $expected_candidate, $offer['candidate_path'], $label );
				}
				self::assert_contains_all( $offer['message'], array( 'not shared with another WordPress site', 'staging', $verb ), $label );
				self::assertStringNotContainsStringIgnoringCase( 'adopt', $offer['message'], $label );
				self::assertStringNotContainsString( $canary, $offer['message'], $label );
			}
		} finally {
			$this->cleanup_storage_fixture( $fixture );
		}
	}

	public function test_reset_storage_panel_renders_accessible_shared_path_warning_and_omits_it_for_db_key_only_reset(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html         = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_key_missing', 'Encrypted file exists without its database key.' ),
			array(
				'state'          => 'reset_available',
				'message'        => 'Verify RAN_BOOSTER_ENCRYPTED_SECRETS_DIR is not shared before resetting.',
				'candidate_path' => null,
				'token'          => null,
				'confirmation'   => SecretsStorageProvisioner::RESET_CONFIRMATION,
			)
		);
		$xpath        = $this->xpath( $html );
		$warning_text = $this->assert_warning_notice( $xpath, 'ran-booster-storage-shared-path-warning', 'data-ran-booster-storage-shared-path-warning', 'reset' );
		self::assert_contains_all( $warning_text, array( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php', 'ran-booster-store.json', 'staging', 'deleting Booster' ) );
		self::assertStringNotContainsStringIgnoringCase( 'adopt', $warning_text );
		self::assertStringNotContainsString( self::secret_canary(), $html );
		self::assert_count( $xpath, 0, '//*[@data-ran-booster-storage-shared-path-warning="delete"]' );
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
		self::assert_count( $key_xpath, 0, '//*[@id="ran-booster-storage-shared-path-warning"]' );
		self::assertFalse( $this->first_element( $key_xpath, '//form[@data-ran-booster-storage-reset-form]//button[@type="submit"]' )->hasAttribute( 'aria-describedby' ) );
	}

	public function test_reconnect_existing_storage_panel_renders_accessible_shared_path_warning_for_auto_and_manual_paths(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$status       = SecretsStorageProvisioningResult::storage_needs_attention( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_file_missing', 'Encrypted file missing.' );
		$available    = array(
			'state'          => 'available',
			'message'        => 'Authenticated prior storage found.',
			'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
			'token'          => str_repeat( 'a', 64 ),
		);
		$xpath        = $this->xpath( $this->render_storage( $status, $available ) );
		$warning_text = $this->assert_warning_notice( $xpath, 'ran-booster-storage-shared-path-warning', 'data-ran-booster-storage-shared-path-warning', 'reconnect' );
		self::assert_contains_all( $warning_text, array( 'live or sibling WordPress site', 'ran-booster-store.json', 'staging', 'reconnecting' ) );
		self::assertStringNotContainsStringIgnoringCase( 'adopt', $warning_text );
		self::assertStringNotContainsStringIgnoringCase( 'adopt', trim( (string) $xpath->evaluate( 'string(//div[contains(@class,"ran-booster-onboarding__storage-recovery")])' ) ) );
		self::assertSame( 'ran-booster-storage-shared-path-warning', $this->first_element( $xpath, '//form[input[@name="ran_booster[action]" and @value="adopt-secure-storage"]]//button[@type="submit"]' )->getAttribute( 'aria-describedby' ) );
		self::assert_count( $xpath, 0, '//*[@data-ran-booster-storage-shared-path-warning="delete"]' );

		// DISALLOW_FILE_MODS disabled view keeps the warning while preserving file-mods button attribution.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled_xpath = $this->xpath( $this->render_storage( $status, $available ) );
		self::assert_count( $disabled_xpath, 1, '//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-storage-shared-path-warning="reconnect"]' );
		self::assert_count( $disabled_xpath, 1, '//button[@disabled and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="Reconnect existing storage"]' );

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
		self::assert_count( $manual_xpath, 1, '//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-storage-shared-path-warning="reconnect"]' );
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
		$xpath = $this->xpath( $this->render_storage( $result ) );
		if ( ! $expect_warning ) {
			self::assert_count( $xpath, 0, '//*[@id="ran-booster-storage-shared-path-warning"]' );
			return;
		}
		$warning_text = $this->assert_warning_notice( $xpath, 'ran-booster-storage-shared-path-warning', 'data-ran-booster-storage-shared-path-warning', 'delete' );
		self::assert_count( $xpath, 'storage_needs_attention' === $result->status() ? 1 : 0, '//div[@id="ran-booster-storage"]/details[@open]' );
		self::assert_contains_all( $warning_text, array( 'Before you delete Booster, check that no other site on this server uses this storage folder.', 'wp-config.php', 'ran-booster-store.json', 'If they share the folder, give this site its own first.' ) );
		self::assert_omits_all( $warning_text, array( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'canary-del' ) );
	}

	public function test_site_origin_mismatch_auto_opens_card_renders_confirm_form_and_hides_generic_delete_reminder(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$mismatch = SecretsStorageProvisioningResult::storage_healthy( '/private/canary-origin/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, true );

		$xpath = $this->xpath( $this->render_storage( $mismatch ) );
		self::assert_count( $xpath, 1, '//div[@id="ran-booster-storage"]/details[@open]' );
		$this->assert_warning_notice( $xpath, 'ran-booster-storage-site-origin-warning', 'data-ran-booster-storage-site-origin-warning', 'settings' );
		self::assert_count( $xpath, 1, '//div[@id="ran-booster-storage-site-origin-warning"]//a[contains(@href,"#ran-booster-manual-storage-override")]' );
		self::assert_count( $xpath, 0, '//*[@data-ran-booster-storage-shared-path-warning="delete"]' );
		self::assert_count( $xpath, 1, '//form[input[@name="ran_booster[action]" and @value="confirm-storage-site-origin"] and input[@value="ran-booster-confirm-storage-site-origin"]]//button[@type="submit" and @aria-describedby="ran-booster-storage-site-origin-warning" and normalize-space(.)="This storage belongs to this site"]' );

		// Failed confirmation keeps the error alert, mismatch warning, and retry button visible without reload.
		$failed_cases = array(
			'site_origin_confirm_failed' => SecretsStorageProvisioningResult::site_origin_confirm_failed( '/private/canary-origin/ran-booster-store.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			'manual_required'            => SecretsStorageProvisioningResult::manual_required( 'site_origin_confirm_failed', 'Confirmation failed.', site_origin_mismatch: true ),
		);
		foreach ( $failed_cases as $label => $failed_result ) {
			$failed_xpath = $this->xpath(
				$this->render_storage(
					$failed_result,
					error: array(
						'key'     => 'storage_site_origin_confirm_failed',
						'message' => $failed_result->message(),
					)
				)
			);
			self::assert_count( $failed_xpath, 1, '//div[@id="ran-booster-storage"]/details[@open]//*[@id="ran-booster-storage-error" and @role="alert"]', $label );
			self::assert_count( $failed_xpath, 1, '//div[@id="ran-booster-storage-site-origin-warning"]', $label );
			self::assert_count( $failed_xpath, 1, '//form[input[@value="confirm-storage-site-origin"]]//button[@type="submit" and normalize-space(.)="This storage belongs to this site"]', $label );
		}

		// DISALLOW_FILE_MODS keeps the warning and disables confirmation with file-mods attribution.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled = $this->xpath( $this->render_storage( $mismatch ) );
		self::assert_count( $disabled, 1, '//div[@id="ran-booster-storage-site-origin-warning"]' );
		self::assert_count( $disabled, 0, '//form[input[@value="confirm-storage-site-origin"]]' );
		self::assert_count( $disabled, 1, '//button[@disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="This storage belongs to this site"]' );

		// Without activate_plugins (include_sensitive_details=false), keeps the warning and omits the POST form.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$limited = $this->xpath( $this->render_storage( $mismatch, include_sensitive_details: false ) );
		self::assert_count( $limited, 1, '//div[@id="ran-booster-storage-site-origin-warning"]' );
		self::assert_count( $limited, 0, '//form[input[@value="confirm-storage-site-origin"]]' );
	}

	public function test_envelope_version_remains_v1_without_schema_migration(): void {
		self::assertSame( 1, EncryptedSecretsEnvelopeCodec::VERSION );
	}

	private static function secret_canary(): string {
		return 'ghp_' . str_repeat( 'a', 36 );
	}

	private function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce exact mode on disposable fixture path.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable directory for provisioner fixture.
		self::assertTrue( mkdir( $path, 0700, true ) );
	}

	private function write_file( string $path, string $content, ?int $mode = null ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable test fixture file.
		self::assertNotFalse( file_put_contents( $path, $content ) );
		if ( null !== $mode ) {
			$this->set_mode( $path, $mode );
		}
	}

	/** @return array{root: string, wp_root: string, config: string, base: string, leaf: string, candidate: string, sibling_leaf: string, sibling_candidate: string} */
	private function create_storage_fixture( bool $with_sibling = false ): array {
		$root = sys_get_temp_dir() . '/ran-booster-shared-warning-' . bin2hex( random_bytes( 8 ) );
		$this->make_dir( $root . '/.ran-booster/0123456789abcdef' );
		$this->make_dir( $root . '/wordpress' );
		$canonical_root = realpath( $root );
		self::assertIsString( $canonical_root );

		$wp_root           = $canonical_root . '/wordpress';
		$config            = $wp_root . '/wp-config.php';
		$base              = $canonical_root . '/.ran-booster';
		$leaf              = $base . '/0123456789abcdef';
		$candidate         = $leaf . '/ran-booster-store.json';
		$sibling_leaf      = $base . '/abcdef0123456789';
		$sibling_candidate = $sibling_leaf . '/ran-booster-store.json';

		$this->set_mode( $base, 0700 );
		$this->write_file( $config, "<?php\n/* That's all, stop editing! Happy publishing. */\n", 0600 );
		( new WpConfigSecretsPathWriter() )->write( $config, $candidate );

		if ( $with_sibling ) {
			$this->make_dir( $sibling_leaf );
			$this->write_file( $sibling_candidate, self::secret_canary(), 0600 );
			$this->write_file( $sibling_candidate . '.lock', '', 0600 );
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

	/**
	 * @param array<string, mixed>|null                $recovery
	 * @param array{key: string, message: string}|null $error
	 */
	private function render_storage( SecretsStorageProvisioningResult $result, ?array $recovery = null, bool $include_sensitive_details = true, ?array $error = null ): string {
		$secrets_storage = ( new SecretsStorageSetupPresenter() )->build( $result, self::ACTION_URL, (string) realpath( dirname( __DIR__, 2 ) ), $include_sensitive_details, $recovery );

		return $this->render_view_payload( $secrets_storage, $error );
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

	private static function assert_count( DOMXPath $xpath, int $expected, string $query, string $context = '' ): void {
		self::assertSame( (float) $expected, $xpath->evaluate( 'count(' . $query . ')' ), '' === $context ? $query : $context . ': ' . $query );
	}

	private function assert_warning_notice( DOMXPath $xpath, string $id, string $attr, string $attr_value ): string {
		$warning = $this->first_element( $xpath, '//div[@id="' . $id . '" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @' . $attr . '="' . $attr_value . '"]' );
		self::assertFalse( $warning->hasAttribute( 'role' ), $id );

		return trim( (string) $xpath->evaluate( 'string(//div[@id="' . $id . '"])' ) );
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
