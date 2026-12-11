<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Logging/LoggingWordPressFunctions.php';
require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once __DIR__ . '/../Support/ProspectiveReleaseFacadeWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\ReleaseManagement\ProspectiveReleaseOperations;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PreparedArtifact;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\UnreadSecretCanary;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;

final class ProspectiveOneShotInstallWiringTest extends TestCase {
	private const FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var list<string> */
	private array $temp_files = array();

	#[Before]
	public function reset_state(): void {
		ReleaseManagementFixture::reset_word_press();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
	}

	#[After]
	public function cleanup_state(): void {
		foreach ( $this->temp_files as $path ) {
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary archive cleanup.
				unlink( $path );
			}
		}
		$this->temp_files = array();
		unset(
			$GLOBALS['ran_booster_prospective_options'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks']
		);
	}

	public function test_one_shot_provider_codes_and_localized_config_distinguish_one_shot_and_two_step_providers(): void {
		$gh_provider   = $this->create_two_step_provider( 'gh', 'GitHub' );
		$acme_provider = $this->create_one_shot_provider( 'acme', 'Acme' );
		$env           = $this->build_environment( array( $gh_provider, $acme_provider ) );

		self::assertSame( array( 'acme', 'gh' ), $env['operations']->supported_provider_codes( 'plugin' ) );
		self::assertSame( array( 'acme' ), $env['operations']->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array( 'acme' ), $env['operations']->one_shot_provider_codes( 'theme' ) );
		self::assertSame( array(), $env['operations']->one_shot_provider_codes( 'invalid' ) );

		$_GET['page'] = 'ran-booster-plugins-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test screen fixture.
		$env['controls']->enqueue_prospective_assets();

		$localized = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $localized );
		self::assertSame( array( 'acme', 'gh' ), $localized['supportedProviders'] );
		self::assertSame( array( 'acme' ), $localized['oneShotProviders'] );
		self::assertSame(
			array(
				'disabled'  => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::DISABLED ),
				'manual'    => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'automatic' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ),
			),
			$localized['nonces']['installOneShot']
		);

		// When only non-one-shot providers are registered (e.g. github-provider beta.32), oneShotProviders and nonces stay empty.
		ReleaseManagementFixture::reset_word_press();
		$two_step_only = $this->build_environment( array( $this->create_two_step_provider( 'gh', 'GitHub' ) ) );
		$_GET['page']  = 'ran-booster-themes-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test screen fixture.
		$two_step_only['controls']->enqueue_prospective_assets();

		$localized_two_step = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $localized_two_step );
		self::assertSame( array( 'gh' ), $localized_two_step['supportedProviders'] );
		self::assertSame( array(), $localized_two_step['oneShotProviders'] );
		self::assertSame( array(), $localized_two_step['nonces']['installOneShot'] );
	}

	public function test_partial_provider_with_one_shot_acquirer_but_missing_prospective_capabilities_is_rejected_everywhere(): void {
		$one_shot_calls = 0;
		$partial        = $this->createStubForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				RepositoryReleaseInspector::class,
				RepositoryReleaseAcquirer::class,
				RepositoryReleaseOneShotAcquirer::class,
				RepositoryReleaseMetadata::class,
				RepositoryReleaseNativeTargets::class,
			)
		);
		$this->configure_provider_basics( $partial, 'partial', 'Partial' );
		$partial->method( 'acquire_release_one_shot' )->willReturnCallback(
			static function () use ( &$one_shot_calls ): never {
				++$one_shot_calls;
				throw new \RuntimeException( 'partial provider must never be admitted for one-shot install' );
			}
		);
		self::assertInstanceOf( RepositoryProvider::class, $partial );

		$env = $this->build_environment( array( $partial ) );

		// Omitted from both facade and operations one_shot_provider_codes().
		self::assertSame( array(), $env['facade']->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array(), $env['operations']->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array(), $env['operations']->supported_provider_codes( 'plugin' ) );

		// Refused at install_one_shot() POST admission before provider invocation.
		$nonce   = 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL );
		$outcome = $env['controls']->process_prospective_request(
			'install',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => $nonce,
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'ran_booster'                       => array(
					'provider'               => 'partial',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => 'manual',
				),
			)
		);

		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'unsupported_provider', $outcome['code'] );
		self::assertSame( 0, $one_shot_calls );
	}

	public function test_enqueue_prospective_assets_withholds_one_shot_nonces_without_install_capability_or_when_file_mods_disabled(): void {
		$acme = $this->create_one_shot_provider( 'acme', 'Acme' );
		$env  = $this->build_environment( array( $acme ) );

		$cases = array(
			'missing install_plugins on plugins create' => array( 'ran-booster-plugins-create', array( 'install_plugins' ), true ),
			'missing install_themes on themes create'   => array( 'ran-booster-themes-create', array( 'install_themes' ), true ),
			'missing manage_options on plugins create'  => array( 'ran-booster-plugins-create', array( 'manage_options' ), true ),
			'file mods disabled on plugins create'      => array( 'ran-booster-plugins-create', array(), false ),
		);

		foreach ( $cases as $label => $case ) {
			ReleaseManagementFixture::reset_word_press();
			$GLOBALS['ran_booster_package_mutation_guard_file_mods']            = $case[2];
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = $case[1];
			$_GET['page'] = $case[0]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test screen fixture.

			$env['controls']->enqueue_prospective_assets();

			$localized = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
			self::assertIsArray( $localized, $label );
			self::assertSame( array( 'acme' ), $localized['oneShotProviders'], $label );
			self::assertSame( array(), $localized['nonces']['installOneShot'], $label );
		}
	}

	public function test_execute_one_shot_install_succeeds_without_inspect_or_fingerprint_and_rejects_connect_and_wrong_policy_nonce(): void {
		$inspect_calls  = 0;
		$one_shot_calls = 0;
		$acme           = $this->create_one_shot_provider(
			'acme',
			'Acme',
			on_inspect: static function () use ( &$inspect_calls ): never {
				++$inspect_calls;
				throw new \RuntimeException( 'inspect must not run for one-shot install' );
			},
			on_one_shot: function () use ( &$one_shot_calls ): RepositoryReleaseOneShotAcquisition {
				++$one_shot_calls;
				return new RepositoryReleaseOneShotAcquisition(
					new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'c', 40 ), 'example', 'example.php', self::FINGERPRINT ),
					$this->make_artifact( 'example', 'example.php', '1.2.3' )
				);
			}
		);
		$gh             = $this->create_two_step_provider( 'gh', 'GitHub' );
		$env            = $this->build_environment( array( $gh, $acme ) );
		$repo           = array(
			'provider'               => 'acme',
			'repository'             => 'owner/example',
			'provider_repository_id' => 'repo-42',
		);
		$listing_proof  = $this->listing_proof_for( $env['operations'], 'plugin', $repo );

		// Connect identifier is always refused for install_one_shot.
		$connect_refusal = $env['operations']->execute(
			'install_one_shot',
			'plugin',
			$repo,
			'42',
			'v1.2.3',
			'',
			'stable',
			'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			DeploymentPolicy::MANUAL,
			'example/example.php',
			false,
			false,
			'',
			'',
			$listing_proof
		);
		self::assertFalse( $connect_refusal['successful'] );
		self::assertSame( 'invalid_request', $connect_refusal['code'] );
		self::assertSame( 0, $one_shot_calls );

		// Wrong policy nonce is refused before provider acquisition.
		$wrong_policy = $env['operations']->execute(
			'install_one_shot',
			'plugin',
			$repo,
			'42',
			'v1.2.3',
			'',
			'stable',
			'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			DeploymentPolicy::AUTOMATIC,
			null,
			false,
			false,
			'',
			'',
			$listing_proof
		);
		self::assertFalse( $wrong_policy['successful'] );
		self::assertSame( 'forbidden', $wrong_policy['code'] );
		self::assertSame( 0, $one_shot_calls );

		// Non-one-shot provider returns unsupported_provider.
		$unsupported = $env['operations']->execute(
			'install_one_shot',
			'plugin',
			array(
				'provider'               => 'gh',
				'repository'             => 'owner/example',
				'provider_repository_id' => 'repo-42',
			),
			'42',
			'v1.2.3',
			'',
			'stable',
			'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			DeploymentPolicy::MANUAL
		);
		self::assertFalse( $unsupported['successful'] );
		self::assertSame( 'unsupported_provider', $unsupported['code'] );

		// Valid one-shot install with genuine empty artifact identity/digest succeeds with signed listing proof.
		$installed = $env['operations']->execute(
			'install_one_shot',
			'plugin',
			$repo,
			'42',
			'v1.2.3',
			'',
			'stable',
			'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ),
			DeploymentPolicy::AUTOMATIC,
			null,
			false,
			false,
			'',
			'',
			$listing_proof
		);
		self::assertTrue( $installed['successful'] );
		self::assertSame( 'installed', $installed['code'] );
		self::assertSame( 'example/example.php', $installed['identifier'] );
		self::assertSame( '1.2.3', $installed['data']['version'] ?? null );
		self::assertSame( self::FINGERPRINT, $installed['data']['fingerprint'] ?? null );
		self::assertSame( 0, $inspect_calls );
		self::assertSame( 1, $one_shot_calls );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $env['adopted_policy'] );
	}

	/** @return array<string, array{string, ?string}> */
	public static function one_shot_rejection_reasons(): array {
		return array(
			'digest missing'            => array( 'digest_missing', null ),
			'package asset missing'     => array( 'package_asset_missing', 'package_asset_missing' ),
			'package asset ambiguous'   => array( 'package_asset_ambiguous', 'package_asset_ambiguous' ),
			'download digest mismatch'  => array( 'download_digest_mismatch', null ),
			'archive too large'         => array( 'package_archive_too_large', null ),
			'archive path unsafe'       => array( 'package_archive_path_unsafe', null ),
			'archive unreadable'        => array( 'package_archive_unreadable', null ),
			'update uri missing'        => array( 'package_update_uri_missing', null ),
			'compatibility invalid'     => array( 'package_compatibility_invalid', null ),
			'release version invalid'   => array( 'release_version_invalid', null ),
			'release version mismatch'  => array( 'release_version_mismatch', null ),
			'package header invalid'    => array( 'package_header_invalid', null ),
			'package identity mismatch' => array( 'package_identity_mismatch', null ),
			'release identity mismatch' => array( 'release_identity_mismatch', null ),
		);
	}

	#[DataProvider( 'one_shot_rejection_reasons' )]
	public function test_execute_one_shot_preserves_all_one_shot_rejection_reasons( string $reason, ?string $carried_failure ): void {
		$acme = $this->create_one_shot_provider(
			'acme',
			'Acme',
			on_one_shot: static function () use ( $reason, $carried_failure ): never {
				throw RepositoryReleaseAcquisitionRejected::incompatible(
					$reason,
					null === $carried_failure ? null : new ProviderFailure( $carried_failure )
				);
			}
		);
		$env  = $this->build_environment( array( $acme ) );
		$repo = array(
			'provider'               => 'acme',
			'repository'             => 'owner/example',
			'provider_repository_id' => 'repo-42',
		);

		$outcome = $env['operations']->execute(
			'install_one_shot',
			'plugin',
			$repo,
			'42',
			'v1.2.3',
			'',
			'stable',
			'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			DeploymentPolicy::MANUAL,
			null,
			false,
			false,
			'',
			'',
			$this->listing_proof_for( $env['operations'], 'plugin', $repo )
		);

		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'release_invalid', $outcome['code'] );
		self::assertSame( $reason, $outcome['data']['rejection_reason'] ?? null );
	}

	public function test_controls_one_shot_submit_routes_through_facade_enforces_nonce_and_redirects(): void {
		$acme = $this->create_one_shot_provider(
			'acme',
			'Acme',
			on_one_shot: fn (): RepositoryReleaseOneShotAcquisition => new RepositoryReleaseOneShotAcquisition(
				new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'c', 40 ), 'example', 'example.php', self::FINGERPRINT ),
				$this->make_artifact( 'example', 'example.php', '1.2.3' )
			)
		);
		$env  = $this->build_environment( array( $acme ) );

		// Wrong policy nonce stops before touching credential/repository fields.
		$forged = $env['controls']->process_prospective_request(
			'install',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'ran_booster'                       => array(
					'deployment_policy' => 'automatic',
					'credential_id'     => new UnreadSecretCanary(),
					'repository'        => new UnreadSecretCanary(),
				),
			)
		);
		self::assertFalse( $forged['successful'] );
		self::assertSame( 'invalid_request', $forged['code'] );

		// Connect submission cannot use one-shot mode.
		$connect_attempt = $env['controls']->process_prospective_request(
			'install',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'ran_booster'                       => array(
					'connect'           => 'example/example.php',
					'deployment_policy' => 'manual',
					'provider'          => 'acme',
					'repository'        => 'owner/example',
				),
			)
		);
		self::assertFalse( $connect_attempt['successful'] );
		self::assertSame( 'invalid_request', $connect_attempt['code'] );

		// Unknown install mode fails closed.
		$bogus_mode = $env['controls']->process_prospective_request(
			'install',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'fast_path',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			)
		);
		self::assertFalse( $bogus_mode['successful'] );
		self::assertSame( 'invalid_request', $bogus_mode['code'] );

		// Valid one-shot POST installs and redirects to package settings.
		$repo          = array(
			'provider'               => 'acme',
			'repository'             => 'owner/example',
			'provider_repository_id' => 'repo-42',
		);
		$listing_proof = $this->listing_proof_for( $env['operations'], 'plugin', $repo );
		$redirect      = $env['controls']->process_prospective_install_redirect(
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::DISABLED ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $listing_proof,
				'ran_booster'                       => array(
					'provider'               => 'acme',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => 'disabled',
				),
			)
		);
		self::assertStringContainsString( 'page=ran-booster-plugins', $redirect );
		self::assertStringContainsString( 'package=example/example.php', $redirect );
		self::assertStringContainsString( 'ran_booster_release_result=installed', $redirect );
		self::assertStringContainsString( 'ran_booster_release_success=1', $redirect );
		self::assertSame( DeploymentPolicy::DISABLED, $env['adopted_policy'] );

		// With install_another=1, one-shot install redirects back to the Install form.
		$env_another   = $this->build_environment( array( $acme ) );
		$another_redir = $env_another['controls']->process_prospective_install_redirect(
			array(
				'expected_type'                       => 'plugin',
				'ran_booster_release_install_mode'    => 'one_shot',
				'ran_booster_release_install_another' => '1',
				'ran_booster_release_install_nonce'   => 'nonce-for-' . $env_another['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'release_id'                          => '42',
				'release_tag'                         => 'v1.2.3',
				'release_channel'                     => 'stable',
				'release_listing_proof'               => $this->listing_proof_for( $env_another['operations'], 'plugin', $repo ),
				'ran_booster'                         => array(
					'provider'               => 'acme',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => 'manual',
				),
			)
		);
		self::assertStringContainsString( 'page=ran-booster-plugins-create', $another_redir );
		self::assertStringContainsString( 'ran_booster_release_result=installed', $another_redir );
		self::assertStringContainsString( 'ran_booster_release_success=1', $another_redir );
	}

	public function test_controls_one_shot_prg_redirect_renders_package_type_mismatch_link_already_installed_and_archive_errors(): void {
		// 1. #1534 wrong package type (plugin Install form receives a theme release ZIP).
		$acme_mismatch = $this->create_one_shot_provider(
			'acme',
			'Acme',
			on_inspect: static fn ( string $type ): RepositoryReleaseInspection => 'theme' === $type
				? new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'd', 40 ), 'example-theme', 'style.css', self::FINGERPRINT )
				: throw RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' ),
			on_one_shot: static function (): never {
				throw RepositoryReleaseAcquisitionRejected::incompatible( 'package_header_missing' );
			}
		);
		$env_mismatch  = $this->build_environment( array( $acme_mismatch ) );
		$repo          = array(
			'provider'               => 'acme',
			'repository'             => 'owner/example',
			'provider_repository_id' => 'repo-42',
		);
		$redirect      = $env_mismatch['controls']->process_prospective_install_redirect(
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env_mismatch['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $this->listing_proof_for( $env_mismatch['operations'], 'plugin', $repo ),
				'ran_booster'                       => array(
					'provider'               => 'acme',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => 'manual',
				),
			)
		);

		self::assertStringContainsString( 'page=ran-booster-plugins-create', $redirect );
		self::assertStringContainsString( 'ran_booster_release_result=package_type_mismatch', $redirect );
		$notice = $this->render_redirect_notice( $env_mismatch['controls'], $redirect );
		self::assertStringContainsString( 'This repository holds a theme.', $notice );
		self::assertStringContainsString( 'page=ran-booster-themes-create&amp;provider=acme&amp;return_repository=owner%2Fexample', $notice );
		self::assertStringContainsString( '>Install a theme</a>', $notice );

		// Tampered other_repository invalidates the signed PRG nonce.
		$tampered = str_replace( 'owner%2Fexample', 'evil%2Frepo', $redirect );
		self::assertSame( '', $this->render_redirect_notice( $env_mismatch['controls'], $tampered ) );

		// 2. Already installed package renders package_already_exists guidance.
		$acme_existing = $this->create_one_shot_provider(
			'acme',
			'Acme',
			on_one_shot: fn (): RepositoryReleaseOneShotAcquisition => new RepositoryReleaseOneShotAcquisition(
				new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'c', 40 ), 'example', 'example.php', self::FINGERPRINT ),
				$this->make_artifact( 'example', 'example.php', '1.2.3' )
			)
		);
		$env_existing  = $this->build_environment( array( $acme_existing ), already_installed: true );
		$existing_url  = $env_existing['controls']->process_prospective_install_redirect(
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env_existing['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $this->listing_proof_for( $env_existing['operations'], 'plugin', $repo ),
				'ran_booster'                       => array(
					'provider'               => 'acme',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => 'manual',
				),
			)
		);
		self::assertStringContainsString( 'ran_booster_release_result=package_already_exists', $existing_url );
		self::assertStringContainsString(
			'That plugin or theme is already installed or managed. No package was overwritten.',
			$this->render_redirect_notice( $env_existing['controls'], $existing_url )
		);

		// 3. Archive verification failure (download_digest_mismatch) maps to its diagnostic notice.
		$acme_digest = $this->create_one_shot_provider(
			'acme',
			'Acme',
			on_one_shot: static function (): never {
				throw RepositoryReleaseAcquisitionRejected::incompatible( 'download_digest_mismatch' );
			}
		);
		$env_digest  = $this->build_environment( array( $acme_digest ) );
		$digest_url  = $env_digest['controls']->process_prospective_install_redirect(
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env_digest['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $this->listing_proof_for( $env_digest['operations'], 'plugin', $repo ),
				'ran_booster'                       => array(
					'provider'               => 'acme',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => 'manual',
				),
			)
		);
		self::assertStringContainsString( 'ran_booster_release_result=download_digest_mismatch', $digest_url );
		self::assertStringContainsString(
			'The downloaded ZIP does not match the published digest.',
			$this->render_redirect_notice( $env_digest['controls'], $digest_url )
		);
	}

	/**
	 * @param list<RepositoryProvider> $providers
	 * @return array{
	 *   facade: NativeProspectiveReleaseFacade,
	 *   operations: ProspectiveReleaseOperations,
	 *   controls: ReleaseManagementControls,
	 *   adopted_policy: ?DeploymentPolicy
	 * }
	 */
	private function build_environment( array $providers, bool $already_installed = false ): array {
		$installed      = $already_installed;
		$adopted_policy = null;
		$plugin         = new class() extends Plugin {
			public function __construct() {
				$this->file = 'example/example.php';
				$this->name = 'Example';
			}

			public function get_version(): string {
				return '1.2.3';
			}
		};

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static function () use ( &$installed ): bool {
				return $installed;
			}
		);
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $plugin );
		$plugins->method( 'adopt_release' )->willReturnCallback(
			static function ( Plugin $adopted ) use ( &$adopted_policy ): PackageMutationResult {
				$adopted_policy = $adopted->get_deployment_policy();
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);

		$executor = $this->createStub( WordPressCorePackageExecutor::class );
		$executor->method( 'install_plugin' )->willReturnCallback(
			static function () use ( &$installed ): CorePackageExecutionResult {
				$installed = true;
				return CorePackageExecutionResult::succeeded();
			}
		);

		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-1' );
		$lock->method( 'current_token' )->willReturn( 'lock-1' );
		$lock->method( 'release' )->willReturn( true );

		$source_guard_db = new class() {
			public string $last_error = '';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return array();
			}
		};
		$source_guard    = new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) );
		$registry        = new ProviderRegistry( $providers );
		$resolver        = new PackageRepositoryRequestResolver( $registry );
		$reader          = new ProspectiveReleaseCandidateReader( $resolver, $registry );
		$facade          = new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$lock,
			$registry,
			can_manage: static fn (): bool => true,
			verify_nonce: static fn ( string $nonce, string $action ): bool => 'nonce-for-' . $action === $nonce,
			current_user_id: static fn (): int => 7,
			source_guard: $source_guard,
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => $already_installed
		);
		$operations      = new ProspectiveReleaseOperations( $facade, array( $reader, 'read' ) );
		$tracking        = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls        = new ReleaseManagementControls(
			$tracking,
			$facade,
			array( $reader, 'read' ),
			$tracking
		);

		return array(
			'facade'         => $facade,
			'operations'     => $operations,
			'controls'       => $controls,
			'adopted_policy' => &$adopted_policy,
		);
	}

	private function create_two_step_provider( string $code, string $label ): RepositoryProvider {
		$provider = $this->createStubForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				RepositoryReleaseCandidateListing::class,
				RepositoryReleaseInspector::class,
				RepositoryReleaseAcquirer::class,
				RepositoryReleaseMetadata::class,
				RepositoryReleaseNativeTargets::class,
			)
		);
		$this->configure_provider_basics( $provider, $code, $label );
		self::assertInstanceOf( RepositoryProvider::class, $provider );

		return $provider;
	}

	/**
	 * @param (callable(string): RepositoryReleaseInspection)|null $on_inspect
	 * @param (callable(): RepositoryReleaseOneShotAcquisition)|null $on_one_shot
	 */
	private function create_one_shot_provider(
		string $code,
		string $label,
		?callable $on_inspect = null,
		?callable $on_one_shot = null,
		?RepositoryReleaseCandidateList $candidates = null
	): RepositoryProvider {
		$provider = $this->createStubForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				RepositoryReleaseCandidateListing::class,
				RepositoryReleaseInspector::class,
				RepositoryReleaseAcquirer::class,
				RepositoryReleaseOneShotAcquirer::class,
				RepositoryReleaseMetadata::class,
				RepositoryReleaseNativeTargets::class,
			)
		);
		$this->configure_provider_basics( $provider, $code, $label );
		$provider->method( 'list_release_candidates' )->willReturn(
			$candidates ?? new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate(
						'42',
						'v1.2.3',
						'1.2.3',
						false,
						'2026-12-10T00:00:00Z',
						array( 'example.zip' )
					),
				),
				'stable'
			)
		);
		if ( null !== $on_inspect ) {
			$provider->method( 'inspect_release' )->willReturnCallback( $on_inspect );
		}
		if ( null !== $on_one_shot ) {
			$provider->method( 'acquire_release_one_shot' )->willReturnCallback( $on_one_shot );
		}
		self::assertInstanceOf( RepositoryProvider::class, $provider );

		return $provider;
	}

	/** @param array<string, mixed> $repository */
	private function listing_proof_for(
		ProspectiveReleaseOperations $operations,
		string $type,
		array $repository,
		string $channel = 'stable'
	): string {
		$listed = $operations->list_candidates( $type, $repository, $channel );
		self::assertTrue( $listed['successful'], $listed['code'] );
		$candidates = $listed['data']['candidates'] ?? null;
		self::assertIsArray( $candidates );
		self::assertNotEmpty( $candidates );
		$first = $candidates[0];
		self::assertIsArray( $first );
		$proof = $first['listing_proof'] ?? null;
		self::assertIsString( $proof );
		self::assertNotSame( '', $proof );

		return $proof;
	}

	/** @param \PHPUnit\Framework\MockObject\Stub $provider */
	private function configure_provider_basics( object $provider, string $code, string $label ): void {
		$provider_code = ProviderCode::parse( $code );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata( $provider_code, $label, 'https://' . $code . '.example.test/', 'Owner' )
		);
		$provider->method( 'get_provider_diagnostics' )->willReturn(
			$this->createStub( ProviderDiagnostics::class )
		);
		$provider->method( 'resolve_repository' )->willReturn(
			new RepositoryDescriptor( $provider_code, 'owner/example', 'example', 'repo-42', false, 'main', null )
		);
		$provider->method( 'release_details_url' )->willReturn( 'https://' . $code . '.example.test/owner/example/releases/tag/v1.2.3' );
	}

	private function make_artifact( string $root, string $main_file, string $version ): RepositoryReleaseArtifact {
		$path = tempnam( sys_get_temp_dir(), 'ran-one-shot-' );
		self::assertIsString( $path );
		$this->temp_files[] = $path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test temporary archive creation.
		file_put_contents( $path, 'PK' );

		return new class( $path, $root, $main_file, $version ) implements RepositoryReleaseArtifact {
			private bool $handed_off = false;
			private bool $discarded  = false;

			public function __construct(
				private string $path,
				private string $root,
				private string $main_file,
				private string $version
			) {
			}

			public function identifier( string $type ): string {
				return 'plugin' === $type ? $this->root . '/' . $this->main_file : $this->root;
			}

			public function package_root(): string {
				return $this->root;
			}

			public function main_file(): string {
				return $this->main_file;
			}

			public function version(): string {
				return $this->version;
			}

			public function provider_commit_id(): string {
				return str_repeat( 'c', 40 );
			}

			public function handoff_to_core(): PreparedArtifact {
				$this->handed_off = true;
				$identity         = PreparedArtifact::regular_file_identity( $this->path );
				$digest           = hash_file( 'sha256', $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_hash_file -- Test artifact digest.
				if ( null === $identity || ! is_string( $digest ) ) {
					throw new \RuntimeException( 'Test artifact identity unavailable.' );
				}

				return new PreparedArtifact(
					$this->path,
					str_repeat( 'c', 40 ),
					$this->version,
					$digest,
					$identity['device'],
					$identity['inode'],
					$identity['size'],
					$identity['permissions'],
					$identity['links']
				);
			}

			public function discard(): bool {
				if ( $this->handed_off || $this->discarded ) {
					return true;
				}
				$this->discarded = ! is_file( $this->path ) || unlink( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test artifact cleanup.
				return $this->discarded;
			}
		};
	}

	private function render_redirect_notice( ReleaseManagementControls $controls, string $redirect_url ): string {
		$query = (string) parse_url( $redirect_url, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Parsing local test redirect URL.
		$args  = array();
		parse_str( $query, $args );
		$_GET = $args;

		ob_start();
		$controls->render_operation_notice();
		return (string) ob_get_clean();
	}

	public function test_one_shot_install_refuses_swapped_artifact_identity_or_sha256_and_discards_artifact(): void {
		$listed_sha     = str_repeat( 'a', 64 );
		$swapped        = str_repeat( 'b', 64 );
		$one_shot_calls = 0;
		$artifact       = $this->make_artifact( 'example-plugin', 'example-plugin.php', '1.2.3' );
		$acquired       = new RepositoryReleaseOneShotAcquisition(
			new RepositoryReleaseInspection(
				'42',
				'v1.2.3',
				'1.2.3',
				str_repeat( 'c', 40 ),
				'example-plugin',
				'example-plugin.php',
				self::FINGERPRINT,
				'56',
				$swapped,
				false,
				false
			),
			$artifact
		);
		$candidates     = new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate(
					'42',
					'v1.2.3',
					'1.2.3',
					false,
					'2026-12-10T00:00:00Z',
					array( 'example-plugin.zip' ),
					'55',
					$listed_sha,
					false,
					null
				),
			),
			'stable'
		);
		$provider       = $this->create_one_shot_provider(
			'acme',
			'Acme',
			null,
			static function () use ( &$one_shot_calls, $acquired ): RepositoryReleaseOneShotAcquisition {
				++$one_shot_calls;
				return $acquired;
			},
			$candidates
		);
		$env            = $this->build_environment( array( $provider ) );
		$repo           = array(
			'provider'   => 'acme',
			'repository' => 'owner/example',
		);
		$listing_proof  = $this->listing_proof_for( $env['operations'], 'plugin', $repo );
		$nonce          = 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL );

		$request = array(
			'expected_type'                     => 'plugin',
			'ran_booster_release_install_mode'  => 'one_shot',
			'ran_booster_release_install_nonce' => $nonce,
			'release_id'                        => '42',
			'release_tag'                       => 'v1.2.3',
			'release_channel'                   => 'stable',
			'release_artifact_identity'         => '55',
			'release_artifact_sha256'           => $listed_sha,
			'release_listing_proof'             => $listing_proof,
			'ran_booster'                       => array(
				'provider'          => 'acme',
				'repository'        => 'owner/example',
				'deployment_policy' => 'manual',
			),
		);

		// Missing, stripped, or tampered listing evidence is rejected before provider acquisition (0 downloads).
		$tampered_cases = array(
			'missing listing proof'      => array_diff_key( $request, array( 'release_listing_proof' => true ) ),
			'blank listing proof'        => array( 'release_listing_proof' => '' ) + $request,
			'tampered listing proof'     => array( 'release_listing_proof' => str_repeat( '0', 64 ) ) + $request,
			'stripped artifact identity' => array( 'release_artifact_identity' => '' ) + $request,
			'stripped artifact sha256'   => array( 'release_artifact_sha256' => '' ) + $request,
			'tampered artifact identity' => array( 'release_artifact_identity' => '56' ) + $request,
			'tampered artifact sha256'   => array( 'release_artifact_sha256' => $swapped ) + $request,
			'tampered release id'        => array( 'release_id' => '43' ) + $request,
			'tampered release tag'       => array( 'release_tag' => 'v1.2.4' ) + $request,
			'malformed artifact sha256'  => array( 'release_artifact_sha256' => 'not-a-sha256' ) + $request,
		);
		foreach ( $tampered_cases as $label => $tampered_request ) {
			$rejected = $env['controls']->process_prospective_request( 'install', $tampered_request );
			self::assertFalse( $rejected['successful'], $label );
			self::assertSame( 'invalid_request', $rejected['code'], $label );
		}
		self::assertSame( 0, $one_shot_calls );

		// Valid listing proof reaches acquisition, detects swapped asset 55 -> 56, refuses with release_changed, and discards artifact.
		$outcome = $env['controls']->process_prospective_request( 'install', $request );
		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'release_changed', $outcome['code'] );
		self::assertSame( 1, $one_shot_calls );
	}
}
