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
use RAN\Admin\ReleaseManagement\{ReleaseManagementControls, ReleaseManagementDisplay};
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\{PackageRepositoryRequestResolver, Plugin};
use RAN\RepositoryProvider\{ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider, RepositoryReleaseArtifact, RepositoryReleaseInspection, RepositoryReleaseSupport};
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Admin\ReleaseManagement\Support\{ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble, UnreadSecretCanary};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, FakeProtocol13ReleaseBridge, HtmxResponseCapture, RepositorySourceGuardDatabase, TestReleaseArtifactCustody};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\{CorePackageExecutionResult, WordPressCorePackageExecutor};
use RuntimeException;

/** Verifies prospective release listing, inspection, connect, policy-bound nonces, and HTMX boundaries. */
final class ReleaseManagementProspectiveAdministrationTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;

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

		self::assertSame( 'invalid_request', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );
		self::assertSame( array(), $prospective->calls );
		self::assertSame( 0, $reader_calls );
	}

	public function test_list_inspect_and_fingerprint_bound_install_forward_exact_neutral_evidence(): void {
		$fingerprint                             = 'v2:' . str_repeat( 'b', 64 );
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::success(
			'release_candidates_available',
			array(
				'channel'    => 'prerelease',
				'candidates' => array(
					self::candidate( 'release:opaque/042', '1.2.3-rc.1', array( 'package-1.2.3-rc.1.zip' ), 'v1.2.3-rc.1', true, array( 'untrusted' => 'drop-me' ) ),
				),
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
		self::assertTrue( $inspect['successful'] );
		self::assertSame( $fingerprint, $inspect['data']['fingerprint'] );
		self::assertArrayNotHasKey( 'provider_expectation', $inspect['data'] );
		self::assertSame( $this->nonce( 'install', 'plugin' ), $inspect['data']['install_nonce'] );
		self::assertSame( 'https://releases.acme.test/packages/example/v1.2.3-rc.1', $inspect['data']['details_url'] );

		$request['ran_booster_release_install_nonce'] = $this->nonce( 'install', 'plugin' );
		$request['release_fingerprint']               = $fingerprint;
		$install                                      = $controls->process_prospective_request( 'install', $request );
		self::assertTrue( $install['successful'] );
		self::assertSame( 'example/example.php', $install['identifier'] );

		$expected_repo = array(
			'provider'      => 'acme',
			'repository'    => 'workspace/example',
			'credential_id' => 'profile_1',
		);
		self::assertSame( 'list_candidates', $prospective->calls[0][0] );
		self::assertSame( $expected_repo, $prospective->calls[0][2] );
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
				'candidates' => array(
					self::candidate( 'release:opaque/042', '1.2.3-rc.1', array( 'package-1.2.3-rc.1.zip' ), 'v1.2.3-rc.1', true ),
				),
			)
		);
		$controls                                = ReleaseManagementFixture::controls( prospective: $prospective );
		$request                                 = $this->request( 'list_candidates', 'plugin', 'acme', 'prerelease' );

		$forged = $controls->process_prospective_request( 'list_candidates', array( '_wpnonce' => 'forged' ) + $request );
		self::assertSame( 'invalid_request', $forged['code'] );
		self::assertCount( 0, $prospective->calls );
		self::assertTrue( $controls->process_prospective_request( 'list_candidates', $request )['successful'] );
		self::assertSame( 'list_candidates', $prospective->calls[0][0] ?? null );
	}

	public function test_prospective_pane_carries_type_and_install_script_suppresses_branch_dispatcher(): void {
		$html = self::render_create_release_section( 'plugin' );

		self::assertStringContainsString( 'name="expected_type" value="plugin"', $html );
		self::assertStringContainsString( 'data-ran-booster-release-switch-branch hidden>Use branch</button>', $html );
		self::assertStringNotContainsString( 'Use Branch tracking instead', $html );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local interaction conformance read.
		$script = file_get_contents( dirname( __DIR__, 3 ) . '/assets/ran-booster-release-management.js' );
		self::assertIsString( $script );
		self::assert_contains_all(
			$script,
			array(
				"form.elements.namedItem('ran_booster[action]')",
				'branchAction.disabled = true',
				'branchAction.disabled = branchActionWasDisabled',
			)
		);
		self::assertStringNotContainsString( 'Refresh releases before installing', $script );
	}

	public function test_prospective_pane_uses_trimmed_copy_for_plugins_and_themes(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$html = self::render_create_release_section( $type );

			self::assert_contains_all(
				$html,
				array(
					'Preview also includes alpha, beta and release-candidate builds. Drafts remain excluded.',
					'Advanced: release track',
					'data-ran-booster-ui-disclosure="package-release-advanced"',
					'<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none" data-ran-booster-toggle-status role="status">Off</span>',
					'data-ran-booster-release-select',
					'data-ran-booster-release-field-error',
					'Use branch',
					'Published releases',
					'name="ran_booster_release_install_another"',
					'data-ran-booster-release-install hidden',
				),
				$type
			);
			self::assertMatchesRegularExpression(
				'/<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="release-channel">.*?<\/span><\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none" data-ran-booster-toggle-status role="status">Off<\/span>\s*<\/div>/s',
				$html,
				$type
			);
			self::assert_omits_all(
				$html,
				array(
					'Checked. Nothing is installed yet.',
					'as well as stable releases',
					'Choose one exact release, inspect it',
					'Choose a repository above, then select Releases',
					'The exact published release was checked',
					'Check the saved release track for eligible candidates.',
				),
				$type
			);
		}
	}

	public function test_invalid_authority_does_not_traverse_credential_bearing_repository_fields(): void {
		$prospective                               = new ProspectiveReleaseFacadeDouble();
		$controls                                  = ReleaseManagementFixture::controls( prospective: $prospective );
		$request                                   = $this->request( 'list_candidates' );
		$request['_wpnonce']                       = 'invalid';
		$request['ran_booster']['credential_id']   = new UnreadSecretCanary();
		$request['ran_booster']['repository']      = new UnreadSecretCanary();
		$request['ran_booster']['private_payload'] = new UnreadSecretCanary();

		$outcome = $controls->process_prospective_request( 'list_candidates', $request );

		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'invalid_request', $outcome['code'] );
		self::assertSame( array(), $prospective->calls );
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

			self::assertFalse( $outcome['successful'], $mode );
			self::assertSame( 'denied' === $mode ? 'forbidden' : 'service_unavailable', $outcome['code'], $mode );
			self::assertSame( array(), $prospective->calls, $mode );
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

		self::assertSame( 'invalid_request', $fingerprint_outcome['code'] );
		self::assertSame( 'invalid_request', $channel_outcome['code'] );
		self::assertSame( array(), $prospective->calls );
	}

	#[DataProvider( 'invalid_opaque_release_ids' )]
	public function test_invalid_opaque_release_ids_stop_before_facade_work( mixed $release_id ): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$request     = $this->request( 'inspect' ) + array(
			'release_id'  => $release_id,
			'release_tag' => 'v1.2.3',
		);

		$outcome = ReleaseManagementFixture::controls( prospective: $prospective )->process_prospective_request( 'inspect', $request );

		self::assertSame( 'invalid_request', $outcome['code'] );
		self::assertSame( array(), $prospective->calls );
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
		$_GET['page']                            = 'ran-booster-plugins-create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen fixture.

		$controls->enqueue_prospective_assets();
		$projection = $GLOBALS['ran_booster_release_management_test_localized']['ran-booster-release-management']['ranBoosterReleaseManagement'] ?? null;
		self::assertIsArray( $projection );
		self::assertSame( array( 'gh', 'acme' ), $projection['supportedProviders'] );
		self::assertNotContains( 'partial', $projection['supportedProviders'] );

		$outcome = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', 'plugin', 'partial' ) );
		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'unsupported_provider', $outcome['code'] );
		self::assertSame( array(), $outcome['data'] );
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
					self::assertSame( array() !== $candidates, $result['successful'], $label );
					self::assertSame( $report, $result['data']['diagnostics'], $label );
					self::assertTrue( $result['data']['search_exhausted'], $label );
					self::assertSame( $channel, $result['data']['channel'], $label );

					$data['diagnostics']['context']          = 'remote sentence';
					$data['search_exhausted']                = 'true';
					$prospective->results['list_candidates'] = array() === $candidates
						? ProspectiveReleaseResult::failure( 'no_releases', $data )
						: ProspectiveReleaseResult::success( 'release_candidates_available', $data );
					$result                                  = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', $type, channel: $channel ) );
					self::assertSame( array() !== $candidates, $result['successful'], $label );
					$projected_candidates = $result['data']['candidates'];
					self::assertIsArray( $projected_candidates, $label );
					$without_proof = array();
					foreach ( $projected_candidates as $projected_candidate ) {
						self::assertIsArray( $projected_candidate, $label );
						self::assertIsString( $projected_candidate['listing_proof'] ?? null, $label );
						self::assertNotSame( '', $projected_candidate['listing_proof'], $label );
						unset( $projected_candidate['listing_proof'] );
						$without_proof[] = $projected_candidate;
					}
					self::assertSame( $candidates, $without_proof, $label );
					self::assertNull( $result['data']['diagnostics'], $label );
					self::assertNull( $result['data']['search_exhausted'], $label );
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
			$request                         = $this->request( 'inspect' ) + array(
				'release_id'  => '42',
				'release_tag' => 'v1.2.3',
			);
			$result                          = $controls->process_prospective_request( 'inspect', $request );
			self::assertFalse( $result['successful'], (string) $detail );
			self::assertSame(
				in_array( $detail, $allowed_reasons, true ) ? array( 'rejection_reason' => $detail ) : array(),
				$result['data'],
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
			self::assertTrue( $inspected['successful'], $policy->value );
			self::assertSame(
				'nonce-for-prospective-release-install-plugin-' . $policy->value,
				$inspected['data']['install_nonce'] ?? null,
				$policy->value
			);

			$install_request                                      = $inspect_request;
			$install_request['ran_booster_release_install_nonce'] = (string) ( $inspected['data']['install_nonce'] ?? '' );
			$install_request['release_fingerprint']               = 'v2:' . str_repeat( 'a', 64 );
			$installed = $controls->process_prospective_request( 'install', $install_request );
			self::assertTrue( $installed['successful'], $policy->value );
			$last_install_request = $install_request;
		}
		self::assertSame( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ), $captured['install_policies'] );
		self::assertSame(
			DeploymentPolicy::DISABLED,
			$captured['nonce_calls'][1]['policy'] ?? null,
			'Install nonce minting must bind the requested Disabled policy.'
		);

		// A mismatched deployment_policy fails nonce verification before reaching the install facade.
		$tampered                                     = $last_install_request;
		$tampered['ran_booster']['deployment_policy'] = 'disabled';
		$rejected                                     = $controls->process_prospective_request( 'install', $tampered );
		self::assertFalse( $rejected['successful'] );
		self::assertSame( 'invalid_request', $rejected['code'] );
		self::assertCount( 2, $captured['install_policies'] );

		// Admin-post install with ran_booster_release_install_another=1 redirects back to the create screen.
		$location = $this->capture_prospective_install_redirect(
			$controls,
			$last_install_request + array( 'ran_booster_release_install_another' => '1' )
		);
		self::assert_contains_all( $location, array( 'page=ran-booster-plugins-create', 'ran_booster_release_result=installed', 'ran_booster_release_success=1' ) );
	}

	public function test_list_reader_callable_runs_once_and_rejects_thrown_or_unknown_results(): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$calls       = 0;
		$controls    = ReleaseManagementFixture::controls(
			prospective: $prospective,
			read_candidates: static function ( string $type, array $repository, string $channel ) use ( &$calls ): ProspectiveReleaseResult {
				++$calls;
				self::assertSame( 'plugin', $type );
				self::assertSame( 'gh', $repository['provider'] );
				self::assertSame( 'stable', $channel );

				return ProspectiveReleaseResult::failure( 'unexpected_reader_code' );
			}
		);

		$outcome = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates' ) );

		self::assertSame( 1, $calls );
		self::assertSame( 'operation_failed', $outcome['code'] );
		self::assertSame( array(), $prospective->calls );

		$controls = ReleaseManagementFixture::controls(
			read_candidates: static function ( string $type, array $repository, string $channel ): ProspectiveReleaseResult {
				unset( $type, $repository, $channel );
				throw new RuntimeException( 'reader-failure' );
			}
		);
		$outcome  = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates' ) );

		self::assertSame( 'unable_to_check', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );
	}

	#[DataProvider( 'callable_candidate_results' )]
	public function test_callable_candidate_contract_closes_invalid_results(
		ProspectiveReleaseResult $result,
		string $expected_code
	): void {
		$calls    = 0;
		$controls = ReleaseManagementFixture::controls(
			read_candidates: static function ( string $type, array $repository, string $channel ) use ( &$calls, $result ): ProspectiveReleaseResult {
				++$calls;
				self::assertSame( 'plugin', $type );
				self::assertSame( 'gh', $repository['provider'] );
				self::assertSame( 'stable', $channel );

				return $result;
			}
		);

		$outcome = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates' ) );

		self::assertSame( 1, $calls );
		self::assertFalse( $outcome['successful'] );
		self::assertSame( $expected_code, $outcome['code'] );
		self::assertSame( array(), $outcome['data'] );
	}

	/** @return iterable<string, array{ProspectiveReleaseResult,string}> */
	public static function callable_candidate_results(): iterable {
		yield 'runtime unsupported' => array(
			ProspectiveReleaseResult::failure( 'runtime_unsupported' ),
			'runtime_unsupported',
		);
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
		$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
		$request                         = $this->install_fields( $this->request( 'install', $type ), '84', 'v2.0.0', $fingerprint, $type );

		$outcome = $controls->process_prospective_request( 'install', $request );

		self::assertTrue( $outcome['successful'] );
		self::assertSame( $identifier, $outcome['identifier'] );
		self::assertSame( array( 'install', $type, $request['ran_booster'], '84', 'v2.0.0', $fingerprint, 'stable' ), $prospective->calls[0] );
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

	public function test_browser_prospective_handoff_decodes_slashed_locator_and_opaque_repository_id_once(): void {
		$locator                   = "owner\\team/repo'name";
		$provider_id               = "opaque\\id'42";
		$fingerprint               = 'v2:' . str_repeat( 'd', 64 );
		$seen_lookups              = array();
		list( $controls, $facade ) = $this->build_real_prospective_controls(
			array(
				'locator'         => $locator,
				'repository_name' => 'repo-name',
				'provider_id'     => $provider_id,
				'update_uri'      => 'https://github.com/owner/repo',
				'asset_name'      => 'example-1.2.3.zip',
				'fingerprint'     => $fingerprint,
				'list_candidates' => array(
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
				'on_lookup'       => static function ( RepositoryLookupRequest $lookup ) use ( &$seen_lookups ): void {
					$seen_lookups[] = $lookup;
				},
			)
		);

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
		self::assertTrue( $listed['successful'] );
		self::assertSame( '42', $listed['data']['candidates'][0]['release_id'] ?? null );

		$inspect_request                = $list_request;
		$inspect_request['_wpnonce']    = 'nonce-for-' . $facade->nonce_action( 'inspect', 'plugin' );
		$inspect_request['release_id']  = '42';
		$inspect_request['release_tag'] = 'v1.2.3';
		$inspected                      = $controls->process_prospective_request( 'inspect', $inspect_request );
		self::assertSame( 'release_ready', $inspected['code'] );
		self::assertTrue( $inspected['successful'] );
		self::assertSame( $fingerprint, $inspected['data']['fingerprint'] ?? null );

		// Real NativeProspectiveReleaseFacade mints policy-bound install nonces for Disabled and Automatic without throwing.
		foreach ( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$policy_request                                     = $inspect_request;
			$policy_request['ran_booster']['deployment_policy'] = $policy->value;
			$policy_inspected                                   = $controls->process_prospective_request( 'inspect', $policy_request );
			self::assertTrue( $policy_inspected['successful'], $policy->value );
			self::assertSame( 'release_ready', $policy_inspected['code'], $policy->value );
			self::assertSame(
				'nonce-for-' . $facade->nonce_action( 'install', 'plugin', null, $policy ),
				$policy_inspected['data']['install_nonce'] ?? null,
				$policy->value
			);
		}

		self::assertCount( 4, $seen_lookups );
		self::assertSame( $locator, $seen_lookups[0]->locator );
		self::assertSame( $locator, $seen_lookups[1]->locator );

		// A mismatched slashed opaque repository ID is still refused after single-decode.
		$stale_request = $inspect_request;
		$stale_request['ran_booster']['provider_repository_id'] = "opaque\\\\id\\'99";
		$stale = $controls->process_prospective_request( 'inspect', $stale_request );
		self::assertFalse( $stale['successful'] );
		self::assertSame( 'unable_to_check', $stale['code'] );
	}

	public function test_releases_connect_controls_bind_target_and_policy_nonces_enforce_update_cap_and_redirect_to_edit(): void {
		$fingerprint    = 'v2:' . str_repeat( 'c', 64 );
		$artifact_paths = array();

		try {
			$make_artifact = function () use ( &$artifact_paths ): array {
				$path = tempnam( sys_get_temp_dir(), 'ran-booster-connect-ctrl-' );
				self::assertIsString( $path );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary artifact.
				file_put_contents( $path, 'verified-release-archive' );
				$artifact_paths[] = $path;
				$artifact         = $this->createStub( RepositoryReleaseArtifact::class );
				$artifact->method( 'handoff_to_core' )->willReturnCallback(
					static fn () => TestReleaseArtifactCustody::from_path( $path, str_repeat( 'a', 40 ), '1.2.3' )
				);
				$artifact->method( 'discard' )->willReturn( true );
				$artifact->method( 'version' )->willReturn( '1.2.3' );
				$artifact->method( 'package_root' )->willReturn( 'example' );
				$artifact->method( 'main_file' )->willReturn( 'example.php' );
				$artifact->method( 'identifier' )->willReturnCallback( static fn ( string $t ): string => 'plugin' === $t ? 'example/example.php' : 'example' );

				return array( $artifact, $path );
			};

			$installed_version = '2.0.0';
			$working_copy      = false;
			$plugin            = new class() extends Plugin {
				public string $dynamic_version = '2.0.0';

				public function __construct() {
					$this->file = 'example/example.php';
					$this->name = 'Example';
				}

				public function get_version(): string {
					return $this->dynamic_version;
				}
			};
			$plugins           = $this->createStub( PluginRepository::class );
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

			list( $controls, $facade ) = $this->build_real_prospective_controls(
				array(
					'locator'         => 'owner/example',
					'repository_name' => 'example',
					'provider_id'     => 'repo-42',
					'update_uri'      => 'https://github.com/owner/example',
					'asset_name'      => 'example.zip',
					'fingerprint'     => $fingerprint,
					'make_artifact'   => $make_artifact,
					'executor'        => $executor,
					'plugins'         => $plugins,
					'lock'            => $lock,
					'source_guard'    => new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
					'connect_facts'   => static function () use ( &$installed_version, &$working_copy ): array {
						return array(
							'update_uri'   => 'https://github.com/owner/example',
							'version'      => $installed_version,
							'working_copy' => $working_copy,
						);
					},
					'update_record'   => static fn (): bool => false,
				)
			);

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

			// Missing update_plugins capability is refused even when install_plugins is granted.
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
			$denied = $controls->process_prospective_request( 'inspect', $inspect_request );
			self::assertFalse( $denied['successful'] );
			self::assertSame( 'forbidden', $denied['code'] );

			// Authorized inspect returns older flag + target- and policy-bound install nonce.
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
			$inspected = $controls->process_prospective_request( 'inspect', $inspect_request );
			self::assertTrue( $inspected['successful'] );
			self::assertSame( 'release_ready', $inspected['code'] );
			self::assertFalse( $inspected['data']['working_copy'] ?? null );
			self::assertTrue( $inspected['data']['is_older'] ?? null );
			self::assertSame( '2.0.0', $inspected['data']['installed_version'] ?? null );
			$expected_connect_nonce = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL, true );
			self::assertSame( $expected_connect_nonce, $inspected['data']['install_nonce'] ?? null );

			// Forged/unbound install nonce (missing connect target) and non-connect nonce for the same target are both refused.
			$install_request                                      = $inspect_request;
			$install_request['release_fingerprint']               = $fingerprint;
			$install_request['ran_booster_release_install_nonce'] = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL );
			$install_request['ran_booster']['confirm_replace']    = '1';
			$install_request['ran_booster']['confirm_older']      = '1';
			$wrong_nonce = $controls->process_prospective_request( 'install', $install_request );
			self::assertFalse( $wrong_nonce['successful'] );
			self::assertSame( 'invalid_request', $wrong_nonce['code'] );

			$install_request['ran_booster_release_install_nonce'] = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL, false );
			$non_connect_nonce                                    = $controls->process_prospective_request( 'install', $install_request );
			self::assertFalse( $non_connect_nonce['successful'] );
			self::assertSame( 'invalid_request', $non_connect_nonce['code'] );
			self::assertSame( 0, $update_calls );

			// Missing confirm_older redirects back to create preserving URL-encoded connect query arg.
			$install_request['ran_booster_release_install_nonce'] = $expected_connect_nonce;
			unset( $install_request['ran_booster']['confirm_older'] );
			$older_redirect = $controls->process_prospective_install_redirect( $install_request );
			self::assertStringContainsString( 'connect=example%2Fexample.php', $older_redirect );
			$older_query = self::parse_redirect_query( $older_redirect );
			self::assertSame( 'ran-booster-plugins-create', $older_query['page'] ?? null );
			self::assertSame( 'example/example.php', $older_query['connect'] ?? null );
			self::assertSame( 'connect_release_older', $older_query['ran_booster_release_result'] ?? null );
			self::assertSame( 0, $update_calls );

			// With confirm_replace + confirm_older, normal Releases Connect redirects to Edit with signed connected notice.
			$install_request['ran_booster']['confirm_older'] = '1';
			$connected_redirect                              = $controls->process_prospective_install_redirect( $install_request );
			$connected_query                                 = self::parse_redirect_query( $connected_redirect );
			self::assertSame( 'connected', $connected_query['ran_booster_release_result'] ?? null, $connected_redirect );
			self::assertSame( 'ran-booster-plugins', $connected_query['page'] ?? null );
			self::assertSame( 'example/example.php', $connected_query['package'] ?? null );
			self::assertSame( 1, $update_calls );

			// Working-copy Releases Connect enforces Disabled, performs zero file updates, and redirects to Edit with connected_unchanged.
			$working_copy                                   = true;
			$installed_version                              = '2.0.0';
			$plugin->dynamic_version                        = '2.0.0';
			$wc_inspect                                     = $inspect_request;
			$wc_inspect['ran_booster']['deployment_policy'] = 'disabled';
			$wc_inspected                                   = $controls->process_prospective_request( 'inspect', $wc_inspect );
			self::assertTrue( $wc_inspected['successful'] );
			self::assertTrue( $wc_inspected['data']['working_copy'] ?? null );
			self::assertFalse( $wc_inspected['data']['is_older'] ?? null );

			$wc_install                                      = $wc_inspect;
			$wc_install['release_fingerprint']               = $fingerprint;
			$wc_install['ran_booster_release_install_nonce'] = $wc_inspected['data']['install_nonce'] ?? '';
			$wc_query                                        = self::parse_redirect_query( $controls->process_prospective_install_redirect( $wc_install ) );
			self::assertSame( 'ran-booster-plugins', $wc_query['page'] ?? null );
			self::assertSame( 'example/example.php', $wc_query['package'] ?? null );
			self::assertSame( 'connected_unchanged', $wc_query['ran_booster_release_result'] ?? null );
			self::assertSame( 1, $update_calls, 'Working-copy Releases Connect must not call update_plugin.' );

			// Verify Edit notice copy for both connected and connected_unchanged (#1287 FeedbackFlash).
			$display = new ReleaseManagementDisplay();
			foreach ( array(
				'connected'           => 'Plugin connected. Booster replaced its files with the published release. WordPress activation was not changed.',
				'connected_unchanged' => 'Plugin connected with updates disabled. Its files were not changed.',
			) as $notice_key => $expected_copy ) {
				$notice_html = self::capture_output(
					static fn () => $display->render_operation_notice( $notice_key, true, 'plugin', 'example/example.php' )
				);
				self::assert_contains_all( $notice_html, array( 'data-feedback-key="' . $notice_key . '"', 'data-intent="success"', $expected_copy ), $notice_key );
			}
		} finally {
			foreach ( $artifact_paths as $path ) {
				if ( file_exists( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
					unlink( $path );
				}
			}
		}
	}

	public function test_expired_prospective_install_nonce_returns_htmx_session_expiry_after_capability_check(): void {
		$controls                                     = ReleaseManagementFixture::controls( prospective: new ProspectiveReleaseFacadeDouble() );
		$request                                      = $this->install_fields( $this->request( 'install' ), '42', 'v1.2.3', 'fp-123' );
		$request['ran_booster_release_install_nonce'] = 'expired-nonce';

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			// Capability refusal still wins over an expired nonce on HTMX requests.
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'install_plugins' );
			$denied = $controls->process_prospective_request( 'install', $request );
			self::assertFalse( $denied['successful'] );
			self::assertSame( 'forbidden', $denied['code'] );

			// With capability held, an expired HTMX install nonce emits the scoped session-expiry refusal.
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
			$captured = HtmxResponseCapture::capture(
				static function () use ( $controls, $request ): void {
					$controls->process_prospective_request( 'install', $request );
				}
			);
			self::assertTrue( $captured->terminated, 'Expected expired HTMX install nonce to trigger scoped refusal.' );
			self::assertSame( 422, $captured->status );
			self::assertSame( '#ran-booster-package-mutation-error', $captured->header( 'HX-Retarget' ) );
			self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array();
		}

		// Non-HTMX submission retains the native invalid_request outcome.
		$native = $controls->process_prospective_request( 'install', $request );
		self::assertFalse( $native['successful'] );
		self::assertSame( 'invalid_request', $native['code'] );
	}

	public function test_prospective_inspect_htmx_and_install_redirect_forward_validated_compatibility_versions(): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$controls    = ReleaseManagementFixture::controls( prospective: $prospective );
		$site_php    = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp      = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp     = $GLOBALS['wp_version'] ?? null;

		$inspect_request = $this->request( 'inspect' ) + array(
			'release_id'      => '42',
			'release_tag'     => 'v2.0.0',
			'release_version' => '2.0.0',
		);
		$compat_failure  = static fn ( array $fields ): ProspectiveReleaseResult => ProspectiveReleaseResult::failure(
			'release_invalid',
			array( 'rejection_reason' => 'package_compatibility_invalid' ) + $fields
		);

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for HTMX prospective inspection assertions.

			// 1. HTMX inspect forwards validated requires_php through execute_prospective_operation() into rendered HTML.
			$prospective->results['inspect'] = $compat_failure( array( 'requires_php' => '9.0' ) );
			$php_htmx                        = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertSame( 200, $php_htmx['status'] );
			self::assertStringContainsString( 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $php_htmx['html'] );
			self::assertStringNotContainsString( 'WordPress', $php_htmx['html'] );

			// 2. Both requires_php and requires_wordpress forward together; evil prose suffixes are stripped at the controls boundary.
			$prospective->results['inspect'] = $compat_failure(
				array(
					'requires_php'       => '9.0',
					'requires_wordpress' => '9.9',
				)
			);
			$both_htmx                       = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertStringContainsString(
				'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				$both_htmx['html']
			);

			$prospective->results['inspect'] = $compat_failure( array( 'requires_php' => '9.0-visit.evil.example' ) );
			$evil_htmx                       = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertStringContainsString( 'The published release is not compatible with this WordPress site.', $evil_htmx['html'] );
			self::assertStringNotContainsString( 'visit.evil.example', $evil_htmx['html'] );

			// 3. Install-submit redirect encodes bounded compatibility detail for the signed PRG notice.
			$prospective->results['install'] = $compat_failure( array( 'requires_php' => '9.0' ) );
			$location                        = $this->capture_prospective_install_redirect(
				$controls,
				$inspect_request + array(
					'ran_booster_release_install_nonce' => $this->nonce( 'install', 'plugin' ),
					'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
				)
			);
			self::assertStringContainsString( 'ran_booster_release_result=package_compatibility_invalid', $location );
			self::assertStringContainsString( 'ran_booster_release_detail=php:9.0', $location );
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}

	/**
	 * @param array{nonce_calls: list<array{operation: string, policy: DeploymentPolicy}>, install_policies: list<DeploymentPolicy>} $captured
	 */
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

	/**
	 * @param array{
	 *   locator: string,
	 *   repository_name: string,
	 *   provider_id: string,
	 *   update_uri: string,
	 *   asset_name: string,
	 *   fingerprint: string,
	 *   list_candidates?: list<array<string, mixed>>,
	 *   on_lookup?: callable(RepositoryLookupRequest): void,
	 *   make_artifact?: callable(): array{0: RepositoryReleaseArtifact, 1: string},
	 *   executor?: WordPressCorePackageExecutor,
	 *   plugins?: PluginRepository,
	 *   lock?: WordPressUpdaterLock,
	 *   source_guard?: RepositorySourceGuard,
	 *   connect_facts?: callable(): array{update_uri: string, version: string|null, working_copy: bool},
	 *   update_record?: callable(): bool
	 * } $config
	 * @return array{0: ReleaseManagementControls, 1: NativeProspectiveReleaseFacade}
	 */
	private function build_real_prospective_controls( array $config ): array {
		$descriptor = new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$config['locator'],
			$config['repository_name'],
			$config['provider_id'],
			false,
			'main',
			null
		);
		$provider   = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, RepositoryReleaseSupport::class ) );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'expected_update_uri' )->willReturn( $config['update_uri'] );
		$provider->method( 'release_details_url' )->willReturn( $config['update_uri'] . '/releases/tag/v1.2.3' );
		$on_lookup = $config['on_lookup'] ?? null;
		if ( null === $on_lookup ) {
			$provider->method( 'resolve_repository' )->willReturn( $descriptor );
		} else {
			$provider->method( 'resolve_repository' )->willReturnCallback(
				static function ( RepositoryLookupRequest $lookup ) use ( $on_lookup, $descriptor ): RepositoryDescriptor {
					$on_lookup( $lookup );

					return $descriptor;
				}
			);
		}
		$provider->method( 'list_releases' )->willReturn( array( 'candidates' => $config['list_candidates'] ?? array() ) );
		$provider->method( 'resolve_release' )->willReturn(
			array(
				'repository_identity' => $config['provider_id'],
				'release_identity'    => '42',
				'tag'                 => 'v1.2.3',
				'draft'               => false,
				'prerelease'          => false,
				'details_url'         => $config['update_uri'] . '/releases/tag/v1.2.3',
				'commit_identity'     => str_repeat( 'a', 40 ),
				'artifact_filename'   => $config['asset_name'],
				'artifact_identity'   => '42',
				'artifact_size'       => 24,
				'artifact_sha256'     => str_repeat( 'a', 64 ),
				'assurance_facts'     => array(
					'provenance_verified'   => true,
					'publication_immutable' => true,
				),
				'download'            => array(
					'url'             => $config['update_uri'] . '/releases/download/v1.2.3/' . $config['asset_name'],
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);
		$inspection    = new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', $config['fingerprint'] );
		$make_artifact = $config['make_artifact'] ?? null;
		$bridge        = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $p, string $t, string $l, string $id, string $tag, string $ch, array $context ) use ( $inspection ): array {
				unset( $p, $t, $l, $id, $tag, $ch );

				return array(
					'ok'             => true,
					'code'           => 'release_inspected',
					'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection ),
					'retry_after'    => null,
					'cleanup_status' => 'complete',
					'rejections'     => null,
					'fault'          => null,
				);
			},
			acquire_override: null === $make_artifact ? null : static function ( string $p, string $t, string $l, string $id, string $tag, string $ch, ?string $fp, array $context ) use ( $inspection, $make_artifact ): array {
				unset( $p, $t, $l, $id, $tag, $ch, $fp );
				list( $artifact, $path ) = $make_artifact();

				return array(
					'ok'             => true,
					'code'           => 'release_acquired',
					'value'          => array(
						'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection, $artifact, $path ),
						'artifact'   => FakeProtocol13ReleaseBridge::wrap_artifact( $artifact ),
					),
					'retry_after'    => null,
					'cleanup_status' => 'retained',
					'rejections'     => null,
					'fault'          => null,
				);
			}
		) )->bridge();

		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$registry = new ProviderRegistry( array( $provider ) );
		$resolver = new PackageRepositoryRequestResolver( $registry );
		$reader   = new ProspectiveReleaseCandidateReader( $resolver, $registry, $bridge );
		$facade   = new NativeProspectiveReleaseFacade(
			$resolver,
			$config['executor'] ?? $this->createStub( WordPressCorePackageExecutor::class ),
			$config['plugins'] ?? $this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$config['lock'] ?? $this->createStub( WordPressUpdaterLock::class ),
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			source_guard: $config['source_guard'] ?? null,
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			connect_facts: $config['connect_facts'] ?? null,
			update_record: $config['update_record'] ?? null,
			release_bridge: $bridge
		);

		return array(
			new ReleaseManagementControls(
				new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() ),
				$facade,
				array( $reader, 'read' )
			),
			$facade,
		);
	}

	/** @param array<string, mixed> $post */
	private function capture_prospective_install_redirect( ReleaseManagementControls $controls, array $post ): string {
		$_POST = $post;
		try {
			self::assert_throws(
				RuntimeException::class,
				static fn () => $controls->handle_prospective_install(),
				'Expected handle_prospective_install() to issue a native redirect.',
				'native-redirect'
			);

			return (string) ( $GLOBALS['ran_booster_release_management_test_redirect'] ?? '' );
		} finally {
			$_POST = array();
		}
	}

	private static function render_create_release_section( string $type ): string {
		$controls = ReleaseManagementFixture::controls();

		return self::capture_output(
			static fn () => $controls->render_advanced_source_section(
				'create',
				$type,
				'release_asset',
				null,
				'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's-create'
			)
		);
	}

	/** @param callable(): void $render */
	private static function capture_output( callable $render ): string {
		ob_start();
		try {
			$render();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** @return array<int|string, mixed> */
	private static function parse_redirect_query( string $url ): array {
		$query = array();
		parse_str( (string) \RAN\Admin\ReleaseManagement\wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query;
	}

	/** @return array<string, mixed> */
	private function request(
		string $operation,
		string $type = 'plugin',
		string $provider = 'gh',
		string $channel = 'stable'
	): array {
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
	private function install_fields(
		array $base,
		string $release_id,
		string $tag,
		string $fingerprint,
		string $type = 'plugin'
	): array {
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
