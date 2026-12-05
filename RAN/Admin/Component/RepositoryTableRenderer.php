<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders the shared managed-repository list used by Core and official add-ons.
 *
 * Callers own repository state and actions. This component owns only escaped,
 * accessible markup so the common list cannot drift between provider screens.
 */
final class RepositoryTableRenderer {

	/**
	 * @param list<array<string, mixed>> $rows Display-safe repository rows.
	 */
	public function render( string $labelled_by, array $rows ): void {
		?>
		<div class="ran-booster-repository-list" role="list" aria-labelledby="<?php echo esc_attr( $labelled_by ); ?>">
			<?php foreach ( $rows as $row ) { ?>
				<article
					<?php echo is_string( $row['key'] ?? null ) ? 'id="' . esc_attr( self::anchor( $row['key'] ) ) . '"' : ''; ?>
					class="ran-booster-repository-record<?php echo 'release_asset' === ( $row['source_key'] ?? '' ) ? ' ran-booster-repository-record--release' : ''; ?>"
					role="listitem"
					data-ran-booster-provider-repository
					data-repository-search="<?php echo esc_attr( strtolower( (string) ( $row['repository'] ?? '' ) ) ); ?>"
				>
					<div class="ran-booster-repository-record__summary">
						<div class="ran-booster-repository-record__identity">
							<?php $this->render_repository( $row ); ?>
							<span class="ran-booster-repository-record__meta"><?php echo esc_html( $this->identity_meta( $row ) ); ?></span>
						</div>
						<?php $this->render_packages_column( $row ); ?>
						<div class="ran-booster-repository-record__overview">
							<strong>
								<?php $this->render_management_label( $row ); ?>
								<?php $this->render_management_detail( $row ); ?>
							</strong>
							<?php $this->render_policy_detail( $row ); ?>
							<?php $this->render_consequence( $row ); ?>
							<?php $this->render_identity_packages( $row ); ?>
						</div>
						<div class="ran-booster-repository-record__actions">
							<div class="ran-booster-repository-record__action-group">
								<?php $this->render_inventory_action( $row ); ?>
							</div>
						</div>
					</div>
					<?php $this->render_historical_evidence( $row ); ?>
				</article>
			<?php } ?>
		</div>
		<?php
	}

	/** The fragment that opens one repository row, keyed by its row key. */
	public static function anchor( string $key ): string {
		return 'ran-booster-repository-' . substr( hash( 'sha256', $key ), 0, 16 );
	}

	/** @param array<string, mixed> $row */
	private function render_repository( array $row ): void {
		$label = is_string( $row['repository'] ?? null ) ? $row['repository'] : '';
		$url   = is_string( $row['repository_url'] ?? null ) ? $row['repository_url'] : '';

		if ( '' === $url ) {
			echo '<strong class="ran-booster-repository-record__name">' . esc_html( $label ) . '</strong>';

			return;
		}
		?>
		<a class="ran-booster-repository-record__name" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">
			<?php echo esc_html( $label ); ?>
			<?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?>
		</a>
		<?php
	}

	/** @param array<string, mixed> $row */
	private function render_inventory_action( array $row ): void {
		$historical = true === ( $row['historical'] ?? false );
		if ( $historical ) {
			return;
		}
		$url = is_string( $row['detail_url'] ?? null ) ? $row['detail_url'] : '';
		$this->render_action(
			array(
				'label'         => __( 'Manage repository', 'ran-booster' ),
				'url'           => $url,
				'disabled'      => '' === $url,
				'external'      => false,
				'described_by'  => '',
				'screen_reader' => is_string( $row['repository'] ?? null ) ? $row['repository'] : '',
			)
		);
	}

	/** @param array<string, mixed> $row */
	private function render_historical_evidence( array $row ): void {
		if ( true !== ( $row['historical'] ?? false ) ) {
			return;
		}

		$details = $this->items( $row, 'details' );
		$actions = $this->items( $row, 'actions' );
		if ( array() === $details && array() === $actions ) {
			return;
		}
		?>
		<div class="ran-booster-repository-record__details">
			<div class="ran-booster-repository-record__details-layout">
				<?php $this->render_details( $details ); ?>
				<?php if ( array() !== $actions ) { ?>
					<div>
						<strong><?php esc_html_e( 'Recorded actions', 'ran-booster' ); ?></strong>
						<div class="ran-booster-repository-record__action-group">
							<?php ( new AdminActionRenderer() )->render( $actions ); ?>
						</div>
					</div>
				<?php } ?>
			</div>
		</div>
		<?php
	}

