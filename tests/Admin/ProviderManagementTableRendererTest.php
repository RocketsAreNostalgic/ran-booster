<?php
/**
 * Focused DOM, accessibility, escaping, and pagination tests for ProviderManagementTableRenderer.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ProviderManagementTableRenderer;

/** Contracts for ProviderManagementTableRenderer schemas, accessibility hooks, result rows, and pagination controls. */
final class ProviderManagementTableRendererTest extends TestCase {

	/**
	 * @param list<string> $expected_columns
	 */
	#[DataProvider( 'schema_cases' )]
	public function test_renders_bounded_schema_accessible_frame_toolbar_and_escaping(
		string $type,
		string $caption,
		array $expected_columns
	): void {
		$rendered_columns = array();
		$html             = $this->render(
			$type,
			array( array( 'value' => 'Profile <one>' ), array( 'value' => 'Profile <two>' ) ),
			static function ( array $row, string $column ) use ( &$rendered_columns ): void {
				if ( 'Profile <one>' === $row['value'] ) {
					$rendered_columns[] = $column;
				}
				echo '<span data-cell="' . esc_attr( $column ) . '">' . esc_html( $row['value'] ) . '</span>';
			},
			render_toolbar: static function (): void {
				echo '<form data-test-toolbar></form>';
			}
		);
		$xpath            = $this->xpath( $html );
		$column_count     = count( $expected_columns );

		self::assertSame( $expected_columns, $rendered_columns );
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(//div[@class="ran-booster-collection"]/*[1][@class="ran-booster-collection__toolbar"]/form[@data-test-toolbar]'
				. '/ancestor::div[@class="ran-booster-collection"]/*[2][@class="ran-booster-data-table-wrap" and @role="region" and @tabindex="0" and @aria-label="' . $caption . '"]'
				. '/table[@class="ran-booster-data-table ran-booster-provider-management-table ran-booster-provider-management-table--' . $type . '"])'
			)
		);
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(//div[@class="ran-booster-collection"]/div[@class="ran-booster-data-table-wrap"]/following-sibling::div[@class="ran-booster-provider-table-navigation"])'
			)
		);
		self::assertSame( 1.0, $xpath->evaluate( 'count(//table/caption[@class="screen-reader-text" and normalize-space(.)="' . $caption . '"])' ) );
		self::assertSame( (float) $column_count, $xpath->evaluate( 'count(//table//th)' ) );
		self::assertSame( (float) $column_count, $xpath->evaluate( 'count(//table/thead/tr/th[@scope="col"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//table/thead/tr/th[@scope="col"]/span[@class="screen-reader-text" and text()="Actions"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//table/tbody)' ) );
		self::assertSame( (float) ( 2 * $column_count ), $xpath->evaluate( 'count(//table/tbody/tr/td)' ) );
		self::assertSame( (float) ( 2 * $column_count ), $xpath->evaluate( 'count(//table/tbody/tr/td[@data-label])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//table/tbody/tr/td[@class="ran-booster-provider-management-table__actions" and @data-label="Actions"]/div[@class="ran-booster-actions"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//table//*[contains(@class,"__result")])' ) );
		self::assertStringContainsString( 'Profile &lt;one&gt;', $html );
		self::assertStringContainsString( 'orderby=name&amp;next=&lt;unsafe&gt;', $html );
		self::assertStringNotContainsString( 'Profile <one>', $html );
	}

	/** @return iterable<string, array{string, string, list<string>}> */
	public static function schema_cases(): iterable {
		yield 'access credentials' => array(
			ProviderManagementTableRenderer::ACCESS,
			'Credentials',
			array( 'name', 'kind', 'scope', 'usage', 'health', 'actions' ),
		);
		yield 'webhook secrets' => array(
			ProviderManagementTableRenderer::WEBHOOK,
			'Webhook secrets',
			array( 'name', 'scope', 'usage', 'health', 'actions' ),
		);
	}

	public function test_each_record_is_a_row_group_with_an_optional_full_width_result_row(): void {
		$result_rows = array();
		$html        = $this->render(
			ProviderManagementTableRenderer::ACCESS,
			array( array( 'value' => 'none' ), array( 'value' => 'hidden' ), array( 'value' => 'shown' ) ),
			static function ( array $row, string $column ) use ( &$result_rows ): void {
				if ( 'result' === $column ) {
					$result_rows[] = $row['value'];
					echo '<div data-result="' . esc_attr( $row['value'] ) . '"></div>';
				}
			},
			result_visibility: static fn ( array $row ): ?bool => match ( $row['value'] ) {
				'hidden' => false,
				'shown'  => true,
				default  => null,
			}
		);
		$xpath       = $this->xpath( $html );

		self::assertSame( array( 'hidden', 'shown' ), $result_rows );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-collection__toolbar")])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//table/tbody)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//table/tbody[1]/tr)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//table/tbody[2]/tr[@class="ran-booster-provider-management-table__result" and @hidden]/td[@colspan="6" and @class="ran-booster-provider-management-table__result-cell" and not(@data-label)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//table/tbody[3]/tr[@class="ran-booster-provider-management-table__result" and not(@hidden)]/td[@colspan="6" and @class="ran-booster-provider-management-table__result-cell" and not(@data-label)]/div[@data-result="shown"])' ) );
	}

	public function test_escapes_empty_state_without_invoking_row_callback_and_rejects_unknown_type(): void {
		$callback_invoked = false;
		$html             = $this->render(
			ProviderManagementTableRenderer::WEBHOOK,
			array(),
			static function () use ( &$callback_invoked ): void {
				$callback_invoked = true;
			},
			'No <matching> secrets.'
		);

		self::assertFalse( $callback_invoked );
		self::assertStringContainsString( '<td colspan="5">No &lt;matching&gt; secrets.</td>', $html );

		$this->expectException( InvalidArgumentException::class );
		$this->render( 'credentialish', array(), static function (): void {} );
	}

	public function test_pagination_escapes_fields_preserves_auto_submit_fallback_and_toggles_page_size(): void {
		$html  = $this->render(
			ProviderManagementTableRenderer::ACCESS,
			array(),
			static function (): void {},
			'No credentials.',
			array(
				'item_count_label' => '21 <items>',
				'page_label'       => 'Page 2 & 3',
				'current'          => 2,
				'pages'            => 3,
				'per_page'         => 50,
				'action_url'       => 'https://example.test/wp-admin/admin.php?mode=<unsafe>',
				'hidden_fields'    => array(
					'page' => 'ran-booster',
					'tab'  => 'gh"><unsafe',
				),
				'previous_url'     => 'https://example.test/list?paged=1&mode=<unsafe>',
				'next_url'         => 'https://example.test/list?paged=3&mode=<unsafe>',
			)
		);
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( '21 &lt;items&gt;', $html );
		self::assertStringContainsString( 'Page 2 &amp; 3', $html );
		self::assertStringContainsString( 'name="tab" value="gh&quot;&gt;&lt;unsafe"', $html );
		self::assertStringContainsString( 'paged=1&amp;mode=&lt;unsafe&gt;', $html );
		self::assertStringContainsString( 'paged=3&amp;mode=&lt;unsafe&gt;', $html );
		self::assertStringNotContainsString( 'onchange', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//label[@for="ran-booster-credential-page-size" and text()="Rows"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@id="ran-booster-credential-page-size" and @name="per_page" and @data-ran-booster-auto-submit]/option[@value="50" and @selected])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[select[@data-ran-booster-auto-submit]]/button[@type="submit" and contains(@class,"screen-reader-text") and text()="Apply"])' ) );

		foreach ( array( 0, 1 ) as $pages ) {
			$single = $this->render( ProviderManagementTableRenderer::ACCESS, array(), static function (): void {}, 'Empty', array( 'pages' => $pages ) );
			self::assertStringContainsString( '<span>1 item</span>', $single );
			self::assertStringContainsString( 'name="per_page"', $single );
			foreach ( array( 'Page 1 of 1', 'paged=', '<svg', 'Previous page', 'Next page' ) as $omitted ) {
				self::assertStringNotContainsString( $omitted, $single );
			}
		}

		$single_hidden_size = $this->render(
			ProviderManagementTableRenderer::WEBHOOK,
			array(),
			static function (): void {},
			'Empty',
			array(
				'item_count_label' => '4 of 16 secrets',
				'page_size'        => false,
				'pages'            => 1,
				'current'          => 1,
			)
		);
		self::assertStringContainsString( '<span>4 of 16 secrets</span>', $single_hidden_size );
		foreach ( array( 'Rows', 'name="per_page"', 'Page 1 of 1', 'paged=', '<svg', 'Previous page', 'Next page' ) as $omitted ) {
			self::assertStringNotContainsString( $omitted, $single_hidden_size );
		}

		$paged_hidden_size = $this->render(
			ProviderManagementTableRenderer::WEBHOOK,
			array(),
			static function (): void {},
			'Empty',
			array(
				'item_count_label' => '4 of 16 secrets',
				'page_size'        => false,
				'pages'            => 2,
				'current'          => 1,
			)
		);
		self::assertStringContainsString( '<span>4 of 16 secrets</span>', $paged_hidden_size );
		self::assertStringNotContainsString( 'Rows', $paged_hidden_size );
		self::assertStringNotContainsString( 'name="per_page"', $paged_hidden_size );
		self::assertStringContainsString( 'Next page', $paged_hidden_size );
	}

	#[TestWith( array( 1 ) )]
	#[TestWith( array( 2 ) )]
	#[TestWith( array( 3 ) )]
	public function test_page_controls_have_named_chevrons_and_only_available_destinations_are_links( int $current ): void {
		$xpath = $this->xpath(
			$this->render(
				ProviderManagementTableRenderer::WEBHOOK,
				array(),
				static function (): void {},
				'Empty',
				array(
					'current'      => $current,
					'pages'        => 3,
					'page_label'   => "Page {$current} of 3",
					'previous_url' => 'https://example.test/list?paged=' . ( $current - 1 ),
					'next_url'     => 'https://example.test/list?paged=' . ( $current + 1 ),
				)
			)
		);
		$nav   = '//div[@class="ran-booster-provider-table-navigation"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $nav . '//span[text()="Page ' . $current . ' of 3"])' ) );
		foreach ( array(
			'Previous page' => $current - 1,
			'Next page'     => $current + 1,
		) as $label => $target ) {
			$control = $nav . '//*[span[@class="screen-reader-text" and text()="' . $label . '"]]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $control . '/svg[@aria-hidden="true" and @focusable="false"]/path[@d])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $control . '[contains(@class,"ran-wp-ui-button is-neutral is-outline") and not(contains(@class,"is-compact"))])' ) );
			if ( $target >= 1 && $target <= 3 ) {
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $control . '[self::a and @href="https://example.test/list?paged=' . $target . '" and not(@aria-disabled) and not(@tabindex)])' ) );
			} else {
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $control . '[self::span and @role="link" and @aria-disabled="true" and not(@href) and not(@tabindex)])' ) );
			}
		}
	}

	/**
	 * @param list<array<string, mixed>>                   $rows
	 * @param \Closure(array<string, mixed>, string): void $render_cell
	 * @param array<string, mixed>                         $pagination_overrides
	 * @param (\Closure(array<string, mixed>): ?bool)|null $result_visibility
	 * @param (\Closure(): void)|null                      $render_toolbar
	 */
	private function render(
		string $type,
		array $rows,
		\Closure $render_cell,
		string $empty_message = 'Nothing found.',
		array $pagination_overrides = array(),
		?\Closure $result_visibility = null,
		?\Closure $render_toolbar = null
	): string {
		$pagination = array_merge(
			array(
				'item_count_label' => '1 item',
				'page_label'       => 'Page 1 of 1',
				'current'          => 1,
				'pages'            => 1,
				'per_page'         => 20,
				'action_url'       => 'https://example.test/wp-admin/admin.php',
				'hidden_fields'    => array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
					'view' => 'credentials',
				),
				'previous_url'     => 'https://example.test/list?paged=1',
				'next_url'         => 'https://example.test/list?paged=1',
			),
			$pagination_overrides
		);

		ob_start();
		try {
			( new ProviderManagementTableRenderer() )->render(
				$type,
				$rows,
				$empty_message,
				$render_cell,
				array_fill_keys(
					array( 'name', 'kind', 'scope', 'usage', 'health' ),
					'https://example.test/list?orderby=name&next=<unsafe>'
				),
				$pagination,
				$result_visibility,
				$render_toolbar
			);

			return (string) ob_get_clean();
		} catch ( \Throwable $error ) {
			ob_end_clean();
			throw $error;
		}
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		return new DOMXPath( $document );
	}
}
