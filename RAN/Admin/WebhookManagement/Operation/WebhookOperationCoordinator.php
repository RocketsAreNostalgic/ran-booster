<?php
/**
 * Coordinator for authorized stateless repository webhook lifecycle operations.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Admin\WebhookManagement\Operation;

use Closure;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\AtomicStorage;
use Throwable;

/**
 * Owns one authorized stateless webhook operation against RepositoryWebhookLifecycle v4.
 *
 * @phpstan-import-type WebhookStateRecord from WebhookStateStore
 * @phpstan-type ReplacedWebhookSecret array{
 *   id: string,
 *   label: string,
 *   scope: 'repository',
 *   target: string,
 *   authority_id: string,
 *   origin: 'assisted',
 *   secret: string,
 *   revision: int
 * }
 * @phpstan-type WebhookOperationOutcome array{
 *   operation: 'upsert'|'validate'|'remove',
 *   code: string,
 *   state: string,
 *   ping_code: ?string,
 *   ping_state: ?string,
 *   remediation: ?string,
 *   ping_remediation: ?string,
 *   successful: bool,
 *   inline_safe: bool,
 *   listen_since: ?string
 * }
 */
final class WebhookOperationCoordinator {
	private const LEASE_TTL_SECONDS = 120;

	/**
	 * Reviewed public diagnostic `source_code` values safe to record from webhook provider throws.
	 *
	 * @var array<string, true>
	 */
	private const ALLOWED_SOURCE_CODES = array(
		'github.sso_required'               => true,
		'release_updater.rate_limited'      => true,
		'wp_http.http_404'                  => true,
		'wp_http.http_failure'              => true,
		'wp_http.http_no_file'              => true,
		'wp_http.http_no_url'               => true,
		'wp_http.http_request_failed'       => true,
		'wp_http.http_request_not_executed' => true,
	);

	/** @var Closure(string): bool */
	private Closure $acquire_lock;

	/** @var Closure(string): bool */
	private Closure $release_lock;

	/** @var Closure(): string */
	private Closure $clock;

	/** @var array<string, true> */
	private array $held_locks = array();

	/** @var array<string, string> */
	private array $lease_tokens = array();

	/**
	 * Configure the coordinator with Core webhook collaborators and optional locking, clock, and storage-provisioning dependencies.
	 *
	 * @param callable(string): bool|null $acquire_lock
	 * @param callable(string): bool|null $release_lock
	 * @param callable(): string|null     $clock
	 */
	public function __construct(
		private readonly WebhookReadiness $readiness,
		private readonly WebhookStateStore $state,
		private readonly SecretsFile $secrets,
		private readonly ProviderRegistry $providers,
		private readonly ?\RAN\Activity\ActivityStore $activity = null,
		?callable $acquire_lock = null,
		?callable $release_lock = null,
		?callable $clock = null,
		private readonly ?SecretsStorageProvisioner $secrets_storage = null
	) {
		$this->clock        = null === $clock
			? static fn (): string => WebhookStateStore::now_utc()
			: Closure::fromCallable( $clock );
		$this->acquire_lock = null === $acquire_lock
			? function ( string $name ): bool {
				$lease = AtomicStorage::acquire_option_lease( $name, self::LEASE_TTL_SECONDS, $this->now_timestamp() );
				if ( null === $lease ) {
					return false;
				}
				$this->lease_tokens[ $name ] = $lease;

				return true;
			}
			: Closure::fromCallable( $acquire_lock );
		$this->release_lock = null === $release_lock
			? function ( string $name ): bool {
				$lease = $this->lease_tokens[ $name ] ?? null;
				unset( $this->lease_tokens[ $name ] );

				return is_string( $lease ) && AtomicStorage::release_option_lease( $name, $lease );
			}
			: Closure::fromCallable( $release_lock );
	}

	/**
	 * Validate target readiness, storage prerequisites, and credential availability before executing one locked webhook operation.
	 *
	 * @param 'upsert'|'validate'|'remove' $operation
	 * @return WebhookOperationOutcome
	 */
	public function execute(
		string $operation,
		string $provider_code,
		string $repository_id,
		?string $credential_id,
		?string $selected_profile_id
	): array {
		try {
			$target        = $this->readiness->target( $provider_code, $repository_id, 'remove' === $operation );
			$storage_state = null !== $target ? $this->readiness->storage_state( $provider_code ) : null;
		} catch ( Throwable $failure ) {
			$this->log_operation_exception( 'webhook readiness lookup failed', $operation, $provider_code, 'readiness', $failure );
			$target        = null;
			$storage_state = null;
		}
		if ( null === $target
			|| ! hash_equals( $provider_code, $target['provider_code'] )
			|| ! hash_equals( $repository_id, $target['repository_id'] ) ) {
			return $this->outcome( $operation, 'invalid_request', inline_safe: true );
		}

		// Validate and remove must never dispatch remotely while local encrypted storage is unconfigured.
		if ( 'upsert' !== $operation && WebhookReadiness::STORAGE_READY !== $storage_state ) {
			return $this->outcome( $operation, 'invalid_request', inline_safe: true );
		}

		if ( null === $credential_id || ! $this->readiness->credential_profile_available( $provider_code, $credential_id ) ) {
			return $this->outcome( $operation, 'invalid_token', inline_safe: true );
		}

		try {
			$provider = $this->lifecycle_provider( $provider_code );
		} catch ( Throwable $failure ) {
			$this->log_operation_exception( 'webhook lifecycle provider unavailable', $operation, $provider_code, 'lifecycle_provider', $failure );
			return $this->outcome( $operation, 'operation_unauthorized', inline_safe: true );
		}

		return $this->with_target_lock(
			$operation,
			$provider_code,
			$repository_id,
			fn (): array => match ( $operation ) {
				'upsert'   => $this->execute_upsert( $provider, $target, $credential_id, $selected_profile_id ),
				'validate' => $this->execute_validate( $provider, $target, $credential_id ),
				'remove'   => $this->execute_remove( $provider, $target, $credential_id ),
			}
		);
	}

