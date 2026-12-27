<?php
/**
 * Integration tests for ReleaseManagementDisplay and package release administration surfaces.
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
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ReleaseDiagnosticPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\PackageSourceGate;
use RAN\PackageSource;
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
		return self::capture(
			static function () use ( $controls, $package, $view ): void {
				$controls->render_advanced_source_section( 'edit', $package->type(), '' === $view ? $package->source() : $view, $package, $package->settings_url() );
			}
		);
	}

	private function render_source_actions( ReleaseManagementControls $controls, string $type = 'plugin', string $identifier = 'example/example.php', int $revision = 3, string $saved_source = 'release_asset', string $viewed_source = 'release_asset' ): string {
		return self::capture(
			static function () use ( $controls, $saved_source, $viewed_source, $type, $identifier, $revision ): void {
				$controls->render_update_source_actions( $saved_source, $viewed_source, $type, $identifier, $revision );
			}
		);
	}

	private function render_controls_notice( ReleaseManagementControls $controls ): string {
		return self::capture( static fn () => $controls->render_operation_notice() );
	}

	private static function render_flash(): string {
		return self::capture( static fn () => FeedbackFlash::render() );
	}

	private function render_notice(
		string $code,
		bool $successful,
		string $type = '',
		string $identifier = '',
		string $channel = '',
		?ReleaseTrackingStatus $status = null,
		string $reason = '',
		string $detail = '',
		string $provider_code = '',
		?string $credential_id = null
	): string {
		return self::capture(
			static function () use ( $code, $successful, $type, $identifier, $channel, $status, $reason, $detail, $provider_code, $credential_id ): void {
				( new ReleaseManagementDisplay() )->render_operation_notice(
					$code,
					$successful,
					$type,
					$identifier,
					$channel,
					$status,
					$reason,
					$detail,
					provider_code: $provider_code,
					credential_id: $credential_id
				);
			}
		);
	}

	/**
	 * @param array<string, string>                                                  $nonces
	 * @param list<array{name: string, url: string, type: string}>                   $repository_conflict
	 * @param array{id: int, status: string, reason: string, checked_at: int}|false|null $last_check
	 * @param list<array{version: string, tag: string, prerelease: bool, version_relationship?: string}> $browse_candidates
	 */
	private function render_display_settings(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status = null,
		string $channel = '',
		array $nonces = array(),
		string $operation_notice = '',
		array $repository_conflict = array(),
		array|false|null $last_check = null,
		?bool $release_immutable = null,
		?string $manage_credentials_url = null,
		array $browse_candidates = array(),
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): string {
		return self::capture(
			static function () use (
				$package,
				$status,
				$channel,
				$nonces,
				$operation_notice,
				$repository_conflict,
				$last_check,
				$release_immutable,
				$manage_credentials_url,
				$browse_candidates,
				$working_copy_blocked,
				$working_copy_notice_id
			): void {
				( new ReleaseManagementDisplay() )->render_settings(
					$package,
					$status,
					$package->settings_url(),
					$channel,
					$nonces,
					$operation_notice,
					repository_conflict: $repository_conflict,
					last_check: $last_check,
					release_immutable: $release_immutable,
					manage_credentials_url: $manage_credentials_url,
					browse_candidates: $browse_candidates,
					working_copy_blocked: $working_copy_blocked,
					working_copy_notice_id: $working_copy_notice_id
				);
			}
		);
	}

	/** @param list<string> $needles */
	private static function assert_order( string $html, array $needles, string $message = '' ): void {
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $html, $needle );
			self::assertIsInt( $position, '' === $message ? $needle : $message . ': ' . $needle );
			if ( $previous >= 0 ) {
				self::assertLessThan( $position, $previous, '' === $message ? $needle : $message . ': ' . $needle );
			}
			$previous = $position;
		}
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

	/**
	 * @param array<string, mixed>|callable $answer
	 */
	private static function prime_install_filter( array|callable $answer ): void {
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => $answer,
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

	public function test_unavailable_readiness_keeps_native_text_and_explicit_badge_intent(): void {
		$release_html = $this->render_display_settings( new PackageProjection( 'release_asset' ) );
		self::assert_contains_all(
			$release_html,
			array(
				'<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-medium-intent" data-ran-booster-badge data-ran-booster-badge-intent="medium">0 of 8 ready</span>',
				'Published release status is temporarily unavailable. Try again.',
			)
		);

		$branch_html = $this->render_display_settings( new PackageProjection( 'branch' ) );
		self::assert_contains_all(
			$branch_html,
			array(
				'data-ran-booster-ui-disclosure="package-switch-to-releases"',
				'data-ran-booster-switch-releases-meta',
				'Published release status is temporarily unavailable. Try again.',
				'aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>',
			)
		);
		self::assertStringNotContainsString( '0 of 8 ready', $branch_html, 'Closed Switch to releases heading omits count before a check is stored.' );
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

	public function test_branch_settings_render_one_core_owned_form_without_mutating(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$html     = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection() );

		self::assert_omits_all(
			$html,
			array(
				'Install published releases through WordPress.',
				'Install published releases.',
				'Deploy published releases.',
				'ran-booster-package-source-pane__description',
				'ran-booster-source-switch-bar',
				'ran_booster_release_deployments',
				'Ready for releases',
				'<strong>Provider</strong>',
				'<strong>Repository</strong>',
			)
		);
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-ui-disclosure="package-switch-to-releases"',
				'data-ran-booster-ui-disclosure-density="compact"',
				'<h3 id="ran-booster-switch-to-releases-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label">Switch to releases</h3>',
				'action="https://example.test/wp-admin/admin-post.php"',
				'name="action" value="ran_booster_release_enable"',
				'name="action" value="ran_booster_release_switch_check"',
				'name="expected_type" value="plugin"',
				'name="expected_identifier" value="example/example.php"',
				'name="expected_source_revision" value="3"',
				'name="_wpnonce" value="nonce-for-release-tracking-enable-plugin-example/example.php-3"',
				'data-ran-booster-ui-switch="release-channel"',
				'name="release_channel" value="prerelease"',
				'Include preview releases',
				'<strong>Installed identity and Update URI</strong>',
				'data-ran-booster-switch-releases-cancel',
			)
		);
		self::assertDoesNotMatchRegularExpression( '/<details\s+id="ran-booster-switch-to-releases"[^>]*\sopen\b/', $html, 'Switch to releases starts closed.' );
		self::assertMatchesRegularExpression( '/id="ran-booster-switch-to-releases-status"[^>]*hidden[^>]*><\/small>/', $html, 'Closed heading shows no count before first check.' );
		self::assertSame( 0, preg_match( '/<input[^>]*type="radio"[^>]*name="release_channel"[^>]*value="stable"/', $html ) );
		self::assertSame( array(), $tracking->calls );
	}

	#[DataProvider( 'release_track_disclosure_packages' )]
	public function test_release_track_is_a_closed_native_disclosure_with_the_selected_summary( string $source, string $type, string $channel, string $expected_summary ): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $source, $type, channel: $channel ) ) );
		$html     = $this->render_section( $controls, new PackageProjection( $source, $type ) );

		self::assertStringContainsString( '<form id="ran-booster-release-track-form"', $html );
		if ( 'branch' === $source ) {
			self::assert_contains_all(
				$html,
				array(
					'id="ran-booster-switch-to-releases"',
					'form="ran-booster-release-track-form"',
					'<fieldset class="ran-booster-release-track-control"',
				)
			);
			self::assertDoesNotMatchRegularExpression( '/<details\s+id="ran-booster-switch-to-releases"[^>]*\sopen\b/', $html );
			self::assert_omits_all( $html, array( 'id="ran-booster-release-track-settings"', 'ran-booster-release-track-control is-disabled' ) );
		} else {
			self::assertMatchesRegularExpression(
				'/<details id="ran-booster-release-track-settings" class="ran-booster-settings-disclosure ran-booster-release-track-section ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure>/',
				$html
			);
			self::assert_contains_all(
				$html,
				array(
					'<h3 class="ran-booster-section__title ran-booster-settings-disclosure__label">Release track</h3>',
					'<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body">',
					'name="action" value="ran_booster_release_change_channel"',
					'<fieldset class="ran-booster-release-track-control"',
				)
			);
			self::assertStringNotContainsString( 'Release Track', $html );
			self::assertMatchesRegularExpression(
				'/<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none"[^>]* data-ran-booster-release-track-summary>\s*' . preg_quote( $expected_summary, '/' ) . '\s*<\\/span>/',
				$html
			);
		}
		self::assert_omits_all(
			$html,
			array(
				'ran-booster-initial-release-track',
				'id="ran-booster-browse-track"',
				'Activate Releases to change the release track.',
			)
		);
		$expected_pill_label  = 'prerelease' === $channel ? 'On' : 'Off';
		$expected_pill_intent = 'prerelease' === $channel ? 'stable' : 'none';
		self::assertMatchesRegularExpression(
			'/<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="release-channel">.*?<\/span><\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $expected_pill_intent . '-intent" data-ran-booster-badge data-ran-booster-badge-intent="' . $expected_pill_intent . '" data-ran-booster-toggle-status role="status">' . $expected_pill_label . '<\/span>\s*<\/div>/s',
			$html
		);
	}

	/** @return array<string,array{string,string,string,string}> */
	public static function release_track_disclosure_packages(): array {
		return array(
			'plugin stable'   => array( 'branch', 'plugin', 'stable', 'Stable track' ),
			'theme branch'    => array( 'branch', 'theme', 'stable', 'Stable track' ),
			'plugin releases' => array( 'release_asset', 'plugin', 'stable', 'Stable track' ),
			'theme preview'   => array( 'release_asset', 'theme', 'prerelease', 'Preview track' ),
		);
	}

	#[DataProvider( 'initial_release_tracks' )]
	public function test_initial_track_is_associated_with_enable_form_and_forwarded( string $type, string $channel ): void {
		$package = new PackageProjection( 'branch', $type );
		$status  = ReleaseManagementFixture::status( 'branch', $type );
		$nonce   = 'nonce-for-release-tracking-enable-' . $type . '-' . $package->identifier() . '-3';
		$html    = $this->render_display_settings( $package, $status, $channel, array( 'enable' => $nonce ) );

		self::assert_omits_all( $html, array( 'Initial release track', '<select', 'Activate Releases to change the release track.' ) );
		self::assertSame( 1, preg_match_all( '/<input id="ran-booster-release-channel" type="checkbox" role="switch"[^>]*name="release_channel" value="prerelease"[^>]*form="ran-booster-release-track-form"/', $html ) );
		self::assertSame( 'prerelease' === $channel ? 1 : 0, substr_count( $html, ' checked=' ) );
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-ui-switch="release-channel"',
				'<fieldset class="ran-booster-release-track-control"',
				'form="ran-booster-release-track-form" data-ran-booster-use-releases data-ran-booster-use-releases-ready="true" aria-disabled="false">Use releases',
			)
		);

		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$request  = array(
			'expected_type'            => $type,
			'expected_identifier'      => $package->identifier(),
			'expected_source_revision' => '3',
			'_wpnonce'                 => $nonce,
			'release_channel'          => $channel,
			'confirm_switch'           => '1',
		) + $this->confirmed_release_fields( $type, $package->identifier(), $channel );
		ReleaseManagementFixture::controls( $tracking )->process_admin_post_request( 'enable', $request );
		self::assertSame(
			array(
				array(
					'enable',
					$type,
					$package->identifier(),
					3,
					$channel,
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
			),
			$tracking->calls
		);
	}

	/** @return array<string,array{string,string}> */
	public static function initial_release_tracks(): array {
		return array(
			'plugin stable'  => array( 'plugin', 'stable' ),
			'plugin preview' => array( 'plugin', 'prerelease' ),
			'theme stable'   => array( 'theme', 'stable' ),
			'theme preview'  => array( 'theme', 'prerelease' ),
		);
	}

	#[DataProvider( 'initial_track_gate_failures' )]
	public function test_initial_track_is_disabled_when_transition_is_blocked( string $eligibility, string $failure, bool $has_nonce ): void {
		$html = $this->render_display_settings(
			new PackageProjection(),
			ReleaseManagementFixture::status( eligibility_code: $eligibility, failure_code: $failure ),
			'prerelease',
			$has_nonce ? array( 'enable' => 'nonce' ) : array()
		);
		self::assert_contains_all(
			$html,
			array(
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
				'form="ran-booster-release-track-form" data-ran-booster-use-releases data-ran-booster-use-releases-ready="false" aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases',
				'id="ran-booster-switch-to-releases-status"',
			)
		);
		self::assertStringNotContainsString( '<select', $html );
	}

	/** @return array<string,array{string,string,bool}> */
	public static function initial_track_gate_failures(): array {
		return array(
			'missing nonce' => array( 'eligible', '', false ),
			'ineligible'    => array( 'missing_update_uri', '', true ),
			'conflict'      => array( 'eligible', 'release_repository_conflict', true ),
		);
	}

	public function test_shared_repository_notice_lists_other_packages_and_keeps_identity_green(): void {
		$controls = $this->conflict_controls();
		$package  = new PackageProjection();
		$html     = $this->render_section( $controls, $package, 'release_asset' );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-release-gate-notice' ) );
		self::assertMatchesRegularExpression( '/data-ran-booster-release-gate-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Conflicting packages<\/div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>/', $html );
		self::assertMatchesRegularExpression( '/id="ran-booster-switch-to-releases-status"[^>]*hidden[^>]*><\/small>/', $html );
		self::assert_contains_all(
			$html,
			array(
				'<ul class="ul-disc">',
				'page=ran-booster-plugins&amp;package=nested%2Fnested.php',
				'page=ran-booster-themes&amp;package=companion-theme',
				'Another managed package already uses this repository.',
				'Can&#039;t check until repository access is confirmed.',
				'aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'data-ran-booster-badge-intent="stable">8 of 8 ready</span>',
				'data-ran-booster-managed-release-browser',
				'Published release status needs attention.',
				'Why this happened and how to fix it',
			)
		);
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

		self::assertMatchesRegularExpression( '/id="ran-booster-release-readiness-status"[^>]*>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-high-intent" data-ran-booster-badge data-ran-booster-badge-intent="high">1 of 8 ready<\/span>\s*<\/small>/', $html );
		self::assertMatchesRegularExpression( '/button[^>]+disabled[^>]*>Check now<\/button>/', $html );
		self::assert_contains_all(
			$html,
			array(
				'Booster could not safely read this package&#039;s repository storage. Check package storage and retry.',
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
				'data-ran-booster-managed-release-browser-disabled="true"',
			)
		);
		self::assert_omits_all( $html, array( 'data-ran-booster-save-and-check', 'Conflicting packages', '<ul class="ul-disc">' ) );
		self::assertStringNotContainsString( 'Open WordPress updates', $this->readiness_actions( $html ) );
	}

	public function test_unavailable_branch_release_source_disables_the_release_transition(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( failure_code: 'release_unavailable' ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection(), 'release_asset' );

		self::assertStringContainsString( 'form="ran-booster-release-track-form" data-ran-booster-use-releases data-ran-booster-use-releases-ready="false" aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>', $html );
	}

	public function test_conflict_remains_blocked_when_list_is_unavailable_and_does_not_duplicate_the_result(): void {
		foreach ( array( false, true ) as $unavailable ) {
			$this->set_conflict_result( 'release_repository_conflict' );
			$html = $this->render_section( $this->conflict_controls( $unavailable ), new PackageProjection(), 'release_asset' );
			self::assertSame( 1, substr_count( $html, 'Releases require exclusive use of this repository.' ) );
			self::assertMatchesRegularExpression( '/button[^>]+disabled[^>]*>Use releases<\/button>/', $html );
			self::assert_omits_all(
				$html,
				array(
					'Why this happened and how to fix it',
					'id="ran-booster-release-readiness-status"><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">8 of 8 ready</span></span>',
				)
			);
		}
	}

	public function test_conflict_does_not_suppress_an_unrelated_stale_page_notice(): void {
		$this->set_conflict_result( 'source_changed' );
		$html = $this->render_section( $this->conflict_controls(), new PackageProjection(), 'release_asset' );
		self::assert_contains_all(
			$html,
			array(
				'Package settings changed after this browser page was opened.',
				'<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Conflicting packages</div>',
			)
		);
		self::assertStringNotContainsString( '<p><strong>Conflicting packages</strong></p>', $html );
	}

	/** @return array<string,array{string,string}> */
	public static function failures_with_their_own_message(): array {
		return array(
			'release changed'        => array( 'release_changed', 'The release changed after it was inspected. No package was installed. Use Check releases and try again.' ),
			'release invalid'        => array( 'release_invalid', 'The selected release does not satisfy the selected track requirements. No package was installed.' ),
			'source paused'          => array( 'source_paused', 'Updates are paused by a site setting. No files were changed.' ),
			'package already exists' => array( 'package_already_exists', 'That plugin or theme is already installed or managed. No package was overwritten.' ),
			'operation in progress'  => array( 'operation_in_progress', 'Another deployment is still running or needs attention. No package was installed.' ),
		);
	}

	#[DataProvider( 'failures_with_their_own_message' )]
	public function test_a_failed_install_shows_its_own_message_not_the_generic_status( string $code, string $message ): void {
		$html = $this->render_notice( $code, false );

		self::assertStringContainsString( $message, $html );
		self::assert_omits_all( $html, array( 'Published release status needs attention.', 'Why this happened and how to fix it' ) );
		if ( 'operation_in_progress' !== $code ) {
			self::assertStringNotContainsString( 'needs attention', $html );
		}
	}

	public function test_a_switch_to_branch_that_holds_the_other_type_names_it_without_an_install_link(): void {
		foreach ( array(
			'plugin' => 'The selected branch holds a theme, not a plugin. Check the branch and subdirectory. No files were changed.',
			'theme'  => 'The selected branch holds a plugin, not a theme. Check the branch and subdirectory. No files were changed.',
		) as $type => $message ) {
			$html = $this->render_notice( 'package_type_mismatch', false, $type );

			self::assertStringContainsString( $message, $html, $type );
			self::assert_omits_all( $html, array( 'Install a', 'needs attention' ), $type );
		}
	}

	#[DataProvider( 'diagnostic_failures' )]
	public function test_a_diagnostic_failure_still_shows_its_message_and_help( string $code, string $message, string $action ): void {
		$html = $this->render_notice( $code, false );

		self::assert_contains_all( $html, array( $message, $action, 'Why this happened and how to fix it', '<code>' . $code . '</code>' ) );
	}

	/** @return array<string,array{string,string,string}> */
	public static function diagnostic_failures(): array {
		$headers = 'Publish a package whose WordPress and PHP compatibility headers include this site, or choose a compatible release track.';
		$zip     = 'Fix the package build and publish a new release version with a valid ZIP asset, then use Check releases.';
		return array(
			'version header'       => array( 'release_header_missing', 'The published package is missing its WordPress version header.', 'Correct the plugin or theme header in the distributable ZIP' ),
			'compatibility header' => array( 'package_compatibility_missing', 'The published release is not compatible with this WordPress site.', $headers ),
			'digest'               => array( 'download_digest_mismatch', 'The downloaded ZIP does not match the published digest.', $zip ),
			'size'                 => array( 'download_size_mismatch', 'The downloaded ZIP does not match the published size.', $zip ),
			'PHP'                  => array( 'archive_php_requirement_incompatible', 'The release ZIP requires a different PHP version.', $headers ),
			'WordPress'            => array( 'archive_wordpress_requirement_incompatible', 'The release ZIP requires a different WordPress version.', $headers ),
		);
	}

	#[DataProvider( 'installation_review_outcomes' )]
	public function test_installation_review_notice_orders_state_and_safe_action( string $code, string $heading, string $state ): void {
		$html   = $this->render_notice( $code, false );
		$action = 'Inspect the installed version, activation state and Booster management before using Connect an installed plugin or Connect an installed theme, or retrying.';

		self::assert_contains_all( $html, array( 'notice-warning', '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">' . $heading . '</div>' ) );
		self::assert_omits_all( $html, array( '<p><strong>' . $heading . '</strong></p>', 'data-ran-booster-package-success' ) );
		self::assert_order( $html, array( $heading, $state, $action ), $code );
		self::assertSame( 1, substr_count( $html, $action ) );
		if ( 'installed_but_unmanaged' !== $code ) {
			self::assert_omits_all( $html, array( 'A package is present', 'was installed' ) );
		}
	}

	public function test_release_check_failure_notice_renders_summary_in_title_part_and_detail_in_description(): void {
		foreach ( array( 'refresh_check_failed', 'refresh_rejected', 'refresh_skipped_disabled', 'refresh_skipped_forced_off' ) as $code ) {
			$expected             = FeedbackFlash::check_result( $code );
			$expected_detail_html = FeedbackFlash::check_result_detail_html( $code );
			self::assertIsArray( $expected );
			self::assertNotSame( '', $expected[2] );

			$html = $this->render_notice( $code, false );

			self::assertStringContainsString(
				'<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">' . $expected[1] . '</div>',
				$html,
				$code
			);
			self::assertMatchesRegularExpression(
				'/<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>' . preg_quote( $expected_detail_html, '/' ) . '<\/p>\s*<\/div>/',
				$html,
				$code
			);
			self::assertStringNotContainsString( '<p>' . $expected[1] . '</p>', $html, $code );
		}
	}

	public function test_release_check_and_credential_failure_notices_link_activity_and_provider_credentials_only_with_authority(): void {
		// Package-filtered Activity link for release check failures.
		$activity_html = $this->render_notice( 'refresh_check_failed', false, 'plugin', 'example/example.php', provider_code: 'gh' );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) ) . '">Activity</a>',
			$activity_html
		);

		// Provider Credentials link for rejected-credential notices when CredentialAuthority::held() is true.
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

	/** @return list<array{string, string, string}> */
	public static function installation_review_outcomes(): array {
		return array(
			array( 'installed_but_unmanaged', 'Package present, Booster management not established', 'A package is present, but Booster did not establish management for it.' ),
			array( 'management_state_uncertain', 'Installation outcome needs review', 'Booster could not confirm the final installation or management state.' ),
			array( 'wordpress_uncertain', 'Installation outcome needs review', 'Booster could not confirm the final installation or management state.' ),
			array( 'installation_cleanup_failed', 'Installation outcome needs review', 'Booster could not confirm the installation or management state after finalization failed.' ),
		);
	}

	public function test_captured_source_pane_keeps_installation_review_notice(): void {
		$this->set_conflict_result( 'installation_cleanup_failed' );
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection(), 'release_asset' );

		self::assert_contains_all(
			$html,
			array(
				'Installation outcome needs review',
				'Inspect the installed version, activation state and Booster management',
			)
		);
		self::assertSame( 1, substr_count( $html, 'Installation outcome needs review' ) );
	}

	public function test_other_operation_notices_keep_success_and_diagnostic_behavior(): void {
		$success = $this->render_notice( 'installed', true );
		self::assert_contains_all(
			$success,
			array(
				'data-ran-booster-feedback',
				'data-feedback-key="installed"',
				'data-intent="success"',
				'The published release was installed and is now managed by Booster.',
			)
		);
		self::assertStringNotContainsString( 'Installation outcome needs review', $success );

		$failure = $this->render_notice( 'preflight_unavailable', false );
		self::assert_contains_all(
			$failure,
			array(
				'notice-error',
				'data-feedback-key="preflight_unavailable"',
				'role="alert"',
				'Why this happened and how to fix it',
				'Open Troubleshooting',
			)
		);
		self::assertStringNotContainsString( 'Installation outcome needs review', $failure );
	}

	public function test_conflict_result_has_actionable_fallback_without_generic_diagnostics(): void {
		$html = $this->render_notice( 'release_repository_conflict', false );
		self::assert_contains_all(
			$html,
			array(
				'Releases require exclusive use of this repository.',
				'their files can stay installed.',
				'notice-warning',
			)
		);
		self::assert_omits_all( $html, array( 'Published release status needs attention.', '<details>' ) );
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

	private function readiness_actions( string $html ): string {
		if ( 1 !== preg_match( '~<div class="ran-booster-readiness-actions">[\s\S]*?</section>~', $html, $matches ) ) {
			self::fail( 'The Release readiness actions row must render.' );
		}
		return $matches[0];
	}

	public function test_inactive_recheck_stays_visible_focusable_and_explained(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) ) );
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset', 'plugin' ) );
		$actions  = $this->readiness_actions( $html );

		self::assertSame( 1, preg_match_all( '/<form[\s>]/', $actions ), 'The readiness footer band holds one Check now form.' );
		self::assert_contains_all( $actions, array( '>Check now</button>', 'data-ran-booster-readiness-actions-end' ) );
		self::assert_omits_all( $actions, array( 'Recheck eligibility', 'Check releases', 'update-core.php', 'Open WordPress updates' ) );
		self::assert_omits_all( $html, array( 'Refresh releases', 'Manage release workflow', 'Open repository' ) );

		// When status is unavailable on Branch, the Switch to releases Check button stays visible and disabled.
		$unavailable_html = $this->render_display_settings( new PackageProjection( 'branch', 'plugin' ) );
		self::assertMatchesRegularExpression( '~<button[^>]*data-ran-booster-switch-recheck[^>]*aria-disabled="true"[^>]*>Check</button>~', $unavailable_html );
		self::assert_contains_all(
			$unavailable_html,
			array(
				'Published release status is temporarily unavailable. Try again.',
				'aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>',
			)
		);
	}

	/** @return list<array{'plugin'|'theme'}> */
	public static function eligible_branch_types(): array {
		return array( array( 'plugin' ), array( 'theme' ) );
	}

	#[DataProvider( 'eligible_branch_types' )]
	public function test_eligible_branch_can_recheck_release_eligibility( string $type ): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', $type ) ) );
		$html     = $this->render_section( $controls, new PackageProjection( 'branch', $type ) );
		self::assertMatchesRegularExpression( '~<button[^>]*data-ran-booster-switch-recheck[^>]*aria-disabled="false"[^>]*>Check</button>~', $html );
		self::assertStringContainsString( 'name="action" value="ran_booster_release_switch_check"', $html );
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
		self::assert_omits_all(
			$html,
			array(
				'Browse releases',
				'data-ran-booster-branch-preview',
				'Refresh releases',
				'data-ran-booster-managed-release-review',
				'Check stable releases',
			)
		);
		// GET query strings never trigger remote calls on Branch packages.
		$_GET['ran_booster_release_list']                  = 'stable';
		$_GET['_ran_booster_release_list_nonce']['stable'] = 'nonce-for-' . $tracking->nonce_action( 'list_candidates', $type, $status->identifier(), 3, 'stable' );
		$this->render_section( $controls, $package );
		self::assertCount( 0, $tracking->calls );
	}

	public function test_branch_browse_renders_real_disabled_options_for_each_track(): void {
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
			$html     = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection( 'branch', 'plugin' ) );
			self::assertCount( 0, $tracking->calls, 'Rendering Switch to releases never calls provider on page load.' );
			self::assert_omits_all( $html, array( 'data-ran-booster-managed-release-review', 'data-ran-booster-switch-check-url' ) );
			self::assert_contains_all(
				$html,
				array(
					'hx-post="/wp-admin/admin-post.php" hx-target="#ran-booster-switch-to-releases-panel" hx-swap="outerHTML show:none" hx-sync="this:replace"',
					'name="action" value="ran_booster_release_switch_check"',
					'preflight-plugin-example\/example.php-3-' . $channel,
				)
			);
		}
	}

	public function test_browse_preview_is_read_only_and_stays_open_for_managed_source(): void {
		$status                           = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking                         = new ReleaseTrackingFacadeDouble( $status );
		$tracking->candidate_list         = new RepositoryReleaseCandidateList( array() );
		$_GET['ran_booster_release_list'] = 'prerelease';
		$_GET['_ran_booster_release_list_nonce']['prerelease'] = 'nonce-for-' . $tracking->nonce_action( 'list_candidates', 'plugin', $status->identifier(), 3, 'prerelease' );
		$html = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection( 'release_asset', 'plugin' ) );

		self::assertCount( 1, $tracking->calls );
		self::assertSame( 'list_candidates', $tracking->calls[0][0] );
		self::assert_contains_all( $html, array( 'Preview track: no published releases found in this lookup.', 'data-ran-booster-managed-release-channel="stable"' ) );
		self::assertMatchesRegularExpression( '/<details id="ran-booster-release-track-settings"[^>]* open>/', $html );
		self::assertStringNotContainsString( 'id="ran-booster-browse-track"', $html );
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

	public function test_ineligible_release_track_is_visibly_bounded_and_explains_why_it_is_disabled(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection() );

		self::assert_contains_all(
			$html,
			array(
				'ran-booster-switch-releases-disclosure',
				'ran-booster-release-track-control is-disabled" disabled',
				'data-ran-booster-ui-switch="release-channel"',
				'Adds alpha, beta and release-candidate builds to the release offered here and to update offers.',
				'Missing from the installed package header.',
				'<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Add this exact header, deploy the corrected package, then check again:</div>',
				'Update URI: https://github.com/example/example',
			)
		);
		self::assertSame( 1, preg_match_all( '/<input id="ran-booster-release-channel" type="checkbox" role="switch"[^>]*disabled/', $html ) );
		self::assert_omits_all(
			$html,
			array(
				'Not ready for releases',
				'<p><strong>Add this exact header, deploy the corrected package, then check again:</strong></p>',
				'data-ran-booster-managed-release-browser',
			)
		);
	}

	public function test_managed_release_track_presents_current_and_alternative_as_one_control(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'stable' ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-ui-switch="release-channel"',
				'Include preview releases',
				'name="release_channel" value="prerelease"',
				'name="release_channel_switch" value="1"',
				'Adds alpha, beta and release-candidate builds to the releases below and to update offers.',
				'data-ran-booster-toggle-save',
				'>Save setting</button>',
			)
		);
		self::assert_omits_all( $html, array( 'ran-booster-release-track-option', 'does not install or downgrade', 'Use published releases' ) );
		self::assertSame( 1, preg_match( '/<form id="ran-booster-release-track-form".*?<\/form>/s', $html, $track_form ) );
		$track_form_html = $track_form[0] ?? '';
		self::assertNotSame( '', $track_form_html );
		self::assertStringNotContainsString( 'type="hidden" name="release_channel"', $track_form_html );
	}

	public function test_managed_release_track_form_opts_into_the_shared_submit_busy_state(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'stable' ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assertSame( 1, preg_match( '/<form id="ran-booster-release-track-form"[^>]*data-ran-booster-submit-busy/', $html ) );
		if ( 1 !== preg_match( '/<button id="ran-booster-save-release-channel" type="submit"[^>]*data-ran-booster-toggle-save[^>]*>Save setting<\/button>/', $html, $button ) ) {
			self::fail( 'The managed release track form must render a Save setting submit button for no-JS and error fallback.' );
		}
		self::assert_contains_all(
			$button[0],
			array(
				'data-ran-booster-busy-label="Saving…"',
				'data-ran-booster-busy-message="Saving the release track. This can take a few seconds."',
			)
		);
		self::assertStringContainsString( '<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>', $html );
	}

	public function test_branch_release_track_radios_do_not_opt_into_the_submit_busy_state(): void {
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection(), 'release_asset' );

		self::assertSame( 1, preg_match( '/<form id="ran-booster-release-track-form"/', $html ) );
		self::assertSame( 0, preg_match( '/<form id="ran-booster-release-track-form"[^>]*data-ran-booster-submit-busy/', $html ) );
	}

	public function test_branch_use_releases_button_carries_a_busy_label_and_the_form_announces_it(): void {
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection(), 'release_asset' );

		if ( 1 !== preg_match( '/<button[^>]*data-ran-booster-use-releases [^>]*>Use releases<\/button>/', $html, $button ) ) {
			self::fail( 'Expected the Use releases button.' );
		}
		self::assert_contains_all(
			$button[0],
			array(
				'data-ran-booster-busy-label="Switching…"',
				'data-ran-booster-busy-message="Switching to published releases. This can take a few seconds."',
			)
		);
		self::assertSame( 1, preg_match( '/<form id="ran-booster-release-track-form".*?<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status><\/span><\/form>/s', $html ) );
	}

	public function test_readiness_actions_carry_busy_labels_and_each_form_announces_once(): void {
		foreach ( array( 'release_asset', 'branch' ) as $source ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $source, channel: 'stable' ) ) );
			$html     = $this->render_section( $controls, new PackageProjection( $source ) );

			$label = 'branch' === $source ? 'Check' : 'Check now';
			if ( 'branch' === $source ) {
				if ( 1 !== preg_match( '/<form[^>]*data-ran-booster-switch-check-form[^>]*>.*?<button[^>]*>' . preg_quote( $label, '/' ) . '<\/button>\s*<\/form>/s', $html, $match ) ) {
					self::fail( 'Expected Check button inside HTMX check form without duplicate aria-live status for branch.' );
				}
				self::assertStringNotContainsString( 'data-ran-booster-switch-check-status', $html );
			} elseif ( 1 !== preg_match( '/<button[^>]*>' . preg_quote( $label, '/' ) . '<\/button>\s*(?:<span id="ran-booster-release-(?:recheck|readiness-check)-reason"[^>]*>[^<]*<\/span>\s*<\/span>\s*)?<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status><\/span>\s*<\/form>/', $html, $match ) ) {
				self::fail( 'Expected ' . $label . ' to be the last control before its form status for ' . $source . '.' );
			}
			self::assert_contains_all(
				$match[0],
				array(
					'data-ran-booster-busy-label="Checking…"',
					'data-ran-booster-busy-message="Checking published releases and readiness. This can take a few seconds."',
				),
				$source
			);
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
				'ran-booster-release-track-control is-disabled',
				'<form id="ran-booster-release-track-form"',
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
				'data-ran-booster-managed-release-browser-disabled="true"',
				'data-ran-booster-release-gate-notice',
				'Published release status is temporarily unavailable. Try again.',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'ran-booster-release-track-option is-current',
				'name="action" value="ran_booster_release_change_channel"',
				'Published release controls are temporarily unavailable.',
				'Version 1.0.0 is installed',
				'data-ran-booster-managed-release-list-nonce',
				'Use published releases',
			)
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_managed_browser_uses_saved_identity_and_keeps_word_press_as_installer(): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_list       = new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ),
				new RepositoryReleaseCandidate( '41', 'v0.9.0', '0.9.0', false, '2026-08-19T09:00:00Z', array( 'example.zip' ) ),
			)
		);
		$tracking->candidate_inspection = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example-plugin', '1.2.0', 'https://example.test/releases/v1.2.0', 'v1.2.0', '1.2.0', 'newer' );
		$controls                       = ReleaseManagementFixture::controls( $tracking );
		$html                           = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-managed-release-placeholder' ) );
		self::assertSame( 2, substr_count( $html, 'class="ran-booster-release-candidate ran-booster-release-candidate--placeholder"' ) );
		self::assertSame( 2, substr_count( $html, '<input type="radio" disabled tabindex="-1">' ) );
		self::assertSame( 2, substr_count( $html, 'class="ran-booster-release-candidate__skeleton"></span>' ) );
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-managed-release-browser',
				'class="ran-booster-release-candidates ran-booster-release-candidates--pending hide-if-no-js" aria-hidden="true" data-ran-booster-managed-release-placeholder>',
				'<p class="ran-booster-release-candidates__heading">Available published releases</p>',
				'<p class="ran-booster-release-candidates__note">Checking published releases…</p>',
				'<p class="ran-booster-release-candidates__note" data-ran-booster-managed-release-no-js-note>Enable JavaScript to browse and review individual published releases here, or use Check now above.</p>',
				'data-ran-booster-managed-release-list-form',
				'data-ran-booster-managed-release-inspect-form',
				'<div id="ran-booster-managed-release-review-stage" hidden data-ran-booster-managed-release-chosen></div>',
				'data-ran-booster-managed-release-older="true"',
				'<strong>Repository access</strong>',
				'<strong>Installed identity and Update URI</strong>',
				'<strong>Repository has published releases</strong>',
				'<strong>Latest release has one ZIP</strong>',
				'<strong>ZIP folder matches this plugin</strong>',
				'<strong>Update URI header</strong>',
				'<strong>Version header matches tag</strong>',
				'<strong>Compatible with this site</strong>',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'Review the latest eligible release and the installed version.',
				'Published releases appear here once releases are in use.',
				'data-ran-booster-managed-release-review',
				'Downgrades are unavailable because package data migrations may not be reversible.',
				'downgrades-url',
				'<strong>Release status</strong>',
				'<strong>Package root</strong>',
				'<strong>Installation route</strong>',
				'Install published plugin',
			)
		);

		$list = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates' ) );
		self::assertTrue( $list['successful'] );
		self::assertSame( 'newer', $list['data']['candidates'][0]['version_relationship'] );
		self::assertSame( 'older', $list['data']['candidates'][1]['version_relationship'] );
		self::assertSame( array( 'list_candidates', 'plugin', 'example/example.php', 3, 'stable' ), $tracking->calls[0] );

		$inspect = $controls->process_managed_browser_request(
			'inspect_candidate',
			$this->managed_request( 'inspect_candidate' ) + array(
				'release_id'  => '42',
				'release_tag' => 'v1.2.0',
			)
		);
		self::assertTrue( $inspect['successful'] );
		self::assertSame( '1.0.0', $inspect['data']['installed_version'] );
		self::assertSame(
			array(
				'available'  => false,
				'release_id' => '',
				'version'    => '',
			),
			$inspect['data']['native_offer']
		);
		self::assertSame( array( 'inspect_candidate', 'plugin', 'example/example.php', 3, '42', 'v1.2.0', 'stable' ), $tracking->calls[1] );
	}

	public function test_managed_browser_allows_older_releases_for_manual_packages_on_production_without_settings_link(): void {
		self::load_release_version();
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		foreach ( array(
			'manual'    => 'true',
			'automatic' => 'false',
		) as $policy => $expected_older ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: $policy ) ) );
			$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );
			self::assertStringContainsString( 'data-ran-booster-managed-release-older="' . $expected_older . '"', $html, $policy );
			self::assertStringNotContainsString( 'downgrades-url', $html, $policy );
		}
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
		$GLOBALS['ran_booster_read_only_check']['answer'] = array(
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
	public function test_chosen_install_nonces_accept_both_valid_ticks_and_reject_invalid_nonces( int $tick ): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_inspection = self::ready_preflight( '1.0.0' );
		$controls                       = ReleaseManagementFixture::controls( $tracking );
		$request                        = $this->inspect_request( $tracking, tag: 'v1.0.0' );
		$forged                         = array( '_wpnonce' => 'forged' );

		self::assertSame( 'invalid_request', $controls->process_managed_browser_request( 'inspect_candidate', $forged + $request )['code'] );
		$chosen = $controls->process_managed_browser_request( 'inspect_candidate', $request )['data']['chosen_install'];

		self::prime_install_filter( self::installed_answer() );
		self::assertStringContainsString( 'invalid_request', $controls->process_admin_post_request( 'install_chosen', $forged + array_merge( $request, $chosen ) ) );
		self::assertSame( array(), $GLOBALS['ran_booster_read_only_check']['calls'] );
		self::assertStringContainsString( 'chosen_installed', $controls->process_admin_post_request( 'install_chosen', array_merge( $request, $chosen ) ) );
		self::assertCount( 1, $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_manual_package_can_install_an_older_stable_release_on_production(): void {
		require_once __DIR__ . '/PersistedOfferVersionWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$tracking                                     = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', installed_version: '1.0.1' ) );
		$tracking->candidate_inspection               = self::ready_preflight( '1.0.0' );
		$controls                                     = ReleaseManagementFixture::controls( $tracking );
		$request                                      = $this->inspect_request( $tracking, tag: 'v1.0.0' );
		$older                                        = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertSame( 'older', $older['data']['version_relationship'] );

		self::prime_install_filter( self::installed_answer() );
		$post = array_merge( $request, $older['data']['chosen_install'], array( 'confirm_older' => '1' ) );
		self::assertStringContainsString( 'chosen_installed', $controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array( true ), array_column( $GLOBALS['ran_booster_read_only_check']['calls'], 7 ), 'The install is confirmed as older.' );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ), 'Published releases are never paused.' );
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
		$status                         = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'release_asset',
			3,
			'101',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
			installed_version: $installed,
			channel: 'prerelease'
		);
		$tracking                       = new ReleaseTrackingFacadeDouble( $status );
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

	/** @return array<string,array{string,string,string}> */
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
			$tracking->set_status(
				new ReleaseTrackingStatus(
					'plugin',
					'example/example.php',
					'release_asset',
					3,
					'101',
					'manual',
					new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/example/example', 'example-plugin' ),
					new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example-plugin', '1.2.0', 'https://example.test/releases/v1.2.0' ),
					'example-plugin',
					'1.2.0',
					'1.2.0'
				)
			);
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

	public function test_managed_browser_remains_available_when_native_updater_status_cannot_be_read(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', failure_code: 'release_runtime_unavailable' ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assert_contains_all(
			$html,
			array(
				'This server cannot currently run the published-release validator.',
				'data-ran-booster-managed-release-browser',
				'>Check now</button>',
			)
		);
		self::assert_omits_all( $html, array( 'Refresh releases', 'data-ran-booster-managed-release-review' ) );

		$footer_html = $this->render_source_actions( $controls );
		self::assert_contains_all( $footer_html, array( 'data-ran-booster-managed-release-review', 'aria-disabled="true"', 'Open WordPress updates' ) );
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

	/** @return iterable<string,array{string,string,string,string,list<string>}> */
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
				'aria-disabled="true"',
				'href="https://example.test/wp-admin/update-core.php">Open WordPress updates</a>',
			)
		);
		self::assertStringContainsString( ( 'plugin' === $type ? 'plugins' : 'theme' ) . '=' . $identifier, rawurldecode( $html ) );
		$before_review = strstr( $html, 'data-ran-booster-managed-release-review', true );
		self::assertStringNotContainsString( ' hidden', is_string( $before_review ) ? $before_review : '' );
		self::assertStringNotContainsString( 'Check now', $html );

		$package     = new PackageProjection( 'release_asset', $type );
		$status_html = $this->render_display_settings( $package, $status );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', $status_html );
		self::assertStringNotContainsString( 'Published release inspected', $status_html );
		self::assertSame( array(), $tracking->calls );

		foreach ( $required_capabilities as $capability ) {
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( $capability );
			self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier ), $capability );
		}
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-native-update', $this->render_source_actions( $controls, $type, $identifier, 4 ) );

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
		self::assertStringContainsString( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', $this->render_display_settings( $package, $status ) );
	}

	/** @return iterable<string,array{string,string,string,string}> */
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
		self::assert_contains_all(
			$action,
			array(
				'aria-disabled="true"',
				'data-ran-booster-review-available="0"',
				'Resolve the repository notice above before reviewing a release.',
			)
		);
		self::assertSame( array(), $tracking->calls );
	}

	public function test_package_operation_actions_render_disabled_when_wordpress_holds_no_offer(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', update_available: true ) ) );
		$html     = trim( $this->render_source_actions( $controls ) );

		// No Update now link without an offer; Review stays visible and disabled with its no-JS reason, and Open WordPress updates sits on the right.
		self::assert_omits_all( $html, array( 'data-ran-booster-managed-release-native-update', '>Update now</a>' ) );
		self::assert_contains_all(
			$html,
			array(
				'class="ran-booster-update-source__footer-start"',
				'class="ran-booster-update-source__footer-end"',
				'data-ran-booster-managed-release-review',
				'data-ran-booster-review-available="1"',
				'aria-disabled="true"',
				'aria-describedby="ran-booster-managed-release-review-reason"',
				'Select a release from the list above to review it. Requires JavaScript.',
				'>Review release</button>',
				'href="https://example.test/wp-admin/update-core.php">Open WordPress updates</a>',
			)
		);

		foreach ( array( array( 'branch', 'branch' ), array( 'branch', 'release_asset' ), array( 'release_asset', 'branch' ) ) as $sources ) {
			self::assertSame( '', trim( $this->render_source_actions( $controls, saved_source: $sources[0], viewed_source: $sources[1] ) ), implode( '/', $sources ) );
		}
	}

	#[DataProvider( 'package_types' )]
	public function test_managed_picker_callbacks_preserve_listing_observations_and_digest_failure( string $type, string $identifier ): void {
		$report = array(
			'scanned_count' => 3,
			'dropped_count' => 1,
			'drops'         => array(
				array(
					'release_identity' => '40',
					'tag'              => 'release-1.2',
					'reason'           => 'tag_not_version',
				),
			),
			'truncated'     => false,
		);
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type, channel: $channel ) );
			$controls                       = ReleaseManagementFixture::controls( $tracking );
			$request                        = $this->managed_request( 'list_candidates', $channel );
			$request['expected_type']       = $type;
			$request['expected_identifier'] = $identifier;
			$request['_wpnonce']            = 'nonce-for-release-tracking-list_candidates-' . $type . '-' . $identifier . '-3-' . $channel;
			foreach ( array( array(), array( new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ) ) ) as $candidates ) {
				$tracking->candidate_list = new RepositoryReleaseCandidateList( $candidates, true, $report );
				$result                   = $controls->process_managed_browser_request( 'list_candidates', $request );
				self::assertTrue( $result['successful'] );
				self::assertSame( array() === $candidates ? 'no_releases' : 'release_candidates_available', $result['code'] );
				self::assertTrue( $result['data']['search_exhausted'] );
				self::assertSame( 3, $result['data']['diagnostics']['scanned_count'] );
				self::assertSame(
					array(
						array(
							'reason' => 'tag_not_version',
							'tag'    => 'release-1.2',
						),
					),
					$result['data']['diagnostics']['drops']
				);
			}
		}
		$tracking->candidate_inspection = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'example', reason_code: 'digest_missing' );
		$request['_wpnonce']            = 'nonce-for-release-tracking-inspect_candidate-' . $type . '-' . $identifier . '-3-' . $channel;
		$request['release_id']          = '42';
		$request['release_tag']         = 'v1.2.0';
		$result                         = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertFalse( $result['successful'] );
		self::assertSame( array( 'rejection_reason' => 'digest_missing' ), $result['data'] );
		$tracking->after_candidate_inspection = static function () use ( $tracking, $type ): void {
			$tracking->set_status( ReleaseManagementFixture::status( 'branch', $type ) );
		};
		$result                               = $controls->process_managed_browser_request( 'inspect_candidate', $request );
		self::assertSame( 'source_changed', $result['code'] );
		self::assertSame( array(), $result['data'] );
	}

	public function test_managed_browser_separates_empty_stable_and_preview_tracks_from_read_failures(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array() );
		$controls                 = ReleaseManagementFixture::controls( $tracking );

		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			$list = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates', $channel ) );
			self::assertTrue( $list['successful'] );
			self::assertSame( 'no_releases', $list['code'] );
			self::assertSame( $channel, $list['data']['channel'] );
			self::assertSame( array(), $list['data']['candidates'] );
		}
	}

	/** @return array<string, array{list<array{string, string, bool}>}> */
	public static function managed_browser_preview_lists(): array {
		return array(
			'mixed stable and prerelease' => array(
				array(
					array( '42', '1.2.0', false ),
					array( '41', '1.2.0-rc.1', true ),
					array( '40', '1.2.0-beta.1', true ),
				),
			),
			'all stable list'             => array(
				array(
					array( '42', '1.2.0', false ),
					array( '41', '1.1.0', false ),
				),
			),
		);
	}

	/** @param list<array{string, string, bool}> $specs */
	#[DataProvider( 'managed_browser_preview_lists' )]
	public function test_managed_browser_preview_preserves_stable_and_prerelease_candidates( array $specs ): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'prerelease' ) );
		$tracking->candidate_list = new RepositoryReleaseCandidateList(
			array_map(
				static fn ( array $spec ): RepositoryReleaseCandidate => new RepositoryReleaseCandidate( $spec[0], 'v' . $spec[1], $spec[1], $spec[2], '2026-08-20T09:00:00Z', array( 'example.zip' ) ),
				$specs
			)
		);
		$list                     = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates', 'prerelease' ) );

		self::assertTrue( $list['successful'] );
		self::assertSame( 'release_candidates_available', $list['code'] );
		self::assertSame( 'prerelease', $list['data']['channel'] );
		self::assertSame( array_map( static fn ( array $spec ): string => 'v' . $spec[1], $specs ), array_column( $list['data']['candidates'], 'tag' ) );
		self::assertSame( array_column( $specs, 2 ), array_column( $list['data']['candidates'], 'prerelease' ) );
	}

	/** @return array<string,string> */
	private function managed_request( string $operation, string $channel = 'stable' ): array {
		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'release_channel'          => $channel,
			'_wpnonce'                 => 'nonce-for-release-tracking-' . $operation . '-plugin-example/example.php-3-' . $channel,
		);
	}

	#[DataProvider( 'package_types' )]
	public function test_release_managed_rows_and_actions_have_plugin_theme_parity( string $type, string $identifier ): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', $type, update_available: true ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'release_asset', $type );
		$rows     = array(
			$identifier => array(
				'name'   => 'Example',
				'status' => '',
			),
		);

		$presented = $controls->filter_management_rows( $rows, $type, array( $package ) );
		$actions   = $controls->filter_management_actions( array( 'settings' => array( 'label' => 'Settings' ) ), $type, $package );

		self::assertSame( array( $identifier ), $tracking->last_identifiers );
		self::assertNotSame( $rows, $presented );
		self::assertArrayHasKey( 'ran-booster-release:native-update', $actions );
		self::assertSame( 'https://example.test/wp-admin/update-core.php', $actions['ran-booster-release:native-update']['url'] );
		self::assertStringNotContainsString( 'release_deployments', (string) \RAN\Admin\ReleaseManagement\wp_json_encode( array( $presented, $actions ) ) );
	}

	/** @return iterable<string, array{string,string}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php' );
		yield 'theme' => array( 'theme', 'example-theme' );
	}

	public function test_branch_and_throwing_status_paths_add_no_management_presentation(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$rows     = array( 'example/example.php' => array( 'name' => 'Example' ) );

		self::assertSame( $rows, $controls->filter_management_rows( $rows, 'plugin', array( new PackageProjection( 'branch' ) ) ) );
		self::assertSame( 0, $tracking->status_list_reads );

		$tracking->throw_on_status = true;
		self::assertSame(
			array(
				'example/example.php' => array(
					'name'   => 'Example',
					'status' => 'Published release status is temporarily unavailable. Try again.',
					'badges' => array(
						array(
							'label' => 'Release status unavailable',
							'tone'  => 'warning',
						),
					),
				),
			),
			$controls->filter_management_rows( $rows, 'plugin', array( new PackageProjection( 'release_asset' ) ) )
		);
		$actions = $controls->filter_management_actions( array( 'settings' => array( 'label' => 'Settings' ) ), 'plugin', new PackageProjection( 'release_asset' ) );
		self::assertSame( array( 'label' => 'Settings' ), $actions['settings'] );
		self::assertSame( 'link', $actions['ran-booster-release:refresh']['type'] );
		self::assertSame( '', $actions['ran-booster-release:refresh']['url'] );
		self::assertTrue( $actions['ran-booster-release:refresh']['disabled'] );
		self::assertArrayNotHasKey( 'hidden', $actions['ran-booster-release:refresh'] );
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

	public function test_nested_branch_disables_published_release_choice_without_offering_branch_recovery(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( eligibility_code: ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED ) )
		);
		$choice   = $controls->filter_source_choices(
			array(
				'release_asset' => array(
					'heading'     => 'Published releases',
					'description' => '',
					'url'         => '',
					'disabled'    => false,
				),
			),
			'edit',
			'plugin',
			new PackageProjection(),
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php'
		);

		self::assertTrue( $choice['release_asset']['disabled'] );
		self::assert_contains_all( $choice['release_asset']['description'], array( 'repository root', 'continue using Branch deployments' ) );
		self::assertStringNotContainsString( 'Return to Branch', $choice['release_asset']['description'] );
	}

	#[DataProvider( 'nested_package_types' )]
	public function test_nested_branch_readiness_explains_that_branch_remains_available( string $type ): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', $type, ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'branch', $type ) );

		self::assert_contains_all(
			$html,
			array(
				'<strong>Installed identity and Update URI</strong>',
				'This package uses a repository subdirectory.',
				'aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason">Use releases</button>',
				'>Check</button>',
			)
		);
		self::assert_order( $html, array( 'Installed identity and Update URI', 'Use releases' ), $type );
		self::assertDoesNotMatchRegularExpression( '/class="[^"]*\\bran-booster-source-transition\\b/', $html );
		self::assert_omits_all(
			$html,
			array(
				'>Branch currently active.',
				'Use branch',
				'Releases currently active.',
				'Branch cannot be selected',
				'Return to Branch',
				'Add this exact header',
				'The repository provider does not support published releases.',
				'The saved repository needs attention.',
				'<strong>Update URI</strong>',
			)
		);
	}

	/** @return array<string,array{string}> */
	public static function nested_package_types(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'theme'  => array( 'theme' ),
		);
	}

	public function test_missing_update_uri_still_offers_the_exact_header_remediation(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', ReleaseTrackingEligibility::MISSING_UPDATE_URI ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection(), 'release_asset' );

		self::assert_contains_all( $html, array( 'Add this exact header', 'Update URI: https://github.com/example/example' ) );
	}

	#[DataProvider( 'update_uri_remediation_cases' )]
	public function test_update_uri_gate_appears_once_after_the_action_and_before_the_checklist_for_plugins_and_themes( string $type, string $eligibility_code, string $readiness_message ): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', $type, $eligibility_code ) )
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'branch', $type ) );

		self::assert_order(
			$html,
			array(
				'id="ran-booster-switch-to-releases-heading"',
				'Installed identity and Update URI',
				'ran-booster-release-remediation',
				'Use releases',
			),
			$type
		);
		self::assertStringNotContainsString( '>Branch currently active.', $html );
		self::assert_contains_all( $html, array( $readiness_message, 'Update URI: https://github.com/example/example', 'data-copy-value-tools', 'Copy Update URI header' ) );
	}

	/** @return array<string,array{string,string,string}> */
	public static function update_uri_remediation_cases(): array {
		return array(
			'plugin missing URI'    => array( 'plugin', ReleaseTrackingEligibility::MISSING_UPDATE_URI, 'Missing from the installed package header.' ),
			'plugin mismatched URI' => array( 'plugin', ReleaseTrackingEligibility::MISMATCHED_UPDATE_URI, 'Does not match the configured repository.' ),
			'theme missing URI'     => array( 'theme', ReleaseTrackingEligibility::MISSING_UPDATE_URI, 'Missing from the installed package header.' ),
			'theme mismatched URI'  => array( 'theme', ReleaseTrackingEligibility::MISMATCHED_UPDATE_URI, 'Does not match the configured repository.' ),
		);
	}

	public function test_nested_published_release_renders_only_the_return_to_branch_recovery(): void {
		$controls = ReleaseManagementFixture::controls(
			new ReleaseTrackingFacadeDouble(
				ReleaseManagementFixture::status( 'release_asset', 'plugin', ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, false, 'stable', 'subdirectory_not_supported' )
			)
		);
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assert_omits_all(
			$html,
			array(
				'Installation route',
				'Native WordPress Updates.',
				'<strong>Release status</strong>',
				'The repository provider does not support published releases.',
				'The saved repository needs attention.',
			)
		);
		self::assert_contains_all(
			$html,
			array(
				'<strong>Installed identity and Update URI</strong>',
				'<strong>Repository has published releases</strong>',
				'Why this happened and how to fix it',
				'data-ran-booster-use-branch-ready="false"',
				'class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid" aria-disabled="false">Check branch',
			)
		);
		self::assertSame( 1, substr_count( $html, '>Check branch</button>' ) );
		self::assert_order( $html, array( '>Check branch</button>', 'Installed identity and Update URI' ) );
		self::assertSame( 1, preg_match_all( '/class="[^"]*\\bran-booster-source-transition\\b[^"]*"/', $html ) );
		self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-switch-to-branch"[^>]*\bopen\b/', $html );
	}

	public function test_ordinary_published_release_renders_switch_to_branch_disclosure_first_and_closed(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ) );
		$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assert_order(
			$html,
			array(
				'data-ran-booster-ui-disclosure="package-switch-to-branch" data-ran-booster-ui-disclosure-density="compact"',
				'data-ran-booster-ui-disclosure="package-release-readiness"',
				'data-ran-booster-ui-disclosure="package-release-track"',
			)
		);
		self::assert_contains_all(
			$html,
			array(
				'ran-booster-release-pane--direct',
				'<div class="ran-booster-release-stack">',
				'>Switch to branch</h3>',
				'data-ran-booster-return-lookup',
				'>Look up</button>',
				'data-ran-booster-use-branch-ready="false"',
				'>Check branch</button>',
				'is-neutral is-outline" data-ran-booster-return-cancel>Cancel</a>',
				'<template data-ran-booster-return-webhook-readiness><!-- ran-booster:return-branch-webhook-readiness --></template>',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'Deploy when new packages are released.',
				'aria-labelledby="ran-booster-source-tab-release_asset"',
				'Switch this package back to a Git branch.',
				'<!-- ran-booster:retained-branch-readiness -->',
				'Branch readiness',
				'Releases currently active.',
				'Branch currently active.',
			)
		);
		self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-switch-to-branch"[^>]* open\b/', $html );
		// The webhook rows only reach Step 1 as an inert template for the enhanced readiness step.
		self::assertSame( 1, substr_count( $html, '<!-- ran-booster:return-branch-webhook-readiness -->' ) );
	}

	public function test_published_release_branch_view_renders_no_duplicate_return_panel(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ) );
		self::assertSame( '', $this->render_section( $controls, new PackageProjection( 'release_asset' ), 'branch' ) );
	}

	public function test_eligible_branch_transition_action_follows_readiness_and_the_release_track_and_submits_its_form(): void {
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );

		self::assert_order(
			$html,
			array(
				'id="ran-booster-switch-to-releases-heading"',
				'Installed identity and Update URI',
				'<form id="ran-booster-release-track-form"',
				'data-ran-booster-release-channel-control',
				'>Use releases<',
			)
		);
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-source-transition',
				'form="ran-booster-release-track-form" data-ran-booster-use-releases data-ran-booster-use-releases-ready="true" aria-disabled="false">Use releases',
				'ran-booster-switch-panel__footer',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'form="ran-booster-release-track-form" disabled',
				'ran-booster-source-switch-bar',
				'Branch currently active.',
				'Initial release track',
				'id="ran-booster-browse-track"',
				'Activate Releases to change the release track.',
				'Uses saved package settings. Save any edits before switching.',
				'Automatic resets to Manual.',
			)
		);
		self::assertStringNotContainsString( 'aria-describedby', substr( $html, (int) strpos( $html, 'data-ran-booster-use-releases ' ), 200 ) );
		self::assertDoesNotMatchRegularExpression( '/class="[^"]*\\bran-booster-source-transition\\b/', $html );
		self::assertSame( 1, substr_count( $html, '>Use releases<' ) );
		self::assertSame( 1, preg_match( '/<span class="ran-booster-reason-tooltip">\s*<button[^>]*data-ran-booster-use-releases /', $html ), 'A ready action carries no reason tooltip hook.' );
	}

	public function test_switch_sentence_names_the_saved_preview_track(): void {
		$html = $this->render_display_settings( new PackageProjection(), ReleaseManagementFixture::status(), 'prerelease', array( 'enable' => 'nonce' ) );

		self::assertMatchesRegularExpression( '/<input id="ran-booster-release-channel" type="checkbox" role="switch"[^>]*checked=/', $html );
		self::assert_omits_all( $html, array( 'Branch currently active.', 'ran-booster-source-switch-bar' ) );
	}

	public function test_not_ready_switch_bar_stays_visible_aria_disabled_with_a_reason_tooltip(): void {
		$html = $this->render_display_settings( new PackageProjection(), ReleaseManagementFixture::status( eligibility_code: 'missing_update_uri' ), 'stable' );

		self::assert_omits_all( $html, array( 'ran-booster-source-switch-bar', 'Branch currently active.' ) );
		if ( 1 !== preg_match( '/<button[^>]*data-ran-booster-use-releases [^>]*>Use releases<\/button>/', $html, $button ) ) {
			self::fail( 'The Use releases button must stay visible.' );
		}
		self::assert_contains_all( $button[0], array( 'aria-disabled="true"', 'form="ran-booster-release-track-form"', 'aria-describedby="ran-booster-release-use-releases-reason"' ) );
		self::assertDoesNotMatchRegularExpression( '/\sdisabled(=|\s|>)/', $button[0] );
		self::assert_contains_all(
			$html,
			array(
				'<span class="ran-booster-reason-tooltip" data-ran-booster-reason-tooltip>',
				'id="ran-booster-release-use-releases-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-use-releases-reason hidden>Available once the readiness checks pass.</span>',
			)
		);
	}

	public function test_switch_bar_appears_only_on_the_tab_of_the_inactive_source(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'stable' ) ) );
		$package  = new PackageProjection( 'release_asset' );

		// Releases active: uses inline Switch to branch disclosure instead of a source switch bar.
		$releases_tab = $this->render_section( $controls, $package );
		self::assert_omits_all( $releases_tab, array( 'ran-booster-source-switch-bar', 'Use releases' ) );
		self::assertStringContainsString( 'data-ran-booster-switch-to-branch-panel', $releases_tab );
		self::assertSame( '', $this->render_section( $controls, $package, 'branch' ) );

		// Branch active: uses inline Switch to releases disclosure instead of a source switch bar.
		$branch_active_view = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );
		self::assert_omits_all( $branch_active_view, array( 'ran-booster-source-switch-bar', 'Use branch', 'Releases currently active.' ) );
		self::assertStringContainsString( 'data-ran-booster-switch-to-releases-panel', $branch_active_view );
	}

	public function test_switch_bar_sits_at_the_top_of_the_releases_pane_under_its_description(): void {
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );

		self::assert_order(
			$html,
			array(
				'data-ran-booster-ui-disclosure="package-switch-to-releases"',
				'data-ran-booster-switch-readiness-list',
				'data-ran-booster-use-releases ',
			)
		);
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-use-releases ' ) );
		self::assertStringNotContainsString( 'ran-booster-source-switch-bar', $html );
	}

	public function test_error_result_keeps_the_switch_bar_with_the_notice_above_it(): void {
		$this->set_conflict_result( 'source_changed' );
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );

		self::assert_order(
			$html,
			array(
				'data-ran-booster-release-notices',
				'Package settings changed after this browser page was opened.',
				'>Use releases<',
			)
		);
		self::assertMatchesRegularExpression( '/<details\s+id="ran-booster-switch-to-releases"[^>]*\sopen\b/', $html, 'Error result keeps Switch to releases open.' );
	}

	public function test_error_result_on_the_branch_tab_keeps_the_return_bar_below_the_notice(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'stable' ) ) );
		$this->set_conflict_result( 'source_changed' );
		$html = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assert_order( $html, array( 'data-ran-booster-release-notices', 'class="ran-booster-release-return-form ran-booster-source-transition"' ) );
		self::assert_contains_all( $html, array( 'Package settings changed after this browser page was opened.', '>Check branch<' ) );
	}

	public function test_return_to_branch_notice_reports_unavailable_readback(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ) );
		$this->set_conflict_result( 'branch_switch_unavailable' );
		$html = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );

		self::assertStringContainsString( 'Booster could not verify the switch to Branch. Reload this page to check the current source.', $html );
		self::assertStringNotContainsString( 'The WordPress package updater lock blocked', $html );
	}

	public function test_success_result_shows_the_notice_and_no_switch_bar_on_the_now_active_source(): void {
		// Use releases succeeded: Releases is active, so its result renders at top of page with no switch bar inside Advanced.
		$controls        = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: 'stable', revision: 4 ) ) );
		$package         = new PackageProjection( 'release_asset', revision_value: 4 );
		$_GET            = $this->query_of( $controls->process_admin_post_request( 'enable', $this->request( 'enable' ) + array( 'confirm_switch' => '1' ) ) );
		$_GET['page']    = 'ran-booster-plugins';
		$_GET['package'] = $package->identifier();
		$top_html        = $this->render_controls_notice( $controls );
		$releases_html   = $this->render_section( $controls, $package );
		self::assertStringContainsString( 'Switched to releases. Version 1.0.0 is installed. Updates are set to Manual.', $top_html );
		self::assert_omits_all( $releases_html, array( 'Switched to releases.', 'ran-booster-source-switch-bar', 'Use releases' ) );

		// Use branch succeeded: Branch is active, so its tab has the notice and no bar.
		$this->set_conflict_result( 'branch_restored', true );
		$branch_html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );
		self::assertStringContainsString( 'Switched to Branch. The chosen branch build was installed and Updates are set to Manual.', $branch_html );
		self::assert_omits_all( $branch_html, array( 'ran-booster-source-switch-bar', 'Use branch' ) );
	}

	public function test_branch_release_status_row_is_neutral_only_while_releases_are_not_tracked(): void {
		$render = function ( string $source, string $failure = '', ?string $eligibility = null ): string {
			$status = null === $eligibility
				? ReleaseManagementFixture::status( $source, 'plugin', failure_code: $failure )
				: ReleaseManagementFixture::status( $source, 'plugin', $eligibility, failure_code: $failure );
			$double = new ReleaseTrackingFacadeDouble( $status );
			$double->store_check( 'succeeded', 'no_newer_candidate' );

			return $this->render_section( ReleaseManagementFixture::controls( $double ), new PackageProjection( $source ), 'release_asset' );
		};

		$branch = $render( 'branch' );
		self::assertSame( 'is-pending', $this->readiness_gate( $branch, 'repository_access' )['state'] );
		self::assertSame( 'Not checked yet.', $this->readiness_gate( $branch, 'repository_access' )['text'] );
		self::assertSame( 'is-ok', $this->readiness_gate( $render( 'release_asset' ), 'repository_access' )['state'] );
		self::assertSame( 'is-ok', $this->readiness_gate( $render( 'release_asset' ), 'single_zip' )['state'] );
		self::assertSame( 'is-pending', $this->readiness_gate( $render( 'release_asset' ), 'site_compatibility' )['state'] );
		self::assertSame( 'is-error', $this->readiness_gate( $render( 'release_asset', 'release_unavailable' ), 'published_releases' )['state'] );
		self::assertSame( 'is-error', $this->readiness_gate( $render( 'branch', 'release_unavailable' ), 'repository_access' )['state'] );
		self::assertSame( 'is-pending', $this->readiness_gate( $render( 'branch', 'release_unavailable' ), 'published_releases' )['state'] );
		self::assertSame( 'is-error', $this->readiness_gate( $render( 'branch', 'repository_source_unavailable' ), 'repository_access' )['state'] );
	}

	/**
	 * @param array<string,mixed>                                           $arguments  Status arguments.
	 * @param array{id:int,status:string,reason:string,checked_at:int}|false|null $last_check The stored release check.
	 */
	private function render_release_view( array $arguments, string $operation_notice = '', array|false|null $last_check = null ): string {
		return $this->render_display_settings(
			new PackageProjection( 'release_asset' ),
			ReleaseManagementFixture::status( 'release_asset', 'plugin', ...$arguments ),
			operation_notice: $operation_notice,
			last_check: $last_check
		);
	}

	/** @return array{id:int,status:string,reason:string,checked_at:int} A stored check made at 2026-11-18 11:06 UTC. */
	private static function stored_check( string $status = 'succeeded', string $reason = 'no_newer_candidate', int $id = 1 ): array {
		return array(
			'id'         => $id,
			'status'     => $status,
			'reason'     => $reason,
			'checked_at' => 1795000000,
		);
	}

	/** @return array{state:string,text:string} One rendered readiness gate row's state class and plain text. */
	private function readiness_gate( string $html, string $key ): array {
		$pattern = '/<li class="ran-booster-readiness-item ([^"]+)" data-ran-booster-readiness-gate="' . preg_quote( $key, '/' ) . '">.*?<strong>[^<]+<\/strong>\s*<span>(.*?)<\/span>\s*<\/li>/s';
		if ( 1 !== preg_match( $pattern, $html, $m ) ) {
			self::fail( 'Expected the ' . $key . ' readiness gate row.' );
		}
		return array(
			'state' => trim( $m[1] ),
			'text'  => html_entity_decode( trim( (string) preg_replace( '/<[^>]*>/', '', $m[2] ) ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ),
		);
	}

	private function readiness_panel( string $html ): string {
		$start = strpos( $html, '<details id="ran-booster-release-readiness"' );
		$end   = strpos( $html, '</details>', (int) $start );
		if ( false === $start || false === $end ) {
			self::fail( 'Expected the readiness disclosure.' );
		}
		return substr( $html, $start, $end - $start + strlen( '</details>' ) );
	}

	public function test_release_status_notice_sits_under_the_operation_notice_above_the_readiness_panel(): void {
		$operation = '<div class="notice notice-success" data-test-operation-notice><p>Release tracking enabled.</p></div>';
		foreach ( array( $operation, '' ) as $notice ) {
			$html = $this->render_release_view(
				array(
					'failure_code'     => 'release_unavailable',
					'preflight_reason' => 'release_incompatible',
				),
				$notice
			);

			$needles = array( 'data-ran-booster-release-status-notice', '<details id="ran-booster-release-readiness"' );
			if ( '' !== $notice ) {
				array_unshift( $needles, 'data-test-operation-notice' );
				self::assertSame( 1, substr_count( $html, 'data-ran-booster-release-notices' ) );
			}
			self::assert_order( $html, $needles );
			$panel = $this->readiness_panel( $html );
			self::assert_omits_all( $panel, array( 'data-ran-booster-release-notices', 'class="notice', 'Why this happened and how to fix it' ) );
			self::assertStringContainsString( 'Why this happened and how to fix it', $html );
		}
	}

	public function test_release_failure_states_use_accurate_wording_and_never_the_old_message(): void {
		$cases = array(
			'no_releases'          => array( 'No eligible releases were found in this search.', 'Review the release picker for skipped releases and the selected track, then use Check releases.', 'published_releases', 'single_zip' ),
			'release_incompatible' => array( 'A published release was found, but it does not have exactly one package ZIP, or its header or Update URI does not match.', 'exactly one package ZIP asset', 'single_zip', 'zip_folder' ),
			''                     => array( 'Booster could not confirm an eligible published release for this track.', 'make sure it has one package ZIP', 'published_releases', 'single_zip' ),
		);
		foreach ( $cases as $reason => $expected ) {
			$html = $this->render_release_view(
				array(
					'failure_code'     => 'release_unavailable',
					'preflight_reason' => (string) $reason,
				)
			);
			self::assert_contains_all( $html, array( $expected[0], $expected[1], '<code>release_unavailable</code>' ), (string) $reason );
			self::assert_omits_all( $html, array( 'No matching published release is available yet.', 'then recheck eligibility' ), (string) $reason );
			self::assertSame( 'is-error', $this->readiness_gate( $html, $expected[2] )['state'], (string) $reason );
			self::assertSame( 'is-pending', $this->readiness_gate( $html, $expected[3] )['state'], (string) $reason );
		}
	}

	public function test_up_to_date_release_status_is_amber_metadata_only_without_a_warning_notice(): void {
		$html = $this->render_release_view( array(), last_check: self::stored_check() );

		self::assert_contains_all( $html, array( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );
		self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-release-readiness"[^>]* open>/', $html );
		foreach ( array( 'repository_access', 'installed_identity', 'published_releases', 'single_zip' ) as $verified_gate ) {
			self::assertSame( 'is-ok', $this->readiness_gate( $html, $verified_gate )['state'], $verified_gate );
		}
		foreach ( array( 'zip_folder', 'update_uri_header', 'version_header', 'site_compatibility' ) as $uninspected_gate ) {
			$gate = $this->readiness_gate( $html, $uninspected_gate );
			self::assertSame( 'is-pending', $gate['state'], $uninspected_gate );
			self::assertSame( 'Checked when the latest release ZIP is inspected.', $gate['text'], $uninspected_gate );
		}
		self::assert_omits_all( $html, array( 'data-ran-booster-release-status-notice', 'Why this happened and how to fix it', 'Use Check releases to look for a newer version.' ) );
	}

	/** @return array<string,array{0:string}> */
	public static function disabled_check_states(): array {
		return array(
			// Disabled packages without a stored check never claim anything about newer releases.
			'checked'       => array( '2026-07-24T20:00:00+00:00' ),
			'never checked' => array( '' ),
		);
	}

	#[DataProvider( 'disabled_check_states' )]
	public function test_a_disabled_package_status_makes_no_claim_about_newer_releases( string $last_checked_at ): void {
		$html = $this->render_release_view(
			array(
				'deployment_policy' => 'disabled',
				'last_checked_at'   => $last_checked_at,
			)
		);

		self::assertSame( 'is-pending', $this->readiness_gate( $html, 'repository_access' )['state'] );
		self::assert_omits_all( $html, array( 'ewer eligible release', 'Use Check releases to look for a newer version.' ) );
	}

	public function test_a_disabled_package_status_and_its_newer_release_notice_do_not_contradict(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) );
		$tracking->refresh_result             = ReleaseTrackingResult::failed( 'refresh_newer_while_off', 'Published release information was not offered.', detail: '0.2.2', check_reason: 'newer_release_observed' );
		$controls                             = ReleaseManagementFixture::controls( $tracking );
		$_GET                                 = $this->query_of( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );
		$notice                               = $this->render_controls_notice( $controls );
		$status                               = $this->readiness_panel( $this->render_release_view( array( 'deployment_policy' => 'disabled' ) ) );

		self::assertStringContainsString( 'Newer release 0.2.2 available. Updates are off for this package.', $notice );
		self::assertStringNotContainsString( 'No newer', $status );
	}

	public function test_a_disabled_package_list_row_makes_no_claim_about_newer_releases(): void {
		$package = new PackageProjection( 'release_asset' );
		$status  = ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' );
		$rows    = ( new ReleaseManagementDisplay() )->present_management( array( $package->identifier() => array() ), 'plugin', array( $package ), array( $package->identifier() => $status ) );

		self::assertSame( 'Version 1.0.0 is installed. Updates are off for this package.', $rows[ $package->identifier() ]['status'] );
	}

	#[DataProvider( 'update_uri_failure_pairs' )]
	public function test_an_update_uri_failure_the_eligibility_check_states_shows_one_sentence( string $eligibility_code, string $failure_code, string $sentence ): void {
		$package = new PackageProjection( 'release_asset' );
		$status  = ReleaseManagementFixture::status( 'release_asset', eligibility_code: $eligibility_code, failure_code: $failure_code );
		$html    = $this->render_display_settings( $package, $status );
		$rows    = ( new ReleaseManagementDisplay() )->present_management( array( $package->identifier() => array() ), 'plugin', array( $package ), array( $package->identifier() => $status ) );

		self::assertSame( 1, substr_count( $html, $sentence ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-release-status-notice', 'Published release status needs attention.', 'Why this happened and how to fix it' ) );
		self::assertSame( $sentence, $rows[ $package->identifier() ]['status'] );
	}

	/** @return array<string,array{string,string,string}> */
	public static function update_uri_failure_pairs(): array {
		return array(
			'missing'    => array( 'missing_update_uri', 'github_updater_installed_header_missing', 'This package header does not declare an Update URI for its configured repository.' ),
			'mismatched' => array( 'mismatched_update_uri', 'github_updater_installed_update_uri_mismatch', 'This package header Update URI does not match its configured repository.' ),
		);
	}

	#[DataProvider( 'unpaired_installed_failures' )]
	public function test_an_installed_failure_the_eligibility_check_does_not_state_uses_its_actionable_bucket( string $eligibility_code, string $failure_code, string $expected_sentence, string $expected_docs_anchor ): void {
		$package = new PackageProjection( 'release_asset' );
		$status  = ReleaseManagementFixture::status( 'release_asset', eligibility_code: $eligibility_code, failure_code: $failure_code );
		$html    = $this->render_display_settings( $package, $status );
		$rows    = ( new ReleaseManagementDisplay() )->present_management( array( $package->identifier() => array() ), 'plugin', array( $package ), array( $package->identifier() => $status ) );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-release-status-notice' ) );
		self::assert_contains_all( $html, array( $expected_sentence, 'Why this happened and how to fix it', 'tab=documentation#' . $expected_docs_anchor ) );
		self::assertStringNotContainsString( 'Published release status needs attention.', $html );
		self::assertSame( $expected_sentence, $rows[ $package->identifier() ]['status'] );
	}

	/** @return array<string,array{string,string,string,string}> */
	public static function unpaired_installed_failures(): array {
		return array(
			'eligible package'          => array( 'eligible', 'github_updater_installed_header_missing', 'The installed plugin or theme is missing a required header (such as Version or Update URI).', 'ran-booster-release-requirements' ),
			'unreadable installed file' => array( 'missing_update_uri', 'github_updater_installed_file_unreadable', 'The installed package files or folder layout do not meet WordPress release-update requirements.', 'ran-booster-package-requirements' ),
			'other eligibility code'    => array( 'mismatched_update_uri', 'github_updater_installed_header_missing', 'The installed plugin or theme is missing a required header (such as Version or Update URI).', 'ran-booster-release-requirements' ),
		);
	}

	public function test_release_managed_package_shows_exact_update_uri_header_line_for_missing_or_mismatched_header(): void {
		foreach ( array(
			'plugin' => 'main plugin file header',
			'theme'  => 'style.css in the theme header',
		) as $type => $file_hint ) {
			$package = new PackageProjection( 'release_asset', $type );
			$html    = $this->render_display_settings(
				$package,
				ReleaseManagementFixture::status( 'release_asset', eligibility_code: 'missing_update_uri', failure_code: 'github_updater_installed_header_missing' )
			);
			self::assert_contains_all(
				$html,
				array(
					'Add this exact header, deploy the corrected package, then check again:',
					$file_hint,
					'Update URI: https://github.com/example/example',
					'Copy Update URI header',
				),
				$type
			);

			// When Update URI is valid (eligible) and Version or another header is missing, do not show the Update URI copy box.
			$missing_version_html = $this->render_display_settings(
				$package,
				ReleaseManagementFixture::status( 'release_asset', eligibility_code: 'eligible', failure_code: 'github_updater_installed_header_missing' )
			);
			self::assert_omits_all( $missing_version_html, array( 'Copy Update URI header', 'ran-booster-release-remediation' ), $type );
			self::assert_contains_all( $missing_version_html, array( 'missing a required header (such as Version or Update URI)', 'Version and Update URI header' ), $type );
		}
	}

	public function test_every_github_updater_code_maps_to_an_actionable_bucket_with_docs_link(): void {
		$generic = 'Published release status needs attention.';
		$buckets = array(
			'ran-booster-release-requirements|logging' => array(
				'github_updater_declaration_invalid',
				'github_updater_repository_locator_invalid',
				'github_updater_repository_identity_invalid',
				'github_updater_maximum_artifact_bytes_invalid',
				'github_updater_installed_header_missing',
				'github_updater_installed_header_ambiguous',
				'github_updater_installed_header_invalid',
				'github_updater_installed_update_uri_mismatch',
				'github_updater_release_incompatible',
			),
			'ran-booster-package-requirements|logging' => array(
				'github_updater_installed_file_invalid',
				'github_updater_installed_file_missing',
				'github_updater_installed_file_unreadable',
				'github_updater_installed_file_not_regular',
				'github_updater_installed_file_symlink',
				'github_updater_installed_file_outside_root',
				'github_updater_installed_file_root_ambiguous',
				'github_updater_installed_file_changed',
				'github_updater_plugin_root_level_unsupported',
				'github_updater_theme_header_file_invalid',
				'github_updater_theme_nested_identity_unsupported',
			),
			'|logging'                                 => array(
				'github_updater_provider_code_invalid',
				'github_updater_release_channel_invalid',
				'github_updater_update_policy_invalid',
				'github_updater_credential_resolver_invalid',
				'github_updater_unsupported_provider',
				'github_updater_target_declaration_conflict',
				'github_updater_target_composition_failed',
			),
			'ran-booster-requirements|installation'    => array( 'github_updater_installed_requirement_incompatible' ),
			'ran-booster-release-runtime|installation' => array(
				'github_updater_activation_boundary_missed',
				'github_updater_runtime_environment_invalid',
				'github_updater_runtime_selection_inactive',
				'github_updater_runtime_load_failed',
				'github_updater_runtime_handoff_invalid',
				'github_updater_protocol_conflict_inactive',
				'github_updater_status_unavailable',
			),
		);

		$display = new ReleaseManagementDisplay();
		$package = new PackageProjection( 'release_asset' );
		$unique  = array();
		$checked = 0;
		foreach ( $buckets as $spec => $bucket_codes ) {
			list( $anchor, $panel ) = explode( '|', $spec );
			foreach ( $bucket_codes as $code ) {
				++$checked;
				$status = ReleaseManagementFixture::status( 'release_asset', eligibility_code: 'eligible', failure_code: $code );
				$html   = $this->render_display_settings( $package, $status );
				$rows   = $display->present_management( array( $package->identifier() => array() ), 'plugin', array( $package ), array( $package->identifier() => $status ) );

				self::assertNotSame( $generic, $rows[ $package->identifier() ]['status'], $code );
				self::assert_omits_all( $html, array( $generic, 'Ask the site administrator' ), $code );
				if ( '' === $anchor ) {
					self::assert_omits_all( $html, array( 'Read documentation', 'tab=documentation#' ), $code );
				} else {
					self::assertStringContainsString( 'tab=documentation#' . $anchor, $html, $code );
				}
				self::assert_contains_all( $html, array( 'tab=troubleshooting&amp;panel=' . $panel, '<code>' . $code . '</code>' ), $code );
				$unique[ $rows[ $package->identifier() ]['status'] ] = true;
			}
		}
		self::assertSame( 35, $checked );
		// 9 distinct short messages across the 8 buckets (header bucket distinguishes missing required headers vs mismatched Update URI).
		self::assertGreaterThanOrEqual( 6, count( $unique ) );
		self::assertLessThanOrEqual( 9, count( $unique ) );
	}

	public function test_every_native_updater_failure_code_routes_through_single_source_copy_without_generic_fallback(): void {
		$generic_status = 'Published release status needs attention.';
		$generic_notice = 'The published release operation could not be completed.';
		$failure_codes  = array(
			'acquisition_failed',
			'acquisition_identity_invalid',
			'archive_changed_before_extraction',
			'archive_encrypted',
			'archive_entry_limit',
			'archive_entry_unreadable',
			'archive_file_identity_mismatch',
			'archive_header_duplicate',
			'archive_header_missing',
			'archive_header_unreadable',
			'archive_metadata_identity_mismatch',
			'archive_path_duplicate',
			'archive_path_unsafe',
			'archive_php_requirement_incompatible',
			'archive_root_mismatch',
			'archive_size_limit',
			'archive_target_policy_invalid',
			'archive_unreadable',
			'archive_update_uri_mismatch',
			'archive_version_mismatch',
			'archive_wordpress_requirement_incompatible',
			'archive_zip_extension_unavailable',
			'binding_fence_lost',
			'descriptor_admission_rejected',
			'download_digest_mismatch',
			'download_size_mismatch',
			'installed_file_changed',
			'installed_file_missing',
			'installed_file_not_regular',
			'installed_file_outside_root',
			'installed_file_symlink',
			'installed_file_unreadable',
			'installed_header_ambiguous',
			'installed_header_invalid',
			'installed_header_missing',
			'installed_requirement_incompatible',
			'installed_update_uri_mismatch',
			'outcome_uncertain',
			'policy_blocked',
			'remote_release_changed',
			'runtime_liveness_lost',
			'runtime_package_identity_invalid',
			'staged_package_identity_invalid',
			'target_is_working_copy',
			'unverified_install_result',
			'unverified_pre_download',
			'unverified_pre_download_result',
			'unverified_pre_install',
		);

		$display = new ReleaseManagementDisplay();
		$package = new PackageProjection( 'release_asset' );
		foreach ( $failure_codes as $code ) {
			$status        = ReleaseManagementFixture::status( 'release_asset', eligibility_code: 'eligible', failure_code: $code );
			$settings_html = $this->render_display_settings( $package, $status );
			$rows          = $display->present_management( array( $package->identifier() => array() ), 'plugin', array( $package ), array( $package->identifier() => $status ) );
			$notice_html   = $this->render_notice( $code, false );

			self::assertNotSame( $generic_status, $rows[ $package->identifier() ]['status'], $code );
			self::assertStringNotContainsString( $generic_status, $settings_html, $code );
			self::assert_omits_all( $notice_html, array( $generic_status, $generic_notice ), $code );
			self::assert_contains_all( $notice_html, array( 'Why this happened and how to fix it', '<code>' . $code . '</code>' ), $code );
		}

		// Spot-check single-source DeploymentOutcomeMessage parity on representative native failure codes.
		foreach ( array(
			'acquisition_failed'            => 'archive_download_failed',
			'binding_fence_lost'            => 'deployment_snapshot_changed',
			'outcome_uncertain'             => 'restoration_uncertain',
			'descriptor_admission_rejected' => 'restoration_uncertain',
			'runtime_liveness_lost'         => 'restoration_uncertain',
			'policy_blocked'                => 'policy_blocked',
			'remote_release_changed'        => 'deployment_snapshot_changed',
			'target_is_working_copy'        => 'target_is_working_copy',
			'unverified_pre_install'        => 'worker_stopped',
			'unverified_install_result'     => 'restoration_uncertain',
		) as $native_code => $outcome_code ) {
			$status = ReleaseManagementFixture::status( 'release_asset', eligibility_code: 'eligible', failure_code: $native_code );
			$rows   = $display->present_management( array( $package->identifier() => array() ), 'plugin', array( $package ), array( $package->identifier() => $status ) );
			self::assertSame( DeploymentOutcome::message_for_code( $outcome_code ), $rows[ $package->identifier() ]['status'], $native_code );
		}

		// Post-execution / uncertain codes must give recovery & inspection guidance with NO premature retry advice.
		foreach ( array( 'descriptor_admission_rejected', 'runtime_liveness_lost', 'outcome_uncertain', 'unverified_install_result' ) as $uncertain_code ) {
			$uncertain_html = $this->render_notice( $uncertain_code, false );
			self::assert_contains_all( $uncertain_html, array( 'Booster could not verify the final package state after the deployment.', 'Plugins or Themes', 'Activity' ), $uncertain_code );
			self::assert_omits_all( $uncertain_html, array( 'then retry', 'policy blocked', 'prepared the deployment' ), $uncertain_code );
		}
	}

	public function test_manual_and_automatic_packages_keep_the_up_to_date_wording(): void {
		foreach ( array( 'manual', 'automatic' ) as $policy ) {
			$html = $this->render_release_view( array( 'deployment_policy' => $policy ), last_check: self::stored_check() );
			self::assert_contains_all( $html, array( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ), $policy );
		}
	}

	public function test_a_status_with_no_check_in_this_request_is_neutral_and_never_claims_it_was_never_checked(): void {
		$html = $this->render_release_view( array( 'last_checked_at' => '' ) );

		self::assertSame( 'is-pending', $this->readiness_gate( $html, 'repository_access' )['state'] );
		self::assertSame( 'is-ok', $this->readiness_gate( $html, 'installed_identity' )['state'] );
		self::assertSame( 'is-pending', $this->readiness_gate( $html, 'published_releases' )['state'] );
		self::assertStringContainsString( '1 of 8 ready', $html );
		self::assert_omits_all(
			$html,
			array(
				'ewer eligible release was found',
				'data-ran-booster-release-status-notice',
				'No published release was found',
				'could not confirm an eligible published release',
				'No matching published release is available yet.',
			)
		);
	}

	public function test_automatic_branch_transition_shows_its_warning_only_at_the_top(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( deployment_policy: 'automatic' ) ) );
		$html     = $this->render_section( $controls, new PackageProjection(), 'release_asset' );

		self::assertStringContainsString( 'Installed identity and Update URI', $html );
		self::assert_omits_all( $html, array( 'Switching resets Automatic to Manual.', 'Booster will freshly validate a matching release' ) );
	}

	public function test_active_branch_pane_does_not_render_an_irrelevant_return_action(): void {
		$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );

		self::assertStringContainsString( 'data-ran-booster-switch-to-releases-panel', $html );
		self::assert_omits_all( $html, array( 'Use branch', 'Switch to branch', 'data-ran-booster-switch-to-branch-panel' ) );
	}

	public function test_missing_transition_nonce_disables_the_published_release_action_at_the_top(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->throw_on_nonce = true;
		$html                     = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection(), 'release_asset' );

		self::assert_contains_all(
			$html,
			array(
				'Use releases',
				'form="ran-booster-release-track-form" data-ran-booster-use-releases data-ran-booster-use-releases-ready="false" aria-disabled="true" aria-describedby="ran-booster-release-use-releases-reason"',
				'Published releases cannot be selected because source transition controls are temporarily unavailable.',
				'<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"',
			)
		);
		self::assertStringNotContainsString( '<select', $html );
	}

	public function test_missing_branch_status_renders_the_disabled_shell_and_single_top_gate_notice(): void {
		$tracking                  = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->throw_on_status = true;
		$html                      = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection(), 'release_asset' );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-release-gate-notice' ) );
		self::assert_contains_all( $html, array( 'Published release status is temporarily unavailable. Try again.', '<fieldset class="ran-booster-release-track-control is-disabled" disabled="disabled"' ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-managed-release-browser', 'Published release controls are temporarily unavailable.' ) );
	}

	public function test_overwritten_post_global_is_rejected_before_release_mutation(): void {
		$tracking      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls      = ReleaseManagementFixture::controls( $tracking );
		$original_post = $GLOBALS['_POST'] ?? array();

		try {
			foreach ( array( null, 'not-an-array', new stdClass() ) as $malformed ) {
				$GLOBALS['_POST'] = $malformed;
				self::assert_throws( RuntimeException::class, static fn () => $controls->handle_enable(), 'Expected native redirect.', 'native-redirect' );
				self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $GLOBALS['ran_booster_release_management_test_redirect'] );
				self::assertSame( array(), $tracking->calls );
			}
		} finally {
			$GLOBALS['_POST'] = $original_post;
		}
	}

	public function test_unknown_operation_is_rejected_before_any_release_mutation(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$url      = ReleaseManagementFixture::controls( $tracking )->process_admin_post_request( 'unknown', $this->request( 'enable' ) );

		self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $url );
		self::assertSame( array(), $tracking->calls );
	}

	public function test_direct_unknown_operation_keeps_the_existing_match_error_without_mutation(): void {
		$tracking   = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$operations = new ReleaseTrackingOperations( $tracking );

		self::assert_throws(
			UnhandledMatchError::class,
			static fn () => $operations->execute( 'unknown', 'plugin', 'example/example.php', 3, 'stable', 'nonce' ),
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
			// A confirmed release operation travels as a flash, not as signed query arguments; the switch is settled where it lands.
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

	public function test_package_settings_return_destination_uses_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		$url = ReleaseManagementFixture::controls()->process_admin_post_request( 'enable', array( 'release_channel' => 'stable' ) + $this->request( 'enable' ) );

		self::assertStringStartsWith( 'https://example.test/wp-admin/network/admin.php?', $url );
		self::assertStringContainsString( 'page=ran-booster-plugins', $url );
		self::assertSame( 'example/example.php', $this->query_of( $url )['package'] ?? null );
	}

	public function test_change_channel_uses_an_origin_relative_hx_location_and_keeps_native_redirect_absolute(): void {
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

	public function test_a_refresh_that_recorded_no_check_does_not_report_completion(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) );
		$outcome  = ( new ReleaseTrackingOperations( $tracking ) )->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );

		self::assertSame( 'refresh_unchecked', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );
	}

	public function test_a_refresh_that_recorded_a_check_still_reports_the_result(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$outcome  = ( new ReleaseTrackingOperations( $tracking, last_check: array( $tracking, 'last_check' ) ) )->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );

		self::assertSame( 'release_current', $outcome['code'] );
		self::assertTrue( $outcome['successful'] );
	}

	public function test_an_unchecked_refresh_shows_a_warning_that_agrees_with_the_status(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) ) );
		$_GET     = $this->query_of( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );
		$html     = $this->render_controls_notice( $controls );

		self::assert_contains_all( $html, array( 'Releases were not checked. Use Check releases to retry.', 'notice-warning' ) );
		self::assert_omits_all( $html, array( 'Release check complete.', 'notice-success' ) );
	}

	/** @return array<string, array{string, string, string, string}> Code, intent, snackbar text, inline detail. */
	public static function check_results_that_did_not_succeed(): array {
		return array(
			'disabled'     => array( 'refresh_skipped_disabled', 'info', 'Check not run. Updates are off for this package.', 'Nothing is wrong. Turn updates on in the package settings to check for releases.' ),
			'forced off'   => array( 'refresh_skipped_forced_off', 'info', 'Check not run. Site configuration turns updates off.', 'Site configuration blocks updates for every package' ),
			'recent'       => array( 'refresh_recent', 'info', 'Checked a moment ago.', '' ),
			'newer'        => array( 'refresh_newer_while_off', 'info', 'Newer release available. Updates are off for this package.', '' ),
			'current'      => array( 'refresh_current_while_off', 'info', 'Checked: no newer release. Updates are off for this package.', '' ),
			'not admitted' => array( 'refresh_unchecked', 'warning', 'Releases were not checked. Use Check releases to retry.', '' ),
			'rejected'     => array( 'refresh_rejected', 'warning', 'The newest release cannot be used.', 'Activity records the reason.' ),
			'failed'       => array( 'refresh_check_failed', 'error', 'The release check failed.', 'see Activity.' ),
		);
	}

	#[DataProvider( 'check_results_that_did_not_succeed' )]
	public function test_a_check_that_did_not_succeed_is_one_inline_notice_the_host_reads( string $code, string $intent, string $text, string $detail ): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->refresh_result             = ReleaseTrackingResult::failed( $code, 'Published release information was not checked.', check_reason: 'policy_disabled' );
		$controls                             = ReleaseManagementFixture::controls( $tracking );
		$_GET                                 = $this->query_of( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );

		// Any intent, info included, is one element: no flash item repeats the notice, so nothing depends on a stylesheet to hide a duplicate.
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
		self::assertSame( '', self::render_flash() );

		$inline = $this->render_controls_notice( $controls );
		self::assert_contains_all(
			$inline,
			array(
				'data-feedback-key="' . $code . '" role="' . ( 'error' === $intent ? 'alert' : 'status' ) . '"',
				'data-ran-booster-ui-notice-intent="' . $intent . '"',
				$text,
			)
		);
		self::assertSame( 1, substr_count( $inline, 'data-feedback-key' ) );
		self::assertStringContainsString( $detail, wp_strip_all_tags( $inline ) );
		if ( in_array( $code, array( 'refresh_rejected', 'refresh_check_failed' ), true ) ) {
			self::assertStringContainsString( 'panel=activity">Activity</a>', $inline );
		}
		self::assertStringNotContainsString( 'notice-success', $inline );
	}

	public function test_a_newer_release_found_while_updates_are_off_names_its_version_in_the_notice(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->refresh_result             = ReleaseTrackingResult::failed( 'refresh_newer_while_off', 'Published release information was not offered.', detail: '2.0.0-rc.1', check_reason: 'newer_release_observed' );
		$controls                             = ReleaseManagementFixture::controls( $tracking );
		$query                                = $this->query_of( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );
		$_GET                                 = $query;

		self::assertStringContainsString( '<p>Newer release 2.0.0-rc.1 available. Updates are off for this package.</p>', $this->render_controls_notice( $controls ) );

		// A tampered version breaks the signature, so the signed notice does not render.
		$_GET = array( 'ran_booster_release_detail' => '9.9.9' ) + $query;
		self::assertStringNotContainsString( '9.9.9', $this->render_controls_notice( $controls ) );
	}

	public function test_a_confirmed_check_releases_result_travels_as_a_flash_not_as_query_arguments(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$tracking                             = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls                             = ReleaseManagementFixture::controls( $tracking );
		$url                                  = $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) );
		$query                                = $this->query_of( $url );
		$_GET                                 = $query;

		self::assertStringNotContainsString( 'ran_booster_release_', $url );
		self::assertStringNotContainsString( 'complete', strtolower( rawurldecode( $url ) ) );
		self::assertSame( array( 'page' => 'ran-booster-plugins' ), $query );
		self::assertSame( array( 'release_check_current' ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] );
		self::assertSame( '', $this->render_controls_notice( $controls ) );
		self::assert_contains_all(
			self::render_flash(),
			array( 'data-feedback-key="release_check_current"', 'Release check complete. No newer eligible release was found.' )
		);
		self::assertSame( array( array( 'refresh', 'plugin', 'example/example.php', 3 ) ), $tracking->calls );
		self::assertSame( 2, $tracking->status_reads );
	}

	public function test_an_update_available_check_enqueues_the_update_code_and_no_redirect_arguments(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$controls                             = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', update_available: true ) ) );

		$url = $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) );

		self::assertStringNotContainsString( 'ran_booster_release_', $url );
		self::assertSame( array( 'release_check_update' ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] );
		$html = self::render_flash();
		self::assertStringNotContainsString( 'No newer eligible release', $html );
		self::assertStringContainsString( 'Release check complete.', $html );
	}

	public function test_the_fallback_and_the_inline_status_end_with_the_same_outcome_sentence(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		FeedbackFlash::enqueue( 'release_check_current' );
		$flash = trim( (string) preg_replace( '/<[^>]*>/', '', self::render_flash() ) );

		self::assertStringEndsWith( 'No newer eligible release was found.', $flash );
		$html = $this->render_release_view( array(), last_check: self::stored_check() );
		self::assert_contains_all( $html, array( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );
	}

	public function test_no_check_result_that_is_not_a_success_uses_the_flash(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$controls                             = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) ) );
		$warning                              = $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) );

		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
		$failure = $controls->process_admin_post_request( 'refresh', array( '_wpnonce' => 'wrong' ) + $this->request( 'refresh' ) );

		self::assertStringContainsString( 'ran_booster_release_result=refresh_unchecked', $warning );
		self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $failure );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
	}

	/** @return array<string, array{string, string, string}> */
	public static function settings_operation_successes(): array {
		return array(
			'change track'     => array( 'change_channel', 'release_channel_changed', 'Release track changed. The installed package was not changed and Automatic was reset to Manual.' ),
			'return to branch' => array( 'return_to_branch', 'branch_restored', 'Switched to Branch. The chosen branch build was installed and Updates are set to Manual.' ),
		);
	}

	#[DataProvider( 'settings_operation_successes' )]
	public function test_a_confirmed_settings_operation_travels_as_a_flash_with_the_shared_copy( string $operation, string $code, string $copy ): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$status                               = 'return_to_branch' === $operation ? ReleaseManagementFixture::status( 'release_asset' ) : ReleaseManagementFixture::status();
		$controls                             = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( $status ) );
		$request                              = array( 'release_channel' => 'stable' ) + ( 'return_to_branch' === $operation ? array( 'confirm_return' => '1' ) : array() ) + $this->request( $operation );

		$url = $controls->process_admin_post_request( $operation, $request );

		self::assertStringNotContainsString( 'ran_booster_release_', $url );
		self::assertSame( array( $code ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] );
		self::assertStringContainsString( 'data-feedback-key="' . $code . '" data-intent="success" role="status">' . $copy . '</div>', self::render_flash() );
		self::assertSame( $copy, FeedbackFlash::release_operation_success( $code ) );
	}

	/** @return array<string, array{string, string, string}> Source read back, shown text, absent text. */
	public static function switch_landings(): array {
		return array(
			'committed: read back on Releases'     => array( 'release_asset', 'Switched to releases. Version 1.0.0 is installed.', 'Booster hasn&#039;t confirmed' ),
			'refused or not yet committed: Branch' => array( 'branch', 'Booster hasn&#039;t confirmed the switch yet.', 'Switched to releases.' ),
		);
	}

	#[DataProvider( 'switch_landings' )]
	public function test_the_page_after_a_switch_says_enabled_only_when_it_reads_the_package_on_releases( string $source, string $shown, string $absent ): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		// The switch replied release_enabled; its source commits at the end of that request, or is refused there.
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( $source, channel: 'stable', revision: 'release_asset' === $source ? 4 : 3 ) ) );
		$url      = $controls->process_admin_post_request(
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
		// The switch lands on top of the package's settings page, which reads the package's status for this result.
		$top_notice = $this->render_controls_notice( $controls );
		self::assertStringContainsString( $shown, $top_notice );
		self::assertStringNotContainsString( $absent, $top_notice );
		if ( 'release_asset' === $source ) {
			self::assertSame( 1, substr_count( $top_notice, $shown ) );
			self::assert_contains_all( $top_notice, array( 'data-ran-booster-feedback', 'data-feedback-key="release_enabled" data-intent="success" role="status">' . $shown ) );
		} else {
			self::assertStringNotContainsString( 'data-feedback-key="release_enabled"', $top_notice );
			self::assertStringContainsString( 'notice-warning', $top_notice );
		}

		self::assertStringNotContainsString( $shown, $this->render_section( $controls, new PackageProjection( $source ) ) );
	}

	public function test_a_failed_settings_operation_keeps_its_inline_result_and_sets_no_flash(): void {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$url                                  = ReleaseManagementFixture::controls()->process_admin_post_request( 'enable', array( '_wpnonce' => 'wrong' ) + $this->request( 'enable' ) );

		self::assertStringContainsString( 'ran_booster_release_result=invalid_request', $url );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
	}

	/** @return array<string, array{string, string, string, string, string}> */
	public static function failed_enable_reasons(): array {
		return array(
			'no published release'             => array( 'no_releases', '', 'No eligible releases were found in this search.', 'Review the release picker for skipped releases and the selected track, then use Check releases.', 'release_unavailable' ),
			'missing published digest'         => array( 'digest_missing', '', 'The release ZIP has an invalid digest or is missing a required digest.', 'Publish a new release version with a valid ZIP digest, then use Check releases.', 'release_unavailable' ),
			'no package ZIP'                   => array( 'package_asset_missing', 'v0.4.0', 'Release v0.4.0 has no .zip package asset.', 'Publish a new release version with exactly one .zip package asset, then use Check releases.', 'release_unavailable' ),
			'more than one package ZIP'        => array( 'package_asset_ambiguous', 'v0.4.0', 'Release v0.4.0 has more than one .zip package asset.', 'Publish a new release version with only one .zip package asset, then use Check releases.', 'release_unavailable' ),
			'one ZIP, cause inside it'         => array( 'release_incompatible', 'v0.4.0', 'does not have exactly one package ZIP, or its header or Update URI does not match.', 'exactly one package ZIP asset', 'release_unavailable' ),
			'ZIP missing without its tag'      => array( 'package_asset_missing', '', 'The published release has no .zip package asset.', 'Publish a new release version with exactly one .zip package asset, then use Check releases.', 'release_unavailable' ),
			'ZIP ambiguous without its tag'    => array( 'package_asset_ambiguous', '', 'The published release has more than one .zip package asset.', 'Publish a new release version with only one .zip package asset, then use Check releases.', 'release_unavailable' ),
			'folder or main file mismatch'     => array( 'release_identity_mismatch', 'wrong-dir/wrong.php', 'The ZIP’s folder or main file (wrong-dir/wrong.php) does not match this package.', 'Publish a ZIP whose folder and main file name match this package, then use Check releases.', 'invalid_release_assets' ),
			'identity mismatch without a name' => array( 'release_identity_mismatch', '', 'The published release assets could not be validated.', 'Review the release, repository access', 'invalid_release_assets' ),
			'no reason (source guard)'         => array( '', '', 'Booster could not confirm an eligible published release for this track.', 'make sure it has one package ZIP', 'release_unavailable' ),
		);
	}

	#[DataProvider( 'failed_enable_reasons' )]
	public function test_failed_enable_reason_survives_the_signed_redirect_and_selects_the_displayed_copy( string $reason, string $detail, string $message, string $action, string $code ): void {
		$html = $this->render_enable_failure( $reason, $url, $detail, $code );

		self::assertSame( '' !== $reason, str_contains( $url, 'ran_booster_release_reason=' . $reason ) );
		self::assertSame( '' === $reason, ! str_contains( $url, 'ran_booster_release_reason' ) );
		self::assertSame( '' !== $detail, str_contains( $url, 'ran_booster_release_detail=' ) );
		self::assert_contains_all( $html, array( $message, $action, '<code>' . $code . '</code>' ) );
		if ( '' !== $reason ) {
			self::assertStringNotContainsString( 'Booster could not confirm an eligible published release', $html );
		}
	}

	public function test_a_forged_swapped_added_removed_or_oversized_detail_is_never_displayed(): void {
		$this->render_enable_failure( 'package_asset_missing', $url, 'v0.4.0' );
		$signed = $this->query_of( $url );
		$this->render_enable_failure( 'package_asset_missing', $reason_only_url );
		$reason_only = $this->query_of( $reason_only_url );
		$this->render_enable_failure( '', $plain_url );
		$plain = $this->query_of( $plain_url );

		$forgeries = array(
			'swapped'          => array( 'ran_booster_release_detail' => 'v9.9.9' ) + $signed,
			'removed'          => array_diff_key( $signed, array( 'ran_booster_release_detail' => true ) ),
			'added'            => $reason_only + array( 'ran_booster_release_detail' => 'v0.4.0' ),
			'added, no reason' => $plain + array( 'ran_booster_release_detail' => 'v0.4.0' ),
			'oversize'         => array( 'ran_booster_release_detail' => str_repeat( 'a', 121 ) ) + $signed,
			'control char'     => array( 'ran_booster_release_detail' => "v0.4.0\n" ) + $signed,
			'non ASCII'        => array( 'ran_booster_release_detail' => "v0.4.\u{202E}0" ) + $signed,
			'array'            => array( 'ran_booster_release_detail' => array( 'v0.4.0' ) ) + $signed,
		);
		foreach ( $forgeries as $name => $query ) {
			$_GET = $query;
			$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );
			self::assert_omits_all( $html, array( 'v9.9.9', 'has no .zip package asset', 'v0.4.' ), $name );
		}
	}

	public function test_a_detail_only_allows_characters_that_survive_a_redirect_query_string(): void {
		// WordPress add_query_arg does not encode new values and wp_safe_redirect strips characters outside a
		// fixed set, so a detail with + & # % " < > = ; \' $ would read back changed and fail the signature,
		// silently dropping the whole notice. Simulate both steps for every printable ASCII character.
		foreach ( range( 0x20, 0x7E ) as $ordinal ) {
			$value    = 'a' . chr( $ordinal ) . 'b';
			$location = str_replace( ' ', '%20', 'https://example.test/wp-admin/admin.php?k=' . $value );
			$location = (string) preg_replace( '/[^a-z0-9-~+_.?#=!&;,\/:%@$\|*\'()\[\]\\\\x80-\\xff]/i', '', $location );
			$parsed   = $this->query_of( $location );
			if ( '' !== ReleaseTrackingPreflight::detail( $value ) ) {
				self::assertSame( $value, $parsed['k'] ?? null, 'The allowed character ' . chr( $ordinal ) . ' must survive the redirect unchanged.' );
			}
		}
		foreach ( array( 'v1.0.0+build.1', 'a&b', 'a#b', 'a%b', 'a"b', '<b>v1</b>', 'a=b', 'a;b', "a'b", 'a$b' ) as $unsafe ) {
			self::assertSame( '', ReleaseTrackingPreflight::detail( $unsafe ), $unsafe );
		}
		foreach ( array( 'v0.4.0', 'v1.0.0-rc.1', 'example/example.php', 'found 1.2.0, expected 1.2.3' ) as $safe ) {
			self::assertSame( $safe, ReleaseTrackingPreflight::detail( $safe ), $safe );
		}
	}

	public function test_a_result_cannot_carry_an_unsafe_detail(): void {
		foreach ( array( str_repeat( 'a', 121 ), "v1\n", "v1\u{200B}", 'vé' ) as $detail ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn () => ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.', 'package_asset_missing', $detail ),
				'An unsafe detail was accepted.'
			);
			self::assertSame( '', ReleaseTrackingPreflight::detail( $detail ) );
		}
		self::assertSame( 'v0.4.0', ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.', 'package_asset_missing', 'v0.4.0' )->detail() );
	}

	public function test_a_result_without_reason_or_detail_still_verifies_against_the_original_signed_payload(): void {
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

	public function test_a_forged_added_removed_or_unknown_reason_is_never_displayed(): void {
		$this->render_enable_failure( 'release_incompatible', $url );
		$signed = $this->query_of( $url );
		$this->render_enable_failure( '', $plain_url );
		$plain = $this->query_of( $plain_url );

		$forgeries = array(
			'swapped'  => array( 'ran_booster_release_reason' => 'no_releases' ) + $signed,
			'removed'  => array_diff_key( $signed, array( 'ran_booster_release_reason' => true ) ),
			'added'    => $plain + array( 'ran_booster_release_reason' => 'release_incompatible' ),
			'unknown'  => array( 'ran_booster_release_reason' => 'bogus_reason' ) + $signed,
			'oversize' => array( 'ran_booster_release_reason' => str_repeat( 'a', 300 ) ) + $signed,
			'array'    => array( 'ran_booster_release_reason' => array( 'release_incompatible' ) ) + $signed,
		);
		foreach ( $forgeries as $name => $query ) {
			$_GET = $query;
			$html = $this->render_section( ReleaseManagementFixture::controls(), new PackageProjection() );
			self::assert_omits_all( $html, array( 'Booster could not confirm an eligible published release', 'single package ZIP asset', 'No published release was found' ), $name );
		}
	}

	public function test_a_result_cannot_carry_a_reason_outside_the_preflight_allow_list(): void {
		$this->expectException( InvalidArgumentException::class );
		ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.', 'not_a_reason' );
	}

	public function test_disabled_and_forced_off_switch_bar_disables_use_releases_without_preflight(): void {
		foreach ( array(
			'disabled'   => array(
				ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ) ) ),
				'Updates are disabled for this package. Set Updates to Manual to switch.',
			),
			'forced off' => array(
				ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual' ) ), updates_forced_off: static fn (): bool => true ),
				'Updates are turned off by this site&#039;s configuration, so this package can&#039;t switch to releases.',
			),
		) as $label => list( $controls, $expected_message ) ) {
			$html = $this->render_section( $controls, new PackageProjection(), 'release_asset' );
			self::assert_contains_all( $html, array( $expected_message, 'data-ran-booster-use-releases-ready="false" aria-disabled="true"' ), $label );
			self::assert_omits_all( $html, array( 'data-ran-booster-switch-preflight-url', 'source transition controls are temporarily unavailable' ), $label );
		}
	}

	public function test_ready_switch_bar_exposes_preflight_ajax_attributes_and_channel_nonces(): void {
		$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual' ) ) );
		$html     = $this->render_section( $controls, new PackageProjection(), 'release_asset' );

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-use-releases-ready="true" aria-disabled="false"',
				'data-ran-booster-switch-preflight-url="https://example.test/wp-admin/admin-post.php"',
				'data-ran-booster-switch-preflight-action="ran_booster_release_switch_preflight"',
			)
		);
		if ( 1 !== preg_match( '/data-ran-booster-switch-preflight-nonces="([^"]+)"/', $html, $matches ) ) {
			self::fail( 'Expected preflight nonces attribute.' );
		}
		self::assertSame(
			array(
				'stable'     => 'nonce-for-release-tracking-preflight-plugin-example/example.php-3-stable',
				'prerelease' => 'nonce-for-release-tracking-preflight-plugin-example/example.php-3-prerelease',
			),
			json_decode( html_entity_decode( $matches[1], ENT_QUOTES ), true )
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
		self::assertSame( 'The Git provider is limiting lookups from this site. Try again later. Or choose a dedicated lookup credential in provider settings.', $rate_limit['data']['message'] );
		self::assertSame( 'Or choose a dedicated lookup credential in provider settings.', $rate_limit['data']['message_suffix'] );
		self::assertArrayNotHasKey( 'rate_limit', $rate_limit['data'] );
		$unavailable->anonymous_rate_limit_provider = null;
		$unavailable->lookup_rate_limited           = true;
		$rate_limit                                 = $unavailable_controls->process_switch_preflight_request( $preflight_request() );
		self::assertSame( 'rate_limited', $rate_limit['code'] );
		self::assertSame( 'GitHub is limiting lookups from this site. Try again later.', $rate_limit['data']['message'] );
		self::assertSame(
			array(
				'provider' => 'GitHub',
				'retry_at' => null,
			),
			$rate_limit['data']['rate_limit']
		);
		$unavailable->lookup_rate_limit = array(
			'provider' => 'GitHub',
			'retry_at' => time() + 3540,
		);
		$rate_limit                     = $unavailable_controls->process_switch_preflight_request( $preflight_request() );
		self::assertSame( 'GitHub is limiting lookups from this site. Try again in about 59 minutes.', $rate_limit['data']['message'] );
		self::assertSame( $unavailable->lookup_rate_limit, $rate_limit['data']['rate_limit'] );
		self::assertArrayNotHasKey( 'message_suffix', $rate_limit['data'] );

		// Invalid nonce & missing capability.
		$controls = ReleaseManagementFixture::controls();
		self::assertSame( 'invalid_request', $controls->process_switch_preflight_request( $preflight_request( 'stable', 'wrong' ) )['code'] );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		self::assertSame( 'forbidden', $controls->process_switch_preflight_request( $preflight_request() )['code'] );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();

		// Disabled & Forced-off & Diagnostic.
		$disabled_res = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ) ) )
			->process_switch_preflight_request( $preflight_request() );
		self::assertFalse( $disabled_res['successful'] );
		self::assertSame( 'policy_disabled', $disabled_res['code'] );
		self::assertSame( 'Updates are disabled for this package. Set Updates to Manual to switch.', $disabled_res['data']['message'] );

		$forced_res = ReleaseManagementFixture::controls( updates_forced_off: static fn (): bool => true )
			->process_switch_preflight_request( $preflight_request() );
		self::assertSame( 'policy_forced_off', $forced_res['code'] );
		self::assertStringContainsString( 'turned off by this site\'s configuration', $forced_res['data']['message'] );

		$no_releases_tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$no_releases_tracking->candidate_list = new RepositoryReleaseCandidateList( array() );
		$no_releases_res                      = ReleaseManagementFixture::controls( $no_releases_tracking )->process_switch_preflight_request( $preflight_request() );
		self::assertFalse( $no_releases_res['successful'] );
		self::assertSame( 'release_unavailable', $no_releases_res['code'] );
		self::assertSame( 'No eligible releases were found in this search.', $no_releases_res['data']['message'] );
	}

	private function switch_candidates( string ...$versions ): RepositoryReleaseCandidateList {
		self::load_release_version();
		return new RepositoryReleaseCandidateList(
			array_map( static fn ( string $version ): RepositoryReleaseCandidate => new RepositoryReleaseCandidate( 'rel-' . $version, 'v' . $version, $version, false, '2026-06-01T00:00:00Z', array( 'plugin.zip' ), 'asset-' . $version, hash( 'sha256', $version ) ), array_values( $versions ) )
		);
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
		self::assertStringContainsString( '2.0', $data['fallback_message'] );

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

	/** @return array<string,array{string,string}> */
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

		// Interactive AJAX preflight enforces the same unresolved-attempt blocker before listing candidates.
		if ( in_array( $blocker, array( 'unresolved-attempt', 'attempt-error' ), true ) ) {
			$ajax = $controls->process_switch_preflight_request( $this->managed_request( 'preflight' ) );
			self::assertFalse( $ajax['successful'] );
			self::assertSame( 'unresolved-attempt' === $blocker ? 'operation_in_progress' : 'unable_to_check', $ajax['code'] );
			self::assertStringContainsString( $expected, $ajax['data']['message'] );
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
				$refusal = 'Booster could not compare the installed version with the published release version.';
				self::assertFalse( $response['successful'], $case );
				self::assertSame( 'version_comparison_unavailable', $response['code'], $case );
				self::assertStringContainsString( $refusal, $response['data']['message'], $case );
				self::assertStringContainsString( $refusal, $html, $case );
				self::assertStringNotContainsString( 'data-ran-booster-switch-confirmation', $html, $case );
			} else {
				self::assertSame( $expected, $response['data']['version_relationship'], $case );
				self::assertStringContainsString( 'data-ran-booster-switch-confirmation', $html, $case );
				// One candidate only, so the notice cannot come from a second, matching release.
				self::assertSame( 'same' === $expected, str_contains( $html, 'Same version: this replaces the installed files with the release.' ), $case );
			}
			// The AJAX preflight and the standard form each list once; neither inspects an archive.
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
			// Every switch button is gated by exactly one consent bound to its own form.
			$gates = $xpath->query( '//div[@data-ran-booster-switch-confirmation]//input[@type="checkbox" and @required and @data-ran-booster-switch-consent]' );
			self::assertNotFalse( $gates );
			self::assertCount( $forms->length, $gates );
			self::assertSame( 'older' !== $choice, str_contains( $html, 'Same version: this replaces the installed files with the release.' ) );
			self::assertSame( array( 'list_candidates' ), array_column( $tracking->calls, 0 ) );
			// Submit the form that the visible button belongs to, as a browser would.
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
			// A previous-tick nonce is still valid, so only the missing older consent refuses this one.
			$GLOBALS['ran_booster_release_management_test_nonce_age'] = 2;
			if ( 'older' === $choice ) {
				$controls->process_admin_post_request( 'enable', $request );
				$checkbox = $consent->item( 0 );
				self::assertInstanceOf( DOMElement::class, $checkbox );
				self::assertSame( '1', $checkbox->getAttribute( 'value' ) );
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
		// A signed refusal before WordPress starts permits the unchanged notice.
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

		// A Releases row alone cannot turn an uncertain result into success.
		$confirm_enable                    = array(
			'release_channel' => 'stable',
			'confirm_switch'  => '1',
		) + $this->request( 'enable' );
		$uncertain_tracking                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$uncertain_tracking->enable_result = ReleaseTrackingResult::failed( 'management_state_uncertain', 'Uncertain.' );
		$uncertain_url                     = ReleaseManagementFixture::controls( $uncertain_tracking )->process_admin_post_request( 'enable', $confirm_enable );
		self::assertStringContainsString( 'ran_booster_release_result=switch_uncertain', $uncertain_url );
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $uncertain_url );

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

		// switch_not_confirmed links to clean reload URL (no result args or hash fragment).
		$_GET             = $this->query_of( $uncertain_url ) + $plugin_page;
		$unconfirmed_html = $this->render_controls_notice( ReleaseManagementFixture::controls() );
		self::assert_contains_all( $unconfirmed_html, array( 'Booster hasn&#039;t confirmed the switch yet.', 'is-warning' ) );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=example/example.php">Reload this page</a>', rawurldecode( $unconfirmed_html ) );

		// Policy & older refusals.
		$older_html = $this->render_notice( 'release_older', false, 'plugin', 'example/example.php', 'stable' );
		self::assertStringContainsString( 'This release is older than what&#039;s installed.', $older_html );
		self::assertStringNotContainsString( 'Why this happened and how to fix it', $older_html );
		self::assertStringContainsString( 'Updates are disabled for this package. Set Updates to Manual to switch.', $this->render_notice( 'policy_disabled', false ) );
		self::assertStringContainsString( 'Updates are turned off by this site&#039;s configuration, so this package can&#039;t switch to releases.', $this->render_notice( 'policy_forced_off', false ) );
	}

	public function test_confirmed_switch_hx_location_scrolls_to_top_while_channel_change_preserves_scroll(): void {
		$controls = ReleaseManagementFixture::controls();
		$_POST    = array(
			'release_channel' => 'stable',
			'confirm_switch'  => '1',
		) + $this->request( 'enable' );
		self::assertSame( 'outerHTML show:window:top', $this->capture_hx_location( static fn () => $controls->handle_enable() )['swap'] ?? null );

		$_POST = array( 'release_channel' => 'prerelease' ) + $this->request( 'change_channel' );
		self::assertSame( 'outerHTML show:none', $this->capture_hx_location( static fn () => $controls->handle_change_channel() )['swap'] ?? null );
	}

	public function test_list_refresh_hx_location_preserves_scroll_for_success_and_failure_without_breaking_edit_refresh(): void {
		$facade   = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls = ReleaseManagementFixture::controls( $facade );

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

	public function test_managed_uncertain_outcome_does_not_suggest_relinking(): void {
		$status       = ReleaseManagementFixture::status( 'branch', 'plugin' );
		$managed_html = $this->render_notice( 'management_state_uncertain', false, 'plugin', 'example/example.php', 'stable', $status );
		self::assertStringContainsString( 'Inspect the installed version, activation state and Booster management before retrying.', $managed_html );
		self::assert_omits_all( $managed_html, array( 'Connect an installed plugin', 'Link an already installed plugin' ) );

		self::assertStringContainsString( 'before using Connect an installed plugin or retrying.', $this->render_notice( 'installed_but_unmanaged', false, 'plugin', 'example/example.php', 'stable', $status ) );
		self::assertStringContainsString( 'before using Connect an installed theme or retrying.', $this->render_notice( 'installed_but_unmanaged', false, 'theme', 'example-theme', 'stable', $status ) );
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

	/** @return array<string,string> */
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

	/** @return array<string,string> */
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

	/**
	 * Updater report, stored row, notice, and resulting readiness gate for each Check now outcome.
	 *
	 * @return array<string, array{0:?string, 1:string, 2:string, 3:string, 4:string, 5:string, 6:string}>
	 */
	public static function stored_check_outcomes(): array {
		return array(
			'newer release'     => array( null, 'succeeded', 'update_available', 'Release check complete.', 'single_zip', 'is-ok', '4 of 8 ready' ),
			'no newer release'  => array( null, 'succeeded', 'no_newer_candidate', 'Release check complete. No newer eligible release was found.', 'single_zip', 'is-ok', '4 of 8 ready' ),
			'no releases'       => array( null, 'succeeded', 'no_candidates', 'Release check complete. No newer eligible release was found.', 'published_releases', 'is-error', '2 of 8 ready' ),
			'rate limited'      => array( 'refresh_rate_limited', 'failed', 'rate_limited', 'The Git provider rate-limited this lookup. Try again later.', 'repository_access', 'is-warning', '1 of 8 ready' ),
			'provider outage'   => array( 'refresh_check_failed', 'failed', 'release_list_failed', 'The release check failed.', 'repository_access', 'is-warning', '1 of 8 ready' ),
			'malformed listing' => array( 'refresh_check_failed', 'failed', 'candidate_invalid', 'The release check failed.', 'repository_access', 'is-warning', '1 of 8 ready' ),
			'rejected release'  => array( 'refresh_rejected', 'rejected', 'candidate_rejected', 'The newest release cannot be used.', 'single_zip', 'is-error', '3 of 8 ready' ),
		);
	}

	#[DataProvider( 'stored_check_outcomes' )]
	public function test_check_releases_notice_and_the_later_status_row_read_the_same_stored_check( ?string $failure, string $status, string $reason, string $notice, string $gate_key, string $gate_state, string $badge ): void {
		foreach ( array( 'edit page', 'plugins row' ) as $entry ) {
			$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', update_available: 'update_available' === $reason ) );
			$tracking->refresh_result = null === $failure ? null : ReleaseTrackingResult::failed( $failure, 'Published release information was not checked.', check_reason: $reason );
			$tracking->refresh_stores = array(
				'status' => $status,
				'reason' => $reason,
			);
			$html                     = $this->check_releases_round_trip( $tracking, $entry );

			self::assert_contains_all( $html, array( $notice, '>' . $badge . '</span>', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ), $entry );
			self::assertSame( $gate_state, $this->readiness_gate( $html, $gate_key )['state'], $entry );
			self::assertSame( null === $failure, str_contains( $html, 'notice-success' ) || str_contains( $html, 'data-feedback-key="release_check_' ), $entry );
		}
	}

	/** Posts Check releases from an entry point, then renders the notice and the Release status row as the next page load does. */
	private function check_releases_round_trip( ReleaseTrackingFacadeDouble $tracking, string $entry ): string {
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$_GET                                 = array();
		$request                              = $this->request( 'refresh' ) + ( 'edit page' === $entry ? array( 'return_to_settings' => '1' ) : array() );
		$url                                  = ReleaseManagementFixture::controls( $tracking )->process_admin_post_request( 'refresh', $request );

		// The next page load: the updater's in-request check time is gone; only the stored row remains.
		$fresh                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', last_checked_at: '' ) );
		$fresh->stored_checks = $tracking->stored_checks;
		$controls             = ReleaseManagementFixture::controls( $fresh );
		$_GET                 = $this->query_of( $url );
		$html                 = self::render_flash()
			. ( 'plugins row' === $entry ? $this->render_controls_notice( $controls ) : '' )
			. $this->render_section( $controls, new PackageProjection( 'release_asset' ) );
		$_GET                 = array();

		return $html;
	}

	public function test_a_check_that_could_not_start_keeps_the_earlier_dated_result_on_the_row(): void {
		foreach ( array( 'edit page', 'plugins row' ) as $entry ) {
			$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
			$tracking->refresh_result = ReleaseTrackingResult::failed( 'refresh_failed', 'Published release information could not be refreshed.' );
			$tracking->store_check( 'succeeded', 'no_newer_candidate' );
			$html = $this->check_releases_round_trip( $tracking, $entry );

			self::assert_contains_all(
				$html,
				array(
					'The release check could not start.',
					'data-ran-booster-badge-intent="medium">4 of 8 ready</span>',
					'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>',
				),
				$entry
			);
			self::assertStringNotContainsString( 'Release check complete.', $html, $entry );
			self::assertCount( 1, $tracking->stored_checks, $entry );
		}
	}

	public function test_an_unreadable_earlier_read_never_lets_an_old_row_vouch_for_completion(): void {
		$tracking                     = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$operations                   = new ReleaseTrackingOperations( $tracking, last_check: array( $tracking, 'last_check' ) );
		$tracking->refresh_stores     = false;
		$tracking->last_check_answers = array( false, self::stored_check() );
		$outcome                      = null;
		$entries                      = $this->capture_log_lines(
			function () use ( $operations, &$outcome ): void {
				$outcome = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
			}
		);

		self::assertIsArray( $outcome );
		self::assertSame( 'refresh_unchecked', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );
		self::assertSame( array( '[ran-booster] release check not stored {"event":"release_check_unrecorded"}' ), $entries );
	}

	public function test_a_skip_reads_as_unchecked_once_updates_are_back_on(): void {
		foreach ( array( 'policy_forced_off', 'policy_disabled' ) as $reason ) {
			$html = $this->render_release_view( array( 'deployment_policy' => 'manual' ), last_check: self::stored_check( 'skipped', $reason ) );
			self::assertSame( 'Not checked yet.', $this->readiness_gate( $html, 'repository_access' )['text'], $reason );
			self::assertSame( 'is-pending', $this->readiness_gate( $html, 'repository_access' )['state'], $reason );
			self::assertStringNotContainsString( '<time', $this->readiness_panel( $html ), $reason );
		}
		$disabled = $this->render_release_view( array( 'deployment_policy' => 'disabled' ), last_check: self::stored_check( 'skipped', 'policy_disabled' ) );
		self::assertSame( 'is-pending', $this->readiness_gate( $disabled, 'repository_access' )['state'] );
		self::assertStringNotContainsString( '<time', $this->readiness_panel( $disabled ) );
	}

	public function test_a_newer_release_seen_while_updates_were_off_stays_newer_once_they_are_on(): void {
		$html = $this->render_release_view( array( 'deployment_policy' => 'manual' ), last_check: self::stored_check( 'succeeded', 'newer_release_observed' ) );

		self::assert_contains_all( $html, array( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );
		self::assertStringNotContainsString( 'No newer', $this->readiness_panel( $html ) );
	}

	public function test_a_status_failure_never_pairs_a_failed_check_with_a_no_newer_sentence(): void {
		$failure = array(
			'failure_code'     => 'release_unavailable',
			'preflight_reason' => 'release_incompatible',
		);
		$failed  = $this->render_release_view( $failure, last_check: self::stored_check( 'failed', 'release_list_failed' ) );
		self::assertSame( 'is-warning', $this->readiness_gate( $failed, 'repository_access' )['state'] );
		self::assertSame( 'Booster could not finish the repository check. Try again.', $this->readiness_gate( $failed, 'repository_access' )['text'] );
		self::assertStringContainsString( 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>', $failed );

		// A stored success does not date a row whose current status failed.
		$succeeded = $this->render_release_view( $failure, last_check: self::stored_check() );
		self::assertStringNotContainsString( '<time', $this->readiness_panel( $succeeded ) );
	}

	public function test_the_browser_listing_request_leaves_the_stored_check_alone(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->store_check( 'failed', 'rate_limited' );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ) ) );

		$list = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request( 'list_candidates', $this->managed_request( 'list_candidates' ) );

		self::assertTrue( $list['successful'] );
		self::assertNotContains( 'refresh', array_column( $tracking->calls, 0 ) );
		self::assertSame( array( 'failed', 'rate_limited' ), array( $tracking->stored_checks[0]['status'], $tracking->stored_checks[0]['reason'] ) );
		self::assertCount( 1, $tracking->stored_checks );
	}

	public function test_a_reported_success_with_no_stored_check_or_a_stored_failure_is_never_complete(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$operations               = new ReleaseTrackingOperations( $tracking, last_check: array( $tracking, 'last_check' ) );
		$tracking->refresh_stores = false;
		$entries                  = $this->capture_log_lines(
			function () use ( $operations ): void {
				self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );
			}
		);
		// One line holding only its code.
		self::assertSame( array( '[ran-booster] release check not stored {"event":"release_check_unrecorded"}' ), $entries );

		// A row stored before this check does not vouch for it.
		$tracking->store_check( 'succeeded', 'no_newer_candidate' );
		self::assertSame( 'refresh_unchecked', $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) )['code'] );

		// The stored failure wins over the updater's success report.
		$tracking->refresh_stores = array(
			'status' => 'failed',
			'reason' => 'rate_limited',
		);
		$outcome                  = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_rate_limited', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );

		// An unreadable store or a check that did not finish vouches for nothing.
		$tracking->refresh_stores = array(
			'status' => 'incomplete',
			'reason' => '',
		);
		$unfinished               = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_unchecked', $unfinished['code'] );
		$tracking->refresh_stores           = null;
		$tracking->stored_checks_unreadable = true;
		$unreadable                         = $operations->execute( 'refresh', 'plugin', 'example/example.php', 3, 'stable', $this->nonce( 'refresh' ) );
		self::assertSame( 'refresh_unchecked', $unreadable['code'] );
	}

	public function test_the_status_row_never_claims_a_check_it_cannot_read(): void {
		$unreadable = $this->render_release_view( array(), last_check: false );
		self::assertSame( 'The last release check could not be read.', $this->readiness_gate( $unreadable, 'repository_access' )['text'] );
		self::assertSame( 'is-warning', $this->readiness_gate( $unreadable, 'repository_access' )['state'] );

		$never = $this->render_release_view( array() );
		self::assertSame( 'Not checked yet.', $this->readiness_gate( $never, 'repository_access' )['text'] );
		self::assertSame( 'is-pending', $this->readiness_gate( $never, 'repository_access' )['state'] );

		// A check that did not finish or a skip while updates are off carries no time and no result.
		foreach ( array(
			'unfinished' => $this->render_release_view( array(), last_check: self::stored_check( 'incomplete', '' ) ),
			'skipped'    => $this->render_release_view( array( 'deployment_policy' => 'disabled' ), last_check: self::stored_check( 'skipped', 'policy_disabled' ) ),
		) as $label => $html ) {
			self::assertSame( 'Not checked yet.', $this->readiness_gate( $html, 'repository_access' )['text'], $label );
			self::assertStringNotContainsString( '<time', $html, $label );
		}
	}

	public function test_a_stored_failure_overrides_a_stale_update_status(): void {
		$html = $this->render_release_view( array( 'update_available' => true ), last_check: self::stored_check( 'failed', 'rate_limited' ) );

		self::assertSame( 'The Git provider rate-limited this lookup. Try again later.', $this->readiness_gate( $html, 'repository_access' )['text'] );
		self::assertSame( 'is-warning', $this->readiness_gate( $html, 'repository_access' )['state'] );
		self::assert_contains_all( $html, array( '1 of 8 ready', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );
	}

	public function test_a_later_failed_check_overrides_a_cached_update_offer(): void {
		self::load_release_version();
		self::set_site_offer( 'plugin', 'example/example.php', '3.0.0', 'plugin-offer' );
		$offered = $this->render_release_view( array(), last_check: self::stored_check( 'succeeded', 'update_available' ) );
		self::assert_contains_all( $offered, array( 'data-ran-booster-badge-intent="medium">4 of 8 ready</span>', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );

		$failed = $this->render_release_view( array(), last_check: self::stored_check( 'failed', 'release_list_failed', 2 ) );
		self::assertSame( 'Booster could not finish the repository check. Try again.', $this->readiness_gate( $failed, 'repository_access' )['text'] );
		self::assertSame( 'is-warning', $this->readiness_gate( $failed, 'repository_access' )['state'] );
		self::assert_contains_all( $failed, array( '1 of 8 ready', 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>' ) );
	}

	public function test_refresh_releases_lists_candidates_without_touching_the_stored_check(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->store_check( 'failed', 'rate_limited' );
		$_GET = array(
			'ran_booster_release_list'        => 'stable',
			'_ran_booster_release_list_nonce' => array( 'stable' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 3, 'stable' ) ) ),
		);
		$html = $this->render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection( 'release_asset' ) );
		$_GET = array();

		self::assertSame( array( 'list_candidates' ), array_values( array_unique( array_column( $tracking->calls, 0 ) ) ) );
		self::assertCount( 1, $tracking->stored_checks );
		self::assertSame( 'The Git provider rate-limited this lookup. Try again later.', $this->readiness_gate( $html, 'repository_access' )['text'] );
		self::assertStringContainsString( 'Checked <time datetime="2026-11-18T11:06:40Z">2026-11-18 11:06</time>', $html );
	}

	public function test_return_to_branch_form_renders_target_branch_default_and_blocked_tooltip_states(): void {
		$controls   = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ) );
		$package    = new PackageProjection( 'release_asset', 'plugin', 3, '', 'develop' );
		$ready_html = $this->render_section( $controls, $package );

		self::assert_contains_all(
			$ready_html,
			array(
				'name="target_branch" value="develop"',
				'Leave empty to use the repository’s default branch.',
				'data-ran-booster-return-preflight-action="ran_booster_branch_return_preflight"',
				'data-ran-booster-use-branch-ready="false"',
				'aria-disabled="false">Check branch</button>',
			)
		);
		self::assertStringNotContainsString( 'ran-booster-release-switch-actions__summary', $ready_html );

		// Policy disabled blocks Use branch with a warning notice linking to #ran-booster-deployment-policy and plain-text tooltip.
		$disabled_html = $this->render_section(
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) ) ),
			$package
		);
		self::assert_omits_all( $disabled_html, array( 'ran-booster-release-switch-actions__summary', 'data-ran-booster-return-preflight-action=' ) );
		self::assertMatchesRegularExpression(
			'/<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Updates are disabled for this package\. Set <a href="#ran-booster-deployment-policy">Updates<\/a> to Manual to switch\.<\/p>/s',
			$disabled_html
		);
		self::assert_contains_all(
			$disabled_html,
			array(
				'<span id="ran-booster-release-return-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>Updates are disabled for this package. Set Updates to Manual to switch.</span>',
				'aria-disabled="true"',
				'data-ran-booster-use-branch-ready="false"',
				'>Check branch</button>',
			)
		);

		// Step 2 readiness fragment renders Use branch once branch readiness has passed.
		$step2_html = self::capture(
			static function () use ( $package ): void {
				( new ReleaseManagementDisplay() )->render_return_readiness_step_fragment(
					$package,
					array(
						'branch'                 => 'develop',
						'commit'                 => 'abcdef1234567890abcdef1234567890abcdef12',
						'short_commit'           => 'abcdef1',
						'branch_version'         => '2.0.0',
						'installed_version'      => '1.0.0',
						'relationship'           => 'newer',
						'version_relationship'   => 'newer',
						'is_older'               => false,
						'return_nonce'           => 'return-nonce',
						'confirmed_return_nonce' => 'confirmed-return-nonce',
					),
					'return-nonce-action',
					$package->settings_url()
				);
			}
		);
		self::assertStringContainsString( 'data-ran-booster-return-review data-ran-booster-use-branch-ready="true">Use branch</button>', $step2_html );

		// Provider unavailable, Updates forced off, and Branch paused each render a warning notice.
		$unavail_tracking                            = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$unavail_tracking->return_provider_available = false;
		$blocked_cases                               = array(
			'provider unavailable' => array(
				ReleaseManagementFixture::controls( $unavail_tracking ),
				'The Git provider or its branch archive support is unavailable, so this package can&#039;t switch to Branch\.',
				true,
				null,
			),
			'updates forced off'   => array(
				ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ), updates_forced_off: static fn (): bool => true ),
				'Updates are turned off by this site&#039;s configuration, so this package can&#039;t switch to Branch\.',
				true,
				null,
			),
			'branch paused'        => array(
				$controls,
				'Updates are paused by a site setting, so this package can&#039;t switch to Branch\.',
				false,
				'production',
			),
		);
		foreach ( $blocked_cases as $label => list( $blocked_controls, $notice_pattern, $check_disabled, $env ) ) {
			if ( null !== $env ) {
				$GLOBALS['ran_booster_test_environment_type'] = $env;
			}
			try {
				$blocked_html = $this->render_section( $blocked_controls, $package );
			} finally {
				unset( $GLOBALS['ran_booster_test_environment_type'] );
			}
			self::assertStringNotContainsString( 'ran-booster-release-switch-actions__summary', $blocked_html, $label );
			self::assertMatchesRegularExpression( '/data-ran-booster-ui-notice-intent="warning">\s*<div[^>]*>\s*<p>' . $notice_pattern . '<\/p>/s', $blocked_html, $label );
			if ( $check_disabled ) {
				self::assertStringContainsString( 'aria-disabled="true"', $blocked_html, $label );
			}
		}

		// Missing transition controls (! $enabled) renders only one warning notice, not two.
		$unavail_controls_html = $this->render_display_settings( $package, ReleaseManagementFixture::status( 'release_asset' ), 'stable' );
		$return_panel_start    = strpos( $unavail_controls_html, 'data-ran-booster-switch-to-branch-panel' );
		$readiness_start       = strpos( $unavail_controls_html, 'data-ran-booster-ui-disclosure="package-release-readiness"' );
		self::assertIsInt( $return_panel_start );
		self::assertIsInt( $readiness_start );
		$return_panel_html = substr( $unavail_controls_html, $return_panel_start, $readiness_start - $return_panel_start );
		self::assertSame( 1, substr_count( $return_panel_html, 'data-ran-booster-ui-notice-intent="warning"' ) );
		self::assertStringNotContainsString( 'ran-booster-release-switch-actions__summary', $return_panel_html );
		self::assertStringContainsString(
			'<span id="ran-booster-release-return-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>Branch cannot be selected because source transition controls are temporarily unavailable.</span>',
			$return_panel_html
		);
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

		// Invalid branch syntax is rejected before calling preview.
		$invalid_branch = $controls->process_return_preflight_request( $this->return_preflight_request( 'bad..branch' ) );
		self::assertFalse( $invalid_branch['successful'] );
		self::assertSame( 'invalid_branch', $invalid_branch['code'] );

		// Disabled policy is rejected.
		$disabled = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) ) )
			->process_return_preflight_request( $this->return_preflight_request() );
		self::assertFalse( $disabled['successful'] );
		self::assertSame( 'policy_disabled', $disabled['code'] );
	}

	public function test_return_branch_lookup_ajax_and_no_js_prg_resolve_branches_and_report_failures(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );

		$explicit = $controls->process_return_branch_lookup_request( $this->return_preflight_request( 'develop' ) );
		self::assertTrue( $explicit['successful'] );
		self::assertSame( 'develop', $explicit['data']['branch'] ?? null );
		self::assertSame( 'abcdef1', $explicit['data']['short_commit'] ?? null );
		self::assertFalse( $explicit['data']['is_default'] ?? null );
		self::assertSame( 'Branch develop found @ abcdef1.', $explicit['data']['message'] );

		$blank = $controls->process_return_branch_lookup_request( $this->return_preflight_request( '' ) );
		self::assertTrue( $blank['successful'] );
		self::assertSame( 'main', $blank['data']['branch'] ?? null );
		self::assertTrue( $blank['data']['is_default'] ?? null );
		self::assertSame( 'Default branch main found @ abcdef1.', $blank['data']['message'] );

		$tracking->return_lookup_result = array(
			'successful' => false,
			'code'       => 'provider_reference_unavailable',
		);
		$not_found                      = $controls->process_return_branch_lookup_request( $this->return_preflight_request( 'missing' ) );
		self::assertFalse( $not_found['successful'] );
		self::assertSame( 'provider_reference_unavailable', $not_found['code'] );
		self::assertStringContainsString( 'Branch not found', $not_found['data']['message'] );

		// No-JS Look up POST (explicit and blank) redirects back with signed lookup result and opens Switch to branch.
		$tracking->return_lookup_result = null;
		$package                        = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );
		foreach ( array(
			'explicit' => array( 'develop', 'return_lookup_found', 'develop', 'Branch develop found @ abcdef1.', true ),
			'blank'    => array( '', 'return_lookup_default_found', 'main', 'Default branch main found @ abcdef1.', false ),
		) as $label => list( $target_branch, $expected_result, $expected_branch, $expected_message, $check_open_tag ) ) {
			$query = $this->query_of(
				$controls->process_admin_post_request(
					'return_to_branch',
					array(
						'expected_type'            => 'plugin',
						'expected_identifier'      => 'example/example.php',
						'expected_source_revision' => '3',
						'target_branch'            => $target_branch,
						'return_branch_action'     => 'lookup',
						'_wpnonce'                 => $this->nonce( 'return_to_branch' ),
					)
				)
			);
			self::assertSame( $expected_result, $query['ran_booster_release_result'] ?? null, $label );
			self::assertSame( $expected_branch, $query['ran_booster_return_branch'] ?? null, $label );
			self::assertSame( 'abcdef1', $query['ran_booster_release_detail'] ?? null, $label );
			if ( $check_open_tag ) {
				self::assertSame( 'release_asset', $query['source_view'] ?? null, $label );
			}

			$_GET = $query;
			$html = $this->render_section( $controls, $package );
			$_GET = array();
			if ( $check_open_tag ) {
				self::assertStringContainsString( '<details id="ran-booster-switch-to-branch" class="ran-booster-settings-disclosure ran-booster-switch-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure open>', $html, $label );
			}
			self::assert_contains_all( $html, array( $expected_message, 'name="target_branch" value="' . $expected_branch . '"' ), $label );
		}
	}

	public function test_return_branch_lookup_ajax_rejects_forbidden_user_wrong_nonces_and_blocked_policies(): void {
		$tracking     = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls     = ReleaseManagementFixture::controls( $tracking );
		$base_request = $this->return_preflight_request( 'develop' );

		// Forbidden user (missing required capability).
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		$forbidden = $controls->process_return_branch_lookup_request( $base_request );
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		self::assertFalse( $forbidden['successful'] );
		self::assertSame( 'forbidden', $forbidden['code'] );

		// Nonce generated for a different package identifier, or for return_to_branch instead of return_preflight.
		foreach ( array(
			'wrong package' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'return_preflight', 'plugin', 'other/other.php', 3 ) ),
			'wrong purpose' => $this->nonce( 'return_to_branch' ),
		) as $label => $bad_nonce ) {
			$res = $controls->process_return_branch_lookup_request( array( '_wpnonce' => $bad_nonce ) + $base_request );
			self::assertFalse( $res['successful'], $label );
			self::assertSame( 'invalid_request', $res['code'], $label );
		}

		// Blocked policies: Updates Disabled and Updates forced off site-wide (DISALLOW_FILE_MODS).
		$disabled = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', deployment_policy: 'disabled' ) ) )
			->process_return_branch_lookup_request( $base_request );
		self::assertFalse( $disabled['successful'] );
		self::assertSame( 'policy_disabled', $disabled['code'] );

		$forced_off = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) ), updates_forced_off: static fn (): bool => true )
			->process_return_branch_lookup_request( $base_request );
		self::assertFalse( $forced_off['successful'] );
		self::assertSame( 'policy_forced_off', $forced_off['code'] );
	}

	/** @return array<string, array{int}> */
	public static function valid_nonce_ticks(): array {
		return array(
			'current tick'  => array( 1 ),
			'previous tick' => array( 2 ),
		);
	}

	#[DataProvider( 'valid_nonce_ticks' )]
	public function test_switch_and_signed_result_nonces_accept_both_valid_ticks_and_reject_invalid_nonces( int $tick ): void {
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$tracking                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->enable_result = ReleaseTrackingResult::failed( 'release_unavailable', 'Published release assets could not be validated.' );
		$controls                = ReleaseManagementFixture::controls( $tracking );
		$request                 = $this->request( 'enable' ) + array(
			'release_channel' => 'stable',
			'confirm_switch'  => '1',
		);
		foreach ( array(
			'_wpnonce'                => 'invalid_request',
			'confirmed_release_nonce' => 'release_selection_changed',
		) as $field => $code ) {
			self::assertStringContainsString( 'ran_booster_release_result=' . $code, $controls->process_admin_post_request( 'enable', array( $field => 'forged' ) + $request ), $field );
		}
		self::assertSame( array(), $tracking->calls );

		$_GET = $this->query_of( $controls->process_admin_post_request( 'enable', $request ) );
		self::assertSame( array( 'enable' ), array_column( $tracking->calls, 0 ) );
		$package = new PackageProjection();
		self::assertStringContainsString( '<code>release_unavailable</code>', $this->render_section( $controls, $package ) );
		$_GET['ran_booster_release_result_nonce'] = 'forged';
		self::assertStringNotContainsString( '<code>release_unavailable</code>', $this->render_section( $controls, $package ) );
	}

	#[DataProvider( 'valid_nonce_ticks' )]
	public function test_return_preflight_listing_and_return_nonces_accept_both_valid_ticks_and_reject_invalid_nonces( int $tick ): void {
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$tracking                 = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->candidate_list = new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ) ) );
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$forged                   = array( '_wpnonce' => 'forged' );

		$preflight = $this->return_preflight_request();
		self::assertSame( 'invalid_request', $controls->process_return_preflight_request( $forged + $preflight )['code'] );
		self::assertTrue( $controls->process_return_preflight_request( $preflight )['successful'] );

		$listing = $this->managed_request( 'list_candidates' );
		self::assertSame( 'invalid_request', $controls->process_managed_browser_request( 'list_candidates', $forged + $listing )['code'] );
		self::assertTrue( $controls->process_managed_browser_request( 'list_candidates', $listing )['successful'] );

		$return = $this->request( 'return_to_branch' ) + array( 'confirm_return' => '1' );
		foreach ( array(
			'_wpnonce'               => 'invalid_request',
			'confirmed_return_nonce' => 'branch_selection_changed',
		) as $field => $code ) {
			self::assertStringContainsString( 'ran_booster_release_result=' . $code, $controls->process_admin_post_request( 'return_to_branch', array( $field => 'forged' ) + $return ), $field );
		}
		$refused = $tracking->last_confirmed_return;
		self::assertNull( $refused );
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$controls->process_admin_post_request( 'return_to_branch', $return );
		self::assertSame( 'main', $tracking->last_confirmed_return['branch'] ?? null );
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
		$unexpected_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'confirm_return'       => '1',
				'confirm_older_branch' => '1',
			) + $this->request( 'return_to_branch' )
		);
		self::assertStringContainsString( 'ran_booster_release_result=downgrade_blocked', $unexpected_url );
		self::assertSame( array(), $tracking->calls );

		// 4. Older branch WITH confirm_older_branch=1 succeeds and forwards allow_older=true.
		$GLOBALS['ran_booster_feedback_test'] = array( 'meta' => array() );
		$ok_url                               = $controls->process_admin_post_request( 'return_to_branch', array( 'confirm_older_branch' => '1' ) + $older_missing );
		self::assertStringNotContainsString( 'ran_booster_release_', $ok_url );
		self::assertNotNull( $tracking->last_confirmed_return );
		self::assertSame( 'legacy', $tracking->last_confirmed_return['branch'] );
		self::assertTrue( $tracking->last_confirmed_return['allow_older'] );
	}

	public function test_return_to_branch_without_js_uses_signed_prg_confirmation_flow(): void {
		$tracking                        = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->return_preview_result = array(
			'successful'        => true,
			'code'              => 'ready',
			'branch'            => 'legacy',
			'commit'            => 'abcdef1234567890abcdef1234567890abcdef12',
			'branch_version'    => '0.8.0',
			'installed_version' => '1.0.0',
			'relationship'      => 'older',
		);
		$controls                        = ReleaseManagementFixture::controls( $tracking );

		// Step 1: Unconfirmed POST redirects to signed return_choose PRG without executing return_to_branch.
		$choose_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'legacy',
				'_wpnonce'                 => $this->nonce( 'return_to_branch' ),
			)
		);
		self::assertSame( array(), $tracking->calls );
		$query = $this->query_of( $choose_url );
		self::assertSame( 'return_choose', $query['ran_booster_release_result'] ?? null );
		self::assertSame( 'legacy', $query['ran_booster_return_branch'] ?? null );

		// Step 2: Rendering the landing page with that signed query shows inline confirmation with exact older copy & checkbox.
		$_GET = $query;
		$html = $this->render_section( $controls, new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' ) );
		$_GET = array();

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-return-confirmation',
				'<h4 class="ran-booster-return-readiness__heading">Branch readiness</h4>',
				'<!-- ran-booster:return-branch-webhook-readiness -->',
				'ran-booster-switch-confirmation__summary',
				'ran-booster-switch-confirmation__overview',
				'Switch to branch?',
				'Installed: 1.0.0 → Branch legacy @ abcdef1 (0.8.0).',
				'ran-booster-switch-confirmation__note" data-ran-booster-switch-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"',
				'This branch version is older than what&#039;s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready. Existing repository Push-to-Deploy webhook configuration will not be changed.',
				'name="confirm_older_branch" value="1" required data-ran-booster-switch-consent',
				'I understand this will immediately replace the installed files with older branch code, Updates will be set to Manual, and the database won&#039;t be rolled back.',
				'Switch and downgrade to 0.8.0',
			)
		);
		self::assert_omits_all( $html, array( 'ran-booster-switch-confirmation__header', 'ran-booster-switch-confirmation__database' ) );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-switch-notice' ) );
		self::assertMatchesRegularExpression(
			'/<div class="ran-booster-switch-panel__footer">[\s\S]*data-ran-booster-return-confirm-submit[\s\S]*data-ran-booster-return-change-branch>Choose another branch<\/a>[\s\S]*data-ran-booster-return-cancel>Cancel<\/a>[\s\S]*<\/div>/',
			$html
		);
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

	public function test_check_releases_button_carries_save_and_check_marker_for_plugins_and_themes(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', type: $type ) ) );
			$html     = $this->render_section( $controls, new PackageProjection( 'release_asset', $type ) );

			self::assertMatchesRegularExpression(
				'/<button\b[^>]*\bid="ran-booster-release-readiness-check"[^>]*\bdata-ran-booster-save-and-check\b[^>]*>Check now<\/button>/s',
				$html,
				'Release readiness Check now button must expose the Save and check enhancement hook for ' . $type . 's.'
			);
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
				// The real facade holds its own check and announces it as the refresh ends.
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
			// Alone, the filter's own hold runs the listener outside its failure conversion. Under the package
			// screen's hold, as Dashboard runs it, the completed outcome is returned before the listener runs.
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

			// Mismatched revision returns a bounded failure outcome without invoking refresh.
			$stale = $controls->post_save_release_check( $type, $identifier, 3 );
			self::assertIsArray( $stale );
			self::assertFalse( $stale['successful'] );
			self::assertSame( 'refresh_failed', $stale['code'] );
			self::assertCount( 1, $tracking->calls );
		}

		// Failed status read, repository blocker and unsupported subdirectory return bounded failure outcomes without invoking refresh.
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

	public function test_release_readiness_disclosure_starts_open_when_not_ready_or_warned_and_closed_when_ready_for_plugins_and_themes(): void {
		foreach ( array(
			'plugin' => 'example/example.php',
			'theme'  => 'example-theme',
		) as $type => $identifier ) {
			$package = new PackageProjection( 'release_asset', $type );
			$status  = ReleaseManagementFixture::status( 'release_asset', $type, deployment_policy: 'automatic' );

			// Metadata-checked (4 of 8 verified, 4 ZIP gates pending, 0 warnings): starts closed and Release track starts open.
			$ready_html = $this->render_display_settings( $package, $status, 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: self::stored_check(), release_immutable: true );
			self::assert_contains_all(
				$ready_html,
				array(
					'data-ran-booster-ui-disclosure="package-release-readiness" data-ran-booster-ui-disclosure-density="compact"',
					'data-ran-booster-ui-disclosure="package-release-track" data-ran-booster-ui-disclosure-density="compact"',
					'data-ran-booster-readiness-session-key="release:' . $type . ':' . $identifier . '"',
					'data-ran-booster-badge-intent="medium">4 of 8 ready</span>',
					'ZIP folder matches this ' . $type,
					'data-ran-booster-readiness-actions-end',
					'>Check now</button>',
				),
				$type
			);
			self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-release-readiness"[^>]* open>/', $ready_html );
			self::assertMatchesRegularExpression( '/<details id="ran-booster-release-track-settings"[^>]* open>/', $ready_html );
			self::assertStringNotContainsString( 'ran-booster-readiness-warnings', $ready_html );

			// Warning (Release not immutable on Automatic): badge stays amber ("4 of 8 ready"), warning renders underneath, disclosure starts open and Release track starts shut.
			$warned_html = $this->render_display_settings( $package, $status, 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: self::stored_check(), release_immutable: false );
			self::assertMatchesRegularExpression( '/<details id="ran-booster-release-readiness"[^>]* open>/', $warned_html );
			self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-release-track-settings"[^>]* open>/', $warned_html );
			self::assert_contains_all(
				$warned_html,
				array(
					'data-ran-booster-badge-intent="medium">4 of 8 ready</span>',
					'ran-booster-readiness-warnings',
					'<strong>Release not immutable</strong>',
				),
				$type
			);
			self::assertStringNotContainsString( 'No release workflow', $warned_html );
		}
	}

	public function test_release_readiness_credential_rejection_renders_manage_credentials_link_only_when_authorised(): void {
		$package    = new PackageProjection( 'release_asset', 'plugin' );
		$status     = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$failed     = self::stored_check( 'failed', 'credential_rejected' );
		$authorised = $this->render_display_settings(
			$package,
			$status,
			'stable',
			array( 'refresh' => 'nonce-refresh' ),
			last_check: $failed,
			manage_credentials_url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials'
		);

		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials">Manage credentials</a>', $authorised );
		self::assertSame( 'is-error', $this->readiness_gate( $authorised, 'repository_access' )['state'] );
		self::assertSame( 'is-ok', $this->readiness_gate( $authorised, 'installed_identity' )['state'] );
		self::assertSame( 'is-pending', $this->readiness_gate( $authorised, 'published_releases' )['state'] );

		$unauthorised = $this->render_display_settings( $package, $status, 'stable', array( 'refresh' => 'nonce-refresh' ), last_check: $failed, manage_credentials_url: null );
		self::assertStringNotContainsString( 'Manage credentials', $unauthorised );
	}

	public function test_prospective_release_setup_renders_one_switch_without_duplicate_hidden_channel_input(): void {
		$controls = ReleaseManagementFixture::controls();
		$html     = self::capture( static fn () => $controls->render_advanced_source_section( 'create', 'plugin', 'release_asset', null, 'https://example.test/wp-admin/admin.php' ) );

		self::assert_contains_all( $html, array( 'data-ran-booster-ui-switch="release-channel"', 'Include preview releases' ) );
		self::assertSame( 0, substr_count( $html, 'type="hidden" name="release_channel"' ), 'Duplicate hidden release_channel input must be absent.' );
		self::assertSame( 1, preg_match_all( '/<input[^>]*name="release_channel"[^>]*>/', $html ), 'Only the checkbox switch should carry name="release_channel".' );
	}

	public function test_preview_track_switch_stays_available_on_production_without_site_gate(): void {
		self::load_release_version();
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			$controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', channel: $channel ) ) );
			$html     = $this->render_section( $controls, new PackageProjection( 'release_asset' ) );
			self::assert_omits_all( $html, array( 'ran-booster-release-track-control is-disabled', 'Preview releases are off by a site setting.', 'Allow Preview tracks' ), $channel );
			self::assertSame( 0, preg_match_all( '/<input id="ran-booster-release-channel" type="checkbox" role="switch"[^>]*disabled/', $html ), $channel );
			self::assertSame( 0, preg_match_all( '/<button id="ran-booster-save-release-channel"[^>]*disabled/', $html ), $channel );
			self::assertStringContainsString( 'Adds alpha, beta and release-candidate builds to the releases below and to update offers.', $html, $channel );
		}
	}

	public function test_managed_stable_track_shows_waiting_line_and_go_back_version_without_inline_install_link(): void {
		$package = new PackageProjection( 'release_asset', 'plugin' );
		$cases   = array(
			'manual with older stable'  => array(
				'manual',
				'1.3.0-beta.1',
				array( 'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.', 'To go back sooner, choose v1.1.0 below.' ),
				array( 'Install v1.1.0 now' ),
			),
			'automatic hides live line' => array(
				'automatic',
				'1.3.0-beta.1',
				array( 'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.', 'data-ran-booster-go-back-version="1.1.0"', '<p data-ran-booster-release-track-go-back hidden></p>' ),
				array( 'To go back sooner' ),
			),
			'disabled omits go-back'    => array(
				'disabled',
				'1.3.0-beta.1',
				array( 'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.', '<p data-ran-booster-release-track-go-back hidden></p>' ),
				array( 'To go back sooner', 'data-ran-booster-go-back-version' ),
			),
			'no older stable known'     => array(
				'manual',
				'0.9.0-beta.1',
				array( 'v0.9.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.', '<p data-ran-booster-release-track-go-back hidden></p>' ),
				array( 'To go back sooner' ),
			),
		);
		foreach ( $cases as $label => list( $policy, $installed, $expected, $omitted ) ) {
			$status = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable', deployment_policy: $policy, installed_version: $installed );
			$html   = $this->render_display_settings( $package, $status, 'stable', array( 'change_channel' => 'nonce-channel' ) );
			self::assert_contains_all( $html, $expected, $label );
			self::assert_omits_all( $html, $omitted, $label );
		}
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

		// 1. Neither condition applies (manual policy, stable installed): unchecked switch saves immediately to stable.
		$direct_tracking = new ReleaseTrackingFacadeDouble(
			ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'manual', installed_version: '1.2.0' )
		);
		ReleaseManagementFixture::controls( $direct_tracking )->process_admin_post_request( 'change_channel', $base_post );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'stable' ) ), $direct_tracking->calls );

		// 2. Case A only (Automatic -> Manual): unconfirmed POST saves nothing and redirects to confirm page.
		$auto_tracking = new ReleaseTrackingFacadeDouble(
			ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable', deployment_policy: 'automatic', installed_version: '1.2.0' )
		);
		$auto_controls = ReleaseManagementFixture::controls( $auto_tracking );
		$auto_redirect = $auto_controls->process_admin_post_request( 'change_channel', $base_post + array( 'release_channel' => 'prerelease' ) );
		self::assertSame( array(), $auto_tracking->calls, 'Unconfirmed Automatic -> Manual channel change must not mutate.' );
		self::assert_contains_all( $auto_redirect, array( 'ran_booster_confirm=change-release-channel', 'confirm_channel=prerelease' ) );
		$auto_confirm = $confirm_from_redirect( $auto_controls, $auto_redirect );
		self::assertSame( 'Include preview releases?', $auto_confirm['heading'] );
		self::assertSame( array( 'Updates will change from Automatic to Manual.' ), $auto_confirm['descriptions'] );
		self::assertSame( '1', $auto_confirm['hidden_fields']['confirm_channel_change'] );
		self::assertSame( 'prerelease', $auto_confirm['hidden_fields']['release_channel'] );
		$auto_controls->process_admin_post_request( 'change_channel', $auto_confirm['hidden_fields'] );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'prerelease' ) ), $auto_tracking->calls );

		// 3. Combined Case A + Case B (Automatic + turning off installed preview): Automatic->Manual appears FIRST, then waiting line, then D2 go-back sentence.
		$combined_tracking = new ReleaseTrackingFacadeDouble(
			ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'automatic', installed_version: '1.3.0-beta.1' )
		);
		$combined_controls = ReleaseManagementFixture::controls( $combined_tracking );
		$combined_redirect = $combined_controls->process_admin_post_request( 'change_channel', $base_post );
		self::assertSame( array(), $combined_tracking->calls, 'Unconfirmed combined channel change must not mutate.' );
		$combined_confirm = $confirm_from_redirect( $combined_controls, $combined_redirect );
		self::assertSame( 'Turn off preview releases?', $combined_confirm['heading'] );
		self::assertSame( 'Turn off preview releases', $combined_confirm['confirm_label'] );
		self::assertSame(
			array(
				'Updates will change from Automatic to Manual.',
				'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.',
				'To go back sooner, install v1.1.0 from Releases after saving.',
			),
			$combined_confirm['descriptions']
		);
		self::assertSame( 'stable', $combined_confirm['hidden_fields']['release_channel'] );
		self::assertSame( '1', $combined_confirm['hidden_fields']['release_channel_switch'] );
		self::assertSame( '1', $combined_confirm['hidden_fields']['confirm_channel_change'] );
		$combined_controls->process_admin_post_request( 'change_channel', $combined_confirm['hidden_fields'] );
		self::assertSame( array( array( 'change_channel', 'plugin', 'example/example.php', 3, 'stable' ) ), $combined_tracking->calls );

		// 4. Case B on Disabled policy: ask-first explains waiting preview and omits the go-back sentence.
		$disabled_tracking = new ReleaseTrackingFacadeDouble(
			ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'prerelease', deployment_policy: 'disabled', installed_version: '1.3.0-beta.1' )
		);
		$disabled_controls = ReleaseManagementFixture::controls( $disabled_tracking );
		$disabled_redirect = $disabled_controls->process_admin_post_request( 'change_channel', $base_post );
		self::assertSame( array(), $disabled_tracking->calls );
		$disabled_confirm = $confirm_from_redirect( $disabled_controls, $disabled_redirect );
		self::assertSame(
			array( 'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.' ),
			$disabled_confirm['descriptions']
		);

		// Render views/packages/confirm-action.php directly with the returned view model.
		$render_confirm_view = static function ( array $package_confirm_action ): string {
			return self::capture(
				static function () use ( $package_confirm_action ): void {
					require dirname( __DIR__, 3 ) . '/views/packages/confirm-action.php';
				}
			);
		};
		$confirm_html        = $render_confirm_view( $combined_confirm );
		self::assert_contains_all(
			$confirm_html,
			array(
				'data-ran-booster-card="package-confirm"',
				'<h3 id="ran-booster-package-confirm-action-heading" class="ran-booster-dialog__title">',
				'ran-booster-package-confirm-card',
				'ran-booster-confirm-action__form',
				'data-ran-booster-confirm-action="change-release-channel"',
				'Turn off preview releases?',
				'Updates will change from Automatic to Manual.',
				'v1.3.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.',
				'To go back sooner, install v1.1.0 from Releases after saving.',
				'class="' . ButtonClasses::for( 'neutral', 'outline', false, true ) . '" data-ran-booster-confirm-cancel',
				'data-ran-booster-confirm-submit',
			)
		);
		self::assert_omits_all( $confirm_html, array( '<h2 id="ran-booster-package-confirm-action-heading"', 'ran-booster-credential-modal__form' ) );
		self::assert_order( $confirm_html, array( 'Updates will change from Automatic to Manual.', 'v1.3.0-beta.1 is a preview.' ) );

		// Destructive package confirms use danger/solid button classes.
		self::assertStringContainsString(
			'class="' . ButtonClasses::for( 'danger', 'solid' ) . '" data-ran-booster-confirm-submit',
			$render_confirm_view( array_merge( $combined_confirm, array( 'confirm_intent' => 'danger' ) ) )
		);

		// Forged nonce fails closed.
		$_GET['_ran_booster_confirm_nonce'] = 'forged';
		self::assertNull( $combined_controls->package_confirm_action( 'plugin', $package, $package->settings_url() ) );
		$_GET = array();
	}

	public function test_releases_check_now_prg_signs_identity_check_query_args_for_settings_only(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );

		// Settings Check now that succeeds signs a one-time token so GET landing runs confirm only when a conflict exists.
		$checked_query = $this->query_of( $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) + array( 'return_to_settings' => '1' ) ) );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $checked_query['ran_booster_release_identity_check'] ?? '' );
		self::assertNotEmpty( $checked_query['_ran_booster_release_identity_nonce'] ?? '' );
		self::assertArrayNotHasKey( 'ran_booster_release_identity_mode', $checked_query );

		// List page Check releases (without return_to_settings) never adds release identity query args.
		self::assertStringNotContainsString( 'ran_booster_release_identity_', $controls->process_admin_post_request( 'refresh', $this->request( 'refresh' ) ) );

		// Auth, rate-limit, unreachable, and check failure outcomes never sign an identity check.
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
				'data-ran-booster-managed-release-review',
			)
		);
		self::assertStringNotContainsString( 'reconnect', $live_html );
		self::assertMatchesRegularExpression( '/<button\b[^>]*\bdisabled="disabled"\s+data-ran-booster-repository-changed="1"\s+aria-disabled="true"\s+aria-describedby="ran-booster-repository-confirm-result"[^>]*data-ran-booster-managed-release-review/s', $live_html );
		self::assertMatchesRegularExpression( '/<button\b[^>]*\bdisabled="disabled"[^>]*\baria-describedby="ran-booster-repository-confirm-result"[^>]*\bdata-ran-booster-managed-release-native-update\b[^>]*>Update to 2\.0\.0<\/button>/s', $live_html );
		self::assertStringNotContainsString( '<a class="', strstr( $live_html, 'data-ran-booster-managed-release-native-update', true ) === false ? '' : substr( $live_html, (int) strpos( $live_html, 'data-ran-booster-managed-release-native-update' ) - 200, 260 ) );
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

		// 3. Branch package in persisted repository_changed state disables Use releases with aria-describedby pointing at the Saved repository row ID.
		$branch_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch' ) ) );
		$branch_controls->set_request_repository_confirm(
			'plugin',
			'example/example.php',
			3,
			null,
			'repo-42',
			'manual',
			PackageStatusProjection::repository_changed_state( null, 'repository_changed', null )
		);
		$branch_html = $this->render_section( $branch_controls, new PackageProjection( 'branch' ), 'release_asset' );

		self::assert_omits_all( $branch_html, array( 'id="ran-booster-release-repository-changed-notice"', 'reconnect' ) );
		self::assert_contains_all(
			$branch_html,
			array(
				'The repository changed identity.',
				'data-ran-booster-use-releases-ready="false"',
				'disabled="disabled" data-ran-booster-repository-changed="1"',
				'aria-describedby="ran-booster-branch-saved-repository-status"',
			)
		);
	}

	public function test_unsupported_subdirectory_release_shows_one_notice_with_disclosure_above_switch_to_branch(): void {
		$sentence = 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.';

		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$package = new PackageProjection( 'release_asset', $type );
			$html    = $this->render_section(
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
			self::assertSame( 1, substr_count( $above_switch, 'data-ran-booster-ui-notice ' ), $type );
			self::assertSame( 1, substr_count( $above_switch, 'Why this happened and how to fix it' ), $type );
			self::assertSame( 1, substr_count( (string) preg_replace( '/<details\b.*?<\/details>/s', '', $above_switch ), $sentence ), $type );
			self::assertStringContainsString( '<strong>Installed identity and Update URI</strong>', $html, $type );
			self::assertSame( 'is-error', $this->readiness_gate( $html, 'installed_identity' )['state'], $type );

			// Without a failure code, the eligibility gate notice still renders once.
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
			self::assertSame( 1, substr_count( $gate_only_html, $sentence ), $type );
		}
	}

	public function test_noscript_release_choices_use_decided_names_for_stable_and_preview_tracks(): void {
		$candidate = static fn ( string $version, string $tag, bool $prerelease, ?string $relationship = null ): array => array(
			'version'    => $version,
			'tag'        => $tag,
			'prerelease' => $prerelease,
		) + ( null !== $relationship ? array( 'version_relationship' => $relationship ) : array() );

		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$package = new PackageProjection( 'release_asset', $type );

			$stable_html = $this->render_display_settings(
				$package,
				ReleaseManagementFixture::status( 'release_asset', $type, installed_version: '0.3.0', channel: 'stable' ),
				'stable',
				browse_candidates: array(
					$candidate( '0.3.0', 'v0.3.0', false, 'same' ),
					$candidate( '0.2.0', 'v0.2.0', false, 'older' ),
				)
			);
			self::assert_contains_all( $stable_html, array( '<span>0.3.0 · Latest stable · Installed</span>', '<span>0.2.0 · Older than installed</span>' ), $type );
			self::assert_omits_all( $stable_html, array( 'Latest eligible', 'Installed/current', '(v0.3.0)' ), $type );

			$preview_status = ReleaseManagementFixture::status( 'release_asset', $type, installed_version: '2.0.0-beta.1', channel: 'prerelease' );
			$preview_html   = $this->render_display_settings(
				$package,
				$preview_status,
				'prerelease',
				browse_candidates: array(
					$candidate( '2.0.0-beta.2', 'v2.0.0-beta.2', true, 'newer' ),
					$candidate( '2.0.0-beta.1', 'v2.0.0-beta.1', true, 'same' ),
					$candidate( '1.5.0', 'v1.5.0', false, 'older' ),
					$candidate( '1.4.0', 'release-1.4.0', false, 'older' ),
				)
			);
			self::assert_contains_all(
				$preview_html,
				array(
					'<span>2.0.0-beta.2 · Latest pre-release · Newer than installed</span>',
					'<span>2.0.0-beta.1 · Pre-release · Installed</span>',
					'<span>1.5.0 · Latest stable · Older than installed</span>',
					'<span>1.4.0 · release-1.4.0 · Older than installed</span>',
				),
				$type
			);
			self::assert_omits_all( $preview_html, array( 'Latest eligible', 'Installed/current', '· Preview</span>' ), $type );

			$stable_above_preview_html = $this->render_display_settings(
				$package,
				$preview_status,
				'prerelease',
				browse_candidates: array(
					$candidate( '2.0.0', 'v2.0.0', false, 'newer' ),
					$candidate( '2.0.0-beta.1', 'v2.0.0-beta.1', true, 'same' ),
					$candidate( '1.5.0', 'v1.5.0', false, 'older' ),
				)
			);
			self::assert_contains_all(
				$stable_above_preview_html,
				array(
					'<span>2.0.0 · Latest stable · Newer than installed</span>',
					'<span>2.0.0-beta.1 · Pre-release · Installed</span>',
					'<span>1.5.0 · Older than installed</span>',
				),
				$type
			);
			self::assertStringNotContainsString( 'Latest pre-release', $stable_above_preview_html, $type );

			// Incomparable or missing-relationship candidates never claim "Latest stable" or "Latest pre-release".
			$incomparable_html = $this->render_display_settings(
				$package,
				ReleaseManagementFixture::status( 'release_asset', $type, installed_version: '', channel: 'prerelease' ),
				'prerelease',
				browse_candidates: array(
					$candidate( '2.0.0-beta.1', 'v2.0.0-beta.1', true, 'invalid' ),
					$candidate( '1.5.0', 'v1.5.0', false ),
				)
			);
			self::assert_contains_all(
				$incomparable_html,
				array(
					'<span>2.0.0-beta.1 · Pre-release · Version comparison unavailable</span>',
					'<span>1.5.0 · Version comparison unavailable</span>',
				),
				$type
			);
			self::assert_omits_all( $incomparable_html, array( 'Latest stable', 'Latest pre-release' ), $type );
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

		// 1. native_offer (both archive-bound release_id and live metadata-verified empty release_id yield native_offer + native_update_url, never manual_install).
		self::set_site_offer( $type, $identifier, '1.2.0' );
		foreach ( array( '42', '' ) as $offer_release_id ) {
			foreach ( array( 'manual', 'automatic' ) as $policy ) {
				$offered_status = new ReleaseTrackingStatus(
					$type,
					$identifier,
					'release_asset',
					3,
					'101',
					$policy,
					new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
					installed_version: '1.0.0',
					latest_version: '1.2.0',
					update_available: true,
					channel: 'stable',
					native_offer_release_id: $offer_release_id
				);
				$result         = $inspect( $offered_status );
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
		$non_matching_offer = $inspect(
			new ReleaseTrackingStatus(
				$type,
				$identifier,
				'release_asset',
				3,
				'101',
				'manual',
				new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
				installed_version: '1.0.0',
				latest_version: '1.1.0',
				update_available: true,
				channel: 'stable',
				native_offer_release_id: ''
			),
			'42',
			'1.2.0'
		);
		self::assertTrue( $non_matching_offer['successful'] );
		self::assertSame( '', $non_matching_offer['data']['chosen_refusal'] );
		self::assertSame( '1.2.0', $non_matching_offer['data']['chosen_install']['release_version'] ?? null );
		self::assertArrayNotHasKey( 'native_update_url', $non_matching_offer['data'] );

		// 2. forced_off takes precedence over native_offer and manual_required, withholding all install actions.
		self::set_site_offer( $type, $identifier, '1.2.0' );
		$forced = $inspect(
			new ReleaseTrackingStatus(
				$type,
				$identifier,
				'release_asset',
				3,
				'101',
				'automatic',
				new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
				installed_version: '1.0.0',
				latest_version: '1.2.0',
				update_available: true,
				channel: 'stable',
				native_offer_release_id: '42'
			),
			forced_off: true
		);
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
			$tracking                       = new ReleaseTrackingFacadeDouble(
				new ReleaseTrackingStatus(
					'plugin',
					$booster_id,
					'release_asset',
					3,
					'101',
					'manual',
					new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
					installed_version: '1.0.0',
					channel: 'stable'
				)
			);
			$tracking->candidate_inspection = self::ready_preflight( slug: 'ran-booster' );
			$result                         = ReleaseManagementFixture::controls( $tracking )->process_managed_browser_request(
				'inspect_candidate',
				$this->inspect_request( $tracking, 'plugin', $booster_id )
			);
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

		// 1. Success on Automatic (newer) and Disabled (newer + same-version reinstall).
		foreach ( array(
			array( 'automatic', '1.2.0' ),
			array( 'disabled', '1.2.0' ),
			array( 'disabled', '1.0.0' ),
		) as list( $policy, $version ) ) {
			list( $tracking, $controls, $post, $manual ) = $prepare_manual_post( $policy, $version );
			self::assertSame( '1', $manual['switch_to_manual'] );

			// Nonce binding: stripping switch_to_manual or forging its value is rejected without changing policy.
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

		// Notice copy for success and every post-policy-change failure states Updates plainly.
		self::assertStringContainsString( 'The chosen release was installed. Updates are set to Manual.', $this->render_notice( 'chosen_installed_manual_set', true ) );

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
				array(
					'status'               => 'failed',
					'code'                 => 'confirmation_changed',
					'finalization_pending' => false,
					'finalization'         => array(
						'commit'          => 'not_attempted',
						'host_completion' => 'completed',
						'lease'           => 'released',
						'archive_cleanup' => 'clean',
					),
				),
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

		// Live metadata-verified native offer appearing after inspection refuses with chosen_native_offer without mutating Updates.
		list( $tracking, $controls, $post ) = $prepare_manual_post();
		self::set_site_offer( $type, $identifier, '1.2.0' );
		self::assertStringContainsString( 'ran_booster_release_result=chosen_native_offer', $controls->process_admin_post_request( 'install_chosen', $post ) );
		self::assertSame( array(), $tracking->manual_policy_calls );
		self::clear_site_offers();

		// Lock unavailable, lock release failure, and registration failure during Manual policy switch never run install_release.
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

		// Older release with switch_to_manual=1 (even with a valid nonce and confirm_older=1) -> refuses without mutating Updates.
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

	public function test_noscript_release_choices_explain_older_releases_need_updates_set_to_manual(): void {
		$package    = new PackageProjection( 'release_asset', 'plugin' );
		$candidates = array(
			array(
				'version'              => '2.0.0',
				'tag'                  => 'v2.0.0',
				'prerelease'           => false,
				'version_relationship' => 'same',
			),
			array(
				'version'              => '1.5.0',
				'tag'                  => 'v1.5.0',
				'prerelease'           => false,
				'version_relationship' => 'older',
			),
		);

		foreach ( array( 'automatic', 'disabled' ) as $policy ) {
			$html = $this->render_display_settings( $package, ReleaseManagementFixture::status( 'release_asset', 'plugin', deployment_policy: $policy, installed_version: '2.0.0' ), 'stable', browse_candidates: $candidates );
			self::assertStringContainsString( 'Older releases need Updates set to Manual.', $html, $policy );
		}
		self::assertStringNotContainsString(
			'Older releases need Updates set to Manual.',
			$this->render_display_settings( $package, ReleaseManagementFixture::status( 'release_asset', 'plugin', deployment_policy: 'manual', installed_version: '2.0.0' ), 'stable', browse_candidates: $candidates )
		);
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
		self::assertStringContainsString( 'data-ran-booster-working-copy-switch="branch"', $rel_html );
		self::assertMatchesRegularExpression( '/<button\s+type="button"\s+id="ran-booster-switch-to-branch"\s+class="ran-booster-switch-disclosure__disabled-trigger"\s+disabled="disabled"\s+aria-disabled="true"\s+aria-describedby="' . preg_quote( $notice, '/' ) . '"\s+title="' . preg_quote( $reason, '/' ) . '"\s+data-ran-booster-working-copy="1"/s', $rel_html );
		self::assert_omits_all( $rel_html, array( 'data-ran-booster-ui-disclosure="package-switch-to-branch"', '<details id="ran-booster-switch-to-branch"', 'data-ran-booster-use-branch' ) );
		self::assertMatchesRegularExpression( '/<button type="submit" id="ran-booster-release-readiness-check"[^>]*aria-disabled="false"/', $rel_html );
		self::assertDoesNotMatchRegularExpression( '/<button type="submit" id="ran-booster-release-readiness-check"[^>]*\sdisabled(?:=|\s|>)/', $rel_html );

		$footer_html = self::capture( static fn () => ( new ReleaseManagementDisplay() )->render_update_source_actions( $rel_stat, false, true, 'plugin', false, '', true, $notice ) );
		self::assert_contains_all(
			$footer_html,
			array(
				'disabled="disabled"',
				'data-ran-booster-working-copy="1"',
				'aria-describedby="' . $notice . '"',
				'title="' . $reason . '"',
				'data-ran-booster-review-available="0"',
			)
		);

		$branch_html = $this->render_display_settings(
			new PackageProjection( 'branch', 'plugin' ),
			ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual', installed_version: '1.0.0' ),
			'stable',
			$nonces,
			working_copy_blocked: true,
			working_copy_notice_id: $notice
		);
		self::assertStringContainsString( 'data-ran-booster-working-copy-switch="releases"', $branch_html );
		self::assertMatchesRegularExpression( '/<button\s+type="button"\s+id="ran-booster-switch-to-releases"\s+class="ran-booster-switch-disclosure__disabled-trigger"\s+disabled="disabled"\s+aria-disabled="true"\s+aria-describedby="' . preg_quote( $notice, '/' ) . '"\s+title="' . preg_quote( $reason, '/' ) . '"\s+data-ran-booster-working-copy="1"/s', $branch_html );
		self::assert_omits_all( $branch_html, array( 'data-ran-booster-ui-disclosure="package-switch-to-releases"', '<details id="ran-booster-switch-to-releases"', '<summary', 'data-ran-booster-use-releases' ) );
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
		$cases    = array(
			'credential_expired' => array(
				'data'     => array( 'provider_failure' => 'credential_expired' ),
				'contains' => array( 'The credential has expired.' ),
			),
			'permission_denied'  => array(
				'data'     => array( 'provider_failure' => 'permission_denied' ),
				'contains' => array( 'The credential lacks permission for this request.' ),
			),
			'rate_limited'       => array(
				'data'     => array(
					'provider_failure' => 'rate_limited',
					'rate_limit'       => array(
						'provider' => 'GitHub',
						'retry_at' => $retry_at,
					),
				),
				'contains' => array(
					'data-ran-booster-rate-limit="GitHub"',
					'datetime="' . gmdate( 'Y-m-d\TH:i:s\Z', $retry_at ) . '"',
					'GitHub is limiting lookups from this site. Try again in about',
				),
			),
		);

		foreach ( $cases as $label => $case ) {
			$prospective                     = new ProspectiveReleaseFacadeDouble();
			$prospective->results['install'] = ProspectiveReleaseResult::failure( 'unable_to_check', $case['data'] );
			$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
			$redirect                        = $controls->process_prospective_install_redirect(
				array(
					'expected_type'                     => 'plugin',
					'ran_booster_release_install_nonce' => \RAN\Admin\ReleaseManagement\wp_create_nonce( $prospective->nonce_action( 'install', 'plugin' ) ),
					'release_id'                        => '42',
					'release_tag'                       => 'v1.2.0',
					'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
					'release_channel'                   => 'stable',
					'ran_booster'                       => array(
						'provider'   => 'gh',
						'repository' => 'workspace/example',
					),
				)
			);

			$_GET = $this->query_of( $redirect );
			$html = $this->render_controls_notice( $controls );
			$_GET = array();

			self::assert_contains_all( $html, $case['contains'], $label );
			self::assertStringNotContainsString( 'Published releases could not be checked.', $html, $label );
		}
	}

	public function test_managed_switch_chooser_signed_redirect_renders_structured_rate_limit_time_notice(): void {
		self::load_release_version();
		$retry_at = time() + 180;
		$iso_time = gmdate( 'Y-m-d\TH:i:s\Z', $retry_at );
		$cases    = array(
			'credentialed rate limit'          => array( null, 'GitHub', 'data-ran-booster-rate-limit="GitHub"', 'GitHub is limiting lookups from this site. Try again in about', false ),
			'anonymous rate limit'             => array( 'gh', 'GitHub', 'data-ran-booster-rate-limit="GitHub"', 'GitHub is limiting lookups from this site. Try again in about', true ),
			'unsafe provider label is bounded' => array( null, 'GitHub <script>alert(1)</script>', 'data-ran-booster-rate-limit=""', 'The Git provider is limiting lookups from this site. Try again in about', false ),
		);

		foreach ( $cases as $label => list( $anonymous_provider, $provider, $expected_attr, $expected_text, $expect_suffix ) ) {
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

	public function test_release_unavailable_display_renders_specific_copy_for_all_20_github_rejection_reasons(): void {
		$display  = new ReleaseManagementDisplay();
		$fallback = 'Booster could not confirm an eligible published release for this track.';
		$generic  = 'A published release was found, but it does not have exactly one package ZIP, or its header or Update URI does not match.';
		$reasons  = array(
			'digest_missing',
			'download_digest_mismatch',
			'package_asset_missing',
			'package_asset_ambiguous',
			'package_type_mismatch',
			'package_header_missing',
			'package_header_invalid',
			'package_header_ambiguous',
			'release_version_mismatch',
			'release_version_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_compatibility_invalid',
			'package_archive_too_large',
			'package_archive_size_invalid',
			'package_archive_unreadable',
			'package_archive_entry_limit',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
		);

		self::assertCount( 20, $reasons );
		$tagless_messages    = array();
		$actions_with_tag    = array();
		$actions_without_tag = array();
		foreach ( $reasons as $reason ) {
			foreach ( array(
				'with_tag'    => 'v2.0.0',
				'without_tag' => '',
			) as $mode => $detail ) {
				$message = $display->preflight_failure_message( 'release_unavailable', $reason, $detail );
				$context = $reason . ' (' . $mode . ')';
				self::assertNotSame( $fallback, $message, $context );
				self::assertNotSame( $generic, $message, $context );
				self::assertNotSame( 'Published release status needs attention.', $message, $context );

				$notice_html = $this->render_notice( 'release_unavailable', false, 'plugin', 'example/example.php', 'stable', null, $reason, $detail );
				self::assertStringContainsString( esc_html( $message ), $notice_html, $context );
				self::assert_omits_all(
					$notice_html,
					array(
						'Publish a release for the selected Stable or Preview track',
						'Make sure the release has exactly one package ZIP asset, and that its plugin or theme header',
					),
					$context
				);
				self::assertSame( 1, preg_match( '/<strong>What to do:<\/strong>\s*([^<]+)<\/p>/', $notice_html, $action_match ), $reason . ' missing What to do remedy (' . $mode . ')' );
				$action = trim( html_entity_decode( $action_match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				self::assertNotSame( '', $action, $reason . ' empty remedy (' . $mode . ')' );
				if ( 'with_tag' === $mode ) {
					$actions_with_tag[ $reason ] = $action;
				} else {
					$actions_without_tag[ $reason ] = $action;
					$tagless_messages[ $reason ]    = $message;
				}
			}
		}

		// All 20 rejection reasons produce distinct tagless messages and distinct remedies (with and without a release tag).
		self::assertCount( 20, array_unique( $tagless_messages ) );
		self::assertCount( 20, array_unique( $actions_with_tag ) );
		self::assertCount( 20, array_unique( $actions_without_tag ) );
		self::assertSame( $actions_without_tag, $actions_with_tag );
		foreach ( array(
			'package_asset_missing'        => 'The published release has no .zip package asset.',
			'package_asset_ambiguous'      => 'The published release has more than one .zip package asset.',
			'package_header_missing'       => 'The published package is missing a required WordPress plugin or theme header.',
			'package_header_invalid'       => 'The published package has an invalid WordPress plugin or theme header.',
			'package_header_ambiguous'     => 'The published ZIP contains multiple or duplicate WordPress package headers.',
			'package_archive_size_invalid' => 'The downloaded release ZIP size does not match the size reported by the release.',
			'release_version_mismatch'     => 'Release version mismatch — check published releases.',
			'release_version_invalid'      => 'The published release tag does not contain a valid package version.',
		) as $reason => $expected_copy ) {
			self::assertSame( $expected_copy, $tagless_messages[ $reason ] ?? null, $reason );
		}
		foreach ( array(
			'package_archive_entry_limit'    => 'Reduce the number of files',
			'package_archive_too_large'      => 'Reduce the release ZIP size',
			'package_archive_size_invalid'   => 'truncated or corrupted',
			'package_archive_path_unsafe'    => 'symlinks',
			'package_archive_path_duplicate' => 'duplicate or case-colliding',
			'package_archive_root_invalid'   => 'single matching top-level directory',
			'package_header_missing'         => 'Add the required WordPress plugin or theme header fields',
			'package_header_invalid'         => 'Fix malformed WordPress plugin or theme header values',
			'package_header_ambiguous'       => 'Remove extra header files or duplicate header declarations',
			'package_update_uri_missing'     => 'Add the exact Update URI header',
			'package_update_uri_invalid'     => 'Change the Update URI header',
			'release_version_mismatch'       => 'Align the packaged WordPress Version header',
			'release_version_invalid'        => 'valid version tag',
		) as $reason => $expected_remedy ) {
			self::assertStringContainsString( $expected_remedy, $actions_without_tag[ $reason ] ?? '', $reason );
		}
		$presenter = new ReleaseDiagnosticPresenter();
		foreach ( array( 'digest_missing', 'download_digest_mismatch', 'package_asset_missing', 'package_asset_ambiguous', 'package_type_mismatch', 'package_archive_unreadable', 'package_archive_size_invalid', 'package_archive_too_large', 'package_archive_path_unsafe', 'package_archive_path_duplicate', 'package_archive_root_invalid', 'package_archive_entry_limit' ) as $archive_reason ) {
			self::assertStringContainsString( 'publish a new release version', strtolower( $actions_without_tag[ $archive_reason ] ?? '' ), $archive_reason );
			self::assertStringNotContainsString( 're-upload', strtolower( $actions_without_tag[ $archive_reason ] ?? '' ), $archive_reason );
			$inspection_copy = strtolower( $presenter->managed_inspection_rejection_message( $archive_reason ) );
			self::assertStringContainsString( 'publish a new release version', $inspection_copy, $archive_reason );
			self::assert_omits_all( $inspection_copy, array( 're-upload', 'republish the zip' ), $archive_reason );
		}
	}
}
