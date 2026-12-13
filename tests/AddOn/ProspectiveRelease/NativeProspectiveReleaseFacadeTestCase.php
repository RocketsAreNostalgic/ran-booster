<?php
/**
 * Shared test harness for NativeProspectiveReleaseFacade and ProspectiveReleaseCandidateReader suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

require_once dirname( __DIR__, 2 ) . '/Support/WPError.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/ran-booster-release-capability-provider/src/Providers.php';
require_once dirname( __DIR__, 2 ) . '/Support/PackageInstalledActionRecorder.php';
require_once dirname( __DIR__, 2 ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RuntimeException;

/**
 * Provides WordPress test stubs, log capture lifecycle, and shared prospective release facade builders.
 */
abstract class NativeProspectiveReleaseFacadeTestCase extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog {
		start_log_capture as protected;
		captured_log_lines as protected;
		stop_log_capture as protected;
	}

	protected const FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	protected ?string $artifact_path                                 = null;
	protected ?ProspectiveRepositoryReleaseArtifact $acquisition     = null;
	protected ?ProspectiveSourceGuardDatabase $source_guard_database = null;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		ProspectiveRepositoryProvider::$resolve_calls     = 0;
		ProspectiveRepositoryProvider::$listing_calls     = 0;
		ProspectiveRepositoryProvider::$inspection_calls  = 0;
		ProspectiveRepositoryProvider::$acquisition_calls = 0;
		ProspectiveRepositoryProvider::$metadata_calls    = 0;
		ProspectiveRepositoryProvider::$on_inspect        = null;
		ProspectiveRepositoryProvider::$inspect_by_type   = null;
		ProspectiveRepositoryProvider::$inspection_input  = array();
		ProspectiveRepositoryProvider::$acquisition_input = array();
		ProspectiveRepositoryProvider::$acquisition       = null;
		$this->source_guard_database                      = null;
		$this->start_log_capture();

		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		ProspectiveRepositoryProvider::$acquisition = null;
		if ( null !== $this->artifact_path && file_exists( $this->artifact_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			unlink( $this->artifact_path );
		}
		$this->artifact_path = null;
		$this->acquisition   = null;
		unset( $GLOBALS['ran_booster_prospective_options'] );
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		Recorder::reset();
	}

	/** A theme repository whose target appears once the executor runs, counting release adoptions. */
	protected function themes_installed_by( ProspectiveExecutor $executor, int &$adoptions ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$theme  = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example' );
		$theme->method( 'get_version' )->willReturn( '1.2.3' );
		$themes->method( 'is_installed' )->willReturnCallback( static fn (): bool => $executor->install_calls > 0 );
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
		$themes->method( 'adopt_release' )->willReturnCallback(
			static function () use ( &$adoptions ): PackageMutationResult {
				++$adoptions;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		return $themes;
	}

	protected function ready_acquisition(): ProspectiveRepositoryReleaseArtifact {
		if ( ! $this->acquisition instanceof ProspectiveRepositoryReleaseArtifact ) {
			throw new RuntimeException( 'Expected a prepared release artifact fixture.' );
		}

		return $this->acquisition;
	}

	protected function set_ready_release( string $main_file = 'example.php', string $root = 'example', string $version = '1.2.3' ): void {
		$artifact_path = tempnam( sys_get_temp_dir(), 'ran-booster-prospective-' );
		if ( false === $artifact_path ) {
			throw new RuntimeException( 'The test release artifact could not be created.' );
		}
		$this->artifact_path = $artifact_path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary artifact.
		file_put_contents( $this->artifact_path, 'verified-release-archive' );
		$this->acquisition                          = new ProspectiveRepositoryReleaseArtifact(
			$this->artifact_path,
			$version,
			str_repeat( 'a', 40 ),
			$root,
			$main_file
		);
		ProspectiveRepositoryProvider::$acquisition = $this->acquisition;
	}

	/** @param RepositoryProvider|iterable<RepositoryProvider>|null $provider */
	protected function facade(
		ProspectivePluginRepository $plugins,
		ProspectiveExecutor $executor,
		int $user_id = 7,
		?ProspectiveUpdaterLock $updater_lock = null,
		RepositoryProvider|iterable|null $provider = null,
		?RepositorySourceGuard $source_guard = null,
		?ThemeRepository $themes = null,
		?\Closure $verify_nonce = null,
		?\Closure $unresolved_attempt = null,
		?\Closure $destination_exists = null,
		bool $attempt_check = true,
		?\Closure $connect_facts = null,
		?\Closure $update_record = null,
		?string $maintenance_path = null,
		?ActivityStore $activity = null,
		bool $use_default_destination_probe = false
	): NativeProspectiveReleaseFacade {
		$providers         = null === $provider
			? array( new ProspectiveRepositoryProvider() )
			: ( $provider instanceof RepositoryProvider ? array( $provider ) : $provider );
		$registry          = new ProviderRegistry( $providers );
		$resolver          = new PackageRepositoryRequestResolver( $registry );
		$executor->plugins = $plugins;
		$source_guard    ??= $this->source_guard();

		return new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$themes ?? new ProspectiveThemeRepository(),
			$updater_lock ?? new ProspectiveUpdaterLock(),
			$registry,
			static fn ( string $type ): bool => in_array( $type, array( 'plugin', 'theme' ), true ),
			$verify_nonce ?? static fn ( string $nonce, string $action ): bool => 'valid-nonce' === $nonce
					&& str_starts_with( $action, 'ran-booster-prospective-release-' ),
			static fn (): int => $user_id,
			$source_guard,
			$attempt_check ? ( $unresolved_attempt ?? static fn (): bool => false ) : null,
			$use_default_destination_probe ? null : ( $destination_exists ?? static fn (): bool => false ),
			$connect_facts,
			$update_record,
			$maintenance_path,
			$activity
		);
	}

	protected function source_guard(): RepositorySourceGuard {
		$this->source_guard_database ??= new ProspectiveSourceGuardDatabase();

		return new RepositorySourceGuard( $this->source_guard_database, $this->createStub( Database::class ) );
	}

	/** @return array<string, string> */
	protected function repository_request( string $branch = 'main' ): array {
		return array(
			'provider'      => 'gh',
			'repository'    => 'owner/example',
			'credential_id' => '',
			'branch'        => $branch,
		);
	}
}
