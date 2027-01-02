<?php
/**
 * Release management control surface, registration, HTMX guards, and display contract tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\{Before, DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\RepositoryProvider\{RepositoryReleaseCandidate, RepositoryReleaseCandidateList};
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\{AssertsMarkupStrings, DomXPathTrait, HtmxResponseCapture};
use SplFileObject;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

/** Verifies Core-owned release management hooks, assets, docs, HTMX fail-closed guards, and escaping. */
final class ReleaseManagementControlsTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_recheck_and_switch_preflight_leave_an_absent_release_runtime_unloaded(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		self::assertFalse( class_exists( ReleaseVersion::class, false ) );
		$requests = array();
		$observer = static function ( string $class_name ) use ( &$requests ): void {
			if ( ReleaseVersion::class === $class_name ) {
				$requests[] = $class_name;
			}
		};
		spl_autoload_register( $observer, true, true );
		try {
			$status                   = ReleaseManagementFixture::status();
			$tracking                 = new ReleaseTrackingFacadeDouble( $status );
			$tracking->candidate_list = new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '2', 'v2.0.0', '2.0.0', false, '2026-01-01T00:00:00Z', array( 'one.zip' ), 'asset2', str_repeat( 'a', 64 ) ) )
			);
			$controls                 = ReleaseManagementFixture::controls( $tracking );

			$branch_html = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch', 'plugin' ) );
			self::assert_contains_all(
				$branch_html,
				array(
					'data-ran-booster-ui-disclosure="package-switch-to-releases"',
					'<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'arrow-switch', 'ran-booster-icon--muted', 16 ) . '<span>Switch to releases</span></span>',
				)
			);
			$release_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) ) );
			self::assert_contains_all(
				ReleaseManagementTestHelpers::render_release_section( $release_controls, new PackageProjection( 'release_asset', 'plugin' ) ),
				array(
					'<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'arrow-switch', 'ran-booster-icon--muted', 16 ) . '<span>Switch to branch</span></span>',
					'<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'checklist', 'ran-booster-icon--muted', 16 ) . '<span>Release readiness</span></span>',
					'<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'tag', 'ran-booster-icon--muted', 16 ) . '<span>Release track</span></span>',
				)
			);
			$result = $controls->process_switch_preflight_request(
				array(
					'expected_type'            => 'plugin',
					'expected_identifier'      => $status->identifier(),
					'expected_source_revision' => '3',
					'release_channel'          => 'stable',
					'_wpnonce'                 => 'nonce-for-' . $tracking->nonce_action( 'preflight', 'plugin', $status->identifier(), 3, 'stable' ),
				)
			);
			self::assertSame( 'version_comparison_unavailable', $result['code'] );
			self::assertSame( array(), $requests );
		} finally {
			spl_autoload_unregister( $observer );
		}
	}

	public function test_both_picker_observation_regions_remain_outside_candidate_only_fieldsets(): void {
		$display = new ReleaseManagementDisplay();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$status = ReleaseManagementFixture::status( 'release_asset', $type );
			$html   = ReleaseManagementTestHelpers::capture_output(
				static fn () => $display->render_managed_candidate_results(
					array(
						'code'       => 'no_releases',
						'successful' => true,
						'data'       => array(
							'candidates'  => array(),
							'diagnostics' => array(
								'scanned_count' => 2,
								'dropped_count' => 1,
								'drops'         => array(),
							),
						),
					),
					$status,
					'stable'
				)
			);
			$xpath  = self::dom_xpath( $html );
			self::assert_xpath_count( 1, $xpath, '//*[@data-ran-booster-release-observations and @role="status"]', $type );
			self::assert_xpath_count( 0, $xpath, '//fieldset//*[@data-ran-booster-release-observations]', $type );
		}
	}

	public function test_registers_one_core_owned_neutral_control_surface_with_new_route_names(): void {
		ReleaseManagementFixture::controls()->register();

		$filters = array_keys( $GLOBALS['ran_booster_release_management_test_filters'] ?? array() );
		$actions = array_keys( $GLOBALS['ran_booster_release_management_test_actions'] ?? array() );

		self::assertSame(
			array(
				'ran_booster_admin_package_management_rows',
				'ran_booster_admin_package_management_actions',
				'ran_booster_admin_package_source_choices',
				'ran_booster_admin_package_advanced_source_summary',
				'ran_booster_admin_package_advanced_source_summary_projection',
				'ran_booster_documentation_sections_before_about',
			),
			$filters
		);
		self::assertSame(
			array(
				'ran_booster_admin_package_advanced_source_sections',
				'ran_booster_admin_update_source_actions',
				'admin_notices',
				'admin_enqueue_scripts',
				'admin_post_ran_booster_release_enable',
				'admin_post_ran_booster_release_refresh',
				'admin_post_ran_booster_release_return_to_branch',
				'admin_post_ran_booster_release_change_channel',
				'admin_post_ran_booster_release_switch_check',
				'admin_post_ran_booster_release_install',
				'admin_post_ran_booster_release_install_chosen',
				'admin_post_ran_booster_release_list_candidates',
				'admin_post_ran_booster_release_inspect',
				'admin_post_ran_booster_release_switch_preflight',
				'admin_post_ran_booster_branch_return_preflight',
				'admin_post_ran_booster_branch_return_lookup',
				'admin_post_ran_booster_branch_return_list',
				'admin_post_ran_booster_managed_release_list',
				'admin_post_ran_booster_managed_release_inspect',
			),
			$actions
		);
		self::assertStringNotContainsString( 'release_deployments', implode( '|', array_merge( $filters, $actions ) ) );
	}

	public function test_hydrates_source_choice_and_enqueues_dialog_assets_and_neutral_projection(): void {
		$prospective                      = new ProspectiveReleaseFacadeDouble();
		$prospective->supported_providers = array( 'gh', 'acme' );
		$controls                         = ReleaseManagementFixture::controls( prospective: $prospective );

		$hydrated = $controls->filter_source_choices(
			array(
				'release_asset' => array(
					'heading'     => 'Unavailable feature',
					'description' => 'Unavailable.',
					'url'         => '',
					'disabled'    => true,
				),
			),
			'create',
			'plugin',
			null,
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create'
		);
		self::assertSame( array( 'release_asset' ), array_keys( $hydrated ) );
		self::assertSame( 'Releases', $hydrated['release_asset']['heading'] );
		self::assertTrue( $hydrated['release_asset']['hydrated'] );
		self::assertTrue( $hydrated['release_asset']['client_hydratable'] );
		self::assertArrayNotHasKey( 'meta', $hydrated['release_asset'] );
		self::assertStringNotContainsString( 'Release Deployments', implode( ' ', array_filter( $hydrated['release_asset'], 'is_string' ) ) );

		$shared_deps = array( 'wp-i18n', 'ran-booster-dialog' );
		$screen_deps = array( 'ran-booster-release-management-shared', 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n', 'ran-booster-dialog' );
		$screens     = array(
			'ran-booster-plugins-create' => array(
				'handle'       => 'ran-booster-release-management-create',
				'file'         => 'assets/ran-booster-release-management-create.js',
				'absent'       => 'ran-booster-release-management',
				'is_localized' => true,
			),
			'ran-booster-themes-create'  => array(
				'handle'       => 'ran-booster-release-management-create',
				'file'         => 'assets/ran-booster-release-management-create.js',
				'absent'       => 'ran-booster-release-management',
				'is_localized' => true,
			),
			'ran-booster-plugins'        => array(
				'handle'       => 'ran-booster-release-management',
				'file'         => 'assets/ran-booster-release-management.js',
				'absent'       => 'ran-booster-release-management-create',
				'is_localized' => false,
			),
			'ran-booster-themes'         => array(
				'handle'       => 'ran-booster-release-management',
				'file'         => 'assets/ran-booster-release-management.js',
				'absent'       => 'ran-booster-release-management-create',
				'is_localized' => false,
			),
		);
		foreach ( $screens as $page => $expected ) {
			ReleaseManagementFixture::reset_word_press();
			$_GET = array( 'page' => $page );
			$controls->enqueue_prospective_assets();

			$scripts = $GLOBALS['ran_booster_release_management_test_scripts'] ?? array();
			self::assertSame( array( 'ran-booster-release-management-shared', $expected['handle'] ), array_keys( $scripts ), $page );
			self::assertArrayNotHasKey( $expected['absent'], $scripts, $page );
			self::assertStringEndsWith( 'assets/ran-booster-release-management-shared.js', $scripts['ran-booster-release-management-shared']['source'], $page );
			self::assertStringEndsWith( $expected['file'], $scripts[ $expected['handle'] ]['source'], $page );
			self::assertSame( $shared_deps, $scripts['ran-booster-release-management-shared']['dependencies'], $page );
			self::assertSame( $screen_deps, $scripts[ $expected['handle'] ]['dependencies'], $page );
			self::assertSame( array( 'ran-booster-release-management' ), array_keys( $GLOBALS['ran_booster_release_management_test_styles'] ?? array() ), $page );
			self::assertSame(
				array(
					array(
						'handle' => 'ran-booster-release-management-shared',
						'domain' => 'ran-booster',
						'path'   => dirname( __DIR__, 3 ) . '/languages',
					),
					array(
						'handle' => $expected['handle'],
						'domain' => 'ran-booster',
						'path'   => dirname( __DIR__, 3 ) . '/languages',
					),
				),
				$GLOBALS['ran_booster_release_management_test_script_translations'] ?? array(),
				$page
			);
			if ( ! $expected['is_localized'] ) {
				self::assertSame( array(), $GLOBALS['ran_booster_release_management_test_localized'] ?? array(), $page );
			}
		}

		ReleaseManagementFixture::reset_word_press();
		$_GET = array( 'page' => 'ran-booster-themes-create' );
		$controls->enqueue_prospective_assets();
		$projection = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management-create']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $projection );
		self::assertSame( 'theme', $projection['type'] );
		self::assertSame( array( 'gh', 'acme' ), $projection['supportedProviders'] );
		self::assertSame(
			array(
				'listCandidates' => 'ran_booster_release_list_candidates',
				'inspect'        => 'ran_booster_release_inspect',
				'install'        => 'ran_booster_release_install',
			),
			$projection['actions']
		);
		self::assertStringNotContainsString( 'release_deployments', (string) \RAN\Admin\ReleaseManagement\wp_json_encode( $projection ) );
	}

	public function test_documentation_is_core_owned_and_contains_no_retired_product_names(): void {
		$sections = ReleaseManagementFixture::controls()->filter_documentation_sections( array(), 'https://example.test/docs', 'site' );
		self::assertCount( 1, $sections );
		self::assertSame( array( 'ran-booster-documentation-published-releases', 'Releases' ), array( $sections[0]['id'], $sections[0]['summary'] ) );
		self::assertIsCallable( $sections[0]['content'] );

		$html = ReleaseManagementTestHelpers::capture_output( static fn () => ( $sections[0]['content'] )() );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration.md', $html );
		self::assert_omits_all( $html, array( 'Release Deployments', 'ran-booster-release-deployments', 'Update URI', 'PU-032' ) );
		self::assert_omits_all( strtolower( $html ), array( 'add-on', 'setup pull request' ) );
	}

	public function test_advanced_source_summary_and_projection_reflect_persisted_source_and_create_mode(): void {
		self::assertSame(
			'Releases · Stable',
			ReleaseManagementFixture::controls()->filter_advanced_source_summary( 'Branch', 'create', 'plugin', 'release_asset', null )
		);

		foreach ( array(
			'persisted releases' => array( 'release_asset', 'branch', 'Branch', 'Releases · Active' ),
			'persisted branch'   => array( 'branch', 'release_asset', 'Releases', 'Branch · Active' ),
		) as $label => list( $persisted, $projection_source, $initial_summary, $expected ) ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $persisted ) ) );
			$package  = new PackageProjection( $projection_source );
			foreach ( array( 'branch', 'release_asset' ) as $selected_tab ) {
				self::assertSame(
					$expected,
					$controls->filter_advanced_source_summary( $initial_summary, 'edit', 'plugin', $selected_tab, $package ),
					$label . ':' . $selected_tab
				);
			}
		}

		$projection_cases = array(
			'persisted releases preview' => array(
				ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'prerelease' ),
				new PackageProjection( 'branch', 'plugin', 3 ),
				array(
					'heading' => 'Branch',
					'badges'  => array( array( 'label' => 'Stable' ) ),
				),
				'release_asset',
				array(
					'heading' => 'Releases',
					'badges'  => array( array( 'label' => 'Preview track' ) ),
					'status'  => 'Active',
				),
			),
			'persisted branch subdir'    => array(
				ReleaseManagementFixture::status( 'branch', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'stable' ),
				new PackageProjection( 'release_asset', 'plugin', 3, 'src/plugins' ),
				array(
					'heading' => 'Releases',
					'badges'  => array( array( 'label' => 'Stable' ), array( 'label' => 'Active' ) ),
				),
				'branch',
				array(
					'heading' => 'Branch',
					'badges'  => array( array( 'label' => 'src/plugins' ) ),
					'status'  => 'Active',
				),
			),
		);
		foreach ( $projection_cases as $label => list( $status, $package, $input, $tab, $expected ) ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( $status ) );
			self::assertSame( $expected, $controls->filter_advanced_source_summary_projection( $input, 'edit', 'plugin', $tab, $package ), $label );
		}
	}

	public function test_managed_browser_enabled_is_single_source_of_truth_for_browser_and_footer_review(): void {
		$eligible = ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'stable' );
		$nonces   = array(
			'list_candidates'   => 'list-nonce',
			'inspect_candidate' => 'inspect-nonce',
		);

		foreach ( array(
			'eligible'              => array( true, $eligible, $nonces, '' ),
			'null status'           => array( false, null, $nonces, '' ),
			'branch source'         => array( false, ReleaseManagementFixture::status( 'branch', 'plugin', ReleaseTrackingEligibility::ELIGIBLE ), $nonces, '' ),
			'missing update uri'    => array( false, ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::MISSING_UPDATE_URI ), $nonces, '' ),
			'missing inspect nonce' => array( false, $eligible, array( 'list_candidates' => 'list-nonce' ), '' ),
			'missing list nonce'    => array( false, $eligible, array( 'inspect_candidate' => 'inspect-nonce' ), '' ),
			'repository conflict'   => array( false, $eligible, $nonces, 'release_repository_conflict' ),
		) as $label => list( $expected, $status, $case_nonces, $conflict ) ) {
			self::assertSame( $expected, ReleaseManagementDisplay::managed_browser_enabled( $status, $case_nonces, $conflict ), $label );
		}
	}

	/** @return iterable<string, array{0: string, 1: array<string, string>, 2: int}> */
	public static function provide_htmx_fail_closed_cases(): iterable {
		$managed             = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'_wpnonce'                 => 'bad',
		);
		$managed_channel     = $managed + array( 'release_channel' => 'stable' );
		$prospective_channel = array(
			'expected_type'   => 'plugin',
			'release_channel' => 'stable',
			'_wpnonce'        => 'bad',
		);

		yield 'switch preflight invalid nonce' => array( 'process_switch_preflight_htmx_request', $managed_channel, 400 );
		yield 'return lookup invalid nonce' => array( 'process_return_branch_lookup_htmx_request', $managed, 400 );
		yield 'return list invalid nonce' => array( 'process_return_branch_list_htmx_request', $managed, 400 );
		yield 'return preflight invalid nonce' => array( 'process_return_preflight_htmx_request', $managed, 400 );
		yield 'managed list invalid nonce' => array( 'process_managed_release_list_htmx_request', $managed_channel, 400 );
		yield 'managed inspect invalid nonce' => array( 'process_managed_release_inspect_htmx_request', $managed_channel, 400 );
		yield 'prospective list invalid nonce' => array( 'process_prospective_list_htmx_request', $prospective_channel, 400 );
		yield 'prospective inspect invalid nonce' => array( 'process_prospective_inspect_htmx_request', $prospective_channel, 400 );
	}

	/** @param array<string, string> $request */
	#[DataProvider( 'provide_htmx_fail_closed_cases' )]
	public function test_htmx_fragment_endpoints_fail_closed_with_empty_html_on_invalid_nonce_and_forbidden( string $method, array $request, int $expected_invalid_status ): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) ) );
		/** @var array{status:int,html:string} $invalid */
		$invalid = $controls->{$method}( $request );
		self::assertSame( array( $expected_invalid_status, '' ), array( $invalid['status'], $invalid['html'] ) );

		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'manage_options', 'update_plugins', 'install_plugins', 'update_themes', 'install_themes' );
		/** @var array{status:int,html:string} $forbidden */
		$forbidden = $controls->{$method}( $request );
		self::assertSame( array( 403, '' ), array( $forbidden['status'], $forbidden['html'] ) );
	}

	public function test_htmx_fragments_escape_untrusted_branch_and_release_values(): void {
		$display = new ReleaseManagementDisplay();
		$xss     = 'feat/<script>alert(1)</script>';

		$picker_html = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_return_branch_picker_fragment(
				array(
					'successful' => true,
					'code'       => 'ok',
					'data'       => array(
						'branches'       => array( $xss ),
						'default_branch' => $xss,
						'message'        => '',
					),
				)
			)
		);
		self::assert_contains_all( $picker_html, array( 'data-ran-booster-return-branch-picker-fragment', '&lt;script&gt;alert(1)&lt;/script&gt;' ) );
		self::assertStringNotContainsString( '<script>', $picker_html );

		$managed_html = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_managed_candidate_results(
				array(
					'successful' => true,
					'code'       => 'release_candidates_available',
					'data'       => array(
						'installed_version' => '1.0.0',
						'candidates'        => array(
							array(
								'release_id'           => 'r1',
								'tag'                  => $xss,
								'version'              => '2.0.0',
								'prerelease'           => false,
								'version_relationship' => 'newer',
							),
						),
					),
				),
				ReleaseManagementFixture::status( 'release_asset', 'plugin' ),
				'stable'
			)
		);
		self::assert_contains_all( $managed_html, array( 'data-ran-booster-managed-release-results-fragment', 'id="ran-booster-managed-release-review-button"', 'aria-disabled="false"' ) );
		self::assertStringNotContainsString( 'data-ran-booster-review-enabled', $managed_html );
		self::assertStringNotContainsString( '<script>', $managed_html );
	}

	public function test_connect_inspect_fragment_renders_working_copy_and_replace_modes_with_provider_metadata(): void {
		$js_file = new SplFileObject( dirname( __DIR__, 3 ) . '/assets/ran-booster-release-management-create.js' );
		$js      = (string) $js_file->fread( max( 1, (int) $js_file->getSize() ) );
		self::assertSame( 1, preg_match( '/\.actions\.inspect,\s*\{(?P<fields>[^}]+)\}/s', $js, $js_match ) );
		foreach ( array( 'release_id', 'release_tag', 'release_version', 'connect_package_name', 'connect_provider_label', 'connect_working_copy_marker' ) as $field ) {
			self::assertMatchesRegularExpression( '/\b' . preg_quote( $field, '/' ) . '\s*:/', $js_match['fields'] ?? '', $field );
		}

		$display = new ReleaseManagementDisplay();
		$render  = static fn ( bool $working_copy ): string => ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_prospective_inspect_fragment(
				array(
					'type'       => 'plugin',
					'identifier' => 'sample/sample.php',
					'code'       => 'release_ready',
					'successful' => true,
					'data'       => array(
						'release_id'        => 'rel-42',
						'tag'               => 'v2.4.0',
						'fingerprint'       => str_repeat( 'a', 64 ),
						'install_nonce'     => 'nonce-42',
						'working_copy'      => $working_copy,
						'is_older'          => false,
						'installed_version' => '2.0.0',
					),
				),
				'plugin',
				'v2.4.0',
				false,
				true,
				'Sample Plugin',
				'Bitbucket',
				'.hg',
				'https://example.test/docs',
				''
			)
		);

		$working_html = $render( true );
		self::assert_contains_all( $working_html, array( 'Sample Plugin', 'v2.4.0', '.hg', 'data-ran-booster-dialog-tone="sage"', 'data-ran-booster-connect-release-confirm>Connect plugin</button>' ) );
		self::assertStringNotContainsString( 'type="checkbox"', $working_html );

		$replace_html = $render( false );
		self::assert_contains_all( $replace_html, array( 'Sample Plugin', 'Bitbucket', 'v2.4.0' ) );
		self::assertStringNotContainsString( 'the Git provider', $replace_html );
	}

	public function test_switch_and_return_htmx_preflight_fragments_emit_real_wp_create_nonce_tokens(): void {
		ReleaseManagementTestHelpers::load_release_version();

		$switch_tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$switch_tracking->candidate_list = new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate( 'rel-2.0.0', 'v2.0.0', '2.0.0', false, '2026-07-20T00:00:00Z', array( 'example-2.0.0.zip' ), 'asset-2.0.0', str_repeat( 'a', 64 ) ),
			)
		);
		$switch_response                 = ReleaseManagementFixture::controls( $switch_tracking )->process_switch_preflight_htmx_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => \RAN\Admin\ReleaseManagement\wp_create_nonce(
					$switch_tracking->nonce_action( 'preflight', 'plugin', 'example/example.php', 3, 'stable' )
				),
			)
		);
		self::assertSame( 200, $switch_response['status'] );
		self::assert_emitted_nonce_matches(
			$switch_response['html'],
			$switch_tracking->nonce_action( 'enable', 'plugin', 'example/example.php', 3 ),
			'Switch-to-releases HTMX dialog fragment must render a hidden _wpnonce field.'
		);

		$return_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$return_response = ReleaseManagementFixture::controls( $return_tracking )->process_return_preflight_htmx_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'release/2.x',
				'_wpnonce'                 => \RAN\Admin\ReleaseManagement\wp_create_nonce(
					$return_tracking->nonce_action( 'return_preflight', 'plugin', 'example/example.php', 3 )
				),
			)
		);
		self::assertSame( 200, $return_response['status'] );
		self::assert_emitted_nonce_matches(
			$return_response['html'],
			$return_tracking->nonce_action( 'return_to_branch', 'plugin', 'example/example.php', 3 ),
			'Return-to-branch HTMX preflight fragment must render a hidden _wpnonce field.'
		);
	}

	/**
	 * @param array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>}|null $outcome
	 * @param list<string> $expected_fragments
	 * @param list<string> $forbidden_fragments
	 */
	#[DataProvider( 'provide_persisted_release_update_outcomes' )]
	public function test_edit_screen_renders_persisted_release_update_outcome_notices_accessibly(
		?array $outcome,
		bool $working_copy_blocked,
		?string $expected_state,
		?string $expected_intent,
		?string $expected_title,
		array $expected_fragments,
		array $forbidden_fragments
	): void {
		$status  = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$package = new PackageProjection( 'release_asset', 'plugin' );
		$html    = ReleaseManagementTestHelpers::capture_output(
			static fn () => ( new ReleaseManagementDisplay() )->render_settings(
				$package,
				$status,
				$package->settings_url(),
				working_copy_blocked: $working_copy_blocked,
				last_update_outcome: $outcome
			)
		);
		$xpath   = self::dom_xpath( $html );
		if ( null === $expected_state ) {
			self::assert_xpath_count( 0, $xpath, '//*[@data-ran-booster-release-update-outcome]' );
			return;
		}
		$notice_query = sprintf( '//*[@data-ran-booster-release-update-outcome="%s"]', $expected_state );
		self::assert_xpath_count( 1, $xpath, $notice_query );
		self::assert_xpath_count( 1, $xpath, $notice_query . sprintf( '[@data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="%s" and contains(@class, "inline")]', (string) $expected_intent ) );
		self::assert_xpath_count( 0, $xpath, $notice_query . '[@role="alert" or @aria-live or @data-feedback-key]' );
		self::assert_xpath_count( 1, $xpath, $notice_query . '//div[contains(@class, "ran-wp-ui-notice__title") and normalize-space(.)="' . (string) $expected_title . '"]' );
		self::assert_xpath_count( 1, $xpath, $notice_query . '//span[@aria-hidden="true" and contains(., "·")]' );
		$notice_text = (string) $xpath->evaluate( 'string(' . $notice_query . ')' );
		self::assert_contains_all( $html, $expected_fragments );
		foreach ( $forbidden_fragments as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $notice_text );
		}
	}

	/** @return iterable<string, array{?array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>}, bool, ?string, ?string, ?string, list<string>, list<string>}> */
	public static function provide_persisted_release_update_outcomes(): iterable {
		$at = '2026-08-20 12:00:00';
		yield 'failed with digest diagnostic' => array( array( 'available' => true, 'state' => 'failed', 'record' => array( 'status' => 'failed', 'reason' => 'upgrader_failed', 'facts' => '{"offered_version":"2.4.0","diagnostic_code":"download_digest_mismatch"}', 'completed_at' => $at ) ), false, 'failed', 'error', 'Update failed', array( 'Update to 2.4.0 failed.', 'The downloaded ZIP does not match the published digest.', 'datetime="2026-08-20T12:00:00Z"', 'View activity' ), array( 'intact' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'failed upgrader without version never claims intact' => array( array( 'available' => true, 'state' => 'failed', 'record' => array( 'status' => 'failed', 'reason' => 'upgrader_failed', 'facts' => null, 'completed_at' => $at ) ), false, 'failed', 'error', 'Update failed', array( 'The latest release update failed.', 'View activity' ), array( 'intact', 'Published release status needs attention.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'needs_review unconfirmed' => array( array( 'available' => true, 'state' => 'needs_review', 'record' => array( 'status' => 'incomplete', 'stage' => 'release_update.unconfirmed', 'reason' => '', 'facts' => '{"offered_version":"2.4.0","diagnostic_code":"unverified_install_result"}', 'completed_at' => $at ) ), false, 'needs_review', 'error', 'Needs review', array( 'Update to 2.4.0 may not have finished. Check the installed version.', 'View activity' ), array( 'before allowing another deployment' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'refused working copy suppresses duplicate prose when working_copy_blocked' => array( array( 'available' => true, 'state' => 'refused', 'record' => array( 'status' => 'rejected', 'reason' => 'install_rejected', 'facts' => '{"offered_version":"2.4.0","diagnostic_code":"target_is_working_copy"}', 'completed_at' => $at ) ), true, 'refused', 'warning', 'Update refused', array( 'Update to 2.4.0 was refused.', 'View activity' ), array( 'version-controlled working copy' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'refused maintenance_active includes detail' => array( array( 'available' => true, 'state' => 'refused', 'record' => array( 'status' => 'rejected', 'reason' => 'install_rejected', 'facts' => '{"diagnostic_code":"maintenance_active"}', 'completed_at' => $at ) ), false, 'refused', 'warning', 'Update refused', array( 'The latest release update was refused.', 'A maintenance file is present.' ), array( 'intact' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'clear outcome renders nothing' => array( array( 'available' => true, 'state' => null, 'record' => null ), false, null, null, null, array(), array() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'unavailable outcome renders nothing' => array( array( 'available' => false, 'state' => 'failed', 'record' => array( 'status' => 'failed', 'reason' => 'install_failed', 'facts' => null, 'completed_at' => $at ) ), false, null, null, null, array(), array() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
	}

	public function test_controls_wire_last_update_outcome_reader_on_release_edit_pane(): void {
		$status      = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking    = new ReleaseTrackingFacadeDouble( $status );
		$prospective = new ProspectiveReleaseFacadeDouble();
		$controls    = new \RAN\Admin\ReleaseManagement\ReleaseManagementControls(
			$tracking,
			$prospective,
			static fn ( string $type, array $repository, string $channel ): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult => $prospective->read_candidates( $type, $repository, $channel ),
			last_update_outcome: static fn ( string $type, string $identifier ): array => array(
				'available' => 'plugin' === $type && 'example/example.php' === $identifier,
				'state'     => 'failed',
				'record'    => array(
					'status'       => 'failed',
					'reason'       => 'install_failed',
					'facts'        => '{"offered_version":"2.5.0"}',
					'completed_at' => '2026-08-20 12:00:00',
				),
			)
		);
		$html        = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'release_asset', 'plugin' ), 'release_asset' );
		self::assert_contains_all( $html, array( 'data-ran-booster-release-update-outcome="failed"', 'Update to 2.5.0 failed.' ) );
	}

	public function test_managed_browser_results_emit_oob_review_inspect_status_and_go_back_slots(): void {
		$display = new ReleaseManagementDisplay();
		$status  = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable', deployment_policy: 'manual', installed_version: '1.3.0-beta.1' );
		$html    = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_managed_candidate_results(
				array(
					'successful' => true,
					'code'       => 'release_candidates_available',
					'data'       => array(
						'installed_version' => '1.3.0-beta.1',
						'candidates'        => array(
							array(
								'release_id'           => 'rel-2',
								'tag'                  => 'v2.0.0',
								'version'              => '2.0.0',
								'prerelease'           => false,
								'version_relationship' => 'newer',
							),
							array(
								'release_id'           => 'rel-1',
								'tag'                  => 'v1.2.0',
								'version'              => '1.2.0',
								'prerelease'           => false,
								'version_relationship' => 'older',
							),
						),
					),
				),
				$status,
				'stable'
			)
		);
		$xpath   = self::dom_xpath( $html );
		self::assert_xpath_count( 1, $xpath, '//span[@id="ran-booster-managed-release-review-slot" and @hx-swap-oob="outerHTML"]//button[@type="submit" and @form="ran-booster-managed-release-inspect-form" and @aria-disabled="false" and normalize-space(.)="Review 2.0.0"]' );
		self::assert_xpath_count( 1, $xpath, '//span[@id="ran-booster-managed-release-inspect-fields" and @hx-swap-oob="outerHTML"]/input[@name="release_id" and @value="rel-2"]' );
		self::assert_xpath_count( 1, $xpath, '//div[@id="ran-booster-managed-release-status" and @hx-swap-oob="innerHTML"]' );
		self::assert_xpath_count( 1, $xpath, '//p[@id="ran-booster-release-track-go-back" and @hx-swap-oob="outerHTML" and contains(., "To go back sooner, choose v1.2.0 below.")]' );
	}

	public function test_channel_ask_first_and_managed_inspect_htmx_emit_dialog_retarget_headers_and_in_dialog_errors(): void {
		$status                   = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'automatic', installed_version: '1.3.0-beta.1' );
		$tracking                 = new ReleaseTrackingFacadeDouble( $status );
		$tracking->candidate_list = new RepositoryReleaseCandidateList(
			array( new RepositoryReleaseCandidate( 'rel-1', 'v1.2.0', '1.2.0', false, '2026-01-01T00:00:00Z', array( 'one.zip' ), 'asset-1', str_repeat( 'a', 64 ) ) )
		);
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$settings_html            = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'release_asset', 'plugin' ), 'release_asset' );
		$settings_xpath           = self::dom_xpath( $settings_html );
		self::assert_xpath_count( 1, $settings_xpath, '//form[@id="ran-booster-managed-release-inspect-form" and not(@hidden) and not(@data-ran-booster-enhanced-mutation) and @hx-target="#ran-booster-package-mutation-error" and @hx-swap="none" and contains(@class, "screen-reader-text")]//span[@role="status" and @data-ran-booster-submit-busy-status]' );
		self::assert_omits_all( $settings_html, array( 'hx-request=', 'hx-history=', 'data-ran-booster-review-available', 'data-ran-booster-confirm-input' ) );

		$change_nonce    = \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'change_channel', 'plugin', 'example/example.php', 3 ) );
		$channel_request = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'release_channel_switch'   => '1',
			'_wpnonce'                 => $change_nonce,
		);

		$dialog = $controls->process_channel_change_confirm_htmx_request( $channel_request );
		self::assertIsArray( $dialog );
		self::assertSame( 200, $dialog['status'] );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-release-dialog-host',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'innerHTML',
			),
			$dialog['headers']
		);
		self::assert_contains_all(
			$dialog['html'],
			array(
				'data-ran-booster-channel-confirm-dialog',
				'data-ran-booster-dialog-title="Turn off preview releases?"',
				'id="ran-booster-channel-confirm-dialog-error"',
				'hx-target="#ran-booster-channel-confirm-dialog-error"',
				'data-ran-booster-error-target="#ran-booster-channel-confirm-dialog-error"',
				'id="ran-booster-channel-confirm-description"',
				'name="confirm_channel_change" value="1"',
				'Updates will change from Automatic to Manual.',
				'v1.3.0-beta.1 is a preview.',
				'To go back sooner, install v1.1.0 from Releases after saving.',
			)
		);
		self::assert_omits_all( $dialog['html'], array( 'hx-request=', 'hx-history=', 'data-ran-booster-suppresses-leave-guard' ) );
		self::assert_emitted_nonce_matches( $dialog['html'], $tracking->nonce_action( 'change_channel', 'plugin', 'example/example.php', 3 ), 'Channel confirm dialog must emit a real nonce.' );
		self::assertNull( $controls->process_channel_change_confirm_htmx_request( array( 'confirm_channel_change' => '1' ) + $channel_request ) );
		self::assertNull( $controls->process_channel_change_confirm_htmx_request( array( '_wpnonce' => 'bad' ) + $channel_request ) );

		$inspect_nonce = \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 3, 'prerelease' ) );
		$inspect       = $controls->process_managed_release_inspect_htmx_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'prerelease',
				'release_id'               => 'rel-1',
				'release_tag'              => 'v1.2.0',
				'release_version'          => '1.2.0',
				'_wpnonce'                 => $inspect_nonce,
			)
		);
		self::assertSame( 200, $inspect['status'] );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-release-dialog-host',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'innerHTML',
			),
			$inspect['headers'] ?? array()
		);
		self::assertStringContainsString( 'data-ran-booster-dialog-class="ran-booster-switch-dialog"', $inspect['html'] );
		self::assert_omits_all( $inspect['html'], array( 'hx-request=', 'hx-history=', 'data-ran-booster-suppresses-leave-guard' ) );

		$review_html = ReleaseManagementTestHelpers::capture_output(
			static fn () => ( new ReleaseManagementDisplay() )->render_managed_release_review_dialog(
				array(
					'code'       => 'release_ready',
					'successful' => true,
					'data'       => array(
						'version'              => '2.0.0',
						'version_relationship' => 'newer',
						'installed_version'    => '1.0.0',
						'chosen_install'       => array(
							'_wpnonce'          => 'nonce-chosen',
							'artifact_identity' => 'asset-2',
							'artifact_sha256'   => str_repeat( 'a', 64 ),
						),
					),
				),
				'plugin',
				'example/example.php',
				3,
				'stable',
				'',
				'manual',
				'2.0.0'
			)
		);
		self::assert_contains_all(
			$review_html,
			array(
				'id="ran-booster-managed-release-dialog-error"',
				'hx-target="#ran-booster-managed-release-dialog-error"',
				'data-ran-booster-error-target="#ran-booster-managed-release-dialog-error"',
			)
		);
		self::assert_omits_all( $review_html, array( 'hx-request=', 'hx-history=', 'data-ran-booster-suppresses-leave-guard' ) );
	}

	public function test_switch_and_return_htmx_wizards_emit_declarative_dialog_contracts_without_templates(): void {
		ReleaseManagementTestHelpers::load_release_version();

		$switch_tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$switch_tracking->candidate_list = new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate( 'rel&#65;id', 'v2.0.0', '2.0.0', false, '2026-07-20T00:00:00Z', array( 'example-2.0.0.zip' ), 'asset&amp;name', str_repeat( 'a', 64 ) ),
				new RepositoryReleaseCandidate( 'rel-1.0.0', 'v1.0.0', '1.0.0', false, '2026-07-10T00:00:00Z', array( 'example-1.0.0.zip' ), 'asset-1.0.0', str_repeat( 'b', 64 ) ),
			)
		);
		$switch_controls                 = ReleaseManagementFixture::controls( $switch_tracking );
		$switch_response                 = $switch_controls->process_switch_preflight_htmx_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => \RAN\Admin\ReleaseManagement\wp_create_nonce(
					$switch_tracking->nonce_action( 'preflight', 'plugin', 'example/example.php', 3, 'stable' )
				),
			)
		);
		self::assertSame( 200, $switch_response['status'] );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-release-dialog-host',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'innerHTML',
			),
			$switch_response['headers'] ?? array()
		);
		self::assert_contains_all(
			$switch_response['html'],
			array(
				'data-ran-booster-dialog-class="ran-booster-switch-dialog"',
				'id="ran-booster-switch-dialog-error"',
				'hx-target="#ran-booster-switch-dialog-error"',
				'data-ran-booster-error-target="#ran-booster-switch-dialog-error"',
				'data-ran-booster-enhanced-mutation',
				'form="ran-booster-switch-dialog-form"',
				'\\u0026#65;id',
				'asset\\u0026amp;name',
			)
		);
		self::assert_omits_all( $switch_response['html'], array( '<template', 'hx-request=', 'hx-history=', 'data-ran-booster-suppresses-leave-guard' ) );
		if ( 1 === preg_match( '/data-choice-fields="([^"]+)"/', $switch_response['html'], $choice_match ) ) {
			$decoded_fields = json_decode( html_entity_decode( $choice_match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true );
			self::assertIsArray( $decoded_fields );
			self::assertSame( 'rel&#65;id', $decoded_fields['confirmed_release_identity'] ?? null );
			self::assertSame( 'asset&amp;name', $decoded_fields['artifact_identity'] ?? null );
		} else {
			self::fail( 'Expected data-choice-fields attribute on multi-choice switch dialog.' );
		}

		$return_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$return_controls = ReleaseManagementFixture::controls( $return_tracking );
		$return_nonce    = \RAN\Admin\ReleaseManagement\wp_create_nonce(
			$return_tracking->nonce_action( 'return_preflight', 'plugin', 'example/example.php', 3 )
		);
		$return_ok       = $return_controls->process_return_preflight_htmx_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'develop',
				'_wpnonce'                 => $return_nonce,
			)
		);
		self::assertSame( 200, $return_ok['status'] );
		self::assertSame( array( 'HX-Reselect' => 'unset' ), $return_ok['headers'] ?? array() );
		self::assert_contains_all(
			$return_ok['html'],
			array(
				'data-ran-booster-return-dialog-source',
				'id="ran-booster-return-dialog-error"',
				'hx-target="#ran-booster-return-dialog-error"',
				'data-ran-booster-error-target="#ran-booster-return-dialog-error"',
				'data-ran-booster-enhanced-mutation',
			)
		);
		self::assert_omits_all( $return_ok['html'], array( '<template', 'hx-request=', 'hx-history=', 'data-ran-booster-suppresses-leave-guard' ) );

		$return_fail = $return_controls->process_return_preflight_htmx_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'bad..branch',
				'_wpnonce'                 => $return_nonce,
			)
		);
		self::assertSame( 200, $return_fail['status'] );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-return-lookup-stage',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'innerHTML',
			),
			$return_fail['headers'] ?? array()
		);
	}

	/** @return iterable<string, array{0: string, 1: array<string, string>, 2: string}> */
	public static function provide_htmx_failed_nonce_error_targets(): iterable {
		$base = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'_wpnonce'                 => 'expired-nonce',
		);

		yield 'confirmed channel change routes to channel dialog error' => array(
			'change_channel',
			$base + array(
				'release_channel'        => 'stable',
				'confirm_channel_change' => '1',
			),
			'#ran-booster-channel-confirm-dialog-error',
		);
		yield 'unconfirmed channel change routes to page error' => array(
			'change_channel',
			$base + array(
				'release_channel' => 'stable',
			),
			'#ran-booster-package-mutation-error',
		);
		yield 'confirmed switch-to-releases routes to switch dialog error' => array(
			'enable',
			$base + array(
				'release_channel' => 'stable',
				'confirm_switch'  => '1',
			),
			'#ran-booster-switch-dialog-error',
		);
		yield 'confirmed switch-to-branch routes to return dialog error' => array(
			'return_to_branch',
			$base + array(
				'confirm_return' => '1',
			),
			'#ran-booster-return-dialog-error',
		);
	}

	/** @param array<string, string> $request */
	#[DataProvider( 'provide_htmx_failed_nonce_error_targets' )]
	public function test_htmx_failed_nonce_returns_422_routed_to_active_dialog_or_page_error_target(
		string $operation,
		array $request,
		string $expected_retarget
	): void {
		$source   = 'enable' === $operation ? 'branch' : 'release_asset';
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $source, 'plugin' ) )
		);

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$captured = HtmxResponseCapture::capture(
				static fn () => $controls->process_admin_post_request( $operation, $request )
			);
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}

		self::assertSame(
			array( true, 422, $expected_retarget ),
			array( $captured->terminated, $captured->status, $captured->header( 'HX-Retarget' ) )
		);
		self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );
	}

	private static function assert_emitted_nonce_matches( string $html, string $expected_action, string $missing_message ): void {
		self::assertGreaterThan(
			0,
			preg_match_all( '/<input\b[^>]*name="_wpnonce"[^>]*value="([^"]+)"/', $html, $matches ),
			$missing_message
		);
		$expected_nonce = \RAN\Admin\ReleaseManagement\wp_create_nonce( $expected_action );
		foreach ( $matches[1] as $rendered_nonce ) {
			self::assertSame( $expected_nonce, $rendered_nonce );
			self::assertNotSame( $expected_action, $rendered_nonce );
			self::assertNotFalse( \RAN\Admin\ReleaseManagement\wp_verify_nonce( $rendered_nonce, $expected_action ) );
		}
	}
}
