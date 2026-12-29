<?php
/**
 * Unit and process-isolated tests for credential expiry reminders, notices, and notice-preference CAS leases.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryNoticeController;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\CredentialExpiryReminder;
use RAN\Admin\NoticePreference;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\ProviderTabLinks;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\CredentialExpiryReport;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\AtomicStorage;
use RAN\Tests\Admin\Support\ExpiryReminderProvider;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryWpdb;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;

/**
 * Verifies credential expiry boundary classification, notice rendering, escaping, redaction, and CAS-leased preferences.
 */
final class CredentialExpiryReminderTest extends TestCase {

	use AssertsMarkupStrings;
	use TempDirectoryTrait;

	private const string UNSAVED_TAG = 'fedcba9876543210fedcba9876543210';
	/** @var array<string, string> */
	private const array KNOWN_EVENTS = array(
		'a' => 'one',
		'b' => 'two',
	);

	private mixed $previous_wpdb;
	private ReminderLeaseDatabase $lock_database;
	private string $directory;
	private string $path;
	private SecretsFile $secrets;
	private InMemoryCredentialExpiryObservationStore $observations;
	private DateTimeImmutable $now;
	private ProviderRegistry $providers;

	#[Before]
	protected function set_up(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->lock_database = new ReminderLeaseDatabase();
		self::set_wpdb( $this->lock_database );

		$GLOBALS['ran_booster_admin_test_translations'] = array();
		$GLOBALS['ran_booster_expiry_test_screen']      = 'toplevel_page_ran-booster';
		$_GET['tab']                                    = 'gh';
		$GLOBALS['ran_booster_repository_admin_translations']          = array();
		$GLOBALS['ran_booster_repository_admin_allowed']               = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = true;
		$GLOBALS['ran_booster_repository_admin_user_id']               = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']             = array();
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = false;

		$this->directory    = $this->make_temp_dir( 'ran-booster-expiry-reminder-' );
		$this->path         = $this->directory . '/secrets.php';
		$this->now          = new DateTimeImmutable( '2026-07-23T12:00:00Z', new DateTimeZone( 'UTC' ) );
		$this->observations = new InMemoryCredentialExpiryObservationStore();
		$policies           = new ProviderSecretPolicyCatalog();
		$this->secrets      = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$this->providers    = new ProviderRegistry( array( new ExpiryReminderProvider() ), $policies );
		$this->observations->read_material_tags_with( fn ( string $provider, string $id ): string => $this->secrets->credential_material_tag( $provider, $id ) ?? self::UNSAVED_TAG );
	}

