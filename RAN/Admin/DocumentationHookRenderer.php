<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\ExternalLinkMarker;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderMetadata;
use Throwable;

/**
 * Renders trusted, structured documentation sections supplied by add-ons.
 */
final class DocumentationHookRenderer {

	/**
	 * Resolve structured add-on documentation sections once, before output.
	 *
	 * @param non-empty-string $filter_hook
	 * @param ProviderMetadata|null $provider_metadata Exact registered provider metadata for a provider-specific hook.
	 * @return list<array{id: string, summary: string, content: string, open: bool, chapter: ?string}>
	 */
	public function prepare_sections(
		string $filter_hook,
		string $documentation_url,
		string $scope,
		?string $provider_code = null,
		?ProviderMetadata $provider_metadata = null
	): array {
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Filter is a validated Core-owned documentation extension point. Public named parameters are retained.
			$sections = apply_filters( $filter_hook, array(), $documentation_url, $scope, $provider_metadata );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'documentation section filter failed',
				$failure,
				array(
					'source'   => 'admin',
					'step'     => 'documentation_section_filter',
					'event'    => $filter_hook,
					'provider' => $provider_code ?? '',
				)
			);
			return array();
		}
		$prepared = array();

		if ( is_array( $sections ) ) {
			foreach ( $sections as $section ) {

				$normalized = $this->normalize_section( $section, $provider_code );
				if ( null !== $normalized ) {
					$prepared[] = $normalized;
				}
			}
		}

		return $prepared;
	}

	/**
	 * Render previously prepared documentation sections as native disclosure cards.
	 *
	 * @param list<array{id: string, summary: string, content: string, open: bool, chapter: ?string}> $sections
	 */
	public function render_prepared_sections( array $sections ): void {
		foreach ( $sections as $section ) {
			?>
			<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<details id="<?php echo esc_attr( $section['id'] ); ?>" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1"<?php echo $section['open'] ? ' open' : ''; ?>>
				<summary><?php echo esc_html( $section['summary'] ); ?></summary>
				<div class="ran-booster-documentation__content ran-booster-disclosure__body"><?php echo wp_kses_post( $section['content'] ); ?></div>
			</details>
			</div></div></div>
			<?php
		}
	}

	/** @return array{id: string, summary: string, content: string, open: bool, chapter: ?string}|null */
	private function normalize_section( mixed $section, ?string $provider_code ): ?array {
		if ( ! is_array( $section ) ) {
			return null;
		}

		$id      = $section['id'] ?? null;
		$summary = $section['summary'] ?? null;
		$content = $section['content'] ?? null;
		$open    = true === ( $section['open'] ?? false );
		$chapter = is_string( $section['chapter'] ?? null ) ? $section['chapter'] : null;

		if (
			! is_string( $id )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,127}\z/', $id )
			|| ! is_string( $summary )
			|| '' === trim( $summary )
			|| ( ! is_string( $content ) && ! is_callable( $content ) )
		) {
			return null;
		}

		$buffer_level = ob_get_level();

		try {
			// Disallow string callables so plain documentation text matching a global PHP function name is never invoked.
			if ( ! is_string( $content ) ) {
				ob_start();
				$content();
				$content = (string) ob_get_clean();
			}
		} catch ( Throwable $failure ) {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}

			BoosterLogger::log_exception(
				'documentation section rendering failed',
				$failure,
				array(
					'source'   => 'admin',
					'step'     => 'documentation_section_render',
					'provider' => $provider_code ?? '',
				)
			);
			return array(
				'id'      => $id,
				'summary' => $summary,
				'content' => '<p>' . esc_html__( 'An add-on guide is temporarily unavailable. Check plugin compatibility and the error log.', 'ran-booster' ) . '</p>',
				'open'    => $open,
				'chapter' => $chapter,
			);
		}

		if ( '' === trim( $content ) ) {
			return null;
		}

		$content = ExternalLinkMarker::normalize_html( wp_kses( $content, $this->documentation_content_allowed_html() ) );

		if ( '' === trim( $content ) ) {
			return null;
		}

		return array(
			'id'      => $id,
			'summary' => $summary,
			'content' => $content,
			'open'    => $open,
			'chapter' => $chapter,
		);
	}

	/** @return array<string, array<string, true>> */
	private function documentation_content_allowed_html(): array {
		$allowed_html = wp_kses_allowed_html( 'post' );

		foreach ( $allowed_html as &$attributes ) {
			unset( $attributes['id'] );
		}
		unset( $attributes );

		return $allowed_html;
	}
}
