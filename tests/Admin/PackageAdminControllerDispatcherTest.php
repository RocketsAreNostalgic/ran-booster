<?php
/**
 * Dispatcher tests for PackageAdminController authorization, security boundaries, and HTTP status headers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/InMemoryPublicRepositoryLookupProfileStore.php';
require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/NonceFieldHttpFunctions.php';

use PHPUnit\Framework\Attributes\{After, Before, DataProvider, TestWith};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RAN\{AbstractPackage, Dashboard, Dispatcher, ManagedRepository, Package, PackageRepositoryRequestResolver, PackageSource};
use RAN\Admin\{AdminTabRegistry, BulkPackageAction, BulkPackageResult, ManagedPackageWebhookAuthorityResolver, PackageAdminController, PackagePagePresenter, ProviderTabLinks, RepositoryPickerController};
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCoordinator};
use RAN\Internal\CoreContainer;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderRequestFailed, PublicRepositoryBrowseMetadata, RepositoryBrowseRequest, RepositoryBrowseResult, RepositoryBrowser, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner};
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginRepository, ThemeRepository};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\{ExternalFixturePreparedArchive, ExternalFixtureProvider};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, BuildsStubDashboard, CapturesBoosterLog, HtmxResponseCapture, InMemoryPublicRepositoryLookupProfileStore, StubRepositoryProvider};
use RAN\WordPress\WordPressUpdaterLock;
use WP_Error;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class PackageAdminControllerDispatcherTest extends TestCase {

	use AssertsExceptions;
	use AssertsMarkupStrings;
	use BuildsStubDashboard;
	use CapturesBoosterLog;

	#[Before]
	protected function set_up(): void {
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_test_capability_checks']           = array();
		$GLOBALS['ran_booster_test_nonce_checks']                = array();
		$GLOBALS['ran_booster_test_capabilities']                = array();
		$GLOBALS['ran_booster_test_nonce_valid']                 = true;
	}

	#[After]
	protected function tear_down(): void {
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	/** @return array<string, array{int, ?ProviderFailure, bool, array<string, string>, string, ?string, ?string, bool, ?int}> */
	public static function refused_edit_saves(): array {
		$rate_limit = 'GitHub is limiting lookups from this site. Try again later. Nothing was saved.';
		$rel_change = array(
			'credential_id'          => 'new-rejected-profile',
			'expected_credential_id' => 'old-profile',
		);
		$cases      = array(
			'transient branch failure'   => array( 0, new ProviderFailure( 'rate_limited', retry_after: 60 ), true, array( 'branch' => 'renamed' ), 'plugin', null, null, false, null ),
			'rate limit empty branch'    => array( 429, null, false, array( 'branch' => '' ), 'plugin', $rate_limit, null, false, null ),
			'rate limit changed repo'    => array( 429, null, false, array( 'repository' => 'owner/replacement' ), 'plugin', $rate_limit, null, false, null ),
			'identity change on repo'    => array( 0, new ProviderFailure( 'repository_identity_changed' ), false, array( 'repository' => 'owner/replacement' ), 'plugin', 'The repository changed identity. Review the package source.', 'repository_identity_changed', false, null ),
			'definitive reason with 503' => array( 0, new ProviderFailure( 'repository_not_found', 503 ), false, array(), 'plugin', null, null, false, null ),
			'release cred 401 plugin'    => array( 401, null, false, $rel_change, 'plugin', null, null, true, 1 ),
			'release cred 401 theme'     => array( 401, null, false, $rel_change, 'theme', null, null, true, 1 ),
		);
		foreach ( array( 401, 403, 404, 0 ) as $code ) {
			$cases[ 'definitive ' . $code . ' no leak' ] = array( $code, null, false, array(), 'plugin', null, null, false, null );
		}
		foreach ( array(
			'ref_not_found'    => 'The selected branch could not be found. Check the branch name on the provider.',
			'redirect_blocked' => 'The Git provider redirected the request somewhere that is not allowed.',
		) as $reason => $expected ) {
			foreach ( array( false, true ) as $after_lookup ) {
				foreach ( array( 'plugin', 'theme' ) as $type ) {
					$cases[ $reason . ( $after_lookup ? ' branch ' : ' repo ' ) . $type ] = array( 503, new ProviderFailure( $reason, 503 ), $after_lookup, array(), $type, $expected, null, false, null );
				}
			}
		}

		return $cases;
	}

	/** @param array<string, string> $overrides */
	#[DataProvider( 'refused_edit_saves' )]
	public function test_refused_provider_lookups_block_save_without_leaking_provider_text( int $code, ?ProviderFailure $failure, bool $after_lookup, array $overrides, string $type, ?string $expected_message, ?string $expected_reason, bool $release_managed, ?int $expected_lookups ): void {
		$provider = $this->failing_provider( $code, $failure, $after_lookup, 'sntl-cred-7c1d https://signed.example.test/a.zip?token=sntl-cred-7c1d' );
		$package  = self::fixture_package( $type, is_private: $release_managed, credential_id: $release_managed ? 'old-profile' : null );
		if ( $release_managed ) {
			$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		}
		$dashboard = $this->expecting_failure_dashboard(
			static fn ( mixed $notice ): bool => $notice instanceof WP_Error
				&& ! str_contains( $notice->get_error_message() . (string) wp_json_encode( $notice->get_error_data() ), 'sntl-cred' )
				&& ( null === $expected_message || $expected_message === $notice->get_error_message() ),
			static fn ( array $context ): bool => ! str_contains( implode( ' ', $context ), 'sntl-cred' )
				&& ( null === $expected_reason || ( isset( $context['reason'] ) && $expected_reason === $context['reason'] ) )
		);

		self::assertFalse( $this->manage_edit( $provider, $package, $dashboard, $overrides, $type ) );
		if ( null !== $expected_lookups ) {
			self::assertSame( $expected_lookups, $provider->lookups );
		}
	}

	/** @return array<string, array{int, ?ProviderFailure, bool, string, array<string, string>, bool, int, ?string, ?string}> */
	public static function controller_save_wiring_cases(): array {
		return array(
			'unchanged disabled skips lookup'           => array( 401, null, false, 'branch', array( 'deployment_policy' => 'disabled' ), true, 0, 'updates_disabled', 'updates_disabled' ),
			'unchanged rate-limited falls back'         => array( 429, null, false, 'branch', array(), true, 1, 'rate_limited', 'http_429' ),
			'release-managed skips branch check'        => array( 404, new ProviderFailure( 'ref_not_found', 404 ), true, 'release_asset', array(), true, 1, null, null ),
			'reinstall on rate-limit does not fallback' => array( 429, null, false, 'branch', array( 'reinstall_after_save' => '1' ), false, 1, null, null ),
		);
	}

	/** @param array<string, string> $overrides */
	#[DataProvider( 'controller_save_wiring_cases' )]
	public function test_controller_save_wiring_for_disabled_rate_limited_and_release_managed_packages( int $code, ?ProviderFailure $failure, bool $after_lookup, string $source, array $overrides, bool $should_succeed, int $expected_lookups, ?string $expected_skip_marker, ?string $expected_log_outcome ): void {
		$provider = $this->failing_provider( $code, $failure, $after_lookup );
		$package  = self::fixture_package();
		if ( 'release_asset' === $source ) {
			$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		}
		$_POST['_ran_booster_reinstall_nonce'] = 'test-nonce';
		$dashboard                             = $should_succeed
			? $this->expecting_save_dashboard(
				'edit-plugin',
				static fn ( array $resolved ): bool => null === $expected_skip_marker
					|| ( ( $resolved['repository_check_skipped'] ?? null ) === $expected_skip_marker && 'repository-id' === $resolved['provider_repository_id'] )
			)
			: $this->expecting_failure_dashboard();

		[ $result, $lines ] = $this->capture_logs( fn (): bool|string => $this->manage_edit( $provider, $package, $dashboard, $overrides ) );

		self::assertSame( $should_succeed ? 'https://example.test/redirect' : false, $result );
		self::assertSame( $expected_lookups, $provider->lookups );
		if ( null !== $expected_log_outcome ) {
			self::assertSame( array( '[ran-booster] package repository check skipped {"event":"package_repository_check_skipped","operation":"edit-plugin","outcome_code":"' . $expected_log_outcome . '","step":"package_repository_resolve"}' ), $lines );
		}
	}

	public function test_a_refused_bulk_action_names_the_refusing_lock_owner_on_its_signed_result_page(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The real updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = new AttemptRepositoryDatabase();
		$_POST           = array();
		WordPressUpdaterLock::take_refusal();
		try {
			$token      = ( new WordPressUpdaterLock() )->acquire();
			$controller = new PackageAdminController();
			self::assertTrue( ( new WordPressUpdaterLock() )->is_occupied() );

			// Non-lock bulk error never names the holder of a refusal left over from earlier in the request.
			$url = $controller->bulk_redirect( 'plugin', BulkPackageResult::error( BulkPackageAction::QUEUE_UPDATE, 2, 'credential_unavailable' ), array() );
			self::assertStringNotContainsString( 'ran_booster_bulk_lock', $url );

			$url = $controller->bulk_redirect( 'plugin', BulkPackageResult::error( BulkPackageAction::QUEUE_UPDATE, 2, 'unavailable' ), array() );
			self::assertNull( WordPressUpdaterLock::take_refusal() );
			$parsed = wp_parse_url( $url );
			parse_str( is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '', $query );
			self::assertSame( $token, $query['ran_booster_bulk_lock'] ?? null );

			foreach ( array(
				$token                                => 1,
				'1700000000.' . str_repeat( '9', 27 ) => 0,
			) as $lock_token => $named ) {
				$_GET      = array( 'ran_booster_bulk_lock' => (string) $lock_token ) + $query;
				$dashboard = $this->createMock( Dashboard::class );
				$dashboard->expects( self::exactly( $named ) )->method( 'name_refusing_lock_owner' )->with( $token );
				$codes = array();
				$controller->add_bulk_notice(
					$dashboard,
					'plugin',
					static function ( array $message ) use ( &$codes ): void {
						$codes[] = $message['code'];
					}
				);
				self::assertSame( 1 === $named ? array( 'ran_booster_bulk_unavailable' ) : array(), $codes );
			}
		} finally {
			WordPressUpdaterLock::take_refusal();
			$_GET = array();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	/** @return array<string, array{string, string, string}> */
	public static function recovery_boundary_cases(): array {
		$cases = array();
		foreach ( array( 'registered', 'unregistered' ) as $mode ) {
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				foreach ( array( 'non_post', 'capability', 'nonce', 'missing_digest', 'allowed' ) as $boundary ) {
					$cases[ $mode . '-' . $type . '-' . $boundary ] = array( $mode, $type, $boundary );
				}
			}
		}

		return $cases;
	}

	#[DataProvider( 'recovery_boundary_cases' )]
	public function test_recovery_enforces_post_only_capability_distinct_nonce_and_confirmation_gates( string $mode, string $type, string $boundary ): void {
		$unregistered = 'unregistered' === $mode;
		$identifier   = 'plugin' === $type
			? ( $unregistered ? 'broken-plugin/broken-plugin.php' : 'example/example.php' )
			: ( $unregistered ? 'broken-theme' : 'example' );
		$token        = 'gh:repo-42:11111111-1111-4111-8111-111111111111';
		$allowed      = 'allowed' === $boundary;
		$is_post      = 'non_post' !== $boundary;
		$nonce_action = $unregistered
			? PackageAdminController::unregistered_recovery_action( $type, $identifier, $token, 'row' )
			: PackageAdminController::recovery_action( $type, $identifier, $token, 'row', 'files' );

		self::assertNotSame(
			PackageAdminController::recovery_action( $type, $identifier, $token, 'row', '' ),
			PackageAdminController::unregistered_recovery_action( $type, $identifier, $token, 'row' )
		);

		$base_request = array(
			'identifier'     => $identifier,
			'adoption_token' => $token,
			'digest'         => 'row',
		) + ( $unregistered ? array( 'recovery_mode' => 'unregistered' ) : array( 'installed_digest' => 'files' ) );

		foreach ( $unregistered && $allowed ? array( true, false ) : array( true ) as $folder_absent ) {
			$record   = array(
				'package'        => $identifier,
				'adoption_token' => $token,
				'corrupt_policy' => 'invalid',
			);
			$original = $record;
			$gateway  = $this->createMock( PackageRemovalGateway::class );
			$gateway->expects( self::never() )->method( 'delete_plugin' );
			$gateway->expects( self::never() )->method( 'delete_theme' );
			$gateway->expects( $allowed ? self::once() : self::never() )->method( 'invalidate_native_target' )->with( $type, $identifier );
			if ( $unregistered ) {
				$gateway->method( 'installed_targets' )->willReturn( array() );
				$gateway->expects( $allowed ? self::once() : self::never() )->method( 'deletion_postcondition' )->with( $type, $identifier, true )->willReturn( static fn (): bool => $folder_absent );
			} else {
				$gateway->expects( $allowed ? self::once() : self::never() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'files' );
			}

			$plugins    = $this->createMock( PluginRepository::class );
			$themes     = $this->createMock( ThemeRepository::class );
			$repository = 'plugin' === $type ? $plugins : $themes;
			$other      = 'plugin' === $type ? $themes : $plugins;
			$other->expects( self::never() )->method( 'recover_unlink' );
			$repository->expects( $allowed ? self::once() : self::never() )->method( 'recover_unlink' )
				->with( $identifier, $token, 'row', self::isCallable() )
				->willReturnCallback(
					static function ( string $target, string $lifetime, string $digest, callable $guard ) use ( &$record ): PackageMutationResult {
						unset( $target, $lifetime, $digest );
						$guard();
						$record = null;

						return PackageMutationResult::changed( PackageStorageOperation::DELETE );
					}
				);
			$lock = $this->createMock( WordPressUpdaterLock::class );
			$lock->expects( $allowed ? self::once() : self::never() )->method( 'acquire' )->willReturn( 'fixture-lock' );
			$lock->expects( $allowed ? self::once() : self::never() )->method( 'current_token' )->willReturn( 'fixture-lock' );
			$lock->expects( $allowed ? self::once() : self::never() )->method( 'release' )->with( 'fixture-lock' )->willReturn( true );
			$attempts   = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
			$controller = new PackageAdminController( removals: new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock ) );

			$request = $base_request;
			if ( 'missing_digest' === $boundary ) {
				unset( $request['digest'] );
			}
			$GLOBALS['ran_booster_test_capability_checks']                       = array();
			$GLOBALS['ran_booster_test_nonce_checks']                            = array();
			$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = 'capability' !== $boundary;
			$GLOBALS['ran_booster_test_nonce_valid']                             = 'nonce' !== $boundary;

			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( in_array( $boundary, array( 'nonce', 'missing_digest' ), true ) ? self::once() : self::never() )->method( 'add_failure_message' );

			$result = null;
			if ( 'capability' === $boundary ) {
				self::assert_permission_denied( static fn (): bool|string => $controller->manage( $dashboard, 'recover-' . $type, $request, true ), $type . '-' . $boundary );
			} else {
				$result = $controller->manage( $dashboard, 'recover-' . $type, $request, $is_post );
				if ( ! $allowed ) {
					self::assertFalse( $result );
				}
			}
			self::assertSame( $is_post ? array( 'manage_options', 'update_' . $type . 's' ) : array(), $GLOBALS['ran_booster_test_capability_checks'] );
			self::assertSame( in_array( $boundary, array( 'non_post', 'capability', 'missing_digest' ), true ) ? array() : array( $nonce_action ), $GLOBALS['ran_booster_test_nonce_checks'] );
			self::assertSame( $allowed ? null : $original, $record );
			if ( $allowed ) {
				self::assertIsString( $result );
				if ( $unregistered ) {
					self::assert_contains_all( $result, array( 'page=ran-booster-' . $type . 's', 'ran_booster_result=' . ( $folder_absent ? 'unlink-absent' : 'unlink-on-disk' ), 'ran_booster_package=' . rawurlencode( $identifier ) ) );
					self::assertStringNotContainsString( 'connect=', $result );
				} else {
					self::assert_contains_all( $result, array( 'connect=' . rawurlencode( $identifier ), 'ran_booster_package=' . rawurlencode( $identifier ) ) );
				}
			}
		}
	}

	/** @return array<string, array{string, string, ?string, array<string, string>, ?string, bool}> */
	public static function unavailable_stored_provider_rejections(): array {
		return array(
			'unhydrated package'          => array( 'edit-plugin', 'fixture/fixture.php', null, array( 'provider' => 'gh' ), 'Booster could not verify the managed package Git provider. No changes were made.', true ),
			'plugin edit'                 => array(
				'edit-plugin',
				'fixture/fixture.php',
				'temporarily-offline',
				array(
					'provider'   => 'gh',
					'repository' => 'owner/replacement',
				),
				null,
				false,
			),
			'theme edit'                  => array(
				'edit-theme',
				'fixture-theme',
				'temporarily-offline',
				array(
					'provider'   => 'gh',
					'repository' => 'owner/replacement',
				),
				null,
				false,
			),
			'disabled edit changed field' => array(
				'edit-plugin',
				'fixture/fixture.php',
				'temporarily-offline',
				array(
					'provider'          => 'temporarily-offline',
					'repository'        => 'owner/original',
					'credential_id'     => '',
					'branch'            => 'changed-branch',
					'subdirectory'      => '',
					'deployment_policy' => 'disabled',
				),
				'Only turning updates off is allowed until this package\'s stored Git provider is registered again.',
				false,
			),
		);
	}

	/** @param array<string, string> $request */
	#[DataProvider( 'unavailable_stored_provider_rejections' )]
	public function test_unavailable_stored_provider_rejects_edit_before_resolving_the_submitted_provider( string $action, string $identifier, ?string $stored_provider, array $request, ?string $expected_message, bool $expects_type_error ): void {
		$package              = self::make_package( $identifier, $stored_provider );
		$submitted            = new ExternalFixtureProvider( 'gh' );
		$id_field             = 'edit-theme' === $action ? 'stylesheet' : 'file';
		$_POST['ran_booster'] = array(
			'action'  => $action,
			$id_field => $identifier,
		) + $request;
		$dashboard            = $this->expecting_failure_dashboard(
			static fn ( mixed $message ): bool => $message instanceof WP_Error
				&& 'ran_booster_unavailable_package_provider' === $message->get_error_code()
				&& ( $expects_type_error || array( 'feedback' => 'package_edit_failed' ) === $message->get_error_data() )
				&& ( null === $expected_message || $expected_message === $message->get_error_message() ),
			failure_matcher: $expects_type_error ? self::isInstanceOf( \TypeError::class ) : null
		);

		self::assertSame( 1, $this->dispatch_post_for( $dashboard, $package, array( $submitted ) ) );
		self::assertSame( 0, $submitted->get_client()->get_requests() );
	}

	#[TestWith( array( 'edit-plugin', 'unlink-plugin', 'file', 'fixture/fixture.php' ) )]
	#[TestWith( array( 'edit-theme', 'unlink-theme', 'stylesheet', 'fixture-theme' ) )]
	public function test_unavailable_stored_provider_allows_turning_updates_off_and_unlink_without_provider_lookup( string $edit_action, string $unlink_action, string $identifier_field, string $identifier ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);

		$package   = self::make_package( $identifier, 'temporarily-offline', true, 'deployment-profile' );
		$lookups   = 0;
		$plugins   = $this->make_plugin_repo( $package, $lookups );
		$themes    = $this->make_theme_repo( $package, $lookups );
		$submitted = new ExternalFixtureProvider( 'gh' );
		$request   = $this->unchanged_edit_request(
			array(
				'action'                 => $edit_action,
				$identifier_field        => $identifier,
				'provider'               => 'temporarily-offline',
				'credential_id'          => 'deployment-profile',
				'expected_credential_id' => 'deployment-profile',
				'deployment_policy'      => 'disabled',
			)
		);
		$dashboard = $this->expecting_save_dashboard(
			$edit_action,
			static fn ( array $resolved ): bool => 'updates_disabled' === $resolved['repository_check_skipped']
				&& 'disabled' === $resolved['deployment_policy']
				&& 'temporarily-offline' === $resolved['provider']
				&& 'deployment-profile' === $resolved['credential_id']
		);
		$dashboard->expects( self::never() )->method( 'add_message' );

		self::assertSame( 'https://example.test/redirect', $this->package_controller( new ProviderRegistry( array( $submitted ) ), $plugins, $themes )->manage( $dashboard, $edit_action, $request, true ) );
		self::assertSame( 0, $submitted->get_client()->get_requests() );
		self::assertSame( 1, $lookups );

		$unlink_input         = array(
			'action'          => $unlink_action,
			$identifier_field => $identifier,
		);
		$_POST['ran_booster'] = $unlink_input;
		$unlink_dashboard     = $this->createMock( Dashboard::class );
		$unlink_dashboard->expects( self::never() )->method( 'add_message' );
		$unlink_dashboard->expects( self::once() )->method( 'post_package_operation' )->with( $unlink_action, $unlink_input );

		self::assertSame( 0, $this->dispatch_post_for( $unlink_dashboard, self::make_package( $identifier, 'temporarily-offline' ) ) );
	}

	public function test_the_container_supplies_the_public_lookup_profile_store_to_the_package_admin_controller(): void {
		$package   = self::make_package( 'fixture/fixture.php', 'gh' );
		$provider  = $this->capturing_provider();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->willReturn( false );

		$providers = new ProviderRegistry( array( $provider ) );
		$container = new CoreContainer();
		foreach ( array(
			Dashboard::class                   => $dashboard,
			ProviderRegistry::class            => $providers,
			SecretsFile::class                 => new SecretsFile( null, array() ),
			PluginRepository::class            => $this->make_plugin_repo( $package ),
			ThemeRepository::class             => $this->make_theme_repo( $package ),
			ProviderTabLinks::class            => new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( $providers ) ),
			DeploymentCoordinator::class       => $this->createStub( DeploymentCoordinator::class ),
			SecretsStorageProvisioner::class   => $this->createStub( SecretsStorageProvisioner::class ),
			TemporaryDebugCapture::class       => new TemporaryDebugCapture( null ),
			DeploymentAttemptRepository::class => new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: new Database() ),
			PackageRemovalGateway::class       => $this->createStub( PackageRemovalGateway::class ),
		) as $id => $service ) {
			$container->bind( $id, $service );
		}

		$previous_options = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_storage_test_options'][ PublicRepositoryLookupProfileStore::OPTION_NAME ] = array( 'gh' => 'container-public-profile' );
			$_POST['ran_booster'] = $this->unchanged_edit_request();
			$dispatcher           = $container->make( Dispatcher::class );
			self::assertInstanceOf( Dispatcher::class, $dispatcher );
			$dispatcher->dispatch_post_requests();
		} finally {
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}

		self::assertCount( 1, $provider->requests );
		self::assertSame( 'container-public-profile', $provider->requests[0]->credential_id );
		self::assertTrue( $provider->requests[0]->public_only );
	}

	#[TestWith( array( false, true ), 'missing secret authority falls back to anonymous' )]
	#[TestWith( array( true, false ), 'provider without default public profile stays anonymous' )]
	#[TestWith( array( true, true ), 'authorized user on supporting provider uses stored lookup profile' )]
	public function test_trusted_public_lookup_profile_requires_secret_authority_and_provider_default_support( bool $authority, bool $supports_default_profile ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => $authority,
		);

		$store           = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles = array( 'gh' => 'public-profile' );
		$provider        = $this->capturing_provider( $supports_default_profile );
		$providers       = new ProviderRegistry( array( $provider ) );
		$controller      = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $this->make_plugin_repo( self::fixture_package() ),
			providers: $providers,
			public_lookup_profiles: $store
		);
		$uses_profile    = $authority && $supports_default_profile;

		self::assertSame( 'https://example.test/redirect', $controller->manage( $this->expecting_save_dashboard(), 'edit-plugin', $this->unchanged_edit_request(), true ) );
		self::assertCount( 1, $provider->requests );
		self::assertSame( $uses_profile ? 'public-profile' : null, $provider->requests[0]->credential_id );
		self::assertSame( $uses_profile, $provider->requests[0]->public_only );
	}

	/** @return array<string, array{string, ?string, array<string, string>, bool}> */
	public static function package_credential_choices(): array {
		$own = array(
			'credential_id'          => ' deployment-profile ',
			'expected_credential_id' => 'deployment-profile',
		);

		return array(
			'install with a credential'             => array( 'install-plugin', null, array( 'credential_id' => 'deployment-profile' ), true ),
			'install a theme with a credential'     => array( 'install-theme', null, array( 'credential_id' => 'deployment-profile' ), true ),
			'install anonymously'                   => array( 'install-plugin', null, array(), false ),
			'edit to another credential'            => array( 'edit-plugin', 'deployment-profile', array( 'credential_id' => 'other-profile' ), true ),
			'edit a theme to another credential'    => array( 'edit-theme', 'deployment-profile', array( 'credential_id' => 'other-profile' ), true ),
			'edit a package without one to add one' => array( 'edit-plugin', null, array( 'credential_id' => 'deployment-profile' ), true ),
			'edit keeping its own credential'       => array( 'edit-plugin', 'deployment-profile', $own, false ),
			'save and reinstall keeping its own'    => array( 'edit-plugin', 'deployment-profile', $own + array( 'reinstall_after_save' => '1' ), false ),
			'edit clearing its credential'          => array( 'edit-plugin', 'deployment-profile', array(), false ),
		);
	}

	/** @param array<string, string> $choice */
	#[DataProvider( 'package_credential_choices' )]
	public function test_choosing_a_package_credential_needs_secret_authority_and_logs_only_its_code( string $action, ?string $own, array $choice, bool $chooses ): void {
		$_POST['_ran_booster_reinstall_nonce']    = 'test-nonce';
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assert_permission_denied( fn (): array => $this->manage_package_credential( $action, $own, $choice ), 'manage_options=false for ' . $action );

		foreach ( array( 'activate_plugins', null ) as $missing ) {
			$GLOBALS['ran_booster_test_capabilities']  = null === $missing ? array() : array( $missing => false );
			$GLOBALS['ran_booster_test_status_header'] = null;
			$case                                      = ( $missing ?? 'authorized' ) . ': ' . $action;
			[ $result, $lookups, $messages ]           = $this->manage_package_credential( $action, $own, $choice );
			$refused                                   = $chooses && null !== $missing;

			self::assertSame( $refused ? false : 'https://example.test/redirect', $result, $case );
			self::assertSame( $refused ? 0 : 1, $lookups, $case );
			self::assertSame( $refused ? 403 : null, $GLOBALS['ran_booster_test_status_header'], $case );
			$this->assert_credential_refusal( $refused, $action, $messages, $case );
		}

		if ( 'install-plugin' === $action && $chooses ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
			$dashboard                                = $this->dashboard();
			$canary                                   = array(
				'action'                              => 'install-plugin',
				'provider'                            => 'gh',
				'repository'                          => 'owner/secret-canary',
				'credential_id'                       => 'canary-profile',
				'public_lookup_profile_id'            => 'canary-lookup',
				'provider_repository_identity_source' => 'picker',
				'branch'                              => 'canary-branch',
				'deployment_policy'                   => 'manual',
			);
			[ $refused_result, $lines ]               = $this->capture_logs(
				fn (): bool|string => $this->package_controller( new ProviderRegistry( array( $this->capturing_provider() ) ) )->manage( $dashboard, 'install-plugin', $canary, true )
			);
			self::assertFalse( $refused_result );
			self::assertSame( 'package_install_failed', $dashboard->messages[0]['feedback'] );
			self::assertSame( array( '[ran-booster] admin error notice emitted {"diagnostic_id":"ran_booster_credential_authority_missing","event":"admin_notice","source":"admin"}' ), $lines );
		}
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function borrowed_own_credentials(): array {
		$own = array(
			'credential_id'          => 'deployment-profile',
			'expected_credential_id' => 'deployment-profile',
		);

		return array(
			'another provider'                => array( array( 'provider' => 'bb' ) + $own ),
			'another repository'              => array( array( 'repository' => 'owner/other-private' ) + $own ),
			'a cleared expected credential'   => array( array( 'expected_credential_id' => '' ) + $own ),
			'another expected credential'     => array( array( 'expected_credential_id' => 'other-profile' ) + $own ),
			'no expected credential'          => array( array( 'credential_id' => 'deployment-profile' ) ),
			'an expected credential not text' => array( array( 'expected_credential_id' => array( 'deployment-profile' ) ) + $own ),
		);
	}

	/** @param array<string, mixed> $borrowed */
	#[DataProvider( 'borrowed_own_credentials' )]
	public function test_its_own_credential_is_never_borrowed_for_another_repository_or_a_changed_record( array $borrowed ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		[ $result, $lookups, $messages ]          = $this->manage_package_credential( 'edit-plugin', 'deployment-profile', $borrowed );

		self::assertFalse( $result );
		self::assertSame( 0, $lookups );
		$this->assert_credential_refusal( true, 'edit-plugin', $messages, 'borrowed' );
	}

	public function test_no_js_lookup_requires_manage_options_before_delegating_to_repository_picker(): void {
		$provider  = $this->capturing_provider();
		$providers = new ProviderRegistry( array( $provider ) );
		$secrets   = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );
		$controller = $this->package_controller( $providers, repository_picker: new RepositoryPickerController( $providers, $secrets, new InMemoryPublicRepositoryLookupProfileStore() ) );
		$dashboard  = $this->createMock( Dashboard::class );
		$request    = array(
			'action'     => 'install-plugin',
			'provider'   => 'gh',
			'repository' => 'owner/example',
			'lookup'     => '1',
		);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'install_plugins' => true,
			'manage_options'  => false,
		);
		self::assert_permission_denied( static fn (): bool|string => $controller->manage( $dashboard, 'install-plugin', $request, true ), 'no-JS lookup without manage_options' );
		self::assertSame( array(), $provider->requests );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		self::assertFalse( $controller->manage( $dashboard, 'install-plugin', $request, true ) );
		self::assertCount( 1, $provider->requests );
		$recorded = PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $recorded );
		self::assertTrue( $recorded['success'] );
		self::assertSame( 'lookup', $recorded['mode'] );
	}

	#[TestWith( array( '1' ) )]
	#[TestWith( array( 'rate_limited' ) )]
	#[TestWith( array( 'updates_disabled' ) )]
	public function test_a_browser_supplied_skipped_check_marker_is_discarded( string $marker ): void {
		$dashboard = $this->expecting_save_dashboard(
			'edit-plugin',
			static fn ( array $resolved ): bool => ! array_key_exists( 'repository_check_skipped', $resolved )
		);

		$this->manage_edit( $this->capturing_provider(), dashboard: $dashboard, overrides: array( 'repository_check_skipped' => $marker ) );
	}

	public function test_htmx_package_mutation_expired_nonce_names_expired_session_while_capability_failure_keeps_denial(): void {
		$controller = new PackageAdminController();
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$previous_server = $_SERVER;
		try {
			$_SERVER['REQUEST_METHOD']                = 'POST';
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$_POST['_wpnonce']                        = 'expired-nonce';
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			$GLOBALS['ran_booster_test_capabilities'] = array();

			$edit     = fn (): bool|string => $controller->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
			$captured = HtmxResponseCapture::capture( $edit );
			self::assertTrue( $captured->terminated );
			self::assertSame( 422, $captured->status );
			self::assertSame( '#ran-booster-package-mutation-error', $captured->header( 'HX-Retarget' ) );
			self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$GLOBALS['ran_booster_test_nonce_valid'] = false;
			self::assert_throws_exact( \RuntimeException::class, $edit, 'non-HTMX invalid nonce', 'Invalid nonce.' );
			self::assertSame( array( PackageAdminController::package_nonce_action( 'edit-plugin', $this->unchanged_edit_request()['file'] ) ), $GLOBALS['ran_booster_test_nonce_checks'] );

			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$GLOBALS['ran_booster_test_nonce_valid']  = true;
			$GLOBALS['ran_booster_test_capabilities'] = array( 'update_plugins' => false );
			self::assert_throws_exact( \RuntimeException::class, $edit, 'HTMX capability failure', 'You do not have sufficient permissions to access this page.' );
		} finally {
			$_SERVER = $previous_server;
			unset( $_POST['_wpnonce'], $GLOBALS['ran_booster_test_capabilities'] );
			$GLOBALS['ran_booster_test_nonce_valid'] = true;
		}
	}

	public function test_scoped_edit_htmx_non_409_failures_retarget_error_and_emit_lock_owner_oob_while_409_and_field_validation_keep_edit_region(): void {
		$previous_server   = $_SERVER;
		$previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fake database for WordPressUpdaterLock owner proof.
		$GLOBALS['wpdb'] = new AttemptRepositoryDatabase();
		WordPressUpdaterLock::take_refusal();
		try {
			$_SERVER['REQUEST_METHOD']  = 'POST';
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_SERVER['HTTP_HX_TARGET']  = 'ran-booster-package-edit-region';
			$_POST['_wpnonce']          = wp_create_nonce( PackageAdminController::package_nonce_action( 'edit-plugin', 'fixture/fixture.php' ) );

			// 1. Non-409/non-field-validation edit failure (403 credential authority) retargets to #ran-booster-package-mutation-error + OOB lock delete.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
			$dashboard                                = $this->dashboard();
			$controller                               = $this->edit_controller( $this->capturing_provider(), self::fixture_package() );
			$captured_403                             = HtmxResponseCapture::capture(
				fn (): bool|string => $controller->manage(
					$dashboard,
					'edit-plugin',
					$this->unchanged_edit_request( array( 'credential_id' => 'saved-profile' ) ),
					true
				)
			);
			self::assertTrue( $captured_403->terminated );
			self::assertSame( 403, $captured_403->status );
			self::assertSame( '#ran-booster-package-mutation-error', $captured_403->header( 'HX-Retarget' ) );
			self::assertSame( 'unset', $captured_403->header( 'HX-Reselect' ) );
			self::assertSame( 'outerHTML', $captured_403->header( 'HX-Reswap' ) );
			self::assert_contains_all(
				$captured_403->body,
				array(
					'id="ran-booster-package-mutation-error"',
					'data-feedback-key="package_edit_failed"',
					'permission to choose a repository credential',
				)
			);
			self::assertStringNotContainsString( 'hx-swap-oob="delete"', $captured_403->body );
			self::assertStringNotContainsString( 'hx-swap-oob="afterend:#ran-booster-package-mutation-error"', $captured_403->body );

			// 2. Contended updater lock on edit perform() emits afterend lock-owner notice without OOB delete.
			$GLOBALS['ran_booster_test_capabilities'] = array();
			$lock                                     = new WordPressUpdaterLock();
			$lock_token                               = $lock->acquire();
			$attempts                                 = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
			$themes_stub                              = $this->createStub( ThemeRepository::class );
			$make_perform_ctrl                        = function ( ?\Throwable $failure = null, ?WordPressUpdaterLock $use_lock = null ) use ( $attempts, $themes_stub ): PackageAdminController {
				$plugins = $this->createStub( PluginRepository::class );
				if ( null !== $failure ) {
					$plugins->method( 'booster_plugin_from_file' )->willThrowException( $failure );
				}
				$active_lock = $use_lock ?? new WordPressUpdaterLock();
				$ops         = new \RAN\PackageOperationService( $plugins, $themes_stub, $this->createStub( DeploymentCoordinator::class ), new PackageRemovalService( $plugins, $themes_stub, $this->createStub( PackageRemovalGateway::class ), $attempts, $active_lock ), $active_lock );
				return new PackageAdminController( operations: $ops, deployments: new \RAN\Admin\DeploymentAdminPresenter() );
			};
			$perform_with                             = function ( PackageAdminController $ctrl, Dashboard $dash ): bool|string {
				return $ctrl->perform(
					$dash,
					'edit-plugin',
					$this->unchanged_edit_request(),
					array(),
					static function ( WP_Error|array $message ) use ( $dash ): void {
						$dash->add_message( $message );
					}
				);
			};

			$captured_lock = HtmxResponseCapture::capture( fn (): bool|string => $perform_with( $make_perform_ctrl( null, $lock ), $this->dashboard() ) );
			self::assertTrue( $captured_lock->terminated );
			self::assertSame( 400, $captured_lock->status );
			self::assertSame( '#ran-booster-package-mutation-error', $captured_lock->header( 'HX-Retarget' ) );
			self::assertStringNotContainsString( 'hx-swap-oob="delete"', $captured_lock->body );
			self::assert_contains_all( $captured_lock->body, array( '<div hx-swap-oob="afterend:#ran-booster-package-mutation-error">', 'id="ran-booster-updater-lock-owner"', 'value="' . $lock_token . '"' ) );
			$lock->release( $lock_token );

			// 3. Stored HTML notices (folder_mismatch &amp; + rate-limit <time>) and paused-source warning intent are preserved cleanly.
			$captured_folder = HtmxResponseCapture::capture( fn (): bool|string => $perform_with( $make_perform_ctrl( new \RAN\PackageFolderMismatch( 'a&b', 'owner/repo', 'slug' ) ), $this->dashboard() ) );
			self::assertStringContainsString( 'a&amp;b', $captured_folder->body );
			self::assertStringNotContainsString( '&amp;amp;', $captured_folder->body );

			$captured_rate = HtmxResponseCapture::capture(
				fn (): bool|string => $this->edit_controller( $this->failing_provider( 429, new ProviderFailure( 'rate_limited', 429, retry_after: 60 ) ), self::fixture_package() )
					->manage( $this->dashboard(), 'edit-plugin', $this->unchanged_edit_request( array( 'repository' => 'owner/replacement' ) ), true )
			);
			self::assert_contains_all( $captured_rate->body, array( '<time datetime="', 'data-ran-booster-rate-limit="GitHub"' ) );

			$captured_warn = HtmxResponseCapture::capture( fn (): bool|string => $perform_with( $make_perform_ctrl( new \RAN\Deployment\DeploymentCheckFailure( 'source_paused', 'Paused.' ) ), $this->dashboard() ) );
			self::assert_contains_all( $captured_warn->body, array( 'notice-warning', 'role="status"', 'ran-booster-general-branch_sources' ) );

			// 4. Active-deployment DeploymentStorageFailure preserves 409 + rendered info notice (no data-feedback-key) on #ran-booster-package-edit-region.
			$active_dash = $this->dashboard();
			$active_ex   = \RAN\Deployment\DeploymentStorageFailure::contention( array( 'id' => 42, 'correlation_id' => str_repeat( 'a', 32 ), 'state' => 'running', 'package_type' => 'plugin', 'package_slug' => 'fixture' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact fixture payload.
			self::assertFalse( $perform_with( $make_perform_ctrl( $active_ex ), $active_dash ) );
			$messages = $active_dash->messages;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/notices.php';
			$rendered_active = (string) ob_get_clean();
			self::assert_contains_all( $rendered_active, array( 'notice-info', 'data-ran-booster-ui-notice-intent="info"', 'Review this deployment activity record' ) );
			self::assertStringNotContainsString( 'data-feedback-key', $rendered_active );

			// 5. 409 unavailable stored provider and 400 field validation return false (keep full edit-region swap);
			// unconfirmed branch changes retarget the Direct Branch Switch confirmation Dialog host via HX-Retarget + HX-Reselect.
			$ctrl_409 = $this->edit_controller( new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) ), self::make_package( 'fixture/fixture.php', 'offline-provider' ) );
			self::assertFalse( $ctrl_409->manage( $this->dashboard(), 'edit-plugin', $this->unchanged_edit_request(), true ) );

			$ctrl_val = $this->edit_controller( $this->capturing_provider(), self::fixture_package() );
			self::assertFalse( $ctrl_val->manage( $this->dashboard(), 'edit-plugin', $this->unchanged_edit_request( array( 'branch' => 'bad..branch' ) ), true ) );
			self::assertArrayHasKey( 'branch', PackageAdminController::take_form_field_errors( 'edit:plugin' ) );

			$ctrl_branch     = $this->edit_controller( $this->capturing_provider(), self::fixture_package() );
			$captured_branch = HtmxResponseCapture::capture(
				fn (): bool|string => $ctrl_branch->manage( $this->dashboard(), 'edit-plugin', $this->unchanged_edit_request( array( 'branch' => 'release-next' ) ), true )
			);
			self::assertTrue( $captured_branch->terminated );
			self::assertSame( 200, $captured_branch->status );
			self::assertSame( '#ran-booster-branch-switch-dialog-host', $captured_branch->header( 'HX-Retarget' ) );
			self::assertSame( 'innerHTML', $captured_branch->header( 'HX-Reswap' ) );
			self::assertSame( '[data-ran-booster-branch-switch-dialog-fragment]', $captured_branch->header( 'HX-Reselect' ) );
			self::assertStringContainsString( 'id="ran-booster-branch-switch-confirm-form"', $captured_branch->body );
		} finally {
			WordPressUpdaterLock::take_refusal();
			PackageAdminController::record_form_field_errors( 'edit:plugin', array() );
			$_SERVER = $previous_server;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
			$GLOBALS['wpdb'] = $previous_database;
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3?: array<string, bool>, 4?: bool, 5?: bool}> */
	public static function package_post_error_status_paths(): array {
		return array(
			'mutation guard multisite refusal'   => array( 'install-plugin', array(), 403, array(), true ),
			'credential authority missing'       => array(
				'install-plugin',
				array(
					'provider'      => 'gh',
					'repository'    => 'owner/repo',
					'credential_id' => 'saved-profile',
				),
				403,
				array(
					'manage_options'   => true,
					'activate_plugins' => false,
				),
			),
			'recovery missing fields'            => array( 'recover-plugin', array(), 400 ),
			'recovery missing installed digest'  => array(
				'recover-plugin',
				array(
					'identifier'     => 'example/example.php',
					'adoption_token' => 'gh:1:11111111-1111-4111-8111-111111111111',
					'digest'         => 'row',
				),
				400,
			),
			'unavailable stored provider'        => array(
				'edit-plugin',
				array(
					'file'              => 'fixture/fixture.php',
					'provider'          => 'gh',
					'repository'        => 'owner/original',
					'deployment_policy' => 'manual',
				),
				409,
				array(),
				false,
				true,
			),
			'unknown provider repository lookup' => array(
				'install-plugin',
				array(
					'provider'   => 'missing-provider',
					'repository' => 'owner/repo',
				),
				400,
			),
		);
	}

	/**
	 * @param array<string, mixed> $request
	 * @param array<string, bool>  $capabilities
	 */
	#[DataProvider( 'package_post_error_status_paths' )]
	public function test_package_post_error_paths_emit_non_200_http_status_headers( string $action, array $request, int $expected_status, array $capabilities = array(), bool $multisite = false, bool $with_unavailable_stored_package = false ): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities']                = $capabilities;
		$GLOBALS['ran_booster_test_status_header']               = null;

		$providers  = new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) );
		$controller = $with_unavailable_stored_package
			? $this->edit_controller( $providers, self::make_package( 'fixture/fixture.php', 'temporarily-offline' ) )
			: $this->package_controller( $providers );

		self::assertFalse( $controller->manage( $dashboard, $action, 'recover-plugin' === $action ? $request : array( 'action' => $action ) + $request, true ) );
		self::assertSame( $expected_status, $GLOBALS['ran_booster_test_status_header'] );
	}

	/** @param callable(): mixed $callback */
	private static function assert_permission_denied( callable $callback, string $label ): void {
		self::assertStringContainsString( 'You do not have sufficient permissions', self::assert_throws_exact( \RuntimeException::class, $callback, $label )->getMessage(), $label );
	}

	/**
	 * @param array<string, mixed> $choice
	 * @return array{string|bool, int, list<mixed>}
	 */
	private function manage_package_credential( string $action, ?string $own, array $choice ): array {
		$request   = $this->unchanged_edit_request(
			array(
				'action'     => $action,
				'stylesheet' => 'fixture',
				'repository' => str_starts_with( $action, 'edit-' ) ? 'owner/original' : 'owner/new',
			)
		);
		$package   = self::make_package( 'edit-theme' === $action ? 'fixture' : 'fixture/fixture.php', 'gh', false, $own );
		$provider  = $this->capturing_provider();
		$dashboard = $this->createMock( Dashboard::class );
		$messages  = array();
		$dashboard->method( 'add_message' )->willReturnCallback(
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);
		$dashboard->method( 'post_package_operation' )->willReturn( 'https://example.test/redirect' );

		return array( $this->edit_controller( $provider, $package )->manage( $dashboard, $action, array_merge( $request, $choice ), true ), count( $provider->requests ), $messages );
	}

	/** @param list<mixed> $messages */
	private function assert_credential_refusal( bool $refused, string $action, array $messages, string $label ): void {
		self::assertCount( $refused ? 1 : 0, $messages, $label );
		if ( $refused ) {
			self::assertInstanceOf( WP_Error::class, $messages[0] );
			self::assertSame( 'ran_booster_credential_authority_missing', $messages[0]->get_error_code() );
			self::assertSame( array( 'feedback' => str_starts_with( $action, 'install-' ) ? 'package_install_failed' : 'package_edit_failed' ), $messages[0]->get_error_data() );
		}
	}

	private function package_controller( ProviderRegistry $providers, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?RepositoryPickerController $repository_picker = null ): PackageAdminController {
		return new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers, repository_picker: $repository_picker );
	}

	private static function make_package( string $identifier, ?string $provider = 'gh', bool $is_private = false, ?string $credential_id = null ): AbstractPackage {
		$package = new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
		if ( null !== $provider ) {
			$package->set_repository( new ManagedRepository( $provider, 'owner/original', 'repository-id', 'main', $is_private, $credential_id ) );
		}
		return $package;
	}

	private static function fixture_package( string $type = 'plugin', bool $is_private = false, ?string $credential_id = null ): AbstractPackage {
		return self::make_package( 'plugin' === $type ? 'fixture/fixture.php' : 'fixture', 'gh', $is_private, $credential_id );
	}

	private function make_plugin_repo( Package $package, int &$lookups = 0 ): PluginRepository {
		$repo = $this->createStub( PluginRepository::class );
		$repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( $package, &$lookups ): Package {
				++$lookups;
				return $package;
			}
		);
		return $repo;
	}

	private function make_theme_repo( Package $package, int &$lookups = 0 ): ThemeRepository {
		$repo = $this->createStub( ThemeRepository::class );
		$repo->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static function () use ( $package, &$lookups ): Package {
				++$lookups;
				return $package;
			}
		);
		return $repo;
	}

	/** @return RepositoryProvider&RepositoryBrowser&object{requests: list<RepositoryLookupRequest>, lookups: int} */
	private function capturing_provider(
		bool $supports_default_public_profile = true,
		?int $fail_code = null,
		?ProviderFailure $failure = null,
		bool $after_lookup = false,
		#[\SensitiveParameter] string $fail_text = 'Provider lookup failed.'
	): RepositoryProvider&RepositoryBrowser {
		$metadata = new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: 2 );
		$throw    = static function () use ( $fail_code, $failure, $fail_text ): never {
			throw null === $failure ? new \RuntimeException( $fail_text, (int) $fail_code ) : new ProviderRequestFailed( $failure );
		};
		$requests = array();
		$lookups  = 0;
		$provider = new class(
			$metadata,
			$supports_default_public_profile,
			static function ( RepositoryLookupRequest $request ) use ( &$requests, &$lookups, $fail_code, $after_lookup, $throw ): RepositoryDescriptor {
				$requests[] = $request;
				++$lookups;
				if ( null !== $fail_code && ! $after_lookup ) {
					$throw();
				}
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $after_lookup ? 'owner/original' : $request->locator, $after_lookup ? 'fixture' : 'replacement', 'repository-id', false, 'main', $after_lookup ? null : $request->credential_id );
			},
			null !== $fail_code
				? static function () use ( $throw ): PreparedArchive {
					$throw();
				}
				: new ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) ),
			$requests,
			$lookups
		) extends StubRepositoryProvider implements RepositoryBrowser {
			/**
			 * @param \Closure(RepositoryLookupRequest): RepositoryDescriptor     $resolver
			 * @param PreparedArchive|(\Closure(ArchiveRequest): PreparedArchive) $archiver
			 * @param list<RepositoryLookupRequest>                               $requests
			 */
			public function __construct( ProviderMetadata $metadata, private readonly bool $supports_default_public_profile, \Closure $resolver, PreparedArchive|\Closure $archiver, public array &$requests, public int &$lookups ) {
				parent::__construct( metadata: $metadata, resolve_repository: $resolver, prepare_archive: $archiver );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( $this->supports_default_public_profile );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				return new RepositoryBrowseResult( array() );
			}
		};

		return $provider;
	}

	/** @return RepositoryProvider&RepositoryBrowser&object{requests: list<RepositoryLookupRequest>, lookups: int} */
	private function failing_provider( int $code, ?ProviderFailure $failure = null, bool $after_lookup = false, #[\SensitiveParameter] string $text = 'Provider lookup failed.' ): RepositoryProvider&RepositoryBrowser {
		return $this->capturing_provider( true, $code, $failure, $after_lookup, $text );
	}

	/** @param array<string, mixed> $overrides */
	private function manage_edit( RepositoryProvider $provider, ?Package $package = null, ?Dashboard $dashboard = null, array $overrides = array(), string $type = 'plugin' ): bool|string {
		$package   ??= self::fixture_package( $type );
		$dashboard ??= $this->expecting_save_dashboard( 'edit-' . $type );
		$base        = 'theme' === $type
			? array(
				'action'     => 'edit-theme',
				'stylesheet' => 'fixture',
			)
			: array();

		return $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-' . $type, $this->unchanged_edit_request( array_merge( $base, $overrides ) ), true );
	}

	/** @param list<RepositoryProvider> $providers */
	private function dispatch_post_for( Dashboard $dashboard, Package $package, array $providers = array() ): int {
		$lookups  = 0;
		$plugins  = $this->make_plugin_repo( $package, $lookups );
		$themes   = $this->make_theme_repo( $package, $lookups );
		$registry = new ProviderRegistry( $providers );
		( new Dispatcher( $dashboard, $registry, new SecretsFile( null, array() ), new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ), $this->package_controller( $registry, $plugins, $themes ), $this->createStub( WordPressUpdaterLock::class ) ) )->dispatch_post_requests();

		return $lookups;
	}

	private function edit_controller( ProviderRegistry|RepositoryProvider $providers, Package $package ): PackageAdminController {
		$registry = $providers instanceof ProviderRegistry ? $providers : new ProviderRegistry( array( $providers ) );

		return $this->package_controller( $registry, $this->make_plugin_repo( $package ), $this->make_theme_repo( $package ) );
	}

	/**
	 * @param (callable(mixed): bool)|null                $notice_check
	 * @param (callable(array<string, mixed>): bool)|null $context_check
	 * @return Dashboard&MockObject
	 */
	private function expecting_failure_dashboard( ?callable $notice_check = null, ?callable $context_check = null, mixed $failure_matcher = null ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$expectation = $dashboard->expects( self::once() )->method( 'add_failure_message' );
		if ( null === $notice_check && null === $failure_matcher && null === $context_check ) {
			return $dashboard;
		}
		$args = array( null !== $notice_check ? self::callback( $notice_check ) : self::anything() );
		if ( null !== $failure_matcher || null !== $context_check ) {
			$args[] = $failure_matcher ?? self::anything();
		}
		if ( null !== $context_check ) {
			$args[] = self::callback( $context_check );
		}
		$expectation->with( ...$args );

		return $dashboard;
	}

	/**
	 * @param (callable(array<string, mixed>): bool)|null $resolved_check
	 * @return Dashboard&MockObject
	 */
	private function expecting_save_dashboard( string $action = 'edit-plugin', ?callable $resolved_check = null ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$expectation = $dashboard->expects( self::once() )->method( 'post_package_operation' );
		if ( null !== $resolved_check ) {
			$expectation->with( $action, self::callback( $resolved_check ) );
		}
		$expectation->willReturn( 'https://example.test/redirect' );

		return $dashboard;
	}

	/**
	 * @template TResult
	 * @param callable(): TResult $callback
	 * @return array{0: TResult, 1: list<string>}
	 */
	private function capture_logs( callable $callback ): array {
		$this->start_log_capture();
		try {
			return array( $callback(), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function unchanged_edit_request( array $overrides = array() ): array {
		return array_merge(
			array(
				'action'            => 'edit-plugin',
				'file'              => 'fixture/fixture.php',
				'provider'          => 'gh',
				'repository'        => 'owner/original',
				'credential_id'     => '',
				'branch'            => 'main',
				'subdirectory'      => '',
				'deployment_policy' => 'manual',
			),
			$overrides
		);
	}
}
