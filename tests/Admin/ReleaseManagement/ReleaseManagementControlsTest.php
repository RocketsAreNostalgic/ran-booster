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
		require_once dirname( __DIR__, 2 ) . '/Support/PackageViewWordPressFunctions.php';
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

			$_GET['ran_booster_release_recheck'] = '1';
			foreach ( array( 'stable', 'prerelease' ) as $channel ) {
				$_GET['_ran_booster_release_list_nonce'][ $channel ] = 'nonce-for-' . $tracking->nonce_action( 'list_candidates', 'plugin', $status->identifier(), 3, $channel );
			}
			ob_start();
			try {
				$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
				$html = (string) ob_get_contents();
			} finally {
				ob_end_clean();
			}
			self::assertStringContainsString( 'Stable track: the latest version could not be determined.', $html );
			self::assertStringContainsString( 'Preview track: the latest version could not be determined.', $html );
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
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'create', 'edit' ) as $mode ) {
				$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type ) ) );
				ob_start();
				$controls->render_advanced_source_section( $mode, $type, 'release_asset', 'edit' === $mode ? new PackageProjection( 'release_asset', $type ) : null, 'https://example.test/wp-admin/admin.php' );
				$html     = (string) ob_get_clean();
				$document = new \DOMDocument();
				$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new \DOMXPath( $document );
				self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-release-observations and @hidden and @role="status"])' ) );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//fieldset//*[@data-ran-booster-release-observations])' ) );
			}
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
				'ran_booster_admin_package_save_release_check',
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
				'admin_post_ran_booster_release_install',
				'admin_post_ran_booster_release_install_chosen',
				'wp_ajax_ran_booster_release_list_candidates',
				'wp_ajax_ran_booster_release_inspect',
				'wp_ajax_ran_booster_release_switch_preflight',
				'wp_ajax_ran_booster_branch_return_preflight',
				'wp_ajax_ran_booster_branch_return_lookup',
				'wp_ajax_ran_booster_managed_release_list_candidates',
				'wp_ajax_ran_booster_managed_release_inspect',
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
			array( 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n' ),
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

	public function test_package_pages_enqueue_dialog_dependency_only_outside_creation_pages(): void {
		$controls = ReleaseManagementFixture::controls();
		foreach ( array( 'ran-booster-plugins', 'ran-booster-themes' ) as $page ) {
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
}
