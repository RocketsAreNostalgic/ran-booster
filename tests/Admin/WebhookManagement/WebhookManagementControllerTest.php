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
use RAN\Admin\Interaction\AdminInteractionOutcome;
use RAN\Admin\Interaction\AdminInteractionRequest;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\PackageSource;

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
		self::assertFalse(
			$controller->delivery_status(
				array(
					'provider_code' => 'gh',
					'repository_id' => $repository_id,
					'since'         => $since,
					'_wpnonce'      => $this->nonce_for_action( WebhookManagementController::delivery_nonce_action( 'gh', $repository_id, $since ) ),
				)
			)
		);
	}

	public function test_upsert_runs_explicit_ping_and_records_state_and_listen_since(): void {
		$provider = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
			$this->nonce( 'upsert' )
		);
		$query    = $this->query_of( $redirect );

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
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'upsert', 'cred_1', '' ),
			$this->nonce( 'upsert' )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array(), $provider->calls );
		self::assertSame( 'invalid_request', $query['webhook_management_result'] ?? null );
	}

	public function test_validate_runs_check_then_ping_on_confirmed_and_skips_ping_on_drift_or_absence(): void {
		// Confirmed -> calls check then ping, sets listen_since bumped past previous last_verified_at.
		$confirmed = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness   = $this->harness(
			$confirmed,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 ),
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			)
		);
		$redirect  = $harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query     = $this->query_of( $redirect );

		self::assertSame( array( 'check', 'ping' ), $confirmed->calls );
		self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'configuration_confirmed', $query['webhook_management_result'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
		self::assertNotEmpty( $query['webhook_management_since'] ?? '' );
		// Prior verification timestamp is strictly older than listen_since so delivery_status starts false.
		self::assertFalse( $harness['display']->delivery_confirmed( 'gh', '101', (string) $query['webhook_management_since'] ) );

		// Drift -> calls check only, skips ping.
		$drift          = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_drift', 'unverified', 'mismatched' )
		);
		$drift_harness  = $this->harness( $drift );
		$drift_redirect = $drift_harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$drift_query    = $this->query_of( $drift_redirect );

		self::assertSame( array( 'check' ), $drift->calls );
		self::assertSame( 'configuration_drift', $drift_query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $drift_query['webhook_management_ping'] ?? null );

		// Hook absent -> calls check only, skips ping.
		$absent          = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'hook_absent', 'absent', 'unknown', null )
		);
		$absent_harness  = $this->harness( $absent );
		$absent_redirect = $absent_harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$absent_query    = $this->query_of( $absent_redirect );

		self::assertSame( array( 'check' ), $absent->calls );
		self::assertSame( 'hook_absent', $absent_query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $absent_query['webhook_management_ping'] ?? null );
	}

	public function test_remove_deletes_remote_hook_local_state_and_created_secret_at_matching_revision(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00Z',
					'last_verified_secret_id' => self::SECRET_ID,
					'created_secret_id'       => self::SECRET_ID,
					'created_secret_revision' => 3,
				),
			)
		);

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '' ),
			$this->nonce( 'remove' )
		);
		$query    = $this->query_of( $redirect );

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
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00Z',
					'last_verified_secret_id' => self::SECRET_ID,
					'created_secret_id'       => self::SECRET_ID,
					'created_secret_revision' => 3,
				),
			),
			source: PackageSource::RELEASE_ASSET
		);

		// Upsert and validate stay rejected on Releases-only repositories.
		$upsert_query = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			)
		);
		self::assertSame( 'invalid_request', $upsert_query['webhook_management_result'] ?? null );

		$validate_query = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'validate', 'cred_1', '' ),
				$this->nonce( 'validate' )
			)
		);
		self::assertSame( 'invalid_request', $validate_query['webhook_management_result'] ?? null );
		self::assertSame( array(), $provider->calls );

		// Confirmed remove cleans up remote hook, local verification state, and unchanged Booster-created secret.
		$remove_query = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'remove', 'cred_1', '' ),
				$this->nonce( 'remove' )
			)
		);
		self::assertSame( array( 'delete' ), $provider->calls );
		self::assertSame( 'remove', $remove_query['webhook_management_operation'] ?? null );
		self::assertSame( 'removed', $remove_query['webhook_management_result'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	public function test_validate_confirms_fresh_same_second_delivery_without_skipping_a_full_second(): void {
		$provider = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00.100000Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			static fn (): string => '2026-09-05T12:00:00.100000Z'
		);

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query    = $this->query_of( $redirect );
		$since    = (string) ( $query['webhook_management_since'] ?? '' );

		self::assertSame( '2026-09-05T12:00:00.100001Z', $since );
		self::assertFalse( $harness['display']->delivery_confirmed( 'gh', '101', $since ) );

		// A fresh ping arriving later in the same second is recorded and immediately confirmed.
		self::assertSame(
			WebhookStateStore::WRITE_APPLIED,
			$harness['state']->record_verified( 'gh', '101', '2026-09-05T12:00:00.250000Z' )
		);
		self::assertTrue( $harness['display']->delivery_confirmed( 'gh', '101', $since ) );
	}

	public function test_remove_retains_secret_provenance_when_local_secret_deletion_fails_and_cleans_up_on_retry(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00.000000Z',
					'last_verified_secret_id' => self::SECRET_ID,
					'created_secret_id'       => self::SECRET_ID,
					'created_secret_revision' => 3,
				),
			)
		);

		$harness['secrets']->fail_delete = true;
		$first_redirect                  = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '' ),
			$this->nonce( 'remove' )
		);
		$first_query                     = $this->query_of( $first_redirect );

		self::assertSame( 'local_profile_release_failed', $first_query['webhook_management_result'] ?? null );
		self::assertSame( 'partial', $first_query['webhook_management_state'] ?? null );
		self::assertSame(
			array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => null,
				'last_verified_secret_id' => null,
				'created_secret_id'       => self::SECRET_ID,
				'created_secret_revision' => 3,
			),
			$harness['state']->find( 'gh', '101' )
		);

		// Once secret storage recovers, a retry Remove deletes the unchanged secret and clears state.
		$harness['secrets']->fail_delete = false;
		$retry_redirect                  = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '' ),
			$this->nonce( 'remove' )
		);
		$retry_query                     = $this->query_of( $retry_redirect );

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
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );

		$remove = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'remove', 'cred_1', '' ),
				$this->nonce( 'remove' )
			)
		);
		self::assertSame( 'forbidden', $remove['webhook_management_result'] ?? null );

		$create_secret = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', WebhookManagementController::CREATE_REPOSITORY_SECRET ),
				$this->nonce( 'upsert' )
			)
		);
		self::assertSame( 'forbidden', $create_secret['webhook_management_result'] ?? null );
		self::assertSame( array(), $provider->calls );

		// Reusing an existing secret on upsert is still permitted when file_mods_disabled is true.
		$reuse = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			)
		);
		self::assertSame( 'configured_pending_delivery', $reuse['webhook_management_result'] ?? null );
		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
	}

	public function test_delivery_status_verifies_capability_nonce_and_since_without_remote_calls(): void {
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:05Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			)
		);

		$since = '2026-09-05T12:00:00Z';
		$nonce = $this->nonce_for_action( WebhookManagementController::delivery_nonce_action( 'gh', '101', $since ) );
		self::assertTrue(
			$harness['controller']->delivery_status(
				array(
					'provider_code' => 'gh',
					'repository_id' => '101',
					'since'         => $since,
					'_wpnonce'      => $nonce,
				)
			)
		);
		self::assertNull(
			$harness['controller']->delivery_status(
				array(
					'provider_code' => 'gh',
					'repository_id' => '101',
					'since'         => $since,
					'_wpnonce'      => 'bad-nonce',
				)
			)
		);
		self::assertSame( array(), $provider->calls );
	}

	public function test_unconfirmed_remove_refuses_execution_and_redirects_to_signed_confirm_step(): void {
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );
		// Even with the AdminInteractionFacade registered (as in production), a plain no-JS POST redirects to confirm.
		$harness['controller']->use_admin_interaction_facade(
			new class() implements AdminInteractionFacade {
				public function render_form_attributes( AdminInteractionRequest $request ): void {
					unset( $request );
				}

				public function is_enhanced_request( AdminInteractionRequest $request ): bool {
					unset( $request );

					return false;
				}

				public function respond( AdminInteractionOutcome $outcome ): never {
					unset( $outcome );
					throw new \RuntimeException( 'Non-enhanced unconfirmed remove must redirect instead of responding inline.' );
				}
			}
		);
		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '', false ),
			$this->nonce( 'remove' )
		);

		self::assertSame( array(), $provider->calls, 'Unconfirmed remove must never invoke provider delete.' );
		$query = $this->query_of( $redirect );
		self::assertSame( 'ran-booster', $query['page'] ?? null );
		self::assertSame( 'gh', $query['tab'] ?? null );
		self::assertSame( 'repositories', $query['panel'] ?? null );
		self::assertSame( '101', $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
		self::assertSame( 'remove-webhook', $query['ran_booster_confirm'] ?? null );
		self::assertSame( 'cred_1', $query['confirm_credential'] ?? null );
		self::assertNotEmpty( $query['_ran_booster_confirm_nonce'] ?? '' );

		$previous_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test saves and restores $_GET around signed confirm verification.
		$_GET         = $query;
		try {
			$context = $harness['controller']->confirm_remove_context( 'gh', '101' );
			self::assertNotNull( $context );
			self::assertSame( 'gh', $context['provider_code'] );
			self::assertSame( '101', $context['repository_id'] );
			self::assertSame( 'cred_1', $context['credential_id'] );
			self::assertStringContainsString( 'page=ran-booster&tab=gh&panel=repositories&repository=101', $context['return_url'] );

			$_GET['_ran_booster_confirm_nonce'] = 'tampered';
			self::assertNull( $harness['controller']->confirm_remove_context( 'gh', '101' ) );
		} finally {
			$_GET = $previous_get;
		}
	}
}
