<?php
/**
 * Shared test harness and fixture doubles for PackageStatusProjection and release readiness suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\Support;

require_once dirname( __DIR__, 2 ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/WPPluginDependencies.php';
require_once dirname( __DIR__, 2 ) . '/Support/WPError.php';
require_once dirname( __DIR__, 2 ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\{NativeProspectiveReleaseFacade, NativeReleaseTrackingFacade, ProspectiveReleaseResult, ReleaseTrackingEligibility, ReleaseTrackingPreflight, ReleaseTrackingResult, ReleaseTrackingStatus};
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\DeploymentPolicy;
use RAN\{AdoptionIdentity, ManagedRepository, Package, PackageSource, Plugin, Theme};
use RuntimeException;

abstract class PackageStatusProjectionTestCase extends TestCase {

	protected string $temp_dir = '';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->temp_dir = sys_get_temp_dir() . '/ran-booster-projection-test-' . bin2hex( random_bytes( 6 ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_bulk_active_plugins']              = array();
		$GLOBALS['ran_booster_repository_admin_capabilities']    = array();
		$GLOBALS['ran_booster_test_capabilities']                = array_fill_keys( array( 'manage_options', 'update_plugins', 'update_themes' ), true );
		$GLOBALS['ran_booster_recheck_deleted']                  = array();
		$GLOBALS['ran_booster_recheck_set']                      = array();
		$GLOBALS['ran_booster_recheck_transients']               = array();
		$GLOBALS['ran_booster_theme_parity_active_stylesheet']   = '';
		$GLOBALS['ran_booster_theme_parity_active_template']     = '';
		$_POST = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_multisite'], $GLOBALS['ran_booster_bulk_active_plugins'], $GLOBALS['ran_booster_repository_admin_capabilities'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_recheck_deleted'], $GLOBALS['ran_booster_recheck_set'], $GLOBALS['ran_booster_recheck_transients'], $GLOBALS['ran_booster_theme_parity_active_stylesheet'], $GLOBALS['ran_booster_theme_parity_active_template'] );
		$_POST = array();
		if ( '' !== $this->temp_dir && is_dir( $this->temp_dir ) ) {
			foreach ( (array) glob( $this->temp_dir . '/*' ) as $file ) {
				if ( is_file( (string) $file ) ) {
					unlink( (string) $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temp fixture cleanup.
				}
			}
			rmdir( $this->temp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Temp fixture cleanup.
		}
	}

	/** @return iterable<string, array{string}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	/**
	 * @param list<array<string, mixed>> $profiles
	 * @return array<string, mixed>
	 */
	protected function provider_row( bool $available, bool $deploy, bool $webhooks, array $profiles, string $default_credential_id = '' ): array {
		return array_combine(
			array( 'code', 'label', 'available', 'browse', 'deploy', 'webhooks', 'default_credential_id', 'credential_profiles', 'public_lookup' ),
			array( 'gh', 'GitHub', $available, true, $deploy, $webhooks, $default_credential_id, $profiles, null )
		);
	}

	/** @return array<string, mixed> */
	protected function cred_profile( string $id, string $label ): array {
		return array_combine( array( 'id', 'label', 'kind', 'kind_label', 'detail', 'source', 'configured' ), array( $id, $label, 'token', 'Token', '', 'sidecar', true ) );
	}

	protected function make_package( string $type, string $identifier, string $name, string $provider_code = 'gh', ?bool $is_private = false, string $credential_id = '', string $branch = 'main', string $subdirectory = '', PackageSource $source = PackageSource::BRANCH, int $source_revision = 1, string $version = '1.0.0' ): Package {
		$package = 'plugin' === $type
			? new ProjectionFixturePlugin( $identifier, $name, $version, null === $is_private )
			: new ProjectionFixtureTheme( $identifier, $name, $version, null === $is_private );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( $source, $source_revision );
		$package->set_repository( new ManagedRepository( $provider_code, 'owner/example', 'repo-' . $identifier, $branch, true === $is_private, '' === $credential_id ? null : $credential_id ) );
		$package->set_subdirectory( $subdirectory );
		$package->set_adoption_token( AdoptionIdentity::create( $provider_code, 'repo-' . $identifier ) );
		return $package;
	}

	protected function release_status( string $type, string $identifier, string $source = 'release_asset', string $channel = 'stable', int $revision = 3, bool $update_available = false, string $failure_code = '' ): ReleaseTrackingStatus {
		return new ReleaseTrackingStatus(
			$type,
			$identifier,
			$source,
			$revision,
			'repo-' . $identifier,
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ),
			new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example', $update_available ? '1.1.0' : '1.0.0', 'https://github.com/owner/example/releases/tag/v1.0.0' ),
			'example',
			'1.0.0',
			$update_available ? '1.1.0' : '1.0.0',
			$update_available,
			'2026-07-24T20:00:00+00:00',
			'',
			$failure_code,
			$channel
		);
	}

	protected function release_controls( StrictBatchReleaseTrackingFacade $facade ): ReleaseManagementControls {
		$prospective = $this->createStub( NativeProspectiveReleaseFacade::class );
		$prospective->method( 'nonce_action' )->willReturnCallback( static fn ( string $op, string $type, ?string $id = null, DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): string => 'prospective|' . $op . '|' . $type . '|' . ( $id ?? '' ) . '|' . $policy->value );
		return new ReleaseManagementControls( $facade, $prospective, static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'unavailable' ), null, null, static fn (): bool => false );
	}

	/**
	 * @param list<Package>                            $packages
	 * @param list<array<string, mixed>>               $package_providers
	 * @param array<string, mixed>                     $package_activity
	 * @param array<string, array<string, mixed>>      $package_extension_rows
	 * @param array<string, array<string, mixed>|null> $package_branch_check_evidence
	 */
	protected function render_index( PackagePagePresenter $package_view, array $packages, array $package_providers, array $package_activity, array $package_extension_rows, array $package_branch_check_evidence ): string {
		$messages = array();
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		unset( $package_view, $packages, $package_providers, $package_activity, $package_extension_rows, $package_branch_check_evidence, $messages );
		return $html;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused fixture beside base harness.
final class ProjectionFixturePlugin extends Plugin {
	public function __construct( string $file = '', string $name = 'Example Plugin', string $version = '1.0.0', private bool $unknown_privacy = false ) {
		$this->file    = $file;
		$this->name    = $name;
		$this->version = $version;
	}
	public function is_private(): ?bool {
		return $this->unknown_privacy ? null : parent::is_private(); }
	public function get_private(): ?bool {
		return $this->is_private(); }
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused fixture beside base harness.
final class ProjectionFixtureTheme extends Theme {
	public function __construct( string $stylesheet = '', string $name = 'Example Theme', string $version = '1.0.0', private bool $unknown_privacy = false ) {
		$this->stylesheet = $stylesheet;
		$this->name       = $name;
		$this->version    = $version;
	}
	public function is_private(): ?bool {
		return $this->unknown_privacy ? null : parent::is_private(); }
	public function get_private(): ?bool {
		return $this->is_private(); }
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused batching fixture beside base harness.
final class StrictBatchReleaseTrackingFacade extends NativeReleaseTrackingFacade {
	/** @var list<int> */
	public array $batch_sizes       = array();
	public int $single_status_reads = 0;

	/**
	 * @param array<string, ReleaseTrackingStatus> $statuses
	 * @param list<string>                         $throwing_identifiers
	 */
	public function __construct( private readonly array $statuses, private readonly array $throwing_identifiers = array() ) {}

	public function status( string $type, string $identifier ): ReleaseTrackingStatus {
		unset( $type );
		++$this->single_status_reads;
		if ( in_array( $identifier, $this->throwing_identifiers, true ) ) {
			throw new RuntimeException( 'Simulated per-row status failure.' );
		}
		return $this->statuses[ $identifier ] ?? throw new RuntimeException( 'Missing status fixture for ' . $identifier );
	}

	/**
	 * @param list<string> $identifiers
	 * @return array<string, ReleaseTrackingStatus>
	 */
	public function statuses( string $type, array $identifiers ): array {
		unset( $type );
		if ( count( $identifiers ) > 100 ) {
			throw new InvalidArgumentException( 'At most 100 package identifiers may be requested at once.' );
		}
		$this->batch_sizes[] = count( $identifiers );
		$out                 = array();
		foreach ( $identifiers as $identifier ) {
			if ( in_array( $identifier, $this->throwing_identifiers, true ) ) {
				throw new RuntimeException( 'Simulated batch failure caused by ' . $identifier );
			}
			if ( isset( $this->statuses[ $identifier ] ) ) {
				$out[ $identifier ] = $this->statuses[ $identifier ];
			}
		}
		return $out;
	}

	public function nonce_action( string $operation, string $type, string $identifier, int $source_revision, string $channel = '' ): string {
		return implode( '|', array( 'release', $operation, $type, $identifier, (string) $source_revision, $channel ) );
	}
	public function preflight( string $type, string $identifier, int $expected_source_revision, string $channel ): ?ReleaseTrackingPreflight {
		unset( $type, $identifier, $expected_source_revision, $channel );
		return null;
	}
	public function enable( string $type, string $identifier, int $expected_source_revision, string $channel, string $confirmed_older_release_identity = '', string $confirmed_older_release_tag = '', ?array $confirmed_release = null ): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision, $channel, $confirmed_older_release_identity, $confirmed_older_release_tag, $confirmed_release );
		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}
	public function change_channel( string $type, string $identifier, int $expected_source_revision, string $channel ): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision, $channel );
		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}
	public function refresh( string $type, string $identifier, int $expected_source_revision ): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision );
		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}
	public function return_to_branch( string $type, string $identifier, int $expected_source_revision, ?array $confirmed_return = null ): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision, $confirmed_return );
		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}
}
