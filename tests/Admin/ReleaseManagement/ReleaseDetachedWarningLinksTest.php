<?php
/**
 * Focused contracts for Batch 3 (#1117) actionable warning and notice links on release management panels.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\ReleaseManagement\ReleaseDiagnosticPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

/** Verifies single-link discipline, capability gating, network-aware URLs, and plain-text fallbacks across release panels. */
final class ReleaseDetachedWarningLinksTest extends TestCase {
	private const ADMIN   = 'https://example.test/wp-admin/';
	private const NETWORK = 'https://example.test/wp-admin/network/';

	#[Before]
	#[After]
	public function reset_environment(): void {
		ReleaseManagementFixture::reset_word_press();
		unset(
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_test_environment_type']
		);
	}

	/** @param list<string> $denied_caps */
	#[DataProvider( 'return_to_branch_blocked_cases' )]
	public function test_switch_to_branch_blocked_warnings_link_inline_and_keep_tooltip_plain(
		bool $source_paused,
		bool $provider_unavailable,
		array $denied_caps,
		bool $multisite,
		string $expected_notice_html,
		string $expected_tooltip_text
	): void {
		$this->set_env( $denied_caps, $multisite );
		if ( $source_paused ) {
			$GLOBALS['ran_booster_test_environment_type'] = 'production';
		}
		$package = new PackageProjection( 'release_asset', 'plugin' );
		$status  = ReleaseManagementFixture::status( 'release_asset', 'plugin', deployment_policy: 'manual' );
		$display = new ReleaseManagementDisplay();

		ob_start();
		$display->render_settings(
			$package,
			$status,
			$package->settings_url(),
			'stable',
			array( 'return_to_branch' => 'nonce-return' ),
			return_provider_available: ! $provider_unavailable
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<p>' . $expected_notice_html . '</p>', $html );
		self::assertStringContainsString(
			'<span id="ran-booster-release-return-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>' . esc_html( $expected_tooltip_text ) . '</span>',
			$html
		);
	}

	/** @return iterable<string, array{bool, bool, list<string>, bool, string, string}> */
	public static function return_to_branch_blocked_cases(): iterable {
		$paused_plain   = 'Updates are paused by a site setting, so this package can\'t switch to Branch.';
		$provider_plain = 'The Git provider or its branch archive support is unavailable, so this package can\'t switch to Branch.';

		yield 'source_paused authorized single-site' => array(
			true,
			false,
			array(),
			false,
			'Updates are paused by a <a href="' . self::ADMIN . 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>, so this package can&#039;t switch to Branch.',
			$paused_plain,
		);
		yield 'source_paused authorized multisite' => array(
			true,
			false,
			array(),
			true,
			'Updates are paused by a <a href="' . self::NETWORK . 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>, so this package can&#039;t switch to Branch.',
			$paused_plain,
		);
		yield 'source_paused unauthorized stays plain' => array(
			true,
			false,
			array( 'manage_options' ),
			false,
			'Updates are paused by a site setting, so this package can&#039;t switch to Branch.',
			$paused_plain,
		);
		yield 'provider_unavailable authorized single-site' => array(
			false,
			true,
			array(),
			false,
			'The <a href="' . self::ADMIN . 'admin.php?page=ran-booster-extensions">Git provider</a> or its branch archive support is unavailable, so this package can&#039;t switch to Branch.',
			$provider_plain,
		);
		yield 'provider_unavailable authorized multisite' => array(
			false,
			true,
			array(),
			true,
			'The <a href="' . self::NETWORK . 'admin.php?page=ran-booster-extensions">Git provider</a> or its branch archive support is unavailable, so this package can&#039;t switch to Branch.',
			$provider_plain,
		);
		yield 'provider_unavailable unauthorized stays plain' => array(
			false,
			true,
			array( 'manage_options' ),
			false,
			'The Git provider or its branch archive support is unavailable, so this package can&#039;t switch to Branch.',
			$provider_plain,
		);
	}

	/** @param list<string> $denied_caps */
	#[DataProvider( 'operation_notice_link_cases' )]
	public function test_operation_notices_render_single_capability_gated_links_while_result_message_stays_plain(
		string $code,
		string $reason,
		string $detail,
		string $provider_code,
		?string $registered_provider,
		array $denied_caps,
		bool $multisite,
		string $expected_fragment,
		bool $expect_link
	): void {
		$this->set_env( $denied_caps, $multisite );
		$presenter = new ReleaseDiagnosticPresenter();
		$plain     = $presenter->result_message( $code, false, 'plugin', 'stable', null, $reason, $detail );
		self::assertStringNotContainsString( '<a ', $plain );

		$links   = null !== $registered_provider
			? new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry( array( new ExternalFixtureProvider( $registered_provider ) ) ) ) )
			: null;
		$display = new ReleaseManagementDisplay( $presenter );

