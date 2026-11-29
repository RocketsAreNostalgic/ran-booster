<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPPluginDependencies.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';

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
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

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
		unset( $GLOBALS['ran_booster_recheck_failure'] );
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
			$GLOBALS['ran_booster_recheck_failure']
		);
	}

	public function test_plugin_activation_actions_are_rejected_for_themes(): void {
		foreach ( BulkPackageAction::plugin_activation_operations() as $operation ) {
			$this->expect_invalid_bulk_action(
				'theme',
				array(
					'bulk_action' => $operation,
					'identifiers' => array( 'example-theme' ),
				)
			);
		}
	}

	public function test_activation_changes_eligible_plugins_and_reports_safe_partial_results(): void {
		$plugins                                    = new BulkActionPluginRepository(
			array(
				'already/already.php' => BulkActionPackage::make( 'already/already.php', 'fixture' ),
				'broken/broken.php'   => BulkActionPackage::make( 'broken/broken.php', 'fixture' ),
				'enable/enable.php'   => BulkActionPackage::make( 'enable/enable.php', 'fixture' ),
				'throws/throws.php'   => BulkActionPackage::make( 'throws/throws.php', 'fixture' ),
			)
		);
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'already/already.php' );
		$GLOBALS['ran_booster_bulk_activation_results']['broken/broken.php'] = new \WP_Error(
			'plugin_error',
			'Secret-bearing fixture error.'
		);
		$GLOBALS['ran_booster_bulk_activation_results']['throws/throws.php'] = new \RuntimeException(
			'Secret-bearing fixture exception.'
		);

		$result = $this->service( $plugins )->execute(
			self::action(
				package_type: 'plugin',
				input: array(
					'bulk_action' => BulkPackageAction::ACTIVATE_PLUGINS,
					'identifiers' => array(
						'enable/enable.php',
						'already/already.php',
						'broken/broken.php',
						'stale/stale.php',
						'throws/throws.php',
					),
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

	public function test_activation_skips_aplugin_without_its_exact_meta_capability(): void {
		$plugins = new BulkActionPluginRepository(
			array( 'denied/denied.php' => BulkActionPackage::make( 'denied/denied.php', 'fixture' ) )
		);
		$GLOBALS['ran_booster_repository_admin_capabilities']['activate_plugin'] = false;

		$result = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::ACTIVATE_PLUGINS,
					'identifiers' => array( 'denied/denied.php' ),
				)
			)
		);

		self::assertSame( 0, $result->changed );
		self::assertSame( array( 'permission' => 1 ), $result->skipped_by_reason );
		self::assertNotContains( 'denied/denied.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_activation_uses_live_state_when_core_returns_an_error_after_activating(): void {
		$plugins = new BulkActionPluginRepository(
			array( 'noisy/noisy.php' => BulkActionPackage::make( 'noisy/noisy.php', 'fixture' ) )
		);
		$GLOBALS['ran_booster_bulk_activation_results']['noisy/noisy.php'] = new \WP_Error(
			'unexpected_output',
			'Secret-bearing fixture output.'
		);
		$GLOBALS['ran_booster_bulk_activation_errors_with_active_state']   = array( 'noisy/noisy.php' );

		$result = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::ACTIVATE_PLUGINS,
					'identifiers' => array( 'noisy/noisy.php' ),
				)
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( 0, $result->skipped() );
		self::assertContains( 'noisy/noisy.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_deactivation_skips_aplugin_without_its_exact_meta_capability(): void {
		$plugins                                    = new BulkActionPluginRepository(
			array( 'denied/denied.php' => BulkActionPackage::make( 'denied/denied.php', 'fixture' ) )
		);
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'denied/denied.php' );
		$GLOBALS['ran_booster_repository_admin_capabilities']['deactivate_plugin'] = false;

		$result = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::DEACTIVATE_PLUGINS,
					'identifiers' => array( 'denied/denied.php' ),
				)
			)
		);

		self::assertSame( 0, $result->changed );
		self::assertSame( array( 'permission' => 1 ), $result->skipped_by_reason );
		self::assertContains( 'denied/denied.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_deactivation_protects_booster_dependents_and_verifies_the_word_press_postcondition(): void {
		$plugins                                    = new BulkActionPluginRepository(
			array(
				'active/active.php'       => BulkActionPackage::make( 'active/active.php', 'fixture' ),
				'already/already.php'     => BulkActionPackage::make( 'already/already.php', 'fixture' ),
				'required/required.php'   => BulkActionPackage::make( 'required/required.php', 'fixture' ),
				'resistant/resistant.php' => BulkActionPackage::make( 'resistant/resistant.php', 'fixture' ),
			)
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
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::DEACTIVATE_PLUGINS,
					'identifiers' => array(
						'active/active.php',
						'already/already.php',
						'ran-booster/ran-booster.php',
						'required/required.php',
						'resistant/resistant.php',
					),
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
		$plugin  = BulkActionPackage::make( 'example/example.php', 'missing-provider' );
		$plugins = new BulkActionPluginRepository( array( 'example/example.php' => $plugin ) );

		$result = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'example/example.php' ),
				)
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->policy );
		self::assertSame( 'missing-provider', $plugins->snapshots[0]['provider'] );
		self::assertSame( array( 'package', 'repository', 'branch', 'deployment_policy', 'provider', 'provider_repository_id', 'private', 'credential_id', 'subdirectory', 'source', 'source_revision', 'adoption_token' ), array_keys( $plugins->snapshots[0] ) );
	}

	public function test_manual_and_automatic_policy_skip_unavailable_providers_while_updating_eligible_packages(): void {
		$eligible = BulkActionPackage::make( 'eligible/eligible.php', 'fixture' );
		$eligible->set_source( PackageSource::RELEASE_ASSET, 2 );
		$missing = BulkActionPackage::make( 'missing/missing.php', 'missing-provider' );
		$plugins = new BulkActionPluginRepository(
			array(
				'eligible/eligible.php' => $eligible,
				'missing/missing.php'   => $missing,
			)
		);

		$policy_operations = array(
			'policy-manual'    => DeploymentPolicy::MANUAL,
			'policy-automatic' => DeploymentPolicy::AUTOMATIC,
		);
		foreach ( $policy_operations as $operation => $expected ) {
			$result = $this->service( $plugins, true )->execute(
				self::action(
					'plugin',
					array(
						'bulk_action' => $operation,
						'identifiers' => array( 'eligible/eligible.php', 'missing/missing.php' ),
					)
				)
			);

			self::assertSame( 2, $result->selected, $operation );
			self::assertSame( 1, $result->changed, $operation );
			self::assertSame( 0, $result->unchanged, $operation );
			self::assertSame( array( 'provider_unavailable' => 1 ), $result->skipped_by_reason, $operation );
			self::assertSame( $expected, $plugins->policy, $operation );
			self::assertCount( 1, $plugins->snapshots, $operation );
			self::assertSame( 'eligible/eligible.php', $plugins->snapshots[0]['package'], $operation );
		}
	}

	public function test_manual_and_automatic_policy_skip_without_writing_when_every_selection_has_an_unavailable_provider(): void {
		$missing = BulkActionPackage::make( 'missing/missing.php', 'missing-provider' );
		$missing->set_source( PackageSource::RELEASE_ASSET, 2 );
		$missing->set_deployment_policy( DeploymentPolicy::DISABLED );
		$plugins = new BulkActionPluginRepository( array( 'missing/missing.php' => $missing ) );

		$result = $this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-manual',
					'identifiers' => array( 'missing/missing.php' ),
				)
			)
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
		$missing = BulkActionPackage::make( 'missing/missing.php', 'missing-provider' );
		$plugins = new BulkActionPluginRepository( array( 'missing/missing.php' => $missing ) );

		$enabled = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::ACTIVATE_PLUGINS,
					'identifiers' => array( 'missing/missing.php' ),
				)
			)
		);

		self::assertSame( 1, $enabled->changed );
		self::assertSame( array(), $enabled->skipped_by_reason );
		self::assertContains( 'missing/missing.php', $GLOBALS['ran_booster_bulk_active_plugins'] );

		$disabled = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::DEACTIVATE_PLUGINS,
					'identifiers' => array( 'missing/missing.php' ),
				)
			)
		);

		self::assertSame( 1, $disabled->changed );
		self::assertSame( array(), $disabled->skipped_by_reason );
		self::assertNotContains( 'missing/missing.php', $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_manual_and_automatic_policy_fail_atomically_when_readiness_is_unavailable(): void {
		$plugin  = BulkActionPackage::make( 'example/example.php', 'fixture', true, 'missing-profile' );
		$plugins = new BulkActionPluginRepository( array( 'example/example.php' => $plugin ) );

		try {
			$this->service( $plugins, true )->execute(
				self::action(
					'plugin',
					array(
						'bulk_action' => 'policy-manual',
						'identifiers' => array( 'example/example.php' ),
					)
				)
			);
			self::fail( 'Missing private credentials must block the whole policy change.' );
		} catch ( BulkPackageActionFailure $failure ) {
			self::assertSame( 'credential_unavailable', $failure->reason );
			self::assertSame( array(), $plugins->snapshots );
		}

		$public                                 = BulkActionPackage::make( 'public/public.php', 'fixture' );
		$plugins->packages['public/public.php'] = $public;
		try {
			$this->service( $plugins, true )->execute(
				self::action(
					'plugin',
					array(
						'bulk_action' => 'policy-automatic',
						'identifiers' => array( 'public/public.php' ),
					)
				)
			);
			self::fail( 'Providers without webhooks must not accept Automatic policy.' );
		} catch ( BulkPackageActionFailure $failure ) {
			self::assertSame( 'webhook_unavailable', $failure->reason );
		}
	}

	public function test_release_automatic_policy_uses_native_updates_without_webhook_capability(): void {
		$release = BulkActionPackage::make( 'release/release.php', 'fixture' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins = new BulkActionPluginRepository( array( 'release/release.php' => $release ) );

		$result = $this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-automatic',
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $plugins->policy );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $plugins->snapshots[0]['source'] );
	}

	public function test_queue_updates_admits_eligible_packages_and_reports_skips_and_busy_rows(): void {
		$eligible = BulkActionPackage::make( 'eligible/eligible.php', 'fixture' );
		$disabled = BulkActionPackage::make( 'disabled/disabled.php', 'fixture' );
		$disabled->set_deployment_policy( DeploymentPolicy::DISABLED );
		$missing             = BulkActionPackage::make( 'missing/missing.php', 'missing-provider' );
		$plugins             = new BulkActionPluginRepository(
			array(
				'disabled/disabled.php' => $disabled,
				'eligible/eligible.php' => $eligible,
				'missing/missing.php'   => $missing,
			)
		);
		$coordinator         = new BulkActionCoordinator();
		$coordinator->result = array(
			'queued'        => 0,
			'busy'          => 1,
			'runner_status' => 'not_required',
		);

		$result = $this->service( $plugins, true, $coordinator )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'queue-update',
					'identifiers' => array(
						'eligible/eligible.php',
						'disabled/disabled.php',
						'missing/missing.php',
					),
				)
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
		$disabled = BulkActionPackage::make( 'disabled/disabled.php', 'fixture' );
		$disabled->set_deployment_policy( DeploymentPolicy::DISABLED );
		$missing     = BulkActionPackage::make( 'missing/missing.php', 'missing-provider' );
		$plugins     = new BulkActionPluginRepository(
			array(
				'disabled/disabled.php' => $disabled,
				'missing/missing.php'   => $missing,
			)
		);
		$coordinator = new BulkActionCoordinator();

		$result = $this->service( $plugins, true, $coordinator )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'queue-update',
					'identifiers' => array(
						'disabled/disabled.php',
						'missing/missing.php',
					),
				)
			)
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
		$release = BulkActionPackage::make( 'release/release.php', 'missing-provider', true, 'missing-profile' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins     = new BulkActionPluginRepository( array( 'release/release.php' => $release ) );
		$coordinator = new BulkActionCoordinator();

		$result = $this->service( $plugins, false, $coordinator )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'queue-update',
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( array( 'release_source' => 1 ), $result->skipped_by_reason );
		self::assertSame( array(), $coordinator->targets );
	}

	public function test_deployment_requests_reject_duplicate_identifiers(): void {
		$identifiers = array( 'example/example.php', 'example/example.php' );
		try {
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::QUEUE_UPDATE,
					'identifiers' => $identifiers,
				)
			);
			self::fail( 'Duplicate bulk selections must be rejected.' );
		} catch ( \InvalidArgumentException ) {
			$this->addToAssertionCount( 1 );
		}
	}

	public function test_queue_and_policy_requests_accept_twenty_and_reject_twenty_one_identifiers(): void {
		$accepted = array_map( static fn ( int $index ): string => "package-$index/package-$index.php", range( 1, 20 ) );
		$rejected = array_map( static fn ( int $index ): string => "package-$index/package-$index.php", range( 1, 21 ) );
		foreach ( array( BulkPackageAction::QUEUE_UPDATE, BulkPackageAction::POLICY_DISABLED ) as $operation ) {
			$action = self::action(
				'plugin',
				array(
					'bulk_action' => $operation,
					'identifiers' => $accepted,
				)
			);
			self::assertCount( 20, $action->identifiers );

			try {
				self::action(
					'plugin',
					array(
						'bulk_action' => $operation,
						'identifiers' => $rejected,
					)
				);
				self::fail( 'Deployment selections above twenty must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_activation_requests_accept_two_hundred_and_reject_two_hundred_and_one_identifiers(): void {
		$accepted = array_map( static fn ( int $index ): string => "package-$index/package-$index.php", range( 1, 200 ) );
		$rejected = array_map( static fn ( int $index ): string => "package-$index/package-$index.php", range( 1, 201 ) );
		foreach ( BulkPackageAction::plugin_activation_operations() as $operation ) {
			$action = self::action(
				'plugin',
				array(
					'bulk_action' => $operation,
					'identifiers' => $accepted,
				)
			);
			self::assertCount( 200, $action->identifiers );

			try {
				self::action(
					'plugin',
					array(
						'bulk_action' => $operation,
						'identifiers' => $rejected,
					)
				);
				self::fail( 'Activation selections above two hundred must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_request_rejects_malformed_and_wrong_type_identifiers(): void {
		foreach (
			array(
				array( 'plugin', ' example/example.php' ),
				array( 'plugin', 'example//example.php' ),
				array( 'plugin', 'example/../example.php' ),
				array( 'plugin', 'example/example.zip' ),
				array( 'theme', 'example/theme' ),
				array( 'package', 'example' ),
			) as [$package_type, $identifier]
		) {
			try {
				self::action(
					$package_type,
					array(
						'bulk_action' => 'queue-update',
						'identifiers' => array( $identifier ),
					)
				);
				self::fail( 'Malformed package identifiers and types must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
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
			try {
				$this->parsed_form_action( 'plugin', $identifier, $fields );
				self::fail( 'A selected target needs its exact scalar lifetime token field.' );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_bracket_safe_form_transport_does_not_authorize_a_stale_lifetime(): void {
		$identifier = 'example/a[b].php';
		$package    = BulkActionPackage::make( $identifier, 'fixture' );
		$plugins    = new BulkActionPluginRepository( array( $identifier => $package ) );
		$stale      = 'fixture:R_example:22222222-2222-4222-8222-222222222222';
		$action     = $this->parsed_form_action(
			'plugin',
			$identifier,
			array(
				'ran_booster[adoption_tokens][' . hash( 'sha256', $identifier ) . ']' => $stale,
			)
		);
		self::assertSame( $stale, $action->adoption_tokens[ $identifier ] );
		try {
			$this->service( $plugins )->execute( $action );
			self::fail( 'Transport encoding must not replace exact adoption comparison.' );
		} catch ( \RAN\Admin\BulkPackageActionFailure $failure ) {
			self::assertSame( 'stale', $failure->reason );
			self::assertSame( array(), $plugins->snapshots );
			self::assertNull( $plugins->policy );
		}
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

	/** @param array<string, mixed> $input */
	private static function action( string $package_type, array $input ): BulkPackageAction {
		$tokens = array();
		foreach ( is_array( $input['identifiers'] ?? null ) ? $input['identifiers'] : array() as $identifier ) {
			if ( is_string( $identifier ) ) {
				$tokens[ hash( 'sha256', $identifier ) ] = BulkActionPackage::$tokens[ $identifier ] ?? 'fixture:R_fixture:11111111-1111-4111-8111-111111111111';
			}
		}
		return BulkPackageAction::from_input( $package_type, $input + array( 'adoption_tokens' => $tokens ) );
	}

	/** @param array<string, mixed> $input */
	private function expect_invalid_bulk_action( string $package_type, array $input ): void {
		try {
			self::action( $package_type, $input );
			self::fail( 'The invalid bulk action should have been rejected.' );
		} catch ( \InvalidArgumentException ) {
			$this->addToAssertionCount( 1 );
		}
	}

	public function test_queue_update_skips_booster_self_selection_without_blocking_eligible_packages(): void {
		$eligible    = BulkActionPackage::make( 'eligible/eligible.php', 'fixture' );
		$plugins     = new BulkActionPluginRepository( array( 'eligible/eligible.php' => $eligible ) );
		$coordinator = new BulkActionCoordinator();

		$result = $this->service( $plugins, true, $coordinator )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'queue-update',
					'identifiers' => array(
						'ran-booster/ran-booster.php',
						'eligible/eligible.php',
					),
				)
			)
		);

		self::assertSame( 1, $result->queued );
		self::assertSame( array( 'self_update' => 1 ), $result->skipped_by_reason );
		self::assertCount( 1, $coordinator->targets );
	}

	public function test_mutating_actions_use_the_updater_lock_while_queued_updates_do_not(): void {
		$policy_package = BulkActionPackage::make( 'policy/policy.php', 'fixture' );
		$active_package = BulkActionPackage::make( 'active/active.php', 'fixture' );
		$queue_package  = BulkActionPackage::make( 'queue/queue.php', 'fixture' );
		$plugins        = new BulkActionPluginRepository(
			array(
				'policy/policy.php' => $policy_package,
				'active/active.php' => $active_package,
				'queue/queue.php'   => $queue_package,
			)
		);
		$coordinator    = new BulkActionCoordinator();
		$lock           = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::exactly( 2 ) )->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->expects( self::exactly( 2 ) )->method( 'release' )->with( 'bulk-lock' )->willReturn( true );
		$this->updater_lock = $lock;
		$service            = $this->service( $plugins, true, $coordinator );

		$policy     = $service->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'policy/policy.php' ),
				)
			)
		);
		$activation = $service->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::ACTIVATE_PLUGINS,
					'identifiers' => array( 'active/active.php' ),
				)
			)
		);
		$queue      = $service->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => BulkPackageAction::QUEUE_UPDATE,
					'identifiers' => array( 'queue/queue.php' ),
				)
			)
		);

		self::assertTrue( '' === $policy->error_code );
		self::assertTrue( '' === $activation->error_code );
		self::assertSame( 1, $queue->queued );
		self::assertCount( 1, $coordinator->targets );
	}

	public function test_updater_lock_contention_fails_closed_before_bulk_policy_mutation(): void {
		$plugins = new BulkActionPluginRepository(
			array( 'policy/policy.php' => BulkActionPackage::make( 'policy/policy.php', 'fixture' ) )
		);
		$lock    = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )
			->method( 'acquire' )
			->willThrowException( new \RuntimeException( 'busy' ) );
		$lock->expects( self::never() )->method( 'release' );
		$this->updater_lock = $lock;

		$result = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'policy/policy.php' ),
				)
			)
		);

		self::assertSame( 'unavailable', $result->error_code );
		self::assertSame( array(), $plugins->snapshots );
	}

	public function test_updater_lock_release_failure_does_not_report_bulk_mutation_success(): void {
		$plugins = new BulkActionPluginRepository(
			array( 'policy/policy.php' => BulkActionPackage::make( 'policy/policy.php', 'fixture' ) )
		);
		$lock    = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'bulk-lock' )->willReturn( false );
		$this->updater_lock = $lock;

		$result = $this->service( $plugins )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'policy/policy.php' ),
				)
			)
		);

		self::assertSame( 'unavailable', $result->error_code );
		self::assertCount( 1, $plugins->snapshots );
	}

	public function test_enabling_a_disabled_release_package_requests_exactly_one_fresh_check(): void {
		$release = BulkActionPackage::make( 'release/release.php', 'fixture' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release->set_deployment_policy( DeploymentPolicy::DISABLED );
		$other = BulkActionPackage::make( 'other/other.php', 'fixture' );
		$other->set_source( PackageSource::RELEASE_ASSET, 2 );
		$other->set_deployment_policy( DeploymentPolicy::DISABLED );
		$plugins = new BulkActionPluginRepository(
			array(
				'release/release.php' => $release,
				'other/other.php'     => $other,
			)
		);

		$this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-automatic',
					'identifiers' => array( 'release/release.php', 'other/other.php' ),
				)
			)
		);

		self::assertSame( array( 'update_plugins' ), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	/** @return iterable<string, array{PackageSource, DeploymentPolicy, string}> */
	public static function no_recheck_cases(): iterable {
		yield 'disabling a branch package' => array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, 'policy-disabled' );
		yield 'disabled to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, 'policy-disabled' );
		yield 'manual to automatic' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, 'policy-automatic' );
		yield 'enabling a branch package' => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, 'policy-manual' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'no_recheck_cases' )]
	public function test_other_policy_changes_do_not_request_a_check( PackageSource $source, DeploymentPolicy $before, string $bulk_action ): void {
		$package = BulkActionPackage::make( 'release/release.php', 'fixture' );
		if ( PackageSource::RELEASE_ASSET === $source ) {
			$package->set_source( $source, 2 );
		}
		$package->set_deployment_policy( $before );
		$plugins = new BulkActionPluginRepository( array( 'release/release.php' => $package ) );

		$this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => $bulk_action,
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	/** @return iterable<string, array{DeploymentPolicy}> */
	public static function disabling_cases(): iterable {
		yield 'manual to disabled' => array( DeploymentPolicy::MANUAL );
		yield 'automatic to disabled' => array( DeploymentPolicy::AUTOMATIC );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'disabling_cases' )]
	public function test_disabling_release_packages_clears_the_update_cache_once( DeploymentPolicy $before ): void {
		$packages = array();
		foreach ( array( 'release/release.php', 'other/other.php' ) as $file ) {
			$packages[ $file ] = BulkActionPackage::make( $file, 'fixture' );
			$packages[ $file ]->set_source( PackageSource::RELEASE_ASSET, 2 );
			$packages[ $file ]->set_deployment_policy( $before );
		}

		$this->service( new BulkActionPluginRepository( $packages ), true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'release/release.php', 'other/other.php' ),
				)
			)
		);

		self::assertSame( array( 'update_plugins' ), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_an_unchanged_policy_does_not_request_a_check(): void {
		$release = BulkActionPackage::make( 'release/release.php', 'fixture' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release->set_deployment_policy( DeploymentPolicy::DISABLED );
		$plugins          = new BulkActionPluginRepository( array( 'release/release.php' => $release ) );
		$plugins->changed = 0;

		$this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-manual',
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_an_unchanged_disabling_does_not_clear_the_update_cache(): void {
		$release = BulkActionPackage::make( 'release/release.php', 'fixture' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugins          = new BulkActionPluginRepository( array( 'release/release.php' => $release ) );
		$plugins->changed = 0;

		$this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_a_failed_cache_clear_does_not_block_disabling(): void {
		$GLOBALS['ran_booster_recheck_failure'] = true;
		$release                                = BulkActionPackage::make( 'release/release.php', 'fixture' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugins = new BulkActionPluginRepository( array( 'release/release.php' => $release ) );

		$result = $this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-disabled',
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->policy );
	}

	public function test_a_failed_check_request_does_not_block_the_policy_change(): void {
		$GLOBALS['ran_booster_recheck_failure'] = true;
		$release                                = BulkActionPackage::make( 'release/release.php', 'fixture' );
		$release->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release->set_deployment_policy( DeploymentPolicy::DISABLED );
		$plugins = new BulkActionPluginRepository( array( 'release/release.php' => $release ) );

		$result = $this->service( $plugins, true )->execute(
			self::action(
				'plugin',
				array(
					'bulk_action' => 'policy-manual',
					'identifiers' => array( 'release/release.php' ),
				)
			)
		);

		self::assertSame( 1, $result->changed );
		self::assertSame( DeploymentPolicy::MANUAL, $plugins->policy );
	}

	private function service(
		?BulkActionPluginRepository $plugins = null,
		bool $register_provider = false,
		?BulkActionCoordinator $coordinator = null
	): BulkPackageActionService {
		$policies = new ProviderSecretPolicyCatalog();
		$secrets  = new SecretsFile( null, array(), $policies );
		$registry = new ProviderRegistry( array(), $policies );
		if ( $register_provider ) {
			$registry->register( new ExternalFixtureProvider( 'fixture' ) );
		}
		return new BulkPackageActionService(
			$plugins ?? new BulkActionPluginRepository(),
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
		string $provider,
		bool $is_private = false,
		?string $credential_id = null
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

		$token = $provider . ':R_' . rawurlencode( dirname( $identifier ) ) . ':11111111-1111-4111-8111-111111111111';
		$package->set_adoption_token( $token );
		self::$tokens[ $identifier ] = $token;
		return $package;
	}

	protected function runtime_slug(): string {
		return dirname( $this->identifier );
	}

	public function get_identifier(): mixed {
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
	public function booster_plugin_from_file( $file ) {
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

	/** @return Package */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( $stylesheet ) {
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
