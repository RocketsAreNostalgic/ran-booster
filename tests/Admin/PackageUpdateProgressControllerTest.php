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
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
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
			static fn ( int $length ): string => str_repeat( "\x01", $length ),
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
			'provider returned'           => array( true, DeploymentPolicy::MANUAL, 'succeeded', true, 'Review the prior deployment in Activity before reinstalling.' ),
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
	}

	public function test_a_running_attempt_reads_no_package(): void {
		$attempt = $this->queued_attempt();
		$_POST   = $this->request_for( $attempt );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );

		$result = $this->controller( null, true, $plugins )->handle();

		self::assertArrayNotHasKey( 'can_run', $result['data']['items'][ (string) $attempt->get_id() ] );
	}

	public function test_eligibility_is_left_out_when_the_managed_package_cannot_be_matched(): void {
		$attempt = $this->queued_attempt();
		$_POST   = $this->request_for( $attempt );
		$this->settle( $attempt, 'succeeded', 'deployed' );
		$relinked = $this->managed_plugin( DeploymentPolicy::MANUAL, 'gh:R_example:22222222-2222-4222-8222-222222222222' );
		$gone     = $this->createStub( PluginRepository::class );
		$gone->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound() );

		foreach ( array( $this->controller( $relinked ), $this->controller( null, true, $gone ) ) as $controller ) {
			$result = $controller->handle();

			self::assertSame(
				array(
					'attempt_id' => $attempt->get_id(),
					'reference'  => $attempt->get_correlation_id(),
					'state'      => 'succeeded',
				),
				$result['data']['items'][ (string) $attempt->get_id() ]
			);
		}
	}

	public function test_mismatched_reference_does_not_disclose_the_attempt(): void {
		$attempt                                 = $this->queued_attempt();
		$_POST                                   = $this->request_for( $attempt );
		$_POST['attempts'][ $attempt->get_id() ] = str_repeat( 'f', 32 );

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
		$plugin = new Plugin();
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
