<?php
/**
 * Composable stateless repository-webhook-management/4 lifecycle runner around host CRUD closures.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RuntimeException;
use Throwable;

/**
 * Runs the RepositoryWebhookLifecycle v4 preflight, exact callback-URL matching, mutation, readback, and compensating-delete state machine.
 *
 * @phpstan-type WebhookConfigurationMap array{endpoint:string,events:string,content_type:string,active:string}
 * @phpstan-type WebhookHookRecord array{id:?string,url:?string,configuration:WebhookConfigurationMap,extra_state?:mixed}
 */
final readonly class StatelessWebhookLifecycleRunner implements RepositoryWebhookLifecycle {

	private const DEFAULT_AMBIGUOUS_REMEDIATION = 'Inspect the provider state before retrying; automatic retry is disabled.';
	private const PING_UNSUPPORTED_CODE         = 'ping_unsupported';

	/** @var Closure(string, string, ?string): (string|RepositoryWebhookOperationResult) */
	private Closure $confirm_repository;

	/** @var Closure(string, ?string, bool): (list<WebhookHookRecord>|RepositoryWebhookOperationResult) */
	private Closure $list_hooks;

	/** @var Closure(string, string, ?string, string): (string|RepositoryWebhookOperationResult) */
	private Closure $create_hook;

	/** @var Closure(string, string, string, ?string, string): (bool|RepositoryWebhookOperationResult) */
	private Closure $update_hook;

	/** @var Closure(string, string, string, ?string): (WebhookHookRecord|false|null) */
	private Closure $read_hook;

	/** @var Closure(string, string, ?string): (bool|RepositoryWebhookOperationResult) */
	private Closure $delete_hook;

	/** @var (Closure(string, string, ?string): (bool|RepositoryWebhookOperationResult))|null */
	private ?Closure $ping_hook;

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @var Closure(): string */
	private Closure $clock;

	/**
	 * @param callable(string, string, ?string): (string|RepositoryWebhookOperationResult)                $confirm_repository          Confirms remote repository identity; returns remote repository ID or a failed result.
	 * @param callable(string, ?string, bool): (list<WebhookHookRecord>|RepositoryWebhookOperationResult) $list_hooks                  Reads the complete hook list; third argument is true before any mutation.
	 * @param callable(string, string, ?string, string): (string|RepositoryWebhookOperationResult)        $create_hook                 Creates a webhook and returns its hook ID or a failure result.
	 * @param callable(string, string, string, ?string, string): (bool|RepositoryWebhookOperationResult)  $update_hook                 Updates a webhook and returns true or a failure result.
	 * @param callable(string, string, string, ?string): (WebhookHookRecord|false|null)                   $read_hook                   Reads one hook by ID: returns record, `false` when confirmed absent (404), or `null` when unreadable.
	 * @param callable(string, string, ?string): (bool|RepositoryWebhookOperationResult)                  $delete_hook                 Deletes one hook by ID and returns true or a failure result.
	 * @param (callable(string, string, ?string): (bool|RepositoryWebhookOperationResult))|null           $ping_hook                   Optional remote ping closure; when null, `ping()` fails immediately without contacting the remote.
	 * @param (callable(): bool)|null                                                                     $operation_allowed           Optional fresh operation guard.
	 * @param (callable(): string)|null                                                                   $clock                       Optional UTC timestamp supplier (`Y-m-d\TH:i:s\Z`).
	 * @param string                                                                                      $ping_unsupported_remediation Fixed safe remediation returned by `ping()` when `$ping_hook` is null.
	 * @throws InvalidArgumentException When unsupported-ping remediation exceeds safe bounds.
	 */
	public function __construct(
		callable $confirm_repository,
		callable $list_hooks,
		callable $create_hook,
		callable $update_hook,
		callable $read_hook,
		callable $delete_hook,
		?callable $ping_hook = null,
		?callable $operation_allowed = null,
		?callable $clock = null,
		private string $ping_unsupported_remediation = 'This provider does not support remote webhook pings. Trigger a push event to verify delivery.'
	) {
		if ( '' === $ping_unsupported_remediation
			|| strlen( $ping_unsupported_remediation ) > RepositoryWebhookOperationResult::MAX_REMEDIATION_BYTES
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $ping_unsupported_remediation )
		) {
			throw new InvalidArgumentException( 'Unsupported ping remediation text is invalid.' );
		}

		$this->confirm_repository = Closure::fromCallable( $confirm_repository );
		$this->list_hooks         = Closure::fromCallable( $list_hooks );
		$this->create_hook        = Closure::fromCallable( $create_hook );
		$this->update_hook        = Closure::fromCallable( $update_hook );
		$this->read_hook          = Closure::fromCallable( $read_hook );
		$this->delete_hook        = Closure::fromCallable( $delete_hook );
		$this->ping_hook          = null === $ping_hook ? null : Closure::fromCallable( $ping_hook );
		$this->operation_allowed  = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->clock              = null === $clock ? static fn (): string => gmdate( 'Y-m-d\TH:i:s\Z' ) : Closure::fromCallable( $clock );
	}

	public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $credential_profile_id );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}
		if ( null === $prepared ) {
			return $this->create_and_verify( $repository, $callback_url, $credential_profile_id, $signing_secret );
		}

		$hook_id = $this->valid_hook_id( $prepared['id'] );
		if ( null === $hook_id ) {
			return RepositoryWebhookOperationResult::failed( 'hook_inventory_invalid', self::DEFAULT_AMBIGUOUS_REMEDIATION, observed_at: $this->now() );
		}

		$updated = $this->run_guarded(
			fn (): bool|RepositoryWebhookOperationResult => ( $this->update_hook )( $repository, $hook_id, $callback_url, $credential_profile_id, $signing_secret ),
			false,
			$hook_id
		);
		if ( $updated instanceof RepositoryWebhookOperationResult ) {
			return $this->ensure_non_success_result( $updated, 'reconfigure_failed_ambiguous', $hook_id );
		}
		if ( true !== $updated ) {
			return RepositoryWebhookOperationResult::ambiguous( 'reconfigure_failed_ambiguous', self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}

		$readback = $this->safe_read_hook( $repository, $hook_id, $callback_url, $credential_profile_id );
		if ( ! is_array( $readback ) || ! is_string( $readback['id'] ) || ! hash_equals( $hook_id, $readback['id'] ) ) {
			return RepositoryWebhookOperationResult::ambiguous( 'reconfigure_readback_unavailable', self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}

		return $this->configured_result( $readback, $callback_url, $hook_id, true );
	}

	public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $credential_profile_id );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}
		if ( null === $prepared ) {
			return RepositoryWebhookOperationResult::absent( 'hook_absent', null, 'No webhook for this site is configured on the provider.', $this->now() );
		}

		[ $hook_id, $configuration, $state ] = $this->inspect_hook( $prepared, $callback_url );
		if ( null === $hook_id || 'unknown' === $state ) {
			return RepositoryWebhookOperationResult::failed( 'hook_readback_invalid', 'Inspect the remote hook before relying on it.', $hook_id, $configuration, observed_at: $this->now() );
		}
		if ( 'mismatched' === $state ) {
			return RepositoryWebhookOperationResult::drift( $configuration, $hook_id, 'Repair the webhook before relying on it.', $this->now(), 'mismatched' === ( $prepared['extra_state'] ?? null ) );
		}

		return RepositoryWebhookOperationResult::confirmed( $hook_id, observed_at: $this->now() );
	}

	public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		$this->assert_operation_allowed();
		if ( null === $this->ping_hook ) {
			return RepositoryWebhookOperationResult::failed( self::PING_UNSUPPORTED_CODE, $this->ping_unsupported_remediation, observed_at: $this->now() );
		}

		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $credential_profile_id );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}
		if ( null === $prepared ) {
			return RepositoryWebhookOperationResult::failed( 'hook_absent', 'No webhook for this site is configured on the provider.', delivery: 'absent', observed_at: $this->now() );
		}

		[ $hook_id, $configuration, $state ] = $this->inspect_hook( $prepared, $callback_url );
		if ( null === $hook_id || 'unknown' === $state ) {
			return RepositoryWebhookOperationResult::failed( 'hook_readback_invalid', 'Inspect the remote hook before sending a ping.', $hook_id, $configuration, observed_at: $this->now() );
		}
		if ( 'mismatched' === $state ) {
			return RepositoryWebhookOperationResult::failed( 'hook_ownership_mismatch', 'The remote hook does not match this site. Repair it before sending a ping.', $hook_id, $configuration, observed_at: $this->now() );
		}

		$pinged = $this->run_guarded(
			fn (): bool|RepositoryWebhookOperationResult => ( $this->ping_hook )( $repository, $hook_id, $credential_profile_id ),
			false,
			$hook_id
		);
		if ( $pinged instanceof RepositoryWebhookOperationResult ) {
			return $this->ensure_non_success_result( $pinged, 'ping_request_failed_ambiguous', $hook_id );
		}
		if ( true !== $pinged ) {
			return RepositoryWebhookOperationResult::ambiguous( 'ping_request_failed_ambiguous', self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}

		return RepositoryWebhookOperationResult::ping_requested( $hook_id, observed_at: $this->now() );
	}

	public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $credential_profile_id );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}
		if ( null === $prepared ) {
			return RepositoryWebhookOperationResult::absent( 'absence_confirmed', null, 'The remote hook is absent.', $this->now() );
		}

		$hook_id = $this->valid_hook_id( $prepared['id'] );
		if ( null === $hook_id ) {
			return RepositoryWebhookOperationResult::failed( 'hook_inventory_invalid', self::DEFAULT_AMBIGUOUS_REMEDIATION, observed_at: $this->now() );
		}

		$deleted = $this->run_guarded(
			fn (): bool|RepositoryWebhookOperationResult => ( $this->delete_hook )( $repository, $hook_id, $credential_profile_id ),
			false,
			$hook_id
		);
		if ( $deleted instanceof RepositoryWebhookOperationResult ) {
			return $this->ensure_non_success_result( $deleted, 'remove_failed_ambiguous', $hook_id );
		}
		if ( true !== $deleted ) {
			return RepositoryWebhookOperationResult::ambiguous( 'remove_failed_ambiguous', self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}

		try {
			$remaining = ( $this->list_hooks )( $repository, $credential_profile_id, false );
		} catch ( OperationRefused $refused ) {
			throw $refused;
		} catch ( Throwable ) {
			return RepositoryWebhookOperationResult::ambiguous( 'remove_readback_unavailable', self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}
		$this->assert_operation_allowed();
		if ( $remaining instanceof RepositoryWebhookOperationResult ) {
			$detail      = $remaining->to_array()['remediation'];
			$combined    = '' !== $detail ? 'Webhook removal could not be confirmed: ' . $detail : '';
			$remediation = '' !== $combined && strlen( $combined ) <= RepositoryWebhookOperationResult::MAX_REMEDIATION_BYTES ? $combined : self::DEFAULT_AMBIGUOUS_REMEDIATION;

			return RepositoryWebhookOperationResult::ambiguous( 'remove_readback_unavailable', $remediation, $hook_id, observed_at: $this->now() );
		}

		$remaining_matches = $this->matching_hooks( $remaining, $callback_url );
		if ( array() !== $remaining_matches ) {
			return RepositoryWebhookOperationResult::partial(
				'hook_still_present',
				'The remote webhook is still present after removal. Inspect the hook or remove it manually.',
				$hook_id,
				$this->inspect_hook( $remaining_matches[0], $callback_url )[1],
				$this->now()
			);
		}

		return RepositoryWebhookOperationResult::absent( 'absence_confirmed', $hook_id, 'The remote hook is absent.', $this->now() );
	}

	private function create_and_verify( string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		$created = $this->run_guarded(
			fn (): string|RepositoryWebhookOperationResult => ( $this->create_hook )( $repository, $callback_url, $credential_profile_id, $signing_secret ),
			false
		);
		if ( $created instanceof RepositoryWebhookOperationResult ) {
			return $this->ensure_non_success_result( $created, 'setup_failed_ambiguous' );
		}
		$hook_id = $this->valid_hook_id( $created );
		if ( null === $hook_id ) {
			return RepositoryWebhookOperationResult::ambiguous( 'setup_response_invalid', self::DEFAULT_AMBIGUOUS_REMEDIATION, observed_at: $this->now() );
		}

		$readback = $this->safe_read_hook( $repository, $hook_id, $callback_url, $credential_profile_id );
		if ( is_array( $readback ) && is_string( $readback['id'] ) && hash_equals( $hook_id, $readback['id'] ) ) {
			return $this->configured_result( $readback, $callback_url, $hook_id, false );
		}

		// Compensating delete when the newly created hook cannot be read back reliably.
		$this->assert_operation_allowed();
		try {
			$deleted = ( $this->delete_hook )( $repository, $hook_id, $credential_profile_id );
		} catch ( OperationRefused $refused ) {
			throw $refused;
		} catch ( Throwable ) {
			$deleted = false;
		}
		$this->assert_operation_allowed();
		$after_delete = true === $deleted ? $this->safe_read_hook( $repository, $hook_id, $callback_url, $credential_profile_id ) : null;
		if ( true === $deleted && false === $after_delete ) {
			return RepositoryWebhookOperationResult::failed( 'setup_compensated', 'The unusable remote hook was removed; setup may be tried again.', $hook_id, delivery: 'absent', observed_at: $this->now() );
		}

		return RepositoryWebhookOperationResult::partial( 'setup_compensation_incomplete', 'Inspect the identified remote hook before retrying.', $hook_id, observed_at: $this->now() );
	}

	/** @return WebhookHookRecord|false|null */
	private function safe_read_hook( string $repository, string $hook_id, string $callback_url, ?string $credential_profile_id ): array|false|null {
		$this->assert_operation_allowed();
		try {
			$record = ( $this->read_hook )( $repository, $hook_id, $callback_url, $credential_profile_id );
		} catch ( OperationRefused $refused ) {
			throw $refused;
		} catch ( ProviderRequestFailed $failure ) {
			if (
				in_array( $failure->failure->http_status, array( 404, 410 ), true )
				&& in_array( $failure->failure->reason, array( 'repository_not_found', 'repository_not_found_or_no_access', 'ref_not_found', 'http_4xx_other' ), true )
			) {
				$this->assert_operation_allowed();

				return false;
			}

			return null;
		} catch ( Throwable ) {
			return null;
		}
		$this->assert_operation_allowed();

		return $record;
	}

	/**
	 * Shared read-only v4 preamble: verify repository identity, list hooks, and match callback URL byte-for-byte.
	 *
	 * @return WebhookHookRecord|RepositoryWebhookOperationResult|null
	 */
	private function prepare( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): array|RepositoryWebhookOperationResult|null {
		$this->assert_operation_allowed();
		if ( '' === trim( $repository_id ) || strlen( $repository_id ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository_id ) ) {
			throw new RuntimeException( 'The repository identity is invalid.', 400 );
		}

		$remote_id = $this->run_guarded(
			fn (): string|RepositoryWebhookOperationResult => ( $this->confirm_repository )( $repository_id, $repository, $credential_profile_id ),
			true
		);
		if ( $remote_id instanceof RepositoryWebhookOperationResult ) {
			return $this->ensure_pre_mutation_failed( $remote_id );
		}
		if ( ! hash_equals( $repository_id, trim( $remote_id ) ) ) {
			return RepositoryWebhookOperationResult::failed( 'repository_identity_mismatch', 'This credential is for a different repository. Nothing was changed.', observed_at: $this->now() );
		}

		$hooks = $this->run_guarded(
			fn (): array|RepositoryWebhookOperationResult => ( $this->list_hooks )( $repository, $credential_profile_id, true ),
			true
		);
		if ( $hooks instanceof RepositoryWebhookOperationResult ) {
			return $this->ensure_pre_mutation_failed( $hooks );
		}

		$matched_hooks = $this->matching_hooks( $hooks, $callback_url );
		if ( 1 < count( $matched_hooks ) ) {
			return RepositoryWebhookOperationResult::failed( 'matching_hooks_ambiguous', self::DEFAULT_AMBIGUOUS_REMEDIATION, observed_at: $this->now() );
		}

		return $matched_hooks[0] ?? null;
	}

	/** @param WebhookHookRecord $hook */
	private function configured_result( array $hook, string $callback_url, string $hook_id, bool $is_repair ): RepositoryWebhookOperationResult {
		[ , $configuration, $state ] = $this->inspect_hook( $hook, $callback_url );
		if ( 'unknown' === $state ) {
			return RepositoryWebhookOperationResult::ambiguous( 'configuration_readback_invalid', self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}
		if ( 'mismatched' === $state ) {
			return RepositoryWebhookOperationResult::partial( 'configuration_readback_mismatch', 'Inspect the identified remote hook before retrying.', $hook_id, $configuration, $this->now() );
		}

		return $is_repair
			? RepositoryWebhookOperationResult::repaired( $hook_id, observed_at: $this->now() )
			: RepositoryWebhookOperationResult::created( $hook_id, observed_at: $this->now() );
	}

	/**
	 * @param WebhookHookRecord $hook
	 * @return array{0:?string,1:WebhookConfigurationMap,2:'matched'|'mismatched'|'unknown'}
	 */
	private function inspect_hook( array $hook, string $callback_url ): array {
		$endpoint      = is_string( $hook['url'] ) ? ( hash_equals( $callback_url, $hook['url'] ) ? 'matched' : 'mismatched' ) : 'unknown';
		$configuration = RepositoryWebhookOperationResult::configuration( $endpoint, $hook['configuration']['events'], $hook['configuration']['content_type'], $hook['configuration']['active'] );
		$values        = array_values( $configuration );
		if ( array_key_exists( 'extra_state', $hook ) ) {
			$extra    = $hook['extra_state'];
			$values[] = is_string( $extra ) && in_array( $extra, array( 'matched', 'mismatched', 'unknown' ), true )
				? $extra
				: 'unknown';
		}
		$state = in_array( 'unknown', $values, true ) ? 'unknown' : ( in_array( 'mismatched', $values, true ) ? 'mismatched' : 'matched' );

		return array( $this->valid_hook_id( $hook['id'] ), $configuration, $state );
	}

	/**
	 * Filter hooks strictly by verbatim byte-for-byte callback URL equality without normalization.
	 *
	 * @param list<WebhookHookRecord> $hooks
	 * @return list<WebhookHookRecord>
	 */
	private function matching_hooks( array $hooks, string $callback_url ): array {
		return array_values(
			array_filter(
				$hooks,
				static fn ( array $hook ): bool => is_string( $hook['url'] ) && hash_equals( $callback_url, $hook['url'] )
			)
		);
	}

	/** Every refusal before a remote change must have state `failed` and never claim success or absence. */
	private function ensure_pre_mutation_failed( RepositoryWebhookOperationResult $result ): RepositoryWebhookOperationResult {
		if ( 'failed' === $result->state() && ! $result->succeeded() && ! $result->confirms_absence() ) {
			return $result;
		}
		if ( $result->succeeded() || $result->confirms_absence() ) {
			return RepositoryWebhookOperationResult::failed( 'operation_failed', 'Inspect the provider state before retrying; automatic retry is disabled.', observed_at: $this->now() );
		}
		$p = $result->to_array();

		return RepositoryWebhookOperationResult::failed( $p['code'], $p['remediation'], $p['hook_id'], $p['configuration'], 'absent' === $p['delivery'] ? 'absent' : 'unknown', $p['observed_at'] );
	}

	/** Never let a mutation or ping closure bypass runner-owned readback by returning a succeeded or absence-confirming result. */
	private function ensure_non_success_result( RepositoryWebhookOperationResult $result, string $fallback_code, ?string $hook_id = null ): RepositoryWebhookOperationResult {
		if ( $result->succeeded() || $result->confirms_absence() ) {
			return RepositoryWebhookOperationResult::ambiguous( $fallback_code, self::DEFAULT_AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
		}

		return $result;
	}

	private function valid_hook_id( ?string $hook_id ): ?string {
		return null !== $hook_id && '' !== $hook_id && strlen( $hook_id ) <= 191 && 1 === preg_match( '/\A[A-Za-z0-9._:-]+\z/D', $hook_id ) ? $hook_id : null;
	}

	private function assert_operation_allowed(): void {
		if ( null === $this->operation_allowed ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new OperationRefused( 'The provider webhook operation is unavailable.' );
		}
	}

	/**
	 * Invoke one provider closure with fresh before/after operation guards and closed ProviderRequestFailed mapping.
	 *
	 * @template TResult
	 * @param callable(): TResult $call
	 * @return TResult|RepositoryWebhookOperationResult
	 */
	private function run_guarded( callable $call, bool $pre_mutation, ?string $hook_id = null ): mixed {
		$this->assert_operation_allowed();
		try {
			$result = $call();
		} catch ( OperationRefused $refused ) {
			throw $refused;
		} catch ( ProviderRequestFailed $failure ) {
			return $pre_mutation
				? $this->pre_mutation_failure_result( $failure->failure )
				: $this->mutation_failure_result( $failure->failure, $hook_id );
		}
		$this->assert_operation_allowed();

		return $result;
	}

	private function pre_mutation_failure_result( ProviderFailure $failure ): RepositoryWebhookOperationResult {
		return RepositoryWebhookOperationResult::failed(
			$failure->reason,
			self::remediation_for_failure( $failure, true ),
			observed_at: $this->now()
		);
	}

	private function mutation_failure_result( ProviderFailure $failure, ?string $hook_id ): RepositoryWebhookOperationResult {
		if ( self::is_definite_pre_mutation_refusal( $failure ) ) {
			return RepositoryWebhookOperationResult::failed(
				$failure->reason,
				self::remediation_for_failure( $failure, true ),
				$hook_id,
				observed_at: $this->now()
			);
		}

		return RepositoryWebhookOperationResult::ambiguous(
			$failure->reason,
			self::remediation_for_failure( $failure, false ),
			$hook_id,
			observed_at: $this->now()
		);
	}

	private static function is_definite_pre_mutation_refusal( ProviderFailure $failure ): bool {
		if ( null !== $failure->http_status && ( $failure->http_status >= 500 || 408 === $failure->http_status ) ) {
			return false;
		}

		return in_array(
			$failure->reason,
			array(
				'credential_missing',
				'credential_store_unavailable',
				'credential_format_invalid',
				'credential_rejected',
				'credential_expired',
				'permission_denied',
				'repository_not_found_or_no_access',
				'repository_not_found',
				'ref_not_found',
				'owner_not_found',
				'repository_identity_changed',
				'repository_no_default_branch',
				'dns_failed',
				'blocked_by_site',
				'plan_feature_unavailable',
				'http_4xx_other',
			),
			true
		);
	}

	private static function remediation_for_failure( ProviderFailure $failure, bool $pre_mutation = false ): string {
		$no_change_transport = $pre_mutation || in_array( $failure->reason, array( 'dns_failed', 'blocked_by_site' ), true );

		return match ( $failure->reason ) {
			'credential_missing' => 'Select a saved credential and try again.',
			'credential_store_unavailable' => 'Saved credentials are temporarily unavailable. Try again later.',
			'credential_format_invalid', 'credential_rejected', 'credential_expired' => 'The selected credential was rejected by the provider. Update or replace it and try again.',
			'permission_denied' => 'The selected credential lacks webhook permission for this repository.',
			'plan_feature_unavailable' => 'This provider plan does not include the requested webhook feature.',
			'rate_limited', 'rate_limited_secondary' => 'The provider is rate limiting requests. Try again later.',
			'repository_not_found_or_no_access', 'repository_not_found', 'owner_not_found', 'ref_not_found' => 'The repository could not be found with the selected credential.',
			'repository_identity_changed' => 'This credential is for a different repository. Nothing was changed.',
			'http_timeout', 'dns_failed', 'tls_failed', 'blocked_by_site', 'redirect_blocked', 'transport_other' => $no_change_transport
				? 'The provider could not be reached safely. No webhook changes were made; check connectivity and try again.'
				: 'The provider could not be reached safely. Inspect the provider state before retrying.',
			'http_4xx_other' => 'The provider refused the webhook request. Review the repository settings and try again.',
			'http_5xx', 'response_invalid', 'response_too_large' => $pre_mutation
				? 'The provider returned an unexpected response. No webhook changes were made; try again.'
				: 'The provider returned an unexpected response. Inspect the provider state before retrying.',
			default => self::DEFAULT_AMBIGUOUS_REMEDIATION,
		};
	}

	private function now(): string {
		return ( $this->clock )();
	}
}
