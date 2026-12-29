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
use DOMDocument;
use DOMElement;
use DOMXPath;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Storage\Database;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ProspectiveReleaseFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Throwable;
use UnhandledMatchError;

/**
 * Verifies ReleaseManagementControls and ReleaseManagementDisplay security, authority, anti-tampering, TOCTOU, and edge-UI contracts.
 */
final class ReleaseManagementPackageAdministrationTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	#[Before]
	#[After]
	public function reset_word_press(): void {
		$this->stop_log_capture();
		ReleaseManagementFixture::reset_word_press();
		self::clear_site_offers();
		unset(
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_read_only_check'],
			$GLOBALS['ran_booster_feedback_test'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_activity_listeners'],
			$_SERVER['HTTP_HX_REQUEST']
		);
	}

	/** @param callable(): void $callback */
	private static function capture( callable $callback ): string {
		ob_start();
		try {
			$callback();

			return (string) ob_get_clean();
		} catch ( Throwable $failure ) {
			ob_end_clean();
			throw $failure;
		}
	}

	private static function load_release_version(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
	}

	private function render_section( ReleaseManagementControls $controls, PackageDisplayProjection $package, string $view = '' ): string {
		return self::capture( static fn () => $controls->render_advanced_source_section( 'edit', $package->type(), '' === $view ? $package->source() : $view, $package, $package->settings_url() ) );
	}

	private function render_source_actions( ReleaseManagementControls $controls, string $type = 'plugin', string $identifier = 'example/example.php', int $revision = 3, string $saved_source = 'release_asset', string $viewed_source = 'release_asset' ): string {
		return self::capture( static fn () => $controls->render_update_source_actions( $saved_source, $viewed_source, $type, $identifier, $revision ) );
	}

	private function render_controls_notice( ReleaseManagementControls $controls ): string {
		return self::capture( static fn () => $controls->render_operation_notice() );
	}

	private static function render_flash(): string {
		return self::capture( static fn () => FeedbackFlash::render() );
	}

	private function render_notice( string $code, bool $successful, string $type = '', string $identifier = '', string $channel = '', string $provider_code = '', ?string $credential_id = null ): string {
		return self::capture( static fn () => ( new ReleaseManagementDisplay() )->render_operation_notice( $code, $successful, $type, $identifier, $channel, provider_code: $provider_code, credential_id: $credential_id ) );
	}

	/**
	 * @param array<string, string>                                                  $nonces
	 * @param list<array{name: string, url: string, type: string}>                   $repository_conflict
	 * @param array{id: int, status: string, reason: string, checked_at: int}|false|null $last_check
	 */
	private function render_display_settings(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status = null,
		string $channel = '',
		array $nonces = array(),
		array $repository_conflict = array(),
		array|false|null $last_check = null,
		?string $manage_credentials_url = null,
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): string {
		return self::capture(
			static fn () => ( new ReleaseManagementDisplay() )->render_settings(
				$package,
				$status,
				$package->settings_url(),
				$channel,
				$nonces,
				repository_conflict: $repository_conflict,
				last_check: $last_check,
				manage_credentials_url: $manage_credentials_url,
				working_copy_blocked: $working_copy_blocked,
				working_copy_notice_id: $working_copy_notice_id
			)
		);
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
		$header   = (string) ( $GLOBALS['ran_booster_release_management_test_header'] ?? '' );
		$location = json_decode( substr( $header, strlen( 'HX-Location: ' ) ), true );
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
		$offer     = (object) array(
			'response' => array( $identifier => 'plugin' === $type ? (object) $entry : $entry ),
		);
		$GLOBALS['ran_booster_test_site_transients'][ $transient ] = $offer;
		// ReleaseRecheckWordPressFunctions shadows RAN\WordPress\get_site_transient() in full-suite runs.
		$GLOBALS['ran_booster_recheck_transients'][ $transient ] = $offer;
	}

	private static function clear_site_offers(): void {
		unset(
			$GLOBALS['ran_booster_test_site_transients'],
			$GLOBALS['ran_booster_recheck_transients'],
			$GLOBALS['ran_booster_recheck_read_failure'],
			$GLOBALS['ran_booster_recheck_read_filter']
		);
	}

	/** @param array<string, mixed>|callable $answer */
	private static function prime_install_filter( array|callable $answer ): void {
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => $answer,
		);
	}

	/** @return array<string, mixed> */
	private static function confirmation_changed_answer(): array {
		return array(
			'status'               => 'failed',
			'code'                 => 'confirmation_changed',
			'finalization_pending' => false,
			'finalization'         => array(
				'commit'          => 'not_attempted',
				'host_completion' => 'completed',
				'lease'           => 'released',
				'archive_cleanup' => 'clean',
			),
		);
	}

	/** @return array<string, mixed> */
	private static function installed_answer(): array {
		return array(
			'status'               => 'installed',
			'code'                 => 'update_completed',
			'finalization_pending' => false,
			'finalization'         => array(
				'commit'          => 'completed',
				'host_completion' => 'completed',
			),
		);
	}

	private static function ready_preflight( string $version = '1.2.0', string $release_id = '42', string $slug = 'example-plugin' ): ReleaseTrackingPreflight {
		return new ReleaseTrackingPreflight(
			ReleaseTrackingPreflight::READY,
			$slug,
			$version,
			release_tag: 'v' . $version,
			release_identity: $release_id,
			artifact_identity: 'asset42',
			artifact_sha256: str_repeat( 'a', 64 )
		);
	}

	/** @return array<string, string> */
	private function inspect_request( ReleaseTrackingFacadeDouble $tracking, string $type = 'plugin', string $identifier = 'example/example.php', string $release_id = '42', string $tag = 'v1.2.0', string $channel = 'stable' ): array {
		return array(
			'expected_type'            => $type,
			'expected_identifier'      => $identifier,
			'expected_source_revision' => '3',
			'release_channel'          => $channel,
			'release_id'               => $release_id,
			'release_tag'              => $tag,
			'_wpnonce'                 => \RAN\Admin\ReleaseManagement\wp_create_nonce(
				$tracking->nonce_action( 'inspect_candidate', $type, $identifier, 3, $channel )
			),
		);
	}

	/** @return array<string, string> */
	private function return_preflight_request( string $branch = 'main' ): array {
		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'target_branch'            => $branch,
			'_wpnonce'                 => $this->nonce( 'return_preflight' ),
		);
	}

	/** @return array<string, string> */
	private function managed_request( string $operation, string $channel = 'stable' ): array {
		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'release_channel'          => $channel,
			'_wpnonce'                 => 'nonce-for-release-tracking-' . $operation . '-plugin-example/example.php-3-' . $channel,
		);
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
		foreach ( array( array( 1, 'example/example.php' ), array( 1, 'nested/nested.php' ), array( 2, 'companion-theme' ) ) as [ $type, $identifier ] ) {
			$database->rows[] = (object) array(
				'type'                   => $type,
				'package'                => $identifier,
				'source'                 => 'branch',
				'provider'               => 'gh',
				'provider_repository_id' => $repository_id,
			);
		}
		for ( $i = 0; $i < $extra_count; ++$i ) {
			$database->rows[] = (object) array(
				'type'                   => 2,
				'package'                => 'extra-' . $i,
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
		self::load_release_version();

		return new RepositoryReleaseCandidateList(
			array_map( static fn ( string $version ): RepositoryReleaseCandidate => new RepositoryReleaseCandidate( 'rel-' . $version, 'v' . $version, $version, false, '2026-06-01T00:00:00Z', array( 'plugin.zip' ), 'asset-' . $version, hash( 'sha256', $version ) ), array_values( $versions ) )
		);
	}

	/** @param-out string $url */
	private function render_enable_failure( string $reason, ?string &$url = null, string $detail = '', string $code = 'release_unavailable' ): string {
		$tracking                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->enable_result = ReleaseTrackingResult::failed( $code, 'Published release assets could not be validated.', $reason, $detail );
		$controls                = ReleaseManagementFixture::controls( $tracking );
		$url                     = $controls->process_admin_post_request(
			'enable',
			array(
				'release_channel' => 'stable',
				'confirm_switch'  => '1',
			) + $this->request( 'enable' )
		);
		$_GET                    = $this->query_of( $url );

		return $this->render_section( $controls, new PackageProjection() );
	}

	/** @return array<string, string> */
	private function query_of( string $url ): array {
		$query  = \RAN\Admin\ReleaseManagement\wp_parse_url( $url, PHP_URL_QUERY );
		$parsed = array();
		\RAN\Admin\ReleaseManagement\wp_parse_str( is_string( $query ) ? $query : '', $parsed );
		$strings = array();
		foreach ( $parsed as $key => $value ) {
			$strings[ (string) $key ] = is_string( $value ) ? $value : '';
		}

		return $strings;
	}

	/** @return array<string, string> */
	private function request( string $operation ): array {
		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'_wpnonce'                 => $this->nonce( $operation ),
		) + ( 'enable' === $operation ? $this->confirmed_release_fields( 'plugin', 'example/example.php', 'stable' ) : array() )
		+ ( 'return_to_branch' === $operation ? $this->confirmed_return_fields( 'plugin', 'example/example.php' ) : array() );
	}

	/** @return array<string, string> */
	private function confirmed_return_fields(
		string $type,
		string $identifier,
		string $branch = 'main',
		string $branch_version = '1.2.0',
		bool $older = false
	): array {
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

	/** @return iterable<string, array{string, string}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php' );
		yield 'theme' => array( 'theme', 'example-theme' );
	}

	/** @return list<array{'plugin'|'theme'}> */
	public static function eligible_branch_types(): array {
		return array( array( 'plugin' ), array( 'theme' ) );
	}

	/** @return array<string, array{int}> */
	public static function valid_nonce_ticks(): array {
		return array(
			'current tick'  => array( 1 ),
			'previous tick' => array( 2 ),
		);
	}

	public function test_unmarked_display_projection_is_rejected_before_reading_its_values(): void {
		$package = new class() {
			public int $reads = 0;
			public function type(): string {
				++$this->reads;
				return 'plugin';
			}
			public function identifier(): string {
				return 'example/example.php';
			}
			public function display_name(): string {
				return 'Example';
			}
			public function source(): string {
				return 'branch';
			}
			public function source_revision(): int {
				return 3;
			}
			public function settings_url(): string {
				return 'https://example.test/wp-admin/admin.php';
			}
		};
		$display = new ReleaseManagementDisplay();
		$html    = self::capture( static fn () => $display->render_settings( $package, null, $package->settings_url() ) );

		self::assertSame( 0, $package->reads );
		self::assertSame( '', $html );
	}

	public function test_projection_protocol_does_not_replace_source_identity_validation(): void {
		foreach ( array(
			new PackageProjection( 'unknown' ),
			new PackageProjection( 'branch', 'unknown' ),
			new PackageProjection( 'branch', 'plugin', 0 ),
		) as $package ) {
			self::assertSame( '', $this->render_display_settings( $package ) );
		}
	}

	public function test_shared_repository_notice_lists_other_packages_and_keeps_identity_green(): void {
		$controls = $this->conflict_controls();
		$package  = new PackageProjection();
		$html     = $this->render_section( $controls, $package, 'release_asset' );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-release-gate-notice' ) );
		self::assert_contains_all(
			$html,
			array(
				'Conflicting packages',
				'<ul class="ul-disc">',
				'page=ran-booster-plugins&amp;package=nested%2Fnested.php',
				'page=ran-booster-themes&amp;package=companion-theme',
				'Another managed package already uses this repository.',
				'aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>',
			)
		);
		self::assert_omits_all( $html, array( 'data-ran-booster-managed-release-browser', 'Why this happened and how to fix it' ) );
		if ( 1 !== preg_match( '/<ul class="ul-disc">(.*?)<\/ul>/s', $html, $list ) ) {
			self::fail( 'Expected the package administration list.' );
		}
		self::assertStringNotContainsString( 'example%2Fexample.php', $list[1] );
		$choices = $controls->filter_source_choices( array( 'release_asset' => array() ), 'edit', 'plugin', $package, $package->settings_url() );
		self::assertFalse( $choices['release_asset']['disabled'] );
	}

	public function test_unavailable_repository_storage_disables_managed_release_actions_without_rendering_a_conflict_list(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', failure_code: 'repository_source_unavailable' ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assertMatchesRegularExpression( '/button[^>]+disabled[^>]*>Check now<\/button>/', $html );
		self::assert_contains_all(
			$html,
			array(
				'Booster could not safely read this package&#039;s repository storage. Check package storage and retry.',
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
				'data-ran-booster-managed-release-browser-disabled="true"',
			)
		);
		self::assert_omits_all( $html, array( 'data-ran-booster-save-and-check', 'Conflicting packages', '<ul class="ul-disc">', 'Open WordPress updates' ) );
	}

	public function test_conflict_remains_blocked_when_list_is_unavailable_and_does_not_duplicate_the_result(): void {
		foreach ( array( false, true ) as $unavailable ) {
			$this->set_conflict_result( 'release_repository_conflict' );
			$html = $this->render_section( $this->conflict_controls( $unavailable ), new PackageProjection(), 'release_asset' );
			self::assertSame( 1, substr_count( $html, 'Releases require exclusive use of this repository.' ) );
			self::assertMatchesRegularExpression( '/button[^>]+disabled[^>]*>Use releases<\/button>/', $html );
			self::assertStringNotContainsString( 'Why this happened and how to fix it', $html );
		}
	}

	public function test_release_check_and_credential_failure_notices_link_activity_and_provider_credentials_only_with_authority(): void {
		$activity_html = $this->render_notice( 'refresh_check_failed', false, 'plugin', 'example/example.php', provider_code: 'gh' );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) ) . '">Activity</a>',
			$activity_html
		);

		foreach ( array( 'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' ) as $code ) {
			$linked = $this->render_notice( $code, false, 'plugin', 'example/example.php', provider_code: 'gh', credential_id: 'cred-99' );
			self::assertStringContainsString(
				'Check the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-99">saved credential</a> and try again.',
				$linked,
				$code
			);
		}

		// Without activate_plugins, credential failure notices stay plain text and never leak credential IDs.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$unlinked                                 = $this->render_notice( 'provider_credential_rejected', false, 'plugin', 'example/example.php', provider_code: 'gh', credential_id: 'cred-99' );
		self::assertStringContainsString( 'Check the saved credential and try again.', $unlinked );
		self::assert_omits_all( $unlinked, array( '<a ', 'cred-99' ) );
	}

	public function test_conflict_names_are_escaped_and_long_lists_link_to_exact_repository_status(): void {
		$package = new PackageProjection();
		$html    = $this->render_display_settings(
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
		self::assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		self::assertStringNotContainsString( '<img', $html );

		$html = $this->render_section( $this->conflict_controls( extra_count: 12 ), $package, 'release_asset' );
		self::assertSame( 1, substr_count( $html, '>View all conflicting packages</a>' ) );
		self::assertStringContainsString( 'tab=gh&amp;panel=repositories&amp;repository=101"', $html );
		self::assert_omits_all( $html, array( 'repository_view', 'extra-11' ) );
	}

	/** @return iterable<string, array{string}> */
	public static function release_conflict_link_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[DataProvider( 'release_conflict_link_ids' )]
	public function test_release_conflict_link_round_trips_the_exact_repository_id( string $repository_id ): void {
		$html = $this->render_section( $this->conflict_controls( extra_count: 12, repository_id: $repository_id ), new PackageProjection(), 'release_asset' );
		if ( 1 !== preg_match( '~href="([^"]+)">View all conflicting packages</a>~', $html, $matches ) ) {
			self::fail( 'The release conflict must link to the repository status.' );
		}
		$parts = \RAN\Admin\ReleaseManagement\wp_parse_url( html_entity_decode( $matches[1] ) );
		self::assertIsArray( $parts );
		$query = array();
		\RAN\Admin\ReleaseManagement\wp_parse_str( $parts['query'] ?? '', $query );
		self::assertSame( $repository_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
	}

	#[DataProvider( 'eligible_branch_types' )]
	public function test_release_inspection_requires_explicit_scoped_request_and_never_executes_switch( string $type ): void {
		$status                   = ReleaseManagementFixture::status( 'branch', $type );
		$tracking                 = new ReleaseTrackingFacadeDouble( $status );
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array() );
		$package                  = new PackageProjection( 'branch', $type );
		$html                     = $this->render_section( $controls, $package );

		self::assertCount( 0, $tracking->calls );
		self::assertStringContainsString( '>Check</button>', $html );
		// GET query strings never trigger remote calls on Branch packages.
		$_GET['ran_booster_release_list']                  = 'stable';
		$_GET['_ran_booster_release_list_nonce']['stable'] = 'nonce-for-' . $tracking->nonce_action( 'list_candidates', $type, $status->identifier(), 3, 'stable' );
		$this->render_section( $controls, $package );
		self::assertCount( 0, $tracking->calls );
	}

	public function test_release_listing_requires_a_valid_scoped_get_nonce(): void {
		$status                           = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking                         = new ReleaseTrackingFacadeDouble( $status );
		$tracking->candidate_list         = new RepositoryReleaseCandidateList( array() );
		$controls                         = ReleaseManagementFixture::controls( $tracking );
		$package                          = new PackageProjection( 'release_asset', 'plugin' );
		$_GET['ran_booster_release_list'] = 'prerelease';
		// Absent nonce, wrong nonce, and a valid nonce scoped to the other channel.
		foreach ( array( null, 'wrong-nonce', 'nonce-for-' . $tracking->nonce_action( 'list_candidates', 'plugin', $status->identifier(), 3, 'stable' ) ) as $nonce ) {
			if ( null !== $nonce ) {
				$_GET['_ran_booster_release_list_nonce']['prerelease'] = $nonce;
			}
			$this->render_section( $controls, $package );
			self::assertCount( 0, $tracking->calls );
		}
	}

	public function test_missing_managed_status_keeps_the_known_release_shell_disabled_without_inventing_versions(): void {
		$tracking                  = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->throw_on_status = true;
		$html                      = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection( 'release_asset' ) );

		self::assertSame( 1, substr_count( $html, '<section class="ran-booster-release-management"' ) );
		self::assertMatchesRegularExpression( '/data-ran-booster-release-track-summary>\s*Unknown\s*<\\/span>/', $html );
		self::assert_contains_all(
			$html,
			array(
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
				'data-ran-booster-managed-release-browser-disabled="true"',
				'data-ran-booster-release-gate-notice',
				'Published release status is temporarily unavailable. Try again.',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'name="action" value="ran_booster_release_change_channel"',
				'Version 1.0.0 is installed',
				'data-ran-booster-managed-release-list-nonce',
			)
		);
	}

	public function test_throwing_status_renders_unavailable_management_row_and_disabled_refresh_action(): void {
		$tracking                  = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->throw_on_status = true;
		$controls                  = ReleaseManagementFixture::controls( $tracking );
		$rows                      = $controls->filter_management_rows( array( 'example/example.php' => array( 'name' => 'Example' ) ), 'plugin', array( new PackageProjection( 'release_asset' ) ) );
		self::assertSame( 'Published release status is temporarily unavailable. Try again.', $rows['example/example.php']['status'] ?? null );
		$actions = $controls->filter_management_actions( array( 'settings' => array( 'label' => 'Settings' ) ), 'plugin', new PackageProjection( 'release_asset' ) );
		self::assertSame( '', $actions['ran-booster-release:refresh']['url'] );
		self::assertTrue( $actions['ran-booster-release:refresh']['disabled'] );
		self::assertSame( array(), $tracking->calls );
	}

	public function test_replacement_adoption_during_inspection_cannot_receive_install_consent(): void {
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_inspection       = self::ready_preflight();
		$tracking->after_candidate_inspection = static function () use ( $tracking ): void {
			$tracking->adoption_scope = '-replacement';
		};
		$result                               = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate' ) + array(
				'release_id'  => '42',
				'release_tag' => 'v1.2.0',
			)
		);
		self::assertSame( 'source_changed', $result['code'] );
		self::assertFalse( $result['successful'] );
		self::assertSame( array(), $result['data'] );
	}

	#[DataProvider( 'package_types' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_chosen_install_binds_the_inspected_artifact_and_rechecks_manual_policy( string $type, string $identifier ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type ) );
		$tracking->candidate_inspection = self::ready_preflight( '1.0.0' );
		$controls                       = ReleaseManagementFixture::controls( $tracking );
		$request                        = $this->inspect_request( $tracking, $type, $identifier, '42', 'v1.0.0' );
		$result                         = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertTrue( $result['successful'] );
		$chosen = $result['data']['chosen_install'];
		self::assertSame( str_repeat( 'a', 64 ), $chosen['artifact_sha256'] );
		self::assertArrayHasKey( '_wpnonce', $chosen );

		self::prime_install_filter( self::installed_answer() );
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

		$answer = $GLOBALS['ran_booster_read_only_check']['answer'];

		$GLOBALS['ran_booster_read_only_check']['answer'] = self::confirmation_changed_answer();
		self::assertStringContainsString( 'confirmation_changed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		$GLOBALS['ran_booster_read_only_check']['answer'] = $answer;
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
		self::assertStringContainsString( 'chosen_installed', $controls->process_admin_post_request( 'install_chosen', $post ), 'Manual + confirmed older release is allowed on production without a site switch.' );
		self::assertCount( 4, $GLOBALS['ran_booster_read_only_check']['calls'] );

		$tracking->set_status( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: 'automatic' ) );
		self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		$result = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertEmpty( $result['data']['chosen_install'] );
	}

	#[DataProvider( 'valid_nonce_ticks' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_release_management_nonces_accept_both_valid_ticks_and_reject_invalid_nonces( int $tick ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$forged = array( '_wpnonce' => 'forged' );

		// 1. Chosen-install inspect & POST nonces.
		$chosen_tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$chosen_tracking->candidate_inspection = self::ready_preflight( '1.0.0' );
		$chosen_controls                       = ReleaseManagementFixture::controls( $chosen_tracking );
		$inspect_req                           = $this->inspect_request( $chosen_tracking, tag: 'v1.0.0' );
		self::assertSame( 'invalid_request', $chosen_controls->process_managed_browser_request( 'inspect_candidate', $forged + $inspect_req )['code'] );
		$chosen = $chosen_controls->process_managed_browser_request( 'inspect_candidate', $inspect_req )['data']['chosen_install'];
		self::prime_install_filter( self::installed_answer() );
		self::assertStringContainsString( 'invalid_request', $chosen_controls->process_admin_post_request( 'install_chosen', $forged + array_merge( $inspect_req, $chosen ) ) );
		self::assertSame( array(), $GLOBALS['ran_booster_read_only_check']['calls'] );
		self::assertStringContainsString( 'chosen_installed', $chosen_controls->process_admin_post_request( 'install_chosen', array_merge( $inspect_req, $chosen ) ) );
		self::assertCount( 1, $GLOBALS['ran_booster_read_only_check']['calls'] );

		// 2. Switch-to-releases & signed-result nonces.
		$switch_tracking                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$switch_tracking->enable_result = ReleaseTrackingResult::failed( 'release_unavailable', 'Published release assets could not be validated.' );
		$switch_controls                = ReleaseManagementFixture::controls( $switch_tracking );
		$enable_req                     = $this->request( 'enable' ) + array(
			'release_channel' => 'stable',
			'confirm_switch'  => '1',
		);
		foreach ( array(
			'_wpnonce'                => 'invalid_request',
			'confirmed_release_nonce' => 'release_selection_changed',
		) as $field => $code ) {
			self::assertStringContainsString( 'ran_booster_release_result=' . $code, $switch_controls->process_admin_post_request( 'enable', array( $field => 'forged' ) + $enable_req ), $field );
		}
		self::assertSame( array(), $switch_tracking->calls );
		$_GET = $this->query_of( $switch_controls->process_admin_post_request( 'enable', $enable_req ) );
		self::assertSame( array( 'enable' ), array_column( $switch_tracking->calls, 0 ) );
		$branch_package = new PackageProjection();
		self::assertStringContainsString( '<code>release_unavailable</code>', $this->render_section( $switch_controls, $branch_package ) );
		$_GET['ran_booster_release_result_nonce'] = 'forged';
		self::assertStringNotContainsString( '<code>release_unavailable</code>', $this->render_section( $switch_controls, $branch_package ) );
		$_GET = array();

		// 3. Return-preflight, candidate-listing, and return-to-branch nonces.
		$return_tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$return_tracking->candidate_list = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ) ) );
		$return_controls                 = ReleaseManagementFixture::controls( $return_tracking );
		$preflight                       = $this->return_preflight_request();
		self::assertSame( 'invalid_request', $return_controls->process_return_preflight_request( $forged + $preflight )['code'] );
		self::assertTrue( $return_controls->process_return_preflight_request( $preflight )['successful'] );
		$listing = $this->managed_request( 'list_candidates' );
		self::assertSame( 'invalid_request', $return_controls->process_managed_browser_request( 'list_candidates', $forged + $listing )['code'] );
		self::assertTrue( $return_controls->process_managed_browser_request( 'list_candidates', $listing )['successful'] );
		$return_req = $this->request( 'return_to_branch' ) + array( 'confirm_return' => '1' );
		foreach ( array(
			'_wpnonce'               => 'invalid_request',
			'confirmed_return_nonce' => 'branch_selection_changed',
		) as $field => $code ) {
			self::assertStringContainsString( 'ran_booster_release_result=' . $code, $return_controls->process_admin_post_request( 'return_to_branch', array( $field => 'forged' ) + $return_req ), $field );
		}
		$refused = $return_tracking->last_confirmed_return;
		self::assertNull( $refused );
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$return_controls->process_admin_post_request( 'return_to_branch', $return_req );
		self::assertSame( 'main', $return_tracking->last_confirmed_return['branch'] ?? null );
	}

	#[DataProvider( 'managed_picker_relationships' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_managed_listing_and_inspection_share_the_updater_release_order( string $installed, string $candidate, string $expected ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		$this->assert_managed_picker_relationship( $installed, $candidate, $expected );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_managed_listing_and_inspection_mark_relationships_invalid_when_updater_runtime_is_unavailable(): void {
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
		$this->assert_managed_picker_relationship( '1.2.0', '2.0.0', 'invalid' );
	}

	private function assert_managed_picker_relationship( string $installed, string $candidate, string $expected ): void {
		$tag                            = 'v' . $candidate;
		$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'prerelease', installed_version: $installed ) );
		$tracking->candidate_list       = new RepositoryReleaseCandidateList(
			array( new RepositoryReleaseCandidate( '42', $tag, $candidate, str_contains( $candidate, '-' ), '2026-08-20T09:00:00Z', array( 'example.zip' ) ) )
		);
		$tracking->candidate_inspection = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example-plugin', $candidate, release_tag: $tag );
		$controls                       = ReleaseManagementFixture::controls( $tracking );
		$list                           = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates', 'prerelease' ) );
		$inspection                     = $controls->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate', 'prerelease' ) + array(
				'release_id'  => '42',
				'release_tag' => $tag,
			)
		);

		self::assertTrue( $list['successful'] );
		self::assertTrue( $inspection['successful'] );
		self::assertSame( $expected, $list['data']['candidates'][0]['version_relationship'] );
		self::assertSame( $expected, $inspection['data']['version_relationship'] );
	}

	/** @return array<string, array{string, string, string}> */
	public static function managed_picker_relationships(): array {
		return array(
			'updater newer'     => array( '1.2.0-alpha.1', '1.2.0-dev.1', 'newer' ),
			'updater older'     => array( '1.2.0-dev.1', '1.2.0-alpha.1', 'older' ),
			'normalized same'   => array( '1.2', '1.2.0', 'same' ),
			'invalid installed' => array( '1.2.0+unsupported', '2.0.0', 'invalid' ),
			'invalid candidate' => array( '1.2.0', '2.0.0+unsupported', 'invalid' ),
		);
	}

	public function test_managed_candidate_listing_rejects_a_source_change_during_provider_read(): void {
		$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_list       = new RepositoryReleaseCandidateList(
			array( new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ) )
		);
		$tracking->after_candidate_list = static function () use ( $tracking ): void {
			$tracking->set_status( ReleaseManagementFixture::status( 'branch' ) );
		};

		$result = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates' ) );

		self::assertFalse( $result['successful'] );
		self::assertSame( 'source_changed', $result['code'] );
		self::assertSame( array(), $result['data'] );
		self::assertSame( 2, $tracking->status_reads );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_managed_candidate_inspection_recomputes_relationship_from_the_fresh_installed_version(): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_inspection       = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example-plugin', '1.2.0', 'https://example.test/releases/v1.2.0', 'v1.2.0', '1.2.0', 'newer' );
		$tracking->after_candidate_inspection = static function () use ( $tracking ): void {
			$tracking->set_status( ReleaseManagementFixture::status( 'release_asset', installed_version: '1.2.0' ) );
		};
		$result                               = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate' ) + array(
				'release_id'  => '42',
				'release_tag' => 'v1.2.0',
			)
		);

		self::assertTrue( $result['successful'] );
		self::assertSame( '1.2.0', $result['data']['installed_version'] );
		self::assertSame( 'same', $result['data']['version_relationship'] );
		self::assertSame( 1, $tracking->status_reads );
	}

	public function test_managed_browser_links_to_the_wordpress_screen_only_when_accessible(): void {
		$plugin_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ) );
		$theme_controls  = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'theme' ) ) );
		$plugin_package  = new PackageProjection( 'release_asset' );
		$theme_package   = new PackageProjection( 'release_asset', 'theme' );
		$named_package   = function ( string $type, string $display_name ): PackageDisplayProjection {
			$base = new PackageProjection( 'release_asset', $type );

			return $this->createConfiguredStub(
				PackageDisplayProjection::class,
				array(
					'type'              => $base->type(),
					'identifier'        => $base->identifier(),
					'display_name'      => $display_name,
					'source'            => $base->source(),
					'settings_url'      => $base->settings_url(),
					'source_revision'   => $base->source_revision(),
					'provider_code'     => $base->provider_code(),
					'subdirectory'      => $base->subdirectory(),
					'branch'            => 'main',
					'deployment_policy' => $base->deployment_policy(),
				)
			);
		};

		$html = $this->render_section( $plugin_controls, $plugin_package );
		self::assert_omits_all( $html, array( 'data-ran-booster-managed-release-native-update>', 'data-ran-booster-managed-release-native-update-url=' ) );

		$special_name    = 'Acme & Sons + More #1';
		$special_encoded = rawurlencode( $special_name );
		foreach ( array(
			'default plugin' => array( $plugin_controls, $plugin_package, 'https://example.test/wp-admin/plugins.php?s=Example%20Plugin' ),
			'default theme'  => array( $theme_controls, $theme_package, 'https://example.test/wp-admin/themes.php?search=Example%20Theme' ),
			'special plugin' => array( $plugin_controls, $named_package( 'plugin', $special_name ), 'https://example.test/wp-admin/plugins.php?s=' . $special_encoded ),
			'special theme'  => array( $theme_controls, $named_package( 'theme', $special_name ), 'https://example.test/wp-admin/themes.php?search=' . $special_encoded ),
			'blank plugin'   => array( $plugin_controls, $named_package( 'plugin', '   ' ), 'https://example.test/wp-admin/plugins.php' ),
			'blank theme'    => array( $theme_controls, $named_package( 'theme', '' ), 'https://example.test/wp-admin/themes.php' ),
		) as $label => list( $controls, $package, $expected_url ) ) {
			self::assertStringContainsString(
				'data-ran-booster-managed-release-wordpress-url="' . $expected_url . '"',
				$this->render_section( $controls, $package ),
				$label
			);
		}

		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		self::assertStringContainsString(
			'data-ran-booster-managed-release-wordpress-url="https://example.test/wp-admin/network/plugins.php?s=Example%20Plugin"',
			$this->render_section( $plugin_controls, $plugin_package )
		);
		self::assertStringContainsString(
			'data-ran-booster-managed-release-wordpress-url="https://example.test/wp-admin/network/themes.php?s=Example%20Theme"',
			$this->render_section( $theme_controls, $theme_package )
		);
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'manage_network_plugins' );
		self::assertStringContainsString(
			'data-ran-booster-managed-release-wordpress-url=""',
			$this->render_section( $plugin_controls, $plugin_package )
		);
	}

	/** @return iterable<string, array{string, string, string, string, list<string>}> */
	public static function native_update_routes(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php', 'plugins.php?action=update-selected', 'bulk-plugins', array( 'activate_plugins', 'update_plugins' ) );
		yield 'theme' => array( 'theme', 'example-theme', 'update.php?action=upgrade-theme', 'upgrade-theme_example-theme', array( 'update_themes' ) );
	}

	/** @param list<string> $required_capabilities */
	#[DataProvider( 'native_update_routes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_update_renders_an_authorized_target_and_nonce_without_picker_activity( string $type, string $identifier, string $route, string $nonce_action, array $required_capabilities ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		self::set_site_offer( $type, $identifier, '2.0', 'identity-bound-offer' );
		$status   = ReleaseManagementFixture::status( 'release_asset', $type, update_available: true );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$controls = ReleaseManagementFixture::controls( $tracking );

		$html = $this->render_source_actions( $controls, $type, $identifier );
		self::assert_contains_all(
			$html,
			array(
				'href="https://example.test/wp-admin/' . $route,
				'_wpnonce=nonce-for-' . $nonce_action,
				'>Update to 2.0</a>',
				'data-ran-booster-managed-release-review',
			)
		);
		self::assertStringContainsString( ( 'plugin' === $type ? 'plugins' : 'theme' ) . '=' . $identifier, rawurldecode( $html ) );
		self::assertSame( array(), $tracking->calls );

		foreach ( $required_capabilities as $capability ) {
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( $capability );
			self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier ), $capability );
		}
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier, 4 ) );

		$package = new PackageProjection( 'release_asset', $type );
		foreach (
			array(
				static fn (): bool => true,
				static fn (): bool => throw new RuntimeException( 'Policy unavailable.' ),
			) as $policy
		) {
			$blocked = ReleaseManagementFixture::controls( $tracking, updates_forced_off: $policy );
			self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $blocked, $type, $identifier ) );
			self::assertStringNotContainsString( 'version 2.0 is available.', $this->render_section( $blocked, $package ) );
		}
		self::clear_site_offers();
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier ) );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function native_update_repository_blocks(): iterable {
		foreach ( self::package_types() as $coordinates ) {
			list( $type, $identifier ) = $coordinates;
			foreach (
				array(
					'release_repository_conflict'     => 'Another managed package already uses this repository.',
					'repository_release_owner_exists' => 'Another managed package already uses this repository.',
					'repository_source_unavailable'   => 'Repository storage could not be read for this package.',
				) as $failure_code => $heading
			) {
				yield $type . ' ' . $failure_code => array( $type, $identifier, $failure_code, $heading );
			}
		}
	}

	#[DataProvider( 'native_update_repository_blocks' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_repository_block_suppresses_cached_offer_in_package_operations_and_release_track( string $type, string $identifier, string $failure_code, string $heading ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		self::set_site_offer( $type, $identifier, '2.0', 'identity-bound-offer' );
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: $failure_code, update_available: true ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'release_asset', $type );

		self::assertSame( '2.0', \RAN\WordPress\ManagedReleaseTargetRegistrar::cached_offer_version( $type, $identifier, '1.0.0' ) );

		$pane = $this->render_section( $controls, $package );
		self::assertStringContainsString( $heading, $pane );
		self::assertStringNotContainsString( 'version 2.0 is available.', $pane );

		$action = $this->render_source_actions( $controls, $type, $identifier, $package->source_revision() );
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $action );
		self::assert_contains_all( $action, array( 'aria-disabled="true"', 'data-ran-booster-review-available="0"' ) );
		self::assertSame( array(), $tracking->calls );
	}

	public function test_unsupported_provider_disables_branch_transition_but_preserves_release_recovery(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( eligibility_code: ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER ) )
		);
		$choices  = array(
			'release_asset' => array(
				'heading'     => 'Unavailable',
				'description' => 'Unavailable.',
				'url'         => '',
				'disabled'    => false,
			),
		);
		$url      = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$branch   = $controls->filter_source_choices( $choices, 'edit', 'plugin', new PackageProjection(), $url );
		$release  = $controls->filter_source_choices( $choices, 'edit', 'plugin', new PackageProjection( 'release_asset' ), $url );

		self::assertTrue( $branch['release_asset']['disabled'] );
		self::assertStringContainsString( 'not available', $branch['release_asset']['description'] );
		self::assertFalse( $release['release_asset']['disabled'] );
	}

	public function test_missing_transition_nonce_disables_the_published_release_action_at_the_top(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->throw_on_nonce = true;
		$html                     = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection(), 'release_asset' );

		self::assert_contains_all(
			$html,
			array(
				'form="ran-booster-release-track-form" data-ran-booster-use-releases data-ran-booster-use-releases-ready="false" aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason"',
				'Published releases cannot be selected because source transition controls are temporarily unavailable.',
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
			)
		);
	}

	public function test_overwritten_post_global_and_unknown_operations_fail_before_release_mutation(): void {
		$tracking      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls      = ReleaseManagementFixture::controls( $tracking );
		$original_post = $GLOBALS['_POST'] ?? array();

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
		self::assert_throws(
			UnhandledMatchError::class,
			static fn () => ( new ReleaseTrackingOperations( $tracking ) )->execute( 'unknown', 'plugin', 'example/example.php', 3, 'stable', 'nonce' ),
			'Unknown operations must not execute a release mutation.'
		);
		self::assertSame( array(), $tracking->calls );
	}

	public function test_every_mutation_forwards_exact_authority_revision_channel_and_nonce(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls = ReleaseManagementFixture::controls( $tracking );

		foreach ( array(
			'enable'           => array(
				'release_channel' => 'stable',
				'confirm_switch'  => '1',
			),
			'change_channel'   => array( 'release_channel' => 'prerelease' ),
			'refresh'          => array( 'return_to_settings' => '1' ),
			'return_to_branch' => array( 'confirm_return' => '1' ),
		) as $operation => $extra ) {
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
				array(
					'enable',
					'plugin',
					'example/example.php',
					3,
					'stable',
					'',
					'',
					array(
						'confirmation'      => array(
							'artifact_identity' => 'asset-2.0.0',
							'artifact_sha256'   => hash( 'sha256', '2.0.0' ),
							'installed_version' => '1.0.0',
						),
						'identity'          => 'rel-2.0.0',
						'tag'               => 'v2.0.0',
						'version'           => '2.0.0',
						'installed_version' => '1.0.0',
					),
				),
				array( 'change_channel', 'plugin', 'example/example.php', 3, 'prerelease' ),
				array( 'refresh', 'plugin', 'example/example.php', 3 ),
				array( 'return_to_branch', 'plugin', 'example/example.php', 3 ),
			),
			$tracking->calls
		);
	}

	public function test_multisite_return_url_and_hx_location_origin_relative_contract(): void {
		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		$multisite_url = ReleaseManagementFixture::controls()->process_admin_post_request( 'enable', array( 'release_channel' => 'stable' ) + $this->request( 'enable' ) );
		self::assertStringStartsWith( 'https://example.test/wp-admin/network/admin.php?', $multisite_url );
		self::assertSame( 'example/example.php', $this->query_of( $multisite_url )['package'] ?? null );
		unset( $GLOBALS['ran_booster_release_management_test_multisite'] );

		$request  = array( 'release_channel' => 'prerelease' ) + $this->request( 'change_channel' );
		$_POST    = $request;
		$location = $this->capture_hx_location( static fn () => ReleaseManagementFixture::controls()->handle_change_channel() );
		self::assertStringStartsWith( '/wp-admin/', (string) ( $location['path'] ?? '' ) );
		self::assertStringNotContainsString( 'https://example.test', (string) ( $location['path'] ?? '' ) );

		$_POST = $request;
		self::assert_throws( RuntimeException::class, static fn () => ReleaseManagementFixture::controls()->handle_change_channel(), 'Expected the native redirect to stop execution.', 'native-redirect' );
		self::assertStringStartsWith( 'https://example.test/wp-admin/', (string) $GLOBALS['ran_booster_release_management_test_redirect'] );
	}

	public function test_expired_admin_post_nonce_returns_htmx_session_expiry_after_capability_check(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) ) );
		$request  = array( '_wpnonce' => 'expired-nonce' ) + $this->request( 'refresh' );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		// Capability refusal still wins over an expired nonce on HTMX requests.
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', $this->query_of( $controls->process_admin_post_request( 'refresh', $request ) )['ran_booster_release_result'] ?? null );

		// With capability held, an expired HTMX request emits the scoped 422 session-expiry notice.
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		$captured = HtmxResponseCapture::capture( static fn () => $controls->process_admin_post_request( 'refresh', $request ) );
		self::assertTrue( $captured->terminated, 'Expected expired HTMX release admin-post nonce to trigger scoped refusal.' );
		self::assertSame( 422, $captured->status );
		self::assertSame( '#ran-booster-package-mutation-error', $captured->header( 'HX-Retarget' ) );
		self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );

		// Native non-HTMX submission retains its invalid_request redirect.
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		self::assertSame( 'invalid_request', $this->query_of( $controls->process_admin_post_request( 'refresh', $request ) )['ran_booster_release_result'] ?? null );
	}

	public function test_invalid_nonce_revision_and_capability_fail_before_mutation(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls = ReleaseManagementFixture::controls( $tracking );

		$controls->process_admin_post_request( 'enable', array( '_wpnonce' => 'wrong' ) + $this->request( 'enable' ) );
		$controls->process_admin_post_request( 'enable', array( 'expected_source_revision' => '0' ) + $this->request( 'enable' ) );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		$controls->process_admin_post_request( 'enable', $this->request( 'enable' ) );

		self::assertSame( array(), $tracking->calls );
	}

	/** @return array<string, array{string, string, bool, string, string}> */
	public static function confirmed_flash_operations(): array {
		return array(
			'refresh current'  => array( 'refresh', 'release_asset', false, 'release_check_current', 'Release check complete. No newer eligible release was found.' ),
			'refresh update'   => array( 'refresh', 'release_asset', true, 'release_check_update', 'Release check complete.' ),
			'change track'     => array( 'change_channel', 'branch', false, 'release_channel_changed', 'Release track changed. The installed package was not changed and Automatic was reset to Manual.' ),
			'return to branch' => array( 'return_to_branch', 'release_asset', false, 'branch_restored', 'Switched to Branch. The chosen branch build was installed and Updates are set to Manual.' ),
		);
	}

	#[DataProvider( 'confirmed_flash_operations' )]
	public function test_confirmed_release_operations_travel_as_flash_while_failures_stay_inline( string $operation, string $source, bool $update_available, string $expected_code, string $expected_copy ): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $source, update_available: $update_available ) );
		$controls                             = ReleaseManagementFixture::controls( $tracking );
		$extra                                = match ( $operation ) {
			'change_channel'   => array( 'release_channel' => 'stable' ),
			'return_to_branch' => array( 'confirm_return' => '1' ),
			default            => array(),
		};

		$url = $controls->process_admin_post_request( $operation, $extra + $this->request( $operation ) );
		self::assertStringNotContainsString( 'ran_booster_release_', $url );
		self::assertSame( array( $expected_code ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] );
		$flash = self::render_flash();
		self::assert_contains_all( $flash, array( 'data-feedback-key="' . $expected_code . '"', $expected_copy ) );
		if ( 'refresh' === $operation && ! $update_available ) {
			self::assertSame( '', $this->render_controls_notice( $controls ) );
			self::assertSame( 2, $tracking->status_reads );
		} elseif ( 'refresh' === $operation ) {
			self::assertStringNotContainsString( 'No newer eligible release', $flash );
		} else {
			self::assertSame( $expected_copy, FeedbackFlash::release_operation_success( $expected_code ) );
		}

		// Failed or unchecked operations never enqueue a flash.
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$unchecked_controls                   = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) ) );
		self::assertStringContainsString( 'ran_booster_release_result=refresh_unchecked', $unchecked_controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );
		self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $unchecked_controls->process_admin_post_request( 'enable', array( '_wpnonce' => 'wrong' ) + $this->request( 'enable' ) ) );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
	}

	/** @return array<string, array{string, string, string}> */
	public static function switch_landings(): array {
		return array(
			'committed: read back on Releases'     => array( 'release_asset', 'Switched to releases. Version 1.0.0 is installed.', 'Booster hasn&#039;t confirmed' ),
			'refused or not yet committed: Branch' => array( 'branch', 'Booster hasn&#039;t confirmed the switch yet.', 'Switched to releases.' ),
		);
	}

	#[DataProvider( 'switch_landings' )]
	public function test_the_page_after_a_switch_says_enabled_only_when_it_reads_the_package_on_releases( string $source, string $shown, string $absent ): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$controls                             = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $source, channel: 'stable', revision: 'release_asset' === $source ? 4 : 3 ) ) );
		$url                                  = $controls->process_admin_post_request(
			'enable',
			array(
				'release_channel' => 'stable',
				'confirm_switch'  => '1',
			) + $this->request( 'enable' )
		);

		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
		self::assertStringContainsString( 'ran_booster_release_result=release_enabled', $url );
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $url );
		$_GET            = $this->query_of( $url );
		$_GET['page']    = 'ran-booster-plugins';
		$_GET['package'] = 'example/example.php';
		$top_notice      = $this->render_controls_notice( $controls );
		self::assertStringContainsString( $shown, $top_notice );
		self::assertStringNotContainsString( $absent, $top_notice );
		if ( 'release_asset' === $source ) {
			self::assert_contains_all( $top_notice, array( 'data-ran-booster-feedback', 'data-feedback-key="release_enabled" data-intent="success" role="status">' . $shown ) );
		} else {
			self::assertStringNotContainsString( 'data-feedback-key="release_enabled"', $top_notice );
			self::assertStringContainsString( 'notice-warning', $top_notice );
		}
		self::assertStringNotContainsString( $shown, $this->render_section( $controls, new PackageProjection( $source ) ) );
	}

	public function test_signed_redirect_rejects_tampered_detail_and_reason_and_enforces_dto_and_query_bounds(): void {
		$this->render_enable_failure( 'package_asset_missing', $detail_url, 'v0.4.0' );
		$signed_detail = $this->query_of( $detail_url );
		$this->render_enable_failure( 'package_asset_missing', $reason_only_url );
		$reason_only = $this->query_of( $reason_only_url );
		$this->render_enable_failure( 'release_incompatible', $reason_url );
		$signed_reason = $this->query_of( $reason_url );
		$this->render_enable_failure( '', $plain_url );
		$plain = $this->query_of( $plain_url );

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
			$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );
			self::assert_omits_all( $html, array( 'v9.9.9', 'has no .zip package asset', 'v0.4.', 'Booster could not confirm an eligible published release', 'single package ZIP asset', 'No published release was found' ), $name );
		}
		$_GET = array();

		// Allowed detail characters survive WordPress add_query_arg + wp_safe_redirect sanitization unchanged.
		foreach ( range( 0x20, 0x7E ) as $ordinal ) {
			$value    = 'a' . chr( $ordinal ) . 'b';
			$location = str_replace( ' ', '%20', 'https://example.test/wp-admin/admin.php?k=' . $value );
			$location = (string) preg_replace( '/[^a-z0-9-~+_.?#=!&;,\/:%@$\|*\'()\[\]\\\\x80-\\xff]/i', '', $location );
			$parsed   = $this->query_of( $location );
			if ( '' !== ReleaseTrackingPreflight::detail( $value ) ) {
				self::assertSame( $value, $parsed['k'] ?? null, 'Allowed char ' . chr( $ordinal ) . ' must survive redirect.' );
			}
		}
		foreach ( array( 'v1.0.0+build.1', 'a&b', 'a#b', 'a%b', 'a"b', '<b>v1</b>', 'a=b', 'a;b', "a'b", 'a$b' ) as $unsafe ) {
			self::assertSame( '', ReleaseTrackingPreflight::detail( $unsafe ), $unsafe );
		}

		// DTO bounds: unsafe detail and non-allowlisted reason are rejected by ReleaseTrackingResult::failed().
		foreach ( array( str_repeat( 'a', 121 ), "v1\n", "v1\u{200B}", 'vé' ) as $detail ) {
			self::assert_throws( InvalidArgumentException::class, static fn () => ReleaseTrackingResult::failed( 'release_unavailable', 'Failed.', 'package_asset_missing', $detail ), 'Unsafe detail accepted.' );
		}
		self::assertSame( 'v0.4.0', ReleaseTrackingResult::failed( 'release_unavailable', 'Failed.', 'package_asset_missing', 'v0.4.0' )->detail() );
		self::assert_throws( InvalidArgumentException::class, static fn () => ReleaseTrackingResult::failed( 'release_unavailable', 'Failed.', 'not_a_reason' ), 'Unknown reason accepted.' );

		// Legacy payload compatibility: absent reason/detail keeps the original nonce action hash.
		$controls = ReleaseManagementFixture::controls();
		$method   = new ReflectionMethod( $controls, 'result_nonce_action' );
		$original = 'ran-booster-result-' . hash( 'sha256', (string) wp_json_encode( array( 'release_enabled', true, 'plugin', 'example/example.php', 'stable' ) ) );
		self::assertSame( $original, $method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable' ) );
		self::assertNotSame( $original, $method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable', '', 'v1' ) );
		self::assertNotSame(
			$method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable', 'package_asset_missing' ),
			$method->invoke( $controls, 'release_enabled', true, 'plugin', 'example/example.php', 'stable', 'package_asset_missing', 'v1' )
		);
	}

	public function test_switch_preflight_ajax_returns_versions_and_enforces_policy_and_authority(): void {
		$preflight_request = fn ( string $channel = 'stable', string $nonce_override = '' ): array => ( '' !== $nonce_override ? array( '_wpnonce' => $nonce_override ) : array() ) + $this->managed_request( 'preflight', $channel );

		foreach ( array(
			'newer' => '2.0.0',
			'same'  => '1.0.0',
			'older' => '0.9.0',
		) as $relationship => $version ) {
			$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
			$tracking->candidate_list = $this->switch_candidates( $version );
			$response                 = ReleaseManagementFixture::controls( $tracking )->process_switch_preflight_request( $preflight_request( 'prerelease' ) );

			self::assertTrue( $response['successful'], $relationship );
			self::assertSame( 'ready', $response['code'] );
			self::assertSame( '1.0.0', $response['data']['installed_version'] );
			self::assertSame( $version, $response['data']['release_version'] );
			self::assertSame( 'rel-' . $version, $response['data']['release_identity'] );
			self::assertSame( 'v' . $version, $response['data']['release_tag'] );
			self::assertSame( $relationship, $response['data']['version_relationship'] );
			self::assertSame( 'prerelease', $response['data']['channel'] );
			self::assertNotEmpty( $response['data']['confirmed_release_nonce'] );
		}

		$unavailable          = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$unavailable_controls = ReleaseManagementFixture::controls( $unavailable );
		self::assertSame( 'unable_to_check', $unavailable_controls->process_switch_preflight_request( $preflight_request() )['code'] );
		$unavailable->anonymous_rate_limit_provider = 'github';
		$rate_limit                                 = $unavailable_controls->process_switch_preflight_request( $preflight_request() );
		self::assertSame( 'lookup_rate_limited', $rate_limit['code'] );
		self::assertSame( 'Or choose a dedicated lookup credential in provider settings.', $rate_limit['data']['message_suffix'] );
		self::assertArrayNotHasKey( 'rate_limit', $rate_limit['data'] );
		$unavailable->anonymous_rate_limit_provider = null;
		$unavailable->lookup_rate_limited           = true;
		$unavailable->lookup_rate_limit             = array(
			'provider' => 'GitHub',
			'retry_at' => time() + 3540,
		);
		$rate_limit                                 = $unavailable_controls->process_switch_preflight_request( $preflight_request() );
		self::assertSame( 'rate_limited', $rate_limit['code'] );
		self::assertSame( $unavailable->lookup_rate_limit, $rate_limit['data']['rate_limit'] );
		self::assertArrayNotHasKey( 'message_suffix', $rate_limit['data'] );

		// Invalid nonce, missing capability, disabled policy, forced off, and no releases.
		$controls = ReleaseManagementFixture::controls();
		self::assertSame( 'invalid_request', $controls->process_switch_preflight_request( $preflight_request( 'stable', 'wrong' ) )['code'] );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', $controls->process_switch_preflight_request( $preflight_request() )['code'] );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		self::assertSame(
			'policy_disabled',
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ) ) )
				->process_switch_preflight_request( $preflight_request() )['code']
		);
		self::assertSame(
			'policy_forced_off',
			ReleaseManagementFixture::controls( updates_forced_off: static fn (): bool => true )
				->process_switch_preflight_request( $preflight_request() )['code']
		);
		$no_releases_tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$no_releases_tracking->candidate_list = new RepositoryReleaseCandidateList( array() );
		self::assertSame( 'release_unavailable', ReleaseManagementFixture::controls( $no_releases_tracking )->process_switch_preflight_request( $preflight_request() )['code'] );
	}

	public function test_both_switch_choosers_offer_a_bound_release_when_the_newer_asset_is_unverified(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$bound                    = $this->switch_candidates( '1.1.0' )->candidates[0];
		$unbound                  = new RepositoryReleaseCandidate( 'rel-1.2', 'v1.2.0', '1.2.0', false, '2026-06-02T00:00:00Z', array( 'one.zip' ) );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array( $unbound, $bound ) );
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$response                 = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
		self::assertTrue( $response['successful'] );
		self::assertSame( 'rel-1.1.0', $response['data']['release_identity'] );
		self::assertStringContainsString( 'Release 1.2.0 was skipped.', $response['data']['fallback_message'] );
		self::assertStringNotContainsString( 'digest', $response['data']['fallback_message'] );

		$_GET            = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
		$_GET['page']    = 'ran-booster-plugins';
		$_GET['package'] = 'example/example.php';
		$html            = $this->render_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
		self::assert_contains_all( $html, array( 'name="confirmed_release_version" value="1.1.0"', $response['data']['fallback_message'] ) );
		self::assertSame( array( 'list_candidates', 'list_candidates' ), array_column( $tracking->calls, 0 ) );
	}

	public function test_chooser_skips_metadata_incompatible_zip_count_without_inspecting_and_preserves_selected_identity(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$current                  = $this->switch_candidates( '1.0.0' )->candidates[0];
		$ambiguous                = new RepositoryReleaseCandidate( 'rel-2', 'v2.0', '2.0', false, '2026-06-02T00:00:00Z', array( 'one.zip', 'two.zip' ) );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array( $ambiguous, $current ) );
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$request                  = array( 'release_channel' => 'stable' ) + $this->request( 'enable' );
		$response                 = $controls->process_switch_preflight_request( array( '_wpnonce' => 'nonce-for-release-tracking-preflight-plugin-example/example.php-3-stable' ) + $request );
		self::assertTrue( $response['successful'] );
		$data = $response['data'];
		self::assertSame( 'rel-1.0.0', $data['release_identity'] );
		self::assertArrayNotHasKey( 'matching_release', $data );

		$tracking->candidate_list = $this->switch_candidates( '2.0.0', '1.0.0' );
		foreach ( array( 'identity', 'tag', 'version' ) as $field ) {
			$request[ 'confirmed_release_' . $field ] = $data[ 'release_' . $field ];
		}
		$request = array_merge(
			$request,
			array(
				'artifact_identity'           => $data['artifact_identity'],
				'artifact_sha256'             => $data['artifact_sha256'],
				'confirmed_release_nonce'     => $data['confirmed_release_nonce'],
				'confirmed_installed_version' => $data['confirmed_installed_version'],
				'confirm_switch'              => '1',
				'switch_release_choice'       => 'installed',
			)
		);
		$controls->process_admin_post_request( 'enable', $request );
		self::assertSame( array( 'list_candidates', 'enable' ), array_column( $tracking->calls, 0 ) );
		self::assertSame( 'rel-1.0.0', $tracking->calls[1][7]['identity'] );
	}

	/** @return array<string, array{string, string}> */
	public static function native_chooser_blockers(): array {
		return array(
			'policy read failed' => array( 'policy-error', 'Published releases could not be checked.' ),
			'policy forced off'  => array( 'forced-off', 'Updates are turned off by this site' ),
			'policy disabled'    => array( 'disabled', 'Updates are disabled for this package.' ),
			'status read failed' => array( 'status-error', 'Published releases could not be checked.' ),
			'permission revoked' => array( 'forbidden', 'You are not authorized' ),
			'unresolved attempt' => array( 'unresolved-attempt', 'Another deployment is still running or needs attention. No package was installed.' ),
			'attempt read error' => array( 'attempt-error', 'Published releases could not be checked.' ),
		);
	}

	#[DataProvider( 'native_chooser_blockers' )]
	public function test_native_switch_explains_blockers_before_listing( string $blocker, string $expected ): void {
		self::load_release_version();
		$tracking                              = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( deployment_policy: 'disabled' === $blocker ? 'disabled' : 'manual' ) );
		$tracking->unresolved_attempt          = 'unresolved-attempt' === $blocker;
		$tracking->throw_on_unresolved_attempt = 'attempt-error' === $blocker;
		$controls                              = ReleaseManagementFixture::controls(
			$tracking,
			updates_forced_off: static fn (): bool => 'policy-error' === $blocker ? throw new RuntimeException( 'Policy read failed.' ) : 'forced-off' === $blocker
		);
		$_GET                                  = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
		$tracking->throw_on_status             = 'status-error' === $blocker;
		if ( 'forbidden' === $blocker ) {
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		}
		$html = $this->render_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
		self::assertStringContainsString( $expected, $html );
		self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', $html );
		self::assertSame( array(), $tracking->calls );

		if ( in_array( $blocker, array( 'unresolved-attempt', 'attempt-error' ), true ) ) {
			$ajax = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
			self::assertFalse( $ajax['successful'] );
			self::assertSame( 'unresolved-attempt' === $blocker ? 'operation_in_progress' : 'unable_to_check', $ajax['code'] );
			self::assertSame( array(), $tracking->calls );
		}
	}

	public function test_native_preview_requires_the_original_adoption_and_installed_version(): void {
		foreach ( array( 'adoption', 'installed_version' ) as $change ) {
			$tracking        = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
			$controls        = ReleaseManagementFixture::controls( $tracking );
			$_GET            = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
			$_GET['page']    = 'ran-booster-plugins';
			$_GET['package'] = 'example/example.php';
			if ( 'adoption' === $change ) {
				$tracking->adoption_scope = '-new-adoption';
			} else {
				$tracking->set_status( ReleaseManagementFixture::status( installed_version: '1.0.1' ) );
			}
			$html = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection( 'branch' ), 'release_asset' );
			self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', $html, $change );
			self::assertSame( array(), $tracking->calls, $change );
		}
	}

	public function test_switch_chooser_uses_the_updater_release_order(): void {
		self::load_release_version();
		foreach ( self::managed_picker_relationships() as $case => list( $installed, $candidate, $expected ) ) {
			$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( installed_version: $installed ) );
			$tracking->candidate_list = new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '42', 'v' . $candidate, $candidate, false, '2026-06-01T00:00:00Z', array( 'plugin.zip' ), 'asset-42', hash( 'sha256', $candidate ) ) )
			);
			$controls                 = ReleaseManagementFixture::controls( $tracking );
			$response                 = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
			$_GET                     = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
			$_GET['page']             = 'ran-booster-plugins';
			$_GET['package']          = 'example/example.php';
			$html                     = $this->render_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
			if ( 'invalid' === $expected ) {
				self::assertFalse( $response['successful'], $case );
				self::assertSame( 'version_comparison_unavailable', $response['code'], $case );
				self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', $html, $case );
			} else {
				self::assertSame( $expected, $response['data']['version_relationship'], $case );
				self::assertStringContainsString( 'data-ran-booster-switch-confirmation', $html, $case );
			}
			self::assertSame( array( 'list_candidates', 'list_candidates' ), array_column( $tracking->calls, 0 ), $case );
		}
	}

	public function test_native_switch_submits_one_exact_signed_choice_and_refuses_tampering(): void {
		foreach ( array(
			'installed' => array( '1.0.0', 'Install the 1.0.0 release' ),
			'latest'    => array( '2.0.0', 'Upgrade to 2.0.0 (latest)' ),
			'older'     => array( '0.9.0', 'Install 0.9.0 (latest)' ),
		) as $choice => list( $version, $button ) ) {
			$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
			$tracking->candidate_list = 'older' === $choice ? $this->switch_candidates( $version ) : $this->switch_candidates( '1.0.0', '2.0.0' );
			$controls                 = ReleaseManagementFixture::controls( $tracking );
			$_GET                     = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
			$_GET['page']             = 'ran-booster-plugins';
			$_GET['package']          = 'example/example.php';
			$html                     = $this->render_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
			$dom                      = new DOMDocument();
			$dom->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new DOMXPath( $dom );
			$forms = $xpath->query( '//div[@data-ran-booster-switch-confirmation]//form' );
			self::assertNotFalse( $forms );
			self::assertCount( 'older' === $choice ? 1 : 2, $forms );
			$consent = $xpath->query( '//div[@data-ran-booster-switch-confirmation]//input[@type="checkbox" and @name="confirm_older_release" and @required]' );
			self::assertNotFalse( $consent );
			self::assertCount( 'older' === $choice ? 1 : 0, $consent );
			$gates = $xpath->query( '//div[@data-ran-booster-switch-confirmation]//input[@type="checkbox" and @required and @data-ran-booster-switch-consent]' );
			self::assertNotFalse( $gates );
			self::assertCount( $forms->length, $gates );

			$submitted = $xpath->query( '//div[@data-ran-booster-switch-confirmation]//form[.//button[normalize-space(.)="' . $button . '"]]' );
			self::assertNotFalse( $submitted );
			self::assertCount( 1, $submitted );
			$form = $submitted->item( 0 );
			self::assertInstanceOf( DOMElement::class, $form );
			$fields = $xpath->query( './/input', $form );
			self::assertNotFalse( $fields );
			$request = array();
			foreach ( $fields as $field ) {
				if ( $field instanceof DOMElement && 'checkbox' !== $field->getAttribute( 'type' ) ) {
					$request[ $field->getAttribute( 'name' ) ] = $field->getAttribute( 'value' );
				}
			}
			foreach ( array( 'artifact_identity', 'artifact_sha256', 'confirmed_release_identity', 'confirmed_release_tag', 'confirmed_release_version', 'confirmed_release_nonce', 'confirmed_installed_version', 'confirmed_release_older', 'release_channel', 'expected_source_revision' ) as $key ) {
				$controls->process_admin_post_request( 'enable', array( $key => 'changed' ) + $request );
			}
			$GLOBALS['ran_booster_release_management_test_nonce_age'] = 2;
			if ( 'older' === $choice ) {
				$controls->process_admin_post_request( 'enable', $request );
				$checkbox = $consent->item( 0 );
				self::assertInstanceOf( DOMElement::class, $checkbox );
				$request[ $checkbox->getAttribute( 'name' ) ] = $checkbox->getAttribute( 'value' );
			}
			self::assertSame( array( 'list_candidates' ), array_column( $tracking->calls, 0 ) );
			$controls->process_admin_post_request( 'enable', $request );
			unset( $GLOBALS['ran_booster_release_management_test_nonce_age'] );
			self::assertSame( array( 'list_candidates', 'enable' ), array_column( $tracking->calls, 0 ) );
			self::assertSame(
				array(
					'confirmation'      => array(
						'artifact_identity' => 'asset-' . $version,
						'artifact_sha256'   => hash( 'sha256', $version ),
						'installed_version' => '1.0.0',
					),
					'identity'          => 'rel-' . $version,
					'tag'               => 'v' . $version,
					'version'           => $version,
					'installed_version' => '1.0.0',
				),
				$tracking->calls[1][7]
			);
			self::assertSame( 'older' === $choice ? 'rel-' . $version : '', $tracking->calls[1][5] );
		}
	}

	public function test_post_switch_top_of_page_outcomes_and_settled_states(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier              = 'theme' === $type ? 'example-theme' : 'example/example.php';
			$tracking                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', $type ) );
			$tracking->enable_result = ReleaseTrackingResult::failed( 'switch_refused', 'Install refused.' );
			$controls                = ReleaseManagementFixture::controls( $tracking );
			$url                     = $controls->process_admin_post_request(
				'enable',
				array(
					'expected_type'            => $type,
					'expected_identifier'      => $identifier,
					'expected_source_revision' => '3',
					'_wpnonce'                 => 'nonce-for-release-tracking-enable-' . $type . '-' . $identifier . '-3',
					'release_channel'          => 'stable',
					'confirm_switch'           => '1',
				) + $this->confirmed_release_fields( $type, $identifier, 'stable' )
			);
			self::assertStringContainsString( 'ran_booster_release_result=switch_refused', $url );
			self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $url );
			$_GET            = $this->query_of( $url );
			$_GET['page']    = 'theme' === $type ? 'ran-booster-themes' : 'ran-booster-plugins';
			$_GET['package'] = $identifier;
			self::assertStringContainsString( 'Install couldn&#039;t complete before any files changed. This ' . $type . ' is still on Branch, version 1.0.0. Choose Use releases to try again.', $this->render_controls_notice( $controls ) );
		}

		// A Releases row alone cannot turn an uncertain result into success; revision mismatch marks superseded.
		$confirm_enable                    = array(
			'release_channel' => 'stable',
			'confirm_switch'  => '1',
		) + $this->request( 'enable' );
		$uncertain_tracking                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$uncertain_tracking->enable_result = ReleaseTrackingResult::failed( 'management_state_uncertain', 'Uncertain.' );
		$uncertain_url                     = ReleaseManagementFixture::controls( $uncertain_tracking )->process_admin_post_request( 'enable', $confirm_enable );
		self::assertStringContainsString( 'ran_booster_release_result=switch_uncertain', $uncertain_url );

		$plugin_page       = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'example/example.php',
		);
		$_GET              = $this->query_of( $uncertain_url ) + $plugin_page;
		$released_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin', revision: 4 ) );
		$settled_released  = $this->render_controls_notice( ReleaseManagementFixture::controls( $released_tracking ) );
		self::assertStringContainsString( 'Booster hasn&#039;t confirmed the switch yet.', $settled_released );
		self::assertStringNotContainsString( 'Switched to releases.', $settled_released );

		$success_query = $this->query_of( ReleaseManagementFixture::controls()->process_admin_post_request( 'enable', $confirm_enable ) );
		self::assertSame( 'release_enabled', $success_query['ran_booster_release_result'] );
		self::assertSame( '3', $success_query['ran_booster_release_detail'] );
		$_GET = $success_query + $plugin_page;
		self::assertStringContainsString( 'Switched to releases. Version 1.0.0 is installed.', $this->render_controls_notice( ReleaseManagementFixture::controls( $released_tracking ) ) );
		$released_tracking->throw_on_status = true;
		self::assertStringContainsString( 'Booster hasn&#039;t confirmed the switch yet.', $this->render_controls_notice( ReleaseManagementFixture::controls( $released_tracking ) ) );
		$superseded_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin', revision: 6 ) ) );
		self::assertStringContainsString( 'This switch result no longer matches the current package settings.', $this->render_controls_notice( $superseded_controls ) );
		$_GET['ran_booster_release_detail'] = '5';
		self::assertStringNotContainsString( 'Switched to releases.', $this->render_controls_notice( $superseded_controls ) );

		$_GET             = $this->query_of( $uncertain_url ) + $plugin_page;
		$unconfirmed_html = $this->render_controls_notice( ReleaseManagementFixture::controls() );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=example/example.php">Reload this page</a>', rawurldecode( $unconfirmed_html ) );
	}

	public function test_hx_location_scroll_policy_for_switch_channel_and_list_or_edit_refresh(): void {
		$facade   = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls = ReleaseManagementFixture::controls( $facade );

		$_POST = array(
			'release_channel' => 'stable',
			'confirm_switch'  => '1',
		) + $this->request( 'enable' );
		self::assertSame( 'outerHTML show:window:top', $this->capture_hx_location( static fn () => ReleaseManagementFixture::controls()->handle_enable() )['swap'] ?? null );

		$_POST = array( 'release_channel' => 'prerelease' ) + $this->request( 'change_channel' );
		self::assertSame( 'outerHTML show:none', $this->capture_hx_location( static fn () => $controls->handle_change_channel() )['swap'] ?? null );

		$_POST                 = $this->request( 'refresh' );
		$list_success_location = $this->capture_hx_location( static fn () => $controls->handle_refresh() );
		self::assertSame( 'outerHTML show:none', $list_success_location['swap'] ?? null );
		self::assertSame( '#wpbody-content', $list_success_location['target'] ?? null );
		self::assertSame( '#wpbody-content', $list_success_location['select'] ?? null );
		self::assertStringContainsString( 'page=ran-booster-plugins', (string) ( $list_success_location['path'] ?? '' ) );
		self::assert_omits_all( (string) ( $list_success_location['path'] ?? '' ), array( 'package=', '#ran-booster-advanced-source-settings' ) );

		$facade->refresh_result = ReleaseTrackingResult::failed( 'refresh_failed', 'Published release information could not be refreshed.' );
		$_POST                  = $this->request( 'refresh' );
		$list_failure_location  = $this->capture_hx_location( static fn () => $controls->handle_refresh() );
		self::assertSame( 'outerHTML show:none', $list_failure_location['swap'] ?? null );
		self::assertStringContainsString( 'ran_booster_release_result=refresh_failed', (string) ( $list_failure_location['path'] ?? '' ) );
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', (string) ( $list_failure_location['path'] ?? '' ) );

		$_POST                 = $this->request( 'refresh' ) + array( 'return_to_settings' => '1' );
		$edit_refresh_location = $this->capture_hx_location( static fn () => $controls->handle_refresh() );
		self::assertSame( 'outerHTML show:none', $edit_refresh_location['swap'] ?? null );
		self::assert_contains_all( (string) ( $edit_refresh_location['path'] ?? '' ), array( 'package=example/example.php', '#ran-booster-advanced-source-settings' ) );
	}

	public function test_refresh_operations_only_report_completion_when_a_new_stored_check_succeeded(): void {
		// Unchecked status without stored check refuses completion; valid stored check succeeds.
		$unchecked = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) );
		$outcome   = ( new ReleaseTrackingOperations( $unchecked ) )->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_unchecked', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );

		$checked    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$operations = new ReleaseTrackingOperations( $checked, last_check: array( $checked, 'last_check' ) );
		$ok         = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'release_current', $ok['code'] );
		self::assertTrue( $ok['successful'] );

		// Reported success with no stored check logs one code-only line and refuses completion.
		$checked->refresh_stores = false;
		$entries                 = $this->capture_log_lines(
			function () use ( $operations ): void {
				self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );
			}
		);
		self::assertSame( array( '[ran-booster] release check not stored {"event":"release_check_unrecorded"}' ), $entries );

		// An unreadable earlier read or an earlier stored row never vouches for completion.
		$checked->last_check_answers = array(
			false,
			array(
				'id'         => 1,
				'status'     => 'succeeded',
				'reason'     => 'no_newer_candidate',
				'checked_at' => 1795000000,
			),
		);
		$stale_entries               = $this->capture_log_lines(
			function () use ( $operations ): void {
				self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );
			}
		);
		self::assertSame( array( '[ran-booster] release check not stored {"event":"release_check_unrecorded"}' ), $stale_entries );
		$checked->last_check_answers = array();
		$checked->store_check( 'succeeded', 'no_newer_candidate' );
		self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );

		// Stored failure overrides updater success; incomplete or unreadable store refuses completion.
		$checked->refresh_stores = array(
			'status' => 'failed',
			'reason' => 'rate_limited',
		);
		$failed                  = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_rate_limited', $failed['code'] );
		self::assertFalse( $failed['successful'] );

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
	}

	public function test_browser_listing_and_get_list_leave_the_stored_check_alone(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->store_check( 'failed', 'rate_limited' );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ) ) );
		$controls                 = ReleaseManagementFixture::controls( $tracking );

		$list = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates' ) );
		self::assertTrue( $list['successful'] );
		self::assertNotContains( 'refresh', array_column( $tracking->calls, 0 ) );
		self::assertSame( array( 'failed', 'rate_limited' ), array( $tracking->stored_checks[0]['status'], $tracking->stored_checks[0]['reason'] ) );

		$_GET = array(
			'ran_booster_release_list'        => 'stable',
			'_ran_booster_release_list_nonce' => array( 'stable' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 3, 'stable' ) ) ),
		);
		$html = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );
		$_GET = array();
		self::assertSame( array( 'list_candidates' ), array_values( array_unique( array_column( $tracking->calls, 0 ) ) ) );
		self::assertCount( 1, $tracking->stored_checks );
		self::assert_contains_all( $html, array( 'The Git provider rate-limited this lookup. Try again later.', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );
	}

	public function test_return_preflight_ajax_validates_inputs_and_signs_confirmation_payload(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ) );

		$valid = $controls->process_return_preflight_request( $this->return_preflight_request( 'release/2.x' ) );
		self::assertTrue( $valid['successful'] );
		self::assertSame( 'release/2.x', $valid['data']['branch'] );
		self::assertSame( 'abcdef1', $valid['data']['short_commit'] );
		self::assertSame( '1.2.0', $valid['data']['branch_version'] );
		self::assertSame( '1.0.0', $valid['data']['installed_version'] );
		self::assertSame( 'newer', $valid['data']['relationship'] );
		self::assertNotSame( '', $valid['data']['confirmed_return_nonce'] );
		self::assertNotSame( '', $valid['data']['return_nonce'] );

		self::assertSame( 'invalid_branch', $controls->process_return_preflight_request( $this->return_preflight_request( 'bad..branch' ) )['code'] );
		self::assertSame(
			'policy_disabled',
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) ) )
				->process_return_preflight_request( $this->return_preflight_request() )['code']
		);
	}

	public function test_return_branch_lookup_ajax_rejects_forbidden_user_wrong_nonces_and_blocked_policies(): void {
		$tracking     = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls     = ReleaseManagementFixture::controls( $tracking );
		$base_request = $this->return_preflight_request( 'develop' );

		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', $controls->process_return_branch_lookup_request( $base_request )['code'] );
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );

		foreach ( array(
			'wrong package' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'return_preflight', 'plugin', 'other/other.php', 3 ) ),
			'wrong purpose' => $this->nonce( 'return_to_branch' ),
		) as $label => $bad_nonce ) {
			$res = $controls->process_return_branch_lookup_request( array( '_wpnonce' => $bad_nonce ) + $base_request );
			self::assertFalse( $res['successful'], $label );
			self::assertSame( 'invalid_request', $res['code'], $label );
		}

		self::assertSame(
			'policy_disabled',
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) ) )
				->process_return_branch_lookup_request( $base_request )['code']
		);
		self::assertSame(
			'policy_forced_off',
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ), updates_forced_off: static fn (): bool => true )
				->process_return_branch_lookup_request( $base_request )['code']
		);
	}

	public function test_return_to_branch_post_rejects_tampering_and_enforces_older_branch_consent(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );

		// 1. Tampered confirmed_branch fails closed without executing.
		$tampered_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'confirm_return'   => '1',
				'confirmed_branch' => 'tampered-branch',
			) + $this->request( 'return_to_branch' )
		);
		self::assertStringContainsString( 'ran_booster_release_result=branch_selection_changed', $tampered_url );
		self::assertSame( array(), $tracking->calls );

		// 2. Older branch without confirm_older_branch=1 fails closed without executing.
		$older_missing = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'_wpnonce'                 => $this->nonce( 'return_to_branch' ),
			'confirm_return'           => '1',
		) + $this->confirmed_return_fields( 'plugin', 'example/example.php', 'legacy', branch_version: '0.8.0', older: true );
		self::assertStringContainsString( 'ran_booster_release_result=downgrade_blocked', $controls->process_admin_post_request( 'return_to_branch', $older_missing ) );
		self::assertSame( array(), $tracking->calls );

		// 3. Non-older branch WITH unexpected confirm_older_branch=1 fails closed.
		self::assertStringContainsString(
			'ran_booster_release_result=downgrade_blocked',
			$controls->process_admin_post_request(
				'return_to_branch',
				array(
					'confirm_return'       => '1',
					'confirm_older_branch' => '1',
				) + $this->request( 'return_to_branch' )
			)
		);
		self::assertSame( array(), $tracking->calls );

		// 4. Older branch WITH confirm_older_branch=1 succeeds and forwards allow_older=true.
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$ok_url                               = $controls->process_admin_post_request( 'return_to_branch', array( 'confirm_older_branch' => '1' ) + $older_missing );
		self::assertStringNotContainsString( 'ran_booster_release_', $ok_url );
		self::assertNotNull( $tracking->last_confirmed_return );
		self::assertSame( 'legacy', $tracking->last_confirmed_return['branch'] );
		self::assertTrue( $tracking->last_confirmed_return['allow_older'] );
	}

	public function test_return_to_branch_preflight_and_unconfirmed_post_fail_closed_when_updater_lock_is_occupied(): void {
		$original_wpdb = $GLOBALS['wpdb'] ?? null;
		try {
			foreach ( array( (string) time(), (string) ( time() - 7200 ) ) as $token ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns a wpdb double to prove occupied-lock refusal.
				$GLOBALS['wpdb'] = new class( $token ) {
					public string $options = 'wp_options';
					public function __construct( public string $lock_value ) {
					}
					public function prepare( string $query, mixed ...$args ): string {
						unset( $args );
						return $query;
					}
					public function query( string $query ): int {
						unset( $query );
						return 0;
					}
					public function get_var( string $query ): ?string {
						unset( $query );
						return '' === $this->lock_value ? null : $this->lock_value;
					}
					/** @return array{option_value: string}|object */
					public function get_row( string $query, string $output = 'OBJECT' ): array|object {
						unset( $query );
						$row = array( 'option_value' => $this->lock_value );
						return 'ARRAY_A' === $output ? $row : (object) $row;
					}
				};
				$tracking        = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
				$controls        = ReleaseManagementFixture::controls( $tracking );

				$post_url = $controls->process_admin_post_request(
					'return_to_branch',
					array(
						'expected_type'            => 'plugin',
						'expected_identifier'      => 'example/example.php',
						'expected_source_revision' => '3',
						'_wpnonce'                 => $this->nonce( 'return_to_branch' ),
					)
				);
				self::assertSame( 'lock_unavailable', $this->query_of( $post_url )['ran_booster_release_result'] ?? null );
				self::assertSame( array(), $tracking->calls );

				$ajax = $controls->process_return_preflight_request( $this->return_preflight_request() );
				self::assertFalse( $ajax['successful'] );
				self::assertSame( 'lock_unavailable', $ajax['code'] );
				self::assertSame( array(), $tracking->calls );
				self::assertSame( $token, $GLOBALS['wpdb']->lock_value );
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
			$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', revision: 4 ) );
			$tracking->after_refresh  = static function () use ( $activity ): void {
				ActivityStore::announce_after(
					static function () use ( $activity ): void {
						self::assertTrue( $activity->complete( 1, 'succeeded', 'no_newer_candidate' ) );
					}
				);
			};
			$events                   = new ArrayObject();
			$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $events ): void {
				$events->append( 'listener ' . $record['reason'] );
				throw new DomainException( 'Listener failure.' );
			};
			$check = static function () use ( $tracking, $events ): void {
				$outcome = ReleaseManagementFixture::controls( $tracking )->post_save_release_check( 'plugin', 'example/example.php', 4 );
				$events->append( 'outcome ' . ( is_array( $outcome ) ? $outcome['code'] : 'none' ) );
			};
			self::assert_throws( DomainException::class, static fn () => $screen_holds ? ActivityStore::announce_after( $check ) : $check(), 'The listener exception must reach the caller.' );
			$events->append( 'caller' );
			unset( $GLOBALS['ran_booster_activity_listeners'] );

			self::assertSame( $screen_holds ? array( 'outcome release_current', 'listener no_newer_candidate', 'caller' ) : array( 'listener no_newer_candidate', 'caller' ), $events->getArrayCopy() );
			self::assertCount( 1, $tracking->calls );
		}
	}

	public function test_post_save_release_check_refreshes_with_saved_revision_for_plugins_and_themes_and_skips_blocked_targets(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier = 'theme' === $type ? 'example-theme' : 'example/example.php';
			$tracking   = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', type: $type, revision: 4 ) );
			$controls   = ReleaseManagementFixture::controls( $tracking );

			$outcome = $controls->post_save_release_check( $type, $identifier, 4 );
			self::assertIsArray( $outcome );
			self::assertTrue( $outcome['successful'] );
			self::assertSame( 'release_current', $outcome['code'] );
			self::assertSame( array( array( 'refresh', $type, $identifier, 4 ) ), $tracking->calls );

			$stale = $controls->post_save_release_check( $type, $identifier, 3 );
			self::assertIsArray( $stale );
			self::assertFalse( $stale['successful'] );
			self::assertSame( 'refresh_failed', $stale['code'] );
			self::assertCount( 1, $tracking->calls );
		}

		foreach ( array(
			'unreadable status' => array( ReleaseManagementFixture::status( 'release_asset', revision: 4 ), true, 'refresh_failed' ),
			'storage blocker'   => array( ReleaseManagementFixture::status( 'release_asset', failure_code: 'repository_source_unavailable', revision: 4 ), false, 'repository_source_unavailable' ),
			'subdirectory'      => array( ReleaseManagementFixture::status( 'release_asset', eligibility_code: ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, revision: 4 ), false, 'subdirectory_not_supported' ),
		) as $label => list( $status, $throw_on_status, $expected_code ) ) {
			$tracking                  = new ReleaseTrackingFacadeDouble( $status );
			$tracking->throw_on_status = $throw_on_status;
			$outcome                   = ReleaseManagementFixture::controls( $tracking )->post_save_release_check( 'plugin', 'example/example.php', 4 );
			self::assertIsArray( $outcome, $label );
			self::assertFalse( $outcome['successful'], $label );
			self::assertSame( $expected_code, $outcome['code'], $label );
			self::assertSame( array(), $tracking->calls, $label );
		}
	}

	public function test_release_readiness_credential_rejection_renders_manage_credentials_link_only_when_authorised(): void {
		$package    = new PackageProjection( 'release_asset', 'plugin' );
		$status     = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$failed     = array(
			'id'         => 1,
			'status'     => 'failed',
			'reason'     => 'credential_rejected',
			'checked_at' => 1795000000,
		);
		$authorised = $this->render_display_settings(
			$package,
			$status,
			'stable',
			array( 'refresh' => 'nonce-refresh' ),
			last_check: $failed,
			manage_credentials_url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials'
		);

		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials">Manage credentials</a>', $authorised );
		self::assertStringContainsString( 'ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="repository_access"', $authorised );

		$unauthorised = $this->render_display_settings( $package, $status, 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: $failed, manage_credentials_url: null );
		self::assertStringNotContainsString( 'Manage credentials', $unauthorised );
	}

	public function test_managed_channel_change_ask_first_enforces_confirmation_and_renders_no_js_confirm_page(): void {
		$package               = new PackageProjection( 'release_asset', 'plugin' );
		$base_post             = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'_wpnonce'                 => 'nonce-for-release-tracking-change_channel-plugin-example/example.php-3',
			'release_channel_switch'   => '1',
		);
		$confirm_from_redirect = function ( ReleaseManagementControls $controls, string $redirect ) use ( $package ): array {
			$query   = $this->query_of( $redirect );
			$_GET    = array(
				'ran_booster_confirm'        => $query['ran_booster_confirm'] ?? '',
				'confirm_channel'            => $query['confirm_channel'] ?? '',
				'_ran_booster_confirm_nonce' => $query['_ran_booster_confirm_nonce'] ?? '',
			);
			$confirm = $controls->package_confirm_action( 'plugin', $package, $package->settings_url() );
			self::assertIsArray( $confirm );

			return $confirm;
		};

		// 1. Neither condition applies (manual policy, stable installed): saves immediately.
		$direct_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'manual', installed_version: '1.2.0' ) );
		ReleaseManagementFixture::controls( $direct_tracking )->process_admin_post_request( 'change_channel', $base_post );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'stable' ) ), $direct_tracking->calls );

		// 2. Automatic -> Manual requires confirmation; confirmed hidden fields execute cleanly.
		$auto_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable', deployment_policy: 'automatic', installed_version: '1.2.0' ) );
		$auto_controls = ReleaseManagementFixture::controls( $auto_tracking );
		$auto_redirect = $auto_controls->process_admin_post_request( 'change_channel', $base_post + array( 'release_channel' => 'prerelease' ) );
		self::assertSame( array(), $auto_tracking->calls );
		$auto_confirm = $confirm_from_redirect( $auto_controls, $auto_redirect );
		self::assertSame( array( 'Updates will change from Automatic to Manual.' ), $auto_confirm['descriptions'] );
		$auto_controls->process_admin_post_request( 'change_channel', $auto_confirm['hidden_fields'] );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'prerelease' ) ), $auto_tracking->calls );

		// 3. Combined Automatic + installed preview refuses unconfirmed POST and renders views/packages/confirm-action.php.
		$combined_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'automatic', installed_version: '1.3.0-beta.1' ) );
		$combined_controls = ReleaseManagementFixture::controls( $combined_tracking );
		$combined_redirect = $combined_controls->process_admin_post_request( 'change_channel', $base_post );
		self::assertSame( array(), $combined_tracking->calls );
		$combined_confirm = $confirm_from_redirect( $combined_controls, $combined_redirect );
		self::assertSame(
			array(
				'Updates will change from Automatic to Manual.',
				'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.',
				'To go back sooner, install v1.1.0 from Releases after saving.',
			),
			$combined_confirm['descriptions']
		);
		$combined_controls->process_admin_post_request( 'change_channel', $combined_confirm['hidden_fields'] );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'stable' ) ), $combined_tracking->calls );

		$render_confirm_view = static fn ( array $package_confirm_action ): string => self::capture(
			static function () use ( $package_confirm_action ): void {
				require dirname( __DIR__, 3 ) . '/views/packages/confirm-action.php';
			}
		);
		$confirm_html        = $render_confirm_view( $combined_confirm );
		self::assert_contains_all(
			$confirm_html,
			array(
				'data-ran-booster-confirm-action="change-release-channel"',
				'Turn off preview releases?',
				'Updates will change from Automatic to Manual.',
				'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.',
				'class="' . ButtonClasses::for( 'neutral', 'outline', false, true ) . '" data-ran-booster-confirm-cancel',
				'data-ran-booster-confirm-submit',
			)
		);
		self::assertStringContainsString(
			'class="' . ButtonClasses::for( 'danger', 'solid' ) . '" data-ran-booster-confirm-submit',
			$render_confirm_view( array_merge( $combined_confirm, array( 'confirm_intent' => 'danger' ) ) )
		);

		// Forged confirm nonce fails closed.
		$_GET['_ran_booster_confirm_nonce'] = 'forged';
		self::assertNull( $combined_controls->package_confirm_action( 'plugin', $package, $package->settings_url() ) );
		$_GET = array();
	}

	public function test_releases_check_now_prg_signs_identity_check_query_args_for_settings_only(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );

		$checked_query = $this->query_of( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) + array( 'return_to_settings' => '1' ) ) );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $checked_query['ran_booster_release_identity_check'] ?? '' );
		self::assertNotEmpty( $checked_query['_ran_booster_release_identity_nonce'] ?? '' );
		self::assertArrayNotHasKey( 'ran_booster_release_identity_mode', $checked_query );

		self::assertStringNotContainsString( 'ran_booster_release_identity_', $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );

		foreach ( array( 'refresh_check_failed', 'refresh_rejected', 'refresh_rate_limited', 'refresh_failed' ) as $failure_code ) {
			$tracking->refresh_result = ReleaseTrackingResult::failed( $failure_code, 'Failed.' );
			self::assertStringNotContainsString(
				'ran_booster_release_identity_',
				$controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) + array( 'return_to_settings' => '1' ) ),
				$failure_code
			);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_releases_changed_repository_disables_review_update_and_switch_to_branch_while_keeping_check_now_enabled(): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		self::set_site_offer( 'plugin', 'example/example.php', '2.0.0', 'identity-bound-offer' );
		$status   = ReleaseManagementFixture::status( 'release_asset', update_available: true );
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( $status ) );
		$package  = new PackageProjection( 'release_asset' );

		// 1. Live 'different' confirmation disables Review, Update to %s, and Switch to branch, while keeping Check now enabled.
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
		$live_html = $this->render_section( $controls, $package ) . $this->render_source_actions( $controls );

		self::assert_contains_all(
			$live_html,
			array(
				'id="ran-booster-repository-confirm-result"',
				'ID <code>repo-99</code>',
				'ID <code>repo-42</code>',
				'data-ran-booster-readopt-shortcut>Stop managing and connect again</a>',
				'readopt=1#ran-booster-danger-zone',
				'The repository changed identity.',
				'data-ran-booster-disclosure-disabled="true"',
				'data-ran-booster-disclosure-describedby="ran-booster-repository-confirm-result"',
				'<summary aria-disabled="true" aria-describedby="ran-booster-repository-confirm-result">',
			)
		);
		self::assertStringNotContainsString( 'reconnect', $live_html );
		self::assertMatchesRegularExpression( '/<button\b[^>]*\bdisabled="disabled"\s+data-ran-booster-repository-changed="1"\s+aria-disabled="true"\s+aria-describedby="ran-booster-repository-confirm-result"[^>]*data-ran-booster-managed-release-review/s', $live_html );
		self::assertMatchesRegularExpression( '/<button\b[^>]*\bdisabled="disabled"[^>]*\baria-describedby="ran-booster-repository-confirm-result"[^>]*\bdata-ran-booster-managed-release-native-update\b[^>]*>Update to 2\.0\.0<\/button>/s', $live_html );
		self::assertMatchesRegularExpression( '/<button type="submit" id="ran-booster-release-readiness-check"[^>]*aria-disabled="false"[^>]*>Check now<\/button>/s', $live_html );

		// 2. 'renamed', 'current', and 'unavailable' confirm notices render without disabling actions or creating dangling aria-describedby.
		foreach ( array(
			'current'     => array( 'outcome' => 'current' ),
			'renamed'     => array(
				'outcome'    => 'renamed',
				'repository' => 'owner/renamed',
			),
			'unavailable' => array( 'outcome' => 'unavailable' ),
		) as $label => $confirm_result ) {
			$allowed_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( $status ) );
			$allowed_controls->set_request_repository_confirm( 'plugin', 'example/example.php', 3, $confirm_result, 'repo-42', 'manual' );
			$allowed_html = $this->render_section( $allowed_controls, $package ) . $this->render_source_actions( $allowed_controls );

			self::assertStringContainsString( 'id="ran-booster-repository-confirm-result"', $allowed_html, $label );
			self::assert_omits_all(
				$allowed_html,
				array(
					'data-ran-booster-readopt-shortcut',
					'data-ran-booster-disclosure-disabled="true"',
					'data-ran-booster-repository-changed="1"',
					'aria-describedby="ran-booster-repository-confirm-result"',
				),
				$label
			);
		}
	}

	public function test_unsupported_subdirectory_release_shows_one_notice_with_disclosure_above_switch_to_branch(): void {
		$sentence = 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.';

		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$package         = new PackageProjection( 'release_asset', $type );
			$html            = $this->render_section(
				ReleaseManagementFixture::controls(
					new ReleaseTrackingFacadeDouble(
						ReleaseManagementFixture::status( 'release_asset', $type, ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, false, 'stable', 'subdirectory_not_supported' )
					)
				),
				$package
			);
			$switch_position = strpos( $html, 'id="ran-booster-switch-to-branch"' );
			self::assertIsInt( $switch_position, $type );
			$above_switch = substr( $html, 0, $switch_position );

			self::assertSame( 0, substr_count( $html, 'data-ran-booster-release-gate-notice' ), $type );
			self::assertSame( 1, substr_count( $above_switch, 'data-ran-booster-release-status-notice' ), $type );
			self::assertSame( 1, substr_count( $above_switch, 'Why this happened and how to fix it' ), $type );
			self::assertSame( 1, substr_count( (string) preg_replace( '/<details\b.*?<\/details>/s', '', $above_switch ), $sentence ), $type );
			self::assertStringContainsString( 'ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="installed_identity"', $html, $type );

			$gate_only_html = $this->render_section(
				ReleaseManagementFixture::controls(
					new ReleaseTrackingFacadeDouble(
						ReleaseManagementFixture::status( 'release_asset', $type, ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, false, 'stable', '' )
					)
				),
				$package
			);
			self::assertSame( 1, substr_count( $gate_only_html, 'data-ran-booster-release-gate-notice' ), $type );
			self::assertSame( 0, substr_count( $gate_only_html, 'data-ran-booster-release-status-notice' ), $type );
		}
	}

	#[DataProvider( 'package_types' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_inspect_reports_every_bounded_chosen_refusal_reason_and_manual_install_payload( string $type, string $identifier ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		$inspect = function ( ReleaseTrackingStatus $status, string $release_id = '42', string $version = '1.2.0', string $channel = 'stable', bool $forced_off = false ) use ( $type, $identifier ): array {
			$tracking                       = new ReleaseTrackingFacadeDouble( $status );
			$tracking->candidate_inspection = self::ready_preflight( $version, $release_id );
			$controls                       = ReleaseManagementFixture::controls( $tracking, updates_forced_off: static fn (): bool => $forced_off );

			return $controls->process_managed_browser_request( 'inspect_candidate', $this->inspect_request( $tracking, $type, $identifier, $release_id, 'v' . $version, $channel ) );
		};

		$offered_status = static fn ( string $policy, string $latest = '1.2.0', string $offer_release_id = '42' ): ReleaseTrackingStatus => new ReleaseTrackingStatus(
			$type,
			$identifier,
			'release_asset',
			3,
			'101',
			$policy,
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
			installed_version: '1.0.0',
			latest_version: $latest,
			update_available: true,
			channel: 'stable',
			native_offer_release_id: $offer_release_id
		);

		// 1. native_offer (both archive-bound release_id and live metadata-verified empty release_id yield native_offer + native_update_url, never manual_install).
		self::set_site_offer( $type, $identifier, '1.2.0' );
		foreach ( array( '42', '' ) as $offer_release_id ) {
			foreach ( array( 'manual', 'automatic' ) as $policy ) {
				$result = $inspect( $offered_status( $policy, '1.2.0', $offer_release_id ) );
				self::assertTrue( $result['successful'] );
				self::assertSame( array(), $result['data']['chosen_install'] );
				self::assertSame( 'native_offer', $result['data']['chosen_refusal'] );
				self::assertArrayNotHasKey( 'manual_install', $result['data'] );
				self::assertStringContainsString(
					'plugin' === $type ? 'plugins.php?action=update-selected' : 'update.php?action=upgrade-theme',
					(string) ( $result['data']['native_update_url'] ?? '' )
				);
			}
		}

		// Metadata-verified offer for a different version (1.1.0 offered while 1.2.0 is inspected) does not refuse as native_offer.
		self::set_site_offer( $type, $identifier, '1.1.0' );
		$non_matching_offer = $inspect( $offered_status( 'manual', '1.1.0', '' ), '42', '1.2.0' );
		self::assertTrue( $non_matching_offer['successful'] );
		self::assertSame( '', $non_matching_offer['data']['chosen_refusal'] );
		self::assertSame( '1.2.0', $non_matching_offer['data']['chosen_install']['release_version'] ?? null );
		self::assertArrayNotHasKey( 'native_update_url', $non_matching_offer['data'] );

		// 2. forced_off takes precedence over native_offer and manual_required, withholding all install actions.
		self::set_site_offer( $type, $identifier, '1.2.0' );
		$forced = $inspect( $offered_status( 'automatic' ), forced_off: true );
		self::assertSame( array(), $forced['data']['chosen_install'] );
		self::assertSame( 'forced_off', $forced['data']['chosen_refusal'] );
		self::assertArrayNotHasKey( 'manual_install', $forced['data'] );
		self::assertArrayNotHasKey( 'native_update_url', $forced['data'] );

		self::clear_site_offers();

		// 3. manual_required on Automatic and Disabled for newer & same carries signed manual_install; older omits manual_install.
		foreach ( array( 'automatic', 'disabled' ) as $policy ) {
			foreach ( array(
				array( '1.2.0', 'newer', true ),
				array( '1.0.0', 'same', true ),
				array( '0.9.0', 'older', false ),
			) as list( $version, $relationship, $expects_manual_install ) ) {
				$result = $inspect( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: $policy, installed_version: '1.0.0' ), '42', $version );
				self::assertTrue( $result['successful'] );
				self::assertSame( array(), $result['data']['chosen_install'] );
				self::assertSame( 'manual_required', $result['data']['chosen_refusal'] );
				self::assertSame( $policy, $result['data']['deployment_policy'] );
				self::assertSame( $relationship, $result['data']['version_relationship'] );
				if ( $expects_manual_install ) {
					self::assertSame( '1', $result['data']['manual_install']['switch_to_manual'] ?? null );
					self::assertSame( $version, $result['data']['manual_install']['release_version'] ?? null );
					self::assertNotEmpty( $result['data']['manual_install']['_wpnonce'] ?? '' );
				} else {
					self::assertArrayNotHasKey( 'manual_install', $result['data'] );
				}
			}
		}

		// 4-6. ineligible, blocked (conflict & storage unavailable), and source_changed (channel drift).
		foreach ( array(
			'ineligible'    => array( ReleaseManagementFixture::status( 'release_asset', $type, eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI ), 'ineligible' ),
			'conflict'      => array( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: 'release_repository_conflict' ), 'blocked' ),
			'unreadable'    => array( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: 'repository_source_unavailable' ), 'blocked' ),
			'channel drift' => array( ReleaseManagementFixture::status( 'release_asset', $type, channel: 'prerelease' ), 'source_changed' ),
		) as $label => list( $refused_status, $expected_refusal ) ) {
			$res = $inspect( $refused_status );
			self::assertSame( array(), $res['data']['chosen_install'], $label );
			self::assertSame( $expected_refusal, $res['data']['chosen_refusal'], $label );
			self::assertArrayNotHasKey( 'manual_install', $res['data'], $label );
		}

		// 7. self_target (Booster itself).
		if ( 'plugin' === $type ) {
			$booster_id                     = \RAN\Admin\ReleaseManagement\plugin_basename( dirname( __DIR__, 3 ) . '/ran-booster.php' );
			$tracking                       = new ReleaseTrackingFacadeDouble( new ReleaseTrackingStatus( 'plugin', $booster_id, 'release_asset', 3, '101', 'manual', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ), installed_version: '1.0.0', channel: 'stable' ) );
			$tracking->candidate_inspection = self::ready_preflight( slug: 'ran-booster' );
			$result                         = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request( 'inspect_candidate', $this->inspect_request( $tracking, 'plugin', $booster_id ) );
			self::assertSame( array(), $result['data']['chosen_install'] );
			self::assertSame( 'self_target', $result['data']['chosen_refusal'] );
			self::assertArrayNotHasKey( 'manual_install', $result['data'] );
		}
	}

	#[DataProvider( 'package_types' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_to_manual_chosen_install_saves_policy_and_reports_outcomes_and_refusals( string $type, string $identifier ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$prepare_manual_post = function ( string $policy = 'automatic', string $version = '1.2.0' ) use ( $type, $identifier ): array {
			$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: $policy, installed_version: '1.0.0' ) );
			$tracking->candidate_inspection = self::ready_preflight( $version );
			$controls                       = ReleaseManagementFixture::controls( $tracking );
			$request                        = $this->inspect_request( $tracking, $type, $identifier, '42', 'v' . $version );
			$manual                         = $controls->process_managed_browser_request( 'inspect_candidate', $request )['data']['manual_install'];

			return array( $tracking, $controls, array_merge( $request, $manual ), $manual );
		};

		// 1. Success on Automatic (newer) and Disabled (newer + same-version reinstall) with nonce binding.
		foreach ( array(
			array( 'automatic', '1.2.0' ),
			array( 'disabled', '1.2.0' ),
			array( 'disabled', '1.0.0' ),
		) as list( $policy, $version ) ) {
			list( $tracking, $controls, $post, $manual ) = $prepare_manual_post( $policy, $version );
			self::assertSame( '1', $manual['switch_to_manual'] );

			$stripped = $post;
			unset( $stripped['switch_to_manual'] );
			self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', $stripped ) );
			self::assertSame( array(), $tracking->manual_policy_calls );

			self::prime_install_filter( self::installed_answer() );
			$redirect = $controls->process_admin_post_request( 'install_chosen', $post );
			self::assert_contains_all( $redirect, array( 'ran_booster_release_result=chosen_installed_manual_set', 'ran_booster_release_success=1' ) );
			self::assertSame( array( array( $type, $identifier, 3, 'stable' ) ), $tracking->manual_policy_calls );
			self::assertCount( 1, $GLOBALS['ran_booster_read_only_check']['calls'] );
			self::assertSame( 'manual', $tracking->status( $type, $identifier )->deployment_policy() );
		}

		// 2. Failure/refusal AFTER Updates was set to Manual reports failure AND states Updates stayed on Manual.
		foreach ( array(
			'failed'               => array(
				array(
					'status'               => 'failed',
					'code'                 => 'download_failed',
					'finalization_pending' => false,
				),
				'install_failed_manual_set',
			),
			'confirmation_changed' => array(
				self::confirmation_changed_answer(),
				'confirmation_changed_manual_set',
			),
			'refused'              => array(
				array(
					'status'               => 'refused',
					'code'                 => 'candidate_not_eligible',
					'finalization_pending' => false,
				),
				'install_refused_manual_set',
			),
		) as $label => list( $answer, $expected ) ) {
			list( $tracking, $controls, $post ) = $prepare_manual_post();
			self::prime_install_filter( $answer );
			$redirect = $controls->process_admin_post_request( 'install_chosen', $post );
			self::assert_contains_all( $redirect, array( 'ran_booster_release_result=' . $expected, 'ran_booster_release_success=0' ), $label );
			self::assertSame( 'manual', $tracking->status( $type, $identifier )->deployment_policy(), $label );
			$notice = $this->render_notice( $expected, false );
			self::assertStringContainsString( 'Updates stayed on Manual.', $notice, $label );
			self::assertStringNotContainsString( 'rolled back', strtolower( $notice ), $label );
		}

		// 3. Refusal BEFORE mutating policy: ineligible, blocked, forced_off, source_changed, native_offer.
		foreach ( array(
			'ineligible'     => array( ReleaseManagementFixture::status( 'release_asset', $type, eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI, deployment_policy: 'automatic' ), 'chosen_ineligible' ),
			'blocked'        => array( ReleaseManagementFixture::status( 'release_asset', $type, failure_code: 'release_repository_conflict', deployment_policy: 'automatic' ), 'chosen_blocked' ),
			'source_changed' => array( ReleaseManagementFixture::status( 'release_asset', $type, channel: 'prerelease', deployment_policy: 'automatic' ), 'source_changed' ),
		) as $label => list( $mutated_status, $expected_result ) ) {
			list( $tracking, $controls, $post ) = $prepare_manual_post();
			$tracking->set_status( $mutated_status );
			self::assertStringContainsString( 'ran_booster_release_result=' . $expected_result, $controls->process_admin_post_request( 'install_chosen', $post ), $label );
			self::assertSame( array(), $tracking->manual_policy_calls, $label );
			self::assertSame( 'automatic', $tracking->status( $type, $identifier )->deployment_policy(), $label );
		}

		list( $tracking, $_unused, $post ) = $prepare_manual_post();
		$forced_controls                   = ReleaseManagementFixture::controls( $tracking, updates_forced_off: static fn (): bool => true );
		self::assertStringContainsString( 'ran_booster_release_result=chosen_forced_off', $forced_controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array(), $tracking->manual_policy_calls );

		list( $tracking, $controls, $post ) = $prepare_manual_post();
		self::set_site_offer( $type, $identifier, '1.2.0' );
		self::assertStringContainsString( 'ran_booster_release_result=chosen_native_offer', $controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array(), $tracking->manual_policy_calls );
		self::clear_site_offers();

		foreach ( array(
			'lock_unavailable'           => array( 'lock_unavailable', 'chosen_lock_unavailable', false ),
			'management_state_uncertain' => array( 'management_state_uncertain', 'management_state_uncertain', false ),
			'registration_failed'        => array( 'registration_failed', 'install_refused_manual_set', true ),
		) as $label => list( $handler_outcome, $expected_result, $check_success_zero ) ) {
			list( $tracking, $controls, $post )  = $prepare_manual_post();
			$tracking->set_manual_policy_handler = static fn (): string => $handler_outcome;
			self::prime_install_filter( self::installed_answer() );
			$redirect                            = $controls->process_admin_post_request( 'install_chosen', $post );
			self::assertStringContainsString( 'ran_booster_release_result=' . $expected_result, $redirect, $label );
			if ( $check_success_zero ) {
				self::assertStringContainsString( 'ran_booster_release_success=0', $redirect, $label );
			}
			self::assertSame( array(), $GLOBALS['ran_booster_read_only_check']['calls'], $label );
		}

		// Older release with switch_to_manual=1 (even with valid nonce and confirm_older=1) refuses without mutating Updates.
		$older_tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: 'automatic', installed_version: '2.0.0' ) );
		$older_scope    = $older_tracking->nonce_action( 'inspect_candidate', $type, $identifier, 3, 'stable' );
		$older_signed   = array(
			'release_id'        => '41',
			'release_tag'       => 'v1.0.0',
			'release_version'   => '1.0.0',
			'artifact_identity' => 'asset41',
			'artifact_sha256'   => str_repeat( 'a', 64 ),
			'installed_version' => '2.0.0',
			'switch_to_manual'  => '1',
		);
		$older_nonce    = \RAN\Admin\ReleaseManagement\wp_create_nonce(
			'ran_booster_install_chosen_' . hash( 'sha256', $older_scope . (string) \RAN\Admin\ReleaseManagement\wp_json_encode( $older_signed ) )
		);
		$older_post     = array(
			'expected_type'            => $type,
			'expected_identifier'      => $identifier,
			'expected_source_revision' => '3',
			'release_channel'          => 'stable',
			'confirm_older'            => '1',
			'_wpnonce'                 => $older_nonce,
		) + $older_signed;
		self::assertStringContainsString( 'ran_booster_release_result=chosen_older_manual_required', ReleaseManagementFixture::controls( $older_tracking )->process_admin_post_request( 'install_chosen', $older_post ) );
		self::assertSame( array(), $older_tracking->manual_policy_calls );
		self::assertSame( 'automatic', $older_tracking->status( $type, $identifier )->deployment_policy() );
	}

	public function test_working_copy_disables_review_and_switches_while_keeping_check_now_enabled(): void {
		$reason   = PackagePagePresenter::working_copy_disabled_reason();
		$notice   = 'ran-booster-working-copy-reason';
		$rel_stat = ReleaseManagementFixture::status( 'release_asset', 'plugin', deployment_policy: 'manual', installed_version: '1.0.0' );
		$nonces   = array(
			'change_channel'    => 'change-channel-nonce',
			'refresh'           => 'refresh-nonce',
			'return_to_branch'  => 'return-branch-nonce',
			'return_preflight'  => 'return-preflight-nonce',
			'list_candidates'   => 'list-nonce',
			'inspect_candidate' => 'inspect-nonce',
			'enable'            => 'enable-nonce',
		);

		$rel_html = $this->render_display_settings( new PackageProjection( 'release_asset', 'plugin' ), $rel_stat, 'stable', $nonces, working_copy_blocked: true, working_copy_notice_id: $notice );
		self::assert_contains_all( $rel_html, array( 'data-ran-booster-working-copy-switch="branch"', 'data-ran-booster-working-copy="1"', 'aria-describedby="' . $notice . '"' ) );
		self::assert_omits_all( $rel_html, array( '<details id="ran-booster-switch-to-branch"', 'data-ran-booster-use-branch' ) );
		self::assertMatchesRegularExpression( '/<button type="submit" id="ran-booster-release-readiness-check"[^>]*aria-disabled="false"/', $rel_html );
		self::assertDoesNotMatchRegularExpression( '/<button type="submit" id="ran-booster-release-readiness-check"[^>]*\sdisabled(?:=|\s|>)/', $rel_html );

		$footer_html = self::capture( static fn () => ( new ReleaseManagementDisplay() )->render_update_source_actions( $rel_stat, false, true, 'plugin', false, '', true, $notice ) );
		self::assert_contains_all( $footer_html, array( 'disabled="disabled"', 'data-ran-booster-working-copy="1"', 'title="' . $reason . '"', 'data-ran-booster-review-available="0"' ) );

		$branch_html = $this->render_display_settings(
			new PackageProjection( 'branch', 'plugin' ),
			ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual', installed_version: '1.0.0' ),
			'stable',
			$nonces,
			working_copy_blocked: true,
			working_copy_notice_id: $notice
		);
		self::assert_contains_all( $branch_html, array( 'data-ran-booster-working-copy-switch="releases"', 'data-ran-booster-working-copy="1"' ) );
		self::assert_omits_all( $branch_html, array( '<details id="ran-booster-switch-to-releases"', 'data-ran-booster-use-releases' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_request_boundary_and_install_chosen_log_secret_free_exceptions(): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$secret = 'ghp_' . str_repeat( 'a', 36 );
		$lines  = $this->capture_log_lines(
			function () use ( $secret ): void {
				// 1. ReleaseManagementControls::request_boundary() logs unexpected throws without leaking exception text.
				$throwing_tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
				$throwing_tracking->throw_on_nonce = true;
				$boundary_redirect                 = ReleaseManagementFixture::controls( $throwing_tracking )->process_admin_post_request(
					'change_channel',
					array(
						'expected_type'            => 'plugin',
						'expected_identifier'      => 'example/example.php',
						'expected_source_revision' => '3',
						'release_channel'          => 'prerelease',
						'_wpnonce'                 => 'any-nonce',
					)
				);
				self::assertStringContainsString( 'ran_booster_release_result=service_unavailable', $boundary_redirect );

				// 2. ManagedReleaseBrowserOperations::install_chosen() logs unexpected throws from install_release().
				$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
				$tracking->candidate_inspection = self::ready_preflight( '1.0.0' );
				$controls                       = ReleaseManagementFixture::controls( $tracking );
				$request                        = $this->inspect_request( $tracking, tag: 'v1.0.0' );
				$inspected                      = $controls->process_managed_browser_request( 'inspect_candidate', $request );
				self::assertTrue( $inspected['successful'] );
				self::prime_install_filter(
					static function () use ( $secret ): never {
						throw new RuntimeException( 'install_chosen threw ' . $secret );
					}
				);
				self::assertStringContainsString( 'ran_booster_release_result=install_failed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $inspected['data']['chosen_install'] ) ) );
			}
		);
		$logged = implode( "\n", $lines );
		self::assert_contains_all( $logged, array( '"step":"release_management_request_boundary"', '"step":"chosen_release_install"', '"exception_class":"RuntimeException"' ) );
		self::assertStringNotContainsString( $secret, $logged );
	}

	public function test_prospective_install_redirect_carries_provider_failure_and_rate_limit_retry_time_for_no_js_notices(): void {
		$retry_at = time() + 180;
		foreach ( array(
			'credential_expired' => array( array( 'provider_failure' => 'credential_expired' ), array( 'The credential has expired.' ) ),
			'permission_denied'  => array( array( 'provider_failure' => 'permission_denied' ), array( 'The credential lacks permission for this request.' ) ),
			'rate_limited'       => array(
				array(
					'provider_failure' => 'rate_limited',
					'rate_limit'       => array(
						'provider' => 'GitHub',
						'retry_at' => $retry_at,
					),
				),
				array( 'data-ran-booster-rate-limit="GitHub"', 'datetime="' . gmdate( 'Y-m-d\TH:i:s\Z', $retry_at ) . '"', 'GitHub is limiting lookups from this site. Try again in about' ),
			),
		) as $label => list( $data, $expected ) ) {
			$prospective                     = new ProspectiveReleaseFacadeDouble();
			$prospective->results['install'] = ProspectiveReleaseResult::failure( 'unable_to_check', $data );
			$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
			$_GET                            = $this->query_of(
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
			self::assert_contains_all( $html, $expected, $label );
			self::assertStringNotContainsString( 'Published releases could not be checked.', $html, $label );
		}
	}

	public function test_managed_switch_chooser_signed_redirect_renders_structured_rate_limit_time_notice(): void {
		self::load_release_version();
		$retry_at = time() + 180;
		$iso_time = gmdate( 'Y-m-d\TH:i:s\Z', $retry_at );
		foreach ( array(
			'credentialed rate limit'          => array( null, 'GitHub', 'data-ran-booster-rate-limit="GitHub"', 'GitHub is limiting lookups from this site. Try again in about', false ),
			'anonymous rate limit'             => array( 'gh', 'GitHub', 'data-ran-booster-rate-limit="GitHub"', 'GitHub is limiting lookups from this site. Try again in about', true ),
			'unsafe provider label is bounded' => array( null, 'GitHub <script>alert(1)</script>', 'data-ran-booster-rate-limit=""', 'The Git provider is limiting lookups from this site. Try again in about', false ),
		) as $label => list( $anonymous_provider, $provider, $expected_attr, $expected_text, $expect_suffix ) ) {
			$tracking                                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
			$tracking->lookup_rate_limited           = true;
			$tracking->lookup_rate_limit             = array(
				'provider' => $provider,
				'retry_at' => $retry_at,
			);
			$tracking->anonymous_rate_limit_provider = $anonymous_provider;
			$controls                                = ReleaseManagementFixture::controls( $tracking );

			$_GET            = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) ) );
			$_GET['page']    = 'ran-booster-plugins';
			$_GET['package'] = 'example/example.php';
			$html            = $this->render_section( $controls, new PackageProjection( 'branch' ), 'release_asset' );
			$_GET            = array();

			self::assert_contains_all( $html, array( 'ran-wp-ui-notice', '<time datetime="' . $iso_time . '" ' . $expected_attr . '>', $expected_text ), $label );
			self::assertStringNotContainsString( '<script>', $html, $label );
			self::assertSame( $expect_suffix, str_contains( $html, 'Or choose a dedicated lookup credential in provider settings.' ), $label );
		}
	}
}
