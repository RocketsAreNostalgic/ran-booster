<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\NoticeIcon;
use RAN\RepositoryProvider\ProviderRegistry;

/**
 * Announces one-shot GitHub supplier changes and active non-GitHub provider conflicts to administrators.
 *
 * The option holds only the last GitHub supplier an administrator was shown. It is per
 * site, because providers register per request from the plugins active on that
 * site. It carries no approval: the supplier is already in effect. Non-GitHub
 * conflict warnings are stateless and persist while the conflict remains active.
 */
final class GitHubSupplierNotice {
	public const string OPTION = 'ran_booster_github_supplier_shown';

	public function __construct( private ProviderRegistry $providers ) {
	}

	/** The supplying plugin's name while a plugin supplies GitHub, otherwise null. */
	public function supplier_name(): ?string {
		$supplier = $this->providers->github_supplier();
		return null === $supplier || in_array( $supplier, array( ProviderRegistry::GITHUB_BUNDLED, ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true )
			? null
			: self::plugin_name( $supplier );
	}

	/** One sentence naming who supplies GitHub, or null while the bundled module does. */
	public function sentence(): ?string {
		$claimants = $this->providers->github_claimants();
		$names     = implode( ', ', array_map( self::plugin_name( ... ), $claimants ) );
		return match ( $this->providers->github_supplier() ) {
			null => $this->providers->bundled_github_failed() ? __( "GitHub is unavailable because Booster's GitHub module could not load.", 'ran-booster' ) : null,
			ProviderRegistry::GITHUB_BUNDLED => null,
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED => '' === $names
				? __( 'GitHub is unavailable because the plugin that provides it could not load.', 'ran-booster' )
				/* translators: %s: plugin name. */
				: sprintf( __( 'GitHub is unavailable because %s could not load.', 'ran-booster' ), $names ),
			ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT => count( $claimants ) < 2
				? __( 'GitHub is unavailable because more than one plugin provides it.', 'ran-booster' )
				/* translators: %s: comma-separated plugin names. */
				: sprintf( __( 'GitHub is unavailable because more than one plugin provides it: %s.', 'ran-booster' ), $names ),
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

	/** Whether this request will render a supplier-change or provider-conflict notice, without consuming the one-shot option. */
	public function should_render(): bool {
		if ( ! $this->can_render() ) {
			return false;
		}

		return null !== $this->pending_supplier() || array() !== $this->providers->conflicted_providers();
	}

	/**
	 * Print GitHub supplier transition notices and active non-GitHub provider conflict notices on scoped admin screens.
	 */
	public function render(): void {
		if ( ! $this->can_render() ) {
			return;
		}
		$supplier = $this->pending_supplier();
		if ( null !== $supplier ) {
			$intent = in_array( $supplier, array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true ) ? 'warning' : 'info';
			$this->print_notice( $intent, $this->sentence() ?? __( 'GitHub is provided by Booster again.', 'ran-booster' ) );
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
		?>
		<div class="notice notice-<?php echo esc_attr( $intent ); ?><?php echo BoosterNoticeScope::is_booster_screen() ? ' inline' : ''; ?> ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $intent ); ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $intent ); ?>" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><?php echo esc_html( $message ); ?></p>
		</div><?php NoticeIcon::print_intent( $intent ); ?></div>
		<?php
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
