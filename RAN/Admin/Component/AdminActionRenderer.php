<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders normalized Core-owned administration action markup.
 */
final class AdminActionRenderer {

	/** @param array<array-key, array<string, mixed>> $actions */
	public function render( array $actions, bool $emphasize_first = false ): void {
		$position = 0;
		foreach ( $actions as $action ) {
			if ( 'post' === $action['type'] ) {
				$this->render_post( $action, $emphasize_first && 0 === $position );
			} else {
				$this->render_link( $action, $emphasize_first && 0 === $position );
			}
			++$position;
		}
	}

	/** @param array<string, mixed> $action */
	private function render_link( array $action, bool $primary ): void {
		if ( true === $action['disabled'] || '' === $action['url'] ) {
			?>
			<button type="button" class="<?php echo esc_attr( ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"<?php echo '' === $action['described_by'] ? '' : ' aria-describedby="' . esc_attr( $action['described_by'] ) . '"'; ?>><?php echo esc_html( $action['label'] ); ?></button>
			<?php
			return;
		}
		if ( true === $action['external'] ) {
			?>
			<a href="<?php echo esc_url( $action['url'] ); ?>" target="_blank" rel="noopener noreferrer">
				<?php echo esc_html( $action['label'] ); ?>
				<?php if ( '' !== $action['screen_reader'] ) { ?>
					<span class="screen-reader-text">: <?php echo esc_html( $action['screen_reader'] ); ?></span>
				<?php } ?>
				<?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?>
			</a>
			<?php
			return;
		}
		?>
		<a class="<?php echo esc_attr( $primary ? ButtonClasses::primary( false, true ) : ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $action['url'] ); ?>">
			<?php echo esc_html( $action['label'] ); ?>
			<?php if ( '' !== $action['screen_reader'] ) { ?>
				<span class="screen-reader-text">: <?php echo esc_html( $action['screen_reader'] ); ?></span>
			<?php } ?>
		</a>
		<?php
	}

	/** @param array<string, mixed> $action */
	private function render_post( array $action, bool $primary ): void {
		$busy_label     = is_string( $action['busy_label'] ?? null ) ? $action['busy_label'] : '';
		$confirm        = is_string( $action['confirm'] ?? null ) ? $action['confirm'] : '';
		$has_busy_state = '' !== $busy_label;
		?>
		<form action="<?php echo esc_url( $action['url'] ); ?>" method="post"<?php echo $has_busy_state ? ' class="ran-booster-package-row__update-form"' : ''; ?> data-ran-booster-enhanced-mutation data-ran-booster-package-mutation hx-post="<?php echo esc_url( wp_make_link_relative( $action['url'] ) ); ?>" hx-target="#wpbody-content" hx-select="#wpbody-content" hx-swap="outerHTML show:none" hx-sync="this:drop">
			<?php foreach ( $action['hidden'] as $name => $value ) { ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like hidden action values such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
			<?php } ?>
			<button
				type="submit"
				class="<?php echo esc_attr( ( $primary ? ButtonClasses::primary() : ButtonClasses::secondary() ) . ( $has_busy_state ? ' button-update-package' : '' ) ); ?>"
				<?php disabled( true === $action['disabled'] ); ?>
				<?php echo '' === $action['described_by'] ? '' : ' aria-describedby="' . esc_attr( $action['described_by'] ) . '"'; ?>
				<?php if ( $has_busy_state ) { ?>
					data-ran-booster-update-button
					data-idle-label="<?php echo esc_attr( $action['label'] ); ?>"
					data-busy-label="<?php echo esc_attr( $busy_label ); ?>"
					data-update-can-run="<?php echo esc_attr( true === $action['disabled'] ? '0' : '1' ); ?>"
					<?php echo '' === $confirm ? '' : ' data-reinstall-confirm-message="' . esc_attr( $confirm ) . '"'; ?>
				<?php } ?>
			>
				<?php if ( $has_busy_state ) { ?>
					<span data-ran-booster-update-label><?php echo esc_html( $action['label'] ); ?></span>
				<?php } else { ?>
					<?php echo esc_html( $action['label'] ); ?>
				<?php } ?>
				<?php if ( '' !== $action['screen_reader'] ) { ?>
					<span class="screen-reader-text">: <?php echo esc_html( $action['screen_reader'] ); ?></span>
				<?php } ?>
			</button>
		</form>
		<?php
	}
}
