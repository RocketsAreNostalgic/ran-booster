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
	public static function bundled_failure_html( ?string $troubleshooting_url = null, ?string $lead = null ): string {
		$lead_text = $lead ?? __( "GitHub is unavailable because Booster's GitHub module could not load.", 'ran-booster' );
		$code      = '<code>composer install</code>';
		$safe_url  = null !== $troubleshooting_url ? self::escaped_url( $troubleshooting_url ) : null;
		if ( null === $safe_url ) {
			return esc_html( $lead_text ) . ' ' . sprintf(
				/* translators: %s: composer install command wrapped in code tags. */
				esc_html( __( 'Reinstall RAN Booster from a published release ZIP, or run %s in a source checkout, so its bundled GitHub module matches this version of Booster.', 'ran-booster' ) ),
				$code
			);
		}

		return esc_html( $lead_text ) . ' ' . sprintf(
			/* translators: 1: composer install command wrapped in code tags; 2: opening link tag to Troubleshooting; 3: closing link tag. */
			esc_html( __( 'Reinstall RAN Booster from a published release ZIP, or run %1$s in a source checkout, so its bundled GitHub module matches this version of Booster. Review %2$sTroubleshooting%3$s for installation details.', 'ran-booster' ) ),
			$code,
			'<a href="' . $safe_url . '">',
			'</a>'
		);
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
		$claimants = $this->providers->github_claimants();
		$names     = implode( ', ', array_map( self::plugin_name( ... ), $claimants ) );
		return match ( $this->providers->github_supplier() ) {
			null => $this->providers->bundled_github_failed()
				? __( "GitHub is unavailable because Booster's GitHub module could not load. Reinstall RAN Booster from a published release ZIP, or run composer install in a source checkout, so its bundled GitHub module matches this version of Booster.", 'ran-booster' )
				: null,
			ProviderRegistry::GITHUB_BUNDLED => null,
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED => '' === $names
				? __( 'GitHub is unavailable because the plugin that provides it could not load. Deactivate or update that plugin in WordPress → Plugins.', 'ran-booster' )
				/* translators: %s: plugin name. */
				: sprintf( __( 'GitHub is unavailable because %s could not load. Deactivate or update it in WordPress → Plugins.', 'ran-booster' ), $names ),
			ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT => count( $claimants ) < 2
				? __( 'GitHub is unavailable because more than one plugin provides it. Deactivate or update the conflicting plugins in WordPress → Plugins.', 'ran-booster' )
				/* translators: %s: comma-separated plugin names. */
				: sprintf( __( 'GitHub is unavailable because more than one plugin provides it: %s. Deactivate or update them in WordPress → Plugins.', 'ran-booster' ), $names ),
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
			$this->print_notice_html( 'warning', self::bundled_failure_html( $this->troubleshooting_url() ) );
		}
		$supplier = $this->pending_supplier();
		if ( null !== $supplier ) {
			$intent = in_array( $supplier, array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true ) ? 'warning' : 'info';
			if ( 'warning' === $intent ) {
				$this->print_notice_html( $intent, $this->supersede_failure_html( $supplier ) );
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

	private function supersede_failure_html( string $supplier ): string {
		$claimants   = $this->providers->github_claimants();
		$names       = implode( ', ', array_map( self::plugin_name( ... ), $claimants ) );
		$plugins_url = $this->plugins_url();
		$link_open   = null !== $plugins_url ? '<a href="' . $plugins_url . '">' : '';
		$link_close  = null !== $plugins_url ? '</a>' : '';

		return match ( true ) {
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED === $supplier && '' === $names => sprintf(
				/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'GitHub is unavailable because the plugin that provides it could not load. Deactivate or update that plugin in %1$sWordPress → Plugins%2$s.', 'ran-booster' ) ),
				$link_open,
				$link_close
			),
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED === $supplier => sprintf(
				/* translators: 1: plugin name; 2: opening link tag to WordPress Plugins, or nothing; 3: closing link tag, or nothing. */
				esc_html( __( 'GitHub is unavailable because %1$s could not load. Deactivate or update it in %2$sWordPress → Plugins%3$s.', 'ran-booster' ) ),
				esc_html( $names ),
				$link_open,
				$link_close
			),
			count( $claimants ) < 2 => sprintf(
				/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'GitHub is unavailable because more than one plugin provides it. Deactivate or update the conflicting plugins in %1$sWordPress → Plugins%2$s.', 'ran-booster' ) ),
				$link_open,
				$link_close
			),
			default => sprintf(
				/* translators: 1: comma-separated plugin names; 2: opening link tag to WordPress Plugins, or nothing; 3: closing link tag, or nothing. */
				esc_html( __( 'GitHub is unavailable because more than one plugin provides it: %1$s. Deactivate or update them in %2$sWordPress → Plugins%3$s.', 'ran-booster' ) ),
				esc_html( $names ),
				$link_open,
				$link_close
			),
		};
	}

	private function troubleshooting_url(): ?string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$base = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'network_admin_url' )
			? network_admin_url( 'admin.php' )
			: ( function_exists( 'admin_url' ) ? admin_url( 'admin.php' ) : '' );

		return '' !== trim( $base ) ? $base . '?page=ran-booster&tab=troubleshooting' : null;
	}

	private function plugins_url(): ?string {
		$is_multisite = function_exists( 'is_multisite' ) && is_multisite();
		if ( $is_multisite && current_user_can( 'manage_network_plugins' ) && function_exists( 'network_admin_url' ) ) {
			return self::escaped_url( network_admin_url( 'plugins.php' ) );
		}
		if ( current_user_can( 'activate_plugins' ) && function_exists( 'admin_url' ) ) {
			return self::escaped_url( admin_url( 'plugins.php' ) );
		}

		return null;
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

	/** The plugin's name from its header, or its directory name when that is unavailable. */
	private static function plugin_name( string $directory ): string {
		foreach ( function_exists( 'get_plugins' ) ? get_plugins() : array() as $basename => $data ) {
			if ( str_starts_with( $basename, $directory . '/' ) && is_string( $data['Name'] ?? null ) && '' !== trim( $data['Name'] ) ) {
				return $data['Name'];
			}
		}
		return $directory;
	}
}
