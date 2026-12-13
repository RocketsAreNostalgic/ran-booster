<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageUpdateProgressController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

final class PackageUpdateProgressControllerTest extends TestCase {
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
			$this->createStub( \RAN\Storage\Database::class )
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		unset(
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_capabilities']
		);
	}

	public function test_returns_only_the_matched_attempt_state(): void {
		$attempt                 = $this->queued_attempt();
		$_POST                   = $this->request_for( $attempt );
		$this->database->queries = array();

		$result = $this->controller()->handle();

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
		$_POST   = $this->request_for( $attempt );
		foreach ( array(
			'source_paused'  => 'skipped',
			'policy_blocked' => 'failed',
		) as $code => $expected ) {
			$this->settle( $attempt, 'failed', $code );

			$result = $this->controller()->handle();

			self::assertSame( $expected, $result['data']['items'][ (string) $attempt->get_id() ]['state'], $code );
		}
	}

	/** @return array<string, array{bool, DeploymentPolicy, string, bool, string}> */
	public static function eligibility_changed_during_a_run(): array {
		return array(
			'provider became unavailable' => array( false, DeploymentPolicy::MANUAL, 'failed', false, 'Restore the Git provider before reinstalling.' ),
			'updates were turned off'     => array( true, DeploymentPolicy::DISABLED, 'succeeded', false, 'Set Updates to Manual or Automatic before reinstalling.' ),
			'provider returned'           => array( true, DeploymentPolicy::MANUAL, 'succeeded', true, '' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'eligibility_changed_during_a_run' )]
	public function test_a_settled_run_reports_current_reinstall_eligibility( bool $registered, DeploymentPolicy $policy, string $state, bool $can_run, string $reason ): void {
		$attempt = $this->queued_attempt();
		$_POST   = $this->request_for( $attempt );
		$this->settle( $attempt, $state, 'succeeded' === $state ? 'deployed' : 'preflight_failed' );

		$result = $this->controller( $this->managed_plugin( $policy ), $registered )->handle();
		$item   = $result['data']['items'][ (string) $attempt->get_id() ];

		self::assertSame( $state, $item['state'] );
		self::assertSame( $can_run, $item['can_run'] );
		self::assertSame( $reason, $item['settled_reason'] );
		self::assertSame( $policy->value, $item['expected']['expected_deployment_policy'] );
		self::assertSame( 'branch', $item['expected']['expected_source'] );
		self::assertSame( 'This package changed. Reload the page before reinstalling.', $item['reload_reason'] );
	}

	/** @return array<string, array{?string, bool, string}> */
	public static function newer_attempts(): array {
		return array(
			'queued'                           => array( null, true, 'A reinstall is already in progress.' ),
			// The list puts a run in progress ahead of every other reason.
			'queued without a provider'        => array( null, false, 'A reinstall is already in progress.' ),
			'unresolved needs attention'       => array( 'needs_attention', true, 'Review the prior deployment in Activity before reinstalling.' ),
			'needs attention without provider' => array( 'needs_attention', false, 'Restore the Git provider before reinstalling.' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'newer_attempts' )]
	public function test_eligibility_follows_the_newest_attempt_while_the_polled_one_keeps_its_state( ?string $newer_state, bool $registered, string $reason ): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		$newer = $this->queued_attempt();
		if ( null !== $newer_state ) {
			$this->settle( $newer, $newer_state, 'interrupted' );
		}
		$_POST = $this->request_for( $attempt );

		$result = $this->controller( null, $registered )->handle();
		$item   = $result['data']['items'][ (string) $attempt->get_id() ];

		self::assertGreaterThan( $attempt->get_id(), $newer->get_id() );
		self::assertSame( $attempt->get_id(), $item['attempt_id'] );
		self::assertSame( $attempt->get_correlation_id(), $item['reference'] );
		self::assertSame( 'succeeded', $item['state'] );
		self::assertFalse( $item['can_run'] );
		self::assertSame( $reason, $item['settled_reason'] );
	}

	public function test_a_running_attempt_reads_no_package(): void {
		$attempt = $this->queued_attempt();
		$_POST   = $this->request_for( $attempt );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );

		$result = $this->controller( null, true, $plugins )->handle();

		self::assertArrayNotHasKey( 'can_run', $result['data']['items'][ (string) $attempt->get_id() ] );
	}

	public function test_a_package_that_no_longer_matches_the_row_is_never_offered_reinstall(): void {
		$attempt = $this->queued_attempt();
		$_POST   = $this->request_for( $attempt );
		$this->settle( $attempt, 'succeeded', 'deployed' );
		// Switching to Releases keeps the adoption token.
		$released = $this->managed_plugin( DeploymentPolicy::MANUAL );
		$released->set_source( PackageSource::RELEASE_ASSET, 2 );
		$relinked = $this->managed_plugin( DeploymentPolicy::MANUAL, 'gh:R_example:22222222-2222-4222-8222-222222222222' );
		$gone     = $this->createStub( PluginRepository::class );
		$gone->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound() );

		foreach ( array(
			'released' => $this->controller( $released ),
			'relinked' => $this->controller( $relinked ),
			'gone'     => $this->controller( null, true, $gone ),
		) as $label => $controller ) {
			$result = $controller->handle();

			self::assertSame(
				array(
					'attempt_id'     => $attempt->get_id(),
					'reference'      => $attempt->get_correlation_id(),
					'state'          => 'succeeded',
					'can_run'        => false,
					'settled_reason' => 'This package changed. Reload the page before reinstalling.',
				),
				$result['data']['items'][ (string) $attempt->get_id() ],
				$label
			);
		}
	}

	public function test_reinstall_fails_closed_when_eligibility_cannot_be_read(): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		$this->queued_attempt();
		$_POST      = $this->request_for( $attempt );
		$unreadable = $this->createStub( PluginRepository::class );
		$unreadable->method( 'booster_plugin_from_file' )->willThrowException( new \RuntimeException( 'unreadable' ) );

		$result = $this->controller( null, true, $unreadable )->handle();

		self::assertTrue( $result['success'] );
		self::assertSame(
			array(
				'attempt_id'     => $attempt->get_id(),
				'reference'      => $attempt->get_correlation_id(),
				'state'          => 'succeeded',
				'can_run'        => false,
				'settled_reason' => 'Could not confirm package status. Reload the page before reinstalling.',
			),
			$result['data']['items'][ (string) $attempt->get_id() ]
		);
	}

	public function test_mismatched_reference_does_not_disclose_the_attempt(): void {
		$attempt                                 = $this->queued_attempt();
		$_POST                                   = $this->request_for( $attempt );
		$_POST['attempts'][ $attempt->get_id() ] = str_repeat( 'f', 32 );

		$result = $this->controller()->handle();

		self::assertTrue( $result['success'] );
		self::assertSame( array(), $result['data']['items'] );
	}

	public function test_mismatched_package_type_does_not_disclose_the_attempt(): void {
		$attempt               = $this->queued_attempt();
		$_POST                 = $this->request_for( $attempt );
		$_POST['package_type'] = 'theme';

		$result = $this->controller()->handle();

		self::assertTrue( $result['success'] );
		self::assertSame( array(), $result['data']['items'] );
	}

	public function test_authorization_and_nonce_failures_perform_no_reads(): void {
		$attempt = $this->queued_attempt();
		$_POST   = $this->request_for( $attempt );

		foreach ( array( 'authorization', 'nonce', 'capability' ) as $failure ) {
			$this->database->queries                              = array();
			$GLOBALS['ran_booster_repository_admin_allowed']      = 'authorization' !== $failure;
			$GLOBALS['ran_booster_repository_admin_nonce_valid']  = 'nonce' !== $failure;
			$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
				'manage_options' => 'authorization' !== $failure,
				'update_plugins' => 'capability' !== $failure,
			);

			$result = $this->controller()->handle();

			self::assertFalse( $result['success'] );
			self::assertSame( 403, $result['status'] );
			self::assertSame( array(), $this->database->queries );
		}
	}

	public function test_malformed_and_oversized_requests_fail_before_storage(): void {
		foreach ( array(
			array(),
			array( 'not-an-id' => str_repeat( 'a', 32 ) ),
			array_fill_keys( range( 1, 21 ), str_repeat( 'a', 32 ) ),
		) as $attempts ) {
			$_POST                   = array(
				'package_type' => 'plugin',
				'attempts'     => $attempts,
			);
			$this->database->queries = array();

			$result = $this->controller()->handle();

			self::assertFalse( $result['success'] );
			self::assertSame( 400, $result['status'] );
			self::assertSame( array(), $this->database->queries );
		}
	}

	public function test_storage_failure_returns_one_safe_error(): void {
		$attempt                    = $this->queued_attempt();
		$_POST                      = $this->request_for( $attempt );
		$this->database->fail_reads = true;

		$result = $this->controller()->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 503, $result['status'] );
		self::assertSame( 'Package update progress is temporarily unavailable.', $result['data']['message'] );
		self::assertStringNotContainsString( 'database', strtolower( $result['data']['message'] ) );
	}

	private function queued_attempt(): DeploymentAttempt {
		$this->database->management['example/example.php']      = 'gh:R_example:11111111-1111-4111-8111-111111111111';
		$this->database->management_rows['example/example.php'] = array(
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
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			7,
			null,
			'example/example.php',
			'gh:R_example:11111111-1111-4111-8111-111111111111'
		);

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
		$secrets = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );

		return new PackageUpdateProgressController(
			$this->repository,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter(
				new ProviderRegistry( $registered ? array( new ExternalFixtureProvider( 'gh' ) ) : array() ),
				$secrets,
				new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
				new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
			)
		);
	}

	private function managed_plugin( DeploymentPolicy $policy, string $adoption_token = 'gh:R_example:11111111-1111-4111-8111-111111111111' ): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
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

	/** @return array{package_type: string, attempts: array<int, string>} */
	private function request_for( DeploymentAttempt $attempt ): array {
		return array(
			'package_type' => 'plugin',
			'attempts'     => array( $attempt->get_id() => $attempt->get_correlation_id() ),
		);
	}
}