	/**
	 * @param array{provider_code:string,repository_id:string,repository:string,endpoint:string} $target
	 * @return WebhookOperationOutcome
	 */
	private function execute_upsert(
		RepositoryWebhookLifecycle $provider,
		array $target,
		string $credential_id,
		?string $selected_profile_id
	): array {
		$provider_code = $target['provider_code'];
		$repository_id = $target['repository_id'];
		$repository    = $target['repository'];
		$endpoint      = $target['endpoint'];

		if ( null === $selected_profile_id || '' === $selected_profile_id ) {
			return $this->outcome( 'upsert', 'invalid_request', inline_safe: true );
		}

		$created_new = WebhookManagementController::CREATE_REPOSITORY_SECRET === $selected_profile_id;
		$selection   = null;
		if ( ! $created_new ) {
			$selection = $this->readiness->resolve_webhook_secret( $provider_code, $repository_id, $repository, $selected_profile_id );
			if ( null === $selection ) {
				return $this->outcome( 'upsert', 'invalid_request', inline_safe: true );
			}
		}

		$previous_state   = $this->state->find( $provider_code, $repository_id );
		$replaced_secret  = null;
		$created_id       = null;
		$created_revision = null;
		$provider_started = false;
		$activity_id      = $this->begin_activity( 'upsert', $target );
		$remote           = null;

		try {
			if ( $created_new ) {
				$replaced_secret  = $this->find_replaceable_repository_webhook_secret( $provider_code, $repository_id );
				$created_id       = $this->save_generated_webhook_secret( $provider, $provider_code, $repository_id, $repository, $replaced_secret );
				$created_revision = null === $replaced_secret ? 1 : $replaced_secret['revision'] + 1;
				$selection        = $this->readiness->resolve_webhook_secret( $provider_code, $repository_id, $repository, $created_id );
				if ( null !== $selection ) {
					$created_revision = $selection['revision'];
				}
			}
			if ( null === $selection ) {
				$rollback = $this->rollback_prepared_secret_or_outcome( $activity_id, $provider_code, $repository_id, $created_new, $created_id, $created_revision, $replaced_secret, $previous_state );
				if ( null !== $rollback ) {
					return $rollback;
				}
				$this->complete_activity( $activity_id, 'upsert', 'secret_preparation_failed', false, null, 'failed' );

				return $this->outcome( 'upsert', 'secret_preparation_failed', inline_safe: true );
			}

			$provider_started = true;
			$remote           = $provider->upsert( $repository_id, $repository, $endpoint, $credential_id, $selection['secret'] );
		} catch ( Throwable $failure ) {
			if ( $provider_started ) {
				if ( null !== $replaced_secret && null !== $created_id && null !== $created_revision ) {
					$this->state->record_upsert( $provider_code, $repository_id, $created_id, $created_revision );
				}
				$this->log_provider_throw( 'upsert', $provider_code, 'provider_upsert', $failure );
				$this->complete_activity( $activity_id, 'upsert', 'setup_outcome_unknown', false, null );

				return $this->outcome( 'upsert', 'setup_outcome_unknown', state: 'ambiguous', inline_safe: false );
			}
			$this->log_operation_exception( 'webhook secret preparation failed', 'upsert', $provider_code, 'prepare_secret', $failure );
			$rollback = $this->rollback_prepared_secret_or_outcome( $activity_id, $provider_code, $repository_id, $created_new, $created_id, $created_revision, $replaced_secret, $previous_state );
			if ( null !== $rollback ) {
				return $rollback;
			}
			$local_code = $this->classify_secret_preparation_failure( $failure );
			$this->complete_activity( $activity_id, 'upsert', $local_code, false, null, 'failed' );

			return $this->outcome( 'upsert', $local_code, inline_safe: true );
		}

		$projection  = $remote->to_array();
		$state       = $projection['state'];
		$code        = $this->safe_code( $projection['code'], 'operation_failed' );
		$remediation = '' === $projection['remediation'] ? null : $projection['remediation'];

		if ( 'failed' === $state ) {
			$rollback = $this->rollback_prepared_secret_or_outcome( $activity_id, $provider_code, $repository_id, $created_new, $created_id, $created_revision, $replaced_secret, $previous_state, $remote, $remediation );
			if ( null !== $rollback ) {
				return $rollback;
			}
			$this->complete_activity( $activity_id, 'upsert', $code, false, $remote );

			return $this->outcome( 'upsert', $code, state: 'failed', remediation: $remediation, inline_safe: true );
		}

		if ( ! $remote->succeeded() ) {
			if ( null !== $replaced_secret && null !== $created_id && null !== $created_revision ) {
				$this->state->record_upsert( $provider_code, $repository_id, $created_id, $created_revision );
			}
			$this->complete_activity( $activity_id, 'upsert', $code, false, $remote );

			return $this->outcome( 'upsert', $code, state: $state, remediation: $remediation, inline_safe: false );
		}

		$prov_id  = null;
		$prov_rev = null;
		if ( $created_new && null !== $created_id && null !== $created_revision ) {
			$prov_id  = $created_id;
			$prov_rev = $created_revision;
		} elseif ( null !== $previous_state
			&& null !== $previous_state['created_secret_id']
			&& null !== $previous_state['created_secret_revision']
			&& hash_equals( $previous_state['created_secret_id'], $selection['id'] ) ) {
			$prov_id  = $previous_state['created_secret_id'];
			$prov_rev = $previous_state['created_secret_revision'];
		}

		$write = $this->state->record_upsert( $provider_code, $repository_id, $prov_id, $prov_rev );
		if ( WebhookStateStore::WRITE_FAILED === $write ) {
			$this->complete_activity( $activity_id, 'upsert', 'record_update_failed', false, $remote );

			return $this->outcome( 'upsert', 'record_update_failed', state: 'partial', remediation: $remediation, inline_safe: false );
		}

		// Release any earlier unchanged Booster-created secret whenever a succeeded Set up switches to a different secret.
		if ( ! PackageMutationGuard::file_mods_disabled()
			&& null !== $previous_state
			&& null !== $previous_state['created_secret_id']
			&& null !== $previous_state['created_secret_revision']
			&& ! hash_equals( $previous_state['created_secret_id'], $selection['id'] ) ) {
			$this->delete_created_secret_if_unchanged( $provider_code, $previous_state['created_secret_id'], $previous_state['created_secret_revision'] );
		}

		$success_code = 'repaired_pending_delivery' === $code ? 'repaired_pending_delivery' : 'configured_pending_delivery';
		$this->complete_activity( $activity_id, 'upsert', $success_code, true, $remote );

		// upsert() never self-pings; Core explicitly calls ping() after every succeeded upsert.
		$ping_since = ( $this->clock )();
		$ping       = $this->run_ping( $provider, $target, $credential_id );

		return $this->outcome(
			'upsert',
			$success_code,
			state: 'succeeded',
			ping_code: $ping['code'],
			ping_state: $ping['state'],
			remediation: $remediation,
			ping_remediation: $ping['remediation'],
			successful: true,
			inline_safe: false,
			listen_since: 'succeeded' === $ping['state'] && 'ping_requested' === $ping['code'] ? $ping_since : null
		);
	}

