<?php
/**
 * Unit tests for package operation redirects, return context, post-save checks, and signed notices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\Admin\PackageAdminController;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Theme;

final class PackageOperationRedirectsAndNoticesTest extends PackageOperationServiceTestCase {
	#[After]
	public function reset_request_globals(): void {
		$_GET  = array();
		$_POST = array();
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_reinstall_after_save_deploys_the_authoritative_edited_package_and_returns_to_settings(): void {
		$package = $this->plugin();
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$coordinator = new OperationCoordinator();
		$query       = $this->post_redirect(
			'edit-plugin',
			array(
				'deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
				'reinstall_after_save'       => '1',
			),
			$this->dashboard( $coordinator, $package )
		);

		self::assertSame( 1, $coordinator->calls );
		self::assertInstanceOf( PackageOperation::class, $coordinator->last_command );
		self::assertTrue( $coordinator->last_command->has_expected_package() );
		self::assertSame( array( 'update', DeploymentPolicy::MANUAL ), array( $coordinator->last_command->operation, $coordinator->last_command->expected_package['deployment_policy'] ) );
		self::assertSame( array( 'manual', 'update', 'example/example.php' ), array( $package->get_deployment_policy()->value, $query['ran_booster_result'], $query['package'] ) );
	}

	#[TestWith( array( '1', 'edit-unverified', DeploymentPolicy::AUTOMATIC ), 'automatic policy, provider unavailable' )]
	#[TestWith( array( '1', 'edit-unverified', DeploymentPolicy::DISABLED ), 'disabled policy, provider unavailable' )]
	#[TestWith( array( 'rate_limited', 'edit-rate-limited', DeploymentPolicy::DISABLED ), 'disabled policy, provider rate limit' )]
	public function test_a_save_from_the_stored_record_redirects_with_its_signed_marker_and_no_branch_check( string $marker, string $result, DeploymentPolicy $policy ): void {
		$package = $this->plugin();
		$query   = $this->post_redirect(
			'edit-plugin',
			array(
				'deployment_policy'        => $policy->value,
				'repository_check_skipped' => $marker,
			),
			$this->dashboard( new OperationCoordinator(), $package )
		);

		self::assertSame( array( $policy, $result, 'example/example.php' ), array( $package->get_deployment_policy(), $query['ran_booster_result'], $query['package'] ) );
		self::assert_notice_nonce( $query, 'ran-booster-package-success|plugin|' . $result . '|example/example.php' );
		self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $query );
	}

	public function test_a_rate_limited_stored_save_signs_retry_facts_and_names_the_provider_in_the_notice(): void {
		$dashboard = $this->dashboard( new OperationCoordinator(), $this->plugin(), new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) ) );
		$retry_at  = time() + 3540;
		$query     = $this->post_redirect(
			'edit-plugin',
			array(
				'deployment_policy'           => DeploymentPolicy::DISABLED->value,
				'repository_check_skipped'    => 'rate_limited',
				'repository_check_rate_limit' => array(
					'code'     => 'gh',
					'retry_at' => $retry_at,
				),
			),
			$dashboard
		);

		self::assertSame( array( 'edit-rate-limited', 'gh', (string) $retry_at ), array( $query['ran_booster_result'], $query['ran_booster_retry_provider'] ?? null, $query['ran_booster_retry_at'] ?? null ) );
		self::assert_notice_nonce( $query, 'ran-booster-package-retry|plugin|edit-rate-limited|gh|' . $retry_at . '|example/example.php' );

		// The settings page that the redirect opens shows its notice through the Dashboard's own controller.
		$_GET       = $query;
		$controller = ( new \ReflectionProperty( Dashboard::class, 'package_admin' ) )->getValue( $dashboard );
		self::assertInstanceOf( PackageAdminController::class, $controller );
		self::assertNotNull( $controller->add_success_notice( $dashboard, 'plugin' ) );
		$messages = $dashboard->messages;
		self::assertSame( $this->retry_message( $retry_at ), end( $messages )['message'] ?? null );
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example' ), 'theme' )]
	public function test_saving_updates_disabled_still_redirects_with_normal_saved_result_and_post_save_branch_check( string $type, string $identifier ): void {
		$package   = $this->managed_package( $type );
		$dashboard = $this->package_dashboard( $package );
		$query     = $this->post_redirect(
			'edit-' . $type,
			array(
				'deployment_policy'        => DeploymentPolicy::DISABLED->value,
				'repository_check_skipped' => 'updates_disabled',
			),
			$dashboard
		);

		self::assertSame( 'edit', $query['ran_booster_result'] );
		self::assert_notice_nonce( $query, 'ran-booster-package-success|' . $type . '|edit|' . $identifier );
		self::assertArrayHasKey( 'ran_booster_repository_branch_check', $query );
		self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_repository_branch_nonce'] ?? '', PackageAdminController::repository_branch_check_action( $package, $type ) ) );

		$_GET = $query;
		self::assertSame( self::notice_outcome( 'edit', $identifier ), $this->invoke_package_success_notice( $dashboard, $type ) );
		self::assert_single_notice(
			$dashboard,
			'success',
			'package_edit',
			'plugin' === $type ? 'Plugin was successfully saved.' : 'Theme was successfully saved.',
			array(
				'saved_package' => $identifier,
				'saved_type'    => $type,
			)
		);
	}

	public function test_a_branch_save_returns_with_the_saved_notice_and_a_fresh_branch_check(): void {
		$package   = $this->plugin();
		$dashboard = $this->dashboard( new OperationCoordinator(), $package );
		$checks    = array();

		foreach ( array( DeploymentPolicy::AUTOMATIC, DeploymentPolicy::MANUAL ) as $policy ) {
			$query = $this->post_redirect(
				'edit-plugin',
				array(
					'deployment_policy'          => $policy->value,
					'expected_deployment_policy' => $package->get_deployment_policy()->value,
				),
				$dashboard
			);
			self::assertSame( array( $policy, 'ran-booster-plugins', 'example/example.php', 'edit' ), array( $package->get_deployment_policy(), $query['page'], $query['package'], $query['ran_booster_result'] ) );
			self::assert_notice_nonce( $query, 'ran-booster-package-success|plugin|edit|example/example.php' );
			self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $query['ran_booster_repository_branch_check'] );
			self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_repository_branch_nonce'], PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ) );
			$checks[] = $query['ran_booster_repository_branch_check'];
		}
		self::assertNotSame( $checks[0], $checks[1], 'Each save asks the provider again instead of reusing the last check.' );
	}

	#[TestWith( array( 'plugin' ), 'plugin' )]
	#[TestWith( array( 'theme' ), 'theme' )]
	public function test_a_release_save_schedules_a_post_save_release_check_for_plugins_and_themes_unless_skipped( string $type ): void {
		$package = $this->managed_package( $type );
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$dashboard = $this->package_dashboard( $package );
		$save      = fn ( string $policy, array $extra = array() ): array => $this->post_redirect(
			'edit-' . $type,
			array(
				'expected_source'            => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision'   => '2',
				'expected_credential_id'     => (string) $package->get_credential_id(),
				'expected_deployment_policy' => $package->get_deployment_policy()->value,
				'credential_id'              => 'cred-next',
				'deployment_policy'          => $policy,
			) + $extra,
			$dashboard
		);

		$checks = array();
		foreach ( array( 'manual', 'automatic' ) as $policy ) {
			$query = $save( $policy );
			self::assertSame( array( 'edit', 'cred-next', $policy ), array( $query['ran_booster_result'], $package->get_credential_id(), $package->get_deployment_policy()->value ) );
			self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $query );
			self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $query['ran_booster_release_save_check'] );
			self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_release_save_nonce'], PackageAdminController::release_check_action( $package, $type, $query['ran_booster_release_save_check'] ) ) );
			$other_token = '0000000000000000' === $query['ran_booster_release_save_check'] ? '1111111111111111' : '0000000000000000';
			self::assertFalse( \wp_verify_nonce( $query['_ran_booster_release_save_nonce'], PackageAdminController::release_check_action( $package, $type, $other_token ) ), 'The post-save release nonce must stay bound to its issued token.' );
			$checks[] = $query['ran_booster_release_save_check'];
		}
		self::assertNotSame( $checks[0], $checks[1], 'Each release save issues a fresh check token.' );

		$disabled_query = $save( 'disabled', array( 'repository_check_skipped' => 'updates_disabled' ) );
		self::assertSame( 'edit', $disabled_query['ran_booster_result'] );
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{16}\z/', $disabled_query['ran_booster_release_save_check'] ?? '' );

		$rate_limited_query = $save( 'disabled', array( 'repository_check_skipped' => 'rate_limited' ) );
		self::assertSame( 'edit-rate-limited', $rate_limited_query['ran_booster_result'] );
		self::assertArrayNotHasKey( 'ran_booster_release_save_check', $rate_limited_query );
	}

	/** @param array<string, mixed> $overrides */
	#[TestWith( array( 'install-plugin', array(), 'ran-booster-plugins-create', false ), 'install' )]
	#[TestWith( array( 'install-plugin', array( 'install_another' => '1' ), 'ran-booster-plugins-create', false ), 'install another' )]
	#[TestWith( array( 'edit-plugin', array(), 'ran-booster-plugins', true ), 'edit' )]
	#[TestWith( array( 'update-plugin', array(), 'ran-booster-plugins', true ), 'update' )]
	public function test_successful_package_operations_preserve_bounded_return_context( string $action, array $overrides, string $page, bool $settings ): void {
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

		$query = $this->post_redirect( $action, $overrides );
		self::assertSame( 'plugin', $query['return_type'], $action );
		$this->assert_list_filters( $query, 'return_', 'filtered', 'bb', 'branch', 'manual' );
		self::assertArrayNotHasKey( 'return_url', $query );
		self::assertSame( 'edit-plugin' === $action ? 'release_asset' : null, $query['source_view'] ?? null );
		if ( isset( $overrides['install_another'] ) ) {
			self::assertSame( array( 'gh', '1' ), array( $query['provider'], $query['open_picker'] ) );
		}
		self::assertSame( 'edit-plugin' === $action, isset( $query['ran_booster_repository_branch_check'] ), $action );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function invalid_return_contexts(): iterable {
		yield 'direct' => array( array() );
		yield 'wrong type' => array( array_combine( array( 'return_type', 'return_s', 'return_provider' ), array( 'theme', 'wrong type', 'bb' ) ) );
		yield 'invalid values' => array( array_combine( array( 'return_type', 'return_s', 'return_source', 'return_policy', 'return_url' ), array( 'plugin', array( 'invalid' ), 'bogus', 'bogus', 'https://evil.test/' ) ) );
	}

	/** @param array<string, mixed> $context */
	#[DataProvider( 'invalid_return_contexts' )]
	public function test_direct_and_invalid_return_context_fall_back_to_unfiltered_parent( array $context ): void {
		$_GET  = array_merge(
			array(
				'page'    => 'ran-booster-plugins',
				'package' => 'example/example.php',
			),
			$context
		);
		$query = $this->post_redirect( 'edit-plugin' );

		self::assertSame( array( 'ran-booster-plugins', 'plugin' ), array( $query['page'], $query['return_type'] ) );
		foreach ( array( 'return_s', 'return_provider', 'return_source', 'return_policy', 'return_url' ) as $key ) {
			self::assertArrayNotHasKey( $key, $query );
		}
	}

	public function test_failed_save_and_failed_reinstall_keep_expected_notices_without_redirecting(): void {
		$conflict = $this->dashboard( new OperationCoordinator() );
		self::assertFalse( $conflict->post_package_operation( 'edit-plugin', $this->input( 'edit-plugin', array( 'expected_branch' => 'older-branch' ) ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame(
			array( 'ran_booster_package_edit_conflict', 'package_edit_failed', 'Package settings changed after this page was loaded. No settings were saved. Review the refreshed current settings, then resubmit your attempted changes.' ),
			array( $conflict->messages[0]['code'], $conflict->messages[0]['feedback'], $conflict->messages[0]['message'] )
		);

		$reinstall = $this->dashboard( $this->coordinator( result: self::operation_result( 'failed', 'provider_failed', str_repeat( 'f', 32 ) ) ) );
		self::assertFalse( $reinstall->post_package_operation( 'edit-plugin', $this->input( 'edit-plugin', array( 'reinstall_after_save' => '1' ) ) ) );
		self::assertSame( array( 'info', 'error', 'package_update_failed' ), array( $reinstall->messages[0]['type'], $reinstall->messages[1]['type'], $reinstall->messages[1]['feedback'] ) );
		self::assertStringContainsString( 'settings were saved', $reinstall->messages[0]['message'] );
	}

	public function test_already_managed_install_redirects_to_the_signed_already_managed_warning(): void {
		$dashboard = $this->dashboard( $this->coordinator( result: self::operation_result( 'succeeded', 'already_managed' ) ) );
		$query     = $this->post_redirect( 'install-plugin', dashboard: $dashboard );

		self::assertSame( array( 'already-managed', 'example/example.php' ), array( $query['ran_booster_result'], $query['ran_booster_package'] ) );
		self::assert_notice_nonce( $query, 'ran-booster-package-success|plugin|already-managed|example/example.php' );
		$_GET = $query;
		self::assertSame( self::notice_outcome( 'already-managed', 'example/example.php' ), $this->invoke_package_success_notice( $dashboard, 'plugin' ) );
		self::assert_single_notice( $dashboard, 'warning', 'package_already_managed', 'Plugin is already installed and managed by Booster. No package settings were changed.' );
	}

	#[TestWith( array( 'install-plugin', 'ran-booster-plugins', 'install', 'example/example.php' ) )]
	#[TestWith( array( 'install-theme', 'ran-booster-themes', 'install', 'example' ) )]
	#[TestWith( array( 'update-plugin', 'ran-booster-plugins', 'update', null ) )]
	#[TestWith( array( 'update-theme', 'ran-booster-themes', 'update', null ) )]
	public function test_dashboard_returns_signed_matching_redirect_after_deployment_success( string $action, string $page, string $result, ?string $settings_package ): void {
		$query = $this->post_redirect( $action );
		self::assertSame( array( $page, $result ), array( $query['page'], $query['ran_booster_result'] ) );
		self::assertArrayHasKey( '_ran_booster_notice_nonce', $query );
		self::assertArrayNotHasKey( 'open_picker', $query );
		if ( null === $settings_package ) {
			self::assertArrayNotHasKey( 'package', $query );
		} else {
			self::assertSame( $settings_package, $query['package'] );
		}
	}

	#[TestWith( array( 'install-plugin', 'ran-booster-plugins-create', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'install-theme', 'ran-booster-themes-create', 'example' ), 'theme' )]
	public function test_repeat_create_redirect_returns_signed_redirect_and_consumes_plain_text_notice( string $action, string $page, string $identifier ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$type      = str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme';
		$query     = $this->post_redirect( $action, array( 'install_another' => '1' ), $dashboard );

		self::assertSame( array( $page, 'install', $identifier, 'gh', '1' ), array( $query['page'], $query['ran_booster_result'], $query['ran_booster_package'], $query['provider'], $query['open_picker'] ) );
		self::assert_notice_nonce( $query, 'ran-booster-package-success|' . $type . '|install|' . $identifier );

		$_GET = $query;
		self::assertSame( self::notice_outcome( 'install', $identifier ), $this->invoke_package_success_notice( $dashboard, $type ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( array( 'success', 'plugin' === $type ? 'Plugin was successfully installed.' : 'Theme was successfully installed.' ), array( $dashboard->messages[0]['type'], $dashboard->messages[0]['message'] ) );
	}

	#[TestWith( array( 'plugin', 'install', 'example/example.php', null ), 'forged install' )]
	#[TestWith( array( 'plugin', 'already-managed', 'example/example.php', null ), 'forged already-managed' )]
	#[TestWith( array( 'theme', 'install', 'example/example.php', 'ran-booster-package-success|plugin|install|example/example.php' ), 'cross-bound type' )]
	#[TestWith( array( 'plugin', 'update', 'example/example.php', 'ran-booster-package-success|plugin|install|example/example.php' ), 'cross-bound operation' )]
	#[TestWith( array( 'plugin', 'already-managed', 'example/example.php', 'ran-booster-package-success|plugin|install|example/example.php' ), 'cross-bound already-managed' )]
	#[TestWith( array( 'plugin', 'install', 'other/other.php', 'ran-booster-package-success|plugin|install|example/example.php' ), 'cross-bound package' )]
	#[TestWith( array( 'plugin', 'edit-unverified', 'example/example.php', 'ran-booster-package-success|plugin|edit|example/example.php' ), 'unverified edit with edit nonce' )]
	public function test_forged_or_cross_bound_get_marker_cannot_create_success_notice( string $type, string $operation, string $identifier, ?string $nonce_action ): void {
		$_GET = array(
			'ran_booster_result'        => $operation,
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => null === $nonce_action ? 'forged' : \wp_create_nonce( $nonce_action ),
		);
		$this->assert_notice_refused( $type );
	}

	public function test_failed_post_does_not_reuse_picker_auto_open_marker(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = array( 'open_picker' => '1' );
		$_POST     = array( 'ran_booster' => $this->input( 'install-plugin' ) );
		$method    = new \ReflectionMethod( Dashboard::class, 'requested_open_picker' );

		self::assertFalse( $method->invoke( $dashboard ) );
		$_POST = array();
		self::assertTrue( $method->invoke( $dashboard ) );
	}

	public function test_signed_theme_update_marker_adds_fixed_success_notice_without_activation_action(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$_GET      = $this->signed_marker( 'theme', 'update', 'example' );
		$this->invoke_package_success_notice( $dashboard, 'theme' );
		self::assert_single_notice( $dashboard, 'success', 'package_update', 'Theme was successfully updated.' );
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example' ), 'theme' )]
	public function test_signed_unverified_and_rate_limited_edit_markers_report_reasons_and_verify_retry_tuples( string $type, string $identifier ): void {
		$_GET = $this->signed_marker( $type, 'edit-unverified', $identifier );
		$this->assert_saved_warning( $type, $identifier, "Your settings were saved using the stored repository details. Booster couldn't recheck them with the Git provider." );

		$_GET = $this->signed_marker( $type, 'edit-rate-limited', $identifier );
		$this->assert_saved_warning( $type, $identifier, 'Your settings were saved using the repository details Booster already had. The Git provider is limiting lookups from this site. Try again later.' );

		$_GET['_ran_booster_notice_nonce'] = \wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit-unverified|' . $identifier );
		$this->assert_notice_refused( $type );

		// A signed provider code and retry time print the registry label and minutes inside <time>, so the shared script can show a local clock time.
		$retry_at  = time() + 3540;
		$providers = new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) );
		$_GET      = array(
			'ran_booster_result'         => 'edit-rate-limited',
			'ran_booster_package'        => $identifier,
			'ran_booster_retry_provider' => 'gh',
			'ran_booster_retry_at'       => (string) $retry_at,
			'_ran_booster_notice_nonce'  => \wp_create_nonce( 'ran-booster-package-retry|' . $type . '|edit-rate-limited|gh|' . $retry_at . '|' . $identifier ),
		);
		$timed     = $this->dashboard( new OperationCoordinator() );
		self::assertNotNull( $this->invoke_package_success_notice( $timed, $type, $providers ) );
		self::assertSame( $this->retry_message( $retry_at ), $timed->messages[0]['message'] ?? null );

		// A changed time or provider code no longer matches the signed tuple.
		foreach ( array(
			'ran_booster_retry_at'       => array( (string) ( $retry_at + 600 ), (string) $retry_at ),
			'ran_booster_retry_provider' => array( 'bb', 'gh' ),
		) as $key => [ $changed, $signed ] ) {
			$_GET[ $key ] = $changed;
			$this->assert_notice_refused( $type, $providers );
			$_GET[ $key ] = $signed;
		}
		// The retry facts cannot be moved into the package identifier of an ordinary result.
		$_GET['_ran_booster_notice_nonce'] = \wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit-rate-limited|' . $identifier . '|gh|' . $retry_at );
		$this->assert_notice_refused( $type, $providers );
	}

	#[TestWith( array( 'update-plugin', 'ran-booster-plugins' ), 'plugin' )]
	#[TestWith( array( 'update-theme', 'ran-booster-themes' ), 'theme' )]
	public function test_updates_ignore_repeat_install_intent_and_preserve_normalized_list_filters( string $action, string $page ): void {
		$repeat = $this->post_redirect( $action, array( 'install_another' => '1' ) );
		self::assertSame( array( $page, 'update' ), array( $repeat['page'], $repeat['ran_booster_result'] ) );
		self::assertArrayNotHasKey( 'provider', $repeat );
		self::assertArrayNotHasKey( 'open_picker', $repeat );

		$_GET     = array(
			's'        => ' release ',
			'provider' => 'GH',
			'source'   => 'release_asset',
			'policy'   => 'automatic',
			'unsafe'   => '<script>',
		);
		$filtered = $this->post_redirect( $action );
		self::assertSame( $page, $filtered['page'] );
		$this->assert_list_filters( $filtered, '', 'release', 'gh', 'release_asset', 'automatic' );
		self::assertArrayNotHasKey( 'unsafe', $filtered );
	}

	/**
	 * Submit a valid operation and require a parseable redirect.
	 *
	 * @param array<string, mixed> $overrides
	 * @return array<string, string>
	 */
	private function post_redirect( string $action, #[\SensitiveParameter] array $overrides = array(), #[\SensitiveParameter] ?Dashboard $dashboard = null ): array {
		$dashboard ??= $this->dashboard( new OperationCoordinator() );
		$redirect    = $dashboard->post_package_operation( $action, $this->input( $action, $overrides ) );
		self::assertIsString( $redirect, $action );
		return $this->redirect_query( $redirect );
	}

	/** @return array{operation: string, identifier: string} */
	private static function notice_outcome( string $operation, string $identifier ): array {
		return array(
			'operation'  => $operation,
			'identifier' => $identifier,
		);
	}

	/** @param array<string, string> $query */
	private static function assert_notice_nonce( #[\SensitiveParameter] array $query, string $action ): void {
		self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'] ?? '', $action ) );
	}

	/** @param array<string, string> $query */
	private function assert_list_filters( #[\SensitiveParameter] array $query, string $prefix, string $search, string $provider, string $source, string $policy ): void {
		self::assertSame( array( $search, $provider, $source, $policy ), array( $query[ $prefix . 's' ], $query[ $prefix . 'provider' ], $query[ $prefix . 'source' ], $query[ $prefix . 'policy' ] ) );
	}

	/** @param array<string, mixed> $extra */
	private static function assert_single_notice( #[\SensitiveParameter] Dashboard $dashboard, string $type, string $feedback, string $message, array $extra = array() ): void {
		self::assertCount( 1, $dashboard->messages );
		$expected = array(
			'type'     => $type,
			'feedback' => $feedback,
			'message'  => $message,
		) + $extra;
		$actual   = $dashboard->messages[0];
		ksort( $expected );
		ksort( $actual );
		self::assertSame( $expected, $actual );
	}

	private function package_dashboard( #[\SensitiveParameter] Plugin|Theme $package ): Dashboard {
		return $this->dashboard(
			new OperationCoordinator(),
			$package instanceof Plugin ? $package : $this->plugin( 'other/other.php', 'R_other' ),
			theme: $package instanceof Theme ? $package : null
		);
	}

	private function retry_message( int $retry_at ): string {
		return 'Your settings were saved using the repository details Booster already had. <time datetime="' . gmdate( 'Y-m-d\\TH:i:s\\Z', $retry_at ) . '" data-ran-booster-rate-limit="Fixture provider">Fixture provider is limiting lookups from this site. Try again in about 59 minutes.</time>';
	}

	private function assert_notice_refused( string $type, ?ProviderRegistry $providers = null ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		self::assertNull( $this->invoke_package_success_notice( $dashboard, $type, $providers ) );
		self::assertSame( array(), $dashboard->messages );
	}

	/** @return array<string, string> */
	private function signed_marker( string $type, string $operation, string $identifier ): array {
		return array(
			'ran_booster_result'        => $operation,
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => \wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
		);
	}

	private function assert_saved_warning( string $type, string $identifier, string $message ): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		self::assertSame( self::notice_outcome( 'edit', $identifier ), $this->invoke_package_success_notice( $dashboard, $type ) );
		self::assert_single_notice( $dashboard, 'warning', 'package_edit_unverified', $message, array( 'summary_only' => true ) );
	}
}
