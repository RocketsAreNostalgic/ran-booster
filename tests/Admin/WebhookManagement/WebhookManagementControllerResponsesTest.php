<?php
/**
 * Unit tests for webhook management signed redirects, nonces, remediation, and inline responses.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Activity\ActivityStore;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\Interaction\AdminInteractionOutcome;
use RAN\Admin\Interaction\AdminInteractionRequest;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\AssertsExceptions;

final class WebhookManagementControllerResponsesTest extends WebhookManagementControllerTestCase {
	use AssertsExceptions;

	/** @return array<string, array{string, string, bool}> */
	public static function missing_credential_operations(): array {
		return array(
			'upsert with blank secret' => array( 'upsert', '', true ),
			'validate'                 => array( 'validate', '', true ),
			'unconfirmed remove'       => array( 'remove', '', false ),
		);
	}

	#[DataProvider( 'missing_credential_operations' )]
	public function test_missing_credential_returns_invalid_token_redirect_across_operations_without_remote_calls_or_boxed_inline_notice( string $operation, string $profile_id, bool $confirmed ): void {
		$facade   = $this->enhanced_spy_facade();
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );
		$harness['controller']->use_admin_interaction_facade( $facade );

		$query = $this->post_query( $harness['controller'], $operation, '', $profile_id, $confirmed );

		self::assertSame( array(), $provider->calls );
		self::assertSame( array(), $facade->responses );
		self::assertSame( 'invalid_token', $query['webhook_management_result'] ?? null );
		self::assertArrayNotHasKey( 'ran_booster_confirm', $query );

		// Capability and nonce checks still take precedence over missing credential.
		$forged_query = $this->post_query( $this->harness( new ControllerTestLifecycleProvider() )['controller'], $operation, '', $profile_id, $confirmed, 'forged-nonce' );
		self::assertSame( 'invalid_request', $forged_query['webhook_management_result'] ?? null );
	}

	/** @return array<string, array{string, bool}> */
	public static function missing_webhook_secret_operations(): array {
		return array(
			'upsert requires secret' => array( 'upsert', true ),
			'validate skips secret'  => array( 'validate', false ),
			'remove skips secret'    => array( 'remove', false ),
		);
	}

	#[DataProvider( 'missing_webhook_secret_operations' )]
	public function test_missing_webhook_secret_fails_only_on_upsert_without_remote_calls_or_boxed_inline_notice( string $operation, bool $expects_missing_secret ): void {
		$facade   = $this->enhanced_spy_facade();
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );
		if ( $expects_missing_secret ) {
			$harness['controller']->use_admin_interaction_facade( $facade );
		}

		$query = $this->post_query( $harness['controller'], $operation, 'cred_1', '' );

		if ( $expects_missing_secret ) {
			self::assertSame( array(), $provider->calls );
			self::assertSame( array(), $facade->responses );
			self::assertSame( 'missing_webhook_secret', $query['webhook_management_result'] ?? null );
			self::assertSame( 'upsert', $query['webhook_management_operation'] ?? null );
		} else {
			self::assertNotSame( 'missing_webhook_secret', $query['webhook_management_result'] ?? null );
			self::assertNotSame( array(), $provider->calls );
		}
	}

	#[DataProvider( 'failure_mapping_cases' )]
	public function test_provider_failure_codes_round_trip_through_signed_redirect_and_render_option_a_copy( string $operation, string $code, string $state, string $expected_message ): void {
		$result  = self::op_result( $state, $code, hook_id: null );
		$harness = $this->harness( new ControllerTestLifecycleProvider( upsert_result: $result, check_result: $result, delete_result: $result ) );

		$_GET    = $this->post_query( $harness['controller'], $operation, 'cred_1', 'upsert' === $operation ? self::SECRET_ID : '' );
		$context = $harness['controller']->panel_context( 'gh', '101' );

		self::assertSame( $code, $context['result'] );
		self::assertSame( $operation, $context['operation'] );
		self::assertSame( $state, $context['state'] );
		self::assertSame( $expected_message, $harness['display']->notice( (string) $context['result'], 'GitHub', $context['remediation'], $context['operation'], $context['state'] ) );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function failure_mapping_cases(): array {
		return array(
			'classic scope on upsert'       => array( 'upsert', 'classic_scope_insufficient', 'failed', 'This classic token needs the admin:repo_hook scope. Nothing was changed.' ),
			'classic scope on remove'       => array( 'remove', 'classic_scope_insufficient', 'failed', 'This classic token needs the admin:repo_hook scope. Nothing was changed.' ),
			'fine-grained denied on remove' => array( 'remove', 'fine_grained_permission_denied', 'failed', 'This fine-grained token needs the Webhooks permission (read and write) on this repository. Add it and try again, or remove the webhook by hand on GitHub.' ),
			'permission denied on remove'   => array( 'remove', 'permission_denied', 'failed', 'The selected credential cannot manage webhooks on this repository. Choose another credential, or remove the webhook by hand on GitHub.' ),
			'repo not found on remove'      => array( 'remove', 'repository_not_found_or_no_access', 'failed', 'GitHub could not find the repository, or the credential cannot manage its webhooks. Choose another credential, or remove the webhook by hand on GitHub.' ),
			'identity mismatch on validate' => array( 'validate', 'repository_identity_mismatch', 'failed', 'This credential is for a different repository. Nothing was changed.' ),
			'transport_other pre-mutation'  => array( 'upsert', 'transport_other', 'failed', 'Couldn\'t reach GitHub. Nothing was changed; try again.' ),
			'transport_other post-mutation' => array( 'upsert', 'transport_other', 'ambiguous', 'Couldn\'t reach GitHub; the outcome is unknown. Validate or inspect the webhook on GitHub before retrying.' ),
			'matching hooks ambiguous'      => array( 'upsert', 'matching_hooks_ambiguous', 'failed', 'More than one webhook for this site exists on GitHub. Remove the duplicates there, then try again.' ),
		);
	}

	public function test_remediation_never_enters_redirect_url_and_is_claimed_once_behind_signed_marker_and_capability(): void {
		$harness  = $this->harness( new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'ambiguous', 'custom_provider_code', hook_id: null, remediation: 'Check webhook delivery logs on GitHub.' ) ) );
		$redirect = $harness['controller']->handle_admin_post( $this->post_request( 'upsert', 'cred_1', self::SECRET_ID ), $this->nonce( 'upsert' ) );
		$query    = $this->query_of( $redirect );

		self::assertArrayNotHasKey( 'webhook_management_remediation', $query );
		self::assertStringNotContainsString( 'Check', $redirect );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{32}\z/', $query['webhook_management_marker'] ?? '' );

		// Spoofed URL remediation is ignored and missing capability cannot claim the held row.
		$_GET                                     = array_merge( $query, array( 'webhook_management_remediation' => 'Spoofed text.' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		$refused                                  = $harness['controller']->panel_context( 'gh', '101' );
		self::assertNull( $refused['result'] );
		self::assertNull( $refused['remediation'] );

		// Authorized read claims the held remediation once and deletes it on read.
		unset( $GLOBALS['ran_booster_test_capabilities'] );
		$first = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'custom_provider_code', $first['result'] );
		self::assertSame( 'Check webhook delivery logs on GitHub.', $first['remediation'] );

		$second = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'custom_provider_code', $second['result'] );
		self::assertNull( $second['remediation'] );
	}

	/** @return array<string, array{int}> */
	public static function valid_nonce_ticks(): array {
		return array(
			'current tick'  => array( 1 ),
			'previous tick' => array( 2 ),
		);
	}

	#[DataProvider( 'valid_nonce_ticks' )]
	public function test_default_nonce_check_accepts_both_valid_ticks_and_rejects_an_invalid_nonce( int $tick ): void {
		$GLOBALS['ran_booster_repository_webhook_management_nonce_tick'] = $tick;
		$provider = new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'ambiguous', 'custom_provider_code', hook_id: null, remediation: 'Check webhook delivery logs on GitHub.' ) );
		$harness  = $this->harness( $provider );

		// Mutation.
		$this->post_query( $harness['controller'], 'upsert', 'cred_1', self::SECRET_ID, true, 'forged' );
		self::assertCount( 0, $provider->calls );
		$query = $this->post_query( $harness['controller'], 'upsert', 'cred_1', self::SECRET_ID, true, $this->nonce_for_action( 'ran_booster_repository_webhook_upsert_gh_101' ) );
		self::assertSame( 'upsert', $provider->calls[0] ?? null );

		// Signed result and remediation verification.
		$_GET = array_merge( $query, array( '_ran_booster_webhook_result_nonce' => 'forged' ) );
		self::assertNull( $harness['controller']->panel_context( 'gh', '101' )['result'] );
		$_GET    = $query;
		$context = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'custom_provider_code', $context['result'] );
		self::assertSame( 'Check webhook delivery logs on GitHub.', $context['remediation'] );

		// Delivery polling.
		$since = '2026-09-05T12:00:00Z';
		$poll  = array(
			'provider_code' => 'gh',
			'repository_id' => '101',
			'since'         => $since,
			'_wpnonce'      => 'forged',
		);
		self::assertNull( $harness['controller']->delivery_status( $poll ) );
		$poll['_wpnonce'] = $this->nonce_for_action( WebhookManagementController::delivery_nonce_action( 'gh', '101', $since ) );
		self::assertIsBool( $harness['controller']->delivery_status( $poll ) );
	}

	public function test_validate_failures_bypass_single_paragraph_interaction_responder_while_upsert_failures_stay_inline(): void {
		$facade = $this->enhanced_spy_facade();

		// Failed Validate check redirects so panel.php renders Settings and Ping as two labelled lines.
		$validate_harness = $this->harness( new ControllerTestLifecycleProvider( check_result: self::op_result( 'failed', 'permission_denied', hook_id: null ) ) );
		$validate_harness['controller']->use_admin_interaction_facade( $facade );
		$query = $this->post_query( $validate_harness['controller'], 'validate', 'cred_1', '' );
		self::assertSame( array(), $facade->responses );
		self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'permission_denied', $query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $query['webhook_management_ping'] ?? null );

		// Failed inline-safe Upsert still uses the AdminInteractionFacade responder.
		$upsert_harness = $this->harness( new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'failed', 'classic_scope_insufficient', hook_id: null ) ) );
		$upsert_harness['controller']->use_admin_interaction_facade( $facade );
		self::assert_throws(
			\RuntimeException::class,
			fn (): array => $this->post_query( $upsert_harness['controller'], 'upsert' ),
			'Expected inline-safe upsert failure to respond via AdminInteractionFacade.',
			'responded'
		);
		self::assertCount( 1, $facade->responses );
	}

	public function test_an_inline_response_announces_the_stored_outcome_before_it_ends_the_request(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$events                                  = new \ArrayObject();
		$facade                                  = $this->enhanced_spy_facade(
			static function () use ( $events ): never {
				// The real responder exits, so nothing held past this point ever runs.
				$events->append( 'response' );
				throw new \LogicException( 'exited' );
			}
		);
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $events ): void {
			$events->append( $record['operation'] . ' ' . $record['status'] . ' ' . $record['reason'] );
		};
		$harness = $this->harness( new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'failed', 'classic_scope_insufficient', hook_id: null ) ), activity: new ActivityStore( new InMemoryActivityConnection() ) );
		$harness['controller']->use_admin_interaction_facade( $facade );
		try {
			// The admin-post entry point holds the action for the whole operation, as the controls do.
			self::assert_throws(
				\LogicException::class,
				fn (): array => ActivityStore::announce_after( fn (): array => $this->post_query( $harness['controller'], 'upsert' ) ),
				'The inline-safe failure must end the request through the responder.',
				'exited'
			);
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
		}

		self::assertSame( array( 'webhook.upsert failed webhook.operation_failed', 'response' ), $events->getArrayCopy() );
	}

	/**
	 * @param ?Closure(AdminInteractionOutcome): never $on_respond
	 * @return AdminInteractionFacade&object{responses: list<AdminInteractionOutcome>}
	 */
	private function enhanced_spy_facade( ?Closure $on_respond = null ): AdminInteractionFacade {
		return new class( $on_respond ) implements AdminInteractionFacade {
			/** @var list<AdminInteractionOutcome> */
			public array $responses = array();

			/** @param ?Closure(AdminInteractionOutcome): never $on_respond */
			public function __construct( private readonly ?Closure $on_respond ) {}

			public function render_form_attributes( AdminInteractionRequest $request ): void {
				unset( $request );
			}

			public function is_enhanced_request( AdminInteractionRequest $request ): bool {
				unset( $request );
				return true;
			}

			public function respond( AdminInteractionOutcome $outcome ): never {
				$this->responses[] = $outcome;
				if ( null !== $this->on_respond ) {
					( $this->on_respond )( $outcome );
				}
				throw new \RuntimeException( 'responded' );
			}
		};
	}

	/** @return array<string, string> */
	private function post_query( WebhookManagementController $controller, string $operation, string $credential_id = 'cred_1', string $profile_id = self::SECRET_ID, bool $confirmed = true, ?string $nonce = null ): array {
		return $this->query_of( $controller->handle_admin_post( $this->post_request( $operation, $credential_id, $profile_id, $confirmed ), $nonce ?? $this->nonce( $operation ) ) );
	}
}
