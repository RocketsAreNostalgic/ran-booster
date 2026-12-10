<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var bool $package_mutation_available
 * @var bool $repository_read_only
 * @var list<array<string, mixed>> $provider_options
 * @var array<string, mixed> $selected_provider_option
 * @var string|null $package_source_mode
 * @var array{choices: list<array{identifier: string, name: string, eligible: bool, reason: string, provider: string, repository: string, suggest_provider: string, suggest_repository: string, working_copy: string}>, managed: list<array{provider: string, repository_id: string, repository: string, subdirectory: string, name: string, url: string}>}|null $connect_data
 * @var string|null $connect_type_label
 * @var string|null $connect_docs_url
 * @var string|null $selected_connect
 * @var array{identifier: string, name: string, eligible: bool, reason: string, provider: string, repository: string, suggest_provider: string, suggest_repository: string, working_copy: string}|null $selected_connect_choice
 * @var string|null $connect_working_copy
 */

defined( 'WPINC' ) || die;

$is_create_mode           = isset( $package_source_mode ) && 'create' === $package_source_mode;
$show_connect             = $is_create_mode && isset( $connect_data ) && is_array( $connect_data );
$repository_read_only     = isset( $repository_read_only ) && true === $repository_read_only;
$provider_trust_notice    = ! $repository_read_only && is_string( $selected_provider_option['trust_notice'] ?? null )
	? $selected_provider_option['trust_notice']
	: '';
$has_non_bundled_provider = '' !== $provider_trust_notice;
if ( ! $repository_read_only && ! $has_non_bundled_provider ) {
	foreach ( $provider_options as $trust_provider_option ) {
		if ( is_string( $trust_provider_option['trust_notice'] ?? null ) && '' !== $trust_provider_option['trust_notice'] ) {
			$has_non_bundled_provider = true;
			break;
		}
	}
}