	#[After]
	protected function tear_down(): void {
		InMemorySiteKeyStore::reset( $this->path );
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$_POST['mode'],
			$_POST['state'],
			$_POST['scope'],
			$_GET['tab'],
			$GLOBALS['ran_booster_expiry_test_screen'],
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_user_id'],
			$GLOBALS['ran_booster_repository_admin_user_meta'],
			$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'],
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_repository_admin_translations'],
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ]
		);
		self::set_wpdb( $this->previous_wpdb );
	}

	#[TestWith( array( false ), 'empty notice' )]
	#[TestWith( array( true ), 'existing reminder' )]
	public function test_provider_without_credentials_preserves_the_admin_notice( bool $has_expiring_credential ): void {
		if ( $has_expiring_credential ) {
			$this->credential( 'expiring', 'Existing credential', '+2 days' );
		}
		$before = new CredentialExpiryNotice( $this->reminders() );
		self::assertSame( $has_expiring_credential, $before->should_load_dismissal_script() );
		$summary = $before->overview_summary();
		$this->providers->register( new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( 'public-only' ), 'Public-only provider', 'https://example.test/', 'Owner', new ProviderAdminMetadata( array(), array() ) ) ) );

		$after = new CredentialExpiryNotice( $this->reminders() );
		self::assertSame( array( $has_expiring_credential, $summary ), array( $after->should_load_dismissal_script(), $after->overview_summary() ) );
		$html = $this->render_notice( $after );
		if ( $has_expiring_credential ) {
			self::assertStringContainsString( 'Existing credential (GitHub): Expires in 2 days.', $html );
			self::assertStringNotContainsString( 'Public-only provider', $html );
		} else {
			self::assertSame( '', $html );
		}
	}

	public function test_exact_warning_urgent_and_expired_boundaries_use_the_injected_clock(): void {
		$cases = array(
			'future'  => '+30 days +1 second',
			'warning' => '+30 days',
			'urgent'  => '+7 days',
			'expired' => $this->now,
		);
		foreach ( $cases as $stage => $expiry ) {
			$this->credential( $stage, ucfirst( $stage ), $expiry );
		}

		$reminders = $this->reminders();
		foreach ( array_keys( $cases ) as $stage ) {
			self::assertSame( $stage, $reminders->status( 'gh', $this->profile( $stage ) )['stage'] );
		}
		self::assertSame( array( 'expired', 'urgent', 'warning' ), array_column( $reminders->affected(), 'stage' ) );
	}

	/** @return array<string, array{0: ?string, 1: ?int, 2: ?string, 3: ?string, 4: ?string, 5: ?string, 6: ?string, 7: string, 8: ?int, 9: ?string}> */
	public static function expiry_precedence_and_cutoff_cases(): array {
		return array(
			'earlier manual'       => array( null, 40, '2026-07-24', null, 'manual', '2026-07-24T23:59:59Z', null, 'urgent', 2, null ),
			'earlier removal'      => array( null, 40, null, '2026-07-24', 'manual', '2026-07-24T23:59:59Z', null, 'urgent', 2, null ),
			'earlier provider'     => array( null, 5, '2026-09-15', null, 'provider', '2026-07-28T12:00:00Z', '2026-07-23T12:00:00Z', 'urgent', 5, null ),
			'manual only'          => array( null, null, '2026-07-24', null, 'manual', '2026-07-24T23:59:59Z', null, 'urgent', 2, null ),
			'unknown'              => array( null, null, null, null, null, null, null, 'unknown', null, 'Expiry unknown' ),
			'manual start of day'  => array( '2026-07-23T00:00:00Z', null, '2026-07-23', null, 'manual', '2026-07-23T23:59:59Z', null, 'urgent', 1, null ),
			'manual end of day'    => array( '2026-07-23T23:59:59Z', null, '2026-07-23', null, 'manual', '2026-07-23T23:59:59Z', null, 'urgent', 1, null ),
			'manual next day'      => array( '2026-07-24T00:00:00Z', null, '2026-07-23', null, 'manual', '2026-07-23T23:59:59Z', null, 'expired', 0, 'Expired July 23, 2026' ),
			'removal start of day' => array( '2026-07-23T00:00:00Z', null, null, '2026-07-23', 'manual', '2026-07-23T23:59:59Z', null, 'urgent', 1, null ),
			'removal end of day'   => array( '2026-07-23T23:59:59Z', null, null, '2026-07-23', 'manual', '2026-07-23T23:59:59Z', null, 'urgent', 1, null ),
			'removal next day'     => array( '2026-07-24T00:00:00Z', null, null, '2026-07-23', 'manual', '2026-07-23T23:59:59Z', null, 'expired', 0, 'Expired July 23, 2026' ),
		);
	}

	#[DataProvider( 'expiry_precedence_and_cutoff_cases' )]
	public function test_earliest_expiry_and_end_of_day_utc_cutoff( ?string $clock_iso, ?int $provider_days, ?string $manual_date, ?string $destroy_on, ?string $expected_source, ?string $expected_effective, ?string $expected_observed_at, string $expected_stage, ?int $expected_days, ?string $expected_badge ): void {
		$this->credential( 'case', 'Case', null !== $provider_days ? '+' . $provider_days . ' days' : null );
		if ( null !== $manual_date ) {
			$this->observations->set_manual_expiry( provider: 'gh', profile_id: 'case', expires_on: $manual_date );
		}
		$profile = $this->profile( 'case' );
		if ( null !== $destroy_on ) {
			$profile['self_destruct'] = true;
			$profile['destroy_on']    = $destroy_on;
		}
		if ( null !== $clock_iso ) {
			$this->now = new DateTimeImmutable( $clock_iso, new DateTimeZone( 'UTC' ) );
		}

		$status = $this->reminders()->status( 'gh', $profile );
		self::assertSame( array( $expected_source, $expected_effective, $expected_observed_at, $expected_stage, $expected_days ), array( $status['source'], $status['effective_expires_at'], $status['observed_at'], $status['stage'], $status['days'] ) );
		if ( null !== $expected_badge ) {
			self::assertSame( $expected_badge, $status['badge_label'] );
		}
	}

	public function test_reminder_translation_and_unavailable_provider_tab_fallback(): void {
		$this->credential( 'translated', 'Translated credential', '+2 days' );
		$translations = array(
			'Expires in %d day' . "\0" . 'Expires in %d days' => array(
				'single' => 'Expires in %d translated day',
				'plural' => 'Expires in %d translated days',
			),
			'%1$s (%2$s): %3$s.' => '%1$s [%2$s]: %3$s!',
			'Replace %s'         => 'Replace translated %s',
		);
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']       = $translations;
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'] = $translations;
		self::assert_contains_all( $this->render_notice(), array( 'Translated credential [GitHub]: Expires in 2 translated days!', 'Replace translated Translated credential' ) );

		$render_for = function ( string $provider_code ): string {
			$tab_links = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry( array( new ExternalFixtureProvider( $provider_code ) ) ) ) );
			$notice    = new CredentialExpiryNotice( $this->reminders(), $tab_links );
			return $this->render_notice( $notice ) . (string) wp_json_encode( $notice->overview_summary() );
		};
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=translated', $render_for( 'gh' ) );
		$fallback_html = $render_for( 'bb' );
		self::assertStringContainsString( 'tab=overview', $fallback_html );
		self::assert_omits_all( $fallback_html, array( 'tab=gh', 'replace_credential' ) );
		self::assertStringNotContainsString( 'tab=gh', str_replace( '\\/', '/', $fallback_html ) );
	}

	public function test_overview_reuses_the_expiry_notice_captured_for_this_request(): void {
		$this->credential( 'overview_expiry', 'Overview credential', '+2 days' );
		$notice = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $notice->should_load_dismissal_script() );
		self::assertStringContainsString( 'Overview credential (GitHub): Expires in 2 days.', $this->render_notice( $notice ) );

		$onboarding = array(
			'view'                => 'dashboard',
			'credential_expiry'   => $notice->overview_summary(),
			'attention'           => OnboardingViewTest::attention_for( $notice->overview_summary() ),
			'provider_links'      => array(
				array(
					'label' => 'GitHub',
					'url'   => '/provider',
				),
			),
			'install_plugin_url'  => '/install-plugin',
			'install_theme_url'   => '/install-theme',
			'portability_url'     => '/portability',
			'documentation_url'   => '/documentation',
			'troubleshooting_url' => '/troubleshooting',
			'plugins_url'         => '/plugins',
			'themes_url'          => '/themes',
			'activity_url'        => '/activity',
			'inventory'           => array(
				'plugins'  => 0,
				'themes'   => 0,
				'disabled' => 0,
				'complete' => true,
			),
		);
		$reads      = $this->observations->read_count;
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		} finally {
			$overview_html = (string) ob_get_clean();
		}
		self::assertSame( array( $reads, 1 ), array( $this->observations->read_count, substr_count( $overview_html, 'Overview credential' ) ) );
		self::assert_contains_all( $overview_html, array( 'Needs attention', 'Overview credential', 'tab=gh&amp;view=credentials&amp;replace_credential=overview_expiry' ) );
		self::assert_omits_all( $overview_html, array( 'test-token-overview_expiry', 'Current credential expiry is unknown' ) );
	}

	public function test_overview_summary_caching_bounds_auth_and_state_distinctions(): void {
		$this->credential( 'cached', 'Cached credential', '+2 days' );
		$profile = $this->profile( 'cached' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'gh' )->willReturn( array( 'cached' => $profile ) );
		$notice = new CredentialExpiryNotice( $this->reminders( secrets: $secrets ) );
		$reads  = $this->observations->read_count;
		self::assertSame( array( self::empty_summary( 'unknown', null ), $reads ), array( $notice->overview_summary(), $this->observations->read_count ) );
		self::assertTrue( $notice->should_load_dismissal_script() );
		$reads   = $this->observations->read_count;
		$summary = $notice->overview_summary();
		self::assertSame( array( $summary, $reads, 'captured', 1 ), array( $notice->overview_summary(), $this->observations->read_count, $summary['status'], $summary['total'] ) );
		self::assertSame( array( 'provider', 'provider_label', 'label', 'badge_label', 'stage', 'effective_expires_at', 'source', 'observed_at', 'url' ), array_keys( $summary['items'][0] ) );
		self::assertSame( '2026-07-23T12:00:00Z', $summary['items'][0]['observed_at'] );
		self::assertStringContainsString( 'page=ran-booster&tab=gh&view=credentials&replace_credential=cached', $summary['items'][0]['url'] );

		// Replacement clears capture to empty; unreadable storage reports unavailable.
		$this->credential( 'cached', 'After replacement' );
		$this->observations->reset_for_replacement( 'gh', 'cached' );
		$fresh = new CredentialExpiryNotice( $this->reminders() );
		self::assertFalse( $fresh->should_load_dismissal_script() );
		self::assertSame( self::empty_summary( 'captured', 0 ), $fresh->overview_summary() );

		// Bounded summary and current admin login requirement.
		for ( $index = 0; $index < 7; ++$index ) {
			$this->credential( 'bounded_' . $index, 'Credential ' . $index, '+2 days' );
		}
		$bounded = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $bounded->should_load_dismissal_script() );
		self::assertSame( array( 7, 7 ), array( $bounded->overview_summary()['total'], count( $bounded->overview_summary()['items'] ) ) );
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		self::assertSame( 'unavailable', $bounded->overview_summary()['status'] );
		$GLOBALS['ran_booster_repository_admin_allowed'] = true;
		$logged_out                                      = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $logged_out->should_load_dismissal_script() );
		$GLOBALS['ran_booster_repository_admin_user_id'] = 0;
		self::assertSame( 'unavailable', $logged_out->overview_summary()['status'] );
		$GLOBALS['ran_booster_repository_admin_user_id'] = 17;

		$this->make_sidecar_unreadable( 'authentication_failure' );
		$broken = new CredentialExpiryNotice( $this->reminders() );
		self::assertFalse( $broken->should_load_dismissal_script() );
		self::assertSame( self::empty_summary( 'unavailable', null ), $broken->overview_summary() );
		self::assertSame( $broken->overview_summary(), $broken->overview_summary() );
	}

	public function test_dismissal_is_per_user_persists_across_stages_and_rejects_invalid_or_stale_requests(): void {
		$this->credential( 'dismiss_me', 'Dismiss me', '+8 days' );
		$reminders  = $this->reminders();
		$controller = new CredentialExpiryNoticeController( $reminders );
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_DISMISS );

		self::assertTrue( $controller->handle()['success'] );
		$fingerprint = $reminders->fingerprint();
		self::assertSame( NoticePreference::MODE_DISMISS, $GLOBALS['ran_booster_repository_admin_user_meta'][17][ CredentialExpiryNotice::USER_META_KEY ]['events']["gh\0dismiss_me"]['mode'] );
		$dismissed = new CredentialExpiryNotice( $reminders );
		self::assertSame( array( false, 1 ), array( $dismissed->should_render(), $dismissed->overview_summary()['total'] ) );

		// Expiry change or same-ID replacement changes fingerprint and resurfaces reminder.
		$this->provider_expiry( 'dismiss_me', $this->now->modify( '+9 days' ) );
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		self::assertNotSame( $fingerprint, $reminders->fingerprint() );

		$this->provider_expiry( 'dismiss_me', $this->now->modify( '+8 days' ) );
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_DISMISS );
		$controller->handle();
		$GLOBALS['ran_booster_repository_admin_user_id'] = 18;
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$GLOBALS['ran_booster_repository_admin_user_id'] = 17;
		$this->now                                       = $this->now->modify( '+1 day' );
		self::assertFalse( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		self::assertSame( $fingerprint, $reminders->fingerprint() );

		// Same-ID replacement with identical expiry still rotates the event fingerprint.
		$before_replace = $reminders->fingerprint();
		$this->observations->reset_for_replacement( 'gh', 'dismiss_me' );
		$this->provider_expiry( 'dismiss_me', $this->now->modify( '+7 days' ) );
		self::assertNotSame( $before_replace, $reminders->fingerprint() );

		// Auth, nonce, mode, persistence, and stale-state rejection gates.
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_DISMISS );
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		self::assertSame( 403, $controller->handle()['status'] );
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = false;
		self::assertThat( $controller->handle()['status'], self::identicalTo( 403 ) );
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;
		$_POST['mode']                                       = 'invalid';
		self::assertSame( 400, $controller->handle()['status'] );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = true;
		self::assertSame( 500, $controller->handle()['status'] );
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = false;

		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_DISMISS );
		$this->credential( 'second', 'Second', '+8 days' );
		self::assertSame( 409, $controller->handle()['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
	}

	public function test_snooze_deadlines_scope_filtering_and_five_day_floor(): void {
		$this->credential( 'snoozed', 'Snoozed', '+10 days' );
		$reminders                                 = $this->reminders();
		$GLOBALS['ran_booster_expiry_test_screen'] = 'dashboard';
		self::assertFalse( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$GLOBALS['ran_booster_expiry_test_screen'] = 'toplevel_page_ran-booster';
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_SNOOZE );
		self::assertTrue( ( new CredentialExpiryNoticeController( $reminders ) )->handle()['success'] );
		$this->now = $this->now->modify( '+431999 seconds' );
		self::assertFalse( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$this->now = $this->now->modify( '+1 second' );
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$GLOBALS['ran_booster_expiry_test_screen'] = 'dashboard';
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );

		// Snooze requires every visible credential to be more than 5 days away.
		$this->provider_expiry( 'snoozed', $this->now->modify( '+432001 seconds' ) );
		$this->credential( 'boundary', 'Boundary', '+432000 seconds' );
		self::assertFalse( $reminders->can_snooze( $reminders->affected() ) );
		$this->provider_expiry( 'boundary', $this->now->modify( '+432001 seconds' ) );
		self::assertTrue( $reminders->can_snooze( $reminders->affected() ) );
	}

	public function test_non_wpdb_cas_lease_serializes_concurrent_saves_and_blocks_stalled_writers(): void {
		$preferences = $this->notice_preferences();
		$lock_option = self::notice_lock_option();

		// 1. Concurrent saves preserve both acknowledgements and never use MySQL GET_LOCK/RELEASE_LOCK.
		$inner_success                    = false;
		$this->lock_database->before_lock = function () use ( $preferences, &$inner_success ): void {
			$inner_success = $this->save_notice_event( $preferences, 'a', known: array( 'a' => 'one' ) );
		};
		self::assertTrue( $this->save_notice_event( $preferences, 'b' ) );
		self::assertTrue( $inner_success );
		self::assertSame( array( 'a', 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows );
		foreach ( $this->lock_database->queries as $sql ) {
			self::assert_omits_all( $sql, array( 'GET_LOCK', 'RELEASE_LOCK' ) );
		}

		// 2. Contended unexpired lease fails closed; expired and malformed empty leases reclaim cleanly.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->lock_database->rows[ $lock_option ]         = ( $this->now->getTimestamp() + 10 ) . '|' . str_repeat( 'a', 32 );
		self::assertFalse( $this->save_notice_event( $preferences, 'a' ) );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );

		$this->lock_database->rows[ $lock_option ] = ( $this->now->getTimestamp() - 1 ) . '|' . str_repeat( 'a', 32 );
		self::assertTrue( $this->save_notice_event( $preferences, 'a' ) );
		self::assertSame( array(), $this->lock_database->rows );

		$this->lock_database->rows[ $lock_option ] = '';
		self::assertTrue( $this->save_notice_event( $preferences, 'b' ) );
		self::assertSame( array( 'a', 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows );

		// 3. Expired lease writer cannot overwrite a replacement dismissal.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$replacement_success                               = false;
		$this->lock_database->before_update                = function () use ( $preferences, &$replacement_success ): void {
			$this->now           = $this->now->modify( '+16 seconds' );
			$replacement_success = $this->save_notice_event( $preferences, 'b' );
		};
		self::assertFalse( $this->save_notice_event( $preferences, 'a' ) );
		self::assertTrue( $replacement_success );
		self::assertSame( array( 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows );

		// 4. Stalled writer preserves an active replacement lease and fails closed on own expiry with explicit $now.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$active_replacement_lease                          = ( $this->now->getTimestamp() + 31 ) . '|' . str_repeat( 'b', 32 );
		$this->lock_database->before_update                = function () use ( $lock_option, $active_replacement_lease ): void {
			$this->lock_database->rows[ $lock_option ] = $active_replacement_lease;
			update_user_meta(
				17,
				CredentialExpiryNotice::USER_META_KEY,
				array(
					'events' => array(
						'b' => array(
							'event' => 'two',
							'mode'  => NoticePreference::MODE_DISMISS,
						),
					),
				)
			);
		};
		self::assertFalse( $this->save_notice_event( $preferences, 'a' ) );
		self::assertSame( array( 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array( $lock_option => $active_replacement_lease ), $this->lock_database->rows );

		$this->lock_database->rows                         = array();
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$explicit_now                                      = $this->now->getTimestamp();
		$this->lock_database->after_lock                   = function (): void {
			$this->now = $this->now->modify( '+16 seconds' );
		};
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $explicit_now ) );
		self::assertSame( array(), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wpdb_single_statement_usermeta_cas_prevents_clobber_duplicates_and_case_collisions(): void {
		$leases        = new ReminderLeaseDatabase();
		$database      = new InMemoryWpdb();
		$after_select  = null;
		$before_write  = null;
		$usermeta_rows = array();
		$reset         = static function ( array $rows = array() ) use ( &$usermeta_rows, $database, $leases ): void {
			$usermeta_rows     = $rows;
			$database->queries = array();
			$leases->rows      = array();
		};
		$decode        = static function ( string $query ) use ( $database ): ?array {
			$decoded = json_decode( $query, true );
			if ( ! is_array( $decoded ) || ! is_string( $decoded[0] ?? null ) || ! is_array( $decoded[1] ?? null ) ) {
				return null;
			}
			$database->queries[] = $decoded[0];
			return array( $decoded[0], array_values( $decoded[1] ) );
		};

		$database->handle_prepare     = static fn ( string $query, array $args ): string => (string) wp_json_encode( array( $query, $args ) );
		$database->handle_get_results = static function ( string $query ) use ( $decode, &$usermeta_rows, &$after_select ): array {
			$decoded = $decode( $query );
			if ( null === $decoded || ! str_contains( $decoded[0], 'SELECT umeta_id, meta_value FROM %i' ) ) {
				return array();
			}
			[ $user_id, $key ] = array( (int) ( $decoded[1][1] ?? 0 ), (string) ( $decoded[1][2] ?? '' ) );
			$out               = array();
			foreach ( $usermeta_rows as $row ) {
				if ( $row['user_id'] === $user_id && $row['meta_key'] === $key ) {
					$out[] = (object) array(
						'umeta_id'   => $row['umeta_id'],
						'meta_value' => $row['meta_value'],
					);
					break;
				}
			}
			ReminderLeaseDatabase::fire( $after_select );
			return $out;
		};
		$database->handle_query       = static function ( string $query ) use ( $decode, $leases, &$usermeta_rows, &$before_write ): int|false {
			$decoded = $decode( $query );
			if ( null === $decoded ) {
				return false;
			}
			[ $sql, $args ] = $decoded;
			$option_result  = $leases->execute_option_lease_query( $sql, $args );
			if ( null !== $option_result ) {
				return $option_result;
			}
			if ( str_starts_with( $sql, 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT' ) ) {
				ReminderLeaseDatabase::fire( $before_write );
				if ( ( $leases->rows[ (string) ( $args[8] ?? '' ) ] ?? null ) !== (string) ( $args[9] ?? '' ) ) {
					return 0;
				}
				[ $user_id, $key ] = array( (int) ( $args[1] ?? 0 ), (string) ( $args[2] ?? '' ) );
				foreach ( $usermeta_rows as $row ) {
					if ( $row['user_id'] === $user_id && $row['meta_key'] === $key ) {
						return 0;
					}
				}
				$usermeta_rows[] = array(
					'umeta_id'   => count( $usermeta_rows ) + 1,
					'user_id'    => $user_id,
					'meta_key'   => $key,
					'meta_value' => (string) ( $args[3] ?? '' ),
				);
				return 1;
			}
			if ( str_starts_with( $sql, 'UPDATE %i SET meta_value = %s WHERE umeta_id = %d' ) ) {
				ReminderLeaseDatabase::fire( $before_write );
				if ( ( $leases->rows[ (string) ( $args[7] ?? '' ) ] ?? null ) !== (string) ( $args[8] ?? '' ) ) {
					return 0;
				}
				$expected = array( (int) ( $args[2] ?? 0 ), (int) ( $args[3] ?? 0 ), (string) ( $args[4] ?? '' ), (string) ( $args[5] ?? '' ) );
				foreach ( $usermeta_rows as $index => $row ) {
					if ( array( $row['umeta_id'], $row['user_id'], $row['meta_key'], $row['meta_value'] ) === $expected ) {
						$usermeta_rows[ $index ]['meta_value'] = (string) ( $args[1] ?? '' );
						return 1;
					}
				}
			}
			return 0;
		};
		self::set_wpdb( $database );

		$preferences          = $this->notice_preferences();
		$assert_lease_guarded = static function ( array $queries, string $expected_prefix ): void {
			$lease_exists = 'AND EXISTS (SELECT 1 FROM %i WHERE CAST(option_name AS BINARY) = CAST(%s AS BINARY) AND CAST(option_value AS BINARY) = CAST(%s AS BINARY))';
			$matched      = false;
			foreach ( $queries as $sql ) {
				self::assert_omits_all( $sql, array( 'START TRANSACTION', 'information_schema', 'UNIX_TIMESTAMP' ) );
				self::assertDoesNotMatchRegularExpression( '/\bBINARY\s+meta_/i', $sql );
				if ( str_starts_with( $sql, $expected_prefix ) ) {
					self::assertStringContainsString( $lease_exists, $sql );
					$matched = true;
				}
			}
			self::assertTrue( $matched );
		};

		// 1. Missing-row guarded INSERT succeeds alongside case-variant row, bypasses update_user_meta(), and evicts cache.
		$reset(
			array(
				array(
					'umeta_id'   => 1,
					'user_id'    => 17,
					'meta_key'   => strtoupper( CredentialExpiryNotice::USER_META_KEY ),
					'meta_value' => 'case-variant-untouched',
				),
			)
		);
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		self::assertTrue( $this->save_notice_event( $preferences, 'a' ) );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
		self::assertContains( array( 17, 'user_meta' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertCount( 2, $usermeta_rows );
		self::assertSame( array( 'case-variant-untouched', array() ), array( $usermeta_rows[0]['meta_value'], $leases->rows ) );
		$assert_lease_guarded( $database->queries, 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT' );

		// 2. Identical re-suppression short-circuits without redundant UPDATE.
		$clear_queries = static function () use ( $database ): void {
			$database->queries = array();
		};
		$clear_queries();
		self::assertTrue( $this->save_notice_event( $preferences, 'a' ) );
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'UPDATE %i SET meta_value', $sql );
		}

		// 3. Existing-row CAS UPDATE merges 'b' while preserving 'a' and case-variant row.
		$clear_queries();
		self::assertTrue( $this->save_notice_event( $preferences, 'b' ) );
		$assert_lease_guarded( $database->queries, 'UPDATE %i SET meta_value = %s WHERE umeta_id = %d' );
		self::assertSame( array( array( 'a', 'b' ), 'case-variant-untouched' ), array( array_keys( self::decode_usermeta_events( $usermeta_rows[1]['meta_value'] ) ), $usermeta_rows[0]['meta_value'] ) );

		// 4 & 5. Stalled INSERT and stalled UPDATE affect 0 rows when a replacement writer commits mid-flight.
		$started_at         = $this->now->getTimestamp();
		$replacement_result = null;
		$run_replacement    = function () use ( $leases, $preferences, $started_at, &$replacement_result ): void {
			$leases->rows       = array();
			$replacement_result = $this->save_notice_event( $preferences, 'b', now: $started_at + 16 );
		};
		$reset();
		$before_write = $run_replacement;
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		self::assertTrue( $replacement_result );
		self::assertCount( 1, $usermeta_rows );
		self::assertSame( array( 'b' ), array_keys( self::decode_usermeta_events( $usermeta_rows[0]['meta_value'] ) ) );

		$reset();
		self::assertTrue( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		$replacement_result = null;
		$before_write       = $run_replacement;
		self::assertFalse( $this->save_notice_event( $preferences, 'a', NoticePreference::MODE_SNOOZE, now: $started_at ) );
		self::assertTrue( $replacement_result );
		$updated_events = self::decode_usermeta_events( $usermeta_rows[0]['meta_value'] );
		self::assertSame( array( array( 'a', 'b' ), NoticePreference::MODE_DISMISS ), array( array_keys( $updated_events ), $updated_events['a']['mode'] ) );

		// 6. READ COMMITTED lease-reclaim race fails closed on both INSERT and UPDATE without clobbering replacement lease.
		$lock_option             = self::notice_lock_option();
		$replacement_lease_token = ( $started_at + 31 ) . '|' . str_repeat( 'c', 32 );
		$reclaim_lease           = static function () use ( $leases, $lock_option, $replacement_lease_token ): void {
			$leases->rows[ $lock_option ] = $replacement_lease_token;
		};
		$reset();
		$before_write = $reclaim_lease;
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		self::assertSame( array( array(), array( $lock_option => $replacement_lease_token ) ), array( $usermeta_rows, $leases->rows ) );

		$reset();
		self::assertTrue( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		$before_write = $reclaim_lease;
		self::assertFalse( $this->save_notice_event( $preferences, 'b', now: $started_at ) );
		self::assertSame( array( array( 'a' ), array( $lock_option => $replacement_lease_token ) ), array( array_keys( self::decode_usermeta_events( $usermeta_rows[0]['meta_value'] ) ), $leases->rows ) );

		// 7. Explicit-$now stall past 15s fails closed and evicts cache.
		$reset();
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$explicit_now                                 = $this->now->getTimestamp();
		$after_select                                 = function (): void {
			$this->now = $this->now->modify( '+16 seconds' );
		};
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $explicit_now ) );
		self::assertSame( array( array(), array() ), array( $usermeta_rows, $leases->rows ) );
		self::assertContains( array( 17, 'user_meta' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
	}

	public function test_notice_escapes_content_deep_links_deduplicates_and_respects_overview_and_file_mods(): void {
		$this->credential( 'replace_me', '<script>Replace me</script>', '+8 days' );
		$html = $this->render_notice( new CredentialExpiryNotice( $this->reminders() ), 2 );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-credential-expiry-notice' ) );
		self::assert_contains_all(
			$html,
			array(
				'is-dismissible',
				'Credential expiry reminder',
				'>Replace &lt;script&gt;Replace me&lt;/script&gt;</a>',
				'tab=gh&amp;view=credentials&amp;replace_credential=replace_me',
				'data-ran-booster-notice-preference-mode="snooze">Remind me in 5 days</button>',
			)
		);
		self::assert_omits_all( $html, array( '<script>', 'data-ran-booster-notice-preference-mode="dismiss"', 'Dismiss this reminder', 'class="button' ) );

		// Overview dashboard suppresses duplicate banner while still capturing summary; onboarding guide keeps banner.
		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'dashboard';
		foreach ( array( '', 'overview' ) as $overview_tab ) {
			if ( '' === $overview_tab ) {
				unset( $_GET['tab'] );
			} else {
				$_GET['tab'] = $overview_tab;
			}
			$overview_notice = new CredentialExpiryNotice( $this->reminders() );
			self::assertSame( array( false, 'captured', 1 ), array( $overview_notice->should_render(), $overview_notice->overview_summary()['status'], $overview_notice->overview_summary()['total'] ) );
		}
		$_GET['tab'] = 'overview';
		foreach ( array( 'onboarding', 'automatic' ) as $mode ) {
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = $mode;
			self::assertTrue( ( new CredentialExpiryNotice( $this->reminders() ) )->should_render(), $mode );
		}
		unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
		$_GET['tab'] = 'gh';

		// Multiple expiring credentials keep snooze action without separator; DISALLOW_FILE_MODS keeps links read-only.
		$this->credential( 'second_token', 'Second token', '+12 days' );
		$multi_html = $this->render_notice();
		self::assertStringContainsString( 'data-ran-booster-notice-preference-mode="snooze">Remind me in 5 days</button>', $multi_html );
		self::assertStringNotContainsString( 'ran-booster-notice-action-sep', $multi_html );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$locked_notice = new CredentialExpiryNotice( $this->reminders() );
		$locked_html   = $this->render_notice( $locked_notice );
		self::assert_contains_all( $locked_html, array( 'tab=gh&amp;view=credentials">Review GitHub credentials</a>' ) );
		self::assert_omits_all( $locked_html, array( 'replace_credential=', 'managed by deployment configuration' ) );
		self::assertStringEndsWith( 'tab=gh&view=credentials', $locked_notice->overview_summary()['items'][0]['url'] );
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );

		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		self::assertSame( '', $this->render_notice() );
	}

	public function test_notice_pairs_each_credential_with_its_own_action_and_immutable_instructions(): void {
		$other     = new class() extends StubRepositoryProvider implements ProviderCredentialPolicySupplier {
			public function __construct() {
				parent::__construct( new ProviderMetadata( ProviderCode::parse( 'other' ), 'Other <provider>', 'https://example.com/', 'Owner' ) );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new ExternalFixtureCredentialPolicy( ProviderCode::parse( 'other' ) );
			}
		};
		$providers = new ProviderRegistry( array( new ExpiryReminderProvider(), $other ) );
		$secrets   = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static fn ( string $provider ): array => 'gh' === $provider
				? array(
					array(
						'id'     => 'constant_one',
						'label'  => 'Constant A',
						'source' => 'constant',
					),
					array(
						'id'        => 'immutable',
						'label'     => 'Immutable B',
						'immutable' => true,
					),
					array(
						'id'    => 'editable',
						'label' => 'Editable C',
					),
				)
				: array(
					array(
						'id'    => 'bad&"id',
						'label' => '<script>Other D</script>',
					),
				)
		);
		$this->provider_expiry( 'constant_one', $this->now->modify( '-2 days' ) );
		$this->provider_expiry( 'immutable', $this->now->modify( '-1 day' ) );
		$this->observations->set_manual_expiry( provider: 'gh', profile_id: 'editable', expires_on: '2026-07-25' );
		$observations = $this->createStub( CredentialExpiryObservationStore::class );
		$observations->method( 'get' )->willReturnCallback(
			fn ( string $provider, string $id ): array => 'other' === $provider ? array( 'provider_expires_at' => '2026-07-26T12:00:00Z' ) : $this->observations->get( $provider, $id )
		);

		$html = $this->render_notice( new CredentialExpiryNotice( $this->reminders( $providers, $secrets, $observations ) ) );
		preg_match_all( '/<li>(.*?)<\/li>/s', $html, $matches );
		self::assertCount( 4, $matches[1] );
		foreach ( array(
			array( 0, 'Constant A (GitHub):' ),
			array( 1, 'Immutable B (GitHub): Expired July 22, 2026.' ),
		) as [ $index, $prefix ] ) {
			self::assert_contains_all( $matches[1][ $index ], array( $prefix, 'managed by deployment configuration' ) );
			self::assertStringNotContainsString( 'replace_credential=', $matches[1][ $index ] );
		}
		self::assert_contains_all( $matches[1][2], array( 'Editable C (GitHub): Expires in 3 days.', 'replace_credential=editable', 'Replace Editable C' ) );
		self::assert_contains_all( $matches[1][3], array( '&lt;script&gt;Other D&lt;/script&gt; (Other &lt;provider&gt;)', 'tab=other&amp;view=credentials&amp;replace_credential=bad%26%22id', 'Replace &lt;script&gt;Other D&lt;/script&gt;' ) );
		self::assert_omits_all( $html, array( '<script>', 'Review GitHub credentials', 'Review Other &lt;provider&gt; credentials' ) );
	}

	#[TestWith( array( 'key_only' ) )]
	#[TestWith( array( 'ciphertext_only' ) )]
	#[TestWith( array( 'malformed_envelope' ) )]
	#[TestWith( array( 'truncated_envelope' ) )]
	#[TestWith( array( 'authentication_failure' ) )]
	public function test_unreadable_sidecar_renders_one_pathless_persistent_notice_without_changing_storage( string $state ): void {
		$this->credential( 'storage_failure', 'Storage failure' );
		$key_store = SecretsFileTestFactory::key_store( $this->path );
		self::assertIsString( $key_store->load() );

		$this->make_sidecar_unreadable( $state );
		$bytes_before = $this->read_sidecar_bytes();
		$key_before   = $key_store->load();
		$notice       = new CredentialExpiryNotice( $this->reminders() );
		$html         = $this->render_notice( $notice, 2 );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-secrets-storage-notice' ) );
		self::assert_contains_all( $html, array( 'Booster cannot read saved credentials.', 'Credential-backed operations remain paused', 'page=ran-booster-settings#ran-booster-storage', 'Review Secure credential storage in Settings', 'notice-error inline' ) );
		self::assert_omits_all( $html, array( 'button button-primary', 'is-dismissible', $this->directory, 'could not be authenticated', 'test-token-storage_failure' ) );
		self::assertFalse( $notice->should_load_dismissal_script() );
		self::assertSame( array( $bytes_before, $key_before ), array( $this->read_sidecar_bytes(), $key_store->load() ) );

		if ( 'authentication_failure' === $state ) {
			$result = ( new CredentialExpiryNoticeController( $this->reminders() ) )->handle();
			self::assertSame( 409, $result['status'] );
			self::assertStringContainsString( 'Restore the matching sidecar and site key', $result['data']['message'] );
			self::assert_omits_all( $result['data']['message'], array( $this->directory, 'authenticated' ) );
			self::assertSame( array( $bytes_before, $key_before ), array( $this->read_sidecar_bytes(), $key_store->load() ) );
		}
	}

	public function test_expiry_badges_use_site_date_format_without_shifting_manual_calendar_dates(): void {
		$previous_timezone                           = $GLOBALS['ran_booster_test_timezone'] ?? null;
		$previous_options                            = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		$GLOBALS['ran_booster_test_timezone']        = new DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_storage_test_options'] = array( 'date_format' => 'j M Y' );
		try {
			$this->credential( 'provider_expired', 'Provider expired', new DateTimeImmutable( '2026-07-22T01:30:00Z', new DateTimeZone( 'UTC' ) ) );
			$this->credential( 'manual_expired', 'Manual expired' );
			$this->credential( 'manual_future', 'Manual future' );
			$this->observations->set_manual_expiry( provider: 'gh', profile_id: 'manual_expired', expires_on: '2026-07-22' );
			$this->observations->set_manual_expiry( provider: 'gh', profile_id: 'manual_future', expires_on: '2026-10-05' );

			$reminders = $this->reminders();
			self::assertSame( 'Expired 21 Jul 2026', $reminders->status( 'gh', $this->profile( 'provider_expired' ) )['badge_label'] );
			self::assertSame( 'Expired 22 Jul 2026', $reminders->status( 'gh', $this->profile( 'manual_expired' ) )['badge_label'] );
			self::assertSame( 'Expires 5 Oct 2026', $reminders->status( 'gh', $this->profile( 'manual_future' ) )['badge_label'] );
		} finally {
			if ( null === $previous_timezone ) {
				unset( $GLOBALS['ran_booster_test_timezone'] );
			} else {
				$GLOBALS['ran_booster_test_timezone'] = $previous_timezone;
			}
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}
	}

	private static function set_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install/restore isolated wp_options/usermeta CAS database doubles.
		$GLOBALS['wpdb'] = $database;
	}

	private function reminders( ?ProviderRegistry $providers = null, ?SecretsFile $secrets = null, ?CredentialExpiryObservationStore $observations = null ): CredentialExpiryReminder {
		return new CredentialExpiryReminder( $providers ?? $this->providers, $secrets ?? $this->secrets, $observations ?? $this->observations, fn (): DateTimeImmutable => $this->now );
	}

	private function notice_preferences(): NoticePreference {
		return new NoticePreference( fn (): DateTimeImmutable => $this->now );
	}

	private static function notice_lock_option(): string {
		return AtomicStorage::NOTICE_LOCK_PREFIX . substr( hash( 'sha256', "wp_usermeta\0" . '17' . "\0" . CredentialExpiryNotice::USER_META_KEY ), 0, 32 );
	}

	/** @return array{status: string, total: ?int, items: list<never>} */
	private static function empty_summary( string $status, ?int $total ): array {
		return array(
			'status' => $status,
			'total'  => $total,
			'items'  => array(),
		);
	}

	/** @param array<string, string>|null $known */
	private function save_notice_event( NoticePreference $preferences, string $id, string $mode = NoticePreference::MODE_DISMISS, ?int $now = null, ?array $known = null ): bool {
		return $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( $id => self::KNOWN_EVENTS[ $id ] ), $mode, $known ?? self::KNOWN_EVENTS, $now );
	}

	/** @return list<string> */
	private function suppressed_notice_events( NoticePreference $preferences ): array {
		return $preferences->suppressed_events( 17, CredentialExpiryNotice::USER_META_KEY, self::KNOWN_EVENTS );
	}

	/** @return array<string, array<string, mixed>> */
	private static function decode_usermeta_events( string $raw ): array {
		$meta = GeneralPreferenceStore::safe_unserialize( $raw );
		self::assertIsArray( $meta );
		self::assertIsArray( $meta['events'] ?? null );

		return $meta['events'];
	}

	private function render_notice( ?CredentialExpiryNotice $notice = null, int $times = 1 ): string {
		$notice ??= new CredentialExpiryNotice( $this->reminders() );
		ob_start();
		try {
			for ( $index = 0; $index < $times; ++$index ) {
				$notice->render();
			}
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function prepare_booster_notice_post( CredentialExpiryReminder $reminders, string $mode ): void {
		$visible        = $reminders->visible( $reminders->affected(), 17, 'booster', new NoticePreference() );
		$_POST['scope'] = 'booster';
		$_POST['mode']  = $mode;
		$_POST['state'] = \wp_create_nonce( $reminders->state_action( $visible, 'booster' ) );
	}

	private function credential( string $id, string $label, DateTimeImmutable|string|null $expiry = null ): void {
		$this->secrets->save_credential(
			'gh',
			$id,
			array(
				'label'         => $label,
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'test-token-' . $id
		);
		if ( null !== $expiry ) {
			$this->provider_expiry( $id, $expiry instanceof DateTimeImmutable ? $expiry : $this->now->modify( $expiry ) );
		}
	}

	private function provider_expiry( string $id, DateTimeImmutable $expiry ): void {
		$this->observations->record_provider_expiry( provider: 'gh', profile_id: $id, report: CredentialExpiryReport::known( $expiry->format( 'Y-m-d\TH:i:s\Z' ) ), checked_at: $this->now->format( 'Y-m-d\TH:i:s\Z' ), material_tag: $this->secrets->credential_material_tag( 'gh', $id ) ?? self::UNSAVED_TAG );
	}

	private function read_sidecar_bytes(): ?string {
		if ( ! is_file( $this->path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem call exercises the encrypted sidecar fixture.
		$contents = file_get_contents( $this->path );
		self::assertIsString( $contents );

		return $contents;
	}

	private function write_sidecar_bytes( string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native filesystem call exercises the encrypted sidecar fixture.
		self::assertNotFalse( file_put_contents( $this->path, $contents ) );
	}

	private function make_sidecar_unreadable( string $state ): void {
		if ( 'key_only' === $state ) {
			self::remove_tree( $this->path );
			return;
		}
		if ( 'ciphertext_only' === $state ) {
			InMemorySiteKeyStore::reset( $this->path );
			return;
		}
		if ( 'malformed_envelope' === $state || 'truncated_envelope' === $state ) {
			$this->write_sidecar_bytes( 'malformed_envelope' === $state ? "{}\n" : '{"format":' );
			return;
		}

		$decoded = json_decode( (string) $this->read_sidecar_bytes(), true, 4, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		$ciphertext            = (string) ( $decoded['ciphertext'] ?? '' );
		$ciphertext[0]         = 'A' === $ciphertext[0] ? 'B' : 'A';
		$decoded['ciphertext'] = $ciphertext;
		$this->write_sidecar_bytes( (string) wp_json_encode( $decoded ) . "\n" );
	}

	/** @return array<string, mixed> */
	private function profile( string $id ): array {
		$profile = $this->secrets->credential_profiles( 'gh' )[ $id ] ?? null;
		self::assertIsArray( $profile );

		return $profile;
	}
}

/**
 * Bounded wp_options CAS lease test double shared by non-wpdb and isolated wpdb tests.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Bounded wp_options CAS lease test double beside CredentialExpiryReminderTest.
final class ReminderLeaseDatabase {
	public string $options          = 'wp_options';
	public string $usermeta         = 'wp_usermeta';
	public string $last_error       = '';
	public ?\Closure $before_lock   = null;
	public ?\Closure $after_lock    = null;
	public ?\Closure $before_update = null;
	/** @var array<string, string> */
	public array $rows = array();
	/** @var list<string> */
	public array $queries = array();

	/** @return array{string, list<mixed>} */
	public function prepare( string $query, mixed ...$args ): array {
		return array( $query, array_values( $args ) );
	}

	/**
	 * @param array{string, list<mixed>} $prepared
	 * @return array{option_value: string}|null
	 */
	public function get_row( array $prepared, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ $sql, $args ]  = $prepared;
		$this->queries[] = $sql;
		$option          = is_string( $args[1] ?? null ) ? $args[1] : '';
		return array_key_exists( $option, $this->rows ) ? array( 'option_value' => $this->rows[ $option ] ) : null;
	}

	/** @param array{string, list<mixed>} $prepared */
	public function query( array $prepared ): int {
		[ $sql, $args ]  = $prepared;
		$this->queries[] = $sql;
		return $this->execute_option_lease_query( $sql, $args ) ?? 0;
	}

	/** @param list<mixed> $args */
	public function execute_option_lease_query( string $sql, array $args ): ?int {
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			self::fire( $this->before_lock );
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( isset( $this->rows[ $option ] ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[2] ?? '' );
			self::fire( $this->after_lock );
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE %i SET option_value' ) ) {
			self::fire( $this->before_update );
			$option = is_string( $args[2] ?? null ) ? $args[2] : '';
			if ( ( $this->rows[ $option ] ?? null ) !== (string) ( $args[3] ?? '' ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[1] ?? '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE FROM %i WHERE option_name' ) ) {
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( ( $this->rows[ $option ] ?? null ) !== (string) ( $args[2] ?? '' ) ) {
				return 0;
			}
			unset( $this->rows[ $option ] );
			return 1;
		}

		return null;
	}

	/** @param-out null $hook */
	public static function fire( ?\Closure &$hook ): void {
		if ( null === $hook ) {
			return;
		}
		$callback = $hook;
		$hook     = null;
		$callback();
	}
}
