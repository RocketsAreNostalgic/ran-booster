<?php
/**
 * Unit tests for prospective one-shot release install wiring, nonce/capability gates, and PRG notices.
 *
 * @package RAN\Booster\Tests
 */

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
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\PackageRepositoryRequestResolver;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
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
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveRepositoryReleaseArtifact;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\UnreadSecretCanary;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\WordPressUpdaterLock;

/** Contracts for prospective one-shot release installation controls, facade wiring, and listing-proof checks. */
final class ProspectiveOneShotInstallWiringTest extends TestCase {
	use AssertsMarkupStrings;

	private const string FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var array<string, string> */
	private const array DEFAULT_REPO = array(
		'provider'               => 'acme',
		'repository'             => 'owner/example',
		'provider_repository_id' => 'repo-42',
	);

	/** @var array<string, array{on_inspect: ?\Closure, on_one_shot: ?\Closure}> */
	private array $provider_hooks = array();

	/** @var list<string> */
	private array $temp_files = array();

	private ?string $last_artifact_path = null;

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
		$this->temp_files         = array();
		$this->provider_hooks     = array();
		$this->last_artifact_path = null;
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

		$localized = $this->localized_config();
		self::assertSame( array( 'acme' ), $localized['supportedProviders'] );
		self::assertSame( array( 'acme' ), $localized['oneShotProviders'] );
		self::assertSame(
			array(
				'disabled'  => $this->one_shot_nonce( $env['facade'], DeploymentPolicy::DISABLED ),
				'manual'    => $this->one_shot_nonce( $env['facade'], DeploymentPolicy::MANUAL ),
				'automatic' => $this->one_shot_nonce( $env['facade'], DeploymentPolicy::AUTOMATIC ),
			),
			$localized['nonces']['installOneShot']
		);

		// When only non-release providers are registered, supportedProviders, oneShotProviders, and nonces stay empty.
		ReleaseManagementFixture::reset_word_press();
		$non_release_only = $this->build_environment( array( $this->create_non_release_provider( 'gh', 'GitHub' ) ) );
		$_GET['page']     = 'ran-booster-themes-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test screen fixture.
		$non_release_only['controls']->enqueue_prospective_assets();

