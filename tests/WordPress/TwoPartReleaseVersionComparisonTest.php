<?php
/**
 * Regression tests for semantic ReleaseVersion comparison with two-part installed headers (#1824).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;

/** Verifies semantic two-part installed header comparison across prospective installs and native registrar announcements. */
final class TwoPartReleaseVersionComparisonTest extends ManagedReleaseRuntimeTestCase {

	private const FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var list<TestReleaseArtifactCustody> */
	private array $custodies = array();

	private int $install_calls       = 0;
	private int $update_calls        = 0;
	private int $adoption_calls      = 0;
	private ?Plugin $adopted_package = null;
	private bool $plugin_installed   = false;
	private string $plugin_version   = '1.2';

	#[Before]
	protected function set_up_two_part_state(): void {
		$this->repository_rows = array();
		$this->reset_harness_state();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
	}

	#[After]
	protected function tear_down_two_part_state(): void {
		foreach ( $this->custodies as $custody ) {
			$custody->discard();
		}
		$this->custodies = array();
	}

	/** @return array<string, array{string, ?DeploymentPolicy}> */
	public static function fresh_install_two_part_cases(): array {
		return array(
			'new release install'      => array( 'install', null ),
			'one-shot release install' => array( 'one_shot', null ),
			'blueprint release apply'  => array( 'blueprint', DeploymentPolicy::DISABLED ),
		);
	}

	#[DataProvider( 'fresh_install_two_part_cases' )]
	public function test_fresh_release_install_flows_adopt_two_part_installed_header(
		string $flow,
		?DeploymentPolicy $expected_policy
	): void {
		$facade = $this->prospective_harness();
		$result = match ( $flow ) {
			'install'   => $facade->install( 'plugin', self::repo_request(), '42', 'v1.2', self::FINGERPRINT, 'stable' ),
			'one_shot'  => $facade->install_one_shot( 'plugin', self::repo_request(), '42', 'v1.2', 'stable' ),
			'blueprint' => $this->install_blueprint( $facade ),
			default     => self::fail( 'Unknown install flow: ' . $flow ),
		};

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( self::NATIVE_PLUGIN, $result->data()['identifier'] ?? null );
		self::assertSame( '1.2.0', $result->data()['version'] ?? null );
		self::assertSame( 1, $this->install_calls );
		self::assertSame( 1, $this->adoption_calls );
		self::assertSame( PackageSource::RELEASE_ASSET, $this->adopted_package?->get_source() );
		if ( null !== $expected_policy ) {
			self::assertSame( $expected_policy, $this->adopted_package->get_deployment_policy() );
		}
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2', Recorder::fired()[0]['release_tag'] ?? null );
	}

	/** @return array<string, array{string, string}> */
	public static function connect_two_part_cases(): array {
		return array(
			'upgrade from two-part 1.0 to two-part 1.2' => array( '1.0', '1.2' ),
			'reinstall same two-part 1.2 header'        => array( '1.2', '1.2' ),
		);
	}

	#[DataProvider( 'connect_two_part_cases' )]
	public function test_connect_installed_copy_adopts_two_part_installed_header(
		string $prior_installed_version,
		string $updated_installed_version
	): void {
		$facade = $this->prospective_harness( $prior_installed_version, '1.2.0', true, $updated_installed_version, $prior_installed_version );
		$result = $this->install_connected( $facade, false );

		self::assertTrue( $result->successful() );
		self::assertSame( 'connected', $result->code() );
		self::assertSame( self::NATIVE_PLUGIN, $result->data()['identifier'] ?? null );
		self::assertSame( '1.2.0', $result->data()['version'] ?? null );
		self::assertSame( 1, $this->update_calls );
		self::assertSame( 1, $this->adoption_calls );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2', Recorder::fired()[0]['release_tag'] ?? null );
	}

	/** @return array<string, array{string, string}> */
	public static function fail_closed_version_mismatch_cases(): array {
		return array(
			'different patch version'      => array( '1.2.0', '1.2.1' ),
			'different minor version'      => array( '1.2.0', '1.3' ),
			'prerelease instead of stable' => array( '1.2.0', '1.2.0-beta.1' ),
			'empty installed header'       => array( '1.2.0', '' ),
			'invalid installed header'     => array( '1.2.0', 'invalid' ),
			'tag-prefixed header'          => array( '1.2.0', 'v1.2' ),
			'whitespace-padded header'     => array( '1.2.0', ' 1.2 ' ),
			'identical invalid versions'   => array( 'invalid', 'invalid' ),
		);
	}