	/**
	 * @param array{provider_code:string,repository_id:string,repository:string,endpoint:string} $target
	 * @return WebhookOperationOutcome
	 */
	private function execute_validate(
		RepositoryWebhookLifecycle $provider,
		array $target,
		string $credential_id
	): array {
		$activity_id = $this->begin_activity( 'check', $target );
		try {
			$check = $provider->check( $target['repository_id'], $target['repository'], $target['endpoint'], $credential_id );
		} catch ( Throwable $failure ) {
			$classified = $this->classify_provider_throw( 'validate', $target['provider_code'], 'provider_check', $failure, 'operation_failed' );
			$this->complete_activity( $activity_id, 'check', $classified['code'], false, null );

			return $this->outcome( 'validate', $classified['code'], ping_code: 'skipped', remediation: $classified['remediation'], inline_safe: true );
		}

		$projection       = $check->to_array();
		$state            = $projection['state'];
		$code             = $this->safe_code( $projection['code'], 'operation_failed' );
		$remediation      = '' === $projection['remediation'] ? null : $projection['remediation'];
		$configuration    = $projection['configuration'];
		$claims_confirmed = $check->succeeded() && ! $check->confirms_absence() && 'configuration_confirmed' === $code;
		$all_matched      = array( 'matched' ) === array_values( array_unique( $configuration ) );
		if ( $claims_confirmed && ! $all_matched ) {
			$code = in_array( 'mismatched', $configuration, true ) ? 'configuration_drift' : 'configuration_readback_invalid';
		}
		$confirmed = $claims_confirmed && $all_matched;

		$this->complete_activity( $activity_id, 'check', $code, $check->succeeded() && 'configuration_readback_invalid' !== $code, $check );

		if ( ! $confirmed ) {
			// Hook absence or drift redirects so the panel renders the settled result.
			$inline_safe = ! $check->succeeded() && 'failed' === $state;

			return $this->outcome(
				'validate',
				$check->confirms_absence() ? 'hook_absent' : $code,
				state: $state,
				ping_code: 'skipped',
				remediation: $remediation,
				successful: false,
				inline_safe: $inline_safe
			);
		}

		$previous_verified = $this->state->find( $target['provider_code'], $target['repository_id'] )['last_verified_at'] ?? null;
		$listen_since      = $this->next_listen_since( $previous_verified );
		$ping              = $this->run_ping( $provider, $target, $credential_id );
		$ping_requested    = 'succeeded' === $ping['state'] && 'ping_requested' === $ping['code'];
		$ping_unsupported  = 'failed' === $ping['state'] && 'ping_unsupported' === $ping['code'];

		return $this->outcome(
			'validate',
			'configuration_confirmed',
			state: 'succeeded',
			ping_code: $ping['code'],
			ping_state: $ping['state'],
			remediation: $remediation,
			ping_remediation: $ping['remediation'],
			successful: $ping_requested || $ping_unsupported,
			inline_safe: ! $ping_requested && ! $ping_unsupported && 'failed' === $ping['state'],
			listen_since: $ping_requested ? $listen_since : null
		);
	}

