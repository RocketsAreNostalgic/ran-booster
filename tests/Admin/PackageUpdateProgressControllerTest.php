<?php
/**
 * Unit tests for PackageUpdateProgressController read-only HTMX progress polling and eligibility contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\{After, Before, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\Admin\{PackagePagePresenter, PackageUpdateProgressController, ProviderSettingsPresenter};
use RAN\Deployment\{DeploymentAttempt, DeploymentAttemptRepository, DeploymentPolicy, DeploymentRequest};
use RAN\{ManagedRepository, PackageSource, Plugin};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PluginNotFound, PluginRepository, ThemeRepository};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\{AssertsNoPhpWarnings, CredentialUsageDatabase, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RuntimeException;
use Throwable;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

/** Verifies HTMX progress polling authorization, validation, no-store headers, HTTP 200/286 stop codes, and settled eligibility. */
final class PackageUpdateProgressControllerTest extends TestCase {
	use AssertsNoPhpWarnings;

	private const string PLUGIN_FILE    = 'example/example.php';
	private const string ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';
	private const string RELOAD_REASON  = 'This package changed. Reload the page before reinstalling.';
	private const string NO_STORE       = 'no-store, no-cache, must-revalidate, max-age=0';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $repository;

	#[Before]
	protected function set_up_progress_state(): void {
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

	#[After]
	protected function tear_down_progress_state(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_repository_admin_allowed'], $GLOBALS['ran_booster_repository_admin_nonce_valid'], $GLOBALS['ran_booster_repository_admin_capabilities'] );
	}

	public function test_returns_200_with_oob_fragments_and_no_store_header_while_in_progress(): void {
		$attempt                 = $this->queued_attempt();
		$this->database->queries = array();

		$result = $this->poll( $attempt );

		self::assertSame( 200, $result['status'] );
		self::assertSame( self::NO_STORE, $result['headers']['Cache-Control'] ?? null );
		self::assertStringContainsString( 'data-ran-booster-progress-slot="badge-1"', $result['html'] );
		self::assertStringContainsString( 'Deployment: Queued', $result['html'] );
		self::assertStringContainsString( 'data-ran-booster-progress-slot="state-1"', $result['html'] );
		self::assertStringContainsString( 'id="ran-booster-update-label-1"', $result['html'] );
		self::assertStringContainsString( 'Reinstall queued', $result['html'] );
		self::assertStringNotContainsString( 'ran-booster-update-control-1', $result['html'] );
		self::assertStringNotContainsString( 'ran-booster-update-message-1', $result['html'] );
		self::assertSame(
			array(
				'attemptId' => (string) $attempt->get_id(),
				'state'     => 'queued',
				'settled'   => false,
			),
			$this->trigger_detail( $result )
		);
		self::assertCount( 1, $this->database->queries );

		// Unchanged every-3s tick emits empty HTML (zero button/DOM replacement) and marks unchanged: true.
		$unchanged = $this->poll( $attempt, post_overrides: array( 'previous_state' => 'queued' ) );
		self::assertSame( 200, $unchanged['status'] );
		self::assertSame( '', $unchanged['html'] );
		self::assertTrue( $this->trigger_detail( $unchanged )['unchanged'] ?? false );

		// In-progress transition (queued -> running) swaps badges and label only — never the button control.
		foreach ( $this->database->rows as $index => $row ) {
			if ( (int) $row['id'] === $attempt->get_id() ) {
				$this->database->rows[ $index ]['state'] = 'running';
			}
		}
		$running = $this->poll( $attempt, post_overrides: array( 'previous_state' => 'queued' ) );
		self::assertSame( 200, $running['status'] );
		self::assertStringContainsString( 'Reinstall in progress…', $running['html'] );
		self::assertStringNotContainsString( 'ran-booster-update-control-1', $running['html'] );
	}

	public function test_a_failed_run_the_pause_refused_is_reported_as_skipped_with_286(): void {
		$attempt = $this->queued_attempt();
		foreach ( array(
			'source_paused'  => array( 'skipped', 'hidden' ),
			'policy_blocked' => array( 'failed', 'Package reinstall failed.' ),
		) as $code => [$expected_state, $expected_html] ) {
			$this->settle( $attempt, 'failed', $code );
			$result = $this->poll( $attempt );
			self::assertSame( 286, $result['status'], $code );
			self::assertSame( $expected_state, $this->trigger_detail( $result )['state'] ?? null, $code );
			self::assertStringContainsString( $expected_html, $result['html'], $code );
		}
	}

	#[TestWith( array( false, DeploymentPolicy::MANUAL, 'failed', false, 'Restore the Git provider before reinstalling.' ), 'provider became unavailable' )]
	#[TestWith( array( true, DeploymentPolicy::DISABLED, 'succeeded', false, 'Set Updates to Manual or Automatic before reinstalling.' ), 'updates were turned off' )]
	#[TestWith( array( true, DeploymentPolicy::MANUAL, 'succeeded', true, '' ), 'provider returned' )]
	public function test_a_settled_run_returns_286_with_current_reinstall_eligibility_and_checks_stale_form_snapshot( bool $registered, DeploymentPolicy $policy, string $state, bool $can_run, string $reason ): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, $state, 'succeeded' === $state ? 'deployed' : 'preflight_failed' );
		$package = $this->managed_plugin( $policy );

