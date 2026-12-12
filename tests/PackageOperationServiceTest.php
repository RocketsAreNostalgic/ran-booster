<?php

declare(strict_types=1);

namespace RAN\Tests;

require_once __DIR__ . '/Support/WPError.php';
require_once __DIR__ . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once __DIR__ . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/Activity/ActivityConnection.php';
require_once __DIR__ . '/Activity/ActivityWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;
use RAN\Activity\ActivityStore;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\PackageAdminController;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageFolderMismatch;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRepositoryChangeRejected;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WordPress\ManagedReleaseConfiguration;

require_once __DIR__ . '/Support/WordPressTestStubs.php';

final class PackageOperationServiceTest extends TestCase {

	/** @return list<array{string, bool}> */
	public static function operation_matrix(): array {
		return array(
			array( 'install-plugin', true ),
			array( 'install-theme', true ),
			array( 'edit-plugin', false ),
			array( 'edit-theme', false ),
			array( 'update-plugin', true ),
			array( 'update-theme', true ),
			array( 'unlink-plugin', false ),
			array( 'unlink-theme', false ),
			array( 'unlink-delete-plugin', false ),
			array( 'unlink-delete-theme', false ),
		);
	}

	public function test_initial_target_identity_is_exact_and_only_allowed_for_real_installs(): void {
		$command = PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin', array( 'expected_identifier' => 'example/Main.php' ) ) );
		self::assertSame( 'example/Main.php', $command->expected_identifier );
		self::assertNull( $command->identifier );
		self::assertSame( 'example', PackageOperation::from_input( 'install-theme', $this->input( 'install-theme', array( 'expected_identifier' => 'example' ) ) )->expected_identifier );
		foreach ( array(
			array( 'install-plugin', array( 'expected_identifier' => 'other/main.php' ) ),
			array( 'install-plugin', array( 'expected_identifier' => 'example' ) ),
			array( 'install-theme', array( 'expected_identifier' => 'example/main.php' ) ),
			array(
				'install-plugin',
				array(
					'expected_identifier' => 'example/main.php',
					'dry-run'             => '1',
				),
			),
			array( 'edit-plugin', array( 'expected_identifier' => 'example/main.php' ) ),
			array( 'update-plugin', array( 'expected_identifier' => 'example/main.php' ) ),
			array( 'install-plugin', array( 'expected_identifier' => array( 'example/main.php' ) ) ),
		) as [$action, $input] ) {
			try {
				PackageOperation::from_input( $action, $this->input( $action, $input ) );
				self::fail( 'An invalid initial identity must refuse.' );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertNotSame( '', $failure->getMessage() );
			}
		}
	}

