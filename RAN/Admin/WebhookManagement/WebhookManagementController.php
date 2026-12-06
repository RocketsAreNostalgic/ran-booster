<?php

declare( strict_types = 1 );

namespace RAN\Admin\WebhookManagement;

use RAN\Admin\AdminRoutes;
use RAN\Admin\CredentialAuthority;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\Interaction\AdminInteractionOutcome;
use RAN\Admin\Interaction\AdminInteractionRequest;
use RAN\Admin\Interaction\SignedAdminInteractionFlow;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\Operation\WebhookOperationCoordinator;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\UpdaterSupport\V1\FailureText;

/** @internal Owns the registered request boundary and response transport. */
final class WebhookManagementController {
	public const ADMIN_POST_ACTION        = 'ran_booster_repository_webhook_management_operation';
	public const CREATE_REPOSITORY_SECRET = 'create_repository_secret';
	public const DELIVERY_STATUS_ACTION   = 'ran_booster_repository_webhook_delivery_status';

	private const NONCE_ACTION_PREFIX = 'ran_booster_repository_webhook_';

	/** @var \Closure(): bool */
	private \Closure $can_manage;

	/** @var \Closure(string, string): bool */
	private \Closure $verify_nonce;

	/** @var \Closure(string): string */
	private \Closure $create_nonce;

	/** @var \Closure(string, string): void */
	private \Closure $hold_remediation;

	/** @var \Closure(string): ?string */
	private \Closure $claim_remediation;

	private ?AdminInteractionFacade $admin_interaction = null;

	public function __construct(
		private readonly WebhookOperationCoordinator $operations,
		private readonly WebhookDisplayModel $display,
		private readonly ProviderRegistry $providers,
		private readonly ManagedPackageWebhookAuthorityResolver $package_authorities,
		?callable $can_manage = null,
		?callable $verify_nonce = null,
		?callable $create_nonce = null,
		?callable $hold_remediation = null,
		?callable $claim_remediation = null
	) {
		// Webhook operations read signing secrets and authenticate with saved credentials.
		$this->can_manage        = null === $can_manage
			? static fn (): bool => CredentialAuthority::held()
			: \Closure::fromCallable( $can_manage );
		$this->verify_nonce      = null === $verify_nonce
			? static fn ( string $nonce, string $action ): bool => false !== wp_verify_nonce( $nonce, $action )
			: \Closure::fromCallable( $verify_nonce );
		$this->create_nonce      = null === $create_nonce
			? static fn ( string $action ): string => wp_create_nonce( $action )
			: \Closure::fromCallable( $create_nonce );
		$this->hold_remediation  = null === $hold_remediation
			? static function ( string $action, string $message ): void {
				SignedAdminInteractionFlow::hold_message( $action, $message );
			}
			: \Closure::fromCallable( $hold_remediation );
		$this->claim_remediation = null === $claim_remediation
			? static fn ( string $action ): ?string => SignedAdminInteractionFlow::claim_message( $action )
			: \Closure::fromCallable( $claim_remediation );
	}

	public function use_admin_interaction_facade( AdminInteractionFacade $admin_interaction ): void {
		$this->admin_interaction = $admin_interaction;
	}

