<?php
/**
 * Unit tests for PackageUpdateProgressController read-only progress polling and eligibility contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{PackageUpdateProgressController, ProviderSettingsPresenter};
use RAN\Deployment\{DeploymentAttempt, DeploymentAttemptRepository, DeploymentPolicy, DeploymentRequest};
use RAN\{ManagedRepository, PackageSource, Plugin};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PluginNotFound, PluginRepository, ThemeRepository};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\{CredentialUsageDatabase, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RuntimeException;
use Throwable;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

/** Verifies AJAX progress polling authorization, validation, disclosure boundaries, and settled eligibility. */
final class PackageUpdateProgressControllerTest extends TestCase {
	private const string PLUGIN_FILE    = 'example/example.php';
	private const string ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';
	private const string RELOAD_REASON  = 'This package changed. Reload the page before reinstalling.';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $repository;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST = array();
		$GLOBALS['ran_booster_repository_admin_allowed']      = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']  = true;
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array();
		$this->database                                       = new AttemptRepositoryDatabase();
		$this->repository                                     = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-07-23 00:00:00 UTC' ),
			// Distinct bytes per call, so a second admitted attempt gets its own correlation ID.
			static function ( int $length ): string {
				static $call = 0;

				return str_repeat( chr( ++$call ), $length );
			},
			$this->createStub( Database::class )
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_repository_admin_allowed'], $GLOBALS['ran_booster_repository_admin_nonce_valid'], $GLOBALS['ran_booster_repository_admin_capabilities'] );
	}

	public function test_returns_only_the_matched_attempt_state(): void {
		$attempt                 = $this->queued_attempt();
		$this->database->queries = array();

		$result = $this->poll( $attempt );

		self::assertTrue( $result['success'] );
		self::assertSame(
			array(
				(string) $attempt->get_id() => array(
					'attempt_id' => $attempt->get_id(),
					'reference'  => $attempt->get_correlation_id(),
					'state'      => 'queued',
				),
			),
			$result['data']['items']
		);
		self::assertCount( 1, $this->database->queries );
	}

	public function test_a_failed_run_the_pause_refused_is_reported_as_skipped(): void {
		$attempt = $this->queued_attempt();
		foreach ( array(
			'source_paused'  => 'skipped',
			'policy_blocked' => 'failed',
		) as $code => $expected ) {
			$this->settle( $attempt, 'failed', $code );
			self::assertSame( $expected, $this->poll( $attempt )['data']['items'][ (string) $attempt->get_id() ]['state'], $code );
		}
	}

	#[TestWith( array( false, DeploymentPolicy::MANUAL, 'failed', false, 'Restore the Git provider before reinstalling.' ), 'provider became unavailable' )]
	#[TestWith( array( true, DeploymentPolicy::DISABLED, 'succeeded', false, 'Set Updates to Manual or Automatic before reinstalling.' ), 'updates were turned off' )]
	#[TestWith( array( true, DeploymentPolicy::MANUAL, 'succeeded', true, '' ), 'provider returned' )]
	public function test_a_settled_run_reports_current_reinstall_eligibility( bool $registered, DeploymentPolicy $policy, string $state, bool $can_run, string $reason ): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, $state, 'succeeded' === $state ? 'deployed' : 'preflight_failed' );

		$item = $this->poll( $attempt, $this->managed_plugin( $policy ), $registered )['data']['items'][ (string) $attempt->get_id() ];

		self::assertSame( array( $state, $can_run, $reason, $policy->value, 'branch', self::RELOAD_REASON ), array( $item['state'], $item['can_run'], $item['settled_reason'], $item['expected']['expected_deployment_policy'], $item['expected']['expected_source'], $item['reload_reason'] ) );
	}

	#[TestWith( array( null, true, 'A reinstall is already in progress.' ), 'queued' )]
	#[TestWith( array( null, false, 'A reinstall is already in progress.' ), 'queued without a provider' )]
	#[TestWith( array( 'needs_attention', true, 'Review the prior deployment in Activity before reinstalling.' ), 'unresolved needs attention' )]
	#[TestWith( array( 'needs_attention', false, 'Restore the Git provider before reinstalling.' ), 'needs attention without provider' )]
	public function test_eligibility_follows_the_newest_attempt_while_the_polled_one_keeps_its_state( ?string $newer_state, bool $registered, string $reason ): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		$newer = $this->queued_attempt();
		if ( null !== $newer_state ) {
			$this->settle( $newer, $newer_state, 'interrupted' );
		}

		$item = $this->poll( $attempt, null, $registered )['data']['items'][ (string) $attempt->get_id() ];

		self::assertGreaterThan( $attempt->get_id(), $newer->get_id() );
		self::assertSame( array( $attempt->get_id(), $attempt->get_correlation_id(), 'succeeded', false, $reason ), array( $item['attempt_id'], $item['reference'], $item['state'], $item['can_run'], $item['settled_reason'] ) );
	}

	public function test_a_running_attempt_reads_no_package(): void {
		$attempt = $this->queued_attempt();
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );

		self::assertArrayNotHasKey( 'can_run', $this->poll( $attempt, null, true, $plugins )['data']['items'][ (string) $attempt->get_id() ] );
	}

	public function test_a_package_that_no_longer_matches_the_row_is_never_offered_reinstall(): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		// Switching to Releases keeps the adoption token.
		$released = $this->managed_plugin( DeploymentPolicy::MANUAL );
		$released->set_source( PackageSource::RELEASE_ASSET, 2 );
		$relinked = $this->managed_plugin( DeploymentPolicy::MANUAL, 'gh:R_example:22222222-2222-4222-8222-222222222222' );
		$expected = self::settled_item( $attempt, self::RELOAD_REASON );

		foreach ( array(
			'released' => array( $released, null ),
			'relinked' => array( $relinked, null ),
			'gone'     => array( null, new PluginNotFound() ),
		) as $label => [$package, $exception] ) {
			$plugins = null !== $exception ? $this->throwing_plugin_repository( $exception ) : null;
			self::assertSame( $expected, $this->poll( $attempt, $package, true, $plugins )['data']['items'][ (string) $attempt->get_id() ], $label );
		}
	}

	public function test_reinstall_fails_closed_when_eligibility_cannot_be_read(): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		$this->queued_attempt();

		$result = $this->poll( $attempt, null, true, $this->throwing_plugin_repository( new RuntimeException( 'unreadable' ) ) );

		self::assertTrue( $result['success'] );
		self::assertSame(
			self::settled_item( $attempt, 'Could not confirm package status. Reload the page before reinstalling.' ),
			$result['data']['items'][ (string) $attempt->get_id() ]
		);
	}

	public function test_mismatched_reference_or_package_type_does_not_disclose_the_attempt(): void {
		$attempt = $this->queued_attempt();
		foreach ( array(
			'mismatched reference'    => array( 'attempts' => array( $attempt->get_id() => str_repeat( 'f', 32 ) ) ),
			'mismatched package type' => array( 'package_type' => 'theme' ),
		) as $label => $override ) {
			$result = $this->poll( $attempt, post_overrides: $override );
			self::assertTrue( $result['success'], $label );
			self::assertSame( array(), $result['data']['items'], $label );
		}
	}

	public function test_authorization_and_nonce_failures_perform_no_reads(): void {
		$attempt = $this->queued_attempt();

		foreach ( array( 'authorization', 'nonce', 'capability' ) as $failure ) {
			$GLOBALS['ran_booster_repository_admin_allowed']      = 'authorization' !== $failure;
			$GLOBALS['ran_booster_repository_admin_nonce_valid']  = 'nonce' !== $failure;
			$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
				'manage_options' => 'authorization' !== $failure,
				'update_plugins' => 'capability' !== $failure,
			);
			$this->assert_rejected_without_reads(
				array(
					'package_type' => 'plugin',
					'attempts'     => array( $attempt->get_id() => $attempt->get_correlation_id() ),
				),
				403,
				$failure
			);
		}
	}

	public function test_malformed_and_oversized_requests_fail_before_storage(): void {
		foreach ( array(
			'empty'      => array(),
			'non-id'     => array( 'not-an-id' => str_repeat( 'a', 32 ) ),
			'over-limit' => array_fill_keys( range( 1, 21 ), str_repeat( 'a', 32 ) ),
		) as $label => $attempts ) {
			$this->assert_rejected_without_reads(
				array(
					'package_type' => 'plugin',
					'attempts'     => $attempts,
				),
				400,
				$label
			);
		}
	}

	public function test_overflowing_and_non_canonical_attempt_ids_fail_without_php_warnings(): void {
		$reference = str_repeat( 'a', 32 );

		self::assert_no_php_warnings(
			function () use ( $reference ): void {
				foreach ( array(
					'zero'              => '0',
					'leading zero 00'   => '00',
					'leading zero 01'   => '01',
					'leading zero 007'  => '007',
					'spaced int'        => ' 5 ',
					'plus-signed'       => '+5',
					'negative zero'     => '-0',
					'negative int'      => '-1',
					'float string'      => '1.0',
					'scientific string' => '1e2',
					'PHP_INT_MAX + 1'   => '9223372036854775808',
					'19 nines overflow' => '9999999999999999999',
				) as $label => $attempt_id ) {
					$this->assert_rejected_without_reads(
						array(
							'package_type' => 'plugin',
							'attempts'     => array_fill_keys( array( $attempt_id ), $reference ),
						),
						400,
						$label
					);
				}

				$_POST                   = array(
					'package_type' => 'plugin',
					'attempts'     => array_fill_keys( array( (string) PHP_INT_MAX ), $reference ),
				);
				$this->database->queries = array();
				$result                  = $this->controller()->handle();
				self::assertIsArray( $result );
				self::assertTrue( $result['success'] );
				self::assertSame( array(), $result['data']['items'] );
			}
		);
	}

	private static function assert_no_php_warnings( callable $callback ): void {
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert overflowing attempt IDs emit zero PHP runtime warnings even without --fail-on-warning.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			$callback();
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
	}

	public function test_storage_failure_returns_one_safe_error(): void {
		$attempt                    = $this->queued_attempt();
		$this->database->fail_reads = true;

		$result = $this->poll( $attempt );

		self::assertFalse( $result['success'] );
		self::assertSame( 503, $result['status'] );
		self::assertSame( 'Package update progress is temporarily unavailable.', $result['data']['message'] );
		self::assertStringNotContainsString( 'database', strtolower( $result['data']['message'] ) );
	}

	/**
	 * @param array<string, mixed> $post_overrides
	 * @return array<string, mixed>
	 */
	private function poll( DeploymentAttempt $attempt, ?Plugin $package = null, bool $registered = true, ?PluginRepository $plugins = null, array $post_overrides = array() ): array {
		$_POST  = $post_overrides + array(
			'package_type' => 'plugin',
			'attempts'     => array( $attempt->get_id() => $attempt->get_correlation_id() ),
		);
		$result = $this->controller( $package, $registered, $plugins )->handle();
		self::assertIsArray( $result );
		return $result;
	}

	/** @param array<string, mixed> $post */
	private function assert_rejected_without_reads( array $post, int $expected_status, string $label ): void {
		$_POST                   = $post;
		$this->database->queries = array();
		$result                  = $this->controller()->handle();
		self::assertIsArray( $result, $label );
		self::assertFalse( $result['success'], $label );
		self::assertSame( $expected_status, $result['status'], $label );
		self::assertSame( array(), $this->database->queries, $label );
	}

	/** @return array{attempt_id: int, reference: string, state: string, can_run: bool, settled_reason: string} */
	private static function settled_item( DeploymentAttempt $attempt, string $reason ): array {
		return array(
			'attempt_id'     => $attempt->get_id(),
			'reference'      => $attempt->get_correlation_id(),
			'state'          => 'succeeded',
			'can_run'        => false,
			'settled_reason' => $reason,
		);
	}

	private function throwing_plugin_repository( Throwable $exception ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( $exception );
		return $plugins;
	}

	private function queued_attempt(): DeploymentAttempt {
		$this->database->management[ self::PLUGIN_FILE ]      = self::ADOPTION_TOKEN;
		$this->database->management_rows[ self::PLUGIN_FILE ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
			'repository'             => 'owner/example',
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::MANUAL->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 7, null, self::PLUGIN_FILE, self::ADOPTION_TOKEN );

		return $this->repository->admit_manual_batch(
			array(
				array(
					'package_type'            => 'plugin',
					'provider'                => 'gh',
					'provider_repository_id'  => 'R_example',
					'requested_ref'           => 'main',
					'package_source'          => 'branch',
					'package_source_revision' => 1,
					'request'                 => $request,
				),
			)
		)['admitted'][0];
	}

	private function controller( ?Plugin $package = null, bool $registered = true, ?PluginRepository $plugins = null ): PackageUpdateProgressController {
		if ( null === $plugins ) {
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package ?? $this->managed_plugin( DeploymentPolicy::MANUAL ) );
		}
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );

		return new PackageUpdateProgressController(
			$this->repository,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter(
				new ProviderRegistry( $registered ? array( new ExternalFixtureProvider( 'gh' ) ) : array() ),
				$secrets,
				new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore()
			)
		);
	}

	private function managed_plugin( DeploymentPolicy $policy, string $adoption_token = self::ADOPTION_TOKEN ): Plugin {
		$plugin = Plugin::from_wp_array(
			self::PLUGIN_FILE,
			array( 'Network' => false ) + array_fill_keys( array( 'Name', 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_adoption_token( $adoption_token );

		return $plugin;
	}

	private function settle( DeploymentAttempt $attempt, string $state, string $outcome_code ): void {
		foreach ( $this->database->rows as $index => $row ) {
			if ( (int) $row['id'] === $attempt->get_id() ) {
				$this->database->rows[ $index ]['state']        = $state;
				$this->database->rows[ $index ]['outcome_code'] = $outcome_code;
				$this->database->rows[ $index ]['finished_at']  = '2026-07-23 00:00:01';
			}
		}
	}
}
