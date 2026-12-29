<?php
/**
 * Focused regression tests for structured Transporter Export and Import field error codes (#1681).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Deployment\WordPressWorkerWakeup;
use RuntimeException;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

final class PortabilityFieldErrorCodeTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$_FILES = array();
		$_POST  = array();
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		unset( $GLOBALS['ran_booster_repository_admin_allowed'] );
		unset( $GLOBALS['ran_booster_repository_admin_nonce_valid'] );
		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_FILES = array();
		$_POST  = array();
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		unset( $GLOBALS['ran_booster_repository_admin_allowed'] );
		unset( $GLOBALS['ran_booster_repository_admin_nonce_valid'] );
		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );

		parent::tearDown();
	}

	/** @return array<string, array{?string, ?string, string, string, string}> */
	public static function export_password_failure_cases(): array {
		return array(
			'missing password'  => array(
				null,
				null,
				'password_required',
				'password',
				'Choose a Blueprint password before exporting credentials.',
			),
			'password mismatch' => array(
				'correct-horse-battery-staple',
				'different-password-value',
				'password_mismatch',
				'password_confirmation',
				'The passwords do not match. Nothing was exported.',
			),
			'weak password'     => array(
				'12345678912345678912',
				'12345678912345678912',
				'password_weak',
				'password',
				'Password is too short or too simple.',
			),
		);
	}

	#[DataProvider( 'export_password_failure_cases' )]
	public function test_handle_export_returns_stable_code_and_field_for_password_validation_errors(
		?string $password,
		?string $confirmation,
		string $expected_code,
		string $expected_field,
		string $expected_message
	): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;
		$_POST['response_format']                            = 'json';
		$_POST['credentials']                                = array( 'gh' => array( 'valid-profile' ) );
		if ( null !== $password ) {
			$_POST['password'] = $password;
		}
		if ( null !== $confirmation ) {
			$_POST['password_confirmation'] = $confirmation;
		}

		$result = $this->controller()->handle_export();

		self::assertSame(
			array(
				'success' => false,
				'data'    => array(
					'message' => $expected_message,
					'code'    => $expected_code,
					'field'   => $expected_field,
				),
				'status'  => 400,
			),
			$result
		);
	}

	/** @return array<string, array{bool, ?string, ?string}> */
	public static function export_password_acceptance_cases(): array {
		return array(
			'unprotected without credentials'      => array( false, null, null ),
			'exact 20-char minimum variety'        => array( true, '01234567890123456789', '01234567890123456789' ),
			'matching passphrase with credentials' => array( true, 'correct-horse-battery-staple', 'correct-horse-battery-staple' ),
		);
	}

	#[DataProvider( 'export_password_acceptance_cases' )]
	public function test_handle_export_accepts_unprotected_and_minimum_valid_passwords_without_password_error_code(
		bool $include_credentials,
		?string $password,
		?string $confirmation
	): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;
		$_POST['response_format']                            = 'json';
		$_POST['packages']                                   = array( 'plugin' => array( 'example/example.php' ) );
		if ( $include_credentials ) {
			$_POST['credentials'] = array( 'gh' => array( 'valid-profile' ) );
		}
		if ( null !== $password ) {
			$_POST['password'] = $password;
		}
		if ( null !== $confirmation ) {
			$_POST['password_confirmation'] = $confirmation;
		}

		$result = $this->controller()->handle_export();

		self::assertIsArray( $result );
		self::assertFalse( $result['success'] );
		self::assertSame( 400, $result['status'] );
		self::assertSame( 'The selected packages or repository credentials changed or are invalid. Reload this page and try again.', $result['data']['message'] );
		self::assertArrayNotHasKey( 'code', $result['data'] );
		self::assertArrayNotHasKey( 'field', $result['data'] );
	}

	public function test_handle_export_general_refusal_omits_field_error_routing_metadata(): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;
		$_POST['response_format']                            = 'json';
		$_POST['credentials']                                = array( 'gh' => array( 'invalid!id' ) );

		$result = $this->controller()->handle_export();

		self::assertIsArray( $result );
		self::assertFalse( $result['success'] );
		self::assertSame( 400, $result['status'] );
		self::assertArrayNotHasKey( 'code', $result['data'] );
		self::assertArrayNotHasKey( 'field', $result['data'] );
	}

	public function test_handle_preview_missing_upload_emits_structured_code_and_field_for_json_and_htmx(): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;

		$json_result = $this->controller()->handle_preview();
		self::assertSame(
			array(
				'success' => false,
				'data'    => array(
					'message' => 'Choose a valid Blueprint ZIP.',
					'code'    => 'blueprint_missing',
					'field'   => 'blueprint',
				),
				'status'  => 400,
			),
			$json_result
		);

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		ob_start();
		try {
			$this->controller()->handle_preview();
			self::fail( 'Expected wp_die() for HTMX preview error.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'ran_booster_test_wp_die', $failure->getMessage() );
		} finally {
			$htmx_output = (string) ob_get_clean();
		}

		self::assertStringContainsString( 'data-portability-error-code="blueprint_missing"', $htmx_output );
		self::assertStringContainsString( 'data-portability-error-field="blueprint"', $htmx_output );
	}

	public function test_handle_preview_general_refusal_omits_field_error_attributes(): void {
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		$_SERVER['HTTP_HX_REQUEST']                      = 'true';

		ob_start();
		try {
			$this->controller()->handle_preview();
			self::fail( 'Expected wp_die() for HTMX preview refusal.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'ran_booster_test_wp_die', $failure->getMessage() );
		} finally {
			$htmx_output = (string) ob_get_clean();
		}

		self::assertStringNotContainsString( 'data-portability-error-code=', $htmx_output );
		self::assertStringNotContainsString( 'data-portability-error-field=', $htmx_output );
	}

	private function controller(): PortabilityController {
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$secrets   = new SecretsFile( null, array() );
		$providers = new ProviderRegistry( array(), new ProviderSecretPolicyCatalog() );
		$lock      = new WordPressUpdaterLock();
		$attempts  = new DeploymentAttemptRepository();
		$coord     = new DeploymentCoordinator(
			$attempts,
			$plugins,
			$themes,
			$providers,
			new WordPressWorkerWakeup( $attempts ),
			sys_get_temp_dir() . '/ran-booster-test-maintenance',
			$lock
		);
		$removals  = new PackageRemovalService(
			$plugins,
			$themes,
			$this->createStub( PackageRemovalGateway::class ),
			$attempts,
			$lock
		);

		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $providers, $secrets ),
				new PackageOperationService( $plugins, $themes, $coord, $removals, $lock ),
				$secrets
			),
			new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() )
		);
	}
}
