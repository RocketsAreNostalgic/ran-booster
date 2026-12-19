<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;

final class PackageIndexFilterControlsTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_dashboard_test_multisite']
		);
	}

	/**
	 * @return array<string, array{PackagePagePresenter, string, string, string}>
	 */
	public static function package_types(): array {
		return array(
			'plugins' => array(
				PackagePagePresenter::plugin(),
				'ran-booster-plugins',
				'plugin',
				'plugins',
			),
			'themes'  => array(
				PackagePagePresenter::theme(),
				'ran-booster-themes',
				'theme',
				'themes',
			),
		);
	}

	#[DataProvider( 'package_types' )]
	public function test_status_filter_keeps_its_value_and_disables_only_failed_without_activity( PackagePagePresenter $package_view, string $page_slug, string $type ): void {
		$state = array(
			'search'    => 'Release',
			'provider'  => '',
			'source'    => '',
			'policy'    => '',
			'attention' => 'failed',
		);
		$html  = $this->render( $package_view, $state, 4, array(), array(), false, true );
		self::assertStringContainsString( '<label class="screen-reader-text" for="ran-booster-' . $type . '-attention-filter">Filter by status</label>', $html );
		self::assertMatchesRegularExpression( '/name="attention">\s*<option value="">All statuses<\/option>\s*<option value="failed"\s+selected="selected">Update failed<\/option>\s*<option value="paused"\s*>Paused<\/option>/', $html );
		self::assertStringContainsString( 'type="hidden" name="attention" value="failed"', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=' . $page_slug . '">Clear filters</a>', $html );

		$html = $this->render( $package_view, array( 'attention' => '' ) + $state, 4, array(), array(), false, false );
		self::assertStringContainsString( 'name="attention">', $html );
		self::assertMatchesRegularExpression( '/<option value="failed"\s*disabled="disabled">Update failed<\/option>/', $html );
		self::assertStringNotContainsString( 'name="attention" value=', $html );

		// Paused needs no Activity, so it stays selectable and kept.
		$html = $this->render( $package_view, array( 'attention' => 'paused' ) + $state, 4, array(), array(), false, false );
		self::assertMatchesRegularExpression( '/<option value="paused"\s+selected="selected">Paused<\/option>/', $html );
		self::assertStringContainsString( 'type="hidden" name="attention" value="paused"', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_it_renders_the_shared_selected_query_contract(
		PackagePagePresenter $package_view,
		string $page_slug,
		string $type,
		string $plural
	): void {
		$html = $this->render(
			$package_view,
			array(
				'search'   => 'Release Plugin',
				'provider' => 'gh',
				'source'   => 'release_asset',
				'policy'   => 'automatic',
			),
			4,
			array(
				array(
					'code'  => 'gh',
					'label' => 'GitHub',
				),
				array(
					'code'  => 'bb',
					'label' => 'Bitbucket',
				),
			)
		);
		$this->assert_collection_structure( $html, $type, true );

		self::assertStringContainsString( '<header class="ran-booster-package-heading-row ran-booster-identity-header">', $html );
		self::assertStringContainsString(
			'<h2 class="ran-booster-package-heading ran-booster-page-heading__title">Managed ' . ucfirst( $plural ) . '</h2>',
			$html
		);
		$primary_action_class = \RAN\Admin\Component\ButtonClasses::primary( false, true );
		// Reading order: the heading precedes the action link, inside the one row.
		self::assertLessThan( (int) strpos( $html, 'class="' . $primary_action_class . '"' ), (int) strpos( $html, 'ran-booster-package-heading ran-booster-page-heading__title' ) );
		self::assertStringContainsString(
			'class="' . $primary_action_class . '" href="https://example.test/wp-admin/admin.php?page=' . $page_slug . '-create"',
			$html
		);
		self::assertStringNotContainsString( 'wp-heading-inline', $html );
		self::assertStringNotContainsString( 'page-title-action', $html );
		self::assertStringContainsString( 'class="ran-booster-package-list-filters"', $html );
		self::assertStringContainsString( 'class="ran-booster-package-list-search search-form"', $html );
		self::assertStringContainsString( 'class="ran-booster-package-list-controls"', $html );
		self::assertStringContainsString( 'method="get"', $html );
		self::assertStringContainsString( 'action="https://example.test/wp-admin/admin.php"', $html );
		self::assertStringContainsString( 'name="page" value="' . $page_slug . '"', $html );
		self::assertStringContainsString( 'type="hidden" name="s" value="Release Plugin"', $html );
		self::assertStringContainsString( 'type="search" name="s" value="Release Plugin"', $html );
		// The search purpose sits inside the empty field, and the associated label stays for assistive technology.
		self::assertStringContainsString( '<label class="screen-reader-text" for="ran-booster-' . $type . '-search">Search managed ' . $plural . '</label>', $html );
		self::assertStringContainsString( 'id="ran-booster-' . $type . '-search" class="wp-filter-search" type="search" name="s" value="Release Plugin" placeholder="Search managed ' . $plural . '"', $html );
		self::assertMatchesRegularExpression( '/name="provider"[\s\S]*value="gh"\s+selected="selected"[\s\S]*>GitHub</', $html );
		self::assertMatchesRegularExpression( '/name="source"[\s\S]*value="release_asset"\s+selected="selected"/', $html );
		self::assertMatchesRegularExpression( '/name="policy"[\s\S]*value="automatic"\s+selected="selected"/', $html );
		self::assertStringContainsString( ' is-neutral is-outline" type="submit">Filter</button>', $html );
		self::assertStringContainsString( ' is-neutral is-outline" type="submit">Search</button>', $html );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/admin.php?page=' . $page_slug . '">Clear filters</a>',
			$html
		);
		self::assertStringContainsString( 'class="tablenav top ran-booster-package-toolbar"', $html );
		self::assertStringContainsString( 'class="tablenav-pages one-page"', $html );
		self::assertStringContainsString( '<div class="ran-booster-data-table-wrap ran-booster-package-table-wrap">' . "\n" . '<table class="wp-list-table widefat plugins ran-booster-package-table" data-package-type="' . $type . '">', $html );
		self::assertStringContainsString( '<span class="displaying-num">0 of 4 items</span>', $html );
		self::assertStringContainsString( 'Install another ' . $type, $html );
		self::assertStringNotContainsString( 'data-ran-booster-bulk-form', $html );
		self::assertStringContainsString( 'No managed ' . $plural . ' match the current filters.', $html );
		self::assertStringNotContainsString( 'ran-booster-package-empty-state', $html );
		self::assertStringNotContainsString( 'Add your first ' . $type, $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_filtered_list_install_entry_carries_only_return_context( PackagePagePresenter $package_view, string $page_slug, string $type, string $plural ): void {
		unset( $plural );
		$html = $this->render(
			$package_view,
			array(
				'search'   => 'release',
				'provider' => 'gh',
				'source'   => 'branch',
				'policy'   => 'manual',
			),
			1,
			array(
				array(
					'code'  => 'gh',
					'label' => 'GitHub',
				),
			),
			array(
				'return_type'     => $type,
				'return_s'        => 'release',
				'return_provider' => 'gh',
				'return_source'   => 'branch',
				'return_policy'   => 'manual',
			)
		);
		self::assertStringContainsString( 'page=' . $page_slug . '-create&amp;return_type=' . $type . '&amp;return_s=release&amp;return_provider=gh&amp;return_source=branch&amp;return_policy=manual', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_raw_empty_inventory_offers_prominent_first_package_onboarding(
		PackagePagePresenter $package_view,
		string $page_slug,
		string $type,
		string $plural
	): void {
		$html = $this->render(
			$package_view,
			array(
				'search'   => '',
				'provider' => '',
				'source'   => '',
				'policy'   => '',
			),
			0,
			array()
		);
		$this->assert_collection_structure( $html, $type, false );

		self::assertStringNotContainsString( 'ran-booster-package-list-controls', $html );
		self::assertStringNotContainsString( 'class="page-title-action"', $html );
		self::assertStringContainsString( '<div class="ran-booster-package-empty-state">', $html );
		self::assertStringNotContainsString( '<table', $html );
		self::assertStringNotContainsString( '<thead', $html );
		self::assertStringNotContainsString( '<th ', $html );
		self::assertStringNotContainsString( 'ran-booster-data-table-wrap', $html );
		$this->assert_empty_state_is_inside_card( $html, $type );
		self::assertStringContainsString( '<h3>Add your first ' . $type . '</h3>', $html );
		self::assertStringContainsString( 'No ' . $plural . ' are managed by Booster yet.', $html );
		self::assertStringContainsString(
			'class="ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid" href="https://example.test/wp-admin/admin.php?page=' . $page_slug . '-create">Add your first ' . $type . '</a>',
			$html
		);
		self::assertStringNotContainsString( 'ran-booster-package-toolbar', $html );
		self::assertStringNotContainsString( 'data-ran-booster-bulk-form', $html );
		self::assertStringNotContainsString( 'Install another ' . $type, $html );
		self::assertStringNotContainsString( 'match the current filters', $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_network_package_indexes_keep_every_package_route_on_the_network_admin_base(
		PackagePagePresenter $package_view,
		string $page_slug,
		string $type,
		string $plural
	): void {
		unset( $plural );
		$GLOBALS['ran_booster_package_view_multisite']   = true;
		$GLOBALS['ran_booster_dashboard_test_multisite'] = true;
		$html = $this->render(
			$package_view,
			array(
				'search'   => 'release',
				'provider' => '',
				'source'   => '',
				'policy'   => '',
			),
			1,
			array()
		);
		$this->assert_collection_structure( $html, $type, true );

		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=' . $page_slug . '-create"', $html );
		self::assertStringContainsString( 'action="https://example.test/wp-admin/network/admin.php"', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=' . $page_slug . '">Clear filters</a>', $html );
		self::assertStringNotContainsString( 'https://example.test/wp-admin/admin.php?page=' . $page_slug, $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_filtered_empty_list_keeps_the_table_row_instead_of_the_first_run_block(
		PackagePagePresenter $package_view,
		string $page_slug,
		string $type,
		string $plural
	): void {
		unset( $page_slug );
		$html = $this->render(
			$package_view,
			array(
				'search'   => 'nothing-matches',
				'provider' => '',
				'source'   => '',
				'policy'   => '',
			),
			3,
			array()
		);

		self::assertStringContainsString( '<table class="wp-list-table widefat plugins ran-booster-package-table" data-package-type="' . $type . '">', $html );
		self::assertStringContainsString( '<thead>', $html );
		self::assertMatchesRegularExpression( '/<tr>\s*<td class="hide-if-no-js"><\/td>\s*<td colspan="3">\s*No managed ' . $plural . ' match the current filters\./', $html );
		self::assertStringNotContainsString( 'ran-booster-package-empty-state', $html );
		self::assertStringNotContainsString( 'Add your first ' . $type, $html );
	}

	#[DataProvider( 'package_types' )]
	public function test_unavailable_list_keeps_the_table_and_notice_instead_of_the_first_run_block(
		PackagePagePresenter $package_view,
		string $page_slug,
		string $type,
		string $plural
	): void {
		unset( $page_slug, $plural );
		$html = $this->render(
			$package_view,
			array(
				'search'   => '',
				'provider' => '',
				'source'   => '',
				'policy'   => '',
			),
			0,
			array(),
			array(),
			true
		);

		self::assertStringContainsString( '<table class="wp-list-table widefat plugins ran-booster-package-table" data-package-type="' . $type . '">', $html );
		self::assertStringContainsString( '<td colspan="4">Package settings could not be loaded. Review the notice above.</td>', $html );
		self::assertStringNotContainsString( 'ran-booster-package-empty-state', $html );
		self::assertStringNotContainsString( 'Add your first ' . $type, $html );
	}

	private function assert_empty_state_is_inside_card( string $html, string $type ): void {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $document );
		$this->assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-' . $type . '-collection"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content ")]/div[@class="ran-booster-package-empty-state"]/h3' );
		$this->assert_xpath_count( 1, $xpath, '//div[@class="ran-booster-package-empty-state"]/a[contains(@class, "ran-wp-ui-button")]' );
	}

	private function assert_xpath_count( int $expected, \DOMXPath $xpath, string $expression ): void {
		$nodes = $xpath->query( $expression );
		self::assertNotFalse( $nodes );
		self::assertCount( $expected, $nodes );
	}

	private function assert_collection_structure( string $html, string $type, bool $has_controls ): void {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $document );
		$host  = '//*[@id="ran-booster-' . $type . '-collection"]';
		$this->assert_xpath_count( 1, $xpath, $host . '[@data-ran-booster-card="' . $type . 's" and contains(concat(" ", normalize-space(@class), " "), " ran-booster-card ") and contains(concat(" ", normalize-space(@class), " "), " ran-booster-package-collection ")]' );
		$this->assert_xpath_count( $has_controls ? 1 : 0, $xpath, $host . '//table[@data-package-type="' . $type . '"]' );
		$this->assert_xpath_count( $has_controls ? 1 : 0, $xpath, $host . '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-package-collection__toolbar ")]' );
		$this->assert_xpath_count( $has_controls ? 2 : 0, $xpath, $host . '//form[@method="get"]' );
		$this->assert_xpath_count( 0, $xpath, '//form//form' );
	}

	/**
	 * @param array{search:string,provider:string,source:string,policy:string} $package_list_state
	 * @param list<array{code:string,label:string}>                           $package_provider_options
	 * @param array<string,string>                                           $package_return_args
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads these parameters as local template variables.
	private function render(
		PackagePagePresenter $package_view,
		array $package_list_state,
		int $package_list_total,
		array $package_provider_options,
		array $package_return_args = array(),
		bool $package_list_unavailable = false,
		bool $package_attention_enabled = false
	): string {
		$packages                  = array();
		$package_providers         = array();
		$package_activity          = array(
			'items'       => array(),
			'unavailable' => false,
		);
		$package_extension_rows    = array();
		$package_extension_actions = array();
		$messages                  = array();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';

		return (string) ob_get_clean();
	}
}
