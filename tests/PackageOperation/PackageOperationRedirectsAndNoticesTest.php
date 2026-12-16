<?php
/**
 * Unit tests for package operation redirects, return context, post-save checks, and signed notices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\PackageAdminController;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Theme;

final class PackageOperationRedirectsAndNoticesTest extends PackageOperationServiceTestCase {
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
					'feedback'      => 'package_edit',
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
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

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
					'type'         => 'warning',
					'feedback'     => 'package_edit_unverified',
					'summary_only' => true,
					'message'      => "Your settings were saved using the stored repository details. Booster couldn't recheck them with the Git provider.",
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
					'type'         => 'warning',
					'feedback'     => 'package_edit_unverified',
					'summary_only' => true,
					'message'      => 'Your settings were saved using the repository details Booster already had. The Git provider is limiting lookups from this site. Try again later.',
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
}