		$result = $this->poll( $attempt, $package, $registered, post_overrides: array( 'ran_booster' => PackagePagePresenter::expected_package_fields( $package ) ) );
		$detail = $this->trigger_detail( $result );

		self::assertSame( 286, $result['status'] );
		self::assertSame( self::NO_STORE, $result['headers']['Cache-Control'] ?? null );
		self::assertSame( array( $state, true, true, $can_run, $reason ), array( $detail['state'], $detail['settled'], $detail['hasEligibility'], $detail['canRun'], $detail['settledReason'] ) );
		self::assertStringContainsString( 'id="ran-booster-update-control-1"', $result['html'] );
		self::assertStringContainsString( 'id="ran-booster-update-button-1"', $result['html'] );
		self::assertStringContainsString( 'hx-swap-oob="outerHTML"', $result['html'] );
		self::assertStringContainsString( 'data-update-can-run="' . ( $can_run ? '1' : '0' ) . '"', $result['html'] );
		if ( $can_run ) {
			self::assertStringContainsString( 'aria-disabled="false"', $result['html'] );
			self::assertStringNotContainsString( 'data-ran-booster-reason-tooltip', $result['html'] );
			self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall ', $result['html'] );
		} else {
			self::assertStringContainsString( 'data-ran-booster-reason-tooltip', $result['html'] );
			self::assertStringContainsString( 'aria-describedby="ran-booster-reinstall-reason-1"', $result['html'] );
			self::assertStringContainsString( esc_html( $reason ), $result['html'] );
		}

		if ( $can_run ) {
			$stale_fields                               = PackagePagePresenter::expected_package_fields( $package );
			$stale_fields['expected_deployment_policy'] = DeploymentPolicy::AUTOMATIC->value;
			$stale_result                               = $this->poll( $attempt, $package, $registered, post_overrides: array( 'ran_booster' => $stale_fields ) );
			$stale_detail                               = $this->trigger_detail( $stale_result );
			self::assertSame( array( false, self::RELOAD_REASON ), array( $stale_detail['canRun'], $stale_detail['settledReason'] ) );
		}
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

		$result = $this->poll( $attempt, null, $registered );
		$detail = $this->trigger_detail( $result );

