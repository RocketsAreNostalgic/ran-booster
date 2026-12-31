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

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\Operation\WebhookOperationCoordinator;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\Storage\Database;
use RAN\Webhook\WebhookStateStore;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/** Shared fixture harness, wp_options lease setup, and redirect/nonce helpers for controller and coordinator tests. */
abstract class WebhookManagementControllerTestCase extends TestCase {
	use WebhookManagementFixtures;

	protected const string SECRET_ID    = 'wh_0123456789abcdef01234567';
	protected const string CALLBACK_URL = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh';

	private mixed $previous_wpdb = null;

	protected WebhookOptionLeaseDatabase $lease_database;

	#[Before]
	protected function set_up_controller_harness(): void {
		$_GET = array();
		$GLOBALS['ran_booster_interaction_test_meta'] = array();
		$this->previous_wpdb                          = $GLOBALS['wpdb'] ?? null;
		$this->lease_database                         = new WebhookOptionLeaseDatabase();
		self::set_global_wpdb( $this->lease_database );
		unset( $GLOBALS['ran_booster_repository_webhook_management_nonce_tick'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[After]
	protected function tear_down_controller_harness(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			self::set_global_wpdb( $this->previous_wpdb );
		}
		unset(
			$GLOBALS['ran_booster_interaction_test_meta'],
			$GLOBALS['ran_booster_repository_webhook_management_nonce_tick'],
			$GLOBALS['ran_booster_test_capabilities']
		);
	}

	protected static function set_global_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated option-lease wpdb double for webhook management tests.
		$GLOBALS['wpdb'] = $database;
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
		$repos       = $this->package_repositories( array( $this->package_stub( 'owner/one.php', 'owner/repo', $repository_id, 'cred_1', $source ) ) );
		$secrets     = new ControllerTestSecretsFile( self::SECRET_ID, $repository_id );
		$registry    = new ProviderRegistry( array( $provider ) );
		$state       = self::state_store_from_rows( $state_rows );
		$readiness   = new WebhookReadiness(
			$repos['plugin_repo'],
			$repos['theme_repo'],
			$secrets,
			$this->createStub( Database::class ),
			static fn (): bool => true,
			static fn (): string => self::CALLBACK_URL
		);
		$display     = new WebhookDisplayModel( $readiness, $state );
		$coordinator = new WebhookOperationCoordinator( $readiness, $state, $secrets, $registry, $activity );
		$controller  = new WebhookManagementController(
			$coordinator,
			$display,
			$registry,
			new ManagedPackageWebhookAuthorityResolver( $repos['plugin_repo'], $repos['theme_repo'] )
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

	/** @return array<string, string> */
	protected function post_query(
		WebhookManagementController $controller,
		string $operation,
		string $credential_id = 'cred_1',
		string $profile_id = '',
		bool $confirmed = true,
		?string $nonce = null
	): array {
		return $this->query_of(
			$controller->handle_admin_post(
				$this->post_request( $operation, $credential_id, $profile_id, $confirmed ),
				$nonce ?? $this->nonce( $operation )
			)
		);
	}

	/** @return array<string, string> */
	protected function delivery_request(
		string $repository_id,
		string $since,
		?string $nonce = null,
		?int $expires_at = null,
		string $result = 'configuration_confirmed',
		string $operation = 'validate',
		string $state = 'succeeded',
		?string $ping = 'ping_requested',
		?string $ping_state = 'succeeded'
	): array {
		$deadline = $expires_at ?? ( time() + WebhookManagementController::DELIVERY_POLL_WINDOW_SECONDS );

		return array_filter(
			array(
				'provider_code' => 'gh',
				'repository_id' => $repository_id,
				'since'         => $since,
				'expires_at'    => (string) $deadline,
				'result'        => $result,
				'operation'     => $operation,
				'state'         => $state,
				'ping'          => $ping,
				'ping_state'    => $ping_state,
				'_wpnonce'      => $nonce ?? $this->nonce_for_action(
					WebhookManagementController::delivery_nonce_action( 'gh', $repository_id, $since, $deadline, $result, $operation, $state, $ping, $ping_state )
				),
			),
			static fn ( ?string $value ): bool => null !== $value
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
		$parts = wp_parse_url( $url );
		parse_str( is_array( $parts ) && is_string( $parts['query'] ?? null ) ? $parts['query'] : '', $parsed );
		$result = array();
		foreach ( $parsed as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$result[ $key ] = $value;
			}
		}

		return $result;
	}
}