	/**
	 * @param array{provider_code:string,repository_id:string,repository:string,endpoint:string} $target
	 * @return WebhookOperationOutcome
	 */
	private function execute_remove(
		RepositoryWebhookLifecycle $provider,
		array $target,
		string $credential_id
	): array {
		$provider_code = $target['provider_code'];
		$repository_id = $target['repository_id'];
		$activity_id   = $this->begin_activity( 'remove', $target );

		try {
			$remote = $provider->delete( $repository_id, $target['repository'], $target['endpoint'], $credential_id );
		} catch ( Throwable $failure ) {
			$this->log_provider_throw( 'remove', $provider_code, 'provider_delete', $failure );
			$this->complete_activity( $activity_id, 'remove', 'remove_outcome_unknown', false, null );

			return $this->outcome( 'remove', 'remove_outcome_unknown', state: 'ambiguous', inline_safe: false );
		}

		$projection  = $remote->to_array();
		$state       = $projection['state'];
		$code        = $this->safe_code( $projection['code'], 'operation_failed' );
		$remediation = '' === $projection['remediation'] ? null : $projection['remediation'];

		if ( ! $remote->confirms_absence() ) {
			$this->complete_activity( $activity_id, 'remove', $code, false, $remote );

			return $this->outcome( 'remove', $code, state: $state, remediation: $remediation, inline_safe: 'failed' === $state );
		}

		$record = $this->state->find( $provider_code, $repository_id );
		if ( null !== $record && null !== $record['created_secret_id'] && null !== $record['created_secret_revision'] ) {
			$released = $this->delete_created_secret_if_unchanged(
				$provider_code,
				$record['created_secret_id'],
				$record['created_secret_revision']
			);
			if ( ! $released ) {
				// Retain Booster-created secret provenance (clearing stale last_verified_at)
				// so a retry Remove can delete the unchanged secret once storage recovers.
				$this->state->record_upsert(
					$provider_code,
					$repository_id,
					$record['created_secret_id'],
					$record['created_secret_revision']
				);
				$this->complete_activity( $activity_id, 'remove', 'local_profile_release_failed', false, $remote );

				return $this->outcome( 'remove', 'local_profile_release_failed', state: 'partial', remediation: $remediation, inline_safe: false );
			}
		}

		$deleted_state = $this->state->delete( $provider_code, $repository_id );
		if ( WebhookStateStore::WRITE_FAILED === $deleted_state ) {
			$this->complete_activity( $activity_id, 'remove', 'record_update_failed', false, $remote );

			return $this->outcome( 'remove', 'record_update_failed', state: 'partial', remediation: $remediation, inline_safe: false );
		}

		$this->complete_activity( $activity_id, 'remove', 'removed', true, $remote );

		return $this->outcome( 'remove', 'removed', state: 'succeeded', remediation: $remediation, successful: true, inline_safe: false );
	}

	/**
	 * @param array{provider_code:string,repository_id:string,repository:string,endpoint:string} $target
	 * @return array{code:string,state:string,remediation:?string}
	 */
	private function run_ping( RepositoryWebhookLifecycle $provider, array $target, string $credential_id ): array {
		$activity_id = $this->begin_activity( 'ping', $target );
		try {
			$result = $provider->ping( $target['repository_id'], $target['repository'], $target['endpoint'], $credential_id );
		} catch ( Throwable $failure ) {
			$classified = $this->classify_provider_throw( 'ping', $target['provider_code'], 'provider_ping', $failure, 'operation_failed' );
			$this->complete_activity( $activity_id, 'ping', $classified['code'], false, null );

			return array(
				'code'        => $classified['code'],
				'state'       => 'failed',
				'remediation' => $classified['remediation'],
			);
		}

		$projection  = $result->to_array();
		$state       = $projection['state'];
		$code        = $result->confirms_absence() ? 'hook_absent' : $this->safe_code( $projection['code'], 'operation_failed' );
		$remediation = '' === $projection['remediation'] ? null : $projection['remediation'];
		// A ping response never proves an authenticated delivery reached Core, and confirmed absence means no ping was sent.
		$ping_ok = $result->succeeded() && ! $result->confirms_absence() && 'ping_requested' === $code;
		$this->complete_activity(
			$activity_id,
			'ping',
			$code,
			$ping_ok,
			$result,
			status_override: 'failed' === $state && 'ping_unsupported' === $code ? 'skipped' : null
		);

		return array(
			'code'        => $code,
			'state'       => $state,
			'remediation' => $remediation,
		);
	}

