<?php
/**
 * Unit tests for stateless repository webhook management controller actions and guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\PackageSource;
use RAN\Webhook\WebhookStateStore;

final class WebhookManagementControllerTest extends WebhookManagementControllerTestCase {
	/** @return iterable<string, array{string}> */
	public static function webhook_request_repository_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[DataProvider( 'webhook_request_repository_ids' )]
	public function test_webhook_action_uses_the_exact_id_for_nonce_and_branch_return( string $repository_id ): void {
		$provider                 = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$controller               = $this->harness( $provider, repository_id: $repository_id )['controller'];
		$request                  = $this->post_request( 'upsert', 'cred_1', self::SECRET_ID );
		$request['repository_id'] = $repository_id;
		$request['return_url']    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=' . rawurlencode( $repository_id );
		$query                    = $this->query_of( $controller->handle_admin_post( $request, $this->nonce_for_action( 'ran_booster_repository_webhook_upsert_gh_' . $repository_id ) ) );

		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
		self::assertSame( $repository_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
		$_GET = $query;
		self::assertSame( 'configured_pending_delivery', $controller->panel_context( 'gh', $repository_id )['result'] );

		$since = $query['webhook_management_since'] ?? null;
		self::assertIsString( $since );
		self::assertFalse( $controller->delivery_status( $this->delivery_request( $repository_id, $since ) ) );
	}

	public function test_upsert_runs_explicit_ping_and_records_state_and_listen_since(): void {
		$provider = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness  = $this->harness( $provider );
		$query    = $this->post_query( $harness['controller'], 'upsert', self::SECRET_ID );

		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
		self::assertSame( 'upsert', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'configured_pending_delivery', $query['webhook_management_result'] ?? null );
		self::assertSame( 'succeeded', $query['webhook_management_state'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
		self::assertSame( 'succeeded', $query['webhook_management_ping_state'] ?? null );
		self::assertNotEmpty( $query['webhook_management_since'] ?? '' );

		// Redirect query verifies cleanly via panel_context().
		$_GET    = $query;
		$context = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'configured_pending_delivery', $context['result'] );
		self::assertSame( 'upsert', $context['operation'] );
		self::assertSame( 'ping_requested', $context['ping'] );
		self::assertSame( $query['webhook_management_since'], $context['since'] );
	}

	public function test_upsert_with_missing_secret_selection_is_rejected_without_remote_calls(): void {
		$provider = new ControllerTestLifecycleProvider();
		$query    = $this->post_query( $this->harness( $provider )['controller'], 'upsert' );

		self::assertSame( array(), $provider->calls );
		self::assertSame( 'missing_webhook_secret', $query['webhook_management_result'] ?? null );
	}

	public function test_validate_runs_check_then_ping_on_confirmed_and_skips_ping_on_drift_or_absence(): void {
		// Confirmed -> calls check then ping, sets listen_since bumped past previous last_verified_at.
		$confirmed = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness   = $this->harness( $confirmed, self::state_rows( gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 ) ) );
		$query     = $this->post_query( $harness['controller'], 'validate' );

		self::assertSame( array( 'check', 'ping' ), $confirmed->calls );
		self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'configuration_confirmed', $query['webhook_management_result'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
		self::assertNotEmpty( $query['webhook_management_since'] ?? '' );
		// Prior verification timestamp is strictly older than listen_since so delivery_status starts false.
		self::assertFalse( $harness['display']->delivery_confirmed( 'gh', '101', (string) $query['webhook_management_since'] ) );

		// Drift or hook absence -> calls check only, skips ping.
		foreach ( array(
			'configuration_drift' => self::op_result( 'succeeded', 'configuration_drift', 'unverified', 'mismatched' ),
			'hook_absent'         => self::op_result( 'succeeded', 'hook_absent', 'absent', 'unknown', null ),
		) as $expected_result => $check_result ) {
			$provider = new ControllerTestLifecycleProvider( check_result: $check_result );
			$skip_qry = $this->post_query( $this->harness( $provider )['controller'], 'validate' );

			self::assertSame( array( 'check' ), $provider->calls, $expected_result );
			self::assertSame( $expected_result, $skip_qry['webhook_management_result'] ?? null, $expected_result );
			self::assertSame( 'skipped', $skip_qry['webhook_management_ping'] ?? null, $expected_result );
		}
	}

	public function test_remove_deletes_remote_hook_local_state_and_created_secret_at_matching_revision(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness( $provider, self::state_rows( '2026-09-05T12:00:00Z', self::SECRET_ID, self::SECRET_ID, 3 ) );
		$query    = $this->post_query( $harness['controller'], 'remove' );

		self::assertSame( array( 'delete' ), $provider->calls );
		self::assertSame( 'remove', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'removed', $query['webhook_management_result'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	public function test_releases_only_repository_allows_confirmed_remove_and_rejects_upsert_and_validate(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness(
			$provider,
			self::state_rows( '2026-09-05T12:00:00Z', self::SECRET_ID, self::SECRET_ID, 3 ),
			source: PackageSource::RELEASE_ASSET
		);

		// Upsert and validate stay rejected on Releases-only repositories.
		self::assertSame( 'invalid_request', $this->post_query( $harness['controller'], 'upsert', self::SECRET_ID )['webhook_management_result'] ?? null );
		self::assertSame( 'invalid_request', $this->post_query( $harness['controller'], 'validate' )['webhook_management_result'] ?? null );
		self::assertSame( array(), $provider->calls );

		// Confirmed remove cleans up remote hook, local verification state, and unchanged Booster-created secret.
		$remove_query = $this->post_query( $harness['controller'], 'remove' );
		self::assertSame( array( 'delete' ), $provider->calls );
		self::assertSame( 'remove', $remove_query['webhook_management_operation'] ?? null );
		self::assertSame( 'removed', $remove_query['webhook_management_result'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	public function test_validate_confirms_fresh_same_second_delivery_without_skipping_a_full_second(): void {
		$future_second = gmdate( 'Y-m-d\TH:i:s', time() + 60 );
		$provider      = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness       = $this->harness( $provider, self::state_rows( $future_second . '.100000Z' ) );
		$since         = (string) ( $this->post_query( $harness['controller'], 'validate' )['webhook_management_since'] ?? '' );

		self::assertSame( $future_second . '.100001Z', $since );
		self::assertFalse( $harness['display']->delivery_confirmed( 'gh', '101', $since ) );

		// A fresh ping arriving later in the same second is recorded and immediately confirmed.
		self::assertSame(
			WebhookStateStore::WRITE_APPLIED,
			$harness['state']->record_verified( 'gh', '101', $future_second . '.250000Z' )
		);
		self::assertTrue( $harness['display']->delivery_confirmed( 'gh', '101', $since ) );
	}

	public function test_remove_retains_secret_provenance_when_local_secret_deletion_fails_and_cleans_up_on_retry(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness( $provider, self::state_rows( '2026-09-05T12:00:00.000000Z', self::SECRET_ID, self::SECRET_ID, 3 ) );

		$harness['secrets']->fail_delete = true;
		$first_query                     = $this->post_query( $harness['controller'], 'remove' );

		self::assertSame( 'local_profile_release_failed', $first_query['webhook_management_result'] ?? null );
		self::assertSame( 'partial', $first_query['webhook_management_state'] ?? null );
		self::assertSame(
			self::state_row( null, null, self::SECRET_ID, 3 ),
			$harness['state']->find( 'gh', '101' )
		);

		// Once secret storage recovers, a retry Remove deletes the unchanged secret and clears state.
		$harness['secrets']->fail_delete = false;
		$retry_query                     = $this->post_query( $harness['controller'], 'remove' );

		self::assertSame( 'removed', $retry_query['webhook_management_result'] ?? null );
		self::assertSame( 'succeeded', $retry_query['webhook_management_state'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_disabled_refuses_remove_and_secret_creating_upsert_before_remote_calls(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Defines WordPress core DISALLOW_FILE_MODS inside an isolated test process.
		define( 'DISALLOW_FILE_MODS', true );
		$provider   = new ControllerTestLifecycleProvider();
		$controller = $this->harness( $provider )['controller'];

		self::assertSame( 'forbidden', $this->post_query( $controller, 'remove' )['webhook_management_result'] ?? null );
		self::assertSame( 'forbidden', $this->post_query( $controller, 'upsert', WebhookManagementController::CREATE_REPOSITORY_SECRET )['webhook_management_result'] ?? null );
		self::assertSame( array(), $provider->calls );

		// Reusing an existing secret on upsert is still permitted when file_mods_disabled is true.
		self::assertSame( 'configured_pending_delivery', $this->post_query( $controller, 'upsert', self::SECRET_ID )['webhook_management_result'] ?? null );
		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
	}

	public function test_delivery_status_verifies_capability_nonce_and_since_without_remote_calls(): void {
		$provider   = new ControllerTestLifecycleProvider();
		$controller = $this->harness( $provider, self::state_rows( '2026-09-05T12:00:05Z' ) )['controller'];
		$since      = '2026-09-05T12:00:00Z';

		self::assertTrue( $controller->delivery_status( $this->delivery_request( '101', $since ) ) );
		self::assertNull( $controller->delivery_status( $this->delivery_request( '101', $since, 'bad-nonce' ) ) );
		self::assertSame( array(), $provider->calls );
	}

	public function test_unconfirmed_remove_refuses_execution_and_redirects_to_signed_confirm_step(): void {
		$provider      = new ControllerTestLifecycleProvider();
		$controller    = $this->harness( $provider )['controller'];
		$respond_calls = 0;
		// Even with the AdminInteractionFacade registered (as in production), a plain no-JS POST redirects to confirm.
		$facade = $this->createStub( AdminInteractionFacade::class );
		$facade->method( 'is_enhanced_request' )->willReturn( false );
		$facade->method( 'respond' )->willReturnCallback(
			static function () use ( &$respond_calls ): never {
				++$respond_calls;
				throw new \RuntimeException( 'Non-enhanced unconfirmed remove must redirect instead of responding inline.' );
			}
		);
		$controller->use_admin_interaction_facade( $facade );

		$query = $this->post_query( $controller, 'remove', confirmed: false );

		self::assertSame( 0, $respond_calls, 'Non-enhanced unconfirmed remove must redirect instead of responding inline.' );
		self::assertSame( array(), $provider->calls, 'Unconfirmed remove must never invoke provider delete.' );
		self::assertSame( 'ran-booster', $query['page'] ?? null );
		self::assertSame( 'gh', $query['tab'] ?? null );
		self::assertSame( 'repositories', $query['panel'] ?? null );
		self::assertSame( '101', $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
		self::assertSame( 'remove-webhook', $query['ran_booster_confirm'] ?? null );
		self::assertSame( 'cred_1', $query['confirm_credential'] ?? null );
		self::assertNotEmpty( $query['_ran_booster_confirm_nonce'] ?? '' );

		$_GET = $query;
		try {
			$context = $controller->confirm_remove_context( 'gh', '101' );
			self::assertNotNull( $context );
			self::assertSame( 'gh', $context['provider_code'] );
			self::assertSame( '101', $context['repository_id'] );
			self::assertSame( 'cred_1', $context['credential_id'] );
			self::assertStringContainsString( 'page=ran-booster&tab=gh&panel=repositories&repository=101', $context['return_url'] );

			$_GET['_ran_booster_confirm_nonce'] = 'tampered';
			self::assertNull( $controller->confirm_remove_context( 'gh', '101' ) );
		} finally {
			$_GET = array();
		}
	}

	/** @return array<string, string> */
	private function post_query(
		WebhookManagementController $controller,
		string $operation,
		string $profile_id = '',
		bool $confirmed = true
	): array {
		return $this->query_of(
			$controller->handle_admin_post(
				$this->post_request( $operation, 'cred_1', $profile_id, $confirmed ),
				$this->nonce( $operation )
			)
		);
	}

	/** @return array<string, string> */
	private function delivery_request( string $repository_id, string $since, ?string $nonce = null ): array {
		return array(
			'provider_code' => 'gh',
			'repository_id' => $repository_id,
			'since'         => $since,
			'_wpnonce'      => $nonce ?? $this->nonce_for_action( WebhookManagementController::delivery_nonce_action( 'gh', $repository_id, $since ) ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function state_row(
		?string $last_verified_at = null,
		?string $last_verified_secret_id = null,
		?string $created_secret_id = null,
		?int $created_secret_revision = null
	): array {
		return array(
			'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
			'last_verified_at'        => $last_verified_at,
			'last_verified_secret_id' => $last_verified_secret_id,
			'created_secret_id'       => $created_secret_id,
			'created_secret_revision' => $created_secret_revision,
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function state_rows(
		?string $last_verified_at = null,
		?string $last_verified_secret_id = null,
		?string $created_secret_id = null,
		?int $created_secret_revision = null
	): array {
		return array(
			'gh:101' => self::state_row( $last_verified_at, $last_verified_secret_id, $created_secret_id, $created_secret_revision ),
		);
	}
}
