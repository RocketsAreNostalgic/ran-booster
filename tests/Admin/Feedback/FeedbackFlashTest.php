<?php
/**
 * Tests for the closed-code feedback flash and its markup.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\Feedback;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\BoosterNoticeScope;
use RAN\Admin\Component\NonceField;
use RAN\Admin\Feedback\FeedbackFlash;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

final class FeedbackFlashTest extends TestCase {

	private const KEY = FeedbackFlash::USER_META_KEY;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_feedback_test'] = array(
			'user' => 1,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_feedback_test'] );
	}

	public function test_enqueue_stores_closed_codes_only(): void {
		FeedbackFlash::enqueue( 'release_check_current' );

		$stored = $GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ];
		self::assertSame( array( 'site', 'at', 'codes' ), array_keys( $stored ) );
		self::assertSame( 1, $stored['site'] );
		self::assertIsInt( $stored['at'] );
		self::assertSame( array( 'release_check_current' ), $stored['codes'] );
	}

	public function test_nothing_but_known_codes_can_enter_storage(): void {
		FeedbackFlash::enqueue( '<script>alert(1)</script>', 'https://example.test/?token=secret', 'Release check complete.', '' );
		self::assertSame( array(), $this->meta() );

		FeedbackFlash::enqueue( 'unknown', 'release_check_update', 'release_check_update', 'release_check_current', 'a', 'b' );
		self::assertSame(
			array( 'release_check_update', 'release_check_current' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ]['codes']
		);
	}

	public function test_a_later_enqueue_replaces_an_unread_flash(): void {
		FeedbackFlash::enqueue( 'release_check_current' );
		FeedbackFlash::enqueue( 'release_check_update' );

		self::assertSame( array( 'release_check_update' ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ]['codes'] );
	}

	public function test_render_prints_the_exact_static_fallback_and_deletes_the_flash_once(): void {
		FeedbackFlash::enqueue( 'release_check_current', 'release_check_update' );

		$first  = $this->render();
		$second = $this->render();

		self::assertSame(
			'<div class="ran-booster-feedback" data-ran-booster-feedback>'
			. '<div class="ran-booster-feedback__item" data-feedback-key="release_check_current" data-intent="success" role="status">Release check complete. No newer eligible release was found.</div>'
			. '<div class="ran-booster-feedback__item" data-feedback-key="release_check_update" data-intent="success" role="status">Release check complete.</div>'
			. '</div>',
			$first
		);
		self::assertSame( '', $second );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'][1] );
	}

	public function test_a_coded_check_result_is_its_inline_notice_and_never_a_flash_item(): void {
		FeedbackFlash::enqueue( 'refresh_skipped_disabled', 'refresh_check_failed', 'refresh_unchecked', 'refresh_rate_limited' );

		self::assertSame( array( 'warning', 'The Git provider rate-limited this lookup. Try again later.', '' ), FeedbackFlash::check_result( 'refresh_rate_limited' ) );

		self::assertSame( array(), $this->meta() );
		self::assertSame( '', $this->render() );
	}

	public function test_check_result_detail_html_links_activity_from_closed_routes_and_keeps_plain_text_copy(): void {
		$plain_failed = FeedbackFlash::check_result( 'refresh_check_failed' );
		self::assertSame(
			array( 'error', 'The release check failed.', 'Booster could not finish the check. Try again; if it repeats, see Activity.' ),
			$plain_failed
		);
		self::assertStringNotContainsString( '<a ', (string) $plain_failed[2] );

		$failed_html = FeedbackFlash::check_result_detail_html( 'refresh_check_failed', 'gh', 'plugin', 'example/example.php' );
		self::assertSame(
			'Booster could not finish the check. Try again; if it repeats, see <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) ) . '">Activity</a>.',
			$failed_html
		);

		$rejected_html = FeedbackFlash::check_result_detail_html( 'refresh_rejected', 'bb', 'theme', 'starter-theme' );
		self::assertSame(
			'It did not pass Booster&#039;s eligibility checks. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . rawurlencode( (string) wp_json_encode( array( 'bb', 'theme', 'starter-theme' ) ) ) . '">Activity</a> records the reason.',
			$rejected_html
		);

		// Invalid or omitted package context falls back to the general Activity page, never injecting caller input.
		$fallback_html = FeedbackFlash::check_result_detail_html( 'refresh_check_failed', 'https://evil.test/?x=1', 'plugin', 'example/example.php' );
		self::assertSame(
			'Booster could not finish the check. Try again; if it repeats, see <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Activity</a>.',
			$fallback_html
		);
		self::assertStringNotContainsString( 'evil.test', $fallback_html );

		// Non-Activity detail notices remain escaped plain text with no link.
		self::assertStringNotContainsString( '<a ', FeedbackFlash::check_result_detail_html( 'refresh_skipped_disabled', 'gh', 'plugin', 'example/example.php' ) );

		// Users without manage_options get unlinked plain text.
		$GLOBALS['ran_booster_feedback_test']['caps'] = array();

		$unlinked = FeedbackFlash::check_result_detail_html( 'refresh_check_failed', 'gh', 'plugin', 'example/example.php' );
		self::assertSame( 'Booster could not finish the check. Try again; if it repeats, see Activity.', $unlinked );
		self::assertStringNotContainsString( '<a ', $unlinked );

		// Hostile translations are escaped before link interpolation.
		$GLOBALS['ran_booster_feedback_test']['caps']      = array( 'manage_options' );
		$GLOBALS['ran_booster_feedback_test']['translate'] = '<script>x</script> %s';

		$escaped = FeedbackFlash::check_result_detail_html( 'refresh_check_failed' );
		self::assertStringNotContainsString( '<script>', $escaped );
		self::assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $escaped );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_activity_url_follows_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$GLOBALS['ran_booster_feedback_test']          = array(
			'user' => 1,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);

		$html = FeedbackFlash::check_result_detail_html( 'refresh_check_failed', 'gh', 'plugin', 'example/example.php' );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) ) . '">Activity</a>',
			$html
		);
	}

	public function test_a_check_made_while_updates_are_off_is_info_and_names_only_a_valid_version(): void {
		self::assertSame( 'info', FeedbackFlash::check_result( 'refresh_newer_while_off', '2.0.0' )[0] ?? null );
		self::assertSame( 'Newer release 2.0.0 available. Updates are off for this package.', FeedbackFlash::check_result( 'refresh_newer_while_off', '2.0.0' )[1] ?? null );
		self::assertSame( 'Newer release available. Updates are off for this package.', FeedbackFlash::check_result( 'refresh_newer_while_off', '<b>2</b>' )[1] ?? null );
		self::assertSame( 'Checked: no newer release. Updates are off for this package.', FeedbackFlash::check_result( 'refresh_current_while_off', '2.0.0' )[1] ?? null );
	}

	public function test_copy_is_one_whole_string_per_code(): void {
		FeedbackFlash::enqueue( 'release_check_current' );

		self::assertStringContainsString( '>Release check complete. No newer eligible release was found.</div>', $this->render() );
	}

	/** @return iterable<string, array{string, string, bool, string}> */
	public static function action_flash_code_cases(): iterable {
		yield 'core updates' => array( 'core_updates_checked', 'The Core updates check completed.', false, 'success' );
		yield 'storage configured' => array( 'storage_configured', 'Secure credential storage was configured.', false, 'success' );
		yield 'storage adopted' => array( 'storage_adopted', 'Existing credential storage was reconnected.', false, 'success' );
		yield 'storage reset' => array( 'storage_reset', 'Credential storage was reset.', false, 'success' );
		yield 'deployment runner' => array( 'deployment_runner_requested', 'The deployment runner was requested.', true, 'success' );
		yield 'deployment runner already scheduled' => array( 'deployment_runner_already_scheduled', 'The deployment runner is already scheduled.', true, 'info' );
		yield 'deployment runner not required' => array( 'deployment_runner_not_required', 'No queued deployments need the runner right now.', false, 'info' );
		yield 'deployment reconcile' => array( 'deployment_worker_reconciled', 'The protected deployment action was accepted.', true, 'success' );
		yield 'deployment retry' => array( 'deployment_retry_allowed', 'Retry is allowed. No package files or settings were changed. Pushes received while this package needed attention were skipped and will not replay automatically; use Reinstall or push again to catch up.', false, 'success' );
		yield 'debug capture started' => array( 'debug_capture_started', 'Temporary logging capture started.', false, 'success' );
		yield 'debug capture stopped' => array( 'debug_capture_stopped', 'Temporary logging capture stopped.', false, 'success' );
		yield 'debug capture deleted' => array( 'debug_capture_deleted', 'Temporary logging capture deleted.', false, 'success' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'action_flash_code_cases' )]
	public function test_action_flash_codes_render_closed_copy_and_activity_link_only_when_queued_or_accepted(
		string $code,
		string $expected_copy,
		bool $expects_activity_link,
		string $expected_intent
	): void {
		FeedbackFlash::enqueue( $code );
		$html = $this->render();

		self::assertStringContainsString( 'data-feedback-key="' . $code . '" data-intent="' . $expected_intent . '" role="status">', $html );
		self::assertStringContainsString( $expected_copy, $html );
		if ( $expects_activity_link ) {
			self::assertStringContainsString( '<a class="ran-booster-feedback__activity" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">View activity</a>', $html );
		} else {
			self::assertStringNotContainsString( 'ran-booster-feedback__activity', $html );
		}
	}

	public function test_deployment_runner_spawn_failed_renders_standalone_warning_flash(): void {
		FeedbackFlash::enqueue( 'deployment_runner_spawn_failed' );
		$html = $this->render();

		self::assertStringContainsString( 'data-feedback-key="deployment_runner_spawn_failed" data-intent="warning" data-feedback-standalone="1" role="status">', $html );
		self::assertStringContainsString(
			'<span>The deployment runner is scheduled, but WordPress could not trigger WP-Cron immediately. Run <a class="ran-booster-feedback__activity" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=diagnostics">Diagnostics</a> if deployments stay queued.</span>',
			$html
		);
		self::assertStringNotContainsString( 'View activity', $html );
		self::assertStringNotContainsString( 'Site Health', $html );
	}

	public function test_enqueue_records_the_current_site_and_keeps_one_of_each_code(): void {
		$GLOBALS['ran_booster_feedback_test']['blog'] = 7;
		FeedbackFlash::enqueue( 'release_check_update', 'release_check_update' );

		$stored = $this->meta()[1][ self::KEY ];
		self::assertSame( 7, $stored['site'] );
		self::assertSame( array( 'release_check_update' ), $stored['codes'] );
		self::assertNotSame( '', $this->render() );
	}

	public function test_translated_copy_is_escaped(): void {
		$GLOBALS['ran_booster_feedback_test']['translate'] = '<b onclick="x">&';
		FeedbackFlash::enqueue( 'release_check_update' );

		$html = $this->render();
		self::assertStringContainsString( '&lt;b onclick=&quot;x&quot;&gt;&amp;', $html );
		self::assertStringNotContainsString( '<b ', $html );
	}

	public function test_a_flash_at_exactly_the_ttl_is_still_shown(): void {
		FeedbackFlash::enqueue( 'release_check_current' );
		$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ]['at'] = time() - 60;

		self::assertNotSame( '', $this->render() );
	}

	public function test_a_non_array_codes_value_is_dropped_without_a_warning(): void {
		$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ] = array(
			'site'  => 1,
			'at'    => time(),
			'codes' => null,
		);

		$warnings = 0;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Count PHP warnings raised by malformed stored data.
		set_error_handler(
			static function () use ( &$warnings ): bool {
				++$warnings;

				return true;
			}
		);
		try {
			$html = $this->render();
		} finally {
			restore_error_handler();
		}

		self::assertSame( 0, $warnings );
		self::assertSame( '', $html );
		self::assertSame( array(), $this->meta()[1] );
	}

	public function test_two_tabs_consume_one_flash_once(): void {
		FeedbackFlash::enqueue( 'release_check_current' );
		// Both tabs read the row before either deletes it.
		$GLOBALS['ran_booster_feedback_test']['frozen'][1][ self::KEY ] = $GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ];

		$outputs = array( $this->render(), $this->render() );

		self::assertSame( 1, count( array_filter( $outputs, static fn ( string $html ): bool => '' !== $html ) ) );
	}

	public function test_an_expired_flash_prints_nothing_and_is_deleted(): void {
		FeedbackFlash::enqueue( 'release_check_current' );
		$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ]['at'] = time() - 61;

		self::assertSame( '', $this->render() );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'][1] );

		FeedbackFlash::enqueue( 'release_check_current' );
		$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ]['at'] = time() - 59;
		self::assertNotSame( '', $this->render() );
	}

	public function test_unknown_or_tampered_stored_values_are_dropped(): void {
		$at = time();
		foreach ( array(
			array(
				'site'  => 1,
				'at'    => $at,
				'codes' => array( 'unknown', 7, array( 'x' ), '<b>x</b>' ),
			),
			array(
				'site'  => 1,
				'at'    => (string) $at,
				'codes' => array( 'release_check_current' ),
			),
			array(
				'site'  => 1,
				'at'    => $at,
				'codes' => 'release_check_current',
			),
			'release_check_current',
		) as $tampered ) {
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ] = $tampered;
			self::assertSame( '', $this->render() );
		}
	}

	public function test_only_closed_copy_is_printed_even_when_storage_carries_extra_keys(): void {
		$GLOBALS['ran_booster_feedback_test']['meta'][1][ self::KEY ] = array(
			'site'    => 1,
			'at'      => time(),
			'codes'   => array( 'release_check_update', 'unknown' ),
			'message' => '<img src=x onerror=alert(1)>',
			'url'     => 'https://example.test/?secret=1',
		);

		$html = $this->render();

		self::assertStringNotContainsString( 'img', $html );
		self::assertStringNotContainsString( 'secret', $html );
		self::assertStringNotContainsString( 'unknown', $html );
		self::assertSame( 1, substr_count( $html, 'ran-booster-feedback__item"' ) );
	}

	public function test_a_flash_is_private_to_the_user_who_produced_it(): void {
		FeedbackFlash::enqueue( 'release_check_current' );

		$GLOBALS['ran_booster_feedback_test']['user'] = 2;
		self::assertSame( '', $this->render() );
		self::assertArrayHasKey( self::KEY, $GLOBALS['ran_booster_feedback_test']['meta'][1] );

		$GLOBALS['ran_booster_feedback_test']['user'] = 1;
		self::assertNotSame( '', $this->render() );
	}

	public function test_a_user_without_the_admin_capability_gets_nothing_and_keeps_the_flash(): void {
		FeedbackFlash::enqueue( 'release_check_current' );

		$GLOBALS['ran_booster_feedback_test']['caps'] = array();
		self::assertSame( '', $this->render() );
		self::assertArrayHasKey( self::KEY, $GLOBALS['ran_booster_feedback_test']['meta'][1] );
	}

	public function test_a_logged_out_request_neither_stores_nor_prints(): void {
		$GLOBALS['ran_booster_feedback_test']['user'] = 0;

		FeedbackFlash::enqueue( 'release_check_current' );

		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
		self::assertSame( '', $this->render() );
	}

	public function test_a_flash_belongs_to_the_site_that_produced_it(): void {
		FeedbackFlash::enqueue( 'release_check_current' );

		$GLOBALS['ran_booster_feedback_test']['blog'] = 2;
		self::assertSame( '', $this->render() );
		self::assertArrayHasKey( self::KEY, $GLOBALS['ran_booster_feedback_test']['meta'][1] );

		$GLOBALS['ran_booster_feedback_test']['blog'] = 1;
		self::assertNotSame( '', $this->render() );
	}

	/** @return array<int, array<string, mixed>> */
	private function meta(): array {
		return $GLOBALS['ran_booster_feedback_test']['meta'];
	}

	private function render(): string {
		ob_start();
		FeedbackFlash::render();

		return (string) ob_get_clean();
	}

	/** @return iterable<string, array{string, string}> */
	public static function provider_success_flash_codes(): iterable {
		yield 'credential validated' => array( 'credential_validated', 'Repository credential validated successfully.' );
		yield 'public lookup saved' => array( 'public_lookup_profile_saved', 'Default public repository lookup profile saved.' );
		yield 'public lookup anonymous' => array( 'public_lookup_profile_anonymous', 'Public repository lookup will use anonymous access.' );
	}

	#[DataProvider( 'provider_success_flash_codes' )]
	public function test_provider_success_flash_codes_render_closed_copy( string $code, string $expected_copy ): void {
		FeedbackFlash::enqueue( $code );
		$html = $this->render();

		self::assertStringContainsString( 'data-feedback-key="' . $code . '"', $html );
		self::assertStringContainsString( 'data-intent="success"', $html );
		self::assertStringContainsString( $expected_copy, $html );
	}

	/** @return iterable<string, array{string, ?string, ?string, bool}> */
	public static function scoped_error_feedback_key_cases(): iterable {
		yield 'signing secret delete row emits key' => array( 'ran-booster-delete-webhook-profile-error', null, 'interaction_validation_failure', true );
		yield 'webhook management panel emits key' => array( 'repository-webhook-management-error', null, 'interaction_unexpected_failure', true );
		yield 'credential add/edit modal omits key' => array( 'ran-booster-access-profile-error', null, 'interaction_validation_failure', false );
		yield 'credential delete modal omits key' => array( 'ran-booster-delete-access-profile-error', null, 'interaction_validation_failure', false );
		yield 'credential swap modal omits key' => array( 'ran-booster-swap-access-profile-error', null, 'interaction_validation_failure', false );
		yield 'webhook secret modal omits key' => array( 'ran-booster-webhook-profile-error', null, 'interaction_validation_failure', false );
		yield 'field-level error omits key' => array( 'ran-booster-delete-webhook-profile-error', 'secret', 'interaction_validation_failure', false );
		yield 'malformed key is rejected' => array( 'ran-booster-delete-webhook-profile-error', null, 'bad"key', false );
	}

	#[DataProvider( 'scoped_error_feedback_key_cases' )]
	public function test_scoped_error_notice_emits_feedback_key_only_outside_modal_regions( string $region_id, ?string $field, ?string $key, bool $expect_key ): void {
		$markup = NonceField::scoped_error_notice_markup( $region_id, 'Request failed.', $field, $key );

		if ( $expect_key ) {
			self::assertStringContainsString( 'data-feedback-key="' . (string) $key . '"', $markup );
		} else {
			self::assertStringNotContainsString( 'data-feedback-key=', $markup );
		}
	}

	public function test_the_flash_is_rendered_only_by_the_booster_shell_view_after_the_shell_notices(): void {
		$GLOBALS['ran_booster_notice_scope_screen'] = (object) array( 'id' => 'toplevel_page_ran-booster' );
		BoosterNoticeScope::render(
			static function (): void {
				echo '<div class="notice notice-warning"><p>Queued shell notice.</p></div>';
			}
		);
		FeedbackFlash::enqueue( 'release_check_current' );

		$flash_reads                                    = 0;
		$GLOBALS['ran_booster_feedback_test']['frozen'] = array(
			1 => /** @extends \ArrayObject<string, mixed> */ new class( self::KEY, $flash_reads ) extends \ArrayObject {
				public function __construct(
					private readonly string $target_key,
					private int &$reads
				) {
					parent::__construct();
				}

				// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayObject requires this exact interface method name.
				public function offsetExists( mixed $key ): bool {
					if ( $this->target_key === $key ) {
						++$this->reads;
					}

					return false;
				}
			},
		);

		$view           = 'notices';
		$messages       = array();
		$tabs           = array();
		$plugin_headers = array(
			'author'     => 'RAN',
			'author_uri' => 'https://example.test',
			'version'    => '1.0.0',
		);

		try {
			ob_start();
			require dirname( __DIR__, 3 ) . '/views/base.php';
			$html = (string) ob_get_clean();
		} finally {
			unset( $GLOBALS['ran_booster_notice_scope_screen'] );
			ob_start();
			BoosterNoticeScope::render_shell_notices();
			ob_end_clean();
		}

		self::assertSame( 1, $flash_reads );
		self::assertSame( 1, substr_count( $html, 'Queued shell notice.' ) );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-feedback' ) );
		self::assertSame( 1, substr_count( $html, 'data-feedback-key="release_check_current"' ) );
		$notice_pos = strpos( $html, 'Queued shell notice.' );
		$flash_pos  = strpos( $html, 'data-ran-booster-feedback' );
		self::assertIsInt( $notice_pos );
		self::assertIsInt( $flash_pos );
		self::assertGreaterThan( $notice_pos, $flash_pos );
		self::assertSame( '', $this->render() );
		self::assertSame( 2, $flash_reads );

		$root    = dirname( __DIR__, 3 );
		$callers = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/RAN', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension()
				&& str_contains( (string) file_get_contents( $file->getPathname() ), 'FeedbackFlash::render()' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
				$callers[] = $file->getFilename();
			}
		}
		self::assertSame( array(), $callers );
	}
}