	/**
	 * Locate an existing file-backed Booster-created repository signing secret for in-place replacement.
	 *
	 * Rejects a pre-existing manual repository-scoped secret before contacting the provider so manual
	 * secrets are never silently overwritten.
	 *
	 * @return ReplacedWebhookSecret|null
	 * @throws InvalidWebhookInput When a manual repository-scoped secret already exists for this repository.
	 */
	private function find_replaceable_repository_webhook_secret( string $provider_code, string $repository_id ): ?array {
		$existing_id     = null;
		$existing_origin = null;
		foreach ( $this->secrets->webhook_profiles( $provider_code ) as $profile_id => $profile ) {
			if ( ! is_string( $profile_id )
				|| 'file' !== ( $profile['source'] ?? null )
				|| ! empty( $profile['immutable'] )
				|| 'repository' !== ( $profile['scope'] ?? null )
				|| ! is_string( $profile['authority_id'] ?? null )
				|| ! hash_equals( $repository_id, $profile['authority_id'] ) ) {
				continue;
			}
			$existing_id     = $profile_id;
			$existing_origin = is_string( $profile['origin'] ?? null ) ? $profile['origin'] : 'manual';
			break;
		}
		if ( null === $existing_id ) {
			return null;
		}
		if ( 'assisted' !== $existing_origin ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy.
			throw new InvalidWebhookInput( InvalidWebhookInput::DUPLICATE_TARGET );
		}

		$material = $this->secrets->webhook_materials( $provider_code )[ $existing_id ] ?? null;
		if ( ! is_array( $material )
			|| 'file' !== ( $material['source'] ?? null )
			|| ! empty( $material['immutable'] )
			|| 'repository' !== ( $material['scope'] ?? null )
			|| 'assisted' !== ( $material['origin'] ?? null )
			|| ! is_string( $material['label'] ?? null )
			|| ! is_string( $material['target'] ?? null )
			|| ! is_string( $material['authority_id'] ?? null )
			|| ! hash_equals( $repository_id, $material['authority_id'] )
			|| ! is_string( $material['secret'] ?? null )
			|| '' === $material['secret'] ) {
			throw new \RuntimeException( 'The existing Booster-created webhook secret could not be read for replacement.' );
		}

		$revision = (int) ( $material['revision'] ?? 0 );
		if ( $revision < 1 ) {
			throw new \RuntimeException( 'The existing Booster-created webhook secret revision is invalid.' );
		}

		return array(
			'id'           => $existing_id,
			'label'        => $material['label'],
			'scope'        => 'repository',
			'target'       => $material['target'],
			'authority_id' => $material['authority_id'],
			'origin'       => 'assisted',
			'secret'       => $material['secret'],
			'revision'     => $revision,
		);
	}

	/**
	 * Save a freshly generated assisted webhook signing secret (creating a new profile or replacing an
	 * existing Booster-created repository secret in place), auto-provisioning default encrypted storage
	 * once when unconfigured storage can be provisioned automatically.
	 *
	 * @param ReplacedWebhookSecret|null $existing
	 */
	private function save_generated_webhook_secret(
		RepositoryWebhookLifecycle $provider,
		string $provider_code,
		string $repository_id,
		string $repository,
		#[\SensitiveParameter] ?array $existing = null
	): string {
		$secret = $this->generate_webhook_secret( $provider );
		if ( null !== $existing && hash_equals( $existing['secret'], $secret ) ) {
			$secret = $this->generate_webhook_secret( $provider );
		}
		$save_webhook = fn (): string => $this->secrets->save_webhook(
			$provider_code,
			$existing['id'] ?? null,
			array(
				'label'        => sprintf(
					/* translators: %s: Repository full name (for example, owner/repo). */
					__( 'Repository webhook for %s', 'ran-booster' ),
					$repository
				),
				'scope'        => 'repository',
				'target'       => $existing['target'] ?? $repository,
				'authority_id' => $existing['authority_id'] ?? $repository_id,
				'origin'       => 'assisted',
			),
			$secret
		);

		return SecretsStorageProvisioner::save_with_auto_provision(
			$this->secrets,
			$save_webhook,
			$this->secrets_storage,
			'webhook_upsert',
			array( 'provider' => $provider_code ),
			static function (): void {
				if ( PackageMutationGuard::file_mods_disabled() ) {
					throw new SecretsStorageUnavailable( 'File modifications are disabled for this site.' );
				}
			}
		)['id'];
	}

