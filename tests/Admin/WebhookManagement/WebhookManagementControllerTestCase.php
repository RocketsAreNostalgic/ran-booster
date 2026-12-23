<?php
/**
 * Shared test harness base for stateless repository webhook management controller and coordinator tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Activity/InMemoryActivityConnection.php';
require_once dirname( __DIR__ ) . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/RepositoryWebhookManagementControlsWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\Operation\WebhookOperationCoordinator;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

abstract class WebhookManagementControllerTestCase extends TestCase {
	protected const SECRET_ID = 'wh_0123456789abcdef01234567';

	private mixed $previous_wpdb = null;

	protected WebhookOptionLeaseDatabase $lease_database;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET = array();
		$GLOBALS['ran_booster_interaction_test_meta'] = array();
		$this->previous_wpdb                          = $GLOBALS['wpdb'] ?? null;
		$this->lease_database                         = new WebhookOptionLeaseDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated option-lease wpdb double for webhook management tests.
		$GLOBALS['wpdb'] = $this->lease_database;
		unset( $GLOBALS['ran_booster_repository_webhook_management_nonce_tick'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior test database global.
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		unset(
			$GLOBALS['ran_booster_interaction_test_meta'],
			$GLOBALS['ran_booster_repository_webhook_management_nonce_tick'],
			$GLOBALS['ran_booster_test_capabilities']
		);
	}

	public static function op_result(
		string $state,
		string $code,
		string $delivery = 'unknown',
		string $config = 'unknown',
		?string $hook_id = '77',
		string $remediation = ''
	): RepositoryWebhookOperationResult {
		return new RepositoryWebhookOperationResult(
			$state,
			$code,
			'2026-09-05T12:00:00Z',
			$hook_id,
			array(
				'endpoint'     => $config,
				'events'       => $config,
				'content_type' => $config,
				'active'       => $config,
			),
			$delivery,
			$remediation
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @return array{
	 *   controller: WebhookManagementController,
	 *   display: WebhookDisplayModel,
	 *   state: WebhookStateStore,
	 *   secrets: ControllerTestSecretsFile
	 * }
	 */
	protected function harness(
		ControllerTestLifecycleProvider $provider,
		array $state_rows = array(),
		?ActivityStore $activity = null,
		string $repository_id = '101',
		PackageSource $source = PackageSource::BRANCH
	): array {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( 'owner/one.php' );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', $repository_id, 'main', true, 'cred_1' ) );
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( 'cred_1' );

		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$database = $this->createMock( Database::class );
		$secrets  = new ControllerTestSecretsFile( self::SECRET_ID, $repository_id );
		$registry = new ProviderRegistry( array( $provider ) );

		$storage = array(
			'exists' => array() !== $state_rows,
			'value'  => $state_rows,
		);
		$state   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;

				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);

		$readiness   = new WebhookReadiness(
			$plugin_repo,
			$theme_repo,
			$secrets,
			$database,
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		$display     = new WebhookDisplayModel( $readiness, $state );
		$coordinator = new WebhookOperationCoordinator(
			$readiness,
			$state,
			$secrets,
			$registry,
			$activity
		);
		$controller  = new WebhookManagementController(
			$coordinator,
			$display,
			$registry,
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo )
		);

		return array(
			'controller' => $controller,
			'display'    => $display,
			'state'      => $state,
			'secrets'    => $secrets,
		);
	}

	/** @return array<string, string> */
	protected function post_request( string $operation, string $credential_id, string $profile_id, bool $confirmed = true ): array {
		return array(
			'repository_webhook_management_operation' => $operation,
			'provider_code'                           => 'gh',
			'repository_id'                           => '101',
			'booster_credential_id'                   => $credential_id,
			'webhook_profile_id'                      => $profile_id,
			'return_url'                              => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			'ran_booster_confirmed'                   => $confirmed ? '1' : '0',
		);
	}

	protected function nonce( string $operation ): string {
		return $this->nonce_for_action( 'ran_booster_repository_webhook_' . $operation . '_gh_101' );
	}

	protected function nonce_for_action( string $action ): string {
		return 'nonce-for-' . hash( 'sha256', $action );
	}

	/** @return array<string, string> */
	protected function query_of( string $url ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Inspecting redirect query parameters in unit test.
		$query = parse_url( $url, PHP_URL_QUERY );
		parse_str( is_string( $query ) ? $query : '', $parsed );
		$result = array();
		foreach ( $parsed as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$result[ $key ] = $value;
			}
		}

		return $result;
	}
}
