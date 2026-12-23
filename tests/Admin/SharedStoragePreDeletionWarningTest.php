<?php
/**
 * Regression tests for shared-storage pre-deletion warnings on Healthy and configured storage panels.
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
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

final class SharedStoragePreDeletionWarningTest extends TestCase {
	private const DOCUMENTATION_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage';
	private const ACTION_URL        = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
	private const PATH_CANARY       = '/private/canary-pre-deletion-dir/ran-booster-store.json';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		parent::tearDown();
	}

	/** @return array<string, array{SecretsStorageProvisioningResult, bool}> */
	public static function configured_storage_states(): array {
		return array(
			'healthy automatic'         => array(
				SecretsStorageProvisioningResult::storage_healthy( self::PATH_CANARY, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
				false,
			),
			'healthy manual'            => array(
				SecretsStorageProvisioningResult::storage_healthy( self::PATH_CANARY, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL ),
				false,
			),
			'path_configured automatic' => array(
				SecretsStorageProvisioningResult::path_configured( self::PATH_CANARY, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
				true,
			),
			'path_configured manual'    => array(
				SecretsStorageProvisioningResult::path_configured( self::PATH_CANARY, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL ),
				true,
			),
		);
	}

	#[DataProvider( 'configured_storage_states' )]
	public function test_healthy_and_configured_storage_panels_render_pre_deletion_shared_path_warning( SecretsStorageProvisioningResult $result, bool $expect_open ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html    = $this->render_storage( $result, null );
		$xpath   = $this->xpath( $html );
		$warning = $this->first_element( $xpath, '//div[@id="ran-booster-storage-shared-path-warning" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @data-ran-booster-storage-shared-path-warning="delete"]' );

		self::assertFalse( $warning->hasAttribute( 'role' ) );
		self::assertSame( $expect_open ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' ) );

		$warning_text = trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertStringContainsString( 'Before deleting RAN Booster', $warning_text );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $warning_text );
		self::assertStringContainsString( 'wp-config.php', $warning_text );
		self::assertStringContainsString( 'ran-booster-store.json', $warning_text );
		self::assertStringContainsString( 'staging', $warning_text );
		self::assertStringNotContainsString( self::PATH_CANARY, $warning_text );
		self::assertStringNotContainsString( 'canary-pre-deletion-dir', $warning_text );
	}

	public function test_recovery_and_unconfigured_states_do_not_duplicate_or_emit_pre_deletion_warning(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$reset_xpath = $this->xpath(
			$this->render_storage(
				SecretsStorageProvisioningResult::storage_needs_attention( self::PATH_CANARY, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_key_missing', 'Missing key.' ),
				array(
					'state'        => 'reset_available',
					'message'      => 'Verify before resetting.',
					'confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
				)
			)
		);
		self::assertSame( 1.0, $reset_xpath->evaluate( 'count(//div[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertSame( 1.0, $reset_xpath->evaluate( 'count(//div[@data-ran-booster-storage-shared-path-warning="reset"])' ) );
		self::assertSame( 0.0, $reset_xpath->evaluate( 'count(//div[@data-ran-booster-storage-shared-path-warning="delete"])' ) );

		$reconnect_xpath = $this->xpath(
			$this->render_storage(
				SecretsStorageProvisioningResult::storage_needs_attention( self::PATH_CANARY, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_file_missing', 'Missing file.' ),
				array(
					'state'          => 'available',
					'message'        => 'Verify before reconnecting.',
					'candidate_path' => '/private/sibling/ran-booster-store.json',
					'token'          => str_repeat( 'a', 64 ),
				)
			)
		);
		self::assertSame( 1.0, $reconnect_xpath->evaluate( 'count(//div[@id="ran-booster-storage-shared-path-warning"])' ) );
		self::assertSame( 1.0, $reconnect_xpath->evaluate( 'count(//div[@data-ran-booster-storage-shared-path-warning="reconnect"])' ) );
		self::assertSame( 0.0, $reconnect_xpath->evaluate( 'count(//div[@data-ran-booster-storage-shared-path-warning="delete"])' ) );

		foreach ( array(
			SecretsStorageProvisioningResult::setup_available( self::PATH_CANARY ),
			SecretsStorageProvisioningResult::manual_required( 'storage_key_present_without_path', 'Manual required.' ),
			SecretsStorageProvisioningResult::unsupported( 'unsupported', 'Unsupported.' ),
			SecretsStorageProvisioningResult::pending_verification( self::PATH_CANARY ),
		) as $unconfigured_result ) {
			$unconfigured_xpath = $this->xpath( $this->render_storage( $unconfigured_result, null ) );
			self::assertSame( 0.0, $unconfigured_xpath->evaluate( 'count(//*[@id="ran-booster-storage-shared-path-warning"])' ), $unconfigured_result->code() );
		}
	}

	/** @param array<string, mixed>|null $recovery */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Included view template reads $secrets_storage from caller scope.
	private function render_storage( SecretsStorageProvisioningResult $result, ?array $recovery ): string {
		$secrets_storage                      = ( new SecretsStorageSetupPresenter() )->build( $result, self::ACTION_URL, (string) realpath( dirname( __DIR__, 2 ) ), true, $recovery );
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
