<?php
/**
 * Runtime integration tests for native update lock ownership, completion announcements, staging fences, and automatic/bulk/self-update admission.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageInstalledAction;
use RAN\Deployment\PackageMutationGuard;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseNativeLockAndBulkFenceTest extends ManagedReleaseRuntimeTestCase {
	use AssertsExceptions;

	private const SELF_PLUGIN         = 'ran-booster/ran-booster.php';
	private const AUTHORITY_CHANGED   = 'ran_booster_native_update_authority_changed';
	private const UNSUPPORTED_CONTEXT = 'ran_booster_native_update_unsupported_context';

	public function test_manual_and_single_target_bulk_native_updates_hold_lock_through_private_finalization(): void {
		$backup_extra = array_replace( self::NATIVE_EXTRA, array( 'temp_backup' => array( 'slug' => 'example' ) ) );
		$cases        = array(
			array( new \stdClass(), self::NATIVE_EXTRA, self::NATIVE_EXTRA, 'verified_success', 1, 2 ),
			array( self::failed_upgrader(), $backup_extra, $backup_extra, 'uncertain', null, null ),
			array(
				self::failed_upgrader(
					array(
						'bulk'           => true,
						'update_count'   => 1,
						'update_current' => 1,
					)
				),
				array(
					'plugin'      => self::NATIVE_PLUGIN,
					'temp_backup' => array( 'slug' => 'example' ),
				),
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => array( self::NATIVE_PLUGIN ),
				),
				'uncertain',
				1,
				null,
			),
		);

		foreach ( $cases as [ $upgrader, $stage_extra, $complete_extra, $outcome, $expected_acquires, $expected_token_reads ] ) {
			[ $registrar, $lock ] = $this->native_plugin_registrar(
				$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
			);

			self::admit_and_fence( $registrar, $upgrader, $stage_extra );
			if ( null !== $expected_acquires ) {
				self::assertSame( $expected_acquires, $lock->acquires );
			}

			$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			if ( null !== $expected_token_reads ) {
				// Ownership is read before and after the authority reads.
				self::assertSame( $expected_token_reads, $lock->token_reads );
			}
			$registrar->complete_native_mutation( $upgrader, $complete_extra );

			self::assertSame( array(), $lock->releases );
			// Only Release's private finalization after restoration may complete ownership.
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, $outcome );
			self::assertSame( array( '1700000002' ), $lock->releases );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_booster_shutdown_work_finishes_before_a_held_activity_listener_can_throw(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		$extra                = array_replace( self::NATIVE_EXTRA, array( 'temp_backup' => array( 'slug' => 'example' ) ) );
		$upgrader             = self::failed_upgrader();
		self::admit_and_fence( $registrar, $upgrader, $extra );
		// WordPress may still restore a failed update, so its lock is released at shutdown.
		$registrar->complete_native_mutation( $upgrader, $extra );
		self::assertSame( array(), $lock->releases );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		[ $facade ] = $this->switch_facade( static fn (): string => 'failed' );
		self::assertFalse( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' )->successful() );
		// An outcome still held at shutdown, whose listener throws.
		$seen = new \ArrayObject();
		( new \ReflectionProperty( ActivityStore::class, 'held' ) )->setValue(
			null,
			array(
				static function () use ( $seen, $lock ): never {
					$transient = $GLOBALS['ran_booster_recheck_transients']['update_plugins'] ?? null;
					$evicted   = is_object( $transient ) && ! array_key_exists( self::NATIVE_PLUGIN, $transient->response ?? array() ) && ! property_exists( $transient, 'last_checked' );
					$seen->exchangeArray( array( $lock->releases, $evicted ) );
					throw new \DomainException( 'Listener failure.' );
				},
			)
		);

		// Ordinary shutdown callbacks write the theme check's transient and finish other Booster work first.
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'     => 'shutdown',
			'callback' => static fn () => ManagedReleaseTargetRegistrar::announce_update_checks( 'update_themes' ),
			'priority' => 10,
		);
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'     => 'shutdown',
			'callback' => static fn () => ActivityStore::announce_after( static fn (): null => null ),
			'priority' => 10,
		);

		// WordPress runs shutdown callbacks by priority, then in the order they were added, until one throws.
		$shutdown = array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'], static fn ( array $action ): bool => 'shutdown' === $action['hook'] ) );
		usort( $shutdown, static fn ( array $first, array $second ): int => $first['priority'] <=> $second['priority'] );
		$GLOBALS['ran_booster_runtime_action'] = 'shutdown';
		self::assert_throws(
			\DomainException::class,
			static function () use ( $shutdown ): void {
				foreach ( $shutdown as $action ) {
					( $action['callback'] )();
				}
			},
			'The held listener must throw.',
			'Listener failure.'
		);
		self::assertSame( array( array( '1700000002' ), true ), $seen->getArrayCopy() );
	}

	public function test_native_begin_and_completion_enforce_single_owner_valid_outcome_and_lock_release(): void {
		// Second begin refuses to replace the first owner.
		[ $registrar, $lock, $owner ] = $this->staged_manual_update();
		self::assert_throws(
			\RuntimeException::class,
			static fn () => $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ),
			'A second begin replaced the native owner.',
			'Managed release native mutation already has an owner.'
		);
		self::assertSame( array(), $lock->releases );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );

		// Unknown completion outcome is rejected without releasing lock or dropping ownership state.
		[ $registrar, $lock, $owner ] = $this->staged_manual_update();
		self::assert_throws(
			\RuntimeException::class,
			static fn () => $registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'succeeded' ),
			'An unknown outcome completed the native mutation.',
			'Managed release native completion outcome is invalid.'
		);
		self::assertSame( array(), $lock->releases );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );

		// Wrong owner is rejected before lock release; failed exact release reports the failure.
		[ $registrar, $lock, $owner ] = $this->staged_manual_update();
		self::assert_throws(
			\RuntimeException::class,
			static fn () => $registrar->complete_provider_native_mutation( 'wrong', 'plugin', self::NATIVE_PLUGIN, 'verified_success' ),
			'Wrong owner released the lock.',
			'Managed release native completion owner changed.'
		);
		self::assertSame( array(), $lock->releases );
		$lock->release_succeeds = false;
		self::assert_throws(
			\RuntimeException::class,
			static fn () => $registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' ),
			'Failed exact release was not reported.',
			'Managed release native lock release failed.'
		);
	}

	public function test_native_release_and_switch_updates_announce_once_after_lock_release_and_never_on_failure(): void {
		// Verified native release update announces once after lock release without leaking credentials.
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
		self::admit_and_fence( $registrar, $upgrader );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array(), Recorder::fired(), 'WordPress completion is not the GitHub install result.' );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
		self::assertSame( array( array( '1700000002' ) ), $released );
		self::assertSame( array( self::installed_release_context( 'update', 'v2.0.0' ) ), Recorder::fired() );
		self::assertStringNotContainsString( 'credential-token-sentinel', (string) wp_json_encode( Recorder::fired() ) );

		// Uncertain or unmanaged native updates announce nothing.
		Recorder::reset();
		[ $registrar, , $owner ] = $this->staged_manual_update();
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		$registrar->complete_native_mutation(
			new \stdClass(),
			array(
				'plugin' => 'unmanaged/unmanaged.php',
				'action' => 'update',
				'type'   => 'plugin',
			)
		);
		self::assertSame( array(), Recorder::fired() );

		// Provider without private finalization announces after lock release, capturing the version replaced under lock.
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
				$exception = self::assert_throws(
					\RuntimeException::class,
					static fn () => $registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' ),
					'Failed lock release must throw.'
				);
				self::assertNotSame( '', $exception->getMessage() );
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

		// Registrar switch announces its committed source change once.
		Recorder::reset();
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$branch                        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $branch, installed: $installed );
		self::offer_release( $facade );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		self::admit_and_fence( $registrar );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( array( self::installed_release_context( 'switch', 'v2.0.0' ) ), Recorder::fired() );
	}

	public function test_automatic_release_updates_wait_for_wordpress_lock_release_and_skip_rolled_back_installs(): void {
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );

		foreach ( array( false, true ) as $rolled_back ) {
			Recorder::reset();
			$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
			[ $registrar, $lock, $facade ] = $this->native_plugin_registrar(
				$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC ),
				installed: $installed
			);
			self::offer_release( $facade );
			self::admit_and_fence( $registrar, $upgrader );
			$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			$installed['version'] = '2.0.0';
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

			if ( $rolled_back ) {
				// WordPress's fatal-error check restores the earlier files before it deletes its lock.
				$installed['version'] = '1.0.0';
				Recorder::delete_option( 'auto_updater.lock' );
				self::assertSame( array(), Recorder::fired() );
				self::assertStringContainsString( '"outcome_code":"install_not_kept"', implode( "\n", $this->captured_log_lines() ) );
				continue;
			}

			self::assertSame( array(), $lock->releases );
			self::assertSame( array(), Recorder::fired(), 'WordPress still holds its automatic-update lock.' );
			Recorder::delete_option( 'auto_updater.lock' );
			Recorder::delete_option( 'auto_updater.lock' );
			self::assertSame( array( self::installed_release_context( 'update', 'v2.0.0' ) ), Recorder::fired() );
		}
	}

	public function test_exact_release_installs_announce_once_only_when_updater_reports_installed(): void {
		$cases = array(
			'chosen release installed'                   => array( false, 'update_completed', 1 ),
			'switch installed'                           => array( true, 'update_completed', 1 ),
			'chosen release with uncertain finalization' => array( false, 'lease_release_failed', 0 ),
			'switch with uncertain finalization'         => array( true, 'lease_release_failed', 0 ),
		);

		try {
			foreach ( $cases as $label => [ $switching, $code, $announced ] ) {
				Recorder::reset();
				$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
				$package                       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $switching ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET, source_revision: 3 );
				[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $package, installed: $installed );
				self::offer_release( $facade );
				if ( $switching ) {
					self::assertTrue( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ), $label );
				}
				$during                                 = new \ArrayObject();
				$GLOBALS['ran_booster_read_only_check'] = array(
					'calls'      => array(),
					'transients' => array(),
					'answer'     => static function () use ( $registrar, $installed, $during, $code ): array {
						self::admit_and_fence( $registrar );
						$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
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

				self::assertSame( 1 === $announced ? 'installed' : 'uncertain', $outcome, $label );
				self::assertSame( array( array() ), $during->getArrayCopy(), 'The install waits for the updater result.' );
				self::assertSame( array( '1700000002' ), $lock->releases, $label );
				self::assertSame( 1 === $announced ? array( self::installed_release_context( $switching ? 'switch' : 'manual', 'v1.5.0', '1.5.0' ) ) : array(), Recorder::fired(), $label );
			}
		} finally {
			unset( $GLOBALS['ran_booster_read_only_check'] );
		}
	}

	public function test_post_staging_authority_guard_target_and_lock_changes_refuse_native_begin(): void {
		// Authority revision or deployment policy change after staging.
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
			self::admit_and_fence( $registrar );
			$current = $changed;
			self::assert_throws(
				\RuntimeException::class,
				static fn () => $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ),
				'Staging changed captured authority.',
				'The managed release authority changed after staging.'
			);
			self::assertSame( array(), $lock->releases );
		}

		// Mutation guard revoked by WP Pusher activation after staging.
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::admit_and_fence( $registrar );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		try {
			self::assert_throws(
				\RuntimeException::class,
				static fn () => $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ),
				'Revoked mutation permission admitted.',
				'Booster package mutations are unavailable while WP Pusher is active. Deactivate WP Pusher before continuing.'
			);
			self::assertSame( array(), $lock->releases );
		} finally {
			unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		}

		// Target becomes unavailable after staging.
		[ $registrar, $lock, $target ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::admit_and_fence( $registrar );
		$target->fail_diagnostics();
		self::assert_throws(
			\RuntimeException::class,
			static fn () => $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ),
			'Unavailable target admitted.',
			'The managed release authority changed after staging.'
		);
		self::assertSame( array(), $lock->releases );

		// Final authority read mutating the updater lock token cannot admit mutation.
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
		self::admit_and_fence( $registrar );
		$race->after_staging = true;
		self::assert_throws(
			\RuntimeException::class,
			static fn () => $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ),
			'Foreign authority read replaced the lock.',
			'Managed release native lock ownership changed before mutation.'
		);
		self::assertSame( array(), $lock->releases );
	}

	public function test_pre_download_and_fence_reject_authority_wp_pusher_and_bulk_violations(): void {
		// Authority changed between download and pre-install releases the acquired manual lock.
		$first                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$changed              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source_revision: 2 );
		$reads                = 0;
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$first,
			static function () use ( &$reads, $first, $changed ): Package {
				return 0 === $reads++ ? $first : $changed;
			}
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assert_native_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ), self::AUTHORITY_CHANGED );
		self::assertSame( array( '1700000002' ), $lock->releases );

		// Authority changed after registration fails before acquiring any lock.
		[ $registrar, $lock ] = $this->native_plugin_registrar( $first, $changed );
		self::assert_native_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ), self::AUTHORITY_CHANGED );
		self::assertSame( 0, $lock->acquires );

		// WP Pusher conflict is rechecked before download and again before mutation.
		[ $registrar, $lock ]                            = $this->native_plugin_registrar( $first );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		self::assert_native_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ), self::AUTHORITY_CHANGED );
		self::assertSame( 0, $lock->acquires );

		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $first );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		self::assert_native_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ), self::AUTHORITY_CHANGED );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );

		// WP_Ajax_Upgrader_Skin uses manual lock acquisition rather than automatic classification.
		[ $registrar, $lock ] = $this->native_plugin_registrar( $first );
		self::admit_and_fence( $registrar, (object) array( 'skin' => new \WP_Ajax_Upgrader_Skin() ) );
		self::assertSame( 1, $lock->acquires );

		// Multi-target and malformed bulk updates fail closed.
		[ $registrar ] = $this->native_plugin_registrar( $first );
		foreach ( array(
			array( 2, 1, 'Booster-managed release packages must be updated one at a time rather than in a bulk update.' ),
			array( '1', 1, 'The managed package update is no longer authorized.' ),
			array( 1, null, 'The managed package update is no longer authorized.' ),
		) as [ $count, $current, $message ] ) {
			self::assert_native_error(
				$registrar->authorize_native_download(
					false,
					'package.zip',
					(object) array(
						'bulk'           => true,
						'update_count'   => $count,
						'update_current' => $current,
					),
					array( 'plugin' => self::NATIVE_PLUGIN )
				),
				self::UNSUPPORTED_CONTEXT,
				$message
			);
		}
	}

	public function test_automatic_native_update_enforces_action_and_outer_lock_without_releasing_wordpress_lock(): void {
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$upgrader             = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );

		// Supported wp_maybe_auto_update action is required before admission.
		self::assert_native_error( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ), self::UNSUPPORTED_CONTEXT );

		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::admit_and_fence( $registrar, $upgrader );
		self::assertSame( 2, $lock->token_reads );
		self::assertSame( 0, $lock->acquires );

		// Completing an automatic update never releases WordPress's outer lock.
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array(), $lock->releases );
		self::assertSame( '1700000001', $lock->token );

		// Missing or replaced outer token is rejected at fence without releasing it.
		foreach ( array( null, 'replacement-outer-lock' ) as $replacement ) {
			[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
			$lock->token = $replacement;
			self::assert_native_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ), self::AUTHORITY_CHANGED );
			self::assertSame( 2, $lock->token_reads );
			self::assertSame( 0, $lock->acquires );
			self::assertSame( array(), $lock->releases );
			self::assertSame( $replacement, $lock->token );
		}
	}

	public function test_self_update_succeeds_for_plugins_screen_ajax_and_single_upgrade_and_blocks_repeat_in_same_request(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		[ $registrar, $lock ] = $this->self_update_registrar( $plugins );

		// Single-plugin upgrade (update.php?action=upgrade-plugin) passes through before replacement.
		$single_extra = array(
			'plugin' => self::SELF_PLUGIN,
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
		$bulk_extra    = self::bulk_item_extra( self::SELF_PLUGIN );

		self::assertFalse( $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', $ajax_upgrader, $bulk_extra ) );
		self::assertTrue( $registrar->fence_native_mutation( true, $bulk_extra ) );
		$registrar->complete_native_mutation(
			$ajax_upgrader,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( self::SELF_PLUGIN ),
			)
		);
		self::assertSame( 0, $lock->token_reads );
		self::assertSame( 0, $lock->acquires );

		// A second Booster self-update in the same PHP request fails closed immediately.
		self::assert_native_error( $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', $ajax_upgrader, $bulk_extra ), self::UNSUPPORTED_CONTEXT );
		self::assert_native_error( $registrar->fence_native_mutation( true, $bulk_extra ), self::UNSUPPORTED_CONTEXT );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_self_update_bulk_replacement_blocks_post_replacement_ran_autoloads_and_managed_lookups(): void {
		$ordinary_orders = array(
			'booster first'  => array( self::SELF_PLUGIN, 'ordinary-a/ordinary-a.php', 'ordinary-b/ordinary-b.php' ),
			'booster middle' => array( 'ordinary-a/ordinary-a.php', self::SELF_PLUGIN, 'ordinary-b/ordinary-b.php' ),
			'booster last'   => array( 'ordinary-a/ordinary-a.php', 'ordinary-b/ordinary-b.php', self::SELF_PLUGIN ),
		);

		foreach ( $ordinary_orders as $order ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$plugins                                = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
			$plugins->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound( 'Not managed' ) );

			[ $registrar, $lock ] = $this->self_update_registrar( $plugins );
			$registrar->register();

			$upgrader   = self::bulk_upgrader( count( $order ) );
			$autoloaded = self::capture_post_replacement_ran_autoloads(
				static function ( callable $arm_spy ) use ( $order, $upgrader, $registrar ): void {
					foreach ( $order as $plugin ) {
						++$upgrader->update_current;
						$hook_extra = self::bulk_item_extra( $plugin );
						self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $hook_extra ), 'Download must be admitted for ' . $plugin );
						self::assertTrue( $registrar->fence_native_mutation( true, $hook_extra ), 'Pre-install fence must allow ' . $plugin );
						if ( self::SELF_PLUGIN === $plugin ) {
							// Arm the tripwire at the exact moment WordPress replaces ran-booster/ on disk.
							self::assertFalse( class_exists( PackageMutationGuard::class, false ) );
							self::assertFalse( class_exists( PackageInstalledAction::class, false ) );
							$arm_spy();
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
					self::assertTrue( $registrar->block_working_copy_plugin_auto_update( true, (object) array( 'plugin' => 'ordinary-c/ordinary-c.php' ) ) );
					self::assertFalse( $registrar->block_working_copy_plugin_auto_update( true, (object) array( 'plugin' => self::SELF_PLUGIN ) ) );
					foreach ( $GLOBALS['ran_booster_runtime_actions'] as $entry ) {
						if ( 'pre_set_site_transient_update_plugins' === $entry['hook'] ) {
							$transient = (object) array( 'response' => array() );
							self::assertSame( $transient, $entry['callback']( $transient ) );
						} elseif ( 'set_site_transient_update_plugins' === $entry['hook'] || 'shutdown' === $entry['hook'] ) {
							$entry['callback']();
						}
					}
					// A second self-update after replacement must fail closed with zero RAN\* autoloads.
					self::assert_native_error(
						$registrar->authorize_native_download( false, 'package.zip', $upgrader, array( 'plugin' => self::SELF_PLUGIN ) ),
						self::UNSUPPORTED_CONTEXT
					);
				}
			);

			self::assertSame( array(), $autoloaded, 'No uncached RAN\\* class may be autoloaded after Booster replaces itself.' );
			self::assertSame( 0, $lock->acquires );
		}

		// Run booster-first before managed-first so PackageMutationGuard and BoosterLogger stay unloaded until the final pre-replacement refusal.
		$mixed_orders = array(
			'booster before managed release' => array( self::SELF_PLUGIN, self::NATIVE_PLUGIN ),
			'managed release before booster' => array( self::NATIVE_PLUGIN, self::SELF_PLUGIN ),
		);

		foreach ( $mixed_orders as $order ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$this->repository_rows                  = array();
			$managed_release                        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			$managed_branch                         = $this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, repository_id: '987654321' );
			$lookup_count                           = 0;
			$plugins                                = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
				static function ( ?PackageSource $source = null ) use ( $managed_release, $managed_branch ): array {
					return PackageSource::RELEASE_ASSET === $source
						? array( self::NATIVE_PLUGIN => $managed_release )
						: array(
							self::NATIVE_PLUGIN => $managed_release,
							'branch/branch.php' => $managed_branch,
						);
				}
			);
			$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function ( string $file ) use ( &$lookup_count, $managed_release, $managed_branch ): Package {
					++$lookup_count;
					return match ( $file ) {
						self::NATIVE_PLUGIN => $managed_release,
						'branch/branch.php' => $managed_branch,
						default             => throw new PluginNotFound( 'Not managed' ),
					};
				}
			);

			$store                = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
			[ $registrar, $lock ] = $this->self_update_registrar( $plugins, $store, new RuntimeUpdaterFacade() );
			$registrar->register();

			$lookups_at_replace = null;
			$upgrader           = self::bulk_upgrader( count( $order ) );
			$autoloaded         = self::capture_post_replacement_ran_autoloads(
				static function ( callable $arm_spy ) use ( $order, $upgrader, $registrar, &$lookup_count, &$lookups_at_replace ): void {
					foreach ( $order as $plugin ) {
						++$upgrader->update_current;
						$hook_extra = self::bulk_item_extra( $plugin );
						$download   = $registrar->authorize_native_download( false, 'package.zip', $upgrader, $hook_extra );
						if ( self::SELF_PLUGIN === $plugin ) {
							self::assertFalse( $download, 'Booster self-update must be admitted in mixed bulk runs.' );
							self::assertTrue( $registrar->fence_native_mutation( true, $hook_extra ) );
							$lookups_at_replace = $lookup_count;
							$arm_spy();
						} else {
							self::assert_native_error(
								$download,
								self::UNSUPPORTED_CONTEXT,
								'Booster-managed release packages must be updated one at a time rather than in a bulk update.'
							);
						}
					}

					// After Booster self-update, even a non-bulk managed release or branch package attempt fails closed with zero DB/autoload work.
					$single_extra = array(
						'action' => 'update',
						'type'   => 'plugin',
						'plugin' => self::NATIVE_PLUGIN,
					);
					self::assert_native_error(
						$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $single_extra ),
						self::UNSUPPORTED_CONTEXT,
						'The managed package update is no longer authorized.'
					);
					self::assert_native_error(
						$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), array_replace( $single_extra, array( 'plugin' => 'branch/branch.php' ) ) ),
						self::UNSUPPORTED_CONTEXT
					);
					self::assert_native_error( $registrar->fence_native_mutation( true, $single_extra ), self::UNSUPPORTED_CONTEXT );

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
					self::assertFalse( $registrar->block_working_copy_plugin_auto_update( true, (object) array( 'plugin' => self::NATIVE_PLUGIN ) ) );
				}
			);

			self::assertSame( array(), $autoloaded );
			self::assertSame( $lookups_at_replace, $lookup_count, 'No managed repository lookups may run after Booster replaces itself.' );
			self::assertSame( 0, $lock->acquires );
		}
	}

	/** @param array<string, mixed> $extra */
	private static function admit_and_fence( ManagedReleaseTargetRegistrar $registrar, ?object $upgrader = null, array $extra = self::NATIVE_EXTRA ): void {
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader ?? new \stdClass(), $extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
	}

	/** @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock, string} */
	private function staged_manual_update(): array {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		self::admit_and_fence( $registrar );

		return array( $registrar, $lock, $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ) );
	}

	/** @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock} */
	private function self_update_registrar( PluginRepository $plugins, ?RuntimeReleaseStore $store = null, ?RuntimeUpdaterFacade $facade = null ): array {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$lock           = new RuntimeUpdaterLock();
		$target_factory = null === $facade ? null : static function ( mixed ...$options ) use ( $facade ): object {
			unset( $options );
			return $facade;
		};
		$registrar      = $this->registrar(
			$plugins,
			$themes,
			$store ?? new RuntimeReleaseStore(),
			$lock,
			$this->release_metadata_registry( target_factory: $target_factory ),
			self_plugin_identifier: self::SELF_PLUGIN
		);

		return array( $registrar, $lock );
	}

	private static function bulk_upgrader( int $count ): \stdClass {
		return (object) array(
			'bulk'           => true,
			'update_count'   => $count,
			'update_current' => 0,
		);
	}

	/** @return array<string, mixed> */
	private static function bulk_item_extra( string $plugin ): array {
		return array(
			'plugin'      => $plugin,
			'temp_backup' => array(
				'slug' => dirname( $plugin ),
				'dir'  => 'plugins',
			),
		);
	}

	/**
	 * Runs a bulk-update scenario and returns any `RAN\*` classes autoloaded after `$arm_spy()` fires.
	 *
	 * @param callable(callable(): void): void $scenario
	 * @return list<string>
	 */
	private static function capture_post_replacement_ran_autoloads( callable $scenario ): array {
		$autoloaded = array();
		$spy        = static function ( string $class_name ) use ( &$autoloaded ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded[] = $class_name;
			}
		};
		$spy_active = false;
		$arm_spy    = static function () use ( $spy, &$spy_active ): void {
			spl_autoload_register( $spy, true, true );
			$spy_active = true;
		};

		try {
			$scenario( $arm_spy );
		} finally {
			if ( $spy_active ) {
				spl_autoload_unregister( $spy );
			}
		}

		return $autoloaded;
	}

	/** @param array<string, mixed> $extra_fields */
	private static function failed_upgrader( array $extra_fields = array() ): object {
		return (object) array_replace(
			array(
				'result' => array(),
				'skin'   => (object) array(
					'result' => new \WP_Error( 'install_failed', 'failed' ),
				),
			),
			$extra_fields
		);
	}

	private static function assert_native_error( mixed $result, string $code, ?string $message = null ): void {
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( $code, $result->get_error_code() );
		if ( null !== $message ) {
			self::assertSame( $message, $result->get_error_message() );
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
}
