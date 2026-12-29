<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Transporter screen view for Blueprint export, import review, apply, and migration flows.
 *
 * @var list<array<string, mixed>> $portability_export_rows
 * @var list<array<string, mixed>> $portability_review_rows
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$portability_review_rows                    = is_array( $portability_review_rows ?? null ) ? $portability_review_rows : array();
$portability_export_rows                    = is_array( $portability_export_rows ?? null ) ? $portability_export_rows : array();
$portability_export_unavailable             = true === ( $portability_export_unavailable ?? false );
$portability_export_credential_groups       = is_array( $portability_export_credential_groups ?? null ) ? $portability_export_credential_groups : array();
$portability_export_credentials_unavailable = true === ( $portability_export_credentials_unavailable ?? false );
$portability_native_review_html             = is_string( $portability_native_review_html ?? null ) ? $portability_native_review_html : '';
$portability_native_review_rows             = is_array( $portability_native_review_rows ?? null ) ? $portability_native_review_rows : array();
$portability_native_review_lookups          = is_array( $portability_native_review_lookups ?? null ) ? $portability_native_review_lookups : array();
$portability_native_preview_message         = is_string( $portability_native_preview_message ?? null ) ? $portability_native_preview_message : '';
$portability_native_preview_error           = is_string( $portability_native_preview_error ?? null ) ? $portability_native_preview_error : '';
$portability_native_apply_results           = is_array( $portability_native_apply_results ?? null ) ? $portability_native_apply_results : array();
$portability_native_apply_error             = is_string( $portability_native_apply_error ?? null ) ? $portability_native_apply_error : '';
$portability_has_native_review              = '' !== $portability_native_review_html;
$portability_has_native_import_state        = $portability_has_native_review
	|| '' !== $portability_native_preview_message
	|| '' !== $portability_native_preview_error
	|| array() !== $portability_native_apply_results
	|| '' !== $portability_native_apply_error;