		self::assertGreaterThan( $attempt->get_id(), $newer->get_id() );
		self::assertSame( 286, $result['status'] );
		self::assertSame( array( (string) $attempt->get_id(), 'succeeded', false, $reason ), array( $detail['attemptId'], $detail['state'], $detail['canRun'], $detail['settledReason'] ) );
	}

	public function test_a_running_attempt_reads_no_package(): void {
		$attempt = $this->queued_attempt();
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );

		$result = $this->poll( $attempt, null, true, $plugins );
		self::assertSame( 200, $result['status'] );
		self::assertArrayNotHasKey( 'canRun', $this->trigger_detail( $result ) );
	}

	public function test_a_package_that_no_longer_matches_the_row_is_never_offered_reinstall(): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		// Switching to Releases keeps the adoption token.
		$released = $this->managed_plugin( DeploymentPolicy::MANUAL );
		$released->set_source( PackageSource::RELEASE_ASSET, 2 );
		$relinked = $this->managed_plugin( DeploymentPolicy::MANUAL, 'gh:R_example:22222222-2222-4222-8222-222222222222' );

		foreach ( array(
			'released' => array( $released, null ),
			'relinked' => array( $relinked, null ),
			'gone'     => array( null, new PluginNotFound() ),
		) as $label => [$package, $exception] ) {
			$plugins = null !== $exception ? $this->throwing_plugin_repository( $exception ) : null;
			$detail  = $this->trigger_detail( $this->poll( $attempt, $package, true, $plugins ) );
			self::assertSame( array( false, self::RELOAD_REASON ), array( $detail['canRun'], $detail['settledReason'] ), $label );
		}
	}

	public function test_reinstall_fails_closed_when_eligibility_cannot_be_read(): void {
		$attempt = $this->queued_attempt();
		$this->settle( $attempt, 'succeeded', 'deployed' );
		$this->queued_attempt();

		$result = $this->poll( $attempt, null, true, $this->throwing_plugin_repository( new RuntimeException( 'unreadable' ) ) );
		$detail = $this->trigger_detail( $result );

		self::assertSame( 286, $result['status'] );
		self::assertSame( array( false, 'Could not confirm package status. Reload the page before reinstalling.' ), array( $detail['canRun'], $detail['settledReason'] ) );
	}

	public function test_mismatched_reference_or_package_type_stops_polling_with_286_without_disclosing_the_attempt(): void {
		$attempt = $this->queued_attempt();
		foreach ( array(
			'mismatched reference'    => array( 'attempts' => array( $attempt->get_id() => str_repeat( 'f', 32 ) ) ),
			'mismatched package type' => array( 'package_type' => 'theme' ),
		) as $label => $override ) {
			$result = $this->poll( $attempt, post_overrides: $override );
			self::assertSame( 286, $result['status'], $label );
			self::assertSame( '', $result['html'], $label );
			self::assertArrayNotHasKey( 'HX-Trigger-After-Swap', $result['headers'], $label );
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
			$this->assert_rejected_without_reads( array( $attempt->get_id() => $attempt->get_correlation_id() ), 403, $failure );
		}
	}

	public function test_malformed_and_oversized_requests_fail_before_storage(): void {
		foreach ( array(
			'empty'      => array(),
			'non-id'     => array( 'not-an-id' => str_repeat( 'a', 32 ) ),
			'over-limit' => array_fill_keys( range( 1, 21 ), str_repeat( 'a', 32 ) ),
		) as $label => $attempts ) {
			$this->assert_rejected_without_reads( $attempts, 400, $label );
		}

		// Invalid row_number is also rejected before storage reads.
		$this->assert_rejected_without_reads( array( 1 => str_repeat( 'a', 32 ) ), 400, 'invalid row_number', '0' );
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
					$this->assert_rejected_without_reads( array_fill_keys( array( $attempt_id ), $reference ), 400, $label );
				}

				$_POST                   = array(
					'package_type' => 'plugin',
					'row_number'   => '1',
					'attempts'     => array_fill_keys( array( (string) PHP_INT_MAX ), $reference ),
				);
				$this->database->queries = array();
				$result                  = $this->controller()->response();
				self::assertSame( 286, $result['status'] );
				self::assertSame( '', $result['html'] );
			}
		);
	}

	public function test_storage_failure_returns_one_safe_503_error_with_no_store_header(): void {
		$attempt                    = $this->queued_attempt();
		$this->database->fail_reads = true;

		$result = $this->poll( $attempt );

		self::assertSame( 503, $result['status'] );
		self::assertSame( self::NO_STORE, $result['headers']['Cache-Control'] ?? null );
		self::assertSame( 'none', $result['headers']['HX-Reswap'] ?? null );
		self::assertSame( 'Package update progress is temporarily unavailable.', $result['html'] );
		self::assertStringNotContainsString( 'database', strtolower( $result['html'] ) );
	}

	/**
	 * @param array<string, mixed> $post_overrides
	 * @return array{status: int, html: string, headers: array<string, string>}
	 */
	private function poll( DeploymentAttempt $attempt, ?Plugin $package = null, bool $registered = true, ?PluginRepository $plugins = null, array $post_overrides = array() ): array {
		$_POST = $post_overrides + array(
			'package_type' => 'plugin',
			'row_number'   => '1',
			'attempts'     => array( $attempt->get_id() => $attempt->get_correlation_id() ),
		);

		return $this->controller( $package, $registered, $plugins )->response();
	}

	/**
	 * @param array{status: int, html: string, headers: array<string, string>} $result
	 * @return array<string, mixed>
	 */
	private function trigger_detail( array $result ): array {
		$header = $result['headers']['HX-Trigger-After-Swap'] ?? '';
		self::assertNotSame( '', $header );
		$decoded = json_decode( $header, true );
		self::assertIsArray( $decoded );
		self::assertIsArray( $decoded['ran-booster:package-progress'] ?? null );

		return $decoded['ran-booster:package-progress'];
	}

	/** @param array<int|string, mixed> $attempts */
	private function assert_rejected_without_reads( array $attempts, int $expected_status, string $label, string $row_number = '1' ): void {
		$_POST                   = array(
			'package_type' => 'plugin',
			'row_number'   => $row_number,
			'attempts'     => $attempts,
		);
		$this->database->queries = array();
		$result                  = $this->controller()->response();
		self::assertSame( $expected_status, $result['status'], $label );
		self::assertSame( self::NO_STORE, $result['headers']['Cache-Control'] ?? null, $label );
		self::assertSame( 'none', $result['headers']['HX-Reswap'] ?? null, $label );
		self::assertSame( array(), $this->database->queries, $label );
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
