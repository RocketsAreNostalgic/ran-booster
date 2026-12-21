<?php
/**
 * Behavioral contracts for OnboardingPresenter inventory, presentation mode, provider summaries, and paused state.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\OnboardingPresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\Plugin;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OverviewPresenterTest extends TestCase {
	public function test_inventory_counts_disabled_packages_and_partial_failure_does_not_claim_complete(): void {
		$plugin = new Plugin();
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$result = $this->present( $this->plugins( array( $plugin ) ), $this->themes( array( new Theme() ) ) );

		self::assertSame( 1, $result['inventory']['plugins'] );
		self::assertSame( 1, $result['inventory']['themes'] );
		self::assertTrue( $result['inventory']['complete'] );
		self::assertSame( array( 'branch' => 2 ), $this->segment_counts( $result, 0 ) );
		self::assertSame(
			array(
				'manual'   => 1,
				'disabled' => 1,
			),
			$this->segment_counts( $result, 1 )
		);
		self::assertSame( array( 'inactive' => 2 ), $this->segment_counts( $result, 2 ) );
		self::assertSame( 1, $GLOBALS['ran_booster_overview_plugin_calls'] );
		self::assertSame( 1, $GLOBALS['ran_booster_overview_theme_calls'] );
		self::assertSame(
			array(
				'available' => false,
				'records'   => array(),
			),
			$result['activity']
		);
		self::assertSame( array( 'ready' => true ), $result['storage_summary'] );

		$partial = $this->present( $this->plugins( null ), $this->themes( array( new Theme() ) ) );
		self::assertSame(
			array(
				'plugins'    => null,
				'themes'     => 1,
				'complete'   => false,
				'indicators' => null,
			),
			$partial['inventory']
		);
	}

	public function test_presentation_mode_reads_explicit_choices_and_automatic_tracks_complete_inventory(): void {
		$empty_plugins = $this->plugins( array() );
		$empty_themes  = $this->themes( array() );
		unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
		self::assertSame( 'dashboard', $this->present( $empty_plugins, $empty_themes )['view'] );
		foreach ( array( '', 'invalid', array(), 'dashboard', 'onboarding', 'dashboard' ) as $choice ) {
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = $choice;
			self::assertSame( 'onboarding' === $choice ? 'onboarding' : 'dashboard', $this->present( $empty_plugins, $empty_themes )['view'] );
		}

		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'automatic';
		self::assertSame( 'onboarding', $this->present( $empty_plugins, $empty_themes )['view'] );
		self::assertSame( 'dashboard', $this->present( $this->plugins( array( new Plugin() ) ), $empty_themes )['view'] );
		self::assertSame( 'dashboard', $this->present( $empty_plugins, $this->themes( array( new Theme() ) ) )['view'] );
		self::assertSame( 'dashboard', $this->present( $this->plugins( null ), $empty_themes )['view'] );

		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'onboarding';
		self::assertSame( 'onboarding', $this->present( $this->plugins( array( new Plugin() ) ), $empty_themes )['view'] );
		unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
	}

	public function test_provider_facts_scope_to_provider_tabs_without_inventing_admission(): void {
		$tabs = $this->tabs( array( 'gh', 'bb', 'unknown' ) );
		foreach ( array( 'GitHub is unavailable because Alpha could not load.', null ) as $message ) {
			$result = ( new OnboardingPresenter() )->build_overview(
				$tabs,
				'/install',
				'/theme',
				$this->plugins( array() ),
				$this->themes( array() ),
				null,
				null,
				array(
					'gh'     => array(
						'admitted' => false,
						'message'  => $message,
					),
					'bb'     => array(
						'admitted' => true,
						'message'  => null,
					),
					'hidden' => array(
						'admitted' => true,
						'message'  => null,
					),
				)
			);
			self::assertSame( array( 'gh', 'bb', 'unknown' ), array_column( $result['provider_summaries'], 'code' ) );
			self::assertSame( array( false, true, null ), array_column( $result['provider_summaries'], 'admitted' ) );
			self::assertSame( array( $message, null, null ), array_column( $result['provider_summaries'], 'message' ) );
			self::assertCount( 3, $result['provider_links'] );
		}
	}

	public function test_paused_counts_surface_lines_and_only_moved_address_creates_attention_item(): void {
		require_once __DIR__ . '/../Support/PackageSourceGateWordPressFunctions.php';
		require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		$counts = array(
			'branch_sources' => array(
				'plugin' => 3,
				'theme'  => 1,
			),
		);
		try {
			$overview = $this->present( $this->plugins( array() ), $this->themes( array() ), $counts );
			self::assertCount( 1, $overview['paused'] );
			self::assertStringEndsWith( 'page=ran-booster-settings#ran-booster-general-branch_sources', $overview['paused'][0]['url'] );
			self::assertSame( array( '3 plugins', '1 theme' ), array_column( $overview['paused'][0]['parts'], 'label' ) );
			self::assertStringEndsWith( 'page=ran-booster-themes&attention=paused', $overview['paused'][0]['parts'][1]['url'] );
			self::assertFalse( $overview['paused'][0]['lapsed'] );
			self::assertSame( array(), $overview['attention']['items'] );

			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
				array(
					'branch_sources'         => true,
					'branch_sources_address' => 'elsewhere.test',
				)
			);
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			$attention = $this->present( $this->plugins( array() ), $this->themes( array() ), $counts )['attention'];
			self::assertSame( array( 'paused' ), array_column( $attention['items'], 'type' ) );
			self::assertSame( array( false ), array_column( $attention['items'], 'critical' ) );
			self::assertSame( array( null ), array_column( $attention['items'], 'time' ) );
			self::assertStringEndsWith( 'page=ran-booster-settings#ran-booster-general-branch_sources', $attention['items'][0]['url'] );
			self::assertSame( array(), $this->present( $this->plugins( array() ), $this->themes( array() ) )['paused'] );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
		}
	}

	/**
	 * @param array<string, mixed> $overview
	 * @return array<string, int>
	 */
	private function segment_counts( array $overview, int $index ): array {
		return array_column( $overview['inventory']['indicators'][ $index ]['segments'], 'count', 'key' );
	}

	/**
	 * @param list<string> $providers
	 * @return list<array{key: string, label: string, url: string, active: bool, provider: bool}>
	 */
	private function tabs( array $providers = array() ): array {
		$tabs = array();
		foreach ( array_merge( array( 'portability', 'documentation', 'troubleshooting' ), $providers ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => strtoupper( $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => in_array( $key, $providers, true ),
			);
		}
		return $tabs;
	}

	/** @param list<Plugin>|null $packages */
	private function plugins( ?array $packages ): PluginRepository {
		$GLOBALS['ran_booster_overview_plugin_calls'] = 0;
		return new class( $packages ) extends PluginRepository {
			/** @param list<Plugin>|null $packages */
			public function __construct( private ?array $packages ) {}
			public function all_booster_plugins(): array {
				++$GLOBALS['ran_booster_overview_plugin_calls'];
				if ( null === $this->packages ) {
					throw new RuntimeException( 'Unavailable' );
				}
				return $this->packages;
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
	 * @param array<string,array{plugin:int,theme:int}> $paused_counts
	 * @return array<string, mixed>
	 */
	private function present( PluginRepository $plugins, ThemeRepository $themes, array $paused_counts = array() ): array {
		return ( new OnboardingPresenter() )->build_overview( $this->tabs(), '/install-plugin', '/install-theme', $plugins, $themes, null, array( 'ready' => true ), array(), null, $paused_counts );
	}
}
