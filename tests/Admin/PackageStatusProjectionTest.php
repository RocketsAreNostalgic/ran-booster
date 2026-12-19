<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPPluginDependencies.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminPackageProjection;
use RAN\AdoptionIdentity;
use RAN\Admin\BulkPackageAction;
use RAN\Admin\BulkPackageActionFailure;
use RAN\Admin\BulkPackageActionService;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use stdClass;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RuntimeException;

/**
 * Verifies the unified PackageStatusProjection contract across Managed Plugins
 * and Managed Themes lists, edit screens, ProviderRepositoryRowsNormalizer,
 * ReleaseManagementControls/Display, and BulkPackageActionService (#1203).
 */
final class PackageStatusProjectionTest extends TestCase {

	private string $temp_dir = '';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->temp_dir = sys_get_temp_dir() . '/ran-booster-projection-test-' . bin2hex( random_bytes( 6 ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_bulk_active_plugins']              = array();
		$GLOBALS['ran_booster_repository_admin_capabilities']    = array();
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		$GLOBALS['ran_booster_recheck_deleted']                  = array();
		$GLOBALS['ran_booster_recheck_set']                      = array();
		$GLOBALS['ran_booster_recheck_transients']               = array();
		$GLOBALS['ran_booster_theme_parity_active_stylesheet']   = '';
		$GLOBALS['ran_booster_theme_parity_active_template']     = '';
		$_POST = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_bulk_active_plugins'],
			$GLOBALS['ran_booster_repository_admin_capabilities'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_recheck_deleted'],
			$GLOBALS['ran_booster_recheck_set'],
			$GLOBALS['ran_booster_recheck_transients'],
			$GLOBALS['ran_booster_theme_parity_active_stylesheet'],
			$GLOBALS['ran_booster_theme_parity_active_template']
		);
		$_POST = array();
		if ( '' !== $this->temp_dir && is_dir( $this->temp_dir ) ) {
			$files = glob( $this->temp_dir . '/*' );
			if ( is_array( $files ) ) {
				foreach ( $files as $file ) {
					if ( is_file( $file ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporary unit-test directory cleanup.
						unlink( $file );
					}
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Temporary unit-test directory cleanup.
			rmdir( $this->temp_dir );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	public function test_credential_and_provider_readiness_matches_across_list_reinstall_and_bulk(): void {
		$provider = $this->provider_row(
			available: true,
			deploy: true,
			webhooks: true,
			profiles: array(
				array(
					'id'         => 'cred-ok',
					'label'      => 'Valid credential',
					'kind'       => 'token',
					'kind_label' => 'Token',
					'detail'     => '',
					'source'     => 'sidecar',
					'configured' => true,
				),
			)
		);

		$anonymous_public = $this->make_package( 'plugin', 'anon/anon.php', 'Anonymous Public', is_private: false, credential_id: '' );
		$public_missing   = $this->make_package( 'plugin', 'pub-cred/pub-cred.php', 'Public Missing Cred', is_private: false, credential_id: 'cred-missing' );
		$private_missing  = $this->make_package( 'plugin', 'priv/priv.php', 'Private Missing Cred', is_private: true, credential_id: '' );
		$unknown_privacy  = $this->make_package( 'plugin', 'unk/unk.php', 'Unknown Privacy', is_private: null, credential_id: '' );
		$missing_provider = $this->make_package( 'plugin', 'off/off.php', 'Offline Provider', provider_code: 'missing', is_private: false, credential_id: '' );

		// 1. Anonymous public repository with NO selected credential passes everywhere.
		self::assertFalse( PackageStatusProjection::requires_credential( $anonymous_public ) );
		$anon_readiness = PackageStatusProjection::readiness( $anonymous_public, $provider );
		self::assertTrue( $anon_readiness['credential_available'] );
		self::assertNull( $anon_readiness['blocking_reason'] );
		self::assertTrue( PackagePagePresenter::reinstall_eligibility( $anonymous_public, $provider, null )['can_run'] );

		// 2. Public repository with an explicitly selected unavailable credential FAILS consistently
		// on list, reinstall eligibility, AND BulkPackageActionService (#1192, #1203).
		self::assertTrue( PackageStatusProjection::requires_credential( $public_missing ) );
		$pub_readiness = PackageStatusProjection::readiness( $public_missing, $provider );
		self::assertFalse( $pub_readiness['credential_available'] );
		self::assertSame( 'credential_unavailable', $pub_readiness['blocking_reason'] );
		self::assertFalse( PackagePagePresenter::reinstall_eligibility( $public_missing, $provider, null )['can_run'] );

		$pub_row = PackageStatusProjection::list_row(
			$public_missing,
			PackagePagePresenter::plugin(),
			$provider,
			array(),
			array(),
			array(),
			array(),
			false,
			false,
			false,
			null,
			null,
			array(),
			true
		);
		self::assertSame( 'Credential unavailable', $pub_row['prominent_status']['label'] ?? null );
		self::assertSame( 'error', $pub_row['prominent_status']['tone'] ?? null );
		self::assertFalse( $pub_row['reinstall_can_run'] );
		self::assertStringContainsString( 'this repository cannot be updated.', (string) $pub_row['status_line'] );
		self::assertSame( 'Public; credential missing', $pub_row['access_label'] );

		// 3. Private and unknown-privacy packages without a valid credential FAIL consistently.
		foreach ( array( $private_missing, $unknown_privacy ) as $package ) {
			self::assertTrue( PackageStatusProjection::requires_credential( $package ) );
			$readiness = PackageStatusProjection::readiness( $package, $provider );
			self::assertFalse( $readiness['credential_available'] );
			self::assertSame( 'credential_unavailable', $readiness['blocking_reason'] );
			self::assertFalse( PackagePagePresenter::reinstall_eligibility( $package, $provider, null )['can_run'] );
		}

		// 4. BulkPackageActionService enforces the exact same readiness verdict and #1176 Disabled exception.
		$service = $this->bulk_service(
			array(
				$anonymous_public,
				$public_missing,
				$private_missing,
				$unknown_privacy,
				$missing_provider,
			),
			credential_ids: array()
		);

		// Anonymous public passes policy-manual.
		$anon_result = $service->execute( $this->bulk_action( 'policy-manual', $anonymous_public ) );
		self::assertSame( 1, $anon_result->changed );

		// Public with missing credential, private without credential, and unknown privacy without credential all fail bulk.
		foreach ( array( $public_missing, $private_missing, $unknown_privacy ) as $package ) {
			$identifier = (string) $package->get_identifier();
			try {
				$service->execute( $this->bulk_action( 'policy-manual', $package ) );
				self::fail( 'Expected BulkPackageActionFailure for ' . $identifier );
			} catch ( BulkPackageActionFailure $failure ) {
				self::assertSame( 'credential_unavailable', $failure->reason, $identifier );
			}

			$queue_result = $service->execute( $this->bulk_action( 'queue-update', $package ) );
			self::assertSame( 0, $queue_result->queued, $identifier );
			self::assertSame( array( 'credential_unavailable' => 1 ), $queue_result->skipped_by_reason, $identifier );
		}

		// #1176: unavailable provider allows ONLY policy-disabled; manual, automatic, and queue-update skip.
		$disabled_result = $service->execute( $this->bulk_action( 'policy-disabled', $missing_provider ) );
		self::assertSame( 1, $disabled_result->changed );
		self::assertSame( array(), $disabled_result->skipped_by_reason );

		// #1176: setting Disabled also succeeds when the credential is unavailable.
		$disabled_cred_result = $service->execute( $this->bulk_action( 'policy-disabled', $public_missing ) );
		self::assertSame( 1, $disabled_cred_result->changed );

		foreach ( array( 'policy-manual', 'policy-automatic', 'queue-update' ) as $operation ) {
			$result = $service->execute( $this->bulk_action( $operation, $missing_provider ) );
			self::assertSame( 0, $result->changed, $operation );
			self::assertSame( 0, $result->queued, $operation );
			self::assertSame( array( 'provider_unavailable' => 1 ), $result->skipped_by_reason, $operation );
		}
	}

	public function test_shared_vocabulary_matches_provider_repository_rows_normalizer(): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$projected  = $normalizer->project(
			array(
				array(
					'repository_id'       => '101',
					'target'              => 'owner/example',
					'url'                 => 'https://github.com/owner/example',
					'source'              => 'release_asset',
					'sources'             => array( 'release_asset' ),
					'deployment_policies' => array(
						'automatic' => 1,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'package_references'  => array( 'example/example.php' ),
				),
				array(
					'repository_id'       => '102',
					'target'              => 'owner/branch-repo',
					'url'                 => 'https://github.com/owner/branch-repo',
					'source'              => 'branch',
					'sources'             => array( 'branch' ),
					'deployment_policies' => array(
						'automatic' => 0,
						'manual'    => 1,
						'disabled'  => 0,
					),
					'package_references'  => array( 'branch/branch.php' ),
				),
			),
			'gh',
			'GitHub',
			'GitHub webhooks',
			'GitHub secret',
			'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			true,
			array(
				'by_id'         => array(),
				'by_repository' => array(),
			),
			null,
			'',
			static fn (): string => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
			null
		);

		$rows = array_values( $projected['rows'] );
		self::assertSame( PackageStatusProjection::source_label( PackageSource::RELEASE_ASSET ), $rows[0]['source_label'] );
		self::assertSame( PackageStatusProjection::source_label( PackageSource::RELEASE_ASSET ), $rows[0]['management_label'] );
		self::assertSame( PackageStatusProjection::policy_label( DeploymentPolicy::AUTOMATIC ), $rows[0]['policies'][0]['label'] );
		self::assertSame( PackageStatusProjection::policy_tone( DeploymentPolicy::AUTOMATIC ), $rows[0]['policies'][0]['tone'] );

		self::assertSame( PackageStatusProjection::source_label( PackageSource::BRANCH ), $rows[1]['source_label'] );
		self::assertSame( PackageStatusProjection::policy_label( DeploymentPolicy::MANUAL ), $rows[1]['management_label'] );
		self::assertSame( PackageStatusProjection::policy_label( DeploymentPolicy::MANUAL ), $rows[1]['policies'][0]['label'] );
		self::assertSame( PackageStatusProjection::policy_tone( DeploymentPolicy::MANUAL ), $rows[1]['policies'][0]['tone'] );
	}

	#[DataProvider( 'package_types' )]
	public function test_list_rows_render_subfolder_pill_release_tracks_version_without_commit_and_branch_last_check( string $type ): void {
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$provider  = $this->provider_row(
			available: true,
			deploy: true,
			webhooks: true,
			profiles: array(
				array(
					'id'         => 'cred-1',
					'label'      => 'Deploy Token',
					'kind'       => 'token',
					'kind_label' => 'Token',
					'detail'     => '',
					'source'     => 'sidecar',
					'configured' => true,
				),
			)
		);

		$branch_sub      = $this->make_package(
			$type,
			'plugin' === $type ? 'sub/sub.php' : 'sub-theme',
			'Branch Subfolder',
			branch: 'main',
			subdirectory: 'packages/' . $type,
			version: '2.4.1',
			credential_id: 'cred-1'
		);
		$branch_root     = $this->make_package(
			$type,
			'plugin' === $type ? 'root/root.php' : 'root-theme',
			'Branch Root',
			branch: 'develop',
			subdirectory: '',
			version: '1.3.0',
			credential_id: ''
		);
		$release_stable  = $this->make_package(
			$type,
			'plugin' === $type ? 'rel-stable/rel-stable.php' : 'rel-stable-theme',
			'Release Stable',
			source: PackageSource::RELEASE_ASSET,
			version: '3.0.0'
		);
		$release_preview = $this->make_package(
			$type,
			'plugin' === $type ? 'rel-preview/rel-preview.php' : 'rel-preview-theme',
			'Release Preview',
			source: PackageSource::RELEASE_ASSET,
			version: '3.1.0-beta.1'
		);

		$succeeded = DeploymentAttempt::from_database(
			array(
				'id'                      => 9,
				'correlation_id'          => str_repeat( 'a', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => $type,
				'package_slug'            => 'sub',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'release_identity'        => null,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repo-1',
				'requested_ref'           => 'main',
				'resolved_ref'            => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'succeeded',
				'mutation_started_at'     => '2026-07-19 00:00:00',
				'outcome_code'            => 'deployed',
				'request_json'            => '{"repository":"owner/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"sub","subdirectory":"packages/' . $type . '","deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-19 00:00:00',
				'finished_at'             => '2026-07-19 00:00:05',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);

		$sub_id     = (string) $branch_sub->get_identifier();
		$root_id    = (string) $branch_root->get_identifier();
		$stable_id  = (string) $release_stable->get_identifier();
		$preview_id = (string) $release_preview->get_identifier();

		$html = $this->render_index(
			$presenter,
			array( $branch_sub, $branch_root, $release_stable, $release_preview ),
			array( $provider ),
			array(
				'items'       => array(
					$sub_id    => array(
						'latest'          => $succeeded,
						'last_successful' => $succeeded,
						'check'           => null,
					),
					$stable_id => array(
						'latest'          => null,
						'last_successful' => null,
						'check'           => array(
							'available'           => true,
							'latest'              => array(
								'id'      => 42,
								'sort_at' => '2026-07-24 20:00:00',
								'status'  => 'ok',
								'reason'  => 'current',
								'message' => 'Release check passed.',
							),
							'observation'         => null,
							'earlier'             => null,
							'earlier_observation' => null,
						),
					),
				),
				'unavailable' => false,
			),
			array(
				$stable_id  => array(
					'channel' => 'stable',
					'status'  => 'Version 3.0.0 is installed. No newer eligible release was found.',
					'badges'  => array(),
				),
				$preview_id => array(
					'channel' => 'prerelease',
					'status'  => 'Version 3.1.0-beta.1 is installed. No newer eligible release was found.',
					'badges'  => array(),
				),
			),
			array(
				$sub_id  => array(
					'outcome'    => 'credential_rejected',
					'checked_at' => '2026-07-20T12:30:00Z',
				),
				$root_id => null,
			)
		);

		// 1. Branch row with subdirectory renders Branch · main + neutral subfolder pill; root row has no extra pill.
		self::assertMatchesRegularExpression(
			'/<p class="ran-booster-package-row__management">.*?<span>Branch · main<\/span><\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">packages\/' . preg_quote( $type, '/' ) . '<\/span>\s*<\/p>/s',
			$html
		);
		self::assertMatchesRegularExpression(
			'/<p class="ran-booster-package-row__management">.*?<span>Branch · develop<\/span><\/span>\s*<\/p>/s',
			$html
		);

		// 2. Releases rows render Stable track and Preview track.
		self::assertMatchesRegularExpression( '/<p class="ran-booster-package-row__management">.*?<span>Releases · Stable track<\/span><\/span>\s*<\/p>/s', $html );
		self::assertMatchesRegularExpression( '/<p class="ran-booster-package-row__management">.*?<span>Releases · Preview track<\/span><\/span>\s*<\/p>/s', $html );

		// 3. List rows show installed version only in visible text, never the commit hash, while preserving PR #1546 confirm context.
		self::assertStringContainsString( '<dd>2.4.1</dd>', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-context="Installed: main @ a1b2c3d"', $html );
		$without_confirm_attr = (string) preg_replace( '/data-reinstall-confirm-context="[^"]*"/', '', $html );
		self::assertStringNotContainsString( 'a1b2c3d', $without_confirm_attr );

		// 4. Branch row Package details renders Last recorded check from RepositoryBranchCheckEvidenceStore (#1474 reason) or "No check recorded", and Last activity shows deployment date.
		self::assertStringContainsString( '<dt>Last recorded check</dt>', $html );
		self::assertStringContainsString( '<time datetime="2026-07-20T12:30:00Z">July 20, 2026 12:30 pm</time> — The Git provider rejected the credential &quot;Deploy Token&quot;. Replace or update it.', $html );
		$visible_text = (string) preg_replace( '/<[^>]+>/', '', $html );
		self::assertStringContainsString( 'July 20, 2026 12:30 pm', $visible_text );
		self::assertDoesNotMatchRegularExpression( '/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/', $visible_text );
		self::assertStringContainsString( 'No check recorded', $html );
		self::assertStringContainsString( '<span><time datetime="2026-07-19T00:00:05Z">July 19, 2026 12:00 am</time></span>', $html );

		// 5. Releases row keeps its Last recorded check with site-formatted timestamp and exact UTC datetime attribute.
		self::assertStringContainsString( '<time datetime="2026-07-24T20:00:00Z">July 24, 2026 8:00 pm</time>', $html );
	}

	public function test_branch_last_check_screens_unowned_credential_label_without_credential_authority(): void {
		$provider = $this->provider_row(
			available: true,
			deploy: true,
			webhooks: true,
			profiles: array(
				array(
					'id'         => 'default-cred',
					'label'      => 'Shared Org Secret',
					'kind'       => 'token',
					'kind_label' => 'Token',
					'detail'     => '',
					'source'     => 'sidecar',
					'configured' => true,
				),
			),
			default_credential_id: 'default-cred'
		);
		// Private package using provider default (not an explicit own saved credential).
		$package = $this->make_package( 'plugin', 'priv/priv.php', 'Private Default Cred', is_private: true, credential_id: '' );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$row = PackageStatusProjection::list_row(
			$package,
			PackagePagePresenter::plugin(),
			$provider,
			array(),
			array(),
			array(),
			array(),
			false,
			false,
			false,
			array(
				'outcome'    => 'credential_rejected',
				'checked_at' => '2026-07-20T12:30:00Z',
			),
			null,
			array(),
			false
		);

		self::assertIsArray( $row['branch_check'] );
		self::assertStringNotContainsString( 'Shared Org Secret', (string) $row['branch_check']['message'] );
		self::assertStringContainsString( 'The Git provider rejected the selected credential.', (string) $row['branch_check']['message'] );
	}

	#[DataProvider( 'package_types' )]
	public function test_release_status_batches_100_and_101_packages_and_renders_every_row_without_fallback( string $type ): void {
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$provider  = $this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() );

		foreach ( array( 100, 101 ) as $count ) {
			$packages    = array();
			$projections = array();
			$base_rows   = array();
			$statuses    = array();
			for ( $i = 1; $i <= $count; $i++ ) {
				$id               = 'plugin' === $type
					? sprintf( 'pkg-%03d/pkg-%03d.php', $i, $i )
					: sprintf( 'theme-%03d', $i );
				$channel          = 0 === $i % 2 ? 'prerelease' : 'stable';
				$packages[]       = $this->make_package(
					$type,
					$id,
					sprintf( 'Package %03d', $i ),
					source: PackageSource::RELEASE_ASSET,
					source_revision: 3,
					version: '1.0.0'
				);
				$projections[]    = new AdminPackageProjection(
					$type,
					$id,
					sprintf( 'Package %03d', $i ),
					'gh',
					'release_asset',
					3,
					'manual',
					'https://example.test/wp-admin/admin.php?page=' . $presenter->get_page_slug() . '&package=' . rawurlencode( $id )
				);
				$base_rows[ $id ] = array( 'name' => sprintf( 'Package %03d', $i ) );
				$statuses[ $id ]  = $this->release_status( $type, $id, channel: $channel, revision: 3 );
			}

			$facade   = new StrictBatchReleaseTrackingFacade( $statuses );
			$controls = $this->release_controls( $facade );

			$extension_rows = $controls->filter_management_rows( $base_rows, $type, $projections );
			self::assertCount( $count, $extension_rows );
			self::assertSame(
				100 === $count ? array( 100 ) : array( 100, 1 ),
				$facade->batch_sizes,
				sprintf( '%s count %d must stay batched within 100-item facade limit', $type, $count )
			);
			self::assertSame( 0, $facade->single_status_reads );

			$html = $this->render_index(
				$presenter,
				$packages,
				array( $provider ),
				array(
					'items'       => array(),
					'unavailable' => false,
				),
				$extension_rows,
				array()
			);

			self::assertSame(
				$count,
				substr_count( $html, 'Version 1.0.0 is installed. No newer eligible release was found.' ),
				sprintf( 'Every rendered row for %s count %d must show its exact release status', $type, $count )
			);
			self::assertStringNotContainsString( 'Installed package is current', $html );
			self::assertStringNotContainsString( 'Release status unavailable', $html );
			self::assertStringContainsString( 'Releases · Stable track', $html );
			self::assertStringContainsString( 'Releases · Preview track', $html );
		}
	}

	public function test_native_release_tracking_facade_retains_100_identifier_input_bound(): void {
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new ManagedReleaseStore();
		$lock      = $this->createStub( WordPressUpdaterLock::class );
		$providers = new ProviderRegistry();
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers );
		$facade    = new NativeReleaseTrackingFacade( $plugins, $themes, $store, $registrar, $lock, $providers );

		$identifiers = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$identifiers[] = sprintf( 'pkg-%03d/pkg-%03d.php', $i, $i );
		}

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Too many release tracking statuses were requested.' );
		$facade->statuses( 'plugin', $identifiers );
	}

	#[DataProvider( 'package_types' )]
	public function test_single_failed_or_mismatched_release_projection_isolates_fault_and_never_appears_ready( string $type ): void {
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$provider  = $this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() );

		$healthy_stable_id  = 'plugin' === $type ? 'good-a/good-a.php' : 'good-a';
		$healthy_preview_id = 'plugin' === $type ? 'good-b/good-b.php' : 'good-b';
		$throwing_id        = 'plugin' === $type ? 'broken/broken.php' : 'broken-theme';
		$mismatched_id      = 'plugin' === $type ? 'stale/stale.php' : 'stale-theme';

		$specs = array(
			$healthy_stable_id  => 'Healthy Stable',
			$healthy_preview_id => 'Healthy Preview',
			$throwing_id        => 'Throwing Release',
			$mismatched_id      => 'Mismatched Source Release',
		);

		$packages    = array();
		$projections = array();
		$base_rows   = array();
		foreach ( $specs as $id => $name ) {
			$packages[]       = $this->make_package( $type, $id, $name, source: PackageSource::RELEASE_ASSET, source_revision: 3, version: '1.0.0' );
			$projections[]    = new AdminPackageProjection(
				$type,
				$id,
				$name,
				'gh',
				'release_asset',
				3,
				'manual',
				'https://example.test/wp-admin/admin.php?page=' . $presenter->get_page_slug() . '&package=' . rawurlencode( $id )
			);
			$base_rows[ $id ] = array( 'name' => $name );
		}

		$facade = new StrictBatchReleaseTrackingFacade(
			array(
				$healthy_stable_id  => $this->release_status( $type, $healthy_stable_id, channel: 'stable', revision: 3 ),
				$healthy_preview_id => $this->release_status( $type, $healthy_preview_id, channel: 'prerelease', revision: 3 ),
				// Mismatched source (`branch` instead of `release_asset`) must be rejected.
				$mismatched_id      => $this->release_status( $type, $mismatched_id, source: 'branch', channel: 'stable', revision: 3 ),
			),
			throwing_identifiers: array( $throwing_id )
		);

		$controls       = $this->release_controls( $facade );
		$extension_rows = $controls->filter_management_rows( $base_rows, $type, $projections );

		// Healthy rows preserve exact release status and channel; throwing & mismatched rows are explicitly unavailable.
		self::assertSame( 'stable', $extension_rows[ $healthy_stable_id ]['channel'] ?? null );
		self::assertSame( 'prerelease', $extension_rows[ $healthy_preview_id ]['channel'] ?? null );
		self::assertSame( 'Published release status is temporarily unavailable. Try again.', $extension_rows[ $throwing_id ]['status'] ?? null );
		self::assertSame( 'Release status unavailable', $extension_rows[ $throwing_id ]['badges'][0]['label'] ?? null );
		self::assertSame( 'Published release status is temporarily unavailable. Try again.', $extension_rows[ $mismatched_id ]['status'] ?? null );
		self::assertSame( 'Release status unavailable', $extension_rows[ $mismatched_id ]['badges'][0]['label'] ?? null );

		$html = $this->render_index(
			$presenter,
			$packages,
			array( $provider ),
			array(
				'items'       => array(),
				'unavailable' => false,
			),
			$extension_rows,
			array()
		);

		self::assertSame( 2, substr_count( $html, 'Version 1.0.0 is installed. No newer eligible release was found.' ) );
		self::assertSame( 2, substr_count( $html, 'Release status unavailable' ) );
		self::assertSame( 2, substr_count( $html, 'Published release status is temporarily unavailable. Try again.' ) );
		self::assertStringNotContainsString( 'Installed package is current', $html );
	}

	public function test_missing_release_management_status_never_renders_installed_package_is_current(): void {
		$presenter = PackagePagePresenter::plugin();
		$provider  = $this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() );
		$manual    = $this->make_package( 'plugin', 'manual-rel/manual-rel.php', 'Manual Release', source: PackageSource::RELEASE_ASSET );
		$automatic = $this->make_package( 'plugin', 'auto-rel/auto-rel.php', 'Auto Release', source: PackageSource::RELEASE_ASSET );
		$automatic->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		foreach ( array( $manual, $automatic ) as $package ) {
			$row = PackageStatusProjection::list_row(
				$package,
				$presenter,
				$provider,
				array(),
				array(),
				array(),
				array(),
				false,
				false,
				false,
				null,
				null,
				array(),
				true
			);

			self::assertSame( 'Published release status is temporarily unavailable. Try again.', $row['status_line'] );
			self::assertSame(
				array(
					'label' => 'Release status unavailable',
					'tone'  => 'warning',
				),
				$row['prominent_status']
			);
			self::assertStringNotContainsString( 'Installed package is current', (string) $row['status_line'] );
		}

		// An unknown `channel` in `ran_booster_admin_package_management_rows` is rejected by normalize_extension_rows()
		// (order-independent direct check), causing extension_rows() to degrade cleanly without claiming the package is current.
		$projection = new AdminPackageProjection(
			'plugin',
			'manual-rel/manual-rel.php',
			'Manual Release',
			'gh',
			'release_asset',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=manual-rel%2Fmanual-rel.php'
		);
		$base_rows  = array(
			'manual-rel/manual-rel.php' => array(
				'badges' => array(),
				'status' => '',
			),
		);
		$normalize  = new ReflectionMethod( $presenter, 'normalize_extension_rows' );
		$rejected   = null;
		try {
			$normalize->invoke(
				$presenter,
				array(
					'manual-rel/manual-rel.php' => array(
						'badges'  => array(),
						'status'  => 'Version 1.0.0 is installed. No newer eligible release was found.',
						'channel' => 'nightly',
					),
				),
				array( 'manual-rel/manual-rel.php' => $projection ),
				$base_rows
			);
		} catch ( LogicException $failure ) {
			$rejected = $failure;
		}
		self::assertInstanceOf( LogicException::class, $rejected );
		self::assertSame( 'Package management channel must be a known release track.', $rejected->getMessage() );

		$index_data = $presenter->index(
			array( $manual ),
			array( $provider ),
			array(
				'search'    => '',
				'provider'  => '',
				'source'    => '',
				'policy'    => '',
				'attention' => '',
			),
			new DeploymentAdminPresenter()
		);
		$manual_row = $index_data['package_rows']['manual-rel/manual-rel.php'] ?? null;
		self::assertIsArray( $manual_row );
		self::assertSame( 'Published release status is temporarily unavailable. Try again.', $manual_row['status_line'] );
		self::assertSame( 'Release status unavailable', $manual_row['prominent_status']['label'] ?? null );
	}

	public function test_present_management_isolates_a_throwing_row_from_healthy_rows(): void {
		$display = new ReleaseManagementDisplay();
		$healthy = new AdminPackageProjection(
			'plugin',
			'healthy/healthy.php',
			'Healthy Plugin',
			'gh',
			'release_asset',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=healthy%2Fhealthy.php'
		);
		$broken  = new AdminPackageProjection(
			'plugin',
			'broken/broken.php',
			'Broken Plugin',
			'gh',
			'release_asset',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=broken%2Fbroken.php'
		);
		$rows    = array(
			'healthy/healthy.php' => array(
				'badges' => array(),
				'status' => '',
			),
			'broken/broken.php'   => array(
				'badges' => array(),
				'status' => new stdClass(),
			),
		);

		$presented = $display->present_management(
			$rows,
			'plugin',
			array( $healthy, $broken ),
			array(
				'healthy/healthy.php' => $this->release_status( 'plugin', 'healthy/healthy.php', channel: 'stable', revision: 1 ),
				'broken/broken.php'   => $this->release_status( 'plugin', 'broken/broken.php', channel: 'stable', revision: 1 ),
			)
		);

		self::assertSame( 'stable', $presented['healthy/healthy.php']['channel'] ?? null );
		self::assertSame( 'Version 1.0.0 is installed. No newer eligible release was found.', $presented['healthy/healthy.php']['status'] ?? null );
		self::assertSame( 'Published release status is temporarily unavailable. Try again.', $presented['broken/broken.php']['status'] ?? null );
		self::assertSame( 'Release status unavailable', $presented['broken/broken.php']['badges'][0]['label'] ?? null );
	}

	public function test_index_loads_branch_check_evidence_only_for_filtered_branch_packages(): void {
		$presenter = PackagePagePresenter::plugin();
		$provider  = $this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() );
		$branch_a  = $this->make_package( 'plugin', 'alpha/alpha.php', 'Alpha Branch', source: PackageSource::BRANCH );
		$branch_b  = $this->make_package( 'plugin', 'beta/beta.php', 'Beta Branch', source: PackageSource::BRANCH );
		$release_c = $this->make_package( 'plugin', 'gamma/gamma.php', 'Gamma Release', source: PackageSource::RELEASE_ASSET );
		$packages  = array( $branch_a, $branch_b, $release_c );

		$queried = array();
		$loader  = static function ( Package $package ) use ( &$queried ): array {
			$queried[] = (string) $package->get_identifier();

			return array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-29T16:12:03Z',
			);
		};

		// Filtering to Releases invokes the branch evidence loader zero times.
		$presenter->index(
			$packages,
			array( $provider ),
			array(
				'search'    => '',
				'provider'  => '',
				'source'    => 'release_asset',
				'policy'    => '',
				'attention' => '',
			),
			new DeploymentAdminPresenter(),
			array(),
			$loader
		);
		self::assertSame( array(), $queried );

		// Filtering by search to Alpha loads branch evidence only for Alpha.
		$result = $presenter->index(
			$packages,
			array( $provider ),
			array(
				'search'    => 'Alpha',
				'provider'  => '',
				'source'    => '',
				'policy'    => '',
				'attention' => '',
			),
			new DeploymentAdminPresenter(),
			array(),
			$loader
		);
		self::assertSame( array( 'alpha/alpha.php' ), $queried );
		self::assertSame( 'November 29, 2026 4:12 pm', $result['package_rows']['alpha/alpha.php']['branch_check']['checked_at'] ?? null );
		self::assertSame( '2026-11-29T16:12:03Z', $result['package_rows']['alpha/alpha.php']['branch_check']['checked_at_datetime'] ?? null );
	}

	/**
	 * @param list<Package>                    $packages
	 * @param list<array<string, mixed>>       $package_providers
	 * @param array<string, mixed>             $package_activity
	 * @param array<string, array<string, mixed>> $package_extension_rows
	 * @param array<string, array<string, mixed>|null> $package_branch_check_evidence
	 */
	private function render_index(
		PackagePagePresenter $package_view,
		array $packages,
		array $package_providers,
		array $package_activity,
		array $package_extension_rows,
		array $package_branch_check_evidence
	): string {
		$messages = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();
		unset( $package_view, $packages, $package_providers, $package_activity, $package_extension_rows, $package_branch_check_evidence, $messages );

		return $html;
	}

	/**
	 * @param list<array<string, mixed>> $profiles
	 * @return array<string, mixed>
	 */
	private function provider_row(
		bool $available,
		bool $deploy,
		bool $webhooks,
		array $profiles,
		string $default_credential_id = ''
	): array {
		return array(
			'code'                  => 'gh',
			'label'                 => 'GitHub',
			'available'             => $available,
			'browse'                => true,
			'deploy'                => $deploy,
			'webhooks'              => $webhooks,
			'default_credential_id' => $default_credential_id,
			'credential_profiles'   => $profiles,
			'public_lookup'         => null,
		);
	}

	private function make_package(
		string $type,
		string $identifier,
		string $name,
		string $provider_code = 'gh',
		?bool $is_private = false,
		string $credential_id = '',
		string $branch = 'main',
		string $subdirectory = '',
		PackageSource $source = PackageSource::BRANCH,
		int $source_revision = 1,
		string $version = '1.0.0'
	): Package {
		$package = 'plugin' === $type
			? new ProjectionFixturePlugin( $identifier, $name, $version, null === $is_private )
			: new ProjectionFixtureTheme( $identifier, $name, $version, null === $is_private );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( $source, $source_revision );

		$repo = new ManagedRepository(
			$provider_code,
			'owner/example',
			'repo-' . $identifier,
			$branch,
			true === $is_private,
			'' === $credential_id ? null : $credential_id
		);
		$package->set_repository( $repo );
		$package->set_subdirectory( $subdirectory );
		$package->set_adoption_token( AdoptionIdentity::create( $provider_code, 'repo-' . $identifier ) );

		return $package;
	}

	private function bulk_action( string $operation, Package $package ): BulkPackageAction {
		$identifier = (string) $package->get_identifier();

		return BulkPackageAction::from_input(
			'plugin',
			array(
				'bulk_action'     => $operation,
				'identifiers'     => array( $identifier ),
				'adoption_tokens' => array(
					hash( 'sha256', $identifier ) => (string) AdoptionIdentity::of( $package ),
				),
			)
		);
	}

	/**
	 * @param list<Package> $packages
	 * @param list<string>  $credential_ids
	 */
	private function bulk_service( array $packages, array $credential_ids ): BulkPackageActionService {
		$by_id = array();
		foreach ( $packages as $package ) {
			$by_id[ (string) $package->get_identifier() ] = $package;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $file ) use ( $by_id ): Plugin {
				$found = $by_id[ $file ] ?? null;
				if ( ! $found instanceof Plugin ) {
					throw new PluginNotFound( $file );
				}
				return $found;
			}
		);
		$plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			static fn ( array $snapshots ): array => array(
				'selected'  => count( $snapshots ),
				'changed'   => count( $snapshots ),
				'unchanged' => 0,
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static function ( string $stylesheet ) use ( $by_id ): Theme {
				$found = $by_id[ $stylesheet ] ?? null;
				if ( ! $found instanceof Theme ) {
					throw new ThemeNotFound( $stylesheet );
				}
				return $found;
			}
		);

		$provider  = new ExternalFixtureProvider( 'gh' );
		$providers = new ProviderRegistry();
		$providers->register( $provider );

		$policies = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'gh' ), $provider->get_credential_policy(), null );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Temporary unit-test directory.
		mkdir( $this->temp_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Temporary unit-test directory permissions.
		chmod( $this->temp_dir, 0700 );
		$secrets_path = $this->temp_dir . '/secrets.json';
		$secrets      = new SecretsFile(
			$secrets_path,
			array(),
			$policies,
			new InMemorySiteKeyStore( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ),
			new EncryptedSecretsEnvelopeCodec()
		);
		foreach ( $credential_ids as $credential_id ) {
			$secrets->save_credential(
				'gh',
				$credential_id,
				array(
					'label'         => 'Stored credential',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'gh' ),
				),
				'token-secret-value'
			);
		}

