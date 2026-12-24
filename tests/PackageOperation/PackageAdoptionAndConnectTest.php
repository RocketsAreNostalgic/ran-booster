<?php
/**
 * Unit tests for branch/release package adoption, folder matching, connect replacement, and activity recording.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageFolderMismatch;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WordPress\ManagedReleaseConfiguration;

final class PackageAdoptionAndConnectTest extends PackageOperationServiceTestCase {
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
					'deployment_policy' => 'disabled',
				)
			),
			true,
			'example/example.php'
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
					'deployment_policy' => 'disabled',
				)
			),
			true,
			'example/example.php'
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
					'deployment_policy' => 'disabled',
				)
			),
			true,
			'example/example.php'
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
					'deployment_policy' => 'disabled',
				)
			),
			true,
			'example/example.php'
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

	/** @return iterable<string, array{string}> */
	public static function release_adoption_targets(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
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
					'deployment_policy' => 'disabled',
				)
			),
			true,
			'plugin' === $type ? 'example/example.php' : 'example'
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

	public function test_connect_existing_returns_the_disabled_package_read_back(): void {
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
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			),
			true
		);

		$result = $service->execute( $operation );

		self::assertSame( 'linked', $result['status'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertSame( DeploymentPolicy::DISABLED, $result['package']->get_deployment_policy() );
		self::assertSame( $plugins->stored, $result['package'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_connect_existing_adoption_enforces_fresh_branch_source_gate_under_lock(): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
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
						'deployment_policy' => DeploymentPolicy::DISABLED->value,
					)
				),
				true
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
				'package_slug' => $slug,
				'subdirectory' => $subdirectory,
			)
		);

		try {
			$result = $service->execute( PackageOperation::from_input( $action, $input, true, 'plugin' === $type ? 'example/example.php' : 'example' ) );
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
					'package_slug' => 'tnyGmaps',
					'subdirectory' => 'plugins/' . $source,
				)
			);
			try {
				$service->execute( PackageOperation::from_input( 'install-plugin', $input, true, 'tnyGmaps/tnyGmaps.php' ) );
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
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		foreach ( array(
			'plugin' => 'This plugin is in the folder example, but plugins/forms-v2 would install as forms-v2.',
			'theme'  => 'This theme is in the folder example, but plugins/forms-v2 would install as forms-v2.',
		) as $type => $sentence ) {
			$coordinator          = new OperationCoordinator();
			$coordinator->failure = new PackageFolderMismatch( 'example', 'plugins/forms-v2', 'forms-v2' );
			$dashboard            = $this->dashboard( $coordinator );
			$input                = $this->input(
				'install-' . $type,
				array(
					'subdirectory' => 'plugins/forms-v2',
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

	public function test_connect_existing_preserves_mixed_case_installed_package_slugs(): void {
		$plugins = new OperationPluginRepository( $this->plugin( 'tnyGmaps/tnyGmaps.php' ) );
		$themes  = new OperationThemeRepository( new OperationTheme( 'tnyGmaps' ) );
		$service = $this->service( $plugins, $themes, new OperationCoordinator() );

		$plugin_input = $this->input(
			'install-plugin',
			array(
				'package_slug' => 'tnyGmaps',
			)
		);
		$theme_input  = $this->input(
			'install-theme',
			array(
				'package_slug' => 'tnyGmaps',
			)
		);

		self::assertSame( 'linked', $service->execute( PackageOperation::from_input( 'install-plugin', $plugin_input, true ) )['status'] );
		self::assertSame( 'linked', $service->execute( PackageOperation::from_input( 'install-theme', $theme_input, true ) )['status'] );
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
						'package_slug' => $source,
					)
				);
				try {
					self::assertSame( 'linked', $service->execute( PackageOperation::from_input( 'install-' . $type, $input, true ) )['status'], $type . ' ' . $installed );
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

	public function test_a_connect_existing_operation_must_name_its_working_copy_with_updates_disabled(): void {
		$service   = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);
		$operation = PackageOperation::from_input(
			'install-plugin',
			$this->input( 'install-plugin' ),
			true,
			'example/example.php'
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
								'deployment_policy' => 'disabled',
							)
						),
						true,
						$identifier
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
							'package_slug' => 'ran-booster',
						)
					),
					true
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
						'package_slug' => 'ran-booster-extra',
					)
				),
				true
			)
		);

		self::assertSame( 'linked', $result['status'] );
		self::assertSame( $plugin, $plugins->stored );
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
		self::assertFalse( $install->connect_existing );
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
		self::assertTrue( $adopt->connect_existing );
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
			),
			true,
			'example/example.php'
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
				),
				true,
				'example/example.php'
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
		$lock                    = new OperationUpdaterLock();
		$inner                   = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$lock_released_at_insert = array();
		$connection              = new class( $inner, $lock, $lock_released_at_insert ) extends \wpdb {
			/** @param list<bool> $lock_released_at_insert */
			public function __construct(
				private \RAN\Tests\Activity\InMemoryActivityConnection $inner,
				private OperationUpdaterLock $lock,
				public array &$lock_released_at_insert
			) {
			}

			/**
			 * @param string $query
			 * @param mixed  ...$arguments
			 */
			public function prepare( $query, ...$arguments ): string {
				return $this->inner->prepare( $query, ...$arguments );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): mixed {
				return $this->inner->get_results( $query, $output );
			}

			/**
			 * @param string $query
			 * @return int|false
			 */
			public function query( $query ) {
				return $this->inner->query( $query );
			}

			/**
			 * @param string                    $table
			 * @param array<string, mixed>      $data
			 * @param array<string>|string|null $format
			 */
			public function insert( $table, $data, $format = null ): int|false {
				$counts                          = array_count_values( $this->lock->events );
				$this->lock_released_at_insert[] = ( $counts['acquire'] ?? 0 ) === ( $counts['release:fixture-lock'] ?? 0 );
				return $this->inner->insert( $table, $data, $format );
			}
		};
		$activity                = new ActivityStore( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard                                   = array();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};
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

			// Lock release failure MUST suppress Activity recording (never write while the updater lock may still be held),
			// including when both the operation and release fail or when release throws directly.
			$plugins->adoption_result = null;
			$lock->releasable         = false;
			$branch_lock_failed       = false;
			try {
				$service->execute( $operation );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'The package operation lock could not be released.', $failure->getMessage() );
				$branch_lock_failed = true;
			}
			self::assertTrue( $branch_lock_failed );
			self::assertCount( 2, $inner->rows, 'Branch adoption must not write Activity when updater lock release fails.' );

			$operation_and_release_failed = false;
			try {
				$service->execute( $mismatch );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'The package operation lock could not be released.', $failure->getMessage() );
				self::assertInstanceOf( PackageFolderMismatch::class, $failure->getPrevious() );
				$operation_and_release_failed = true;
			}
			self::assertTrue( $operation_and_release_failed );
			self::assertCount( 2, $inner->rows, 'Branch adoption must not write Activity when operation and lock release both fail.' );

			$lock->releasable      = true;
			$lock->release_failure = new \RuntimeException( 'Lock storage unavailable.' );
			$release_threw         = false;
			try {
				$service->execute( $operation );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'The package operation lock could not be released.', $failure->getMessage() );
				self::assertSame( $lock->release_failure, $failure->getPrevious() );
				$release_threw = true;
			}
			self::assertTrue( $release_threw );
			self::assertCount( 2, $inner->rows, 'Branch adoption must not write Activity when lock release throws.' );
			$lock->release_failure = null;

			$lock->releasable = false;
			$uncertain        = $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true );
			self::assertSame( 'uncertain', $uncertain['status'] );
			self::assertCount( 2, $inner->rows, 'Release adoption must not write Activity when updater lock release fails.' );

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

			self::assertCount( 3, $inner->rows );
			self::assertSame( array( true, true, true ), array_slice( $lock_released_at_insert, 0, 3 ), 'Updater lock must be released before any Activity write runs.' );
			self::assertSame( array( 'skipped', 'package_already_managed' ), array( $inner->rows[0]['status'], $inner->rows[0]['reason'] ) );
			self::assertSame( array( 'rejected', 'package_folder_mismatch' ), array( $inner->rows[1]['status'], $inner->rows[1]['reason'] ) );
			self::assertSame( array( 'incomplete', 'adoption.unconfirmed', null ), array( $inner->rows[2]['status'], $inner->rows[2]['stage'], $inner->rows[2]['adoption_token'] ) );
			self::assertCount( 3, $heard );
			self::assertSame( array( 'package.adopt', 'needs_attention', 'adoption.unconfirmed' ), array( $heard[2]['operation'] ?? null, $heard[2]['status'] ?? null, $heard[2]['reason'] ?? null ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		}
	}
}
