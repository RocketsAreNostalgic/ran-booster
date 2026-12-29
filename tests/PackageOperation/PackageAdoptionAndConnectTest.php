<?php
/**
 * Unit tests for branch/release package adoption, folder matching, connect replacement, and activity recording.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageSourceGate;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageFolderMismatch;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\ThemeNotFound;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;

final class PackageAdoptionAndConnectTest extends PackageOperationServiceTestCase {
	use AssertsExceptions;

	#[After]
	public function reset_globals(): void {
		unset(
			$GLOBALS['ran_booster_test_status_header'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_fired']
		);
	}

	public function test_release_adoption_reads_back_as_uncertain_when_lock_release_acknowledgement_fails(): void {
		$plugins          = new OperationPluginRepository( $this->plugin() );
		$lock             = new OperationUpdaterLock();
		$lock->releasable = false;
		$result           = $this->service_for_plugin( $plugins, lock: $lock )->adopt_release(
			$this->release_adoption_operation(),
			new ManagedReleaseConfiguration( 'example', 'example.php' ),
			static fn (): bool => true
		);

		self::assertSame( 'uncertain', $result['status'] );
		self::assertSame( $plugins->package, $result['package'] );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->package->get_source() );
		self::assertSame( 1, $plugins->package->get_source_revision() );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->package->get_deployment_policy() );
	}

	/** @return iterable<string, array{callable(OperationPluginRepository, OperationUpdaterLock): bool, ?string}> */
	public static function release_adoption_readiness_failures(): iterable {
		yield 'readiness refuses' => array( static fn (): bool => false, 'not ready' );
		yield 'target disappears during readiness' => array(
			static function ( OperationPluginRepository $plugins ): bool {
				$plugins->installed = false;
				return true;
			},
			null,
		);
		yield 'updater lock token changes during readiness' => array(
			static function ( OperationPluginRepository $plugins, OperationUpdaterLock $lock ): bool {
				unset( $plugins );
				$lock->token = 'replaced-lock';
				return true;
			},
			null,
		);
	}

	/** @param callable(OperationPluginRepository, OperationUpdaterLock): bool $readiness */
	#[DataProvider( 'release_adoption_readiness_failures' )]
	public function test_release_adoption_does_not_write_when_readiness_guard_fails( callable $readiness, ?string $expected_substring ): void {
		$plugins   = new OperationPluginRepository( $this->plugin() );
		$lock      = new OperationUpdaterLock();
		$service   = $this->service_for_plugin( $plugins, lock: $lock );
		$operation = $this->release_adoption_operation();
		$failure   = self::assert_throws(
			RuntimeException::class,
			static fn (): array => $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => $readiness( $plugins, $lock ) ),
			'Readiness guard failure must prevent release adoption.'
		);

		self::assertNotSame( '', $failure->getMessage() );
		if ( null !== $expected_substring ) {
			self::assertStringContainsString( $expected_substring, $failure->getMessage() );
		}
		self::assertSame( 0, $plugins->release_adoptions );
	}

	#[TestWith( array( 'plugin' ), 'plugin' )]
	#[TestWith( array( 'theme' ), 'theme' )]
	public function test_release_adoption_links_the_installed_plugin_or_theme_only_after_readiness( string $type ): void {
		$plugins = new OperationPluginRepository( 'plugin' === $type ? $this->plugin() : $this->plugin( 'other/other.php', 'R_other' ) );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$result  = $this->service( $plugins, $themes, new OperationCoordinator() )->adopt_release(
			$this->release_adoption_operation( $type ),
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
		$plugins = new OperationPluginRepository( $this->plugin() );
		$result  = $this->service_for_plugin( $plugins )->execute( $this->connect_operation( 'install-plugin', array( 'deployment_policy' => DeploymentPolicy::DISABLED->value ) ) );

		self::assertSame( 'linked', $result['status'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertSame( DeploymentPolicy::DISABLED, $result['package']->get_deployment_policy() );
		self::assertSame( $plugins->stored, $result['package'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_connect_existing_adoption_enforces_fresh_branch_source_gate_under_lock(): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$connection                                    = new ActivityConnection();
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

		// Warm the cached option as allowed, then pause in the database before execute() runs.
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH ), 'Cached option starts allowed.' );
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH ), 'Cached read still appears allowed.' );

		$plugins   = new OperationPluginRepository( $this->plugin() );
		$service   = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator(), activity: new ActivityStore( $connection ) );
		$operation = $this->connect_operation( 'install-plugin', array( 'deployment_policy' => DeploymentPolicy::DISABLED->value ) );
		$failure   = self::assert_throws( DeploymentCheckFailure::class, static fn (): array => $service->execute( $operation ), 'Paused branch sources must refuse link-only adoption.' );

		self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code );
		self::assertNull( $plugins->stored, 'Paused branch sources must not persist an adoption record.' );
		self::assertCount( 1, $connection->inserted );
		$completions = self::activity_completions( $connection );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'skipped', DeploymentOutcome::CODE_SOURCE_PAUSED ), array_slice( $completions[0]['args'], 0, 2 ) );
	}

	/** @return iterable<string, array{string, string, string, ?string, string}> */
	public static function connected_folder_checks(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$id = 'plugin' === $type ? 'example/example.php' : 'example';
			yield $type . ' at the repository root, same folder' => array( $type, 'example', '', null, $id );
			yield $type . ' in a subfolder, same folder' => array( $type, 'example', 'plugins/example', null, $id );
			yield $type . ' in a subfolder, same folder in another case' => array( $type, 'example', 'plugins/Example', null, $id );
			yield $type . ' at the repository root, another folder' => array( $type, 'forms', '', 'owner/example', $id );
			yield $type . ' in a subfolder, another folder' => array( $type, 'example', 'plugins/forms-v2', 'plugins/forms-v2', $id );
		}
		// PackageDirectory compares admitted names exactly: mixed-case installed folders require exact case.
		yield 'mixed-case installed folder, exact case' => array( 'plugin', 'tnyGmaps', 'plugins/tnyGmaps', null, 'tnyGmaps/tnyGmaps.php' );
		yield 'mixed-case installed folder, lower-case mismatch' => array( 'plugin', 'tnyGmaps', 'plugins/tnygmaps', 'plugins/tnygmaps', 'tnyGmaps/tnyGmaps.php' );
	}

	#[DataProvider( 'connected_folder_checks' )]
	public function test_connecting_an_installed_package_checks_the_folder_its_source_installs_as( string $type, string $slug, string $subdirectory, ?string $source, string $identifier ): void {
		$plugins   = new OperationPluginRepository( $this->plugin( 'plugin' === $type ? $identifier : 'example/example.php' ) );
		$themes    = new OperationThemeRepository( new OperationTheme( 'theme' === $type ? $identifier : 'example' ) );
		$service   = $this->service( $plugins, $themes, new OperationCoordinator() );
		$operation = $this->connect_operation(
			'install-' . $type,
			array(
				'package_slug' => $slug,
				'subdirectory' => $subdirectory,
			),
			$identifier
		);

		if ( null === $source ) {
			self::assertSame( 'linked', $service->execute( $operation )['status'] );
			return;
		}

		$folder  = explode( '/', $identifier )[0];
		$failure = self::assert_throws( PackageFolderMismatch::class, static fn (): array => $service->execute( $operation ), 'A mismatched folder must be refused.' );
		self::assertSame( array( $folder, $source, '' === $subdirectory ? $slug : basename( $subdirectory ) ), array( $failure->folder, $failure->source, $failure->slug ) );
		self::assertNull( 'plugin' === $type ? $plugins->stored : $themes->stored );
	}

	#[TestWith( array( 'plugin', 'This plugin is in the folder example, but plugins/forms-v2 would install as forms-v2.' ), 'plugin' )]
	#[TestWith( array( 'theme', 'This theme is in the folder example, but plugins/forms-v2 would install as forms-v2.' ), 'theme' )]
	public function test_a_folder_mismatch_shows_its_sentence_for_a_plugin_and_for_a_theme( string $type, string $sentence ): void {
		$dashboard = $this->dashboard( $this->coordinator( new PackageFolderMismatch( 'example', 'plugins/forms-v2', 'forms-v2' ) ) );
		$action    = 'install-' . $type;

		self::assertFalse( $dashboard->post_package_operation( $action, $this->input( $action, array( 'subdirectory' => 'plugins/forms-v2' ) ) ), $type );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'], $type );
		self::assertCount( 1, $dashboard->messages, $type );
		self::assertSame( $sentence, $dashboard->messages[0]['message'], $type );
		self::assertSame( 'package_install_failed', $dashboard->messages[0]['feedback'], $type );
	}

	/** @return iterable<string, array{string, string, string, ?string}> */
	public static function connecting_by_name_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield $type . ' lower-case installed folder' => array( $type, 'myplugin', 'MyPlugin', 'myplugin' );
			yield $type . ' exact-case installed folder' => array( $type, 'MyPlugin', 'MyPlugin', 'MyPlugin' );
			yield $type . ' mixed-case installed folder' => array( $type, 'tnyGmaps', 'tnyGmaps', 'tnyGmaps' );
			yield $type . ' unmatched installed folder' => array( $type, 'other-name', 'MyPlugin', null );
		}
	}

	#[DataProvider( 'connecting_by_name_cases' )]
	public function test_connecting_by_name_finds_the_lower_case_folder_its_source_installs_as( string $type, string $installed, string $source, ?string $found ): void {
		// Connecting by name applies installed_folder_matches(): the source name exactly, else its lower-case new-install form.
		$plugins             = new OperationPluginRepository( $this->plugin( $installed . '/' . $installed . '.php' ) );
		$themes              = new OperationThemeRepository( new OperationTheme( $installed ) );
		$plugins->exact_slug = true;
		$themes->exact_slug  = true;
		$service             = $this->service( $plugins, $themes, new OperationCoordinator() );
		$repository          = 'plugin' === $type ? $plugins : $themes;
		$operation           = $this->connect_operation( 'install-' . $type, array( 'package_slug' => $source ) );

		if ( null === $found ) {
			self::assert_throws( 'plugin' === $type ? PluginNotFound::class : ThemeNotFound::class, static fn (): array => $service->execute( $operation ), $type . ' ' . $installed );
			self::assertNull( $repository->stored, $type . ' ' . $installed );
			return;
		}

		self::assertSame( 'linked', $service->execute( $operation )['status'], $type . ' ' . $installed );
		self::assertSame( $found, $repository->requested_slug, $type . ' ' . $installed );
	}

	public function test_actual_install_and_update_use_only_the_coordinator(): void {
		$coordinator = new OperationCoordinator();
		$service     = $this->service_for_plugin( coordinator: $coordinator );

		foreach ( array( 'install-plugin', 'install-theme', 'update-plugin', 'update-theme' ) as $action ) {
			$result = $service->execute( $this->operation( $action ) );
			self::assertSame( array( 'succeeded', 'deployed', str_repeat( 'a', 32 ) ), array( $result['status'], $result['outcome_code'] ?? null, $result['correlation_id'] ?? null ) );
			self::assertInstanceOf( Package::class, $result['package'] ?? null );
		}
		self::assertSame( 4, $coordinator->calls );
	}

	public function test_connect_replaces_unmanaged_packages_and_refuses_already_managed_or_mismatched_targets(): void {
		$coordinator = new OperationCoordinator();
		$plugins     = new OperationPluginRepository( $this->plugin() );
		$result      = $this->service_for_plugin( $plugins, $coordinator )->connect( $this->operation( 'install-plugin' ), 'example/example.php', static fn (): bool => true );
		self::assertSame( array( 'succeeded', 'example/example.php', 1, $plugins->package ), array( $result['status'], $coordinator->connected, $coordinator->calls, $result['package'] ?? null ) );

		$managed_coordinator        = new OperationCoordinator();
		$managed                    = new OperationPluginRepository( $this->plugin( 'example/example.php', 'R_other' ) );
		$managed->management_record = true;
		$refused                    = $this->service_for_plugin( $managed, $managed_coordinator )->connect( $this->operation( 'install-plugin' ), 'example/example.php', static fn (): bool => true );
		self::assertSame( array( 0, 'failed', 'package_already_exists' ), array( $managed_coordinator->calls, $refused['status'], $refused['outcome_code'] ?? null ) );

		$service   = $this->service_for_plugin();
		$operation = $this->connect_operation( 'install-plugin', link_identifier: 'example/example.php' );
		self::assert_throws( RuntimeException::class, static fn (): array => $service->connect( $operation, 'other/other.php', static fn (): bool => true ), 'Mismatched connect identifier must refuse.', 'The connect operation is invalid.' );
	}

	public function test_connect_refuses_plugin_identifiers_unsupported_by_safe_identifier_policy_before_admission(): void {
		$coordinator = new OperationCoordinator();
		$service     = $this->service_for_plugin( coordinator: $coordinator );
		$message     = "This plugin filename is not supported by Booster's safe-identifier policy and cannot be connected.";

		foreach ( array( 'my-plugin/a&b.php', 'my-plugin/m%20ain.php' ) as $identifier ) {
			foreach ( array(
				'replace' => $this->operation( 'install-plugin' ),
				'link'    => $this->connect_operation( 'install-plugin', array( 'deployment_policy' => 'disabled' ), $identifier ),
			) as $mode => $operation ) {
				self::assert_throws( RuntimeException::class, static fn (): array => $service->connect( $operation, $identifier, static fn (): bool => true ), $mode . ': ' . $identifier, $message );
			}
		}

		self::assertSame( 0, $coordinator->calls );
	}

	public function test_already_managed_install_is_reported_as_already_managed(): void {
		$result = $this->service_for_plugin( coordinator: $this->coordinator( result: self::operation_result( 'succeeded', 'already_managed' ) ) )
			->execute( $this->operation( 'install-plugin' ) );

		self::assertSame( array( 'already-managed', 'already_managed' ), array( $result['status'], $result['outcome_code'] ?? null ) );
		self::assertInstanceOf( Package::class, $result['package'] ?? null );
	}

	public function test_linking_the_installed_booster_plugin_is_rejected_before_storage_while_similar_names_link(): void {
		$booster_plugins = new OperationPluginRepository( $this->plugin( 'ran-booster/ran-booster.php' ) );
		$booster_service = $this->service_for_plugin( $booster_plugins );
		$booster_op      = $this->connect_operation( 'install-plugin', array( 'package_slug' => 'ran-booster' ) );
		$failure         = self::assert_throws( RuntimeException::class, static fn (): array => $booster_service->execute( $booster_op ), 'Linking Booster itself must be refused before storage.' );
		self::assertStringContainsString( 'cannot manage its own plugin files', $failure->getMessage() );
		self::assertNull( $booster_plugins->stored );

		$extra         = $this->plugin( 'ran-booster-extra/ran-booster.php' );
		$extra_plugins = new OperationPluginRepository( $extra );
		$result        = $this->service_for_plugin( $extra_plugins )->execute( $this->connect_operation( 'install-plugin', array( 'package_slug' => 'ran-booster-extra' ) ) );
		self::assertSame( 'linked', $result['status'] );
		self::assertSame( $extra, $extra_plugins->stored );
	}

	public function test_typed_for_package_install_uses_explicit_adopt_flag(): void {
		$install = self::typed_install( repository: "owner\\team/repo'name", repository_id: "opaque\\id'42", credential_id: 'deploy-profile', slug: 'Example', adopt: false, identifier: null, selected_commit: str_repeat( 'a', 40 ), expected_identifier: 'example/example.php' );
		self::assertSame(
			array( false, true, null, 'example', "opaque\\id'42", "owner\\team/repo'name", false ),
			array( $install->connect_existing, $install->is_deployment(), $install->identifier, $install->package_slug, $install->provider_repository_id, $install->repository, $install->is_private )
		);

		$adopt = self::typed_install( repository: 'owner/Example', slug: 'Example', identifier: 'Example/example.php' );
		self::assertSame(
			array( true, false, 'Example/example.php', 'Example' ),
			array( $adopt->connect_existing, $adopt->is_deployment(), $adopt->identifier, $adopt->package_slug )
		);
	}

	#[TestWith( array( 'R_1', false, null, null ), 'identifier without adopt' )]
	#[TestWith( array( 'R_1', true, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', null ), 'selected commit with adopt' )]
	#[TestWith( array( 'R_1', true, null, 'example/example.php' ), 'expected identifier with adopt' )]
	#[TestWith( array( "R_1\nbad", true, null, null ), 'control character in repository ID' )]
	public function test_typed_for_package_install_enforces_invariants( string $repository_id, bool $adopt, ?string $selected_commit, ?string $expected_identifier ): void {
		$failure = self::assert_throws(
			InvalidArgumentException::class,
			static fn (): PackageOperation => self::typed_install( repository_id: $repository_id, adopt: $adopt, selected_commit: $selected_commit, expected_identifier: $expected_identifier ),
			'Expected invalid typed operation to refuse.'
		);
		self::assertNotSame( '', $failure->getMessage() );
	}

	#[TestWith( array( 'R_example' ) )]
	#[TestWith( array( "opaque\\id'42" ) )]
	#[TestWith( array( "opaque\\\\id'42" ) )]
	#[TestWith( array( '565105478' ) )]
	#[TestWith( array( '{123e4567-e89b-12d3-a456-426614174000}' ) )]
	#[TestWith( array( 'opaque<1>id' ) )]
	#[TestWith( array( "<repo>\\id'42\"  v2" ) )]
	public function test_admin_and_transporter_adoption_produce_identical_identity_and_preserve_opaque_repository_ids( string $repository_id ): void {
		$adopted  = $this->adopt_via_admin_and_transporter( $repository_id );
		$identity = static fn ( Plugin $package ): array => array(
			$package->get_identifier(),
			$package->get_provider_code(),
			$package->get_provider_repository_id(),
			(string) $package->get_repository(),
			$package->get_branch(),
			$package->get_subdirectory(),
			$package->get_credential_id(),
			$package->is_private(),
			$package->get_deployment_policy(),
			$package->get_source(),
		);
		self::assertSame( $identity( $adopted['admin'] ), $identity( $adopted['transporter'] ), $repository_id );
		self::assertSame(
			array( $repository_id, $repository_id, $repository_id, $repository_id ),
			array( $adopted['admin_operation']->provider_repository_id, $adopted['transporter_operation']->provider_repository_id, $adopted['admin']->get_provider_repository_id(), $adopted['transporter']->get_provider_repository_id() ),
			$repository_id
		);

		$edit_operation = $this->operation(
			'edit-plugin',
			array(
				'provider_repository_id'          => $repository_id,
				'expected_provider_repository_id' => $repository_id,
				'expected_adoption_token'         => 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111',
			)
		);
		self::assertSame( array( $repository_id, $repository_id, true ), array( $edit_operation->provider_repository_id, $edit_operation->expected_package['provider_repository_id'] ?? null, $edit_operation->has_expected_package() ), $repository_id );
	}

	public function test_edit_operation_strips_control_characters_from_provider_repository_id(): void {
		self::assertSame( "opaque\\id'42", $this->operation( 'edit-plugin', array( 'provider_repository_id' => "opaque\\id\x00\n'42" ) )->provider_repository_id );
		self::assertNull( $this->operation( 'edit-plugin', array( 'provider_repository_id' => "\x00\x1F" ) )->provider_repository_id );
	}

	public function test_shared_adoption_records_package_aware_activity_for_branch_and_release_targets(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$theme                                   = new OperationTheme( 'example' );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example-theme', 'R_example', 'main' ) );
		$service   = $this->service( new OperationPluginRepository( $this->plugin() ), new OperationThemeRepository( $theme ), new OperationCoordinator(), source_database: new RepositorySourceGuardDatabase(), activity: new ActivityStore( $connection ) );
		$plugin_op = self::typed_install();
		$theme_op  = self::typed_install( type: 'theme', repository: 'owner/example-theme', identifier: 'example' );

		foreach ( array(
			$service->execute( $plugin_op ),
			$service->execute( $theme_op ),
			$service->adopt_release( $plugin_op, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true ),
			$service->adopt_release( $theme_op, new ManagedReleaseConfiguration( 'example', 'style.css' ), static fn (): bool => true ),
		) as $result ) {
			self::assertSame( 'linked', $result['status'] );
		}

		self::assertCount( 4, $connection->inserted );
		self::assertSame( array( 'plugin', 'theme', 'plugin', 'theme' ), array_column( $connection->inserted, 'subject_type' ) );
		self::assertSame( array( 'example/example.php', 'example', 'example/example.php', 'example' ), array_column( $connection->inserted, 'subject_identity' ) );
		self::assertSame( array_fill( 0, 4, 'package.adopt' ), array_column( $connection->inserted, 'operation' ) );
		self::assertSame( array_fill( 0, 4, 'core' ), array_column( $connection->inserted, 'provenance' ) );
		self::assertSame( array_fill( 0, 4, 'gh' ), array_column( $connection->inserted, 'provider' ) );
		foreach ( $connection->inserted as $row ) {
			self::assertNotNull( $row['adoption_token'] );
		}
		$completions = self::activity_completions( $connection );
		self::assertCount( 4, $completions );
		foreach ( $completions as $completion ) {
			self::assertSame( array( 'succeeded', 'package_adopted' ), array_slice( $completion['args'], 0, 2 ) );
		}
	}

	public function test_shared_adoption_records_already_managed_rejection_unconfirmed_and_isolates_store_failure(): void {
		$lock                    = new OperationUpdaterLock();
		$inner                   = new InMemoryActivityConnection();
		$lock_released_at_insert = array();
		/** @var list<array<string, mixed>> $heard */
		$heard                                   = array();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};

		$plugins                  = new OperationPluginRepository( $this->plugin() );
		$plugins->adoption_result = PackageMutationResult::conflict( PackageStorageOperation::INSERT, 'ran_booster_storage_adoption_conflict', 'Already managed.' );
		$service                  = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator(), $lock, activity: new ActivityStore( $this->lock_observing_activity_connection( $inner, $lock, $lock_released_at_insert ) ) );
		$operation                = self::typed_install();
		$mismatch                 = self::typed_install( repository: 'owner/other', repository_id: 'R_other', slug: 'other-slug' );

		self::assertSame( 'already-managed', $service->execute( $operation )['status'] );
		self::assert_throws( PackageFolderMismatch::class, static fn (): array => $service->execute( $mismatch ), 'Mismatched adoption folder must reject.' );

		// Lock release failure MUST suppress Activity recording (never write while the updater lock may still be held).
		$expect_lock_failure      = static function ( callable $run, string $context ) use ( $inner ): RuntimeException {
			$caught = self::assert_throws( RuntimeException::class, $run, $context, 'The package operation lock could not be released.' );
			self::assertCount( 2, $inner->rows, $context );
			return $caught;
		};
		$plugins->adoption_result = null;
		$lock->releasable         = false;
		$expect_lock_failure( static fn (): array => $service->execute( $operation ), 'lock release false' );
		self::assertInstanceOf( PackageFolderMismatch::class, $expect_lock_failure( static fn (): array => $service->execute( $mismatch ), 'operation and lock release fail' )->getPrevious() );

		$lock->releasable      = true;
		$lock->release_failure = new RuntimeException( 'Lock storage unavailable.' );
		self::assertSame( $lock->release_failure, $expect_lock_failure( static fn (): array => $service->execute( $operation ), 'lock release throws' )->getPrevious() );
		$lock->release_failure = null;

		$lock->releasable = false;
		self::assertSame( 'uncertain', $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true )['status'] );
		self::assertCount( 2, $inner->rows );

		// Post-write readback failure AFTER confirmed lock release records adoption.unconfirmed.
		$lock->releasable   = true;
		$plugins->unmanaged = true;
		self::assert_throws( PluginNotFound::class, static fn (): array => $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true ), 'Post-write readback failure must propagate PluginNotFound.' );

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
	}

	/** @param array<string, mixed> $overrides */
	private function operation( string $action, array $overrides = array() ): PackageOperation {
		return PackageOperation::from_input( $action, $this->input( $action, $overrides ) );
	}

	/** @param array<string, mixed> $overrides */
	private function connect_operation( string $action, array $overrides = array(), ?string $link_identifier = null ): PackageOperation {
		return PackageOperation::from_input( $action, $this->input( $action, $overrides ), true, $link_identifier );
	}

	private function release_adoption_operation( string $type = 'plugin' ): PackageOperation {
		return $this->connect_operation( 'install-' . $type, array( 'deployment_policy' => 'disabled' ), 'plugin' === $type ? 'example/example.php' : 'example' );
	}

	private static function typed_install( string $type = 'plugin', string $repository = 'owner/example', string $repository_id = 'R_example', ?string $credential_id = null, bool $is_private = false, string $slug = 'example', ?string $subdirectory = null, bool $adopt = true, ?string $identifier = 'example/example.php', ?string $selected_commit = null, ?string $expected_identifier = null ): PackageOperation {
		return PackageOperation::for_package_install( $type, 'gh', $repository, 'main', $repository_id, 'resolved', $credential_id, $is_private, DeploymentPolicy::DISABLED, $slug, $subdirectory, $adopt, $identifier, $selected_commit, $expected_identifier );
	}

	/** @return array{admin: Plugin, transporter: Plugin, admin_operation: PackageOperation, transporter_operation: PackageOperation} */
	private function adopt_via_admin_and_transporter( string $repository_id ): array {
		// Unmanaged installed plugin fixture (no repository or adoption token).
		$admin_plugin          = $this->installed_plugin();
		$admin_operation       = $this->connect_operation(
			'install-plugin',
			array(
				'provider_repository_id' => $repository_id,
				'credential_id'          => 'deploy-profile',
				'private'                => '1',
				'deployment_policy'      => DeploymentPolicy::DISABLED->value,
				'subdirectory'           => 'packages/example',
			),
			'example/example.php'
		);
		$transporter_operation = self::typed_install( repository_id: $repository_id, credential_id: 'deploy-profile', is_private: true, subdirectory: 'packages/example' );
		$admin_result          = $this->service_for_plugin( new OperationPluginRepository( $admin_plugin ) )->execute( $admin_operation );
		$transporter_result    = $this->service_for_plugin( new OperationPluginRepository( clone $admin_plugin ) )->execute( $transporter_operation );

		self::assertSame( array( 'linked', 'linked' ), array( $admin_result['status'], $transporter_result['status'] ), $repository_id );
		self::assertInstanceOf( Plugin::class, $admin_result['package'] ?? null );
		self::assertInstanceOf( Plugin::class, $transporter_result['package'] ?? null );

		return array(
			'admin'                 => $admin_result['package'],
			'transporter'           => $transporter_result['package'],
			'admin_operation'       => $admin_operation,
			'transporter_operation' => $transporter_operation,
		);
	}

	/** @return list<array{sql: string, args: list<mixed>}> */
	private static function activity_completions( ActivityConnection $connection ): array {
		return array_values( array_filter( $connection->prepared, static fn ( array $prepared ): bool => str_contains( $prepared['sql'], 'SET status = %s' ) ) );
	}

	/** @param list<bool> $lock_released_at_insert */
	private function lock_observing_activity_connection( InMemoryActivityConnection $inner, OperationUpdaterLock $lock, array &$lock_released_at_insert ): \wpdb {
		return new class( $inner, $lock, $lock_released_at_insert ) extends \wpdb {
			/** @param list<bool> $lock_released_at_insert */
			public function __construct( private InMemoryActivityConnection $inner, private OperationUpdaterLock $lock, public array &$lock_released_at_insert ) {}
			/** @param mixed ...$arguments */
			public function prepare( $query, ...$arguments ): string {
				return $this->inner->prepare( (string) $query, ...$arguments );
			}
			public function get_results( $query = null, $output = 'OBJECT' ): mixed {
				return $this->inner->get_results( $query, $output );
			}
			/** @return int|false */
			public function query( $query ) {
				return $this->inner->query( (string) $query );
			}
			public function insert( $table, $data, $format = null ): int|false {
				$counts                          = array_count_values( $this->lock->events );
				$this->lock_released_at_insert[] = ( $counts['acquire'] ?? 0 ) === ( $counts['release:fixture-lock'] ?? 0 );
				return $this->inner->insert( $table, $data, $format );
			}
		};
	}
}
