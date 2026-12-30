<?php
/**
 * Tests bulk plugin activation, deployment-policy, and update-queue execution.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPPluginDependencies.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\BulkPackageAction;
use RAN\Admin\BulkPackageActionFailure;
use RAN\Admin\BulkPackageActionService;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SiteKeyStore;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use SensitiveParameter;
use WP_Error;

final class BulkPackageActionServiceTest extends TestCase {

	use AssertsExceptions;
	use TempDirectoryTrait;

	/** @var array<string, string> */
	private static array $package_tokens = array();

	private WordPressUpdaterLock $updater_lock;

	#[Before]
	protected function set_up(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite']         = false;
		$GLOBALS['ran_booster_bulk_active_plugins']                      = array();
		$GLOBALS['ran_booster_bulk_activation_results']                  = array();
		$GLOBALS['ran_booster_bulk_activation_redirects']                = array();
		$GLOBALS['ran_booster_bulk_activation_errors_with_active_state'] = array();
		$GLOBALS['ran_booster_bulk_deactivation_failures']               = array();
		$GLOBALS['ran_booster_bulk_dependency_initializations']          = 0;
		$GLOBALS['ran_booster_bulk_plugins_with_active_dependents']      = array();
		$GLOBALS['ran_booster_repository_admin_capabilities']            = array();
		$GLOBALS['ran_booster_recheck_deleted']                          = array();
		$GLOBALS['ran_booster_recheck_set']                              = array();
		$GLOBALS['ran_booster_recheck_transients']                       = array();
		unset(
			$GLOBALS['ran_booster_recheck_failure'],
			$GLOBALS['ran_booster_recheck_read_failure'],
			$GLOBALS['ran_booster_recheck_write_failure'],
			$GLOBALS['ran_booster_recheck_write_result']
		);

		$this->updater_lock = $this->createStub( WordPressUpdaterLock::class );
		$this->updater_lock->method( 'acquire' )->willReturn( 'bulk-fixture-lock' );
		$this->updater_lock->method( 'release' )->willReturn( true );
	}

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_bulk_active_plugins'],
			$GLOBALS['ran_booster_bulk_activation_results'],
			$GLOBALS['ran_booster_bulk_activation_redirects'],
			$GLOBALS['ran_booster_bulk_activation_errors_with_active_state'],
			$GLOBALS['ran_booster_bulk_deactivation_failures'],
			$GLOBALS['ran_booster_bulk_dependency_initializations'],
			$GLOBALS['ran_booster_bulk_plugins_with_active_dependents'],
			$GLOBALS['ran_booster_repository_admin_capabilities'],
			$GLOBALS['ran_booster_recheck_deleted'],
			$GLOBALS['ran_booster_recheck_set'],
			$GLOBALS['ran_booster_recheck_transients'],
			$GLOBALS['ran_booster_recheck_failure'],
			$GLOBALS['ran_booster_recheck_read_failure'],
			$GLOBALS['ran_booster_recheck_write_failure'],
			$GLOBALS['ran_booster_recheck_write_result']
		);
	}

	public function test_activation_changes_eligible_plugins_honors_live_state_and_reports_safe_partial_results(): void {
		$plugins                                    = self::fixture_plugins( 'already/already.php', 'broken/broken.php', 'enable/enable.php', 'throws/throws.php', 'noisy/noisy.php' );
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'already/already.php' );
		$GLOBALS['ran_booster_bulk_activation_results']['broken/broken.php'] = new WP_Error( 'plugin_error', 'Secret-bearing fixture error.' );
		$GLOBALS['ran_booster_bulk_activation_results']['throws/throws.php'] = new RuntimeException( 'Secret-bearing fixture exception.' );
		$GLOBALS['ran_booster_bulk_activation_results']['noisy/noisy.php']   = new WP_Error( 'unexpected_output', 'Secret-bearing fixture output.' );
		$GLOBALS['ran_booster_bulk_activation_errors_with_active_state']     = array( 'noisy/noisy.php' );

		$result = $this->service( $plugins )->execute(
			self::bulk_action(
				BulkPackageAction::ACTIVATE_PLUGINS,
				array( 'enable/enable.php', 'already/already.php', 'broken/broken.php', 'stale/stale.php', 'throws/throws.php', 'noisy/noisy.php' )
			)
		);

		self::assertSame( 2, $result->changed );
		self::assertSame( 1, $result->unchanged );
		self::assertSame(
			array(
				'activation_failed' => 2,
				'stale'             => 1,
			),
			$result->skipped_by_reason
		);
		self::assertContains( 'enable/enable.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		self::assertContains( 'noisy/noisy.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		self::assertStringContainsString( 'plugins.php?error=true&plugin=enable%2Fenable.php', $GLOBALS['ran_booster_bulk_activation_redirects']['enable/enable.php'] );
		self::assertSame( DeploymentPolicy::MANUAL, $plugins->packages['enable/enable.php']->get_deployment_policy() );
	}

	/** @return iterable<string, array{string, string, bool}> */
	public static function meta_capability_skip_cases(): iterable {
		yield 'activate without activate_plugin' => array( BulkPackageAction::ACTIVATE_PLUGINS, 'activate_plugin', false );
		yield 'deactivate without deactivate_plugin' => array( BulkPackageAction::DEACTIVATE_PLUGINS, 'deactivate_plugin', true );
	}

	#[DataProvider( 'meta_capability_skip_cases' )]
	public function test_activation_and_deactivation_skip_a_plugin_without_its_exact_meta_capability(
		string $operation,
		string $capability,
		bool $initially_active
	): void {
		$plugins = self::fixture_plugins( 'denied/denied.php' );
		if ( $initially_active ) {
			$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'denied/denied.php' );
		}
		$GLOBALS['ran_booster_repository_admin_capabilities'][ $capability ] = false;

		$result = $this->service( $plugins )->execute( self::bulk_action( $operation, array( 'denied/denied.php' ) ) );

		self::assertSame( 0, $result->changed );
		self::assertSame( array( 'permission' => 1 ), $result->skipped_by_reason );
		if ( $initially_active ) {
			self::assertContains( 'denied/denied.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		} else {
			self::assertNotContains( 'denied/denied.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		}
	}

	public function test_deactivation_protects_booster_dependents_and_verifies_the_word_press_postcondition(): void {
		$plugins                                    = self::fixture_plugins( 'active/active.php', 'already/already.php', 'required/required.php', 'resistant/resistant.php' );
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'active/active.php', 'ran-booster/ran-booster.php', 'required/required.php', 'resistant/resistant.php' );
		$GLOBALS['ran_booster_bulk_deactivation_failures']          = array( 'resistant/resistant.php' );
		$GLOBALS['ran_booster_bulk_plugins_with_active_dependents'] = array( 'required/required.php' );

		$result = $this->service( $plugins )->execute(
			self::bulk_action(
				BulkPackageAction::DEACTIVATE_PLUGINS,
				array( 'active/active.php', 'already/already.php', 'ran-booster/ran-booster.php', 'required/required.php', 'resistant/resistant.php' )
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( 1, $result->unchanged );
		self::assertSame(
			array(
				'active_dependents'   => 1,
				'deactivation_failed' => 1,
				'self_deactivation'   => 1,
			),
			$result->skipped_by_reason
		);
		self::assertNotContains( 'active/active.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		self::assertContains( 'ran-booster/ran-booster.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		self::assertContains( 'required/required.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		self::assertSame( 1, $GLOBALS['ran_booster_bulk_dependency_initializations'] );
	}

	public function test_unavailable_provider_allows_disabled_policy_and_plugin_activation_while_preserving_snapshot_shape(): void {
		$plugins = self::plugins( self::package( 'example/example.php', 'missing-provider' ) );

		$disabled = $this->service( $plugins )->execute( self::bulk_action( 'policy-disabled', array( 'example/example.php' ) ) );
		self::assertSame( 1, $disabled->changed );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->policy );
		self::assertSame( 'missing-provider', $plugins->snapshots[0]['provider'] );
		self::assertSame(
			array( 'package', 'repository', 'branch', 'deployment_policy', 'provider', 'provider_repository_id', 'private', 'credential_id', 'subdirectory', 'source', 'source_revision', 'adoption_token' ),
			array_keys( $plugins->snapshots[0] )
		);

		foreach ( array(
			array( BulkPackageAction::ACTIVATE_PLUGINS, true ),
			array( BulkPackageAction::DEACTIVATE_PLUGINS, false ),
		) as [ $operation, $expect_active ] ) {
			$result = $this->service( $plugins )->execute( self::bulk_action( $operation, array( 'example/example.php' ) ) );
			self::assertSame( 1, $result->changed, $operation );
			self::assertSame( array(), $result->skipped_by_reason, $operation );
			if ( $expect_active ) {
				self::assertContains( 'example/example.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
			} else {
				self::assertNotContains( 'example/example.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
			}
		}
	}

	/** @return iterable<string, array{string, bool, ?DeploymentPolicy}> */
	public static function unavailable_provider_policy_cases(): iterable {
		yield 'manual updates eligible and skips missing' => array( 'policy-manual', true, DeploymentPolicy::MANUAL );
		yield 'automatic updates eligible and skips missing' => array( 'policy-automatic', true, DeploymentPolicy::AUTOMATIC );
		yield 'manual skips without writing when all unavailable' => array( 'policy-manual', false, null );
	}

	#[DataProvider( 'unavailable_provider_policy_cases' )]
	public function test_enabled_policies_skip_unavailable_providers_without_blocking_eligible_or_writing_empty_batches(
		string $operation,
		bool $include_eligible,
		?DeploymentPolicy $expected_policy
	): void {
		$missing  = self::package(
			'missing/missing.php',
			'missing-provider',
			source: $include_eligible ? null : PackageSource::RELEASE_ASSET,
			policy: $include_eligible ? null : DeploymentPolicy::DISABLED
		);
		$packages = $include_eligible
			? array( self::package( 'eligible/eligible.php', source: PackageSource::RELEASE_ASSET ), $missing )
			: array( $missing );
		$ids      = $include_eligible ? array( 'eligible/eligible.php', 'missing/missing.php' ) : array( 'missing/missing.php' );
		$plugins  = self::plugins( ...$packages );

		$result = $this->service( $plugins, true )->execute( self::bulk_action( $operation, $ids ) );

		self::assertSame( count( $ids ), $result->selected, $operation );
		self::assertSame( $include_eligible ? 1 : 0, $result->changed, $operation );
		self::assertSame( 0, $result->unchanged, $operation );
		self::assertSame( array( 'provider_unavailable' => 1 ), $result->skipped_by_reason, $operation );
		self::assertSame( $expected_policy, $plugins->policy, $operation );
		if ( $include_eligible ) {
			self::assertCount( 1, $plugins->snapshots, $operation );
			self::assertSame( 'eligible/eligible.php', $plugins->snapshots[0]['package'], $operation );
		} else {
			self::assertSame( array(), $plugins->snapshots );
			self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		}
	}

	public function test_policy_readiness_refuses_missing_credentials_and_webhooks_while_allowing_release_automatic(): void {
		$plugins = self::plugins( self::package( 'example/example.php', is_private: true, credential_id: 'missing-profile' ) );
		$this->assert_bulk_failure(
			fn () => $this->service( $plugins, true )->execute( self::bulk_action( 'policy-manual', array( 'example/example.php' ) ) ),
			'credential_unavailable'
		);
		self::assertSame( array(), $plugins->snapshots );

		$public_plugins = self::plugins( self::package( 'public/public.php' ) );
		$this->assert_bulk_failure(
			fn () => $this->service( $public_plugins, true )->execute( self::bulk_action( 'policy-automatic', array( 'public/public.php' ) ) ),
			'webhook_unavailable'
		);

		$release_plugins = self::plugins( self::package( 'release/release.php', source: PackageSource::RELEASE_ASSET ) );
		$release_result  = $this->service( $release_plugins, true )->execute( self::bulk_action( 'policy-automatic', array( 'release/release.php' ) ) );
		self::assertSame( 1, $release_result->changed );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $release_plugins->policy );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $release_plugins->snapshots[0]['source'] );
	}

	/**
	 * @return iterable<string, array{
	 *     callable(): list<AbstractPackage>,
	 *     list<string>,
	 *     bool,
	 *     ?array{queued: int, busy: int, runner_status: string},
	 *     int,
	 *     string,
	 *     array<string, int>,
	 *     ?string
	 * }>
	 */
	public static function queue_update_cases(): iterable {
		yield 'admits eligible and reports busy, disabled, and missing provider' => array(
			static fn (): array => array(
				self::package( 'disabled/disabled.php', policy: DeploymentPolicy::DISABLED ),
				self::package( 'eligible/eligible.php' ),
				self::package( 'missing/missing.php', 'missing-provider' ),
			),
			array( 'eligible/eligible.php', 'disabled/disabled.php', 'missing/missing.php' ),
			true,
			array(
				'queued'        => 0,
				'busy'          => 1,
				'runner_status' => 'not_required',
			),
			0,
			'not_required',
			array(
				'busy'                 => 1,
				'disabled'             => 1,
				'provider_unavailable' => 1,
			),
			'eligible',
		);
		yield 'does not admit when every selection is ineligible' => array(
			static fn (): array => array(
				self::package( 'disabled/disabled.php', policy: DeploymentPolicy::DISABLED ),
				self::package( 'missing/missing.php', 'missing-provider' ),
			),
			array( 'disabled/disabled.php', 'missing/missing.php' ),
			true,
			null,
			0,
			'not_required',
			array(
				'disabled'             => 1,
				'provider_unavailable' => 1,
			),
			null,
		);
		yield 'skips release-managed packages without provider or credential work' => array(
			static fn (): array => array(
				self::package( 'release/release.php', 'missing-provider', true, 'missing-profile', PackageSource::RELEASE_ASSET ),
			),
			array( 'release/release.php' ),
			false,
			null,
			0,
			'not_required',
			array( 'release_source' => 1 ),
			null,
		);
		yield 'skips booster self-selection without blocking eligible packages' => array(
			static fn (): array => array( self::package( 'eligible/eligible.php' ) ),
			array( 'ran-booster/ran-booster.php', 'eligible/eligible.php' ),
			true,
			null,
			1,
			'scheduled',
			array( 'self_update' => 1 ),
			'eligible',
		);
		yield 'skips listed booster extension selection without blocking eligible packages' => array(
			static fn (): array => array( self::package( 'eligible/eligible.php' ) ),
			array( 'ran-booster-bitbucket/ran-booster-bitbucket.php', 'RAN-Booster-WP-Pusher-Migrator/other.php', 'eligible/eligible.php' ),
			true,
			null,
			1,
			'scheduled',
			array( 'self_update' => 2 ),
			'eligible',
		);
	}

	/**
	 * @param callable(): list<AbstractPackage>                     $make_packages
	 * @param list<string>                                          $identifiers
	 * @param ?array{queued: int, busy: int, runner_status: string} $coordinator_result
	 * @param array<string, int>                                    $expected_skips
	 */
	#[DataProvider( 'queue_update_cases' )]
	public function test_queue_updates_admit_eligible_packages_and_report_skip_reasons(
		callable $make_packages,
		array $identifiers,
		bool $register_provider,
		?array $coordinator_result,
		int $expected_queued,
		string $expected_runner_status,
		array $expected_skips,
		?string $expected_target_slug
	): void {
		$plugins     = self::plugins( ...$make_packages() );
		$coordinator = $this->make_coordinator( $coordinator_result );

		$result = $this->service( $plugins, $register_provider, $coordinator )->execute( self::bulk_action( 'queue-update', $identifiers ) );

		self::assertSame( $expected_queued, $result->queued );
		self::assertSame( $expected_runner_status, $result->runner_status );
		self::assertSame( $expected_skips, $result->skipped_by_reason );
		if ( null === $expected_target_slug ) {
			self::assertSame( array(), $coordinator->targets );
		} else {
			self::assertCount( 1, $coordinator->targets );
			self::assertSame( $expected_target_slug, $coordinator->targets[0]['request']->package_slug );
			self::assertSame( 'manual', $coordinator->targets[0]['request']->deployment_policy->value );
		}
	}

	/** @return iterable<string, array{string, string, list<string>, string}> */
	public static function invalid_request_cases(): iterable {
		foreach ( BulkPackageAction::plugin_activation_operations() as $operation ) {
			yield 'theme ' . $operation => array( 'theme', $operation, array( 'example-theme' ), 'Choose a valid bulk action.' );
		}
		yield 'duplicate identifiers' => array( 'plugin', BulkPackageAction::QUEUE_UPDATE, array( 'example/example.php', 'example/example.php' ), 'The bulk package selection contains duplicates.' );
		yield 'leading whitespace plugin' => array( 'plugin', 'queue-update', array( ' example/example.php' ), 'The bulk package selection is invalid.' );
		yield 'double slash plugin' => array( 'plugin', 'queue-update', array( 'example//example.php' ), 'The bulk package selection is invalid.' );
		yield 'parent traversal plugin' => array( 'plugin', 'queue-update', array( 'example/../example.php' ), 'The bulk package selection is invalid.' );
		yield 'non-php plugin' => array( 'plugin', 'queue-update', array( 'example/example.zip' ), 'The bulk package selection is invalid.' );
		yield 'nested theme' => array( 'theme', 'queue-update', array( 'example/theme' ), 'The bulk package selection is invalid.' );
		yield 'unknown package type' => array( 'package', 'queue-update', array( 'example' ), 'The bulk package type is invalid.' );
	}

	/** @param list<string> $identifiers */
	#[DataProvider( 'invalid_request_cases' )]
	public function test_invalid_bulk_requests_are_rejected( string $package_type, string $operation, array $identifiers, string $expected_message ): void {
		self::assert_throws_exact(
			InvalidArgumentException::class,
			static fn (): BulkPackageAction => self::bulk_action( $operation, $identifiers, $package_type ),
			expected_message: $expected_message
		);
	}

	/** @return iterable<string, array{string, int}> */
	public static function selection_limit_cases(): iterable {
		yield 'queue-update' => array( BulkPackageAction::QUEUE_UPDATE, 20 );
		yield 'policy-disabled' => array( BulkPackageAction::POLICY_DISABLED, 20 );
		foreach ( BulkPackageAction::plugin_activation_operations() as $operation ) {
			yield $operation => array( $operation, 200 );
		}
	}

	#[DataProvider( 'selection_limit_cases' )]
	public function test_requests_enforce_per_action_selection_limits( string $operation, int $limit ): void {
		$accepted = array_map( static fn ( int $index ): string => "package-$index/package-$index.php", range( 1, $limit ) );
		$rejected = array_map( static fn ( int $index ): string => "package-$index/package-$index.php", range( 1, $limit + 1 ) );

		self::assertCount( $limit, self::bulk_action( $operation, $accepted )->identifiers );
		self::assert_throws_exact(
			InvalidArgumentException::class,
			static fn (): BulkPackageAction => self::bulk_action( $operation, $rejected ),
			expected_message: 'Select a supported number of managed packages.'
		);
	}

	public function test_bracket_safe_form_transport_validates_token_keys_and_refuses_stale_lifetimes(): void {
		$token = 'fixture:R_example:11111111-1111-4111-8111-111111111111';
		foreach ( array(
			'plugin' => 'example/a[b].php',
			'theme'  => 'a[b]',
		) as $type => $identifier ) {
			$action = $this->parsed_form_action(
				$type,
				$identifier,
				array(
					'ran_booster[adoption_tokens][' . hash( 'sha256', $identifier ) . ']' => $token,
					'ran_booster[adoption_tokens][' . hash( 'sha256', 'unselected' ) . ']' => 'unselected-value',
				)
			);
			self::assertSame( array( $identifier ), $action->identifiers, $type );
			self::assertSame( array( $identifier => $token ), $action->adoption_tokens, $type );
		}

		$identifier = 'example/a[b].php';
		foreach ( array(
			'missing'   => array(),
			'wrong key' => array( 'ran_booster[adoption_tokens][' . hash( 'sha256', 'other/other.php' ) . ']' => $token ),
			'raw key'   => array( 'ran_booster[adoption_tokens][' . $identifier . ']' => $token ),
			'nested'    => array( 'ran_booster[adoption_tokens][' . hash( 'sha256', $identifier ) . '][injected]' => $token ),
		) as $case => $fields ) {
			self::assert_throws_exact(
				InvalidArgumentException::class,
				fn (): BulkPackageAction => $this->parsed_form_action( 'plugin', $identifier, $fields ),
				failure_message: $case,
				expected_message: 'Refresh the managed package selection.'
			);
		}

		$plugins = self::fixture_plugins( $identifier );
		$stale   = 'fixture:R_example:22222222-2222-4222-8222-222222222222';
		$action  = $this->parsed_form_action( 'plugin', $identifier, array( 'ran_booster[adoption_tokens][' . hash( 'sha256', $identifier ) . ']' => $stale ) );
		$this->assert_bulk_failure( fn () => $this->service( $plugins )->execute( $action ), 'stale' );
		self::assertSame( array(), $plugins->snapshots );
		self::assertNull( $plugins->policy );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_queue_update_skips_working_copy_packages_without_queuing_attempts(): void {
		$root = $this->make_temp_dir( 'ran-booster-bulk-wc-' );
		self::make_dir( $root . '/working/.git' );
		self::make_dir( $root . '/clean' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR for working-copy probe test.
		define( 'WP_PLUGIN_DIR', $root );

		$plugins = self::fixture_plugins( 'working/working.php', 'clean/clean.php' );
		$coord   = $this->make_coordinator();

		$result = $this->service( $plugins, true, $coord )->execute(
			self::bulk_action( 'queue-update', array( 'working/working.php', 'clean/clean.php' ) )
		);

		self::assertSame( 1, $result->queued );
		self::assertSame( array( 'working_copy' => 1 ), $result->skipped_by_reason );
		self::assertCount( 1, $coord->targets );
		self::assertSame( 'clean', $coord->targets[0]['request']->package_slug );
	}

	public function test_mutating_actions_use_the_updater_lock_while_queued_updates_do_not(): void {
		$plugins     = self::fixture_plugins( 'policy/policy.php', 'active/active.php', 'queue/queue.php' );
		$coordinator = $this->make_coordinator();
		$lock        = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::exactly( 2 ) )->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->expects( self::exactly( 2 ) )->method( 'release' )->with( 'bulk-lock' )->willReturn( true );
		$this->updater_lock = $lock;
		$service            = $this->service( $plugins, true, $coordinator );

		self::assertSame( '', $service->execute( self::bulk_action( 'policy-disabled', array( 'policy/policy.php' ) ) )->error_code );
		self::assertSame( '', $service->execute( self::bulk_action( BulkPackageAction::ACTIVATE_PLUGINS, array( 'active/active.php' ) ) )->error_code );
		self::assertSame( 1, $service->execute( self::bulk_action( BulkPackageAction::QUEUE_UPDATE, array( 'queue/queue.php' ) ) )->queued );
		self::assertCount( 1, $coordinator->targets );
	}

	/** @return iterable<string, array{bool, int}> */
	public static function updater_lock_failure_cases(): iterable {
		yield 'acquire contention blocks mutation' => array( true, 0 );
		yield 'release failure reports unavailable after mutation' => array( false, 1 );
	}

	#[DataProvider( 'updater_lock_failure_cases' )]
	public function test_updater_lock_failures_report_unavailable( bool $acquire_throws, int $expected_snapshots ): void {
		$plugins = self::fixture_plugins( 'policy/policy.php' );
		$lock    = $this->createMock( WordPressUpdaterLock::class );
		if ( $acquire_throws ) {
			$lock->expects( self::once() )->method( 'acquire' )->willThrowException( new RuntimeException( 'busy' ) );
			$lock->expects( self::never() )->method( 'release' );
		} else {
			$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'bulk-lock' );
			$lock->expects( self::once() )->method( 'release' )->with( 'bulk-lock' )->willReturn( false );
		}
		$this->updater_lock = $lock;

		$result = $this->service( $plugins )->execute( self::bulk_action( 'policy-disabled', array( 'policy/policy.php' ) ) );

		self::assertSame( 'unavailable', $result->error_code );
		self::assertCount( $expected_snapshots, $plugins->snapshots );
	}

	/** @return iterable<string, array{DeploymentPolicy, string}> */
	public static function release_cache_reset_cases(): iterable {
		yield 'disabled to automatic' => array( DeploymentPolicy::DISABLED, 'policy-automatic' );
		yield 'manual to disabled' => array( DeploymentPolicy::MANUAL, 'policy-disabled' );
		yield 'automatic to disabled' => array( DeploymentPolicy::AUTOMATIC, 'policy-disabled' );
	}

	#[DataProvider( 'release_cache_reset_cases' )]
	public function test_release_policy_transition_resets_the_update_cache_once( DeploymentPolicy $before, string $bulk_action ): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'checked'  => array(
				'release/release.php'     => '1.0.0',
				'other/other.php'         => '1.0.0',
				'unrelated/unrelated.php' => '2.0.0',
			),
			'response' => array(
				'release/release.php'     => (object) array( 'new_version' => '1.1.0' ),
				'other/other.php'         => (object) array( 'new_version' => '1.2.0' ),
				'unrelated/unrelated.php' => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		$plugins = self::plugins(
			self::package( 'release/release.php', source: PackageSource::RELEASE_ASSET, policy: $before ),
			self::package( 'other/other.php', source: PackageSource::RELEASE_ASSET, policy: $before )
		);

		$this->service( $plugins, true )->execute( self::bulk_action( $bulk_action, array( 'release/release.php', 'other/other.php' ) ) );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'] );
		$stored = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertArrayNotHasKey( 'release/release.php', $stored->response );
		self::assertArrayNotHasKey( 'other/other.php', $stored->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $stored->response );
		self::assertSame( '1.0.0', $stored->checked['release/release.php'] );
	}

	/** @return iterable<string, array{PackageSource, DeploymentPolicy, string, ?int}> */
	public static function no_recheck_cases(): iterable {
		yield 'disabling a branch package' => array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, 'policy-disabled', null );
		yield 'disabled to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, 'policy-disabled', null );
		yield 'manual to automatic' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, 'policy-automatic', null );
		yield 'enabling a branch package' => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, 'policy-manual', null );
		yield 'unchanged release enable' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, 'policy-manual', 0 );
		yield 'unchanged release disable' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, 'policy-disabled', 0 );
	}

	#[DataProvider( 'no_recheck_cases' )]
	public function test_other_or_unchanged_policy_changes_do_not_touch_the_update_cache(
		PackageSource $source,
		DeploymentPolicy $before,
		string $bulk_action,
		?int $changed_override
	): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'response' => array( 'release/release.php' => (object) array( 'new_version' => '1.1.0' ) ),
		);
		$plugins = self::plugins_with_changed( $changed_override, self::package( 'release/release.php', source: $source, policy: $before ) );

		$this->service( $plugins, true )->execute( self::bulk_action( $bulk_action, array( 'release/release.php' ) ) );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_set'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_failed_release_cache_reset_does_not_block_policy_change(): void {
		$GLOBALS['ran_booster_recheck_failure'] = true;
		foreach ( array(
			array( DeploymentPolicy::MANUAL, 'policy-disabled', DeploymentPolicy::DISABLED ),
			array( DeploymentPolicy::DISABLED, 'policy-manual', DeploymentPolicy::MANUAL ),
		) as [ $before, $bulk_action, $expected ] ) {
			$plugins = self::plugins( self::package( 'release/release.php', source: PackageSource::RELEASE_ASSET, policy: $before ) );
			$result  = $this->service( $plugins, true )->execute( self::bulk_action( $bulk_action, array( 'release/release.php' ) ) );
			self::assertSame( 1, $result->changed, $bulk_action );
			self::assertSame( $expected, $plugins->policy, $bulk_action );
		}
	}

	public function test_bulk_credential_readiness_never_requests_credential_material(): void {
		$identifiers = array( 'private-explicit/private-explicit.php', 'private-default/private-default.php', 'public-explicit/public-explicit.php', 'public-anon/public-anon.php' );
		$plugins     = self::plugins(
			self::package( 'private-explicit/private-explicit.php', is_private: true, credential_id: 'stored-id' ),
			self::package( 'private-default/private-default.php', is_private: true, credential_id: '' ),
			self::package( 'public-explicit/public-explicit.php', is_private: false, credential_id: 'stored-id' ),
			self::package( 'public-anon/public-anon.php', is_private: false, credential_id: '' )
		);

		$observed_calls = array();
		$secrets        = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$secrets->expects( self::exactly( 6 ) )
			->method( 'has_available_credential' )
			->willReturnCallback(
				static function ( ProviderCode|string $provider, ?string $id = null ) use ( &$observed_calls ): bool {
					$observed_calls[] = array( $provider instanceof ProviderCode ? $provider->value : $provider, $id );
					return true;
				}
			);
		$coordinator = $this->make_coordinator(
			array(
				'queued'        => 4,
				'busy'          => 0,
				'runner_status' => 'scheduled',
			)
		);
		$service     = $this->service( $plugins, true, $coordinator, $secrets );

		self::assertSame( 4, $service->execute( self::bulk_action( 'policy-manual', $identifiers ) )->changed );
		self::assertSame( 4, $service->execute( self::bulk_action( 'queue-update', $identifiers ) )->queued );
		self::assertCount( 4, $coordinator->targets );
		self::assertSame(
			array(
				array( 'fixture', null ),
				array( 'fixture', 'stored-id' ),
				array( 'fixture', 'stored-id' ),
				array( 'fixture', null ),
				array( 'fixture', 'stored-id' ),
				array( 'fixture', 'stored-id' ),
			),
			$observed_calls
		);

		$missing_secrets = $this->createMock( SecretsFile::class );
		$missing_secrets->expects( self::never() )->method( 'credential_material' );
		$missing_secrets->expects( self::exactly( 2 ) )->method( 'has_available_credential' )->willReturn( false );
		$missing_service = $this->service( $plugins, true, $this->make_coordinator(), $missing_secrets );

		$this->assert_unavailable_credential( $missing_service, 'private-default/private-default.php' );
		self::assertSame(
			array( 'credential_unavailable' => 1 ),
			$missing_service->execute( self::bulk_action( 'queue-update', array( 'private-default/private-default.php' ) ) )->skipped_by_reason
		);
	}

	public function test_bulk_credential_readiness_preserves_stored_default_constant_and_policy_drift_cases(): void {
		$path       = $this->make_temp_dir( 'ran-booster-bulk-credentials-' ) . '/ran-booster-store.json';
		$inner_keys = new InMemorySiteKeyStore( $path );
		$key_loads  = 0;
		$spy_keys   = new class( $inner_keys, $key_loads ) extends SiteKeyStore {
			public function __construct(
				private InMemorySiteKeyStore $inner,
				private int &$loads
			) {
			}

			public function load( bool $repair_autoload = true ): ?string {
				++$this->loads;
				return $this->inner->load( $repair_autoload );
			}

			public function load_or_create(): array {
				return $this->inner->load_or_create();
			}

			public function delete_exact( #[SensitiveParameter] string $key ): bool {
				return $this->inner->delete_exact( $key );
			}
		};

		try {
			$policies = new ProviderSecretPolicyCatalog();
			$policies->register( ProviderCode::parse( 'fixture' ), self::bulk_credential_policy(), null );
			$codec        = new EncryptedSecretsEnvelopeCodec();
			$plugins      = self::plugins(
				self::package( 'default/default.php', is_private: true, credential_id: '' ),
				self::package( 'constant/constant.php', is_private: true, credential_id: SecretsFile::CONSTANT_PROFILE ),
				self::package( 'stored/stored.php', is_private: true, credential_id: 'stored-one' ),
				self::package( 'expired/expired.php', is_private: true, credential_id: 'expired-one' ),
				self::package( 'missing/missing.php', is_private: true, credential_id: 'missing-one' )
			);
			$make_service = fn ( array $constants = array(), ?ProviderSecretPolicyCatalog $override_policies = null ): BulkPackageActionService => $this->service(
				$plugins,
				true,
				$this->make_coordinator(),
				new SecretsFile( $path, $constants, $override_policies ?? $policies, $spy_keys, $codec )
			);
			$run_manual   = static fn ( array $constants, ?ProviderSecretPolicyCatalog $override_policies, string ...$ids ): int => $make_service( $constants, $override_policies )->execute( self::bulk_action( 'policy-manual', array_values( $ids ) ) )->changed;
			$constant     = array( 'RAN_BOOSTER_FIXTURE_TOKEN' => 'synth-' . str_repeat( 'c', 12 ) );

			$this->assert_unavailable_credential( $make_service(), 'default/default.php' );

			$key_loads = 0;
			self::assertSame( 2, $run_manual( $constant, null, 'constant/constant.php', 'default/default.php' ) );
			self::assertSame( 0, $key_loads );

			$seed_secrets    = new SecretsFile( $path, array(), $policies, $inner_keys, $codec );
			$save_credential = static function ( string $id, string $label, string $secret, array $extra = array() ) use ( $seed_secrets ): void {
				$seed_secrets->save_credential(
					'fixture',
					$id,
					array(
						'label'         => $label,
						'kind'          => 'api-key',
						'configuration' => array( 'tenant' => 'fixture' ),
					) + $extra,
					$secret
				);
			};
			$save_credential( 'stored-one', 'Stored one', 'synth-' . str_repeat( '1', 12 ) );
			$save_credential(
				'expired-one',
				'Expired one',
				'synth-' . str_repeat( 'e', 12 ),
				array(
					'self_destruct' => true,
					'destroy_on'    => '2020-01-01',
				)
			);

			self::assertSame( 1, $run_manual( array(), null, 'stored/stored.php' ) );
			$key_loads = 0;
			$this->assert_unavailable_credential( $make_service(), 'default/default.php' );
			self::assertSame( 0, $key_loads );

			foreach ( array( 'missing/missing.php', 'expired/expired.php' ) as $unavailable_id ) {
				$this->assert_unavailable_credential( $make_service(), $unavailable_id );
			}

			$save_credential( 'stored-two', 'Stored two', 'synth-' . str_repeat( '2', 12 ) );
			$this->assert_unavailable_credential( $make_service(), 'default/default.php' );
			self::assertSame( 1, $run_manual( array(), null, 'stored/stored.php' ) );

			$key_loads = 0;
			self::assertSame( 1, $run_manual( $constant, null, 'default/default.php' ) );
			self::assertSame( 0, $key_loads );

			$drift_policies = new ProviderSecretPolicyCatalog();
			$drift_policies->register( ProviderCode::parse( 'fixture' ), self::bulk_credential_policy( true ), null );
			$failure = self::assert_throws_exact( RuntimeException::class, static fn () => $run_manual( array(), $drift_policies, 'stored/stored.php' ) );
			self::assertStringContainsString( 'Provider credential material could not be validated.', $failure->getMessage() );
			self::assertNotInstanceOf( BulkPackageActionFailure::class, $failure );
		} finally {
			InMemorySiteKeyStore::reset( $path );
		}
	}

	/** @param callable(): mixed $callback */
	private function assert_bulk_failure( callable $callback, string $expected_reason ): void {
		self::assertSame( $expected_reason, self::assert_throws_exact( BulkPackageActionFailure::class, $callback )->reason );
	}

	private function assert_unavailable_credential( BulkPackageActionService $service, string $identifier ): void {
		$this->assert_bulk_failure( static fn () => $service->execute( self::bulk_action( 'policy-manual', array( $identifier ) ) ), 'credential_unavailable' );
	}

	/** @param array<string, string> $token_fields */
	private function parsed_form_action( string $type, string $identifier, array $token_fields ): BulkPackageAction {
		$fields = array(
			'ran_booster[bulk_action]'   => BulkPackageAction::POLICY_DISABLED,
			'ran_booster[identifiers][]' => $identifier,
		) + $token_fields;
		parse_str( http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 ), $request );
		self::assertArrayHasKey( 'ran_booster', $request );
		self::assertIsArray( $request['ran_booster'] );
		return BulkPackageAction::from_input( $type, $request['ran_booster'] );
	}

	/** @param list<string> $identifiers */
	private static function bulk_action( string $operation, array $identifiers, string $package_type = 'plugin' ): BulkPackageAction {
		$tokens = array();
		foreach ( $identifiers as $identifier ) {
			$tokens[ hash( 'sha256', $identifier ) ] = self::$package_tokens[ $identifier ] ?? 'fixture:R_fixture:11111111-1111-4111-8111-111111111111';
		}

		return BulkPackageAction::from_input(
			$package_type,
			array(
				'bulk_action'     => $operation,
				'identifiers'     => $identifiers,
				'adoption_tokens' => $tokens,
			)
		);
	}

	private static function package(
		string $identifier,
		string $provider = 'fixture',
		bool $is_private = false,
		?string $credential_id = null,
		?PackageSource $source = null,
		?DeploymentPolicy $policy = null
	): AbstractPackage {
		$package = new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
			}

			protected function runtime_slug(): string {
				return dirname( $this->identifier );
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
		$package->set_repository( new ManagedRepository( $provider, 'owner/' . dirname( $identifier ), 'R_' . dirname( $identifier ), 'main', $is_private, $credential_id ) );
		if ( PackageSource::RELEASE_ASSET === $source ) {
			$package->set_source( $source, 2 );
		}
		if ( null !== $policy ) {
			$package->set_deployment_policy( $policy );
		}
		$token = $provider . ':R_' . rawurlencode( dirname( $identifier ) ) . ':11111111-1111-4111-8111-111111111111';
		$package->set_adoption_token( $token );
		self::$package_tokens[ $identifier ] = $token;
		return $package;
	}

	/**
	 * @return PluginRepository&object{
	 *     packages: array<string, Package>,
	 *     snapshots: list<array<string, mixed>>,
	 *     policy: ?DeploymentPolicy
	 * }
	 */
	private static function plugins( AbstractPackage ...$packages ): PluginRepository {
		return self::plugins_with_changed( null, ...$packages );
	}

	/**
	 * @return PluginRepository&object{
	 *     packages: array<string, Package>,
	 *     snapshots: list<array<string, mixed>>,
	 *     policy: ?DeploymentPolicy
	 * }
	 */
	private static function plugins_with_changed( ?int $changed_override, AbstractPackage ...$packages ): PluginRepository {
		$indexed = array();
		foreach ( $packages as $package ) {
			$indexed[ $package->get_identifier() ] = $package;
		}
		return new class( $indexed, $changed_override ) extends PluginRepository {
			/** @var array<string, Package> */
			public array $packages;
			/** @var list<array<string, mixed>> */
			public array $snapshots          = array();
			public ?DeploymentPolicy $policy = null;

			/** @param array<string, Package> $packages */
			public function __construct( array $packages, private readonly ?int $changed_override ) {
				$this->packages = $packages;
			}

			/** @return Package */
			public function booster_plugin_from_file( mixed $file ): Package {
				if ( ! isset( $this->packages[ $file ] ) ) {
					throw new PluginNotFound( 'Missing fixture plugin.' );
				}
				return $this->packages[ $file ];
			}

			public function set_plugin_deployment_policies( array $snapshots, DeploymentPolicy $policy ): array {
				$this->snapshots = $snapshots;
				$this->policy    = $policy;
				return array(
					'selected'  => count( $snapshots ),
					'changed'   => $this->changed_override ?? count( $snapshots ),
					'unchanged' => count( $snapshots ) - ( $this->changed_override ?? count( $snapshots ) ),
				);
			}
		};
	}

	/**
	 * @return PluginRepository&object{
	 *     packages: array<string, Package>,
	 *     snapshots: list<array<string, mixed>>,
	 *     policy: ?DeploymentPolicy
	 * }
	 */
	private static function fixture_plugins( string ...$identifiers ): PluginRepository {
		return self::plugins( ...array_map( static fn ( string $id ): AbstractPackage => self::package( $id ), $identifiers ) );
	}

	/**
	 * @param ?array{queued: int, busy: int, runner_status: string} $result
	 * @return DeploymentCoordinator&object{targets: list<array<string, mixed>>}
	 */
	private function make_coordinator( ?array $result = null ): DeploymentCoordinator {
		$result ??= array(
			'queued'        => 1,
			'busy'          => 0,
			'runner_status' => 'scheduled',
		);
		return new class( $result ) extends DeploymentCoordinator {
			/** @var list<array<string, mixed>> */
			public array $targets = array();

			/** @param array{queued: int, busy: int, runner_status: string} $result */
			public function __construct( private readonly array $result ) {
			}

			public function queue_manual_updates( array $targets ): array {
				$this->targets = $targets;
				return $this->result;
			}
		};
	}

	private static function bulk_credential_policy( bool $reject = false ): ProviderCredentialPolicy {
		return new class( $reject ) implements ProviderCredentialPolicy {
			public function __construct( private readonly bool $reject ) {
			}

			public function get_provider(): ProviderCode {
				return ProviderCode::parse( 'fixture' );
			}

			public function normalize_credential( array $metadata, mixed $secret ): array {
				if ( $this->reject ) {
					throw new RuntimeException( 'Policy drifted.' );
				}
				return array(
					'label'         => is_string( $metadata['label'] ?? null ) ? trim( $metadata['label'] ) : '',
					'kind'          => is_string( $metadata['kind'] ?? null ) ? $metadata['kind'] : '',
					'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
					'secret'        => is_string( $secret ) ? trim( $secret ) : '',
				);
			}

			public function get_constant_names(): array {
				return array( 'RAN_BOOSTER_FIXTURE_TOKEN' );
			}

			public function validate_submitted_credential( array $metadata, #[SensitiveParameter] string $secret ): void {
				unset( $metadata, $secret );
			}

			public function credential_from_constants( array $constants ): ?array {
				$secret = $constants['RAN_BOOSTER_FIXTURE_TOKEN'] ?? null;
				if ( ! is_string( $secret ) || '' === trim( $secret ) ) {
					return null;
				}
				return array(
					'label'         => 'Fixture constant',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'constant' ),
					'secret'        => $secret,
				);
			}
		};
	}

	private function service(
		PluginRepository $plugins,
		bool $register_provider = false,
		?DeploymentCoordinator $coordinator = null,
		?SecretsFile $secrets = null
	): BulkPackageActionService {
		$policies = new ProviderSecretPolicyCatalog();
		$secrets  = $secrets ?? new SecretsFile( null, array(), $policies, new InMemorySiteKeyStore( 'bulk-action-unconfigured' ) );
		$registry = new ProviderRegistry( array(), $policies );
		if ( $register_provider ) {
			$registry->register( new ExternalFixtureProvider( 'fixture' ) );
		}
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound( 'Missing fixture theme.' ) );
		return new BulkPackageActionService(
			$plugins,
			$themes,
			$registry,
			$secrets,
			$coordinator ?? $this->make_coordinator(),
			updater_lock: $this->updater_lock
		);
	}
}
