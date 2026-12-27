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

use DOMDocument;
use DOMXPath;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\{Before, DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\Admin\ReleaseManagement\{ReleaseManagementControls, ReleaseManagementDisplay};
use RAN\RepositoryProvider\{RepositoryReleaseCandidate, RepositoryReleaseCandidateList};
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Verifies Core-owned release management hooks, assets, docs, HTMX fail-closed guards, and escaping. */
final class ReleaseManagementControlsTest extends TestCase {
	use AssertsMarkupStrings;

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
			$package                  = new PackageProjection( 'branch', 'plugin' );

			$html = self::capture_output(
				static fn () => $controls->render_advanced_source_section( 'edit', 'plugin', 'branch', $package, $package->settings_url() )
			);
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
		$display = new ReleaseManagementDisplay();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$status   = ReleaseManagementFixture::status( 'release_asset', $type );
			$html     = self::capture_output(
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
			$document = new DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new DOMXPath( $document );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-release-observations and @role="status"])' ), $type );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//fieldset//*[@data-ran-booster-release-observations])' ), $type );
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

	public function test_hydrates_the_existing_source_choice_without_a_standalone_product_identity(): void {
		$hydrated = ReleaseManagementFixture::controls()->filter_source_choices(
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
		self::assertFalse( array_key_exists( 'meta', $hydrated['release_asset'] ) );
		self::assertStringNotContainsString(
			'Release Deployments',
			implode( ' ', array_filter( $hydrated['release_asset'], 'is_string' ) )
		);
	}

	public function test_create_assets_expose_only_complete_provider_projection_and_new_actions(): void {
		$prospective                      = new ProspectiveReleaseFacadeDouble();
		$prospective->supported_providers = array( 'gh', 'acme' );
		self::enqueue_for_page( ReleaseManagementFixture::controls( prospective: $prospective ), 'ran-booster-themes-create' );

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
			self::enqueue_for_page( $controls, $page );

			self::assertSame(
				array( 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n', 'ran-booster-dialog' ),
				$GLOBALS['ran_booster_release_management_test_scripts']['ran-booster-release-management']['dependencies'],
				$page
			);
		}
	}

	public function test_documentation_is_core_owned_and_contains_no_retired_product_names(): void {
		$sections = ReleaseManagementFixture::controls()->filter_documentation_sections( array(), 'https://example.test/docs', 'site' );

		self::assertCount( 1, $sections );
		self::assertStringNotContainsString( 'release-deployments', $sections[0]['id'] );
		self::assertIsCallable( $sections[0]['content'] );
		$html = self::capture_output( static fn () => ( $sections[0]['content'] )() );

		self::assertSame( 'ran-booster-documentation-published-releases', $sections[0]['id'] );
		self::assertSame( 'Releases', $sections[0]['summary'] );
		self::assert_contains_all(
			$html,
			array(
				'choose Releases, review Release readiness, then choose Use releases',
				'Booster checks and installs the release in one step; viewing settings changes nothing.',
				'Updates set to Disabled can&#039;t switch in either direction',
				'Use Check releases on the managed Plugins or Themes screen',
				'Treat a published release asset as immutable.',
				'publish a corrected release instead of replacing its ZIP or changing installed metadata.',
				'Use your Git provider’s release guidance to publish an eligible installable plugin or theme ZIP.',
				'Keep package identity consistent from release selection through installation.',
				'https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration.md',
				'Package update orchestration guide',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'Release Deployments',
				'ran-booster-release-deployments',
				'Update URI',
				'PU-032',
			)
		);
		self::assert_omits_all( strtolower( $html ), array( 'add-on', 'setup pull request' ) );
	}

	public function test_advanced_source_summary_reflects_persisted_source_in_edit_mode_regardless_of_selected_tab(): void {
		$cases = array(
			'persisted releases' => array( 'release_asset', 'branch', 'Branch', 'Releases · Active' ),
			'persisted branch'   => array( 'branch', 'release_asset', 'Releases', 'Branch · Active' ),
		);
		foreach ( $cases as $label => list( $persisted, $projection_source, $initial_summary, $expected ) ) {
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
	}

	public function test_advanced_source_summary_create_mode_preserves_prospective_published_release_behavior(): void {
		self::assertSame(
			'Releases · Stable',
			ReleaseManagementFixture::controls()->filter_advanced_source_summary( 'Branch', 'create', 'plugin', 'release_asset', null )
		);
	}

	public function test_advanced_source_summary_projection_tracks_persisted_source(): void {
		$cases = array(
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
					'badges'  => array(
						array( 'label' => 'Stable' ),
						array( 'label' => 'Active' ),
					),
				),
				'branch',
				array(
					'heading' => 'Branch',
					'badges'  => array( array( 'label' => 'src/plugins' ) ),
					'status'  => 'Active',
				),
			),
		);
		foreach ( $cases as $label => list( $status, $package, $input, $tab, $expected ) ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( $status ) );
			self::assertSame(
				$expected,
				$controls->filter_advanced_source_summary_projection( $input, 'edit', 'plugin', $tab, $package ),
				$label
			);
		}
	}

	public function test_retired_package_operation_actions_hook_has_zero_remaining_references(): void {
		$retired_hook = implode( '_', array( 'ran', 'booster', 'admin', 'package', 'operation', 'actions' ) );
		$root         = dirname( __DIR__, 3 );
		$matches      = array();

		foreach ( array( 'RAN', 'views', 'assets', 'scripts', 'tests', 'docs' ) as $directory ) {
			$path = $root . '/' . $directory;
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( ! $file instanceof SplFileInfo || ! $file->isFile() ) {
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
		$root = dirname( __DIR__, 3 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local source-conformance read.
		$source = file_get_contents( $root . '/RAN/Admin/ReleaseManagement/ReleaseManagementControls.php' );
		self::assertIsString( $source );
		self::assert_omits_all(
			$source,
			array(
				'ran_booster_release_deployments',
				'ran-booster-release-deployments',
				"'ran-booster-release-deployments'",
				'Release Deployments add-on',
			)
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local fallback-view conformance read.
		$fallback = file_get_contents( $root . '/RAN/Admin/PackagePagePresenter.php' );
		self::assertIsString( $fallback );
		self::assertStringContainsString( "'heading'           => __( 'Releases', 'ran-booster' )", $fallback );
		self::assert_omits_all( $fallback, array( 'Release Deployments add-on', 'Subscriber feature' ) );
	}

	public function test_managed_browser_enabled_is_single_source_of_truth_for_browser_and_footer_review(): void {
		$eligible_status = ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::ELIGIBLE, false, 'stable' );
		$nonces          = array(
			'list_candidates'   => 'list-nonce',
			'inspect_candidate' => 'inspect-nonce',
		);

		$cases = array(
			'eligible'              => array( true, $eligible_status, $nonces, '' ),
			'null status'           => array( false, null, $nonces, '' ),
			'branch source'         => array( false, ReleaseManagementFixture::status( 'branch', 'plugin', ReleaseTrackingEligibility::ELIGIBLE ), $nonces, '' ),
			'missing update uri'    => array( false, ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::MISSING_UPDATE_URI ), $nonces, '' ),
			'missing inspect nonce' => array( false, $eligible_status, array( 'list_candidates' => 'list-nonce' ), '' ),
			'missing list nonce'    => array( false, $eligible_status, array( 'inspect_candidate' => 'inspect-nonce' ), '' ),
			'repository conflict'   => array( false, $eligible_status, $nonces, 'release_repository_conflict' ),
		);
		foreach ( $cases as $label => list( $expected, $status, $case_nonces, $conflict ) ) {
			self::assertSame(
				$expected,
				ReleaseManagementDisplay::managed_browser_enabled( $status, $case_nonces, $conflict ),
				$label
			);
		}
	}

	/**
	 * @return iterable<string, array{0: string, 1: array<string, string>, 2: int}>
	 */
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

	/**
	 * @param array<string, string> $request
	 */
	#[DataProvider( 'provide_htmx_fail_closed_cases' )]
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
		$display = new ReleaseManagementDisplay();
		$xss     = 'feat/<script>alert(1)</script>';

		$picker_html = self::capture_output(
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
		self::assert_contains_all(
			$picker_html,
			array(
				'data-ran-booster-return-branch-picker-fragment',
				'&lt;script&gt;alert(1)&lt;/script&gt;',
			)
		);
		self::assertStringNotContainsString( '<script>', $picker_html );

		$managed_html = self::capture_output(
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
		self::assert_contains_all(
			$managed_html,
			array(
				'data-ran-booster-managed-release-results-fragment',
				'data-ran-booster-review-enabled="1"',
			)
		);
		self::assertStringNotContainsString( '<script>', $managed_html );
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
		$html     = self::capture_output(
			static function () use ( $messages ): void {
				require dirname( __DIR__, 3 ) . '/views/notices.php';
			}
		);

		self::assert_contains_all(
			$html,
			array(
				'data-feedback-key="package_branch_check"',
				'data-intent="warning"',
				'data-feedback-standalone="1"',
				'>Branch readiness</a>',
			)
		);
		self::assert_omits_all( $html, array( 'notice-success', 'data-ran-booster-ui-notice' ) );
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

		foreach ( array(
			'release_id',
			'release_tag',
			'release_version',
			'connect_package_name',
			'connect_provider_label',
			'connect_working_copy_marker',
		) as $field ) {
			self::assertMatchesRegularExpression( '/\b' . preg_quote( $field, '/' ) . '\s*:/', $js_fields, "JS must send {$field}." );
			if ( 'release_id' !== $field ) {
				self::assertStringContainsString( "\$request['{$field}']", $php_body, "PHP must read {$field}." );
			}
		}

		// Verify end-to-end rendering of Connect dialog with those exact fields for both working-copy and replace modes.
		$display = new ReleaseManagementDisplay();
		$render  = static fn ( bool $working_copy ): string => self::capture_output(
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
		self::assert_contains_all( $render( true ), array( 'Sample Plugin', 'v2.4.0', '.hg' ) );

		$replace_html = $render( false );
		self::assert_contains_all( $replace_html, array( 'Sample Plugin', 'Bitbucket', 'v2.4.0' ) );
		self::assertStringNotContainsString( 'the Git provider', $replace_html );
	}

	public function test_switch_and_return_htmx_preflight_fragments_emit_real_wp_create_nonce_tokens(): void {
		// Ensure ReleaseVersion is loaded in standalone runs without affecting the separate-process unloaded test.
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';

		// Switch to releases HTMX preflight dialog emits a real wp_create_nonce() token for the enable handler.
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

		// Return to branch HTMX preflight fragment emits a real wp_create_nonce() token for the return_to_branch handler.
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

	private static function enqueue_for_page( ReleaseManagementControls $controls, string $page ): void {
		$_GET['page'] = $page; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen fixture.
		$controls->enqueue_prospective_assets();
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

	/** @param callable(): void $render */
	private static function capture_output( callable $render ): string {
		ob_start();
		try {
			$render();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