	/**
	 * Roll back any secret written before a definite upsert failure and return the partial failure outcome if rollback fails.
	 *
	 * @param ReplacedWebhookSecret|null $replaced_secret
	 * @param WebhookStateRecord|null    $previous_state
	 * @return WebhookOperationOutcome|null
	 */
	private function rollback_prepared_secret_or_outcome(
		?int $activity_id,
		string $provider_code,
		string $repository_id,
		bool $created_new,
		?string $created_id,
		?int $created_revision,
		#[\SensitiveParameter] ?array $replaced_secret,
		?array $previous_state,
		?RepositoryWebhookOperationResult $remote = null,
		?string $remediation = null
	): ?array {
		if ( ! $created_new || null === $created_id || null === $created_revision ) {
			return null;
		}
		if ( $this->rollback_prepared_secret( $provider_code, $repository_id, $created_id, $created_revision, $replaced_secret, $previous_state ) ) {
			return null;
		}
		if ( null !== $replaced_secret ) {
			$actual_revision = $created_revision;
			try {
				$current = $this->secrets->webhook_profiles( $provider_code )[ $created_id ] ?? null;
				if ( is_array( $current ) && (int) ( $current['revision'] ?? 0 ) >= 1 ) {
					$actual_revision = (int) $current['revision'];
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fall back to $created_revision if the store cannot be read after rollback failure.
			}
			$this->state->record_upsert( $provider_code, $repository_id, $created_id, $actual_revision );
		}
		$rollback_code = null !== $replaced_secret ? 'secret_rollback_failed' : 'profile_cleanup_failed';
		$this->complete_activity( $activity_id, 'upsert', $rollback_code, false, $remote, null === $remote ? 'partial' : null );

		return $this->outcome( 'upsert', $rollback_code, state: 'partial', remediation: $remediation, inline_safe: false );
	}

	/**
	 * Roll back a newly created or in-place replaced Booster-created repository secret after a
	 * pre-remote preparation error or definite remote upsert failure.
	 *
	 * @param ReplacedWebhookSecret|null $replaced_secret
	 * @param WebhookStateRecord|null    $previous_state
	 */
	private function rollback_prepared_secret(
		string $provider_code,
		string $repository_id,
		string $profile_id,
		int $created_revision,
		#[\SensitiveParameter] ?array $replaced_secret,
		?array $previous_state
	): bool {
		if ( null === $replaced_secret ) {
			return $this->delete_created_secret_if_unchanged( $provider_code, $profile_id, $created_revision );
		}

		try {
			$current = $this->secrets->webhook_profiles( $provider_code )[ $replaced_secret['id'] ] ?? null;
			if ( ! is_array( $current ) || (int) ( $current['revision'] ?? 0 ) !== $created_revision ) {
				// Already deleted or modified concurrently during the remote call: leave it alone.
				return true;
			}
			$this->secrets->save_webhook(
				$provider_code,
				$replaced_secret['id'],
				array(
					'label'        => $replaced_secret['label'],
					'scope'        => $replaced_secret['scope'],
					'target'       => $replaced_secret['target'],
					'authority_id' => $replaced_secret['authority_id'],
					'origin'       => $replaced_secret['origin'],
				),
				$replaced_secret['secret']
			);
			$restored          = $this->secrets->webhook_profiles( $provider_code )[ $replaced_secret['id'] ] ?? null;
			$restored_revision = is_array( $restored ) ? (int) ( $restored['revision'] ?? 0 ) : 0;
			if ( $restored_revision < 1 ) {
				return false;
			}
			if ( null !== $previous_state
				&& null !== $previous_state['created_secret_id']
				&& null !== $previous_state['created_secret_revision']
				&& $previous_state['created_secret_revision'] === $replaced_secret['revision']
				&& hash_equals( $previous_state['created_secret_id'], $replaced_secret['id'] ) ) {
				$write = $this->state->record_upsert( $provider_code, $repository_id, $replaced_secret['id'], $restored_revision );
				if ( WebhookStateStore::WRITE_FAILED === $write ) {
					return false;
				}
				if ( null !== $previous_state['last_verified_at'] ) {
					$verified_write = $this->state->record_verified(
						$provider_code,
						$repository_id,
						$previous_state['last_verified_at'],
						$previous_state['last_verified_secret_id']
					);
					if ( WebhookStateStore::WRITE_FAILED === $verified_write ) {
						return false;
					}
				}
			}

			return true;
		} catch ( Throwable $failure ) {
			$this->log_operation_exception( 'webhook replaced secret rollback failed', 'secret_rollback', $provider_code, 'secret_rollback', $failure );
			return false;
		}
	}

	private function classify_secret_preparation_failure( Throwable $failure ): string {
		if ( $failure instanceof InvalidWebhookInput ) {
			return match ( $failure->reason ) {
				InvalidWebhookInput::DUPLICATE_TARGET => 'webhook_secret_exists',
				InvalidWebhookInput::CAPACITY         => 'webhook_secret_limit_reached',
				default                               => 'secret_preparation_failed',
			};
		}

		return 'secret_preparation_failed';
	}

	private function generate_webhook_secret( RepositoryWebhookLifecycle $provider ): string {
		$bytes = random_bytes( 32 );
		if ( $provider instanceof WebhookNormalizer ) {
			$policy = $provider->get_webhook_policy();
			if ( $policy instanceof WebhookVerificationSchemePolicy
				&& WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $policy->get_verification_scheme()
			) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Standard Webhooks v1 defines whsec_ secrets using canonical standard base64; this is not obfuscation.
				return 'whsec_' . base64_encode( $bytes );
			}
		}

		return bin2hex( $bytes );
	}

