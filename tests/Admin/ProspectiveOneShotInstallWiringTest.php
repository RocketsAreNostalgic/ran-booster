<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\UnreadSecretCanary;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\WordPressUpdaterLock;

final class ProspectiveOneShotInstallWiringTest extends TestCase {
	private const FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var array<string, array{on_inspect: ?\Closure, on_one_shot: ?\Closure, artifact_path: ?string}> */
	private array $provider_hooks = array();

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
		$this->temp_files     = array();
		$this->provider_hooks = array();
		unset(
			$GLOBALS['ran_booster_prospective_options'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks']
		);
	}

	public function test_one_shot_provider_codes_and_localized_config_distinguish_release_and_non_release_providers(): void {
		$gh_provider   = $this->create_non_release_provider( 'gh', 'GitHub' );
		$acme_provider = $this->create_one_shot_provider( 'acme', 'Acme' );
		$env           = $this->build_environment( array( $gh_provider, $acme_provider ) );

		self::assertSame( array( 'acme' ), $env['facade']->supported_provider_codes( 'plugin' ) );
		self::assertSame( array( 'acme' ), $env['facade']->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array( 'acme' ), $env['facade']->one_shot_provider_codes( 'theme' ) );
		self::assertSame( array(), $env['facade']->one_shot_provider_codes( 'invalid' ) );

		$_GET['page'] = 'ran-booster-plugins-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test screen fixture.
		$env['controls']->enqueue_prospective_assets();

		$localized = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $localized );
		self::assertSame( array( 'acme' ), $localized['supportedProviders'] );
		self::assertSame( array( 'acme' ), $localized['oneShotProviders'] );
		self::assertSame(
			array(
				'disabled'  => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::DISABLED ),
				'manual'    => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
				'automatic' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ),
			),
			$localized['nonces']['installOneShot']
		);

		// When only non-release providers are registered, supportedProviders, oneShotProviders, and nonces stay empty.
		ReleaseManagementFixture::reset_word_press();
		$non_release_only = $this->build_environment( array( $this->create_non_release_provider( 'gh', 'GitHub' ) ) );
		$_GET['page']     = 'ran-booster-themes-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test screen fixture.
		$non_release_only['controls']->enqueue_prospective_assets();

		$localized_non_release = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $localized_non_release );
		self::assertSame( array(), $localized_non_release['supportedProviders'] );
		self::assertSame( array(), $localized_non_release['oneShotProviders'] );
		self::assertSame( array(), $localized_non_release['nonces']['installOneShot'] );
	}

	public function test_provider_without_release_support_is_rejected_everywhere(): void {
		$partial = $this->create_non_release_provider( 'partial', 'Partial' );

		$env = $this->build_environment( array( $partial ) );

		// Omitted from facade provider code lists.
		self::assertSame( array(), $env['facade']->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array(), $env['facade']->supported_provider_codes( 'plugin' ) );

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
		$gh             = $this->create_non_release_provider( 'gh', 'GitHub' );
		$env            = $this->build_environment( array( $gh, $acme ) );
		$repo           = array(
			'provider'               => 'acme',
			'repository'             => 'owner/example',
			'provider_repository_id' => 'repo-42',
		);
		$listing_proof  = $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', $repo );

		// Connect identifier is always refused for install_one_shot.
		$connect_refusal = $env['controls']->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => $repo + array(
					'deployment_policy' => DeploymentPolicy::MANUAL->value,
					'connect'           => 'example/example.php',
				),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $listing_proof,
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			)
		);
		self::assertFalse( $connect_refusal['successful'] );
		self::assertSame( 'invalid_request', $connect_refusal['code'] );
		self::assertSame( 0, $one_shot_calls );

		// Wrong policy nonce is refused before provider acquisition.
		$wrong_policy = $env['controls']->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => $repo + array( 'deployment_policy' => DeploymentPolicy::AUTOMATIC->value ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $listing_proof,
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			)
		);
		self::assertFalse( $wrong_policy['successful'] );
		self::assertSame( 'invalid_request', $wrong_policy['code'] );
		self::assertSame( 0, $one_shot_calls );

		// Non-one-shot provider returns unsupported_provider.
		$unsupported = $env['controls']->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => array(
					'provider'               => 'gh',
					'repository'             => 'owner/example',
					'provider_repository_id' => 'repo-42',
					'deployment_policy'      => DeploymentPolicy::MANUAL->value,
				),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			)
		);
		self::assertFalse( $unsupported['successful'] );
		self::assertSame( 'unsupported_provider', $unsupported['code'] );

		// Valid one-shot install with genuine empty artifact identity/digest succeeds with signed listing proof.
		$installed = $env['controls']->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => $repo + array( 'deployment_policy' => DeploymentPolicy::AUTOMATIC->value ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $listing_proof,
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ),
			)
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
				throw RepositoryReleaseRejected::for_reason( $carried_failure ?? $reason );
			}
		);
		$env  = $this->build_environment( array( $acme ) );
		$repo = array(
			'provider'               => 'acme',
			'repository'             => 'owner/example',
			'provider_repository_id' => 'repo-42',
		);

		$outcome = $env['controls']->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => $repo + array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', $repo ),
				'ran_booster_release_install_nonce' => 'nonce-for-' . $env['facade']->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL ),
			)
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
		$listing_proof = $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', $repo );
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
				'release_listing_proof'               => $this->listing_proof_for( $env_another['controls'], $env_another['facade'], 'plugin', $repo ),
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
				: throw RepositoryReleaseRejected::for_reason( 'package_header_missing' ),
			on_one_shot: static function (): never {
				throw RepositoryReleaseRejected::for_reason( 'package_header_missing' );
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
				'release_listing_proof'             => $this->listing_proof_for( $env_mismatch['controls'], $env_mismatch['facade'], 'plugin', $repo ),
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
				'release_listing_proof'             => $this->listing_proof_for( $env_existing['controls'], $env_existing['facade'], 'plugin', $repo ),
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
				throw RepositoryReleaseRejected::for_reason( 'download_digest_mismatch' );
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
				'release_listing_proof'             => $this->listing_proof_for( $env_digest['controls'], $env_digest['facade'], 'plugin', $repo ),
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
		$hooks           = $this->provider_hooks;
		$release_bridge  = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag,
				string $channel,
				array $context
			) use ( $hooks ): array {
				unset( $locator, $release_id, $tag, $channel );
				$on_inspect = $hooks[ $provider_code ]['on_inspect'] ?? null;
				if ( null === $on_inspect ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'operation_failed' ), 'complete' );
				}
				try {
					$inspection = $on_inspect( $target_type );

					return array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection ),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					);
				} catch ( \RAN\RepositoryProvider\ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( \Throwable $failure ) {
					return FakeProtocol13ReleaseBridge::failure_envelope(
						ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
						'complete'
					);
				}
			},
			acquire_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag,
				string $channel,
				?string $expected_fingerprint,
				array $context
			) use ( $hooks ): array {
				unset( $target_type, $locator, $release_id, $tag, $channel, $expected_fingerprint );
				$on_one_shot = $hooks[ $provider_code ]['on_one_shot'] ?? null;
				if ( null === $on_one_shot ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'operation_failed' ), 'complete' );
				}
				try {
					/** @var RepositoryReleaseOneShotAcquisition $acquired */
					$acquired = $on_one_shot();
					$path     = method_exists( $acquired->artifact, 'path' ) ? $acquired->artifact->path() : null;

					return array(
						'ok'             => true,
						'code'           => 'release_acquired',
						'value'          => array(
							'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $acquired->inspection, $acquired->artifact, is_string( $path ) ? $path : null ),
							'artifact'   => FakeProtocol13ReleaseBridge::wrap_artifact( $acquired->artifact ),
						),
						'retry_after'    => null,
						'cleanup_status' => 'retained',
						'rejections'     => null,
						'fault'          => null,
					);
				} catch ( \RAN\RepositoryProvider\ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( \Throwable $failure ) {
					return FakeProtocol13ReleaseBridge::failure_envelope(
						ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
						'complete'
					);
				}
			}
		) )->bridge();
		$reader          = new ProspectiveReleaseCandidateReader( $resolver, $registry, $release_bridge );
		$facade          = new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$lock,
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			source_guard: $source_guard,
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => $already_installed,
			release_bridge: $release_bridge
		);
		$tracking        = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls        = new ReleaseManagementControls(
			$tracking,
			$facade,
			array( $reader, 'read' )
		);

		return array(
			'facade'         => $facade,
			'controls'       => $controls,
			'adopted_policy' => &$adopted_policy,
		);
	}

	private function create_non_release_provider( string $code, string $label ): RepositoryProvider {
		$provider = $this->createStub( RepositoryProvider::class );
		$this->configure_provider_basics( $provider, $code, $label );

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
				RepositoryReleaseSupport::class,
			)
		);
		$this->configure_provider_basics( $provider, $code, $label );
		$list_candidates = $candidates ?? new RepositoryReleaseCandidateList(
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
		);
		$raw_candidates  = array();
		foreach ( $list_candidates->candidates as $candidate ) {
			$raw_candidates[] = array(
				'release_identity'      => $candidate->provider_release_id,
				'tag'                   => $candidate->tag,
				'version'               => $candidate->version,
				'prerelease'            => $candidate->prerelease,
				'published_at'          => $candidate->published_at,
				'expected_asset_names'  => $candidate->expected_asset_names,
				'artifact_identity'     => $candidate->artifact_identity,
				'artifact_sha256'       => $candidate->artifact_sha256,
				'publication_immutable' => $candidate->publication_immutable,
				'provenance_verified'   => $candidate->provenance_verified,
			);
		}
		$provider->method( 'expected_update_uri' )->willReturnCallback(
			static fn ( RepositoryReference $repository ): string => 'https://' . $code . '.example.test/' . $repository->locator
		);
		$provider->method( 'list_releases' )->willReturn(
			array(
				'ok'         => true,
				'candidates' => $raw_candidates,
			)
		);
		$provider->method( 'resolve_release' )->willReturnCallback(
			static fn ( RepositoryReference $repository, string $release_id, string $tag ): array => array(
				'ok'               => true,
				'release_identity' => $release_id,
				'tag'              => $tag,
				'version'          => ltrim( $tag, 'vV' ),
				'download'         => array(
					'url'             => 'https://' . $code . '.example.test/' . $repository->locator . '/releases/download/' . rawurlencode( $tag ) . '/example.zip',
					'allowed_origins' => array( 'https://' . $code . '.example.test' ),
				),
			)
		);
		$this->provider_hooks[ $code ] = array(
			'on_inspect'    => null === $on_inspect ? null : \Closure::fromCallable( $on_inspect ),
			'on_one_shot'   => null === $on_one_shot ? null : \Closure::fromCallable( $on_one_shot ),
			'artifact_path' => null,
		);
		self::assertInstanceOf( RepositoryProvider::class, $provider );

		return $provider;
	}

	/** @param array<string, mixed> $repository */
	private function listing_proof_for(
		ReleaseManagementControls $controls,
		NativeProspectiveReleaseFacade $facade,
		string $type,
		array $repository,
		string $channel = 'stable'
	): string {
		$listed = $controls->process_prospective_request(
			'list_candidates',
			array(
				'expected_type'   => $type,
				'ran_booster'     => $repository,
				'release_channel' => $channel,
				'_wpnonce'        => 'nonce-for-' . $facade->nonce_action( 'list_candidates', $type ),
			)
		);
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
		if ( $provider instanceof RepositoryReleaseSupport ) {
			$provider->method( 'release_details_url' )->willReturn( 'https://' . $code . '.example.test/owner/example/releases/tag/v1.2.3' );
		}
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

			public function path(): string {
				return $this->path;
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

			public function handoff_to_core(): RepositoryReleaseArtifactCustody {
				$this->handed_off = true;

				return TestReleaseArtifactCustody::from_path( $this->path, str_repeat( 'c', 40 ), $this->version );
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
		$listing_proof  = $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', $repo );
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