	/**
	 * Handle one Core-owned admin-post request and return its safe redirect.
	 *
	 * @param array<string, mixed> $request
	 */
	public function handle_admin_post( #[\SensitiveParameter] array $request, string $nonce ): string {
		$operation      = $this->string_value( $request, 'repository_webhook_management_operation' );
		$provider_code  = $this->string_value( $request, 'provider_code' );
		$repository_id  = AdminRoutes::repository_id( $request['repository_id'] ?? null );
		$credential_id  = $this->string_value( $request, 'booster_credential_id' );
		$profile_id     = $this->string_value( $request, 'webhook_profile_id' );
		$metadata       = $this->provider_metadata( $provider_code );
		$safe_operation = in_array( $operation, array( 'upsert', 'validate', 'remove' ), true ) ? $operation : 'upsert';
		$result         = array(
			'operation'        => $safe_operation,
			'code'             => 'invalid_request',
			'state'            => 'failed',
			'ping_code'        => null,
			'ping_state'       => null,
			'remediation'      => null,
			'ping_remediation' => null,
			'successful'       => false,
			'inline_safe'      => true,
			'listen_since'     => null,
		);

		if ( ! ( $this->can_manage )() ) {
			$result['code'] = 'forbidden';
		} elseif ( ( 'remove' === $operation || ( 'upsert' === $operation && self::CREATE_REPOSITORY_SECRET === $profile_id ) )
			&& PackageMutationGuard::file_mods_disabled() ) {
			// These can create or delete a stored signing secret; refuse before any remote change, so the two never diverge.
			BoosterLogger::log(
				'Webhook operation refused.',
				array(
					'operation'    => 'webhook_management',
					'outcome_code' => 'file_mods_disallowed',
				)
			);
			$result['code'] = 'forbidden';
		} elseif ( 'upsert' === $operation && '' === $profile_id ) {
			$result['code'] = 'invalid_request';
		} elseif ( '' !== $repository_id && $metadata instanceof ProviderMetadata
			&& in_array( $operation, array( 'upsert', 'validate', 'remove' ), true )
			&& ( $this->verify_nonce )( $nonce, $this->nonce_action( $operation, $provider_code, $repository_id ) ) ) {
			if ( 'remove' === $operation && '1' !== $this->string_value( $request, 'ran_booster_confirmed' ) ) {
				$return_url          = $this->safe_return_url( $this->string_value( $request, 'return_url' ), $provider_code, $repository_id );
				$interaction_request = $this->interaction_request( $return_url );
				if ( null !== $this->admin_interaction
					&& null !== $interaction_request
					&& $this->admin_interaction->is_enhanced_request( $interaction_request ) ) {
					\RAN\Activity\ActivityStore::announce_held();
					$this->admin_interaction->respond(
						AdminInteractionOutcome::validation_failure(
							$interaction_request,
							__( 'Confirm webhook removal before continuing.', 'ran-booster' )
						)
					);
				}

				$confirm_base         = WebhookManagementAdminUrl::for_path(
					'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code )
					. '&panel=repositories&repository=' . rawurlencode( $repository_id )
					. '&repository_view=branch'
				);
				$confirm_nonce_action = self::confirm_remove_nonce_action( $provider_code, $repository_id, $credential_id, $return_url );
				$confirm_args         = array(
					'ran_booster_confirm'        => 'remove-webhook',
					'confirm_credential'         => $credential_id,
					'confirm_return'             => $return_url,
					'_ran_booster_confirm_nonce' => ( $this->create_nonce )( $confirm_nonce_action ),
				);

				return add_query_arg( array_map( 'rawurlencode', $confirm_args ), $confirm_base );
			}
			$result = $this->operations->execute(
				$operation,
				$provider_code,
				$repository_id,
				'' === $credential_id ? null : $credential_id,
				'upsert' === $operation ? $profile_id : null
			);
		}

		$result_code         = $result['code'];
		$result_state        = $result['state'];
		$result_op           = $result['operation'];
		$ping                = $result['ping_code'];
		$ping_state          = $result['ping_state'];
		$listen_since        = $result['listen_since'];
		$return_url          = $this->safe_return_url( $this->string_value( $request, 'return_url' ), $provider_code, $repository_id );
		$interaction_request = $this->interaction_request( $return_url );

		if ( null !== $this->admin_interaction
			&& null !== $interaction_request
			&& $metadata instanceof ProviderMetadata
			&& true === $result['inline_safe']
			&& ! ( 'validate' === $result_op && null !== $ping ) ) {
			$notice  = $this->display->notice( $result_code, $metadata->label, $result['remediation'], $result_op, $result_state );
			$outcome = true === $result['successful']
				? AdminInteractionOutcome::success( $interaction_request, $notice )
				: AdminInteractionOutcome::validation_failure( $interaction_request, $notice );
			// The response ends the request inside the caller's hold, so listeners run once the result is settled.
			\RAN\Activity\ActivityStore::announce_held();
			$this->admin_interaction->respond( $outcome );
		}

		// Carry screened provider guidance off the URL (R16) via the per-user one-shot outcome row, bound to a fresh signed marker.
		$remediation      = true !== $result['successful'] ? $this->safe_remediation( $result['remediation'] ) : null;
		$ping_remediation = null !== $ping && 'ping_requested' !== $ping ? $this->safe_remediation( $result['ping_remediation'] ) : null;
		$marker           = null !== $remediation || null !== $ping_remediation ? bin2hex( random_bytes( 16 ) ) : null;
		$args             = array(
			'webhook_management_result'    => $result_code,
			'webhook_management_operation' => $result_op,
			'webhook_management_state'     => $result_state,
		);
		if ( null !== $ping ) {
			$args['webhook_management_ping'] = $ping;
		}
		if ( null !== $ping_state ) {
			$args['webhook_management_ping_state'] = $ping_state;
		}
		if ( null !== $listen_since ) {
			$args['webhook_management_since'] = $listen_since;
		}
		if ( null !== $marker ) {
			$args['webhook_management_marker'] = $marker;
		}
		$args['webhook_management_provider']   = $provider_code;
		$args['webhook_management_repository'] = $repository_id;
		$nonce_action                          = self::result_nonce_action( $provider_code, $repository_id, $result_code, $result_op, $result_state, $ping, $ping_state, $listen_since, $marker );
		if ( null !== $marker ) {
			$encoded = wp_json_encode( array( $remediation, $ping_remediation ) );
			if ( is_string( $encoded ) ) {
				( $this->hold_remediation )( $nonce_action, $encoded );
			}
		}
		$args['_ran_booster_webhook_result_nonce'] = ( $this->create_nonce )( $nonce_action );

		return add_query_arg( array_map( 'rawurlencode', $args ), $return_url );
	}

