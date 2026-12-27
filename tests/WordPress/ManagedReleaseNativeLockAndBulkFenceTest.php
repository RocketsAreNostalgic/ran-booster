<?php
/**
 * Runtime integration tests for native update lock ownership, completion announcements, staging fences, and automatic/bulk/self-update admission.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseNativeLockAndBulkFenceTest extends ManagedReleaseRuntimeTestCase {

	public function test_manual_native_update_holds_existing_lock_through_completion(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		$upgrader             = new \stdClass();

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( 1, $lock->acquires );

		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		// Ownership is read before and after the authority reads.
		self::assertSame( 2, $lock->token_reads );
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );

		self::assertSame( array(), $lock->releases );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_manual_native_update_holds_lock_until_after_shutdown_restoration(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		$extra                = array_merge(
			self::NATIVE_EXTRA,
			array(
				'temp_backup' => array( 'slug' => 'example' ),
			)
		);
		$upgrader             = (object) array(
			'result' => array(),
			'skin'   => (object) array(
				'result' => new \WP_Error( 'install_failed', 'failed' ),
			),
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_native_mutation( $upgrader, $extra );

		self::assertSame( array(), $lock->releases );
		// Only Release's private finalization after restoration may complete ownership.
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_booster_shutdown_work_finishes_before_a_held_activity_listener_can_throw(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		$extra                = array_merge( self::NATIVE_EXTRA, array( 'temp_backup' => array( 'slug' => 'example' ) ) );
		$upgrader             = (object) array(
			'result' => array(),
			'skin'   => (object) array( 'result' => new \WP_Error( 'install_failed', 'failed' ) ),
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		// WordPress may still restore a failed update, so its lock is released at shutdown.
		$registrar->complete_native_mutation( $upgrader, $extra );
		self::assertSame( array(), $lock->releases );
		$this->seed_update_transient( 'plugin', 'example/example.php' );
		[ $facade ] = $this->switch_facade( static fn (): string => 'failed' );
		self::assertFalse( $facade->enable( 'plugin', 'example/example.php', 1, 'stable' )->successful() );
		// An outcome still held at shutdown, whose listener throws.
		$seen = new \ArrayObject();
		( new \ReflectionProperty( \RAN\Activity\ActivityStore::class, 'held' ) )->setValue(
			null,
			array(
				static function () use ( $seen, $lock ): never {
					$transient = $GLOBALS['ran_booster_recheck_transients']['update_plugins'] ?? null;
					$evicted   = is_object( $transient ) && ! array_key_exists( 'example/example.php', $transient->response ?? array() ) && ! property_exists( $transient, 'last_checked' );
					$seen->exchangeArray( array( $lock->releases, $evicted ) );
					throw new \DomainException( 'Listener failure.' );
				},
			)
		);

		// Ordinary shutdown callbacks write the theme check's transient and finish other Booster work first.
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'     => 'shutdown',
			'callback' => static fn () => \RAN\WordPress\ManagedReleaseTargetRegistrar::announce_update_checks( 'update_themes' ),
			'priority' => 10,
		);
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'     => 'shutdown',
			'callback' => static fn () => \RAN\Activity\ActivityStore::announce_after( static fn (): null => null ),
			'priority' => 10,
		);

		// WordPress runs shutdown callbacks by priority, then in the order they were added, until one throws.
		$shutdown = array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'], static fn ( array $action ): bool => 'shutdown' === $action['hook'] ) );
		usort( $shutdown, static fn ( array $first, array $second ): int => $first['priority'] <=> $second['priority'] );
		$GLOBALS['ran_booster_runtime_action'] = 'shutdown';
		try {
			foreach ( $shutdown as $action ) {
				( $action['callback'] )();
			}
			self::fail( 'The held listener must throw.' );
		} catch ( \DomainException $exception ) {
			self::assertSame( 'Listener failure.', $exception->getMessage() );
		}
		self::assertSame( array( array( '1700000002' ), true ), $seen->getArrayCopy() );
	}

	public function test_native_begin_refuses_a_second_owner_and_keeps_the_first(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'A second begin replaced the native owner.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Managed release native mutation already has an owner.', $exception->getMessage() );
		}
		self::assertSame( array(), $lock->releases );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_native_completion_rejects_an_unknown_outcome_before_releasing_the_lock(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		try {
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'succeeded' );
			self::fail( 'An unknown outcome completed the native mutation.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Managed release native completion outcome is invalid.', $exception->getMessage() );
		}
		self::assertSame( array(), $lock->releases );
		// State is kept, so the owner can still finish with a known outcome.
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_native_completion_rejects_wrong_owner_and_releases_the_lock_only_after_completion(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		try {
			$registrar->complete_provider_native_mutation( 'wrong', 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
			self::fail( 'Wrong owner released the lock.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Managed release native completion owner changed.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
		$lock->release_succeeds = false;
		try {
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
			self::fail( 'Failed exact release was not reported.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Managed release native lock release failed.', $failure->getMessage() );
		}
	}

	/** @return array<string, mixed> The context a managed release install announces for the native plugin. */
	private static function installed_release_context( string $trigger, ?string $tag, string $version = '2.0.0' ): array {
		return array(
			'package_type'     => 'plugin',
			'identifier'       => self::NATIVE_PLUGIN,
			'slug'             => 'example',
			'path'             => rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example',
			'source'           => 'release_asset',
			'trigger'          => $trigger,
			'version'          => $version,
			'previous_version' => '1.0.0',
			'branch'           => null,
			'commit'           => null,
			'release_tag'      => $tag,
		);
	}

	private static function offer_release( RuntimeUpdaterFacade $facade, string $version = '2.0.0' ): void {
		$facade->replace_diagnostics(
			array(
				'candidate_validation' => array(
					'code'                   => 'release_identity_verified',
					'release_tag'            => 'v' . $version,
					'release_version'        => $version,
					'package_header_version' => $version,
				),
			)
		);
	}

	public function test_a_native_release_update_announces_once_after_its_lock_is_released(): void {
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$package                       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, credential_id: 'credential-token-sentinel' );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $package, installed: $installed );
		$released                      = array();
		$upgrader                      = new \stdClass();
		self::offer_release( $facade );
		Recorder::listen(
			static function () use ( $lock, &$released ): void {
				$released[] = $lock->releases;
			}
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array(), Recorder::fired(), 'WordPress completion is not the GitHub install result.' );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertSame( array( array( '1700000002' ) ), $released );
		self::assertSame( array( self::installed_release_context( 'update', 'v2.0.0' ) ), Recorder::fired() );
		self::assertStringNotContainsString( 'credential-token-sentinel', (string) json_encode( Recorder::fired() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test inspection of the fired context.
	}

	public function test_an_uncertain_or_unmanaged_native_update_announces_nothing(): void {
		[ $registrar ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );

		// A plugin Booster does not manage updates through WordPress alone.
		$registrar->complete_native_mutation(
			new \stdClass(),
			array(
				'plugin' => 'unmanaged/unmanaged.php',
				'action' => 'update',
				'type'   => 'plugin',
			)
		);

		self::assertSame( array(), Recorder::fired() );
	}

	public function test_an_automatic_release_update_announces_only_after_wordpress_releases_its_lock(): void {
		$installed                             = new \ArrayObject( array( 'version' => '1.0.0' ) );
		[ $registrar, $lock, $facade ]         = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC ), installed: $installed );
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::offer_release( $facade );

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertSame( array(), $lock->releases );
		self::assertSame( array(), Recorder::fired(), 'WordPress still holds its automatic-update lock.' );
		Recorder::delete_option( 'auto_updater.lock' );
		Recorder::delete_option( 'auto_updater.lock' );
		self::assertSame( array( self::installed_release_context( 'update', 'v2.0.0' ) ), Recorder::fired() );
	}

	public function test_an_automatic_update_that_wordpress_rolls_back_before_releasing_its_lock_announces_nothing(): void {
		$installed                             = new \ArrayObject( array( 'version' => '1.0.0' ) );
		[ $registrar, , $facade ]              = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC ), installed: $installed );
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::offer_release( $facade );

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
		// WordPress's fatal-error check restores the earlier files before it deletes its lock.
		$installed['version'] = '1.0.0';
		Recorder::delete_option( 'auto_updater.lock' );

		self::assertSame( array(), Recorder::fired() );
		self::assertStringContainsString( '"outcome_code":"install_not_kept"', implode( "\n", $this->captured_log_lines() ) );
	}

	public function test_a_provider_without_private_finalization_announces_after_its_lock_release_and_never_on_failure(): void {
		foreach ( array( 'succeeded', 'failed', 'release_failed' ) as $case ) {
			Recorder::reset();
			$installed              = new \ArrayObject( array( 'version' => '1.0.0' ) );
			[ $registrar, $lock ]   = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, provider: 'xp' ), installed: $installed, provider: 'xp' );
			$lock->release_succeeds = 'release_failed' !== $case;
			$released               = array();
			$upgrader               = 'failed' === $case ? (object) array( 'result' => new \WP_Error( 'install_failed', 'failed' ) ) : (object) array( 'result' => array() );
			Recorder::listen(
				static function () use ( $lock, &$released ): void {
					$released[] = $lock->releases;
				}
			);

			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ), $case );
			// Another update lands before this one takes the updater lock; the replaced version is the one under the lock.
			$installed['version'] = '1.1.0';
			self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ), $case );
			$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			$installed['version'] = '2.0.0';
			if ( 'release_failed' === $case ) {
				try {
					$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
					self::fail( 'Failed lock release must throw.' );
				} catch ( \RuntimeException $exception ) {
					self::assertNotSame( '', $exception->getMessage() );
				}
			} else {
				$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'failed' === $case ? 'uncertain' : 'verified_success' );
			}

			self::assertSame( array( '1700000002' ), $lock->releases, $case );
			if ( 'succeeded' !== $case ) {
				self::assertSame( array(), Recorder::fired(), $case );
				continue;
			}
			self::assertSame( array( array( '1700000002' ) ), $released );
			self::assertSame( array( array_replace( self::installed_release_context( 'update', null ), array( 'previous_version' => '1.1.0' ) ) ), Recorder::fired() );
		}
	}

	public function test_a_registrar_switch_announces_its_committed_source_change_once(): void {
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$branch                        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $branch, installed: $installed );
		self::offer_release( $facade );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( array( self::installed_release_context( 'switch', 'v2.0.0' ) ), Recorder::fired() );
	}

	/** @return iterable<string, array{bool, string, int}> */
	public static function exact_release_installs(): iterable {
		yield 'chosen release installed' => array( false, 'update_completed', 1 );
		yield 'switch installed' => array( true, 'update_completed', 1 );
		yield 'chosen release with uncertain finalization' => array( false, 'lease_release_failed', 0 );
		yield 'switch with uncertain finalization' => array( true, 'lease_release_failed', 0 );
	}

	#[DataProvider( 'exact_release_installs' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_exact_release_install_announces_once_only_when_the_updater_reports_it_installed( bool $switching, string $code, int $announced ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$package                       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $switching ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET, source_revision: 3 );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $package, installed: $installed );
		self::offer_release( $facade );
		if ( $switching ) {
			self::assertTrue( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		}
		$during                                 = new \ArrayObject();
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => static function () use ( $registrar, $installed, $during, $code ): array {
				$upgrader = new \stdClass();
				$registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA );
				$registrar->fence_native_mutation( false, self::NATIVE_EXTRA );
				$owner                 = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
				$installed['version'] = '1.5.0';
				$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
				$during->append( Recorder::fired() );

				return array(
					'status'               => 'update_completed' === $code ? 'installed' : 'failed',
					'code'                 => $code,
					'finalization_pending' => false,
					'finalization'         => array(
						'commit'          => 'completed',
						'host_completion' => 'completed',
					),
				);
			},
		);

		$outcome = ManagedReleaseTargetRegistrar::install_release( 'plugin', self::NATIVE_PLUGIN, '101', 'v1.5.0', true, '1.5.0' );

		self::assertSame( 1 === $announced ? 'installed' : 'uncertain', $outcome );
		self::assertSame( array( array() ), $during->getArrayCopy(), 'The install waits for the updater result.' );
		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( 1 === $announced ? array( self::installed_release_context( $switching ? 'switch' : 'manual', 'v1.5.0', '1.5.0' ) ) : array(), Recorder::fired() );
	}

	public function test_staging_authority_or_policy_change_refuses_native_begin(): void {
		foreach ( array( 'source_revision', 'disabled' ) as $change ) {
			$first                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			$changed              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', 'disabled' === $change ? DeploymentPolicy::DISABLED : DeploymentPolicy::MANUAL, source_revision: 'source_revision' === $change ? 2 : 1 );
			$current              = $first;
			[ $registrar, $lock ] = $this->native_plugin_registrar(
				$first,
				static function () use ( &$current ): Package {
					return $current;
				}
			);
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
			self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
			$current = $changed;
			try {
				$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
				self::fail( 'Staging changed captured authority.' );
			} catch ( \RuntimeException $exception ) {
				self::assertSame( 'The managed release authority changed after staging.', $exception->getMessage() );
				self::assertSame( array(), $lock->releases );
			}
		}
	}

	public function test_staging_mutation_guard_change_refuses_native_begin(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'Revoked mutation permission admitted.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Booster package mutations are unavailable while WP Pusher is active. Deactivate WP Pusher before continuing.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
	}

	public function test_staging_target_unavailability_refuses_native_begin(): void {
		[ $registrar, $lock, $target ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$target->fail_diagnostics();
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'Unavailable target admitted.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'The managed release authority changed after staging.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
	}

	public function test_final_authority_read_cannot_replace_lock_then_admit_native_mutation(): void {
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$race                 = new class() {
			public bool $after_staging       = false;
			public ?RuntimeUpdaterLock $lock = null;
		};
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$package,
			static function () use ( $package, $race ): Package {
				if ( $race->after_staging && null !== $race->lock ) {
					$race->lock->token = '1700000003';
				}
				return $package;
			}
		);
		$race->lock           = $lock;
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$race->after_staging = true;
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'Foreign authority read replaced the lock.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Managed release native lock ownership changed before mutation.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
	}

	public function test_native_update_rejects_authority_change_and_releases_manual_lock(): void {
		$first                = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$changed              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source_revision: 2 );
		$reads                = 0;
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$first,
			static function () use ( &$reads, $first, $changed ): Package {
				return 0 === $reads++ ? $first : $changed;
			}
		);
		$upgrader             = new \stdClass();

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		$result = $registrar->fence_native_mutation( false, self::NATIVE_EXTRA );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_native_update_rejects_authority_changed_after_registration(): void {
		$registered           = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$changed              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source_revision: 2 );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $registered, $changed );

		$result = $registrar->authorize_native_download(
			false,
			'package.zip',
			new \stdClass(),
			self::NATIVE_EXTRA
		);

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_native_update_rechecks_wp_pusher_conflict_before_download_and_mutation(): void {
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		$blocked = $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA );
		self::assertInstanceOf( \WP_Error::class, $blocked );
		self::assertSame( 'ran_booster_native_update_authority_changed', $blocked->get_error_code() );
		self::assertSame( 0, $lock->acquires );

		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		$blocked = $registrar->fence_native_mutation( false, self::NATIVE_EXTRA );
		self::assertInstanceOf( \WP_Error::class, $blocked );
		self::assertSame( 'ran_booster_native_update_authority_changed', $blocked->get_error_code() );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_automatic_native_update_requires_supported_action_and_fresh_outer_lock(): void {
		$package              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::AUTOMATIC );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$upgrader             = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );

		$unsupported = $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA );
		self::assertInstanceOf( \WP_Error::class, $unsupported );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $unsupported->get_error_code() );

		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( 2, $lock->token_reads );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_automatic_native_update_never_releases_the_wordpress_lock(): void {
		$package                               = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC );
		[ $registrar, $lock ]                  = $this->native_plugin_registrar( $package );
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );

		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array(), $lock->releases );
		self::assertSame( '1700000001', $lock->token );
	}

	public function test_automatic_native_update_rejects_a_missing_or_replaced_outer_token_without_releasing_it(): void {
		$package                               = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::AUTOMATIC );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		foreach ( array( null, 'replacement-outer-lock' ) as $replacement ) {
			[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
			$upgrader             = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
			$lock->token = $replacement;
			$blocked     = $registrar->fence_native_mutation( false, self::NATIVE_EXTRA );
			self::assertInstanceOf( \WP_Error::class, $blocked );
			self::assertSame( 'ran_booster_native_update_authority_changed', $blocked->get_error_code() );
			self::assertSame( 2, $lock->token_reads );
			self::assertSame( 0, $lock->acquires );
			self::assertSame( array(), $lock->releases );
			self::assertSame( $replacement, $lock->token );
		}
	}

	public function test_ajax_updater_skin_is_not_classified_as_an_automatic_update(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		$upgrader             = (object) array( 'skin' => new \WP_Ajax_Upgrader_Skin() );

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( 1, $lock->acquires );
	}

	public function test_managed_native_multi_target_and_malformed_bulk_updates_fail_closed(): void {
		$package       = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		[ $registrar ] = $this->native_plugin_registrar( $package );

		foreach ( array(
			array( 2, 1, 'Booster-managed release packages must be updated one at a time rather than in a bulk update.' ),
			array( '1', 1, 'The managed package update is no longer authorized.' ),
			array( 1, null, 'The managed package update is no longer authorized.' ),
		) as $state ) {
			$result = $registrar->authorize_native_download(
				false,
				'package.zip',
				(object) array(
					'bulk'           => true,
					'update_count'   => $state[0],
					'update_current' => $state[1],
				),
				array( 'plugin' => self::NATIVE_PLUGIN )
			);

			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $result->get_error_code() );
			self::assertSame( $state[2], $result->get_error_message() );
		}
	}

	public function test_self_update_succeeds_for_plugins_screen_ajax_and_single_upgrade_and_blocks_repeat_in_same_request(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			$lock  = new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			self_plugin_identifier: 'ran-booster/ran-booster.php'
		);

		// Single-plugin upgrade (update.php?action=upgrade-plugin) passes through before replacement.
		$single_extra = array(
			'plugin' => 'ran-booster/ran-booster.php',
			'action' => 'update',
			'type'   => 'plugin',
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', new \stdClass(), $single_extra ) );

		// Single-plugin plugins.php AJAX Update now (Plugin_Upgrader::bulk_upgrade([booster]), WP_Ajax_Upgrader_Skin).
		$ajax_upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
			'skin'           => new \WP_Ajax_Upgrader_Skin(),
		);
		$bulk_extra    = array(
			'plugin'      => 'ran-booster/ran-booster.php',
			'temp_backup' => array(
				'slug' => 'ran-booster',
				'dir'  => 'plugins',
			),
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', $ajax_upgrader, $bulk_extra ) );
		self::assertTrue( $registrar->fence_native_mutation( true, $bulk_extra ) );
		$registrar->complete_native_mutation(
			$ajax_upgrader,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( 'ran-booster/ran-booster.php' ),
			)
		);
		self::assertSame( 0, $lock->token_reads );
		self::assertSame( 0, $lock->acquires );

		// A second Booster self-update in the same PHP request fails closed immediately.
		$repeat_download = $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', $ajax_upgrader, $bulk_extra );
		$repeat_install  = $registrar->fence_native_mutation( true, $bulk_extra );
		self::assertInstanceOf( \WP_Error::class, $repeat_download );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_download->get_error_code() );
		self::assertInstanceOf( \WP_Error::class, $repeat_install );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_install->get_error_code() );
	}

	/** @return iterable<string, array{list<string>}> */
	public static function self_update_bulk_position_provider(): iterable {
		yield 'booster first' => array(
			array( 'ran-booster/ran-booster.php', 'ordinary-a/ordinary-a.php', 'ordinary-b/ordinary-b.php' ),
		);
		yield 'booster middle' => array(
			array( 'ordinary-a/ordinary-a.php', 'ran-booster/ran-booster.php', 'ordinary-b/ordinary-b.php' ),
		);
		yield 'booster last' => array(
			array( 'ordinary-a/ordinary-a.php', 'ordinary-b/ordinary-b.php', 'ran-booster/ran-booster.php' ),
		);
	}

	/** @param list<string> $order */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'self_update_bulk_position_provider' )]
	public function test_self_update_in_multi_item_bulk_with_ordinary_plugins_succeeds_without_post_replacement_ran_autoloads( array $order ): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound( 'Not managed' ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			$lock,
			$this->release_metadata_registry(),
			self_plugin_identifier: 'ran-booster/ran-booster.php'
		);
		$registrar->register();

		$autoloaded_after_replace = array();
		$spy                      = static function ( string $class_name ) use ( &$autoloaded_after_replace ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded_after_replace[] = $class_name;
			}
		};
		$spy_active               = false;

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => count( $order ),
			'update_current' => 0,
		);

		try {
			foreach ( $order as $plugin ) {
				++$upgrader->update_current;
				$hook_extra = array(
					'plugin'      => $plugin,
					'temp_backup' => array(
						'slug' => dirname( $plugin ),
						'dir'  => 'plugins',
					),
				);
				self::assertFalse(
					$registrar->authorize_native_download( false, 'package.zip', $upgrader, $hook_extra ),
					'Download must be admitted for ' . $plugin
				);
				self::assertTrue(
					$registrar->fence_native_mutation( true, $hook_extra ),
					'Pre-install fence must allow ' . $plugin
				);
				if ( 'ran-booster/ran-booster.php' === $plugin ) {
					// Arm the tripwire at the exact moment WordPress replaces ran-booster/ on disk.
					self::assertFalse( class_exists( \RAN\Deployment\PackageMutationGuard::class, false ) );
					self::assertFalse( class_exists( \RAN\Deployment\PackageInstalledAction::class, false ) );
					spl_autoload_register( $spy, true, true );
					$spy_active = true;
				}
			}

			// Exercise every post-replacement hook WordPress may fire during/after bulk_upgrade().
			$registrar->complete_native_mutation(
				$upgrader,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => $order,
				)
			);
			$offers = $registrar->suppress_unauthorized_plugin_offers(
				(object) array(
					'response' => array(
						'ordinary-c/ordinary-c.php' => (object) array( 'plugin' => 'ordinary-c/ordinary-c.php' ),
					),
				)
			);
			self::assertArrayHasKey( 'ordinary-c/ordinary-c.php', $offers->response );
			self::assertTrue(
				$registrar->block_working_copy_plugin_auto_update(
					true,
					(object) array( 'plugin' => 'ordinary-c/ordinary-c.php' )
				)
			);
			self::assertFalse(
				$registrar->block_working_copy_plugin_auto_update(
					true,
					(object) array( 'plugin' => 'ran-booster/ran-booster.php' )
				)
			);
			foreach ( $GLOBALS['ran_booster_runtime_actions'] as $entry ) {
				if ( 'pre_set_site_transient_update_plugins' === $entry['hook'] ) {
					$transient = (object) array( 'response' => array() );
					self::assertSame( $transient, $entry['callback']( $transient ) );
				} elseif ( 'set_site_transient_update_plugins' === $entry['hook'] ) {
					$entry['callback']();
				} elseif ( 'shutdown' === $entry['hook'] ) {
					$entry['callback']();
				}
			}
			// A second self-update after replacement must fail closed with zero RAN\* autoloads.
			$repeat = $registrar->authorize_native_download(
				false,
				'package.zip',
				$upgrader,
				array( 'plugin' => 'ran-booster/ran-booster.php' )
			);
			self::assertInstanceOf( \WP_Error::class, $repeat );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat->get_error_code() );
		} finally {
			if ( $spy_active ) {
				spl_autoload_unregister( $spy );
			}
		}

		self::assertSame( array(), $autoloaded_after_replace, 'No uncached RAN\\* class may be autoloaded after Booster replaces itself.' );
		self::assertSame( 0, $lock->acquires );
	}

	/** @return iterable<string, array{list<string>}> */
	public static function mixed_bulk_order_provider(): iterable {
		yield 'booster before managed release' => array(
			array( 'ran-booster/ran-booster.php', self::NATIVE_PLUGIN ),
		);
		yield 'managed release before booster' => array(
			array( self::NATIVE_PLUGIN, 'ran-booster/ran-booster.php' ),
		);
	}

	/** @param list<string> $order */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'mixed_bulk_order_provider' )]
	public function test_mixed_bulk_with_booster_and_managed_release_succeeds_for_booster_and_fails_closed_for_managed( array $order ): void {
		$managed_release = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$managed_branch  = $this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, repository_id: '987654321' );
		$lookup_count    = 0;
		$plugins         = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( $managed_release, $managed_branch ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					return array( self::NATIVE_PLUGIN => $managed_release );
				}

				return array(
					self::NATIVE_PLUGIN => $managed_release,
					'branch/branch.php' => $managed_branch,
				);
			}
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $file ) use ( &$lookup_count, $managed_release, $managed_branch ): Package {
				++$lookup_count;
				if ( self::NATIVE_PLUGIN === $file ) {
					return $managed_release;
				}
				if ( 'branch/branch.php' === $file ) {
					return $managed_branch;
				}
				throw new PluginNotFound( 'Not managed' );
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$lock      = new RuntimeUpdaterLock();
		$facade    = new RuntimeUpdaterFacade();
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( $facade ): object {
					unset( $options );

					return $facade;
				}
			),
			self_plugin_identifier: 'ran-booster/ran-booster.php'
		);
		$registrar->register();

		$autoloaded_after_replace = array();
		$spy                      = static function ( string $class_name ) use ( &$autoloaded_after_replace ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded_after_replace[] = $class_name;
			}
		};
		$spy_active               = false;
		$lookups_at_replace       = null;

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => count( $order ),
			'update_current' => 0,
		);

		try {
			foreach ( $order as $plugin ) {
				++$upgrader->update_current;
				$hook_extra = array(
					'plugin'      => $plugin,
					'temp_backup' => array(
						'slug' => dirname( $plugin ),
						'dir'  => 'plugins',
					),
				);
				$download   = $registrar->authorize_native_download( false, 'package.zip', $upgrader, $hook_extra );
				if ( 'ran-booster/ran-booster.php' === $plugin ) {
					self::assertFalse( $download, 'Booster self-update must be admitted in mixed bulk runs.' );
					self::assertTrue( $registrar->fence_native_mutation( true, $hook_extra ) );
					$lookups_at_replace = $lookup_count;
					spl_autoload_register( $spy, true, true );
					$spy_active = true;
				} else {
					self::assertInstanceOf( \WP_Error::class, $download, 'Managed Releases package must fail closed in mixed bulk runs.' );
					self::assertSame( 'ran_booster_native_update_unsupported_context', $download->get_error_code() );
					self::assertSame( 'Booster-managed release packages must be updated one at a time rather than in a bulk update.', $download->get_error_message() );
				}
			}

			// After Booster self-update, even a non-bulk managed release or branch package attempt fails closed with zero DB/autoload work.
			$single_managed = $registrar->authorize_native_download(
				false,
				'package.zip',
				new \stdClass(),
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => self::NATIVE_PLUGIN,
				)
			);
			$single_branch  = $registrar->authorize_native_download(
				false,
				'package.zip',
				new \stdClass(),
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => 'branch/branch.php',
				)
			);
			$pre_install    = $registrar->fence_native_mutation(
				true,
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => self::NATIVE_PLUGIN,
				)
			);
			self::assertInstanceOf( \WP_Error::class, $single_managed );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $single_managed->get_error_code() );
			self::assertSame( 'The managed package update is no longer authorized.', $single_managed->get_error_message() );
			self::assertInstanceOf( \WP_Error::class, $single_branch );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $single_branch->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $pre_install );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $pre_install->get_error_code() );

			// Offer suppression strips managed packages without DB reads while leaving ordinary plugins untouched.
			$offers = $registrar->suppress_unauthorized_plugin_offers(
				(object) array(
					'response' => array(
						self::NATIVE_PLUGIN     => (object) array( 'plugin' => self::NATIVE_PLUGIN ),
						'branch/branch.php'     => (object) array( 'plugin' => 'branch/branch.php' ),
						'ordinary/ordinary.php' => (object) array( 'plugin' => 'ordinary/ordinary.php' ),
					),
				)
			);
			self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $offers->response );
			self::assertArrayNotHasKey( 'branch/branch.php', $offers->response );
			self::assertArrayHasKey( 'ordinary/ordinary.php', $offers->response );
			self::assertFalse(
				$registrar->block_working_copy_plugin_auto_update( true, (object) array( 'plugin' => self::NATIVE_PLUGIN ) )
			);
		} finally {
			if ( $spy_active ) {
				spl_autoload_unregister( $spy );
			}
		}

		self::assertSame( array(), $autoloaded_after_replace );
		self::assertSame( $lookups_at_replace, $lookup_count, 'No managed repository lookups may run after Booster replaces itself.' );
		self::assertSame( 0, $lock->acquires );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_one_target_word_press_bulk_update_uses_manual_fence_and_defers_failed_restore_release(): void {
		$package              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$upgrader             = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
			'result'         => array(),
			'skin'           => (object) array(
				'result' => new \WP_Error( 'install_failed', 'failed' ),
			),
		);
		$item_extra           = array(
			'plugin'      => self::NATIVE_PLUGIN,
			'temp_backup' => array( 'slug' => 'example' ),
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $item_extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $item_extra ) );
		self::assertSame( 1, $lock->acquires );

		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_native_mutation(
			$upgrader,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( self::NATIVE_PLUGIN ),
			)
		);

		self::assertSame( array(), $lock->releases );
		// Only Release's private finalization after restoration may complete ownership.
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}
}
