<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\WordPressUpdaterLock;

final class SecretsStorageSetupDispatcherTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET                      = array( 'page' => 'ran-booster-settings' );
		$_POST                     = array(
			'ran_booster' => array( 'action' => 'create-secure-storage' ),
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_test_capability_checks']  = array();
		$GLOBALS['ran_booster_test_nonce_checks']       = array();
		$GLOBALS['ran_booster_test_capabilities']       = array();
		$GLOBALS['ran_booster_test_nonce_valid']        = true;
		$GLOBALS['ran_booster_package_view_multisite']  = false;
		$GLOBALS['ran_booster_admin_test_translations'] = array();
		$GLOBALS['ran_booster_feedback_test']           = array(
			'user' => 1,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_feedback_test']
		);
	}

	#[DataProvider( 'unavailable_action_cases' )]
	public function test_unavailable_storage_actions_localize_fallbacks_without_changing_codes(
		string $action,
		string $code,
		string $source_message,
		string $translated_message,
		string $failure_key
	): void {
		$_POST['ran_booster']['action'] = $action;
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source_message ] = $translated_message;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with(
				self::callback(
					static fn ( SecretsStorageProvisioningResult $result ): bool => $code === $result->code()
						&& $translated_message === $result->message()
						&& null === $result->candidate_path()
				),
				$failure_key
			);

		$this->dispatcher( $dashboard, null )->dispatch_post_requests();
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function unavailable_action_cases(): iterable {
		yield 'create' => array(
			'create-secure-storage',
			'provisioner_unavailable',
			'Automatic secure storage setup is unavailable.',
			'Configuration automatique indisponible.',
			'storage_setup_failed',
		);
		yield 'recover' => array(
			'adopt-secure-storage',
			'provisioner_unavailable',
			'Automatic storage recovery is unavailable.',
			'Récupération automatique indisponible.',
			'storage_adopt_failed',
		);
		yield 'reset' => array(
			'reset-empty-storage',
			'provisioner_unavailable',
			'Empty credential storage reset is unavailable.',
			'Réinitialisation du stockage indisponible.',
			'storage_reset_failed',
		);
	}

	#[DataProvider( 'unexpected_failure_action_cases' )]
	public function test_unexpected_storage_action_failures_localize_fallbacks_without_leaking_the_throwable(
		string $action,
		string $code,
		string $source_message,
		string $translated_message,
		string $failure_key
	): void {
		$_POST['ran_booster']['action'] = $action;
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source_message ] = $translated_message;
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ),
			true
		);
		$dashboard   = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with(
				self::callback(
					static fn ( SecretsStorageProvisioningResult $result ): bool => $code === $result->code()
						&& $translated_message === $result->message()
						&& null === $result->candidate_path()
						&& ! str_contains( $result->message(), 'canary' )
				),
				$failure_key
			);

		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function unexpected_failure_action_cases(): iterable {
		yield 'create' => array(
			'create-secure-storage',
			'provisioning_failed',
			'Automatic secure storage setup could not be completed.',
			'Configuration automatique interrompue.',
			'storage_setup_failed',
		);
		yield 'recover' => array(
			'adopt-secure-storage',
			'recovery_failed',
			'Automatic storage recovery could not be completed.',
			'Récupération automatique interrompue.',
			'storage_adopt_failed',
		);
		yield 'reset' => array(
			'reset-empty-storage',
			'storage_reset_failed',
			'Empty credential storage could not be reset safely.',
			'Réinitialisation sécurisée interrompue.',
			'storage_reset_failed',
		);
	}

	public function test_create_from_the_overview_page_without_the_overview_tab_is_rejected(): void {
		$_GET        = array( 'page' => 'ran-booster' );
		$provisioner = new SetupActionProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ) );
		$dashboard   = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_message' )->with(
			self::callback(
				static fn ( \WP_Error $error ): bool => 'ran_booster_storage_route_changed' === $error->get_error_code()
					&& array( 'feedback' => 'storage_route_changed' ) === $error->get_error_data()
			)
		);
		$dashboard->expects( self::never() )->method( 'set_secrets_storage_provisioning_result' );
		$this->start_log_capture();
		try {
			$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		self::assertSame( 0, $provisioner->provision_calls );
		self::assertCount( 1, $lines );
		self::assertStringContainsString( 'secrets storage provision refused', $lines[0] );
		self::assertStringContainsString( '"outcome_code":"storage_route_changed"', $lines[0] );
		self::assertStringNotContainsString( '/private/canary', $lines[0] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_storage_route_changed_link_and_redirect_use_network_admin_url_on_multisite(): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		foreach ( array(
			false => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			true  => 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage',
		) as $is_multisite => $expected_url ) {
			$GLOBALS['ran_booster_package_view_multisite'] = (bool) $is_multisite;
			$_GET        = array( 'page' => 'ran-booster' );
			$provisioner = new SetupActionProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ) );
			$dashboard   = $this->createMock( Dashboard::class );
			$dashboard->expects( self::once() )->method( 'add_message' )->with(
				self::callback(
					static fn ( \WP_Error $error ): bool => 'ran_booster_storage_route_changed' === $error->get_error_code()
						&& str_contains( $error->get_error_message(), 'href="' . $expected_url . '"' )
				)
			);
			$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
		}

		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$_GET        = array( 'page' => 'ran-booster-settings' );
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::pending_verification( '/private/canary/secrets.json' )
		);

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'Successful multisite setup must redirect to Network Admin.' );
		} catch ( SetupActionRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage',
				$redirect->url
			);
		}
	}

	/** @return iterable<string, array{string, array<string,string>}> */
	public static function overview_forbidden_action_cases(): iterable {
		yield 'create' => array( 'create-secure-storage', array() );
		yield 'adopt' => array( 'adopt-secure-storage', array( 'recovery_token' => 'token' ) );
		yield 'reset' => array( 'reset-empty-storage', array( 'reset_confirmation' => 'RESET' ) );
		yield 'confirm site origin' => array( 'confirm-storage-site-origin', array() );
	}

	/** @param array<string,string> $fields */
	#[DataProvider( 'overview_forbidden_action_cases' )]
	public function test_storage_actions_from_overview_are_rejected( string $action, array $fields ): void {
		$_GET                 = array(
			'page' => 'ran-booster',
			'tab'  => 'overview',
		);
		$_POST['ran_booster'] = array_merge( array( 'action' => $action ), $fields );
		$provisioner          = new SetupActionProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ) );
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_message' )->with(
			self::callback(
				static fn ( \WP_Error $error ): bool => 'ran_booster_storage_route_changed' === $error->get_error_code()
					&& array( 'feedback' => 'storage_route_changed' ) === $error->get_error_data()
			)
		);
		$dashboard->expects( self::never() )->method( 'set_secrets_storage_provisioning_result' );

		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();

		self::assertSame( 0, $provisioner->provision_calls );
		self::assertSame( array(), $provisioner->adopt_tokens );
		self::assertSame( array(), $provisioner->reset_confirmations );
	}

	public function test_protected_post_provisions_and_redirects_without_result_data_in_the_url(): void {
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::pending_verification( '/private/canary/secrets.json' )
		);

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'Successful setup must redirect for a fresh configuration load.' );
		} catch ( SetupActionRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
				$redirect->url
			);
			self::assertStringNotContainsString( 'private', $redirect->url );
		}

		self::assertSame( 1, $provisioner->provision_calls );
		self::assertSame(
			array( 'manage_options', 'activate_plugins' ),
			$GLOBALS['ran_booster_test_capability_checks']
		);
		self::assertSame(
			array( 'ran-booster-create-secure-storage' ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
		self::assertSame(
			array( 'storage_configured' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);
	}

	public function test_get_cannot_provision_or_check_anonce(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$provisioner               = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::pending_verification( '/private/secrets.json' )
		);

		$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();

		self::assertSame( 0, $provisioner->provision_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_both_capabilities_are_required_before_mutation(): void {
		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::pending_verification( '/private/secrets.json' )
		);

		$this->expectException( \RuntimeException::class );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
		} finally {
			self::assertSame( 0, $provisioner->provision_calls );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
	}

	/** @return iterable<string, array{string, array<string,string>}> */
	public static function storage_change_action_cases(): iterable {
		yield from self::overview_forbidden_action_cases();
	}

	/** @param array<string,string> $fields */
	#[DataProvider( 'storage_change_action_cases' )]
	public function test_storage_changes_are_refused_before_the_nonce_when_file_changes_are_disallowed( string $action, array $fields ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$_POST['ran_booster']                                    = array_merge( array( 'action' => $action ), $fields );
		$provisioner = new SetupActionProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ) );

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'A storage change must stop when the site disallows file changes.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'This site does not allow file changes, so Booster cannot change its secure storage.', $failure->getMessage() );
		} finally {
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		}
		self::assertSame( array( 0, array(), array(), array() ), array( $provisioner->provision_calls, $provisioner->adopt_tokens, $provisioner->reset_confirmations, $GLOBALS['ran_booster_test_nonce_checks'] ) );
	}

	public function test_failure_stays_on_the_protected_response_without_redirect_or_global_notice(): void {
		$result      = SecretsStorageProvisioningResult::manual_required(
			'filesystem_probe_failed',
			'The private storage filesystem could not be verified.',
			'/private/canary/secrets.json'
		);
		$provisioner = new SetupActionProvisioner( $result );
		$dashboard   = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with( $result, 'storage_setup_failed' );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );

		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();

		self::assertSame( 1, $provisioner->provision_calls );
	}

	public function test_unexpected_failure_is_reduced_to_apathless_protected_result(): void {
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ),
			true
		);
		$dashboard   = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with(
				self::callback(
					static fn ( SecretsStorageProvisioningResult $result ): bool => 'provisioning_failed' === $result->code()
						&& null === $result->candidate_path()
						&& ! str_contains( $result->message(), 'canary' )
				),
				'storage_setup_failed'
			);
		$dashboard->expects( self::never() )->method( 'add_failure_message' );

		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
	}

	public function test_protected_post_adopts_atoken_bound_candidate_and_redirects(): void {
		$token       = str_repeat( 'a', 64 );
		$_POST       = array(
			'ran_booster' => array(
				'action'         => 'adopt-secure-storage',
				'recovery_token' => $token,
			),
		);
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::pending_verification( '/private/previous/secrets.json' )
		);

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'Successful recovery must redirect for fresh configuration verification.' );
		} catch ( SetupActionRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
				$redirect->url
			);
		}

		self::assertSame( array( $token ), $provisioner->adopt_tokens );
		self::assertSame(
			array( 'ran-booster-adopt-secure-storage' ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
		self::assertSame(
			array( 'storage_adopted' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);
	}

	public function test_get_cannot_adopt_storage(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array(
			'ran_booster' => array(
				'action'         => 'adopt-secure-storage',
				'recovery_token' => str_repeat( 'a', 64 ),
			),
		);
		$provisioner               = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::pending_verification( '/private/previous/secrets.json' )
		);

		$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();

		self::assertSame( array(), $provisioner->adopt_tokens );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_protected_post_resets_only_through_the_typed_guard_and_redirects_pathlessly(): void {
		$_POST       = array(
			'ran_booster' => array(
				'action'             => 'reset-empty-storage',
				'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			),
		);
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::storage_reset(
				'/private/current/secrets.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			)
		);

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'Successful reset must redirect to a fresh protected Overview response.' );
		} catch ( SetupActionRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
				$redirect->url
			);
			self::assertStringNotContainsString( 'private', $redirect->url );
		}

		self::assertSame( array( SecretsStorageProvisioner::RESET_CONFIRMATION ), $provisioner->reset_confirmations );
		self::assertSame(
			array( 'ran-booster-reset-empty-storage' ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
		self::assertSame(
			array( 'storage_reset' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);
	}

	public function test_reset_confirmation_preserves_extra_spaces_so_relaxed_input_cannot_authorize_reset(): void {
		foreach ( array( 'RESET  STORAGE', ' RESET STORAGE ' ) as $invalid_phrase ) {
			$_POST       = array(
				'ran_booster' => array(
					'action'             => 'reset-empty-storage',
					'reset_confirmation' => $invalid_phrase,
				),
			);
			$provisioner = new SetupActionProvisioner(
				SecretsStorageProvisioningResult::manual_required(
					'storage_reset_request_invalid',
					'The empty-storage reset request is invalid. Review the current storage state and try again.'
				)
			);

			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();

			self::assertSame( array( $invalid_phrase ), $provisioner->reset_confirmations );
			$real_provisioner = new SecretsStorageProvisioner();
			$refused          = $real_provisioner->reset_orphaned_storage( $invalid_phrase );
			self::assertSame( 'storage_reset_request_invalid', $refused->code() );
		}
	}

	public function test_get_cannot_reset_storage(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array(
			'ran_booster' => array(
				'action'             => 'reset-empty-storage',
				'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			),
		);
		$provisioner               = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::storage_reset(
				'/private/current/secrets.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			)
		);

		$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();

		self::assertSame( array(), $provisioner->reset_confirmations );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_reset_requires_both_capabilities_before_nonce_or_mutation(): void {
		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$_POST       = array(
			'ran_booster' => array(
				'action'             => 'reset-empty-storage',
				'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			),
		);
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::storage_reset(
				'/private/current/secrets.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			)
		);

		$this->expectException( \RuntimeException::class );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
		} finally {
			self::assertSame( array(), $provisioner->reset_confirmations );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
	}

	public function test_reset_requires_its_dedicated_valid_nonce(): void {
		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		$_POST                                   = array(
			'ran_booster' => array(
				'action'             => 'reset-empty-storage',
				'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			),
		);
		$provisioner                             = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::storage_reset(
				'/private/current/secrets.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			)
		);

		$this->expectException( \RuntimeException::class );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
		} finally {
			self::assertSame( array(), $provisioner->reset_confirmations );
			self::assertSame( array( 'ran-booster-reset-empty-storage' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
	}

	public function test_unexpected_reset_failure_is_reduced_to_apathless_protected_result(): void {
		$_POST       = array(
			'ran_booster' => array(
				'action'             => 'reset-empty-storage',
				'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			),
		);
		$provisioner = new SetupActionProvisioner(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/current/secrets.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			true
		);
		$dashboard   = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with(
				self::callback(
					static fn ( SecretsStorageProvisioningResult $result ): bool => 'storage_reset_failed' === $result->code()
						&& null === $result->candidate_path()
						&& ! str_contains( $result->message(), 'canary' )
				),
				'storage_reset_failed'
			);

		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
	}

	/** @return iterable<string, array{string, array<string, string>, string, bool, string, string, string}> */
	public static function storage_telemetry_cases(): iterable {
		yield 'create succeeded' => array( 'create-secure-storage', array(), 'pending_verification', true, 'storage.provision', 'storage_configured', 'storage_configured' );
		yield 'adopt write failed' => array( 'adopt-secure-storage', array( 'recovery_token' => 'tok' ), 'recovery_write_failed', false, 'storage.adopt', 'recovery_write_failed', 'recovery_write_failed' );
		yield 'adopt uncatalogued refusal' => array( 'adopt-secure-storage', array( 'recovery_token' => 'tok' ), 'recovery_token_invalid', false, 'storage.adopt', 'recovery_token_invalid', 'storage_recovery_failed' );
		yield 'reset refused' => array( 'reset-empty-storage', array( 'reset_confirmation' => 'RESET EMPTY STORAGE' ), 'storage_reset_refused', false, 'storage.reset', 'storage_reset_refused', 'storage_reset_refused' );
		yield 'reset invalid request' => array( 'reset-empty-storage', array( 'reset_confirmation' => 'WRONG' ), 'storage_reset_request_invalid', false, 'storage.reset', 'storage_reset_request_invalid', 'storage_reset_failed' );
		yield 'reset succeeded' => array( 'reset-empty-storage', array( 'reset_confirmation' => 'RESET EMPTY STORAGE' ), 'storage_reset', true, 'storage.reset', 'storage_reset', 'storage_reset' );
		yield 'reset database key refused' => array( 'reset-database-key', array( 'reset_confirmation' => SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION ), 'storage_reset_refused', false, 'storage.reset', 'storage_reset_refused', 'storage_reset_refused' );
		yield 'reset database key succeeded' => array( 'reset-database-key', array( 'reset_confirmation' => SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION ), 'storage_reset', true, 'storage.reset', 'storage_reset', 'storage_reset' );
		yield 'confirm site origin failed' => array( 'confirm-storage-site-origin', array(), 'site_origin_confirm_failed', false, 'storage.confirm_origin', 'site_origin_confirm_failed', 'site_origin_confirm_failed' );
		yield 'confirm site origin succeeded' => array( 'confirm-storage-site-origin', array(), 'site_origin_confirmed', true, 'storage.confirm_origin', 'storage_site_origin_confirmed', 'storage_site_origin_confirmed' );
	}

	public function test_reset_database_key_enforces_authority_nonce_file_mods_and_redirects_pathlessly(): void {
		$success_result = SecretsStorageProvisioningResult::manual_required( 'storage_reset', 'Reset.' );
		$_POST          = array(
			'ran_booster' => array(
				'action'             => 'reset-database-key',
				'reset_confirmation' => SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION,
			),
		);

		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$denied_provisioner = new SetupActionProvisioner( $success_result );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $denied_provisioner )->dispatch_post_requests();
			self::fail( 'Expected capability check to fail.' );
		} catch ( \RuntimeException ) {
			self::assertSame( array(), $denied_provisioner->reset_database_key_confirmations );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
		unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );

		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		$bad_nonce_provisioner                   = new SetupActionProvisioner( $success_result );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $bad_nonce_provisioner )->dispatch_post_requests();
			self::fail( 'Expected nonce check to fail.' );
		} catch ( \RuntimeException ) {
			self::assertSame( array(), $bad_nonce_provisioner->reset_database_key_confirmations );
			self::assertSame( array( 'ran-booster-reset-database-key' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
		$GLOBALS['ran_booster_test_nonce_valid']  = true;
		$GLOBALS['ran_booster_test_nonce_checks'] = array();

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$file_mods_provisioner                                   = new SetupActionProvisioner( $success_result );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $file_mods_provisioner )->dispatch_post_requests();
			self::fail( 'Expected DISALLOW_FILE_MODS check to fail.' );
		} catch ( \RuntimeException ) {
			self::assertSame( array(), $file_mods_provisioner->reset_database_key_confirmations );
		}
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );

		$provisioner = new SetupActionProvisioner( $success_result );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'Expected successful database key reset to redirect.' );
		} catch ( SetupActionRedirect $redirect ) {
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $redirect->url );
		}
		self::assertSame( array( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION ), $provisioner->reset_database_key_confirmations );
		self::assertSame( array( 'ran-booster-reset-database-key' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame(
			array( 'storage_reset' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);
	}

	public function test_confirm_storage_site_origin_enforces_authority_nonce_file_mods_and_redirects(): void {
		$success = SecretsStorageProvisioningResult::site_origin_confirmed( '/private/canary/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		$_POST   = array( 'ran_booster' => array( 'action' => 'confirm-storage-site-origin' ) );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$denied = new SetupActionProvisioner( $success );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $denied )->dispatch_post_requests();
			self::fail( 'Expected capability check to fail.' );
		} catch ( \RuntimeException ) {
			self::assertSame( 0, $denied->confirm_site_origin_calls );
		}
		unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$blocked = new SetupActionProvisioner( $success );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $blocked )->dispatch_post_requests();
			self::fail( 'Expected DISALLOW_FILE_MODS check to fail.' );
		} catch ( \RuntimeException ) {
			self::assertSame( 0, $blocked->confirm_site_origin_calls );
		}
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );

		$provisioner = new SetupActionProvisioner( $success );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();
			self::fail( 'Expected successful confirmation to redirect.' );
		} catch ( SetupActionRedirect $redirect ) {
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $redirect->url );
		}
		self::assertSame( 1, $provisioner->confirm_site_origin_calls );
		self::assertSame( array( 'ran-booster-confirm-storage-site-origin' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame(
			array( 'storage_site_origin_confirmed' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][1][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);

		// A thrown confirmation failure still preserves site_origin_mismatch so the retry control stays visible.
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with(
				self::callback( static fn ( SecretsStorageProvisioningResult $result ): bool => 'site_origin_confirm_failed' === $result->code() && $result->site_origin_mismatch() ),
				'storage_site_origin_confirm_failed'
			);
		$this->dispatcher( $dashboard, new SetupActionProvisioner( $success, true ) )->dispatch_post_requests();
	}

	/** @param array<string, string> $extra_post */
	#[DataProvider( 'storage_telemetry_cases' )]
	public function test_secure_storage_actions_emit_secret_free_logs_and_activity(
		string $action,
		array $extra_post,
		string $result_kind,
		bool $expects_redirect,
		string $expected_operation,
		string $expected_log_code,
		string $expected_activity_code
	): void {
		$result = match ( $result_kind ) {
			'pending_verification' => SecretsStorageProvisioningResult::pending_verification( '/private/canary/secrets.json' ),
			'storage_reset' => SecretsStorageProvisioningResult::storage_reset( '/private/canary/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			'site_origin_confirmed' => SecretsStorageProvisioningResult::site_origin_confirmed( '/private/canary/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			default => SecretsStorageProvisioningResult::manual_required( $result_kind, 'Storage action refused.' ),
		};
		$request                                 = array( 'action' => $action ) + $extra_post;
		$_POST['ran_booster']                    = $request;
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$directory                               = sys_get_temp_dir() . '/ran-storage-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$dashboard  = $this->createMock( Dashboard::class );
			$controller = new \RAN\Admin\SettingsAdminController(
				$dashboard,
				new SetupActionProvisioner( $result ),
				static function (): never {
					throw new SetupActionRedirect( 'redirected' );
				},
				static function (): void {},
				static function (): never {
					throw new \LogicException( 'Unexpected HTMX response.' );
				},
				$activity
			);
			try {
				$controller->handle( $action, $request, true, false );
				self::assertFalse( $expects_redirect );
			} catch ( SetupActionRedirect ) {
				self::assertTrue( $expects_redirect );
			}

			self::assertCount( 1, $connection->inserted );
			self::assertSame( $expected_operation, $connection->inserted[0]['operation'] );
			$update = end( $connection->prepared );
			self::assertIsArray( $update );
			self::assertSame( $expects_redirect ? 'succeeded' : 'failed', $update['args'][0] );
			self::assertSame( $expected_activity_code, $update['args'][1] );

			$lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 1, $lines );
			self::assertStringContainsString( '"outcome_code":"' . $expected_log_code . '"', $lines[0] );
			self::assertStringNotContainsString( '/private/canary', $lines[0] );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'] );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	private function dispatcher( Dashboard $dashboard, ?SecretsStorageProvisioner $provisioner ): Dispatcher {
		$providers = new ProviderRegistry();
		$plugins   = new class() extends PluginRepository { public function __construct() {} };
		$themes    = new class() extends ThemeRepository { public function __construct() {} };

		return new SetupActionDispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class ),
			null,
			null,
			null,
			null,
			null,
			$provisioner
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused action spies belong to this dispatcher test.
final class SetupActionProvisioner extends SecretsStorageProvisioner {
	public int $provision_calls           = 0;
	public int $confirm_site_origin_calls = 0;
	/** @var list<string> */
	public array $adopt_tokens = array();
	/** @var list<string> */
	public array $reset_confirmations = array();
	/** @var list<string> */
	public array $reset_database_key_confirmations = array();

	public function __construct(
		private readonly SecretsStorageProvisioningResult $result,
		private readonly bool $should_throw = false
	) {
	}

	public function provision(): SecretsStorageProvisioningResult {
		++$this->provision_calls;
		if ( $this->should_throw ) {
			throw new \RuntimeException( 'Leaked path: /private/canary/secrets.json' );
		}

		return $this->result;
	}

	public function adopt_recovery( string $token ): SecretsStorageProvisioningResult {
		$this->adopt_tokens[] = $token;
		if ( $this->should_throw ) {
			throw new \RuntimeException( 'Leaked path: /private/canary/secrets.json' );
		}

		return $this->result;
	}

	public function reset_orphaned_storage( string $confirmation ): SecretsStorageProvisioningResult {
		$this->reset_confirmations[] = $confirmation;
		if ( $this->should_throw ) {
			throw new \RuntimeException( 'Leaked path: /private/canary/secrets.json' );
		}

		return $this->result;
	}

	public function reset_unconfigured_database_key( string $phrase ): SecretsStorageProvisioningResult {
		$this->reset_database_key_confirmations[] = $phrase;
		if ( $this->should_throw ) {
			throw new \RuntimeException( 'Leaked path: /private/canary/secrets.json' );
		}

		return $this->result;
	}

	public function confirm_site_origin(): SecretsStorageProvisioningResult {
		++$this->confirm_site_origin_calls;
		if ( $this->should_throw ) {
			throw new \RuntimeException( 'Leaked path: /private/canary/secrets.json' );
		}

		return $this->result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused action spies belong to this dispatcher test.
final class SetupActionDispatcher extends Dispatcher {
	protected function redirect_to( string $url ): never {
		// Test spy preserves the fixed redirect URL for assertions.
		throw new SetupActionRedirect( $url );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused action spies belong to this dispatcher test.
final class SetupActionRedirect extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
	}
}