	#[DataProvider( 'fail_closed_version_mismatch_cases' )]
	public function test_new_install_and_blueprint_apply_fail_closed_on_mismatched_or_invalid_headers(
		string $release_version,
		string $installed_version
	): void {
		$install = $this->prospective_harness( $installed_version, $release_version )
			->install( 'plugin', self::repo_request(), '42', 'v1.2', self::FINGERPRINT, 'stable' );
		$this->assert_failed_unmanaged( $install, $installed_version );

		$blueprint = $this->install_blueprint( $this->prospective_harness( $installed_version, $release_version ) );
		$this->assert_failed_unmanaged( $blueprint, $installed_version );
	}

	#[DataProvider( 'fail_closed_version_mismatch_cases' )]
	public function test_connect_installed_copy_fails_closed_on_mismatched_or_invalid_headers(
		string $release_version,
		string $installed_version
	): void {
		$facade = $this->prospective_harness( '1.0', $release_version, true, $installed_version, '1.0' );
		$this->assert_failed_unmanaged( $this->install_connected( $facade, true ), $installed_version );
	}

	/** @return array<string, array{string, string, ?string, ?string}> */
	public static function registrar_release_tag_cases(): array {
		return array(
			'normalized offer 1.2.0 matches two-part installed header 1.2' => array( '1.2.0', '1.2', '1.2', 'v1.2' ),
			'two-part offer 1.2 matches normalized installed header 1.2.0' => array( '1.2', '1.2.0', '1.2.0', 'v1.2' ),
			'different patch version'  => array( '1.2.0', '1.2.1', '1.2.1', null ),
			'different minor version'  => array( '1.2.0', '1.3', '1.3', null ),
			'invalid installed header' => array( '1.2.0', 'invalid', 'invalid', null ),
			'empty installed header'   => array( '1.2.0', '', null, null ),
			'tag-prefixed header'      => array( '1.2.0', 'v1.2', 'v1.2', null ),
		);
	}

	#[DataProvider( 'registrar_release_tag_cases' )]
	public function test_registrar_release_tag_announcement_follows_semantic_header_equality(
		string $offer_header_version,
		string $installed_header_version,
		?string $expected_announced_version,
		?string $expected_release_tag
	): void {
		$installed                = new \ArrayObject( array( 'version' => '1.0' ) );
		[ $registrar, , $facade ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ),
			installed: $installed
		);
		$facade->replace_diagnostics(
			array(
				'candidate_validation' => array(
					'code'                   => 'release_identity_verified',
					'release_tag'            => 'v1.2',
					'release_version'        => '1.2.0',
					'package_header_version' => $offer_header_version,
				),
			)
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = $installed_header_version;
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertCount( 1, Recorder::fired() );
		self::assertSame( $expected_announced_version, Recorder::fired()[0]['version'] ?? null );
		self::assertSame( '1.0', Recorder::fired()[0]['previous_version'] ?? null );
		self::assertArrayHasKey( 'release_tag', Recorder::fired()[0] );
		self::assertSame( $expected_release_tag, Recorder::fired()[0]['release_tag'] );
	}

	private static function repo_id(): string {
		return 'test:' . hash( 'sha256', 'owner/example' );
	}

	/** @return array<string, string> */
	private static function repo_request(): array {
		return array(
			'provider'               => 'gh',
			'repository'             => 'owner/example',
			'provider_repository_id' => self::repo_id(),
		);
	}

	private function reset_harness_state( bool $installed = false, string $installed_version = '1.2' ): void {
		$this->install_calls    = 0;
		$this->update_calls     = 0;
		$this->adoption_calls   = 0;
		$this->adopted_package  = null;
		$this->plugin_installed = $installed;
		$this->plugin_version   = $installed_version;
	}