		$coordinator = $this->createStub( DeploymentCoordinator::class );
		$lock        = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->method( 'release' )->willReturn( true );

		return new BulkPackageActionService( $plugins, $themes, $providers, $secrets, $coordinator, $lock );
	}

	private function release_status(
		string $type,
		string $identifier,
		string $source = 'release_asset',
		string $channel = 'stable',
		int $revision = 3,
		bool $update_available = false,
		string $failure_code = ''
	): ReleaseTrackingStatus {
		return new ReleaseTrackingStatus(
			$type,
			$identifier,
			$source,
			$revision,
			'repo-' . $identifier,
			'manual',
			new ReleaseTrackingEligibility(
				ReleaseTrackingEligibility::ELIGIBLE,
				'https://github.com/owner/example',
				'example'
			),
			new ReleaseTrackingPreflight(
				ReleaseTrackingPreflight::READY,
				'example',
				$update_available ? '1.1.0' : '1.0.0',
				'https://github.com/owner/example/releases/tag/v1.0.0'
			),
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

	private function release_controls( StrictBatchReleaseTrackingFacade $facade ): ReleaseManagementControls {
		$prospective = new ProjectionProspectiveReleaseDouble();

		return new ReleaseManagementControls(
			$facade,
			$prospective,
			static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'unavailable' ),
			null,
			null,
			static fn (): bool => false
		);
	}

	public function test_release_readiness_returns_exact_eight_gates_on_package_and_switch_and_seven_on_install_form(): void {
		$expected_plugin   = array(
			array( 'repository_access', 'Repository access' ),
			array( 'installed_identity', 'Installed identity and Update URI' ),
			array( 'published_releases', 'Repository has published releases' ),
			array( 'single_zip', 'Latest release has one ZIP' ),
			array( 'zip_folder', 'ZIP folder matches this plugin' ),
			array( 'update_uri_header', 'Update URI header' ),
			array( 'version_header', 'Version header matches tag' ),
			array( 'site_compatibility', 'Compatible with this site' ),
		);
		$expected_theme    = $expected_plugin;
		$expected_theme[4] = array( 'zip_folder', 'ZIP folder matches this theme' );
		$checked           = array(
			'id'         => 7,
			'status'     => 'succeeded',
			'reason'     => 'no_newer_candidate',
			'checked_at' => 1795000000,
		);

		foreach ( array(
			'plugin' => $expected_plugin,
			'theme'  => $expected_theme,
		) as $package_type => $expected ) {
			$status = $this->release_status( $package_type, 'plugin' === $package_type ? 'example/example.php' : 'example-theme' );

			foreach ( array( 'package_page', 'switch_panel' ) as $surface ) {
				$result = PackageStatusProjection::release_readiness(
					$surface,
					$package_type,
					$status->eligibility(),
					$status,
					$checked,
					DeploymentPolicy::MANUAL
				);
				$actual = array_map(
					static fn ( array $gate ): array => array( $gate['key'], $gate['label'] ),
					$result['gates']
				);
				self::assertSame( $expected, $actual, $surface . ' ' . $package_type );
				self::assertSame( 8, $result['total_count'] );
				self::assertSame( 8, $result['passed_count'] );
				self::assertTrue( $result['is_ready'] );
				self::assertSame( '8 of 8 ready', $result['badge_label'] );
				self::assertSame( 'stable', $result['badge_intent'] );
				self::assertSame( array(), $result['warnings'] );
				self::assertSame( 1795000000, $result['checked_at'] );
			}

			$install          = PackageStatusProjection::release_readiness(
				'install_form',
				$package_type,
				null,
				null,
				null,
				DeploymentPolicy::MANUAL,
				null,
				array( 'checked' => true )
			);
			$expected_install = array_values(
				array_filter(
					$expected,
					static fn ( array $item ): bool => 'installed_identity' !== $item[0]
				)
			);
			$actual_install   = array_map(
				static fn ( array $gate ): array => array( $gate['key'], $gate['label'] ),
				$install['gates']
			);
			self::assertSame( $expected_install, $actual_install, 'install_form ' . $package_type );
			self::assertSame( 7, $install['total_count'] );
			self::assertSame( 7, $install['passed_count'] );
			self::assertTrue( $install['is_ready'] );
			self::assertSame( '7 of 7 ready', $install['badge_label'] );
			self::assertSame( 'stable', $install['badge_intent'] );
		}
	}

	public function test_release_readiness_stops_at_blocking_gates_and_keeps_local_identity_independent(): void {
		$status = $this->release_status( 'plugin', 'example/example.php' );

		// Gate 1: credential rejected shows provider reason + Manage credentials link only when authorised.
		// Gate 2 (Installed identity) is local and independent, so it still passes while remote gates 3–8 are blocked.
		$with_link = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			array(
				'id'         => 1,
				'status'     => 'failed',
				'reason'     => 'credential_rejected',
				'checked_at' => 1795000000,
			),
			DeploymentPolicy::MANUAL,
			null,
			array(
				'provider_access_reason' => 'GitHub returned 401 Bad credentials.',
				'manage_credentials_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			)
		);
		self::assertSame( 1, $with_link['passed_count'] );
		self::assertSame( '1 of 8 ready', $with_link['badge_label'] );
		self::assertSame( 'high', $with_link['badge_intent'] );
		self::assertFalse( $with_link['is_ready'] );
		self::assertSame( 'is-error', $with_link['gates'][0]['state'] );
		self::assertSame( 'GitHub returned 401 Bad credentials.', $with_link['gates'][0]['message'] );
		self::assertSame( 'Manage credentials', $with_link['gates'][0]['fix_label'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials', $with_link['gates'][0]['fix_url'] );
		self::assertSame( 'is-ok', $with_link['gates'][1]['state'] );
		self::assertTrue( $with_link['gates'][1]['passed'] );
		for ( $i = 2; $i < 8; ++$i ) {
			self::assertSame( 'is-pending', $with_link['gates'][ $i ]['state'] );
			self::assertFalse( $with_link['gates'][ $i ]['passed'] );
			self::assertSame( 'Can\'t check until repository access is confirmed.', $with_link['gates'][ $i ]['message'] );
		}

		$without_link = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'                => true,
				'failure_reason'         => 'credential_rejected',
				'provider_access_reason' => 'GitHub returned 401 Bad credentials.',
				'manage_credentials_url' => null,
			)
		);
		self::assertNull( $without_link['gates'][0]['fix_url'] );
		self::assertNull( $without_link['gates'][0]['fix_label'] );

		// Blocking remote gates 3–5 pass earlier gates and explicitly name the blocking earlier gate on downstream rows.
		$blocking_cases = array(
			array( 2, 'published_releases', array( 'failure_reason' => 'no_releases' ), 'Can\'t check until the repository has published releases.', '2 of 8 ready' ),
			array(
				3,
				'single_zip',
				array(
					'failure_reason' => 'package_asset_ambiguous',
					'failure_detail' => 'v1.4.0',
				),
				'Can\'t check until the release has one ZIP.',
				'3 of 8 ready',
			),
			array(
				4,
				'zip_folder',
				array(
					'failure_reason' => 'release_identity_mismatch',
					'failure_detail' => 'wrong-slug/wrong.php',
				),
				'Can\'t check until the ZIP folder matches this plugin.',
				'4 of 8 ready',
			),
		);

		foreach ( $blocking_cases as $case ) {
			list( $fail_idx, $fail_key, $opts, $expected_blocked, $expected_badge ) = $case;
			$context = array(
				'checked'        => true,
				'failure_reason' => $opts['failure_reason'],
			);
			if ( isset( $opts['failure_detail'] ) ) {
				$context['failure_detail'] = $opts['failure_detail'];
			}

			$result = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				null,
				DeploymentPolicy::MANUAL,
				null,
				$context
			);
			self::assertSame( $expected_badge, $result['badge_label'], $fail_key );
			self::assertSame( 'high', $result['badge_intent'], $fail_key );
			self::assertFalse( $result['is_ready'], $fail_key );
			for ( $i = 0; $i < $fail_idx; ++$i ) {
				self::assertSame( 'is-ok', $result['gates'][ $i ]['state'], $fail_key . ' prior gate ' . $i );
				self::assertTrue( $result['gates'][ $i ]['passed'], $fail_key . ' prior gate ' . $i );
			}
			self::assertSame( $fail_key, $result['gates'][ $fail_idx ]['key'] );
			self::assertSame( 'is-error', $result['gates'][ $fail_idx ]['state'], $fail_key );
			self::assertFalse( $result['gates'][ $fail_idx ]['passed'], $fail_key );
			for ( $i = $fail_idx + 1; $i < 8; ++$i ) {
				self::assertSame( 'is-pending', $result['gates'][ $i ]['state'], $fail_key . ' later gate ' . $i );
				self::assertFalse( $result['gates'][ $i ]['passed'], $fail_key . ' later gate ' . $i );
				self::assertSame( $expected_blocked, $result['gates'][ $i ]['message'], $fail_key . ' later gate ' . $i );
			}
		}

		// Local Gate 2 failure is independent: remote gates 1 and 3–8 still report pass when checked and green.
		$local_only_fail = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, 'https://github.com/owner/example', 'example' ),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array( 'checked' => true )
		);
		self::assertSame( '7 of 8 ready', $local_only_fail['badge_label'] );
		self::assertSame( 'high', $local_only_fail['badge_intent'] );
		self::assertFalse( $local_only_fail['is_ready'] );
		self::assertSame( 'is-ok', $local_only_fail['gates'][0]['state'] );
		self::assertSame( 'is-error', $local_only_fail['gates'][1]['state'] );
		for ( $i = 2; $i < 8; ++$i ) {
			self::assertSame( 'is-ok', $local_only_fail['gates'][ $i ]['state'], 'independent remote gate ' . $i );
		}

		// Install form uses 7 gates and counts "n of 7 ready".
		$install_fail = PackageStatusProjection::release_readiness(
			'install_form',
			'theme',
			null,
			null,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'        => true,
				'failure_reason' => 'release_identity_mismatch',
			)
		);
		self::assertSame( 7, $install_fail['total_count'] );
		self::assertSame( 3, $install_fail['passed_count'] );
		self::assertSame( '3 of 7 ready', $install_fail['badge_label'] );
		self::assertSame( 'Can\'t check until the ZIP folder matches this theme.', $install_fail['gates'][4]['message'] );
	}

	public function test_release_readiness_reports_all_simultaneous_failures_from_one_check(): void {
		$status = $this->release_status( 'plugin', 'example/example.php' );

		// 1. Local installed-identity failure + remote single-ZIP failure reported together; downstream gates name the ZIP blocker.
		$local_and_remote = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, 'https://github.com/owner/example', 'example' ),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'         => true,
				'failure_reason'  => 'package_asset_missing',
				'failure_reasons' => array( 'package_asset_missing' ),
			)
		);
		self::assertFalse( $local_and_remote['is_ready'] );
		self::assertSame( '2 of 8 ready', $local_and_remote['badge_label'] );
		self::assertSame( 'is-ok', $local_and_remote['gates'][0]['state'] );
		self::assertSame( 'is-error', $local_and_remote['gates'][1]['state'] );
		self::assertSame( 'is-ok', $local_and_remote['gates'][2]['state'] );
		self::assertSame( 'is-error', $local_and_remote['gates'][3]['state'] );
		for ( $i = 4; $i < 8; ++$i ) {
			self::assertSame( 'is-pending', $local_and_remote['gates'][ $i ]['state'] );
			self::assertSame( 'Can\'t check until the release has one ZIP.', $local_and_remote['gates'][ $i ]['message'] );
		}

		// 2. Group 6 simultaneous failures: Update URI + Version + both WordPress and PHP compatibility reported together.
		$all_group_six = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'         => true,
				'failure_reason'  => 'package_update_uri_invalid',
				'failure_reasons' => array(
					'package_update_uri_invalid',
					'release_version_mismatch',
					'archive_php_requirement_incompatible',
					'archive_wordpress_requirement_incompatible',
				),
			)
		);
		self::assertFalse( $all_group_six['is_ready'] );
		self::assertSame( '4 of 8 ready', $all_group_six['badge_label'] );
		for ( $i = 0; $i < 4; ++$i ) {
			self::assertSame( 'is-ok', $all_group_six['gates'][ $i ]['state'] );
		}
		self::assertSame( 'zip_folder', $all_group_six['gates'][4]['key'] );
		self::assertSame( 'is-pending', $all_group_six['gates'][4]['state'] );
		self::assertFalse( $all_group_six['gates'][4]['passed'] );
		self::assertSame( 'Can\'t check until the package headers are valid.', $all_group_six['gates'][4]['message'] );
		self::assertSame( 'is-error', $all_group_six['gates'][5]['state'] );
		self::assertSame( 'is-error', $all_group_six['gates'][6]['state'] );
		self::assertSame( 'is-error', $all_group_six['gates'][7]['state'] );
		self::assertSame( 'The release ZIP requires a different WordPress and PHP version.', $all_group_six['gates'][7]['message'] );

		// 2b. Affirmative layout verification lets Gate 5 pass even when Group 6 headers fail.
		$verified_layout_group_six = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'         => true,
				'layout_verified' => true,
				'failure_reason'  => 'package_update_uri_invalid',
				'failure_reasons' => array( 'package_update_uri_invalid' ),
			)
		);
		self::assertSame( '7 of 8 ready', $verified_layout_group_six['badge_label'] );
		self::assertSame( 'is-ok', $verified_layout_group_six['gates'][4]['state'] );
		self::assertTrue( $verified_layout_group_six['gates'][4]['passed'] );
		self::assertSame( 'is-error', $verified_layout_group_six['gates'][5]['state'] );

		// 3. Partial Group 6 failure: Update URI + PHP fail, while Version header passes; Gate 5 stays pending without layout proof.
		$partial_group_six = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'         => true,
				'failure_reason'  => 'package_update_uri_invalid',
				'failure_reasons' => array(
					'package_update_uri_invalid',
					'archive_php_requirement_incompatible',
				),
			)
		);
		self::assertSame( '5 of 8 ready', $partial_group_six['badge_label'] );
		self::assertSame( 'is-pending', $partial_group_six['gates'][4]['state'] );
		self::assertSame( 'is-error', $partial_group_six['gates'][5]['state'] );
		self::assertSame( 'is-ok', $partial_group_six['gates'][6]['state'] );
		self::assertSame( 'is-error', $partial_group_six['gates'][7]['state'] );

		// 4. Legacy single-code stored record (last_check with single reason and no rejections array) reads back cleanly.
		$legacy = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			array(
				'id'         => 15,
				'status'     => 'rejected',
				'reason'     => 'release_version_mismatch',
				'checked_at' => 1795000000,
			),
			DeploymentPolicy::MANUAL
		);
		self::assertSame( '6 of 8 ready', $legacy['badge_label'] );
		self::assertSame( 'is-pending', $legacy['gates'][4]['state'] );
		self::assertSame( 'is-ok', $legacy['gates'][5]['state'] );
		self::assertSame( 'is-error', $legacy['gates'][6]['state'] );
		self::assertSame( 'is-ok', $legacy['gates'][7]['state'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_release_readiness_installed_requirement_incompatible_shows_required_vs_site_versions(): void {
		$base_dir     = sys_get_temp_dir() . '/ran-booster-installed-compat-' . bin2hex( random_bytes( 6 ) );
		$plugins_dir  = $base_dir . '/plugins';
		$themes_dir   = $base_dir . '/themes';
		$outside_file = $base_dir . '/outside.php';
		foreach ( array( 'demo-php', 'demo-wp', 'demo-both' ) as $slug ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Temporary plugin directory fixture outside WordPress bootstrap.
			mkdir( $plugins_dir . '/' . $slug, 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary plugin file fixture outside WordPress bootstrap.
			file_put_contents( $plugins_dir . '/' . $slug . '/' . $slug . '.php', "<?php\n" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Temporary symlink and theme fixtures outside WordPress bootstrap.
		mkdir( $plugins_dir . '/demo-link', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Temporary theme directory fixture outside WordPress bootstrap.
		mkdir( $themes_dir . '/demo-theme', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary outside-root target for symlink containment test.
		file_put_contents( $outside_file, "<?php\n" );
		symlink( $outside_file, $plugins_dir . '/demo-link/demo-link.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary theme stylesheet fixture outside WordPress bootstrap.
		file_put_contents( $themes_dir . '/demo-theme/style.css', "/* Theme Name: Demo Theme */\n" );
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated plugin directory fixture for installed-header test.
		define( 'WP_PLUGIN_DIR', $plugins_dir );
		$GLOBALS['ran_booster_credential_usage_theme_roots'] = array( 'demo-theme' => $themes_dir );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for installed compatibility assertions.
		$GLOBALS['wp_version'] = '6.7.2';
		$site_php              = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $match )
			? $match[1]
			: PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

		try {
			$run = function ( string $type, string $identifier, array $headers = array() ): array {
				$package_type                                     = 'theme' === $type ? 'theme' : 'plugin';
				$GLOBALS['ran_booster_admin_view_plugin_headers'] = $headers;
				$status = $this->release_status( $package_type, $identifier, failure_code: 'github_updater_installed_requirement_incompatible' );
				$ready  = PackageStatusProjection::release_readiness( 'package_page', $package_type, $status->eligibility(), $status, null, DeploymentPolicy::MANUAL );
				$gates  = array();
				foreach ( $ready['gates'] as $gate ) {
					$gates[ $gate['key'] ] = $gate;
				}
				self::assertArrayHasKey( 'installed_identity', $gates );
				self::assertArrayHasKey( 'repository_access', $gates );
				return $gates;
			};

			$php_gates = $run( 'plugin', 'demo-php/demo-php.php', array( 'requires_php' => '9.4' ) );
			self::assertSame( 'is-error', $php_gates['installed_identity']['state'] );
			self::assertSame( 'The installed package requires PHP 9.4 (this site runs PHP ' . $site_php . ').', $php_gates['installed_identity']['message'] );
			self::assertSame( 'is-pending', $php_gates['repository_access']['state'] );
			self::assertSame( 'Not checked yet.', $php_gates['repository_access']['message'] );

			$wp_gates = $run( 'plugin', 'demo-wp/demo-wp.php', array( 'requires_wordpress' => '9.8' ) );
			self::assertSame( 'is-error', $wp_gates['installed_identity']['state'] );
			self::assertSame( 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2).', $wp_gates['installed_identity']['message'] );

			$both_gates = $run(
				'plugin',
				'demo-both/demo-both.php',
				array(
					'requires_php'       => '9.4',
					'requires_wordpress' => '9.8',
				)
			);
			self::assertSame( 'is-error', $both_gates['installed_identity']['state'] );
			self::assertSame(
				'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2). The installed package requires PHP 9.4 (this site runs PHP ' . $site_php . ').',
				$both_gates['installed_identity']['message']
			);

			$invalid_gates = $run( 'plugin', 'demo-php/demo-php.php', array( 'requires_php' => '9.4-evil.example' ) );
			self::assertSame( 'is-error', $invalid_gates['installed_identity']['state'] );
			self::assertSame( 'This site does not meet the PHP or WordPress version required by the installed package header.', $invalid_gates['installed_identity']['message'] );

			$missing_gates = $run( 'plugin', 'missing/missing.php', array( 'requires_php' => '9.4' ) );
			self::assertSame( 'is-error', $missing_gates['installed_identity']['state'] );
			self::assertSame( 'This site does not meet the PHP or WordPress version required by the installed package header.', $missing_gates['installed_identity']['message'] );

			// Symlink escaping WP_PLUGIN_DIR must fail closed to the generic fallback.
			$symlink_gates = $run( 'plugin', 'demo-link/demo-link.php', array( 'requires_php' => '9.4' ) );
			self::assertSame( 'is-error', $symlink_gates['installed_identity']['state'] );
			self::assertSame( 'This site does not meet the PHP or WordPress version required by the installed package header.', $symlink_gates['installed_identity']['message'] );

			// Theme style.css inside get_theme_root() resolves installed compatibility requirements cleanly.
			$theme_gates = $run( 'theme', 'demo-theme', array( 'requires_wordpress' => '9.8' ) );
			self::assertSame( 'is-error', $theme_gates['installed_identity']['state'] );
			self::assertSame( 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2).', $theme_gates['installed_identity']['message'] );
			self::assertSame( 'is-pending', $theme_gates['repository_access']['state'] );
			self::assertSame( 'Not checked yet.', $theme_gates['repository_access']['message'] );
		} finally {
			unset( $GLOBALS['ran_booster_credential_usage_theme_roots'] );
			foreach ( array( 'demo-php/demo-php.php', 'demo-wp/demo-wp.php', 'demo-both/demo-both.php', 'demo-link/demo-link.php' ) as $rel ) {
				@unlink( $plugins_dir . '/' . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				@rmdir( dirname( $plugins_dir . '/' . $rel ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
			}
			@unlink( $themes_dir . '/demo-theme/style.css' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			@rmdir( $themes_dir . '/demo-theme' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
			@unlink( $outside_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			@rmdir( $plugins_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
			@rmdir( $themes_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
			@rmdir( $base_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
		}
	}

	public function test_release_readiness_warnings_are_separate_uncounted_and_keep_badge_amber(): void {
		$status  = $this->release_status( 'plugin', 'example/example.php' );
		$checked = array(
			'id'         => 9,
			'status'     => 'succeeded',
			'reason'     => 'no_newer_candidate',
			'checked_at' => 1795000000,
		);

		// Automatic + explicit false immutability fact shows Release not immutable warning and keeps badge amber.
		$warned = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$checked,
			DeploymentPolicy::AUTOMATIC,
			false
		);
		self::assertSame( 8, $warned['passed_count'] );
		self::assertSame( 8, $warned['total_count'] );
		self::assertFalse( $warned['is_ready'] );
		self::assertSame( '8 of 8 ready', $warned['badge_label'] );
		self::assertSame( 'medium', $warned['badge_intent'] );
		self::assertCount( 1, $warned['warnings'] );
		self::assertSame( 'release_not_immutable', $warned['warnings'][0]['key'] );
		self::assertSame( 'Release not immutable', $warned['warnings'][0]['label'] );
		self::assertSame( 'is-warning', $warned['warnings'][0]['state'] );
		self::assertSame( 'Automatic won\'t install 1.0.0: the release isn\'t immutable.', $warned['warnings'][0]['message'] );
		self::assertSame( PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL, $warned['warnings'][0]['fix_url'] );

		// Tri-state context facts distinguish unknown (null) from explicit false.
		$context_not_immutable = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$checked,
			DeploymentPolicy::AUTOMATIC,
			null,
			array(
				'publication_immutable' => true,
				'provenance_verified'   => false,
				'release_version'       => 'v2.0.0',
			)
		);
		self::assertCount( 1, $context_not_immutable['warnings'] );
		self::assertSame( 'Automatic won\'t install v2.0.0: the release provenance isn\'t verified.', $context_not_immutable['warnings'][0]['message'] );

		$context_unknown = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$checked,
			DeploymentPolicy::AUTOMATIC,
			false,
			array(
				'publication_immutable' => null,
				'provenance_verified'   => null,
			)
		);
		self::assertSame( array(), $context_unknown['warnings'] );
		self::assertTrue( $context_unknown['is_ready'] );

		// Same on install_form with Automatic policy keeps badge amber at 7 of 7 ready.
		$install_warned = PackageStatusProjection::release_readiness(
			'install_form',
			'plugin',
			null,
			null,
			null,
			DeploymentPolicy::AUTOMATIC,
			false,
			array( 'checked' => true )
		);
		self::assertSame( '7 of 7 ready', $install_warned['badge_label'] );
		self::assertSame( 'medium', $install_warned['badge_intent'] );
		self::assertFalse( $install_warned['is_ready'] );
		self::assertCount( 1, $install_warned['warnings'] );

		// Never shown in switch_panel (switching resets Automatic to Manual), never on Manual/Disabled, never when immutability is null or true.
		$no_warning_cases = array(
			array( 'switch_panel', DeploymentPolicy::AUTOMATIC, false ),
			array( 'package_page', DeploymentPolicy::MANUAL, false ),
			array( 'package_page', DeploymentPolicy::DISABLED, false ),
			array( 'package_page', DeploymentPolicy::AUTOMATIC, null ),
			array( 'package_page', DeploymentPolicy::AUTOMATIC, true ),
		);
		foreach ( $no_warning_cases as $case ) {
			list( $surface, $policy, $immutable ) = $case;
			$result                               = PackageStatusProjection::release_readiness(
				$surface,
				'plugin',
				$status->eligibility(),
				$status,
				$checked,
				$policy,
				$immutable
			);
			self::assertSame( array(), $result['warnings'] );
			self::assertTrue( $result['is_ready'] );
			self::assertSame( '8 of 8 ready', $result['badge_label'] );
			self::assertSame( 'stable', $result['badge_intent'] );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_release_readiness_surfaces_non_direct_fs_method_constant_warning_on_package_page_only(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress FS_METHOD constant.
		define( 'FS_METHOD', 'ftpext' );

		$status  = $this->release_status( 'plugin', 'example/example.php' );
		$checked = array(
			'id'         => 9,
			'status'     => 'succeeded',
			'reason'     => 'no_newer_candidate',
			'checked_at' => 1795000000,
		);

		$readiness = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$checked,
			DeploymentPolicy::MANUAL
		);
		self::assertSame( 8, $readiness['passed_count'] );
		self::assertSame( 8, $readiness['total_count'] );
		self::assertFalse( $readiness['is_ready'] );
		self::assertSame( 'medium', $readiness['badge_intent'] );
		self::assertCount( 1, $readiness['warnings'] );
		self::assertSame( 'direct_filesystem_unavailable', $readiness['warnings'][0]['key'] );
		self::assertSame( 'Direct filesystem writes unavailable', $readiness['warnings'][0]['label'] );
		self::assertSame( 'is-warning', $readiness['warnings'][0]['state'] );
		self::assertStringContainsString( 'FS_METHOD is set to ftpext in wp-config.php', $readiness['warnings'][0]['message'] );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics',
			$readiness['warnings'][0]['fix_url']
		);
		self::assertSame( 'Open Diagnostics', $readiness['warnings'][0]['fix_label'] );

		// switch_panel only renders gates, so warnings stay empty there.
		$switch_panel = PackageStatusProjection::release_readiness(
			'switch_panel',
			'plugin',
			$status->eligibility(),
			$status,
			$checked,
			DeploymentPolicy::MANUAL
		);
		self::assertSame( array(), $switch_panel['warnings'] );
		self::assertTrue( $switch_panel['is_ready'] );

		// Without manage_options, the Diagnostics link is omitted.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$no_cap = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$checked,
				DeploymentPolicy::MANUAL
			);
			self::assertCount( 1, $no_cap['warnings'] );
			self::assertNull( $no_cap['warnings'][0]['fix_url'] );
			self::assertNull( $no_cap['warnings'][0]['fix_label'] );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_release_readiness_and_edit_never_trigger_passive_get_filesystem_method_disk_writes(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_fs_method_calls'] = 0;
		$stub_file                                   = sys_get_temp_dir() . '/ran-booster-fs-method-canary-' . bin2hex( random_bytes( 8 ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable canary double proving passive GET projections never invoke get_filesystem_method().
		file_put_contents( $stub_file, "<?php\nfunction get_filesystem_method(): string { ++\$GLOBALS['ran_booster_test_fs_method_calls']; return 'ftpext'; }\n" );

		try {
			require_once $stub_file;

			$status  = $this->release_status( 'plugin', 'example/example.php' );
			$checked = array(
				'id'         => 9,
				'status'     => 'succeeded',
				'reason'     => 'no_newer_candidate',
				'checked_at' => 1795000000,
			);

			$readiness = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$checked,
				DeploymentPolicy::MANUAL
			);
			self::assertSame( array(), $readiness['warnings'] );
			self::assertTrue( $readiness['is_ready'] );

			$provider   = array(
				'default_provider' => 'gh',
				'providers'        => array(
					$this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() ),
				),
			);
			$package    = $this->make_package( 'plugin', 'rel/rel.php', 'Release Plugin', source: PackageSource::RELEASE_ASSET, source_revision: 2, version: '1.0.0' );
			$projection = PackageStatusProjection::edit(
				$package,
				PackagePagePresenter::plugin(),
				$provider,
				null,
				array(
					'current'     => 'release_asset',
					'selected'    => 'release_asset',
					'unavailable' => false,
				),
				false
			);
			self::assertArrayNotHasKey( 'direct_filesystem_warning', $projection );
			self::assertSame( 0, $GLOBALS['ran_booster_test_fs_method_calls'] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable canary stub file.
			unlink( $stub_file );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_edit_surfaces_non_direct_fs_method_constant_warning_for_branch_packages_only(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress FS_METHOD constant.
		define( 'FS_METHOD', 'ftpext' );
		$GLOBALS['ran_booster_test_fs_method_calls'] = 0;
		$stub_file                                   = sys_get_temp_dir() . '/ran-booster-branch-fs-canary-' . bin2hex( random_bytes( 8 ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable canary double proving passive Branch Edit never invokes get_filesystem_method().
		file_put_contents( $stub_file, "<?php\nfunction get_filesystem_method(): string { ++\$GLOBALS['ran_booster_test_fs_method_calls']; return 'ftpext'; }\n" );

		try {
			require_once $stub_file;

			$provider = array(
				'default_provider' => 'gh',
				'providers'        => array(
					$this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() ),
				),
			);

			$branch_package    = $this->make_package( 'plugin', 'branch/branch.php', 'Branch Plugin', source: PackageSource::BRANCH, source_revision: 1, version: '1.0.0' );
			$branch_projection = PackageStatusProjection::edit(
				$branch_package,
				PackagePagePresenter::plugin(),
				$provider,
				null,
				array(
					'current'     => 'branch',
					'selected'    => 'branch',
					'unavailable' => false,
				),
				false
			);
			self::assertArrayHasKey( 'direct_filesystem_warning', $branch_projection );
			$warning = $branch_projection['direct_filesystem_warning'];
			self::assertSame( 'direct_filesystem_unavailable', $warning['key'] );
			self::assertSame( 'Direct filesystem writes unavailable', $warning['label'] );
			self::assertSame( 'is-warning', $warning['state'] );
			self::assertSame(
				'FS_METHOD is set to ftpext in wp-config.php, so direct filesystem writes are unavailable for unattended package updates.',
				$warning['message']
			);
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics',
				$warning['fix_url']
			);
			self::assertSame( 'Open Diagnostics', $warning['fix_label'] );

			// Release packages own their warning in release_readiness() and do not duplicate it on edit().
			$release_package    = $this->make_package( 'plugin', 'rel/rel.php', 'Release Plugin', source: PackageSource::RELEASE_ASSET, source_revision: 2, version: '1.0.0' );
			$release_projection = PackageStatusProjection::edit(
				$release_package,
				PackagePagePresenter::plugin(),
				$provider,
				null,
				array(
					'current'     => 'release_asset',
					'selected'    => 'release_asset',
					'unavailable' => false,
				),
				false
			);
			self::assertArrayNotHasKey( 'direct_filesystem_warning', $release_projection );

			// Without manage_options, the Diagnostics link is omitted while keeping the warning copy.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			try {
				$no_cap_projection = PackageStatusProjection::edit(
					$branch_package,
					PackagePagePresenter::plugin(),
					$provider,
					null,
					array(
						'current'     => 'branch',
						'selected'    => 'branch',
						'unavailable' => false,
					),
					false
				);
				self::assertArrayHasKey( 'direct_filesystem_warning', $no_cap_projection );
				self::assertNull( $no_cap_projection['direct_filesystem_warning']['fix_url'] );
				self::assertNull( $no_cap_projection['direct_filesystem_warning']['fix_label'] );
			} finally {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}

			self::assertSame( 0, $GLOBALS['ran_booster_test_fs_method_calls'] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable canary stub file.
			unlink( $stub_file );
		}
	}

	public function test_release_readiness_fails_closed_on_unrecognised_and_installed_header_failure_codes(): void {
		$checked = array(
			'id'         => 11,
			'status'     => 'succeeded',
			'reason'     => 'no_newer_candidate',
			'checked_at' => 1795000000,
		);

		// Installed header invalid / ambiguous map to Gate 2 (installed_identity) as is-error.
		foreach ( array(
			'github_updater_installed_header_invalid'   => 'The installed package header is invalid or unreadable.',
			'github_updater_installed_header_ambiguous' => 'The installed package contains more than one possible WordPress package header.',
		) as $code => $expected_message ) {
			$status = new ReleaseTrackingStatus(
				'plugin',
				'example/example.php',
				'release_asset',
				3,
				'repo-example/example.php',
				'manual',
				new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ),
				null,
				'example',
				'1.0.0',
				'1.0.0',
				false,
				'2026-07-24T20:00:00+00:00',
				'',
				$code,
				'stable'
			);
			$result = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$checked,
				DeploymentPolicy::MANUAL
			);

			self::assertFalse( $result['is_ready'], $code );
			self::assertNotSame( '8 of 8 ready', $result['badge_label'], $code );
			self::assertSame( '7 of 8 ready', $result['badge_label'], $code );
			self::assertSame( 'high', $result['badge_intent'], $code );
			self::assertSame( 'is-ok', $result['gates'][0]['state'], $code );
			self::assertSame( 'installed_identity', $result['gates'][1]['key'], $code );
			self::assertSame( 'is-error', $result['gates'][1]['state'], $code );
			self::assertSame( $expected_message, $result['gates'][1]['message'], $code );
			for ( $i = 2; $i < 8; ++$i ) {
				self::assertSame( 'is-ok', $result['gates'][ $i ]['state'], $code . ' gate ' . $i );
			}
		}

		// Real producer codes and unknown future codes must fail closed (never Ready).
		$fail_closed_cases = array(
			'github_updater_status_unavailable' => array( 'is-warning', 'medium' ),
			'target_is_working_copy'            => array( 'is-error', 'high' ),
			'outcome_uncertain'                 => array( 'is-warning', 'medium' ),
			'remote_release_changed'            => array( 'is-warning', 'medium' ),
			'synthetic_future_failure_code'     => array( 'is-warning', 'medium' ),
		);
		foreach ( $fail_closed_cases as $code => $expected ) {
			list( $expected_state, $expected_intent ) = $expected;
			$status                                   = new ReleaseTrackingStatus(
				'plugin',
				'example/example.php',
				'release_asset',
				3,
				'repo-example/example.php',
				'manual',
				new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ),
				null,
				'example',
				'1.0.0',
				'1.0.0',
				false,
				'2026-07-24T20:00:00+00:00',
				'',
				$code,
				'stable'
			);
			$result                                   = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$checked,
				DeploymentPolicy::MANUAL
			);

			self::assertFalse( $result['is_ready'], $code );
			self::assertNotSame( '8 of 8 ready', $result['badge_label'], $code );
			self::assertSame( '1 of 8 ready', $result['badge_label'], $code );
			self::assertSame( $expected_intent, $result['badge_intent'], $code );
			self::assertSame( 'repository_access', $result['gates'][0]['key'], $code );
			self::assertSame( $expected_state, $result['gates'][0]['state'], $code );
			self::assertFalse( $result['gates'][0]['passed'], $code );
			self::assertSame( 'is-ok', $result['gates'][1]['state'], $code . ' local gate' );
			for ( $i = 2; $i < 8; ++$i ) {
				self::assertSame( 'is-pending', $result['gates'][ $i ]['state'], $code . ' gate ' . $i );
			}
		}
	}

	public function test_release_readiness_resolves_specific_gate_reasons_wrapped_under_generic_failure_codes(): void {
		$checked = array(
			'id'         => 12,
			'status'     => 'rejected',
			'reason'     => 'candidate_rejected',
			'checked_at' => 1795000000,
		);

		$pairings = array(
			array(
				'release_unavailable',
				'release_version_mismatch',
				6,
				'version_header',
				'6 of 8 ready',
				array(
					5 => 'is-ok',
					6 => 'is-error',
					7 => 'is-ok',
				),
			),
			array(
				'release_unavailable',
				'package_header_missing',
				6,
				'version_header',
				'4 of 8 ready',
				array(
					5 => 'is-pending',
					6 => 'is-error',
					7 => 'is-pending',
				),
			),
			array(
				'release_unavailable',
				'package_header_invalid',
				6,
				'version_header',
				'4 of 8 ready',
				array(
					5 => 'is-pending',
					6 => 'is-error',
					7 => 'is-pending',
				),
			),
			array(
				'release_unavailable',
				'package_header_ambiguous',
				6,
				'version_header',
				'4 of 8 ready',
				array(
					5 => 'is-pending',
					6 => 'is-error',
					7 => 'is-pending',
				),
			),
			array(
				'invalid_release_assets',
				'package_update_uri_missing',
				5,
				'update_uri_header',
				'4 of 8 ready',
				array(
					5 => 'is-error',
					6 => 'is-pending',
					7 => 'is-pending',
				),
			),
			array(
				'invalid_release_assets',
				'package_update_uri_invalid',
				5,
				'update_uri_header',
				'6 of 8 ready',
				array(
					5 => 'is-error',
					6 => 'is-ok',
					7 => 'is-ok',
				),
			),
			array(
				'invalid_release_assets',
				'release_version_invalid',
				6,
				'version_header',
				'6 of 8 ready',
				array(
					5 => 'is-ok',
					6 => 'is-error',
					7 => 'is-ok',
				),
			),
			array(
				'invalid_release_assets',
				'package_compatibility_invalid',
				7,
				'site_compatibility',
				'6 of 8 ready',
				array(
					5 => 'is-ok',
					6 => 'is-ok',
					7 => 'is-error',
				),
			),
		);

		foreach ( $pairings as $pairing ) {
			list( $failure_code, $reason_code, $expected_index, $expected_gate, $expected_badge, $group_six_states ) = $pairing;
			$preflight = new ReleaseTrackingPreflight(
				$failure_code,
				'example',
				'2.0.0',
				'https://github.com/owner/example/releases/tag/v2.0.0',
				'v2.0.0',
				'1.9.0',
				'invalid',
				$reason_code
			);
			$status    = new ReleaseTrackingStatus(
				'plugin',
				'example/example.php',
				'release_asset',
				3,
				'repo-example/example.php',
				'manual',
				new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ),
				$preflight,
				'example',
				'1.0.0',
				'2.0.0',
				false,
				'2026-07-24T20:00:00+00:00',
				'',
				$failure_code,
				'stable'
			);
			$label     = $failure_code . ' + ' . $reason_code;
			$result    = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$checked,
				DeploymentPolicy::MANUAL
			);

			self::assertFalse( $result['is_ready'], $label );
			self::assertSame( $expected_badge, $result['badge_label'], $label );
			self::assertSame( 'high', $result['badge_intent'], $label );
			for ( $i = 0; $i < 4; ++$i ) {
				self::assertSame( 'is-ok', $result['gates'][ $i ]['state'], $label . ' prior gate ' . $i );
			}
			self::assertSame( 'zip_folder', $result['gates'][4]['key'], $label . ' gate 5' );
			self::assertSame( 'is-pending', $result['gates'][4]['state'], $label . ' gate 5' );
			self::assertFalse( $result['gates'][4]['passed'], $label . ' gate 5 passed' );
			self::assertSame( $expected_gate, $result['gates'][ $expected_index ]['key'], $label );
			foreach ( $group_six_states as $gate_idx => $expected_state ) {
				self::assertSame( $expected_state, $result['gates'][ $gate_idx ]['state'], $label . ' gate ' . $gate_idx );
			}
		}
	}

	public function test_release_automatic_eligibility_handles_tri_state_facts_and_agrees_with_updater(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/runtime.php';

		$expected_matrix = array(
			array( true, true, true, 'eligible' ),
			array( false, true, false, 'not_immutable' ),
			array( true, false, false, 'not_attested' ),
			array( false, false, false, 'not_immutable' ),
			array( false, null, false, 'not_immutable' ),
			array( null, false, null, 'unknown' ),
			array( null, null, null, 'unknown' ),
			array( true, null, null, 'unknown' ),
			array( null, true, null, 'unknown' ),
		);

		foreach ( $expected_matrix as list( $publication_immutable, $provenance_verified, $expected_eligible, $expected_reason ) ) {
			$updater_verdict = \RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility::evaluate( $publication_immutable, $provenance_verified );
			$verdict         = PackageStatusProjection::release_automatic_eligibility( $publication_immutable, $provenance_verified );
			self::assertSame( $expected_eligible, $verdict['eligible'] );
			self::assertSame( $expected_reason, $verdict['reason'] );
			self::assertSame( $updater_verdict['reason'], $verdict['reason'] );
			self::assertSame( $updater_verdict['eligible'], true === $verdict['eligible'] );

			$warning = PackageStatusProjection::release_not_immutable_warning(
				PackageSource::RELEASE_ASSET,
				DeploymentPolicy::AUTOMATIC,
				$publication_immutable,
				$provenance_verified,
				'1.2.3'
			);
			if ( in_array( $expected_reason, array( 'not_immutable', 'not_attested' ), true ) ) {
				self::assertIsArray( $warning );
				self::assertSame( 'not_immutable', $warning['reason'] );
				self::assertSame(
					'not_attested' === $expected_reason
						? 'Automatic won\'t install 1.2.3: the release provenance isn\'t verified.'
						: 'Automatic won\'t install 1.2.3: the release isn\'t immutable.',
					$warning['message']
				);
				self::assertSame( PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL, $warning['docs_url'] );
			} else {
				self::assertNull( $warning );
			}
		}

		$empty_version_not_attested = PackageStatusProjection::release_not_immutable_warning(
			PackageSource::RELEASE_ASSET,
			DeploymentPolicy::AUTOMATIC,
			true,
			false,
			''
		);
		self::assertIsArray( $empty_version_not_attested );
		self::assertSame(
			'Automatic won\'t install this release: the release provenance isn\'t verified.',
			$empty_version_not_attested['message']
		);
		self::assertTrue( $empty_version_not_attested['docs_external'] );

		$non_github_warning = PackageStatusProjection::release_not_immutable_warning(
			PackageSource::RELEASE_ASSET,
			DeploymentPolicy::AUTOMATIC,
			false,
			false,
			'1.2.3',
			'bb'
		);
		self::assertIsArray( $non_github_warning );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates', $non_github_warning['docs_url'] );
		self::assertSame( 'Mutable release auto-update setting', $non_github_warning['docs_label'] );
		self::assertFalse( $non_github_warning['docs_external'] );

		// Confirm Core's rule agrees with NativePackageUpdater::automatic_eligible() for every boolean pair.
		$updater_class  = new \ReflectionClass( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class );
		$updater_method = $updater_class->getMethod( 'automatic_eligible' );
		$updater        = $updater_class->newInstanceWithoutConstructor();
		$updater_class->getProperty( 'policy' )->setValue( $updater, 'automatic' );

		foreach ( array( false, true ) as $publication_immutable ) {
			foreach ( array( false, true ) as $provenance_verified ) {
				$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
					array(
						'artifact_filename'          => 'example-1.2.3.zip',
						'artifact_identity'          => 'asset-42',
						'artifact_sha256'            => str_repeat( 'a', 64 ),
						'artifact_size'              => 1024,
						'assurance_facts'            => array(
							'exact_artifact_identity'    => true,
							'exact_commit_identity'      => true,
							'exact_reacquisition_supported' => true,
							'exact_release_identity'     => true,
							'provenance_verified'        => $provenance_verified,
							'publication_immutable'      => $publication_immutable,
							'repository_identity_stable' => true,
							'trusted_digest_source'      => true,
						),
						'canonical_update_uri'       => 'https://github.com/owner/example',
						'channel'                    => 'stable',
						'commit_identity'            => str_repeat( 'b', 40 ),
						'installed_package_identity' => 'example/example.php',
						'prerelease'                 => false,
						'provider_code'              => 'github',
						'release_identity'           => '42',
						'repository_identity'        => '123456',
						'repository_locator'         => 'owner/example',
						'tag'                        => 'v1.2.3',
						'target_type'                => 'plugin',
						'version'                    => '1.2.3',
					)
				);
				$verdict    = PackageStatusProjection::release_automatic_eligibility( $publication_immutable, $provenance_verified );
				self::assertSame(
					$updater_method->invoke( $updater, $descriptor ),
					true === $verdict['eligible']
				);
			}
		}
	}

	public function test_edit_projection_projects_release_not_immutable_warning_only_for_automatic_not_immutable_releases(): void {
		$provider = array(
			'default_provider' => 'gh',
			'providers'        => array(
				$this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() ),
			),
		);
		$package  = $this->make_package( 'plugin', 'rel/rel.php', 'Release Plugin', source: PackageSource::RELEASE_ASSET, source_revision: 2, version: '1.0.0' );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		$warned = PackageStatusProjection::edit(
			$package,
			PackagePagePresenter::plugin(),
			$provider,
			null,
			array(
				'current'         => 'release_asset',
				'selected'        => 'release_asset',
				'unavailable'     => false,
				'release_summary' => array(
					'installed_version'     => '1.0.0',
					'latest_version'        => '1.4.0',
					'channel'               => 'stable',
					'update_available'      => true,
					'publication_immutable' => false,
					'provenance_verified'   => false,
				),
			),
			false
		);
		self::assertIsArray( $warned['release_not_immutable_warning'] );
		self::assertSame(
			'Automatic won\'t install 1.4.0: the release isn\'t immutable.',
			$warned['release_not_immutable_warning']['message']
		);

		$unknown = PackageStatusProjection::edit(
			$package,
			PackagePagePresenter::plugin(),
			$provider,
			null,
			array(
				'current'         => 'release_asset',
				'selected'        => 'release_asset',
				'unavailable'     => false,
				'release_summary' => array(
					'installed_version'     => '1.0.0',
					'latest_version'        => '1.4.0',
					'channel'               => 'stable',
					'update_available'      => true,
					'publication_immutable' => null,
					'provenance_verified'   => null,
				),
			),
			false
		);
		self::assertNull( $unknown['release_not_immutable_warning'] );

		$manual = PackageStatusProjection::edit(
			$package,
			PackagePagePresenter::plugin(),
			$provider,
			null,
			array(
				'current'         => 'release_asset',
				'selected'        => 'release_asset',
				'unavailable'     => false,
				'release_summary' => array(
					'installed_version'     => '1.0.0',
					'latest_version'        => '1.4.0',
					'channel'               => 'stable',
					'update_available'      => true,
					'publication_immutable' => false,
					'provenance_verified'   => false,
				),
			),
			false,
			array(),
			array( 'deployment_policy' => 'manual' )
		);
		self::assertNull( $manual['release_not_immutable_warning'] );
	}

	public function test_list_row_decision_5_status_lines_and_release_immutability_warning(): void {
		$provider = $this->provider_row( available: true, deploy: true, webhooks: true, profiles: array() );

		$disabled_plugin = $this->make_package( 'plugin', 'off/off.php', 'Disabled Plugin' );
		$disabled_plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$disabled_theme = $this->make_package( 'theme', 'off-theme', 'Disabled Theme' );
		$disabled_theme->set_deployment_policy( DeploymentPolicy::DISABLED );
		$manual_branch = $this->make_package( 'plugin', 'man/man.php', 'Manual Branch' );
		$working_copy  = $this->make_package( 'plugin', 'wc/wc.php', 'Working Copy' );
		$release_auto  = $this->make_package( 'plugin', 'rel-auto/rel-auto.php', 'Release Auto', source: PackageSource::RELEASE_ASSET, source_revision: 2, version: '1.0.0' );
		$release_auto->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		$row_for = static fn ( Package $package, PackagePagePresenter $presenter, array $ext = array(), bool $is_working_copy = false ): array => PackageStatusProjection::list_row(
			$package,
			$presenter,
			$provider,
			array(),
			array(),
			$ext,
			array(),
			false,
			false,
			$is_working_copy,
			null,
			null,
			array(),
			true
		);

		self::assertSame(
			'Updates are off for this plugin.',
			$row_for( $disabled_plugin, PackagePagePresenter::plugin() )['status_line']
		);
		self::assertSame(
			'Updates are off for this theme.',
			$row_for( $disabled_theme, PackagePagePresenter::theme() )['status_line']
		);
		self::assertSame(
			'Manual: use Reinstall when you\'re ready.',
			$row_for( $manual_branch, PackagePagePresenter::plugin() )['status_line']
		);
		self::assertSame(
			'Working copy: Booster never overwrites these files. Updates are off.',
			$row_for( $working_copy, PackagePagePresenter::plugin(), array(), true )['status_line']
		);

		$not_immutable_row = $row_for(
			$release_auto,
			PackagePagePresenter::plugin(),
			array(
				'channel'               => 'stable',
				'status'                => 'You have version 1.0.0. An update to version 1.2.0 is available.',
				'badges'                => array(),
				'latest_version'        => '1.2.0',
				'publication_immutable' => false,
				'provenance_verified'   => false,
			)
		);
		self::assertIsArray( $not_immutable_row['release_not_immutable_warning'] );
		self::assertSame(
			'Automatic won\'t install 1.2.0: the release isn\'t immutable.',
			$not_immutable_row['release_not_immutable_warning']['message']
		);

		$html = $this->render_index(
			PackagePagePresenter::plugin(),
			array( $release_auto ),
			array( $provider ),
			array(
				'items'       => array(),
				'unavailable' => false,
			),
			array(
				'rel-auto/rel-auto.php' => array(
					'channel'               => 'stable',
					'status'                => 'You have version 1.0.0. An update to version 1.2.0 is available.',
					'badges'                => array(),
					'latest_version'        => '1.2.0',
					'publication_immutable' => false,
					'provenance_verified'   => false,
				),
			),
			array()
		);
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $html );
		self::assertStringContainsString( 'Automatic won&#039;t install 1.2.0: the release isn&#039;t immutable.', $html );
		self::assertStringContainsString( PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL, $html );
		self::assertStringContainsString( '(opens in a new tab)', $html );

		// Unknown immutability facts must never render the warning on the list row.
		$unknown_row = $row_for(
			$release_auto,
			PackagePagePresenter::plugin(),
			array(
				'channel'               => 'stable',
				'status'                => 'You have version 1.0.0. An update to version 1.2.0 is available.',
				'badges'                => array(),
				'latest_version'        => '1.2.0',
				'publication_immutable' => null,
				'provenance_verified'   => null,
			)
		);
		self::assertNull( $unknown_row['release_not_immutable_warning'] );
	}

	public function test_shared_time_helper_formats_past_times_in_site_timezone_and_delegates_visitor_retry_mode(): void {
		$previous_timezone = $GLOBALS['ran_booster_test_timezone'] ?? null;
		$previous_options  = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_test_timezone']        = new \DateTimeZone( 'America/New_York' );
			$GLOBALS['ran_booster_storage_test_options'] = array(
				'date_format' => 'M j, Y',
				'time_format' => 'H:i',
			);

			self::assertSame(
				'<time datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>',
				PackageStatusProjection::site_time_html( '2026-11-21T16:33:07Z' )
			);
			self::assertSame(
				'<time class="ran-booster-overview-activity__time" datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>',
				PackageStatusProjection::site_time_html( '2026-11-21 16:33:07', 'ran-booster-overview-activity__time' )
			);
			$epoch = ( new \DateTimeImmutable( '2026-11-21T16:33:07Z' ) )->getTimestamp();
			self::assertSame(
				'<time datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>',
				PackageStatusProjection::site_time_html( $epoch )
			);
			self::assertSame(
				'raw &lt;text&gt;',
				PackageStatusProjection::site_time_html( 'raw <text>' )
			);
		} finally {
			if ( null === $previous_timezone ) {
				unset( $GLOBALS['ran_booster_test_timezone'] );
			} else {
				$GLOBALS['ran_booster_test_timezone'] = $previous_timezone;
			}
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}
	}

	public function test_activity_and_overview_views_render_utc_timestamps_in_site_format_with_utc_datetime_attribute(): void {
		$previous_timezone = $GLOBALS['ran_booster_test_timezone'] ?? null;
		$previous_options  = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_test_timezone']        = new \DateTimeZone( 'America/New_York' );
			$GLOBALS['ran_booster_storage_test_options'] = array(
				'date_format' => 'M j, Y',
				'time_format' => 'H:i',
			);

			$overview_dashboard_section = 'activity';
			$onboarding                 = array(
				'activity_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
				'activity'     => array(
					'available' => true,
					'records'   => array(
						array(
							'status'    => 'succeeded',
							'sort_at'   => '2026-11-21 16:33:07',
							'operation' => 'branch.check',
						),
					),
				),
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/overview-dashboard.php';
			$overview_html = (string) ob_get_clean();
			self::assertStringContainsString(
				'<time class="ran-booster-overview-activity__time" datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>',
				$overview_html
			);

			$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			$deployment_activity  = array(
				'unavailable'           => false,
				'items'                 => array(
					array(
						'id'                  => 11,
						'activity_record_id'  => 11,
						'record_source'       => 'deployment',
						'state'               => 'succeeded',
						'operation'           => 'deploy',
						'package_type'        => 'plugin',
						'package_slug'        => 'acme/acme.php',
						'provider'            => 'gh',
						'provider_label'      => 'GitHub',
						'source'              => 'manual',
						'correlation_id'      => 'corr-11',
						'requested_ref'       => 'main',
						'resolved_ref'        => 'abcdef1',
						'created_at'          => '2026-11-21 16:33:07',
						'mutation_started_at' => '2026-11-21 16:33:10',
						'finished_at'         => '2026-11-21 16:34:07',
						'resolved_at'         => '2026-11-21 17:00:00',
						'resolved_by'         => 7,
					),
				),
				'package_settings_urls' => array(),
				'package_names'         => array(),
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$attempts_html = (string) ob_get_clean();
			self::assertStringContainsString( '<time datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>', $attempts_html );
			self::assertStringContainsString( '<time datetime="2026-11-21T16:34:07Z">Nov 21, 2026 11:34</time>', $attempts_html );
			self::assertStringContainsString( 'Resolved <time datetime="2026-11-21T17:00:00Z">Nov 21, 2026 12:00</time> by user #7', $attempts_html );
		} finally {
			if ( null === $previous_timezone ) {
				unset( $GLOBALS['ran_booster_test_timezone'] );
			} else {
				$GLOBALS['ran_booster_test_timezone'] = $previous_timezone;
			}
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}
	}

	public function test_parse_utc_timestamp_rejects_invalid_calendar_dates_control_bytes_and_out_of_range_values(): void {
		$invalid_strings = array(
			'2026-02-30T12:00:00Z',
			'2026-02-30T12:00:00+02:00',
			'2026-02-30 12:00:00',
			"2026-11-21T16:33:07Z\0",
			"2026-11-21\0T16:33:07Z",
			'2026-11-21T16:33:07+15:00',
			'2026-11-21T16:33:07+14:30',
			'2026-11-21T16:33:07+02:60',
			'9999-12-31T23:30:00-02:00',
			'0001-01-01T00:30:00+02:00',
		);
		foreach ( $invalid_strings as $invalid ) {
			self::assertNull( PackageStatusProjection::parse_utc_timestamp( $invalid ), 'Expected rejection for: ' . $invalid );
			self::assertStringNotContainsString( '<time', PackageStatusProjection::site_time_html( $invalid ) );
		}
		self::assertNull( PackageStatusProjection::parse_utc_timestamp( 253402300800 ) );
		self::assertNull( PackageStatusProjection::parse_utc_timestamp( -62135596801 ) );
		self::assertSame(
			'<span class="ran-time">2026-02-30T12:00:00+02:00</span>',
			PackageStatusProjection::site_time_html( '2026-02-30T12:00:00+02:00', 'ran-time' )
		);
	}

	public function test_list_row_and_reinstall_eligibility_reflect_unresolved_needs_attention_over_drained_stale_event_rows(): void {
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

		$database                                     = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$token                                        = 'gh:R_alpha:11111111-1111-4111-8111-111111111111';
		$database->management['alpha/alpha.php']      = $token;
		$database->management_rows['alpha/alpha.php'] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_alpha',
			'repository'             => 'org/alpha',
			'branch'                 => 'main',
			'private'                => 1,
			'credential_id'          => 'cred-ok',
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$byte     = 1;
		$attempts = new \RAN\Deployment\DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-19 00:00:00 UTC' ),
			static function ( int $length ) use ( &$byte ): string {
				return str_repeat( chr( $byte++ ), $length );
			},
			$this->createStub( \RAN\Storage\Database::class ),
			configured_max_attempt_rows: 200
		);
		$request  = new \RAN\Deployment\DeploymentRequest(
			'org/alpha',
			'cred-ok',
			true,
			'main',
			'alpha',
			null,
			DeploymentPolicy::AUTOMATIC,
			1,
			null,
			'alpha/alpha.php',
			$token
		);
		$target   = array(
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'provider_repository_id'  => 'R_alpha',
			'requested_ref'           => str_repeat( 'a', 40 ),
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'request'                 => $request,
		);
		$first    = $attempts->admit_webhook_batch( 'gh', 'delivery-1', hash( 'sha256', 'delivery-1' ), array( $target ) )[0];
		$second   = $attempts->admit_webhook_batch( 'gh', 'delivery-2', hash( 'sha256', 'delivery-2' ), array( $target ) )[0];
		self::assertSame( $first->get_id(), $attempts->claim_next()?->get_id() );
		$attention = $attempts->finish( $first->get_id(), \RAN\Deployment\DeploymentOutcome::from_code( \RAN\Deployment\DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		self::assertGreaterThan( $attention->get_id(), $second->get_id() );

		$package = new ProjectionFixturePlugin( 'alpha/alpha.php', 'Alpha', '1.0.0', false );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$package->set_repository( new ManagedRepository( 'gh', 'org/alpha', 'R_alpha', 'main', true, 'cred-ok' ) );
		$package->set_adoption_token( $token );
		$provider = $this->provider_row(
			available: true,
			deploy: true,
			webhooks: true,
			profiles: array(
				array(
					'id'         => 'cred-ok',
					'label'      => 'Valid credential',
					'kind'       => 'token',
					'kind_label' => 'Token',
					'detail'     => '',
					'source'     => 'sidecar',
					'configured' => true,
				),
			)
		);

		$summary     = $attempts->package_activity_summaries(
			'plugin',
			array(
				'alpha/alpha.php' => array(
					'slug'           => 'alpha',
					'adoption_token' => $token,
				),
				'beta/beta.php'   => array(
					'slug'           => 'beta',
					'adoption_token' => 'gh:R_beta:11111111-1111-4111-8111-111111111111',
				),
			)
		)['alpha/alpha.php'];
		$reinstall   = PackageStatusProjection::reinstall_eligibility( $package, $provider, $summary['latest'] );
		$row         = PackageStatusProjection::list_row(
			$package,
			PackagePagePresenter::plugin(),
			$provider,
			array(),
			$summary,
			array(),
			array(),
			false,
			false,
			false,
			null,
			null,
			array(),
			true
		);
		$expected_qs = 'attempt=' . $attention->get_id() . '&reference=' . $attention->get_correlation_id();

		self::assertTrue( $reinstall['needs_attention'] );
		self::assertSame( 'Review the prior deployment in Activity before reinstalling.', $reinstall['disabled_reason'] );
		self::assertSame( 'Needs attention', $row['prominent_status']['label'] ?? null );
		self::assertTrue( $row['reinstall_needs_attention'] );
		self::assertTrue( $row['reinstall_disabled'] );
		self::assertStringContainsString( 'awaiting operator review', (string) $row['status_line'] );
		self::assertStringContainsString( str_replace( '&', '&amp;', $expected_qs ), (string) $row['status_line'] );
		self::assertStringContainsString( $expected_qs, (string) $row['latest_activity_detail_url'] );
		self::assertSame( 'Needs attention', $row['latest_activity_label'] );

		// Edit projection carries the same blocked reinstall eligibility while keeping ordinary Save settings usable (#1838).
		$edit_projection = PackagePagePresenter::plugin()->edit(
			$package,
			array(
				'default_provider' => 'gh',
				'providers'        => array( $provider ),
			),
			null,
			'branch',
			false,
			$attempts
		)['package_edit_projection'];
		self::assertTrue( $edit_projection['can_save_package_settings'] );
		self::assertTrue( $edit_projection['reinstall_eligibility']['needs_attention'] );
		self::assertSame( 'Review the prior deployment in Activity before reinstalling.', $edit_projection['reinstall_eligibility']['disabled_reason'] );

		// After Allow retry resolves the blocking attempt, Reinstall becomes eligible again.
		$attempts->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$resolved_summary = $attempts->package_activity_summary( 'plugin', 'alpha', $token );
		$after_reinstall  = PackageStatusProjection::reinstall_eligibility( $package, $provider, $resolved_summary['latest'] );
		self::assertFalse( $after_reinstall['needs_attention'] );
		self::assertSame( '', $after_reinstall['disabled_reason'] );
	}

	/** @return iterable<string, array{?string, bool, bool, string}> */
	public static function core_status_precedence_provider(): iterable {
		yield 'needs attention over addon status' => array( 'needs_attention', false, false, 'awaiting operator review' );
		yield 'failed attempt over addon status' => array( 'failed', false, false, 'The latest branch deployment failed.' );
		yield 'working copy over addon error badge' => array( null, true, false, 'Working copy: Booster never overwrites these files. Updates are off.' );
		yield 'paused over addon error badge' => array( null, false, true, 'Updates are paused by a' );
	}

	#[DataProvider( 'core_status_precedence_provider' )]
	public function test_core_failure_working_copy_and_paused_status_lines_override_third_party_addon_rows(
		?string $attempt_state,
		bool $working_copy,
		bool $paused,
		string $expected_substring
	): void {
		$package  = $this->make_package( 'plugin', 'beta/beta.php', 'Beta' );
		$activity = null === $attempt_state ? array() : array(
			'latest'          => DeploymentAttempt::from_database(
				array(
					'id'                      => 7,
					'correlation_id'          => str_repeat( 'b', 32 ),
					'source'                  => 'manual',
					'operation'               => 'update',
					'package_type'            => 'plugin',
					'package_slug'            => 'beta',
					'package_source'          => 'branch',
					'package_source_revision' => 1,
					'release_identity'        => null,
					'provider'                => 'gh',
					'provider_repository_id'  => 'R_beta',
					'requested_ref'           => 'main',
					'resolved_ref'            => null,
					'delivery_id'             => null,
					'delivery_digest'         => null,
					'state'                   => $attempt_state,
					'mutation_started_at'     => '2026-10-01 12:00:00',
					'outcome_code'            => 'needs_attention' === $attempt_state ? \RAN\Deployment\DeploymentOutcome::CODE_RESTORATION_UNCERTAIN : \RAN\Deployment\DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE,
					'request_json'            => '{"repository":"acme/beta","credential_id":null,"private":false,"configured_branch":"main","package_slug":"beta","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
					'created_at'              => '2026-10-01 12:00:00',
					'finished_at'             => '2026-10-01 12:00:05',
					'resolved_at'             => null,
					'resolved_by'             => null,
				)
			),
			'last_successful' => null,
		);
		$addon    = array(
			'badges' => array(
				array(
					'label' => 'Add-on error',
					'tone'  => 'error',
				),
			),
			'status' => 'Third-party add-on status override.',
		);
		$row      = PackageStatusProjection::list_row( $package, PackagePagePresenter::plugin(), $this->provider_row( true, true, true, array() ), array(), $activity, $addon, array(), $paused, false, $working_copy, null, null, array(), true );

		self::assertStringContainsString( $expected_substring, (string) $row['status_line'] );
		self::assertStringNotContainsString( 'Third-party add-on status override.', (string) $row['status_line'] );
	}

	/**
	 * @param list<Package>            $packages
	 * @param list<callable>           $row_filters
	 * @param list<callable>           $action_filters
	 * @return array<string, mixed>
	 */
	private function run_filtered_plugin_index( array $packages, array $row_filters, array $action_filters = array() ): array {
		$prev_rows    = $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] ?? null;
		$prev_actions = $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] ?? null;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] = $row_filters;
		if ( array() !== $action_filters ) {
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] = $action_filters;
		}
		try {
			$deployments = new DeploymentAdminPresenter( attempts: new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase() ) );
			return PackagePagePresenter::plugin()->index(
				$packages,
				array(),
				array(
					'search'    => '',
					'provider'  => '',
					'source'    => '',
					'policy'    => '',
					'attention' => '',
				),
				$deployments
			);
		} finally {
			if ( null === $prev_rows ) {
				unset( $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] );
			} else {
				$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] = $prev_rows;
			}
			if ( null === $prev_actions ) {
				unset( $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] );
			} else {
				$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] = $prev_actions;
			}
		}
	}

	public function test_malformed_addon_row_or_action_is_isolated_without_dropping_core_release_status_or_actions(): void {
		$release_pkg = $this->make_package( 'plugin', 'rel/rel.php', 'Release Plugin', source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$branch_pkg  = $this->make_package( 'plugin', 'br/br.php', 'Branch Plugin' );
		$controls    = $this->release_controls(
			new StrictBatchReleaseTrackingFacade(
				array(
					'rel/rel.php' => $this->release_status( 'plugin', 'rel/rel.php', update_available: true ),
				)
			)
		);
		$index       = $this->run_filtered_plugin_index(
			array( $release_pkg, $branch_pkg ),
			array(
				static function ( array $rows ): array {
					$rows['rel/rel.php'] = 'corrupted-scalar';
					return $rows;
				},
				array( $controls, 'filter_management_rows' ),
				static function ( array $rows ): array {
					$rows['rel/rel.php']['badges'][] = array(
						'label' => 'Broken badge',
						'tone'  => 'not-a-valid-tone',
					);
					$rows['rel/rel.php']['badges'][] = array(
						'label' => 'Add-on note',
						'tone'  => 'info',
					);
					$rows['rel/rel.php']['extra']    = 'unexpected';
					$rows['rel/rel.php']['status']   = 'Add-on status override.';
					$rows['rel/rel.php']['channel']  = 'prerelease';
					$rows['br/br.php']               = array(
						'badges' => array(
							array(
								'label' => 'Broken',
								'tone'  => 'not-a-valid-tone',
							),
						),
						'status' => '',
					);
					$rows['rogue/rogue.php']         = array(
						'badges' => array(),
						'status' => 'Unexpected key.',
					);
					return $rows;
				},
			),
			array(
				array( $controls, 'filter_management_actions' ),
				static function ( array $actions ): array {
					$actions['bad-addon:broken'] = array(
						'label' => '',
						'type'  => 'invalid',
					);
					return $actions;
				},
			)
		);

		$rel_row = $index['package_extension_rows']['rel/rel.php'] ?? array();
		self::assertSame( 'You have version 1.0.0. An update to version 1.1.0 is available.', $rel_row['status'] ?? null );
		self::assertSame( 'stable', $rel_row['channel'] ?? null );
		self::assertFalse( $rel_row['core_release_error'] ?? true );
		self::assertSame(
			array(
				array(
					'label' => 'Update available',
					'tone'  => 'pending',
				),
				array(
					'label' => 'Add-on note',
					'tone'  => 'info',
				),
			),
			$rel_row['badges'] ?? null
		);
		self::assertSame( array(), $index['package_extension_rows']['br/br.php']['badges'] ?? null );
		self::assertArrayNotHasKey( 'rogue/rogue.php', $index['package_extension_rows'] );
		self::assertArrayHasKey( 'ran-booster-release:native-update', $index['package_extension_actions']['rel/rel.php'] ?? array() );
		self::assertArrayNotHasKey( 'bad-addon:broken', $index['package_extension_actions']['rel/rel.php'] ?? array() );
	}

	/** @return iterable<string, array{string, bool, bool, string, bool}> */
	public static function release_core_precedence_provider(): iterable {
		yield 'working copy keeps Core line despite add-on error badge and status' => array(
			'',
			true,
			false,
			'Working copy: Booster never overwrites these files. Updates are off.',
			false,
		);
		yield 'paused release keeps Core paused line despite add-on error badge' => array(
			'',
			false,
			true,
			'Updates are paused by a',
			false,
		);
		yield 'failing release keeps Core failure sentence and Advanced link despite add-on override' => array(
			'no_matching_release',
			false,
			false,
			'ran_booster_open_advanced=1#ran-booster-advanced-source-settings',
			true,
		);
	}

	#[DataProvider( 'release_core_precedence_provider' )]
	public function test_addon_error_badge_and_status_do_not_suppress_working_copy_or_overwrite_core_release_failure(
		string $failure_code,
		bool $working_copy,
		bool $paused,
		string $expected_substring,
		bool $expect_core_release_error
	): void {
		$release_pkg = $this->make_package( 'plugin', 'rel/rel.php', 'Release Plugin', source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$controls    = $this->release_controls(
			new StrictBatchReleaseTrackingFacade(
				array(
					'rel/rel.php' => $this->release_status( 'plugin', 'rel/rel.php', failure_code: $failure_code ),
				)
			)
		);
		$index       = $this->run_filtered_plugin_index(
			array( $release_pkg ),
			array(
				static function ( array $rows ): array {
					$rows['rel/rel.php']['status'] = 'Early add-on override.';
					return $rows;
				},
				array( $controls, 'filter_management_rows' ),
				static function ( array $rows ): array {
					$rows['rel/rel.php']['badges'][] = array(
						'label' => 'Add-on error',
						'tone'  => 'error',
					);
					$rows['rel/rel.php']['status']   = 'Late add-on override.';
					return $rows;
				},
			)
		);

		$ext_row = $index['package_extension_rows']['rel/rel.php'] ?? array();
		self::assertSame( $expect_core_release_error, $ext_row['core_release_error'] ?? null );
		$row = PackageStatusProjection::list_row( $release_pkg, PackagePagePresenter::plugin(), $this->provider_row( true, true, true, array() ), array(), array(), $ext_row, array(), $paused, false, $working_copy, null, null, array(), true );
		self::assertStringContainsString( $expected_substring, (string) $row['status_line'] );
		self::assertStringNotContainsString( 'Early add-on override.', (string) $row['status_line'] );
		self::assertStringNotContainsString( 'Late add-on override.', (string) $row['status_line'] );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused test fixture beside its tests.
final class ProjectionFixturePlugin extends Plugin {
	private bool $unknown_privacy;

	public function __construct( string $file = '', string $name = 'Example Plugin', string $version = '1.0.0', bool $unknown_privacy = false ) {
		$this->file            = $file;
		$this->name            = $name;
		$this->version         = $version;
		$this->unknown_privacy = $unknown_privacy;
	}

	public function is_private(): ?bool {
		return $this->unknown_privacy ? null : parent::is_private();
	}

	public function get_private(): ?bool {
		return $this->is_private();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused test fixture beside its tests.
final class ProjectionFixtureTheme extends Theme {
	private bool $unknown_privacy;

	public function __construct( string $stylesheet = '', string $name = 'Example Theme', string $version = '1.0.0', bool $unknown_privacy = false ) {
		$this->stylesheet      = $stylesheet;
		$this->name            = $name;
		$this->version         = $version;
		$this->unknown_privacy = $unknown_privacy;
	}

	public function is_private(): ?bool {
		return $this->unknown_privacy ? null : parent::is_private();
	}

	public function get_private(): ?bool {
		return $this->is_private();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused test fixture beside its tests.
final class StrictBatchReleaseTrackingFacade extends NativeReleaseTrackingFacade {

	/** @var list<int> */
	public array $batch_sizes = array();

	public int $single_status_reads = 0;

	/**
	 * @param array<string, ReleaseTrackingStatus> $statuses
	 * @param list<string>                         $throwing_identifiers
	 */
	public function __construct(
		private readonly array $statuses,
		private readonly array $throwing_identifiers = array()
	) {
	}

	public function status( string $type, string $identifier ): ReleaseTrackingStatus {
		unset( $type );
		++$this->single_status_reads;
		if ( in_array( $identifier, $this->throwing_identifiers, true ) ) {
			throw new RuntimeException( 'Simulated per-row status failure.' );
		}
		if ( ! isset( $this->statuses[ $identifier ] ) ) {
			throw new RuntimeException( 'Missing status fixture for ' . $identifier );
		}

		return $this->statuses[ $identifier ];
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

	public function nonce_action(
		string $operation,
		string $type,
		string $identifier,
		int $source_revision,
		string $channel = ''
	): string {
		return implode( '|', array( 'release', $operation, $type, $identifier, (string) $source_revision, $channel ) );
	}

	public function preflight(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel
	): ?ReleaseTrackingPreflight {
		unset( $type, $identifier, $expected_source_revision, $channel );

		return null;
	}

	public function enable(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $confirmed_older_release_identity = '',
		string $confirmed_older_release_tag = '',
		?array $confirmed_release = null
	): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision, $channel, $confirmed_older_release_identity, $confirmed_older_release_tag, $confirmed_release );

		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}

	public function change_channel(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel
	): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision, $channel );

		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}

	public function refresh(
		string $type,
		string $identifier,
		int $expected_source_revision
	): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision );

		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}

	public function return_to_branch(
		string $type,
		string $identifier,
		int $expected_source_revision,
		?array $confirmed_return = null
	): ReleaseTrackingResult {
		unset( $type, $identifier, $expected_source_revision, $confirmed_return );

		return ReleaseTrackingResult::failed( 'not_implemented', 'Not implemented.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused test fixture beside its tests.
final class ProjectionProspectiveReleaseDouble extends NativeProspectiveReleaseFacade {
	public function __construct() {}

	public function nonce_action(
		string $operation,
		string $type,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $connect = false
	): string {
		unset( $connect );

		return 'prospective|' . $operation . '|' . $type . '|' . ( $expected_identifier ?? '' ) . '|' . $initial_policy->value;
	}

	/** @return list<string> */
	public function supported_provider_codes( string $type ): array {
		unset( $type );

		return array( 'gh' );
	}

	/**
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function list_candidates(
		string $type,
		array $repository_request,
		string $channel
	): ProspectiveReleaseResult {
		unset( $type, $repository_request, $channel );

		return ProspectiveReleaseResult::failure( 'not_implemented' );
	}

	/**
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function inspect(
		string $type,
		array $repository_request,
		string $release_id,
		string $tag,
		string $channel,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $connect = false
	): ProspectiveReleaseResult {
		unset( $type, $repository_request, $release_id, $tag, $channel, $expected_identifier, $initial_policy, $connect );

		return ProspectiveReleaseResult::failure( 'not_implemented' );
	}

	/**
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function install(
		string $type,
		array $repository_request,
		string $release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $connect = false,
		bool $confirm_older = false,
		bool $confirm_replace = true
	): ProspectiveReleaseResult {
		unset( $type, $repository_request, $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $initial_policy, $connect, $confirm_older, $confirm_replace );

		return ProspectiveReleaseResult::failure( 'not_implemented' );
	}
}
