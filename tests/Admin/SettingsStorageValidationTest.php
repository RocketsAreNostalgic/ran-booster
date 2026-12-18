<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

final class SettingsStorageValidationTest extends TestCase {
	private const DOCUMENTATION_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage';
	private const ACTION_URL        = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts']
		);

		parent::tearDown();
	}

	public function test_reset_form_renders_required_label_novalidate_and_hidden_validity_indicator_above_help(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html  = $this->render_reset_storage(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
				'storage_file_missing',
				'The encrypted credential file is missing.'
			)
		);
		$xpath = $this->xpath( $html );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//form[@novalidate and @data-ran-booster-storage-reset-form and contains(@class,"ran-booster-settings-field")])' )
		);
		self::assertSame(
			'Type ' . SecretsStorageProvisioner::RESET_CONFIRMATION . ' to confirm (required)',
			trim( (string) $xpath->evaluate( 'string(//label[@for="ran-booster-reset-confirmation"])' ) )
		);

		$input = $this->first_element( $xpath, '//input[@id="ran-booster-reset-confirmation"]' );
		self::assertSame( 'ran-booster-reset-confirmation-help', $input->getAttribute( 'aria-describedby' ) );
		self::assertFalse( $input->hasAttribute( 'aria-invalid' ) );
		self::assertFalse( $input->hasAttribute( 'autofocus' ) );
		self::assertSame( 'ran-booster-reset-confirmation-error', $input->getAttribute( 'data-error-target' ) );
		self::assertSame(
			'Type ' . SecretsStorageProvisioner::RESET_CONFIRMATION . ' exactly to confirm resetting credential storage.',
			$input->getAttribute( 'data-error-message' )
		);

		$indicator = $this->first_element( $xpath, '//p[@id="ran-booster-reset-confirmation-error"]' );
		self::assertTrue( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame( 'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid', $indicator->getAttribute( 'class' ) );
		self::assertSame( 'reset_confirmation', $indicator->getAttribute( 'data-ran-booster-field-error' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-reset-confirmation-error"]/svg[contains(@class,"ran-wp-ui-validity-indicator__icon")])' ) );

		// Indicator sits directly under the input and above its help text.
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//input[@id="ran-booster-reset-confirmation"]/following-sibling::*[1][self::p and @id="ran-booster-reset-confirmation-error"]/following-sibling::*[1][self::p and @id="ran-booster-reset-confirmation-help"])' )
		);
	}

	public function test_invalid_reset_roundtrip_renders_visible_validity_indicator_aria_invalid_and_autofocus(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html  = $this->render_reset_storage(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
				'storage_reset_request_invalid',
				'The empty-storage reset request is invalid. Review the current storage state and try again.'
			)
		);
		$xpath = $this->xpath( $html );

		$input = $this->first_element( $xpath, '//input[@id="ran-booster-reset-confirmation"]' );
		self::assertSame( 'true', $input->getAttribute( 'aria-invalid' ) );
		self::assertTrue( $input->hasAttribute( 'autofocus' ) );
		self::assertSame(
			'ran-booster-reset-confirmation-error ran-booster-reset-confirmation-help',
			$input->getAttribute( 'aria-describedby' )
		);

		$indicator = $this->first_element( $xpath, '//p[@id="ran-booster-reset-confirmation-error"]' );
		self::assertFalse( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame(
			'Type ' . SecretsStorageProvisioner::RESET_CONFIRMATION . ' exactly to confirm resetting credential storage.',
			trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-reset-confirmation-error"])' ) )
		);
	}

	public function test_recovery_state_preserves_reset_form_after_invalid_confirmation_on_missing_key_storage(): void {
		$root      = sys_get_temp_dir() . '/ran-booster-storage-validation-' . bin2hex( random_bytes( 8 ) );
		$wp_root   = $root . '/wordpress';
		$config    = $wp_root . '/wp-config.php';
		$base      = $root . '/.ran-booster';
		$leaf      = $base . '/0123456789abcdef';
		$candidate = $leaf . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable directories for recovery_state() ownership and scanning.
		self::assertTrue( mkdir( $leaf, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable WordPress root for owned wp-config.php verification.
		self::assertTrue( mkdir( $wp_root, 0700, true ) );
		$canonical_root = realpath( $root );
		self::assertIsString( $canonical_root );
		$wp_root   = $canonical_root . '/wordpress';
		$config    = $wp_root . '/wp-config.php';
		$base      = $canonical_root . '/.ran-booster';
		$leaf      = $base . '/0123456789abcdef';
		$candidate = $leaf . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable wp-config.php for owned automatic definition verification.
		self::assertNotFalse( file_put_contents( $config, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set required 0600 permissions on disposable wp-config.php.
		self::assertTrue( chmod( $config, 0600 ) );
		( new \RAN\Secrets\WpConfigSecretsPathWriter() )->write( $config, $candidate );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a disposable ciphertext fixture for recovery_state().
		self::assertNotFalse( file_put_contents( $candidate, 'encrypted-canary' ) );
		try {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'can_reset_orphaned_ciphertext_at' )->with( $candidate )->willReturn( true );
			$provisioner = new class( $secrets, $wp_root, $config, $base ) extends SecretsStorageProvisioner {
				public function __construct(
					SecretsFile $secrets,
					private readonly string $wp_root,
					private readonly string $config,
					private readonly string $auto_base
				) {
					parent::__construct( secrets: $secrets );
				}

				protected function wordpress_root(): string {
					return $this->wp_root;
				}

				protected function included_files(): array {
					return array( $this->config );
				}

				protected function expected_automatic_storage_base(): string {
					return $this->auto_base;
				}
			};

			$invalid_result = SecretsStorageProvisioningResult::storage_needs_attention(
				$candidate,
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
				'storage_reset_request_invalid',
				'The empty-storage reset request is invalid. Review the current storage state and try again.'
			);
			$recovery       = $provisioner->recovery_state( $invalid_result );

			self::assertIsArray( $recovery );
			self::assertSame( 'reset_available', $recovery['state'] );
			self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $recovery['confirmation'] );
		} finally {
			foreach ( array( $candidate, $config, $config . '.ran-booster.lock' ) as $file ) {
				if ( file_exists( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test fixture.
					unlink( $file );
				}
			}
			foreach ( array( $leaf, $base, $wp_root, $canonical_root ) as $directory ) {
				if ( is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test directory.
					rmdir( $directory );
				}
			}
		}
	}

	public function test_storage_directory_unavailable_without_recovery_explains_moved_site_paths_without_reset_controls(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$configured_path = '/srv/old-server-private/.ran-booster/0123456789abcdef/ran-booster-store.json';

		$html  = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$configured_path,
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
				'storage_directory_unavailable',
				'PHP cannot see the configured storage directory. It may be absent, or PHP may lack execute/traverse permission on a parent directory (keep the storage directory itself owner-only with mode 0700). If this site was moved or copied to a new server, restore ran-booster-store.json and ran-booster-store.json.lock into a private 0700 directory and update wp-config.php, or remove the stale RAN_BOOSTER_ENCRYPTED_SECRETS_DIR / RAN_BOOSTER_ENCRYPTED_SECRETS_FILE line from wp-config.php to unlock Reset database key.'
			),
			null
		);
		$xpath = $this->xpath( $html );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="storage_directory_unavailable"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-storage-moved-site-guidance])' )
		);
		$guidance_text = trim( (string) $xpath->evaluate( 'string(//div[@data-ran-booster-storage-moved-site-guidance])' ) );
		self::assertSame(
			'Moved or copied site recovery',
			trim( (string) $xpath->evaluate( 'string(//div[@data-ran-booster-storage-moved-site-guidance]/h4)' ) )
		);
		self::assertStringContainsString( 'ran-booster-store.json', $guidance_text );
		self::assertStringContainsString( 'ran-booster-store.json.lock', $guidance_text );
		self::assertStringContainsString( '0700', $guidance_text );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $guidance_text );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', $guidance_text );
		self::assertStringContainsString( 'wp-config.php', $guidance_text );
		self::assertStringContainsString( 'Reset database key', $guidance_text );
		self::assertStringNotContainsString( $configured_path, $guidance_text );
		self::assertStringNotContainsString( 'do not copy or reset only one half', $html );

		// Fail-closed invariant: no destructive reset or adoption controls render for an unavailable directory.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form[@data-ran-booster-storage-reset-form])' ) );
		self::assertStringNotContainsString( 'reset-empty-storage', $html );
		self::assertStringNotContainsString( 'reset-database-key', $html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $html );

		// Do not render moved-site fallback when another reason code is active or a recovery offer already exists.
		$other_reason_html = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$configured_path,
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
				'storage_directory_unusable',
				'The configured secrets directory uses mode 0755; mode 0700 is required.'
			),
			null
		);
		self::assertSame( 0.0, $this->xpath( $other_reason_html )->evaluate( 'count(//*[@data-ran-booster-storage-moved-site-guidance])' ) );

		$with_recovery_html = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$configured_path,
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
				'storage_directory_unavailable',
				'Current storage is missing.'
			),
			array(
				'state'          => 'available',
				'message'        => 'Authenticated prior storage found.',
				'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
				'token'          => str_repeat( 'a', 64 ),
			)
		);
		self::assertSame( 0.0, $this->xpath( $with_recovery_html )->evaluate( 'count(//*[@data-ran-booster-storage-moved-site-guidance])' ) );
	}

	private function render_reset_storage( SecretsStorageProvisioningResult $result ): string {
		return $this->render_storage(
			$result,
			array(
				'state'          => 'reset_available',
				'message'        => 'An orphaned database key was found.',
				'candidate_path' => null,
				'token'          => null,
				'confirmation'   => SecretsStorageProvisioner::RESET_CONFIRMATION,
			)
		);
	}

	/** @param array<string, mixed>|null $recovery */
	private function render_storage( SecretsStorageProvisioningResult $result, ?array $recovery ): string {
		$root                                 = (string) realpath( dirname( __DIR__, 2 ) );
		$secrets_storage                      = ( new SecretsStorageSetupPresenter() )->build(
			$result,
			self::ACTION_URL,
			$root,
			true,
			$recovery
		);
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