	/**
	 * Delete a Booster-created repository secret if it still exists at its exact
	 * recorded revision. Returns true if deleted or already absent/user-modified;
	 * returns false only if deletion failed while the secret remained unchanged.
	 */
	private function delete_created_secret_if_unchanged( string $provider_code, string $profile_id, int $expected_revision ): bool {
		try {
			if ( $this->secrets->delete_webhook_if_revision( $provider_code, $profile_id, $expected_revision ) ) {
				return true;
			}
			$remaining = $this->secrets->webhook_profiles( $provider_code )[ $profile_id ] ?? null;

			// Already deleted or edited/rotated by the operator: leave it alone.
			return ! is_array( $remaining ) || (int) ( $remaining['revision'] ?? 0 ) !== $expected_revision;
		} catch ( Throwable $failure ) {
			$this->log_operation_exception( 'webhook created secret cleanup failed', 'secret_cleanup', $provider_code, 'secret_cleanup', $failure );
			return false;
		}
	}

	/**
	 * Compute the strict minimum UTC timestamp for a freshly requested Validate
	 * ping so an earlier verification never causes a false positive while fresh
	 * deliveries arriving later in the same second still confirm immediately.
	 */
	private function next_listen_since( ?string $previous_verified ): string {
		$now = ( $this->clock )();
		if ( null === $previous_verified || WebhookStateStore::compare_timestamps( $previous_verified, $now ) < 0 ) {
			return $now;
		}

		$format = 20 === strlen( $previous_verified ) ? '!Y-m-d\TH:i:s\Z' : '!Y-m-d\TH:i:s.u\Z';
		$moment = \DateTimeImmutable::createFromFormat( $format, $previous_verified, new \DateTimeZone( 'UTC' ) );

		return false === $moment ? $now : $moment->modify( '+1 microsecond' )->format( 'Y-m-d\TH:i:s.u\Z' );
	}

	/** @return RepositoryWebhookLifecycle&WebhookNormalizer */
	private function lifecycle_provider( string $provider_code ): RepositoryWebhookLifecycle {
		$lifecycle  = $this->providers->require_capability( $provider_code, RepositoryWebhookLifecycle::class );
		$normalizer = $this->providers->require_capability( $provider_code, WebhookNormalizer::class );
		if ( $lifecycle !== $normalizer ) {
			throw new \RuntimeException( 'The provider webhook lifecycle capability is incomplete.' );
		}

		return $lifecycle;
	}

	/**
	 * @param 'upsert'|'validate'|'remove'         $operation
	 * @param callable(): WebhookOperationOutcome $callback
	 * @return WebhookOperationOutcome
	 */
	private function with_target_lock( string $operation, string $provider_code, string $repository_id, callable $callback ): array {
		$name = AtomicStorage::WEBHOOK_LOCK_PREFIX . substr( hash( 'sha256', $provider_code . "\0" . $repository_id ), 0, 32 );
		try {
			if ( isset( $this->held_locks[ $name ] ) || ! ( $this->acquire_lock )( $name ) ) {
				return $this->outcome( $operation, 'operation_busy', inline_safe: true );
			}
			$this->held_locks[ $name ] = true;
		} catch ( Throwable $failure ) {
			$this->log_operation_exception( 'webhook lock acquisition failed', $operation, $provider_code, 'lock_acquire', $failure );
			return $this->outcome( $operation, 'operation_busy', inline_safe: true );
		}

		$released = false;
		try {
			try {
				$result = $callback();
			} catch ( Throwable $failure ) {
				$classified = $this->classify_provider_throw( $operation, $provider_code, 'execute', $failure, 'operation_failed' );
				$result     = $this->outcome( $operation, $classified['code'], remediation: $classified['remediation'], inline_safe: true );
			}
		} finally {
			try {
				$released = ( $this->release_lock )( $name );
			} catch ( Throwable $failure ) {
				$this->log_operation_exception( 'webhook lock release failed', $operation, $provider_code, 'lock_release', $failure );
				$released = false;
			}
			if ( $released ) {
				unset( $this->held_locks[ $name ] );
			}
		}

		if ( $released || ! $result['successful'] || 'removed' === $result['code'] ) {
			return $result;
		}

		return $this->outcome(
			$operation,
			'operation_lock_release_failed',
			state: 'partial',
			ping_code: $result['ping_code'],
			ping_state: $result['ping_state'],
			remediation: $result['remediation'],
			ping_remediation: $result['ping_remediation'],
			successful: false,
			inline_safe: false
		);
	}

	private function now_timestamp(): int {
		$now    = ( $this->clock )();
		$format = 20 === strlen( $now ) ? '!Y-m-d\TH:i:s\Z' : '!Y-m-d\TH:i:s.u\Z';
		$moment = \DateTimeImmutable::createFromFormat( $format, $now, new \DateTimeZone( 'UTC' ) );

		return false === $moment ? time() : $moment->getTimestamp();
	}

	/** @param array{provider_code:string,repository_id:string,repository:string,endpoint:string} $target */
	private function begin_activity( string $operation, array $target ): ?int {
		return $this->activity?->begin(
			$target['provider_code'],
			new \RAN\Activity\ActivityRequest( 'webhook.' . $operation ),
			array(
				'subject_type'     => 'repository',
				'subject_identity' => $target['provider_code'] . ':' . $target['repository_id'],
				'adoption_token'   => null,
				'context'          => hash( 'sha256', $target['repository'] . "\0" . $target['endpoint'] ),
				'purpose'          => null,
				'provenance'       => 'core',
				'actor'            => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			)
		);
	}

