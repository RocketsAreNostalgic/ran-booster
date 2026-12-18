<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Tests\Admin\ReleaseManagement\Support\ProspectiveReleaseFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

final class ReleaseManagementControlsTest extends TestCase {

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
			$package                  = new PackageProjection( 'branch', 'plugin' );

			ob_start();
			try {
				$controls->render_advanced_source_section( 'edit', 'plugin', 'branch', $package, $package->settings_url() );
				$html = (string) ob_get_contents();
			} finally {
				ob_end_clean();
			}
			self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-switch-to-releases"', $html );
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
		$display = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$status = ReleaseManagementFixture::status( 'release_asset', $type );
			ob_start();
			$display->render_managed_candidate_results(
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
			);
			$html     = (string) ob_get_clean();
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-release-observations and @role="status"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//fieldset//*[@data-ran-booster-release-observations])' ) );
		}
	}

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	public function test_registers_one_core_owned_neutral_control_surface_with_new_route_names(): void {
		$controls = ReleaseManagementFixture::controls();
		$controls->register();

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

	public function test_hydrates_the_existing_source_choice_without_a_standalone_product_identity(): void {
		$controls = ReleaseManagementFixture::controls();
		$choices  = array(
			'release_asset' => array(
				'heading'     => 'Unavailable feature',
				'description' => 'Unavailable.',
				'url'         => '',
				'disabled'    => true,
			),
		);

		$hydrated = $controls->filter_source_choices(
			$choices,
			'create',
			'plugin',
			null,
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create'
		);

		self::assertSame( array( 'release_asset' ), array_keys( $hydrated ) );
		self::assertSame( 'Releases', $hydrated['release_asset']['heading'] );
		self::assertTrue( $hydrated['release_asset']['hydrated'] );
		self::assertTrue( $hydrated['release_asset']['client_hydratable'] );
		self::assertFalse( array_key_exists( 'meta', $hydrated['release_asset'] ) );
		self::assertStringNotContainsString(
			'Release Deployments',
			implode( ' ', array_filter( $hydrated['release_asset'], 'is_string' ) )
		);
	}

	public function test_create_assets_expose_only_complete_provider_projection_and_new_actions(): void {
		$prospective                      = new ProspectiveReleaseFacadeDouble();
		$prospective->supported_providers = array( 'gh', 'acme' );
		$controls                         = ReleaseManagementFixture::controls( prospective: $prospective );
		$_GET['page']                     = 'ran-booster-themes-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen fixture.

		$controls->enqueue_prospective_assets();

		self::assertSame( array( 'ran-booster-release-management' ), array_keys( $GLOBALS['ran_booster_release_management_test_scripts'] ?? array() ) );
		self::assertSame( array( 'ran-booster-release-management' ), array_keys( $GLOBALS['ran_booster_release_management_test_styles'] ?? array() ) );
		self::assertSame(
			array( 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n', 'ran-booster-dialog' ),
			$GLOBALS['ran_booster_release_management_test_scripts']['ran-booster-release-management']['dependencies']
		);
		self::assertSame(
			array(
				array(
					'handle' => 'ran-booster-release-management',
					'domain' => 'ran-booster',
					'path'   => dirname( __DIR__, 3 ) . '/languages',
				),
			),
			$GLOBALS['ran_booster_release_management_test_script_translations'] ?? array()
		);
		$projection = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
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
		self::assertStringNotContainsString(
			'release_deployments',
			(string) \RAN\Admin\ReleaseManagement\wp_json_encode( $projection )
		);
	}

	public function test_release_management_pages_enqueue_dialog_dependency(): void {
		$controls = ReleaseManagementFixture::controls();
		foreach ( array( 'ran-booster-plugins-create', 'ran-booster-themes-create', 'ran-booster-plugins', 'ran-booster-themes' ) as $page ) {
			ReleaseManagementFixture::reset_word_press();
			$_GET['page'] = $page; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen fixture.

			$controls->enqueue_prospective_assets();

			self::assertSame(
				array( 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n', 'ran-booster-dialog' ),
				$GLOBALS['ran_booster_release_management_test_scripts']['ran-booster-release-management']['dependencies']
			);
		}
	}

	public function test_documentation_is_core_owned_and_contains_no_retired_product_names(): void {
		$controls = ReleaseManagementFixture::controls();
		$sections = $controls->filter_documentation_sections( array(), 'https://example.test/docs', 'site' );

		self::assertCount( 1, $sections );
		self::assertStringNotContainsString( 'release-deployments', $sections[0]['id'] );
		self::assertIsCallable( $sections[0]['content'] );
		ob_start();
		( $sections[0]['content'] )();
		$html = (string) ob_get_clean();

		self::assertSame( 'ran-booster-documentation-published-releases', $sections[0]['id'] );
		self::assertSame( 'Releases', $sections[0]['summary'] );
		self::assertStringContainsString( 'choose Releases, review Release readiness, then choose Use releases', $html );
		self::assertStringContainsString( 'Booster checks and installs the release in one step; viewing settings changes nothing.', $html );
		self::assertStringContainsString( 'Updates set to Disabled can&#039;t switch in either direction', $html );
		self::assertStringContainsString( 'Use Check releases on the managed Plugins or Themes screen', $html );
		self::assertStringNotContainsString( 'Release Deployments', $html );
		self::assertStringNotContainsString( 'ran-booster-release-deployments', $html );
		self::assertStringNotContainsString( 'add-on', strtolower( $html ) );
		self::assertStringContainsString( 'Treat a published release asset as immutable.', $html );
		self::assertStringContainsString( 'publish a corrected release instead of replacing its ZIP or changing installed metadata.', $html );
		self::assertStringContainsString( 'Use your Git provider’s release guidance to publish an eligible installable plugin or theme ZIP.', $html );
		self::assertStringContainsString( 'Keep package identity consistent from release selection through installation.', $html );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration.md', $html );
		self::assertStringContainsString( 'Package update orchestration guide', $html );
		self::assertStringNotContainsString( 'setup pull request', strtolower( $html ) );
		self::assertStringNotContainsString( 'Update URI', $html );
		self::assertStringNotContainsString( 'PU-032', $html );
	}

	public function test_advanced_source_summary_reflects_persisted_source_in_edit_mode_regardless_of_selected_tab(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'branch' );

		self::assertSame(
			'Releases · Active',
			$controls->filter_advanced_source_summary( 'Branch', 'edit', 'plugin', 'branch', $package )
		);
		self::assertSame(
			'Releases · Active',
			$controls->filter_advanced_source_summary( 'Branch', 'edit', 'plugin', 'release_asset', $package )
		);

		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'release_asset' );

		self::assertSame(
			'Branch · Active',
			$controls->filter_advanced_source_summary( 'Releases', 'edit', 'plugin', 'branch', $package )
		);
		self::assertSame(
			'Branch · Active',
			$controls->filter_advanced_source_summary( 'Releases', 'edit', 'plugin', 'release_asset', $package )
		);
	}

	public function test_advanced_source_summary_create_mode_preserves_prospective_published_release_behavior(): void {
		$controls = ReleaseManagementFixture::controls();

		self::assertSame(
			'Releases · Stable',
			$controls->filter_advanced_source_summary(
				'Branch',
				'create',
				'plugin',
				'release_asset',
				null
			)
		);
	}

	public function test_advanced_source_summary_projection_tracks_persisted_source(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'prerelease' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection(
			'branch',
			'plugin',
			3
		);

		$result = $controls->filter_advanced_source_summary_projection(
			array(
				'heading' => 'Branch',
				'badges'  => array(
					array( 'label' => 'Stable' ),
				),
			),
			'edit',
			'plugin',
			'release_asset',
			$package
		);

		self::assertSame(
			array(
				'heading' => 'Releases',
				'badges'  => array(
					array(
						'label' => 'Preview track',
					),
				),
				'status'  => 'Active',
			),
			$result
		);

		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'stable' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection(
			'release_asset',
			'plugin',
			3,
			'src/plugins'
		);

		$result = $controls->filter_advanced_source_summary_projection(
			array(
				'heading' => 'Releases',
				'badges'  => array(
					array( 'label' => 'Stable' ),
					array( 'label' => 'Active' ),
				),
			),
			'edit',
			'plugin',
			'branch',
			$package
		);

		self::assertSame(
			array(
				'heading' => 'Branch',
				'badges'  => array(
					array(
						'label' => 'src/plugins',
					),
				),
				'status'  => 'Active',
			),
			$result
		);
	}

	public function test_retired_package_operation_actions_hook_has_zero_remaining_references(): void {
		$retired_hook = implode( '_', array( 'ran', 'booster', 'admin', 'package', 'operation', 'actions' ) );
		$root         = dirname( __DIR__, 3 );
		$directories  = array( 'RAN', 'views', 'assets', 'scripts', 'tests', 'docs' );
		$matches      = array();

		foreach ( $directories as $directory ) {
			$path = $root . '/' . $directory;
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( ! $file instanceof \SplFileInfo || ! $file->isFile() ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local source-conformance read.
				$contents = file_get_contents( $file->getPathname() );
				if ( is_string( $contents ) && str_contains( $contents, $retired_hook ) ) {
					$matches[] = str_replace( $root . '/', '', $file->getPathname() );
				}
			}
		}

		self::assertSame( array(), $matches, 'No reference to the retired package operation actions hook may remain outside CHANGELOG.md.' );
	}

	public function test_neutral_control_source_contains_no_retired_route_query_asset_or_text_domain(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local source-conformance read.
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/RAN/Admin/ReleaseManagement/ReleaseManagementControls.php' );
		self::assertIsString( $source );

		foreach ( array(
			'ran_booster_release_deployments',
			'ran-booster-release-deployments',
			"'ran-booster-release-deployments'",
			'Release Deployments add-on',
		) as $retired_name ) {
			self::assertStringNotContainsString( $retired_name, $source );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local fallback-view conformance read.
		$fallback = file_get_contents( dirname( __DIR__, 3 ) . '/RAN/Admin/PackagePagePresenter.php' );
		self::assertIsString( $fallback );
		self::assertStringContainsString( "'heading'           => __( 'Releases', 'ran-booster' )", $fallback );
		self::assertStringNotContainsString( 'Release Deployments add-on', $fallback );
		self::assertStringNotContainsString( 'Subscriber feature', $fallback );
	}

	public function test_managed_browser_enabled_is_single_source_of_truth_for_browser_and_footer_review(): void {
		$eligible_status = ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'stable' );
		$nonces          = array(
			'list_candidates'   => 'list-nonce',
			'inspect_candidate' => 'inspect-nonce',
		);

		self::assertTrue( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( $eligible_status, $nonces ) );
		self::assertFalse( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( null, $nonces ) );
		self::assertFalse( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( ReleaseManagementFixture::status( 'branch', 'plugin', ReleaseTrackingEligibility::ELIGIBLE ), $nonces ) );
		self::assertFalse( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::MISSING_UPDATE_URI ), $nonces ) );
		self::assertFalse( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( $eligible_status, array( 'list_candidates' => 'list-nonce' ) ) );
		self::assertFalse( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( $eligible_status, array( 'inspect_candidate' => 'inspect-nonce' ) ) );
		self::assertFalse( \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay::managed_browser_enabled( $eligible_status, $nonces, 'release_repository_conflict' ) );
	}

	/**
	 * @return iterable<string, array{0: string, 1: array<string, string>, 2: int}>
	 */
	public static function provide_htmx_fail_closed_cases(): iterable {
		yield 'switch preflight invalid nonce' => array(
			'process_switch_preflight_htmx_request',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => 'bad',
			),
			400,
		);
		yield 'return lookup invalid nonce' => array(
			'process_return_branch_lookup_htmx_request',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'_wpnonce'                 => 'bad',
			),
			400,
		);
		yield 'return list invalid nonce' => array(
			'process_return_branch_list_htmx_request',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'_wpnonce'                 => 'bad',
			),
			400,
		);
		yield 'return preflight invalid nonce' => array(
			'process_return_preflight_htmx_request',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'_wpnonce'                 => 'bad',
			),
			400,
		);
		yield 'managed list invalid nonce' => array(
			'process_managed_release_list_htmx_request',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => 'bad',
			),
			400,
		);
		yield 'managed inspect invalid nonce' => array(
			'process_managed_release_inspect_htmx_request',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => 'bad',
			),
			400,
		);
		yield 'prospective list invalid nonce' => array(
			'process_prospective_list_htmx_request',
			array(
				'expected_type'   => 'plugin',
				'release_channel' => 'stable',
				'_wpnonce'        => 'bad',
			),
			400,
		);
		yield 'prospective inspect invalid nonce' => array(
			'process_prospective_inspect_htmx_request',
			array(
				'expected_type'   => 'plugin',
				'release_channel' => 'stable',
				'_wpnonce'        => 'bad',
			),
			400,
		);
	}

	/**
	 * @param array<string, string> $request
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_htmx_fail_closed_cases' )]
	public function test_htmx_fragment_endpoints_fail_closed_with_empty_html_on_invalid_nonce_and_forbidden( string $method, array $request, int $expected_invalid_status ): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) ) );
		/** @var array{status:int,html:string} $invalid */
		$invalid = $controls->{$method}( $request );
		self::assertSame( $expected_invalid_status, $invalid['status'] );
		self::assertSame( '', $invalid['html'] );

		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'manage_options', 'update_plugins', 'install_plugins', 'update_themes', 'install_themes' );
		/** @var array{status:int,html:string} $forbidden */
		$forbidden = $controls->{$method}( $request );
		self::assertSame( 403, $forbidden['status'] );
		self::assertSame( '', $forbidden['html'] );
	}

	public function test_htmx_fragments_escape_untrusted_branch_and_release_values(): void {
		$display = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
		$xss     = 'feat/<script>alert(1)</script>';

		ob_start();
		$display->render_return_branch_picker_fragment(
			array(
				'successful' => true,
				'code'       => 'ok',
				'data'       => array(
					'branches'       => array( $xss ),
					'default_branch' => $xss,
					'message'        => '',
				),
			)
		);
		$picker_html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-return-branch-picker-fragment', $picker_html );
		self::assertStringNotContainsString( '<script>', $picker_html );
		self::assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $picker_html );

		ob_start();
		$display->render_managed_candidate_results(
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
		);
		$managed_html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-managed-release-results-fragment', $managed_html );
		self::assertStringNotContainsString( '<script>', $managed_html );
		self::assertStringContainsString( 'data-ran-booster-review-enabled="1"', $managed_html );
	}

	public function test_qualified_save_summary_warning_renders_one_standalone_feedback_item_without_success_notice(): void {
		$messages = array(
			array(
				'type'         => 'warning',
				'code'         => 'ran_booster_package_branch_check',
				'feedback'     => 'package_branch_check',
				'summary_only' => true,
				'message'      => 'Plugin saved. The saved branch could not be found.',
				'action_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins#ran-booster-branch-readiness',
				'action_label' => 'Branch readiness',
			),
		);
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/notices.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-feedback-key="package_branch_check"', $html );
		self::assertStringContainsString( 'data-intent="warning"', $html );
		self::assertStringContainsString( 'data-feedback-standalone="1"', $html );
		self::assertStringContainsString( '>Branch readiness</a>', $html );
		self::assertStringNotContainsString( 'notice-success', $html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $html );
	}

	public function test_prospective_inspect_js_and_php_connect_field_names_match_contract(): void {
		$root = dirname( __DIR__, 3 );
		$js   = (string) file_get_contents( $root . '/assets/ran-booster-release-management.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Contract read of repository JS source.
		$php  = (string) file_get_contents( $root . '/RAN/Admin/ReleaseManagement/ReleaseManagementControls.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Contract read of repository PHP source.

		self::assertSame(
			1,
			preg_match( "/postProspectiveFragment\(\s*'inspect',\s*\{(?P<fields>[^}]+)\}/s", $js, $js_match ),
			'JS prospective inspect payload must be discoverable.'
		);
		self::assertSame(
			1,
			preg_match( '/function process_prospective_inspect_htmx_request\(.*?\n\t\}/s', $php, $php_match ),
			'PHP prospective inspect HTMX handler must be discoverable.'
		);
		$js_fields = $js_match['fields'] ?? '';
		$php_body  = $php_match[0] ?? '';

		$expected_fields = array(
			'release_id',
			'release_tag',
			'release_version',
			'connect_package_name',
			'connect_provider_label',
			'connect_working_copy_marker',
		);
		foreach ( $expected_fields as $field ) {
			self::assertMatchesRegularExpression( '/\b' . preg_quote( $field, '/' ) . '\s*:/', $js_fields, "JS must send {$field}." );
			if ( in_array( $field, array( 'release_version', 'release_tag', 'connect_package_name', 'connect_provider_label', 'connect_working_copy_marker' ), true ) ) {
				self::assertStringContainsString( "\$request['{$field}']", $php_body, "PHP must read {$field}." );
			}
		}

		// Verify end-to-end rendering of Connect dialog with those exact fields for both working-copy and replace modes.
		$display = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
		$render  = static function ( bool $working_copy ) use ( $display ): string {
			ob_start();
			$display->render_prospective_inspect_fragment(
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
			);
			return (string) ob_get_clean();
		};
		$wc_html = $render( true );
		self::assertStringContainsString( 'Sample Plugin', $wc_html );
		self::assertStringContainsString( 'v2.4.0', $wc_html );
		self::assertStringContainsString( '.hg', $wc_html );

		$replace_html = $render( false );
		self::assertStringContainsString( 'Sample Plugin', $replace_html );
		self::assertStringContainsString( 'Bitbucket', $replace_html );
		self::assertStringContainsString( 'v2.4.0', $replace_html );
		self::assertStringNotContainsString( 'the Git provider', $replace_html );
	}

	public function test_switch_and_return_htmx_preflight_fragments_emit_real_wp_create_nonce_tokens(): void {
		// Switch to releases HTMX preflight dialog emits a real wp_create_nonce() token for the enable handler.
		$branch_status                   = ReleaseManagementFixture::status( 'branch', 'plugin' );
		$switch_tracking                 = new ReleaseTrackingFacadeDouble( $branch_status );
		$switch_tracking->candidate_list = new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate( 'rel-2.0.0', 'v2.0.0', '2.0.0', false, '2026-07-20T00:00:00Z', array( 'example-2.0.0.zip' ), 'asset-2.0.0', str_repeat( 'a', 64 ) ),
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
		self::assertGreaterThan(
			0,
			preg_match_all( '/<input\b[^>]*name="_wpnonce"[^>]*value="([^"]+)"/', $switch_response['html'], $switch_matches ),
			'Switch-to-releases HTMX dialog fragment must render a hidden _wpnonce field.'
		);
		$enable_action = $switch_tracking->nonce_action( 'enable', 'plugin', 'example/example.php', 3 );
		$enable_nonce  = \RAN\Admin\ReleaseManagement\wp_create_nonce( $enable_action );
		foreach ( $switch_matches[1] as $rendered_nonce ) {
			self::assertSame( $enable_nonce, $rendered_nonce );
			self::assertNotSame( $enable_action, $rendered_nonce );
			self::assertNotFalse( \RAN\Admin\ReleaseManagement\wp_verify_nonce( $rendered_nonce, $enable_action ) );
		}

		// Return to branch HTMX preflight fragment emits a real wp_create_nonce() token for the return_to_branch handler.
		$release_status  = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$return_tracking = new ReleaseTrackingFacadeDouble( $release_status );
		$return_controls = ReleaseManagementFixture::controls( $return_tracking );
		$return_response = $return_controls->process_return_preflight_htmx_request(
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
		self::assertGreaterThan(
			0,
			preg_match_all( '/<input\b[^>]*name="_wpnonce"[^>]*value="([^"]+)"/', $return_response['html'], $return_matches ),
			'Return-to-branch HTMX preflight fragment must render a hidden _wpnonce field.'
		);
		$return_action = $return_tracking->nonce_action( 'return_to_branch', 'plugin', 'example/example.php', 3 );
		$return_nonce  = \RAN\Admin\ReleaseManagement\wp_create_nonce( $return_action );
		foreach ( $return_matches[1] as $rendered_nonce ) {
			self::assertSame( $return_nonce, $rendered_nonce );
			self::assertNotSame( $return_action, $rendered_nonce );
			self::assertNotFalse( \RAN\Admin\ReleaseManagement\wp_verify_nonce( $rendered_nonce, $return_action ) );
		}
	}

	public function test_release_management_script_honors_mutable_auto_update_gate_and_provider_link(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Contract read of repository JS source.
		$js = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/ran-booster-release-management.js' );

		self::assertStringContainsString( "'data-ran-booster-allow-mutable-release-auto-updates'", $js );
		self::assertStringContainsString( '!allowMutableReleaseAutoUpdates &&', $js );
		self::assertStringContainsString( "'[data-ran-booster-create-release-not-immutable-action]'", $js );
		self::assertStringContainsString( "'data-ran-booster-github-docs-url'", $js );
		self::assertStringContainsString( "'data-ran-booster-mutable-settings-url'", $js );
		self::assertStringContainsString( "'Mutable release auto-update setting'", $js );
		self::assertStringContainsString( "'Immutable releases documentation'", $js );
	}
}