		ob_start();
		$display->render_operation_notice(
			$code,
			false,
			'plugin',
			'example/example.php',
			'stable',
			null,
			$reason,
			$detail,
			'',
			$provider_code,
			null,
			$links
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( $expected_fragment, $html );
		if ( ! $expect_link ) {
			self::assertStringNotContainsString( '<a href=', $html );
		} else {
			self::assertSame( 1, substr_count( $html, '<a href=' ) );
		}
	}

	/** @return iterable<string, array{string, string, string, string, ?string, list<string>, bool, string, bool}> */
	public static function operation_notice_link_cases(): iterable {
		$pkg_filter = rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) );

		yield 'source_paused authorized single-site' => array( 'source_paused', '', '', 'gh', null, array(), false, 'Updates are paused by a <a href="' . self::ADMIN . 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. No files were changed.', true );
		yield 'source_paused authorized multisite' => array( 'source_paused', '', '', 'gh', null, array(), true, 'Updates are paused by a <a href="' . self::NETWORK . 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. No files were changed.', true );
		yield 'source_paused unauthorized plain text' => array( 'source_paused', '', '', 'gh', null, array( 'manage_options' ), false, 'Updates are paused by a site setting. No files were changed.', false );

		yield 'lookup_rate_limited authorized single-site' => array( 'lookup_rate_limited', '', '1795000000:GitHub', 'gh', 'gh', array(), false, 'Or choose a dedicated lookup credential in <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=gh">provider settings</a>.', true );
		yield 'lookup_rate_limited authorized multisite' => array( 'lookup_rate_limited', '', '1795000000:GitHub', 'gh', 'gh', array(), true, 'Or choose a dedicated lookup credential in <a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=gh">provider settings</a>.', true );
		yield 'lookup_rate_limited unauthorized plain text' => array( 'lookup_rate_limited', '', '1795000000:GitHub', 'gh', 'gh', array( 'manage_options' ), false, 'Or choose a dedicated lookup credential in provider settings.', false );
		yield 'lookup_rate_limited missing provider slug plain text' => array( 'lookup_rate_limited', '', '1795000000:GitHub', '', 'gh', array(), false, 'Or choose a dedicated lookup credential in provider settings.', false );
		yield 'lookup_rate_limited unregistered provider tab plain text' => array( 'lookup_rate_limited', '', '1795000000:GitHub', 'gh', 'bb', array(), false, 'Or choose a dedicated lookup credential in provider settings.', false );

		yield 'operation_in_progress authorized single-site' => array( 'operation_in_progress', '', '', 'gh', null, array(), false, '<a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . $pkg_filter . '">Another deployment</a> is still running or needs attention. No package was installed.', true );
		yield 'operation_in_progress authorized multisite' => array( 'operation_in_progress', '', '', 'gh', null, array(), true, '<a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . $pkg_filter . '">Another deployment</a> is still running or needs attention. No package was installed.', true );
		yield 'operation_in_progress unauthorized plain text' => array( 'operation_in_progress', '', '', 'gh', null, array( 'manage_options' ), false, 'Another deployment is still running or needs attention. No package was installed.', false );
		yield 'preflight_unavailable operation_in_progress unauthorized plain text' => array( 'preflight_unavailable', 'operation_in_progress', '', 'gh', null, array( 'manage_options' ), false, 'Another deployment is still running or needs attention. No package was installed.', false );

		yield 'lock_unavailable authorized single-site' => array( 'lock_unavailable', '', '', 'gh', null, array(), false, 'check for an <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">interrupted update</a>.', true );
		yield 'lock_unavailable authorized multisite' => array( 'lock_unavailable', '', '', 'gh', null, array(), true, 'check for an <a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">interrupted update</a>.', true );
		yield 'lock_unavailable unauthorized plain text' => array( 'lock_unavailable', '', '', 'gh', null, array( 'manage_options' ), false, 'check for an interrupted update.', false );

		yield 'branch_switch_unavailable authorized single-site' => array( 'branch_switch_unavailable', '', '', 'gh', null, array(), false, 'check <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Booster’s storage</a>.', true );
		yield 'branch_switch_unavailable authorized multisite' => array( 'branch_switch_unavailable', '', '', 'gh', null, array(), true, 'check <a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Booster’s storage</a>.', true );
		yield 'branch_switch_unavailable unauthorized plain text' => array( 'branch_switch_unavailable', '', '', 'gh', null, array( 'manage_options' ), false, 'check Booster’s storage.', false );

		yield 'chosen_self_target authorized single-site' => array( 'chosen_self_target', '', '', 'gh', null, array(), false, 'Use <a href="' . self::ADMIN . 'update-core.php">WordPress Updates</a> instead. No settings were changed.', true );
		yield 'chosen_self_target authorized multisite' => array( 'chosen_self_target', '', '', 'gh', null, array(), true, 'Use <a href="' . self::NETWORK . 'update-core.php">WordPress Updates</a> instead. No settings were changed.', true );
		yield 'chosen_self_target unauthorized update_plugins plain text' => array( 'chosen_self_target', '', '', 'gh', null, array( 'update_plugins' ), false, 'Use WordPress Updates instead. No settings were changed.', false );
	}

	public function test_preflight_unavailable_operation_in_progress_links_another_deployment_to_package_activity(): void {
		$pkg_filter = rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) );
		$presenter  = new ReleaseDiagnosticPresenter();
		$html       = $presenter->linked_switch_result_html( 'preflight_unavailable', false, 'plugin', 'example/example.php', '', 'gh', null, null, 'operation_in_progress' );

		self::assertSame(
			'<a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . $pkg_filter . '">Another deployment</a> is still running or needs attention. No package was installed.',
			$html
		);
	}

	/** @param list<string> $denied_caps */
	#[DataProvider( 'repository_source_blocked_cases' )]
	public function test_repository_source_blocked_gate_notice_links_package_storage_with_capability_gate(
		string $source,
		array $denied_caps,
		bool $multisite,
		string $expected_paragraph
	): void {
		$this->set_env( $denied_caps, $multisite );
		$package = new PackageProjection( $source, 'plugin' );
		$status  = ReleaseManagementFixture::status( $source, 'plugin', failure_code: 'repository_source_unavailable' );
		$display = new ReleaseManagementDisplay();

		ob_start();
		$display->render_settings( $package, $status, $package->settings_url() );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-release-gate-notice', $html );
		self::assertStringContainsString( '<p>' . $expected_paragraph . '</p>', $html );
	}

	/** @return iterable<string, array{string, list<string>, bool, string}> */
	public static function repository_source_blocked_cases(): iterable {
		foreach ( array( 'release_asset', 'branch' ) as $source ) {
			yield $source . ' authorized single-site' => array( $source, array(), false, 'Booster could not safely read this package&#039;s repository storage. Check <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">package storage</a> and retry.' );
			yield $source . ' authorized multisite' => array( $source, array(), true, 'Booster could not safely read this package&#039;s repository storage. Check <a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">package storage</a> and retry.' );
			yield $source . ' unauthorized plain text' => array( $source, array( 'manage_options' ), false, 'Booster could not safely read this package&#039;s repository storage. Check package storage and retry.' );
		}
	}

	/** @param list<string> $denied_caps */
	#[DataProvider( 'failure_help_cases' )]
	public function test_render_failure_help_gates_links_and_avoids_unlinked_extra_screen_names(
		string $code,
		array $denied_caps,
		bool $multisite,
		bool $expect_links,
		string $expected_base
	): void {
		$this->set_env( $denied_caps, $multisite );
		$presenter = new ReleaseDiagnosticPresenter();

		ob_start();
		$presenter->render_failure_help( $code );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<strong>What Booster found:</strong>', $html );
		self::assertStringContainsString( '<strong>What to do:</strong>', $html );
		self::assertStringContainsString( '<code>' . $code . '</code>', $html );
		self::assertStringNotContainsString( '<p></p>', $html );

		self::assertSame( 1, preg_match( '/<strong>What to do:<\/strong>\s*([^<]+)<\/p>/', $html, $matches ) );
		$action_prose = $matches[1] ?? '';
		foreach ( array( 'Plugins or Themes', 'Activity', 'Documentation', 'Troubleshooting' ) as $unlinked_screen ) {
			self::assertStringNotContainsString( $unlinked_screen, $action_prose );
		}

		if ( $expect_links ) {
			self::assertStringContainsString( 'href="' . $expected_base . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=', $html );
		} else {
			foreach ( array( 'Read documentation', 'Open Troubleshooting', 'tab=documentation', 'tab=troubleshooting', ' · ', '<a ' ) as $omitted ) {
				self::assertStringNotContainsString( $omitted, $html );
			}
		}
	}

	/** @return iterable<string, array{string, list<string>, bool, bool, string}> */
	public static function failure_help_cases(): iterable {
		foreach ( array( 'github_updater_status_unavailable', 'unverified_install_result', 'preflight_unavailable', 'unrecognized_release_failure_code' ) as $code ) {
			yield $code . ' authorized single-site' => array( $code, array(), false, true, self::ADMIN );
			yield $code . ' authorized multisite' => array( $code, array(), true, true, self::NETWORK );
			yield $code . ' unauthorized omits link row' => array( $code, array( 'manage_options' ), false, false, self::ADMIN );
		}
	}

	/** @param list<string> $denied_caps */
	private function set_env( array $denied_caps, bool $multisite ): void {
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = $denied_caps;
		$GLOBALS['ran_booster_release_management_test_multisite']           = $multisite;
		$GLOBALS['ran_booster_package_view_multisite']                      = $multisite;
	}
}
