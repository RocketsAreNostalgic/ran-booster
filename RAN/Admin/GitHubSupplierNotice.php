<?php
/**
 * Announces GitHub supplier changes, persistent bundled-module load failures, and active provider conflicts.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\AdminNotice;
use RAN\RepositoryProvider\ProviderRegistry;
use WeakReference;

/**
 * Announces one-shot GitHub supplier transitions, persistent bundled-module failures, and active non-GitHub provider conflicts to administrators.
 *
 * The option holds only the last external GitHub supplier transition an administrator
 * was shown. It is per site, because providers register per request from the plugins
 * active on that site. It carries no approval: the supplier is already in effect.
 * Bundled GitHub module load failures and non-GitHub conflict warnings are stateless
 * and persist on every scoped admin load while the failure or conflict remains active.
 */
final class GitHubSupplierNotice {
	public const string OPTION = 'ran_booster_github_supplier_shown';

	/** @var WeakReference<ProviderRegistry>|null */
	private static ?WeakReference $observed_providers = null;

	public function __construct( private ProviderRegistry $providers ) {
		self::$observed_providers = WeakReference::create( $providers );
	}

	/** @internal Whether the active request's ProviderRegistry recorded a bundled GitHub load failure. */
	public static function bundled_failure_active(): bool {
		$providers = self::$observed_providers?->get();

		return $providers instanceof ProviderRegistry && $providers->bundled_github_failed();
	}

	/**
	 * @internal Escaped HTML recovery guidance when Booster's bundled GitHub module failed to load.
	 */
	public static function bundled_failure_html(
		?string $troubleshooting_url = null,
		?string $lead = null,
		?string $plugins_url = null,
		bool $include_troubleshooting_links = true
	): string {
		$lead_text        = $lead ?? __( "GitHub is unavailable because Booster's GitHub module could not load.", 'ran-booster' );
		$safe_plugins_url = null !== $plugins_url ? self::escaped_url( $plugins_url ) : self::plugins_url( 'RAN Booster' );
		$plugins_open     = null !== $safe_plugins_url ? '<a href="' . $safe_plugins_url . '">' : '';
		$plugins_close    = null !== $safe_plugins_url ? '</a>' : '';
		$reinstall        = sprintf(
			/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing; 3: composer install command wrapped in code tags; 4: vendor directory wrapped in code tags. */
			esc_html( __( 'Reinstall RAN Booster from a published release archive in %1$sWordPress → Plugins%2$s, or run %3$s to update %4$s in a source checkout, so its bundled GitHub module matches this version of Booster.', 'ran-booster' ) ),
			$plugins_open,
			$plugins_close,
			'<code>composer install</code>',
			'<code>vendor/</code>'
		);

		$installation_url = $include_troubleshooting_links && null !== $troubleshooting_url
			? self::escaped_url( self::with_query_param( $troubleshooting_url, 'panel', 'installation' ) )
			: null;
		$report_url       = $include_troubleshooting_links && null !== $troubleshooting_url
			? self::escaped_url( self::with_query_param( $troubleshooting_url, 'panel', 'support-report' ) )
			: null;
		if ( null === $installation_url || null === $report_url ) {
			return esc_html( $lead_text ) . ' ' . $reinstall;
		}

		return esc_html( $lead_text ) . ' ' . $reinstall . ' ' . sprintf(
			/* translators: 1: opening link tag to Troubleshooting Installation; 2: closing link tag; 3: opening link tag to Diagnostic report; 4: closing link tag. */
			esc_html( __( 'Review %1$sTroubleshooting → Installation%2$s or generate a %3$sDiagnostic report%4$s for details.', 'ran-booster' ) ),
			'<a href="' . $installation_url . '">',
			'</a>',
			'<a href="' . $report_url . '">',
			'</a>'
		);
	}

	/**
	 * @internal Escaped HTML recovery guidance for this registry's active GitHub load failure or conflict, or null when GitHub is available.
	 */
	public function recovery_html(
		?string $lead = null,
		?string $troubleshooting_url = null,
		?string $plugins_url = null,
		bool $include_troubleshooting_links = true
	): ?string {
		return self::recovery_html_for( $this->providers, $lead, $troubleshooting_url, $plugins_url, $include_troubleshooting_links );
	}

