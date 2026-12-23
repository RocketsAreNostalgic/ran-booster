<?php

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
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryNoticeController;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\CredentialExpiryReminder;
use RAN\Admin\NoticePreference;
use RAN\RepositoryProvider\CredentialExpiryReport;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Tests\Admin\Support\ExpiryReminderProvider;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;

// Direct local filesystem operations exercise the sidecar-backed reminder fixture.

// Base64 mutation creates an authentication failure without exposing plaintext.


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class CredentialExpiryReminderTest extends TestCase {

	private const UNSAVED_TAG = 'fedcba9876543210fedcba9876543210';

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
			$GLOBALS['ran_booster_storage_test_options'][ \RAN\Admin\OnboardingPresenter::PRESENTATION_OPTION ]
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the shared WordPress database double.
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		parent::tearDown();
	}

	#[DataProvider( 'credentialless_notice_states' )]
	public function test_provider_without_credentials_preserves_the_admin_notice( bool $has_expiring_credential ): void {
		if ( $has_expiring_credential ) {
			$this->credential( 'expiring', 'Existing credential' );
			$this->provider_expiry( 'expiring', $this->now->modify( '+2 days' ) );
		}
		$before = new CredentialExpiryNotice( $this->reminders() );
		self::assertSame( $has_expiring_credential, $before->should_load_dismissal_script() );
		$summary = $before->overview_summary();
		$this->providers->register(
			new class() implements RepositoryProvider {
				use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

				public function get_metadata(): ProviderMetadata {
					return new ProviderMetadata(
						ProviderCode::parse( 'public-only' ),
						'Public-only provider',
						'https://example.test/',
						'Owner',
						new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata( array(), array() )
					);
				}
			}
		);

		$after = new CredentialExpiryNotice( $this->reminders() );
		self::assertSame( $has_expiring_credential, $after->should_load_dismissal_script() );
		self::assertSame( $summary, $after->overview_summary() );
		ob_start();
		try {
			$after->render();
		} finally {
			$html = (string) ob_get_clean();
		}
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
		$this->credential( 'future', 'Future' );
		$this->credential( 'warning', 'Warning' );
		$this->credential( 'urgent', 'Urgent' );
		$this->credential( 'expired', 'Expired' );
		$this->provider_expiry( 'future', $this->now->modify( '+30 days +1 second' ) );
		$this->provider_expiry( 'warning', $this->now->modify( '+30 days' ) );
		$this->provider_expiry( 'urgent', $this->now->modify( '+7 days' ) );
		$this->provider_expiry( 'expired', $this->now );

		$reminders = $this->reminders();

		self::assertSame( 'future', $reminders->status( 'gh', $this->profile( 'future' ) )['stage'] );
		self::assertSame( 'warning', $reminders->status( 'gh', $this->profile( 'warning' ) )['stage'] );
		self::assertSame( 'urgent', $reminders->status( 'gh', $this->profile( 'urgent' ) )['stage'] );
		self::assertSame( 'expired', $reminders->status( 'gh', $this->profile( 'expired' ) )['stage'] );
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
	public function test_earliest_expiry_and_end_of_day_utc_cutoff(
		?string $clock_iso,
		?int $provider_days,
		?string $manual_date,
		?string $destroy_on,
		?string $expected_source,
		?string $expected_effective,
		?string $expected_observed_at,
		string $expected_stage,
		?int $expected_days,
		?string $expected_badge
	): void {
		$this->credential( 'case', 'Case' );
		if ( null !== $provider_days ) {
			$this->provider_expiry( 'case', $this->now->modify( '+' . $provider_days . ' days' ) );
		}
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
		$this->credential( 'translated', 'Translated credential' );
		$this->provider_expiry( 'translated', $this->now->modify( '+2 days' ) );
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']       = array(
			'Expires in %d day' . "\0" . 'Expires in %d days' => array(
				'single' => 'Expires in %d translated day',
				'plural' => 'Expires in %d translated days',
			),
			'%1$s (%2$s): %3$s.' => '%1$s [%2$s]: %3$s!',
			'Replace %s'         => 'Replace translated %s',
		);
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'] = $GLOBALS['ran_booster_admin_test_translations']['ran-booster'];

		ob_start();
		( new CredentialExpiryNotice( $this->reminders() ) )->render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Translated credential [GitHub]: Expires in 2 translated days!', $html );
		self::assertStringContainsString( 'Replace translated Translated credential', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_notice_and_summary_links_fall_back_to_overview_when_the_provider_tab_is_unavailable(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$this->credential( 'overview_expiry', 'Overview credential' );
		$this->provider_expiry( 'overview_expiry', $this->now->modify( '+2 days' ) );
		$render = static function ( CredentialExpiryNotice $notice ): string {
			ob_start();
			$notice->render();
			return (string) ob_get_clean() . (string) wp_json_encode( $notice->overview_summary() );
		};

		$available = ( new \RAN\Admin\ProviderTabLinks( static fn (): \RAN\Admin\AdminTabRegistry => new \RAN\Admin\AdminTabRegistry( new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'gh' ) ) ) ) ) );
		$html      = $render( new CredentialExpiryNotice( $this->reminders(), $available ) );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=overview_expiry', $html );

		$without_gh = new \RAN\Admin\ProviderTabLinks( static fn (): \RAN\Admin\AdminTabRegistry => new \RAN\Admin\AdminTabRegistry( new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'bb' ) ) ) ) );
		$html       = $render( new CredentialExpiryNotice( $this->reminders(), $without_gh ) );
		self::assertStringNotContainsString( 'tab=gh', $html );
		self::assertStringNotContainsString( 'tab=gh', str_replace( '\\/', '/', $html ) );
		self::assertStringContainsString( 'tab=overview', $html );
		self::assertStringNotContainsString( 'replace_credential', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_overview_reuses_the_expiry_notice_captured_for_this_request(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$this->credential( 'overview_expiry', 'Overview credential' );
		$this->provider_expiry( 'overview_expiry', $this->now->modify( '+2 days' ) );
		$notice = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $notice->should_load_dismissal_script() );
		ob_start();
		$notice->render();
		$notice_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Overview credential (GitHub): Expires in 2 days.', $notice_html );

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
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		$overview_html = (string) ob_get_clean();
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
		$this->credential( 'cached', 'Cached credential' );
		$this->provider_expiry( 'cached', $this->now->modify( '+2 days' ) );
		$profile = $this->profile( 'cached' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'gh' )->willReturn( array( 'cached' => $profile ) );
		$notice = new CredentialExpiryNotice( new CredentialExpiryReminder( $this->providers, $secrets, $this->observations, fn (): DateTimeImmutable => $this->now ) );
		$reads  = $this->observations->read_count;
		self::assertSame(
			array(
				'status' => 'unknown',
				'total'  => null,
				'items'  => array(),
			),
			$notice->overview_summary()
		);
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
			$this->credential( 'bounded_' . $index, 'Credential ' . $index );
			$this->provider_expiry( 'bounded_' . $index, $this->now->modify( '+2 days' ) );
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
		$this->credential( 'changed', 'Before replacement' );
		$this->provider_expiry( 'changed', $this->now->modify( '+2 days' ) );
		$notice = new CredentialExpiryNotice( $this->reminders() );
		self::assertTrue( $notice->should_load_dismissal_script() );
		self::assertSame( 1, $notice->overview_summary()['total'] );
		$this->credential( 'changed', 'After replacement' );
		$this->observations->reset_for_replacement( 'gh', 'changed' );
		$fresh = new CredentialExpiryNotice( $this->reminders() );
		self::assertFalse( $fresh->should_load_dismissal_script() );
		self::assertSame(
			array(
				'status' => 'captured',
				'total'  => 0,
				'items'  => array(),
			),
			$fresh->overview_summary()
		);
		$this->make_sidecar_unreadable( 'authentication_failure' );
		$broken = new CredentialExpiryNotice( $this->reminders() );
		self::assertFalse( $broken->should_load_dismissal_script() );
		self::assertSame(
			array(
				'status' => 'unavailable',
				'total'  => null,
				'items'  => array(),
			),
			$broken->overview_summary()
		);
		self::assertSame( $broken->overview_summary(), $broken->overview_summary() );
	}

	public function test_dismissal_is_per_user_and_persists_across_severity_stages(): void {
		$this->credential( 'dismiss_me', 'Dismiss me' );
		$this->provider_expiry( 'dismiss_me', $this->now->modify( '+8 days' ) );
		$reminders     = $this->reminders();
		$controller    = new CredentialExpiryNoticeController( $reminders );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		$this->set_notice_state( $this->reminders(), 'booster' );

		$result = $controller->handle();

		self::assertTrue( $result['success'] );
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
		$this->set_notice_state( $reminders, 'booster' );
		$controller->handle();
		$GLOBALS['ran_booster_repository_admin_user_id'] = 18;
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );

		$GLOBALS['ran_booster_repository_admin_user_id'] = 17;
		$this->advance_clock_one_day();
		self::assertFalse( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		self::assertSame( $fingerprint, $reminders->fingerprint() );
	}

	public function test_dismissal_rejects_unauthorized_invalid_nonce_and_persistence_failure(): void {
		$this->credential( 'dismiss_failures', 'Dismiss failures' );
		$this->provider_expiry( 'dismiss_failures', $this->now->modify( '+2 days' ) );
		$controller    = new CredentialExpiryNoticeController( $this->reminders() );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		$this->set_notice_state( $this->reminders(), 'booster' );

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
		$this->credential( 'replaceable', 'Replaceable' );
		$this->provider_expiry( 'replaceable', $this->now->modify( '+2 days' ) );
		$reminders = $this->reminders();
		$before    = $reminders->fingerprint();

		$this->observations->reset_for_replacement( 'gh', 'replaceable' );
		$this->provider_expiry( 'replaceable', $this->now->modify( '+2 days' ) );

		self::assertNotSame( $before, $this->reminders()->fingerprint() );
	}

	private function set_notice_state( CredentialExpiryReminder $reminders, string $scope ): void {
		$visible        = $reminders->visible( $reminders->affected(), 17, $scope, new NoticePreference() );
		$_POST['scope'] = $scope;
		$_POST['state'] = \wp_create_nonce( $reminders->state_action( $visible, $scope ) );
	}

	public function test_stale_render_cannot_dismiss_a_new_event(): void {
		$this->credential( 'first', 'First' );
		$this->provider_expiry( 'first', $this->now->modify( '+8 days' ) );
		$reminders = $this->reminders();
		$this->set_notice_state( $reminders, 'booster' );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		$this->credential( 'second', 'Second' );
		$this->provider_expiry( 'second', $this->now->modify( '+8 days' ) );
		self::assertSame( 409, ( new CredentialExpiryNoticeController( $reminders ) )->handle()['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
	}

	public function test_snoozed_notice_reappears_at_deadline_and_scope_filters_warnings(): void {
		$this->credential( 'snoozed', 'Snoozed' );
		$this->provider_expiry( 'snoozed', $this->now->modify( '+10 days' ) );
		$reminders                                 = $this->reminders();
		$GLOBALS['ran_booster_expiry_test_screen'] = 'dashboard';
		self::assertFalse( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$GLOBALS['ran_booster_expiry_test_screen'] = 'toplevel_page_ran-booster';
		$this->set_notice_state( $reminders, 'booster' );
		$_POST['mode'] = NoticePreference::MODE_SNOOZE;
		self::assertTrue( ( new CredentialExpiryNoticeController( $reminders ) )->handle()['success'] );
		$this->now = $this->now->modify( '+431999 seconds' );
		self::assertFalse( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$this->now = $this->now->modify( '+1 second' );
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
		$GLOBALS['ran_booster_expiry_test_screen'] = 'dashboard';
		self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_render() );
	}

	public function test_concurrent_event_saves_preserve_both_acknowledgements_via_wp_options_cas_lease(): void {
		$preferences                      = new NoticePreference( fn (): DateTimeImmutable => $this->now );
		$known                            = array(
			'a' => 'one',
			'b' => 'two',
		);
		$inner_success                    = false;
		$this->lock_database->before_lock = static function () use ( $preferences, $known, &$inner_success ): void {
			$inner_success = $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known );
		};
		$outer_success                    = $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known );
		self::assertTrue( $inner_success );
		self::assertTrue( $outer_success );
		self::assertSame( array( 'a', 'b' ), $preferences->suppressed_events( 17, CredentialExpiryNotice::USER_META_KEY, $known ) );
		self::assertSame( array(), $this->lock_database->rows, 'Released CAS leases must leave zero rows.' );
		foreach ( $this->lock_database->queries as $sql ) {
			self::assertStringNotContainsString( 'GET_LOCK', $sql );
			self::assertStringNotContainsString( 'RELEASE_LOCK', $sql );
		}
	}

	public function test_event_save_fails_closed_on_contended_unexpired_lease_and_reclaims_expired_or_empty_lease(): void {
		$preferences = new NoticePreference( fn (): DateTimeImmutable => $this->now );
		$known       = array(
			'a' => 'one',
			'b' => 'two',
		);
		$lock_option = \RAN\Storage\AtomicStorage::NOTICE_LOCK_PREFIX . substr( hash( 'sha256', "wp_usermeta\0" . '17' . "\0" . CredentialExpiryNotice::USER_META_KEY ), 0, 32 );

		// Contended unexpired lease fails closed without mutating user meta.
		$this->lock_database->rows[ $lock_option ] = ( $this->now->getTimestamp() + 10 ) . '|' . str_repeat( 'a', 32 );
		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known ) );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );

		// Expired lease is atomically reclaimed and released cleanly.
		$this->lock_database->rows[ $lock_option ] = ( $this->now->getTimestamp() - 1 ) . '|' . str_repeat( 'a', 32 );
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known ) );
		self::assertSame( array(), $this->lock_database->rows );

		// Empty-string malformed lease row is also reclaimed cleanly.
		$this->lock_database->rows[ $lock_option ] = '';
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known ) );
		self::assertSame( array( 'a', 'b' ), $preferences->suppressed_events( 17, CredentialExpiryNotice::USER_META_KEY, $known ) );
		self::assertSame( array(), $this->lock_database->rows );
	}

	public function test_expired_lease_writer_cannot_overwrite_replacement_dismissal(): void {
		$preferences = new NoticePreference( fn (): DateTimeImmutable => $this->now );
		$known       = array(
			'a' => 'one',
			'b' => 'two',
		);

		$replacement_success = false;
		// Stall writer A right after reading empty user meta and immediately before writing.
		$this->lock_database->before_update = function () use ( $preferences, $known, &$replacement_success ): void {
			$this->now           = $this->now->modify( '+16 seconds' );
			$replacement_success = $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known );
		};

		$stalled_success = $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known );

		self::assertTrue( $replacement_success );
		self::assertFalse( $stalled_success );
		self::assertSame( array( 'b' ), $preferences->suppressed_events( 17, CredentialExpiryNotice::USER_META_KEY, $known ) );
		self::assertSame( array(), $this->lock_database->rows, 'Neither writer may leave an orphaned lease row.' );
	}

	public function test_expired_lease_writer_preserves_active_replacement_lease_and_fails_closed_on_own_expiry(): void {
		$preferences = new NoticePreference( fn (): DateTimeImmutable => $this->now );
		$known       = array(
			'a' => 'one',
			'b' => 'two',
		);
		$lock_option = \RAN\Storage\AtomicStorage::NOTICE_LOCK_PREFIX . substr( hash( 'sha256', "wp_usermeta\0" . '17' . "\0" . CredentialExpiryNotice::USER_META_KEY ), 0, 32 );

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

		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known ) );
		self::assertSame( array( 'b' ), $preferences->suppressed_events( 17, CredentialExpiryNotice::USER_META_KEY, $known ) );
		self::assertSame(
			array( $lock_option => $active_replacement_lease ),
			$this->lock_database->rows,
			'Stalled writer cleanup must not delete the active replacement lease.'
		);

		// Part 2: Stalled writer whose own lease expired without a replacement fails closed and cleans up its expired lease (even when explicit $now was supplied by the caller).
		$this->lock_database->rows                         = array();
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$explicit_now                                      = $this->now->getTimestamp();
		$this->lock_database->after_lock                   = function (): void {
			$this->now = $this->now->modify( '+16 seconds' );
		};

		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known, $explicit_now ) );
		self::assertSame( array(), $preferences->suppressed_events( 17, CredentialExpiryNotice::USER_META_KEY, $known ) );
		self::assertSame( array(), $this->lock_database->rows, 'Expired self-owned lease must still be released cleanly.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wpdb_single_statement_usermeta_cas_prevents_clobber_duplicates_and_case_collisions(): void {
		require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

		$database = new class() extends \wpdb {
			public string $options         = 'wp_options';
			public string $usermeta        = 'wp_usermeta';
			public string $last_error      = '';
			public ?\Closure $after_select = null;
			public ?\Closure $before_write = null;
			/** @var array<string, string> */
			public array $option_rows = array();
			/** @var list<array{umeta_id: int, user_id: int, meta_key: string, meta_value: string}> */
			public array $usermeta_rows = array();
			/** @var list<string> */
			public array $queries = array();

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
				$decoded = json_decode( (string) $query, true );
				if ( ! is_array( $decoded ) || ! is_string( $decoded[0] ?? null ) || ! is_array( $decoded[1] ?? null ) ) {
					return array();
				}
				[$sql, $args]    = $decoded;
				$this->queries[] = $sql;
				if ( str_contains( $sql, 'SELECT umeta_id, meta_value FROM %i' ) ) {
					$user_id = (int) ( $args[1] ?? 0 );
					$key     = (string) ( $args[2] ?? '' );
					$out     = array();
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
					if ( null !== $this->after_select ) {
						$callback           = $this->after_select;
						$this->after_select = null;
						$callback();
					}

					return $out;
				}

				return array();
			}

			/**
			 * @param string $query
			 * @return int|false
			 */
			public function query( $query ) {
				$decoded = json_decode( $query, true );
				if ( ! is_array( $decoded ) || ! is_string( $decoded[0] ?? null ) || ! is_array( $decoded[1] ?? null ) ) {
					return false;
				}
				[$sql, $args]    = $decoded;
				$this->queries[] = $sql;
				if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
					$option = is_string( $args[1] ?? null ) ? $args[1] : '';
					if ( isset( $this->option_rows[ $option ] ) ) {
						return 0;
					}
					$this->option_rows[ $option ] = (string) ( $args[2] ?? '' );
					return 1;
				}
				if ( str_starts_with( $sql, 'UPDATE %i SET option_value' ) ) {
					$option = is_string( $args[2] ?? null ) ? $args[2] : '';
					if ( ( $this->option_rows[ $option ] ?? null ) !== (string) ( $args[3] ?? '' ) ) {
						return 0;
					}
					$this->option_rows[ $option ] = (string) ( $args[1] ?? '' );
					return 1;
				}
				if ( str_starts_with( $sql, 'DELETE FROM %i WHERE option_name' ) ) {
					$option = is_string( $args[1] ?? null ) ? $args[1] : '';
					if ( ( $this->option_rows[ $option ] ?? null ) !== (string) ( $args[2] ?? '' ) ) {
						return 0;
					}
					unset( $this->option_rows[ $option ] );
					return 1;
				}
				if ( str_starts_with( $sql, 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT' ) ) {
					if ( null !== $this->before_write ) {
						$callback           = $this->before_write;
						$this->before_write = null;
						$callback();
					}
					$user_id        = (int) ( $args[1] ?? 0 );
					$key            = (string) ( $args[2] ?? '' );
					$value          = (string) ( $args[3] ?? '' );
					$lock_option    = (string) ( $args[8] ?? '' );
					$expected_lease = (string) ( $args[9] ?? '' );
					if ( ( $this->option_rows[ $lock_option ] ?? null ) !== $expected_lease ) {
						return 0;
					}
					foreach ( $this->usermeta_rows as $row ) {
						if ( $row['user_id'] === $user_id && $row['meta_key'] === $key ) {
							return 0;
						}
					}
					$this->usermeta_rows[] = array(
						'umeta_id'   => count( $this->usermeta_rows ) + 1,
						'user_id'    => $user_id,
						'meta_key'   => $key,
						'meta_value' => $value,
					);
					return 1;
				}
				if ( str_starts_with( $sql, 'UPDATE %i SET meta_value = %s WHERE umeta_id = %d' ) ) {
					if ( null !== $this->before_write ) {
						$callback           = $this->before_write;
						$this->before_write = null;
						$callback();
					}
					$next_value     = (string) ( $args[1] ?? '' );
					$umeta_id       = (int) ( $args[2] ?? 0 );
					$user_id        = (int) ( $args[3] ?? 0 );
					$key            = (string) ( $args[4] ?? '' );
					$expected_value = (string) ( $args[5] ?? '' );
					$lock_option    = (string) ( $args[7] ?? '' );
					$expected_lease = (string) ( $args[8] ?? '' );
					if ( ( $this->option_rows[ $lock_option ] ?? null ) !== $expected_lease ) {
						return 0;
					}
					foreach ( $this->usermeta_rows as $index => $row ) {
						if ( $row['umeta_id'] === $umeta_id
							&& $row['user_id'] === $user_id
							&& $row['meta_key'] === $key
							&& $row['meta_value'] === $expected_value ) {
							$this->usermeta_rows[ $index ]['meta_value'] = $next_value;
							return 1;
						}
					}
					return 0;
				}

				return 0;
			}

			public function reset_usermeta(): void {
				$this->usermeta_rows = array();
				$this->queries       = array();
			}

			/** @param list<array{umeta_id: int, user_id: int, meta_key: string, meta_value: string}> $rows */
			public function seed_usermeta( array $rows ): void {
				$this->usermeta_rows = $rows;
				$this->queries       = array();
			}

			public function clear_queries(): void {
				$this->queries = array();
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise the wpdb single-statement usermeta CAS path in an isolated process.
		$GLOBALS['wpdb'] = $database;
		$preferences     = new NoticePreference( fn (): DateTimeImmutable => $this->now );
		$known           = array(
			'a' => 'one',
			'b' => 'two',
		);

		// 1. Missing-row guarded INSERT succeeds even when a case-variant meta_key row exists, bypasses update_user_meta(), and evicts user_meta cache in finally.
		$upper_key = strtoupper( CredentialExpiryNotice::USER_META_KEY );
		$database->seed_usermeta(
			array(
				array(
					'umeta_id'   => 1,
					'user_id'    => 17,
					'meta_key'   => $upper_key,
					'meta_value' => 'case-variant-untouched',
				),
			)
		);
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known ) );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'], 'Direct wpdb CAS must not call update_user_meta().' );
		self::assertContains( array( 17, 'user_meta' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertCount( 2, $database->usermeta_rows );
		self::assertSame( 'case-variant-untouched', $database->usermeta_rows[0]['meta_value'], 'CAST(meta_key AS BINARY) must not collide with case-variant meta keys.' );
		self::assertSame( array(), $database->option_rows );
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
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known ) );
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'UPDATE %i SET meta_value', $sql );
		}

		// 3. Existing-row CAS UPDATE includes the lease-token EXISTS predicate, merges 'b' while preserving 'a', and leaves the case-variant row untouched.
		$database->clear_queries();
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known ) );
		$saw_update_with_lease = false;
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'UNIX_TIMESTAMP', $sql );
			if ( str_starts_with( $sql, 'UPDATE %i SET meta_value = %s WHERE umeta_id = %d' ) ) {
				self::assertStringContainsString( $lease_exists_predicate, $sql );
				$saw_update_with_lease = true;
			}
		}
		self::assertTrue( $saw_update_with_lease );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Inspect serialized usermeta payload written by SQL CAS.
		$merged_meta = unserialize( $database->usermeta_rows[1]['meta_value'], array( 'allowed_classes' => false ) );
		self::assertIsArray( $merged_meta );
		self::assertSame( array( 'a', 'b' ), array_keys( $merged_meta['events'] ) );
		self::assertSame( 'case-variant-untouched', $database->usermeta_rows[0]['meta_value'] );

		// 4. Stalled writer seeing "no row" inserts 0 rows (no duplicate, no clobber) when a replacement writer already inserted.
		$database->reset_usermeta();
		$started_at             = $this->now->getTimestamp();
		$replacement_success    = null;
		$database->before_write = function () use ( $database, $preferences, $known, $started_at, &$replacement_success ): void {
			$database->option_rows = array();
			$replacement_success   = $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known, $started_at + 16 );
		};
		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known, $started_at ) );
		self::assertTrue( $replacement_success );
		self::assertCount( 1, $database->usermeta_rows, 'Guarded INSERT must not create a duplicate row.' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Verify replacement insert survived untouched.
		$inserted_meta = unserialize( $database->usermeta_rows[0]['meta_value'], array( 'allowed_classes' => false ) );
		self::assertIsArray( $inserted_meta );
		self::assertSame( array( 'b' ), array_keys( $inserted_meta['events'] ) );

		// 5. Stalled writer updating an existing row affects 0 rows (fails closed, zero clobber) when a replacement writer modified meta_value mid-flight.
		$database->reset_usermeta();
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known, $started_at ) );
		$replacement_update_success = null;
		$database->before_write     = function () use ( $database, $preferences, $known, $started_at, &$replacement_update_success ): void {
			$database->option_rows      = array();
			$replacement_update_success = $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known, $started_at + 16 );
		};
		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_SNOOZE, $known, $started_at ) );
		self::assertTrue( $replacement_update_success );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Verify replacement update survived untouched.
		$updated_meta = unserialize( $database->usermeta_rows[0]['meta_value'], array( 'allowed_classes' => false ) );
		self::assertIsArray( $updated_meta );
		self::assertSame( array( 'a', 'b' ), array_keys( $updated_meta['events'] ) );
		self::assertSame( NoticePreference::MODE_DISMISS, $updated_meta['events']['a']['mode'] );

		// 6. Overlapping READ COMMITTED missing-row and existing-row races: once a replacement writer replaces the lease token in wp_options (even before writing wp_usermeta), the stalled writer's INSERT and UPDATE both affect 0 rows and preserve the replacement lease.
		$lock_option             = \RAN\Storage\AtomicStorage::NOTICE_LOCK_PREFIX . substr( hash( 'sha256', "wp_usermeta\0" . '17' . "\0" . CredentialExpiryNotice::USER_META_KEY ), 0, 32 );
		$replacement_lease_token = ( $started_at + 31 ) . '|' . str_repeat( 'c', 32 );

		$database->reset_usermeta();
		$database->option_rows  = array();
		$database->before_write = static function () use ( $database, $lock_option, $replacement_lease_token ): void {
			// Replacement writer has reclaimed the unique wp_options lease row, while wp_usermeta is still empty.
			$database->option_rows[ $lock_option ] = $replacement_lease_token;
		};
		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known, $started_at ) );
		self::assertSame( array(), $database->usermeta_rows, 'Stalled INSERT must affect 0 rows when wp_options lease token no longer matches.' );
		self::assertSame( array( $lock_option => $replacement_lease_token ), $database->option_rows );

		$database->reset_usermeta();
		$database->option_rows = array();
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known, $started_at ) );
		$database->before_write = static function () use ( $database, $lock_option, $replacement_lease_token ): void {
			// Replacement writer has reclaimed the unique wp_options lease row before modifying wp_usermeta.
			$database->option_rows[ $lock_option ] = $replacement_lease_token;
		};
		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'b' => 'two' ), NoticePreference::MODE_DISMISS, $known, $started_at ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Verify existing usermeta was untouched when lease token no longer matched.
		$untouched_meta = unserialize( $database->usermeta_rows[0]['meta_value'], array( 'allowed_classes' => false ) );
		self::assertIsArray( $untouched_meta );
		self::assertSame( array( 'a' ), array_keys( $untouched_meta['events'] ) );
		self::assertSame( array( $lock_option => $replacement_lease_token ), $database->option_rows );

		// 7. Explicit-$now caller stalling past 15s with NO replacement writer fails closed before writing and evicts user_meta cache in finally.
		$database->reset_usermeta();
		$database->option_rows                        = array();
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$explicit_now                                 = $this->now->getTimestamp();
		$database->after_select                       = function (): void {
			$this->now = $this->now->modify( '+16 seconds' );
		};
		self::assertFalse( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, $known, $explicit_now ) );
		self::assertSame( array(), $database->usermeta_rows );
		self::assertContains( array( 17, 'user_meta' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertSame( array(), $database->option_rows );
	}

	public function test_event_preferences_retain_other_current_dismissals(): void {
		$preferences = new NoticePreference( fn (): DateTimeImmutable => $this->now );
		self::assertTrue( $preferences->save_events( 17, CredentialExpiryNotice::USER_META_KEY, array( 'a' => 'one' ), NoticePreference::MODE_DISMISS, array( 'a' => 'one' ) ) );
		self::assertTrue(
			$preferences->save_events(
				17,
				CredentialExpiryNotice::USER_META_KEY,
				array( 'b' => 'two' ),
				NoticePreference::MODE_DISMISS,
				array(
					'a' => 'one',
					'b' => 'two',
				)
			)
		);
		self::assertSame(
			array( 'a', 'b' ),
			$preferences->suppressed_events(
				17,
				CredentialExpiryNotice::USER_META_KEY,
				array(
					'a' => 'one',
					'b' => 'two',
				)
			)
		);
	}

	public function test_snooze_requires_every_visible_credential_to_be_more_than_five_days_away(): void {
		$this->credential( 'allowed', 'Allowed' );
		$this->credential( 'boundary', 'Boundary' );
		$this->provider_expiry( 'allowed', $this->now->modify( '+432001 seconds' ) );
		$this->provider_expiry( 'boundary', $this->now->modify( '+432000 seconds' ) );

		self::assertFalse( $this->reminders()->can_snooze( $this->reminders()->affected() ) );
		$this->provider_expiry( 'boundary', $this->now->modify( '+432001 seconds' ) );
		self::assertTrue( $this->reminders()->can_snooze( $this->reminders()->affected() ) );
	}

	public function test_notice_escapes_content_deep_links_and_renders_only_once_for_administrators(): void {
		$this->credential( 'replace_me', '<script>Replace me</script>' );
		$this->provider_expiry( 'replace_me', $this->now->modify( '+8 days' ) );
		$notice = new CredentialExpiryNotice( $this->reminders() );

		ob_start();
		$notice->render();
		$notice->render();
		$html = (string) ob_get_clean();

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
		$GLOBALS['ran_booster_storage_test_options'][ \RAN\Admin\OnboardingPresenter::PRESENTATION_OPTION ] = 'dashboard';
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
		foreach ( array( 'onboarding', 'automatic' ) as $onboarding_mode ) {
			$GLOBALS['ran_booster_storage_test_options'][ \RAN\Admin\OnboardingPresenter::PRESENTATION_OPTION ] = $onboarding_mode;
			$_GET['tab']       = 'overview';
			$onboarding_notice = new CredentialExpiryNotice( $this->reminders() );
			self::assertTrue( $onboarding_notice->should_render(), 'Overview mode "' . $onboarding_mode . '" keeps the reminder banner visible.' );
		}
		unset( $GLOBALS['ran_booster_storage_test_options'][ \RAN\Admin\OnboardingPresenter::PRESENTATION_OPTION ] );
		$_GET['tab'] = 'gh';

		// Multiple expiring credentials keep the link-styled snooze action in the notice actions row.
		$this->credential( 'second_token', 'Second token' );
		$this->provider_expiry( 'second_token', $this->now->modify( '+12 days' ) );
		ob_start();
		( new CredentialExpiryNotice( $this->reminders() ) )->render();
		$multi_html = (string) ob_get_clean();
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>', $multi_html );
		self::assertStringContainsString( '<button type="button" class="ran-booster-notice-snooze-link hide-if-no-js" data-ran-booster-notice-preference-mode="snooze">Remind me in 5 days</button>', $multi_html );
		self::assertStringNotContainsString( 'ran-booster-notice-action-sep', $multi_html );

		$GLOBALS['ran_booster_repository_admin_allowed'] = false;
		ob_start();
		( new CredentialExpiryNotice( $this->reminders() ) )->render();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function test_file_mods_disabled_keeps_expiry_links_read_only(): void {
		$this->credential( 'saved', 'Saved token' );
		$this->provider_expiry( 'saved', $this->now->modify( '+2 days' ) );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$notice = new CredentialExpiryNotice( $this->reminders() );

		ob_start();
		$notice->render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Saved token (GitHub)', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials">Review GitHub credentials</a>', $html );
		self::assertStringNotContainsString( 'replace_credential=', $html );
		self::assertStringNotContainsString( 'Replace Saved token', $html );
		self::assertStringNotContainsString( 'managed by deployment configuration', $html );
		self::assertStringEndsWith( 'tab=gh&view=credentials', $notice->overview_summary()['items'][0]['url'] );
	}

	public function test_notice_pairs_each_credential_with_its_own_action_across_providers(): void {
		$other     = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'other' ), 'Other <provider>', 'https://example.com/', 'Owner' );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy( ProviderCode::parse( 'other' ) );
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
		$notice = new CredentialExpiryNotice( new CredentialExpiryReminder( $providers, $secrets, $observations, fn (): DateTimeImmutable => $this->now ) );
		ob_start();
		$notice->render();
		$html = (string) ob_get_clean();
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
		ob_start();
		( new CredentialExpiryNotice( new CredentialExpiryReminder( $this->providers, $secrets, $this->observations, fn (): DateTimeImmutable => $this->now ) ) )->render();
		$html = (string) ob_get_clean();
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		$bytes_before = is_file( $this->path ) ? file_get_contents( $this->path ) : null;
		$key_before   = $key_store->load();
		$notice       = new CredentialExpiryNotice( $this->reminders() );

		ob_start();
		$notice->render();
		$notice->render();
		$html = (string) ob_get_clean();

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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		self::assertSame( $bytes_before, is_file( $this->path ) ? file_get_contents( $this->path ) : null );
		self::assertSame( $key_before, $key_store->load() );
	}

	public function test_dismissal_endpoint_contains_unreadable_sidecar_without_changing_storage(): void {
		$this->credential( 'storage_failure', 'Storage failure' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		$bytes_before = (string) file_get_contents( $this->path );
		$key_store    = SecretsFileTestFactory::key_store( $this->path );
		$key_before   = $key_store->load();
		$this->make_sidecar_unreadable( 'authentication_failure' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		$tampered = (string) file_get_contents( $this->path );

		$result = ( new CredentialExpiryNoticeController( $this->reminders() ) )->handle();

		self::assertSame( 409, $result['status'] );
		self::assertStringContainsString( 'Restore the matching sidecar and site key', $result['data']['message'] );
		self::assertStringNotContainsString( $this->directory, $result['data']['message'] );
		self::assertStringNotContainsString( 'authenticated', $result['data']['message'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		self::assertSame( $tampered, file_get_contents( $this->path ) );
		self::assertNotSame( $bytes_before, $tampered );
		self::assertSame( $key_before, $key_store->load() );
	}

	private function reminders(): CredentialExpiryReminder {
		return new CredentialExpiryReminder(
			$this->providers,
			$this->secrets,
			$this->observations,
			fn (): DateTimeImmutable => $this->now
		);
	}

	private function credential( string $id, string $label ): void {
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
		if ( 'malformed_envelope' === $state ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
			self::assertNotFalse( file_put_contents( $this->path, "{}\n" ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native filesystem calls exercise the encrypted sidecar fixture.
			self::assertTrue( chmod( $this->path, 0600 ) );
			return;
		}
		if ( 'truncated_envelope' === $state ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
			self::assertNotFalse( file_put_contents( $this->path, '{"format":' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native filesystem calls exercise the encrypted sidecar fixture.
			self::assertTrue( chmod( $this->path, 0600 ) );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
		$decoded = json_decode( (string) file_get_contents( $this->path ), true, 4, JSON_THROW_ON_ERROR );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The fixture deliberately mutates the encoded authentication envelope without revealing plaintext.
		$bytes = base64_decode( (string) $decoded['ciphertext'], true );
		self::assertIsString( $bytes );
		$bytes[0] = chr( ord( $bytes[0] ) ^ 1 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The fixture deliberately mutates the encoded authentication envelope without revealing plaintext.
		$decoded['ciphertext'] = base64_encode( $bytes );
		self::assertNotFalse(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native filesystem calls exercise the encrypted sidecar fixture.
			file_put_contents(
				$this->path,
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The fixture deliberately mutates the encoded authentication envelope without revealing plaintext.
				json_encode( $decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n"
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native filesystem calls exercise the encrypted sidecar fixture.
		self::assertTrue( chmod( $this->path, 0600 ) );
	}

	public function test_expiry_badges_use_site_date_format_without_shifting_manual_calendar_dates(): void {
		$previous_timezone                           = $GLOBALS['ran_booster_test_timezone'] ?? null;
		$previous_options                            = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		$GLOBALS['ran_booster_test_timezone']        = new DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_storage_test_options'] = array( 'date_format' => 'j M Y' );
		try {
			$this->credential( 'provider_expired', 'Provider expired' );
			$this->credential( 'manual_expired', 'Manual expired' );
			$this->credential( 'manual_future', 'Manual future' );
			$this->observations->record_provider_expiry(
				provider: 'gh',
				profile_id: 'provider_expired',
				report: CredentialExpiryReport::known( '2026-07-22T01:30:00Z' ),
				checked_at: $this->now->format( 'Y-m-d\TH:i:s\Z' ),
				material_tag: $this->secrets->credential_material_tag( 'gh', 'provider_expired' ) ?? self::UNSAVED_TAG
			);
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

	private function provider_expiry( string $id, DateTimeImmutable $expiry ): void {
		$this->observations->record_provider_expiry(
			provider: 'gh',
			profile_id: $id,
			report: CredentialExpiryReport::known( $expiry->format( 'Y-m-d\TH:i:s\Z' ) ),
			checked_at: $this->now->format( 'Y-m-d\TH:i:s\Z' ),
			material_tag: $this->secrets->credential_material_tag( 'gh', $id ) ?? self::UNSAVED_TAG
		);
	}

	private function advance_clock_one_day(): void {
		$this->now = $this->now->modify( '+1 day' );
	}

	/** @return array<string, mixed> */
	private function profile( string $id ): array {
		$profile = $this->secrets->credential_profiles( 'gh' )[ $id ] ?? null;
		self::assertIsArray( $profile );

		return $profile;
	}
}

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
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			if ( null !== $this->before_lock ) {
				$callback          = $this->before_lock;
				$this->before_lock = null;
				$callback();
			}
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( isset( $this->rows[ $option ] ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[2] ?? '' );
			if ( null !== $this->after_lock ) {
				$callback         = $this->after_lock;
				$this->after_lock = null;
				$callback();
			}
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			if ( null !== $this->before_update ) {
				$callback            = $this->before_update;
				$this->before_update = null;
				$callback();
			}
			$option = is_string( $args[2] ?? null ) ? $args[2] : '';
			if ( ( $this->rows[ $option ] ?? null ) !== (string) ( $args[3] ?? '' ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[1] ?? '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( ( $this->rows[ $option ] ?? null ) !== (string) ( $args[2] ?? '' ) ) {
				return 0;
			}
			unset( $this->rows[ $option ] );
			return 1;
		}
		return 0;
	}
}