	private function complete_activity(
		?int $id,
		string $operation,
		string $code,
		bool $successful,
		?RepositoryWebhookOperationResult $remote,
		?string $local_state = null,
		?string $status_override = null
	): void {
		if ( null === $this->activity || null === $id ) {
			return;
		}
		$projection = $remote?->to_array();
		$state      = $projection['state'] ?? $local_state ?? 'ambiguous';
		$delivery   = $projection['delivery'] ?? 'unknown';
		$uncertain  = in_array( $code, array( 'record_conflict', 'record_update_failed', 'local_profile_release_failed', 'profile_cleanup_failed', 'secret_rollback_failed', 'operation_failed' ), true );
		$status     = $status_override ?? ( $successful ? 'succeeded' : 'failed' );
		if ( 'skipped' !== $status && ( in_array( $state, array( 'partial', 'ambiguous' ), true ) || ( 'succeeded' === $state && $uncertain ) ) ) {
			$status = 'failed';
		}
		if ( 'ping' === $operation && 'verified' === $delivery ) {
			$delivery = 'unverified';
		}
		$persistence = 'skipped' === $status
			? 'not_confirmed'
			: ( 'succeeded' === $state && $uncertain
				? 'partial'
				: ( in_array( $state, array( 'partial', 'ambiguous' ), true ) ? 'unconfirmed' : ( 'succeeded' === $status ? 'confirmed' : 'not_confirmed' ) ) );

		$this->activity->complete(
			$id,
			$status,
			match ( true ) {
				'skipped' === $status          => 'webhook.operation_skipped',
				'unconfirmed' === $persistence => 'webhook.remote_unconfirmed',
				'record_conflict' === $code    => 'webhook.local_persistence_conflict',
				'partial' === $persistence     => 'webhook.local_persistence_unconfirmed',
				default                        => 'webhook.operation_' . $status,
			},
			facts: array(
				'webhook_state'       => $state,
				'webhook_delivery'    => $delivery,
				'webhook_persistence' => $persistence,
				'webhook_local_code'  => $code,
			)
		);
	}

	/**
	 * @param 'upsert'|'validate'|'remove' $operation
	 * @return WebhookOperationOutcome
	 */
	private function outcome(
		string $operation,
		string $code,
		string $state = 'failed',
		?string $ping_code = null,
		?string $ping_state = null,
		?string $remediation = null,
		?string $ping_remediation = null,
		bool $successful = false,
		bool $inline_safe = false,
		?string $listen_since = null
	): array {
		return array(
			'operation'        => $operation,
			'code'             => $code,
			'state'            => $state,
			'ping_code'        => $ping_code,
			'ping_state'       => $ping_state,
			'remediation'      => $remediation,
			'ping_remediation' => $ping_remediation,
			'successful'       => $successful,
			'inline_safe'      => $inline_safe,
			'listen_since'     => $listen_since,
		);
	}

	private function log_operation_exception( string $message, string $operation, string $provider_code, string $step, Throwable $failure ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			array(
				'operation' => 'webhook_' . $operation,
				'provider'  => $provider_code,
				'step'      => $step,
			)
		);
	}

	/**
	 * Log an unexpected webhook provider throw secret-free, emitting `source_code` only from Core's reviewed allowlist.
	 */
	private function log_provider_throw( string $operation, string $provider_code, string $step, Throwable $failure ): void {
		$logged  = ProviderFailure::from_throwable( $failure );
		$context = array(
			'operation' => 'webhook_' . $operation,
			'provider'  => $provider_code,
			'step'      => $step,
		);
		if ( null !== $logged ) {
			$failure_context = array( 'reason' => $logged->reason );
			if ( null !== $logged->http_status ) {
				$failure_context['http_status'] = $logged->http_status;
			}
			if ( null !== $logged->retry_after ) {
				$failure_context['retry_after'] = $logged->retry_after;
			}
			if ( null !== $logged->source_code && isset( self::ALLOWED_SOURCE_CODES[ $logged->source_code ] ) ) {
				$failure_context['source_code'] = $logged->source_code;
			}
			$context = $failure_context + $context;
		}
		BoosterLogger::log_exception( 'webhook operation failed', $failure, $context );
	}

	/**
	 * Log an unexpected webhook operation throw secret-free and extract any carried ProviderFailure for non-mutating outcomes.
	 *
	 * @return array{code:string,remediation:?string}
	 */
	private function classify_provider_throw( string $operation, string $provider_code, string $step, Throwable $failure, string $fallback_code ): array {
		$this->log_provider_throw( $operation, $provider_code, $step, $failure );
		$carried = ProviderFailure::carried( $failure );

		return array(
			'code'        => null !== $carried ? $this->safe_code( $carried->reason, $fallback_code ) : $fallback_code,
			'remediation' => $carried?->message(),
		);
	}

	private function safe_code( mixed $code, string $fallback ): string {
		return is_string( $code ) && 1 === preg_match( '/\A[a-z0-9][a-z0-9._-]{0,95}\z/D', $code ) ? $code : $fallback;
	}
}
