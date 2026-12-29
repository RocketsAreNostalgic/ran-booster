<?php
/**
 * Server-side recovery-state and fail-closed moved-site storage view validation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Tests\Support\TempDirectoryTrait;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/** Recovery-state preservation and fail-closed unavailable-directory storage contracts. */
final class SettingsStorageValidationTest extends TestCase {
	use DomXPathTrait;
	use TempDirectoryTrait;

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

	public function test_recovery_state_preserves_reset_form_after_invalid_confirmation_on_missing_key_storage(): void {
		$canonical_root = $this->make_temp_dir( 'ran-booster-storage-validation-' );
		$wp_root        = $canonical_root . '/wordpress';
		$config         = $wp_root . '/wp-config.php';
		$base           = $canonical_root . '/.ran-booster';
		$leaf           = $base . '/0123456789abcdef';
		$candidate      = $leaf . '/ran-booster-store.json';
		self::make_dir( $leaf );
		self::make_dir( $wp_root );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable wp-config.php for owned automatic definition verification.
		self::assertNotFalse( file_put_contents( $config, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set required 0600 permissions on disposable wp-config.php.
		self::assertTrue( chmod( $config, 0600 ) );
		( new WpConfigSecretsPathWriter() )->write( $config, $candidate );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a disposable ciphertext fixture for recovery_state().
		self::assertNotFalse( file_put_contents( $candidate, 'encrypted-canary' ) );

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
		self::assertArrayHasKey( 'state', $recovery );
		self::assertArrayHasKey( 'confirmation', $recovery );
		self::assertSame( 'reset_available', $recovery['state'] );
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $recovery['confirmation'] );
	}

	public function test_storage_directory_unavailable_without_recovery_omits_reset_controls_and_redacts_path(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$configured_path = '/srv/old-server-private/.ran-booster/0123456789abcdef/ran-booster-store.json';

		$html  = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$configured_path,
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
				'storage_directory_unavailable',
				'PHP cannot see the configured storage directory.'
			),
			null
		);
		$xpath = self::dom_xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="storage_directory_unavailable"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-storage-moved-site-guidance]/h4)' ) );
		self::assertStringNotContainsString( $configured_path, trim( (string) $xpath->evaluate( 'string(//div[@data-ran-booster-storage-moved-site-guidance])' ) ) );

		// Fail-closed invariant: no destructive reset or adoption controls render for an unavailable directory.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form[@data-ran-booster-storage-reset-form])' ) );
		foreach ( array( 'reset-empty-storage', 'reset-database-key', 'adopt-secure-storage' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}

		// Do not render moved-site fallback when another reason code is active or a recovery offer already exists.
		$other_reason_html = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention( $configured_path, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, 'storage_directory_unusable', 'Mode 0700 required.' ),
			null
		);
		self::assertSame( 0.0, self::dom_xpath( $other_reason_html )->evaluate( 'count(//*[@data-ran-booster-storage-moved-site-guidance])' ) );

		$with_recovery_html = $this->render_storage(
			SecretsStorageProvisioningResult::storage_needs_attention( $configured_path, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_directory_unavailable', 'Missing.' ),
			array(
				'state'          => 'available',
				'message'        => 'Authenticated prior storage found.',
				'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
				'token'          => str_repeat( 'a', 64 ),
			)
		);
		self::assertSame( 0.0, self::dom_xpath( $with_recovery_html )->evaluate( 'count(//*[@data-ran-booster-storage-moved-site-guidance])' ) );
	}

	/** @param array<string, mixed>|null $recovery */
	private function render_storage( SecretsStorageProvisioningResult $result, ?array $recovery ): string {
		$root                                 = (string) realpath( dirname( __DIR__, 2 ) );
		$secrets_storage                      = ( new SecretsStorageSetupPresenter() )->build( $result, self::ACTION_URL, $root, true, $recovery );
		$credential_storage_documentation_url = self::DOCUMENTATION_URL;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';

		return (string) ob_get_clean();
	}
}
