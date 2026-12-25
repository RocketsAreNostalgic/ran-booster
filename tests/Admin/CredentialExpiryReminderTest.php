<?php
/**
 * Unit and process-isolated tests for credential expiry reminders, notices, and notice-preference CAS leases.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\AtomicStorage;
use RAN\Tests\Admin\Support\ExpiryReminderProvider;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;

/**
 * Verifies credential expiry boundary classification, notice rendering, escaping, redaction, and CAS-leased preferences.
 */
final class CredentialExpiryReminderTest extends TestCase {

	private const UNSAVED_TAG  = 'fedcba9876543210fedcba9876543210';
	private const KNOWN_EVENTS = array(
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

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->lock_database = new ReminderLeaseDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb']                                = $this->lock_database;
		$GLOBALS['ran_booster_admin_test_translations'] = array();
		$GLOBALS['ran_booster_expiry_test_screen']      = 'toplevel_page_ran-booster';
		$_GET['tab']                                    = 'gh';
		$GLOBALS['ran_booster_repository_admin_translations'] = array();

		$this->directory    = sys_get_temp_dir() . '/ran-booster-expiry-reminder-' . bin2hex( random_bytes( 8 ) );
		$this->path         = $this->directory . '/secrets.php';
		$this->now          = new DateTimeImmutable( '2026-07-23T12:00:00Z', new DateTimeZone( 'UTC' ) );
		$this->observations = new InMemoryCredentialExpiryObservationStore();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native filesystem calls exercise the encrypted sidecar fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$policies        = new ProviderSecretPolicyCatalog();
		$this->secrets   = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$this->providers = new ProviderRegistry( array( new ExpiryReminderProvider() ), $policies );
		// Some cases observe credentials that only a mocked secrets file lists; they share one fixture tag.
		$this->observations->read_material_tags_with( fn ( string $provider, string $id ): string => $this->secrets->credential_material_tag( $provider, $id ) ?? self::UNSAVED_TAG );

		$GLOBALS['ran_booster_repository_admin_allowed']               = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = true;
		$GLOBALS['ran_booster_repository_admin_user_id']               = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']             = array();
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = false;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		InMemorySiteKeyStore::reset( $this->path );
		foreach ( array( $this->path, $this->path . '.lock' ) as $path ) {
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native filesystem calls exercise the encrypted sidecar fixture.
				unlink( $path );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native filesystem calls exercise the encrypted sidecar fixture.
			rmdir( $this->directory );
		}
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

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the shared WordPress database double.
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		parent::tearDown();
	}

	#[DataProvider( 'credentialless_notice_states' )]
	public function test_provider_without_credentials_preserves_the_admin_notice( bool $has_expiring_credential ): void {
		if ( $has_expiring_credential ) {
			$this->credential( 'expiring', 'Existing credential', '+2 days' );
		}
		$before = new CredentialExpiryNotice( $this->reminders() );
		self::assertSame( $has_expiring_credential, $before->should_load_dismissal_script() );
		$summary = $before->overview_summary();
		$this->providers->register(
			new class() implements RepositoryProvider {
				use SuppliesProviderDiagnostics;

				public function get_metadata(): ProviderMetadata {
					return new ProviderMetadata( ProviderCode::parse( 'public-only' ), 'Public-only provider', 'https://example.test/', 'Owner', new ProviderAdminMetadata( array(), array() ) );
				}
			}
		);

		$after = new CredentialExpiryNotice( $this->reminders() );
		self::assertSame( $has_expiring_credential, $after->should_load_dismissal_script() );
		self::assertSame( $summary, $after->overview_summary() );
		$html = $this->render_notice( $after );
		if ( $has_expiring_credential ) {
			self::assertStringContainsString( 'Existing credential (GitHub): Expires in 2 days.', $html );
			self::assertStringNotContainsString( 'Public-only provider', $html );
		} else {
			self::assertSame( '', $html );
		}
	}

	/** @return array<string, array{bool}> */
	public static function credentialless_notice_states(): array {
		return array(
			'empty notice'      => array( false ),
			'existing reminder' => array( true ),
		);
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
		self::assertSame(
			array( $expected_source, $expected_effective, $expected_observed_at, $expected_stage, $expected_days ),
			array( $status['source'], $status['effective_expires_at'], $status['observed_at'], $status['stage'], $status['days'] )
		);
		if ( null !== $expected_badge ) {
			self::assertSame( $expected_badge, $status['badge_label'] );
		}
	}