	/**
	 * Whether a signed delivery arrived at or after `$since`, for a result listening
	 * after its ping; null when refused. Reads only Booster's local state store.
	 *
	 * @param array<string, mixed> $query
	 */
	public function delivery_status( array $query ): ?bool {
		$provider_code = $this->string_value( $query, 'provider_code' );
		$repository_id = AdminRoutes::repository_id( $query['repository_id'] ?? null );
		$since         = $this->string_value( $query, 'since' );
		if ( ! ( $this->can_manage )()
			|| '' === $repository_id
			|| ! $this->provider_metadata( $provider_code ) instanceof ProviderMetadata
			|| ! $this->valid_timestamp( $since )
			|| ! ( $this->verify_nonce )( $this->string_value( $query, '_wpnonce' ), self::delivery_nonce_action( $provider_code, $repository_id, $since ) ) ) {
			return null;
		}

		return $this->display->delivery_confirmed( $provider_code, $repository_id, $since );
	}

	public static function delivery_nonce_action( string $provider_code, string $repository_id, string $since ): string {
		return self::NONCE_ACTION_PREFIX . 'delivery_' . hash( 'sha256', implode( "\0", array( $provider_code, $repository_id, $since ) ) );
	}

	/** @return list<ProviderMetadata> */
	public function provider_metadata_list(): array {
		$metadata = array();
		foreach ( $this->providers->ordered_metadata() as $candidate ) {
			$capable = $this->capable_provider_metadata( $candidate->code->value );
			if ( $capable instanceof ProviderMetadata ) {
				$metadata[] = $capable;
			}
		}

		return $metadata;
	}

	public function provider_metadata( string $provider_code ): ?ProviderMetadata {
		return $this->capable_provider_metadata( $provider_code );
	}

