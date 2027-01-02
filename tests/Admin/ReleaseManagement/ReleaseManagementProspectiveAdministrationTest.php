<?php
/**
 * Prospective release administration, connect, and HTMX boundary tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../../Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once __DIR__ . '/../../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../../Support/NonceFieldHttpFunctions.php';

use PHPUnit\Framework\Attributes\{After, Before, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\{NativeProspectiveReleaseFacade, ProspectiveReleaseResult};
use RAN\Admin\Component\AdminIcon;
use RAN\Admin\ReleaseManagement\{ReleaseManagementControls, ReleaseManagementDisplay};
use RAN\Deployment\DeploymentPolicy;
use RAN\Plugin;
use RAN\RepositoryProvider\{RepositoryLookupRequest, RepositoryReleaseArtifact, RepositoryReleaseInspection};
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Admin\ReleaseManagement\Support\{ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble, UnreadSecretCanary};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, HtmxResponseCapture, RepositorySourceGuardDatabase, TempDirectoryTrait, TestReleaseArtifactCustody};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\{CorePackageExecutionResult, WordPressCorePackageExecutor};
use RuntimeException;
use SplFileObject;

/** Verifies prospective release listing, inspection, connect, policy-bound nonces, and HTMX boundaries. */
final class ReleaseManagementProspectiveAdministrationTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use TempDirectoryTrait;

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	#[After]
	public function forget_secret_authority(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
	}

	public function test_unsupported_prospective_operation_rejects_before_facade_or_reader_work(): void {
		$prospective  = new ProspectiveReleaseFacadeDouble();
		$reader_calls = 0;
		$controls     = new ReleaseManagementControls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() ),
			$prospective,
			static function ( string $type, array $repository, string $channel ) use ( &$reader_calls ): ProspectiveReleaseResult {
				unset( $type, $repository, $channel );
				++$reader_calls;

				return ProspectiveReleaseResult::failure( 'operation_failed' );
			}
		);

		$outcome = $controls->process_prospective_request(
			'discover',
			array(
				'expected_type' => 'plugin',
				'ran_booster'   => array(
					'provider'   => 'acme',
					'repository' => 'workspace/example',
				),
			)
		);

		self::assertSame( array( 'invalid_request', false, array(), 0 ), array( $outcome['code'], $outcome['successful'], $prospective->calls, $reader_calls ) );
	}

	public function test_list_inspect_and_fingerprint_bound_install_forward_exact_neutral_evidence(): void {
		$fingerprint                             = 'v2:' . str_repeat( 'b', 64 );
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::success(
			'release_candidates_available',
			array(
				'channel'    => 'prerelease',
				'candidates' => array( self::candidate( 'release:opaque/042', '1.2.3-rc.1', array( 'package-1.2.3-rc.1.zip' ), 'v1.2.3-rc.1', true, array( 'untrusted' => 'drop-me' ) ) ),
			)
		);
		$prospective->results['inspect']         = ProspectiveReleaseResult::success(
			'release_ready',
			array(
				'release_id'   => 'release:opaque/042',
				'tag'          => 'v1.2.3-rc.1',
				'version'      => '1.2.3-rc.1',
				'commit'       => str_repeat( 'a', 40 ),
				'details_url'  => 'https://releases.acme.test/packages/example/v1.2.3-rc.1',
				'package_root' => 'example',
				'main_file'    => 'example.php',
				'fingerprint'  => $fingerprint,
			)
		);
		$prospective->results['install']         = ProspectiveReleaseResult::success(
			'installed',
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3-rc.1',
			)
		);
		$controls                                = ReleaseManagementFixture::controls( prospective: $prospective );
		$request                                 = $this->request( 'list_candidates', 'plugin', 'acme', 'prerelease' );

		$list = $controls->process_prospective_request( 'list_candidates', $request );
		self::assertTrue( $list['successful'] );
		self::assertArrayNotHasKey( 'untrusted', $list['data']['candidates'][0] );

		$request['release_id']  = 'release:opaque/042';
		$request['release_tag'] = 'v1.2.3-rc.1';
		$request['_wpnonce']    = $this->nonce( 'inspect', 'plugin' );
		$inspect                = $controls->process_prospective_request( 'inspect', $request );
		self::assertSame( array( true, $fingerprint, $this->nonce( 'install', 'plugin' ), 'https://releases.acme.test/packages/example/v1.2.3-rc.1' ), array( $inspect['successful'], $inspect['data']['fingerprint'], $inspect['data']['install_nonce'], $inspect['data']['details_url'] ) );
		self::assertArrayNotHasKey( 'provider_expectation', $inspect['data'] );

		$request['ran_booster_release_install_nonce'] = $this->nonce( 'install', 'plugin' );
		$request['release_fingerprint']               = $fingerprint;
		$install                                      = $controls->process_prospective_request( 'install', $request );
		self::assertSame( array( true, 'example/example.php' ), array( $install['successful'], $install['identifier'] ) );

		$expected_repo = array(
			'provider'      => 'acme',
			'repository'    => 'workspace/example',
			'credential_id' => 'profile_1',
		);
		self::assertSame( array( 'list_candidates', $expected_repo ), array( $prospective->calls[0][0], $prospective->calls[0][2] ) );
		self::assertSame( array( 'inspect', 'plugin', $expected_repo, 'release:opaque/042', 'v1.2.3-rc.1', 'prerelease' ), $prospective->calls[1] );
		self::assertSame( array( 'install', 'plugin', $expected_repo, 'release:opaque/042', 'v1.2.3-rc.1', $fingerprint, 'prerelease' ), $prospective->calls[2] );
	}

	#[TestWith( array( 1 ), 'current tick' )]
	#[TestWith( array( 2 ), 'previous tick' )]
	public function test_prospective_nonce_accepts_both_valid_ticks_and_rejects_an_invalid_nonce( int $tick ): void {
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::success(
			'release_candidates_available',
			array(
				'channel'    => 'prerelease',
				'candidates' => array( self::candidate( 'release:opaque/042', '1.2.3-rc.1', array( 'package-1.2.3-rc.1.zip' ), 'v1.2.3-rc.1', true ) ),
			)
		);
		$controls                                = ReleaseManagementFixture::controls( prospective: $prospective );
		$request                                 = $this->request( 'list_candidates', 'plugin', 'acme', 'prerelease' );

		$forged = $controls->process_prospective_request( 'list_candidates', array( '_wpnonce' => 'forged' ) + $request );
		self::assertSame( array( 'invalid_request', 0 ), array( $forged['code'], count( $prospective->calls ) ) );
		self::assertTrue( $controls->process_prospective_request( 'list_candidates', $request )['successful'] );
		self::assertSame( 'list_candidates', $prospective->calls[0][0] ?? null );
	}

	public function test_create_release_section_carries_expected_type_and_install_another_for_plugins_and_themes(): void {
		$controls = ReleaseManagementFixture::controls();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$html = ReleaseManagementTestHelpers::capture_output(
				static fn () => $controls->render_advanced_source_section(
					'create',
					$type,
					'release_asset',
					null,
					'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's-create'
				)
			);
			self::assert_contains_all(
				$html,
				array(
					'hx-post=',
					'hx-target="#ran-booster-prospective-candidates"',
					'hx-swap="outerHTML"',
					'hx-sync="this:replace"',
					'hx-params="none"',
					'id="ran-booster-prospective-unavailable-template"',
					'id="ran-booster-release-select-' . $type . '"',
					'data-ran-booster-release-select',
				),
				$type
			);
		}

		$js_file = new SplFileObject( dirname( __DIR__, 3 ) . '/assets/ran-booster-release-management-create.js' );
		$script  = (string) $js_file->fread( max( 1, (int) $js_file->getSize() ) );
		self::assertSame( 1, preg_match( '/ALLOWED_FIELDS\s*=\s*\[(?P<fields>[^\]]+)\]/s', $script, $match ) );
		self::assertStringNotContainsString( "'action'", $match['fields'] ?? '' );
		self::assertStringNotContainsString( "'branch'", $match['fields'] ?? '' );
	}

	public function test_create_release_advanced_disclosure_renders_sliders_icon_for_plugins_and_themes(): void {
		$controls      = ReleaseManagementFixture::controls();
		$expected_icon = AdminIcon::markup( 'sliders', 'ran-booster-icon--muted', 16 );
		self::assertStringContainsString( 'aria-hidden="true"', $expected_icon );
		self::assertStringContainsString( 'focusable="false"', $expected_icon );

		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$html = ReleaseManagementTestHelpers::capture_output(
				static fn () => $controls->render_advanced_source_section(
					'create',
					$type,
					'release_asset',
					null,
					'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's-create'
				)
			);
			self::assert_contains_all(
				$html,
				array(
					'data-ran-booster-ui-disclosure="package-release-advanced"',
					'<details id="ran-booster-release-advanced-disclosure" data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure" data-ran-booster-package-disclosure>',
					'<span id="ran-booster-release-advanced-heading" data-ran-booster-ui-disclosure-heading="h4" role="heading" aria-level="4"><span class="ran-booster-inline-label">' . $expected_icon . '<span>Advanced: release track</span></span></span>',
				),
				$type
			);
		}
	}

	public function test_invalid_authority_does_not_traverse_credential_bearing_repository_fields(): void {
		$prospective                               = new ProspectiveReleaseFacadeDouble();
		$request                                   = $this->request( 'list_candidates' );
		$request['_wpnonce']                       = 'invalid';
		$request['ran_booster']['credential_id']   = new UnreadSecretCanary();
		$request['ran_booster']['repository']      = new UnreadSecretCanary();
		$request['ran_booster']['private_payload'] = new UnreadSecretCanary();

		$outcome = ReleaseManagementFixture::controls( prospective: $prospective )->process_prospective_request( 'list_candidates', $request );

		self::assertSame( array( false, 'invalid_request', array() ), array( $outcome['successful'], $outcome['code'], $prospective->calls ) );
		self::assertStringNotContainsString( 'secret', (string) \RAN\Admin\ReleaseManagement\wp_json_encode( $outcome ) );
	}

	public function test_denied_capability_and_unavailable_nonce_authority_stop_before_provider_work(): void {
		foreach ( array( 'denied', 'empty', 'throw' ) as $mode ) {
			$prospective = new ProspectiveReleaseFacadeDouble();
			if ( 'denied' === $mode ) {
				$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'install_plugins' );
			} else {
				$prospective->nonce_failure = $mode;
			}
			$outcome = ReleaseManagementFixture::controls( prospective: $prospective )
				->process_prospective_request( 'list_candidates', $this->request( 'list_candidates' ) );

			self::assertSame( array( false, 'denied' === $mode ? 'forbidden' : 'service_unavailable', array() ), array( $outcome['successful'], $outcome['code'], $prospective->calls ), $mode );
			unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		}
	}

	public function test_a_saved_credential_or_lookup_profile_needs_secret_authority_before_any_provider_call(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		foreach ( array( 'list_candidates', 'inspect', 'install' ) as $operation ) {
			foreach ( array( 'credential_id', '' ) as $field ) {
				$prospective = new ProspectiveReleaseFacadeDouble();
				$request     = $this->install_fields( $this->request( $operation ), '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ) );
				unset( $request['ran_booster']['credential_id'] );
				if ( '' !== $field ) {
					$request['ran_booster'][ $field ] = 'profile_1';
				}

				$outcome = ReleaseManagementFixture::controls( prospective: $prospective )->process_prospective_request( $operation, $request );
				$label   = $operation . ':' . $field;
				self::assertSame( '' === $field, 'forbidden' !== $outcome['code'], $label );
				self::assertSame( '' === $field, array() !== $prospective->calls, $label );
			}
		}
	}

	public function test_invalid_fingerprint_and_channel_stop_before_provider_work(): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$controls    = ReleaseManagementFixture::controls( prospective: $prospective );
		$request     = $this->install_fields( $this->request( 'install' ), '42', 'v1.2.3', 'invalid' );

		$fingerprint_outcome            = $controls->process_prospective_request( 'install', $request );
		$request['release_fingerprint'] = 'v2:' . str_repeat( 'a', 64 );
		$request['release_channel']     = 'nightly';
		$channel_outcome                = $controls->process_prospective_request( 'install', $request );

		self::assertSame( array( 'invalid_request', 'invalid_request', array() ), array( $fingerprint_outcome['code'], $channel_outcome['code'], $prospective->calls ) );
	}

	#[DataProvider( 'invalid_opaque_release_ids' )]
	public function test_invalid_opaque_release_ids_stop_before_facade_work( mixed $release_id ): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$request     = $this->request( 'inspect' ) + array(
			'release_id'  => $release_id,
			'release_tag' => 'v1.2.3',
		);

		$outcome = ReleaseManagementFixture::controls( prospective: $prospective )->process_prospective_request( 'inspect', $request );
		self::assertSame( array( 'invalid_request', array() ), array( $outcome['code'], $prospective->calls ) );
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalid_opaque_release_ids(): iterable {
		yield 'empty' => array( '' );
		yield 'control byte' => array( "release\n42" );
		yield 'too long' => array( str_repeat( 'r', 192 ) );
		yield 'array' => array( array( 'release:42' ) );
		yield 'object' => array( (object) array( 'release:42' ) );
	}

	public function test_complete_projection_excludes_partial_provider_and_unsupported_outcome_stays_bounded(): void {
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->supported_providers        = array( 'gh', 'acme' );
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::failure( 'unsupported_provider' );
		$controls                                = ReleaseManagementFixture::controls( prospective: $prospective );
		$_GET                                    = array( 'page' => 'ran-booster-plugins-create' );

		$controls->enqueue_prospective_assets();
		$projection = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management-create']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $projection );
		self::assertSame( array( 'gh', 'acme' ), $projection['supportedProviders'] );
		self::assertNotContains( 'partial', $projection['supportedProviders'] );

		$outcome = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', 'plugin', 'partial' ) );
		self::assertSame( array( false, 'unsupported_provider', array() ), array( $outcome['successful'], $outcome['code'], $outcome['data'] ) );
	}

	public function test_prospective_callbacks_keep_empty_and_mixed_listing_metadata_and_only_exact_digest_refinement(): void {
		$report      = array(
			'scanned_count' => 4,
			'dropped_count' => 2,
			'drops'         => array(
				array(
					'reason' => 'tag_not_version',
					'tag'    => 'V1.2+RC.1',
				),
			),
			'truncated'     => true,
		);
		$prospective = new ProspectiveReleaseFacadeDouble();
		$controls    = ReleaseManagementFixture::controls( prospective: $prospective );
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'stable', 'prerelease' ) as $channel ) {
				foreach ( array( array(), array( self::candidate() ) ) as $candidates ) {
					$label                                   = $type . ':' . $channel . ':' . ( array() === $candidates ? 'empty' : 'populated' );
					$data                                    = array(
						'candidates'       => $candidates,
						'channel'          => $channel,
						'search_exhausted' => true,
						'diagnostics'      => $report,
					);
					$prospective->results['list_candidates'] = array() === $candidates
						? ProspectiveReleaseResult::failure( 'no_releases', $data )
						: ProspectiveReleaseResult::success( 'release_candidates_available', $data );
					$result                                  = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', $type, channel: $channel ) );
					self::assertSame( array( array() !== $candidates, $report, true, $channel ), array( $result['successful'], $result['data']['diagnostics'], $result['data']['search_exhausted'], $result['data']['channel'] ), $label );

					$data['diagnostics']['context']          = 'remote sentence';
					$data['search_exhausted']                = 'true';
					$prospective->results['list_candidates'] = array() === $candidates
						? ProspectiveReleaseResult::failure( 'no_releases', $data )
						: ProspectiveReleaseResult::success( 'release_candidates_available', $data );
					$result                                  = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', $type, channel: $channel ) );
					self::assertSame( array( array() !== $candidates, null, null ), array( $result['successful'], $result['data']['diagnostics'], $result['data']['search_exhausted'] ), $label );
					$without_proof = array();
					foreach ( $result['data']['candidates'] as $projected ) {
						self::assertIsArray( $projected, $label );
						self::assertIsString( $projected['listing_proof'] ?? null, $label );
						self::assertNotSame( '', $projected['listing_proof'], $label );
						unset( $projected['listing_proof'] );
						$without_proof[] = $projected;
					}
					self::assertSame( $candidates, $without_proof, $label );
				}
			}
		}

		$allowed_reasons = array(
			'digest_missing',
			'package_asset_missing',
			'package_asset_ambiguous',
			'package_header_missing',
			'package_header_invalid',
			'package_header_ambiguous',
			'release_version_mismatch',
			'package_identity_mismatch',
			'release_identity_mismatch',
		);
		foreach ( array_merge( $allowed_reasons, array( 'digest_missing_suffix', '<script>digest_missing</script>', null ) ) as $detail ) {
			$prospective->results['inspect'] = ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => $detail ) );
			$result                          = $controls->process_prospective_request(
				'inspect',
				$this->request( 'inspect' ) + array(
					'release_id'  => '42',
					'release_tag' => 'v1.2.3',
				)
			);
			self::assertSame(
				array( false, in_array( $detail, $allowed_reasons, true ) ? array( 'rejection_reason' => $detail ) : array() ),
				array( $result['successful'], $result['data'] ),
				(string) $detail
			);
		}
	}

	public function test_prospective_controls_bind_initial_policy_on_inspect_and_install_and_support_install_another_redirect(): void {
		$captured = array(
			'nonce_calls'      => array(),
			'install_policies' => array(),
		);
		$controls = $this->policy_recording_controls( $captured );

		$base_inspect                                 = $this->request( 'inspect' ) + array(
			'release_id'  => '42',
			'release_tag' => 'v1.2.3',
		);
		$base_inspect['_wpnonce']                     = 'nonce-for-prospective-release-inspect-plugin-manual';
		$base_inspect['ran_booster']['credential_id'] = '';

		$last_install_request = array();
		foreach ( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$inspect_request                                     = $base_inspect;
			$inspect_request['ran_booster']['deployment_policy'] = $policy->value;
			$inspected = $controls->process_prospective_request( 'inspect', $inspect_request );
			self::assertSame( array( true, 'nonce-for-prospective-release-install-plugin-' . $policy->value ), array( $inspected['successful'], $inspected['data']['install_nonce'] ?? null ), $policy->value );

			$install_request                                      = $inspect_request;
			$install_request['ran_booster_release_install_nonce'] = (string) ( $inspected['data']['install_nonce'] ?? '' );
			$install_request['release_fingerprint']               = 'v2:' . str_repeat( 'a', 64 );
			self::assertTrue( $controls->process_prospective_request( 'install', $install_request )['successful'], $policy->value );
			$last_install_request = $install_request;
		}
		self::assertSame( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ), $captured['install_policies'] );
		self::assertSame( DeploymentPolicy::DISABLED, $captured['nonce_calls'][1]['policy'] ?? null );

		// Mismatched deployment_policy fails nonce verification before reaching the install facade.
		$tampered                                     = $last_install_request;
		$tampered['ran_booster']['deployment_policy'] = 'disabled';
		$rejected                                     = $controls->process_prospective_request( 'install', $tampered );
		self::assertSame( array( false, 'invalid_request', 2 ), array( $rejected['successful'], $rejected['code'], count( $captured['install_policies'] ) ) );

		$location = $this->capture_prospective_install_redirect(
			$controls,
			$last_install_request + array( 'ran_booster_release_install_another' => '1' )
		);
		self::assert_contains_all( $location, array( 'page=ran-booster-plugins-create', 'ran_booster_release_result=installed', 'ran_booster_release_success=1' ) );
	}

	#[DataProvider( 'callable_candidate_results' )]
	public function test_callable_candidate_contract_closes_invalid_and_thrown_results(
		?ProspectiveReleaseResult $result,
		string $expected_code
	): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$calls       = 0;
		$controls    = ReleaseManagementFixture::controls(
			prospective: $prospective,
			read_candidates: static function ( string $type, array $repository, string $channel ) use ( &$calls, $result ): ProspectiveReleaseResult {
				++$calls;
				self::assertSame( array( 'plugin', 'gh', 'stable' ), array( $type, $repository['provider'], $channel ) );
				if ( null === $result ) {
					throw new RuntimeException( 'reader-failure' );
				}

				return $result;
			}
		);

		$outcome = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates' ) );
		self::assertSame( array( 1, false, $expected_code, array(), array() ), array( $calls, $outcome['successful'], $outcome['code'], $outcome['data'], $prospective->calls ) );
	}

	/** @return iterable<string, array{?ProspectiveReleaseResult, string}> */
	public static function callable_candidate_results(): iterable {
		yield 'thrown reader exception' => array( null, 'unable_to_check' );
		yield 'unknown reader code' => array( ProspectiveReleaseResult::failure( 'unexpected_reader_code' ), 'operation_failed' );
		yield 'runtime unsupported' => array( ProspectiveReleaseResult::failure( 'runtime_unsupported' ), 'runtime_unsupported' );
		yield 'successful channel mismatch' => array(
			ProspectiveReleaseResult::success(
				'release_candidates_available',
				array(
					'channel'    => 'prerelease',
					'candidates' => array( self::candidate() ),
				)
			),
			'operation_failed',
		);
		yield 'more than eight candidates' => array(
			ProspectiveReleaseResult::success(
				'release_candidates_available',
				array(
					'channel'    => 'stable',
					'candidates' => array_fill( 0, 9, self::candidate() ),
				)
			),
			'operation_failed',
		);
		yield 'invalid release identifier' => array(
			ProspectiveReleaseResult::success(
				'release_candidates_available',
				array(
					'channel'    => 'stable',
					'candidates' => array( self::candidate( release_id: '' ) ),
				)
			),
			'operation_failed',
		);
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme' ), 'theme' )]
	public function test_fingerprint_bound_install_has_plugin_theme_parity( string $type, string $identifier ): void {
		$fingerprint                     = 'v2:' . str_repeat( 'c', 64 );
		$prospective                     = new ProspectiveReleaseFacadeDouble();
		$prospective->results['install'] = ProspectiveReleaseResult::success(
			'installed',
			array(
				'identifier' => $identifier,
				'version'    => '2.0.0',
			)
		);
		$request                         = $this->install_fields( $this->request( 'install', $type ), '84', 'v2.0.0', $fingerprint, $type );

		$outcome = ReleaseManagementFixture::controls( prospective: $prospective )->process_prospective_request( 'install', $request );
		self::assertSame( array( true, $identifier, array( 'install', $type, $request['ran_booster'], '84', 'v2.0.0', $fingerprint, 'stable' ) ), array( $outcome['successful'], $outcome['identifier'], $prospective->calls[0] ) );
	}

	public function test_ajax_handler_emits_only_the_bounded_production_envelope(): void {
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::success(
			'release_candidates_available',
			array( 'candidates' => array( self::candidate() ) )
		);
		$response                                = ReleaseManagementFixture::controls( prospective: $prospective )
			->process_prospective_list_htmx_request( $this->request( 'list_candidates' ) );

		self::assertSame( 200, $response['status'] );
		self::assert_contains_all( $response['html'], array( 'data-ran-booster-prospective-list-fragment', 'data-state="available"', 'data-release-tag="v1.2.3"' ) );
	}

	public function test_unavailable_prospective_list_fragment_emits_provider_agnostic_card_badge_and_descriptions(): void {
		$plan_prospective                             = new ProspectiveReleaseFacadeDouble();
		$plan_prospective->results['list_candidates'] = ProspectiveReleaseResult::failure(
			'unable_to_check',
			array( 'provider_failure' => 'plan_feature_unavailable' )
		);
		$plan_response                                = ReleaseManagementFixture::controls( prospective: $plan_prospective )
			->process_prospective_list_htmx_request( $this->request( 'list_candidates' ) );

		self::assertSame( 200, $plan_response['status'] );
		self::assert_contains_all(
			$plan_response['html'],
			array(
				'data-ran-booster-prospective-list-fragment',
				'data-state="unavailable"',
				'id="ran-booster-source-tab-release_asset-badge"',
				'data-ran-booster-badge-intent="none">Unavailable</span>',
				'id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML">This repository&#039;s provider plan does not include published release downloads.</small>',
				'id="ran-booster-prospective-status" hx-swap-oob="innerHTML"',
				'id="ran-booster-prospective-retry"',
				'The Git provider plan does not include this feature.',
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-source-card', $plan_response['html'] );
		self::assertStringNotContainsString( 'ran-booster-popover-anchor', $plan_response['html'] );
		self::assertStringNotContainsStringIgnoringCase( 'bitbucket', $plan_response['html'] );

		$general_prospective                             = new ProspectiveReleaseFacadeDouble();
		$general_prospective->results['list_candidates'] = ProspectiveReleaseResult::failure(
			'unable_to_check',
			array( 'provider_failure' => 'http_5xx' )
		);
		$general_response                                = ReleaseManagementFixture::controls( prospective: $general_prospective )
			->process_prospective_list_htmx_request( $this->request( 'list_candidates' ) );

		self::assertSame( 200, $general_response['status'] );
		self::assert_contains_all(
			$general_response['html'],
			array(
				'data-ran-booster-prospective-list-fragment',
				'data-state="unavailable"',
				'id="ran-booster-source-tab-release_asset-badge"',
				'data-ran-booster-badge-intent="none">Unavailable</span>',
				'id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML">Published releases could not be checked right now.</small>',
				'The Git provider reported an error.',
			)
		);
		self::assertStringNotContainsStringIgnoringCase( 'bitbucket', $general_response['html'] );
		self::assertNotSame( $plan_response['html'], $general_response['html'] );
	}

	public function test_browser_prospective_handoff_decodes_slashed_locator_and_opaque_repository_id_once(): void {
		$locator      = "owner\\team/repo'name";
		$provider_id  = "opaque\\id'42";
		$fingerprint  = 'v2:' . str_repeat( 'd', 64 );
		$seen_lookups = array();
		$inspection   = new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', $fingerprint );
		$provider     = ReleaseManagementTestHelpers::make_release_provider(
			'gh',
			'GitHub',
			locator: $locator,
			repository_name: 'repo-name',
			provider_id: $provider_id,
			update_uri: 'https://github.com/owner/repo',
			candidates: array(
				array(
					'release_identity'      => '42',
					'tag'                   => 'v1.2.3',
					'version'               => '1.2.3',
					'prerelease'            => false,
					'publication_immutable' => true,
					'published_at'          => '2026-08-17T12:00:00Z',
					'details_url'           => 'https://github.com/owner/repo/releases/tag/v1.2.3',
					'expected_asset_names'  => array( 'example-1.2.3.zip' ),
				),
			),
			asset_name: 'example-1.2.3.zip',
			on_lookup: static function ( RepositoryLookupRequest $lookup ) use ( &$seen_lookups ): void {
				$seen_lookups[] = $lookup;
			}
		);
		$env          = ReleaseManagementTestHelpers::build_prospective_controls(
			array( $provider ),
			$this->createStub( WordPressCorePackageExecutor::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$this->createStub( WordPressUpdaterLock::class ),
			inspect_hooks: array( 'gh' => static fn (): RepositoryReleaseInspection => $inspection )
		);
		$controls     = $env['controls'];
		$facade       = $env['facade'];

		$list_request = array(
			'expected_type'   => 'plugin',
			'_wpnonce'        => 'nonce-for-' . $facade->nonce_action( 'list_candidates', 'plugin' ),
			'release_channel' => 'stable',
			'ran_booster'     => array(
				'provider'               => 'gh',
				'repository'             => "owner\\\\team/repo\\'name",
				'provider_repository_id' => "opaque\\\\id\\'42",
			),
		);
		$listed       = $controls->process_prospective_request( 'list_candidates', $list_request );
		self::assertSame( array( true, '42' ), array( $listed['successful'], $listed['data']['candidates'][0]['release_id'] ?? null ) );

		$inspect_request                = $list_request;
		$inspect_request['_wpnonce']    = 'nonce-for-' . $facade->nonce_action( 'inspect', 'plugin' );
		$inspect_request['release_id']  = '42';
		$inspect_request['release_tag'] = 'v1.2.3';
		$inspected                      = $controls->process_prospective_request( 'inspect', $inspect_request );
		self::assertSame( array( true, 'release_ready', $fingerprint ), array( $inspected['successful'], $inspected['code'], $inspected['data']['fingerprint'] ?? null ) );

		foreach ( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$policy_request                                     = $inspect_request;
			$policy_request['ran_booster']['deployment_policy'] = $policy->value;
			$policy_inspected                                   = $controls->process_prospective_request( 'inspect', $policy_request );
			self::assertSame(
				array( true, 'release_ready', 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', null, $policy ) ),
				array( $policy_inspected['successful'], $policy_inspected['code'], $policy_inspected['data']['install_nonce'] ?? null ),
				$policy->value
			);
		}

		self::assertCount( 4, $seen_lookups );
		self::assertSame( array( $locator, $locator ), array( $seen_lookups[0]->locator, $seen_lookups[1]->locator ) );

		$stale_request = $inspect_request;
		$stale_request['ran_booster']['provider_repository_id'] = "opaque\\\\id\\'99";
		$stale = $controls->process_prospective_request( 'inspect', $stale_request );
		self::assertSame( array( false, 'unable_to_check' ), array( $stale['successful'], $stale['code'] ) );
	}

	public function test_releases_connect_controls_bind_target_and_policy_nonces_enforce_update_cap_and_redirect_to_edit(): void {
		$fingerprint       = 'v2:' . str_repeat( 'c', 64 );
		$installed_version = '2.0.0';
		$working_copy      = false;
		$artifact_seq      = 0;
		$temp_dir          = $this->make_temp_dir( 'ran-connect-ctrl-' );
		$inspection        = new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', $fingerprint );

		$plugin = new class() extends Plugin {
			public string $dynamic_version = '2.0.0';

			public function __construct() {
				$this->file = 'example/example.php';
				$this->name = 'Example';
			}

			public function get_version(): string {
				return $this->dynamic_version;
			}
		};

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $plugin );
		$plugins->method( 'adopt_release' )->willReturn( PackageMutationResult::changed( PackageStorageOperation::INSERT ) );

		$update_calls = 0;
		$executor     = $this->createStub( WordPressCorePackageExecutor::class );
		$executor->method( 'update_plugin' )->willReturnCallback(
			static function () use ( &$update_calls, &$installed_version, $plugin ): CorePackageExecutionResult {
				++$update_calls;
				$installed_version       = '1.2.3';
				$plugin->dynamic_version = '1.2.3';

				return CorePackageExecutionResult::succeeded();
			}
		);

		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-1' );
		$lock->method( 'current_token' )->willReturn( 'lock-1' );
		$lock->method( 'release' )->willReturn( true );

		$env      = ReleaseManagementTestHelpers::build_prospective_controls(
			array( ReleaseManagementTestHelpers::make_release_provider( 'gh', 'GitHub', update_uri: 'https://github.com/owner/example' ) ),
			$executor,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$lock,
			inspect_hooks: array( 'gh' => static fn (): RepositoryReleaseInspection => $inspection ),
			acquire_hooks: array(
				'gh' => function () use ( $temp_dir, &$artifact_seq, $inspection ): array {
					++$artifact_seq;
					$path     = ReleaseManagementTestHelpers::write_temp_archive( $temp_dir, 'artifact-' . $artifact_seq . '.zip', 'verified-release-archive' );
					$artifact = $this->createStub( RepositoryReleaseArtifact::class );
					$artifact->method( 'handoff_to_core' )->willReturnCallback( static fn () => TestReleaseArtifactCustody::from_path( $path, str_repeat( 'a', 40 ), '1.2.3' ) );
					$artifact->method( 'discard' )->willReturn( true );
					$artifact->method( 'version' )->willReturn( '1.2.3' );
					$artifact->method( 'package_root' )->willReturn( 'example' );
					$artifact->method( 'main_file' )->willReturn( 'example.php' );
					$artifact->method( 'identifier' )->willReturnCallback( static fn ( string $t ): string => 'plugin' === $t ? 'example/example.php' : 'example' );

					return array(
						'inspection' => $inspection,
						'artifact'   => $artifact,
						'path'       => $path,
					);
				},
			),
			source_guard: new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			connect_facts: static function () use ( &$installed_version, &$working_copy ): array {
				return array(
					'update_uri'   => 'https://github.com/owner/example',
					'version'      => $installed_version,
					'working_copy' => $working_copy,
				);
			},
			update_record: static fn (): bool => false
		);
		$controls = $env['controls'];
		$facade   = $env['facade'];

		$inspect_request = array(
			'expected_type'   => 'plugin',
			'_wpnonce'        => 'nonce-for-' . $facade->nonce_action( 'inspect', 'plugin' ),
			'release_channel' => 'stable',
			'release_id'      => '42',
			'release_tag'     => 'v1.2.3',
			'ran_booster'     => array(
				'provider'               => 'gh',
				'repository'             => 'owner/example',
				'provider_repository_id' => 'repo-42',
				'deployment_policy'      => 'manual',
				'connect'                => 'example/example.php',
			),
		);

		// Missing update_plugins is refused even when install_plugins is granted.
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		$denied = $controls->process_prospective_request( 'inspect', $inspect_request );
		self::assertSame( array( false, 'forbidden' ), array( $denied['successful'], $denied['code'] ) );

		// Authorized inspect returns older flag + target- and policy-bound connect install nonce.
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		$inspected              = $controls->process_prospective_request( 'inspect', $inspect_request );
		$expected_connect_nonce = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL, true );
		self::assertSame(
			array( true, 'release_ready', false, true, '2.0.0', $expected_connect_nonce ),
			array( $inspected['successful'], $inspected['code'], $inspected['data']['working_copy'] ?? null, $inspected['data']['is_older'] ?? null, $inspected['data']['installed_version'] ?? null, $inspected['data']['install_nonce'] ?? null )
		);

		// Unbound and non-connect nonces are refused before file update.
		$install_request                                   = $inspect_request;
		$install_request['release_fingerprint']            = $fingerprint;
		$install_request['ran_booster']['confirm_replace'] = '1';
		$install_request['ran_booster']['confirm_older']   = '1';
		foreach ( array(
			'unbound'     => 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
			'non-connect' => 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL, false ),
		) as $label => $bad_nonce ) {
			$install_request['ran_booster_release_install_nonce'] = $bad_nonce;
			$refused = $controls->process_prospective_request( 'install', $install_request );
			self::assertSame( array( false, 'invalid_request' ), array( $refused['successful'], $refused['code'] ), $label );
		}
		self::assertSame( 0, $update_calls );

		// Missing confirm_older redirects back preserving encoded connect arg.
		$install_request['ran_booster_release_install_nonce'] = $expected_connect_nonce;
		unset( $install_request['ran_booster']['confirm_older'] );
		$older_redirect = $controls->process_prospective_install_redirect( $install_request );
		self::assertStringContainsString( 'connect=example%2Fexample.php', $older_redirect );
		$older_query = ReleaseManagementTestHelpers::parse_url_query( $older_redirect );
		self::assertSame( array( 'ran-booster-plugins-create', 'example/example.php', 'connect_release_older', 0 ), array( $older_query['page'] ?? null, $older_query['connect'] ?? null, $older_query['ran_booster_release_result'] ?? null, $update_calls ) );

		// Confirmed normal Connect updates plugin and redirects to Edit.
		$install_request['ran_booster']['confirm_older'] = '1';
		$connected_query                                 = ReleaseManagementTestHelpers::parse_url_query( $controls->process_prospective_install_redirect( $install_request ) );
		self::assertSame( array( 'connected', 'ran-booster-plugins', 'example/example.php', 1 ), array( $connected_query['ran_booster_release_result'] ?? null, $connected_query['page'] ?? null, $connected_query['package'] ?? null, $update_calls ) );

		// Working-copy Connect enforces Disabled, performs 0 file updates, and redirects with connected_unchanged.
		$working_copy                                   = true;
		$installed_version                              = '2.0.0';
		$plugin->dynamic_version                        = '2.0.0';
		$wc_inspect                                     = $inspect_request;
		$wc_inspect['ran_booster']['deployment_policy'] = 'disabled';
		$wc_inspected                                   = $controls->process_prospective_request( 'inspect', $wc_inspect );
		self::assertSame( array( true, true, false ), array( $wc_inspected['successful'], $wc_inspected['data']['working_copy'] ?? null, $wc_inspected['data']['is_older'] ?? null ) );

		$wc_install                                      = $wc_inspect;
		$wc_install['release_fingerprint']               = $fingerprint;
		$wc_install['ran_booster_release_install_nonce'] = $wc_inspected['data']['install_nonce'] ?? '';
		$wc_query                                        = ReleaseManagementTestHelpers::parse_url_query( $controls->process_prospective_install_redirect( $wc_install ) );
		self::assertSame( array( 'ran-booster-plugins', 'example/example.php', 'connected_unchanged', 1 ), array( $wc_query['page'] ?? null, $wc_query['package'] ?? null, $wc_query['ran_booster_release_result'] ?? null, $update_calls ) );

		$display = new ReleaseManagementDisplay();
		foreach ( array(
			'connected'           => 'Plugin connected. Booster replaced its files with the published release. WordPress activation was not changed.',
			'connected_unchanged' => 'Plugin connected with updates disabled. Its files were not changed.',
		) as $notice_key => $expected_copy ) {
			$notice_html = ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_operation_notice( $notice_key, true, 'plugin', 'example/example.php' ) );
			self::assert_contains_all( $notice_html, array( 'data-feedback-key="' . $notice_key . '"', 'data-intent="success"', $expected_copy ), $notice_key );
		}
	}

	public function test_expired_prospective_install_nonce_returns_htmx_session_expiry_after_capability_check(): void {
		$controls                                     = ReleaseManagementFixture::controls( prospective: new ProspectiveReleaseFacadeDouble() );
		$request                                      = $this->install_fields( $this->request( 'install' ), '42', 'v1.2.3', 'fp-123' );
		$request['ran_booster_release_install_nonce'] = 'expired-nonce';

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'install_plugins' );
			$denied = $controls->process_prospective_request( 'install', $request );
			self::assertSame( array( false, 'forbidden' ), array( $denied['successful'], $denied['code'] ) );

			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
			$captured = HtmxResponseCapture::capture( static fn () => $controls->process_prospective_request( 'install', $request ) );
			self::assertSame( array( true, 422, '#ran-booster-package-mutation-error' ), array( $captured->terminated, $captured->status, $captured->header( 'HX-Retarget' ) ) );
			self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		}

		$native = $controls->process_prospective_request( 'install', $request );
		self::assertSame( array( false, 'invalid_request' ), array( $native['successful'], $native['code'] ) );
	}

	public function test_prospective_inspect_htmx_and_install_redirect_forward_validated_compatibility_versions(): void {
		$prospective     = new ProspectiveReleaseFacadeDouble();
		$controls        = ReleaseManagementFixture::controls( prospective: $prospective );
		$site_php        = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp          = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp         = $GLOBALS['wp_version'] ?? null;
		$inspect_request = $this->request( 'inspect' ) + array(
			'release_id'      => '42',
			'release_tag'     => 'v2.0.0',
			'release_version' => '2.0.0',
		);
		$compat_failure  = static fn ( array $fields ): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => 'package_compatibility_invalid' ) + $fields );

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for HTMX prospective inspection assertions.

			$prospective->results['inspect'] = $compat_failure( array( 'requires_php' => '9.0' ) );
			$php_htmx                        = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertSame( 200, $php_htmx['status'] );
			self::assertStringContainsString( 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $php_htmx['html'] );
			self::assertStringNotContainsString( 'WordPress', $php_htmx['html'] );

			$prospective->results['inspect'] = $compat_failure(
				array(
					'requires_php'       => '9.0',
					'requires_wordpress' => '9.9',
				)
			);
			$both_htmx                       = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $both_htmx['html'] );

			$prospective->results['inspect'] = $compat_failure( array( 'requires_php' => '9.0-visit.evil.example' ) );
			$evil_htmx                       = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertStringContainsString( 'The published release is not compatible with this WordPress site.', $evil_htmx['html'] );
			self::assertStringNotContainsString( 'visit.evil.example', $evil_htmx['html'] );

			$prospective->results['install'] = $compat_failure( array( 'requires_php' => '9.0' ) );
			$location                        = $this->capture_prospective_install_redirect(
				$controls,
				$inspect_request + array(
					'ran_booster_release_install_nonce' => $this->nonce( 'install', 'plugin' ),
					'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
				)
			);
			self::assert_contains_all( $location, array( 'ran_booster_release_result=package_compatibility_invalid', 'ran_booster_release_detail=php:9.0' ) );
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}

	public function test_failed_prospective_install_redirect_retains_allowlisted_inputs_and_signs_them_while_success_and_auth_errors_clear(): void {
		$fp = 'v2:' . str_repeat( 'a', 64 );
		foreach ( array(
			array( 'plugin', 'bb', 'workspace/demo-plugin', 'cred_bb_1', DeploymentPolicy::AUTOMATIC, 'prerelease', ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => 'package_asset_missing' ) ), 'release_unavailable' ),
			array( 'theme', 'gh', 'owner/demo-theme', 'cred_gh_2', DeploymentPolicy::DISABLED, 'stable', ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => 'digest_missing' ) ), 'release_unavailable' ),
			array( 'plugin', 'gh', 'owner/header-bad', 'cred_gh_3', DeploymentPolicy::MANUAL, 'prerelease', ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => 'package_header_missing' ) ), 'release_header_missing' ),
			array( 'theme', 'bb', 'workspace/net-err', 'cred_bb_4', DeploymentPolicy::MANUAL, 'stable', ProspectiveReleaseResult::failure( 'unable_to_check', array( 'provider_failure' => 'unreachable' ) ), 'unable_to_check' ),
		) as [$type, $provider, $repo, $cred_id, $policy, $channel, $result, $expected_code] ) {
			$prospective                     = new ProspectiveReleaseFacadeDouble();
			$prospective->results['install'] = $result;
			$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
			$request                         = array(
				'expected_type'                     => $type,
				'release_id'                        => '42',
				'release_tag'                       => 'v0.1.3',
				'release_fingerprint'               => $fp,
				'release_channel'                   => $channel,
				'ran_booster_release_install_nonce' => 'nonce-for-' . $prospective->nonce_action( 'install', $type, null, $policy ),
				'ran_booster'                       => array(
					'provider'          => $provider,
					'repository'        => $repo,
					'credential_id'     => $cred_id,
					'deployment_policy' => $policy->value,
					'token'             => 'ghp_secret_value_never_echoed',
					'secret'            => 'top-secret-never-echoed',
				),
			);
			$redirect                        = $controls->process_prospective_install_redirect( $request );
			$query                           = ReleaseManagementTestHelpers::parse_url_query( $redirect );
			self::assertStringNotContainsString( 'ghp_secret_value_never_echoed', $redirect );
			self::assertStringNotContainsString( 'top-secret-never-echoed', $redirect );
			self::assertSame(
				array( 'ran-booster-' . ( 'plugin' === $type ? 'plugins' : 'themes' ) . '-create', $expected_code, '0', $provider, $repo, $cred_id, $policy->value, $channel ),
				array( $query['page'] ?? null, $query['ran_booster_release_result'] ?? null, $query['ran_booster_release_success'] ?? null, $query['provider'] ?? null, $query['return_repository'] ?? null, $query['return_credential_id'] ?? null, $query['return_deployment_policy'] ?? null, $query['ran_booster_release_channel'] ?? null )
			);

			$_GET     = $query;
			$verified = ReleaseManagementControls::verified_failed_prospective_install_result( $type );
			self::assertSame(
				array(
					'channel'     => $channel,
					'return_form' => array(
						'provider'          => $provider,
						'repository'        => $repo,
						'credential_id'     => $cred_id,
						'deployment_policy' => $policy->value,
					),
				),
				$verified
			);
			self::assertNull( ReleaseManagementControls::verified_failed_prospective_install_result( 'plugin' === $type ? 'theme' : 'plugin' ) );

			$tamper_cases = array(
				'provider'                    => 'other',
				'return_repository'           => 'evil/repo',
				'return_credential_id'        => 'cred_tampered',
				'return_deployment_policy'    => 'disabled',
				'ran_booster_release_channel' => 'stable' === $channel ? 'prerelease' : 'stable',
			);
			foreach ( $tamper_cases as $tamper_key => $tamper_val ) {
				if ( ( $query[ $tamper_key ] ?? '' ) === $tamper_val ) {
					$tamper_val = 'manual';
				}
				$_GET = array( $tamper_key => $tamper_val ) + $query;
				self::assertNull( ReleaseManagementControls::verified_failed_prospective_install_result( $type ), 'Tampering ' . $tamper_key . ' must invalidate nonce.' );
			}
		}

		// Auth failure, bad nonce, and successful installs (including install_another) never echo form inputs.
		$prospective                              = new ProspectiveReleaseFacadeDouble();
		$controls                                 = ReleaseManagementFixture::controls( prospective: $prospective );
		$base                                     = $this->install_fields( $this->request( 'install', 'plugin', 'gh', 'prerelease' ), '42', 'v1.2.3', $fp );
		$base['ran_booster']['deployment_policy'] = DeploymentPolicy::MANUAL->value;

		$bad_nonce                                      = $base;
		$bad_nonce['ran_booster_release_install_nonce'] = 'bad-nonce';
		$bad_nonce_query                                = ReleaseManagementTestHelpers::parse_url_query( $controls->process_prospective_install_redirect( $bad_nonce ) );
		self::assertSame( 'invalid_request', $bad_nonce_query['ran_booster_release_result'] ?? null );
		self::assertArrayNotHasKey( 'return_repository', $bad_nonce_query );
		self::assertArrayNotHasKey( 'return_credential_id', $bad_nonce_query );

		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'install_plugins' );
		$forbidden_query = ReleaseManagementTestHelpers::parse_url_query( $controls->process_prospective_install_redirect( $base ) );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		self::assertSame( 'forbidden', $forbidden_query['ran_booster_release_result'] ?? null );
		self::assertArrayNotHasKey( 'return_repository', $forbidden_query );
		self::assertArrayNotHasKey( 'return_credential_id', $forbidden_query );

		$prospective->results['install'] = ProspectiveReleaseResult::success( 'installed', array( 'identifier' => 'example/example.php' ) );
		foreach ( array( '0', '1' ) as $another ) {
			$ok_req = $base + array( 'ran_booster_release_install_another' => $another );
			$ok_q   = ReleaseManagementTestHelpers::parse_url_query( $controls->process_prospective_install_redirect( $ok_req ) );
			self::assertSame( '1', $ok_q['ran_booster_release_success'] ?? null );
			foreach ( array( 'provider', 'return_repository', 'return_credential_id', 'return_deployment_policy' ) as $absent ) {
				self::assertArrayNotHasKey( $absent, $ok_q );
			}
		}

		// HTMX prospective install/connect crossing from Create to a managed package Edit screen must emit HX-Redirect (full load) so Edit scripts load, while install_another stays on Create with HX-Location.
		foreach (
			array(
				'install to managed edit'         => array(
					$base,
					ProspectiveReleaseResult::success( 'installed', array( 'identifier' => 'example/example.php' ) ),
					'HX-Redirect: ',
					'page=ran-booster-plugins&package=example/example.php',
				),
				'connect to managed edit'         => array(
					$base,
					ProspectiveReleaseResult::success( 'connected', array( 'identifier' => 'example/example.php' ) ),
					'HX-Redirect: ',
					'page=ran-booster-plugins&package=example/example.php',
				),
				'install another stays on create' => array(
					$base + array( 'ran_booster_release_install_another' => '1' ),
					ProspectiveReleaseResult::success( 'installed', array( 'identifier' => 'example/example.php' ) ),
					'HX-Location: ',
					'page=ran-booster-plugins-create',
				),
			) as $label => list( $htmx_post, $install_result, $expected_prefix, $expected_target )
		) {
			$prospective->results['install'] = $install_result;
			$_POST                           = $htmx_post;
			$_SERVER['HTTP_HX_REQUEST']      = 'true';
			unset( $GLOBALS['ran_booster_release_management_test_header'] );
			try {
				self::assert_throws( RuntimeException::class, static fn () => $controls->handle_prospective_install(), $label, 'hx-redirect' );
				$header = (string) ( $GLOBALS['ran_booster_release_management_test_header'] ?? '' );
				self::assertStringStartsWith( $expected_prefix, $header, $label );
				self::assertStringContainsString( $expected_target, $header, $label );
				if ( 'HX-Redirect: ' === $expected_prefix ) {
					self::assertStringNotContainsString( 'HX-Location:', $header, $label );
				}
			} finally {
				$_POST = array();
				unset( $_SERVER['HTTP_HX_REQUEST'] );
			}
		}
	}

	/** @param array{nonce_calls: list<array{operation: string, policy: DeploymentPolicy}>, install_policies: list<DeploymentPolicy>} $captured */
	private function policy_recording_controls( array &$captured ): ReleaseManagementControls {
		$facade = new class( $captured ) extends NativeProspectiveReleaseFacade {
			/** @var array{nonce_calls: list<array{operation: string, policy: DeploymentPolicy}>, install_policies: list<DeploymentPolicy>} */
			private array $captured;

			/** @param array{nonce_calls: list<array{operation: string, policy: DeploymentPolicy}>, install_policies: list<DeploymentPolicy>} $captured */
			public function __construct( array &$captured ) {
				$this->captured = &$captured;
			}

			public function nonce_action( string $operation, string $type, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, bool $connect = false ): string {
				unset( $expected_identifier, $connect );
				$this->captured['nonce_calls'][] = array(
					'operation' => $operation,
					'policy'    => $initial_policy,
				);

				return 'prospective-release-' . $operation . '-' . $type . '-' . $initial_policy->value;
			}

			public function supported_provider_codes( string $type ): array {
				unset( $type );

				return array( 'gh' );
			}

			public function inspect( string $type, array $repository_request, string $release_id, string $tag, string $channel, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, bool $connect = false ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $release_id, $tag, $channel, $expected_identifier, $initial_policy, $connect );

				return ProspectiveReleaseResult::success(
					'release_ready',
					array(
						'release_id'   => '42',
						'tag'          => 'v1.2.3',
						'version'      => '1.2.3',
						'commit'       => str_repeat( 'b', 40 ),
						'details_url'  => 'https://github.com/workspace/example/releases/tag/v1.2.3',
						'package_root' => 'example',
						'main_file'    => 'example.php',
						'fingerprint'  => 'v2:' . str_repeat( 'a', 64 ),
					)
				);
			}

			public function install( string $type, array $repository_request, string $release_id, string $tag, string $expected_fingerprint, string $channel, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, bool $connect = false, bool $confirm_older = false, bool $confirm_replace = true ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $connect, $confirm_older, $confirm_replace );
				$this->captured['install_policies'][] = $initial_policy;

				return ProspectiveReleaseResult::success(
					'installed',
					array(
						'identifier' => 'example/example.php',
						'version'    => '1.2.3',
					)
				);
			}
		};

		return new ReleaseManagementControls(
			new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() ),
			$facade,
			static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'operation_failed' )
		);
	}

	/** @param array<string, mixed> $post */
	private function capture_prospective_install_redirect( ReleaseManagementControls $controls, array $post ): string {
		$_POST = $post;
		try {
			self::assert_throws( RuntimeException::class, static fn () => $controls->handle_prospective_install(), 'Expected handle_prospective_install() to issue a native redirect.', 'native-redirect' );

			return (string) ( $GLOBALS['ran_booster_release_management_test_redirect'] ?? '' );
		} finally {
			$_POST = array();
		}
	}

	/** @return array<string, mixed> */
	private function request( string $operation, string $type = 'plugin', string $provider = 'gh', string $channel = 'stable' ): array {
		return array(
			'expected_type'   => $type,
			'_wpnonce'        => $this->nonce( $operation, $type ),
			'release_channel' => $channel,
			'ran_booster'     => array(
				'provider'      => $provider,
				'repository'    => 'workspace/example',
				'credential_id' => 'profile_1',
			),
		);
	}

	/**
	 * @param array<string, mixed> $base
	 * @return array<string, mixed>
	 */
	private function install_fields( array $base, string $release_id, string $tag, string $fingerprint, string $type = 'plugin' ): array {
		return array_merge(
			$base,
			array(
				'release_id'                        => $release_id,
				'release_tag'                       => $tag,
				'release_fingerprint'               => $fingerprint,
				'ran_booster_release_install_nonce' => $this->nonce( 'install', $type ),
			)
		);
	}

	private function nonce( string $operation, string $type ): string {
		return 'nonce-for-prospective-release-' . $operation . '-' . $type;
	}

	/**
	 * @param list<string>         $expected_asset_names
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function candidate(
		string $release_id = '42',
		string $version = '1.2.3',
		array $expected_asset_names = array( 'package.zip' ),
		string $tag = 'v1.2.3',
		bool $prerelease = false,
		array $extra = array()
	): array {
		return array_merge(
			array(
				'release_id'           => $release_id,
				'tag'                  => $tag,
				'version'              => $version,
				'prerelease'           => $prerelease,
				'published_at'         => '2026-07-28T09:00:00Z',
				'expected_asset_names' => $expected_asset_names,
			),
			$extra
		);
	}
}
