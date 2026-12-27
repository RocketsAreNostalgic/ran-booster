<?php
/**
 * Behavioral contracts for OnboardingPresenter inventory, presentation mode, provider summaries, and paused state.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\OnboardingPresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\Plugin;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';

/** Verifies OnboardingPresenter inventory totals, presentation mode resolution, provider summaries, and paused state. */
final class OverviewPresenterTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_inventory_presentation_mode_provider_summaries_and_paused_state_contracts(): void {
		// Inventory counts disabled packages and partial failure never claims zero or complete.
		$this->reset_overview_globals();
		$plugin = new Plugin();
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$result = $this->present( $this->plugins( array( $plugin ) ), $this->themes( array( new Theme() ) ) );

		self::assertSame( 1, $result['inventory']['plugins'], 'inventory plugins' );
		self::assertSame( 1, $result['inventory']['themes'], 'inventory themes' );
		self::assertTrue( $result['inventory']['complete'], 'inventory complete' );
		self::assertSame( array( 'branch' => 2 ), $this->segment_counts( $result, 0 ), 'source segments' );
		self::assertSame(
			array(
				'manual'   => 1,
				'disabled' => 1,
			),
			$this->segment_counts( $result, 1 ),
			'updates segments'
		);
		self::assertSame( array( 'inactive' => 2 ), $this->segment_counts( $result, 2 ), 'WordPress segments' );
		self::assertSame( 1, $GLOBALS['ran_booster_overview_plugin_calls'], 'plugin repo reads' );
		self::assertSame( 1, $GLOBALS['ran_booster_overview_theme_calls'], 'theme repo reads' );
		self::assertSame(
			array(
				'available' => false,
				'records'   => array(),
			),
			$result['activity'],
			'activity unavailable'
		);
		self::assertSame( array( 'ready' => true ), $result['storage_summary'], 'storage summary' );

		$partial = $this->present( $this->plugins( null ), $this->themes( array( new Theme() ) ) );
		self::assertSame(
			array(
				'plugins'    => null,
				'themes'     => 1,
				'complete'   => false,
				'indicators' => null,
			),
			$partial['inventory'],
			'partial failure inventory'
		);

		// Presentation mode reads explicit choices on each request and automatic tracks complete empty inventory.
		$this->reset_overview_globals();
		$empty_plugins = $this->plugins( array() );
		$empty_themes  = $this->themes( array() );
		self::assertSame( 'dashboard', $this->present( $empty_plugins, $empty_themes )['view'], 'unset option' );
		foreach ( array( '', 'invalid', array(), 'dashboard', 'onboarding', 'dashboard' ) as $choice ) {
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = $choice;
			$label = is_string( $choice ) ? "choice:$choice" : 'choice:array';
			self::assertSame( 'onboarding' === $choice ? 'onboarding' : 'dashboard', $this->present( $empty_plugins, $empty_themes )['view'], $label );
		}

		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'automatic';
		foreach ( array(
			'automatic empty'      => array( $empty_plugins, $empty_themes, 'onboarding' ),
			'automatic plugin'     => array( $this->plugins( array( new Plugin() ) ), $empty_themes, 'dashboard' ),
			'automatic theme'      => array( $empty_plugins, $this->themes( array( new Theme() ) ), 'dashboard' ),
			'automatic incomplete' => array( $this->plugins( null ), $empty_themes, 'dashboard' ),
		) as $case => list( $p_repo, $t_repo, $expected_view ) ) {
			self::assertSame( $expected_view, $this->present( $p_repo, $t_repo )['view'], $case );
		}

		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'onboarding';
		self::assertSame( 'onboarding', $this->present( $this->plugins( array( new Plugin() ) ), $empty_themes )['view'], 'explicit onboarding' );

		// Provider facts scope to provider tabs without inventing admission for unknown tabs.
		$this->reset_overview_globals();
		$fact = static fn ( bool $admitted, ?string $message = null ): array => array(
			'admitted' => $admitted,
			'message'  => $message,
		);
		foreach ( array( 'GitHub is unavailable because Alpha could not load.', null ) as $message ) {
			$case              = null === $message ? 'without message' : 'with failure message';
			$provider_overview = $this->present(
				$empty_plugins,
				$empty_themes,
				providers: array( 'gh', 'bb', 'unknown' ),
				provider_facts: array(
					'gh'     => $fact( false, $message ),
					'bb'     => $fact( true ),
					'hidden' => $fact( true ),
				)
			);
			self::assertSame( array( 'gh', 'bb', 'unknown' ), array_column( $provider_overview['provider_summaries'], 'code' ), $case );
			self::assertSame( array( false, true, null ), array_column( $provider_overview['provider_summaries'], 'admitted' ), $case );
			self::assertSame( array( $message, null, null ), array_column( $provider_overview['provider_summaries'], 'message' ), $case );
			self::assertCount( 3, $provider_overview['provider_links'], $case );
		}