	/** @param list<array<string, mixed>> $details */
	private function render_details( array $details ): void {
		foreach ( $details as $detail ) {
			$label    = is_string( $detail['label'] ?? null ) ? $detail['label'] : '';
			$value    = is_string( $detail['value'] ?? null ) ? $detail['value'] : '';
			$tone     = is_string( $detail['tone'] ?? null ) ? $detail['tone'] : '';
			$datetime = is_string( $detail['datetime'] ?? null ) ? $detail['datetime'] : '';
			?>
			<div>
				<strong><?php echo esc_html( $label ); ?></strong>
				<?php if ( '' !== $tone ) { ?>
					<?php echo StatusBadge::for_intent( $value, '' === $value ? 'none' : StatusBadge::detail_intent( $tone ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
				<?php } elseif ( '' !== $datetime ) { ?>
					<time datetime="<?php echo esc_attr( $datetime ); ?>"><?php echo esc_html( $value ); ?></time>
				<?php } else { ?>
					<span><?php echo esc_html( $value ); ?></span>
				<?php } ?>
			</div>
			<?php
		}
	}

	/** @param array<string, mixed> $action */
	private function render_action( array $action, bool $button = true ): void {
		$label         = is_string( $action['label'] ?? null ) ? $action['label'] : '';
		$url           = is_string( $action['url'] ?? null ) ? $action['url'] : '';
		$disabled      = true === ( $action['disabled'] ?? false );
		$external      = true === ( $action['external'] ?? false );
		$described_by  = is_string( $action['described_by'] ?? null ) ? $action['described_by'] : '';
		$screen_reader = is_string( $action['screen_reader'] ?? null ) ? $action['screen_reader'] : '';

		if ( '' === $label ) {
			return;
		}
		if ( $disabled || '' === $url ) {
			?>
			<button type="button"<?php echo $button ? ' class="' . esc_attr( ButtonClasses::secondary() ) . '"' : ''; ?> disabled aria-disabled="true"<?php echo '' === $described_by ? '' : ' aria-describedby="' . esc_attr( $described_by ) . '"'; ?>><?php echo esc_html( $label ); ?></button>
			<?php
			return;
		}
		?>
		<a<?php echo $button ? ' class="' . esc_attr( ButtonClasses::secondary( false, true ) ) . '"' : ''; ?> href="<?php echo esc_url( $url ); ?>"<?php echo $external ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>>
			<?php echo esc_html( $label ); ?>
			<?php if ( '' !== $screen_reader ) { ?>
				<span class="screen-reader-text">: <?php echo esc_html( $screen_reader ); ?></span>
			<?php } ?>
			<?php if ( $external && ! $button ) { ?>
				<?php ExternalLinkMarker::print(); ?>
			<?php } ?>
		</a>
		<?php
	}

	/** @param array<string, mixed> $row */
	private function identity_meta( array $row ): string {
		$type        = is_string( $row['package_type_label'] ?? null ) ? $row['package_type_label'] : '';
		$source      = is_string( $row['source_label'] ?? null ) ? $row['source_label'] : '';
		$count       = count( $this->strings( $row, 'package_references' ) );
		$count_label = 0 < $count
			? sprintf(
				/* translators: %d is the number of managed packages using a repository. */
				_nx( '%d package', '%d packages', $count, 'Managed packages using a repository', 'ran-booster' ),
				$count
			)
			: '';

		return implode( ' · ', array_filter( array( $type, $source, $count_label ) ) );
	}

	/** @param array<string, mixed> $row */
	private function management_label( array $row ): string {
		if ( is_string( $row['management_label'] ?? null ) && '' !== $row['management_label'] ) {
			return $row['management_label'];
		}

		$policies = $this->items( $row, 'policies' );
		if ( is_string( $policies[0]['label'] ?? null ) ) {
			return $policies[0]['label'];
		}

		$statuses = $this->items( $row, 'statuses' );

		return is_string( $statuses[0]['label'] ?? null ) ? $statuses[0]['label'] : '';
	}

	/** @param array<string, mixed> $row */
	private function render_management_detail( array $row ): void {
		$label = is_string( $row['management_detail'] ?? null ) ? $row['management_detail'] : '';
		if ( '' === $label ) {
			return;
		}
		$tone = is_string( $row['management_tone'] ?? null ) ? $row['management_tone'] : 'neutral';
		?>
		<span aria-hidden="true"> · </span><span class="ran-booster-repository-record__management-detail ran-booster-repository-record__management-detail--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span>
		<?php
	}

	/** @param array<string, mixed> $row */
	private function render_consequence( array $row ): void {
		$message = is_string( $row['consequence'] ?? null ) ? $row['consequence'] : '';
		$id      = is_string( $row['consequence_id'] ?? null ) ? $row['consequence_id'] : '';
		if ( '' === $message ) {
			$message = is_string( $row['status_message'] ?? null ) ? $row['status_message'] : '';
		}
		if ( '' === $message ) {
			$message = is_string( $row['package_message'] ?? null ) ? $row['package_message'] : '';
		}
		if ( '' !== $message ) {
			echo '<p' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . '>' . esc_html( $message ) . '</p>';
		}
	}

	/** @param array<string, mixed> $row */
	private function render_management_label( array $row ): void {
		$label = $this->management_label( $row );
		$tone  = is_string( $row['management_label_tone'] ?? null ) ? $row['management_label_tone'] : '';
		if ( 'neutral' === $tone && '' !== $label ) {
			StatusBadge::print_intent( $label, 'none' );
			return;
		}
		echo esc_html( $label );
	}

	/** @param array<string, mixed> $row */
	private function render_policy_detail( array $row ): void {
		$detail = is_string( $row['policy_detail'] ?? null ) ? $row['policy_detail'] : '';
		if ( '' !== $detail ) {
			echo '<p class="ran-booster-repository-record__policy-detail">' . esc_html( $detail ) . '</p>';
		}
	}

	/** @param array<string, mixed> $row */
	private function render_packages_column( array $row ): void {
		if ( array() !== $this->items( $row, 'identity_packages' ) ) {
			return;
		}
		$packages = $this->items( $row, 'package_summaries' );
		$omitted  = max( 0, (int) ( $row['package_summaries_omitted'] ?? 0 ) );
		if ( array() === $packages ) {
			return;
		}
		$shown     = array_slice( $packages, 0, 3 );
		$remaining = max( 0, count( $packages ) - count( $shown ) ) + $omitted;
		$detail    = is_string( $row['detail_url'] ?? null ) ? $row['detail_url'] : '';
		?>
		<div class="ran-booster-repository-record__packages-column">
			<ul class="ran-booster-repository-record__packages">
				<?php foreach ( $shown as $package ) { ?>
					<?php
					$name = is_string( $package['display_name'] ?? null ) && '' !== $package['display_name']
						? $package['display_name']
						: ( is_string( $package['identifier'] ?? null ) ? $package['identifier'] : '' );
					$url  = is_string( $package['settings_url'] ?? null ) ? $package['settings_url'] : '';
					?>
					<li><?php echo '' === $url ? esc_html( $name ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>'; ?></li>
				<?php } ?>
				<?php if ( 0 < $remaining ) { ?>
					<?php /* translators: %d is the number of additional packages not listed. */ ?>
					<?php $more_label = sprintf( _n( '%d more package', '%d more packages', $remaining, 'ran-booster' ), $remaining ); ?>
					<li><?php echo '' !== $detail ? '<a href="' . esc_url( $detail ) . '">' . esc_html( $more_label ) . '</a>' : esc_html( $more_label ); ?></li>
				<?php } ?>
			</ul>
		</div>
		<?php
	}

	/** @param array<string, mixed> $row */
	private function render_identity_packages( array $row ): void {
		$packages = $this->items( $row, 'identity_packages' );
		$omitted  = max( 0, (int) ( $row['identity_packages_omitted'] ?? 0 ) );
		if ( array() === $packages ) {
			return;
		}
		echo '<ul class="ran-booster-repository-record__packages">';
		foreach ( $packages as $package ) {
			$name = is_string( $package['display_name'] ?? null ) ? $package['display_name'] : '';
			$url  = is_string( $package['settings_url'] ?? null ) ? $package['settings_url'] : '';
			echo '<li>' . ( '' === $url ? esc_html( $name ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>' ) . '</li>';
		}
		if ( 0 < $omitted ) {
			/* translators: %d is the number of additional packages not listed. */
			echo '<li>' . esc_html( sprintf( _n( '%d more package', '%d more packages', $omitted, 'ran-booster' ), $omitted ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<array<string, mixed>>
	 */
	private function items( array $row, string $key ): array {
		return is_array( $row[ $key ] ?? null )
			? array_values( array_filter( $row[ $key ], 'is_array' ) )
			: array();
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<string>
	 */
	private function strings( array $row, string $key ): array {
		return is_array( $row[ $key ] ?? null )
			? array_values( array_filter( $row[ $key ], 'is_string' ) )
			: array();
	}
}