		$localized_non_release = $this->localized_config();
		self::assertSame( array(), $localized_non_release['supportedProviders'] );
		self::assertSame( array(), $localized_non_release['oneShotProviders'] );
		self::assertSame( array(), $localized_non_release['nonces']['installOneShot'] );
	}

	public function test_provider_without_release_support_is_rejected_everywhere(): void {
		$env = $this->build_environment( array( $this->create_non_release_provider( 'partial', 'Partial' ) ) );

		// Omitted from facade provider code lists.
		self::assertSame( array(), $env['facade']->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array(), $env['facade']->supported_provider_codes( 'plugin' ) );

		// Refused at install_one_shot() POST admission before provider invocation.
		$outcome = $env['controls']->process_prospective_request(
			'install',
			$this->one_shot_request( $env['facade'], repo_overrides: array( 'provider' => 'partial' ) )
		);

		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'unsupported_provider', $outcome['code'] );
	}

	public function test_enqueue_prospective_assets_withholds_one_shot_nonces_without_install_capability_or_when_file_mods_disabled(): void {
		$env = $this->build_environment( array( $this->create_one_shot_provider( 'acme', 'Acme' ) ) );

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

			$localized = $this->localized_config( $label );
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
				return $this->make_acquisition();
			}
		);
		$env            = $this->build_environment( array( $this->create_non_release_provider( 'gh', 'GitHub' ), $acme ) );
		$listing_proof  = $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', self::DEFAULT_REPO );

		$refusals = array(
			'connect refused'       => array(
				'request' => $this->one_shot_request( $env['facade'], repo_overrides: array( 'connect' => 'example/example.php' ), listing_proof: $listing_proof, include_mode: false ),
				'code'    => 'invalid_request',
			),
			'wrong policy nonce'    => array(
				'request' => $this->one_shot_request( $env['facade'], repo_overrides: array( 'deployment_policy' => DeploymentPolicy::AUTOMATIC->value ), listing_proof: $listing_proof, include_mode: false ),
				'code'    => 'invalid_request',
			),
			'non-one-shot provider' => array(
				'request' => $this->one_shot_request( $env['facade'], repo_overrides: array( 'provider' => 'gh' ), include_mode: false ),
				'code'    => 'unsupported_provider',
			),
		);
		foreach ( $refusals as $label => $case ) {
			$outcome = $env['controls']->process_prospective_request( 'install_one_shot', $case['request'] );
			self::assertFalse( $outcome['successful'], $label );
			self::assertSame( $case['code'], $outcome['code'], $label );
		}
		self::assertSame( 0, $one_shot_calls );

		// Valid one-shot install with genuine empty artifact identity/digest succeeds with signed listing proof.
		$installed = $env['controls']->process_prospective_request(
			'install_one_shot',
			$this->one_shot_request(
				$env['facade'],
				repo_overrides: array( 'deployment_policy' => DeploymentPolicy::AUTOMATIC->value ),
				nonce_policy: DeploymentPolicy::AUTOMATIC,
				listing_proof: $listing_proof,
				include_mode: false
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

		$outcome = $env['controls']->process_prospective_request(
			'install_one_shot',
			$this->one_shot_request(
				$env['facade'],
				listing_proof: $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', self::DEFAULT_REPO ),
				include_mode: false
			)
		);

		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'release_invalid', $outcome['code'] );
		self::assertSame( $reason, $outcome['data']['rejection_reason'] ?? null );
	}

	public function test_controls_one_shot_submit_routes_through_facade_enforces_nonce_and_redirects(): void {
		$acme = $this->create_one_shot_provider( 'acme', 'Acme', on_one_shot: fn (): RepositoryReleaseOneShotAcquisition => $this->make_acquisition() );
		$env  = $this->build_environment( array( $acme ) );

		// Wrong policy nonce stops before touching credential/repository fields; connect and unknown mode fail closed.
		$invalid_requests = array(
			'wrong policy nonce with unread canaries' => array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'one_shot',
				'ran_booster_release_install_nonce' => $this->one_shot_nonce( $env['facade'], DeploymentPolicy::MANUAL ),
				'ran_booster'                       => array(
					'deployment_policy' => 'automatic',
					'credential_id'     => new UnreadSecretCanary(),
					'repository'        => new UnreadSecretCanary(),
				),
			),
			'connect submission'                      => $this->one_shot_request( $env['facade'], repo_overrides: array( 'connect' => 'example/example.php' ) ),
			'unknown install mode'                    => array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_mode'  => 'fast_path',
				'ran_booster_release_install_nonce' => $this->one_shot_nonce( $env['facade'], DeploymentPolicy::MANUAL ),
			),
		);
		foreach ( $invalid_requests as $label => $request ) {
			$rejected = $env['controls']->process_prospective_request( 'install', $request );
			self::assertFalse( $rejected['successful'], $label );
			self::assertSame( 'invalid_request', $rejected['code'], $label );
		}

		// Valid one-shot POST installs and redirects to package settings.
		$listing_proof = $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', self::DEFAULT_REPO );
		$redirect      = $env['controls']->process_prospective_install_redirect(
			$this->one_shot_request(
				$env['facade'],
				repo_overrides: array( 'deployment_policy' => 'disabled' ),
				nonce_policy: DeploymentPolicy::DISABLED,
				listing_proof: $listing_proof
			)
		);
		self::assert_contains_all( $redirect, array( 'page=ran-booster-plugins', 'package=example/example.php', 'ran_booster_release_result=installed', 'ran_booster_release_success=1' ) );
		self::assertSame( DeploymentPolicy::DISABLED, $env['adopted_policy'] );

		// With install_another=1, one-shot install redirects back to the Install form.
		$env_another   = $this->build_environment( array( $acme ) );
		$another_redir = $env_another['controls']->process_prospective_install_redirect(
			$this->one_shot_request(
				$env_another['facade'],
				overrides: array( 'ran_booster_release_install_another' => '1' ),
				listing_proof: $this->listing_proof_for( $env_another['controls'], $env_another['facade'], 'plugin', self::DEFAULT_REPO )
			)
		);
		self::assert_contains_all( $another_redir, array( 'page=ran-booster-plugins-create', 'ran_booster_release_result=installed', 'ran_booster_release_success=1' ) );
	}

	public function test_controls_one_shot_prg_redirect_renders_package_type_mismatch_link_already_installed_and_archive_errors(): void {
		// 1. #1534 wrong package type (plugin Install form receives a theme release ZIP).
		$env_mismatch = $this->build_environment(
			array(
				$this->create_one_shot_provider(
					'acme',
					'Acme',
					on_inspect: static fn ( string $type ): RepositoryReleaseInspection => 'theme' === $type
						? new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'd', 40 ), 'example-theme', 'style.css', self::FINGERPRINT )
						: throw RepositoryReleaseRejected::for_reason( 'package_header_missing' ),
					on_one_shot: static function (): never {
						throw RepositoryReleaseRejected::for_reason( 'package_header_missing' );
					}
				),
			)
		);
		$redirect     = $this->submit_one_shot_redirect( $env_mismatch );
		self::assert_contains_all( $redirect, array( 'page=ran-booster-plugins-create', 'ran_booster_release_result=package_type_mismatch' ) );
		self::assert_contains_all(
			$this->render_redirect_notice( $env_mismatch['controls'], $redirect ),
			array(
				'This repository holds a theme.',
				'page=ran-booster-themes-create&amp;provider=acme&amp;return_repository=owner%2Fexample',
				'>Install a theme</a>',
			)
		);

		// Tampered other_repository invalidates the signed PRG nonce.
		self::assertSame( '', $this->render_redirect_notice( $env_mismatch['controls'], str_replace( 'owner%2Fexample', 'evil%2Frepo', $redirect ) ) );

		// 2. Already installed package renders package_already_exists guidance.
		$env_existing = $this->build_environment(
			array( $this->create_one_shot_provider( 'acme', 'Acme', on_one_shot: fn (): RepositoryReleaseOneShotAcquisition => $this->make_acquisition() ) ),
			already_installed: true
		);
		$existing_url = $this->submit_one_shot_redirect( $env_existing );
		self::assertStringContainsString( 'ran_booster_release_result=package_already_exists', $existing_url );
		self::assertStringContainsString(
			'That plugin or theme is already installed or managed. No package was overwritten.',
			$this->render_redirect_notice( $env_existing['controls'], $existing_url )
		);

		// 3. Archive verification failure (download_digest_mismatch) maps to its diagnostic notice.
		$env_digest = $this->build_environment(
			array(
				$this->create_one_shot_provider(
					'acme',
					'Acme',
					on_one_shot: static function (): never {
						throw RepositoryReleaseRejected::for_reason( 'download_digest_mismatch' );
					}
				),
			)
		);
		$digest_url = $this->submit_one_shot_redirect( $env_digest );
		self::assertStringContainsString( 'ran_booster_release_result=download_digest_mismatch', $digest_url );
		self::assertStringContainsString(
			'The downloaded ZIP does not match the published digest.',
			$this->render_redirect_notice( $env_digest['controls'], $digest_url )
		);
	}

	public function test_one_shot_install_refuses_swapped_artifact_identity_or_sha256_and_discards_artifact(): void {
		$listed_sha     = str_repeat( 'a', 64 );
		$swapped        = str_repeat( 'b', 64 );
		$one_shot_calls = 0;
		$artifact       = $this->make_artifact( 'example-plugin', 'example-plugin.php', '1.2.3' );
		$acquired       = new RepositoryReleaseOneShotAcquisition(
			new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'c', 40 ), 'example-plugin', 'example-plugin.php', self::FINGERPRINT, '56', $swapped, false, false ),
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
		$request        = $this->one_shot_request(
			$env['facade'],
			overrides: array(
				'release_artifact_identity' => '55',
				'release_artifact_sha256'   => $listed_sha,
				'ran_booster'               => $repo + array( 'deployment_policy' => 'manual' ),
			),
			listing_proof: $listing_proof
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
		self::assertGreaterThanOrEqual( 1, $artifact->discard_calls );
	}

	/** @return array<string, mixed> */
	private function localized_config( string $message = '' ): array {
		$localized = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $localized, $message );

		return $localized;
	}

	private function one_shot_nonce( NativeProspectiveReleaseFacade $facade, DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): string {
		return 'nonce-for-' . $facade->nonce_action( 'install_one_shot', 'plugin', null, $policy );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @param array<string, mixed> $repo_overrides
	 * @return array<string, mixed>
	 */
	private function one_shot_request(
		NativeProspectiveReleaseFacade $facade,
		array $overrides = array(),
		array $repo_overrides = array(),
		DeploymentPolicy $nonce_policy = DeploymentPolicy::MANUAL,
		?string $listing_proof = null,
		bool $include_mode = true
	): array {
		$request = array(
			'expected_type'                     => 'plugin',
			'ran_booster_release_install_nonce' => $this->one_shot_nonce( $facade, $nonce_policy ),
			'release_id'                        => '42',
			'release_tag'                       => 'v1.2.3',
			'release_channel'                   => 'stable',
			'ran_booster'                       => array_merge(
				self::DEFAULT_REPO,
				array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ),
				$repo_overrides
			),
		);
		if ( $include_mode ) {
			$request['ran_booster_release_install_mode'] = 'one_shot';
		}
		if ( null !== $listing_proof ) {
			$request['release_listing_proof'] = $listing_proof;
		}

		return array_merge( $request, $overrides );
	}

	/** @param array{facade: NativeProspectiveReleaseFacade, controls: ReleaseManagementControls, adopted_policy: ?DeploymentPolicy} $env */
	private function submit_one_shot_redirect( array $env ): string {
		return $env['controls']->process_prospective_install_redirect(
			$this->one_shot_request(
				$env['facade'],
				listing_proof: $this->listing_proof_for( $env['controls'], $env['facade'], 'plugin', self::DEFAULT_REPO )
			)
		);
	}

	private function make_acquisition(): RepositoryReleaseOneShotAcquisition {
		return new RepositoryReleaseOneShotAcquisition(
			new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'c', 40 ), 'example', 'example.php', self::FINGERPRINT ),
			$this->make_artifact( 'example', 'example.php', '1.2.3' )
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

		$source_guard       = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		$registry           = new ProviderRegistry( $providers );
		$resolver           = new PackageRepositoryRequestResolver( $registry );
		$hooks              = $this->provider_hooks;
		$last_artifact_path = &$this->last_artifact_path;
		$invoke_hook        = static function ( ?\Closure $hook, callable $on_success ): array {
			if ( null === $hook ) {
				return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'operation_failed' ), 'complete' );
			}
			try {
				return $on_success( $hook );
			} catch ( ProviderRequestFailed $failure ) {
				throw $failure;
			} catch ( \Throwable $failure ) {
				return FakeProtocol13ReleaseBridge::failure_envelope(
					ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
					'complete'
				);
			}
		};
		$release_bridge     = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag,
				string $channel,
				array $context
			) use (
				$hooks,
				$invoke_hook
			): array {
				unset( $locator, $release_id, $tag, $channel );
				return $invoke_hook(
					$hooks[ $provider_code ]['on_inspect'] ?? null,
					static fn ( \Closure $on_inspect ): array => array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $on_inspect( $target_type ) ),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					)
				);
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
			) use (
				$hooks,
				$invoke_hook,
				&$last_artifact_path
			): array {
				unset( $target_type, $locator, $release_id, $tag, $channel, $expected_fingerprint );
				return $invoke_hook(
					$hooks[ $provider_code ]['on_one_shot'] ?? null,
					static function ( \Closure $on_one_shot ) use ( $context, &$last_artifact_path ): array {
						/** @var RepositoryReleaseOneShotAcquisition $acquired */
						$acquired = $on_one_shot();

						return array(
							'ok'             => true,
							'code'           => 'release_acquired',
							'value'          => array(
								'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $acquired->inspection, $acquired->artifact, $last_artifact_path ),
								'artifact'   => FakeProtocol13ReleaseBridge::wrap_artifact( $acquired->artifact ),
							),
							'retry_after'    => null,
							'cleanup_status' => 'retained',
							'rejections'     => null,
							'fault'          => null,
						);
					}
				);
			}
		) )->bridge();
		$reader             = new ProspectiveReleaseCandidateReader( $resolver, $registry, $release_bridge );
		$facade             = new NativeProspectiveReleaseFacade(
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
		$controls           = new ReleaseManagementControls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() ),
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
	 * @param (callable(string): RepositoryReleaseInspection)|null   $on_inspect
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
			array( RepositoryProvider::class, RepositoryReleaseSupport::class )
		);
		$this->configure_provider_basics( $provider, $code, $label );
		$list_candidates = $candidates ?? new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-12-10T00:00:00Z', array( 'example.zip' ) ),
			),
			'stable'
		);
		$raw_candidates  = array_map(
			static fn ( RepositoryReleaseCandidate $candidate ): array => array(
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
			),
			$list_candidates->candidates
		);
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
			'on_inspect'  => null === $on_inspect ? null : \Closure::fromCallable( $on_inspect ),
			'on_one_shot' => null === $on_one_shot ? null : \Closure::fromCallable( $on_one_shot ),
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
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( ProviderDiagnostics::class ) );
		$provider->method( 'resolve_repository' )->willReturn(
			new RepositoryDescriptor( $provider_code, 'owner/example', 'example', 'repo-42', false, 'main', null )
		);
		if ( $provider instanceof RepositoryReleaseSupport ) {
			$provider->method( 'release_details_url' )->willReturn( 'https://' . $code . '.example.test/owner/example/releases/tag/v1.2.3' );
		}
	}

	private function make_artifact( string $root, string $main_file, string $version ): ProspectiveRepositoryReleaseArtifact {
		$path = tempnam( sys_get_temp_dir(), 'ran-one-shot-' );
		self::assertIsString( $path );
		$this->temp_files[]       = $path;
		$this->last_artifact_path = $path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test temporary archive creation.
		file_put_contents( $path, 'PK' );

		return new ProspectiveRepositoryReleaseArtifact( $path, $version, str_repeat( 'c', 40 ), $root, $main_file );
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
}
