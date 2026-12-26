<?php
/**
 * Provider tab and authorized Credentials link builders for admin notices and views.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Secrets\CredentialAuthority;
use Closure;
use RAN\Deployment\PackageMutationGuard;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;

/**
 * Builds links to a provider's admin tab, falling back to Overview when that tab
 * is not available (unregistered provider), so no notice
 * links into the not-found result.
 */
final class ProviderTabLinks {

	private ?AdminTabRegistry $tabs = null;

	/**
	 * @param Closure():AdminTabRegistry $tabs_factory Lazy tab registry.
	 */
	public function __construct( private readonly Closure $tabs_factory ) {
	}

	public function available( string $code ): bool {
		$this->tabs ??= ( $this->tabs_factory )();
		return null !== $this->tabs->find( $code );
	}

	/**
	 * @param string $base_url Absolute admin.php URL for the current admin scope.
	 * @param string $query Additional query string beginning with an ampersand, dropped with the fallback.
	 */
	public function url( string $base_url, string $code, string $query = '' ): string {
		return $this->available( $code )
			? $base_url . '?page=ran-booster&tab=' . rawurlencode( $code ) . $query
			: $base_url . '?page=ran-booster&tab=overview';
	}

	/** Plain link when no helper is wired (isolated construction). */
	public static function link( ?self $links, string $base_url, string $code, string $query = '' ): string {
		return null !== $links
			? $links->url( $base_url, $code, $query )
			: $base_url . '?page=ran-booster&tab=' . rawurlencode( $code ) . $query;
	}

	/**
	 * The one anonymous rate-limit hint, shared by every release lookup surface. The link goes to the
	 * provider page's Public repository lookup card, or falls back to Booster Overview with an accurate
	 * Overview label when that provider page is unavailable.
	 *
	 * @return array{text:string,link:string,url:string}
	 */
	public static function lookup_hint( ?self $links, string $base_url, string $code ): array {
		$available = null === $links || $links->available( $code );

		return array(
			'text' => __( 'A dedicated lookup credential helps avoid rate limits.', 'ran-booster' ),
			'link' => $available
				? __( 'Choose a lookup credential', 'ran-booster' )
				: __( 'Open Booster Overview', 'ran-booster' ),
			'url'  => self::link( $links, $base_url, $code, '#ran-booster-public-lookup-profile-region' ),
		);
	}

	/**
	 * Build a multisite-safe provider Credentials link when the current user holds credential authority.
	 *
	 * Returns null when the user lacks CredentialAuthority::held() or the provider code is invalid,
	 * so unauthorized users never receive credential IDs or links to inaccessible controls.
	 *
	 * @return array{url:string,label:string}|null
	 */
	public static function credential_link(
		?self $links,
		string $provider_code,
		?string $credential_id = null,
		?string $label = null
	): ?array {
		if ( '' === $provider_code || ! CredentialAuthority::held() ) {
			return null;
		}
		try {
			$normalized_provider = ProviderCode::parse( $provider_code )->value;
		} catch ( InvalidProviderCode ) {
			return null;
		}
		$base_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$query    = '&view=credentials';
		$trimmed  = null === $credential_id ? '' : trim( $credential_id );
		if ( '' !== $trimmed
			&& strlen( $trimmed ) <= 191
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $trimmed )
			&& ! PackageMutationGuard::file_mods_disabled() ) {
			$query .= '&replace_credential=' . rawurlencode( $trimmed );
		}

		return array(
			'url'   => self::link( $links, $base_url, $normalized_provider, $query ),
			'label' => null !== $label && '' !== $label ? $label : __( 'Check saved credentials', 'ran-booster' ),
		);
	}

	/**
	 * Format an escaped status/error message followed by an authorized Credentials anchor when present.
	 *
	 * Re-checks CredentialAuthority::held() at render time so unauthorized views always stay plain text.
	 */
	public static function message_with_credential_link_html( string $message, mixed $credential_link ): string {
		if ( '' === $message ) {
			return '';
		}
		$html = esc_html( $message );
		if ( ! CredentialAuthority::held() || ! is_array( $credential_link ) ) {
			return $html;
		}
		$url   = is_string( $credential_link['url'] ?? null ) ? trim( $credential_link['url'] ) : '';
		$label = is_string( $credential_link['label'] ?? null ) ? trim( $credential_link['label'] ) : '';
		if ( '' === $url || '' === $label || 1 !== preg_match( '#\Ahttps?://#i', $url ) ) {
			return $html;
		}
		$safe_url = esc_url( $url, array( 'http', 'https' ) );
		if ( '' === $safe_url ) {
			return $html;
		}

		return $html . ' <a href="' . $safe_url . '">' . esc_html( $label ) . '</a>';
	}
}
