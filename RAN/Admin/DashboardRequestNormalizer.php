<?php
/**
 * Pure query, POST, and server-header input normalization for Core Dashboard screens.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;

/**
 * Normalizes read-only navigation queries, filter state, and native form drafts for Core Dashboard views.
 *
 * @internal Owned by RAN\Dashboard; performs no mutations or capability checks.
 */
final readonly class DashboardRequestNormalizer {
	/** @var list<string> */
	private const array INSTALL_RETURN_PAGES = array( 'ran-booster-plugins-create', 'ran-booster-themes-create' );

	/** @var list<string> */
	private const array PACKAGE_LIST_KEYS = array( 's', 'provider', 'source', 'policy', 'attention' );

	public static function normalize_tab_key( mixed $requested_tab ): string {
		return is_string( $requested_tab ) ? strtolower( trim( $requested_tab ) ) : '';
	}

	/**
	 * Read one allowlisted routing slug.
	 *
	 * @param list<string>              $allowed Fixed slugs.
	 * @param array<string, mixed>|null $query   Optional query parameters; falls back to $_GET.
	 * @return string|null The default when absent, the slug when allowed, null when unknown.
	 */
	public static function requested_route_slug( string $key, array $allowed, string $fallback, ?array $query = null ): ?string {
		$query ??= self::get_query();
		if ( ! isset( $query[ $key ] ) ) {
			return $fallback;
		}
		$value = is_string( $query[ $key ] ) ? sanitize_key( wp_unslash( $query[ $key ] ) ) : '';

		return in_array( $value, $allowed, true ) ? $value : null;
	}

	/**
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @return array{view: string, task: string}|null
	 */
	public static function requested_provider_route( ?array $query = null ): ?array {
		$provider_view = self::requested_route_slug( 'view', AdminRoutes::PROVIDER_VIEWS, 'overview', $query );
		$provider_task = self::requested_route_slug( 'panel', AdminRoutes::PROVIDER_TASKS, 'repositories', $query );
		if ( null === $provider_view || null === $provider_task ) {
			return null;
		}

		return array(
			'view' => $provider_view,
			'task' => $provider_task,
		);
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_provider_repository_id( string $key = 'repository', ?array $query = null ): string {
		$query ??= self::get_query();
		$value   = $query[ $key ] ?? null;
		if ( ! is_string( $value ) ) {
			return '';
		}

		$candidate = wp_unslash( $value );

		return AdminRoutes::repository_id( 'repository' === $key ? $candidate : trim( $candidate ) );
	}

	/**
	 * Normalize the focused provider-list query without granting mutation authority.
	 *
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @return array{
	 *   search: string,
	 *   kind: string,
	 *   scope: string,
	 *   status: string,
	 *   orderby: string,
	 *   order: string,
	 *   paged: int,
	 *   per_page: int
	 * }
	 */
	public static function requested_provider_list_state( ?array $query = null ): array {
		$query  ??= self::get_query();
		$search   = self::query_text( $query, 's' );
		$kind     = self::query_key( $query, 'kind' );
		$scope    = self::query_key( $query, 'scope' );
		$status   = self::query_key( $query, 'status' );
		$orderby  = self::query_key( $query, 'orderby', 'name' );
		$order    = self::query_key( $query, 'order', 'asc' );
		$paged    = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? abs( (int) $query['paged'] ) : 1;
		$per_page = isset( $query['per_page'] ) && is_scalar( $query['per_page'] ) ? abs( (int) $query['per_page'] ) : 20;

		return array(
			'search'   => substr( trim( $search ), 0, 100 ),
			'kind'     => $kind,
			'scope'    => $scope,
			'status'   => $status,
			'orderby'  => in_array( $orderby, array( 'name', 'kind', 'scope', 'usage', 'health' ), true )
				? $orderby
				: 'name',
			'order'    => 'desc' === $order ? 'desc' : 'asc',
			'paged'    => max( 1, $paged ),
			'per_page' => in_array( $per_page, array( 20, 50 ), true ) ? $per_page : 20,
		);
	}

	/**
	 * Normalize read-only package-list filters without granting mutation authority.
	 *
	 * @param array<string, mixed>|null $input Optional read-only query values; falls back to $_GET.
	 * @return array{search: string, provider: string, source: string, policy: string, attention: string}
	 */
	public static function requested_package_list_state( ?array $input = null ): array {
		$input   ??= self::get_query();
		$search    = self::query_text( $input, 's' );
		$provider  = self::query_key( $input, 'provider' );
		$source    = self::query_key( $input, 'source' );
		$policy    = self::query_key( $input, 'policy' );
		$attention = self::query_key( $input, 'attention' );

		return array(
			'search'    => substr( trim( $search ), 0, 100 ),
			'provider'  => substr( $provider, 0, 64 ),
			'source'    => in_array( $source, array( PackageSource::BRANCH->value, PackageSource::RELEASE_ASSET->value ), true )
				? $source
				: '',
			'policy'    => in_array( $policy, array( DeploymentPolicy::AUTOMATIC->value, DeploymentPolicy::MANUAL->value, DeploymentPolicy::DISABLED->value ), true )
				? $policy
				: '',
			// Failed or needs review (#948), or paused by a source setting (#888); derived at render, never a package list.
			'attention' => in_array( $attention, array( 'failed', 'paused' ), true ) ? $attention : '',
		);
	}

	/**
	 * @param array<string, mixed>|null $input Optional read-only query values; falls back to $_GET.
	 * @return array<string, string>
	 */
	public static function package_list_query_arguments( ?array $input = null ): array {
		$state = self::requested_package_list_state( $input );

		return array_filter(
			array(
				's'         => $state['search'],
				'provider'  => $state['provider'],
				'source'    => $state['source'],
				'policy'    => $state['policy'],
				'attention' => $state['attention'],
			),
			static fn ( string $value ): bool => '' !== $value
		);
	}

	/**
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @return array<string, string>
	 */
	public static function package_return_context( string $type, ?array $query = null ): array {
		$query ??= self::get_query();
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ( $query['return_type'] ?? null ) !== $type ) {
			return array();
		}
		$input = array();
		foreach ( self::PACKAGE_LIST_KEYS as $key ) {
			$input[ $key ] = $query[ 'return_' . $key ] ?? '';
		}

		return self::package_list_query_arguments( $input );
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_package_source_view( ?array $query = null ): string {
		$value = self::query_key( $query ?? self::get_query(), 'source_view' );

		return in_array( $value, array( 'branch', 'release_asset' ), true ) ? $value : '';
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_advanced_settings_open( ?array $query = null ): bool {
		$query ??= self::get_query();
		$value   = self::query_key( $query, 'ran_booster_open_advanced' );

		return '1' === $value || '' !== self::requested_package_source_view( $query );
	}

	/**
	 * @param array<string, mixed>|null $submitted Repopulated POST payload, if any.
	 * @param array<string, mixed>|null $query     Optional query parameters; falls back to $_GET.
	 */
	public static function requested_package_readopt( string $type, ?array $submitted, ?array $query = null ): bool {
		if ( ! PackageStatusProjection::can_readopt( $type ) ) {
			return false;
		}
		$query ??= self::get_query();
		if ( isset( $query['readopt'] ) && is_string( $query['readopt'] ) && '1' === wp_unslash( $query['readopt'] ) ) {
			return true;
		}

		return is_array( $submitted )
			&& is_scalar( $submitted['action'] ?? null )
			&& sanitize_key( wp_unslash( (string) $submitted['action'] ) ) === 'unlink-' . $type
			&& is_scalar( $submitted['readopt'] ?? null )
			&& '1' === (string) $submitted['readopt'];
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_install_return_page( ?array $query = null ): string {
		$page = self::query_key( $query ?? self::get_query(), 'return_page' );

		return in_array( $page, self::INSTALL_RETURN_PAGES, true ) ? $page : '';
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_credential_saved( ?array $query = null ): string {
		$query ??= self::get_query();
		if ( 'replace' === ( $query['return_mode'] ?? null ) ) {
			return '';
		}
		$id = isset( $query['credential_saved'] ) && is_string( $query['credential_saved'] ) ? trim( wp_unslash( $query['credential_saved'] ) ) : '';

		return 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $id ) ? $id : '';
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_return_repository( ?array $query = null ): string {
		$query    ??= self::get_query();
		$repository = isset( $query['return_repository'] ) && is_string( $query['return_repository'] ) ? trim( wp_unslash( $query['return_repository'] ) ) : '';

		return '' !== $repository && PackageConnectionEligibility::is_supported_repository( $repository ) ? $repository : '';
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function requested_provider( ?array $query = null ): ?string {
		$query ??= self::get_query();

		return isset( $query['provider'] ) && is_string( $query['provider'] )
			? sanitize_key( wp_unslash( $query['provider'] ) )
			: null;
	}

	/** @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET. */
	public static function has_requested_provider( ?array $query = null ): bool {
		$provider = self::requested_provider( $query );

		return null !== $provider && '' !== $provider;
	}

	/**
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @param array<string, mixed>|null $post  Optional POST parameters; falls back to $_POST.
	 */
	public static function requested_open_picker( ?array $query = null, ?array $post = null ): bool {
		$query        ??= self::get_query();
		$post         ??= self::get_post();
		$posted_package = isset( $post['ran_booster'] );
		$open_picker    = isset( $query['open_picker'] ) && is_scalar( $query['open_picker'] ) && '1' === (string) wp_unslash( (string) $query['open_picker'] );

		return ! $posted_package && $open_picker;
	}

	/**
	 * Match only the exact canonical query key so PHP key mangling cannot diverge from client URL cleanup.
	 *
	 * @param array<string, mixed>|null $query  Optional query parameters; falls back to $_GET.
	 * @param array<string, mixed>|null $server Optional server parameters; falls back to $_SERVER.
	 */
	public static function has_canonical_query_flag( string $name, string $expected, ?array $query = null, ?array $server = null ): bool {
		$query  ??= self::get_query();
		$server ??= $_SERVER;
		$value    = $query[ $name ] ?? null;
		if ( $expected !== $value ) {
			return false;
		}
		$query_string = $server['QUERY_STRING'] ?? null;
		if ( ! is_string( $query_string ) || '' === $query_string ) {
			$request_uri = $server['REQUEST_URI'] ?? null;
			if ( is_string( $request_uri ) ) {
				$fragment = strpos( $request_uri, '#' );
				if ( false !== $fragment ) {
					$request_uri = substr( $request_uri, 0, $fragment );
				}
				$query_start  = strpos( $request_uri, '?' );
				$query_string = false === $query_start ? '' : substr( $request_uri, $query_start + 1 );
			} else {
				$query_string = '';
			}
		}
		if ( '' === $query_string ) {
			return false;
		}
		$canonical_value = null;
		foreach ( explode( '&', $query_string ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts = explode( '=', $pair, 2 );
			$key   = rawurldecode( str_replace( '+', ' ', $parts[0] ) );
			if ( $name === $key ) {
				$canonical_value = rawurldecode( str_replace( '+', ' ', $parts[1] ?? '' ) );
			}
		}

		return $expected === $canonical_value;
	}

	/**
	 * Keep only presentation-safe fields from a failed, authorized native credential save.
	 *
	 * @param array<string, mixed>      $provider Current provider metadata.
	 * @param list<mixed>               $messages Request-scoped notices recorded so far.
	 * @param array<string, mixed>|null $query    Optional query parameters; falls back to $_GET.
	 * @param array<string, mixed>|null $post     Optional POST parameters; falls back to $_POST.
	 * @param array<string, mixed>|null $server   Optional server parameters; falls back to $_SERVER.
	 * @return array<string, mixed>
	 */
	public static function requested_credential_form(
		array $provider,
		array $messages,
		?array $query = null,
		?array $post = null,
		?array $server = null
	): array {
		$query            ??= self::get_query();
		$post             ??= self::get_post();
		$server           ??= $_SERVER;
		$replace_id         = self::requested_provider_repository_id( 'replace_credential', $query );
		$return_page        = self::requested_install_return_page( $query );
		$return_type        = 'ran-booster-themes-create' === $return_page ? 'theme' : 'plugin';
		$return_repository  = self::requested_return_repository( $query );
		$raw_return_connect = isset( $query['return_connect'] ) && is_string( $query['return_connect'] ) ? wp_unslash( $query['return_connect'] ) : '';
		$raw_return_relink  = isset( $query['return_relink'] ) && is_string( $query['return_relink'] ) ? wp_unslash( $query['return_relink'] ) : '';
		$return_connect     = '' !== $return_page && PackageConnectionEligibility::is_supported_identifier( $return_type, $raw_return_connect ) ? $raw_return_connect : '';
		$return_relink      = '' !== $return_page && PackageConnectionEligibility::is_supported_identifier( $return_type, $raw_return_relink ) ? $raw_return_relink : '';
		$require_secret     = '' !== $replace_id && '1' === ( $query['require_secret'] ?? null );
		$form               = array(
			'id'                => $replace_id,
			'open'              => '1' === ( $query['add_credential'] ?? null ),
			'require_secret'    => $require_secret,
			'return_page'       => $return_page,
			'return_repository' => $return_repository,
			'return_connect'    => '' === $return_relink ? $return_connect : '',
			'return_relink'     => $return_relink,
		);
		$request            = $post['ran_booster'] ?? null;
		if ( 'POST' !== ( $server['REQUEST_METHOD'] ?? '' ) || 'true' === ( $server['HTTP_HX_REQUEST'] ?? '' ) || ! is_array( $request )
			|| 'save-access-profile' !== ( $request['action'] ?? null ) || ( $provider['code'] ?? '' ) !== ( $request['provider'] ?? null )
			|| ! in_array( 'ran_booster_credentials_error', array_column( $messages, 'code' ), true ) ) {
			return $form;
		}
		if ( ! is_string( $request['id'] ?? null ) || ( '' !== $request['id'] && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $request['id'] ) ) ) {
			return $form;
		}
		$posted_return_page    = is_string( $request['return_page'] ?? null ) ? sanitize_key( wp_unslash( $request['return_page'] ) ) : '';
		$valid_return_page     = in_array( $posted_return_page, self::INSTALL_RETURN_PAGES, true ) ? $posted_return_page : '';
		$posted_return_type    = 'ran-booster-themes-create' === $valid_return_page ? 'theme' : 'plugin';
		$posted_return_repo    = is_string( $request['return_repository'] ?? null ) ? trim( wp_unslash( $request['return_repository'] ) ) : '';
		$posted_return_connect = is_string( $request['return_connect'] ?? null ) ? wp_unslash( $request['return_connect'] ) : '';
		$posted_return_relink  = is_string( $request['return_relink'] ?? null ) ? wp_unslash( $request['return_relink'] ) : '';
		$valid_return_relink   = '' !== $valid_return_page && PackageConnectionEligibility::is_supported_identifier( $posted_return_type, $posted_return_relink ) ? $posted_return_relink : '';
		$valid_return_connect  = '' !== $valid_return_page && '' === $valid_return_relink && PackageConnectionEligibility::is_supported_identifier( $posted_return_type, $posted_return_connect ) ? $posted_return_connect : '';
		$form                  = array(
			'open'              => true,
			'draft'             => true,
			'configuration'     => array(),
			'self_destruct'     => '1' === ( $request['self_destruct'] ?? null ),
			'require_secret'    => '1' === ( $request['require_secret'] ?? null ),
			'return_page'       => $valid_return_page,
			'return_repository' => '' !== $posted_return_repo && PackageConnectionEligibility::is_supported_repository( $posted_return_repo ) ? $posted_return_repo : '',
			'return_connect'    => $valid_return_connect,
			'return_relink'     => $valid_return_relink,
		);
		foreach ( array( 'id', 'label', 'kind', 'expires_on' ) as $key ) {
			$form[ $key ] = is_string( $request[ $key ] ?? null ) ? sanitize_text_field( wp_unslash( $request[ $key ] ) ) : '';
		}
		$configuration = is_array( $request['configuration'] ?? null ) ? $request['configuration'] : array();
		foreach ( $provider['credential_kinds'] ?? array() as $kind ) {
			if ( $kind['code'] !== $form['kind'] ) {
				continue;
			}
			foreach ( $kind['fields'] as $field ) {
				$value = $configuration[ $field['key'] ] ?? '';
				if ( 'url' === ( $field['type'] ?? '' ) ) {
					$form['configuration'][ $field['key'] ] = is_string( $value )
						? ProviderProfileAdminController::sanitize_draft_url_field( wp_unslash( $value ) )
						: '';
				} else {
					$form['configuration'][ $field['key'] ] = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
				}
			}
		}

		return $form;
	}

	/** @param array<string, mixed> $query */
	private static function query_text( array $query, string $key ): string {
		return isset( $query[ $key ] ) && is_string( $query[ $key ] )
			? sanitize_text_field( wp_unslash( $query[ $key ] ) )
			: '';
	}

	/** @param array<string, mixed> $query */
	private static function query_key( array $query, string $key, string $fallback = '' ): string {
		return isset( $query[ $key ] ) && is_string( $query[ $key ] )
			? sanitize_key( wp_unslash( $query[ $key ] ) )
			: $fallback;
	}

	/** @return array<string, mixed> */
	private static function get_query(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation and presentation query state; mutations verify their own nonces.
		return $_GET;
	}

	/** @return array<string, mixed> */
	private static function get_post(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only presentation draft state; mutations verify their own nonces.
		return $_POST;
	}
}
