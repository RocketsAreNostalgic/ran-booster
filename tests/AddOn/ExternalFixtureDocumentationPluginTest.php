<?php
/** Tests the external documentation fixture against the Booster add-on API. */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Isolates incompatible API constants while exercising all filters from one compatible load. */
final class ExternalFixtureDocumentationPluginTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_plugin_is_harmless_when_booster_is_absent_or_the_api_is_incompatible(): void {
		$this->load_fixture_plugin();
		$this->assert_no_documentation_filters();

		define( 'RAN_BOOSTER_ADDON_API_VERSION', 15 );
		$this->load_fixture_plugin();
		$this->assert_no_documentation_filters();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_plugin_registers_provider_documentation_chapters_and_articles(): void {
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 18 );
		$this->load_fixture_plugin();

		$sections = $this->run_hook(
			'ran_booster_documentation_sections_after_provider_gh',
			array(),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			'site'
		);

		self::assertCount( 1, $sections );
		self::assertSame( 'ran-booster-fixture-documentation', $sections[0]['id'] );
		self::assertSame( 'Fixture documentation', $sections[0]['summary'] );

		self::assertSame(
			'<p data-ran-booster-fixture-documentation-url="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=documentation" data-ran-booster-fixture-documentation-scope="site">Fixture documentation</p>',
			$sections[0]['content']
		);

		$chapters = $this->run_hook( 'ran_booster_documentation_chapters', array(), 'https://example.test/documentation', 'site' );
		$sections = $this->run_hook( 'ran_booster_documentation_sections_before_about', array(), 'https://example.test/documentation', 'site', null );
		self::assertSame(
			array(
				array(
					'id'    => 'fixture-guidance',
					'title' => 'Fixture guidance',
				),
			),
			$chapters
		);
		self::assertSame( array( 'fixture-overview', 'fixture-details' ), array_column( $sections, 'id' ) );
		self::assertSame( array( 'fixture-guidance', 'fixture-guidance' ), array_column( $sections, 'chapter' ) );
	}

	private function assert_no_documentation_filters(): void {
		self::assertArrayNotHasKey( 'ran_booster_documentation_sections_after_provider_gh', $GLOBALS['ran_booster_external_fixture_addon_actions'] );
		self::assertArrayNotHasKey( 'ran_booster_documentation_chapters', $GLOBALS['ran_booster_external_fixture_addon_actions'] );
		self::assertArrayNotHasKey( 'ran_booster_documentation_sections_before_about', $GLOBALS['ran_booster_external_fixture_addon_actions'] );
	}

	private function load_fixture_plugin(): void {
		$GLOBALS['ran_booster_external_fixture_addon_actions'] = array();
		require dirname( __DIR__ ) . '/fixtures/ran-booster-fixture-documentation/ran-booster-fixture-documentation.php';
		$this->run_hook( 'plugins_loaded' );
	}

	/** Require a single registration before dispatching the action or filter. */
	private function run_hook( string $hook, mixed ...$arguments ): mixed {
		$callbacks = $GLOBALS['ran_booster_external_fixture_addon_actions'][ $hook ] ?? array();
		self::assertCount( 1, $callbacks, sprintf( 'The %s callback must be registered once.', $hook ) );

		return $callbacks[0]( ...$arguments );
	}
}