		// Paused counts surface lines and only a moved address creates an attention item.
		$this->reset_overview_globals();
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		$counts                                        = array(
			'branch_sources' => array(
				'plugin' => 3,
				'theme'  => 1,
			),
		);

		$paused_overview = $this->present( $empty_plugins, $empty_themes, paused_counts: $counts );
		self::assertCount( 1, $paused_overview['paused'], 'paused lines' );
		self::assertStringEndsWith( 'page=ran-booster-settings#ran-booster-general-branch_sources', $paused_overview['paused'][0]['url'] );
		self::assertSame( array( '3 plugins', '1 theme' ), array_column( $paused_overview['paused'][0]['parts'], 'label' ) );
		self::assertStringEndsWith( 'page=ran-booster-themes&attention=paused', $paused_overview['paused'][0]['parts'][1]['url'] );
		self::assertFalse( $paused_overview['paused'][0]['lapsed'] );
		self::assertSame( array(), $paused_overview['attention']['items'] );

		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array(
				'branch_sources'         => true,
				'branch_sources_address' => 'elsewhere.test',
			)
		);
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		$attention = $this->present( $empty_plugins, $empty_themes, paused_counts: $counts )['attention'];
		self::assertSame( array( 'paused' ), array_column( $attention['items'], 'type' ) );
		self::assertSame( array( false ), array_column( $attention['items'], 'critical' ) );
		self::assertSame( array( null ), array_column( $attention['items'], 'time' ) );
		self::assertStringEndsWith( 'page=ran-booster-settings#ran-booster-general-branch_sources', $attention['items'][0]['url'] );
		self::assertSame( array(), $this->present( $empty_plugins, $empty_themes )['paused'] );
	}

	private function reset_overview_globals(): void {
		$GLOBALS['ran_booster_overview_plugin_calls'] = 0;
		$GLOBALS['ran_booster_overview_theme_calls']  = 0;
		unset(
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option']
		);
	}

	/**
	 * @param array<string, mixed> $overview
	 * @return array<string, int>
	 */
	private function segment_counts( array $overview, int $index ): array {
		return array_column( $overview['inventory']['indicators'][ $index ]['segments'], 'count', 'key' );
	}

	/** @param list<Plugin>|null $packages */
	private function plugins( ?array $packages ): PluginRepository {
		$GLOBALS['ran_booster_overview_plugin_calls'] = 0;
		return new class( $packages ) extends PluginRepository {
			/** @param list<Plugin>|null $packages */
			public function __construct( private ?array $packages ) {}
			public function all_booster_plugins(): array {
				++$GLOBALS['ran_booster_overview_plugin_calls'];
				return $this->packages ?? throw new RuntimeException( 'Unavailable' );
			}
		};
	}

	/** @param list<Theme>|null $packages */
	private function themes( ?array $packages ): ThemeRepository {
		$GLOBALS['ran_booster_overview_theme_calls'] = 0;
		return new class( $packages ) extends ThemeRepository {
			/** @param list<Theme>|null $packages */
			public function __construct( private ?array $packages ) {}
			public function all_booster_themes(): array {
				++$GLOBALS['ran_booster_overview_theme_calls'];
				if ( null === $this->packages ) {
					throw new RuntimeException( 'Unavailable' );
				}
				$result = array();
				foreach ( $this->packages as $i => $pkg ) {
					$result[ 'theme-' . $i ] = $pkg;
				}
				return $result;
			}
		};
	}

	/**
	 * @param array<string,array{plugin:int,theme:int}>                                                     $paused_counts
	 * @param list<string>                                                                                  $providers
	 * @param array<string, array{admitted:bool,message?:?string,source_kind?:?string,source_name?:?string}> $provider_facts
	 * @return array<string, mixed>
	 */
	private function present( PluginRepository $plugins, ThemeRepository $themes, array $paused_counts = array(), array $providers = array(), array $provider_facts = array() ): array {
		$tabs = array_map(
			static fn ( string $key ): array => array(
				'key'      => $key,
				'label'    => strtoupper( $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => in_array( $key, $providers, true ),
			),
			array_merge( array( 'portability', 'documentation', 'troubleshooting' ), $providers )
		);
		return ( new OnboardingPresenter() )->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins, $themes, null, array( 'ready' => true ), $provider_facts, null, $paused_counts );
	}
}