	private function assert_failed_unmanaged( ProspectiveReleaseResult $result, string $expected_version ): void {
		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( $expected_version, $result->data()['version'] ?? null );
		self::assertSame( 0, $this->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	private function install_blueprint( NativeProspectiveReleaseFacade $facade ): ProspectiveReleaseResult {
		return $facade->install_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2', self::FINGERPRINT, 'stable', null, self::repo_id(), self::NATIVE_PLUGIN, DeploymentPolicy::DISABLED );
	}

	private function install_connected( NativeProspectiveReleaseFacade $facade, bool $allow_downgrade ): ProspectiveReleaseResult {
		return $facade->install( 'plugin', self::repo_request(), '42', 'v1.2', self::FINGERPRINT, 'stable', self::NATIVE_PLUGIN, DeploymentPolicy::MANUAL, true, $allow_downgrade, true );
	}

	/** Build a prospective release facade backed by lightweight in-memory plugin, executor, and artifact doubles. */
	private function prospective_harness(
		string $installed_version = '1.2',
		string $release_version = '1.2.0',
		bool $installed = false,
		?string $updated_version = null,
		?string $connect_version = null
	): NativeProspectiveReleaseFacade {
		$this->reset_harness_state( $installed, $installed_version );

		$artifact_path = tempnam( sys_get_temp_dir(), 'ran-booster-two-part-' );
		if ( false === $artifact_path ) {
			throw new RuntimeException( 'The test release artifact could not be created.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary artifact.
		file_put_contents( $artifact_path, 'verified-release-archive' );
		$custody           = TestReleaseArtifactCustody::from_path( $artifact_path, str_repeat( 'a', 40 ), $release_version );
		$this->custodies[] = $custody;

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( fn (): bool => $this->plugin_installed );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
			fn ( string $file ): Plugin => Plugin::from_wp_array(
				$file,
				array(
					'Name'    => 'Example',
					'Version' => $this->plugin_version,
				)
			)
		);
		$plugins->method( 'adopt_release' )->willReturnCallback(
			function ( Plugin $plugin ): PackageMutationResult {
				++$this->adoption_calls;
				$this->adopted_package = $plugin;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);

		$on_install = function (): CorePackageExecutionResult {
			++$this->install_calls;
			$this->plugin_installed = true;
			return CorePackageExecutionResult::succeeded();
		};
		$on_update  = function () use ( $updated_version ): CorePackageExecutionResult {
			++$this->update_calls;
			$this->plugin_version = $updated_version ?? $this->plugin_version;
			return CorePackageExecutionResult::succeeded();
		};
		$executor   = $this->createStub( WordPressCorePackageExecutor::class );
		foreach ( array( 'install_plugin', 'install_theme' ) as $method ) {
			$executor->method( $method )->willReturnCallback( $on_install );
		}
		foreach ( array( 'update_plugin', 'update_theme' ) as $method ) {
			$executor->method( $method )->willReturnCallback( $on_update );
		}

		$registry     = $this->release_metadata_registry();
		$make_inspect = static fn ( string $release_id, string $tag_name ): RepositoryReleaseInspection => new RepositoryReleaseInspection( $release_id, $tag_name, $release_version, str_repeat( 'a', 40 ), 'example', 'example.php', self::FINGERPRINT );
		$envelope     = static fn ( string $code, mixed $value, string $cleanup ): array => array(
			'ok'             => true,
			'code'           => $code,
			'value'          => $value,
			'retry_after'    => null,
			'cleanup_status' => $cleanup,
			'rejections'     => null,
			'fault'          => null,
		);
		$bridge       = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag_name, string $channel, array $context ) use ( $make_inspect, $envelope ): array {
				unset( $provider_code, $target_type, $locator, $channel );
				return $envelope( 'release_inspected', FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $make_inspect( $release_id, $tag_name ) ), 'complete' );
			},
			acquire_override: static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag_name, string $channel, ?string $expected_fingerprint, array $context ) use ( $make_inspect, $envelope, $artifact_path, $custody ): array {
				unset( $provider_code, $target_type, $locator, $channel, $expected_fingerprint );
				return $envelope(
					'release_acquired',
					array(
						'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $make_inspect( $release_id, $tag_name ), null, $artifact_path ),
						'artifact'   => $custody,
					),
					'retained'
				);
			}
		) )->bridge();

		$lock             = new RuntimeUpdaterLock();
		$lock->token      = null;
		$lock->on_release = static function ( string $token ) use ( $lock ): void {
			if ( $lock->token === $token ) {
				$lock->token = null;
			}
		};

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$lock,
			$registry,
			static fn ( string $type ): bool => in_array( $type, array( 'plugin', 'theme' ), true ),
			static fn (): int => 7,
			$this->repository_guard(),
			static fn (): bool => false,
			static fn (): bool => false,
			null === $connect_version ? null : static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => $connect_version,
				'working_copy' => false,
			),
			static fn (): bool => false,
			release_bridge: $bridge
		);
	}
}
