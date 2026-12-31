<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/DocumentationHookRenderer.php';

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\DocumentationHookRenderer;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\Tests\Support\CapturesBoosterLog;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class DocumentationHookRendererTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_documentation_test_actions'] = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_documentation_test_actions'], $GLOBALS['ran_booster_documentation_test_filters'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_renders_avalidated_structured_section_through_the_core_disclosure_shell(): void {
		$received = array();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] =
			static function ( array $sections, string $url, string $scope ) use ( &$received ): array {
				$received   = array( $url, $scope );
				$sections[] = array(
					'id'      => 'fixture-guide',
					'summary' => 'Fixture guide',
					'content' => static function (): void {
						echo '<h3>Vanilla heading</h3><p>Guide <strong>content</strong><script>unsafe()</script></p>';
					},
				);

				return $sections;
			};

		$renderer = new DocumentationHookRenderer();
		ob_start();
		$sections = $renderer->prepare_sections(
			'ran_booster_documentation_sections_after_provider_gh',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			'network',
			'gh'
		);
		$renderer->render_prepared_sections( $sections );
		$html = (string) ob_get_clean();

		self::assertSame(
			array(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
				'network',
			),
			$received
		);
		self::assertStringContainsString( '<details id="fixture-guide" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">', $html );
		self::assertStringContainsString( '<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">', $html );
		self::assertStringContainsString( '<summary>Fixture guide</summary>', $html );
		self::assertStringContainsString( '<div class="ran-booster-documentation__content ran-booster-disclosure__body"><h3>Vanilla heading</h3><p>Guide <strong>content</strong></p></div>', $html );
		self::assertStringNotContainsString( '<script>', $html );
	}

	public function test_passes_exact_registered_provider_metadata_as_the_optional_fourth_argument(): void {
		$metadata = new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
		$received = null;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] =
			static function ( array $sections, string $url, string $scope, ?ProviderMetadata $provider_metadata ) use ( &$received ): array {
				unset( $url, $scope );
				$received = $provider_metadata;

				return $sections;
			};

		( new DocumentationHookRenderer() )->prepare_sections(
			'ran_booster_documentation_sections_after_provider_gh',
			'https://example.test/documentation',
			'site',
			'gh',
			$metadata
		);

		self::assertSame( $metadata, $received );
	}

	public function test_keeps_three_argument_provider_callbacks_compatible(): void {
		$received = array();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] =
			static function ( array $sections, string $url, string $scope ) use ( &$received ): array {
				$received = array( $url, $scope );

				return $sections;
			};

		( new DocumentationHookRenderer() )->prepare_sections(
			'ran_booster_documentation_sections_after_provider_gh',
			'https://example.test/documentation',
			'site',
			'gh',
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' )
		);

		self::assertSame( array( 'https://example.test/documentation', 'site' ), $received );
	}

	public function test_passes_null_metadata_to_the_global_documentation_filter(): void {
		$received = new \stdClass();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] =
			static function ( array $sections, string $url, string $scope, ?ProviderMetadata $provider_metadata ) use ( &$received ): array {
				unset( $url, $scope );
				$received = $provider_metadata;

				return $sections;
			};

		( new DocumentationHookRenderer() )->prepare_sections(
			'ran_booster_documentation_sections_before_about',
			'https://example.test/documentation',
			'site'
		);

		self::assertNull( $received );
	}

	public function test_strips_nested_ids_from_sanitized_add_on_content(): void {
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] =
			static function ( array $sections ): array {
				$sections[] = array(
					'id'      => 'safe-guide',
					'summary' => 'Safe guide',
					'content' => '<h3 id="core-heading">Guide</h3><p id=unquoted-id>Safe <strong id=\'quoted-id\'>content</strong><script>unsafe()</script></p>',
				);

				return $sections;
			};

		$renderer = new DocumentationHookRenderer();
		ob_start();
		$sections = $renderer->prepare_sections(
			'ran_booster_documentation_sections_before_about',
			'https://example.test/documentation',
			'site'
		);
		$renderer->render_prepared_sections( $sections );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<details id="safe-guide"', $html );
		self::assertStringContainsString( '<h3>Guide</h3><p>Safe <strong>content</strong></p>', $html );
		self::assertStringNotContainsString( 'core-heading', $html );
		self::assertStringNotContainsString( 'unquoted-id', $html );
		self::assertStringNotContainsString( 'quoted-id', $html );
		self::assertStringNotContainsString( '<script>', $html );
	}

	public function test_prepares_only_renderable_sections_and_resolves_callable_content_once(): void {
		$filter_calls   = 0;
		$callable_calls = 0;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] =
			static function ( array $sections ) use ( &$filter_calls, &$callable_calls ): array {
				++$filter_calls;
				$sections[] = array(
					'id'      => 'resolved-guide',
					'summary' => 'Resolved guide',
					'content' => static function () use ( &$callable_calls ): void {
						++$callable_calls;
						echo '<p>Resolved once.</p>';
					},
				);
				$sections[] = array(
					'id'      => 'empty-guide',
					'summary' => 'Empty guide',
					'content' => ' ',
				);
				$sections[] = array(
					'id'      => 'invalid id',
					'summary' => 'Invalid guide',
					'content' => '<p>Ignored.</p>',
				);

				return $sections;
			};

		$sections = ( new DocumentationHookRenderer() )->prepare_sections(
			'ran_booster_documentation_sections_before_about',
			'https://example.test/documentation',
			'site'
		);

		self::assertSame( 1, $filter_calls );
		self::assertSame( 1, $callable_calls );
		self::assertSame( array( 'resolved-guide' ), array_column( $sections, 'id' ) );
		self::assertSame( '<p>Resolved once.</p>', $sections[0]['content'] );
	}

	public function test_callable_failure_keeps_the_original_stable_id_and_summary(): void {
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] =
			static function ( array $sections ): array {
				$sections[] = array(
					'id'      => 'failed-guide',
					'summary' => 'Failed <guide>',
					'content' => static function (): void {
						throw new \RuntimeException( 'Fixture failure' );
					},
				);

				return $sections;
			};

		$renderer = new DocumentationHookRenderer();
		$sections = $renderer->prepare_sections( 'ran_booster_documentation_sections_before_about', 'https://example.test/documentation', 'site' );

		ob_start();
		$renderer->render_prepared_sections( $sections );
		$html = (string) ob_get_clean();

		self::assertSame( array( 'failed-guide' ), array_column( $sections, 'id' ) );
		self::assertStringContainsString( '<summary>Failed &lt;guide&gt;</summary>', $html );
		self::assertStringContainsString( 'An add-on guide is temporarily unavailable. Check plugin compatibility and the error log.', $html );
	}

	public function test_string_content_matching_php_function_names_is_rendered_as_text_not_invoked(): void {
		$invokable = new class() {
			public function __invoke(): void {
				echo '<p>Invokable object rendered.</p>';
			}
		};

		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] =
			static function ( array $sections ) use ( $invokable ): array {
				$sections[] = array(
					'id'      => 'string-time',
					'summary' => 'Time literal',
					'content' => 'time',
				);
				$sections[] = array(
					'id'      => 'string-date',
					'summary' => 'Date literal',
					'content' => 'date',
				);
				$sections[] = array(
					'id'      => 'invokable-object',
					'summary' => 'Invokable guide',
					'content' => $invokable,
				);

				return $sections;
			};

		$sections = ( new DocumentationHookRenderer() )->prepare_sections(
			'ran_booster_documentation_sections_before_about',
			'https://example.test/documentation',
			'site'
		);

		self::assertCount( 3, $sections );
		self::assertSame( 'time', $sections[0]['content'] );
		self::assertSame( 'date', $sections[1]['content'] );
		self::assertSame( '<p>Invokable object rendered.</p>', $sections[2]['content'] );
	}

	public function test_throwing_section_filter_is_isolated_logged_and_returns_empty(): void {
		$this->start_log_capture();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] =
			static function (): never {
				throw new \RuntimeException( 'section-filter-boom' );
			};

		$sections = ( new DocumentationHookRenderer() )->prepare_sections(
			'ran_booster_documentation_sections_before_about',
			'https://example.test/documentation',
			'site'
		);

		self::assertSame( array(), $sections );
		self::assertSame(
			array(
				'[ran-booster] documentation section filter failed {"source":"admin","step":"documentation_section_filter","event":"ran_booster_documentation_sections_before_about","provider":"","exception_class":"RuntimeException","exception_code":"0"}',
			),
			$this->captured_log_lines()
		);
	}

	public function test_render_section_and_admin_card_emit_exact_surface_shells_and_strip_reserved_attrs(): void {
		ob_start();
		DocumentationHookRenderer::render_section( 'ran-booster-sample', 'Sample <Title>', '<p>Body</p>', true );
		$section_html = (string) ob_get_clean();

		self::assertStringContainsString( '<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">', $section_html );
		self::assertStringContainsString( '<details id="ran-booster-sample" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1" open>', $section_html );
		self::assertStringContainsString( '<summary>Sample &lt;Title&gt;</summary>', $section_html );
		self::assertStringContainsString( '<div class="ran-booster-documentation__content ran-booster-disclosure__body"><p>Body</p></div>', $section_html );
		self::assertStringEndsWith( '</div></div></div>', trim( $section_html ) );

		$open = \RAN\Admin\Component\AdminCard::open_markup(
			'overview',
			tag: 'section',
			id: 'card-1',
			classes: array( 'ran-booster-panel' ),
			footed: true,
			aria_labelledby: 'card-heading',
			attributes: array(
				'data-extra' => '1',
				'class'      => 'ignored',
			)
		);
		self::assertSame(
			'<section id="card-1" class="ran-booster-panel ran-booster-card" data-ran-booster-card="overview" aria-labelledby="card-heading" data-extra="1"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content ran-booster-card__content--footed">',
			$open
		);
	}
}