	#[DataProvider( 'operation_matrix' )]
	public function test_the_explicit_operation_matrix_classifies_deployments( string $action, bool $deployment ): void {
		$operation = PackageOperation::from_input( action: $action, input: $this->input( $action ) );

		self::assertSame( $deployment, $operation->is_deployment() );
		self::assertSame( str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme', $operation->package_type );
	}

	public function test_reinstall_after_save_deploys_the_authoritative_edited_package_and_returns_to_settings(): void {
		$package = $this->plugin();
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$coordinator = new OperationCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $package );

		$redirect = $dashboard->post_package_operation(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'          => DeploymentPolicy::MANUAL->value,
					'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
					'reinstall_after_save'       => '1',
				)
			)
		);

		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator->calls );
		self::assertInstanceOf( PackageOperation::class, $coordinator->last_command );
		self::assertSame( 'update', $coordinator->last_command->operation );
		self::assertTrue( $coordinator->last_command->has_expected_package() );
		self::assertSame( DeploymentPolicy::MANUAL, $coordinator->last_command->expected_package['deployment_policy'] );
		self::assertSame( 'manual', $package->get_deployment_policy()->value );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'update', $query['ran_booster_result'] );
		self::assertSame( 'example/example.php', $query['package'] );
	}

	public function test_a_skipped_repository_check_redirects_with_the_signed_unverified_marker(): void {
		$package   = $this->plugin();
		$dashboard = $this->dashboard( new OperationCoordinator(), $package );

		$redirect = $dashboard->post_package_operation(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
					'repository_check_skipped' => '1',
				)
			)
		);

		self::assertIsString( $redirect );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $package->get_deployment_policy() );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'edit-unverified', $query['ran_booster_result'] );
		self::assertSame( 'example/example.php', $query['package'] );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|plugin|edit-unverified|example/example.php'
			)
		);
	}

	/** @return array<string, array{string, string}> */
	public static function skipped_check_saves(): array {
		return array(
			'provider unavailable' => array( '1', 'edit-unverified' ),
			'provider rate limit'  => array( 'rate_limited', 'edit-rate-limited' ),
		);
	}

	#[DataProvider( 'skipped_check_saves' )]
	public function test_a_save_from_the_stored_record_redirects_with_its_signed_marker_and_no_branch_check( string $marker, string $result ): void {
		$dashboard = $this->dashboard( new OperationCoordinator(), $this->plugin() );

		$redirect = $dashboard->post_package_operation(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'        => DeploymentPolicy::DISABLED->value,
					'repository_check_skipped' => $marker,
				)
			)
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $result, $query['ran_booster_result'] );
		self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'], 'ran-booster-package-success|plugin|' . $result . '|example/example.php' ) );
		self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $query );
	}

	public function test_a_rate_limited_stored_save_signs_the_provider_code_and_retry_time_into_its_redirect(): void {
		$dashboard = $this->dashboard( new OperationCoordinator(), $this->plugin() );
		$retry_at  = time() + 3540;

		$redirect = $dashboard->post_package_operation(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'           => DeploymentPolicy::DISABLED->value,
					'repository_check_skipped'    => 'rate_limited',
					'repository_check_rate_limit' => array(
						'code'     => 'gh',
						'retry_at' => $retry_at,
					),
				)
			)
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'edit-rate-limited', $query['ran_booster_result'] );
		self::assertSame( 'gh', $query['ran_booster_retry_provider'] ?? null );
		self::assertSame( (string) $retry_at, $query['ran_booster_retry_at'] ?? null );
		self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'], 'ran-booster-package-retry|plugin|edit-rate-limited|gh|' . $retry_at . '|example/example.php' ) );
	}

	public function test_the_dashboard_names_the_provider_in_the_notice_after_a_rate_limited_stored_save(): void {
		$providers = new \RAN\RepositoryProvider\ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'gh' ) ) );
		$dashboard = $this->dashboard( new OperationCoordinator(), $this->plugin(), $providers );
		$retry_at  = time() + 3540;
		$redirect  = $dashboard->post_package_operation(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'           => DeploymentPolicy::DISABLED->value,
					'repository_check_skipped'    => 'rate_limited',
					'repository_check_rate_limit' => array(
						'code'     => 'gh',
						'retry_at' => $retry_at,
					),
				)
			)
		);
		self::assertIsString( $redirect );

		// The settings page that the redirect opens shows its notice through the Dashboard's own controller.
		$_GET       = $this->redirect_query( $redirect );
		$controller = ( new \ReflectionProperty( Dashboard::class, 'package_admin' ) )->getValue( $dashboard );
		self::assertInstanceOf( PackageAdminController::class, $controller );
		self::assertNotNull( $controller->add_success_notice( $dashboard, 'plugin' ) );
		$messages = $dashboard->messages;
		self::assertSame(
			'Your settings were saved using the repository details Booster already had. <time datetime="' . gmdate( 'Y-m-d\\TH:i:s\\Z', $retry_at ) . '" data-ran-booster-rate-limit="Fixture provider">Fixture provider is limiting lookups from this site. Try again in about 59 minutes.</time>',
			end( $messages )['message'] ?? null
		);
	}

	/** @return array<string, array{string, string}> */
	public static function disabled_save_packages(): array {
		return array(
			'plugin' => array( 'plugin', 'example/example.php' ),
			'theme'  => array( 'theme', 'example' ),
		);
	}

	#[DataProvider( 'disabled_save_packages' )]
	public function test_saving_updates_disabled_still_redirects_with_normal_saved_result_and_post_save_branch_check( string $type, string $identifier ): void {
		if ( 'plugin' === $type ) {
			$package = $this->plugin();
		} else {
			$package = new OperationTheme( 'example' );
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		}
		$action    = 'edit-' . $type;
		$dashboard = $this->dashboard(
			new OperationCoordinator(),
			$package instanceof Plugin ? $package : $this->plugin( 'other/other.php', 'R_other' ),
			theme: $package instanceof Theme ? $package : null
		);

		$redirect = $dashboard->post_package_operation(
			$action,
			$this->input(
				$action,
				array(
					'deployment_policy'        => DeploymentPolicy::DISABLED->value,
					'repository_check_skipped' => 'updates_disabled',
				)
			)
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'edit', $query['ran_booster_result'] );
		self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'], 'ran-booster-package-success|' . $type . '|edit|' . $identifier ) );
		self::assertArrayHasKey( 'ran_booster_repository_branch_check', $query );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_repository_branch_nonce'] ?? '',
				PackageAdminController::repository_branch_check_action( $package, $type )
			)
		);

		$_GET   = $query;
		$notice = $this->invoke_package_success_notice( $dashboard, $type );
		self::assertSame(
			array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			),
			$notice
		);
		self::assertSame(
			array(
				array(
					'type'          => 'success',
					'message'       => 'plugin' === $type ? 'Plugin was successfully saved.' : 'Theme was successfully saved.',
					'saved_package' => $identifier,
					'saved_type'    => $type,
				),
			),
			$dashboard->messages
		);
	}

	public function test_an_ordinary_edit_save_redirects_with_the_plain_edit_marker(): void {
		$dashboard = $this->dashboard( new OperationCoordinator(), $this->plugin() );

		$redirect = $dashboard->post_package_operation(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array( 'deployment_policy' => DeploymentPolicy::AUTOMATIC->value )
			)
		);

		self::assertIsString( $redirect );
		self::assertSame( 'edit', $this->redirect_query( $redirect )['ran_booster_result'] );
	}

	public function test_a_branch_save_returns_with_the_saved_notice_and_a_fresh_branch_check(): void {
		$package   = $this->plugin();
		$dashboard = $this->dashboard( new OperationCoordinator(), $package );
		$checks    = array();

		foreach ( array( DeploymentPolicy::AUTOMATIC, DeploymentPolicy::MANUAL ) as $policy ) {
			$redirect = $dashboard->post_package_operation(
				'edit-plugin',
				$this->input(
					'edit-plugin',
					array(
						'deployment_policy'          => $policy->value,
						'expected_deployment_policy' => $package->get_deployment_policy()->value,
					)
				)
			);

			self::assertIsString( $redirect );
			self::assertSame( $policy, $package->get_deployment_policy() );
			$query = $this->redirect_query( $redirect );
			self::assertSame( 'ran-booster-plugins', $query['page'] );
			self::assertSame( 'example/example.php', $query['package'] );
			self::assertSame( 'edit', $query['ran_booster_result'] );
			self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'], 'ran-booster-package-success|plugin|edit|example/example.php' ) );
			self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $query['ran_booster_repository_branch_check'] );
			self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_repository_branch_nonce'], PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ) );
			$checks[] = $query['ran_booster_repository_branch_check'];
		}
		self::assertNotSame( $checks[0], $checks[1], 'Each save asks the provider again instead of reusing the last check.' );
	}

	public function test_a_release_save_schedules_a_post_save_release_check_for_plugins_and_themes_unless_skipped(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			if ( 'plugin' === $type ) {
				$package = $this->plugin();
			} else {
				$package = new OperationTheme( 'example' );
				$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			}
			$package->set_source( PackageSource::RELEASE_ASSET, 2 );
			$dashboard = $this->dashboard(
				new OperationCoordinator(),
				$package instanceof Plugin ? $package : $this->plugin( 'other/other.php', 'R_other' ),
				theme: $package instanceof Theme ? $package : null
			);
			$action    = 'edit-' . $type;
			$checks    = array();

			foreach ( array(
				array(
					'credential_id'     => 'cred-next',
					'deployment_policy' => 'manual',
				),
				array(
					'credential_id'     => 'cred-next',
					'deployment_policy' => 'automatic',
				),
			) as $changes ) {
				$redirect = $dashboard->post_package_operation(
					$action,
					$this->input(
						$action,
						array(
							'expected_source'            => PackageSource::RELEASE_ASSET->value,
							'expected_source_revision'   => '2',
							'expected_credential_id'     => (string) $package->get_credential_id(),
							'expected_deployment_policy' => $package->get_deployment_policy()->value,
						) + $changes
					)
				);

				self::assertIsString( $redirect, $type );
				$query = $this->redirect_query( $redirect );
				self::assertSame( 'edit', $query['ran_booster_result'] );
				self::assertSame( $changes['credential_id'], $package->get_credential_id() );
				self::assertSame( $changes['deployment_policy'], $package->get_deployment_policy()->value );
				self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $query );
				self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $query['ran_booster_release_save_check'] );
				self::assertSame(
					1,
					\wp_verify_nonce(
						$query['_ran_booster_release_save_nonce'],
						PackageAdminController::release_check_action( $package, $type, $query['ran_booster_release_save_check'] )
					)
				);
				$other_token = '0000000000000000' === $query['ran_booster_release_save_check']
					? '1111111111111111'
					: '0000000000000000';
				self::assertFalse(
					\wp_verify_nonce(
						$query['_ran_booster_release_save_nonce'],
						PackageAdminController::release_check_action( $package, $type, $other_token )
					),
					'The post-save release nonce must stay bound to its issued token.'
				);
				$checks[] = $query['ran_booster_release_save_check'];
			}
			self::assertNotSame( $checks[0], $checks[1], 'Each release save issues a fresh check token.' );

			$disabled_save = $dashboard->post_package_operation(
				$action,
				$this->input(
					$action,
					array(
						'expected_source'            => PackageSource::RELEASE_ASSET->value,
						'expected_source_revision'   => '2',
						'expected_credential_id'     => (string) $package->get_credential_id(),
						'expected_deployment_policy' => $package->get_deployment_policy()->value,
						'credential_id'              => (string) $package->get_credential_id(),
						'deployment_policy'          => 'disabled',
						'repository_check_skipped'   => 'updates_disabled',
					)
				)
			);
			self::assertIsString( $disabled_save, $type );
			$disabled_query = $this->redirect_query( $disabled_save );
			self::assertSame( 'edit', $disabled_query['ran_booster_result'] );
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{16}\z/', $disabled_query['ran_booster_release_save_check'] ?? '' );

			$rate_limited = $dashboard->post_package_operation(
				$action,
				$this->input(
					$action,
					array(
						'expected_source'            => PackageSource::RELEASE_ASSET->value,
						'expected_source_revision'   => '2',
						'expected_credential_id'     => (string) $package->get_credential_id(),
						'expected_deployment_policy' => 'disabled',
						'credential_id'              => (string) $package->get_credential_id(),
						'deployment_policy'          => 'disabled',
						'repository_check_skipped'   => 'rate_limited',
					)
				)
			);
			self::assertIsString( $rate_limited, $type );
			$rate_limited_query = $this->redirect_query( $rate_limited );
			self::assertSame( 'edit-rate-limited', $rate_limited_query['ran_booster_result'] );
			self::assertArrayNotHasKey( 'ran_booster_release_save_check', $rate_limited_query );
		}
	}

	public function test_successful_package_operations_preserve_bounded_return_context(): void {
		require_once __DIR__ . '/Support/WordPressTestStubs.php';

		$cases = array(
			array( 'install-plugin', array(), 'ran-booster-plugins-create', false ),
			array( 'install-plugin', array( 'install_another' => '1' ), 'ran-booster-plugins-create', false ),
			array( 'edit-plugin', array(), 'ran-booster-plugins', true ),
			array( 'update-plugin', array(), 'ran-booster-plugins', true ),
		);
		foreach ( $cases as [$action, $overrides, $page, $settings] ) {
			$_GET = array(
				'page'            => $page,
				'return_type'     => 'plugin',
				'return_s'        => ' filtered ',
				'return_provider' => 'bb',
				'return_source'   => 'branch',
				'return_policy'   => 'manual',
				'provider'        => 'gh',
				'return_url'      => 'https://evil.test/',
				'source_view'     => 'release_asset',
			);
			if ( $settings ) {
				$_GET['package'] = 'example/example.php';
			}
			$dashboard = $this->dashboard( new OperationCoordinator() );
			$redirect  = $dashboard->post_package_operation( $action, $this->input( $action, $overrides ) );
			self::assertIsString( $redirect, $action );
			$query = $this->redirect_query( $redirect );
			self::assertSame( 'plugin', $query['return_type'], $action );
			self::assertSame( 'filtered', $query['return_s'], $action );
			self::assertSame( 'bb', $query['return_provider'], $action );
			self::assertSame( 'branch', $query['return_source'], $action );
			self::assertSame( 'manual', $query['return_policy'], $action );
			self::assertArrayNotHasKey( 'return_url', $query );
			self::assertSame( 'edit-plugin' === $action ? 'release_asset' : null, $query['source_view'] ?? null );
			if ( isset( $overrides['install_another'] ) ) {
				self::assertSame( 'gh', $query['provider'] );
				self::assertSame( '1', $query['open_picker'] );
			}
			self::assertSame( 'edit-plugin' === $action, isset( $query['ran_booster_repository_branch_check'] ), $action );
		}
		$_GET = array();
	}

	public function test_direct_and_invalid_return_context_fall_back_to_unfiltered_parent(): void {
		foreach ( array(
			array(),
			array(
				'return_type'     => 'theme',
				'return_s'        => 'wrong type',
				'return_provider' => 'bb',
			),
			array(
				'return_type'   => 'plugin',
				'return_s'      => array( 'invalid' ),
				'return_source' => 'bogus',
				'return_policy' => 'bogus',
				'return_url'    => 'https://evil.test/',
			),
		) as $context ) {
			$_GET      = array_merge(
				array(
					'page'    => 'ran-booster-plugins',
					'package' => 'example/example.php',
				),
				$context
			);
			$dashboard = $this->dashboard( new OperationCoordinator() );
			$redirect  = $dashboard->post_package_operation( 'edit-plugin', $this->input( 'edit-plugin' ) );
			self::assertIsString( $redirect );
			$query = $this->redirect_query( $redirect );
			self::assertSame( 'ran-booster-plugins', $query['page'] );
			self::assertSame( 'plugin', $query['return_type'] );
			foreach ( array( 'return_s', 'return_provider', 'return_source', 'return_policy', 'return_url' ) as $key ) {
				self::assertArrayNotHasKey( $key, $query );
			}
		}
		$_GET = array();
	}

	public function test_failed_save_never_produces_arepository_branch_check_redirect(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$input     = $this->input(
			'edit-plugin',
			array( 'expected_branch' => 'older-branch' )
		);

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 'ran_booster_package_edit_conflict', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_edit_failed', $dashboard->messages[0]['feedback'] );
		self::assertSame( 'Package settings changed after this page was loaded. No settings were saved. Review the refreshed current settings, then resubmit your attempted changes.', $dashboard->messages[0]['message'] );

		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_failed_reinstall_keeps_the_saved_settings_notice_beside_the_deployment_error(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => str_repeat( 'f', 32 ),
			'outcome_code'   => 'provider_failed',
		);
		$dashboard           = $this->dashboard( $coordinator );

		self::assertFalse(
			$dashboard->post_package_operation(
				'edit-plugin',
				$this->input( 'edit-plugin', array( 'reinstall_after_save' => '1' ) )
			)
		);
		self::assertSame( 'info', $dashboard->messages[0]['type'] );
		self::assertStringContainsString( 'settings were saved', $dashboard->messages[0]['message'] );
		self::assertSame( 'error', $dashboard->messages[1]['type'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[1]['feedback'] );
	}

	#[DataProvider( 'conflicting_branch_operations' )]
	public function test_branch_admission_refuses_another_release_owner_before_writing( string $action ): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$themes->package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$database         = new RepositorySourceGuardDatabase();
		$database->rows[] = (object) array(
			'type'                   => 2,
			'package'                => 'release-owner',
			'source'                 => 'release_asset',
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
		);
		$lock             = new OperationUpdaterLock();
		$service          = $this->service( $plugins, $themes, new OperationCoordinator(), $lock, $database );
		try {
			$service->execute( PackageOperation::from_input( $action, $this->input( $action, array( 'dry-run' => '1' ) ) ) );
			self::fail( 'The destination Release owner must prevent adoption or reassignment.' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( 'release-owner', $failure->getMessage() );
			self::assertNull( $plugins->stored );
			self::assertNull( $themes->stored );
			self::assertSame( array(), $plugins->edited );
			self::assertSame( array(), $themes->edited );
			self::assertSame( array( 'acquire', 'release:fixture-lock' ), $lock->events );
		}
	}

	/** @return list<array{string}> */
	public static function conflicting_branch_operations(): array {
		return array( array( 'install-plugin' ), array( 'install-theme' ), array( 'edit-plugin' ), array( 'edit-theme' ) );
	}

	#[DataProvider( 'recheck_edit_cases' )]
	public function test_edit_clears_the_update_cache_only_when_updates_are_turned_on_or_off_for_a_release_package( PackageSource $source, DeploymentPolicy $before, DeploymentPolicy $after, bool $expected ): void {
		$GLOBALS['ran_booster_recheck_deleted']                      = array();
		$GLOBALS['ran_booster_recheck_set']                          = array();
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'checked'  => array(
				'example/example.php'     => '1.0.0',
				'unrelated/unrelated.php' => '2.0.0',
			),
			'response' => array(
				'example/example.php'     => (object) array( 'new_version' => '1.1.0' ),
				'unrelated/unrelated.php' => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		unset( $GLOBALS['ran_booster_recheck_failure'], $GLOBALS['ran_booster_recheck_write_failure'], $GLOBALS['ran_booster_recheck_write_result'] );
		$plugin = $this->plugin();
		$plugin->set_source( $source, 1 );
		$plugin->set_deployment_policy( $before );
		$service = $this->service( new OperationPluginRepository( $plugin ), new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );

		$edit = PackageOperation::from_input(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'          => $after->value,
					'expected_deployment_policy' => $before->value,
					'expected_source'            => $source->value,
				)
			)
		);

		self::assertSame( 'edited', $service->execute( $edit )['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		$stored = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertSame( $expected ? 1 : 0, count( $GLOBALS['ran_booster_recheck_set'] ) );
		self::assertSame( ! $expected, array_key_exists( 'example/example.php', $stored->response ) );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $stored->response );
		self::assertSame( '1.0.0', $stored->checked['example/example.php'] );
	}

	/** @return iterable<string, array{PackageSource, DeploymentPolicy, DeploymentPolicy, bool}> */
	public static function recheck_edit_cases(): iterable {
		yield 'release disabled to manual' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::MANUAL, true );
		yield 'release manual to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED, true );
		yield 'release automatic to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, DeploymentPolicy::DISABLED, true );
		yield 'release manual to automatic' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC, false );
		yield 'release disabled to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::DISABLED, false );
		yield 'branch manual to disabled' => array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED, false );
		yield 'branch disabled to manual' => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, DeploymentPolicy::MANUAL, false );
	}

	public function test_link_edit_and_unlink_use_the_explicit_repositories(): void {
		$plugin      = $this->plugin();
		$plugins     = new OperationPluginRepository( $plugin );
		$themes      = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$coordinator = new OperationCoordinator();
		$service     = $this->service( $plugins, $themes, $coordinator );

		$link = PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin', array( 'dry-run' => '1' ) ) );
		self::assertSame( 'linked', $service->execute( $link )['status'] );
		self::assertSame( 'owner/example', (string) $plugins->stored?->get_repository() );

		$edit = PackageOperation::from_input( 'edit-plugin', $this->input( 'edit-plugin' ) );
		self::assertSame( 'edited', $service->execute( $edit )['status'] );
		self::assertSame( 'R_example', $plugins->edited['provider_repository_id'] );
		self::assertSame( PackageSource::BRANCH->value, $plugins->edited['expected_source'] );
		self::assertSame( 1, $plugins->edited['expected_source_revision'] );

		$unlink = PackageOperation::from_input( 'unlink-plugin', $this->input( 'unlink-plugin' ) );
		self::assertSame( 'unlinked', $service->execute( $unlink )['status'] );
		self::assertSame( 'example/example.php', $plugins->unlinked );
		self::assertSame( 0, $coordinator->calls );
	}

	public function test_link_treats_the_same_release_managed_target_as_already_managed(): void {
		$plugins                       = new OperationPluginRepository( $this->plugin() );
		$plugins->fresh_after_mutation = $this->plugin();
		$plugins->fresh_after_mutation->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'release', true, 'existing-access' ) );
		$plugins->fresh_after_mutation->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugins->fresh_after_mutation->set_source( PackageSource::RELEASE_ASSET, 7 );
		$plugins->adoption_result = PackageMutationResult::conflict(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_adoption_conflict',
			'Booster found existing package management data. No package changes were made.'
		);
		$dashboard                = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() )
		);

		$redirect = $dashboard->post_package_operation(
			'install-plugin',
			$this->input( 'install-plugin', array( 'dry-run' => '1' ) )
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'ran-booster-plugins', $query['page'] );
		self::assertSame( 'already-managed', $query['ran_booster_result'] );
		self::assertSame( 'example/example.php', $query['ran_booster_package'] );
		self::assertSame( 'example/example.php', $query['package'] );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|plugin|already-managed|example/example.php'
			)
		);
		$_GET   = $query;
		$notice = $this->invoke_package_success_notice( $dashboard, 'plugin' );
		self::assertSame(
			array(
				'operation'  => 'already-managed',
				'identifier' => 'example/example.php',
			),
			$notice
		);
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertSame( 'Plugin is already installed and managed by Booster. No package settings were changed.', $dashboard->messages[0]['message'] );
	}

	public function test_link_keeps_mismatched_existing_management_as_storage_failure(): void {
		$plugins                       = new OperationPluginRepository( $this->plugin() );
		$plugins->fresh_after_mutation = $this->plugin();
		$plugins->fresh_after_mutation->set_repository( new ManagedRepository( 'gh', 'owner/other', 'R_other', 'main' ) );
		$plugins->adoption_result = PackageMutationResult::conflict(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_adoption_conflict',
			'Booster found existing package management data. No package changes were made.'
		);
		$service                  = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);

		try {
			$service->execute(
				PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin', array( 'dry-run' => '1' ) ) )
			);
			self::fail( 'A mismatched managed package must not be reported as linked.' );
		} catch ( \RAN\Storage\PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id() );
		}
	}

	public function test_link_and_edit_use_the_shared_updater_lock(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$lock    = new OperationUpdaterLock();
		$service = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator(),
			$lock
		);

		$service->execute(
			PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin', array( 'dry-run' => '1' ) ) )
		);
		$service->execute(
			PackageOperation::from_input( 'edit-plugin', $this->input( 'edit-plugin' ) )
		);

		self::assertSame(
			array( 'acquire', 'release:fixture-lock', 'acquire', 'release:fixture-lock' ),
			$lock->events
		);
	}

	#[DataProvider( 'link_and_edit_actions' )]
	public function test_updater_lock_contention_prevents_link_and_edit( string $action ): void {
		$plugins         = new OperationPluginRepository( $this->plugin() );
		$lock            = new OperationUpdaterLock();
		$lock->available = false;
		$service         = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator(),
			$lock
		);

		try {
			$service->execute( PackageOperation::from_input( $action, $this->input( $action, array( 'dry-run' => '1' ) ) ) );
			self::fail( 'Lock contention must reject the package mutation.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Another package operation is in progress.', $failure->getMessage() );
			self::assertNull( $plugins->stored );
			self::assertSame( array(), $plugins->edited );
		}
	}

	public function test_repository_replacement_requires_a_new_adoption_before_any_write(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$service = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );
		foreach (
			array(
				'different repository id' => array( 'gh', 'R_other' ),
				'different provider'      => array( 'bb', 'R_example' ),
			) as $case => [$provider, $repository_id]
		) {
			try {
				$service->execute(
					PackageOperation::from_input(
						'edit-plugin',
						$this->input(
							'edit-plugin',
							array(
								'provider'               => $provider,
								'provider_repository_id' => $repository_id,
							)
						)
					)
				);
				self::fail( 'A repository replacement must not edit the current adoption: ' . $case );
			} catch ( PackageRepositoryChangeRejected $failure ) {
				self::assertStringContainsString( 'Stop managing', $failure->getMessage(), $case );
				self::assertSame( array(), $plugins->edited, $case );
			}
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_dashboard_explains_a_rejected_repository_change_without_a_generic_reference(): void {
		foreach (
			array(
				'different repository id' => array( 'gh', 'R_other' ),
				'different provider'      => array( 'bb', 'R_example' ),
			) as $case => [$provider, $repository_id]
		) {
			$dashboard = $this->dashboard( new OperationCoordinator() );
			$input     = $this->input(
				'edit-plugin',
				array(
					'provider'               => $provider,
					'provider_repository_id' => $repository_id,
				)
			);

			self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ), $case );
			self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'], $case );
			self::assertCount( 1, $dashboard->messages, $case );
			self::assertSame( 'error', $dashboard->messages[0]['type'], $case );
			self::assertSame( 'ran_booster_package_repository_change_rejected', $dashboard->messages[0]['code'], $case );
			self::assertSame( 'To use a different Git provider or repository, stop managing this package and adopt it again.', $dashboard->messages[0]['message'], $case );
			self::assertStringNotContainsString( 'Reference:', $dashboard->messages[0]['message'], $case );
			unset( $GLOBALS['ran_booster_test_status_header'] );

			$messages = $dashboard->messages;
			require_once __DIR__ . '/Support/WordPressTestStubs.php';
			ob_start();
			require dirname( __DIR__ ) . '/views/notices.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<div data-feedback-key="package_edit_failed" role="alert" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error"', $html, $case );
			self::assertStringContainsString( '<p>To use a different Git provider or repository, stop managing this package and adopt it again.</p>', $html, $case );
		}
	}

	public function test_other_edit_failures_keep_the_generic_reference_notice(): void {
		$plugin = $this->plugin();
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugin->set_subdirectory( 'packages/example' );
		$dashboard = $this->dashboard( new OperationCoordinator(), $plugin );
		$input     = $this->input(
			'edit-plugin',
			array(
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => '2',
				'expected_subdirectory'    => 'packages/example',
			)
		);

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'Reference: ran_booster_manual_action_failed.', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	/** @return list<array{string}> */
	public static function link_and_edit_actions(): array {
		return array(
			array( 'install-plugin' ),
			array( 'edit-plugin' ),
		);
	}

	/** @return list<array{string}> */
	public static function edit_actions(): array {
		return array(
			array( 'edit-plugin' ),
			array( 'edit-theme' ),
		);
	}

	#[DataProvider( 'edit_actions' )]
	public function test_edit_rejects_missing_malformed_and_stale_expected_snapshots_before_writing( string $action ): void {
		foreach (
			array(
				'missing'            => static function ( array $input ): array {
					unset( $input['expected_repository'] );
					return $input;
				},
				'malformed'          => static function ( array $input ): array {
					$input['expected_source_revision'] = '01';
					return $input;
				},
				'missing_lifetime'   => static function ( array $input ): array {
					unset( $input['expected_adoption_token'] );
					return $input;
				},
				'malformed_lifetime' => static function ( array $input ): array {
					$input['expected_adoption_token'] = 'gh:R_example:broken';
					return $input;
				},
				'departed_lifetime'  => static function ( array $input ): array {
					$input['expected_adoption_token'] = 'gh:R_example:22222222-2222-4222-8222-222222222222';
					return $input;
				},
				'stale'              => static function ( array $input ): array {
					$input['expected_branch'] = 'older-branch';
					return $input;
				},
			) as $case => $change
		) {
			$package = 'edit-plugin' === $action ? $this->plugin() : new OperationTheme( 'example' );
			if ( $package instanceof Theme ) {
				$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			}
			$plugins = new OperationPluginRepository( $this->plugin() );
			$themes  = new OperationThemeRepository( $package instanceof Theme ? $package : new OperationTheme( 'example' ) );
			if ( $package instanceof Plugin ) {
				$plugins = new OperationPluginRepository( $package );
			}
			$service = $this->service( $plugins, $themes, new OperationCoordinator() );
			$result  = $service->execute( PackageOperation::from_input( $action, $change( $this->input( $action ) ) ) );

			self::assertSame( 'conflict', $result['status'], $case );
			self::assertTrue( array_key_exists( 'package', $result ) );
			self::assertSame( $package, $result['package'], $case );
			self::assertSame( array(), 'edit-plugin' === $action ? $plugins->edited : $themes->edited, $case );
		}
	}

	public function test_dashboard_keeps_astale_edit_on_the_form_with_apersistent_conflict(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$input     = $this->input( 'edit-plugin', array( 'expected_branch' => 'older-branch' ) );

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_package_edit_conflict', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'No settings were saved.', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'resubmit your attempted changes', $dashboard->messages[0]['message'] );

		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_updater_lock_release_failure_does_not_report_link_success(): void {
		$plugins          = new OperationPluginRepository( $this->plugin() );
		$lock             = new OperationUpdaterLock();
		$lock->releasable = false;
		$service          = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator(),
			$lock
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'The package operation lock could not be released.' );
		$service->execute(
			PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin', array( 'dry-run' => '1' ) ) )
		);
	}

	public function test_release_adoption_reads_back_as_uncertain_when_lock_release_acknowledgement_fails(): void {
		$plugins          = new OperationPluginRepository( $this->plugin() );
		$lock             = new OperationUpdaterLock();
		$lock->releasable = false;
		$service          = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator(), $lock );
		$operation        = PackageOperation::from_input(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'           => '1',
					'exact_identifier'  => '1',
					'file'              => 'example/example.php',
					'deployment_policy' => 'disabled',
				)
			)
		);

		$result = $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true );

		self::assertSame( 'uncertain', $result['status'] );
		self::assertSame( $plugins->package, $result['package'] );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->package->get_source() );
		self::assertSame( 1, $plugins->package->get_source_revision() );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->package->get_deployment_policy() );
	}

	public function test_release_adoption_does_not_write_when_readiness_refuses(): void {
		$plugins   = new OperationPluginRepository( $this->plugin() );
		$service   = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );
		$operation = PackageOperation::from_input(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'           => '1',
					'exact_identifier'  => '1',
					'file'              => 'example/example.php',
					'deployment_policy' => 'disabled',
				)
			)
		);

		try {
			$service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => false );
			self::fail( 'Readiness refusal must prevent release adoption.' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( 'not ready', $failure->getMessage() );
		}
		self::assertSame( 0, $plugins->release_adoptions );
	}

	public function test_release_adoption_does_not_write_when_the_target_disappears_during_readiness(): void {
		$plugins   = new OperationPluginRepository( $this->plugin() );
		$service   = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );
		$operation = PackageOperation::from_input(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'           => '1',
					'exact_identifier'  => '1',
					'file'              => 'example/example.php',
					'deployment_policy' => 'disabled',
				)
			)
		);

		try {
			$service->adopt_release(
				$operation,
				new ManagedReleaseConfiguration( 'example', 'example.php' ),
				static function () use ( $plugins ): bool {
					$plugins->installed = false;

					return true;
				}
			);
		} catch ( \RuntimeException $failure ) {
			// The re-read is allowed to expose a normal vanished-target failure.
			self::assertNotSame( '', $failure->getMessage() );
		}

		self::assertSame( 0, $plugins->release_adoptions );
	}

	public function test_release_adoption_does_not_write_when_the_updater_lock_token_changes_during_readiness(): void {
		$plugins   = new OperationPluginRepository( $this->plugin() );
		$lock      = new OperationUpdaterLock();
		$service   = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator(), $lock );
		$operation = PackageOperation::from_input(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'           => '1',
					'exact_identifier'  => '1',
					'file'              => 'example/example.php',
					'deployment_policy' => 'disabled',
				)
			)
		);

		try {
			$service->adopt_release(
				$operation,
				new ManagedReleaseConfiguration( 'example', 'example.php' ),
				static function () use ( $lock ): bool {
					$lock->token = 'replaced-lock';

					return true;
				}
			);
		} catch ( \RuntimeException $failure ) {
			// Losing the lock is an expected refusal path.
			self::assertNotSame( '', $failure->getMessage() );
		}

		self::assertSame( 0, $plugins->release_adoptions );
	}

	#[DataProvider( 'release_adoption_targets' )]
	public function test_release_adoption_links_the_installed_plugin_or_theme_only_after_readiness( string $type ): void {
		$plugins   = new OperationPluginRepository(
			'plugin' === $type ? $this->plugin() : $this->plugin( 'other/other.php', 'R_other' )
		);
		$themes    = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$service   = $this->service( $plugins, $themes, new OperationCoordinator() );
		$operation = PackageOperation::from_input(
			'install-' . $type,
			$this->input(
				'install-' . $type,
				array(
					'dry-run'           => '1',
					'exact_identifier'  => '1',
					'deployment_policy' => 'disabled',
				)
			)
		);

		$result = $service->adopt_release(
			$operation,
			new ManagedReleaseConfiguration( 'example', 'plugin' === $type ? 'example.php' : 'style.css' ),
			static fn (): bool => true
		);

		self::assertSame( 'linked', $result['status'] );
		self::assertSame( PackageSource::RELEASE_ASSET, $result['package']->get_source() );
		self::assertSame( DeploymentPolicy::DISABLED, $result['package']->get_deployment_policy() );
		self::assertSame( 'plugin' === $type ? 1 : 0, $plugins->release_adoptions );
		self::assertSame( 'theme' === $type ? 1 : 0, $themes->release_adoptions );
		self::assertSame( 'plugin' === $type ? $plugins->package : $themes->package, $result['package'] );
	}

	/** @return iterable<string, array{string}> */
	public static function release_adoption_targets(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	public function test_theme_link_edit_and_unlink_use_the_explicit_repositories(): void {
		$plugins     = new OperationPluginRepository( $this->plugin() );
		$themes      = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$coordinator = new OperationCoordinator();
		$service     = $this->service( $plugins, $themes, $coordinator );

		$link = PackageOperation::from_input( 'install-theme', $this->input( 'install-theme', array( 'dry-run' => '1' ) ) );
		self::assertSame( 'linked', $service->execute( $link )['status'] );
		self::assertSame( 'owner/example', (string) $themes->stored?->get_repository() );

		$edit = PackageOperation::from_input( 'edit-theme', $this->input( 'edit-theme' ) );
		self::assertSame( 'edited', $service->execute( $edit )['status'] );
		self::assertSame( 'R_example', $themes->edited['provider_repository_id'] );

		$unlink = PackageOperation::from_input( 'unlink-theme', $this->input( 'unlink-theme' ) );
		self::assertSame( 'unlinked', $service->execute( $unlink )['status'] );
		self::assertSame( 'example', $themes->unlinked );
		self::assertSame( 0, $coordinator->calls );
	}

	public function test_release_managed_package_retains_its_repository_identity_while_updating_access_and_policy(): void {
		$plugin = $this->plugin( 'example/example.php', 'R_release' );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/release', 'R_release', 'stable', true, 'old-access' ) );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);

		$input = $this->input(
			'edit-plugin',
			array(
				'provider'                        => 'bb',
				'repository'                      => 'forged/repository',
				'provider_repository_id'          => 'forged-id',
				'branch'                          => 'forged-branch',
				'subdirectory'                    => 'forged/subdirectory',
				'credential_id'                   => 'new-access',
				'deployment_policy'               => DeploymentPolicy::AUTOMATIC->value,
				'expected_provider'               => 'gh',
				'expected_provider_repository_id' => 'R_release',
				'expected_adoption_token'         => 'gh:R_release:11111111-1111-4111-8111-111111111111',
				'expected_repository'             => 'owner/release',
				'expected_branch'                 => 'stable',
				'expected_credential_id'          => 'old-access',
				'expected_subdirectory'           => '',
				'expected_private'                => '1',
				'expected_package_slug'           => 'example',
				'expected_deployment_policy'      => DeploymentPolicy::MANUAL->value,
				'expected_source'                 => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision'        => 2,
			)
		);
		self::assertSame( 'edited', $service->execute( PackageOperation::from_input( 'edit-plugin', $input ) )['status'] );
		self::assertSame( 'gh', $plugins->edited['provider'] );
		self::assertSame( 'owner/release', (string) $plugins->edited['repository'] );
		self::assertSame( 'R_release', $plugins->edited['provider_repository_id'] );
		self::assertSame( 'stable', $plugins->edited['branch'] );
		self::assertTrue( $plugins->edited['private'] );
		self::assertNull( $plugins->edited['subdirectory'] );
		self::assertSame( 'new-access', $plugins->edited['credential_id'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $plugins->edited['deployment_policy'] );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $plugins->edited['expected_source'] );
		self::assertSame( 2, $plugins->edited['expected_source_revision'] );
		self::assertSame(
			'unlinked',
			$service->execute(
				PackageOperation::from_input(
					'unlink-plugin',
					$this->input(
						'unlink-plugin',
						array(
							'expected_source_revision' => '2',
							'expected_adoption_token'  => 'gh:R_release:11111111-1111-4111-8111-111111111111',
						)
					)
				)
			)['status']
		);
		self::assertSame( 'example/example.php', $plugins->unlinked );
	}

	public function test_legacy_release_managed_package_with_subdirectory_cannot_be_edited(): void {
		$plugin = $this->plugin();
		$plugin->set_subdirectory( 'packages/example' );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);
		$input   = $this->input(
			'edit-plugin',
			array(
				'expected_subdirectory'    => 'packages/example',
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => 2,
			)
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'must return to Branch first' );
		$service->execute( PackageOperation::from_input( 'edit-plugin', $input ) );
	}

	public function test_link_only_returns_the_disabled_package_read_back(): void {
		$plugins   = new OperationPluginRepository( $this->plugin() );
		$service   = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);
		$operation = PackageOperation::from_input(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'           => '1',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			)
		);

		$result = $service->execute( $operation );

		self::assertSame( 'linked', $result['status'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertSame( DeploymentPolicy::DISABLED, $result['package']->get_deployment_policy() );
		self::assertSame( $plugins->stored, $result['package'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_link_only_adoption_enforces_fresh_branch_source_gate_under_lock(): void {
		require_once __DIR__ . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$connection                                    = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                      = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options']       = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_test_home_url']          = 'https://example.com';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array(
				'branch_sources'         => true,
				'branch_sources_address' => 'example.com',
			)
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled test-only database boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $query ): string {
				return $query;
			}
			public function get_var(): ?string {
				return $GLOBALS['ran_booster_general_preference_raw'];
			}
		};
		try {
			// Warm the cached option as allowed, then pause in the database before execute() runs.
			self::assertFalse( \RAN\Deployment\PackageSourceGate::pauses( PackageSource::BRANCH ), 'Cached option starts allowed.' );
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
			self::assertFalse( \RAN\Deployment\PackageSourceGate::pauses( PackageSource::BRANCH ), 'Cached read still appears allowed.' );

			$plugins   = new OperationPluginRepository( $this->plugin() );
			$themes    = new OperationThemeRepository( new OperationTheme( 'example' ) );
			$lock      = new OperationUpdaterLock();
			$guard     = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
			$service   = new PackageOperationService(
				$plugins,
				$themes,
				new OperationCoordinator(),
				new PackageRemovalService( $plugins, $themes, new OperationRemovalGateway(), new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts' ), $lock ),
				$lock,
				$guard,
				$activity
			);
			$operation = PackageOperation::from_input(
				'install-plugin',
				$this->input(
					'install-plugin',
					array(
						'dry-run'           => '1',
						'deployment_policy' => DeploymentPolicy::DISABLED->value,
					)
				)
			);

			try {
				$service->execute( $operation );
				self::fail( 'Paused branch sources must refuse link-only adoption.' );
			} catch ( DeploymentCheckFailure $failure ) {
				self::assertSame( \RAN\Deployment\DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code );
			}

			self::assertNull( $plugins->stored, 'Paused branch sources must not persist an adoption record.' );
			self::assertCount( 1, $connection->inserted );
			$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
			self::assertCount( 1, $completions );
			self::assertSame( 'skipped', $completions[0]['args'][0] );
			self::assertSame( \RAN\Deployment\DeploymentOutcome::CODE_SOURCE_PAUSED, $completions[0]['args'][1] );
		} finally {
			unset(
				$GLOBALS['ran_booster_activity_options'],
				$GLOBALS['ran_booster_test_environment_type'],
				$GLOBALS['ran_booster_test_home_url'],
				$GLOBALS['ran_booster_general_preference_raw'],
				$GLOBALS['wpdb']
			);
		}
	}

	/** @return iterable<string, array{string, string, string, ?string}> Type, package slug input, subdirectory, the source named in the refusal (null when the folder matches). */
	public static function connected_folder_checks(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield $type . ' at the repository root, same folder' => array( $type, 'example', '', null );
			yield $type . ' in a subfolder, same folder' => array( $type, 'example', 'plugins/example', null );
			yield $type . ' in a subfolder, same folder in another case' => array( $type, 'example', 'plugins/Example', null );
			yield $type . ' at the repository root, another folder' => array( $type, 'forms', '', 'owner/example' );
			yield $type . ' in a subfolder, another folder' => array( $type, 'example', 'plugins/forms-v2', 'plugins/forms-v2' );
		}
	}

	#[DataProvider( 'connected_folder_checks' )]
	public function test_connecting_an_installed_package_checks_the_folder_its_source_installs_as( string $type, string $slug, string $subdirectory, ?string $source ): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$service = $this->service( $plugins, $themes, new OperationCoordinator() );
		$action  = 'install-' . $type;
		$input   = $this->input(
			$action,
			array(
				'dry-run'          => '1',
				'exact_identifier' => '1',
				'package_slug'     => $slug,
				'subdirectory'     => $subdirectory,
				'file'             => 'example/example.php',
				'stylesheet'       => 'example',
			)
		);

		try {
			$result = $service->execute( PackageOperation::from_input( $action, $input ) );
			self::assertNull( $source, 'A mismatched folder must be refused.' );
			self::assertSame( 'linked', $result['status'] );
		} catch ( PackageFolderMismatch $failure ) {
			self::assertSame( array( 'example', $source, 'forms' === $slug ? 'forms' : basename( $subdirectory ) ), array( $failure->folder, $failure->source, $failure->slug ) );
			// Nothing is stored for a refused connection.
			self::assertNull( 'plugin' === $type ? $plugins->stored : $themes->stored );
		}
	}

	public function test_an_installed_folder_that_keeps_its_case_matches_its_exact_source_name_only(): void {
		// PackageDirectory compares admitted names exactly: a source names the installed folder as it is, or in the lower case a new install would use.
		foreach ( array(
			'tnyGmaps' => true,
			'tnygmaps' => false,
		) as $source => $linked ) {
			$plugins = new OperationPluginRepository( $this->plugin( 'tnyGmaps/tnyGmaps.php' ) );
			$service = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );
			$input   = $this->input(
				'install-plugin',
				array(
					'dry-run'          => '1',
					'exact_identifier' => '1',
					'file'             => 'tnyGmaps/tnyGmaps.php',
					'package_slug'     => 'tnyGmaps',
					'subdirectory'     => 'plugins/' . $source,
				)
			);
			try {
				$service->execute( PackageOperation::from_input( 'install-plugin', $input ) );
				self::assertTrue( $linked, $source );
			} catch ( PackageFolderMismatch $failure ) {
				self::assertFalse( $linked, $source );
				self::assertSame( array( 'tnyGmaps', 'plugins/tnygmaps', 'tnygmaps' ), array( $failure->folder, $failure->source, $failure->slug ) );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_folder_mismatch_shows_its_sentence_for_a_plugin_and_for_a_theme(): void {
		require_once __DIR__ . '/Support/WordPressTestStubs.php';
		foreach ( array(
			'plugin' => 'This plugin is in the folder example, but plugins/forms-v2 would install as forms-v2.',
			'theme'  => 'This theme is in the folder example, but plugins/forms-v2 would install as forms-v2.',
		) as $type => $sentence ) {
			$dashboard = $this->dashboard( new OperationCoordinator() );
			$input     = $this->input(
				'install-' . $type,
				array(
					'dry-run'          => '1',
					'exact_identifier' => '1',
					'subdirectory'     => 'plugins/forms-v2',
				)
			);

			self::assertFalse( $dashboard->post_package_operation( 'install-' . $type, $input ), $type );
			self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'], $type );
			self::assertCount( 1, $dashboard->messages, $type );
			self::assertSame( $sentence, $dashboard->messages[0]['message'], $type );
			self::assertSame( 'package_install_failed', $dashboard->messages[0]['feedback'], $type );
			unset( $GLOBALS['ran_booster_test_status_header'] );
		}
	}

	public function test_link_only_preserves_mixed_case_installed_package_slugs(): void {
		$plugins = new OperationPluginRepository( $this->plugin( 'tnyGmaps/tnyGmaps.php' ) );
		$themes  = new OperationThemeRepository( new OperationTheme( 'tnyGmaps' ) );
		$service = $this->service( $plugins, $themes, new OperationCoordinator() );

		$plugin_input = $this->input(
			'install-plugin',
			array(
				'dry-run'      => '1',
				'package_slug' => 'tnyGmaps',
			)
		);
		$theme_input  = $this->input(
			'install-theme',
			array(
				'dry-run'      => '1',
				'package_slug' => 'tnyGmaps',
			)
		);

		self::assertSame( 'linked', $service->execute( PackageOperation::from_input( 'install-plugin', $plugin_input ) )['status'] );
		self::assertSame( 'linked', $service->execute( PackageOperation::from_input( 'install-theme', $theme_input ) )['status'] );
		self::assertSame( 'tnyGmaps', $plugins->requested_slug );
		self::assertSame( 'tnyGmaps', $themes->requested_slug );
	}

	public function test_connecting_by_name_finds_the_lower_case_folder_its_source_installs_as(): void {
		// Connecting by name applies installed_folder_matches(): the source name exactly, else its lower-case new-install form.
		foreach ( array(
			'myplugin'   => array( 'MyPlugin', 'myplugin' ),
			'MyPlugin'   => array( 'MyPlugin', 'MyPlugin' ),
			'other-name' => array( 'MyPlugin', null ),
		) as $installed => [ $source, $found ] ) {
			$plugins             = new OperationPluginRepository( $this->plugin( $installed . '/' . $installed . '.php' ) );
			$themes              = new OperationThemeRepository( new OperationTheme( $installed ) );
			$plugins->exact_slug = true;
			$themes->exact_slug  = true;
			$service             = $this->service( $plugins, $themes, new OperationCoordinator() );
			foreach ( array(
				'plugin' => $plugins,
				'theme'  => $themes,
			) as $type => $repository ) {
				$input = $this->input(
					'install-' . $type,
					array(
						'dry-run'      => '1',
						'package_slug' => $source,
					)
				);
				try {
					self::assertSame( 'linked', $service->execute( PackageOperation::from_input( 'install-' . $type, $input ) )['status'], $type . ' ' . $installed );
					self::assertSame( $found, $repository->requested_slug, $type . ' ' . $installed );
				} catch ( PluginNotFound | ThemeNotFound ) {
					self::assertNull( $found, $type . ' ' . $installed );
					self::assertNull( $repository->stored, $type . ' ' . $installed );
				}
			}
		}
	}

	public function test_actual_install_and_update_use_only_the_coordinator(): void {
		$coordinator = new OperationCoordinator();
		$service     = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		foreach ( array( 'install-plugin', 'install-theme', 'update-plugin', 'update-theme' ) as $action ) {
			$result = $service->execute( PackageOperation::from_input( $action, $this->input( $action ) ) );
			self::assertSame( 'succeeded', $result['status'] );
			self::assertTrue( array_key_exists( 'outcome_code', $result ) );
			self::assertSame( 'deployed', $result['outcome_code'] );
			self::assertTrue( array_key_exists( 'correlation_id', $result ) );
			self::assertSame( str_repeat( 'a', 32 ), $result['correlation_id'] );
			self::assertTrue( array_key_exists( 'package', $result ) );
			self::assertInstanceOf( Package::class, $result['package'] );
		}
		self::assertSame( 4, $coordinator->calls );
	}

	public function test_connect_replaces_through_the_coordinator_and_reads_back_the_connected_package(): void {
		$coordinator = new OperationCoordinator();
		$plugins     = new OperationPluginRepository( $this->plugin() );
		$service     = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), $coordinator );

		$result = $service->connect( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ), 'example/example.php', static fn (): bool => true );

		self::assertSame( 'succeeded', $result['status'] );
		self::assertSame( 'example/example.php', $coordinator->connected );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( $plugins->package, $result['package'] ?? null );
	}

	public function test_connecting_a_package_already_managed_never_replaces_its_files(): void {
		$coordinator                = new OperationCoordinator();
		$plugins                    = new OperationPluginRepository( $this->plugin( 'example/example.php', 'R_other' ) );
		$plugins->management_record = true;
		$service                    = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), $coordinator );

		$result = $service->connect( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ), 'example/example.php', static fn (): bool => true );

		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null );
	}

	public function test_a_link_only_connect_must_name_its_working_copy_with_updates_disabled(): void {
		$service   = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);
		$operation = PackageOperation::from_input(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'          => '1',
					'exact_identifier' => '1',
				)
			)
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'The connect operation is invalid.' );
		$service->connect( $operation, 'other/other.php', static fn (): bool => true );
	}

	public function test_connect_refuses_plugin_identifiers_unsupported_by_safe_identifier_policy_before_admission(): void {
		$coordinator = new OperationCoordinator();
		$service     = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		foreach ( array( 'my-plugin/a&b.php', 'my-plugin/m%20ain.php' ) as $identifier ) {
			try {
				$service->connect(
					PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ),
					$identifier,
					static fn (): bool => true
				);
				self::fail( 'Unsupported plugin identifier must refuse before deployment admission: ' . $identifier );
			} catch ( \RuntimeException $failure ) {
				self::assertSame(
					'This plugin filename is not supported by Booster\'s safe-identifier policy and cannot be connected.',
					$failure->getMessage(),
					$identifier
				);
			}

			try {
				$service->connect(
					PackageOperation::from_input(
						'install-plugin',
						$this->input(
							'install-plugin',
							array(
								'dry-run'           => '1',
								'exact_identifier'  => '1',
								'file'              => $identifier,
								'deployment_policy' => 'disabled',
							)
						)
					),
					$identifier,
					static fn (): bool => true
				);
				self::fail( 'Link-only connect must also refuse unsupported plugin identifiers: ' . $identifier );
			} catch ( \RuntimeException $failure ) {
				self::assertSame(
					'This plugin filename is not supported by Booster\'s safe-identifier policy and cannot be connected.',
					$failure->getMessage(),
					$identifier
				);
			}
		}

		self::assertSame( 0, $coordinator->calls );
	}

	public function test_already_managed_install_is_reported_as_already_managed(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'         => 'succeeded',
			'correlation_id' => str_repeat( 'a', 32 ),
			'outcome_code'   => 'already_managed',
		);
		$service             = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		$result = $service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );

		self::assertSame( 'already-managed', $result['status'] );
		self::assertTrue( array_key_exists( 'outcome_code', $result ) );
		self::assertSame( 'already_managed', $result['outcome_code'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertInstanceOf( Package::class, $result['package'] );
	}

	public function test_already_managed_install_redirects_to_the_signed_already_managed_warning(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'         => 'succeeded',
			'correlation_id' => str_repeat( 'a', 32 ),
			'outcome_code'   => 'already_managed',
		);
		$dashboard           = $this->dashboard( $coordinator );

		$redirect = $dashboard->post_package_operation( 'install-plugin', $this->input( 'install-plugin' ) );

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'already-managed', $query['ran_booster_result'] );
		self::assertSame( 'example/example.php', $query['ran_booster_package'] );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|plugin|already-managed|example/example.php'
			)
		);
		$_GET = $query;
		self::assertSame(
			array(
				'operation'  => 'already-managed',
				'identifier' => 'example/example.php',
			),
			$this->invoke_package_success_notice( $dashboard, 'plugin' )
		);
		self::assertSame(
			array(
				'type'     => 'warning',
				'feedback' => 'package_already_managed',
				'message'  => 'Plugin is already installed and managed by Booster. No package settings were changed.',
			),
			$dashboard->messages[0]
		);
	}

	public function test_terminal_deployment_failure_returns_only_fixed_safe_data(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'           => 'failed',
			'correlation_id'   => str_repeat( 'b', 32 ),
			'outcome_code'     => 'provider_failed',
			'provider_message' => 'secret-canary-token',
		);
		$service             = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		self::assertSame(
			array(
				'status'         => 'failed',
				'correlation_id' => str_repeat( 'b', 32 ),
				'outcome_code'   => 'provider_failed',
			),
			$service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) )
		);
	}

	/** @return list<array{string, string, string, string|null}> */
	public static function deployment_redirect_matrix(): array {
		return array(
			array( 'install-plugin', 'ran-booster-plugins', 'install', 'example/example.php' ),
			array( 'install-theme', 'ran-booster-themes', 'install', 'example' ),
			array( 'update-plugin', 'ran-booster-plugins', 'update', null ),
			array( 'update-theme', 'ran-booster-themes', 'update', null ),
		);
	}

	#[DataProvider( 'deployment_redirect_matrix' )]
	public function test_dashboard_returns_signed_matching_redirect_after_deployment_success(
		string $action,
		string $page,
		string $result,
		?string $settings_package
	): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );

		$redirect = $dashboard->post_package_operation( $action, $this->input( $action ) );

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( $result, $query['ran_booster_result'] );
		self::assertArrayHasKey( '_ran_booster_notice_nonce', $query );
		self::assertArrayNotHasKey( 'open_picker', $query );
		if ( null === $settings_package ) {
			self::assertArrayNotHasKey( 'package', $query );
		} else {
			self::assertSame( $settings_package, $query['package'] );
		}
	}

	/** @return list<array{string, string, string}> */
	public static function repeat_install_redirect_matrix(): array {
		return array(
			array( 'install-plugin', 'ran-booster-plugins-create', 'example/example.php' ),
			array( 'install-theme', 'ran-booster-themes-create', 'example' ),
		);
	}

	#[DataProvider( 'repeat_install_redirect_matrix' )]
	public function test_dashboard_returns_signed_create_redirect_for_repeat_install( string $action, string $page, string $identifier ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );

		$redirect = $dashboard->post_package_operation(
			$action,
			$this->input( $action, array( 'install_another' => '1' ) )
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( 'install', $query['ran_booster_result'] );
		self::assertSame( $identifier, $query['ran_booster_package'] );
		self::assertSame( 'gh', $query['provider'] );
		self::assertSame( '1', $query['open_picker'] );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|' . ( str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme' ) . '|install|' . $identifier
			)
		);
	}

	#[DataProvider( 'repeat_install_redirect_matrix' )]
	public function test_repeat_create_redirect_consumes_signed_plain_text_notice(
		string $action,
		string $page,
		string $identifier
	): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$redirect  = $dashboard->post_package_operation(
			$action,
			$this->input( $action, array( 'install_another' => '1' ) )
		);
		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		$_GET  = $query;

		$type    = str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme';
		$success = $this->invoke_package_success_notice( $dashboard, $type );

		self::assertSame( $page, $query['page'] );
		self::assertSame( $identifier, $query['ran_booster_package'] );
		self::assertSame(
			array(
				'operation'  => 'install',
				'identifier' => $identifier,
			),
			$success
		);
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'success', $dashboard->messages[0]['type'] );
		self::assertSame(
			'plugin' === $type ? 'Plugin was successfully installed.' : 'Theme was successfully installed.',
			$dashboard->messages[0]['message']
		);
	}

	public function test_forged_get_marker_cannot_create_success_notice(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array(
			'ran_booster_result'        => 'install',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => 'forged',
		);

		$success = $this->invoke_package_success_notice( $dashboard, 'plugin' );

		self::assertNull( $success );
		self::assertSame( array(), $dashboard->messages );
	}

	public function test_forged_already_managed_marker_cannot_create_success_notice(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array(
			'ran_booster_result'        => 'already-managed',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => 'forged',
		);

		self::assertNull( $this->invoke_package_success_notice( $dashboard, 'plugin' ) );
		self::assertSame( array(), $dashboard->messages );
	}

	public function test_signed_success_notice_cannot_be_cross_bound_across_type_operation_or_package(): void {
		$nonce = \wp_create_nonce( 'ran-booster-package-success|plugin|install|example/example.php' );
		$cases = array(
			'type'                      => array( 'theme', 'install', 'example/example.php' ),
			'operation'                 => array( 'plugin', 'update', 'example/example.php' ),
			'already managed operation' => array( 'plugin', 'already-managed', 'example/example.php' ),
			'package'                   => array( 'plugin', 'install', 'other/other.php' ),
		);

		foreach ( $cases as $case => $values ) {
			[ $type, $operation, $identifier ] = $values;
			$dashboard                         = $this->dashboard( new OperationCoordinator() );
			$_GET                              = array(
				'ran_booster_result'        => $operation,
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => $nonce,
			);

			$this->invoke_package_success_notice( $dashboard, $type );

			self::assertSame( array(), $dashboard->messages, $case );
		}
	}

	#[DataProvider( 'edit_actions' )]
	public function test_edit_returns_adistinct_authoritative_repository_reread( string $action ): void {
		$plugin_original = $this->plugin();
		$plugin_fresh    = $this->plugin();
		$theme_original  = new OperationTheme( 'example' );
		$theme_original->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$theme_fresh = new OperationTheme( 'example' );
		$theme_fresh->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$plugins                       = new OperationPluginRepository( $plugin_original );
		$themes                        = new OperationThemeRepository( $theme_original );
		$plugins->fresh_after_mutation = $plugin_fresh;
		$themes->fresh_after_mutation  = $theme_fresh;

		$result = $this->service( $plugins, $themes, new OperationCoordinator() )
			->execute( PackageOperation::from_input( $action, $this->input( $action ) ) );

		$original = 'edit-plugin' === $action ? $plugin_original : $theme_original;
		$fresh    = 'edit-plugin' === $action ? $plugin_fresh : $theme_fresh;
		self::assertSame( 'edited', $result['status'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertSame( $fresh, $result['package'] );
		self::assertNotSame( $original, $result['package'] );
	}

	public function test_failed_post_does_not_reuse_picker_auto_open_marker(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array( 'open_picker' => '1' );
		$_POST     = array( 'ran_booster' => $this->input( 'install-plugin' ) );
		$method    = new \ReflectionMethod( Dashboard::class, 'requested_open_picker' );

		self::assertFalse( $method->invoke( $dashboard ) );

		$_POST = array();
		self::assertTrue( $method->invoke( $dashboard ) );

		$_GET = array();
	}

	public function test_signed_theme_update_marker_adds_fixed_success_notice_without_activation_action(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array(
			'ran_booster_result'        => 'update',
			'ran_booster_package'       => 'example',
			'_ran_booster_notice_nonce' => \wp_create_nonce( 'ran-booster-package-success|theme|update|example' ),
		);

		$this->invoke_package_success_notice( $dashboard, 'theme' );

		self::assertSame(
			array(
				array(
					'type'     => 'success',
					'message'  => 'Theme was successfully updated.',
					'feedback' => 'package_update',
				),
			),
			$dashboard->messages
		);
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( 'plugin', 'example/example.php' ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'theme', 'example' ) )]
	public function test_signed_unverified_edit_marker_reports_only_the_saved_with_warning_outcome( string $type, string $identifier ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array(
			'ran_booster_result'        => 'edit-unverified',
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => \wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit-unverified|' . $identifier ),
		);
		self::assertSame(
			array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			),
			$this->invoke_package_success_notice( $dashboard, $type )
		);
		self::assertSame(
			array(
				array(
					'type'     => 'warning',
					'feedback' => 'package_edit_unverified',
					'message'  => "Your settings were saved using the stored repository details. Booster couldn't recheck them with the Git provider.",
				),
			),
			$dashboard->messages
		);
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( 'plugin', 'example/example.php' ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'theme', 'example' ) )]
	public function test_signed_rate_limited_marker_reports_the_reason_for_each_package_type( string $type, string $identifier ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array(
			'ran_booster_result'        => 'edit-rate-limited',
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => \wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit-rate-limited|' . $identifier ),
		);
		self::assertSame(
			array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			),
			$this->invoke_package_success_notice( $dashboard, $type )
		);
		self::assertSame(
			array(
				array(
					'type'     => 'warning',
					'feedback' => 'package_edit_unverified',
					'message'  => 'Your settings were saved using the repository details Booster already had. The Git provider is limiting lookups from this site. Try again later.',
				),
			),
			$dashboard->messages
		);
		$_GET['_ran_booster_notice_nonce'] = \wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit-unverified|' . $identifier );
		$forged                            = $this->dashboard( new OperationCoordinator() );
		self::assertNull( $this->invoke_package_success_notice( $forged, $type ) );
		self::assertSame( array(), $forged->messages );

		// A signed provider code and retry time print the registry label and minutes inside <time>, so the shared
		// script can show a local clock time.
		$retry_at  = time() + 3540;
		$providers = new \RAN\RepositoryProvider\ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'gh' ) ) );
		$_GET      = array(
			'ran_booster_result'         => 'edit-rate-limited',
			'ran_booster_package'        => $identifier,
			'ran_booster_retry_provider' => 'gh',
			'ran_booster_retry_at'       => (string) $retry_at,
			'_ran_booster_notice_nonce'  => \wp_create_nonce( 'ran-booster-package-retry|' . $type . '|edit-rate-limited|gh|' . $retry_at . '|' . $identifier ),
		);
		$timed     = $this->dashboard( new OperationCoordinator() );
		self::assertNotNull( $this->invoke_package_success_notice( $timed, $type, $providers ) );
		self::assertSame(
			'Your settings were saved using the repository details Booster already had. <time datetime="' . gmdate( 'Y-m-d\\TH:i:s\\Z', $retry_at ) . '" data-ran-booster-rate-limit="Fixture provider">Fixture provider is limiting lookups from this site. Try again in about 59 minutes.</time>',
			$timed->messages[0]['message'] ?? null
		);
		// A changed time or provider code no longer matches the signed tuple.
		foreach ( array(
			'ran_booster_retry_at'       => array( (string) ( $retry_at + 600 ), (string) $retry_at ),
			'ran_booster_retry_provider' => array( 'bb', 'gh' ),
		) as $key => [ $changed, $signed ] ) {
			$_GET[ $key ] = $changed;
			$tampered     = $this->dashboard( new OperationCoordinator() );
			self::assertNull( $this->invoke_package_success_notice( $tampered, $type, $providers ) );
			self::assertSame( array(), $tampered->messages );
			$_GET[ $key ] = $signed;
		}
		// The retry facts cannot be moved into the package identifier of an ordinary result.
		$_GET['_ran_booster_notice_nonce'] = \wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit-rate-limited|' . $identifier . '|gh|' . $retry_at );
		$shifted                           = $this->dashboard( new OperationCoordinator() );
		self::assertNull( $this->invoke_package_success_notice( $shifted, $type, $providers ) );
	}

	public function test_unsigned_unverified_edit_marker_cannot_create_a_notice(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array(
			'ran_booster_result'        => 'edit-unverified',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
		);

		self::assertNull( $this->invoke_package_success_notice( $dashboard, 'plugin' ) );
		self::assertSame( array(), $dashboard->messages );
	}

	/** @return list<array{string, string}> */
	public static function update_redirect_matrix(): array {
		return array(
			array( 'update-plugin', 'ran-booster-plugins' ),
			array( 'update-theme', 'ran-booster-themes' ),
		);
	}

	#[DataProvider( 'update_redirect_matrix' )]
	public function test_updates_ignore_repeat_install_intent( string $action, string $page ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );

		$redirect = $dashboard->post_package_operation(
			$action,
			$this->input( $action, array( 'install_another' => '1' ) )
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( 'update', $query['ran_booster_result'] );
		self::assertArrayNotHasKey( 'provider', $query );
		self::assertArrayNotHasKey( 'open_picker', $query );
	}

	#[DataProvider( 'update_redirect_matrix' )]
	public function test_updates_preserve_normalized_package_list_filters( string $action, string $page ): void {
		$_GET      = array(
			's'        => ' release ',
			'provider' => 'GH',
			'source'   => 'release_asset',
			'policy'   => 'automatic',
			'unsafe'   => '<script>',
		);
		$dashboard = $this->dashboard( new OperationCoordinator() );

		$redirect = $dashboard->post_package_operation( $action, $this->input( $action ) );
		$_GET     = array();

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( 'release', $query['s'] );
		self::assertSame( 'gh', $query['provider'] );
		self::assertSame( 'release_asset', $query['source'] );
		self::assertSame( 'automatic', $query['policy'] );
		self::assertArrayNotHasKey( 'unsafe', $query );
	}

	#[DataProvider( 'update_redirect_matrix' )]
	public function test_settings_reinstall_returns_to_the_same_package_settings_page( string $action, string $page ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );

		$redirect = $dashboard->post_package_operation(
			$action,
			$this->input( $action, array( 'return_to_settings' => '1' ) )
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame(
			str_ends_with( $action, 'plugin' ) ? 'example/example.php' : 'example',
			$query['package']
		);
	}

	public function test_dashboard_keeps_terminal_failure_on_the_form_with_safe_activity_message(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'           => 'failed',
			'correlation_id'   => str_repeat( 'c', 32 ),
			'outcome_code'     => 'provider_failed',
			'provider_message' => 'secret-canary-token',
		);
		$dashboard           = $this->dashboard( $coordinator );

		self::assertFalse(
			$dashboard->post_package_operation(
				'install-theme',
				$this->input( 'install-theme', array( 'install_another' => '1' ) )
			)
		);
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertStringContainsString( 'Git provider could not prepare', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( str_repeat( 'c', 32 ), $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'View deployment activity', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'secret-canary-token', $dashboard->messages[0]['message'] );
	}

	public function test_malformed_deployment_correlation_cannot_fall_through_to_removal_copy(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => 'invalid-correlation',
			'outcome_code'   => 'deletion_failed',
		);
		$dashboard           = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringNotContainsString( 'disabled in Booster', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_explains_an_already_active_deployment(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::contention(
			active_attempt: array(
				'id'             => 42,
				'correlation_id' => str_repeat( 'd', 32 ),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'info', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_deployment_active', $dashboard->messages[0]['code'] );
		self::assertArrayNotHasKey( 'feedback', $dashboard->messages[0], 'A running deployment is not a failure.' );
		self::assertStringContainsString( 'plugin example in state running', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'attempt=42', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'reference=' . str_repeat( 'd', 32 ), $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_tells_the_person_a_started_attempt_was_left_running(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::left_running(
			array(
				'id'             => 44,
				'correlation_id' => str_repeat( 'f', 32 ),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_deployment_left_running', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( 'Deployment attempt left running.', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Reference: <code>' . str_repeat( 'f', 32 ) . '</code>', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'attempt=44', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Reconcile it in Recent Activity', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not safely store', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_pre_admission_failure_does_not_claim_an_attempt_was_left_running(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = new \RuntimeException( 'https://user:token@example.com/private /var/www/secret' );
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringNotContainsString( 'left running', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'token', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( '/var/www', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_explains_that_an_unresolved_deployment_is_not_running(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::contention(
			active_attempt: array(
				'id'             => 43,
				'correlation_id' => str_repeat( 'e', 32 ),
				'state'          => 'needs_attention',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_deployment_active', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( 'could not confirm how an earlier deployment of the plugin example ended', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'No deployment is currently running', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Check the package and allow another attempt', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	/** @return array<string, array{\Closure(): \Throwable, string, string}> */
	public static function coded_perform_failures(): array {
		return array(
			'package storage'          => array( static fn (): \Throwable => \RAN\Storage\PackageStorageFailure::write_failed(), 'update-plugin', 'package_update_failed' ),
			'credential-shaped ref'    => array( static fn (): \Throwable => new \RAN\Deployment\CredentialShapedRef(), 'update-theme', 'package_update_failed' ),
			'refused before admission' => array( static fn (): \Throwable => new \RAN\Deployment\DeploymentCheckFailure( 'source_paused', 'Paused.' ), 'install-plugin', 'package_install_failed' ),
		);
	}

	/** @param \Closure(): \Throwable $failure */
	#[DataProvider( 'coded_perform_failures' )]
	public function test_each_failure_caught_by_perform_carries_its_feedback_key( \Closure $failure, string $action, string $feedback ): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = $failure();
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( $action, $this->input( $action ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( $feedback, $dashboard->messages[0]['feedback'] );
		if ( $coordinator->failure instanceof \RAN\Storage\PackageStorageFailure ) {
			self::assertArrayHasKey( 'recovery_required', $dashboard->messages[0]['data'] );
		}
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_a_saved_package_that_cannot_be_reinstalled_is_an_update_failure(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		// The saved package reads back under another adoption, so Save and reinstall cannot reinstall it.
		$plugins->fresh_after_mutation = $this->plugin( 'example/example.php', 'R_other' );
		$dashboard                     = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$this->service( $plugins, $themes, new OperationCoordinator() )
		);

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->input( 'edit-plugin', array( 'reinstall_after_save' => '1' ) ) ) );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[1]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[1]['feedback'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_an_unlink_and_delete_removal_failure_carries_its_feedback_key(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$input     = $this->input( 'unlink-delete-plugin', array( 'expected_adoption_token' => 'gh:R_example:22222222-2222-4222-8222-222222222222' ) );

		self::assertFalse( $dashboard->post_package_operation( 'unlink-delete-plugin', $input ) );
		unset( $GLOBALS['ran_booster_test_status_header'] );

		self::assertSame( 'ran_booster_package_removal_stale', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_unlink_delete_failed', $dashboard->messages[0]['feedback'] );
	}

	/** @return list<array{string, string, string}> */
	public static function linked_package_settings_redirect_matrix(): array {
		return array(
			array( 'install-plugin', 'ran-booster-plugins', 'example/example.php' ),
			array( 'install-theme', 'ran-booster-themes', 'example' ),
		);
	}

	#[DataProvider( 'linked_package_settings_redirect_matrix' )]
	public function test_standard_dry_run_link_redirects_to_package_settings(
		string $action,
		string $page,
		string $identifier
	): void {
		$standard = $this->dashboard( new OperationCoordinator() );
		$redirect = $standard->post_package_operation(
			$action,
			$this->input( $action, array( 'dry-run' => '1' ) )
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( $identifier, $query['package'] );
		self::assertSame( 'install', $query['ran_booster_result'] );
		self::assertSame( $identifier, $query['ran_booster_package'] );
	}

	public function test_repeat_dry_run_link_redirects_to_create(): void {
		$repeat   = $this->dashboard( new OperationCoordinator() );
		$redirect = $repeat->post_package_operation(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'dry-run'         => '1',
					'install_another' => '1',
				)
			)
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'ran-booster-plugins-create', $query['page'] );
		self::assertSame( 'install', $query['ran_booster_result'] );
		self::assertSame( 'gh', $query['provider'] );
		self::assertSame( '1', $query['open_picker'] );

		$_GET = $query;
		self::assertSame(
			array(
				'operation'  => 'install',
				'identifier' => 'example/example.php',
			),
			$this->invoke_package_success_notice( $repeat, 'plugin' )
		);
	}

	public function test_linking_the_installed_booster_plugin_is_rejected_before_storage(): void {
		$plugin  = $this->plugin( 'ran-booster/ran-booster.php' );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'cannot manage its own plugin files' );
		try {
			$service->execute(
				PackageOperation::from_input(
					'install-plugin',
					$this->input(
						'install-plugin',
						array(
							'dry-run'      => '1',
							'package_slug' => 'ran-booster',
						)
					)
				)
			);
		} finally {
			self::assertNull( $plugins->stored );
		}
	}

	public function test_similar_plugin_name_can_still_be_linked(): void {
		$plugin  = $this->plugin( 'ran-booster-extra/ran-booster.php' );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );

		$result = $service->execute(
			PackageOperation::from_input(
				'install-plugin',
				$this->input(
					'install-plugin',
					array(
						'dry-run'      => '1',
						'package_slug' => 'ran-booster-extra',
					)
				)
			)
		);

		self::assertSame( 'linked', $result['status'] );
		self::assertSame( $plugin, $plugins->stored );
	}

	/** @return list<array{string, array<string, mixed>}> */
	public static function malformed_operations(): array {
		return array(
			array( 'remove-plugin', array() ),
			array( 'install-plugin', array( 'repository' => array() ) ),
			array( 'update-theme', array( 'stylesheet' => array() ) ),
			array( 'unlink-plugin', array() ),
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'malformed_operations' )]
	public function test_malformed_operations_are_rejected( string $action, array $overrides ): void {
		$input = array_merge( $this->input( $action ), $overrides );
		if ( 'unlink-plugin' === $action ) {
			unset( $input['file'] );
		}

		$this->expectException( InvalidArgumentException::class );
		PackageOperation::from_input( $action, $input );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function removal_redirects(): array {
		return array(
			'unlink plugin' => array( 'unlink-plugin', 'ran-booster-plugins', 'unlink', 'example/example.php' ),
			'delete plugin' => array( 'unlink-delete-plugin', 'ran-booster-plugins', 'unlink-and-delete', 'example/example.php' ),
			'unlink theme'  => array( 'unlink-theme', 'ran-booster-themes', 'unlink', 'example' ),
			'delete theme'  => array( 'unlink-delete-theme', 'ran-booster-themes', 'unlink-and-delete', 'example' ),
		);
	}

	#[DataProvider( 'removal_redirects' )]
	public function test_dashboard_returns_each_removal_to_its_ownership_index(
		string $action,
		string $page,
		string $result,
		string $identifier
	): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		if ( str_starts_with( $action, 'unlink-delete-' ) ) {
			if ( str_ends_with( $action, 'plugin' ) ) {
				$plugins->installed = false;
			} else {
				$themes->installed = false;
			}
		}
		$service   = $this->service( $plugins, $themes, new OperationCoordinator() );
		$dashboard = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$service
		);

		$redirect = $dashboard->post_package_operation( $action, $this->input( $action ) );
		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( $result, $query['ran_booster_result'] );
		self::assertSame( $identifier, $query['ran_booster_package'] );
		self::assertArrayNotHasKey( 'package', $query );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|' . ( str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme' ) . '|' . $result . '|' . $identifier
			)
		);
		self::assertSame( array(), $dashboard->messages );
	}

	/** @return iterable<string, array{string, string, string, string, string, ?string}> */
	public static function readopt_unlink_cases(): iterable {
		yield 'plugin with subdirectory on non-github provider' => array(
			'unlink-plugin',
			'ran-booster-plugins-create',
			'example/example.php',
			'bb',
			'workspace/example-monorepo',
			'packages/example',
		);
		yield 'theme at repository root' => array(
			'unlink-theme',
			'ran-booster-themes-create',
			'example',
			'gh',
			'owner/example-theme',
			null,
		);
	}

	#[DataProvider( 'readopt_unlink_cases' )]
	public function test_unlink_with_readopt_captures_verified_stored_record_and_redirects_to_prefilled_install_form(
		string $action,
		string $expected_page,
		string $identifier,
		string $stored_provider,
		string $stored_repository,
		?string $stored_subdirectory
	): void {
		$type   = 'unlink-plugin' === $action ? 'plugin' : 'theme';
		$plugin = $this->plugin();
		$theme  = new OperationTheme( 'example' );
		if ( 'plugin' === $type ) {
			$plugin->set_repository( new ManagedRepository( $stored_provider, $stored_repository, 'R_example', 'main' ) );
			$plugin->set_subdirectory( $stored_subdirectory );
		} else {
			$theme->set_repository( new ManagedRepository( $stored_provider, $stored_repository, 'R_example', 'main' ) );
			$theme->set_subdirectory( $stored_subdirectory );
		}
		$plugins   = new OperationPluginRepository( $plugin );
		$themes    = new OperationThemeRepository( $theme );
		$service   = $this->service( $plugins, $themes, new OperationCoordinator() );
		$dashboard = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$service
		);

		$previous_capabilities                    = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'         => true,
			'update_' . $type . 's'  => true,
			'install_' . $type . 's' => true,
		);
		try {
			// Tampered POST values for provider/repository/subdirectory must be ignored in favour of stored DB record.
			$redirect = $dashboard->post_package_operation(
				$action,
				$this->input(
					$action,
					array(
						'readopt'      => '1',
						'provider'     => 'evil-provider',
						'repository'   => 'evil/tampered',
						'subdirectory' => 'evil/sub',
					)
				)
			);
			self::assertIsString( $redirect );
			$query = $this->redirect_query( $redirect );
			self::assertSame( $expected_page, $query['page'] );
			self::assertSame( 'unlink', $query['ran_booster_result'] );
			self::assertSame( $identifier, $query['ran_booster_package'] );
			self::assertSame( $identifier, $query['connect'] );
			self::assertSame( $stored_provider, $query['provider'] );
			self::assertSame( $stored_repository, $query['repository'] );
			if ( null !== $stored_subdirectory ) {
				self::assertSame( $stored_subdirectory, $query['subdirectory'] );
			} else {
				self::assertArrayNotHasKey( 'subdirectory', $query );
			}
			self::assertSame(
				1,
				\wp_verify_nonce(
					$query['_ran_booster_notice_nonce'],
					'ran-booster-package-success|' . $type . '|unlink|' . $identifier
				)
			);
			// Files remain installed on disk after stop-managing.
			self::assertTrue( 'plugin' === $type ? $plugins->installed : $themes->installed );
		} finally {
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_unlink_with_readopt_falls_back_to_index_without_install_capability_or_on_delete(): void {
		$previous_capabilities = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			// Missing install_plugins: unlink succeeds but redirects to normal list index without prefill.
			$plugins   = new OperationPluginRepository( $this->plugin() );
			$themes    = new OperationThemeRepository( new OperationTheme( 'example' ) );
			$dashboard = new Dashboard(
				new Database(),
				$plugins,
				new Booster(),
				$themes,
				( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
				( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
				null,
				null,
				$this->service( $plugins, $themes, new OperationCoordinator() )
			);

			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'  => true,
				'update_plugins'  => true,
				'install_plugins' => false,
			);
			$redirect                                 = $dashboard->post_package_operation(
				'unlink-plugin',
				$this->input( 'unlink-plugin', array( 'readopt' => '1' ) )
			);
			self::assertIsString( $redirect );
			$query = $this->redirect_query( $redirect );
			self::assertSame( 'ran-booster-plugins', $query['page'] );
			self::assertArrayNotHasKey( 'connect', $query );
			self::assertArrayNotHasKey( 'repository', $query );

			// Delete action with readopt=1 never redirects to the install form even with all capabilities.
			$plugins_del                              = new OperationPluginRepository( $this->plugin() );
			$plugins_del->installed                   = false;
			$dashboard_del                            = new Dashboard(
				new Database(),
				$plugins_del,
				new Booster(),
				$themes,
				( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
				( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
				null,
				null,
				$this->service( $plugins_del, $themes, new OperationCoordinator() )
			);
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'  => true,
				'update_plugins'  => true,
				'install_plugins' => true,
			);
			$delete_redirect                          = $dashboard_del->post_package_operation(
				'unlink-delete-plugin',
				$this->input( 'unlink-delete-plugin', array( 'readopt' => '1' ) )
			);
			self::assertIsString( $delete_redirect );
			$delete_query = $this->redirect_query( $delete_redirect );
			self::assertSame( 'ran-booster-plugins', $delete_query['page'] );
			self::assertArrayNotHasKey( 'connect', $delete_query );
		} finally {
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_dashboard_redacts_unexpected_operation_failures(): void {
		$plugins                 = new OperationPluginRepository( $this->plugin() );
		$plugins->unlink_failure = new \RuntimeException( 'secret-canary-token' );
		$themes                  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$dashboard               = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$this->service( $plugins, $themes, new OperationCoordinator() )
		);

		self::assertFalse( $dashboard->post_package_operation( 'unlink-plugin', $this->input( 'unlink-plugin' ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringNotContainsString( 'secret-canary-token', $dashboard->messages[0]['message'] );
	}

	public function test_dashboard_explains_repository_release_owner_refusal(): void {
		$database       = new RepositorySourceGuardDatabase();
		$database->rows = array(
			(object) array(
				'type'                   => '1',
				'package'                => 'booster-fixture-plugin/booster-fixture-plugin.php',
				'provider'               => 'gh',
				'provider_repository_id' => '1315521150',
				'source'                 => 'release_asset',
			),
		);
		$guard          = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$coordinator    = new OperationCoordinator();
		try {
			$guard->assert_allowed( 'gh', '1315521150', 1, 'branch-fixture', PackageSource::BRANCH );
			self::fail( 'A release-owned repository must refuse another package.' );
		} catch ( \RuntimeException $failure ) {
			$coordinator->failure = $failure;
		}
		$dashboard = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $this->input( 'install-plugin', array( 'subdirectory' => 'branch-fixture' ) ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_repository_source_conflict', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'This repository already supplies releases to booster-fixture-plugin/booster-fixture-plugin.php. Additional packages cannot use it.', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'switch that package to Branch', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );
	}

	public function test_a_repeat_install_refused_at_admission_names_the_folder_already_managed_from_the_same_repository(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$service              = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		$result = $service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );

		self::assertSame( 'already-managed', $result['status'] );
		self::assertInstanceOf( Package::class, $result['package'] ?? null );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_repeat_install_refused_at_admission_for_another_repository_is_refused_as_already_installed_or_managed(): void {
		require_once __DIR__ . '/Support/WordPressTestStubs.php';
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$dashboard            = $this->dashboard( $coordinator, $this->plugin( 'example/example.php', 'R_other' ) );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $this->input( 'install-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'That plugin or theme is already installed or managed. No package was overwritten.', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_a_managed_row_whose_package_cannot_be_read_is_still_named_already_installed_or_managed(): void {
		// The refusal says a managed row has the folder; the files may be gone, so there is no package to compare.
		$plugins              = new OperationPluginRepository( $this->plugin() );
		$plugins->unmanaged   = true;
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$service              = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), $coordinator );

		$result = $service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null );
	}

	public function test_a_failure_that_is_not_the_admission_refusal_is_rethrown_unchanged(): void {
		// A first install that ran and adopted the package, then failed its journal check: the folder is managed now, but this is not a harmless repeat.
		$coordinator          = new OperationCoordinator();
		$failure              = DeploymentStorageFailure::inconsistent();
		$coordinator->failure = $failure;
		$service              = $this->service( new OperationPluginRepository( $this->plugin() ), new OperationThemeRepository( new OperationTheme( 'example' ) ), $coordinator );

		try {
			$service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );
			self::fail( 'An uncertain outcome must not be answered.' );
		} catch ( DeploymentStorageFailure $caught ) {
			self::assertSame( $failure, $caught );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function check_refusal_codes(): iterable {
		foreach ( array( 'deployment_file_mods_disabled', 'policy_blocked', 'deployment_snapshot_changed', 'deployment_release_source_blocked', 'provider_unregistered', 'archive_limit_invalid' ) as $code ) {
			yield $code => array( $code );
		}
	}

	#[DataProvider( 'check_refusal_codes' )]
	public function test_a_deployment_check_refusal_shows_its_own_copy_and_any_other_exception_stays_generic( string $code ): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = new DeploymentCheckFailure( $code, 'Internal detail that is never shown.' );
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_refused_' . $code, $dashboard->messages[0]['code'] );
		self::assertSame( \RAN\Admin\DeploymentOutcomeMessage::for_code( $code ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'Internal detail', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );

		$other          = new OperationCoordinator();
		$other->failure = new \RuntimeException( 'Internal detail that is never shown.' );
		$generic        = $this->dashboard( $other );
		self::assertFalse( $generic->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertStringContainsString( 'Reference: ran_booster_manual_action_failed.', $generic->messages[0]['message'] );
		self::assertStringNotContainsString( 'Internal detail', $generic->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_a_multisite_refusal_at_perform_shows_its_closed_copy_without_raw_exception_text(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = \RAN\Runtime\UnsupportedRuntimeException::multisite();
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_refused_deployment_multisite_unsupported', $dashboard->messages[0]['code'] );
		self::assertSame( \RAN\Admin\DeploymentOutcomeMessage::for_code( 'deployment_multisite_unsupported' ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'Booster managed operations are unavailable', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function input( string $action, array $overrides = array() ): array {
		$type = str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme';

		return array_merge(
			array(
				'file'                                => 'example/example.php',
				'stylesheet'                          => 'example',
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => DeploymentPolicy::MANUAL->value,
				'expected_provider'                   => 'gh',
				'expected_provider_repository_id'     => 'R_example',
				'expected_repository'                 => 'owner/example',
				'expected_branch'                     => 'main',
				'expected_credential_id'              => '',
				'expected_subdirectory'               => '',
				'expected_private'                    => '0',
				'expected_package_slug'               => 'example',
				'expected_deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_source'                     => 'branch',
				'expected_source_revision'            => '1',
				'expected_adoption_token'             => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'confirm_package_removal'             => '1',
			),
			$overrides,
			array( '_type' => $type )
		);
	}

	private function service(
		OperationPluginRepository $plugins,
		OperationThemeRepository $themes,
		OperationCoordinator $coordinator,
		?OperationUpdaterLock $updater_lock = null,
		?RepositorySourceGuardDatabase $source_database = null
	): PackageOperationService {
		$updater_lock ??= new OperationUpdaterLock();
		if ( null === $source_database ) {
			$source_database = new RepositorySourceGuardDatabase();
			foreach ( array(
				1 => $plugins->package,
				2 => $themes->package,
			) as $type => $package ) {
				try {
					$package->get_repository();
				} catch ( \TypeError ) {
					continue; // Installed-only fixtures do not yet represent a managed relationship.
				}
				if ( null !== $package->get_provider_code() && null !== $package->get_provider_repository_id() ) {
					$source_database->rows[] = (object) array(
						'type'                   => $type,
						'package'                => $package->get_identifier(),
						'provider'               => $package->get_provider_code(),
						'provider_repository_id' => $package->get_provider_repository_id(),
						'source'                 => $package->get_source()->value,
					);
				}
			}
		}

		$attempt_connection = $this->createStub( \RAN\Storage\SqlReadConnection::class );
		$attempt_connection->method( 'prepare' )->willReturn( 'fixture read' );
		$attempt_connection->method( 'get_results' )->willReturn( array() );
		$attempts = new \RAN\Deployment\DeploymentAttemptRepository( $attempt_connection, 'fixture_attempts', database_lifecycle: $this->createStub( Database::class ) );

		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, new OperationRemovalGateway(), $attempts, $updater_lock ),
			$updater_lock,
			new RepositorySourceGuard( $source_database, $this->createStub( Database::class ) )
		);
	}

	private function dashboard( OperationCoordinator $coordinator, ?Plugin $plugin = null, ?\RAN\RepositoryProvider\ProviderRegistry $providers = null, ?Theme $theme = null ): Dashboard {
		$plugins = new OperationPluginRepository( $plugin ?? $this->plugin() );
		$themes  = new OperationThemeRepository( $theme ?? new OperationTheme( 'example' ) );

		return new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$this->service( $plugins, $themes, $coordinator ),
			providers: $providers
		);
	}

	/** @return array{operation: string, identifier: string}|null */
	private function invoke_package_success_notice( Dashboard $dashboard, string $type, ?\RAN\RepositoryProvider\ProviderRegistry $providers = null ): ?array {
		return ( new PackageAdminController( providers: $providers ) )->add_success_notice( $dashboard, $type );
	}

	/** @return array<string, string> */
	private function redirect_query( string $redirect ): array {
		$query = parse_url( $redirect, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- No WordPress runtime is available in this unit test.
		self::assertIsString( $query );
		parse_str( $query, $parameters );

		/** @var array<string, string> $parameters */
		return $parameters;
	}

	public function test_typed_for_package_install_uses_explicit_adopt_flag_and_enforces_invariants(): void {
		$install = PackageOperation::for_package_install(
			'plugin',
			'gh',
			"owner\\team/repo'name",
			'main',
			"opaque\\id'42",
			'resolved',
			'deploy-profile',
			false,
			DeploymentPolicy::DISABLED,
			'Example',
			null,
			false,
			null,
			str_repeat( 'a', 40 ),
			'example/example.php'
		);
		self::assertFalse( $install->link_only );
		self::assertTrue( $install->is_deployment() );
		self::assertNull( $install->identifier );
		self::assertSame( 'example', $install->package_slug );
		self::assertSame( "opaque\\id'42", $install->provider_repository_id );
		self::assertSame( "owner\\team/repo'name", $install->repository );
		self::assertFalse( $install->is_private );

		$adopt = PackageOperation::for_package_install(
			'plugin',
			'gh',
			'owner/Example',
			'main',
			'R_example',
			'resolved',
			null,
			false,
			DeploymentPolicy::DISABLED,
			'Example',
			null,
			true,
			'Example/example.php'
		);
		self::assertTrue( $adopt->link_only );
		self::assertFalse( $adopt->is_deployment() );
		self::assertSame( 'Example/example.php', $adopt->identifier );
		self::assertSame( 'Example', $adopt->package_slug );

		foreach ( array(
			'identifier without adopt'           => static fn (): PackageOperation => PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_1', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, false, 'example/example.php' ),
			'selected commit with adopt'         => static fn (): PackageOperation => PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_1', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example/example.php', str_repeat( 'a', 40 ) ),
			'expected identifier with adopt'     => static fn (): PackageOperation => PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_1', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example/example.php', null, 'example/example.php' ),
			'control character in repository ID' => static fn (): PackageOperation => PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', "R_1\nbad", 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example/example.php' ),
		) as $label => $call ) {
			try {
				$call();
				self::fail( 'Expected invalid typed operation to refuse: ' . $label );
			} catch ( InvalidArgumentException $failure ) {
				self::assertNotSame( '', $failure->getMessage(), $label );
			}
		}
	}

	public function test_admin_and_transporter_adoption_of_the_same_installed_package_produce_identical_management_identity(): void {
		$admin_plugin       = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$transporter_plugin = clone $admin_plugin;

		$admin_plugins       = new OperationPluginRepository( $admin_plugin );
		$admin_service       = $this->service(
			$admin_plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);
		$transporter_plugins = new OperationPluginRepository( $transporter_plugin );
		$transporter_service = $this->service(
			$transporter_plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);

		$admin_operation       = PackageOperation::from_input(
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'credential_id'                       => 'deploy-profile',
				'private'                             => '1',
				'deployment_policy'                   => DeploymentPolicy::DISABLED->value,
				'package_slug'                        => 'example',
				'subdirectory'                        => 'packages/example',
				'dry-run'                             => '1',
				'exact_identifier'                    => '1',
				'file'                                => 'example/example.php',
			)
		);
		$transporter_operation = PackageOperation::for_package_install(
			'plugin',
			'gh',
			'owner/example',
			'main',
			'R_example',
			'resolved',
			'deploy-profile',
			true,
			DeploymentPolicy::DISABLED,
			'example',
			'packages/example',
			true,
			'example/example.php'
		);

		$admin_result       = $admin_service->execute( $admin_operation );
		$transporter_result = $transporter_service->execute( $transporter_operation );

		$admin_package       = $admin_result['package'] ?? null;
		$transporter_package = $transporter_result['package'] ?? null;
		self::assertSame( 'linked', $admin_result['status'] );
		self::assertSame( 'linked', $transporter_result['status'] );
		self::assertInstanceOf( Plugin::class, $admin_package );
		self::assertInstanceOf( Plugin::class, $transporter_package );
		self::assertSame( $admin_package->get_identifier(), $transporter_package->get_identifier() );
		self::assertSame( $admin_package->get_provider_code(), $transporter_package->get_provider_code() );
		self::assertSame( $admin_package->get_provider_repository_id(), $transporter_package->get_provider_repository_id() );
		self::assertSame( (string) $admin_package->get_repository(), (string) $transporter_package->get_repository() );
		self::assertSame( $admin_package->get_branch(), $transporter_package->get_branch() );
		self::assertSame( $admin_package->get_subdirectory(), $transporter_package->get_subdirectory() );
		self::assertSame( $admin_package->get_credential_id(), $transporter_package->get_credential_id() );
		self::assertSame( $admin_package->is_private(), $transporter_package->is_private() );
		self::assertSame( $admin_package->get_deployment_policy(), $transporter_package->get_deployment_policy() );
		self::assertSame( $admin_package->get_source(), $transporter_package->get_source() );
	}

	public function test_admin_and_transporter_adoption_preserve_resolved_opaque_provider_repository_ids_with_backslashes(): void {
		foreach ( array( "opaque\\id'42", "opaque\\\\id'42", '565105478', '{123e4567-e89b-12d3-a456-426614174000}', 'opaque<1>id', "<repo>\\id'42\"  v2" ) as $repository_id ) {
			$admin_plugin       = Plugin::from_wp_array(
				'example/example.php',
				array(
					'Name'        => 'Example',
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Example',
					'AuthorName'  => '',
				)
			);
			$transporter_plugin = clone $admin_plugin;

			$admin_service       = $this->service(
				new OperationPluginRepository( $admin_plugin ),
				new OperationThemeRepository( new OperationTheme( 'example' ) ),
				new OperationCoordinator()
			);
			$transporter_service = $this->service(
				new OperationPluginRepository( $transporter_plugin ),
				new OperationThemeRepository( new OperationTheme( 'example' ) ),
				new OperationCoordinator()
			);

			$admin_operation       = PackageOperation::from_input(
				'install-plugin',
				array(
					'provider'                            => 'gh',
					'repository'                          => 'owner/example',
					'branch'                              => 'main',
					'provider_repository_id'              => $repository_id,
					'provider_repository_identity_source' => 'resolved',
					'credential_id'                       => 'deploy-profile',
					'private'                             => '1',
					'deployment_policy'                   => DeploymentPolicy::DISABLED->value,
					'package_slug'                        => 'example',
					'subdirectory'                        => 'packages/example',
					'dry-run'                             => '1',
					'exact_identifier'                    => '1',
					'file'                                => 'example/example.php',
				)
			);
			$transporter_operation = PackageOperation::for_package_install(
				'plugin',
				'gh',
				'owner/example',
				'main',
				$repository_id,
				'resolved',
				'deploy-profile',
				true,
				DeploymentPolicy::DISABLED,
				'example',
				'packages/example',
				true,
				'example/example.php'
			);

			self::assertSame( $repository_id, $admin_operation->provider_repository_id, $repository_id );
			self::assertSame( $repository_id, $transporter_operation->provider_repository_id, $repository_id );

			$admin_result       = $admin_service->execute( $admin_operation );
			$transporter_result = $transporter_service->execute( $transporter_operation );

			$admin_package       = $admin_result['package'] ?? null;
			$transporter_package = $transporter_result['package'] ?? null;
			self::assertSame( 'linked', $admin_result['status'], $repository_id );
			self::assertSame( 'linked', $transporter_result['status'], $repository_id );
			self::assertInstanceOf( Plugin::class, $admin_package );
			self::assertInstanceOf( Plugin::class, $transporter_package );
			self::assertSame( $repository_id, $admin_package->get_provider_repository_id(), $repository_id );
			self::assertSame( $repository_id, $transporter_package->get_provider_repository_id(), $repository_id );

			$edit_operation = PackageOperation::from_input(
				'edit-plugin',
				$this->input(
					'edit-plugin',
					array(
						'provider_repository_id'          => $repository_id,
						'expected_provider_repository_id' => $repository_id,
						'expected_adoption_token'         => 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111',
					)
				)
			);
			self::assertSame( $repository_id, $edit_operation->provider_repository_id, $repository_id );
			self::assertSame( $repository_id, $edit_operation->expected_package['provider_repository_id'] ?? null, $repository_id );
			self::assertTrue( $edit_operation->has_expected_package(), $repository_id );
		}

		$stripped_control_chars = PackageOperation::from_input(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'provider_repository_id' => "opaque\\id\x00\n'42",
				)
			)
		);
		self::assertSame( "opaque\\id'42", $stripped_control_chars->provider_repository_id );

		$empty_after_stripping = PackageOperation::from_input(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'provider_repository_id' => "\x00\x1F",
				)
			)
		);
		self::assertNull( $empty_after_stripping->provider_repository_id );
	}

	private function plugin( string $file = 'example/example.php', string $repository_id = 'R_example' ): Plugin {
		$plugin     = Plugin::from_wp_array(
			$file,
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$repository = new ManagedRepository( 'gh', 'owner/example', $repository_id, 'main' );
		$plugin->set_repository( $repository );
		$plugin->set_adoption_token( 'gh:' . $repository_id . ':11111111-1111-4111-8111-111111111111' );

		return $plugin;
	}

	public function test_shared_adoption_records_package_aware_activity_for_branch_and_release_targets(): void {
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$plugin = $this->plugin();
			$theme  = new OperationTheme( 'example' );
			$theme->set_repository( new ManagedRepository( 'gh', 'owner/example-theme', 'R_example', 'main' ) );
			$plugins = new OperationPluginRepository( $plugin );
			$themes  = new OperationThemeRepository( $theme );
			$lock    = new OperationUpdaterLock();
			$guard   = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
			$service = new PackageOperationService(
				$plugins,
				$themes,
				new OperationCoordinator(),
				new PackageRemovalService( $plugins, $themes, new OperationRemovalGateway(), new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts' ), $lock ),
				$lock,
				$guard,
				$activity
			);

			$branch_plugin = PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_example', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example/example.php' );
			$branch_theme  = PackageOperation::for_package_install( 'theme', 'gh', 'owner/example-theme', 'main', 'R_example', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example' );
			self::assertSame( 'linked', $service->execute( $branch_plugin )['status'] );
			self::assertSame( 'linked', $service->execute( $branch_theme )['status'] );

			$release_plugin = PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_example', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example/example.php' );
			$release_theme  = PackageOperation::for_package_install( 'theme', 'gh', 'owner/example-theme', 'main', 'R_example', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example' );
			self::assertSame( 'linked', $service->adopt_release( $release_plugin, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true )['status'] );
			self::assertSame( 'linked', $service->adopt_release( $release_theme, new ManagedReleaseConfiguration( 'example', 'style.css' ), static fn (): bool => true )['status'] );

			self::assertCount( 4, $connection->inserted );
			self::assertSame( array( 'plugin', 'theme', 'plugin', 'theme' ), array_column( $connection->inserted, 'subject_type' ) );
			self::assertSame( array( 'example/example.php', 'example', 'example/example.php', 'example' ), array_column( $connection->inserted, 'subject_identity' ) );
			self::assertSame( array_fill( 0, 4, 'package.adopt' ), array_column( $connection->inserted, 'operation' ) );
			self::assertSame( array_fill( 0, 4, 'core' ), array_column( $connection->inserted, 'provenance' ) );
			self::assertSame( array_fill( 0, 4, 'gh' ), array_column( $connection->inserted, 'provider' ) );
			foreach ( $connection->inserted as $row ) {
				self::assertNotNull( $row['adoption_token'] );
			}
			$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
			self::assertCount( 4, $completions );
			foreach ( $completions as $completion ) {
				self::assertSame( 'succeeded', $completion['args'][0] );
				self::assertSame( 'package_adopted', $completion['args'][1] );
			}
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_shared_adoption_records_already_managed_rejection_unconfirmed_and_isolates_store_failure(): void {
		$lock                                    = new OperationUpdaterLock();
		$inner                                   = new \RAN\Tests\Activity\ActivityConnection();
		$lock_released_at_insert                 = array();
		$connection                              = new class( $inner, $lock, $lock_released_at_insert ) extends \RAN\Storage\SchemaConnection implements \RAN\Storage\DeploymentWriteConnection {
			/** @param list<bool> $lock_released_at_insert */
			public function __construct(
				private \RAN\Tests\Activity\ActivityConnection $inner,
				private OperationUpdaterLock $lock,
				public array &$lock_released_at_insert
			) {
			}

			public function prepare( string $query, mixed ...$arguments ): mixed {
				return $this->inner->prepare( $query, ...$arguments );
			}

			public function get_results( string $query ): mixed {
				return $this->inner->get_results( $query );
			}

			public function get_var( string $query ): mixed {
				return $this->inner->get_var( $query );
			}

			public function get_charset_collate(): string {
				return $this->inner->get_charset_collate();
			}

			public function esc_like( string $value ): string {
				return $this->inner->esc_like( $value );
			}

			public function get_row( string $query ): mixed {
				return $this->inner->get_row( $query );
			}

			public function query( string $query ): int|bool {
				return $this->inner->query( $query );
			}

			/** @param array<string, mixed> $data */
			public function insert( string $table, array $data ): mixed {
				$counts                          = array_count_values( $this->lock->events );
				$this->lock_released_at_insert[] = ( $counts['acquire'] ?? 0 ) === ( $counts['release:fixture-lock'] ?? 0 );
				return $this->inner->insert( $table, $data );
			}
		};
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$plugin                   = $this->plugin();
			$plugins                  = new OperationPluginRepository( $plugin );
			$plugins->adoption_result = PackageMutationResult::conflict( PackageStorageOperation::INSERT, 'ran_booster_storage_adoption_conflict', 'Already managed.' );
			$themes                   = new OperationThemeRepository( new OperationTheme( 'example' ) );
			$guard                    = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
			$service                  = new PackageOperationService(
				$plugins,
				$themes,
				new OperationCoordinator(),
				new PackageRemovalService( $plugins, $themes, new OperationRemovalGateway(), new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts' ), $lock ),
				$lock,
				$guard,
				$activity
			);
			$operation                = PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_example', 'resolved', null, false, DeploymentPolicy::DISABLED, 'example', null, true, 'example/example.php' );
			$already_managed          = $service->execute( $operation );
			self::assertSame( 'already-managed', $already_managed['status'] );

			$mismatch = PackageOperation::for_package_install( 'plugin', 'gh', 'owner/other', 'main', 'R_other', 'resolved', null, false, DeploymentPolicy::DISABLED, 'other-slug', null, true, 'example/example.php' );
			$caught   = false;
			try {
				$service->execute( $mismatch );
			} catch ( PackageFolderMismatch ) {
				$caught = true;
			}
			self::assertTrue( $caught );

			// Lock release failure MUST suppress Activity recording (never write while the updater lock may still be held).
			$plugins->adoption_result = null;
			$lock->releasable         = false;
			$branch_lock_failed       = false;
			try {
				$service->execute( $operation );
			} catch ( \RuntimeException ) {
				$branch_lock_failed = true;
			}
			self::assertTrue( $branch_lock_failed );
			self::assertCount( 2, $inner->inserted, 'Branch adoption must not write Activity when updater lock release fails.' );

			$uncertain = $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true );
			self::assertSame( 'uncertain', $uncertain['status'] );
			self::assertCount( 2, $inner->inserted, 'Release adoption must not write Activity when updater lock release fails.' );

			// Post-write readback failure AFTER confirmed lock release records adoption.unconfirmed.
			$lock->releasable   = true;
			$plugins->unmanaged = true;
			$post_write_failed  = false;
			try {
				$service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true );
			} catch ( PluginNotFound ) {
				$post_write_failed = true;
			}
			self::assertTrue( $post_write_failed );

			$plugins->unmanaged = false;
			$inner->fail_insert = true;
			self::assertSame( 'linked', $service->execute( $operation )['status'] );

			self::assertCount( 3, $inner->inserted );
			self::assertSame( array( true, true, true ), array_slice( $lock_released_at_insert, 0, 3 ), 'Updater lock must be released before any Activity write runs.' );
			$completions = array_values( array_filter( $inner->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
			self::assertSame( array( 'skipped', 'package_already_managed' ), array( $completions[0]['args'][0], $completions[0]['args'][1] ) );
			self::assertSame( array( 'rejected', 'package_folder_mismatch' ), array( $completions[1]['args'][0], $completions[1]['args'][1] ) );
			$progress = array_values( array_filter( $inner->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'adoption.unconfirmed', $progress[0]['args'][0] );
			self::assertNull( $inner->inserted[2]['adoption_token'] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class OperationCoordinator extends DeploymentCoordinator {
	public int $calls                      = 0;
	public ?\Throwable $failure            = null;
	public ?PackageOperation $last_command = null;
	/** @var array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string} */
	public array $result      = array(
		'status'         => 'succeeded',
		'correlation_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
		'outcome_code'   => 'deployed',
	);
	public ?string $connected = null;
	public function __construct() {}
	public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
		unset( $ready );
		$this->connected = $identifier;
		return $this->execute_manual( $command );
	}
	public function execute_manual( PackageOperation $command ): array {
		++$this->calls;
		$this->last_command = $command;
		if ( null !== $this->failure ) {
			throw $this->failure;
		}

		return $this->result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class OperationUpdaterLock extends WordPressUpdaterLock {
	public bool $available  = true;
	public bool $releasable = true;
	public ?string $token   = null;
	/** @var list<string> */
	public array $events = array();

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		$this->events[] = 'acquire';
		if ( ! $this->available ) {
			throw new \RuntimeException( 'Fixture lock unavailable.' );
		}

		$this->token = 'fixture-lock';
		return $this->token;
	}

	public function current_token(): ?string {
		return $this->token;
	}
	public function try_acquire_without_reclaim( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): ?string {
		unset( $owner_operation );
		$this->events[] = 'acquire';
		if ( ! $this->available ) {
			return null;
		}

		$this->token = 'fixture-lock';
		return $this->token;
	}

	public function release( string $token ): bool {
		$this->events[] = 'release:' . $token;
		return $this->releasable;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class OperationPluginRepository extends PluginRepository {
	public ?Plugin $stored                                = null;
	/** @var array<string, mixed> */ public array $edited = array();
	public bool $installed                                = true;
	public bool $unmanaged                                = false;
	public ?string $unlinked                              = null;
	public ?string $requested_slug                        = null;
	public bool $exact_slug                               = false;
	public ?\Throwable $unlink_failure                    = null;
	public ?Plugin $fresh_after_mutation                  = null;
	public ?PackageMutationResult $adoption_result        = null;
	public int $release_adoptions                         = 0;
	public bool $management_record                        = false;
	public function __construct( public Plugin $package ) {}
	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );

		return $this->management_record;
	}
	public function from_slug( $slug ) {
		$this->requested_slug = (string) $slug;
		if ( $this->exact_slug && $this->package->get_slug() !== $slug ) {
			throw new PluginNotFound( 'Couldn\'t find plugin.' );
		}
		return $this->package; }
	public function installed_plugin_from_file( string $file ): Plugin {
		unset( $file );
		if ( ! $this->installed ) {
			throw new \RuntimeException( 'The fixture package disappeared.' );
		}
		return $this->package;
	}
	public function adopt_release( Plugin $plugin, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
		unset( $configuration, $user_id );
		++$this->release_adoptions;
		$this->stored = $plugin;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_plugin_from_file retains the production method contract; these inputs do not affect this controlled result.
	public function booster_plugin_from_file( $file ) {
		if ( $this->unmanaged ) {
			throw $this->not_found_exception();
		}
		return null !== $this->fresh_after_mutation && ( null !== $this->stored || array() !== $this->edited )
			? $this->fresh_after_mutation
			: $this->package; }
	public function store( Plugin $plugin ): PackageMutationResult {
		$this->stored = $plugin;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	public function adopt( Plugin $plugin ): PackageMutationResult {
		$this->stored = $plugin;
		return $this->adoption_result ?? PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The fixture implementation of edit_plugin retains the production method contract; these inputs do not affect this controlled result.
	public function edit_plugin( $file, $input ): PackageMutationResult {
		$this->edited = $input;
		$this->package->set_repository( $input['repository'] );
		$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		$this->package->set_subdirectory( $input['subdirectory'] );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
	public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
		unset( $plugin );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
	/** @param string $file */
	public function record_recovery_unlink( $file ): PackageMutationResult {
		if ( null !== $this->unlink_failure ) {
			throw $this->unlink_failure;
		}
		$this->unlinked = (string) $file;
		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}
	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 1,
			'adoption_token' => \RAN\AdoptionIdentity::of( $this->package ) ?? '',
			'source'         => $this->package->get_source()->value,
			'digest'         => hash( 'sha256', $identifier ),
		);
	}

	/** @param callable():void $guard */
	public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		if ( \RAN\AdoptionIdentity::of( $this->package ) !== $expected_token || hash( 'sha256', $identifier ) !== $expected_record_digest ) {
			throw new \RuntimeException( 'The fixture rejected stale management.' );
		}
		$guard();
		return $this->record_recovery_unlink( $identifier );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class OperationThemeRepository extends ThemeRepository {
	public ?Theme $stored                                 = null;
	/** @var array<string, mixed> */ public array $edited = array();
	public bool $installed                                = true;
	public ?string $unlinked                              = null;
	public ?string $requested_slug                        = null;
	public bool $exact_slug                               = false;
	public ?Theme $fresh_after_mutation                   = null;
	public int $release_adoptions                         = 0;
	public function __construct( public Theme $package ) {}
	public function from_slug( $slug ) {
		$this->requested_slug = (string) $slug;
		if ( $this->exact_slug && $this->package->get_slug() !== $slug ) {
			throw new ThemeNotFound( 'Couldn\'t find theme.' );
		}
		return $this->package; }
	public function installed_theme_from_stylesheet( string $stylesheet ): Theme {
		unset( $stylesheet );
		return $this->package;
	}
	public function adopt_release( Theme $theme, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
		unset( $configuration, $user_id );
		++$this->release_adoptions;
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( $stylesheet ) {
		return null !== $this->fresh_after_mutation && ( null !== $this->stored || array() !== $this->edited )
			? $this->fresh_after_mutation
			: $this->package; }
	public function store( Theme $theme ): PackageMutationResult {
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	public function adopt( Theme $theme ): PackageMutationResult {
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The fixture implementation of edit_theme retains the production method contract; these inputs do not affect this controlled result.
	public function edit_theme( $stylesheet, $input ): PackageMutationResult {
		$this->edited = $input;
		$this->package->set_repository( $input['repository'] );
		$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		$this->package->set_subdirectory( $input['subdirectory'] );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
	public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
		unset( $theme );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
	/** @param string $stylesheet */
	public function record_recovery_unlink( $stylesheet ): PackageMutationResult {
		$this->unlinked = (string) $stylesheet;
		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}
	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 2,
			'adoption_token' => \RAN\AdoptionIdentity::of( $this->package ) ?? '',
			'source'         => $this->package->get_source()->value,
			'digest'         => hash( 'sha256', $identifier ),
		);
	}

	/** @param callable():void $guard */
	public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		if ( \RAN\AdoptionIdentity::of( $this->package ) !== $expected_token || hash( 'sha256', $identifier ) !== $expected_record_digest ) {
			throw new \RuntimeException( 'The fixture rejected stale management.' );
		}
		$guard();
		return $this->record_recovery_unlink( $identifier );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class OperationTheme extends Theme {
	public function __construct( string $stylesheet = '' ) {
		$this->stylesheet = $stylesheet;
		$this->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		$this->name = 'Example';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class OperationRemovalGateway implements PackageRemovalGateway {
	public function installed_targets( string $type ): array {
		return array( ( 'plugin' === $type ? 'example/example.php' : 'example' ) => 'Example' );
	}
	public function installed_fingerprint( string $type, string $identifier ): string {
		return hash( 'sha256', $type . '|' . $identifier );
	}
	/** @return \Closure(): bool */
	public function deletion_postcondition( string $type, string $identifier, bool $allow_absent = false ): \Closure {
		unset( $allow_absent );
		unset( $type, $identifier );
		return static fn (): bool => true;
	}
	public function invalidate_native_target( string $type, string $identifier ): void {
		unset( $type, $identifier );
	}

	public function plugin_is_active( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function plugin_has_active_dependents( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function plugin_shares_directory( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function plugin_path_is_safe( string $identifier ): bool {
		unset( $identifier );
		return true;
	}

	public function deactivate_plugin( string $identifier ): void {
		unset( $identifier );
	}

	public function delete_plugin( string $identifier ): bool {
		unset( $identifier );
		return true;
	}

	public function theme_deletion_blocker( string $stylesheet ): ?string {
		unset( $stylesheet );
		return null;
	}

	public function theme_path_is_safe( string $stylesheet ): bool {
		unset( $stylesheet );
		return true;
	}

	public function delete_theme( string $stylesheet ): bool {
		unset( $stylesheet );
		return true;
	}
}
