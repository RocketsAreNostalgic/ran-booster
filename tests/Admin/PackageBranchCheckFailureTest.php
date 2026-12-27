<?php
/**
 * Package branch-check failure classification, attempt evidence projection, paging, and timezone tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/InMemoryPublicRepositoryLookupProfileStore.php';
require_once __DIR__ . '/../Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Activity\ActivityProgress;
use RAN\Admin\PackageRepositoryBranchCheckService;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\Secrets\SecretsFile;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;

final class PackageBranchCheckFailureTest extends TestCase {

	private const VERIFIED_CHECK = array(
		'outcome'    => 'verified',
		'checked_at' => '2026-11-21T10:00:00Z',
	);

	#[DataProvider( 'provider_failures' )]
	public function test_branch_check_preserves_provider_failure_classes( string $provider_code, string $reason, string $expected ): void {
		$provider = $this->provider( $provider_code );
		$failure  = match ( $reason ) {
			'legacy_404'   => new \RuntimeException( 'ref_not_found redirect_blocked canary', 404 ),
			'legacy_401'   => new \RuntimeException( 'Authorization: Bearer secret-canary', 401 ),
			'legacy_403'   => new \RuntimeException( 'forbidden canary', 403 ),
			'legacy_429'   => new \RuntimeException( 'rate limit canary', 429 ),
			'legacy_503'   => new \RuntimeException( 'service unavailable canary', 503 ),
			'legacy_other' => new \RuntimeException( 'ref_not_found redirect_blocked canary', 0 ),
			default        => new ProviderRequestFailed( new ProviderFailure( $reason ) ),
		};
		$provider->method( 'prepare_archive' )->willThrowException( $failure );
		self::assertSame( $expected, $this->check( $provider, $provider_code ) );
	}

	/** @return iterable<string,array{string,string,string}> */
	public static function provider_failures(): iterable {
		foreach ( array( 'gh', 'bb' ) as $provider ) {
			foreach ( array(
				'ref_not_found'                     => 'branch_unavailable',
				'repository_no_default_branch'      => 'branch_unavailable',
				'redirect_blocked'                  => 'branch_redirected',
				'credential_rejected'               => 'credential_rejected',
				'credential_format_invalid'         => 'credential_rejected',
				'credential_expired'                => 'credential_expired',
				'credential_missing'                => 'credential_unavailable',
				'credential_store_unavailable'      => 'credential_unavailable',
				'permission_denied'                 => 'access_denied',
				'repository_not_found_or_no_access' => 'not_found_or_no_access',
				'repository_not_found'              => 'not_found_or_no_access',
				'owner_not_found'                   => 'not_found_or_no_access',
				'repository_identity_changed'       => 'repository_changed',
				'rate_limited'                      => 'rate_limited',
				'rate_limited_secondary'            => 'rate_limited',
				'http_timeout'                      => 'provider_unreachable',
				'dns_failed'                        => 'provider_unreachable',
				'tls_failed'                        => 'provider_unreachable',
				'blocked_by_site'                   => 'provider_unreachable',
				'transport_other'                   => 'provider_unreachable',
				'http_5xx'                          => 'provider_unreachable',
				'response_invalid'                  => 'provider_unreachable',
				'response_too_large'                => 'provider_unreachable',
				'http_4xx_other'                    => 'unable_to_check',
				'legacy_404'                        => 'not_found_or_no_access',
				'legacy_401'                        => 'credential_rejected',
				'legacy_403'                        => 'access_denied',
				'legacy_429'                        => 'rate_limited',
				'legacy_503'                        => 'provider_unreachable',
				'legacy_other'                      => 'unable_to_check',
			) as $reason => $outcome ) {
				yield $provider . ' ' . $reason => array( $provider, $reason, $outcome );
			}
		}
	}

	public function test_package_branch_evidence_combines_branch_check_and_matching_terminal_update_attempt(): void {
		$package   = $this->evidence_package();
		$row       = $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00' );
		$presenter = $this->presenter_with_evidence( self::VERIFIED_CHECK, array( 7 => $row ) );

		self::assertSame(
			self::verified_evidence( 'credential_rejected', '2026-11-21T10:05:00Z' ),
			$presenter->branch_checks()->evidence( 'plugin', $package )
		);
	}

	public function test_package_branch_evidence_returns_update_attempt_even_without_a_prior_branch_check(): void {
		$package   = $this->evidence_package();
		$row       = $this->attempt_row( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED, '2026-11-21 10:05:00' );
		$presenter = $this->presenter_with_evidence( null, array( 7 => $row ) );

		self::assertSame(
			array(
				'update_attempt' => array(
					'outcome' => 'verified',
					'at'      => '2026-11-21T10:05:00Z',
				),
			),
			$presenter->branch_checks()->evidence( 'plugin', $package )
		);
	}

	public function test_package_branch_evidence_ignores_local_policy_and_mismatched_update_attempts(): void {
		$package = $this->evidence_package();
		$sha     = str_repeat( 'b', 40 );
		$cases   = array(
			'source paused'                => $this->attempt_row( DeploymentOutcome::CODE_SOURCE_PAUSED, DeploymentState::FAILED, '2026-11-21 10:05:00' ),
			'policy blocked'               => $this->attempt_row( DeploymentOutcome::CODE_POLICY_BLOCKED, DeploymentState::FAILED, '2026-11-21 10:05:00' ),
			'different branch'             => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', branch: 'release' ),
			'different credential'         => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', credential_id: 'cred-b' ),
			'different privacy'            => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', is_private: false ),
			'queued attempt'               => $this->attempt_row( null, DeploymentState::QUEUED, null ),
			'missing historical commit'    => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_REFERENCE_UNAVAILABLE, DeploymentState::FAILED, '2026-11-21 10:05:00', requested_ref: $sha, selected_commit: $sha ),
			'successful historical commit' => $this->attempt_row( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED, '2026-11-21 10:05:00', requested_ref: $sha, selected_commit: $sha ),
			'local provider unavailable'   => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, DeploymentState::FAILED, '2026-11-21 10:05:00', requested_ref: $sha, selected_commit: $sha ),
			'webhook missing commit sha'   => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_REFERENCE_UNAVAILABLE, DeploymentState::FAILED, '2026-11-21 10:05:00', source: 'webhook', requested_ref: $sha ),
		);
		foreach ( $cases as $label => $row ) {
			$presenter = $this->presenter_with_evidence( null, array( 7 => $row ) );
			self::assertNull( $presenter->branch_checks()->evidence( 'plugin', $package ), $label );
		}
	}

	public function test_package_branch_evidence_keeps_earlier_relevant_failure_behind_newer_ineligible_attempts(): void {
		$package   = $this->evidence_package();
		$rows      = array(
			1 => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', id: 1 ),
			2 => $this->attempt_row( DeploymentOutcome::CODE_SOURCE_PAUSED, DeploymentState::FAILED, '2026-11-21 10:06:00', id: 2 ),
			3 => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:07:00', branch: 'other-branch', id: 3 ),
			4 => $this->attempt_row( null, DeploymentState::QUEUED, null, id: 4 ),
		);
		$presenter = $this->presenter_with_evidence( self::VERIFIED_CHECK, $rows );

		self::assertSame(
			self::verified_evidence( 'credential_rejected', '2026-11-21T10:05:00Z' ),
			$presenter->branch_checks()->evidence( 'plugin', $package )
		);
	}

	public function test_credential_rejection_remains_visible_behind_twenty_five_source_paused_and_ineligible_attempts(): void {
		$package  = $this->evidence_package( credential_id: 'cred-1' );
		$expected = self::verified_evidence( 'credential_rejected', '2026-11-21T10:05:00Z' );
		$rejected = $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', credential_id: 'cred-1', id: 1 );

		$paused     = array( 1 => $rejected );
		$ineligible = array( 1 => $rejected );
		for ( $i = 2; $i <= 26; ++$i ) {
			$finished_at      = sprintf( '2026-11-21 10:%02d:00', 4 + $i );
			$paused[ $i ]     = $this->attempt_row( DeploymentOutcome::CODE_SOURCE_PAUSED, DeploymentState::FAILED, $finished_at, credential_id: 'cred-1', id: $i );
			$ineligible[ $i ] = $this->attempt_row( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED, $finished_at, credential_id: 'cred-1', id: $i, selected_commit: str_pad( dechex( $i ), 40, '0', STR_PAD_LEFT ) );
		}

		$paused_db = new AttemptRepositoryDatabase();
		self::assertSame( $expected, $this->presenter_with_evidence( self::VERIFIED_CHECK, $paused, database: $paused_db )->branch_checks()->evidence( 'plugin', $package ) );
		self::assertCount( 1, $paused_db->queries, 'SQL outcome filtering should skip all 25 source_paused rows in one query.' );

		$paged_db = new AttemptRepositoryDatabase();
		self::assertSame( $expected, $this->presenter_with_evidence( self::VERIFIED_CHECK, $ineligible, database: $paged_db )->branch_checks()->evidence( 'plugin', $package ) );
		self::assertCount( 2, $paged_db->queries, 'Bounded paging should continue past 20 ineligible eligible-code rows to find row 1.' );
	}

	public function test_unregistered_provider_update_failure_does_not_override_passing_branch_check_after_provider_returns(): void {
		$package      = $this->evidence_package( credential_id: 'cred-1' );
		$outcome_code = DeploymentOutcome::from_provider_failure( UnknownProvider::for_code() )->get_code();
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNREGISTERED, $outcome_code );
		$unregistered = $this->attempt_row( $outcome_code, DeploymentState::FAILED, '2026-11-21 10:05:00', credential_id: 'cred-1', id: 12 );
		$presenter    = $this->presenter_with_evidence( self::VERIFIED_CHECK, array( 12 => $unregistered ) );

		self::assertSame( self::VERIFIED_CHECK, $presenter->branch_checks()->evidence( 'plugin', $package ) );
	}

	public function test_completion_chronology_prefers_later_finished_attempt_and_pages_by_completed_at_cursor(): void {
		$package   = $this->evidence_package( credential_id: 'cred-1' );
		$rows      = array(
			7 => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:10:00', credential_id: 'cred-1', id: 7, source: 'webhook', requested_ref: str_repeat( 'a', 40 ) ),
			8 => $this->attempt_row( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED, '2026-11-21 10:05:00', credential_id: 'cred-1', id: 8, source: 'webhook', requested_ref: str_repeat( 'b', 40 ) ),
		);
		$presenter = $this->presenter_with_evidence( self::VERIFIED_CHECK, $rows );

		self::assertSame(
			self::verified_evidence( 'credential_rejected', '2026-11-21T10:10:00Z' ),
			$presenter->branch_checks()->evidence( 'plugin', $package )
		);

		// Tuple (completed_at, id) paging must continue across >20 ineligible rows even when row 1 sits at the end of page 1 and the matching attempt has a higher id.
		$paged_rows = array(
			50 => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', credential_id: 'cred-1', id: 50 ),
		);
		for ( $i = 1; $i <= 22; ++$i ) {
			$paged_rows[ $i ] = $this->attempt_row(
				DeploymentOutcome::CODE_DEPLOYED,
				DeploymentState::SUCCEEDED,
				sprintf( '2026-11-21 10:%02d:00', 10 + $i ),
				credential_id: 'cred-1',
				id: $i,
				selected_commit: str_pad( dechex( $i ), 40, '0', STR_PAD_LEFT )
			);
		}
		$paged_db        = new AttemptRepositoryDatabase();
		$paged_presenter = $this->presenter_with_evidence( self::VERIFIED_CHECK, $paged_rows, database: $paged_db );

		self::assertSame(
			self::verified_evidence( 'credential_rejected', '2026-11-21T10:05:00Z' ),
			$paged_presenter->branch_checks()->evidence( 'plugin', $package )
		);
		self::assertCount( 2, $paged_db->queries );
	}

	public function test_package_branch_evidence_retains_branch_constrained_webhook_updates_and_network_failures(): void {
		$package = $this->evidence_package();
		$webhook = $this->attempt_row( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED, '2026-11-21 10:05:00', source: 'webhook', requested_ref: str_repeat( 'c', 40 ) );
		self::assertSame(
			array(
				'update_attempt' => array(
					'outcome' => 'verified',
					'at'      => '2026-11-21T10:05:00Z',
				),
			),
			$this->presenter_with_evidence( null, array( 7 => $webhook ) )->branch_checks()->evidence( 'plugin', $package )
		);

		$network = $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, DeploymentState::FAILED, '2026-11-21 10:06:00' );
		self::assertSame(
			array(
				'update_attempt' => array(
					'outcome' => 'provider_unreachable',
					'at'      => '2026-11-21T10:06:00Z',
				),
			),
			$this->presenter_with_evidence( null, array( 8 => $network ) )->branch_checks()->evidence( 'plugin', $package )
		);
	}

	public function test_package_branch_evidence_discards_stale_update_attempts_after_in_place_credential_replacement(): void {
		$package = $this->evidence_package();
		foreach ( array(
			'replaced rejected credential' => array( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED ),
			'replaced working credential'  => array( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED ),
		) as $label => [ $code, $state ] ) {
			$stale_gen  = $this->attempt_row( $code, $state, '2026-11-21 10:05:00', id: 1, credential_generation: 1 );
			$legacy_row = $this->attempt_row( $code, $state, '2026-11-21 10:04:00', id: 2, credential_generation: null );
			$presenter  = $this->presenter_with_evidence(
				null,
				array(
					1 => $stale_gen,
					2 => $legacy_row,
				),
				current_generation: 2
			);
			self::assertNull( $presenter->branch_checks()->evidence( 'plugin', $package ), $label );

			$fresh_gen = $this->attempt_row( $code, $state, '2026-11-21 10:08:00', id: 3, credential_generation: 2 );
			$evidence  = $this->presenter_with_evidence(
				null,
				array(
					1 => $stale_gen,
					3 => $fresh_gen,
				),
				current_generation: 2
			)->branch_checks()->evidence( 'plugin', $package );
			self::assertSame( '2026-11-21T10:08:00Z', $evidence['update_attempt']['at'] ?? null, $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_package_branch_evidence_parses_utc_finished_at_accurately_under_non_utc_timezones(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$previous_timezone = date_default_timezone_get();
		$package           = $this->evidence_package();
		$cases             = array(
			array(
				'finished_at' => '2026-11-21 10:05:00',
				'expected_at' => '2026-11-21T10:05:00Z',
				'older_check' => '2026-11-21T10:00:00Z',
				'newer_check' => '2026-11-21T10:10:00Z',
			),
			// 2026-03-08 02:35:00 UTC falls inside the America/New_York DST spring-forward gap.
			array(
				'finished_at' => '2026-03-08 02:35:00',
				'expected_at' => '2026-03-08T02:35:00Z',
				'older_check' => '2026-03-08T02:30:00Z',
				'newer_check' => '2026-03-08T02:40:00Z',
			),
		);
		try {
			foreach ( array( 'America/New_York', 'Pacific/Auckland' ) as $timezone ) {
				$GLOBALS['ran_booster_test_wp_timezone'] = $timezone;
				// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC update-attempt comparison is independent of the PHP and WordPress site timezones.
				date_default_timezone_set( $timezone );

				foreach ( $cases as $case ) {
					$row       = $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, $case['finished_at'] );
					$presenter = $this->presenter_with_evidence(
						array(
							'outcome'    => 'verified',
							'checked_at' => $case['older_check'],
						),
						array( 7 => $row )
					);

					$evidence = $presenter->branch_checks()->evidence( 'plugin', $package );
					self::assertSame(
						self::verified_evidence( 'credential_rejected', $case['expected_at'], $case['older_check'] ),
						$evidence,
						$timezone . ' / ' . $case['finished_at']
					);
					self::assertTrue(
						RepositoryBranchCheckEvidenceStore::is_replayed_check_superseded( 'verified', $case['older_check'], $evidence ),
						'Update 5 minutes after branch check must supersede it in ' . $timezone
					);
					self::assertFalse(
						RepositoryBranchCheckEvidenceStore::is_replayed_check_superseded( 'verified', $case['newer_check'], $evidence ),
						'Update 5 minutes before branch check must not supersede it in ' . $timezone
					);
				}

				$invalid_row = $this->attempt_row( DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED, '2026-02-30 10:05:00' );
				self::assertNull(
					$this->presenter_with_evidence( null, array( 8 => $invalid_row ) )->branch_checks()->evidence( 'plugin', $package ),
					$timezone . ' / invalid UTC timestamp'
				);
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_wp_timezone'] );
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $previous_timezone );
		}
	}

	public function test_package_branch_evidence_survives_unreadable_attempt_storage(): void {
		$package   = $this->evidence_package();
		$database  = new AttemptRepositoryDatabase();
		$presenter = $this->presenter_with_evidence( self::VERIFIED_CHECK, array(), fail_reads: true, database: $database );

		self::assertSame( self::VERIFIED_CHECK, $presenter->branch_checks()->evidence( 'plugin', $package ) );
		self::assertNotEmpty( $database->queries, 'Storage-failure degradation test must reach the attempt SQL read path.' );
	}

	public function test_read_failure_is_typed_and_preparation_is_always_cleaned_without_acquiring_an_archive(): void {
		$archive = $this->createMock( PreparedArchive::class );
		$archive->expects( self::never() )->method( 'get_url' );
		$archive->method( 'get_resolved_ref' )->willThrowException( new ProviderRequestFailed( new ProviderFailure( 'ref_not_found' ) ) );
		$archive->expects( self::once() )->method( 'cleanup' );
		$provider = $this->provider( 'bb' );
		$provider->method( 'prepare_archive' )->willReturn( $archive );
		self::assertSame( 'branch_unavailable', $this->check( $provider, 'bb' ) );
	}

	public function test_the_default_lookup_profile_checks_the_branch_only_with_secret_authority(): void {
		$profiles           = new InMemoryPublicRepositoryLookupProfileStore();
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$service            = new PackageRepositoryBranchCheckService(
			new ProviderRegistry(),
			$profiles,
			new RepositoryBranchCheckEvidenceStore(),
			new WordPressUpdaterLock()
		);
		try {
			foreach ( array(
				'with secret authority'    => array( true, array( 'public-profile', 'own-profile', 'own-profile' ) ),
				'without secret authority' => array( false, array( null, 'own-profile', 'own-profile' ) ),
			) as $label => [ $authority, $expected ] ) {
				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options'   => true,
					'activate_plugins' => $authority,
				);

				self::assertSame(
					$expected,
					array(
						$service->effective_profile( $this->evidence_package( is_private: false, credential_id: null ) ),
						$service->effective_profile( $this->evidence_package( is_private: false, credential_id: 'own-profile' ) ),
						$service->effective_profile( $this->evidence_package( is_private: true, credential_id: 'own-profile' ) ),
					),
					$label
				);
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}
	}

	/**
	 * @return array{outcome: string, checked_at: string, update_attempt: array{outcome: string, at: string}}
	 */
	private static function verified_evidence( string $attempt_outcome, string $at, string $checked_at = '2026-11-21T10:00:00Z' ): array {
		return array(
			'outcome'        => 'verified',
			'checked_at'     => $checked_at,
			'update_attempt' => array(
				'outcome' => $attempt_outcome,
				'at'      => $at,
			),
		);
	}

	/** @return RepositoryProvider&\PHPUnit\Framework\MockObject\MockObject */
	private function provider( string $code ): RepositoryProvider {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( $code ), 'Fixture', 'https://example.test/', 'Owner' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( ProviderDiagnostics::class ) );
		return $provider;
	}

	private function check( RepositoryProvider $provider, string $code ): string {
		$service = new PackageRepositoryBranchCheckService(
			new ProviderRegistry( array( $provider ) ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new RepositoryBranchCheckEvidenceStore(),
			new WordPressUpdaterLock()
		);
		$package = $this->createStub( AbstractPackage::class );
		$package->method( 'get_provider_code' )->willReturn( $code );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $code, 'owner/repository', 'repo-42', 'feature/ref', true, 'fixture-profile' ) );
		$package->method( 'get_branch' )->willReturn( 'feature/ref' );
		return $service->check_while_locked( $package, null, $this->createStub( ActivityProgress::class ) );
	}

	private function evidence_package( string $branch = 'main', bool $is_private = true, ?string $credential_id = 'cred-a' ): AbstractPackage {
		$package = new class() extends AbstractPackage {
			public function get_identifier(): string {
				return 'example/example.php';
			}

			protected function runtime_slug(): string {
				return 'example';
			}
		};
		$package->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repo-42', $branch, $is_private, $credential_id ) );
		$package->set_adoption_token( 'gh:repo-42:11111111-1111-4111-8111-111111111111' );
		$package->set_source( PackageSource::BRANCH, 1 );

		return $package;
	}

	/** @return array<string, mixed> */
	private function attempt_row(
		?string $outcome_code,
		DeploymentState $state,
		?string $finished_at,
		string $branch = 'main',
		bool $is_private = true,
		?string $credential_id = 'cred-a',
		int $id = 7,
		string $source = 'manual',
		?string $requested_ref = null,
		?string $selected_commit = null,
		?int $credential_generation = null
	): array {
		$request = new DeploymentRequest(
			'owner/repository',
			$credential_id,
			$is_private,
			$branch,
			'example',
			null,
			DeploymentPolicy::MANUAL,
			'webhook' === $source ? null : 1,
			50 * 1024 * 1024,
			'example/example.php',
			'gh:repo-42:11111111-1111-4111-8111-111111111111',
			selected_commit: $selected_commit,
			credential_generation: $credential_generation
		);

		return array(
			'id'                      => $id,
			'correlation_id'          => str_pad( dechex( $id ), 32, 'a', STR_PAD_LEFT ),
			'source'                  => $source,
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repo-42',
			'requested_ref'           => $requested_ref ?? $branch,
			'resolved_ref'            => null,
			'delivery_id'             => 'webhook' === $source ? 'delivery-' . $id : null,
			'delivery_digest'         => 'webhook' === $source ? str_repeat( 'd', 64 ) : null,
			'state'                   => $state->value,
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome_code,
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-11-21 10:04:00',
			'finished_at'             => $finished_at,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
	}

	/**
	 * @param array{outcome: string, checked_at: string}|null $check_evidence
	 * @param array<int, array<string, mixed>>                $attempt_rows
	 */
	private function presenter_with_evidence(
		?array $check_evidence,
		array $attempt_rows = array(),
		bool $fail_reads = false,
		int $current_generation = 0,
		?AttemptRepositoryDatabase $database = null
	): ProviderSettingsPresenter {
		$store = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$store->method( 'find' )->willReturn( $check_evidence );
		$store->method( 'current_generation' )->willReturn( $current_generation );
		$profiles = $this->createStub( PublicRepositoryLookupProfileStore::class );
		$profiles->method( 'get' )->willReturn( null );
		$database ??= new AttemptRepositoryDatabase();
		if ( array() !== $attempt_rows ) {
			$database->rows = $attempt_rows;
		}
		$database->fail_reads = $fail_reads;
		$attempts             = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-21 10:05:00', new \DateTimeZone( 'UTC' ) ),
			database_lifecycle: $this->createStub( Database::class )
		);
		return new ProviderSettingsPresenter(
			new ProviderRegistry( array( $this->provider( 'gh' ) ) ),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader(),
			$profiles,
			branch_check_evidence: $store,
			deployment_attempts: $attempts
		);
	}
}