$portability_native_apply_ready             = $portability_has_native_review && (
	array() !== $portability_native_review_lookups
	|| array() !== array_filter(
		$portability_native_review_rows,
		static fn ( mixed $row ): bool => is_array( $row )
			&& (
				true === ( $row['credential_recovery'] ?? false )
				|| 'install' === ( $row['action'] ?? null )
				|| ( 'adopt' === ( $row['action'] ?? null ) && '' === ( is_string( $row['adopt_unavailable_reason'] ?? null ) ? $row['adopt_unavailable_reason'] : '' ) )
			)
	)
);
$portability_import_url                     = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-transporter#ran-booster-portability-import';
$portability_export_package_count           = count( $portability_export_rows );
/* translators: %s: selected package count and noun. */
$portability_package_only_summary = __( '%s, no repository credentials.', 'ran-booster' );
/* translators: %d: number of selected managed packages. */
$portability_initial_package_count = sprintf( _nx( '%d package', '%d packages', $portability_export_package_count, 'Selected managed packages', 'ran-booster' ), $portability_export_package_count );
$portability_migration             = ( static function (): array {
	// WordPress dispatches each migration hook as usual, but every add-on callback runs in its own buffer and error boundary.
	$claims = array(
		'modes' => array(),
		'flows' => array(),
	);
	$drop   = static function ( string $kind, string $code ): void {
		\RAN\Logging\BoosterLogger::log(
			'portability extension markup dropped',
			array(
				'step'         => 'portability_migration_' . $kind . '_render',
				'outcome_code' => $code,
			)
		);
	};
	// Collect and close the buffers above $level, or null when one may not be removed; a throwing handler propagates.
	$collect = static function ( int $level ): ?string {
		$markup = '';
		while ( ob_get_level() > $level ) {
			$flags = (int) ( ob_get_status()['flags'] ?? 0 );
			if ( 0 === ( $flags & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				if ( 0 !== ( $flags & PHP_OUTPUT_HANDLER_CLEANABLE ) ) {
					ob_clean();
				}
				return null;
			}
			$markup = (string) ob_get_contents() . $markup;
			if ( ! ob_end_clean() ) {
				return null;
			}
		}
		return $markup;
	};
	// Discard the buffers above $level even when their handlers throw, stopping at one that may not be removed.
	$discard = static function ( int $level ) use ( $collect ): void {
		while ( ob_get_level() > $level ) {
			try {
				if ( null === $collect( ob_get_level() - 1 ) ) {
					return;
				}
			} catch ( \Throwable $failure ) {
				unset( $failure );
			}
		}
	};
	// One callback: its output, including buffers it left open, or null when it failed.
	$run = static function ( mixed $listener, array $arguments, string $kind ) use ( $collect, $discard, $drop ): ?string {
		$level  = ob_get_level();
		$markup = null;
		try {
			ob_start();
			if ( is_callable( $listener ) ) {
				call_user_func_array( $listener, $arguments );
			}
			$markup = $collect( $level );
			if ( null === $markup ) {
				$drop( $kind, 'unremovable_buffer' );
			}
		} catch ( \Throwable $failure ) {
			$markup = null;
			\RAN\Logging\BoosterLogger::log_exception( 'portability extension rendering failed', $failure, array( 'step' => 'portability_migration_' . $kind . '_render' ) );
		}
		$discard( $level );
		return $markup;
	};
	foreach ( array(
		'modes' => 'ran_booster_portability_render_migration_modes',
		'flows' => 'ran_booster_portability_render_migration_flows',
	) as $kind => $hook ) {
		$step   = 'portability_migration_' . $kind . '_render';
		$chunks = array();
		// Wrap each registered callback in place, keeping its key so remove_action() still finds it; rewrap after each call to catch late additions.
		$wrap = static function () use ( $hook, $kind, &$chunks, $run, &$wrap ): void {
			$listeners = $GLOBALS['wp_filter'][ $hook ] ?? null;
			foreach ( $listeners instanceof \WP_Hook ? $listeners->callbacks : array() as $priority => $entries ) {
				foreach ( (array) $entries as $key => $entry ) {
					if ( ! $listeners instanceof \WP_Hook || ! is_array( $entry ) || array_key_exists( 'ran_booster_listener', $entry ) ) {
						continue;
					}
					$listener = $entry['function'] ?? null;
					$listeners->callbacks[ $priority ][ $key ]['ran_booster_listener'] = $listener;
					$listeners->callbacks[ $priority ][ $key ]['function']             = static function ( mixed ...$arguments ) use ( $listener, $kind, &$chunks, $run, &$wrap ): void {
						$chunks[] = $run( $listener, $arguments, $kind );
						$wrap();
					};
				}
			}
		};
		// WordPress runs the "all" hook before it reads any priority of $hook, so wrapping last there also catches callbacks "all" adds.
		$last  = static function ( mixed $tag ) use ( $hook, $wrap ): void {
			if ( $hook === $tag ) {
				$wrap();
			}
		};
		$level = ob_get_level();
		ob_start(); // Anything printed outside a callback's own buffer is discarded.
		try {
			$wrap();
			add_action( 'all', $last, PHP_INT_MAX );
			/** @var 'ran_booster_portability_render_migration_modes'|'ran_booster_portability_render_migration_flows' $hook The literal map above supplies these hooks. */
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The literal map above supplies both ran_booster_portability_* extension hooks.
		} catch ( \Throwable $failure ) {
			\RAN\Logging\BoosterLogger::log_exception( 'portability extension rendering failed', $failure, array( 'step' => $step ) );
		} finally {
			$listeners = $GLOBALS['wp_filter'][ $hook ] ?? null;
			foreach ( $listeners instanceof \WP_Hook ? $listeners->callbacks : array() as $priority => $entries ) {
				foreach ( (array) $entries as $key => $entry ) {
					if ( $listeners instanceof \WP_Hook && is_array( $entry ) && array_key_exists( 'ran_booster_listener', $entry ) ) {
						$listeners->callbacks[ $priority ][ $key ]['function'] = $entry['ran_booster_listener'];
						unset( $listeners->callbacks[ $priority ][ $key ]['ran_booster_listener'] );
					}
				}
			}
			remove_action( 'all', $last, PHP_INT_MAX );
			$discard( $level );
		}
		foreach ( $chunks as $markup ) {
			if ( null === $markup || '' === trim( $markup ) ) {
				continue;
			}
			// A tile has one mode control and no flow; a flow has one flow root and no mode control.
			$found = array(
				'modes' => array(),
				'flows' => array(),
			);
			$ids   = array();
			$tags  = new \WP_HTML_Tag_Processor( $markup );
			while ( $tags->next_tag() ) {
				$id = $tags->get_attribute( 'id' );
				$id = is_string( $id ) && str_starts_with( $id, 'ran-booster-portability-' ) ? substr( $id, 24 ) : null;
				if ( null !== $tags->get_attribute( 'data-portability-mode' ) ) {
					$found['modes'][] = $tags->get_attribute( 'data-portability-mode' );
				}
				if ( $tags->has_class( 'ran-booster-portability__flow' ) ) {
					$found['flows'][] = $id ?? '';
				}
				if ( null !== $id ) {
					$ids[] = $id;
				}
			}
			$name = 1 === count( $found[ $kind ] ) && array() === $found[ 'modes' === $kind ? 'flows' : 'modes' ] && is_string( $found[ $kind ][0] ) ? $found[ $kind ][0] : '';
			// Every Core-namespace ID the add-on prints is its flow root, once, or starts with "<mode>-".
			$stray = array_filter( $ids, static fn ( string $id ): bool => $id !== $name && ! str_starts_with( $id, $name . '-' ) );
			$roots = count( array_keys( $ids, $name, true ) );
			$name  = 1 === preg_match( '/\A[a-z0-9][a-z0-9-]{0,63}\z/', $name ) && array() === $stray && ( 'flows' === $kind ? 1 : 0 ) === $roots ? $name : '';
			// Core's own Transporter IDs begin with these segments, so an add-on mode may not.
			if ( '' !== $name && in_array( explode( '-', $name )[0], array( 'credential', 'credentials', 'export', 'file', 'heading', 'import', 'mode', 'package', 'password', 'review', 'target' ), true ) ) {
				$drop( $kind, 'reserved' );
			} elseif ( '' === $name ) {
				$drop( $kind, 'invalid' );
			} else {
				$claims[ $kind ][ $name ][] = array( $markup, $ids );
			}
		}
	}
	// A mode is a candidate only when exactly one rendered tile and one rendered flow claim its name; any other count drops every half of it.
	$pairs = array();
	foreach ( array_unique( array_merge( array_keys( $claims['modes'] ), array_keys( $claims['flows'] ) ) ) as $name ) {
		$counts = array( count( $claims['modes'][ $name ] ?? array() ), count( $claims['flows'][ $name ] ?? array() ) );
		if ( array( 1, 1 ) === $counts ) {
			$pairs[ $name ] = array(
				'modes' => $claims['modes'][ $name ][0],
				'flows' => $claims['flows'][ $name ][0],
			);
			continue;
		}
		foreach ( $claims as $kind => $by_name ) {
			foreach ( $by_name[ $name ] ?? array() as $dropped ) {
				$drop( $kind, max( $counts ) > 1 ? 'duplicate' : 'unpaired' );
			}
		}
	}
	// Candidates that print the same Core-namespace ID, such as one's flow root nested in another, would break each other, so both drop.
	$ids       = array_map( static fn ( array $pair ): array => array_merge( $pair['modes'][1], $pair['flows'][1] ), $pairs );
	$migration = array(
		'modes' => array(),
		'flows' => array(),
	);
	foreach ( $pairs as $name => $pair ) {
		$clash = array() !== array_intersect( $ids[ $name ], array_merge( ...array_values( array_diff_key( $ids, array( $name => true ) ) ) ) );
		foreach ( $pair as $kind => $claim ) {
			if ( $clash ) {
				$drop( $kind, 'duplicate' );
			} else {
				$migration[ $kind ][ $name ] = $claim[0];
			}
		}
	}
	return $migration;
} )();

$portability_ajax_url = wp_make_link_relative( admin_url( 'admin-ajax.php' ) );

?>
<section class="ran-booster-page-shell ran-booster-portability" aria-labelledby="ran-booster-portability-heading">
	<header class="ran-booster-page-shell__header ran-booster-portability__header ran-booster-identity-header">
		<?php \RAN\Admin\Component\AdminIcon::print_identity_mark( 'transporter' ); ?>
		<div class="ran-booster-identity-header__title-row">
			<h2 id="ran-booster-portability-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Transporter: Booster migration tools', 'ran-booster' ); ?></h2>
		</div>
		<p class="ran-booster-page-heading__description ran-booster-identity-header__meta"><?php esc_html_e( 'Create a Blueprint here or open one from another site.', 'ran-booster' ); ?></p>
	</header>

	<?php
	$portability_http_notice = \RAN\Admin\ProviderSettingsPresenter::insecure_transport_notice( 'transporter' );
	if ( null !== $portability_http_notice ) {
		\RAN\Admin\Component\AdminNotice::print_text(
			'warning',
			$portability_http_notice['message'],
			array(
				'attributes' => array( 'data-ran-booster-http-transport-notice' => $portability_http_notice['mode'] ),
			)
		);
	}
	?>

	<section class="ran-booster-card ran-booster-portability__chooser" data-ran-booster-card="transporter" aria-labelledby="ran-booster-portability-mode-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<h3 id="ran-booster-portability-mode-heading" class="ran-booster-section__title" tabindex="-1"><?php esc_html_e( 'What do you want to do on this site?', 'ran-booster' ); ?></h3>
		<div class="ran-booster-portability__mode-options ran-booster-portability__mode-options--<?php echo array() === $portability_migration['modes'] ? 'native' : 'migration'; ?>">
			<div class="ran-booster-portability__mode-group">
				<button type="button" class="ran-booster-portability__mode hide-if-no-js" data-portability-mode="export" aria-controls="ran-booster-portability-export" aria-expanded="false">
					<span class="ran-booster-portability__mode-icon" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'blueprint-export', '', 24 ); ?></span>
					<span class="ran-booster-portability__mode-text">
						<span class="ran-booster-portability__mode-title"><?php esc_html_e( 'Create a Blueprint', 'ran-booster' ); ?></span>
						<span class="ran-booster-portability__mode-description"><?php esc_html_e( 'Capture the packages Booster manages here.', 'ran-booster' ); ?></span>
					</span>
				</button>
				<a class="ran-booster-portability__mode hide-if-js" href="#ran-booster-portability-export">
					<span class="ran-booster-portability__mode-icon" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'blueprint-export', '', 24 ); ?></span>
					<span class="ran-booster-portability__mode-text">
						<span class="ran-booster-portability__mode-title"><?php esc_html_e( 'Create a Blueprint', 'ran-booster' ); ?></span>
						<span class="ran-booster-portability__mode-description"><?php esc_html_e( 'Capture the packages Booster manages here.', 'ran-booster' ); ?></span>
					</span>
				</a>
				<button type="button" class="ran-booster-portability__mode hide-if-no-js" data-portability-mode="import" aria-controls="ran-booster-portability-import" aria-expanded="false">
					<span class="ran-booster-portability__mode-icon" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'blueprint-import', '', 24 ); ?></span>
					<span class="ran-booster-portability__mode-text">
						<span class="ran-booster-portability__mode-title"><?php esc_html_e( 'Open a Blueprint', 'ran-booster' ); ?></span>
						<span class="ran-booster-portability__mode-description"><?php esc_html_e( 'Review a Blueprint from another site before accepting changes.', 'ran-booster' ); ?></span>
					</span>
				</button>
				<a class="ran-booster-portability__mode hide-if-js" href="#ran-booster-portability-import">
					<span class="ran-booster-portability__mode-icon" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'blueprint-import', '', 24 ); ?></span>
					<span class="ran-booster-portability__mode-text">
						<span class="ran-booster-portability__mode-title"><?php esc_html_e( 'Open a Blueprint', 'ran-booster' ); ?></span>
						<span class="ran-booster-portability__mode-description"><?php esc_html_e( 'Review a Blueprint from another site before accepting changes.', 'ran-booster' ); ?></span>
					</span>
				</a>
			</div>
			<?php if ( array() !== $portability_migration['modes'] ) : ?>
				<div class="ran-booster-portability__mode-group ran-booster-portability__mode-group--migration"><?php echo implode( '', $portability_migration['modes'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Add-ons own and escape their bounded, paired extension markup. ?></div>
			<?php else : ?>
				<a class="ran-booster-portability__mode ran-booster-portability__mode--extensions" href="<?php echo esc_url( ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-extensions' ); ?>">
					<span class="ran-booster-portability__mode-icon" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'extensions', '', 24 ); ?></span>
					<span class="ran-booster-portability__mode-text">
						<span class="ran-booster-portability__mode-title"><?php esc_html_e( 'Browse extensions', 'ran-booster' ); ?></span>
						<span class="ran-booster-portability__mode-description"><?php esc_html_e( 'Extensions add migration from other tools.', 'ran-booster' ); ?></span>
					</span>
				</a>
			<?php endif; ?>
		</div>
	</div></div></section>

	<section class="ran-booster-card ran-booster-portability__flow" data-ran-booster-card="transporter" id="ran-booster-portability-export" aria-labelledby="ran-booster-portability-export-heading" hidden><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content ran-booster-card__content--footed">
		<header class="ran-booster-portability__flow-header ran-booster-popover-anchor">
			<h3 id="ran-booster-portability-export-heading" class="ran-booster-section__title" tabindex="-1"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'blueprint-export', 'ran-booster-icon--muted', 18 ); ?><span><?php esc_html_e( 'Create a Blueprint', 'ran-booster' ); ?></span></span></h3>
			<?php \RAN\Admin\Component\Popover::print( __( 'About Blueprints', 'ran-booster' ), '<p>' . esc_html__( 'Includes managed plugin and theme settings. Optionally add saved credentials.', 'ran-booster' ) . '</p>' ); ?>
		</header>
		<form class="ran-booster-portability__export-form" method="post" action="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" novalidate data-portability-export-form>
			<input type="hidden" name="action" value="ran_booster_export_blueprint">
			<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PortabilityController::EXPORT_NONCE_ACTION, 'nonce' ); ?>
		<div class="ran-booster-portability__export-review">
		<section class="ran-booster-portability__credential-option" aria-labelledby="ran-booster-portability-export-credentials-heading">
			<h4 id="ran-booster-portability-export-credentials-heading" class="ran-booster-portability__subsection-title ran-booster-portability__credentials-title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'key', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Repository credentials', 'ran-booster' ); ?></span></span></h4>
			<p><?php esc_html_e( 'Select only credentials that should be copied. Their permissions have not been assessed.', 'ran-booster' ); ?></p>
			<?php if ( $portability_export_credentials_unavailable ) : ?>
				<?php \RAN\Admin\Component\AdminNotice::print_text( 'warning', __( 'Booster could not load repository credential choices. You can still create a package-only Blueprint.', 'ran-booster' ) ); ?>
			<?php elseif ( array() === $portability_export_credential_groups ) : ?>
				<p class="description"><?php esc_html_e( 'No saved repository credentials are available on this site.', 'ran-booster' ); ?></p>
			<?php else : ?>
				<?php
				$availability_sections = array(
					'available'   => true,
					'unavailable' => false,
				);
				foreach ( $availability_sections as $section_key => $section_available ) :
					$section_credential_count = 0;
					foreach ( $portability_export_credential_groups as $group ) {
						foreach ( (array) ( $group['credentials'] ?? array() ) as $credential ) {
							$section_credential_count += ! empty( $credential['available'] ) === $section_available ? 1 : 0;
						}
					}
					if ( 0 === $section_credential_count ) {
						continue;
					}
					?>
				<div class="ran-booster-portability__credential-availability-group ran-booster-portability__credential-availability-group--<?php echo esc_attr( $section_key ); ?>">
				<div class="ran-booster-portability__credential-groups">
					<?php foreach ( $portability_export_credential_groups as $group_index => $group ) : ?>
						<?php
						$provider_code  = is_string( $group['code'] ?? null ) ? $group['code'] : '';
						$provider_label = is_string( $group['label'] ?? null ) ? $group['label'] : $provider_code;
						$credentials    = is_array( $group['credentials'] ?? null ) ? array_filter( $group['credentials'], static fn ( array $credential ): bool => ! empty( $credential['available'] ) === $section_available ) : array();
						if ( array() === $credentials ) {
							continue;
						}
						?>
					<fieldset class="ran-booster-portability__credential-group">
						<legend class="screen-reader-text"><?php echo esc_html( $provider_label ); ?> <?php esc_html_e( 'credential choices', 'ran-booster' ); ?></legend>
						<ul class="ran-booster-portability__credential-list">
						<?php foreach ( $credentials as $credential_index => $credential ) : ?>
							<?php
							$control_id      = 'ran-booster-portability-export-credential-' . $group_index . '-' . $credential_index;
							$reason_id       = $control_id . '-reason';
							$available       = ! empty( $credential['available'] );
							$lookup          = $available && ! empty( $credential['public_lookup'] );
							$label           = is_string( $credential['label'] ?? null ) && '' !== $credential['label'] ? $credential['label'] : __( 'Unavailable saved credential', 'ran-booster' );
							$kind_label      = is_string( $credential['kind_label'] ?? null ) ? $credential['kind_label'] : '';
							$packages        = is_array( $credential['packages'] ?? null ) ? $credential['packages'] : array();
							$package_count   = count( $packages );
							$package_summary = sprintf(
								/* translators: %d: number of packages using the credential. */
								_n( 'Used by %d package', 'Used by %d packages', $package_count, 'ran-booster' ),
								$package_count
							);
							$package_indexes  = implode( ' ', array_map( static fn ( array $package ): string => (string) ( $package['index'] ?? '' ), $packages ) );
							$description_link = null;
							if ( $available ) {
								$description = __( 'The Git provider permissions for this credential have not been assessed.', 'ran-booster' );
							} elseif ( 'self_destruct' === ( $credential['reason'] ?? null ) ) {
								$destroy_on = is_string( $credential['destroy_on'] ?? null ) ? $credential['destroy_on'] : '';
								/* translators: %s: local automatic-removal date. */
								$description = '' === $destroy_on ? __( 'Booster will automatically remove this saved credential.', 'ran-booster' ) : sprintf( __( 'Booster will automatically remove this saved credential on %s.', 'ran-booster' ), $destroy_on );
							} elseif ( 'unassociated' === ( $credential['reason'] ?? null ) ) {
								$description = __( 'No Booster-managed plugin or theme uses this credential.', 'ran-booster' );
							} elseif ( 'non_canonical' === ( $credential['reason'] ?? null ) ) {
								$description      = __( 'This saved credential needs to be reviewed and re-saved before it can be exported.', 'ran-booster' );
								$description_link = \RAN\Admin\ProviderTabLinks::credential_link(
									null,
									$provider_code,
									null,
									/* translators: %s: Git provider label. */
									sprintf( __( 'Review in %s Credentials', 'ran-booster' ), $provider_label )
								);
							} else {
								$description = 'configuration' === ( $credential['reason'] ?? null ) ? __( 'This credential is supplied by site configuration.', 'ran-booster' ) : __( 'This saved credential no longer exists.', 'ran-booster' );
							}
							?>
							<li class="ran-booster-portability__credential-row ran-booster-portability__credential-card<?php echo $available ? '' : ' ran-booster-portability__credential-card--unavailable'; ?>" data-portability-export-credential-row data-portability-credential-packages="<?php echo esc_attr( $package_indexes ); ?>"<?php echo $lookup ? ' data-portability-credential-lookup' : ''; ?>>
								<label for="<?php echo esc_attr( $control_id ); ?>" class="ran-booster-portability__credential-selection">
									<?php if ( $available ) : ?>
										<input id="<?php echo esc_attr( $control_id ); ?>" type="checkbox" name="credentials[<?php echo esc_attr( $provider_code ); ?>][]" value="<?php echo esc_attr( (string) $credential['id'] ); ?>" data-portability-export-credential aria-describedby="<?php echo esc_attr( $reason_id ); ?>">
									<?php else : ?>
										<input id="<?php echo esc_attr( $control_id ); ?>" type="checkbox" disabled aria-describedby="<?php echo esc_attr( $reason_id ); ?>">
									<?php endif; ?>
									<span class="ran-booster-portability__credential-heading">
										<strong class="ran-booster-portability__credential-name"><?php echo esc_html( $label ); ?></strong>
										<span class="screen-reader-text"><?php esc_html_e( 'Git provider:', 'ran-booster' ); ?> </span>
										<?php
										$portability_provider_extension = isset( $provider_extensions )
											&& is_array( $provider_extensions )
											&& '' !== $provider_code
											&& ( $provider_extensions[ $provider_code ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
											? $provider_extensions[ $provider_code ]
											: null;
										\RAN\Admin\Component\AdminIcon::print_provider( $portability_provider_extension, 'ran-booster-icon--muted', 14, true );
										\RAN\Admin\Component\StatusBadge::print_intent( $provider_label, 'none', array( 'class' => 'ran-booster-portability__credential-provider' ) );
										?>
										<?php if ( '' !== $kind_label ) : ?>
											<span class="screen-reader-text"><?php esc_html_e( 'Credential type:', 'ran-booster' ); ?> </span>
											<?php
											\RAN\Admin\Component\StatusBadge::print_intent( $kind_label, 'none', array( 'class' => 'ran-booster-portability__credential-kind' ) );
											?>
										<?php endif; ?>
										<?php if ( ! $available ) : ?>
											<?php
											\RAN\Admin\Component\StatusBadge::print_intent( __( 'Unavailable for transfer', 'ran-booster' ), 'none' );
											?>
										<?php endif; ?>
									</span>
								</label>
								<?php if ( 0 < $package_count ) : ?>
									<div data-ran-booster-ui-disclosure="transporter-credential-packages" data-ran-booster-ui-disclosure-density="compact">
									<details data-ran-booster-ui-disclosure-fallback class="ran-booster-portability__credential-packages ran-booster-disclosure">
										<summary><?php echo esc_html( $package_summary ); ?></summary>
										<div data-ran-booster-ui-disclosure-content class="ran-booster-disclosure__body">
											<ul>
										<?php foreach ( $packages as $package ) : ?>
											<li><span><?php echo esc_html( (string) ( $package['name'] ?? '' ) ); ?></span> <span class="description"><?php echo esc_html( 'theme' === ( $package['type'] ?? null ) ? __( 'Theme', 'ran-booster' ) : __( 'Plugin', 'ran-booster' ) ); ?></span></li>
										<?php endforeach; ?>
											</ul>
										</div>
									</details></div>
								<?php endif; ?>
								<?php if ( $lookup ) : ?>
									<p class="description"><?php echo esc_html( 0 < $package_count ? __( 'Also used for public repository lookup', 'ran-booster' ) : __( 'Public repository lookup', 'ran-booster' ) ); ?></p>
								<?php endif; ?>
								<?php if ( $available ) : ?>
									<span class="screen-reader-text" id="<?php echo esc_attr( $reason_id ); ?>"><?php echo esc_html( $description ); ?></span>
								<?php else : ?>
									<p class="description ran-booster-portability__credential-reason" id="<?php echo esc_attr( $reason_id ); ?>"><?php echo \RAN\Admin\ProviderTabLinks::message_with_credential_link_html( $description, $description_link ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ProviderTabLinks escapes both message text and the authorized http(s) anchor. ?></p>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
						</ul>
					</fieldset>
				<?php endforeach; ?>
				</div>
				</div>
				<?php endforeach; ?>
			<?php endif; ?>
				<div id="ran-booster-portability-export-credential-details" class="ran-booster-portability__credential-details">
					<h5 class="ran-booster-portability__password-title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'lock', 'ran-booster-icon--muted', 14 ); ?><span><?php esc_html_e( 'Blueprint password', 'ran-booster' ); ?></span></span></h5>
					<div class="ran-booster-portability__password-fields">
						<p class="ran-booster-portability__password-primary" data-copy-value-tools>
							<label for="ran-booster-portability-export-password"><?php esc_html_e( 'Password', 'ran-booster' ); ?></label>
							<span class="ran-booster-portability__password-control">
								<span class="wp-pwd ran-booster-secret-field">
									<input id="ran-booster-portability-export-password" name="password" type="password" minlength="20" maxlength="256" autocomplete="new-password" aria-describedby="ran-booster-portability-password-guidance" data-error-target="ran-booster-portability-password-validation" data-portability-password data-copy-value>
									<button type="button" class="wp-hide-pw ran-booster-portability__password-visibility" data-portability-password-visibility data-show-label="<?php esc_attr_e( 'Show password', 'ran-booster' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide password', 'ran-booster' ); ?>" aria-controls="ran-booster-portability-export-password" aria-label="<?php esc_attr_e( 'Show password', 'ran-booster' ); ?>" aria-pressed="false" title="<?php esc_attr_e( 'Show password', 'ran-booster' ); ?>"><span class="ran-booster-secret-visibility-icon" data-portability-password-visibility-icon data-icon-state="eye" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'eye', '', 16 ); ?></span></button>
								</span>
								<span class="ran-booster-portability__password-actions">
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-portability-password-generate><?php esc_html_e( 'Generate password', 'ran-booster' ); ?></button>
									<?php
									$copy_label    = __( 'Copy password', 'ran-booster' );
									$copy_disabled = true;
									require __DIR__ . '/copy-button.php';
									?>
								</span>
							</span>
							<span class="ran-booster-portability__password-status" data-copy-value-status data-generated-message="<?php esc_attr_e( 'A secure 32-character password was generated.', 'ran-booster' ); ?>" data-copied-message="<?php esc_attr_e( 'Password copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a password securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The password is selected; use your browser’s copy command.', 'ran-booster' ); ?>" data-copy-masked-failed-message="<?php esc_attr_e( 'Clipboard access failed. Choose Show password, then use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
						</p>
						<p id="ran-booster-portability-password-validation" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid ran-booster-portability__password-validation" data-portability-password-validation data-ran-booster-field-error="password" data-required-message="<?php esc_attr_e( 'Choose a Blueprint password before exporting credentials.', 'ran-booster' ); ?>" data-weak-message="<?php esc_attr_e( 'Password is too short or too simple.', 'ran-booster' ); ?>" data-mismatch-message="<?php esc_attr_e( 'The passwords do not match. Nothing was exported.', 'ran-booster' ); ?>" hidden><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span data-portability-password-validation-message></span></p>
						<p><span id="ran-booster-portability-password-guidance" class="description ran-booster-portability__password-guidance"><?php esc_html_e( 'Use 20 to 256 characters with at least 10 distinct characters, or generate a password.', 'ran-booster' ); ?></span></p>
						<p><label for="ran-booster-portability-export-password-confirmation"><?php esc_html_e( 'Confirm password', 'ran-booster' ); ?></label><br><input id="ran-booster-portability-export-password-confirmation" name="password_confirmation" type="password" minlength="20" maxlength="256" autocomplete="new-password" data-error-target="ran-booster-portability-password-confirmation-error" data-portability-password-confirmation></p>
						<p id="ran-booster-portability-password-confirmation-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid ran-booster-portability__password-validation" data-portability-password-confirmation-validation data-ran-booster-field-error="password_confirmation" hidden><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span data-portability-password-confirmation-validation-message></span></p>
					</div>
					<div class="ran-booster-portability__credential-guidance">
						<p><strong><?php esc_html_e( 'Only transfer this Blueprint between sites you control.', 'ran-booster' ); ?></strong><br/><?php esc_html_e( 'It can contain repository credentials; treat it as sensitive.', 'ran-booster' ); ?></p>
						<p class="description"><?php esc_html_e( 'Booster doesn’t store this password; without it the Blueprint cannot be opened.', 'ran-booster' ); ?></p>
					</div>
				</div>
		</section>
		<section class="ran-booster-portability__export-packages" aria-labelledby="ran-booster-portability-export-packages-heading">
			<h4 id="ran-booster-portability-export-packages-heading" class="ran-booster-portability__subsection-title ran-booster-portability__packages-title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'layers', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Packages', 'ran-booster' ); ?></span></span></h4>
			<div class="ran-booster-collection">
				<div class="ran-booster-collection__toolbar ran-booster-portability__toolbar">
					<p class="ran-booster-portability__toolbar-count">
						<?php
						echo wp_kses_post(
							str_replace(
								'%d',
								'<strong>' . number_format_i18n( $portability_export_package_count ) . '</strong>',
								/* translators: %d: number of packages in the table. */
								_nx( '%d package', '%d packages', $portability_export_package_count, 'Packages in a Transporter table', 'ran-booster' )
							)
						);
						?>
						<span aria-hidden="true">&middot;</span>
						<span data-portability-export-selected-count><?php echo esc_html( sprintf( /* translators: %d: number of selected items. */ __( '%d selected', 'ran-booster' ), $portability_export_package_count ) ); ?></span>
					</p>
					<label class="ran-booster-portability__toolbar-select"><input type="checkbox" data-portability-export-select-all<?php checked( array() !== $portability_export_rows ); ?><?php disabled( array() === $portability_export_rows ); ?>> <?php esc_html_e( 'Select all packages', 'ran-booster' ); ?></label>
				</div>
				<div class="ran-booster-data-table-wrap" role="region" aria-label="<?php esc_attr_e( 'Package list', 'ran-booster' ); ?>" tabindex="0">
				<table class="ran-booster-data-table ran-booster-portability__table ran-booster-portability__export-table">
					<caption class="screen-reader-text"><?php esc_html_e( 'Managed packages available for export', 'ran-booster' ); ?></caption>
					<thead><tr>
						<td class="check-column"></td>
						<th scope="col"><?php esc_html_e( 'Package', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'ran-booster' ); ?></th>
					</tr></thead>
					<?php if ( $portability_export_unavailable ) : ?>
					<tbody>
						<tr><td colspan="3"><?php esc_html_e( 'Booster could not load the managed package list. Reload this page and try again.', 'ran-booster' ); ?></td></tr>
					</tbody>
					<?php elseif ( array() === $portability_export_rows ) : ?>
					<tbody>
						<tr><td colspan="3"><?php esc_html_e( 'Booster is not managing any packages on this site yet.', 'ran-booster' ); ?></td></tr>
					</tbody>
					<?php else : ?>
						<?php foreach ( $portability_export_rows as $row_index => $row ) : ?>
							<?php
							$package_type = 'theme' === ( $row['type'] ?? null ) ? 'theme' : 'plugin';
							$identifier   = is_string( $row['identifier'] ?? null ) ? $row['identifier'] : '';
							$name         = is_string( $row['name'] ?? null ) ? $row['name'] : '';
							?>
							<tbody>
							<tr>
								<?php /* translators: %s: managed plugin or theme name. */ ?>
				<th scope="row" class="check-column"><input id="ran-booster-portability-export-package-<?php echo esc_attr( (string) $row_index ); ?>" name="packages[<?php echo esc_attr( $package_type ); ?>][]" value="<?php echo esc_attr( $identifier ); ?>" type="checkbox" checked data-portability-export-select data-portability-export-package-index="<?php echo esc_attr( (string) $row_index ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Include %s', 'ran-booster' ), $name ) ); ?>"></th>
								<td data-label="<?php esc_attr_e( 'Package', 'ran-booster' ); ?>"><label for="ran-booster-portability-export-package-<?php echo esc_attr( (string) $row_index ); ?>"><strong><?php echo esc_html( $name ); ?></strong></label><code><?php echo esc_html( $identifier ); ?></code></td>
								<td data-label="<?php esc_attr_e( 'Type', 'ran-booster' ); ?>"><span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php \RAN\Admin\Component\AdminIcon::print( 'plugin' === $package_type ? 'blocks' : 'site-frame', 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( 'plugin' === $package_type ? __( 'Plugin', 'ran-booster' ) : __( 'Theme', 'ran-booster' ) ); ?></span></span></td>
							</tr>
							</tbody>
						<?php endforeach; ?>
					<?php endif; ?>
				</table>
				</div>
			</div>
		</section>
		</div>
		<?php
		\RAN\Admin\Component\AdminNotice::print(
			'error',
			'<p data-portability-export-message-text></p>',
			array(
				'attributes' => array(
					'data-portability-export-message' => true,
					'hidden'                          => true,
				),
			)
		);
		?>
		<div class="ran-booster-card-footer ran-booster-portability__export-footer">
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-portability-export-submit<?php disabled( $portability_export_unavailable || array() === $portability_export_rows ); ?>><?php esc_html_e( 'Download Blueprint', 'ran-booster' ); ?></button>
			<p class="ran-booster-portability__export-summary" data-portability-export-summary aria-live="polite"><?php echo esc_html( sprintf( $portability_package_only_summary, $portability_initial_package_count ) ); ?></p>
		</div>
		</form>
	</div></div></section>

	<section class="ran-booster-card ran-booster-portability__flow" data-ran-booster-card="transporter" id="ran-booster-portability-import" aria-labelledby="ran-booster-portability-import-heading"<?php echo $portability_has_native_import_state ? '' : ' hidden'; ?>><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content ran-booster-card__content--footed">
		<header class="ran-booster-portability__flow-header">
			<h3 id="ran-booster-portability-import-heading" class="ran-booster-section__title" tabindex="-1"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'blueprint-import', 'ran-booster-icon--muted', 18 ); ?><span><?php esc_html_e( 'Open a Blueprint', 'ran-booster' ); ?></span></span></h3>
			<p><?php esc_html_e( 'Nothing changes until you review it.', 'ran-booster' ); ?></p>
		</header>
		<form class="ran-booster-portability__upload" method="post" action="<?php echo esc_url( $portability_import_url ); ?>" enctype="multipart/form-data" data-portability-preview data-portability-apply-nonce="<?php echo esc_attr( wp_create_nonce( \RAN\Admin\PortabilityController::APPLY_NONCE_ACTION ) ); ?>" hx-post="<?php echo esc_url( $portability_ajax_url ); ?>" hx-encoding="multipart/form-data" hx-target="[data-portability-review]" hx-swap="innerHTML" hx-sync="this:replace" aria-labelledby="ran-booster-portability-import-heading">
			<input type="hidden" name="action" value="ran_booster_preview_blueprint">
			<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PortabilityController::PREVIEW_NONCE_ACTION, 'nonce', false ); ?>
			<div class="ran-booster-portability__import-fields">
				<div class="ran-booster-portability__import-field">
					<label for="ran-booster-portability-file"><?php esc_html_e( 'Blueprint ZIP (required)', 'ran-booster' ); ?></label>
					<input id="ran-booster-portability-file" name="blueprint" type="file" accept="application/zip,application/x-zip-compressed,.zip" required data-error-target="ran-booster-portability-file-error">
					<p id="ran-booster-portability-file-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-portability-file-error data-ran-booster-field-error="blueprint" hidden><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span></span></p>
				</div>
				<div class="ran-booster-portability__import-field">
					<label for="ran-booster-portability-import-password"><?php esc_html_e( 'ZIP password (optional)', 'ran-booster' ); ?></label>
					<input id="ran-booster-portability-import-password" name="password" type="password" autocomplete="off">
				</div>
				<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-portability__progress-button' ); ?>" data-portability-preview-submit data-idle-label="<?php esc_attr_e( 'Review Blueprint', 'ran-booster' ); ?>" data-busy-label="<?php esc_attr_e( 'Reviewing…', 'ran-booster' ); ?>"><span data-portability-preview-label><?php esc_html_e( 'Review Blueprint', 'ran-booster' ); ?></span></button>
			</div>
			<?php
			if ( '' !== $portability_native_preview_error ) {
				\RAN\Admin\Component\AdminNotice::print(
					'error',
					'<p data-portability-preview-message>' . esc_html( $portability_native_preview_error ) . '</p>',
					array(
						'id'         => 'ran-booster-portability-import-preview-message',
						'attributes' => array( 'role' => 'alert' ),
					)
				);
			} elseif ( '' !== $portability_native_preview_message ) {
				\RAN\Admin\Component\AdminNotice::print(
					'success',
					'<p data-portability-preview-message>' . esc_html( $portability_native_preview_message ) . '</p>',
					array(
						'id'         => 'ran-booster-portability-import-preview-message',
						'attributes' => array( 'role' => 'status' ),
					)
				);
			} else {
				\RAN\Admin\Component\AdminNotice::print(
					'info',
					'<p data-portability-preview-message hidden></p>',
					array(
						'id'         => 'ran-booster-portability-import-preview-message',
						'attributes' => array( 'hidden' => true ),
					)
				);
			}
			?>
		</form>

		<?php if ( $portability_has_native_review ) : ?>
		<form class="ran-booster-portability__native-apply" method="post" action="<?php echo esc_url( $portability_import_url ); ?>" enctype="multipart/form-data" data-portability-native-apply-form aria-labelledby="ran-booster-portability-review-heading">
			<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PortabilityController::PREVIEW_NONCE_ACTION, 'preview_nonce', false ); ?>
			<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PortabilityController::APPLY_NONCE_ACTION, 'nonce', false ); ?>
			<input type="hidden" name="selected_rows_submitted" value="1">
			<?php foreach ( $portability_native_review_rows as $native_row_index => $native_row ) : ?>
				<?php if ( is_array( $native_row ) && is_string( $native_row['action'] ?? null ) ) : ?>
					<input type="hidden" name="row_actions[<?php echo esc_attr( (string) $native_row_index ); ?>]" value="<?php echo esc_attr( $native_row['action'] ); ?>">
					<?php if ( is_array( $native_row['release_review'] ?? null ) && is_string( $native_row['release_review_nonce'] ?? null ) ) : ?>
						<input type="hidden" name="row_release_reviews[<?php echo esc_attr( (string) $native_row_index ); ?>]" value="<?php echo esc_attr( (string) wp_json_encode( $native_row['release_review'] ) ); ?>">
						<input type="hidden" name="row_release_review_nonces[<?php echo esc_attr( (string) $native_row_index ); ?>]" value="<?php echo esc_attr( $native_row['release_review_nonce'] ); ?>">
					<?php elseif ( is_string( $native_row['review_nonce'] ?? null ) ) : ?>
						<input type="hidden" name="row_review_nonces[<?php echo esc_attr( (string) $native_row_index ); ?>]" value="<?php echo esc_attr( $native_row['review_nonce'] ); ?>">
					<?php endif; ?>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php foreach ( $portability_native_review_lookups as $native_lookup_ordinal => $native_lookup_expected ) : ?>
				<?php if ( is_int( $native_lookup_ordinal ) && is_string( $native_lookup_expected ) ) : ?>
					<input type="hidden" name="lookup_decisions[<?php echo esc_attr( (string) $native_lookup_ordinal ); ?>][expected]" value="<?php echo esc_attr( $native_lookup_expected ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
		<section class="ran-booster-portability__review" aria-labelledby="ran-booster-portability-review-heading">
			<div class="ran-booster-portability__review-heading">
				<h4 id="ran-booster-portability-review-heading" class="ran-booster-portability__review-title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'checklist', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Blueprint review', 'ran-booster' ); ?></span></span></h4>
				<span id="ran-booster-portability-review-progress" class="ran-booster-portability__review-progress htmx-indicator" role="status" aria-live="polite"><?php esc_html_e( 'Rechecking repository access…', 'ran-booster' ); ?></span>
			</div>
			<?php
			\RAN\Admin\Component\AdminNotice::print_text(
				'error',
				__( 'The review could not be updated. Choose again or review the Blueprint before applying.', 'ran-booster' ),
				array(
					'classes'    => array( 'ran-booster-portability__review-error' ),
					'attributes' => array(
						'data-portability-review-error' => true,
						'hidden'                        => true,
					),
				)
			);
			?>
			<div data-portability-review>
			<?php
			if ( '' !== $portability_native_review_html ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered directly by views/portability-review.php from the controller's display-safe projection.
				echo $portability_native_review_html;
			} else {
				require __DIR__ . '/portability-review.php';
			}
			?>
			</div>
		</section>
		<div class="ran-booster-card-footer ran-booster-portability__apply">
			<?php if ( $portability_has_native_review ) : ?>
				<div class="ran-booster-portability__import-fields">
					<div class="ran-booster-portability__import-field">
						<label for="ran-booster-portability-import-apply-file"><?php esc_html_e( 'Confirm Blueprint ZIP (required)', 'ran-booster' ); ?></label>
						<input id="ran-booster-portability-import-apply-file" name="blueprint" type="file" accept="application/zip,application/x-zip-compressed,.zip" required>
					</div>
					<div class="ran-booster-portability__import-field">
						<label for="ran-booster-portability-import-apply-password"><?php esc_html_e( 'ZIP password (optional)', 'ran-booster' ); ?></label>
						<input id="ran-booster-portability-import-apply-password" name="password" type="password" autocomplete="off">
					</div>
					<div class="ran-booster-portability__import-actions">
						<button type="submit" name="action" value="ran_booster_preview_blueprint" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-portability__progress-button' ); ?>" data-portability-native-preview-submit><?php esc_html_e( 'Update review', 'ran-booster' ); ?></button>
						<button type="submit" name="action" value="ran_booster_apply_blueprint" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-portability__progress-button' ); ?>" data-portability-native-apply-submit<?php disabled( ! $portability_native_apply_ready ); ?>><?php esc_html_e( 'Apply selected changes', 'ran-booster' ); ?></button>
					</div>
				</div>
			<?php else : ?>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-portability__progress-button' ); ?>" data-portability-apply data-idle-label="<?php esc_attr_e( 'Apply selected changes', 'ran-booster' ); ?>" data-busy-label="<?php esc_attr_e( 'Applying…', 'ran-booster' ); ?>" disabled><span data-portability-apply-label><?php esc_html_e( 'Apply selected changes', 'ran-booster' ); ?></span></button>
			<?php endif; ?>
			<p class="ran-booster-portability__apply-summary screen-reader-text" data-portability-apply-summary aria-live="polite"><?php esc_html_e( 'No changes selected.', 'ran-booster' ); ?></p>
			<?php if ( '' === $portability_native_apply_error && array() === $portability_native_apply_results ) : ?>
			<div data-portability-apply-results></div>
			<?php else : ?>
			<div data-portability-apply-results>
				<?php if ( '' !== $portability_native_apply_error ) : ?>
					<?php echo \RAN\Admin\PortabilityController::apply_result_notice_markup( 'failed', '', $portability_native_apply_error ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- apply_result_notice_markup() escapes every value. ?>
				<?php endif; ?>
				<?php foreach ( $portability_native_apply_results as $native_apply_result ) : ?>
					<?php
					if ( ! is_array( $native_apply_result ) ) {
						continue;
					}
					$native_result_status = is_string( $native_apply_result['status'] ?? null ) ? $native_apply_result['status'] : 'failed';
					$native_result_label  = is_string( $native_apply_result['label'] ?? null ) ? $native_apply_result['label'] : '';
					$native_result_text   = is_string( $native_apply_result['message'] ?? null ) ? $native_apply_result['message'] : '';
					$native_cred_state    = is_string( $native_apply_result['credential_state'] ?? null ) ? $native_apply_result['credential_state'] : '';
					echo \RAN\Admin\PortabilityController::apply_result_notice_markup( $native_result_status, $native_result_label, $native_result_text, $native_cred_state ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- apply_result_notice_markup() escapes every value.
					?>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php if ( $portability_has_native_review ) : ?>
		</form>
		<?php endif; ?>
	</div></div></section>

	<?php echo implode( '', $portability_migration['flows'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Add-ons own and escape their bounded, paired extension markup. ?>
</section>