?>
<section class="ran-booster-settings-section" aria-labelledby="ran-booster-package-configuration-heading">
	<header class="ran-booster-settings-section__header">
		<h3 id="ran-booster-package-configuration-heading" class="ran-booster-section__title"><?php echo esc_html( $repository_read_only || $is_create_mode ? __( 'Repository', 'ran-booster' ) : __( 'Repository configuration', 'ran-booster' ) ); ?></h3>
	</header>
	<div class="ran-booster-settings-section__body">
		<fieldset <?php disabled( ! $package_mutation_available ); ?>>
			<div class="ran-booster-settings-fields">
				<?php if ( $show_connect ) { ?>
					<?php
					$connect_type_label      = isset( $connect_type_label ) && is_string( $connect_type_label ) ? $connect_type_label : 'plugin';
					$connect_docs_url        = isset( $connect_docs_url ) && is_string( $connect_docs_url ) ? $connect_docs_url : '';
					$selected_connect        = isset( $selected_connect ) && is_string( $selected_connect ) ? $selected_connect : '';
					$selected_connect_choice = isset( $selected_connect_choice ) && is_array( $selected_connect_choice ) ? $selected_connect_choice : null;
					$connect_working_copy    = isset( $connect_working_copy ) && is_string( $connect_working_copy ) ? $connect_working_copy : '';
					$connect_reasons         = array(
						'managed'     => __( 'already managed', 'ran-booster' ),
						'booster'     => __( 'Booster itself', 'ran-booster' ),
						'single_file' => __( 'single file', 'ran-booster' ),
					);
					$connectable             = array_values( array_filter( $connect_data['choices'], static fn ( array $choice ): bool => $choice['eligible'] ) );
					$not_connectable         = array_values( array_filter( $connect_data['choices'], static fn ( array $choice ): bool => ! $choice['eligible'] ) );
					?>
					<div class="ran-booster-settings-field ran-booster-settings-field--wide ran-booster-package-connect" data-ran-booster-connect data-ran-booster-connect-type="<?php echo esc_attr( $connect_type_label ); ?>" data-ran-booster-connect-docs-url="<?php echo esc_attr( $connect_docs_url ); ?>" data-ran-booster-connect-managed="<?php echo esc_attr( (string) wp_json_encode( $connect_data['managed'] ) ); ?>">
						<label for="ran-booster-connect"><?php echo esc_html( 'theme' === $connect_type_label ? __( 'Connect an installed theme', 'ran-booster' ) : __( 'Connect an installed plugin', 'ran-booster' ) ); ?></label>
						<select id="ran-booster-connect" name="ran_booster[connect]" aria-describedby="ran-booster-connect-help" data-ran-booster-connect-select <?php disabled( ! $package_mutation_available ); ?>>
							<option value=""><?php esc_html_e( 'None', 'ran-booster' ); ?></option>
							<?php if ( array() !== $connectable ) { ?>
								<optgroup label="<?php esc_attr_e( 'Can be connected', 'ran-booster' ); ?>">
									<?php foreach ( $connectable as $connect_choice ) { ?>
										<?php $escaped_connect_identifier = htmlspecialchars( $connect_choice['identifier'], ENT_QUOTES, 'UTF-8', true ); ?>
										<option value="<?php echo $escaped_connect_identifier; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like plugin filenames such as a&amp;b.php cannot alias to a&b.php. ?>" data-provider="<?php echo esc_attr( $connect_choice['provider'] ); ?>" data-repository="<?php echo esc_attr( $connect_choice['repository'] ); ?>" data-suggest-provider="<?php echo esc_attr( $connect_choice['suggest_provider'] ); ?>" data-suggest-repository="<?php echo esc_attr( $connect_choice['suggest_repository'] ); ?>" data-working-copy="<?php echo esc_attr( $connect_choice['working_copy'] ); ?>" <?php selected( $selected_connect, $connect_choice['identifier'] ); ?>><?php echo esc_html( $connect_choice['name'] ); ?></option>
									<?php } ?>
								</optgroup>
							<?php } ?>
							<?php if ( array() !== $not_connectable ) { ?>
								<optgroup label="<?php esc_attr_e( 'Can\'t be connected', 'ran-booster' ); ?>">
									<?php foreach ( $not_connectable as $connect_choice ) { ?>
										<option value="" disabled><?php echo esc_html( isset( $connect_reasons[ $connect_choice['reason'] ] ) ? sprintf( /* translators: 1: plugin or theme name, 2: short reason it can't be connected. */ _x( '%1$s (%2$s)', 'package that cannot be connected', 'ran-booster' ), $connect_choice['name'], $connect_reasons[ $connect_choice['reason'] ] ) : $connect_choice['name'] ); ?></option>
									<?php } ?>
								</optgroup>
							<?php } ?>
						</select>
						<p id="ran-booster-connect-help" class="description"><a href="<?php echo esc_url( $connect_docs_url ); ?>"><?php echo esc_html( 'theme' === $connect_type_label ? __( 'Which themes can be connected?', 'ran-booster' ) : __( 'Which plugins can be connected?', 'ran-booster' ) ); ?></a></p>
						<div class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-connect-repository-hint data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"<?php echo is_array( $selected_connect_choice ) && '' === $selected_connect_choice['repository'] ? '' : ' hidden'; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
							<p><?php echo esc_html( 'theme' === $connect_type_label ? __( 'This theme doesn\'t name its repository. Enter the repository it comes from.', 'ran-booster' ) : __( 'This plugin doesn\'t name its repository. Enter the repository it comes from.', 'ran-booster' ) ); ?></p>
							<p class="hide-if-no-js" data-ran-booster-connect-suggestion<?php echo is_array( $selected_connect_choice ) && '' === $selected_connect_choice['repository'] && '' !== $selected_connect_choice['suggest_repository'] ? '' : ' hidden'; ?>><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js' ); ?>" data-ran-booster-connect-suggest data-provider="<?php echo esc_attr( is_array( $selected_connect_choice ) ? $selected_connect_choice['suggest_provider'] : '' ); ?>" data-repository="<?php echo esc_attr( is_array( $selected_connect_choice ) ? $selected_connect_choice['suggest_repository'] : '' ); ?>"><?php echo esc_html( sprintf( /* translators: %s: owner/repository suggested by the package's own URI header. */ __( 'Use %s', 'ran-booster' ), is_array( $selected_connect_choice ) ? $selected_connect_choice['suggest_repository'] : '' ) ); ?></button></p>
						</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
						<div class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info" id="ran-booster-connect-working-copy" data-ran-booster-connect-working-copy-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"<?php echo '' !== $connect_working_copy ? '' : ' hidden'; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
							<p data-ran-booster-connect-working-copy-text><?php echo esc_html( sprintf( /* translators: 1: plugin or theme, 2: version-control folder such as .git. */ __( 'This %1$s is a working copy (%2$s). Booster will connect it without changing its files, with Updates set to Disabled.', 'ran-booster' ), $connect_type_label, '' !== $connect_working_copy ? $connect_working_copy : '.git' ) ); ?></p>
						</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
					</div>
				<?php } ?>
				<?php require __DIR__ . '/fields/provider.php'; ?>
				<?php require __DIR__ . '/fields/credential.php'; ?>
				<?php if ( ! $repository_read_only && $has_non_bundled_provider ) { ?>
					<div class="notice notice-info inline ran-booster-settings-fields__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-provider-trust-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"<?php echo '' === $provider_trust_notice ? ' hidden' : ''; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-provider-trust-notice-text><?php echo esc_html( $provider_trust_notice ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
				<?php } ?>
				<?php require __DIR__ . '/fields/repository.php'; ?>
				<?php if ( $repository_read_only ) { ?>
					<div id="ran-booster-repository-fixed-description" class="notice notice-info inline ran-booster-settings-fields__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'Provider and repository can\'t be changed after install.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
				<?php } ?>
			</div>
		</fieldset>
	</div>
</section>
