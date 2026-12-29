<?php
/**
 * Dispatcher and security guard tests for Settings secure credential storage actions.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\SettingsAdminController;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\WordPressUpdaterLock;

final class SecretsStorageSetupDispatcherTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	private const STORAGE_SETTINGS_URL         = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
	private const NETWORK_STORAGE_SETTINGS_URL = 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage';

	#[Before]
	public function reset_storage_request_globals(): void {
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

	#[After]
	public function cleanup_storage_request_globals(): void {
		$this->stop_log_capture();
		$_GET  = array();
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_feedback_test']
		);
	}

	/** @param array<string, string> $fields */
	#[DataProvider( 'fallback_action_cases' )]
	public function test_storage_action_fallbacks_localize_without_leaking_throwables(
		string $action,
		array $fields,
		bool $throw_from_provisioner,
		string $code,
		string $source_message,
		?string $translated_message,
		string $failure_key,
		bool $expect_origin_mismatch = false
	): void {
		$_POST['ran_booster'] = array( 'action' => $action ) + $fields;
		if ( null !== $translated_message ) {
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source_message ] = $translated_message;
		}
		$expected_message = $translated_message ?? $source_message;
		$provisioner      = $throw_from_provisioner
			? new SetupActionProvisioner(
				$expect_origin_mismatch
					? self::provisioning_result( 'site_origin_confirmed' )
					: SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ),
				true
			)
			: null;

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'set_secrets_storage_provisioning_result' )
			->with(
				self::callback(
					static fn ( SecretsStorageProvisioningResult $result ): bool => $code === $result->code()
						&& ( '' === $expected_message || $expected_message === $result->message() )
						&& null === $result->candidate_path()
						&& ! str_contains( $result->message(), 'canary' )
						&& ( ! $expect_origin_mismatch || $result->site_origin_mismatch() )
				),
				$failure_key
			);
		$dashboard->expects( self::never() )->method( 'add_failure_message' );

		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
	}

	/** @return iterable<string, array{0: string, 1: array<string, string>, 2: bool, 3: string, 4: string, 5: ?string, 6: string, 7?: bool}> */
	public static function fallback_action_cases(): iterable {
		$reset_fields = array( 'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION );
		yield 'unavailable create' => array( 'create-secure-storage', array(), false, 'provisioner_unavailable', 'Automatic secure storage setup is unavailable.', 'Configuration automatique indisponible.', 'storage_setup_failed' );
		yield 'unavailable recover' => array( 'adopt-secure-storage', array(), false, 'provisioner_unavailable', 'Automatic storage recovery is unavailable.', 'Récupération automatique indisponible.', 'storage_adopt_failed' );
		yield 'unavailable reset' => array( 'reset-empty-storage', array(), false, 'provisioner_unavailable', 'Empty credential storage reset is unavailable.', 'Réinitialisation du stockage indisponible.', 'storage_reset_failed' );
		yield 'thrown create English' => array( 'create-secure-storage', array(), true, 'provisioning_failed', 'Automatic secure storage setup could not be completed.', null, 'storage_setup_failed' );
		yield 'thrown create translated' => array( 'create-secure-storage', array(), true, 'provisioning_failed', 'Automatic secure storage setup could not be completed.', 'Configuration automatique interrompue.', 'storage_setup_failed' );
		yield 'thrown recover translated' => array( 'adopt-secure-storage', array(), true, 'recovery_failed', 'Automatic storage recovery could not be completed.', 'Récupération automatique interrompue.', 'storage_adopt_failed' );
		yield 'thrown reset English' => array( 'reset-empty-storage', $reset_fields, true, 'storage_reset_failed', 'Empty credential storage could not be reset safely.', null, 'storage_reset_failed' );
		yield 'thrown reset translated' => array( 'reset-empty-storage', $reset_fields, true, 'storage_reset_failed', 'Empty credential storage could not be reset safely.', 'Réinitialisation sécurisée interrompue.', 'storage_reset_failed' );
		yield 'thrown confirm site origin preserves mismatch' => array( 'confirm-storage-site-origin', array(), true, 'site_origin_confirm_failed', '', null, 'storage_site_origin_confirm_failed', true );
	}

	/** @return iterable<string, array{array<string, string>, string, array<string, string>}> */
	public static function overview_forbidden_action_cases(): iterable {
		$overview = array(
			'page' => 'ran-booster',
			'tab'  => 'overview',
		);
		yield 'create without overview tab' => array( array( 'page' => 'ran-booster' ), 'create-secure-storage', array() );
		yield 'create from overview tab' => array( $overview, 'create-secure-storage', array() );
		yield 'adopt from overview tab' => array( $overview, 'adopt-secure-storage', array( 'recovery_token' => 'token' ) );
		yield 'reset from overview tab' => array( $overview, 'reset-empty-storage', array( 'reset_confirmation' => 'RESET' ) );
		yield 'confirm site origin from overview tab' => array( $overview, 'confirm-storage-site-origin', array() );
	}

	/**
	 * @param array<string, string> $query
	 * @param array<string, string> $fields
	 */
	#[DataProvider( 'overview_forbidden_action_cases' )]
	public function test_storage_actions_from_overview_are_rejected_and_logged_secret_free(
		array $query,
		string $action,
		array $fields
	): void {
		$_GET                 = $query;
		$_POST['ran_booster'] = array( 'action' => $action ) + $fields;
		$provisioner          = new SetupActionProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/canary/secrets.json' ) );
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_message' )->with(
			self::callback(
				static fn ( \WP_Error $error ): bool => 'ran_booster_storage_route_changed' === $error->get_error_code()
					&& array( 'feedback' => 'storage_route_changed' ) === $error->get_error_data()
			)
		);
		$dashboard->expects( self::never() )->method( 'set_secrets_storage_provisioning_result' );

		$this->start_log_capture();
		$this->dispatcher( $dashboard, $provisioner )->dispatch_post_requests();
		$lines = $this->captured_log_lines();

		self::assertFalse( $provisioner->has_mutations() );
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"storage_route_changed"', $lines[0] );
		self::assertStringNotContainsString( '/private/canary', $lines[0] );
	}

	public function test_storage_route_changed_link_and_redirect_use_network_admin_url_on_multisite(): void {
		foreach ( array(
			false => self::STORAGE_SETTINGS_URL,
			true  => self::NETWORK_STORAGE_SETTINGS_URL,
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
		$provisioner = new SetupActionProvisioner( self::provisioning_result( 'pending_verification' ) );

		$redirect = self::assert_throws(
			SetupActionRedirect::class,
			fn () => $this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests(),
			'Successful multisite setup must redirect to Network Admin.'
		);
		self::assertSame( self::NETWORK_STORAGE_SETTINGS_URL, $redirect->url );
	}

	/** @return iterable<string, array{string, array<string, string>, string, string, string, list<string>}> */
	public static function storage_action_security_cases(): iterable {
		$token = str_repeat( 'a', 64 );
		yield 'create' => array( 'create-secure-storage', array(), 'pending_verification', 'ran-booster-create-secure-storage', 'storage_configured', array( 'called' ) );
		yield 'adopt' => array( 'adopt-secure-storage', array( 'recovery_token' => $token ), 'pending_verification_previous', 'ran-booster-adopt-secure-storage', 'storage_adopted', array( $token ) );
		yield 'reset' => array( 'reset-empty-storage', array( 'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION ), 'storage_reset_current', 'ran-booster-reset-empty-storage', 'storage_reset', array( SecretsStorageProvisioner::RESET_CONFIRMATION ) );
		yield 'reset database key' => array( 'reset-database-key', array( 'reset_confirmation' => SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION ), 'storage_reset_manual', 'ran-booster-reset-database-key', 'storage_reset', array( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION ) );
		yield 'confirm site origin' => array( 'confirm-storage-site-origin', array(), 'site_origin_confirmed', 'ran-booster-confirm-storage-site-origin', 'storage_site_origin_confirmed', array( 'called' ) );
	}

	/**
	 * @param array<string, string> $fields
	 * @param list<string>          $expected_recorded
	 */
	#[DataProvider( 'storage_action_security_cases' )]
	public function test_protected_post_runs_storage_action_and_redirects_pathlessly(
		string $action,
		array $fields,
		string $result_kind,
		string $expected_nonce,
		string $expected_feedback,
		array $expected_recorded
	): void {
		$_POST['ran_booster'] = array( 'action' => $action ) + $fields;
		$provisioner          = new SetupActionProvisioner( self::provisioning_result( $result_kind ) );

		$redirect = self::assert_throws(
			SetupActionRedirect::class,
			fn () => $this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests(),
			'Successful ' . $action . ' must redirect for a fresh configuration load.'
		);
		self::assertSame( self::STORAGE_SETTINGS_URL, $redirect->url );
		self::assertStringNotContainsString( 'private', $redirect->url );
		self::assertSame( $expected_recorded, $provisioner->recorded( $action ) );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( $expected_nonce ), $GLOBALS['ran_booster_test_nonce_checks'] );

		$meta = $GLOBALS['ran_booster_feedback_test']['meta'][1] ?? array();
		self::assertArrayHasKey( FeedbackFlash::USER_META_KEY, $meta );
		self::assertArrayHasKey( 'codes', $meta[ FeedbackFlash::USER_META_KEY ] );
		self::assertSame( array( $expected_feedback ), $meta[ FeedbackFlash::USER_META_KEY ]['codes'] );
	}

	/** @param array<string, string> $fields */
	#[DataProvider( 'storage_action_security_cases' )]
	public function test_storage_actions_enforce_method_capabilities_file_mods_and_nonces(
		string $action,
		array $fields,
		string $result_kind,
		string $expected_nonce
	): void {
		$_POST['ran_booster'] = array( 'action' => $action ) + $fields;

		// 1. GET cannot execute mutations or check nonces.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$get_provisioner           = new SetupActionProvisioner( self::provisioning_result( $result_kind ) );
		$this->dispatcher( $this->createStub( Dashboard::class ), $get_provisioner )->dispatch_post_requests();
		self::assertFalse( $get_provisioner->has_mutations(), 'GET must not execute ' . $action );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		// 2. Missing activate_plugins stops before nonce or mutation.
		$_SERVER['REQUEST_METHOD']                                    = 'POST';
		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$this->assert_guard_refuses_action( $action, $result_kind, array(), '' );
		unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );

		// 3. Disallowed file changes stop before nonce or mutation.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$this->assert_guard_refuses_action(
			$action,
			$result_kind,
			array(),
			'This site does not allow file changes, so Booster cannot change its secure storage.'
		);
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );

		// 4. Invalid dedicated nonce stops before mutation.
		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		$this->assert_guard_refuses_action( $action, $result_kind, array( $expected_nonce ), '' );
	}

	public function test_failure_stays_on_protected_response_without_redirect_or_global_notice(): void {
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

		self::assertCount( 1, $provisioner->recorded( 'create-secure-storage' ) );
	}

	public function test_reset_confirmation_preserves_extra_spaces_so_relaxed_input_cannot_authorize_reset(): void {
		foreach ( array( 'RESET  STORAGE', ' RESET STORAGE ' ) as $invalid_phrase ) {
			$_POST       = array(
				'ran_booster' => array(
					'action'             => 'reset-empty-storage',
					'reset_confirmation' => $invalid_phrase,
				),
			);
			$provisioner = new SetupActionProvisioner( self::provisioning_result( 'storage_reset_request_invalid' ) );

			$this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests();

			self::assertSame( array( $invalid_phrase ), $provisioner->recorded( 'reset-empty-storage' ) );
			self::assertSame(
				'storage_reset_request_invalid',
				( new SecretsStorageProvisioner() )->reset_orphaned_storage( $invalid_phrase )->code()
			);
		}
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
		$request                                 = array( 'action' => $action ) + $extra_post;
		$_POST['ran_booster']                    = $request;
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->start_log_capture();

		$controller = new SettingsAdminController(
			$this->createMock( Dashboard::class ),
			new SetupActionProvisioner( self::provisioning_result( $result_kind ) ),
			static function (): never {
				throw new SetupActionRedirect( 'redirected' );
			},
			static function (): void {},
			static function (): never {
				throw new \LogicException( 'Unexpected HTMX response.' );
			},
			$activity
		);
		if ( $expects_redirect ) {
			self::assert_throws( SetupActionRedirect::class, static fn () => $controller->handle( $action, $request, true, false ) );
		} else {
			$controller->handle( $action, $request, true, false );
		}

		self::assertCount( 1, $connection->inserted );
		self::assertSame( $expected_operation, $connection->inserted[0]['operation'] );
		$update = end( $connection->prepared );
		self::assertIsArray( $update );
		self::assertArrayHasKey( 'args', $update );
		self::assertSame( $expects_redirect ? 'succeeded' : 'failed', $update['args'][0] );
		self::assertSame( $expected_activity_code, $update['args'][1] );

		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"' . $expected_log_code . '"', $lines[0] );
		self::assertStringNotContainsString( '/private/canary', $lines[0] );
	}

	/** @param list<string> $expected_nonces */
	private function assert_guard_refuses_action(
		string $action,
		string $result_kind,
		array $expected_nonces,
		string $expected_message
	): void {
		$GLOBALS['ran_booster_test_nonce_checks'] = array();
		$provisioner                              = new SetupActionProvisioner( self::provisioning_result( $result_kind ) );

		self::assert_throws(
			\RuntimeException::class,
			fn () => $this->dispatcher( $this->createStub( Dashboard::class ), $provisioner )->dispatch_post_requests(),
			'Guard must block ' . $action . ' before mutation.',
			'' === $expected_message ? null : $expected_message
		);
		self::assertFalse( $provisioner->has_mutations() );
		self::assertSame( $expected_nonces, $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	private static function provisioning_result( string $kind ): SecretsStorageProvisioningResult {
		return match ( $kind ) {
			'pending_verification'          => SecretsStorageProvisioningResult::pending_verification( '/private/canary/secrets.json' ),
			'pending_verification_previous' => SecretsStorageProvisioningResult::pending_verification( '/private/previous/secrets.json' ),
			'storage_reset'                 => SecretsStorageProvisioningResult::storage_reset( '/private/canary/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			'storage_reset_current'         => SecretsStorageProvisioningResult::storage_reset( '/private/current/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			'storage_reset_manual'          => SecretsStorageProvisioningResult::manual_required( 'storage_reset', 'Reset.' ),
			'site_origin_confirmed'         => SecretsStorageProvisioningResult::site_origin_confirmed( '/private/canary/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC ),
			default                         => SecretsStorageProvisioningResult::manual_required( $kind, 'Storage action refused.' ),
		};
	}

	private function dispatcher( Dashboard $dashboard, ?SecretsStorageProvisioner $provisioner ): Dispatcher {
		$providers = new ProviderRegistry();
		$plugins   = new class() extends PluginRepository {
			public function __construct() {}
		};
		$themes    = new class() extends ThemeRepository {
			public function __construct() {}
		};

		return new class(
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
		) extends Dispatcher {
			protected function redirect_to( string $url ): never {
				throw new SetupActionRedirect( $url );
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused action spy belongs to this dispatcher test.
final class SetupActionProvisioner extends SecretsStorageProvisioner {
	/** @var array<string, list<string>> */
	private array $calls = array();

	public function __construct(
		private readonly SecretsStorageProvisioningResult $result,
		private readonly bool $should_throw = false
	) {
	}

	/** @return list<string> */
	public function recorded( string $action ): array {
		return $this->calls[ $action ] ?? array();
	}

	public function has_mutations(): bool {
		return array() !== $this->calls;
	}

	public function provision(): SecretsStorageProvisioningResult {
		return $this->record( 'create-secure-storage', 'called' );
	}

	public function adopt_recovery( string $token ): SecretsStorageProvisioningResult {
		return $this->record( 'adopt-secure-storage', $token );
	}

	public function reset_orphaned_storage( string $confirmation ): SecretsStorageProvisioningResult {
		return $this->record( 'reset-empty-storage', $confirmation );
	}

	public function reset_unconfigured_database_key( string $phrase ): SecretsStorageProvisioningResult {
		return $this->record( 'reset-database-key', $phrase );
	}

	public function confirm_site_origin(): SecretsStorageProvisioningResult {
		return $this->record( 'confirm-storage-site-origin', 'called' );
	}

	private function record( string $action, string $value ): SecretsStorageProvisioningResult {
		$this->calls[ $action ][] = $value;
		if ( $this->should_throw ) {
			throw new \RuntimeException( 'Leaked path: /private/canary/secrets.json' );
		}

		return $this->result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Sentinel redirect exception belongs to this dispatcher test.
final class SetupActionRedirect extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
	}
}
