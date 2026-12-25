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
use PHPUnit\Framework\AssertionFailedError;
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
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use WP_Error;

final class BulkPackageActionServiceTest extends TestCase {

	private WordPressUpdaterLock $updater_lock;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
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

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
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

	public function test_activation_changes_eligible_plugins_and_reports_safe_partial_results(): void {
		$plugins                                    = self::fixture_plugins(
			'already/already.php',
			'broken/broken.php',
			'enable/enable.php',
			'throws/throws.php'
		);
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'already/already.php' );
		$GLOBALS['ran_booster_bulk_activation_results']['broken/broken.php'] = new WP_Error(
			'plugin_error',
			'Secret-bearing fixture error.'
		);
		$GLOBALS['ran_booster_bulk_activation_results']['throws/throws.php'] = new RuntimeException(
			'Secret-bearing fixture exception.'
		);

		$result = $this->service( $plugins )->execute(
			self::bulk_action(
				BulkPackageAction::ACTIVATE_PLUGINS,
				array(
					'enable/enable.php',
					'already/already.php',
					'broken/broken.php',
					'stale/stale.php',
					'throws/throws.php',
				)
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( 1, $result->unchanged );
		self::assertSame(
			array(
				'activation_failed' => 2,
				'stale'             => 1,
			),
			$result->skipped_by_reason
		);
		self::assertContains( 'enable/enable.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
		self::assertStringContainsString(
			'plugins.php?error=true&plugin=enable%2Fenable.php',
			$GLOBALS['ran_booster_bulk_activation_redirects']['enable/enable.php']
		);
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

	public function test_activation_uses_live_state_when_core_returns_an_error_after_activating(): void {
		$plugins = self::fixture_plugins( 'noisy/noisy.php' );
		$GLOBALS['ran_booster_bulk_activation_results']['noisy/noisy.php'] = new WP_Error(
			'unexpected_output',
			'Secret-bearing fixture output.'
		);
		$GLOBALS['ran_booster_bulk_activation_errors_with_active_state']   = array( 'noisy/noisy.php' );

		$result = $this->service( $plugins )->execute(
			self::bulk_action( BulkPackageAction::ACTIVATE_PLUGINS, array( 'noisy/noisy.php' ) )
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( 0, $result->skipped() );
		self::assertContains( 'noisy/noisy.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_deactivation_protects_booster_dependents_and_verifies_the_word_press_postcondition(): void {
		$plugins                                    = self::fixture_plugins(
			'active/active.php',
			'already/already.php',
			'required/required.php',
			'resistant/resistant.php'
		);
		$GLOBALS['ran_booster_bulk_active_plugins'] = array(
			'active/active.php',
			'ran-booster/ran-booster.php',
			'required/required.php',
			'resistant/resistant.php',
		);
		$GLOBALS['ran_booster_bulk_deactivation_failures']          = array( 'resistant/resistant.php' );
		$GLOBALS['ran_booster_bulk_plugins_with_active_dependents'] = array( 'required/required.php' );

		$result = $this->service( $plugins )->execute(
			self::bulk_action(
				BulkPackageAction::DEACTIVATE_PLUGINS,
				array(
					'active/active.php',
					'already/already.php',
					'ran-booster/ran-booster.php',
					'required/required.php',
					'resistant/resistant.php',
				)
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

	public function test_disabled_policy_works_with_an_unavailable_provider_and_changes_only_policy_snapshots(): void {
		$plugins = self::plugins( BulkActionPackage::make( 'example/example.php', 'missing-provider' ) );

		$result = $this->service( $plugins )->execute(
			self::bulk_action( 'policy-disabled', array( 'example/example.php' ) )
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->policy );
		self::assertSame( 'missing-provider', $plugins->snapshots[0]['provider'] );
		self::assertSame(
			array( 'package', 'repository', 'branch', 'deployment_policy', 'provider', 'provider_repository_id', 'private', 'credential_id', 'subdirectory', 'source', 'source_revision', 'adoption_token' ),
			array_keys( $plugins->snapshots[0] )
		);
	}

	/** @return iterable<string, array{string, DeploymentPolicy}> */
	public static function enabled_policy_cases(): iterable {
		yield 'manual' => array( 'policy-manual', DeploymentPolicy::MANUAL );
		yield 'automatic' => array( 'policy-automatic', DeploymentPolicy::AUTOMATIC );
	}

	#[DataProvider( 'enabled_policy_cases' )]
	public function test_manual_and_automatic_policy_skip_unavailable_providers_while_updating_eligible_packages(
		string $operation,
		DeploymentPolicy $expected
	): void {
		$plugins = self::plugins(
			BulkActionPackage::make( 'eligible/eligible.php', source: PackageSource::RELEASE_ASSET ),
			BulkActionPackage::make( 'missing/missing.php', 'missing-provider' )
		);

		$result = $this->service( $plugins, true )->execute(
			self::bulk_action( $operation, array( 'eligible/eligible.php', 'missing/missing.php' ) )
		);

		self::assertSame( 2, $result->selected, $operation );
		self::assertSame( 1, $result->changed, $operation );
		self::assertSame( 0, $result->unchanged, $operation );
		self::assertSame( array( 'provider_unavailable' => 1 ), $result->skipped_by_reason, $operation );
		self::assertSame( $expected, $plugins->policy, $operation );
		self::assertCount( 1, $plugins->snapshots, $operation );
		self::assertSame( 'eligible/eligible.php', $plugins->snapshots[0]['package'], $operation );
	}

	public function test_manual_and_automatic_policy_skip_without_writing_when_every_selection_has_an_unavailable_provider(): void {
		$plugins = self::plugins(
			BulkActionPackage::make( 'missing/missing.php', 'missing-provider', source: PackageSource::RELEASE_ASSET, policy: DeploymentPolicy::DISABLED )
		);

		$result = $this->service( $plugins, true )->execute(
			self::bulk_action( 'policy-manual', array( 'missing/missing.php' ) )
		);

		self::assertSame( 1, $result->selected );
		self::assertSame( 0, $result->changed );
		self::assertSame( 0, $result->unchanged );
		self::assertSame( array( 'provider_unavailable' => 1 ), $result->skipped_by_reason );
		self::assertSame( array(), $plugins->snapshots );
		self::assertNull( $plugins->policy );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_wordpress_plugin_activation_remains_available_when_the_provider_is_unavailable(): void {
		$plugins = self::plugins( BulkActionPackage::make( 'missing/missing.php', 'missing-provider' ) );

		$enabled = $this->service( $plugins )->execute(
			self::bulk_action( BulkPackageAction::ACTIVATE_PLUGINS, array( 'missing/missing.php' ) )
		);
		self::assertSame( 1, $enabled->changed );
		self::assertSame( array(), $enabled->skipped_by_reason );
		self::assertContains( 'missing/missing.php', $GLOBALS['ran_booster_bulk_active_plugins'] );

		$disabled = $this->service( $plugins )->execute(
			self::bulk_action( BulkPackageAction::DEACTIVATE_PLUGINS, array( 'missing/missing.php' ) )
		);
		self::assertSame( 1, $disabled->changed );
		self::assertSame( array(), $disabled->skipped_by_reason );
		self::assertNotContains( 'missing/missing.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_manual_and_automatic_policy_fail_atomically_when_readiness_is_unavailable(): void {
		$plugins = self::plugins( BulkActionPackage::make( 'example/example.php', is_private: true, credential_id: 'missing-profile' ) );

		$this->assert_bulk_failure(
			fn () => $this->service( $plugins, true )->execute( self::bulk_action( 'policy-manual', array( 'example/example.php' ) ) ),
			'credential_unavailable'
		);
		self::assertSame( array(), $plugins->snapshots );

		$plugins->packages['public/public.php'] = BulkActionPackage::make( 'public/public.php' );
		$this->assert_bulk_failure(
			fn () => $this->service( $plugins, true )->execute( self::bulk_action( 'policy-automatic', array( 'public/public.php' ) ) ),
			'webhook_unavailable'
		);
	}

	public function test_release_automatic_policy_uses_native_updates_without_webhook_capability(): void {
		$plugins = self::plugins( BulkActionPackage::make( 'release/release.php', source: PackageSource::RELEASE_ASSET ) );

		$result = $this->service( $plugins, true )->execute(
			self::bulk_action( 'policy-automatic', array( 'release/release.php' ) )
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $plugins->policy );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $plugins->snapshots[0]['source'] );
	}

	public function test_queue_updates_admits_eligible_packages_and_reports_skips_and_busy_rows(): void {
		$plugins             = self::plugins(
			BulkActionPackage::make( 'disabled/disabled.php', policy: DeploymentPolicy::DISABLED ),
			BulkActionPackage::make( 'eligible/eligible.php' ),
			BulkActionPackage::make( 'missing/missing.php', 'missing-provider' )
		);
		$coordinator         = new BulkActionCoordinator();
		$coordinator->result = array(
			'queued'        => 0,
			'busy'          => 1,
			'runner_status' => 'not_required',
		);

		$result = $this->service( $plugins, true, $coordinator )->execute(
			self::bulk_action(
				'queue-update',
				array( 'eligible/eligible.php', 'disabled/disabled.php', 'missing/missing.php' )
			)
		);

		self::assertSame( 0, $result->queued );
		self::assertSame(
			array(
				'busy'                 => 1,
				'disabled'             => 1,
				'provider_unavailable' => 1,
			),
			$result->skipped_by_reason
		);
		self::assertCount( 1, $coordinator->targets );
		self::assertSame( 'eligible', $coordinator->targets[0]['request']->package_slug );
		self::assertSame( 'manual', $coordinator->targets[0]['request']->deployment_policy->value );
	}

	public function test_queue_updates_does_not_admit_anything_when_every_selection_is_ineligible(): void {
		$plugins     = self::plugins(
			BulkActionPackage::make( 'disabled/disabled.php', policy: DeploymentPolicy::DISABLED ),
			BulkActionPackage::make( 'missing/missing.php', 'missing-provider' )
		);
		$coordinator = new BulkActionCoordinator();

		$result = $this->service( $plugins, true, $coordinator )->execute(
			self::bulk_action( 'queue-update', array( 'disabled/disabled.php', 'missing/missing.php' ) )
		);

		self::assertSame( 0, $result->queued );
		self::assertSame( 'not_required', $result->runner_status );
		self::assertSame(
			array(
				'disabled'             => 1,
				'provider_unavailable' => 1,
			),
			$result->skipped_by_reason
		);
		self::assertSame( array(), $coordinator->targets );
	}

	public function test_queue_update_skips_release_managed_packages_without_provider_or_credential_work(): void {
		$plugins     = self::plugins(
			BulkActionPackage::make( 'release/release.php', 'missing-provider', true, 'missing-profile', PackageSource::RELEASE_ASSET )
		);
		$coordinator = new BulkActionCoordinator();

		$result = $this->service( $plugins, false, $coordinator )->execute(
			self::bulk_action( 'queue-update', array( 'release/release.php' ) )
		);

		self::assertSame( array( 'release_source' => 1 ), $result->skipped_by_reason );
		self::assertSame( array(), $coordinator->targets );
	}

	/** @return iterable<string, array{string, string, list<string>, string}> */
	public static function invalid_request_cases(): iterable {
		foreach ( BulkPackageAction::plugin_activation_operations() as $operation ) {
			yield 'theme ' . $operation => array( 'theme', $operation, array( 'example-theme' ), 'Choose a valid bulk action.' );
		}
		yield 'duplicate identifiers' => array(
			'plugin',
			BulkPackageAction::QUEUE_UPDATE,
			array( 'example/example.php', 'example/example.php' ),
			'The bulk package selection contains duplicates.',
		);
		yield 'leading whitespace plugin' => array( 'plugin', 'queue-update', array( ' example/example.php' ), 'The bulk package selection is invalid.' );
		yield 'double slash plugin' => array( 'plugin', 'queue-update', array( 'example//example.php' ), 'The bulk package selection is invalid.' );
		yield 'parent traversal plugin' => array( 'plugin', 'queue-update', array( 'example/../example.php' ), 'The bulk package selection is invalid.' );
		yield 'non-php plugin' => array( 'plugin', 'queue-update', array( 'example/example.zip' ), 'The bulk package selection is invalid.' );
		yield 'nested theme' => array( 'theme', 'queue-update', array( 'example/theme' ), 'The bulk package selection is invalid.' );
		yield 'unknown package type' => array( 'package', 'queue-update', array( 'example' ), 'The bulk package type is invalid.' );
	}

	/** @param list<string> $identifiers */
	#[DataProvider( 'invalid_request_cases' )]
	public function test_invalid_bulk_requests_are_rejected(
		string $package_type,
		string $operation,
		array $identifiers,
		string $expected_message
	): void {
		$this->assert_throws(
			InvalidArgumentException::class,
			static fn (): BulkPackageAction => self::bulk_action( $operation, $identifiers, $package_type ),
			$expected_message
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
		$this->assert_throws(
			InvalidArgumentException::class,
			static fn (): BulkPackageAction => self::bulk_action( $operation, $rejected ),
			'Select a supported number of managed packages.'
		);
	}

	public function test_bracketed_plugin_and_theme_identifiers_survive_form_parsing(): void {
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
			self::assertSame( array( $identifier ), $action->identifiers );
			self::assertSame( array( $identifier => $token ), $action->adoption_tokens );
		}
	}

	public function test_form_parsing_rejects_missing_wrong_raw_and_nested_token_keys(): void {
		$identifier = 'example/a[b].php';
		$token      = 'fixture:R_example:11111111-1111-4111-8111-111111111111';
		foreach ( array(
			array(),
			array( 'ran_booster[adoption_tokens][' . hash( 'sha256', 'other/other.php' ) . ']' => $token ),
			array( 'ran_booster[adoption_tokens][' . $identifier . ']' => $token ),
			array( 'ran_booster[adoption_tokens][' . hash( 'sha256', $identifier ) . '][injected]' => $token ),
		) as $fields ) {
			$this->assert_throws(
				InvalidArgumentException::class,
				fn (): BulkPackageAction => $this->parsed_form_action( 'plugin', $identifier, $fields ),
				'Refresh the managed package selection.'
			);
		}
	}

	public function test_bracket_safe_form_transport_does_not_authorize_a_stale_lifetime(): void {
		$identifier = 'example/a[b].php';
		$plugins    = self::fixture_plugins( $identifier );
		$stale      = 'fixture:R_example:22222222-2222-4222-8222-222222222222';
		$action     = $this->parsed_form_action(
			'plugin',
			$identifier,
			array( 'ran_booster[adoption_tokens][' . hash( 'sha256', $identifier ) . ']' => $stale )
		);

		self::assertSame( $stale, $action->adoption_tokens[ $identifier ] );
		$this->assert_bulk_failure( fn () => $this->service( $plugins )->execute( $action ), 'stale' );
		self::assertSame( array(), $plugins->snapshots );
		self::assertNull( $plugins->policy );
	}

	public function test_queue_update_skips_booster_self_selection_without_blocking_eligible_packages(): void {
		$plugins     = self::fixture_plugins( 'eligible/eligible.php' );
		$coordinator = new BulkActionCoordinator();

		$result = $this->service( $plugins, true, $coordinator )->execute(
			self::bulk_action( 'queue-update', array( 'ran-booster/ran-booster.php', 'eligible/eligible.php' ) )
		);

		self::assertSame( 1, $result->queued );
		self::assertSame( array( 'self_update' => 1 ), $result->skipped_by_reason );
		self::assertCount( 1, $coordinator->targets );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_queue_update_skips_working_copy_packages_without_queuing_attempts(): void {
		$root = sys_get_temp_dir() . '/ran-booster-bulk-wc-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable plugin root for working-copy bulk test.
		mkdir( $root . '/working/.git', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable clean plugin directory.
		mkdir( $root . '/clean', 0700, true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR for working-copy probe test.
		define( 'WP_PLUGIN_DIR', $root );

		try {
			$plugins = self::fixture_plugins( 'working/working.php', 'clean/clean.php' );
			$coord   = new BulkActionCoordinator();

			$result = $this->service( $plugins, true, $coord )->execute(
				self::bulk_action( 'queue-update', array( 'working/working.php', 'clean/clean.php' ) )
			);

			self::assertSame( 1, $result->queued );
			self::assertSame( array( 'working_copy' => 1 ), $result->skipped_by_reason );
			self::assertCount( 1, $coord->targets );
			self::assertSame( 'clean', $coord->targets[0]['request']->package_slug );
		} finally {
			foreach ( array( $root . '/working/.git', $root . '/working', $root . '/clean', $root ) as $dir ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable working-copy fixture directories.
				rmdir( $dir );
			}
		}
	}

	public function test_mutating_actions_use_the_updater_lock_while_queued_updates_do_not(): void {
		$plugins     = self::fixture_plugins( 'policy/policy.php', 'active/active.php', 'queue/queue.php' );
		$coordinator = new BulkActionCoordinator();
		$lock        = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::exactly( 2 ) )->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->expects( self::exactly( 2 ) )->method( 'release' )->with( 'bulk-lock' )->willReturn( true );
		$this->updater_lock = $lock;
		$service            = $this->service( $plugins, true, $coordinator );

		$policy     = $service->execute( self::bulk_action( 'policy-disabled', array( 'policy/policy.php' ) ) );
		$activation = $service->execute( self::bulk_action( BulkPackageAction::ACTIVATE_PLUGINS, array( 'active/active.php' ) ) );
		$queue      = $service->execute( self::bulk_action( BulkPackageAction::QUEUE_UPDATE, array( 'queue/queue.php' ) ) );

		self::assertTrue( '' === $policy->error_code );
		self::assertTrue( '' === $activation->error_code );
		self::assertSame( 1, $queue->queued );
		self::assertCount( 1, $coordinator->targets );
	}

	public function test_updater_lock_contention_fails_closed_before_bulk_policy_mutation(): void {
		$plugins = self::fixture_plugins( 'policy/policy.php' );
		$lock    = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )
			->method( 'acquire' )
			->willThrowException( new RuntimeException( 'busy' ) );
		$lock->expects( self::never() )->method( 'release' );
		$this->updater_lock = $lock;

		$result = $this->service( $plugins )->execute( self::bulk_action( 'policy-disabled', array( 'policy/policy.php' ) ) );

		self::assertSame( 'unavailable', $result->error_code );
		self::assertSame( array(), $plugins->snapshots );
	}

	public function test_updater_lock_release_failure_does_not_report_bulk_mutation_success(): void {
		$plugins = self::fixture_plugins( 'policy/policy.php' );
		$lock    = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'bulk-lock' )->willReturn( false );
		$this->updater_lock = $lock;

		$result = $this->service( $plugins )->execute( self::bulk_action( 'policy-disabled', array( 'policy/policy.php' ) ) );

		self::assertSame( 'unavailable', $result->error_code );
		self::assertCount( 1, $plugins->snapshots );
	}

	/** @return iterable<string, array{DeploymentPolicy, string}> */
	public static function release_cache_reset_cases(): iterable {
		yield 'disabled to automatic' => array( DeploymentPolicy::DISABLED, 'policy-automatic' );
		yield 'manual to disabled' => array( DeploymentPolicy::MANUAL, 'policy-disabled' );
		yield 'automatic to disabled' => array( DeploymentPolicy::AUTOMATIC, 'policy-disabled' );
	}

	#[DataProvider( 'release_cache_reset_cases' )]
	public function test_release_policy_transition_resets_the_update_cache_once(
		DeploymentPolicy $before,
		string $bulk_action
	): void {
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
			BulkActionPackage::make( 'release/release.php', source: PackageSource::RELEASE_ASSET, policy: $before ),
			BulkActionPackage::make( 'other/other.php', source: PackageSource::RELEASE_ASSET, policy: $before )
		);

		$this->service( $plugins, true )->execute(
			self::bulk_action( $bulk_action, array( 'release/release.php', 'other/other.php' ) )
		);

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'] );
		$stored = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertArrayNotHasKey( 'release/release.php', $stored->response );
		self::assertArrayNotHasKey( 'other/other.php', $stored->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $stored->response );
		self::assertSame( '1.0.0', $stored->checked['release/release.php'] );
	}

	/** @return iterable<string, array{PackageSource, DeploymentPolicy, string}> */
	public static function no_recheck_cases(): iterable {
		yield 'disabling a branch package' => array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, 'policy-disabled' );
		yield 'disabled to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, 'policy-disabled' );
		yield 'manual to automatic' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, 'policy-automatic' );
		yield 'enabling a branch package' => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, 'policy-manual' );
	}

	#[DataProvider( 'no_recheck_cases' )]
	public function test_other_policy_changes_do_not_request_a_check(
		PackageSource $source,
		DeploymentPolicy $before,
		string $bulk_action
	): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'response' => array( 'release/release.php' => (object) array( 'new_version' => '1.1.0' ) ),
		);
		$plugins = self::plugins( BulkActionPackage::make( 'release/release.php', source: $source, policy: $before ) );

		$this->service( $plugins, true )->execute( self::bulk_action( $bulk_action, array( 'release/release.php' ) ) );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_set'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	/** @return iterable<string, array{DeploymentPolicy, string}> */
	public static function unchanged_release_policy_cases(): iterable {
		yield 'unchanged enable' => array( DeploymentPolicy::DISABLED, 'policy-manual' );
		yield 'unchanged disable' => array( DeploymentPolicy::MANUAL, 'policy-disabled' );
	}

	#[DataProvider( 'unchanged_release_policy_cases' )]
	public function test_unchanged_release_policy_does_not_touch_the_update_cache(
		DeploymentPolicy $before,
		string $bulk_action
	): void {
		$plugins          = self::plugins( BulkActionPackage::make( 'release/release.php', source: PackageSource::RELEASE_ASSET, policy: $before ) );
		$plugins->changed = 0;

		$this->service( $plugins, true )->execute( self::bulk_action( $bulk_action, array( 'release/release.php' ) ) );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_set'] );
	}

	/** @return iterable<string, array{DeploymentPolicy, string, DeploymentPolicy}> */
	public static function failed_cache_reset_cases(): iterable {
		yield 'failed cache clear on disable' => array( DeploymentPolicy::MANUAL, 'policy-disabled', DeploymentPolicy::DISABLED );
		yield 'failed check request on enable' => array( DeploymentPolicy::DISABLED, 'policy-manual', DeploymentPolicy::MANUAL );
	}

	#[DataProvider( 'failed_cache_reset_cases' )]
	public function test_failed_release_cache_reset_does_not_block_policy_change(
		DeploymentPolicy $before,
		string $bulk_action,
		DeploymentPolicy $expected
	): void {
		$GLOBALS['ran_booster_recheck_failure'] = true;
		$plugins                                = self::plugins(
			BulkActionPackage::make( 'release/release.php', source: PackageSource::RELEASE_ASSET, policy: $before )
		);

		$result = $this->service( $plugins, true )->execute( self::bulk_action( $bulk_action, array( 'release/release.php' ) ) );

		self::assertSame( 1, $result->changed );
		self::assertSame( $expected, $plugins->policy );
	}

	public function test_bulk_credential_readiness_never_requests_credential_material(): void {
		$identifiers = array(
			'private-explicit/private-explicit.php',
			'private-default/private-default.php',
			'public-explicit/public-explicit.php',
			'public-anon/public-anon.php',
		);
		$plugins     = self::plugins(
			BulkActionPackage::make( 'private-explicit/private-explicit.php', is_private: true, credential_id: 'stored-id' ),
			BulkActionPackage::make( 'private-default/private-default.php', is_private: true, credential_id: '' ),
			BulkActionPackage::make( 'public-explicit/public-explicit.php', is_private: false, credential_id: 'stored-id' ),
			BulkActionPackage::make( 'public-anon/public-anon.php', is_private: false, credential_id: '' )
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
		$coordinator                   = new BulkActionCoordinator();
		$coordinator->result['queued'] = 4;
		$service                       = $this->service( $plugins, true, $coordinator, $secrets );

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
		$missing_service = $this->service( $plugins, true, new BulkActionCoordinator(), $missing_secrets );

		$this->assert_unavailable_credential( $missing_service, 'private-default/private-default.php' );

		$skipped_queue = $missing_service->execute(
			self::bulk_action( 'queue-update', array( 'private-default/private-default.php' ) )
		);
		self::assertSame( array( 'credential_unavailable' => 1 ), $skipped_queue->skipped_by_reason );
	}

	public function test_bulk_credential_readiness_preserves_stored_default_constant_and_policy_drift_cases(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-bulk-credentials-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable sidecar directory owned by this fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );

		$inner_keys = new InMemorySiteKeyStore( $path );
		$key_loads  = 0;
		$spy_keys   = new class( $inner_keys, $key_loads ) extends SiteKeyStore {
			/** @param int $loads */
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
			$codec = new EncryptedSecretsEnvelopeCodec();

			$plugins = self::plugins(
				BulkActionPackage::make( 'default/default.php', is_private: true, credential_id: '' ),
				BulkActionPackage::make( 'constant/constant.php', is_private: true, credential_id: SecretsFile::CONSTANT_PROFILE ),
				BulkActionPackage::make( 'stored/stored.php', is_private: true, credential_id: 'stored-one' ),
				BulkActionPackage::make( 'expired/expired.php', is_private: true, credential_id: 'expired-one' ),
				BulkActionPackage::make( 'missing/missing.php', is_private: true, credential_id: 'missing-one' )
			);

			$make_service = function ( array $constants = array(), ?ProviderSecretPolicyCatalog $override_policies = null ) use ( $path, $policies, $spy_keys, $codec, $plugins ): BulkPackageActionService {
				$secrets = new SecretsFile( $path, $constants, $override_policies ?? $policies, $spy_keys, $codec );
				return $this->service( $plugins, true, new BulkActionCoordinator(), $secrets );
			};
			$constant     = array( 'RAN_BOOSTER_FIXTURE_TOKEN' => 'synthetic-constant-token' );

			// 0 stored credentials and no constant: default refuses with credential_unavailable.
			$this->assert_unavailable_credential( $make_service(), 'default/default.php' );

			// Explicit constant and default-with-constant succeed with zero site-key loads (and zero decryptions).
			$key_loads = 0;
			self::assertSame(
				2,
				$make_service( $constant )->execute(
					self::bulk_action( 'policy-manual', array( 'constant/constant.php', 'default/default.php' ) )
				)->changed
			);
			self::assertSame( 0, $key_loads );

			// Seed one live stored credential and one expired self-destruct credential.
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
			$save_credential( 'stored-one', 'Stored one', 'synthetic-stored-one' );
			$save_credential(
				'expired-one',
				'Expired one',
				'synthetic-expired-one',
				array(
					'self_destruct' => true,
					'destroy_on'    => '2020-01-01',
				)
			);

			// Sole live stored credential satisfies explicit ID only; default/null never falls back to stored credentials.
			self::assertSame(
				1,
				$make_service()->execute( self::bulk_action( 'policy-manual', array( 'stored/stored.php' ) ) )->changed
			);
			$key_loads = 0;
			$this->assert_unavailable_credential( $make_service(), 'default/default.php' );
			self::assertSame( 0, $key_loads );

			// Missing and expired credentials refuse with credential_unavailable.
			$this->assert_unavailable_credential( $make_service(), 'missing/missing.php' );
			$this->assert_unavailable_credential( $make_service(), 'expired/expired.php' );

			// Adding a second live stored credential keeps default unavailable without a constant, while explicit ID and constant still succeed.
			$save_credential( 'stored-two', 'Stored two', 'synthetic-stored-two' );
			$this->assert_unavailable_credential( $make_service(), 'default/default.php' );
			self::assertSame(
				1,
				$make_service()->execute( self::bulk_action( 'policy-manual', array( 'stored/stored.php' ) ) )->changed
			);

			$key_loads = 0;
			self::assertSame(
				1,
				$make_service( $constant )->execute( self::bulk_action( 'policy-manual', array( 'default/default.php' ) ) )->changed
			);
			self::assertSame( 0, $key_loads );

			// Policy drift on a stored credential preserves current RuntimeException propagation.
			$drift_policies = new ProviderSecretPolicyCatalog();
			$drift_policies->register( ProviderCode::parse( 'fixture' ), self::bulk_credential_policy( true ), null );
			$failure = $this->assert_throws(
				RuntimeException::class,
				static fn () => $make_service( array(), $drift_policies )->execute(
					self::bulk_action( 'policy-manual', array( 'stored/stored.php' ) )
				),
				'Provider credential material could not be validated.'
			);
			self::assertNotInstanceOf( BulkPackageActionFailure::class, $failure );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files owned by this test.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable fixture directory owned by this test.
				rmdir( $directory );
			}
		}
	}

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private function assert_throws(
		string $expected_class,
		callable $callback,
		?string $expected_message_fragment = null
	): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught );
		self::assertSame( $expected_class, $caught::class );
		if ( null !== $expected_message_fragment ) {
			self::assertStringContainsString( $expected_message_fragment, $caught->getMessage() );
		}

		return $caught;
	}

	/** @param callable(): mixed $callback */
	private function assert_bulk_failure( callable $callback, string $expected_reason ): void {
		$failure = $this->assert_throws( BulkPackageActionFailure::class, $callback );
		self::assertSame( $expected_reason, $failure->reason );
	}

	private function assert_unavailable_credential( BulkPackageActionService $service, string $identifier ): void {
		$this->assert_bulk_failure(
			static fn () => $service->execute( self::bulk_action( 'policy-manual', array( $identifier ) ) ),
			'credential_unavailable'
		);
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
			$tokens[ hash( 'sha256', $identifier ) ] = BulkActionPackage::$tokens[ $identifier ] ?? 'fixture:R_fixture:11111111-1111-4111-8111-111111111111';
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

	private static function plugins( BulkActionPackage ...$packages ): BulkActionPluginRepository {
		$indexed = array();
		foreach ( $packages as $package ) {
			$indexed[ $package->get_identifier() ] = $package;
		}
		return new BulkActionPluginRepository( $indexed );
	}

	private static function fixture_plugins( string ...$identifiers ): BulkActionPluginRepository {
		return self::plugins(
			...array_map(
				static fn ( string $identifier ): BulkActionPackage => BulkActionPackage::make( $identifier ),
				$identifiers
			)
		);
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
		BulkActionPluginRepository $plugins,
		bool $register_provider = false,
		?BulkActionCoordinator $coordinator = null,
		?SecretsFile $secrets = null
	): BulkPackageActionService {
		$policies = new ProviderSecretPolicyCatalog();
		$secrets  = $secrets ?? new SecretsFile( null, array(), $policies, new InMemorySiteKeyStore( 'bulk-action-unconfigured' ) );
		$registry = new ProviderRegistry( array(), $policies );
		if ( $register_provider ) {
			$registry->register( new ExternalFixtureProvider( 'fixture' ) );
		}
		return new BulkPackageActionService(
			$plugins,
			new BulkActionThemeRepository(),
			$registry,
			$secrets,
			$coordinator ?? new BulkActionCoordinator(),
			updater_lock: $this->updater_lock
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused service fixtures stay beside the contract tests.
final class BulkActionPackage extends AbstractPackage {
	/** @var array<string, string> */
	public static array $tokens = array();

	public function __construct( private readonly string $identifier = '' ) {
	}

	public static function make(
		string $identifier,
		string $provider = 'fixture',
		bool $is_private = false,
		?string $credential_id = null,
		?PackageSource $source = null,
		?DeploymentPolicy $policy = null
	): self {
		$package = new self( $identifier );
		$package->set_repository(
			new ManagedRepository(
				$provider,
				'owner/' . dirname( $identifier ),
				'R_' . dirname( $identifier ),
				'main',
				$is_private,
				$credential_id
			)
		);
		if ( PackageSource::RELEASE_ASSET === $source ) {
			$package->set_source( $source, 2 );
		}
		if ( null !== $policy ) {
			$package->set_deployment_policy( $policy );
		}

		$token = $provider . ':R_' . rawurlencode( dirname( $identifier ) ) . ':11111111-1111-4111-8111-111111111111';
		$package->set_adoption_token( $token );
		self::$tokens[ $identifier ] = $token;
		return $package;
	}

	protected function runtime_slug(): string {
		return dirname( $this->identifier );
	}

	public function get_identifier(): string {
		return $this->identifier;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused service fixtures stay beside the contract tests.
final class BulkActionPluginRepository extends PluginRepository {

	/** @var array<string, Package> */
	public array $packages;
	/** @var list<array<string, mixed>> */
	public array $snapshots          = array();
	public ?DeploymentPolicy $policy = null;
	public ?int $changed             = null;

	/** @param array<string, Package> $packages */
	public function __construct( array $packages = array() ) {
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
			'changed'   => $this->changed ?? count( $snapshots ),
			'unchanged' => count( $snapshots ) - ( $this->changed ?? count( $snapshots ) ),
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused service fixtures stay beside the contract tests.
final class BulkActionThemeRepository extends ThemeRepository {

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( mixed $stylesheet ): Package {
		throw new ThemeNotFound( 'Missing fixture theme.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused service fixtures stay beside the contract tests.
final class BulkActionCoordinator extends DeploymentCoordinator {

	/** @var list<array<string, mixed>> */
	public array $targets = array();
	/** @var array{queued: int, busy: int, runner_status: string} */
	public array $result = array(
		'queued'        => 1,
		'busy'          => 0,
		'runner_status' => 'scheduled',
	);

	public function __construct() {
	}

	public function queue_manual_updates( array $targets ): array {
		$this->targets = $targets;

		return $this->result;
	}
}
