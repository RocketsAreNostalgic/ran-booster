<?php
/**
 * Integration tests for release management security, authority, anti-tampering, TOCTOU, lock, and edge-UI invariants.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../../Activity/ActivityConnection.php';
require_once __DIR__ . '/../../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../../Support/NonceFieldHttpFunctions.php';

use ArrayObject;
use DOMElement;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\{ProspectiveReleaseResult, ReleaseTrackingEligibility, ReleaseTrackingPreflight, ReleaseTrackingResult, ReleaseTrackingStatus};
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\ReleaseManagement\{ReleaseManagementControls, ReleaseManagementDisplay, ReleaseTrackingOperations};
use RAN\RepositoryProvider\{RepositoryReleaseCandidate, RepositoryReleaseCandidateList};
use RAN\Storage\{Database, RepositorySourceGuard};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, CapturesBoosterLog, DomXPathTrait, HtmxResponseCapture, InMemoryWpdb, RepositorySourceGuardDatabase};
use ReflectionMethod;
use RuntimeException;
use stdClass;
use UnhandledMatchError;

/**
 * Verifies ReleaseManagementControls and ReleaseManagementDisplay security, authority, anti-tampering, TOCTOU, and lock contracts.
 */
final class ReleaseManagementPackageAdministrationTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;
	use DomXPathTrait;

	private const PLUGIN_PAGE = array(
		'page'    => 'ran-booster-plugins',
		'package' => 'example/example.php',
	);

	private const CONFIRM_ENABLE = array(
		'release_channel' => 'stable',
		'confirm_switch'  => '1',
	);

	#[Before]
	#[After]
	public function reset_word_press(): void {
		$this->stop_log_capture();
		ReleaseManagementFixture::reset_word_press();
		self::clear_site_offers();
		unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_read_only_check'], $GLOBALS['ran_booster_feedback_test'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_activity_listeners'], $_SERVER['HTTP_HX_REQUEST'] );
	}

	/** @return array{ReleaseTrackingFacadeDouble, ReleaseManagementControls} */
	private static function tracking_pair( ?ReleaseTrackingStatus $status = null, ?callable $updates_forced_off = null ): array {
		$tracking = new ReleaseTrackingFacadeDouble( $status ?? ReleaseManagementFixture::status() );

		return array( $tracking, ReleaseManagementFixture::controls( $tracking, updates_forced_off: $updates_forced_off ) );
	}

	private static function single_candidate( string $version = '1.2.0', string $id = '42', ?string $asset_id = null, ?string $sha = null ): RepositoryReleaseCandidateList {
		return new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate(
					$id,
					'v' . $version,
					$version,
					str_contains( $version, '-' ),
					'2026-08-20T09:00:00Z',
					array( 'example.zip' ),
					$asset_id ?? '',
					$sha ?? ''
				),
			)
		);
	}

	private function render_source_actions( ReleaseManagementControls $controls, string $type = 'plugin', string $identifier = 'example/example.php', int $revision = 3 ): string {
		return ReleaseManagementTestHelpers::capture_output( static fn () => $controls->render_update_source_actions( 'release_asset', 'release_asset', $type, $identifier, $revision ) );
	}

	private function render_controls_notice( ReleaseManagementControls $controls ): string {
		return ReleaseManagementTestHelpers::capture_output( static fn () => $controls->render_operation_notice() );
	}

	private function render_notice( string $code, bool $successful, string $type = '', string $identifier = '', string $channel = '', string $provider_code = '', ?string $credential_id = null ): string {
		return ReleaseManagementTestHelpers::capture_output( static fn () => ( new ReleaseManagementDisplay() )->render_operation_notice( $code, $successful, $type, $identifier, $channel, provider_code: $provider_code, credential_id: $credential_id ) );
	}

	/**
	 * @param array<string, string>                                                    $nonces
	 * @param list<array{name: string, url: string, type: string}>                     $repository_conflict
	 * @param array{id: int, status: string, reason: string, checked_at: int}|false|null $last_check
	 */
	private function render_display_settings( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status = null, string $channel = '', array $nonces = array(), array $repository_conflict = array(), array|false|null $last_check = null, ?string $manage_credentials_url = null ): string {
		return ReleaseManagementTestHelpers::capture_output( static fn () => ( new ReleaseManagementDisplay() )->render_settings( $package, $status, $package->settings_url(), $channel, $nonces, repository_conflict: $repository_conflict, last_check: $last_check, manage_credentials_url: $manage_credentials_url ) );
	}

	/**
	 * @param callable(): void $handler
	 * @return array<string, mixed>
	 */
	private function capture_hx_location( callable $handler ): array {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			self::assert_throws( RuntimeException::class, $handler, 'Expected the HX response to stop execution.', 'hx-redirect' );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}
		$location = json_decode( substr( (string) ( $GLOBALS['ran_booster_release_management_test_header'] ?? '' ), strlen( 'HX-Location: ' ) ), true );
		self::assertIsArray( $location );

		return $location;
	}

	private static function set_site_offer( string $type, string $identifier, string $new_version, string $package = 'cached-offer' ): void {
		$transient = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$entry     = array(
			$type         => $identifier,
			'new_version' => $new_version,
			'package'     => $package,
		);
		$offer     = (object) array( 'response' => array( $identifier => 'plugin' === $type ? (object) $entry : $entry ) );
		// ReleaseRecheckWordPressFunctions shadows RAN\WordPress\get_site_transient() in full-suite runs.
		$GLOBALS['ran_booster_test_site_transients'][ $transient ] = $offer;
		$GLOBALS['ran_booster_recheck_transients'][ $transient ]   = $offer;
	}

	private static function clear_site_offers(): void {
		unset( $GLOBALS['ran_booster_test_site_transients'], $GLOBALS['ran_booster_recheck_transients'], $GLOBALS['ran_booster_recheck_read_failure'], $GLOBALS['ran_booster_recheck_read_filter'] );
	}

	/** @param array<string, mixed>|callable $answer */
	private static function prime_install_filter( array|callable $answer ): void {
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => $answer,
		);
	}

	/** @return array<string, mixed> */
	private static function install_answer( string $status = 'installed', string $code = 'update_completed' ): array {
		$answer = array(
			'status'               => $status,
			'code'                 => $code,
			'finalization_pending' => false,
		);
		if ( 'installed' === $status ) {
			$answer['finalization'] = array(
				'commit'          => 'completed',
				'host_completion' => 'completed',
			);
		} elseif ( 'confirmation_changed' === $code ) {
			$answer['finalization'] = array(
				'commit'          => 'not_attempted',
				'host_completion' => 'completed',
				'lease'           => 'released',
				'archive_cleanup' => 'clean',
			);
		}

		return $answer;
	}

	private static function ready_preflight( string $version = '1.2.0', string $release_id = '42', string $slug = 'example-plugin' ): ReleaseTrackingPreflight {
		return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, $slug, $version, release_tag: 'v' . $version, release_identity: $release_id, artifact_identity: 'asset42', artifact_sha256: str_repeat( 'a', 64 ) );
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	private function post_request( string $operation, string $type = 'plugin', string $identifier = 'example/example.php', array $extra = array(), ?string $nonce = null ): array {
		return $extra + array(
			'expected_type'            => $type,
			'expected_identifier'      => $identifier,
			'expected_source_revision' => '3',
			'_wpnonce'                 => $nonce ?? 'nonce-for-release-tracking-' . $operation . '-' . $type . '-' . $identifier . '-3',
		);
	}

	/** @return array<string, string> */
	private function inspect_request( ReleaseTrackingFacadeDouble $tracking, string $type = 'plugin', string $identifier = 'example/example.php', string $release_id = '42', string $tag = 'v1.2.0', string $channel = 'stable' ): array {
		return $this->post_request(
			'inspect_candidate',
			$type,
			$identifier,
			array(
				'release_channel' => $channel,
				'release_id'      => $release_id,
				'release_tag'     => $tag,
			),
			\RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'inspect_candidate', $type, $identifier, 3, $channel ) )
		);
	}

	/** @return array<string, string> */
	private function return_preflight_request( string $branch = 'main' ): array {
		return $this->post_request( 'return_preflight', extra: array( 'target_branch' => $branch ) );
	}

	/** @return array<string, string> */
	private function managed_request( string $operation, string $channel = 'stable' ): array {
		return $this->post_request( $operation, extra: array( 'release_channel' => $channel ), nonce: 'nonce-for-release-tracking-' . $operation . '-plugin-example/example.php-3-' . $channel );
	}

	/**
	 * @param callable(): void $callback
	 * @return list<string>
	 */
	private function capture_log_lines( callable $callback ): array {
		$this->start_log_capture();
		try {
			$callback();

			return $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
	}

	private function conflict_controls( bool $unavailable = false, int $extra_count = 0, string $repository_id = '101' ): ReleaseManagementControls {
		$database = new RepositorySourceGuardDatabase();
		$rows     = array( array( 1, 'example/example.php' ), array( 1, 'nested/nested.php' ), array( 2, 'companion-theme' ) );
		for ( $i = 0; $i < $extra_count; ++$i ) {
			$rows[] = array( 2, 'extra-' . $i );
		}
		foreach ( $rows as [ $type, $identifier ] ) {
			$database->rows[] = (object) array(
				'type'                   => $type,
				'package'                => $identifier,
				'source'                 => 'branch',
				'provider'               => 'gh',
				'provider_repository_id' => $repository_id,
			);
		}
		$database->last_error = $unavailable ? 'Read unavailable' : '';

		return ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( failure_code: 'release_repository_conflict', repository_id: $repository_id ) ),
			source_guard: new RepositorySourceGuard( $database, $this->createStub( Database::class ) )
		);
	}

	private function set_conflict_result( string $code, bool $successful = false ): void {
		$payload = \RAN\Admin\ReleaseManagement\wp_json_encode( array( $code, $successful, 'plugin', 'example/example.php', 'stable' ) );
		self::assertIsString( $payload );
		$_GET = array(
			'ran_booster_release_result'       => $code,
			'ran_booster_release_success'      => $successful ? '1' : '0',
			'ran_booster_release_type'         => 'plugin',
			'ran_booster_release_package'      => 'example/example.php',
			'ran_booster_release_channel'      => 'stable',
			'ran_booster_release_result_nonce' => 'nonce-for-ran-booster-result-' . hash( 'sha256', $payload ),
		);
	}

	private function switch_candidates( string ...$versions ): RepositoryReleaseCandidateList {
		ReleaseManagementTestHelpers::load_release_version();

		return new RepositoryReleaseCandidateList(
			array_map( static fn ( string $version ): RepositoryReleaseCandidate => new RepositoryReleaseCandidate( 'rel-' . $version, 'v' . $version, $version, false, '2026-06-01T00:00:00Z', array( 'plugin.zip' ), 'asset-' . $version, hash( 'sha256', $version ) ), array_values( $versions ) )
		);
	}

	/** @return array<string, mixed> */
	private static function expected_switch_confirmation( string $version = '2.0.0' ): array {
		return array(
			'confirmation'      => array(
				'artifact_identity' => 'asset-' . $version,
				'artifact_sha256'   => hash( 'sha256', $version ),
				'installed_version' => '1.0.0',
			),
			'identity'          => 'rel-' . $version,
			'tag'               => 'v' . $version,
			'version'           => $version,
			'installed_version' => '1.0.0',
		);
	}

	/** @return array<string, string> */
	private function enable_failure_query( string $reason, string $detail = '', string $code = 'release_unavailable' ): array {
		list( $tracking, $controls ) = self::tracking_pair();
		$tracking->enable_result     = ReleaseTrackingResult::failed( $code, 'Published release assets could not be validated.', $reason, $detail );

		return ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', self::CONFIRM_ENABLE + $this->request( 'enable' ) ) );
	}

	/** @return array<string, string> */
	private function request( string $operation ): array {
		return $this->post_request( $operation )
			+ ( 'enable' === $operation ? $this->confirmed_release_fields( 'plugin', 'example/example.php', 'stable' ) : array() )
			+ ( 'return_to_branch' === $operation ? $this->confirmed_return_fields( 'plugin', 'example/example.php' ) : array() );
	}

	/** @return array<string, string> */
	private function confirmed_return_fields( string $type, string $identifier, string $branch = 'main', string $branch_version = '1.2.0', bool $older = false ): array {
		$commit       = 'abcdef1234567890abcdef1234567890abcdef12';
		$return_nonce = 'nonce-for-release-tracking-return_to_branch-' . $type . '-' . $identifier . '-3';
		$payload      = \RAN\Admin\ReleaseManagement\wp_json_encode( array( $type, $identifier, 3, $branch, $commit, $branch_version, '1.0.0', $older, $return_nonce ) );

		return array(
			'confirmed_branch'            => $branch,
			'confirmed_commit'            => $commit,
			'confirmed_branch_version'    => $branch_version,
			'confirmed_installed_version' => '1.0.0',
			'confirmed_branch_older'      => $older ? '1' : '0',
			'confirmed_return_nonce'      => \RAN\Admin\ReleaseManagement\wp_create_nonce( 'ran-booster-return-branch-' . hash( 'sha256', is_string( $payload ) ? $payload : '' ) ),
		);
	}

	/** @return array<string, string> */
	private function confirmed_release_fields( string $type, string $identifier, string $channel ): array {
		$payload = \RAN\Admin\ReleaseManagement\wp_json_encode( array( $type, $identifier, 3, $channel, 'rel-2.0.0', 'v2.0.0', '2.0.0', false, '1.0.0', 'nonce-for-release-tracking-enable-' . $type . '-' . $identifier . '-3', 'asset-2.0.0', hash( 'sha256', '2.0.0' ) ) );

		return array(
			'artifact_identity'           => 'asset-2.0.0',
			'artifact_sha256'             => hash( 'sha256', '2.0.0' ),
			'confirmed_release_identity'  => 'rel-2.0.0',
			'confirmed_release_tag'       => 'v2.0.0',
			'confirmed_release_version'   => '2.0.0',
			'confirmed_release_older'     => '0',
			'confirmed_installed_version' => '1.0.0',
			'confirmed_release_nonce'     => \RAN\Admin\ReleaseManagement\wp_create_nonce( 'ran-booster-older-switch-' . hash( 'sha256', is_string( $payload ) ? $payload : '' ) ),
		);
	}

	private function nonce( string $operation ): string {
		return 'nonce-for-release-tracking-' . $operation . '-plugin-example/example.php-3';
	}

	private function assert_managed_picker_relationship( string $installed, string $candidate, string $expected ): void {
		$tag                            = 'v' . $candidate;
		list( $tracking, $controls )    = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', channel: 'prerelease', installed_version: $installed ) );
		$tracking->candidate_list       = self::single_candidate( $candidate );
		$tracking->candidate_inspection = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example-plugin', $candidate, release_tag: $tag );
		$list                           = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates', 'prerelease' ) );
		$inspection                     = $controls->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate', 'prerelease' ) + array(
				'release_id'  => '42',
				'release_tag' => $tag,
			)
		);
		self::assertSame( array( true, true, $expected, $expected ), array( $list['successful'], $inspection['successful'], $list['data']['candidates'][0]['version_relationship'], $inspection['data']['version_relationship'] ) );
	}

	public function test_unmarked_and_invalid_display_projections_fail_closed(): void {
		$unmarked = new class() {
			public int $reads = 0;

			public function type(): string {
				++$this->reads;

				return 'plugin';
			}

			public function settings_url(): string {
				return 'https://example.test/wp-admin/admin.php';
			}
		};
		$display  = new ReleaseManagementDisplay();

		self::assertSame( '', ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_settings( $unmarked, null, $unmarked->settings_url() ) ) );
		self::assertSame( 0, $unmarked->reads );
		foreach ( array( new PackageProjection( 'unknown' ), new PackageProjection( 'branch', 'unknown' ), new PackageProjection( 'branch', 'plugin', 0 ) ) as $invalid ) {
			self::assertSame( '', $this->render_display_settings( $invalid ) );
		}
	}

	public function test_repository_conflict_notice_escapes_names_excludes_self_and_blocks_when_unavailable(): void {
		$package  = new PackageProjection();
		$controls = $this->conflict_controls();
		$html     = ReleaseManagementTestHelpers::render_release_section( $controls, $package, 'release_asset' );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-release-gate-notice' ) );
		self::assert_contains_all( $html, array( 'Conflicting packages', 'page=ran-booster-plugins&amp;package=nested%2Fnested.php', 'page=ran-booster-themes&amp;package=companion-theme', 'aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>' ) );
		self::assertSame( 1, preg_match( '/<ul class="ul-disc">(.*?)<\/ul>/s', $html, $list ) );
		self::assertStringNotContainsString( 'example%2Fexample.php', $list[1] ?? '' );
		self::assertFalse( $controls->filter_source_choices( array( 'release_asset' => array() ), 'edit', 'plugin', $package, $package->settings_url() )['release_asset']['disabled'] );

		foreach ( array( false, true ) as $unavailable ) {
			$this->set_conflict_result( 'release_repository_conflict' );
			$blocked = ReleaseManagementTestHelpers::render_release_section( $this->conflict_controls( $unavailable ), $package, 'release_asset' );
			self::assertSame( 1, substr_count( $blocked, 'Releases require exclusive use of this repository.' ) );
			self::assertMatchesRegularExpression( '/button[^>]+disabled[^>]*>Use releases<\/button>/', $blocked );
		}
		$_GET = array();

		$escaped = $this->render_display_settings(
			$package,
			ReleaseManagementFixture::status( failure_code: 'release_repository_conflict' ),
			repository_conflict: array(
				array(
					'name' => '<img src=x onerror=alert(1)>',
					'url'  => $package->settings_url(),
					'type' => 'plugin',
				),
			)
		);
		self::assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $escaped );
		self::assertStringNotContainsString( '<img', $escaped );

		$long = ReleaseManagementTestHelpers::render_release_section( $this->conflict_controls( extra_count: 12 ), $package, 'release_asset' );
		self::assertSame( 1, substr_count( $long, '>View all conflicting packages</a>' ) );
		self::assertStringContainsString( 'tab=gh&amp;panel=repositories&amp;repository=101"', $long );
		self::assert_omits_all( $long, array( 'repository_view', 'extra-11' ) );
	}

	#[TestWith( array( 'repo-id ' ), 'padded id' )]
	#[TestWith( array( 'repo+id%20&view#part' ), 'query characters' )]
	public function test_release_conflict_link_round_trips_the_exact_repository_id( string $repository_id ): void {
		$html = ReleaseManagementTestHelpers::render_release_section( $this->conflict_controls( extra_count: 12, repository_id: $repository_id ), new PackageProjection(), 'release_asset' );
		self::assertSame( 1, preg_match( '~href="([^"]+)">View all conflicting packages</a>~', $html, $matches ) );
		$query = ReleaseManagementTestHelpers::parse_url_query_strings( html_entity_decode( $matches[1] ?? '' ) );
		self::assertSame( $repository_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
	}

	public function test_unavailable_repository_storage_disables_managed_release_actions_without_conflict_list(): void {
		list( , $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', failure_code: 'repository_source_unavailable' ) );
		$html               = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assertMatchesRegularExpression( '/button[^>]+disabled[^>]*>Check now<\/button>/', $html );
		self::assert_contains_all( $html, array( 'Booster could not safely read this package&#039;s repository storage. Check <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">package storage</a> and retry.', '<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"', 'data-ran-booster-managed-release-browser-disabled="true"' ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-save-and-check', 'Conflicting packages', '<ul class="ul-disc">', 'Open WordPress updates' ) );
	}

	public function test_credential_authority_controls_activity_credential_and_readiness_links(): void {
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) ) . '">Activity</a>',
			$this->render_notice( 'refresh_check_failed', false, 'plugin', 'example/example.php', provider_code: 'gh' )
		);
		foreach ( array( 'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' ) as $code ) {
			self::assertStringContainsString( 'Check the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-99">saved credential</a> and try again.', $this->render_notice( $code, false, 'plugin', 'example/example.php', provider_code: 'gh', credential_id: 'cred-99' ), $code );
		}

		// Without activate_plugins, credential failure notices stay plain text and never leak credential IDs.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$unlinked                                 = $this->render_notice( 'provider_credential_rejected', false, 'plugin', 'example/example.php', provider_code: 'gh', credential_id: 'cred-99' );
		self::assertStringContainsString( 'Check the saved credential and try again.', $unlinked );
		self::assert_omits_all( $unlinked, array( '<a ', 'cred-99' ) );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		$package = new PackageProjection( 'release_asset', 'plugin' );
		$status  = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$failed  = array(
			'id'         => 1,
			'status'     => 'failed',
			'reason'     => 'credential_rejected',
			'checked_at' => 1795000000,
		);
		self::assert_contains_all(
			$this->render_display_settings( $package, $status, 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: $failed, manage_credentials_url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials' ),
			array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials">Manage credentials</a>', 'ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="repository_access"' )
		);
		self::assertStringNotContainsString( 'Manage credentials', $this->render_display_settings( $package, $status, 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: $failed, manage_credentials_url: null ) );
	}

	#[TestWith( array( 'plugin' ), 'plugin' )]
	#[TestWith( array( 'theme' ), 'theme' )]
	public function test_release_inspection_and_listing_require_explicit_valid_scoped_get_nonce( string $type ): void {
		$branch_status                   = ReleaseManagementFixture::status( 'branch', $type );
		list( $branch_tracking, $b_ctl ) = self::tracking_pair( $branch_status );
		$branch_tracking->candidate_list = new RepositoryReleaseCandidateList( array() );
		$branch_package                  = new PackageProjection( 'branch', $type );
		self::assertStringContainsString( '>Check</button>', ReleaseManagementTestHelpers::render_release_section( $b_ctl, $branch_package ) );
		$_GET['ran_booster_release_list']                  = 'stable';
		$_GET['_ran_booster_release_list_nonce']['stable'] = 'nonce-for-' . $branch_tracking->nonce_action( 'list_candidates', $type, $branch_status->identifier(), 3, 'stable' );
		ReleaseManagementTestHelpers::render_release_section( $b_ctl, $branch_package );
		self::assertCount( 0, $branch_tracking->calls );

		// Managed release listing rejects absent, wrong, and cross-channel GET nonces.
		$_GET                             = array( 'ran_booster_release_list' => 'prerelease' );
		$managed_status                   = ReleaseManagementFixture::status( 'release_asset', $type );
		list( $managed_tracking, $m_ctl ) = self::tracking_pair( $managed_status );
		$managed_tracking->candidate_list = new RepositoryReleaseCandidateList( array() );
		$managed_package                  = new PackageProjection( 'release_asset', $type );
		foreach ( array( null, 'wrong-nonce', 'nonce-for-' . $managed_tracking->nonce_action( 'list_candidates', $type, $managed_status->identifier(), 3, 'stable' ) ) as $nonce ) {
			if ( null !== $nonce ) {
				$_GET['_ran_booster_release_list_nonce']['prerelease'] = $nonce;
			}
			ReleaseManagementTestHelpers::render_release_section( $m_ctl, $managed_package );
			self::assertCount( 0, $managed_tracking->calls );
		}
	}

	public function test_missing_managed_status_fails_closed_across_settings_and_management_surface(): void {
		list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->throw_on_status   = true;
		$package                     = new PackageProjection( 'release_asset' );
		$html                        = ReleaseManagementTestHelpers::render_release_section( $controls, $package );

		self::assertSame( 1, substr_count( $html, '<section class="ran-booster-release-management"' ) );
		self::assertMatchesRegularExpression( '/data-ran-booster-release-track-summary>\s*Unknown\s*<\\/span>/', $html );
		self::assert_contains_all( $html, array( '<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"', 'data-ran-booster-managed-release-browser-disabled="true"', 'Published release status is temporarily unavailable. Try again.' ) );
		self::assert_omits_all( $html, array( 'name="action" value="ran_booster_release_change_channel"', 'Version 1.0.0 is installed', 'data-ran-booster-managed-release-list-nonce' ) );

		$rows    = $controls->filter_management_rows( array( 'example/example.php' => array( 'name' => 'Example' ) ), 'plugin', array( $package ) );
		$actions = $controls->filter_management_actions( array( 'settings' => array( 'label' => 'Settings' ) ), 'plugin', $package );
		self::assertSame( 'Published release status is temporarily unavailable. Try again.', $rows['example/example.php']['status'] ?? null );
		self::assertSame( array( '', true, array() ), array( $actions['ran-booster-release:refresh']['url'], $actions['ran-booster-release:refresh']['disabled'], $tracking->calls ) );
	}

	public function test_replacement_adoption_during_inspection_cannot_receive_install_consent(): void {
		list( $tracking, $controls )          = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_inspection       = self::ready_preflight();
		$tracking->after_candidate_inspection = static function () use ( $tracking ): void {
			$tracking->adoption_scope = '-replacement';
		};
		$result                               = $controls->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate' ) + array(
				'release_id'  => '42',
				'release_tag' => 'v1.2.0',
			)
		);
		self::assertSame( array( false, 'source_changed', array() ), array( $result['successful'], $result['code'], $result['data'] ) );
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme' ), 'theme' )]
	public function test_chosen_install_binds_inspected_artifact_enforces_confirm_older_and_rechecks_manual_policy( string $type, string $identifier ): void {
		ReleaseManagementTestHelpers::load_release_version();
		list( $tracking, $controls )    = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', $type ) );
		$tracking->candidate_inspection = self::ready_preflight( '1.0.0' );
		$request                        = $this->inspect_request( $tracking, $type, $identifier, '42', 'v1.0.0' );
		$result                         = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertTrue( $result['successful'] );
		$chosen = $result['data']['chosen_install'];
		self::assertSame( str_repeat( 'a', 64 ), $chosen['artifact_sha256'] );
		self::assertArrayHasKey( '_wpnonce', $chosen );

		self::prime_install_filter( self::install_answer() );
		self::assertStringContainsString( 'chosen_installed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		self::assertSame(
			array(
				array(
					'ran_wp_release_updater_install_exact_release_v1',
					null,
					$type,
					$identifier,
					'42',
					'v1.0.0',
					'1.0.0',
					false,
					array(
						'artifact_identity' => 'asset42',
						'artifact_sha256'   => str_repeat( 'a', 64 ),
						'installed_version' => '1.0.0',
					),
				),
			),
			$GLOBALS['ran_booster_read_only_check']['calls']
		);

		$GLOBALS['ran_booster_read_only_check']['answer'] = self::install_answer( 'failed', 'confirmation_changed' );
		self::assertStringContainsString( 'confirmation_changed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		$GLOBALS['ran_booster_read_only_check']['answer'] = self::install_answer();
		self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen, array( 'artifact_sha256' => str_repeat( 'b', 64 ) ) ) ) );

		$tracking->set_status( ReleaseManagementFixture::status( 'release_asset', $type, installed_version: '1.0.1' ) );
		self::assertStringContainsString( 'confirmation_changed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		$older = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertSame( 'older', $older['data']['version_relationship'] );
		$post = array_merge( $request, $older['data']['chosen_install'] );
		self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', $post ) );
		$post['confirm_older'] = '1';
		self::assertStringContainsString( 'chosen_installed', $controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array( false, false, true ), array_column( $GLOBALS['ran_booster_read_only_check']['calls'], 7 ) );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		self::assertStringContainsString( 'chosen_installed', $controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertCount( 4, $GLOBALS['ran_booster_read_only_check']['calls'] );

		$tracking->set_status( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: 'automatic' ) );
		self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		self::assertEmpty( $controls->process_managed_browser_request( 'inspect_candidate', $request )['data']['chosen_install'] );
	}

	#[TestWith( array( 1 ), 'current tick' )]
	#[TestWith( array( 2 ), 'previous tick' )]
	public function test_release_management_nonces_accept_both_valid_ticks_and_reject_invalid_nonces( int $tick ): void {
		ReleaseManagementTestHelpers::load_release_version();
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$forged = array( '_wpnonce' => 'forged' );

		// 1. Chosen-install inspect & POST nonces.
		list( $c_track, $c_ctl )       = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$c_track->candidate_inspection = self::ready_preflight( '1.0.0' );
		$inspect_req                   = $this->inspect_request( $c_track, tag: 'v1.0.0' );
		self::assertSame( 'invalid_request', $c_ctl->process_managed_browser_request( 'inspect_candidate', $forged + $inspect_req )['code'] );
		$chosen = $c_ctl->process_managed_browser_request( 'inspect_candidate', $inspect_req )['data']['chosen_install'];
		self::prime_install_filter( self::install_answer() );
		self::assertStringContainsString( 'invalid_request', $c_ctl->process_admin_post_request( 'install_chosen', $forged + array_merge( $inspect_req, $chosen ) ) );
		self::assertSame( array(), $GLOBALS['ran_booster_read_only_check']['calls'] );
		self::assertStringContainsString( 'chosen_installed', $c_ctl->process_admin_post_request( 'install_chosen', array_merge( $inspect_req, $chosen ) ) );
		self::assertCount( 1, $GLOBALS['ran_booster_read_only_check']['calls'] );

		// 2. Switch-to-releases & signed-result nonces.
		list( $s_track, $s_ctl ) = self::tracking_pair();
		$s_track->enable_result  = ReleaseTrackingResult::failed( 'release_unavailable', 'Published release assets could not be validated.' );
		$enable_req              = $this->request( 'enable' ) + self::CONFIRM_ENABLE;
		foreach ( array( array( '_wpnonce', 'invalid_request' ), array( 'confirmed_release_nonce', 'release_selection_changed' ) ) as list( $field, $code ) ) {
			self::assertStringContainsString( 'ran_booster_release_result=' . $code, $s_ctl->process_admin_post_request( 'enable', array( $field => 'forged' ) + $enable_req ), $field );
		}
		self::assertSame( array(), $s_track->calls );
		$_GET = ReleaseManagementTestHelpers::parse_url_query_strings( $s_ctl->process_admin_post_request( 'enable', $enable_req ) );
		self::assertSame( array( 'enable' ), array_column( $s_track->calls, 0 ) );
		$branch_pkg = new PackageProjection();
		self::assertStringContainsString( '<code>release_unavailable</code>', ReleaseManagementTestHelpers::render_release_section( $s_ctl, $branch_pkg ) );
		$_GET['ran_booster_release_result_nonce'] = 'forged';
		self::assertStringNotContainsString( '<code>release_unavailable</code>', ReleaseManagementTestHelpers::render_release_section( $s_ctl, $branch_pkg ) );
		$_GET = array();

		// 3. Return-preflight, candidate-listing, and return-to-branch nonces.
		list( $r_track, $r_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$r_track->candidate_list = self::single_candidate();
		$preflight               = $this->return_preflight_request();
		self::assertSame( 'invalid_request', $r_ctl->process_return_preflight_request( $forged + $preflight )['code'] );
		self::assertTrue( $r_ctl->process_return_preflight_request( $preflight )['successful'] );
		$listing = $this->managed_request( 'list_candidates' );
		self::assertSame( 'invalid_request', $r_ctl->process_managed_browser_request( 'list_candidates', $forged + $listing )['code'] );
		self::assertTrue( $r_ctl->process_managed_browser_request( 'list_candidates', $listing )['successful'] );
		$return_req = $this->request( 'return_to_branch' ) + array( 'confirm_return' => '1' );
		foreach ( array( array( '_wpnonce', 'invalid_request' ), array( 'confirmed_return_nonce', 'branch_selection_changed' ) ) as list( $field, $code ) ) {
			self::assertStringContainsString( 'ran_booster_release_result=' . $code, $r_ctl->process_admin_post_request( 'return_to_branch', array( $field => 'forged' ) + $return_req ), $field );
		}
		$refused = $r_track->last_confirmed_return;
		self::assertNull( $refused );
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$r_ctl->process_admin_post_request( 'return_to_branch', $return_req );
		self::assertSame( 'main', $r_track->last_confirmed_return['branch'] ?? null );
	}

	#[TestWith( array( '1.2.0-alpha.1', '1.2.0-dev.1', 'newer' ), 'updater newer' )]
	#[TestWith( array( '1.2.0-dev.1', '1.2.0-alpha.1', 'older' ), 'updater older' )]
	#[TestWith( array( '1.2', '1.2.0', 'same' ), 'normalized same' )]
	#[TestWith( array( '1.2.0+unsupported', '2.0.0', 'invalid' ), 'invalid installed' )]
	#[TestWith( array( '1.2.0', '2.0.0+unsupported', 'invalid' ), 'invalid candidate' )]
	public function test_managed_listing_and_inspection_share_the_updater_release_order( string $installed, string $candidate, string $expected ): void {
		ReleaseManagementTestHelpers::load_release_version();
		$this->assert_managed_picker_relationship( $installed, $candidate, $expected );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_managed_listing_and_inspection_mark_relationships_invalid_when_updater_runtime_is_unavailable(): void {
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
		$this->assert_managed_picker_relationship( '1.2.0', '2.0.0', 'invalid' );
	}

	public function test_managed_candidate_toctou_drift_rejects_source_change_and_recomputes_fresh_installed_version(): void {
		ReleaseManagementTestHelpers::load_release_version();
		list( $l_track, $l_ctl )       = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$l_track->candidate_list       = self::single_candidate();
		$l_track->after_candidate_list = static fn () => $l_track->set_status( ReleaseManagementFixture::status( 'branch' ) );
		$list_result                   = $l_ctl->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates' ) );
		self::assertSame( array( false, 'source_changed', array(), 2 ), array( $list_result['successful'], $list_result['code'], $list_result['data'], $l_track->status_reads ) );

		list( $i_track, $i_ctl )             = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$i_track->candidate_inspection       = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example-plugin', '1.2.0', 'https://example.test/releases/v1.2.0', 'v1.2.0', '1.2.0', 'newer' );
		$i_track->after_candidate_inspection = static fn () => $i_track->set_status( ReleaseManagementFixture::status( 'release_asset', installed_version: '1.2.0' ) );
		$inspect_result                      = $i_ctl->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate' ) + array(
				'release_id'  => '42',
				'release_tag' => 'v1.2.0',
			)
		);
		self::assertSame( array( true, '1.2.0', 'same', 1 ), array( $inspect_result['successful'], $inspect_result['data']['installed_version'], $inspect_result['data']['version_relationship'], $i_track->status_reads ) );
	}

	public function test_managed_browser_wordpress_screen_url_respects_encoding_multisite_and_capabilities(): void {
		list( , $p_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		list( , $t_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'theme' ) );
		$p_pkg           = new PackageProjection( 'release_asset' );
		$t_pkg           = new PackageProjection( 'release_asset', 'theme' );
		$named           = fn ( string $type, string $name ): PackageDisplayProjection => $this->createConfiguredStub(
			PackageDisplayProjection::class,
			array(
				'type'              => $type,
				'identifier'        => 'theme' === $type ? 'example-theme' : 'example/example.php',
				'display_name'      => $name,
				'source'            => 'release_asset',
				'settings_url'      => 'https://example.test/wp-admin/admin.php',
				'source_revision'   => 3,
				'provider_code'     => 'gh',
				'subdirectory'      => '',
				'branch'            => 'main',
				'deployment_policy' => 'manual',
			)
		);
		$special         = 'Acme & Sons + More #1';

		foreach ( array(
			array( $p_ctl, $p_pkg, 'https://example.test/wp-admin/plugins.php?s=Example%20Plugin' ),
			array( $t_ctl, $t_pkg, 'https://example.test/wp-admin/themes.php?search=Example%20Theme' ),
			array( $p_ctl, $named( 'plugin', $special ), 'https://example.test/wp-admin/plugins.php?s=' . rawurlencode( $special ) ),
			array( $t_ctl, $named( 'theme', $special ), 'https://example.test/wp-admin/themes.php?search=' . rawurlencode( $special ) ),
			array( $p_ctl, $named( 'plugin', '   ' ), 'https://example.test/wp-admin/plugins.php' ),
			array( $t_ctl, $named( 'theme', '' ), 'https://example.test/wp-admin/themes.php' ),
		) as list( $controls, $package, $expected_url ) ) {
			self::assertStringContainsString( 'data-ran-booster-managed-release-wordpress-url="' . $expected_url . '"', ReleaseManagementTestHelpers::render_release_section( $controls, $package ) );
		}

		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		self::assertStringContainsString( 'data-ran-booster-managed-release-wordpress-url="https://example.test/wp-admin/network/plugins.php?s=Example%20Plugin"', ReleaseManagementTestHelpers::render_release_section( $p_ctl, $p_pkg ) );
		self::assertStringContainsString( 'data-ran-booster-managed-release-wordpress-url="https://example.test/wp-admin/network/themes.php?s=Example%20Theme"', ReleaseManagementTestHelpers::render_release_section( $t_ctl, $t_pkg ) );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'manage_network_plugins' );
		self::assertStringContainsString( 'data-ran-booster-managed-release-wordpress-url=""', ReleaseManagementTestHelpers::render_release_section( $p_ctl, $p_pkg ) );
	}

	/** @param list<string> $required_capabilities */
	#[TestWith( array( 'plugin', 'example/example.php', 'plugins.php?action=update-selected', 'bulk-plugins', array( 'activate_plugins', 'update_plugins' ) ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme', 'update.php?action=upgrade-theme', 'upgrade-theme_example-theme', array( 'update_themes' ) ), 'theme' )]
	public function test_native_update_requires_authority_revision_and_policy_and_suppresses_repository_blocks( string $type, string $identifier, string $route, string $nonce_action, array $required_capabilities ): void {
		ReleaseManagementTestHelpers::load_release_version();
		self::set_site_offer( $type, $identifier, '2.0', 'identity-bound-offer' );
		list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', $type, update_available: true ) );
		$package                     = new PackageProjection( 'release_asset', $type );

		$html = $this->render_source_actions( $controls, $type, $identifier );
		self::assert_contains_all( $html, array( 'href="https://example.test/wp-admin/' . $route, '_wpnonce=nonce-for-' . $nonce_action, '>Update to 2.0</a>', 'data-ran-booster-managed-release-review' ) );
		self::assertStringContainsString( ( 'plugin' === $type ? 'plugins' : 'theme' ) . '=' . $identifier, rawurldecode( $html ) );
		self::assertSame( array(), $tracking->calls );

		foreach ( $required_capabilities as $capability ) {
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( $capability );
			self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier ), $capability );
		}
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier, 4 ) );

		foreach ( array( static fn (): bool => true, static fn (): bool => throw new RuntimeException( 'Policy unavailable.' ) ) as $policy ) {
			$blocked = ReleaseManagementFixture::controls( $tracking, updates_forced_off: $policy );
			self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $blocked, $type, $identifier ) );
			self::assertStringNotContainsString( 'version 2.0 is available.', ReleaseManagementTestHelpers::render_release_section( $blocked, $package ) );
		}

		self::assertSame( '2.0', \RAN\WordPress\ManagedReleaseTargetRegistrar::cached_offer_version( $type, $identifier, '1.0.0' ) );
		foreach ( array( 'release_repository_conflict', 'repository_release_owner_exists', 'repository_source_unavailable' ) as $failure_code ) {
			$heading                 = 'repository_source_unavailable' === $failure_code ? 'Repository storage could not be read for this package.' : 'Another managed package already uses this repository.';
			list( $b_track, $b_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: $failure_code, update_available: true ) );
			$pane                    = ReleaseManagementTestHelpers::render_release_section( $b_ctl, $package );
			self::assertStringContainsString( $heading, $pane, $failure_code );
			self::assertStringNotContainsString( 'version 2.0 is available.', $pane, $failure_code );
			$action = $this->render_source_actions( $b_ctl, $type, $identifier, $package->source_revision() );
			self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $action, $failure_code );
			self::assert_contains_all( $action, array( 'aria-disabled="true"', 'Resolve the repository notice above before reviewing a release.' ), $failure_code );
			self::assertSame( array(), $b_track->calls, $failure_code );
		}

		self::clear_site_offers();
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier ) );
	}

	public function test_unsupported_provider_and_missing_nonce_fail_closed_on_branch_transition(): void {
		list( , $unsupported ) = self::tracking_pair( ReleaseManagementFixture::status( eligibility_code: ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER ) );
		$choices               = array(
			'release_asset' => array(
				'heading'     => 'Unavailable',
				'description' => 'Unavailable.',
				'url'         => '',
				'disabled'    => false,
			),
		);
		$url                   = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$branch                = $unsupported->filter_source_choices( $choices, 'edit', 'plugin', new PackageProjection(), $url );
		self::assertTrue( $branch['release_asset']['disabled'] );
		self::assertStringContainsString( 'not available', $branch['release_asset']['description'] );
		self::assertFalse( $unsupported->filter_source_choices( $choices, 'edit', 'plugin', new PackageProjection( 'release_asset' ), $url )['release_asset']['disabled'] );

		list( $throwing, $t_ctl ) = self::tracking_pair();
		$throwing->throw_on_nonce = true;
		self::assert_contains_all( ReleaseManagementTestHelpers::render_release_section( $t_ctl, new PackageProjection(), 'release_asset' ), array( 'data-ran-booster-use-releases-ready="false" aria-disabled="true"', 'Published releases cannot be selected because source transition controls are temporarily unavailable.', '<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"' ) );
	}

	public function test_overwritten_post_global_and_unknown_operations_fail_before_release_mutation(): void {
		list( $tracking, $controls ) = self::tracking_pair();
		$original_post               = $GLOBALS['_POST'] ?? array();
		try {
			foreach ( array( null, 'not-an-array', new stdClass() ) as $malformed ) {
				$GLOBALS['_POST'] = $malformed;
				self::assert_throws( RuntimeException::class, static fn () => $controls->handle_enable(), 'Expected native redirect.', 'native-redirect' );
				self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $GLOBALS['ran_booster_release_management_test_redirect'] );
			}
		} finally {
			$GLOBALS['_POST'] = $original_post;
		}

		self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $controls->process_admin_post_request( 'unknown', $this->request( 'enable' ) ) );
		self::assert_throws( UnhandledMatchError::class, static fn () => ( new ReleaseTrackingOperations( $tracking ) )->execute( 'unknown', 'plugin', 'example/example.php', 3, 'stable', 'nonce' ), 'Unknown operations must not execute a release mutation.' );
		self::assertSame( array(), $tracking->calls );
	}

	public function test_every_mutation_forwards_exact_authority_revision_channel_and_nonce(): void {
		list( $tracking, $controls ) = self::tracking_pair();
		foreach ( array( array( 'enable', self::CONFIRM_ENABLE ), array( 'change_channel', array( 'release_channel' => 'prerelease' ) ), array( 'refresh', array( 'return_to_settings' => '1' ) ), array( 'return_to_branch', array( 'confirm_return' => '1' ) ) ) as list( $operation, $extra ) ) {
			if ( 'return_to_branch' === $operation ) {
				$tracking->set_status( ReleaseManagementFixture::status( 'release_asset' ) );
			}
			$url = $controls->process_admin_post_request( $operation, $extra + $this->request( $operation ) );
			self::assertSame( 'enable' === $operation, str_contains( $url, 'ran_booster_release_result=release_enabled' ), $operation );
			self::assertStringContainsString( 'ran_booster_open_advanced=1', $url, $operation );
			self::assertStringNotContainsString( 'release_deployments', $url, $operation );
		}

		self::assertSame(
			array(
				array( 'enable', 'plugin', 'example/example.php', 3, 'stable', '', '', self::expected_switch_confirmation() ),
				array( 'change_channel', 'plugin', 'example/example.php', 3, 'prerelease' ),
				array( 'refresh', 'plugin', 'example/example.php', 3 ),
				array( 'return_to_branch', 'plugin', 'example/example.php', 3 ),
			),
			$tracking->calls
		);
	}

	public function test_multisite_return_url_and_hx_location_origin_relative_and_scroll_contracts(): void {
		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		$multisite_url = ReleaseManagementFixture::controls()->process_admin_post_request( 'enable', array( 'release_channel' => 'stable' ) + $this->request( 'enable' ) );
		self::assertStringStartsWith( 'https://example.test/wp-admin/network/admin.php?', $multisite_url );
		self::assertSame( 'example/example.php', ReleaseManagementTestHelpers::parse_url_query_strings( $multisite_url )['package'] ?? null );
		unset( $GLOBALS['ran_booster_release_management_test_multisite'] );

		list( $facade, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$channel_req               = array( 'release_channel' => 'prerelease' ) + $this->request( 'change_channel' );
		$_POST                     = $channel_req;
		$channel_loc               = $this->capture_hx_location( static fn () => $controls->handle_change_channel() );
		self::assertStringStartsWith( '/wp-admin/', (string) ( $channel_loc['path'] ?? '' ) );
		self::assertStringNotContainsString( 'https://example.test', (string) ( $channel_loc['path'] ?? '' ) );
		self::assertSame( 'outerHTML show:none', $channel_loc['swap'] ?? null );

		$_POST = $channel_req;
		self::assert_throws( RuntimeException::class, static fn () => $controls->handle_change_channel(), 'Expected the native redirect to stop execution.', 'native-redirect' );
		self::assertStringStartsWith( 'https://example.test/wp-admin/', (string) $GLOBALS['ran_booster_release_management_test_redirect'] );

		$_POST = self::CONFIRM_ENABLE + $this->request( 'enable' );
		self::assertSame( 'outerHTML show:window:top', $this->capture_hx_location( static fn () => ReleaseManagementFixture::controls()->handle_enable() )['swap'] ?? null );

		$_POST        = $this->request( 'refresh' );
		$list_success = $this->capture_hx_location( static fn () => $controls->handle_refresh() );
		self::assertSame( array( 'outerHTML show:none', '#wpbody-content', '#wpbody-content' ), array( $list_success['swap'] ?? null, $list_success['target'] ?? null, $list_success['select'] ?? null ) );
		self::assertStringContainsString( 'page=ran-booster-plugins', (string) ( $list_success['path'] ?? '' ) );
		self::assert_omits_all( (string) ( $list_success['path'] ?? '' ), array( 'package=', '#ran-booster-advanced-source-settings' ) );

		$facade->refresh_result = ReleaseTrackingResult::failed( 'refresh_failed', 'Failed.' );
		$_POST                  = $this->request( 'refresh' );
		$list_failure           = (string) ( $this->capture_hx_location( static fn () => $controls->handle_refresh() )['path'] ?? '' );
		self::assertStringContainsString( 'ran_booster_release_result=refresh_failed', $list_failure );
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $list_failure );

		$_POST        = $this->request( 'refresh' ) + array( 'return_to_settings' => '1' );
		$edit_refresh = $this->capture_hx_location( static fn () => $controls->handle_refresh() );
		self::assertSame( 'outerHTML show:none', $edit_refresh['swap'] ?? null );
		self::assert_contains_all( (string) ( $edit_refresh['path'] ?? '' ), array( 'package=example/example.php', '#ran-booster-advanced-source-settings' ) );
	}

	public function test_expired_admin_post_nonce_returns_htmx_session_expiry_after_capability_check(): void {
		list( , $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$request            = array( '_wpnonce' => 'expired-nonce' ) + $this->request( 'refresh' );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'refresh', $request ) )['ran_booster_release_result'] ?? null );

		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		$captured = HtmxResponseCapture::capture( static fn () => $controls->process_admin_post_request( 'refresh', $request ) );
		self::assertSame( array( true, 422, '#ran-booster-package-mutation-error' ), array( $captured->terminated, $captured->status, $captured->header( 'HX-Retarget' ) ) );
		self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );

		unset( $_SERVER['HTTP_HX_REQUEST'] );
		self::assertSame( 'invalid_request', ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'refresh', $request ) )['ran_booster_release_result'] ?? null );
	}

	public function test_invalid_nonce_revision_and_capability_fail_before_mutation(): void {
		list( $tracking, $controls ) = self::tracking_pair();
		$controls->process_admin_post_request( 'enable', array( '_wpnonce' => 'wrong' ) + $this->request( 'enable' ) );
		$controls->process_admin_post_request( 'enable', array( 'expected_source_revision' => '0' ) + $this->request( 'enable' ) );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		$controls->process_admin_post_request( 'enable', $this->request( 'enable' ) );
		self::assertSame( array(), $tracking->calls );
	}

	#[TestWith( array( 'refresh', 'release_asset', false, 'release_check_current' ), 'refresh current' )]
	#[TestWith( array( 'refresh', 'release_asset', true, 'release_check_update' ), 'refresh update' )]
	#[TestWith( array( 'change_channel', 'branch', false, 'release_channel_changed' ), 'change track' )]
	#[TestWith( array( 'return_to_branch', 'release_asset', false, 'branch_restored' ), 'return to branch' )]
	public function test_confirmed_release_operations_travel_as_flash_while_failures_stay_inline( string $operation, string $source, bool $update_available, string $expected_code ): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		list( $tracking, $controls )          = self::tracking_pair( ReleaseManagementFixture::status( $source, update_available: $update_available ) );
		$extra                                = match ( $operation ) {
			'change_channel'   => array( 'release_channel' => 'stable' ),
			'return_to_branch' => array( 'confirm_return' => '1' ),
			default            => array(),
		};

		self::assertStringNotContainsString( 'ran_booster_release_', $controls->process_admin_post_request( $operation, $extra + $this->request( $operation ) ) );
		self::assertSame( array( $expected_code ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] );
		self::assertStringContainsString( 'data-feedback-key="' . $expected_code . '"', ReleaseManagementTestHelpers::capture_output( static fn () => FeedbackFlash::render() ) );
		if ( 'refresh' === $operation && ! $update_available ) {
			self::assertSame( array( '', 2 ), array( $this->render_controls_notice( $controls ), $tracking->status_reads ) );
		}

		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		list( , $unchecked )                  = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) );
		self::assertStringContainsString( 'ran_booster_release_result=refresh_unchecked', $unchecked->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );
		self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $unchecked->process_admin_post_request( 'enable', array( '_wpnonce' => 'wrong' ) + $this->request( 'enable' ) ) );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
	}

	public function test_unchanged_release_track_flashes_info_feedback_without_signed_result_query_args(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		list( $tracking, $controls )          = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', channel: 'stable' ) );
		$tracking->change_channel_result      = ReleaseTrackingResult::succeeded( 'release_channel_current', 'Stable is already the active release track. No settings were changed.' );

		$redirect = $controls->process_admin_post_request( 'change_channel', array( 'release_channel' => 'stable' ) + $this->request( 'change_channel' ) );
		self::assertStringNotContainsString( 'ran_booster_release_', $redirect );
		self::assertStringContainsString( '#ran-booster-advanced-source-settings', $redirect );
		self::assertSame( array( 'release_channel_current' ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] );

		$flash_html = ReleaseManagementTestHelpers::capture_output( static fn () => FeedbackFlash::render() );
		self::assert_contains_all(
			$flash_html,
			array(
				'data-feedback-key="release_channel_current"',
				'data-intent="info"',
				'role="status"',
				'This package is already using the selected release track. No settings were changed.',
			)
		);
		self::assertStringNotContainsString( 'data-intent="success"', $flash_html );
	}

	public function test_signed_redirect_rejects_tampered_detail_and_reason_and_enforces_dto_and_query_bounds(): void {
		$signed_detail = $this->enable_failure_query( 'package_asset_missing', 'v0.4.0' );
		$reason_only   = $this->enable_failure_query( 'package_asset_missing' );
		$signed_reason = $this->enable_failure_query( 'release_incompatible' );
		$plain         = $this->enable_failure_query( '' );

		foreach ( array(
			'detail swapped'          => array( 'ran_booster_release_detail' => 'v9.9.9' ) + $signed_detail,
			'detail removed'          => array_diff_key( $signed_detail, array( 'ran_booster_release_detail' => true ) ),
			'detail added'            => $reason_only + array( 'ran_booster_release_detail' => 'v0.4.0' ),
			'detail added, no reason' => $plain + array( 'ran_booster_release_detail' => 'v0.4.0' ),
			'detail oversize'         => array( 'ran_booster_release_detail' => str_repeat( 'a', 121 ) ) + $signed_detail,
			'detail control char'     => array( 'ran_booster_release_detail' => "v0.4.0\n" ) + $signed_detail,
			'detail non ASCII'        => array( 'ran_booster_release_detail' => "v0.4.\u{202E}0" ) + $signed_detail,
			'detail array'            => array( 'ran_booster_release_detail' => array( 'v0.4.0' ) ) + $signed_detail,
			'reason swapped'          => array( 'ran_booster_release_reason' => 'no_releases' ) + $signed_reason,
			'reason removed'          => array_diff_key( $signed_reason, array( 'ran_booster_release_reason' => true ) ),
			'reason added'            => $plain + array( 'ran_booster_release_reason' => 'release_incompatible' ),
			'reason unknown'          => array( 'ran_booster_release_reason' => 'bogus_reason' ) + $signed_reason,
			'reason oversize'         => array( 'ran_booster_release_reason' => str_repeat( 'a', 300 ) ) + $signed_reason,
			'reason array'            => array( 'ran_booster_release_reason' => array( 'release_incompatible' ) ) + $signed_reason,
		) as $name => $query ) {
			$_GET = $query;
			self::assert_omits_all( ReleaseManagementTestHelpers::render_release_section( ReleaseManagementFixture::controls(), new PackageProjection() ), array( 'v9.9.9', 'has no .zip package asset', 'v0.4.', 'Booster could not confirm an eligible published release', 'single package ZIP asset', 'No published release was found' ), $name );
		}
		$_GET = array();

		foreach ( range( 0x20, 0x7E ) as $ordinal ) {
			$value    = 'a' . chr( $ordinal ) . 'b';
			$location = (string) preg_replace( '/[^a-z0-9-~+_.?#=!&;,\/:%@$\|*\'()\[\]\\\\x80-\\xff]/i', '', str_replace( ' ', '%20', 'https://example.test/wp-admin/admin.php?k=' . $value ) );
			if ( '' !== ReleaseTrackingPreflight::detail( $value ) ) {
				self::assertSame( $value, ReleaseManagementTestHelpers::parse_url_query_strings( $location )['k'] ?? null, 'Allowed char ' . chr( $ordinal ) . ' must survive redirect.' );
			}
		}
		foreach ( array( 'v1.0.0+build.1', 'a&b', 'a#b', 'a%b', 'a"b', '<b>v1</b>', 'a=b', 'a;b', "a'b", 'a$b' ) as $unsafe ) {
			self::assertSame( '', ReleaseTrackingPreflight::detail( $unsafe ), $unsafe );
		}
		foreach ( array( str_repeat( 'a', 121 ), "v1\n", "v1\u{200B}", 'vé' ) as $detail ) {
			self::assert_throws( InvalidArgumentException::class, static fn () => ReleaseTrackingResult::failed( 'release_unavailable', 'Failed.', 'package_asset_missing', $detail ), 'Unsafe detail accepted.' );
		}
		self::assertSame( 'v0.4.0', ReleaseTrackingResult::failed( 'release_unavailable', 'Failed.', 'package_asset_missing', 'v0.4.0' )->detail() );
		self::assert_throws( InvalidArgumentException::class, static fn () => ReleaseTrackingResult::failed( 'release_unavailable', 'Failed.', 'not_a_reason' ), 'Unknown reason accepted.' );

		$controls = ReleaseManagementFixture::controls();
		$method   = new ReflectionMethod( $controls, 'result_nonce_action' );
		$original = 'ran-booster-result-' . hash( 'sha256', (string) wp_json_encode( array( 'release_enabled', true, 'plugin', 'example/example.php', 'stable' ) ) );
		self::assertSame( $original, $method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable' ) );
		self::assertNotSame( $original, $method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable', '', 'v1' ) );
		self::assertNotSame( $method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable', 'package_asset_missing' ), $method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable', 'package_asset_missing', 'v1' ) );
	}

	public function test_switch_preflight_ajax_returns_versions_rate_limits_and_enforces_policy_and_authority(): void {
		$req = fn ( string $channel = 'stable', string $nonce_override = '' ): array => ( '' !== $nonce_override ? array( '_wpnonce' => $nonce_override ) : array() ) + $this->managed_request( 'preflight', $channel );

		foreach ( array( array( 'newer', '2.0.0' ), array( 'same', '1.0.0' ), array( 'older', '0.9.0' ) ) as list( $relationship, $version ) ) {
			list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
			$tracking->candidate_list    = $this->switch_candidates( $version );
			$res                         = $controls->process_switch_preflight_request( $req( 'prerelease' ) );
			self::assertSame( array( true, 'ready', '1.0.0', $version, 'rel-' . $version, 'v' . $version, $relationship, 'prerelease' ), array( $res['successful'], $res['code'], $res['data']['installed_version'], $res['data']['release_version'], $res['data']['release_identity'], $res['data']['release_tag'], $res['data']['version_relationship'], $res['data']['channel'] ), $relationship );
			self::assertNotEmpty( $res['data']['confirmed_release_nonce'] );
		}

		list( $u_track, $u_ctl ) = self::tracking_pair();
		self::assertSame( 'unable_to_check', $u_ctl->process_switch_preflight_request( $req() )['code'] );
		$u_track->anonymous_rate_limit_provider = 'github';
		$anon_limit                             = $u_ctl->process_switch_preflight_request( $req() );
		self::assertSame( array( 'lookup_rate_limited', 'Or choose a dedicated lookup credential in provider settings.' ), array( $anon_limit['code'], $anon_limit['data']['message_suffix'] ) );
		self::assertArrayNotHasKey( 'rate_limit', $anon_limit['data'] );

		$u_track->anonymous_rate_limit_provider = null;
		$u_track->lookup_rate_limited           = true;
		$u_track->lookup_rate_limit             = array(
			'provider' => 'GitHub',
			'retry_at' => time() + 3540,
		);
		$cred_limit                             = $u_ctl->process_switch_preflight_request( $req() );
		self::assertSame( array( 'rate_limited', $u_track->lookup_rate_limit ), array( $cred_limit['code'], $cred_limit['data']['rate_limit'] ) );
		self::assertArrayNotHasKey( 'message_suffix', $cred_limit['data'] );

		$controls = ReleaseManagementFixture::controls();
		self::assertSame( 'invalid_request', $controls->process_switch_preflight_request( $req( 'stable', 'wrong' ) )['code'] );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', $controls->process_switch_preflight_request( $req() )['code'] );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		self::assertSame( 'policy_disabled', self::tracking_pair( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ) )[1]->process_switch_preflight_request( $req() )['code'] );
		self::assertSame( 'policy_forced_off', ReleaseManagementFixture::controls( updates_forced_off: static fn (): bool => true )->process_switch_preflight_request( $req() )['code'] );
		list( $e_track, $e_ctl ) = self::tracking_pair();
		$e_track->candidate_list = new RepositoryReleaseCandidateList( array() );
		self::assertSame( 'release_unavailable', $e_ctl->process_switch_preflight_request( $req() )['code'] );
	}

	public function test_switch_chooser_skips_unverified_and_metadata_incompatible_zips_and_preserves_selected_identity(): void {
		list( $tracking, $controls ) = self::tracking_pair();
		$tracking->candidate_list    = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( 'rel-1.2', 'v1.2.0', '1.2.0', false, '2026-06-02T00:00:00Z', array( 'one.zip' ) ), $this->switch_candidates( '1.1.0' )->candidates[0] ) );
		$response                    = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
		self::assertSame( array( true, 'rel-1.1.0' ), array( $response['successful'], $response['data']['release_identity'] ) );
		self::assertStringContainsString( 'Release 1.2.0 was skipped.', $response['data']['fallback_message'] );
		self::assertStringNotContainsString( 'digest', $response['data']['fallback_message'] );

		$_GET = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) ) + self::PLUGIN_PAGE;
		self::assert_contains_all( ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch' ), 'release_asset' ), array( 'name="confirmed_release_version" value="1.1.0"', $response['data']['fallback_message'] ) );
		self::assertSame( array( 'list_candidates', 'list_candidates' ), array_column( $tracking->calls, 0 ) );
		$_GET = array();

		list( $z_track, $z_ctl ) = self::tracking_pair();
		$z_track->candidate_list = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( 'rel-2', 'v2.0', '2.0', false, '2026-06-02T00:00:00Z', array( 'one.zip', 'two.zip' ) ), $this->switch_candidates( '1.0.0' )->candidates[0] ) );
		$request                 = array( 'release_channel' => 'stable' ) + $this->request( 'enable' );
		$preflight               = $z_ctl->process_switch_preflight_request( array( '_wpnonce' => 'nonce-for-release-tracking-preflight-plugin-example/example.php-3-stable' ) + $request );
		$data                    = $preflight['data'];
		self::assertSame( array( true, 'rel-1.0.0' ), array( $preflight['successful'], $data['release_identity'] ) );
		self::assertArrayNotHasKey( 'matching_release', $data );

		$z_track->candidate_list = $this->switch_candidates( '2.0.0', '1.0.0' );
		$enable_req              = array(
			'confirmed_release_identity'  => $data['release_identity'],
			'confirmed_release_tag'       => $data['release_tag'],
			'confirmed_release_version'   => $data['release_version'],
			'artifact_identity'           => $data['artifact_identity'],
			'artifact_sha256'             => $data['artifact_sha256'],
			'confirmed_release_nonce'     => $data['confirmed_release_nonce'],
			'confirmed_installed_version' => $data['confirmed_installed_version'],
			'confirm_switch'              => '1',
			'switch_release_choice'       => 'installed',
		) + $request;
		$z_ctl->process_admin_post_request( 'enable', $enable_req );
		self::assertSame( array( array( 'list_candidates', 'enable' ), 'rel-1.0.0' ), array( array_column( $z_track->calls, 0 ), $z_track->calls[1][7]['identity'] ) );
	}

	#[TestWith( array( 'policy-error', 'Published releases could not be checked.' ), 'policy read failed' )]
	#[TestWith( array( 'forced-off', 'Updates are turned off by this site' ), 'policy forced off' )]
	#[TestWith( array( 'disabled', 'Updates are disabled for this package.' ), 'policy disabled' )]
	#[TestWith( array( 'status-error', 'Published releases could not be checked.' ), 'status read failed' )]
	#[TestWith( array( 'forbidden', 'You are not authorized' ), 'permission revoked' )]
	#[TestWith( array( 'unresolved-attempt', '>Another deployment</a> is still running or needs attention. No package was installed.' ), 'unresolved attempt' )]
	#[TestWith( array( 'attempt-error', 'Published releases could not be checked.' ), 'attempt read error' )]
	public function test_native_switch_explains_blockers_before_listing( string $blocker, string $expected ): void {
		ReleaseManagementTestHelpers::load_release_version();
		list( $tracking, $controls )           = self::tracking_pair( ReleaseManagementFixture::status( deployment_policy: 'disabled' === $blocker ? 'disabled' : 'manual' ), static fn (): bool => 'policy-error' === $blocker ? throw new RuntimeException( 'Policy read failed.' ) : 'forced-off' === $blocker );
		$tracking->unresolved_attempt          = 'unresolved-attempt' === $blocker;
		$tracking->throw_on_unresolved_attempt = 'attempt-error' === $blocker;
		$_GET                                  = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
		$tracking->throw_on_status             = 'status-error' === $blocker;
		if ( 'forbidden' === $blocker ) {
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		}
		$html = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
		self::assertStringContainsString( $expected, $html );
		self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', $html );
		self::assertSame( array(), $tracking->calls );

		if ( in_array( $blocker, array( 'unresolved-attempt', 'attempt-error' ), true ) ) {
			$ajax = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
			self::assertSame( array( false, 'unresolved-attempt' === $blocker ? 'operation_in_progress' : 'unable_to_check', array() ), array( $ajax['successful'], $ajax['code'], $tracking->calls ) );
		}
	}

	public function test_native_preview_requires_original_adoption_and_installed_version_and_uses_updater_order(): void {
		ReleaseManagementTestHelpers::load_release_version();
		foreach ( array( 'adoption', 'installed_version' ) as $change ) {
			list( $tracking, $controls ) = self::tracking_pair();
			$_GET                        = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) ) + self::PLUGIN_PAGE;
			if ( 'adoption' === $change ) {
				$tracking->adoption_scope = '-new-adoption';
			} else {
				$tracking->set_status( ReleaseManagementFixture::status( installed_version: '1.0.1' ) );
			}
			self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', ReleaseManagementTestHelpers::render_release_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection( 'branch' ), 'release_asset' ), $change );
			self::assertSame( array(), $tracking->calls, $change );
		}

		foreach ( array( array( '1.2.0-alpha.1', '1.2.0-dev.1', 'newer' ), array( '1.2.0-dev.1', '1.2.0-alpha.1', 'older' ), array( '1.2', '1.2.0', 'same' ), array( '1.2.0+unsupported', '2.0.0', 'invalid' ), array( '1.2.0', '2.0.0+unsupported', 'invalid' ) ) as list( $installed, $candidate, $expected ) ) {
			list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( installed_version: $installed ) );
			$tracking->candidate_list    = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( '42', 'v' . $candidate, $candidate, false, '2026-06-01T00:00:00Z', array( 'plugin.zip' ), 'asset-42', hash( 'sha256', $candidate ) ) ) );
			$response                    = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
			$_GET                        = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) ) + self::PLUGIN_PAGE;
			$html                        = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
			if ( 'invalid' === $expected ) {
				self::assertSame( array( false, 'version_comparison_unavailable' ), array( $response['successful'], $response['code'] ) );
				self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', $html );
			} else {
				self::assertSame( $expected, $response['data']['version_relationship'] );
				self::assertStringContainsString( 'data-ran-booster-switch-confirmation', $html );
			}
			self::assertSame( array( 'list_candidates', 'list_candidates' ), array_column( $tracking->calls, 0 ) );
		}
	}

	public function test_native_switch_submits_one_exact_signed_choice_and_refuses_10_field_tampering(): void {
		foreach ( array( array( 'installed', '1.0.0', 'Install the 1.0.0 release' ), array( 'latest', '2.0.0', 'Upgrade to 2.0.0 (latest)' ), array( 'older', '0.9.0', 'Install 0.9.0 (latest)' ) ) as list( $choice, $version, $button ) ) {
			list( $tracking, $controls ) = self::tracking_pair();
			$tracking->candidate_list    = 'older' === $choice ? $this->switch_candidates( $version ) : $this->switch_candidates( '1.0.0', '2.0.0' );
			$_GET                        = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) ) + self::PLUGIN_PAGE;
			$xpath                       = self::dom_xpath( ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch' ), 'release_asset' ) );
			$expected_forms              = 'older' === $choice ? 1 : 2;
			self::assert_xpath_count( $expected_forms, $xpath, '//div[@data-ran-booster-switch-confirmation]//form' );
			self::assert_xpath_count( 'older' === $choice ? 1 : 0, $xpath, '//div[@data-ran-booster-switch-confirmation]//input[@type="checkbox" and @name="confirm_older_release" and @required]' );
			self::assert_xpath_count( $expected_forms, $xpath, '//div[@data-ran-booster-switch-confirmation]//input[@type="checkbox" and @required and @data-ran-booster-switch-consent]' );

			$form    = self::xpath_element( $xpath, '//div[@data-ran-booster-switch-confirmation]//form[.//button[normalize-space(.)="' . $button . '"]]' );
			$request = ReleaseManagementTestHelpers::hidden_inputs_of( $xpath, $form );

			foreach ( array( 'artifact_identity', 'artifact_sha256', 'confirmed_release_identity', 'confirmed_release_tag', 'confirmed_release_version', 'confirmed_release_nonce', 'confirmed_installed_version', 'confirmed_release_older', 'release_channel', 'expected_source_revision' ) as $key ) {
				$controls->process_admin_post_request( 'enable', array( $key => 'changed' ) + $request );
			}
			$GLOBALS['ran_booster_release_management_test_nonce_age'] = 2;
			if ( 'older' === $choice ) {
				$controls->process_admin_post_request( 'enable', $request );
				$checkbox                                     = self::xpath_element( $xpath, '//div[@data-ran-booster-switch-confirmation]//input[@type="checkbox" and @name="confirm_older_release" and @required]' );
				$request[ $checkbox->getAttribute( 'name' ) ] = $checkbox->getAttribute( 'value' );
			}
			self::assertSame( array( 'list_candidates' ), array_column( $tracking->calls, 0 ) );
			$controls->process_admin_post_request( 'enable', $request );
			unset( $GLOBALS['ran_booster_release_management_test_nonce_age'] );

			self::assertSame( array( 'list_candidates', 'enable' ), array_column( $tracking->calls, 0 ) );
			self::assertSame( self::expected_switch_confirmation( $version ), $tracking->calls[1][7] );
			self::assertSame( 'older' === $choice ? 'rel-' . $version : '', $tracking->calls[1][5] );
		}
	}

	public function test_post_switch_settled_states_require_confirmed_readback_and_reject_uncertain_or_superseded_results(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier                  = 'theme' === $type ? 'example-theme' : 'example/example.php';
			list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'branch', $type ) );
			$tracking->enable_result     = ReleaseTrackingResult::failed( 'switch_refused', 'Install refused.' );
			$url                         = $controls->process_admin_post_request( 'enable', $this->post_request( 'enable', $type, $identifier, self::CONFIRM_ENABLE ) + $this->confirmed_release_fields( $type, $identifier, 'stable' ) );
			self::assertStringContainsString( 'ran_booster_release_result=switch_refused', $url );
			$_GET = ReleaseManagementTestHelpers::parse_url_query_strings( $url ) + array(
				'page'    => 'theme' === $type ? 'ran-booster-themes' : 'ran-booster-plugins',
				'package' => $identifier,
			);
			self::assertStringContainsString( 'This ' . $type . ' is still on Branch, version 1.0.0.', $this->render_controls_notice( $controls ) );
		}

		$confirm_enable          = self::CONFIRM_ENABLE + $this->request( 'enable' );
		list( $u_track, $u_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$u_track->enable_result  = ReleaseTrackingResult::failed( 'management_state_uncertain', 'Uncertain.' );
		$uncertain_url           = $u_ctl->process_admin_post_request( 'enable', $confirm_enable );
		self::assertStringContainsString( 'ran_booster_release_result=switch_uncertain', $uncertain_url );

		$_GET                    = ReleaseManagementTestHelpers::parse_url_query_strings( $uncertain_url ) + self::PLUGIN_PAGE;
		list( $r_track, $r_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin', revision: 4 ) );
		$settled_uncertain       = $this->render_controls_notice( $r_ctl );
		self::assertStringContainsString( 'Booster hasn&#039;t confirmed the switch yet.', $settled_uncertain );
		self::assertStringNotContainsString( 'Switched to releases.', $settled_uncertain );

		$success_query = ReleaseManagementTestHelpers::parse_url_query_strings( ReleaseManagementFixture::controls()->process_admin_post_request( 'enable', $confirm_enable ) );
		self::assertSame( array( array(), 'release_enabled', '3' ), array( $GLOBALS['ran_booster_feedback_test']['meta'], $success_query['ran_booster_release_result'], $success_query['ran_booster_release_detail'] ) );
		$_GET = $success_query + self::PLUGIN_PAGE;
		self::assert_contains_all( $this->render_controls_notice( $r_ctl ), array( 'data-feedback-key="release_enabled"', 'Switched to releases. Version 1.0.0 is installed.' ) );
		self::assertStringNotContainsString( 'Switched to releases.', ReleaseManagementTestHelpers::render_release_section( $r_ctl, new PackageProjection( 'release_asset' ) ) );

		$branch_notice = $this->render_controls_notice( self::tracking_pair( ReleaseManagementFixture::status( 'branch', 'plugin', revision: 3 ) )[1] );
		self::assertStringContainsString( 'Booster hasn&#039;t confirmed the switch yet.', $branch_notice );
		self::assertStringNotContainsString( 'data-feedback-key="release_enabled"', $branch_notice );
		$r_track->throw_on_status = true;
		self::assertStringContainsString( 'Booster hasn&#039;t confirmed the switch yet.', $this->render_controls_notice( $r_ctl ) );
		list( , $superseded ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin', revision: 6 ) );
		self::assertStringContainsString( 'This switch result no longer matches the current package settings.', $this->render_controls_notice( $superseded ) );
		$_GET['ran_booster_release_detail'] = '5';
		self::assertStringNotContainsString( 'Switched to releases.', $this->render_controls_notice( $superseded ) );
	}

	public function test_refresh_operations_require_new_stored_succeeded_check_and_listing_leaves_stored_check_alone(): void {
		$unchecked = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) );
		$outcome   = ( new ReleaseTrackingOperations( $unchecked ) )->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( array( 'refresh_unchecked', false ), array( $outcome['code'], $outcome['successful'] ) );

		$checked    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$operations = new ReleaseTrackingOperations( $checked, last_check: array( $checked, 'last_check' ) );
		$ok         = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( array( 'release_current', true ), array( $ok['code'], $ok['successful'] ) );

		$assert_unrecorded = function () use ( $operations ): void {
			$lines = $this->capture_log_lines(
				function () use ( $operations ): void {
					self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );
				}
			);
			self::assertSame( array( '[ran-booster] release check not stored {"event":"release_check_unrecorded"}' ), $lines );
		};

		$checked->refresh_stores = false;
		$assert_unrecorded();
		$checked->last_check_answers = array(
			false,
			array(
				'id'         => 1,
				'status'     => 'succeeded',
				'reason'     => 'no_newer_candidate',
				'checked_at' => 1795000000,
			),
		);
		$assert_unrecorded();
		$checked->last_check_answers = array();
		$checked->store_check( 'succeeded', 'no_newer_candidate' );
		self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );

		$checked->refresh_stores = array(
			'status' => 'failed',
			'reason' => 'rate_limited',
		);
		$failed                  = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( array( 'refresh_rate_limited', false ), array( $failed['code'], $failed['successful'] ) );

		$checked->refresh_stores = array(
			'status' => 'incomplete',
			'reason' => '',
		);
		$unfinished              = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_unchecked', $unfinished['code'] );
		$checked->refresh_stores           = null;
		$checked->stored_checks_unreadable = true;
		$unreadable                        = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_unchecked', $unreadable['code'] );

		list( $listing, $list_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$listing->store_check( 'failed', 'rate_limited' );
		$listing->candidate_list = self::single_candidate();
		self::assertTrue( $list_ctl->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates' ) )['successful'] );
		$_GET = array(
			'ran_booster_release_list'        => 'stable',
			'_ran_booster_release_list_nonce' => array( 'stable' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $listing->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 3, 'stable' ) ) ),
		);
		ReleaseManagementTestHelpers::render_release_section( $list_ctl, new PackageProjection( 'release_asset' ) );
		$_GET = array();
		self::assertSame( array( array( 'list_candidates' ), 1, 'failed', 'rate_limited' ), array( array_values( array_unique( array_column( $listing->calls, 0 ) ) ), count( $listing->stored_checks ), $listing->stored_checks[0]['status'], $listing->stored_checks[0]['reason'] ) );
	}

	public function test_return_preflight_and_branch_lookup_ajax_validate_inputs_authority_and_policies(): void {
		list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$valid                       = $controls->process_return_preflight_request( $this->return_preflight_request( 'release/2.x' ) );
		self::assertTrue( $valid['successful'] );
		self::assertSame( array( 'release/2.x', 'abcdef1', '1.2.0', '1.0.0', 'newer' ), array( $valid['data']['branch'], $valid['data']['short_commit'], $valid['data']['branch_version'], $valid['data']['installed_version'], $valid['data']['relationship'] ) );
		self::assertNotSame( '', $valid['data']['confirmed_return_nonce'] );
		self::assertNotSame( '', $valid['data']['return_nonce'] );

		self::assertSame( 'invalid_branch', $controls->process_return_preflight_request( $this->return_preflight_request( 'bad..branch' ) )['code'] );
		list( , $disabled ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) );
		self::assertSame( 'policy_disabled', $disabled->process_return_preflight_request( $this->return_preflight_request() )['code'] );

		$lookup_req = $this->return_preflight_request( 'develop' );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', $controls->process_return_branch_lookup_request( $lookup_req )['code'] );
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );

		foreach ( array( 'wrong package', 'wrong purpose' ) as $label ) {
			$bad_nonce = 'wrong package' === $label ? \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'return_preflight', 'plugin', 'other/other.php', 3 ) ) : $this->nonce( 'return_to_branch' );
			$res       = $controls->process_return_branch_lookup_request( array( '_wpnonce' => $bad_nonce ) + $lookup_req );
			self::assertSame( array( false, 'invalid_request' ), array( $res['successful'], $res['code'] ), $label );
		}
		self::assertSame( 'policy_disabled', $disabled->process_return_branch_lookup_request( $lookup_req )['code'] );
		self::assertSame( 'policy_forced_off', self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ), static fn (): bool => true )[1]->process_return_branch_lookup_request( $lookup_req )['code'] );
	}

	public function test_return_to_branch_post_rejects_signed_field_tampering_and_enforces_older_branch_consent(): void {
		list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$base_req                    = array( 'confirm_return' => '1' ) + $this->request( 'return_to_branch' );

		foreach ( array( 'confirmed_branch', 'confirmed_commit', 'confirmed_branch_version', 'confirmed_installed_version', 'confirmed_branch_older', 'confirmed_return_nonce', 'expected_source_revision' ) as $field ) {
			$url = $controls->process_admin_post_request( 'return_to_branch', array( $field => 'tampered' ) + $base_req );
			self::assertStringContainsString( 'ran_booster_release_result=', $url, $field );
			self::assertStringNotContainsString( 'branch_restored', $url, $field );
		}
		self::assertSame( array(), $tracking->calls );

		$older_missing = $this->post_request( 'return_to_branch', extra: array( 'confirm_return' => '1' ) ) + $this->confirmed_return_fields( 'plugin', 'example/example.php', 'legacy', branch_version: '0.8.0', older: true );
		self::assertStringContainsString( 'ran_booster_release_result=downgrade_blocked', $controls->process_admin_post_request( 'return_to_branch', $older_missing ) );
		self::assertStringContainsString( 'ran_booster_release_result=downgrade_blocked', $controls->process_admin_post_request( 'return_to_branch', array( 'confirm_older_branch' => '1' ) + $base_req ) );
		self::assertSame( array(), $tracking->calls );

		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		self::assertStringNotContainsString( 'ran_booster_release_', $controls->process_admin_post_request( 'return_to_branch', array( 'confirm_older_branch' => '1' ) + $older_missing ) );
		self::assertSame( array( 'legacy', true ), array( $tracking->last_confirmed_return['branch'] ?? null, $tracking->last_confirmed_return['allow_older'] ?? null ) );
	}

	public function test_return_to_branch_fails_closed_when_updater_lock_is_occupied(): void {
		$original_wpdb = $GLOBALS['wpdb'] ?? null;
		try {
			foreach ( array( (string) time(), (string) ( time() - 7200 ) ) as $token ) {
				$wpdb                 = new InMemoryWpdb();
				$wpdb->handle_get_var = static fn (): string => $token;
				$wpdb->handle_get_row = static function ( string $query, string $output ) use ( $token ): array|object {
					unset( $query );

					return 'ARRAY_A' === $output ? array( 'option_value' => $token ) : (object) array( 'option_value' => $token );
				};
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns an InMemoryWpdb double to prove occupied-lock refusal.
				$GLOBALS['wpdb']             = $wpdb;
				list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
				$post_url                    = $controls->process_admin_post_request( 'return_to_branch', $this->post_request( 'return_to_branch' ) );
				$ajax                        = $controls->process_return_preflight_request( $this->return_preflight_request() );
				self::assertSame( array( 'lock_unavailable', false, 'lock_unavailable', array() ), array( ReleaseManagementTestHelpers::parse_url_query_strings( $post_url )['ran_booster_release_result'] ?? null, $ajax['successful'], $ajax['code'], $tracking->calls ) );
			}
		} finally {
			if ( null === $original_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the saved wpdb global after the isolated test.
				$GLOBALS['wpdb'] = $original_wpdb;
			}
		}
	}

	public function test_a_throwing_activity_listener_never_turns_a_completed_post_save_refresh_into_a_failure(): void {
		foreach ( array( false, true ) as $screen_holds ) {
			$connection               = new ActivityConnection();
			$connection->read_results = array(
				array(
					(object) array(
						'correlation'      => str_repeat( 'a', 32 ),
						'operation'        => 'release.check',
						'provider'         => 'gh',
						'subject_type'     => 'plugin',
						'subject_identity' => 'example/example.php',
						'status'           => 'succeeded',
						'stage'            => '',
						'reason'           => 'no_newer_candidate',
						'actor'            => '1',
						'started_at'       => '2026-12-03 10:00:00',
						'completed_at'     => ActivityConnection::WRITTEN,
						'facts'            => '[]',
						'provenance'       => 'core',
					),
				),
			);
			$activity                 = new ActivityStore( $connection, 'test_activity' );
			list( $tracking, $ctl )   = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', revision: 4 ) );
			$tracking->after_refresh  = static fn () => ActivityStore::announce_after( static fn () => self::assertTrue( $activity->complete( 1, 'succeeded', 'no_newer_candidate' ) ) );
			$events                   = new ArrayObject();
			$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $events ): void {
				$events->append( 'listener ' . $record['reason'] );
				throw new DomainException( 'Listener failure.' );
			};
			$check = static function () use ( $ctl, $events ): void {
				$outcome = $ctl->post_save_release_check( 'plugin', 'example/example.php', 4 );
				$events->append( 'outcome ' . ( is_array( $outcome ) ? $outcome['code'] : 'none' ) );
			};
			self::assert_throws( DomainException::class, static fn () => $screen_holds ? ActivityStore::announce_after( $check ) : $check(), 'The listener exception must reach the caller.' );
			$events->append( 'caller' );
			unset( $GLOBALS['ran_booster_activity_listeners'] );

			self::assertSame( $screen_holds ? array( 'outcome release_current', 'listener no_newer_candidate', 'caller' ) : array( 'listener no_newer_candidate', 'caller' ), $events->getArrayCopy() );
			self::assertCount( 1, $tracking->calls );
		}
	}

	public function test_post_save_release_check_refreshes_with_saved_revision_and_skips_blocked_targets(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier                  = 'theme' === $type ? 'example-theme' : 'example/example.php';
			list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', type: $type, revision: 4 ) );
			$outcome                     = $controls->post_save_release_check( $type, $identifier, 4 );
			self::assertSame( array( true, 'release_current', array( array( 'refresh', $type, $identifier, 4 ) ) ), array( $outcome['successful'] ?? null, $outcome['code'] ?? null, $tracking->calls ) );
			$stale = $controls->post_save_release_check( $type, $identifier, 3 );
			self::assertSame( array( false, 'refresh_failed', 1 ), array( $stale['successful'] ?? null, $stale['code'] ?? null, count( $tracking->calls ) ) );
		}

		foreach ( array( array( ReleaseManagementFixture::status( 'release_asset', revision: 4 ), true, 'refresh_failed' ), array( ReleaseManagementFixture::status( 'release_asset', failure_code: 'repository_source_unavailable', revision: 4 ), false, 'repository_source_unavailable' ), array( ReleaseManagementFixture::status( 'release_asset', eligibility_code: ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, revision: 4 ), false, 'subdirectory_not_supported' ) ) as list( $status, $throw_on_status, $expected_code ) ) {
			list( $tracking, $controls ) = self::tracking_pair( $status );
			$tracking->throw_on_status   = $throw_on_status;
			$outcome                     = $controls->post_save_release_check( 'plugin', 'example/example.php', 4 );
			self::assertSame( array( false, $expected_code, array() ), array( $outcome['successful'] ?? null, $outcome['code'] ?? null, $tracking->calls ), $expected_code );
		}
	}

	public function test_managed_channel_change_ask_first_enforces_confirmation_and_forged_nonce_refusal(): void {
		$package   = new PackageProjection( 'release_asset', 'plugin' );
		$base_post = $this->post_request( 'change_channel', extra: array( 'release_channel_switch' => '1' ) );

		list( $direct_track, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'manual', installed_version: '1.2.0' ) );
		$controls->process_admin_post_request( 'change_channel', $base_post );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'stable' ) ), $direct_track->calls );

		foreach ( array( array( 'stable', '1.2.0', $base_post + array( 'release_channel' => 'prerelease' ), 'prerelease', 1 ), array( 'prerelease', '1.3.0-beta.1', $base_post, 'stable', 3 ) ) as list( $channel, $installed, $post, $target_channel, $desc_count ) ) {
			list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: $channel, deployment_policy: 'automatic', installed_version: $installed ) );
			$query                       = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'change_channel', $post ) );
			self::assertSame( array(), $tracking->calls, $target_channel );
			$_GET    = array(
				'ran_booster_confirm'        => $query['ran_booster_confirm'] ?? '',
				'confirm_channel'            => $query['confirm_channel'] ?? '',
				'_ran_booster_confirm_nonce' => $query['_ran_booster_confirm_nonce'] ?? '',
			);
			$confirm = $controls->package_confirm_action( 'plugin', $package, $package->settings_url() );
			self::assertIsArray( $confirm, $target_channel );
			self::assertCount( $desc_count, $confirm['descriptions'], $target_channel );
			$controls->process_admin_post_request( 'change_channel', $confirm['hidden_fields'] );
			self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, $target_channel ) ), $tracking->calls, $target_channel );
		}

		$_GET['_ran_booster_confirm_nonce'] = 'forged';
		self::assertNull( $controls->package_confirm_action( 'plugin', $package, $package->settings_url() ) );
		$_GET = array();
	}

	public function test_releases_check_now_prg_signs_identity_check_query_args_for_settings_only(): void {
		list( $tracking, $controls ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset' ) );
		$checked                     = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) + array( 'return_to_settings' => '1' ) ) );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $checked['ran_booster_release_identity_check'] ?? '' );
		self::assertNotEmpty( $checked['_ran_booster_release_identity_nonce'] ?? '' );
		self::assertArrayNotHasKey( 'ran_booster_release_identity_mode', $checked );
		self::assertStringNotContainsString( 'ran_booster_release_identity_', $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );

		foreach ( array( 'refresh_check_failed', 'refresh_rejected', 'refresh_rate_limited', 'refresh_failed' ) as $failure_code ) {
			$tracking->refresh_result = ReleaseTrackingResult::failed( $failure_code, 'Failed.' );
			self::assertStringNotContainsString( 'ran_booster_release_identity_', $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) + array( 'return_to_settings' => '1' ) ), $failure_code );
		}
	}

	public function test_releases_changed_repository_disables_review_update_and_switch_while_keeping_check_now_enabled(): void {
		ReleaseManagementTestHelpers::load_release_version();
		self::set_site_offer( 'plugin', 'example/example.php', '2.0.0', 'identity-bound-offer' );
		$status             = ReleaseManagementFixture::status( 'release_asset', update_available: true );
		list( , $controls ) = self::tracking_pair( $status );
		$package            = new PackageProjection( 'release_asset' );

		$controls->set_request_repository_confirm(
			'plugin',
			'example/example.php',
			3,
			array(
				'outcome'       => 'different',
				'repository'    => 'owner/example',
				'repository_id' => 'repo-99',
			),
			'repo-42',
			'manual'
		);
		$live_html = ReleaseManagementTestHelpers::render_release_section( $controls, $package ) . $this->render_source_actions( $controls );
		self::assert_contains_all( $live_html, array( 'id="ran-booster-repository-confirm-result"', 'ID <code>repo-99</code>', 'ID <code>repo-42</code>', 'data-ran-booster-readopt-shortcut>Stop managing and connect again</a>', 'data-ran-booster-disclosure-disabled="true"', 'aria-describedby="ran-booster-repository-confirm-result"' ) );
		$xpath = self::dom_xpath( $live_html );
		self::assert_xpath_count( 1, $xpath, '//button[@disabled and @data-ran-booster-repository-changed="1" and @aria-disabled="true" and @data-ran-booster-managed-release-review]' );
		self::assert_xpath_count( 1, $xpath, '//button[@disabled and @data-ran-booster-managed-release-native-update and normalize-space(.)="Update to 2.0.0"]' );
		self::assert_xpath_count( 1, $xpath, '//button[@type="submit" and @id="ran-booster-release-readiness-check" and @aria-disabled="false" and normalize-space(.)="Check now"]' );

		foreach ( array( 'current', 'renamed', 'unavailable' ) as $outcome ) {
			list( , $allowed ) = self::tracking_pair( $status );
			$confirm_result    = array( 'outcome' => $outcome ) + ( 'renamed' === $outcome ? array( 'repository' => 'owner/renamed' ) : array() );
			$allowed->set_request_repository_confirm( 'plugin', 'example/example.php', 3, $confirm_result, 'repo-42', 'manual' );
			$allowed_html = ReleaseManagementTestHelpers::render_release_section( $allowed, $package ) . $this->render_source_actions( $allowed );
			self::assertStringContainsString( 'id="ran-booster-repository-confirm-result"', $allowed_html, $outcome );
			self::assert_omits_all( $allowed_html, array( 'data-ran-booster-readopt-shortcut', 'data-ran-booster-disclosure-disabled="true"', 'data-ran-booster-repository-changed="1"', 'aria-describedby="ran-booster-repository-confirm-result"' ), $outcome );
		}
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme' ), 'theme' )]
	public function test_inspect_reports_every_bounded_chosen_refusal_reason_and_manual_install_payload( string $type, string $identifier ): void {
		ReleaseManagementTestHelpers::load_release_version();
		$inspect        = function ( ReleaseTrackingStatus $status, string $release_id = '42', string $version = '1.2.0', bool $forced_off = false ) use ( $type, $identifier ): array {
			list( $tracking, $controls )    = self::tracking_pair( $status, static fn (): bool => $forced_off );
			$tracking->candidate_inspection = self::ready_preflight( $version, $release_id );

			return $controls->process_managed_browser_request( 'inspect_candidate', $this->inspect_request( $tracking, $type, $identifier, $release_id, 'v' . $version ) );
		};
		$offered_status = static fn ( string $policy, string $latest = '1.2.0', string $offer_release_id = '42' ): ReleaseTrackingStatus => new ReleaseTrackingStatus( $type, $identifier, 'release_asset', 3, '101', $policy, new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ), installed_version: '1.0.0', latest_version: $latest, update_available: true, channel: 'stable', native_offer_release_id: $offer_release_id );

		// 1. native_offer vs non-matching offered version.
		self::set_site_offer( $type, $identifier, '1.2.0' );
		foreach ( array( '42', '' ) as $offer_id ) {
			foreach ( array( 'manual', 'automatic' ) as $policy ) {
				$result = $inspect( $offered_status( $policy, '1.2.0', $offer_id ) );
				self::assertSame( array( true, array(), 'native_offer' ), array( $result['successful'], $result['data']['chosen_install'], $result['data']['chosen_refusal'] ) );
				self::assertArrayNotHasKey( 'manual_install', $result['data'] );
				self::assertStringContainsString( 'plugin' === $type ? 'plugins.php?action=update-selected' : 'update.php?action=upgrade-theme', (string) ( $result['data']['native_update_url'] ?? '' ) );
			}
		}
		self::set_site_offer( $type, $identifier, '1.1.0' );
		$non_matching = $inspect( $offered_status( 'manual', '1.1.0', '' ), '42', '1.2.0' );
		self::assertSame( array( '', '1.2.0' ), array( $non_matching['data']['chosen_refusal'], $non_matching['data']['chosen_install']['release_version'] ?? null ) );
		self::assertArrayNotHasKey( 'native_update_url', $non_matching['data'] );

		// 2. forced_off overrides native_offer and manual_required.
		self::set_site_offer( $type, $identifier, '1.2.0' );
		$forced = $inspect( $offered_status( 'automatic' ), forced_off: true );
		self::assertSame( array( array(), 'forced_off' ), array( $forced['data']['chosen_install'], $forced['data']['chosen_refusal'] ) );
		self::assertArrayNotHasKey( 'manual_install', $forced['data'] );
		self::assertArrayNotHasKey( 'native_update_url', $forced['data'] );
		self::clear_site_offers();

		// 3. manual_required carries signed manual_install for newer/same, omits it for older.
		foreach ( array( 'automatic', 'disabled' ) as $policy ) {
			foreach ( array( array( '1.2.0', 'newer', true ), array( '1.0.0', 'same', true ), array( '0.9.0', 'older', false ) ) as list( $version, $relationship, $expects_manual ) ) {
				$result = $inspect( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: $policy, installed_version: '1.0.0' ), '42', $version );
				self::assertSame( array( array(), 'manual_required', $policy, $relationship ), array( $result['data']['chosen_install'], $result['data']['chosen_refusal'], $result['data']['deployment_policy'], $result['data']['version_relationship'] ) );
				if ( $expects_manual ) {
					self::assertSame( array( '1', $version ), array( $result['data']['manual_install']['switch_to_manual'] ?? null, $result['data']['manual_install']['release_version'] ?? null ) );
					self::assertNotEmpty( $result['data']['manual_install']['_wpnonce'] ?? '' );
				} else {
					self::assertArrayNotHasKey( 'manual_install', $result['data'] );
				}
			}
		}

		// 4-6. ineligible, blocked, and source_changed.
		foreach ( array( array( ReleaseManagementFixture::status( 'release_asset', $type, eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI ), 'ineligible' ), array( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: 'release_repository_conflict' ), 'blocked' ), array( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: 'repository_source_unavailable' ), 'blocked' ), array( ReleaseManagementFixture::status( 'release_asset', $type, channel: 'prerelease' ), 'source_changed' ) ) as list( $refused_status, $expected_refusal ) ) {
			$res = $inspect( $refused_status );
			self::assertSame( array( array(), $expected_refusal ), array( $res['data']['chosen_install'], $res['data']['chosen_refusal'] ), $expected_refusal );
			self::assertArrayNotHasKey( 'manual_install', $res['data'], $expected_refusal );
		}

		// 7. self_target (Booster itself).
		if ( 'plugin' === $type ) {
			$booster_id                     = \RAN\Admin\ReleaseManagement\plugin_basename( dirname( __DIR__, 3 ) . '/ran-booster.php' );
			list( $tracking, $controls )    = self::tracking_pair( new ReleaseTrackingStatus( 'plugin', $booster_id, 'release_asset', 3, '101', 'manual', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ), installed_version: '1.0.0', channel: 'stable' ) );
			$tracking->candidate_inspection = self::ready_preflight( slug: 'ran-booster' );
			$res                            = $controls->process_managed_browser_request( 'inspect_candidate', $this->inspect_request( $tracking, 'plugin', $booster_id ) );
			self::assertSame( array( array(), 'self_target' ), array( $res['data']['chosen_install'], $res['data']['chosen_refusal'] ) );
			self::assertArrayNotHasKey( 'manual_install', $res['data'] );
		}
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme' ), 'theme' )]
	public function test_switch_to_manual_chosen_install_saves_policy_and_reports_outcomes_and_refusals( string $type, string $identifier ): void {
		ReleaseManagementTestHelpers::load_release_version();
		$prepare = function ( string $policy = 'automatic', string $version = '1.2.0' ) use ( $type, $identifier ): array {
			list( $tracking, $controls )    = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: $policy, installed_version: '1.0.0' ) );
			$tracking->candidate_inspection = self::ready_preflight( $version );
			$request                        = $this->inspect_request( $tracking, $type, $identifier, '42', 'v' . $version );
			$manual                         = $controls->process_managed_browser_request( 'inspect_candidate', $request )['data']['manual_install'];

			return array( $tracking, $controls, array_merge( $request, $manual ), $manual );
		};

		foreach ( array( array( 'automatic', '1.2.0' ), array( 'disabled', '1.2.0' ), array( 'disabled', '1.0.0' ) ) as list( $policy, $version ) ) {
			list( $tracking, $controls, $post, $manual ) = $prepare( $policy, $version );
			self::assertSame( '1', $manual['switch_to_manual'] );
			self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', array_diff_key( $post, array( 'switch_to_manual' => true ) ) ) );
			self::assertSame( array(), $tracking->manual_policy_calls );

			self::prime_install_filter( self::install_answer() );
			self::assert_contains_all( $controls->process_admin_post_request( 'install_chosen', $post ), array( 'ran_booster_release_result=chosen_installed_manual_set', 'ran_booster_release_success=1' ) );
			self::assertSame( array( array( array( $type, $identifier, 3, 'stable' ) ), 1, 'manual' ), array( $tracking->manual_policy_calls, count( $GLOBALS['ran_booster_read_only_check']['calls'] ), $tracking->status( $type, $identifier )->deployment_policy() ) );
		}

		foreach ( array( array( self::install_answer( 'failed', 'download_failed' ), 'install_failed_manual_set' ), array( self::install_answer( 'failed', 'confirmation_changed' ), 'confirmation_changed_manual_set' ), array( self::install_answer( 'refused', 'candidate_not_eligible' ), 'install_refused_manual_set' ) ) as list( $answer, $expected ) ) {
			list( $tracking, $controls, $post ) = $prepare();
			self::prime_install_filter( $answer );
			self::assert_contains_all( $controls->process_admin_post_request( 'install_chosen', $post ), array( 'ran_booster_release_result=' . $expected, 'ran_booster_release_success=0' ), $expected );
			self::assertSame( 'manual', $tracking->status( $type, $identifier )->deployment_policy(), $expected );
			$notice = $this->render_notice( $expected, false );
			self::assertStringContainsString( 'Updates stayed on Manual.', $notice, $expected );
			self::assertStringNotContainsString( 'rolled back', strtolower( $notice ), $expected );
		}

		foreach ( array( array( ReleaseManagementFixture::status( 'release_asset', $type, eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI, deployment_policy: 'automatic' ), 'chosen_ineligible' ), array( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: 'release_repository_conflict', deployment_policy: 'automatic' ), 'chosen_blocked' ), array( ReleaseManagementFixture::status( 'release_asset', $type, channel: 'prerelease', deployment_policy: 'automatic' ), 'source_changed' ) ) as list( $mutated_status, $expected_result ) ) {
			list( $tracking, $controls, $post ) = $prepare();
			$tracking->set_status( $mutated_status );
			self::assertStringContainsString( 'ran_booster_release_result=' . $expected_result, $controls->process_admin_post_request( 'install_chosen', $post ), $expected_result );
			self::assertSame( array( array(), 'automatic' ), array( $tracking->manual_policy_calls, $tracking->status( $type, $identifier )->deployment_policy() ), $expected_result );
		}

		list( $tracking, , $post ) = $prepare();
		self::assertStringContainsString( 'ran_booster_release_result=chosen_forced_off', ReleaseManagementFixture::controls( $tracking, updates_forced_off: static fn (): bool => true )->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array(), $tracking->manual_policy_calls );

		list( $tracking, $controls, $post ) = $prepare();
		self::set_site_offer( $type, $identifier, '1.2.0' );
		self::assertStringContainsString( 'ran_booster_release_result=chosen_native_offer', $controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array(), $tracking->manual_policy_calls );
		self::clear_site_offers();

		foreach ( array( array( 'lock_unavailable', 'chosen_lock_unavailable', false ), array( 'management_state_uncertain', 'management_state_uncertain', false ), array( 'registration_failed', 'install_refused_manual_set', true ) ) as list( $handler_outcome, $expected_result, $check_success_zero ) ) {
			list( $tracking, $controls, $post )  = $prepare();
			$tracking->set_manual_policy_handler = static fn (): string => $handler_outcome;
			self::prime_install_filter( self::install_answer() );
			$redirect                            = $controls->process_admin_post_request( 'install_chosen', $post );
			self::assertStringContainsString( 'ran_booster_release_result=' . $expected_result, $redirect, $handler_outcome );
			if ( $check_success_zero ) {
				self::assertStringContainsString( 'ran_booster_release_success=0', $redirect, $handler_outcome );
			}
			self::assertSame( array(), $GLOBALS['ran_booster_read_only_check']['calls'], $handler_outcome );
		}

		list( $o_track, $o_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: 'automatic', installed_version: '2.0.0' ) );
		$o_signed                = array(
			'release_id'        => '41',
			'release_tag'       => 'v1.0.0',
			'release_version'   => '1.0.0',
			'artifact_identity' => 'asset41',
			'artifact_sha256'   => str_repeat( 'a', 64 ),
			'installed_version' => '2.0.0',
			'switch_to_manual'  => '1',
		);
		$o_extra                 = array(
			'release_channel' => 'stable',
			'confirm_older'   => '1',
		) + $o_signed;
		$o_post                  = $this->post_request( 'install_chosen', $type, $identifier, $o_extra, \RAN\Admin\ReleaseManagement\wp_create_nonce( 'ran_booster_install_chosen_' . hash( 'sha256', $o_track->nonce_action( 'inspect_candidate', $type, $identifier, 3, 'stable' ) . (string) \RAN\Admin\ReleaseManagement\wp_json_encode( $o_signed ) ) ) );
		self::assertStringContainsString( 'ran_booster_release_result=chosen_older_manual_required', $o_ctl->process_admin_post_request( 'install_chosen', $o_post ) );
		self::assertSame( array( array(), 'automatic' ), array( $o_track->manual_policy_calls, $o_track->status( $type, $identifier )->deployment_policy() ) );
	}

	public function test_request_boundary_and_install_chosen_log_secret_free_exceptions(): void {
		ReleaseManagementTestHelpers::load_release_version();
		$secret = 'ghp_' . str_repeat( 'a', 36 );
		$lines  = $this->capture_log_lines(
			function () use ( $secret ): void {
				list( $throwing, $t_ctl ) = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
				$throwing->throw_on_nonce = true;
				self::assertStringContainsString( 'ran_booster_release_result=service_unavailable', $t_ctl->process_admin_post_request( 'change_channel', $this->post_request( 'change_channel', extra: array( 'release_channel' => 'prerelease' ), nonce: 'any-nonce' ) ) );

				list( $tracking, $controls )    = self::tracking_pair( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
				$tracking->candidate_inspection = self::ready_preflight( '1.0.0' );
				$request                        = $this->inspect_request( $tracking, tag: 'v1.0.0' );
				$inspected                      = $controls->process_managed_browser_request( 'inspect_candidate', $request );
				self::assertTrue( $inspected['successful'] );
				self::prime_install_filter( static fn (): never => throw new RuntimeException( 'install_chosen threw ' . $secret ) );
				self::assertStringContainsString( 'ran_booster_release_result=install_failed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $inspected['data']['chosen_install'] ) ) );
			}
		);
		$logged = implode( "\n", $lines );
		self::assert_contains_all( $logged, array( '"step":"release_management_request_boundary"', '"step":"chosen_release_install"', '"exception_class":"RuntimeException"' ) );
		self::assertStringNotContainsString( $secret, $logged );
	}

	public function test_prospective_and_switch_redirects_render_structured_rate_limit_and_provider_failure_notices(): void {
		ReleaseManagementTestHelpers::load_release_version();
		$retry_at = time() + 180;
		$iso_time = gmdate( 'Y-m-d\TH:i:s\Z', $retry_at );

		foreach ( array( array( 'credential_expired', array( 'The credential has expired.' ) ), array( 'permission_denied', array( 'The credential lacks permission for this request.' ) ), array( 'rate_limited', array( 'data-ran-booster-rate-limit="GitHub"', 'datetime="' . $iso_time . '"', 'GitHub is limiting lookups from this site. Try again in about' ) ) ) as list( $failure, $expected ) ) {
			$data = array( 'provider_failure' => $failure );
			if ( 'rate_limited' === $failure ) {
				$data['rate_limit'] = array(
					'provider' => 'GitHub',
					'retry_at' => $retry_at,
				);
			}
			$prospective                     = new ProspectiveReleaseFacadeDouble();
			$prospective->results['install'] = ProspectiveReleaseResult::failure( 'unable_to_check', $data );
			$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
			$_GET                            = ReleaseManagementTestHelpers::parse_url_query_strings(
				$controls->process_prospective_install_redirect(
					array(
						'expected_type'       => 'plugin',
						'release_id'          => '42',
						'release_tag'         => 'v1.2.0',
						'release_fingerprint' => 'v2:' . str_repeat( 'a', 64 ),
						'release_channel'     => 'stable',
						'ran_booster'         => array(
							'provider'   => 'gh',
							'repository' => 'workspace/example',
						),
						'ran_booster_release_install_nonce' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $prospective->nonce_action( 'install', 'plugin' ) ),
					)
				)
			);
			$html                            = $this->render_controls_notice( $controls );
			$_GET                            = array();
			self::assert_contains_all( $html, $expected, $failure );
			self::assertStringNotContainsString( 'Published releases could not be checked.', $html, $failure );
		}

		foreach ( array( array( null, 'GitHub', 'data-ran-booster-rate-limit="GitHub"', 'GitHub is limiting lookups from this site. Try again in about', false ), array( 'gh', 'GitHub', 'data-ran-booster-rate-limit="GitHub"', 'GitHub is limiting lookups from this site. Try again in about', true ), array( null, 'GitHub <script>alert(1)</script>', 'data-ran-booster-rate-limit=""', 'The Git provider is limiting lookups from this site. Try again in about', false ) ) as list( $anonymous_provider, $provider, $expected_attr, $expected_text, $expect_suffix ) ) {
			list( $tracking, $controls )             = self::tracking_pair();
			$tracking->lookup_rate_limited           = true;
			$tracking->lookup_rate_limit             = array(
				'provider' => $provider,
				'retry_at' => $retry_at,
			);
			$tracking->anonymous_rate_limit_provider = $anonymous_provider;
			$_GET                                    = ReleaseManagementTestHelpers::parse_url_query_strings( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) ) + self::PLUGIN_PAGE;
			$html                                    = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
			$_GET                                    = array();
			self::assert_contains_all( $html, array( 'ran-wp-ui-notice', '<time datetime="' . $iso_time . '" ' . $expected_attr . '>', $expected_text ) );
			self::assertStringNotContainsString( '<script>', $html );
			self::assertSame( $expect_suffix, str_contains( $html, 'Or choose a dedicated lookup credential in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh">provider settings</a>.' ) );
		}
	}

	public function test_package_page_readiness_shows_four_metadata_gates_zip_note_conditional_link_and_fail_loud_zip_errors(): void {
		$package = new PackageProjection( 'release_asset', 'plugin' );
		$status  = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$display = new ReleaseManagementDisplay();
		$nonces  = array(
			'refresh'           => 'nonce-refresh',
			'change_channel'    => 'nonce-channel',
			'list_candidates'   => 'nonce-list',
			'inspect_candidate' => 'nonce-inspect',
		);
		$checked = array(
			'id'         => 19,
			'status'     => 'succeeded',
			'reason'     => 'no_newer_candidate',
			'checked_at' => 1795000000,
		);

		$ready_html  = $this->render_display_settings( $package, $status, 'stable', $nonces, last_check: $checked );
		$ready_xpath = self::dom_xpath( $ready_html );
		self::assert_xpath_count( 4, $ready_xpath, '//ul[@aria-label="Release readiness checks"]/li[@data-ran-booster-readiness-gate]' );
		self::assert_xpath_count( 1, $ready_xpath, '//div[@data-ran-booster-readiness-zip-note]' );
		self::assert_xpath_count( 0, $ready_xpath, '//ul[@aria-label="Release readiness checks"]//*[@data-ran-booster-readiness-zip-note]' );
		self::assert_xpath_count( 1, $ready_xpath, '//div[@data-ran-booster-readiness-zip-note]//a[@href="#ran-booster-release-track-heading" and @data-ran-booster-review-release-link and normalize-space(.)="Review a release"]' );
		self::assert_xpath_count( 1, $ready_xpath, '//*[@id="ran-booster-release-track-heading"]' );
		self::assert_xpath_count( 1, $ready_xpath, '//h4[@id="ran-booster-managed-release-browser-heading" and @tabindex="-1"]' );
		self::assert_contains_all( $ready_html, array( '4 of 4 ready', 'is-stable-intent', 'Check now verifies release metadata and readiness.' ) );
		self::assertStringNotContainsString( 'Checked when the latest release ZIP is inspected.', $ready_html );

		// Degraded / disabled browser states omit the Review a release link while keeping the ZIP note intact.
		$disabled_cases = array(
			'missing nonces'     => ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_settings( $package, $status, $package->settings_url(), 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: $checked ) ),
			'working copy'       => ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_settings( $package, $status, $package->settings_url(), 'stable', $nonces, last_check: $checked, working_copy_blocked: true, working_copy_notice_id: 'ran-booster-working-copy-reason' ) ),
			'repository changed' => ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_settings( $package, $status, $package->settings_url(), 'stable', $nonces, last_check: $checked, repository_state: array( 'blocked' => true ) ) ),
			'repository blocked' => ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_settings( $package, ReleaseManagementFixture::status( 'release_asset', 'plugin', failure_code: 'release_repository_conflict' ), $package->settings_url(), 'stable', $nonces, last_check: $checked ) ),
		);
		foreach ( $disabled_cases as $label => $html ) {
			$xpath = self::dom_xpath( $html );
			self::assert_xpath_count( 1, $xpath, '//div[@data-ran-booster-readiness-zip-note]', $label );
			self::assert_xpath_count( 0, $xpath, '//a[@data-ran-booster-review-release-link]', $label );
		}

		// Recorded ZIP-content gate failure stays visible in red and prevents a 4 of 4 ready summary.
		$zip_fail_html  = $this->render_display_settings(
			$package,
			$status,
			'stable',
			$nonces,
			last_check: array(
				'id'         => 20,
				'status'     => 'rejected',
				'reason'     => 'release_version_mismatch',
				'checked_at' => 1795000000,
			)
		);
		$zip_fail_xpath = self::dom_xpath( $zip_fail_html );
		self::assert_xpath_count( 5, $zip_fail_xpath, '//ul[@aria-label="Release readiness checks"]/li[@data-ran-booster-readiness-gate]' );
		self::assert_xpath_count( 1, $zip_fail_xpath, '//li[contains(@class,"is-error") and @data-ran-booster-readiness-gate="version_header"]' );
		self::assertStringContainsString( '4 of 5 ready', $zip_fail_html );
		self::assertStringNotContainsString( '4 of 4 ready', $zip_fail_html );
		self::assertStringNotContainsString( 'data-ran-booster-readiness-gate="zip_folder"', $zip_fail_html );
	}
}