	/** @return array{result:?string,operation:?string,state:string,ping:?string,ping_state:?string,since:?string,remediation:?string,ping_remediation:?string} */
	public function panel_context( ?string $expected_provider_code = null, ?string $expected_repository_id = null ): array {
		$empty = array(
			'result'           => null,
			'operation'        => null,
			'state'            => 'failed',
			'ping'             => null,
			'ping_state'       => null,
			'since'            => null,
			'remediation'      => null,
			'ping_remediation' => null,
		);
		if ( ! ( $this->can_manage )() ) {
			return $empty;
		}
		$get   = $GLOBALS['_GET'] ?? null;
		$query = is_array( $get ) ? wp_unslash( $get ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below with _ran_booster_webhook_result_nonce.
		$code  = $this->string_value( $query, 'webhook_management_result' );
		if ( '' === $code ) {
			return $empty;
		}

		$provider_code = $this->string_value( $query, 'webhook_management_provider' );
		$repository_id = AdminRoutes::repository_id( $query['webhook_management_repository'] ?? null );
		if ( '' === $provider_code || '' === $repository_id ) {
			$provider_code = $this->string_value( $query, 'tab' );
			$repository_id = AdminRoutes::repository_id( $query['repository'] ?? null );
		}
		if ( ( null !== $expected_provider_code && ! hash_equals( $expected_provider_code, $provider_code ) )
			|| ( null !== $expected_repository_id && ! hash_equals( $expected_repository_id, $repository_id ) ) ) {
			return $empty;
		}

		$operation = $this->string_value( $query, 'webhook_management_operation' );
		if ( ! in_array( $operation, array( 'upsert', 'validate', 'remove' ), true ) ) {
			return $empty;
		}

		$state = $this->string_value( $query, 'webhook_management_state' );
		if ( ! in_array( $state, array( 'succeeded', 'partial', 'ambiguous', 'failed' ), true ) ) {
			return $empty;
		}

		$marker        = $this->string_value( $query, 'webhook_management_marker' );
		$signed_marker = '' === $marker ? null : $marker;
		if ( null !== $signed_marker && 1 !== preg_match( '/\A[a-f0-9]{32}\z/D', $signed_marker ) ) {
			return $empty;
		}

		$ping           = $this->string_value( $query, 'webhook_management_ping' );
		$signed_ping    = '' === $ping ? null : $ping;
		$ping_state     = $this->string_value( $query, 'webhook_management_ping_state' );
		$signed_ping_st = '' === $ping_state ? null : $ping_state;
		if ( null !== $signed_ping_st && ! in_array( $signed_ping_st, array( 'succeeded', 'partial', 'ambiguous', 'failed' ), true ) ) {
			return $empty;
		}
		$since        = $this->string_value( $query, 'webhook_management_since' );
		$signed_since = '' === $since ? null : $since;
		if ( null !== $signed_since && ! $this->valid_timestamp( $signed_since ) ) {
			return $empty;
		}

		$nonce_action = self::result_nonce_action( $provider_code, $repository_id, $code, $operation, $state, $signed_ping, $signed_ping_st, $signed_since, $signed_marker );
		$result_nonce = $this->string_value( $query, '_ran_booster_webhook_result_nonce' );
		if ( '' === $result_nonce || ! ( $this->verify_nonce )( $result_nonce, $nonce_action ) ) {
			return $empty;
		}

		$remediation      = null;
		$ping_remediation = null;
		if ( null !== $signed_marker ) {
			$held    = ( $this->claim_remediation )( $nonce_action );
			$decoded = is_string( $held ) ? json_decode( $held, true ) : null;
			if ( is_array( $decoded ) && array_key_exists( 0, $decoded ) && array_key_exists( 1, $decoded ) ) {
				$remediation      = $this->safe_remediation( $decoded[0] );
				$ping_remediation = $this->safe_remediation( $decoded[1] );
			}
		}

		return array(
			'result'           => $this->safe_code( $code, 'request_completed' ),
			'operation'        => $operation,
			'state'            => $state,
			'ping'             => null === $signed_ping ? null : $this->safe_code( $signed_ping, 'operation_failed' ),
			'ping_state'       => $signed_ping_st,
			'since'            => $signed_since,
			'remediation'      => $remediation,
			'ping_remediation' => $ping_remediation,
		);
	}

	public static function confirm_remove_nonce_action(
		string $provider_code,
		string $repository_id,
		string $credential_id,
		string $return_url
	): string {
		return self::NONCE_ACTION_PREFIX . 'confirm_remove_' . hash( 'sha256', implode( "\0", array( $provider_code, $repository_id, $credential_id, $return_url ) ) );
	}

	/**
	 * Read and verify the signed no-JS remove-webhook confirmation context for the active provider repository view.
	 *
	 * @return array{provider_code: string, provider_label: string, repository_id: string, credential_id: string, return_url: string}|null
	 */
	public function confirm_remove_context( string $provider_code, string $repository_id ): ?array {
		if ( '' === $repository_id || ! ( $this->can_manage )() || PackageMutationGuard::file_mods_disabled() ) {
			return null;
		}
		$metadata = $this->provider_metadata( $provider_code );
		if ( ! $metadata instanceof ProviderMetadata ) {
			return null;
		}
		$get   = $GLOBALS['_GET'] ?? null;
		$query = is_array( $get ) ? wp_unslash( $get ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below with _ran_booster_confirm_nonce.
		if ( 'remove-webhook' !== $this->string_value( $query, 'ran_booster_confirm' ) ) {
			return null;
		}
		$credential_id = $this->string_value( $query, 'confirm_credential' );
		$raw_return    = $this->string_value( $query, 'confirm_return' );
		$return_url    = $this->safe_return_url( $raw_return, $provider_code, $repository_id );
		$nonce         = $this->string_value( $query, '_ran_booster_confirm_nonce' );
		if ( '' === $nonce
			|| ! ( $this->verify_nonce )( $nonce, self::confirm_remove_nonce_action( $provider_code, $repository_id, $credential_id, $return_url ) ) ) {
			return null;
		}

		return array(
			'provider_code'  => $provider_code,
			'provider_label' => $metadata->label,
			'repository_id'  => $repository_id,
			'credential_id'  => $credential_id,
			'return_url'     => $return_url,
		);
	}

	public static function result_nonce_action(
		string $provider_code,
		string $repository_id,
		string $code,
		string $operation = 'upsert',
		string $state = 'failed',
		?string $ping = null,
		?string $ping_state = null,
		?string $since = null,
		?string $marker = null
	): string {
		$fields = array(
			$provider_code,
			$repository_id,
			$code,
			$operation,
			$state,
			null === $ping ? '' : $ping,
			null === $ping_state ? '' : $ping_state,
			null === $since ? '' : $since,
			null === $marker ? '' : $marker,
		);

		return 'ran_booster_repository_webhook_result_' . hash( 'sha256', implode( "\0", $fields ) );
	}

	private function safe_remediation( mixed $remediation ): ?string {
		return is_string( $remediation )
			&& FailureText::display( $remediation, 255 ) === $remediation
			? $remediation
			: null;
	}

	private function interaction_request( string $return_url ): ?AdminInteractionRequest {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The URL has already been reconstructed by safe_return_url().
		$query = parse_url( $return_url, PHP_URL_QUERY );
		parse_str( is_string( $query ) ? $query : '', $arguments );
		if ( 'ran-booster' !== ( $arguments['page'] ?? '' ) ) {
			return null;
		}

		return AdminInteractionRequest::provider_repositories(
			'repository-webhook-management:manage-webhook',
			$return_url,
			'repository-webhook-management-error'
		);
	}

	private function safe_return_url( string $candidate, string $provider_code, string $repository_id ): string {
		$fallback = WebhookManagementAdminUrl::for_path( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) ) . '&panel=repositories'
			. ( '' === $repository_id ? '' : '&repository=' . rawurlencode( $repository_id ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Reconstructs an allowlisted same-admin route; the candidate is never returned directly.
		$parts = parse_url( $candidate );
		if ( ! is_array( $parts ) ) {
			return $fallback;
		}
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$page    = is_string( $query['page'] ?? null ) ? $query['page'] : '';
		$package = is_string( $query['package'] ?? null ) ? $query['package'] : '';
		$tab     = is_string( $query['tab'] ?? null ) ? $query['tab'] : '';
		$panel   = is_string( $query['panel'] ?? null ) ? $query['panel'] : '';
		$target  = AdminRoutes::repository_id( $query['repository'] ?? null );
		$view    = is_string( $query['repository_view'] ?? null ) ? $query['repository_view'] : '';
		if ( 'ran-booster' === $page
			&& hash_equals( $provider_code, $tab )
			&& 'repositories' === $panel
			&& '' !== $repository_id
			&& hash_equals( $repository_id, $target ) ) {
			return WebhookManagementAdminUrl::for_path( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&panel=repositories&repository=' . rawurlencode( $repository_id ) . ( in_array( $view, array( 'status', 'branch', 'releases' ), true ) ? '&repository_view=' . rawurlencode( $view ) : '' ) );
		}
		if ( ! in_array( $page, array( 'ran-booster-plugins', 'ran-booster-themes' ), true )
			|| '' === $package || strlen( $package ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $package )
			|| ! $this->package_return_matches_operation( $page, $package, $provider_code, $repository_id ) ) {
			return $fallback;
		}

		return WebhookManagementAdminUrl::for_path( 'admin.php' ) . '?page=' . $page . '&package=' . rawurlencode( $package ) . '&source_view=branch&ran_booster_open_advanced=1';
	}

	/** Prove that a package-settings return URL belongs to this signed repository operation. */
	private function package_return_matches_operation( string $page, string $package, string $provider_code, string $repository_id ): bool {
		$type      = 'ran-booster-plugins' === $page ? 'plugin' : 'theme';
		$authority = $this->package_authorities->for_package( $type, $package );

		return null !== $authority
			&& hash_equals( $provider_code, $authority['provider_code'] )
			&& hash_equals( $repository_id, $authority['repository_id'] );
	}

	private function capable_provider_metadata( string $provider_code ): ?ProviderMetadata {
		try {
			$lifecycle  = $this->providers->require_capability( $provider_code, RepositoryWebhookLifecycle::class );
			$normalizer = $this->providers->require_capability( $provider_code, WebhookNormalizer::class );
			$metadata   = $this->providers->metadata()[ $provider_code ] ?? null;
		} catch ( \Throwable ) {
			return null;
		}

		return $lifecycle === $normalizer
			&& $metadata instanceof ProviderMetadata
			&& hash_equals( $provider_code, $metadata->code->value )
			? $metadata
			: null;
	}

	private function nonce_action( string $operation, string $provider_code, string $repository_id ): string {
		return self::NONCE_ACTION_PREFIX . implode( '_', array( $operation, $provider_code, $repository_id ) );
	}

	private function safe_code( mixed $code, string $fallback ): string {
		return is_string( $code ) && 1 === preg_match( '/\A[a-z0-9][a-z0-9._-]{0,95}\z/D', $code ) ? $code : $fallback;
	}

	private function valid_timestamp( string $timestamp ): bool {
		return WebhookStateStore::valid_timestamp( $timestamp );
	}

	/** @param array<string, mixed> $request */
	private function string_value( array $request, string $key ): string {
		return is_string( $request[ $key ] ?? null ) ? trim( $request[ $key ] ) : '';
	}
}