	/**
	 * @internal Escaped HTML recovery guidance for the active request's observed GitHub load failure or conflict, or null when none is active.
	 */
	public static function active_recovery_html(
		?string $lead = null,
		?string $troubleshooting_url = null,
		?string $plugins_url = null,
		bool $include_troubleshooting_links = true
	): ?string {
		$providers = self::$observed_providers?->get();

		return $providers instanceof ProviderRegistry
			? self::recovery_html_for( $providers, $lead, $troubleshooting_url, $plugins_url, $include_troubleshooting_links )
			: null;
	}

	/** The supplying plugin's name while a plugin supplies GitHub, otherwise null. */
	public function supplier_name(): ?string {
		$supplier = $this->providers->github_supplier();
		return null === $supplier || in_array( $supplier, array( ProviderRegistry::GITHUB_BUNDLED, ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true )
			? null
			: self::plugin_name( $supplier );
	}

	/** Plain-text summary naming who supplies GitHub and recovery guidance when unavailable, or null while the bundled module does. */
	public function sentence(): ?string {
		$resolved_names = array_values( array_filter( array_map( self::plugin_name( ... ), $this->providers->github_claimants() ), static fn ( string $name ): bool => '' !== $name ) );
		$names          = implode( ', ', $resolved_names );
		return match ( $this->providers->github_supplier() ) {
			null => $this->providers->bundled_github_failed()
				? __( "GitHub is unavailable because Booster's GitHub module could not load. Reinstall RAN Booster from a published release archive in WordPress → Plugins, or run composer install to update vendor/ in a source checkout, so its bundled GitHub module matches this version of Booster.", 'ran-booster' )
				: null,
			ProviderRegistry::GITHUB_BUNDLED => null,
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED => '' === $names
				? __( "GitHub is unavailable because the plugin that provides it could not load. Deactivate or update that plugin in WordPress → Plugins so Booster's built-in GitHub module can resume.", 'ran-booster' )
				/* translators: %s: plugin name. */
				: sprintf( __( "GitHub is unavailable because %s could not load. Deactivate or update it in WordPress → Plugins so Booster's built-in GitHub module can resume.", 'ran-booster' ), $names ),
			ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT => count( $resolved_names ) < 2
				? __( "GitHub is unavailable because more than one plugin provides it. Deactivate or update the conflicting plugins in WordPress → Plugins so Booster's built-in GitHub module can resume.", 'ran-booster' )
				/* translators: %s: comma-separated plugin names. */
				: sprintf( __( "GitHub is unavailable because more than one plugin provides it: %s. Deactivate or update them in WordPress → Plugins so Booster's built-in GitHub module can resume.", 'ran-booster' ), $names ),
			/* translators: %s: plugin name. */
			default => sprintf( __( 'GitHub is provided by %s.', 'ran-booster' ), (string) $this->supplier_name() ),
		};
	}

	/**
	 * One sentence naming a conflicted non-GitHub provider and its claimants, or null when no conflict exists.
	 */
	public function conflict_sentence( string $provider_code ): ?string {
		$conflicts = $this->providers->conflicted_providers();
		if ( ! array_key_exists( $provider_code, $conflicts ) ) {
			return null;
		}
		$claimants = $conflicts[ $provider_code ];
		if ( count( $claimants ) < 2 ) {
			return sprintf(
				/* translators: %s: provider code. */
				__( 'Provider "%s" is unavailable because more than one plugin provides it.', 'ran-booster' ),
				$provider_code
			);
		}
		$names = implode( ', ', array_map( self::plugin_name( ... ), $claimants ) );
		return sprintf(
			/* translators: 1: provider code, 2: comma-separated plugin names. */
			__( 'Provider "%1$s" is unavailable because more than one plugin provides it: %2$s.', 'ran-booster' ),
			$provider_code,
			$names
		);
	}

	/** Whether this request will render a bundled-failure, supplier-change, or provider-conflict notice, without consuming the one-shot option. */
	public function should_render(): bool {
		if ( ! $this->can_render() ) {
			return false;
		}

		return $this->providers->bundled_github_failed()
			|| null !== $this->pending_supplier()
			|| array() !== $this->providers->conflicted_providers();
	}

	/**
	 * Print persistent bundled-module failure warnings, one-shot GitHub supplier transitions, and active non-GitHub provider conflicts on scoped admin screens.
	 */
	public function render(): void {
		if ( ! $this->can_render() ) {
			return;
		}
		if ( $this->providers->bundled_github_failed() ) {
			$this->print_notice_html( 'warning', self::bundled_failure_html( self::troubleshooting_url() ) );
		}
		$supplier = $this->pending_supplier();
		if ( null !== $supplier ) {
			$intent = in_array( $supplier, array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true ) ? 'warning' : 'info';
			if ( 'warning' === $intent ) {
				$this->print_notice_html( $intent, self::supersede_failure_html( $supplier, $this->providers->github_claimants() ) );
			} else {
				$this->print_notice( $intent, $this->sentence() ?? __( 'GitHub is provided by Booster again.', 'ran-booster' ) );
			}
			if ( ProviderRegistry::GITHUB_BUNDLED === $supplier ) {
				delete_option( self::OPTION );
			} else {
				update_option( self::OPTION, $supplier, false );
			}
		}
		foreach ( array_keys( $this->providers->conflicted_providers() ) as $provider_code ) {
			$message = $this->conflict_sentence( $provider_code );
			if ( null !== $message ) {
				$this->print_notice( 'warning', $message );
			}
		}
	}

	private function print_notice( string $intent, string $message ): void {
		AdminNotice::print_text(
			$intent,
			$message,
			array(
				'inline' => BoosterNoticeScope::is_booster_screen(),
				'global' => true,
			)
		);
	}

	private function print_notice_html( string $intent, string $html ): void {
		AdminNotice::print(
			$intent,
			'<p>' . $html . '</p>',
			array(
				'inline' => BoosterNoticeScope::is_booster_screen(),
				'global' => true,
			)
		);
	}

	private static function recovery_html_for(
		ProviderRegistry $providers,
		?string $lead = null,
		?string $troubleshooting_url = null,
		?string $plugins_url = null,
		bool $include_troubleshooting_links = true
	): ?string {
		if ( $providers->bundled_github_failed() ) {
			return self::bundled_failure_html(
				$troubleshooting_url ?? self::troubleshooting_url(),
				$lead,
				$plugins_url,
				$include_troubleshooting_links
			);
		}
		$supplier = $providers->github_supplier();
		if ( in_array( $supplier, array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true ) ) {
			return self::supersede_failure_html( $supplier, $providers->github_claimants(), $plugins_url );
		}

		return null;
	}

	/** @param list<string> $claimants */
	private static function supersede_failure_html( string $supplier, array $claimants, ?string $plugins_url = null ): string {
		$resolved_names = array_values( array_filter( array_map( self::plugin_name( ... ), $claimants ), static fn ( string $name ): bool => '' !== $name ) );
		$names          = implode( ', ', $resolved_names );
		$safe_plugins   = null !== $plugins_url ? self::escaped_url( $plugins_url ) : self::plugins_url();
		$link_open      = null !== $safe_plugins ? '<a href="' . $safe_plugins . '">' : '';
		$link_close     = null !== $safe_plugins ? '</a>' : '';

		return match ( true ) {
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED === $supplier && '' === $names => sprintf(
				/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( "GitHub is unavailable because the plugin that provides it could not load. Deactivate or update that plugin in %1\$sWordPress → Plugins%2\$s so Booster's built-in GitHub module can resume.", 'ran-booster' ) ),
				$link_open,
				$link_close
			),
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED === $supplier => sprintf(
				/* translators: 1: plugin name; 2: opening link tag to WordPress Plugins, or nothing; 3: closing link tag, or nothing. */
				esc_html( __( "GitHub is unavailable because %1\$s could not load. Deactivate or update it in %2\$sWordPress → Plugins%3\$s so Booster's built-in GitHub module can resume.", 'ran-booster' ) ),
				esc_html( $names ),
				$link_open,
				$link_close
			),
			count( $resolved_names ) < 2 => sprintf(
				/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( "GitHub is unavailable because more than one plugin provides it. Deactivate or update the conflicting plugins in %1\$sWordPress → Plugins%2\$s so Booster's built-in GitHub module can resume.", 'ran-booster' ) ),
				$link_open,
				$link_close
			),
			default => sprintf(
				/* translators: 1: comma-separated plugin names; 2: opening link tag to WordPress Plugins, or nothing; 3: closing link tag, or nothing. */
				esc_html( __( "GitHub is unavailable because more than one plugin provides it: %1\$s. Deactivate or update them in %2\$sWordPress → Plugins%3\$s so Booster's built-in GitHub module can resume.", 'ran-booster' ) ),
				esc_html( $names ),
				$link_open,
				$link_close
			),
		};
	}

	private static function troubleshooting_url(): ?string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$base = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'network_admin_url' )
			? network_admin_url( 'admin.php' )
			: ( function_exists( 'admin_url' ) ? admin_url( 'admin.php' ) : '' );

		return '' !== trim( $base ) ? $base . '?page=ran-booster&tab=troubleshooting' : null;
	}

	private static function plugins_url( ?string $search = null ): ?string {
		$path         = null !== $search && '' !== $search ? 'plugins.php?s=' . rawurlencode( $search ) : 'plugins.php';
		$is_multisite = function_exists( 'is_multisite' ) && is_multisite();
		if ( $is_multisite && current_user_can( 'manage_network_plugins' ) && function_exists( 'network_admin_url' ) ) {
			return self::escaped_url( network_admin_url( $path ) );
		}
		if ( current_user_can( 'activate_plugins' ) && function_exists( 'admin_url' ) ) {
			return self::escaped_url( admin_url( $path ) );
		}

		return null;
	}

	private static function with_query_param( string $url, string $param, string $value ): string {
		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return '';
		}
		if ( function_exists( 'add_query_arg' ) ) {
			return add_query_arg( $param, $value, $trimmed );
		}

		return $trimmed . ( str_contains( $trimmed, '?' ) ? '&' : '?' ) . rawurlencode( $param ) . '=' . rawurlencode( $value );
	}

	private static function escaped_url( string $url ): ?string {
		$trimmed = trim( $url );
		if ( '' === $trimmed || ! function_exists( 'esc_url' ) ) {
			return null;
		}
		$escaped = esc_url( $trimmed );
		if ( '' === $escaped ) {
			return null;
		}

		return str_starts_with( $escaped, '/' ) || 1 === preg_match( '/\Ahttps?:\/\//i', $escaped )
			? $escaped
			: null;
	}

	private function can_render(): bool {
		return ! ( function_exists( 'is_network_admin' ) && is_network_admin() )
			&& current_user_can( 'manage_options' )
			&& current_user_can( 'activate_plugins' )
			&& BoosterNoticeScope::allows();
	}

	/** Return the supplier awaiting display on this request without mutating option state. */
	private function pending_supplier(): ?string {
		$supplier = $this->providers->github_supplier();
		if ( null === $supplier ) {
			return null;
		}
		$shown = get_option( self::OPTION, ProviderRegistry::GITHUB_BUNDLED );

		return $shown === $supplier ? null : $supplier;
	}

	/** The plugin's sanitized display name from its header, or its validated directory slug when unavailable. */
	private static function plugin_name( string $directory ): string {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $directory ) ) {
			return '';
		}
		foreach ( function_exists( 'get_plugins' ) ? get_plugins() : array() as $basename => $data ) {
			if ( str_starts_with( $basename, $directory . '/' ) && is_string( $data['Name'] ?? null ) ) {
				$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $data['Name'] ) );
				if ( '' !== $name ) {
					return $name;
				}
			}
		}
		return $directory;
	}
}