	public function test_reminder_and_notice_render_translated_administrator_copy(): void {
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
		$html = $this->render_notice();

		self::assertStringContainsString( 'Translated credential [GitHub]: Expires in 2 translated days!', $html );
		self::assertStringContainsString( 'Replace translated Translated credential', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_notice_and_summary_links_fall_back_to_overview_when_the_provider_tab_is_unavailable(): void {
		$this->credential( 'overview_expiry', 'Overview credential', '+2 days' );
		$render_for = function ( string $provider_code ): string {
			$tab_links = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry( array( new ExternalFixtureProvider( $provider_code ) ) ) ) );
			$notice    = new CredentialExpiryNotice( $this->reminders(), $tab_links );
			return $this->render_notice( $notice ) . (string) wp_json_encode( $notice->overview_summary() );
		};

		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=overview_expiry', $render_for( 'gh' ) );

		$html = $render_for( 'bb' );
		self::assertStringNotContainsString( 'tab=gh', $html );
		self::assertStringNotContainsString( 'tab=gh', str_replace( '\\/', '/', $html ) );
		self::assertStringContainsString( 'tab=overview', $html );
		self::assertStringNotContainsString( 'replace_credential', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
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
			'provider_summaries'  => array(
				array(
					'code'      => 'gh',
					'label'     => 'GitHub',
					'url'       => '/provider',
					'admitted'  => true,
					'selection' => 'available',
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
			'secrets_storage'     => array(
				'status'              => 'storage_healthy',
				'message'             => 'Storage ready.',
				'candidate_path'      => null,
				'can_provision'       => false,
				'config_alternatives' => null,
			),
		);
		$reads      = $this->observations->read_count;
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		} finally {
			$overview_html = (string) ob_get_clean();
		}
		self::assertSame( $reads, $this->observations->read_count );
		self::assertSame( 1, substr_count( $overview_html, 'Overview credential' ) );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=overview_expiry', $overview_html );
		self::assertStringNotContainsString( 'test-token-overview_expiry', $overview_html );
		self::assertSame(
			array(
				'attention'     => true,
				'credential'    => true,
				'false_unknown' => false,
			),
			array(
				'attention'     => str_contains( $overview_html, 'Needs attention' ),
				'credential'    => str_contains( $overview_html, 'Overview credential' ),
				'false_unknown' => str_contains( $overview_html, 'Current credential expiry is unknown' ),
			),
			'The same captured actionable expiry must be visible in Overview.'
		);
	}

	public function test_overview_summary_never_starts_or_repeats_a_credential_or_observation_read(): void {
		$this->credential( 'cached', 'Cached credential', '+2 days' );
		$profile = $this->profile( 'cached' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'gh' )->willReturn( array( 'cached' => $profile ) );
		$notice = new CredentialExpiryNotice( $this->reminders( secrets: $secrets ) );
		$reads  = $this->observations->read_count;
		self::assertSame( self::empty_summary( 'unknown', null ), $notice->overview_summary() );
		self::assertSame( $reads, $this->observations->read_count );
		self::assertTrue( $notice->should_load_dismissal_script() );
		$reads   = $this->observations->read_count;
		$summary = $notice->overview_summary();
		self::assertSame( $summary, $notice->overview_summary() );
		self::assertSame( $reads, $this->observations->read_count );
		self::assertSame( 'captured', $summary['status'] );
		self::assertSame( 1, $summary['total'] );
		self::assertSame( array( 'provider', 'provider_label', 'label', 'badge_label', 'stage', 'effective_expires_at', 'source', 'observed_at', 'url' ), array_keys( $summary['items'][0] ) );
		self::assertSame( '2026-07-23T12:00:00Z', $summary['items'][0]['observed_at'] );
		self::assertStringContainsString( 'page=ran-booster&tab=gh&view=credentials&replace_credential=cached', $summary['items'][0]['url'] );
	}

	public function test_cached_summary_is_bounded_and_requires_current_admin_login(): void {
		for ( $index = 0; $index < 7; ++$index ) {
			$this->credential( 'bounded_' . $index, 'Credential ' . $index, '+2 days' );
		}
		$notice = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $notice->should_load_dismissal_script() );
		$summary = $notice->overview_summary();
		self::assertSame( 7, $summary['total'] );
		self::assertCount( 7, $summary['items'] );
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		self::assertSame( 'unavailable', $notice->overview_summary()['status'] );
		$GLOBALS['ran_booster_repository_admin_allowed'] = true;
		$logged_out                                      = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $logged_out->should_load_dismissal_script() );
		$GLOBALS['ran_booster_repository_admin_user_id'] = 0;
		self::assertSame( 'unavailable', $logged_out->overview_summary()['status'] );
	}

	public function test_empty_fresh_capture_replacement_and_storage_failure_are_distinct(): void {
		$this->credential( 'changed', 'Before replacement', '+2 days' );
		$notice = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $notice->should_load_dismissal_script() );
		self::assertSame( 1, $notice->overview_summary()['total'] );
		$this->credential( 'changed', 'After replacement' );
		$this->observations->reset_for_replacement( 'gh', 'changed' );
		$fresh = new CredentialExpiryNotice( $this->reminders() );
		self::assertFalse( $fresh->should_load_dismissal_script() );
		self::assertSame( self::empty_summary( 'captured', 0 ), $fresh->overview_summary() );
		$this->make_sidecar_unreadable( 'authentication_failure' );
		$broken = new CredentialExpiryNotice( $this->reminders() );
		self::assertFalse( $broken->should_load_dismissal_script() );
		self::assertSame( self::empty_summary( 'unavailable', null ), $broken->overview_summary() );
		self::assertSame( $broken->overview_summary(), $broken->overview_summary() );
	}

	public function test_dismissal_is_per_user_and_persists_across_severity_stages(): void {
		$this->credential( 'dismiss_me', 'Dismiss me', '+8 days' );
		$reminders  = $this->reminders();
		$controller = new CredentialExpiryNoticeController( $reminders );
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_DISMISS );

		self::assertTrue( $controller->handle()['success'] );
		$fingerprint = $reminders->fingerprint();
		self::assertSame(
			NoticePreference::MODE_DISMISS,
			$GLOBALS['ran_booster_repository_admin_user_meta'][17][ CredentialExpiryNotice::USER_META_KEY ]['events']["gh\0dismiss_me"]['mode']
		);
		$dismissed = new CredentialExpiryNotice( $reminders );
		self::assertFalse( $dismissed->should_render() );
		self::assertSame( 1, $dismissed->overview_summary()['total'] );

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
	}

	public function test_dismissal_rejects_unauthorized_invalid_nonce_and_persistence_failure(): void {
		$this->credential( 'dismiss_failures', 'Dismiss failures', '+2 days' );
		$reminders  = $this->reminders();
		$controller = new CredentialExpiryNoticeController( $reminders );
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
	}

	public function test_same_id_and_expiry_replacement_changes_the_expiry_event_fingerprint(): void {
		$this->credential( 'replaceable', 'Replaceable', '+2 days' );
		$before = $this->reminders()->fingerprint();

		$this->observations->reset_for_replacement( 'gh', 'replaceable' );
		$this->provider_expiry( 'replaceable', $this->now->modify( '+2 days' ) );

		self::assertNotSame( $before, $this->reminders()->fingerprint() );
	}

	public function test_stale_render_cannot_dismiss_a_new_event(): void {
		$this->credential( 'first', 'First', '+8 days' );
		$reminders = $this->reminders();
		$this->prepare_booster_notice_post( $reminders, NoticePreference::MODE_DISMISS );
		$this->credential( 'second', 'Second', '+8 days' );
		self::assertSame( 409, ( new CredentialExpiryNoticeController( $reminders ) )->handle()['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
	}

	public function test_snoozed_notice_reappears_at_deadline_and_scope_filters_warnings(): void {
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
	}

	public function test_concurrent_event_saves_preserve_both_acknowledgements_via_wp_options_cas_lease(): void {
		$preferences                      = $this->notice_preferences();
		$inner_success                    = false;
		$this->lock_database->before_lock = function () use ( $preferences, &$inner_success ): void {
			$inner_success = $this->save_notice_event( $preferences, 'a' );
		};
		$outer_success                    = $this->save_notice_event( $preferences, 'b' );
		self::assertTrue( $inner_success );
		self::assertTrue( $outer_success );
		self::assertSame( array( 'a', 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows, 'Released CAS leases must leave zero rows.' );
		foreach ( $this->lock_database->queries as $sql ) {
			self::assertStringNotContainsString( 'GET_LOCK', $sql );
			self::assertStringNotContainsString( 'RELEASE_LOCK', $sql );
		}
	}

	public function test_event_save_fails_closed_on_contended_unexpired_lease_and_reclaims_expired_or_empty_lease(): void {
		$preferences = $this->notice_preferences();
		$lock_option = self::notice_lock_option();

		// Contended unexpired lease fails closed without mutating user meta.
		$this->lock_database->rows[ $lock_option ] = ( $this->now->getTimestamp() + 10 ) . '|' . str_repeat( 'a', 32 );
		self::assertFalse( $this->save_notice_event( $preferences, 'a' ) );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );

		// Expired lease is atomically reclaimed and released cleanly.
		$this->lock_database->rows[ $lock_option ] = ( $this->now->getTimestamp() - 1 ) . '|' . str_repeat( 'a', 32 );
		self::assertTrue( $this->save_notice_event( $preferences, 'a' ) );
		self::assertSame( array(), $this->lock_database->rows );

		// Empty-string malformed lease row is also reclaimed cleanly.
		$this->lock_database->rows[ $lock_option ] = '';
		self::assertTrue( $this->save_notice_event( $preferences, 'b' ) );
		self::assertSame( array( 'a', 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows );
	}

	public function test_expired_lease_writer_cannot_overwrite_replacement_dismissal(): void {
		$preferences         = $this->notice_preferences();
		$replacement_success = false;
		// Stall writer A right after reading empty user meta and immediately before writing.
		$this->lock_database->before_update = function () use ( $preferences, &$replacement_success ): void {
			$this->now           = $this->now->modify( '+16 seconds' );
			$replacement_success = $this->save_notice_event( $preferences, 'b' );
		};

		$stalled_success = $this->save_notice_event( $preferences, 'a' );

		self::assertTrue( $replacement_success );
		self::assertFalse( $stalled_success );
		self::assertSame( array( 'b' ), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows, 'Neither writer may leave an orphaned lease row.' );
	}

	public function test_expired_lease_writer_preserves_active_replacement_lease_and_fails_closed_on_own_expiry(): void {
		$preferences = $this->notice_preferences();
		$lock_option = self::notice_lock_option();

		// Part 1: Replacement writer still holds the reclaimed lease when the stalled writer resumes.
		$active_replacement_lease           = ( $this->now->getTimestamp() + 31 ) . '|' . str_repeat( 'b', 32 );
		$this->lock_database->before_update = function () use ( $lock_option, $active_replacement_lease ): void {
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
		self::assertSame( array( $lock_option => $active_replacement_lease ), $this->lock_database->rows, 'Stalled writer cleanup must not delete the active replacement lease.' );

		// Part 2: Stalled writer whose own lease expired without a replacement fails closed and cleans up its expired lease (even when explicit $now was supplied by the caller).
		$this->lock_database->rows                         = array();
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$explicit_now                                      = $this->now->getTimestamp();
		$this->lock_database->after_lock                   = function (): void {
			$this->now = $this->now->modify( '+16 seconds' );
		};

		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $explicit_now ) );
		self::assertSame( array(), $this->suppressed_notice_events( $preferences ) );
		self::assertSame( array(), $this->lock_database->rows, 'Expired self-owned lease must still be released cleanly.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wpdb_single_statement_usermeta_cas_prevents_clobber_duplicates_and_case_collisions(): void {
		require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

		$database = new class( new ReminderLeaseDatabase() ) extends \wpdb {
			public string $options         = 'wp_options';
			public string $usermeta        = 'wp_usermeta';
			public string $last_error      = '';
			public ?\Closure $after_select = null;
			public ?\Closure $before_write = null;
			/** @var list<array{umeta_id: int, user_id: int, meta_key: string, meta_value: string}> */
			public array $usermeta_rows = array();
			/** @var list<string> */
			public array $queries = array();

			public function __construct( public ReminderLeaseDatabase $leases ) {
				parent::__construct();
			}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				return (string) wp_json_encode( array( (string) $query, array_values( $args ) ) );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $output );
				$decoded = $this->decode_and_log( (string) $query );
				if ( null === $decoded || ! str_contains( $decoded[0], 'SELECT umeta_id, meta_value FROM %i' ) ) {
					return array();
				}
				[$user_id, $key] = array( (int) ( $decoded[1][1] ?? 0 ), (string) ( $decoded[1][2] ?? '' ) );
				$out             = array();
				foreach ( $this->usermeta_rows as $row ) {
					// Byte-exact comparison matching CAST(meta_key AS BINARY).
					if ( $row['user_id'] === $user_id && $row['meta_key'] === $key ) {
						$out[] = (object) array(
							'umeta_id'   => $row['umeta_id'],
							'meta_value' => $row['meta_value'],
						);
						break;
					}
				}
				ReminderLeaseDatabase::fire( $this->after_select );
				return $out;
			}

			/**
			 * @param string $query
			 * @return int|false
			 */
			public function query( $query ) {
				$decoded = $this->decode_and_log( $query );
				if ( null === $decoded ) {
					return false;
				}
				[$sql, $args]  = $decoded;
				$option_result = $this->leases->execute_option_lease_query( $sql, $args );
				if ( null !== $option_result ) {
					return $option_result;
				}
				if ( str_starts_with( $sql, 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT' ) ) {
					ReminderLeaseDatabase::fire( $this->before_write );
					if ( ( $this->leases->rows[ (string) ( $args[8] ?? '' ) ] ?? null ) !== (string) ( $args[9] ?? '' ) ) {
						return 0;
					}
					[$user_id, $key] = array( (int) ( $args[1] ?? 0 ), (string) ( $args[2] ?? '' ) );
					foreach ( $this->usermeta_rows as $row ) {
						if ( $row['user_id'] === $user_id && $row['meta_key'] === $key ) {
							return 0;
						}
					}
					$this->usermeta_rows[] = array(
						'umeta_id'   => count( $this->usermeta_rows ) + 1,
						'user_id'    => $user_id,
						'meta_key'   => $key,
						'meta_value' => (string) ( $args[3] ?? '' ),
					);
					return 1;
				}
				if ( str_starts_with( $sql, 'UPDATE %i SET meta_value = %s WHERE umeta_id = %d' ) ) {
					ReminderLeaseDatabase::fire( $this->before_write );
					if ( ( $this->leases->rows[ (string) ( $args[7] ?? '' ) ] ?? null ) !== (string) ( $args[8] ?? '' ) ) {
						return 0;
					}
					$expected = array( (int) ( $args[2] ?? 0 ), (int) ( $args[3] ?? 0 ), (string) ( $args[4] ?? '' ), (string) ( $args[5] ?? '' ) );
					foreach ( $this->usermeta_rows as $index => $row ) {
						if ( array( $row['umeta_id'], $row['user_id'], $row['meta_key'], $row['meta_value'] ) === $expected ) {
							$this->usermeta_rows[ $index ]['meta_value'] = (string) ( $args[1] ?? '' );
							return 1;
						}
					}
				}
				return 0;
			}

			/** @param list<array{umeta_id: int, user_id: int, meta_key: string, meta_value: string}> $rows */
			public function reset_state( array $rows = array() ): void {
				$this->usermeta_rows = $rows;
				$this->queries       = array();
				$this->leases->rows  = array();
			}

			public function clear_queries(): void {
				$this->queries = array();
			}

			/** @return array{string, list<mixed>}|null */
			private function decode_and_log( string $query ): ?array {
				$decoded = json_decode( $query, true );
				if ( ! is_array( $decoded ) || ! is_string( $decoded[0] ?? null ) || ! is_array( $decoded[1] ?? null ) ) {
					return null;
				}
				$this->queries[] = $decoded[0];
				return array( $decoded[0], array_values( $decoded[1] ) );
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise the wpdb single-statement usermeta CAS path in an isolated process.
		$GLOBALS['wpdb'] = $database;
		$preferences     = $this->notice_preferences();

		// 1. Missing-row guarded INSERT succeeds even when a case-variant meta_key row exists, bypasses update_user_meta(), and evicts user_meta cache in finally.
		$database->reset_state(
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
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'], 'Direct wpdb CAS must not call update_user_meta().' );
		self::assertContains( array( 17, 'user_meta' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertCount( 2, $database->usermeta_rows );
		self::assertSame( 'case-variant-untouched', $database->usermeta_rows[0]['meta_value'], 'CAST(meta_key AS BINARY) must not collide with case-variant meta keys.' );
		self::assertSame( array(), $database->leases->rows );
		$lease_exists_predicate = 'AND EXISTS (SELECT 1 FROM %i WHERE CAST(option_name AS BINARY) = CAST(%s AS BINARY) AND CAST(option_value AS BINARY) = CAST(%s AS BINARY))';
		$saw_insert_with_lease  = false;
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'START TRANSACTION', $sql );
			self::assertStringNotContainsString( 'information_schema', $sql );
			self::assertStringNotContainsString( 'UNIX_TIMESTAMP', $sql );
			self::assertDoesNotMatchRegularExpression( '/\bBINARY\s+meta_/i', $sql, 'Must use CAST(... AS BINARY) rather than deprecated bare BINARY.' );
			if ( str_starts_with( $sql, 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT' ) ) {
				self::assertStringContainsString( $lease_exists_predicate, $sql );
				$saw_insert_with_lease = true;
			}
		}
		self::assertTrue( $saw_insert_with_lease );

		// 2. Identical re-suppression short-circuits cleanly without issuing a redundant UPDATE (no 0-row matched-vs-changed false failure).
		$database->clear_queries();
		self::assertTrue( $this->save_notice_event( $preferences, 'a' ) );
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'UPDATE %i SET meta_value', $sql );
		}

		// 3. Existing-row CAS UPDATE includes the lease-token EXISTS predicate, merges 'b' while preserving 'a', and leaves the case-variant row untouched.
		$database->clear_queries();
		self::assertTrue( $this->save_notice_event( $preferences, 'b' ) );
		$saw_update_with_lease = false;
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'UNIX_TIMESTAMP', $sql );
			if ( str_starts_with( $sql, 'UPDATE %i SET meta_value = %s WHERE umeta_id = %d' ) ) {
				self::assertStringContainsString( $lease_exists_predicate, $sql );
				$saw_update_with_lease = true;
			}
		}
		self::assertTrue( $saw_update_with_lease );
		self::assertSame( array( 'a', 'b' ), array_keys( self::decode_usermeta_events( $database->usermeta_rows[1]['meta_value'] ) ) );
		self::assertSame( 'case-variant-untouched', $database->usermeta_rows[0]['meta_value'] );

		// 4. Stalled writer seeing "no row" inserts 0 rows (no duplicate, no clobber) when a replacement writer already inserted.
		$started_at         = $this->now->getTimestamp();
		$replacement_result = null;
		$run_replacement    = function () use ( $database, $preferences, $started_at, &$replacement_result ): void {
			$database->leases->rows = array();
			$replacement_result     = $this->save_notice_event( $preferences, 'b', now: $started_at + 16 );
		};
		$database->reset_state();
		$database->before_write = $run_replacement;
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		self::assertTrue( $replacement_result );
		self::assertCount( 1, $database->usermeta_rows, 'Guarded INSERT must not create a duplicate row.' );
		self::assertSame( array( 'b' ), array_keys( self::decode_usermeta_events( $database->usermeta_rows[0]['meta_value'] ) ) );

		// 5. Stalled writer updating an existing row affects 0 rows (fails closed, zero clobber) when a replacement writer modified meta_value mid-flight.
		$database->reset_state();
		self::assertTrue( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		$replacement_result     = null;
		$database->before_write = $run_replacement;
		self::assertFalse( $this->save_notice_event( $preferences, 'a', NoticePreference::MODE_SNOOZE, now: $started_at ) );
		self::assertTrue( $replacement_result );
		$updated_events = self::decode_usermeta_events( $database->usermeta_rows[0]['meta_value'] );
		self::assertSame( array( 'a', 'b' ), array_keys( $updated_events ) );
		self::assertSame( NoticePreference::MODE_DISMISS, $updated_events['a']['mode'] );

		// 6. Overlapping READ COMMITTED missing-row and existing-row races: once a replacement writer replaces the lease token in wp_options (even before writing wp_usermeta), the stalled writer's INSERT and UPDATE both affect 0 rows and preserve the replacement lease.
		$lock_option             = self::notice_lock_option();
		$replacement_lease_token = ( $started_at + 31 ) . '|' . str_repeat( 'c', 32 );
		$reclaim_lease           = static function () use ( $database, $lock_option, $replacement_lease_token ): void {
			// Replacement writer has reclaimed the unique wp_options lease row before modifying wp_usermeta.
			$database->leases->rows[ $lock_option ] = $replacement_lease_token;
		};

		$database->reset_state();
		$database->before_write = $reclaim_lease;
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		self::assertSame( array(), $database->usermeta_rows, 'Stalled INSERT must affect 0 rows when wp_options lease token no longer matches.' );
		self::assertSame( array( $lock_option => $replacement_lease_token ), $database->leases->rows );

		$database->reset_state();
		self::assertTrue( $this->save_notice_event( $preferences, 'a', now: $started_at ) );
		$database->before_write = $reclaim_lease;
		self::assertFalse( $this->save_notice_event( $preferences, 'b', now: $started_at ) );
		self::assertSame( array( 'a' ), array_keys( self::decode_usermeta_events( $database->usermeta_rows[0]['meta_value'] ) ) );
		self::assertSame( array( $lock_option => $replacement_lease_token ), $database->leases->rows );

		// 7. Explicit-$now caller stalling past 15s with NO replacement writer fails closed before writing and evicts user_meta cache in finally.
		$database->reset_state();
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$explicit_now                                 = $this->now->getTimestamp();
		$database->after_select                       = function (): void {
			$this->now = $this->now->modify( '+16 seconds' );
		};
		self::assertFalse( $this->save_notice_event( $preferences, 'a', now: $explicit_now ) );
		self::assertSame( array(), $database->usermeta_rows );
		self::assertContains( array( 17, 'user_meta' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertSame( array(), $database->leases->rows );
	}

	public function test_event_preferences_retain_other_current_dismissals(): void {
		$preferences = $this->notice_preferences();
		self::assertTrue( $this->save_notice_event( $preferences, 'a', known: array( 'a' => 'one' ) ) );
		self::assertTrue( $this->save_notice_event( $preferences, 'b' ) );
		self::assertSame( array( 'a', 'b' ), $this->suppressed_notice_events( $preferences ) );
	}

	public function test_snooze_requires_every_visible_credential_to_be_more_than_five_days_away(): void {
		$this->credential( 'allowed', 'Allowed', '+432001 seconds' );
		$this->credential( 'boundary', 'Boundary', '+432000 seconds' );

		self::assertFalse( $this->reminders()->can_snooze( $this->reminders()->affected() ) );
		$this->provider_expiry( 'boundary', $this->now->modify( '+432001 seconds' ) );
		self::assertTrue( $this->reminders()->can_snooze( $this->reminders()->affected() ) );
	}

	public function test_notice_escapes_content_deep_links_and_renders_only_once_for_administrators(): void {
		$this->credential( 'replace_me', '<script>Replace me</script>', '+8 days' );
		$html = $this->render_notice( new CredentialExpiryNotice( $this->reminders() ), 2 );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-credential-expiry-notice' ) );
		self::assertStringContainsString( 'is-dismissible', $html );
		self::assertStringContainsString( 'ran-wp-ui-notice', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Credential expiry reminder</div>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions hidden>', $html );
		self::assertStringNotContainsString( 'ran-wp-ui-notice__action-link', $html );
		self::assertStringContainsString( '>Replace &lt;script&gt;Replace me&lt;/script&gt;</a>', $html );
		self::assertStringContainsString( '<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text">Dismiss this notice.</span></button>', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( '&lt;script&gt;Replace me&lt;/script&gt;', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=replace_me', $html );
		self::assertStringContainsString( '<span class="ran-booster-notice-action-sep hide-if-no-js" aria-hidden="true">|</span>', $html );
		self::assertStringContainsString( '<button type="button" class="ran-booster-notice-snooze-link hide-if-no-js" data-ran-booster-notice-preference-mode="snooze">Remind me in 5 days</button>', $html );
		self::assertStringNotContainsString( 'ran-wp-ui-notice__action-button', $html );
		self::assertStringNotContainsString( 'data-ran-booster-notice-preference-mode="dismiss"', $html );
		self::assertStringNotContainsString( 'Dismiss this reminder', $html );
		self::assertSame( 2, substr_count( $html, 'hide-if-no-js' ) );
		self::assertStringNotContainsString( 'class="button', $html );

		// Overview dashboard suppresses the duplicate reminder banner while still capturing overview_summary() for Needs attention.
		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'dashboard';
		foreach ( array( '', 'overview' ) as $overview_tab ) {
			if ( '' === $overview_tab ) {
				unset( $_GET['tab'] );
			} else {
				$_GET['tab'] = $overview_tab;
			}
			$overview_notice = new CredentialExpiryNotice( $this->reminders() );
			self::assertFalse( $overview_notice->should_render(), 'Overview dashboard tab "' . $overview_tab . '" suppresses the duplicate banner.' );
			self::assertSame( 'captured', $overview_notice->overview_summary()['status'] );
			self::assertSame( 1, $overview_notice->overview_summary()['total'] );
		}

		// Overview onboarding guide has no Needs attention card, so keep the reminder banner visible there.
		$_GET['tab'] = 'overview';
		foreach ( array( 'onboarding', 'automatic' ) as $onboarding_mode ) {
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = $onboarding_mode;
			self::assertTrue( ( new CredentialExpiryNotice( $this->reminders() ) )->should_render(), 'Overview mode "' . $onboarding_mode . '" keeps the reminder banner visible.' );
		}
		unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
		$_GET['tab'] = 'gh';

		// Multiple expiring credentials keep the link-styled snooze action in the notice actions row.
		$this->credential( 'second_token', 'Second token', '+12 days' );
		$multi_html = $this->render_notice();
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>', $multi_html );
		self::assertStringContainsString( '<button type="button" class="ran-booster-notice-snooze-link hide-if-no-js" data-ran-booster-notice-preference-mode="snooze">Remind me in 5 days</button>', $multi_html );
		self::assertStringNotContainsString( 'ran-booster-notice-action-sep', $multi_html );

		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		self::assertSame( '', $this->render_notice() );
	}

	public function test_file_mods_disabled_keeps_expiry_links_read_only(): void {
		$this->credential( 'saved', 'Saved token', '+2 days' );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$notice = new CredentialExpiryNotice( $this->reminders() );
		$html   = $this->render_notice( $notice );

		self::assertStringContainsString( 'Saved token (GitHub)', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials">Review GitHub credentials</a>', $html );
		self::assertStringNotContainsString( 'replace_credential=', $html );
		self::assertStringNotContainsString( 'Replace Saved token', $html );
		self::assertStringNotContainsString( 'managed by deployment configuration', $html );
		self::assertStringEndsWith( 'tab=gh&view=credentials', $notice->overview_summary()['items'][0]['url'] );
	}

	public function test_notice_pairs_each_credential_with_its_own_action_across_providers(): void {
		$other     = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'other' ), 'Other <provider>', 'https://example.com/', 'Owner' );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new ExternalFixtureCredentialPolicy( ProviderCode::parse( 'other' ) );
			}
		};
		$providers = new ProviderRegistry( array( new ExpiryReminderProvider(), $other ) );
		$secrets   = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static fn ( string $provider ): array => 'gh' === $provider
				? array(
					array(
						'id'        => 'immutable',
						'label'     => 'Immutable A',
						'immutable' => true,
					),
					array(
						'id'    => 'editable',
						'label' => 'Editable B',
					),
				)
				: array(
					array(
						'id'    => 'bad&"id',
						'label' => '<script>Other C</script>',
					),
				)
		);
		$this->provider_expiry( 'immutable', $this->now->modify( '-1 day' ) );
		$this->observations->set_manual_expiry( provider: 'gh', profile_id: 'editable', expires_on: '2026-07-25' );
		$observations = $this->createMock( CredentialExpiryObservationStore::class );
		$observations->method( 'get' )->willReturnCallback(
			fn ( string $provider, string $id ): array => 'other' === $provider
				? array( 'provider_expires_at' => '2026-07-26T12:00:00Z' )
				: $this->observations->get( $provider, $id )
		);
		$html = $this->render_notice( new CredentialExpiryNotice( $this->reminders( $providers, $secrets, $observations ) ) );
		preg_match_all( '/<li>(.*?)<\/li>/s', $html, $matches );
		self::assertCount( 3, $matches[1] );
		self::assertStringContainsString( 'Immutable A (GitHub): Expired July 22, 2026.', $matches[1][0] );
		self::assertStringContainsString( 'managed by deployment configuration', $matches[1][0] );
		self::assertStringNotContainsString( 'replace_credential=', $matches[1][0] );
		self::assertStringContainsString( 'Editable B (GitHub): Expires in 3 days.', $matches[1][1] );
		self::assertStringContainsString( 'replace_credential=editable', $matches[1][1] );
		self::assertStringContainsString( 'Replace Editable B', $matches[1][1] );
		self::assertStringContainsString( '&lt;script&gt;Other C&lt;/script&gt; (Other &lt;provider&gt;)', $matches[1][2] );
		self::assertStringContainsString( 'tab=other&amp;view=credentials&amp;replace_credential=bad%26%22id', $matches[1][2] );
		self::assertStringContainsString( 'Replace &lt;script&gt;Other C&lt;/script&gt;', $matches[1][2] );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( 'Review GitHub credentials', $html );
		self::assertStringNotContainsString( 'Review Other &lt;provider&gt; credentials', $html );
	}

	public function test_notice_gives_each_immutable_credential_its_own_instruction(): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				array(
					'id'     => 'first',
					'label'  => 'First',
					'source' => 'constant',
				),
				array(
					'id'        => 'second',
					'label'     => 'Second',
					'immutable' => true,
				),
			)
		);
		$this->provider_expiry( 'first', $this->now );
		$this->provider_expiry( 'second', $this->now->modify( '+1 day' ) );
		$html = $this->render_notice( new CredentialExpiryNotice( $this->reminders( secrets: $secrets ) ) );
		preg_match_all( '/<li>(.*?)<\/li>/s', $html, $matches );
		self::assertCount( 2, $matches[1] );
		foreach ( array( 'First', 'Second' ) as $index => $label ) {
			self::assertStringContainsString( $label . ' (GitHub):', $matches[1][ $index ] );
			self::assertStringContainsString( 'managed by deployment configuration', $matches[1][ $index ] );
			self::assertStringNotContainsString( 'replace_credential=', $matches[1][ $index ] );
		}
	}

	/**
	 * @return list<array{string}>
	 */
	public static function unreadable_sidecar_provider(): array {
		return array(
			array( 'key_only' ),
			array( 'ciphertext_only' ),
			array( 'malformed_envelope' ),
			array( 'truncated_envelope' ),
			array( 'authentication_failure' ),
		);
	}

	#[DataProvider( 'unreadable_sidecar_provider' )]
	public function test_unreadable_sidecar_renders_one_pathless_persistent_notice_without_changing_storage( string $state ): void {
		$this->credential( 'storage_failure', 'Storage failure' );
		$key_store  = SecretsFileTestFactory::key_store( $this->path );
		$key_before = $key_store->load();
		self::assertIsString( $key_before );

		$this->make_sidecar_unreadable( $state );
		$bytes_before = $this->read_sidecar_bytes();
		$key_before   = $key_store->load();
		$notice       = new CredentialExpiryNotice( $this->reminders() );
		$html         = $this->render_notice( $notice, 2 );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-secrets-storage-notice' ) );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Booster cannot read saved credentials.</div>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>', $html );
		self::assertStringContainsString( 'Credential-backed operations remain paused', $html );
		self::assertStringContainsString( 'Booster cannot read saved credentials.', $html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $html );
		self::assertStringContainsString( 'Review Secure credential storage in Settings', $html );
		self::assertStringNotContainsString( 'button button-primary', $html );
		self::assertStringNotContainsString( 'is-dismissible', $html );
		self::assertStringContainsString( 'notice-error inline', $html );
		self::assertStringNotContainsString( $this->directory, $html );
		self::assertStringNotContainsString( 'could not be authenticated', $html );
		self::assertStringNotContainsString( 'test-token-storage_failure', $html );
		self::assertFalse( $notice->should_load_dismissal_script() );
		self::assertSame( $bytes_before, $this->read_sidecar_bytes() );
		self::assertSame( $key_before, $key_store->load() );
	}

	public function test_dismissal_endpoint_contains_unreadable_sidecar_without_changing_storage(): void {
		$this->credential( 'storage_failure', 'Storage failure' );
		$bytes_before = $this->read_sidecar_bytes();
		$key_store    = SecretsFileTestFactory::key_store( $this->path );
		$key_before   = $key_store->load();
		$this->make_sidecar_unreadable( 'authentication_failure' );
		$tampered = $this->read_sidecar_bytes();

		$result = ( new CredentialExpiryNoticeController( $this->reminders() ) )->handle();

		self::assertSame( 409, $result['status'] );
		self::assertStringContainsString( 'Restore the matching sidecar and site key', $result['data']['message'] );
		self::assertStringNotContainsString( $this->directory, $result['data']['message'] );
		self::assertStringNotContainsString( 'authenticated', $result['data']['message'] );
		self::assertSame( $tampered, $this->read_sidecar_bytes() );
		self::assertNotSame( $bytes_before, $tampered );
		self::assertSame( $key_before, $key_store->load() );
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
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Inspect serialized usermeta payload written by SQL CAS.
		$meta = unserialize( $raw, array( 'allowed_classes' => false ) );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		$contents = file_get_contents( $this->path );
		self::assertIsString( $contents );

		return $contents;
	}

	private function write_sidecar_bytes( string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		self::assertNotFalse( file_put_contents( $this->path, $contents ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native filesystem calls exercise the encrypted sidecar fixture.
		self::assertTrue( chmod( $this->path, 0600 ) );
	}

	private function make_sidecar_unreadable( string $state ): void {
		if ( 'key_only' === $state ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native filesystem calls exercise the encrypted sidecar fixture.
			self::assertTrue( unlink( $this->path ) );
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
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The fixture deliberately mutates the encoded authentication envelope without revealing plaintext.
		$bytes = base64_decode( (string) $decoded['ciphertext'], true );
		self::assertIsString( $bytes );
		$bytes[0] = chr( ord( $bytes[0] ) ^ 1 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The fixture deliberately mutates the encoded authentication envelope without revealing plaintext.
		$decoded['ciphertext'] = base64_encode( $bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The fixture deliberately mutates the encoded authentication envelope without revealing plaintext.
		$this->write_sidecar_bytes( json_encode( $decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n" );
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
		[$sql, $args]    = $prepared;
		$this->queries[] = $sql;
		$option          = is_string( $args[1] ?? null ) ? $args[1] : '';

		return array_key_exists( $option, $this->rows ) ? array( 'option_value' => $this->rows[ $option ] ) : null;
	}

	/** @param array{string, list<mixed>} $prepared */
	public function query( array $prepared ): int {
		[$sql, $args]    = $prepared;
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
