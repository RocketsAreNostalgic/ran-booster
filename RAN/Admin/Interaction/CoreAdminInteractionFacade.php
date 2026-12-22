<?php
/**
 * Core facade for signed admin interaction requests and provider profile mutation responses.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Interaction;

use InvalidArgumentException;
use RAN\Admin\ProviderProfileAdminController;

/**
 * Core implementation of the bounded add-on interaction contract.
 */
final class CoreAdminInteractionFacade implements
	AdminInteractionFacade,
	TransporterRowAdminInteractionFacade {

	private const PROVIDER_PROFILE_ACTIONS = array(
		'save-access-profile'    => array(
			'view'  => 'credentials',
			'error' => 'ran-booster-access-profile-error',
		),
		'swap-access-profile'    => array(
			'view'  => 'credentials',
			'error' => 'ran-booster-swap-access-profile-error',
		),
		'delete-access-profile'  => array(
			'view'  => 'credentials',
			'error' => 'ran-booster-delete-access-profile-error',
		),
		'save-webhook-profile'   => array(
			'view'  => 'signing-secrets',
			'error' => 'ran-booster-webhook-profile-error',
		),
		'delete-webhook-profile' => array(
			'view'  => 'signing-secrets',
			'error' => 'ran-booster-delete-webhook-profile-error',
		),
	);

	private SignedAdminInteractionFlow $flow;

	/** @var array{provider: string, id: string}|null */
	private ?array $rotated_webhook = null;

	/** @param (callable(): never)|null $terminate */
	public function __construct(
		?callable $emit_header = null,
		?callable $emit_status = null,
		?callable $redirect = null,
		?callable $terminate = null
	) {
		$this->flow = new SignedAdminInteractionFlow(
			$this->resolve_pending_request( ... ),
			$emit_header,
			$emit_status,
			$redirect,
			$terminate,
			ProviderProfileAdminController::storage_error_html( ... )
		);
	}

	public function register(): void {
		add_action( 'admin_init', array( $this, 'prepare_pending_feedback' ) );
	}
	public function render_form_attributes( AdminInteractionRequest $request ): void {
		$this->assert_canonical_url( $request );
		$signed_request = $this->signed_request( $request );
		$values         = wp_json_encode(
			array(
				'ran_booster_interaction[operation]' => $signed_request->operation,
				'ran_booster_interaction[target]'    => $signed_request->target_key,
			)
		);
		if ( ! is_string( $values ) ) {
			throw new InvalidArgumentException( 'Administration interaction request values could not be encoded.' );
		}

		$attributes = array(
			'data-ran-booster-enhanced-mutation' => '',
			'data-ran-booster-error-target'      => '#' . $signed_request->error_region_id,
			'hx-post'                            => wp_make_link_relative( admin_url( 'admin-post.php' ) ),
			'hx-target'                          => $signed_request->target_selector,
			'hx-select'                          => $signed_request->target_selector,
			'hx-swap'                            => 'outerHTML transition:true show:none',
			'hx-sync'                            => 'this:drop',
			'hx-vals'                            => $values,
		);

		foreach ( $attributes as $name => $value ) {
			echo ' ' . esc_attr( $name );
			if ( '' !== $value ) {
				echo '="' . esc_attr( $value ) . '"';
			}
		}
	}
	public function is_enhanced_request( AdminInteractionRequest $request ): bool {
		$this->assert_canonical_url( $request );

		return $this->flow->is_enhanced_request( $this->signed_request( $request ) );
	}

	public function respond( AdminInteractionOutcome $outcome ): never {
		$request = $outcome->request();
		$this->assert_canonical_url( $request );
		$this->flow->respond(
			$this->signed_request( $request ),
			$outcome->kind(),
			$outcome->message()
		);
	}
	public function respond_with_transporter_row_fragment(
		AdminInteractionOutcome $outcome,
		callable $render_fragment
	): never {
		$request = $outcome->request();
		if ( AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE !== $request->target() ) {
			throw new InvalidArgumentException( 'Direct row fragments are limited to Transporter migration source rows.' );
		}
		$this->assert_canonical_url( $request );
		$this->flow->respond_with_fragment(
			$this->signed_request( $request ),
			$outcome->kind(),
			$outcome->message(),
			$render_fragment
		);
	}
	public function prepare_pending_feedback(): void {
		$this->rotated_webhook = null;
		$outcome               = $this->flow->prepare_pending_feedback();
		if ( null === $outcome
			|| 'core:save-webhook-profile' !== $outcome['request']->operation
			|| AdminInteractionOutcome::SUCCESS !== $outcome['kind'] ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Verified canonical return URL from the signed interaction outcome.
		$query_string = (string) parse_url( $outcome['request']->canonical_url, PHP_URL_QUERY );
		parse_str( $query_string, $query );
		$tab = is_string( $query['tab'] ?? null ) ? $query['tab'] : '';
		$id  = ProviderProfileAdminController::verified_rotation( $tab, $query )[ ProviderProfileAdminController::ROTATED_SECRET ] ?? '';
		if ( '' !== $tab && '' !== $id ) {
			$this->rotated_webhook = array(
				'provider' => $tab,
				'id'       => $id,
			);
		}
	}

	/** Verified rotated webhook secret ID for this provider from the signed save-webhook-profile success outcome, or null. */
	public function verified_rotated_webhook( string $provider ): ?string {
		return null !== $this->rotated_webhook && hash_equals( $this->rotated_webhook['provider'], $provider )
			? $this->rotated_webhook['id']
			: null;
	}
	/**
	 * @param array<string, string> $rotation ProviderProfileAdminController::rotation_args() for a secret whose value changed.
	 * @throws InvalidArgumentException When the route, provider, view, or error region is not allowlisted for the action.
	 */
	public function provider_profile_request(
		string $action,
		string $provider,
		array $rotation = array(),
		?string $error_region_id = null
	): SignedAdminInteractionRequest {
		$contract = self::PROVIDER_PROFILE_ACTIONS[ $action ] ?? null;
		if ( ! is_array( $contract ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,31}$/D', $provider ) ) {
			throw new InvalidArgumentException( 'Provider profile interaction route is invalid.' );
		}
		$resolved_error_region = $contract['error'];
		if ( null !== $error_region_id ) {
			$allowed_error_regions = 'save-webhook-profile' === $action
				? array( $contract['error'], ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION )
				: array( $contract['error'] );
			if ( ! in_array( $error_region_id, $allowed_error_regions, true ) ) {
				throw new InvalidArgumentException( 'Provider profile interaction error region is invalid.' );
			}
			$resolved_error_region = $error_region_id;
		}

		$args = array(
			'page' => 'ran-booster',
			'tab'  => $provider,
		);
		$view = $this->query_value( 'view' );
		$view = in_array( $view, \RAN\Admin\AdminRoutes::PROVIDER_VIEWS, true ) ? $view : 'overview';
		if ( 'overview' === $view ) {
			$panel = $this->query_value( 'panel' );
			if ( in_array( $panel, \RAN\Admin\AdminRoutes::PROVIDER_TASKS, true ) ) {
				$args['panel'] = $panel;
				if ( 'repositories' === $panel ) {
					$repository = $this->requested_repository_id();
					if ( '' !== $repository ) {
						$args['repository'] = $repository;
					}
				}
			}
		} else {
			if ( $contract['view'] !== $view ) {
				throw new InvalidArgumentException( 'Provider profile interaction route does not match the operation.' );
			}
			$args['view'] = $view;
			$args         = array_merge( $args, $this->provider_list_query( $view ) );
		}

		return new SignedAdminInteractionRequest(
			'core:' . $action,
			ProviderProfileAdminController::TARGET_KEY,
			ProviderProfileAdminController::TARGET_SELECTOR,
			add_query_arg(
				array_map(
					static fn ( int|string $value ): string => rawurlencode( (string) $value ),
					$args + $rotation
				),
				is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
			),
			$resolved_error_region
		);
	}
	public function respond_to_provider_profile_success( SignedAdminInteractionRequest $request, string $message ): never {
		$this->flow->respond(
			$request,
			AdminInteractionOutcome::SUCCESS,
			$message
		);
	}
	public function respond_to_provider_profile_warning( SignedAdminInteractionRequest $request, string $message ): never {
		$this->flow->respond(
			$request,
			SignedAdminInteractionFlow::WARNING,
			$message
		);
	}
	public function respond_to_provider_profile_validation_failure(
		SignedAdminInteractionRequest $request,
		string $message,
		?string $error_field = null
	): never {
		$this->flow->respond(
			$request,
			AdminInteractionOutcome::VALIDATION_FAILURE,
			$message,
			error_field: $error_field
		);
	}
	/** @param string|null $lock_holder The updater lock token that refused the action, if one did. */
	public function respond_to_provider_profile_unexpected_failure( SignedAdminInteractionRequest $request, ?string $lock_holder = null ): never {
		$this->flow->respond(
			$request,
			AdminInteractionOutcome::UNEXPECTED_FAILURE,
			__( 'We could not complete that request. Please try again.', 'ran-booster' ),
			$lock_holder
		);
	}

	private function signed_request( AdminInteractionRequest $request ): SignedAdminInteractionRequest {
		return new SignedAdminInteractionRequest(
			$request->operation(),
			$request->target_key(),
			$request->target_selector(),
			$request->canonical_url(),
			$request->error_region_id()
		);
	}

	private function resolve_pending_request(
		string $operation,
		string $target,
		string $return_url,
		string $error_id
	): ?SignedAdminInteractionRequest {
		if ( AdminInteractionTarget::PROVIDER_REPOSITORIES->value === $target ) {
			$request = AdminInteractionRequest::provider_repositories( $operation, $return_url, $error_id );
			$this->assert_canonical_url( $request );

			return $this->signed_request( $request );
		}

		$migration_target_pattern = '/^'
			. preg_quote( AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE->value, '/' )
			. '_([a-f0-9]{32})$/';
		if ( 1 === preg_match( $migration_target_pattern, $target, $matches ) ) {
			$this->assert_canonical_url_for_target(
				$return_url,
				AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE
			);

			return new SignedAdminInteractionRequest(
				$operation,
				$target,
				AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE->selector( $matches[1] ),
				$return_url,
				$error_id
			);
		}

		if ( ProviderProfileAdminController::TARGET_KEY === $target ) {
			if ( ! str_starts_with( $operation, 'core:' ) ) {
				return null;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The reconstructed canonical route is compared exactly below.
			$url = parse_url( $return_url );
			if ( ! is_array( $url ) ) {
				return null;
			}
			parse_str( (string) ( $url['query'] ?? '' ), $query );
			$action           = substr( $operation, strlen( 'core:' ) );
			$tab              = is_string( $query['tab'] ?? null ) ? $query['tab'] : '';
			$allowed_error_id = 'save-webhook-profile' === $action && ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION === $error_id
				? $error_id
				: null;
			$request          = $this->provider_profile_request(
				$action,
				$tab,
				'save-webhook-profile' === $action ? ProviderProfileAdminController::verified_rotation( $tab, $query ) : array(),
				$allowed_error_id
			);
			return hash_equals( $return_url, $request->canonical_url )
				&& hash_equals( $error_id, $request->error_region_id )
					? $request
					: null;
		}

		return null;
	}

	private function assert_canonical_url( AdminInteractionRequest $request ): void {
		$this->assert_canonical_url_for_target( $request->canonical_url(), $request->target() );
	}

	private function assert_canonical_url_for_target(
		string $canonical_url,
		AdminInteractionTarget $target
	): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validation happens before any redirect or response header.
		$url = parse_url( $canonical_url );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The trusted admin origin is compared component by component.
		$admin = parse_url( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) );
		if ( ! is_array( $url )
			|| ! is_array( $admin )
			|| isset( $url['user'], $url['pass'] )
			|| strtolower( (string) ( $url['scheme'] ?? '' ) ) !== strtolower( (string) ( $admin['scheme'] ?? '' ) )
			|| strtolower( (string) ( $url['host'] ?? '' ) ) !== strtolower( (string) ( $admin['host'] ?? '' ) )
			|| (int) ( $url['port'] ?? 0 ) !== (int) ( $admin['port'] ?? 0 )
			|| (string) ( $url['path'] ?? '' ) !== (string) ( $admin['path'] ?? '' ) ) {
			throw new InvalidArgumentException( 'Administration interaction return URL must use the canonical WordPress administration route.' );
		}

		parse_str( (string) ( $url['query'] ?? '' ), $query );
		if ( AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE === $target ) {
			$is_canonical_transporter = array( 'page' ) === array_keys( $query )
				&& 'ran-booster-transporter' === ( $query['page'] ?? null );
			$is_legacy_transporter    = array( 'page', 'tab' ) === array_keys( $query )
				&& 'ran-booster' === ( $query['page'] ?? null )
				&& 'portability' === ( $query['tab'] ?? null );
			if ( ! $is_canonical_transporter && ! $is_legacy_transporter ) {
				throw new InvalidArgumentException( 'Administration interaction return URL must identify the canonical Transporter tab.' );
			}

			return;
		}

		$tab = $query['tab'] ?? null;
		if ( 'ran-booster' !== ( $query['page'] ?? null )
			|| 'repositories' !== ( $query['panel'] ?? null )
			|| ! is_string( $tab )
			|| 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,31}$/D', $tab ) ) {
			throw new InvalidArgumentException( 'Administration interaction return URL must identify the Core provider repositories panel.' );
		}
	}

	private function query_value( string $key ): string {
		// Read-only provider presentation state does not authorize mutation.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only provider presentation keys are string-checked and sanitized; mutation authorization is separate.
		$value = $_GET[ $key ] ?? null;

		return is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';
	}

	private function requested_repository_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This read-only route selector is validated below and grants no mutation authority.
		$value = $_GET['repository'] ?? null;

		return \RAN\Admin\AdminRoutes::repository_id( is_string( $value ) ? wp_unslash( $value ) : null );
	}

	/** @return array<string, int|string> */
	private function provider_list_query( string $view ): array {
		// Read-only provider list state does not authorize mutation.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? substr( trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ), 0, 100 )
			: '';
		$orderby = $this->query_value( 'orderby' );
		$order   = $this->query_value( 'order' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$per_page = isset( $_GET['per_page'] ) && 50 === absint( $_GET['per_page'] ) ? 50 : 20;
		$args     = array(
			's'        => $search,
			'status'   => $this->query_value( 'status' ),
			'orderby'  => in_array( $orderby, array( 'name', 'kind', 'scope', 'usage', 'health' ), true ) ? $orderby : 'name',
			'order'    => 'desc' === $order ? 'desc' : 'asc',
			'paged'    => $paged,
			'per_page' => $per_page,
		);
		$args[ 'credentials' === $view ? 'kind' : 'scope' ] = $this->query_value(
			'credentials' === $view ? 'kind' : 'scope'
		);

		return array_filter(
			$args,
			static fn ( int|string $value ): bool => '' !== $value && 1 !== $value && 20 !== $value
		);
	}
}
